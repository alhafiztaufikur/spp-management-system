<?php
require_once __DIR__.'/legacy_billing.php';
require_once __DIR__.'/du_psb.php';
require_once __DIR__.'/du_advance.php';
require_once __DIR__.'/intake_billing.php';

const DU_CANCEL_REASON_MOVE_TO_PSB = 'Koreksi pendaftaran awal PSB: pindah ke rombel PSB';

function du_academic_year_label(int $month, int $year): string {
    if ($month < 1 || $month > 12 || $year < 2000 || $year > 2200) {
        throw new RuntimeException('Periode pembayaran tidak valid untuk menentukan tahun ajaran.');
    }
    $start = $month >= 7 ? $year : $year - 1;
    return $start . '/' . ($start + 1);
}

function du_normalize_academic_year(string $value): string {
    $value = trim($value);
    if (!preg_match('/^(\d{4})\/(\d{4})$/', $value, $match) || (int)$match[2] !== (int)$match[1] + 1) {
        throw new RuntimeException('Tahun ajaran harus berformat YYYY/YYYY dan berurutan, contoh 2026/2027.');
    }
    return $value;
}

function du_year_dates(string $label): array {
    $label = du_normalize_academic_year($label);
    $start = (int)substr($label, 0, 4);
    return [$start . '-07-01', ($start + 1) . '-06-30'];
}

function du_current_academic_year(): string {
    // Simulasi pergantian tahun hanya untuk tes HTTP pada database disposable.
    $testYear = (string)($_SERVER['HTTP_X_SPP_TEST_CURRENT_YEAR'] ?? '');
    $testDatabase = (string)(getenv('SPP_DB_NAME') ?: '');
    if ($testYear !== '' && getenv('SPP_TEST_ALLOW_MUTATION') === '1'
        && preg_match('/^db_spp_audit_[a-z0-9_]+$/', $testDatabase)) {
        return du_normalize_academic_year($testYear);
    }
    return du_academic_year_label((int)date('n'), (int)date('Y'));
}

class DaftarUlangSelectionException extends RuntimeException {
    public function __construct(public string $reason, string $message) {
        parent::__construct($message);
    }
}

/**
 * Mengambil satu tagihan berdasarkan identitas permanennya. Pembayaran tertentu
 * dapat dikecualikan agar saldo saat edit dihitung seolah pembayaran lama sudah
 * dikembalikan ke tagihan asal.
 */
function du_find_bill_by_id(mysqli $db, int $billId, int $excludePaymentId = 0, bool $forUpdate = false): ?array {
    if ($billId <= 0) return null;

    $origin=du_advance_schema_ready($db)?'tdu.penempatan_asal_id':'NULL';
    $sql = "SELECT tdu.id,tdu.unit_id,tdu.no_induk,tdu.kelas_snapshot AS kelas,$origin AS penempatan_asal_id,
                   tdu.tahun_ajaran_snapshot AS tahun_ajaran,
                   tdu.nominal_awal,tdu.nominal_tagihan,tdu.status,
                   ta.id AS tahun_ajaran_id,ta.status AS tahun_status,
                   sta.id AS penempatan_id,sta.status AS penempatan_status
            FROM tagihan_daftar_ulang tdu
            JOIN tahun_ajaran ta ON ta.id=tdu.tahun_ajaran_id
            LEFT JOIN siswa_tahun_ajaran sta ON sta.id=tdu.penempatan_id AND sta.unit_id=tdu.unit_id
            WHERE tdu.id=? LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '');
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $billId);
    $stmt->execute();
    $bill = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$bill) return null;

    if ($forUpdate) {
        // Current read mencegah dua kasir memakai snapshot saldo yang sama.
        $stmt = $db->prepare('SELECT jumlah FROM bayar_du WHERE tagihan_daftar_ulang_id=? AND (bayar_id IS NULL OR bayar_id<>?) FOR UPDATE');
        $stmt->bind_param('ii', $billId, $excludePaymentId);
        $stmt->execute();
        $bill['terbayar'] = 0.0;
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $payment) $bill['terbayar'] += (float)$payment['jumlah'];
    } else {
        $stmt = $db->prepare('SELECT COALESCE(SUM(jumlah),0) AS terbayar FROM bayar_du WHERE tagihan_daftar_ulang_id=? AND (bayar_id IS NULL OR bayar_id<>?)');
        $stmt->bind_param('ii', $billId, $excludePaymentId);
        $stmt->execute();
        $bill['terbayar'] = (float)$stmt->get_result()->fetch_assoc()['terbayar'];
    }
    $stmt->close();
    $bill['legacy_paid']=lb_du_bill_credit($db,(string)$bill['no_induk'],(string)$bill['tahun_ajaran']);
    $bill['terbayar']+=$bill['legacy_paid'];$bill['billing_rule_version']=LB_RULE_VERSION;
    $bill['tariff_basis']=!empty($bill['penempatan_asal_id'])?'system':($bill['legacy_paid']>0?'legacy_snapshot':(lb_du_override($db,(string)$bill['no_induk'],(string)$bill['tahun_ajaran'])?'system':(lb_student($db,(string)$bill['no_induk'])?'legacy':'system')));
    $bill['nominal_awal'] = (float)$bill['nominal_awal'];
    $bill['nominal_tagihan'] = (float)$bill['nominal_tagihan'];
    $bill['sisa'] = max(0, $bill['nominal_tagihan'] - $bill['terbayar']);
    return $bill;
}

function du_require_selectable_bill(
    mysqli $db,
    int $billId,
    string $noInduk,
    int $excludePaymentId = 0,
    bool $forUpdate = false
): array {
    if ($billId <= 0) {
        throw new DaftarUlangSelectionException('missing', 'Pilih tagihan Daftar Ulang yang akan dibayar.');
    }
    $bill = du_find_bill_by_id($db, $billId, $excludePaymentId, $forUpdate);
    if (!$bill) {
        throw new DaftarUlangSelectionException('not_found', 'Tagihan Daftar Ulang tidak ditemukan. Muat ulang halaman dan pilih tagihan lagi.');
    }
    if ((string)$bill['no_induk'] !== $noInduk) {
        throw new DaftarUlangSelectionException('wrong_student', 'Tagihan Daftar Ulang tidak cocok dengan siswa yang dipilih. Pilih tagihan siswa ini.');
    }
    if ($bill['status'] !== 'open') {
        throw new DaftarUlangSelectionException('cancelled', 'Tagihan Daftar Ulang TA ' . $bill['tahun_ajaran'] . ' sudah dibatalkan. Pilih tagihan lain yang masih terbuka.');
    }
    if (strcmp((string)$bill['tahun_ajaran'],du_next_year())>0||($bill['tahun_ajaran']>du_current_academic_year()&&$bill['tahun_status']==='draft'))throw new DaftarUlangSelectionException('future','Tagihan DU belum diterbitkan untuk tahun yang dapat dibayar.');
    if(!du_bill_relation_valid($db,$bill))throw new DaftarUlangSelectionException('conflict','Relasi atau kelas tagihan DU perlu diperiksa sebelum pembayaran.');
    if ($bill['sisa'] <= .001) {
        throw new DaftarUlangSelectionException('settled', 'Daftar Ulang TA ' . $bill['tahun_ajaran'] . ' sudah lunas. Pilih tagihan lain yang masih bersisa.');
    }
    return $bill;
}

/** Snapshot browser hanya mendeteksi halaman usang; batas pembayaran tetap dari database. */
function du_assert_bill_snapshot(array $bill, $expectedTotal, $expectedPaid): void {
    if ($expectedTotal === null && $expectedPaid === null) return;
    if (!is_scalar($expectedTotal) || !is_scalar($expectedPaid)
        || !is_numeric((string)$expectedTotal) || !is_numeric((string)$expectedPaid)
        || abs((float)$expectedTotal - (float)$bill['nominal_tagihan']) > .001
        || abs((float)$expectedPaid - (float)$bill['terbayar']) > .001) {
        throw new DaftarUlangSelectionException('changed', 'Saldo Daftar Ulang berubah sejak halaman dibuka. Periksa sisa yang sekarang tampil, lalu sesuaikan nominal pembayaran.');
    }
}

function du_assert_payment_amount(array $bill, float $amount): void {
    if ($amount <= .001) return;
    $total = (float)$bill['nominal_tagihan'];
    $paid = (float)$bill['terbayar'];
    if ($paid > $total + .001) {
        throw new DaftarUlangSelectionException('overpaid', 'Pembayaran Daftar Ulang sebelumnya sudah melebihi tagihan. Minta admin memeriksa riwayat transaksi siswa ini.');
    }
    $remaining = max(0, $total - $paid);
    if ($amount > $remaining + .001) {
        throw new DaftarUlangSelectionException('over_limit', 'Sisa Daftar Ulang Rp ' . number_format($remaining, 0, ',', '.')
            . ', tetapi yang diisi Rp ' . number_format($amount, 0, ',', '.') . '. Kurangi nominalnya sebelum menyimpan.');
    }
}

/** @return array<string,array<int,array<string,mixed>>> */
function du_selectable_bills_payload(
    mysqli $db,
    int $excludePaymentId = 0,
    int $alwaysIncludeBillId = 0,
    string|array|null $noInduk = null
): array {
    $current = du_current_academic_year();
    $numbers = $noInduk === null ? null : (array)$noInduk;
    if ($numbers === []) return [];
    $filter = $numbers === null ? '' : ' AND tdu.no_induk IN ('.implode(',', array_fill(0, count($numbers), '?')).')';
    $rows = hp_rows($db,"SELECT tdu.id,tdu.no_induk,tdu.kelas_snapshot,tdu.tahun_ajaran_snapshot,
            tdu.nominal_tagihan,tdu.status,ta.status AS tahun_status,
            COALESCE(SUM(CASE WHEN bd.bayar_id IS NULL OR bd.bayar_id<>? THEN bd.jumlah ELSE 0 END),0) AS terbayar
        FROM tagihan_daftar_ulang tdu
        JOIN tahun_ajaran ta ON ta.id=tdu.tahun_ajaran_id AND ta.unit_id=tdu.unit_id
        LEFT JOIN bayar_du bd ON bd.tagihan_daftar_ulang_id=tdu.id AND bd.unit_id=tdu.unit_id
        WHERE tdu.status='open' AND tdu.tahun_ajaran_snapshot<=? AND (tdu.tahun_ajaran_snapshot<=? OR ta.status IN ('published','closed')) $filter
        GROUP BY tdu.id,tdu.no_induk,tdu.kelas_snapshot,tdu.tahun_ajaran_snapshot,
                 tdu.nominal_tagihan,tdu.status,ta.status
        ORDER BY tdu.tahun_ajaran_snapshot,tdu.id", [$excludePaymentId, du_next_year(), $current, ...($numbers ?? [])]);
    $payload = [];
    foreach ($rows as $bill) {
        $total = (float)$bill['nominal_tagihan'];
        // The issued bill already anchors Legacy credit to this student and year.
        $paid = (float)$bill['terbayar'] + lb_du_credit($db, (string)$bill['no_induk'], (string)$bill['tahun_ajaran_snapshot']);
        $remaining = max(0, $total - $paid);
        $isCurrent = (string)$bill['tahun_ajaran_snapshot'] === $current;
        $isFuture=(string)$bill['tahun_ajaran_snapshot']>$current;
        if (!$isCurrent && !$isFuture && $remaining <= .001 && (int)$bill['id'] !== $alwaysIncludeBillId) continue;
        $payload[(string)$bill['no_induk']][] = [
            'id' => (int)$bill['id'],
            'tahun_ajaran' => (string)$bill['tahun_ajaran_snapshot'],
            'kelas' => (string)$bill['kelas_snapshot'],
            'total' => $total,
            'terbayar' => $paid,
            'sisa' => $remaining,
            'status' => (string)$bill['status'],
            'is_current' => $isCurrent,
            'is_future' => $isFuture,
            'is_arrear' => (string)$bill['tahun_ajaran_snapshot']<$current && $remaining > .001,
        ];
    }
    return $payload;
}

function du_find_bill(mysqli $db, string $noInduk, int $month, int $year, bool $forUpdate = false): ?array {
    $label = du_academic_year_label($month, $year);
    $sql = "
        SELECT tdu.id, tdu.no_induk, tdu.kelas_snapshot AS kelas,
               tdu.tahun_ajaran_snapshot AS tahun_ajaran,
               tdu.nominal_awal, tdu.nominal_tagihan, tdu.status,
               ta.id AS tahun_ajaran_id, ta.status AS tahun_status,
               sta.id AS penempatan_id, sta.status AS penempatan_status,
               COALESCE(SUM(CASE WHEN bd.id IS NOT NULL THEN bd.jumlah ELSE 0 END), 0) AS terbayar
        FROM tagihan_daftar_ulang tdu
        JOIN tahun_ajaran ta ON ta.id = tdu.tahun_ajaran_id
        LEFT JOIN siswa_tahun_ajaran sta ON sta.id = tdu.penempatan_id AND sta.unit_id=tdu.unit_id
        LEFT JOIN bayar_du bd ON bd.tagihan_daftar_ulang_id = tdu.id
        WHERE tdu.no_induk = ? AND ta.label = ?
        GROUP BY tdu.id, tdu.no_induk, tdu.kelas_snapshot, tdu.tahun_ajaran_snapshot,
                 tdu.nominal_awal, tdu.nominal_tagihan, tdu.status,
                 ta.id, ta.status, sta.id, sta.status
        LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '');
    $stmt = $db->prepare($sql);
    $stmt->bind_param('ss', $noInduk, $label);
    $stmt->execute();
    $bill = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if($bill)return du_find_bill_by_id($db,(int)$bill['id'],0,$forUpdate);
    return $bill;
}

function du_require_bill(mysqli $db, string $noInduk, int $month, int $year, bool $forUpdate = false): array {
    $label = du_academic_year_label($month, $year);
    $bill = du_find_bill($db, $noInduk, $month, $year, $forUpdate);
    if (!$bill) {
        throw new RuntimeException('Tagihan Daftar Ulang siswa untuk tahun ajaran ' . $label . ' belum diterbitkan.');
    }
    if ($bill['status'] !== 'open') {
        throw new RuntimeException('Tagihan Daftar Ulang tahun ajaran ' . $label . ' sudah dibatalkan.');
    }
    return $bill;
}

function du_write_audit(
    mysqli $db,
    ?int $yearId,
    ?int $masterId,
    string $action,
    ?array $before,
    ?array $after,
    int $affectedCount = 0
): void {
    $adminId = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null;
    $adminName = (string)($_SESSION['admin_nama'] ?? $_SESSION['admin_username'] ?? 'system');
    $beforeJson = $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $afterJson = $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = $db->prepare('INSERT INTO daftar_ulang_audit_log (tahun_ajaran_id, master_id, aksi, before_data, after_data, affected_count, admin_id, admin_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('iisssiis', $yearId, $masterId, $action, $beforeJson, $afterJson, $affectedCount, $adminId, $adminName);
    $stmt->execute();
    $stmt->close();
}

/** Caller owns the transaction and already holds the student's row lock. */
function du_cancel_current_bill_for_psb(mysqli $db, int $unitId, string $noInduk): ?string {
    $year = du_current_academic_year();
    $row = hp_one($db, "SELECT id, master_daftar_ulang_id FROM tagihan_daftar_ulang
        WHERE unit_id=? AND no_induk=? AND tahun_ajaran_snapshot=? AND status='open' FOR UPDATE",
        [$unitId, $noInduk, $year]);
    if (!$row) return null;

    $id = (int)$row['id'];
    $bill = du_find_bill_by_id($db, $id, forUpdate: true);
    if (!$bill) throw new RuntimeException("Tagihan Daftar Ulang TA $year perlu diperiksa sebelum memindahkan siswa ke PSB.");
    if ($bill['tahun_status'] === 'closed') {
        throw new RuntimeException("Tagihan Daftar Ulang TA $year berada di tahun ajaran yang sudah ditutup. Hubungi pengelola sistem untuk memeriksanya.");
    }
    if ($bill['legacy_paid'] > .001) {
        throw new RuntimeException("Daftar Ulang TA $year sudah menerima pembayaran Legacy. Hubungi pengelola sistem untuk meninjau pembayaran sebelum memindahkan siswa ke PSB.");
    }
    if ($bill['terbayar'] > .001) {
        throw new RuntimeException("Daftar Ulang TA $year sudah menerima pembayaran. Selesaikan koreksi pembayaran melalui Otorisasi Transaksi sebelum memindahkan siswa ke PSB.");
    }

    lf_query($db, "UPDATE tagihan_daftar_ulang SET status='cancelled', cancel_reason=? WHERE id=?",
        [DU_CANCEL_REASON_MOVE_TO_PSB, $id]);
    $masterId = isset($row['master_daftar_ulang_id']) ? (int)$row['master_daftar_ulang_id'] : null;
    du_write_audit($db, (int)$bill['tahun_ajaran_id'], $masterId, 'batalkan_du_pindah_psb',
        ['bill_id'=>$id, 'no_induk'=>$noInduk, 'status'=>$bill['status'], 'nominal_tagihan'=>$bill['nominal_tagihan']],
        ['bill_id'=>$id, 'status'=>'cancelled', 'cancel_reason'=>DU_CANCEL_REASON_MOVE_TO_PSB], 1);
    du_psb_invalidate($db);
    return $year;
}

function du_student_legacy_amounts(array $student, float $classAmount): array {
    $legacyAmount = (float)($student['DAFTAR_ULANG'] ?? 0);
    $legacyDiscount = (float)($student['potong_du'] ?? 0);
    if ($legacyAmount <= 0) {
        return ['initial' => $classAmount, 'discount' => 0.0, 'total' => $classAmount, 'custom' => false];
    }
    $total = max(0, $legacyAmount - $legacyDiscount);
    return ['initial' => $legacyAmount, 'discount' => $legacyDiscount, 'total' => $total, 'custom' => true];
}

function du_native_uses_prior_snapshot(mysqli $db, string $nis, int $yearId, string $label, array $student): bool {
    $amounts = du_student_legacy_amounts($student, 0);
    if (!$amounts['custom']) return false;

    $previous = hp_one($db, 'SELECT nominal_awal, nominal_tagihan FROM tagihan_daftar_ulang
        WHERE no_induk=? AND tahun_ajaran_snapshot<? ORDER BY tahun_ajaran_snapshot DESC LIMIT 1', [$nis, $label]);
    if (!$previous || abs((float)$previous['nominal_awal'] - $amounts['initial']) > .001
        || abs((float)$previous['nominal_tagihan'] - $amounts['total']) > .001) return false;

    return !hp_one($db, "SELECT id FROM daftar_ulang_audit_log
        WHERE tahun_ajaran_id=? AND aksi='tetapkan_du_siswa'
          AND JSON_UNQUOTE(JSON_EXTRACT(after_data,'$.no_induk'))=? LIMIT 1", [$yearId, $nis]);
}

function du_sync_student_legacy_from_bill(mysqli $db, int $billId): void {
    $stmt = $db->prepare("UPDATE siswa s
        JOIN tagihan_daftar_ulang tdu ON tdu.no_induk=s.NO_INDUK AND tdu.unit_id=s.unit_id
        SET s.DAFTAR_ULANG=tdu.nominal_awal,
            s.potong_du=GREATEST(tdu.nominal_awal-tdu.nominal_tagihan,0),
            s.tot_du=tdu.nominal_tagihan
        WHERE tdu.id=?");
    $stmt->bind_param('i', $billId);
    $stmt->execute();
    $stmt->close();
}

function du_apply_current_student_override(mysqli $db, string $noInduk): void {
    $label = du_current_academic_year();
    $stmt = $db->prepare("SELECT tdu.id,tdu.tahun_ajaran_id,tdu.master_daftar_ulang_id,
            tdu.nominal_awal,tdu.nominal_tagihan,tdu.status,ta.status AS year_status,
            COALESCE(du.Jumlah,0) AS class_amount,
            s.DAFTAR_ULANG,s.potong_du,s.tot_du,
            COALESCE(SUM(bd.jumlah),0) AS paid
        FROM siswa s
        JOIN tagihan_daftar_ulang tdu ON tdu.no_induk=s.NO_INDUK AND tdu.unit_id=s.unit_id
        JOIN tahun_ajaran ta ON ta.id=tdu.tahun_ajaran_id AND ta.label=?
        LEFT JOIN Daftar_ulang du ON du.id=tdu.master_daftar_ulang_id
        LEFT JOIN bayar_du bd ON bd.tagihan_daftar_ulang_id=tdu.id
        WHERE s.NO_INDUK=?
        GROUP BY tdu.id,tdu.tahun_ajaran_id,tdu.master_daftar_ulang_id,
                 tdu.nominal_awal,tdu.nominal_tagihan,tdu.status,ta.status,du.Jumlah,
                 s.DAFTAR_ULANG,s.potong_du,s.tot_du
        LIMIT 1 FOR UPDATE");
    $stmt->bind_param('ss', $label, $noInduk);
    $stmt->execute();
    $bill = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$bill) return;
    if ($bill['year_status'] === 'closed') {
        throw new RuntimeException('Daftar Ulang tahun ajaran ' . $label . ' sudah ditutup dan tidak dapat diubah dari Data Siswa.');
    }
    if ($bill['status'] !== 'open') {
        throw new RuntimeException('Tagihan Daftar Ulang siswa sudah dibatalkan dan tidak dapat diubah.');
    }

    if((float)$bill['paid']>.001||lb_du_bill_credit($db,$noInduk,$label)>.001){du_sync_student_legacy_from_bill($db,(int)$bill['id']);return;}
    $amounts = du_student_legacy_amounts($bill, (float)$bill['class_amount']);
    if ($amounts['initial'] <= 0) {
        throw new RuntimeException('Tarif kelas Daftar Ulang belum tersedia untuk menghapus override siswa.');
    }
    if ($amounts['total'] + 0.001 < (float)$bill['paid']) {
        throw new RuntimeException('Total Daftar Ulang tidak boleh lebih kecil dari cicilan yang sudah dibayar, yaitu Rp ' . number_format((float)$bill['paid'], 0, ',', '.') . '.');
    }

    $billId = (int)$bill['id'];
    $initial = $amounts['initial'];
    $total = $amounts['total'];
    $stmt = $db->prepare('UPDATE tagihan_daftar_ulang SET nominal_awal=?,nominal_tagihan=? WHERE id=?');
    $stmt->bind_param('ddi', $initial, $total, $billId);
    $stmt->execute();
    $stmt->close();
    du_sync_student_legacy_from_bill($db, $billId);
    du_write_audit(
        $db,
        (int)$bill['tahun_ajaran_id'],
        $bill['master_daftar_ulang_id'] === null ? null : (int)$bill['master_daftar_ulang_id'],
        'override_siswa',
        ['no_induk'=>$noInduk,'nominal_awal'=>(float)$bill['nominal_awal'],'nominal_tagihan'=>(float)$bill['nominal_tagihan']],
        ['no_induk'=>$noInduk,'nominal_awal'=>$initial,'nominal_tagihan'=>$total]
    );
}

/**
 * Menyelaraskan tagihan Daftar Ulang tahun berjalan dengan tarif siswa hanya
 * ketika tagihan tersebut belum pernah dibayar.
 *
 * @return array{tahun_ajaran:string,status:string,label:string}
 */
function du_reconcile_current_student_override(mysqli $db, string $noInduk): array {
    $label = du_current_academic_year();
    $result = ['tahun_ajaran' => $label, 'status' => 'unchanged', 'label' => 'Daftar Ulang'];
    if (intake_billing_transfer($db, $noInduk, $label)) return $result;
    $source = lb_student($db, $noInduk);
    if ($source && !lb_du_override($db, $noInduk, $label)) return $result;
    $stmt = $db->prepare('SELECT MAX(ta.label) AS latest_year FROM siswa_tahun_ajaran sta JOIN tahun_ajaran ta ON ta.id=sta.tahun_ajaran_id WHERE sta.no_induk=?');
    $stmt->bind_param('s', $noInduk);
    $stmt->execute();
    $latestYear = (string)($stmt->get_result()->fetch_assoc()['latest_year'] ?? '');
    $stmt->close();
    if ($latestYear !== '' && strcmp($latestYear, $label) > 0) return $result;
    $stmt = $db->prepare("SELECT tdu.id,tdu.tahun_ajaran_id,tdu.master_daftar_ulang_id,
            tdu.nominal_awal,tdu.nominal_tagihan,tdu.status,ta.status AS year_status,
            COALESCE(du.Jumlah,0) AS class_amount,s.DAFTAR_ULANG,s.potong_du,s.tot_du,
            COALESCE(SUM(bd.jumlah),0) AS paid
        FROM siswa s
        JOIN tagihan_daftar_ulang tdu ON tdu.no_induk=s.NO_INDUK AND tdu.unit_id=s.unit_id
        JOIN tahun_ajaran ta ON ta.id=tdu.tahun_ajaran_id AND ta.label=?
        LEFT JOIN Daftar_ulang du ON du.id=tdu.master_daftar_ulang_id
        LEFT JOIN bayar_du bd ON bd.tagihan_daftar_ulang_id=tdu.id
        WHERE s.NO_INDUK=?
        GROUP BY tdu.id,tdu.tahun_ajaran_id,tdu.master_daftar_ulang_id,
                 tdu.nominal_awal,tdu.nominal_tagihan,tdu.status,ta.status,du.Jumlah,
                 s.DAFTAR_ULANG,s.potong_du,s.tot_du
        LIMIT 1 FOR UPDATE");
    $stmt->bind_param('ss', $label, $noInduk);
    $stmt->execute();
    $bill = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$bill) return $result;

    if (!$source && du_native_uses_prior_snapshot($db, $noInduk, (int)$bill['tahun_ajaran_id'], $label, $bill)) {
        if ($bill['status'] === 'open') du_sync_student_legacy_from_bill($db, (int)$bill['id']);
        return $result;
    }
    $amounts = du_student_legacy_amounts($bill, (float)$bill['class_amount']);
    if ($amounts['initial'] <= 0) return $result;
    $different = abs((float)$bill['nominal_awal'] - $amounts['initial']) > .001
        || abs((float)$bill['nominal_tagihan'] - $amounts['total']) > .001;
    if (!$different) return $result;
    if ((float)$bill['paid'] > .001 || lb_du_bill_credit($db,$noInduk,$label)>.001 || $bill['status'] !== 'open' || $bill['year_status'] === 'closed') {
        $result['status'] = 'locked';
        return $result;
    }

    $billId = (int)$bill['id'];
    $initial = (float)$amounts['initial'];
    $total = (float)$amounts['total'];
    $stmt = $db->prepare('UPDATE tagihan_daftar_ulang SET nominal_awal=?,nominal_tagihan=? WHERE id=?');
    $stmt->bind_param('ddi', $initial, $total, $billId);
    $stmt->execute();
    $stmt->close();

    $stmt = $db->prepare('SELECT nominal_awal,nominal_tagihan FROM tagihan_daftar_ulang WHERE id=? LIMIT 1');
    $stmt->bind_param('i', $billId);
    $stmt->execute();
    $verified = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$verified
        || abs((float)$verified['nominal_awal'] - $initial) > .001
        || abs((float)$verified['nominal_tagihan'] - $total) > .001) {
        throw new RuntimeException('Verifikasi sinkronisasi Daftar Ulang gagal. Tidak ada perubahan yang disimpan.');
    }

    du_write_audit(
        $db,
        (int)$bill['tahun_ajaran_id'],
        $bill['master_daftar_ulang_id'] === null ? null : (int)$bill['master_daftar_ulang_id'],
        'sinkronisasi_siswa',
        ['no_induk'=>$noInduk,'nominal_awal'=>(float)$bill['nominal_awal'],'nominal_tagihan'=>(float)$bill['nominal_tagihan']],
        ['no_induk'=>$noInduk,'nominal_awal'=>$initial,'nominal_tagihan'=>$total]
    );
    $result['status'] = 'synced';
    return $result;
}

function du_sync_open_bills_for_master_rate(
    mysqli $db,
    int $masterId,
    string $yearLabel,
    float $oldAmount,
    float $newAmount
): int {
    $isCurrentYear = $yearLabel === du_current_academic_year();
    $stmt = $db->prepare("SELECT tdu.id,tdu.no_induk,tdu.nominal_awal,tdu.nominal_tagihan,
            s.DAFTAR_ULANG,s.potong_du,s.tot_du,COALESCE(SUM(bd.jumlah),0) paid
        FROM tagihan_daftar_ulang tdu
        JOIN siswa s ON s.NO_INDUK=tdu.no_induk AND s.unit_id=tdu.unit_id
        LEFT JOIN bayar_du bd ON bd.tagihan_daftar_ulang_id=tdu.id
        WHERE tdu.master_daftar_ulang_id=? AND tdu.status='open'
        GROUP BY tdu.id,tdu.no_induk,tdu.nominal_awal,tdu.nominal_tagihan,
                 s.DAFTAR_ULANG,s.potong_du,s.tot_du FOR UPDATE");
    $stmt->bind_param('i', $masterId);
    $stmt->execute();
    $bills = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $affected = 0;
    $newCents = lb_result_cents($newAmount);
    foreach ($bills as $bill) {
        if((float)$bill['paid']>0.001||lb_du_credit($db,(string)$bill['no_induk'],$yearLabel)>0.001)continue;
        $issued=du_find_bill_by_id($db,(int)$bill['id'],0,true);
        if(!$issued||$issued['terbayar']>.001||!du_bill_relation_valid($db,$issued))continue;
        if(abs($issued['nominal_awal']-(float)$bill['nominal_awal'])>.001||abs($issued['nominal_tagihan']-(float)$bill['nominal_tagihan'])>.001)continue;
        $source=lb_student($db,(string)$bill['no_induk']);
        if((float)$bill['nominal_tagihan']<=.001||abs((float)$bill['nominal_awal']-$oldAmount)>.001||!empty($source['settings']['billing_v1']['du_individual'][$yearLabel]))continue;
        if (!$source && $isCurrentYear) {
            $legacyUnset = (float)$bill['DAFTAR_ULANG'] <= 0
                && (float)$bill['potong_du'] <= 0
                && (float)$bill['tot_du'] <= 0;
            $usesOldClassRate =
                abs((float)$bill['DAFTAR_ULANG'] - $oldAmount) < .001
                && abs((float)$bill['potong_du']) < .001
                && abs((float)$bill['tot_du'] - $oldAmount) < .001;
            if (!$legacyUnset && !$usesOldClassRate) continue;
        } elseif(!$source) {
            $usesOldClassRate =
                abs((float)$bill['nominal_awal'] - $oldAmount) < .001
                && abs((float)$bill['nominal_tagihan'] - $oldAmount) < .001;
            if (!$usesOldClassRate) continue;
        }

        $discount = max(0, lf_cents($bill['nominal_awal']) - lf_cents($bill['nominal_tagihan']));
        if ($discount > $newCents) continue;
        $billId = (int)$bill['id'];
        $stmt = $db->prepare('UPDATE tagihan_daftar_ulang SET nominal_awal=?,nominal_tagihan=? WHERE id=?');
        $gross = lf_money($newCents);
        $net = lf_money($newCents - $discount);
        $stmt->bind_param('ssi', $gross, $net, $billId);
        $stmt->execute();
        $stmt->close();
        if ($isCurrentYear && !$source) du_sync_student_legacy_from_bill($db, $billId);
        $affected++;
    }
    return $affected;
}

function du_create_bill_for_placement(mysqli $db, int $placementId, bool $syncLegacy = true, bool $publishing = false, bool $allowMissingTariff = false): ?int {
    $stmt = $db->prepare("SELECT sta.id, sta.unit_id, sta.tahun_ajaran_id, sta.no_induk, sta.kelas, sta.status AS placement_status,
                                ta.label, ta.status AS year_status, du.id AS master_id, du.Jumlah,
                                s.DAFTAR_ULANG,s.potong_du,s.tot_du
                         FROM siswa_tahun_ajaran sta
                         JOIN tahun_ajaran ta ON ta.id = sta.tahun_ajaran_id
                         JOIN siswa s ON s.NO_INDUK=sta.no_induk AND s.unit_id=sta.unit_id
                         LEFT JOIN Daftar_ulang du ON du.tahun_ajaran_id = ta.id AND du.kelas = sta.kelas
                         WHERE sta.id = ? LIMIT 1 FOR UPDATE");
    $stmt->bind_param('i', $placementId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || $row['placement_status'] !== 'aktif') return null;
    if (intake_billing_transfer($db, (string)$row['no_induk'], (string)$row['label'])) return null;
    require_once __DIR__.'/student_out.php';
    if(sout_period_blocked($db,(string)$row['no_induk'],'du',(string)$row['label']))return null;
    if (du_advance_schema_ready($db)) {
        $advance = hp_one($db, 'SELECT id, kelas_snapshot, status, cancel_reason FROM tagihan_daftar_ulang
            WHERE no_induk=? AND tahun_ajaran_id=? AND penempatan_asal_id IS NOT NULL',
            [$row['no_induk'], $row['tahun_ajaran_id']]);
        if ($advance) {
            du_bind_advance_placement($db, $placementId);
            if ($advance['status'] === 'cancelled' && $advance['cancel_reason'] === DU_CANCEL_REASON_MOVE_TO_PSB
                && $row['label'] === du_current_academic_year() && $row['year_status'] === 'published'
                && (int)$advance['kelas_snapshot'] === (int)$row['kelas']) {
                $bill = du_find_bill_by_id($db, (int)$advance['id'], forUpdate: true);
                if ($bill && (int)$bill['penempatan_id'] === $placementId && $bill['terbayar'] <= .001) {
                    $restore = $db->prepare("UPDATE tagihan_daftar_ulang SET status='open', cancel_reason=NULL
                        WHERE id=? AND status='cancelled' AND cancel_reason=?");
                    $restore->execute([$bill['id'], DU_CANCEL_REASON_MOVE_TO_PSB]);
                    $reopened = $restore->affected_rows === 1;
                    $restore->close();
                    if ($reopened) {
                        du_write_audit($db, (int)$bill['tahun_ajaran_id'], null, 'aktifkan_du_kembali',
                            ['bill_id'=>$bill['id'], 'status'=>'cancelled'], ['bill_id'=>$bill['id'], 'status'=>'open'], 1);
                        du_psb_invalidate($db);
                    }
                }
            }
            return (int)$advance['id'];
        }
    }
    du_psb_invalidate($db);
    if (du_psb_initial_grade((int)$row['unit_id'], $row['kelas'])) {
        $psbState = du_psb_state($db, $row['no_induk'], $row['label'], (int)$row['unit_id'], singleStudent:true);
        if ($psbState['covered_psb']) {
            du_psb_reconcile($db, $row['label'], (int)($_SESSION['admin_id'] ?? 0), $placementId);
            return null;
        }
        if ($psbState['conflict']) {
            $existing = hp_one($db, 'SELECT id FROM tagihan_daftar_ulang WHERE penempatan_id=?', [$placementId]);
            return $existing ? (int)$existing['id'] : null;
        }
    }
    if($row['year_status'] !== 'published' && !($publishing && $row['year_status']==='draft'))return null;
    require_once __DIR__.'/legacy_full_read.php';if(lful_is_covered($db,(string)$row['no_induk'],'daftar_ulang',(string)$row['label']))return null;
    if (!$row['master_id'] || (float)$row['Jumlah'] <= 0) {
        if ($allowMissingTariff) return null;
        throw new RuntimeException('Tarif Daftar Ulang untuk kelas penempatan siswa belum tersedia.');
    }
    $yearId = (int)$row['tahun_ajaran_id'];
    $rowPlacementId = (int)$row['id'];
    $masterId = (int)$row['master_id'];
    $studentNumber = (string)$row['no_induk'];
    $class = (string)$row['kelas'];
    $label = (string)$row['label'];
    $source=lb_student($db,$studentNumber);
    $classAmount = (float)$row['Jumlah'];
    $amounts = ['initial'=>$classAmount, 'total'=>$classAmount];
    if ($label === du_current_academic_year()
        && ($source || !du_native_uses_prior_snapshot($db, $studentNumber, $yearId, $label, $row))) {
        $amounts = du_student_legacy_amounts($row, $classAmount);
    }
    if($source && $label===$source['migration_year']){
        $proof=lb_du_source($db,$studentNumber,$label);
        if(!$proof['known'])return null;
        if(!lb_du_override($db,$studentNumber,$label))$amounts=['initial'=>$proof['gross'],'discount'=>$proof['discount'],'total'=>$proof['total']];
    }
    $stmt = $db->prepare("INSERT INTO tagihan_daftar_ulang
        (tahun_ajaran_id, penempatan_id, master_daftar_ulang_id, no_induk, kelas_snapshot, tahun_ajaran_snapshot, nominal_awal, nominal_tagihan)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
    $initial = $amounts['initial'];
    $total = $amounts['total'];
    $stmt->bind_param('iiisssdd', $yearId, $rowPlacementId, $masterId, $studentNumber, $class, $label, $initial, $total);
    $stmt->execute();
    $id = (int)$db->insert_id;
    $stmt->close();
    if ($id <= 0) {
        $stmt = $db->prepare('SELECT id FROM tagihan_daftar_ulang WHERE penempatan_id=? LIMIT 1');
        $stmt->bind_param('i', $rowPlacementId); $stmt->execute();
        $id = (int)($stmt->get_result()->fetch_assoc()['id'] ?? 0); $stmt->close();
    }
    if($id>0){$restore=$db->prepare("UPDATE tagihan_daftar_ulang SET status='open',cancel_reason=NULL,master_daftar_ulang_id=?,kelas_snapshot=?,nominal_awal=?,nominal_tagihan=? WHERE id=? AND status='cancelled' AND cancel_reason LIKE 'Koreksi pendaftaran awal PSB:%' AND NOT EXISTS(SELECT 1 FROM bayar_du WHERE tagihan_daftar_ulang_id=?)");$restore->bind_param('isddii',$masterId,$class,$initial,$total,$id,$id);$restore->execute();$restore->close();}
    if ($syncLegacy && !$source && $id > 0 && $label === du_current_academic_year()) du_sync_student_legacy_from_bill($db, $id);
    return $id ?: null;
}

function du_publish_year_from_active_students(mysqli $db, int $yearId, string $label, ?array &$pendingBatches=null): int {
    $label = du_normalize_academic_year($label);
    $stmt = $db->prepare('SELECT id, label, status FROM tahun_ajaran WHERE id = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('i', $yearId); $stmt->execute();
    $year = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$year || $year['label'] !== $label) throw new RuntimeException('Tahun ajaran penerbitan tidak valid.');
    if ($year['status'] === 'closed') throw new RuntimeException('Tahun ajaran yang sudah ditutup tidak dapat diterbitkan ulang.');
    if($label===du_current_academic_year()){
        $existing=(int)hp_one($db,'SELECT COUNT(*) n FROM tagihan_daftar_ulang WHERE tahun_ajaran_id=?',[$yearId])['n'];
        require_once __DIR__.'/legacy_du.php';$result=ldu_reconcile($db,(int)($_SESSION['admin_id']??0),$label,$pendingBatches);
        // Current live membership is evidence for native students, never historical membership.
        $regular=unit_level_in_sql();
        lf_query($db,"INSERT INTO siswa_tahun_ajaran(tahun_ajaran_id,no_induk,kelas,master_kelas_id,kelas_rombel_snapshot,spp_perbulan_snapshot,komite_snapshot,status) SELECT ?,s.NO_INDUK,s.KELAS,s.master_kelas_id,CONCAT(s.KELAS,COALESCE(m.kode_rombel,'')),s.SPP_PERBULAN,s.POMG,'aktif' FROM siswa s LEFT JOIN master_kelas m ON m.id=s.master_kelas_id AND m.unit_id=s.unit_id WHERE s.is_active=1 AND s.KELAS IN $regular AND NOT EXISTS(SELECT 1 FROM siswa_tahun_ajaran p WHERE p.unit_id=s.unit_id AND p.no_induk=s.NO_INDUK  ) AND NOT EXISTS(SELECT 1 FROM legacy_op_owners o WHERE o.student_id=s.id AND o.unit_id=s.unit_id)",[$yearId]);
        // Explicit publication still serves native students added after migration.
        du_psb_invalidate($db);
        $nativeCreated = 0;
        $candidates = hp_rows($db, "SELECT p.id,p.no_induk,p.unit_id,p.kelas,d.id AS rate_id
            FROM siswa_tahun_ajaran p JOIN siswa s ON s.NO_INDUK=p.no_induk AND s.unit_id=p.unit_id
            LEFT JOIN Daftar_ulang d ON d.kelas=p.kelas AND d.tahun_ajaran_id=p.tahun_ajaran_id AND d.unit_id=p.unit_id AND d.Jumlah>0
            WHERE p.tahun_ajaran_id=? AND p.status='aktif' AND s.is_active=1
            AND NOT EXISTS(SELECT 1 FROM legacy_op_owners o WHERE o.student_id=s.id AND o.unit_id=s.unit_id)
            AND NOT EXISTS(SELECT 1 FROM tagihan_daftar_ulang t WHERE t.tahun_ajaran_id=p.tahun_ajaran_id
                AND t.unit_id=p.unit_id AND t.no_induk=p.no_induk)", [$yearId]);
        $transferIntakes = array_column(array_filter(intake_billing_year_settings($db,$label),
            static fn($row)=>$row['admission_kind']==='transfer'), null, 'NO_INDUK');
        foreach ($candidates as $p) {
            if (isset($transferIntakes[$p['no_induk']])) continue;
            if (du_psb_initial_grade((int)$p['unit_id'], $p['kelas'])) {
                $psb = du_psb_state($db, $p['no_induk'], $label, (int)$p['unit_id']);
                if ($psb['covered_psb'] || $psb['conflict']) continue;
            }
            if (!$p['rate_id']) {$result['unknown']++;continue;}
            if(hp_one($db,"SELECT d.id FROM legacy_debts d JOIN legacy_debt_masters m ON m.id=d.master_id AND m.unit_id=d.unit_id JOIN siswa s ON s.id=d.student_id AND s.unit_id=d.unit_id WHERE s.NO_INDUK=? AND m.period=? AND m.component IN ('Daftar Ulang','DU')",[$p['no_induk'],$label]))continue;
            if (du_create_bill_for_placement($db, (int)$p['id'], true, true)) $nativeCreated++;
        }
        if ($nativeCreated) {
            $result['bills_created'] += $nativeCreated;
            if ($year['status']==='draft') {
                du_publish_proven_legacy_year($db, $yearId, $label, (int)($_SESSION['admin_id'] ?? 0), 'admin_tariff_students');
            }
        }
        $coverage=du_psb_reconcile($db,$label,(int)($_SESSION['admin_id']??0));
        $result['covered_psb']=$coverage['covered_psb'];$result['conflicts']=$coverage['conflicts'];
        $GLOBALS['du_publish_result']=['created'=>$result['bills_created'],'unknown'=>$result['unknown'],'existing'=>$existing,'covered_psb'=>$result['covered_psb'],'conflicts'=>$result['conflicts']];
        return $result['bills_created'];
    }
    if($label!==du_next_year())throw new DomainException('Penerbitan hanya untuk tahun berjalan dan tahun berikutnya.');
    $result=du_publish_advance($db,$yearId,$label,(int)($_SESSION['admin_id']??0));
    $GLOBALS['du_publish_result']=$result;return $result['created'];
}
