<?php

require_once __DIR__.'/du_psb.php';

const LEGACY_ALUMNI_DU_PSB_AUDIT = 'alumni_du_psb';

function legacy_alumni_du_psb_grade(int $unit, ?string $placement, array $recap, array $receipts): ?int {
    [$first,$last] = unit_level_bounds($unit);
    $valid = static function (array $grades) use ($first,$last): array {
        $known = [];
        foreach ($grades as $value) {
            $value = trim((string)$value);
            if (preg_match('/^[0-9]{1,2}$/D',$value) && (int)$value >= $first && (int)$value <= $last) {
                $known[(int)$value] = true;
            }
        }
        return array_keys($known);
    };
    $recap = $valid($recap);
    $receipts = $valid($receipts);
    $known = $recap === [$first] && $receipts === [$first]
        ? [$first] : array_unique(array_merge($valid([$placement]),$recap,$receipts));
    return count($known) === 1 && du_psb_initial_grade($unit,(int)reset($known)) ? (int)reset($known) : null;
}

function legacy_alumni_du_psb_rows_sql(): string {
    $type = LEGACY_ALUMNI_DU_PSB_AUDIT;
    $year = "JSON_UNQUOTE(JSON_EXTRACT(a.after_data,'$.year'))";
    $grade = "JSON_UNQUOTE(JSON_EXTRACT(a.after_data,'$.grade'))";
    return "SELECT a.id,a.unit_id,o.student_id,o.id owner_id,s.NO_INDUK,s.NAMA,s.NO_induk_diknas,
        $year AS year_label,$grade AS grade
        FROM legacy_op_audit a
        JOIN legacy_op_owners o ON o.unit_id=a.unit_id AND o.id=a.entity_id
        JOIN legacy_full_batches b ON b.unit_id=o.unit_id AND b.id=o.batch_id AND b.state='completed'
        JOIN siswa s ON s.unit_id=o.unit_id AND s.id=o.student_id
        WHERE a.entity_type='$type'
        AND NOT EXISTS (SELECT 1 FROM tagihan_daftar_ulang t WHERE t.unit_id=a.unit_id
            AND t.no_induk=s.NO_INDUK AND t.tahun_ajaran_snapshot=$year)";
}
