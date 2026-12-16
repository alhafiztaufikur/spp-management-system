<?php
function intake_billing_ready(mysqli $db, bool $refresh = false): bool {
    static $ready = [];
    $key = $db->thread_id;
    if ($refresh || !isset($ready[$key])) {
        $ready[$key] = $db->query("SELECT 1 FROM information_schema.VIEWS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='intake_billing_settings'")->num_rows === 1;
    }
    return $ready[$key];
}

function intake_billing_install(mysqli $db): int {
    if (PHP_SAPI !== 'cli') throw new LogicException('Gunakan installer CLI.');
    if (intake_billing_ready($db)) return 0;
    $db->query("CREATE TABLE IF NOT EXISTS intake_billing_settings_data (
        unit_id TINYINT UNSIGNED NOT NULL,
        student_id INT NOT NULL,
        academic_year CHAR(9) NOT NULL,
        source_class_id INT NOT NULL,
        admission_kind ENUM('psb','transfer') NOT NULL,
        start_month CHAR(2) NOT NULL,
        PRIMARY KEY (unit_id, student_id, academic_year),
        KEY idx_intake_billing_year (unit_id, academic_year, admission_kind),
        FOREIGN KEY (unit_id, student_id) REFERENCES siswa_data(unit_id,id) ON DELETE CASCADE,
        CHECK (start_month IN ('07','08','09','10','11','12','01','02','03','04','05','06'))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $db->query('CREATE OR REPLACE VIEW intake_billing_settings AS SELECT * FROM intake_billing_settings_data
        WHERE current_unit_id()=0 OR unit_id=current_unit_id() WITH CASCADED CHECK OPTION');
    intake_billing_ready($db, true);
    return 1;
}

function intake_billing_setting(mysqli $db, int $studentId, string $year, bool $lock = false): ?array {
    if (!intake_billing_ready($db)) return null;
    return hp_one($db, 'SELECT * FROM intake_billing_settings WHERE student_id=? AND academic_year=?'
        .($lock ? ' FOR UPDATE' : ''), [$studentId, $year]);
}

function intake_billing_year_settings(mysqli $db, string $year, ?int $studentId = null): array {
    if (!intake_billing_ready($db)) return [];
    $args = $studentId === null ? [$year] : [$year, $studentId];
    $rows = hp_rows($db, 'SELECT i.*, s.NO_INDUK FROM intake_billing_settings i
        JOIN siswa s ON s.unit_id=i.unit_id AND s.id=i.student_id WHERE i.academic_year=?'
        .($studentId === null ? '' : ' AND i.student_id=?'), $args);
    return array_column($rows, null, 'student_id');
}

function intake_billing_student_settings(mysqli $db, string $nis): array {
    if (!intake_billing_ready($db)) return [];
    return hp_rows($db, 'SELECT i.* FROM intake_billing_settings i
        JOIN siswa s ON s.id=i.student_id AND s.unit_id=i.unit_id
        WHERE s.NO_INDUK=? ORDER BY i.academic_year', [$nis]);
}

function intake_billing_published(mysqli $db, string $nis, string $year): bool {
    return hp_one($db, 'SELECT 1 FROM tagihan_spp t JOIN tahun_ajaran y
        ON y.id=t.tahun_ajaran_id AND y.unit_id=t.unit_id
        WHERE t.no_induk=? AND y.label=? LIMIT 1', [$nis, $year]) !== null;
}

function intake_billing_psb_start(mysqli $db, ?array $plan): ?string {
    if (!$plan) return null;
    return hp_one($db, 'SELECT bulan FROM tagihan_spp WHERE rencana_masuk_id=?
        ORDER BY tahun,bulan LIMIT 1', [$plan['id']])['bulan'] ?? null;
}

function intake_billing_before_month(string $month, string $start): bool {
    return ((int)$month+5)%12 < ((int)$start+5)%12;
}

/** The caller locks the student and owns the transaction. */
function intake_billing_save(mysqli $db, int $studentId, string $nis, string $year, string $kind, int $sourceClass, string $month): bool {
    if (!intake_billing_ready($db)) throw new DomainException('Skema awal tagihan siswa belum dipasang.');
    $year = du_normalize_academic_year($year);
    if (!in_array($month, array_column(spp_academic_periods($year), 'bulan'), true)) {
        throw new DomainException('Bulan mulai tagihan SPP dan Komite tidak valid.');
    }
    $old = intake_billing_setting($db, $studentId, $year, true);
    if ($old && $old['start_month'] === $month && $old['admission_kind'] === $kind) return false;
    if (intake_billing_published($db, $nis, $year)) {
        throw new DomainException('Tagihan sudah diterbitkan. Gunakan koreksi tagihan untuk mengubah periode yang sudah terbit.');
    }
    lf_query($db, 'INSERT INTO intake_billing_settings(unit_id,student_id,academic_year,source_class_id,admission_kind,start_month)
        VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
        source_class_id=VALUES(source_class_id),admission_kind=VALUES(admission_kind),start_month=VALUES(start_month)',
        [unit_active_id(),$studentId,$year,$sourceClass,$kind,$month]);
    spp_write_audit($db, null, $nis, 'ubah_mulai_tagihan_masuk', $old,
        ['tahun_ajaran'=>$year,'jenis'=>$kind,'kelas_asal_id'=>$sourceClass,'mulai'=>$month], 1);
    return true;
}

function intake_billing_transfer(mysqli $db, string $nis, string $year): bool {
    if (!intake_billing_ready($db)) return false;
    return hp_one($db, "SELECT 1 FROM intake_billing_settings i
        JOIN siswa s ON s.id=i.student_id AND s.unit_id=i.unit_id
        WHERE s.NO_INDUK=? AND i.academic_year=? AND i.admission_kind='transfer' LIMIT 1", [$nis,$year]) !== null;
}
