<?php
require_once __DIR__.'/kelas.php';
require_once __DIR__.'/student_class_transition.php';
require_once __DIR__.'/student_out.php';

/** Legacy activation could store PSB as a nonacademic placement for the selected year. */
function psb_placement_legacy_row(mysqli $db, string $nis, string $year, int $unit): ?array {
    $legacyPlacement = null;
    $placements = hp_rows($db, "SELECT p.*, y.label AS academic_year, y.status AS year_status
        FROM siswa_tahun_ajaran p JOIN tahun_ajaran y ON y.id=p.tahun_ajaran_id AND y.unit_id=p.unit_id
        WHERE p.unit_id=? AND p.no_induk=? AND (p.status IN ('aktif','lulus') OR y.label=?) FOR UPDATE", [$unit,$nis,$year]);
    foreach ($placements as $placement) {
        $isPsb = in_array((string)$placement['kelas'], ['0','PSB'], true);
        if ($placement['status'] === 'lulus' || ($placement['status'] === 'aktif' && !$isPsb)) {
            throw new RuntimeException('Siswa sudah memiliki penempatan akademik aktif atau riwayat kelulusan. Periksa riwayat kelas sebelum penempatan PSB.');
        }
        if (!$isPsb || $placement['status'] === 'dibatalkan') continue;
        if ($placement['academic_year'] > $year) {
            throw new RuntimeException('Penempatan PSB tercatat untuk TA '.$placement['academic_year'].'.');
        }
        if ($placement['academic_year'] === $year) $legacyPlacement = $placement;
    }
    if ($legacyPlacement && ($legacyPlacement['year_status'] === 'closed' || hp_one($db,
        'SELECT 1 WHERE EXISTS(SELECT 1 FROM tagihan_spp WHERE penempatan_id=?)
            OR EXISTS(SELECT 1 FROM tagihan_komite WHERE penempatan_id=?)
            OR EXISTS(SELECT 1 FROM tagihan_daftar_ulang WHERE penempatan_id=?)',
        array_fill(0, 3, $legacyPlacement['id'])))) {
        throw new RuntimeException('Penempatan PSB sudah memiliki tagihan atau berada di tahun yang ditutup. Periksa riwayat sebelum memindahkan siswa.');
    }
    return $legacyPlacement;
}

function psb_restore_corrected_komite(mysqli $db, array $student, int $placementId, string $rombel): array {
    $correction = hp_one($db, "SELECT before_data FROM siswa_audit_log
        WHERE siswa_id=? AND aksi='update'
          AND JSON_UNQUOTE(JSON_EXTRACT(after_data,'$.action'))='koreksi_pendaftaran_psb'
          AND JSON_CONTAINS(JSON_EXTRACT(after_data,'$.cancelled_placement_ids'), CAST(? AS JSON))
        ORDER BY id DESC LIMIT 1", [(int)$student['id'], $placementId]);
    $before = json_decode($correction['before_data'] ?? '{}', true);
    $restored = [];
    foreach ($before['bills']['tagihan_komite'] ?? [] as $previous) {
        if ((int)$previous['penempatan_id'] !== $placementId || $previous['status'] !== 'open') continue;
        $bill = hp_one($db, "SELECT * FROM tagihan_komite WHERE id=? AND penempatan_id=? AND status='cancelled' FOR UPDATE",
            [$previous['id'], $placementId]);
        if (!$bill || !empty($bill['out_period_id'])
            || sout_period_blocked($db, $student['NO_INDUK'], 'komite', $bill['tahun'].'-'.$bill['bulan'])
            || sout_has_credit($db, 'komite', $bill)) continue;
        lf_query($db, "UPDATE tagihan_komite SET status='open', kelas_rombel_snapshot=?, nominal_tagihan=? WHERE id=?",
            [$rombel, $student['POMG'], $bill['id']]);
        $restored[] = (int)$bill['id'];
    }
    return $restored;
}

/** Initial admission uses the same billing/snapshot helpers as Data Siswa. */
function psb_placement_apply(mysqli $db, string $nis, int $targetId, string $year, array $actor): array {
    $student = promotion_lock_student($db, $nis);
    if (!in_array((string)$student['KELAS'], ['0','PSB'], true)) {
        throw new RuntimeException('Siswa sudah ditempatkan atau bukan siswa PSB. Muat ulang daftar.');
    }
    if ($student['master_kelas_id'] !== null) {
        $source = class_find($db, (int)$student['master_kelas_id'], false, true);
        if (!$source || class_kind($source) !== 'psb') throw new RuntimeException('Rombel asal siswa tidak sesuai PSB.');
    }
    [$first] = unit_level_bounds();
    $target = class_find($db, $targetId, true, true);
    if (!$target || (int)$target['is_placeholder'] || (int)$target['tingkat'] !== $first) {
        throw new RuntimeException('Pilih rombel aktif pada kelas '.$first.' di unit ini.');
    }
    $unit = unit_active_id();
    $legacyPlacement = psb_placement_legacy_row($db, $nis, $year, $unit);
    if ($legacyPlacement) {
        lf_query($db, 'UPDATE siswa_tahun_ajaran SET kelas=?, master_kelas_id=?, kelas_rombel_snapshot=? WHERE id=?',
            [(string)$first, $targetId, $target['label'], $legacyPlacement['id']]);
    }
    student_restore_regular_membership($db,$student,$target);

    $restore=$db->prepare("SELECT p.id FROM siswa_tahun_ajaran p JOIN tahun_ajaran y ON y.id=p.tahun_ajaran_id AND y.unit_id=p.unit_id WHERE p.no_induk=? AND y.label=? AND p.status='dibatalkan' FOR UPDATE");$restore->bind_param('ss',$nis,$year);$restore->execute();$restoreId=(int)($restore->get_result()->fetch_row()[0]??0);$restore->close();
    if($restoreId){$label=class_label($target);$level=(string)$first;$restore=$db->prepare("UPDATE siswa_tahun_ajaran SET kelas=?,master_kelas_id=?,kelas_rombel_snapshot=?,status='aktif',spp_covered_by_psb=0 WHERE id=?");$restore->bind_param('sisi',$level,$targetId,$label,$restoreId);$restore->execute();$restore->close();}
    class_ensure_academic_year($db, $year);
    $level = (string)$first;
    $rate = spp_current_effective_rate($db, $level, (float)$student['potongan_spp_nominal'], $year, $nis);
    $spp = $rate['year'] !== 'Belum disiapkan' ? (float)$rate['net'] : (float)$student['SPP_PERBULAN'];
    $update = $db->prepare('UPDATE siswa SET KELAS=?,master_kelas_id=?,SPP_PERBULAN=? WHERE id=? AND unit_id=?');
    $id = (int)$student['id'];
    $update->bind_param('sidii', $level, $targetId, $spp, $id, $unit); $update->execute(); $update->close();
    $sync = null;
    $start = intake_billing_setting($db,$id,$year)['start_month']??null;
    $placement = class_sync_student_current_year($db, $nis, $targetId, $spp, (float)$student['POMG'], true, $sync, $start);
    if (!$placement) throw new RuntimeException('Penempatan tahun berjalan tidak berhasil disimpan.');
    spp_sync_student_discount($db, $nis, (float)$student['potongan_spp_nominal'], $placement);
    $restoredKomite = $restoreId ? psb_restore_corrected_komite($db, $student, $restoreId, $target['label']) : [];
    du_create_bill_for_placement($db, $placement, false);
    $duSync = du_reconcile_current_student_override($db, $nis);
    $after = promotion_lock_student($db, $nis);
    if ($legacyPlacement) $student['_penempatan_psb_legacy'] = $legacyPlacement;
    $beforeJson = json_encode($student, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $after['_psb_placement'] = ['tahun_ajaran'=>$year,'rombel'=>$target['label'],'penempatan_id'=>$placement,
        'tariff_sync'=>$sync,'du_sync'=>$duSync,'komite_dipulihkan'=>$restoredKomite];
    $afterJson = json_encode($after, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $audit = $db->prepare("INSERT INTO siswa_audit_log(siswa_id,no_induk_snapshot,aksi,before_data,after_data,admin_id,admin_name) VALUES(?,?,'update',?,?,?,?)");
    $audit->bind_param('isssis', $id, $nis, $beforeJson, $afterJson, $actor['id'], $actor['nama']); $audit->execute(); $audit->close();
    return ['student'=>$student['NAMA'],'no_induk'=>$nis,'action'=>'penempatan_psb','target'=>$target['label'],'target_year'=>$year,'target_placement_id'=>$placement];
}

/** Caller owns transaction; actor, students, then classes are locked in stable order. */
function psb_placement_batch(mysqli $db, array $selected, array $targets, string $year): array {
    if (du_normalize_academic_year($year) !== du_current_academic_year()) throw new RuntimeException('Tahun penempatan sudah berubah. Muat ulang halaman.');
    $actor = promotion_actor_lock($db);
    foreach ($selected as $nis) if ((!is_string($nis) && !is_int($nis)) || (string)$nis === '') throw new RuntimeException('Pilihan siswa tidak valid.');
    $selected = array_values(array_unique(array_map('strval', $selected)));
    if (!$selected) throw new RuntimeException('Pilih minimal satu siswa PSB.');
    $unit = unit_active_id();
    $lock = $db->prepare('SELECT NO_INDUK,NAMA FROM siswa WHERE unit_id=? AND NO_INDUK IN ('.implode(',',array_fill(0,count($selected),'?')).') ORDER BY id FOR UPDATE');
    $args = array_merge([$unit], $selected); $lock->bind_param('i'.str_repeat('s',count($selected)), ...$args); $lock->execute();
    $rows = $lock->get_result()->fetch_all(MYSQLI_ASSOC); $lock->close();
    $order = array_column($rows, 'NO_INDUK'); $names = array_column($rows, 'NAMA', 'NO_INDUK');
    foreach ($selected as $nis) if (!in_array($nis, $order, true)) $order[] = $nis;
    $targetIds = [];
    foreach ($selected as $nis) if (isset($targets[$nis]) && is_scalar($targets[$nis]) && ctype_digit((string)$targets[$nis])) $targetIds[] = (int)$targets[$nis];
    sort($targetIds, SORT_NUMERIC);
    foreach (array_unique($targetIds) as $targetId) if ($targetId > 0) class_find($db, $targetId, false, true);
    $success = []; $fail = [];
    foreach ($order as $nis) {
        $db->query('SAVEPOINT psb_student');
        try {
            if (!isset($targets[$nis]) || !is_scalar($targets[$nis]) || !ctype_digit((string)$targets[$nis]) || (int)$targets[$nis] <= 0) throw new RuntimeException('Pilih rombel tujuan untuk siswa ini.');
            $success[] = psb_placement_apply($db, $nis, (int)$targets[$nis], $year, $actor);
            $db->query('RELEASE SAVEPOINT psb_student');
        } catch (mysqli_sql_exception $error) {
            if (in_array($error->getCode(), [1205,1213], true)) throw $error;
            $db->query('ROLLBACK TO SAVEPOINT psb_student'); $db->query('RELEASE SAVEPOINT psb_student');
            $fail[] = ['no_induk'=>$nis,'student'=>$names[$nis]??$nis,'reason'=>'Relasi siswa berubah; penempatan dibatalkan.'];
        } catch (Throwable $error) {
            $db->query('ROLLBACK TO SAVEPOINT psb_student'); $db->query('RELEASE SAVEPOINT psb_student');
            $fail[] = ['no_induk'=>$nis,'student'=>$names[$nis]??$nis,'reason'=>$error->getMessage()];
        }
    }
    return ['action'=>'penempatan_psb','target_year'=>$year,'attempted'=>count($selected),'successes'=>$success,'failures'=>$fail];
}

function psb_placement_run(mysqli $db, array $selected, array $targets, string $year): array {
    for ($attempt=0; $attempt<3; $attempt++) {
        $db->begin_transaction();
        try { $result = psb_placement_batch($db, $selected, $targets, $year); $db->commit(); return $result; }
        catch (Throwable $error) {
            $db->rollback();
            if ($error instanceof mysqli_sql_exception && in_array($error->getCode(), [1205,1213], true)) {
                if ($attempt<2) { usleep(100000*($attempt+1)); continue; }
                throw new RuntimeException('Penempatan bersamaan belum selesai. Muat ulang halaman dan coba lagi.');
            }
            throw $error;
        }
    }
    throw new RuntimeException('Penempatan tidak dapat diselesaikan.');
}
