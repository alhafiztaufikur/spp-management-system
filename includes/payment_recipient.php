<?php
require_once __DIR__.'/migrated_history.php';
require_once __DIR__.'/payment_recipient_schema.php';
require_once __DIR__.'/kelas.php';

function payment_recipient_student(mysqli $db, string $nis, bool $lock = false): array {
    $unit = unit_active_id();
    if (!in_array($unit,[1,2,3],true) || $nis === '' || strlen($nis) > 10) {
        throw new DomainException('Pilih siswa pada unit aktif.');
    }
    $student = hp_one($db,'SELECT id,unit_id,NO_INDUK,KELAS,master_kelas_id,legacy_pending FROM siswa
        WHERE unit_id=? AND NO_INDUK=?'.($lock?' FOR UPDATE':''),[$unit,$nis]);
    if (!$student || (int)$student['legacy_pending']) throw new DomainException('Identitas siswa belum tersedia.');
    if (!$student['master_kelas_id']) {
        $source = mh_students_source($db);
        $resolved = hp_one($db,"SELECT KELAS,master_kelas_id FROM $source s WHERE s.id=? AND s.unit_id=?",[$student['id'],$unit]);
        if ($resolved) $student = array_replace($student,$resolved);
    }
    $class = $student['master_kelas_id'] ? class_find($db,(int)$student['master_kelas_id']) : null;
    $student = array_replace($class ?? [],$student);
    $student['is_graduate'] = class_is_alumni($student) || (bool)hp_one($db,
        "SELECT 1 FROM siswa_tahun_ajaran WHERE no_induk=? AND unit_id=? AND status='lulus' LIMIT 1",
        [$student['NO_INDUK'],$unit]);
    return $student;
}

function payment_recipient_account(mysqli $db, int $id, bool $lock = false): array {
    $unit = unit_active_id();
    if ($id < 1 || !in_array($unit,[1,2,3],true) || !payment_recipient_schema_ready($db)) {
        throw new DomainException('Pilih rekening dari unit aktif.');
    }
    $owner = hp_one($db, "SELECT o.id,o.name,o.source_identity,g.master_kelas_id,c.tingkat,c.kode_rombel,
        c.jenis,c.nama_custom,c.legacy_kind,c.is_placeholder
        FROM legacy_op_owners o JOIN legacy_full_batches b ON b.id=o.batch_id AND b.unit_id=o.unit_id
        LEFT JOIN legacy_op_groups g ON g.id=o.group_id AND g.unit_id=o.unit_id
        LEFT JOIN master_kelas c ON c.id=g.master_kelas_id AND c.unit_id=o.unit_id
        WHERE o.id=? AND o.unit_id=? AND o.student_id IS NULL AND b.state='completed'".($lock?' FOR UPDATE':''),
        [$id,$unit]);
    if (!$owner) throw new DomainException('Rekening tidak tersedia pada unit aktif.');
    return $owner;
}

function payment_recipient_join(mysqli $db, string $alias): array {
    if (!payment_recipient_schema_ready($db)) return ['','NULL','NULL','NULL'];
    return [" LEFT JOIN legacy_op_owners po ON po.id=$alias.legacy_owner_id AND po.unit_id=$alias.unit_id ",
        'po.id','po.name','po.source_identity'];
}

function payment_recipient_search(mysqli $db, string $term, int $classId = 0, int $studentId = 0, int $ownerId = 0): array {
    $unit = unit_active_id();
    if (!in_array($unit,[1,2,3],true)) return [];
    $pattern = '%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    $isShortSearch = mb_strlen($term) === 1;
    $c = 'COALESCE(c.tingkat,0) tingkat,c.kode_rombel,c.jenis,c.nama_custom,c.legacy_kind,c.is_placeholder';
    $classMatch = "CONCAT(COALESCE(c.tingkat,''),COALESCE(c.kode_rombel,'')) LIKE ? ESCAPE '!'
        OR c.kode_rombel LIKE ? ESCAPE '!' OR c.nama_custom LIKE ? ESCAPE '!'";
    $queries = [];
    $params = [];
    if (!$ownerId) {
        $students = mh_students_source($db);
        $studentRank = $isShortSearch ? "s.NAMA LIKE ? ESCAPE '!'" : '0';
        $studentMatch = $term !== '' ? "AND (s.NAMA LIKE ? ESCAPE '!' OR s.NO_INDUK LIKE ? ESCAPE '!'
            OR s.NO_induk_diknas LIKE ? ESCAPE '!' OR $classMatch)" : '';
        $queries[] = "SELECT s.id,0 owner_id,s.NO_INDUK identity,s.NO_induk_diknas diknas,s.NAMA name,
            s.KELAS,$c,s.SPP_PERBULAN spp,s.POMG komite,s.master_kelas_id,s.unit_id,($studentRank) name_match
            FROM $students s LEFT JOIN master_kelas c ON c.id=s.master_kelas_id AND c.unit_id=s.unit_id
            WHERE s.unit_id=? AND s.legacy_pending=0 AND (?=0 OR s.master_kelas_id=?)
            AND (?=0 OR s.id=?) $studentMatch";
        if ($isShortSearch) $params[] = $pattern;
        array_push($params,$unit,$classId,$classId,$studentId,$studentId);
        if ($term !== '') array_push($params,...array_fill(0,6,$pattern));
    }
    if (!$studentId && payment_recipient_schema_ready($db)) {
        $accountRank = $isShortSearch ? "o.name LIKE ? ESCAPE '!'" : '0';
        $accountMatch = $term !== '' ? "AND (o.name LIKE ? ESCAPE '!' OR o.source_identity LIKE ? ESCAPE '!' OR $classMatch)" : '';
        $queries[] = "SELECT 0 id,o.id owner_id,o.source_identity identity,NULL diknas,o.name,
            NULL KELAS,$c,0 spp,0 komite,g.master_kelas_id,o.unit_id,($accountRank) name_match
            FROM legacy_op_owners o JOIN legacy_full_batches b ON b.id=o.batch_id AND b.unit_id=o.unit_id
            LEFT JOIN legacy_op_groups g ON g.id=o.group_id AND g.unit_id=o.unit_id
            LEFT JOIN master_kelas c ON c.id=g.master_kelas_id AND c.unit_id=o.unit_id
            WHERE o.unit_id=? AND o.student_id IS NULL AND b.state='completed'
            AND (?=0 OR g.master_kelas_id=?) AND (?=0 OR o.id=?) $accountMatch";
        if ($isShortSearch) $params[] = $pattern;
        array_push($params,$unit,$classId,$classId,$ownerId,$ownerId);
        if ($term !== '') array_push($params,...array_fill(0,5,$pattern));
    }
    if (!$queries) return [];
    // Resolve graduation only for the shortlist, after sorting and applying the limit.
    $exact = $term === '' ? '0' : "(identity=? OR COALESCE(diknas,'')=?)";
    $rank = $term === '' && !$classId ? '(id=0), ' : 'identity_match DESC, name_match DESC, ';
    $order = $rank.'name,id,owner_id';
    if ($term !== '') array_unshift($params,$term,$term);
    return hp_rows($db, "WITH shortlist AS (
        SELECT recipients.*,$exact identity_match FROM (".implode(' UNION ALL ',$queries).") recipients
        ORDER BY $order LIMIT 20
    )
    SELECT r.id,r.owner_id,r.identity,r.diknas,r.name,r.KELAS,r.tingkat,r.kode_rombel,r.jenis,r.nama_custom,
        r.legacy_kind,r.is_placeholder,r.spp,r.komite,r.master_kelas_id,
        CASE WHEN r.id>0 THEN (
            SELECT MAX(t.label) FROM siswa_tahun_ajaran p JOIN tahun_ajaran t ON t.id=p.tahun_ajaran_id AND t.unit_id=p.unit_id
            WHERE p.no_induk=r.identity AND p.unit_id=r.unit_id AND p.status='lulus'
        ) END graduation_year
    FROM shortlist r ORDER BY $order",$params);
}
