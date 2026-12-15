<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['admin_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Sesi habis.']);
    exit;
}

require_once '../koneksi.php';
require_once '../includes/auth.php';
require_once '../includes/biaya_lain.php';
require_once '../includes/payment_permissions.php';
requireRole(['admin', 'kasir']);

if(isset($_GET['unit_id'])&&(!is_string($_GET['unit_id'])||(int)$_GET['unit_id']!==unit_active_id())){http_response_code(409);echo json_encode(['ok'=>false,'code'=>'unit_changed','message'=>'Unit formulir berubah. Muat ulang Input Pembayaran.']);exit;}
if(!is_string($_GET['no_induk']??'')||strlen($_GET['no_induk']??'')>10){http_response_code(400);echo json_encode(['ok'=>false,'message'=>'Identitas siswa tidak valid.']);exit;}
session_write_close();
$noInduk = trim((string)($_GET['no_induk'] ?? ''));
if ($noInduk === '') {
    echo json_encode(['ok' => true, 'rows' => []]);
    exit;
}

try {
    unit_resolve_student($koneksi,$noInduk,(int)($_GET['student_id']??0));
    $editId = filter_var($_GET['edit_id'] ?? '0', FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
    if ($editId === false) throw new DomainException('Identitas transaksi tidak valid.');
    if ($editId > 0) {
        payment_assert_owner($koneksi,$editId,(int)$_SESSION['admin_id']);
        $payment = hp_one($koneksi,'SELECT NO_INDUK FROM bayar WHERE id=?',[$editId]);
        payment_assert_edit_student((string)($payment['NO_INDUK'] ?? ''), $noInduk);
    }
    $student = hp_one($koneksi,"SELECT s.is_active,m.legacy_kind,m.kode_rombel, EXISTS (
        SELECT 1 FROM siswa_tahun_ajaran p WHERE p.no_induk=s.NO_INDUK AND p.unit_id=s.unit_id AND p.status='lulus'
        ) AS graduated FROM siswa s LEFT JOIN master_kelas m ON m.id=s.master_kelas_id AND m.unit_id=s.unit_id
        WHERE s.NO_INDUK=? AND s.legacy_pending=0",[$noInduk]);
    $alumni = $student && (class_is_alumni($student) || $student['graduated']);
    if (!$student || (!$alumni && $editId === 0 && empty($student['is_active']))) {
        throw new RuntimeException('Siswa tidak ditemukan atau sudah tidak aktif.');
    }
    echo json_encode(['ok' => true, 'rows' => other_fee_payment_choices($koneksi,$noInduk,$alumni,$editId)], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    http_response_code(400);
    error_log('Pilihan Biaya Lain: '.get_class($error));
    echo json_encode(['ok' => false, 'message' => 'Pilihan biaya belum dapat dimuat. Periksa siswa dan unit, lalu coba lagi.'], JSON_UNESCAPED_UNICODE);
}
