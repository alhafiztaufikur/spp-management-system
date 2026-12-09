<?php
require_once __DIR__.'/http_form_scope.php';
spp_test_assert_database_target();
require_once __DIR__.'/../koneksi.php';
spp_test_assert_database_target($koneksi);
require_once __DIR__.'/../includes/kelas.php';

function rollover_expect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$year = du_current_academic_year();
$previous = class_previous_academic_year_label($year);
foreach ([1, 2, 3] as $unit) {
    $_SESSION['active_unit_id'] = $unit;
    unit_set_context($koneksi, $unit);
    [, $grade] = unit_level_bounds();
    $koneksi->begin_transaction();
    try {
        $yearId = class_ensure_academic_year($koneksi, $year);
        $previousId = class_ensure_academic_year($koneksi, $previous);
        lf_query($koneksi, "UPDATE tahun_ajaran SET status='published' WHERE id IN (?,?)", [$previousId, $yearId]);
        lf_query($koneksi, 'INSERT INTO Daftar_ulang(tahun_ajaran_id,th_ajaran,kelas,Jumlah) VALUES(?,?,?,650000)
            ON DUPLICATE KEY UPDATE Jumlah=VALUES(Jumlah)', [$yearId, $year, (string)$grade]);
        $classes = array_column(hp_rows($koneksi, "SELECT tingkat, MIN(id) id FROM master_kelas
            WHERE tingkat IN (?,?) AND jenis='reguler' AND is_active=1 AND is_placeholder=0 GROUP BY tingkat",
            [$grade - 1, $grade]), 'id', 'tingkat');
        rollover_expect(count($classes) === 2, 'Expected two academic grades');

        foreach (['mirror', 'explicit', 'existing'] as $scenario) {
            $nis = (string)random_int(9700000000, 9799999999);
            lf_query($koneksi, "INSERT INTO siswa(NO_INDUK,NAMA,KELAS,master_kelas_id,DAFTAR_ULANG,potong_du,tot_du,is_active)
                VALUES(?,'QA DU Rollover',?,?,500000,100000,400000,1)", [$nis, (string)$grade, $classes[$grade]]);
            $placementIds = [];
            foreach ([$previousId => $grade - 1, $yearId => $grade] as $id => $level) {
                lf_query($koneksi, 'INSERT INTO siswa_tahun_ajaran
                    (tahun_ajaran_id,no_induk,kelas,master_kelas_id,kelas_rombel_snapshot,status) VALUES(?,?,?,?,?,?)',
                    [$id, $nis, (string)$level, $classes[$level], $level.'A', $id === $yearId ? 'aktif' : 'pindah']);
                $placementIds[$id] = (int)$koneksi->insert_id;
            }
            lf_query($koneksi, 'INSERT INTO tagihan_daftar_ulang
                (tahun_ajaran_id,penempatan_id,no_induk,kelas_snapshot,tahun_ajaran_snapshot,nominal_awal,nominal_tagihan)
                VALUES(?,?,?,?,?,500000,400000)', [$previousId, $placementIds[$previousId], $nis, (string)($grade - 1), $previous]);
            $oldBillId = (int)$koneksi->insert_id;

            if ($scenario === 'explicit') {
                du_write_audit($koneksi, $yearId, null, 'tetapkan_du_siswa', null,
                    ['no_induk'=>$nis, 'nominal_awal'=>500000, 'potongan'=>100000]);
            }
            if ($scenario === 'existing') {
                lf_query($koneksi, 'INSERT INTO tagihan_daftar_ulang
                    (tahun_ajaran_id,penempatan_id,no_induk,kelas_snapshot,tahun_ajaran_snapshot,nominal_awal,nominal_tagihan)
                    VALUES(?,?,?,?,?,640000,630000)', [$yearId, $placementIds[$yearId], $nis, (string)$grade, $year]);
                $billId = (int)$koneksi->insert_id;
                du_reconcile_current_student_override($koneksi, $nis);
                $expected = 630000.0;
            } else {
                $billId = du_create_bill_for_placement($koneksi, $placementIds[$yearId]);
                rollover_expect($billId !== null, 'Current bill was issued');
                rollover_expect(du_create_bill_for_placement($koneksi, $placementIds[$yearId]) === $billId, 'Replay preserves current bill');
                $expected = $scenario === 'explicit' ? 400000.0 : 650000.0;
            }

            $oldBill = hp_one($koneksi, 'SELECT nominal_tagihan FROM tagihan_daftar_ulang WHERE id=?', [$oldBillId]);
            $bill = hp_one($koneksi, 'SELECT nominal_tagihan FROM tagihan_daftar_ulang WHERE id=?', [$billId]);
            $student = hp_one($koneksi, 'SELECT tot_du FROM siswa WHERE NO_INDUK=?', [$nis]);
            rollover_expect((float)$oldBill['nominal_tagihan'] === 400000.0, 'Prior bill preserved');
            rollover_expect((float)$bill['nominal_tagihan'] === $expected, 'Current obligation uses the expected basis for '.$scenario);
            rollover_expect((float)$student['tot_du'] === $expected, 'Student summary uses the current bill');
        }
        echo "PASS unit $unit: prior DU, new class tariff, explicit override, and existing bill.\n";
    } finally {
        $koneksi->rollback();
    }
}
