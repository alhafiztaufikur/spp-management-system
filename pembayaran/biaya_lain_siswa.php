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
require_once '../includes/payment_recipient.php';
requireRole(['admin', 'kasir']);

if(isset($_GET['unit_id'])&&(!is_string($_GET['unit_id'])||(int)$_GET['unit_id']!==unit_active_id())){http_response_code(409);echo json_encode(['ok'=>false,'code'=>'unit_changed','message'=>'Unit formulir berubah. Muat ulang Input Pembayaran.']);exit;}
if(!is_string($_GET['no_induk']??'')||strlen($_GET['no_induk']??'')>10){http_response_code(400);echo json_encode(['ok'=>false,'message'=>'Identitas siswa tidak valid.']);exit;}
session_write_close();
$noInduk = trim((string)($_GET['no_induk'] ?? ''));
$ownerId = filter_var($_GET['owner_id'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]) ?: 0;
if ($noInduk === '' && !$ownerId) {
    echo json_encode(['ok' => true, 'rows' => []]);
    exit;
}

try {
    if ($ownerId) {
        if ($noInduk !== '') throw new DomainException('Pilihan pemilik pembayaran bertentangan.');
        payment_recipient_account($koneksi,$ownerId);
        echo json_encode(['ok'=>true,'rows'=>other_fee_optional_choices($koneksi)],JSON_UNESCAPED_UNICODE);
        exit;
    }
    unit_resolve_student($koneksi,$noInduk,(int)($_GET['student_id']??0));
    $editId = filter_var($_GET['edit_id'] ?? '0', FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
    if ($editId === false) throw new DomainException('Identitas transaksi tidak valid.');
    if ($editId > 0) {
        payment_assert_owner($koneksi,$editId,(int)$_SESSION['admin_id']);
        $payment = hp_one($koneksi,'SELECT NO_INDUK FROM bayar WHERE id=?',[$editId]);
        payment_assert_edit_student((string)($payment['NO_INDUK'] ?? ''), $noInduk);
    }
    if (!hp_one($koneksi,'SELECT id FROM siswa WHERE NO_INDUK=? AND legacy_pending=0',[$noInduk])) {
        throw new RuntimeException('Identitas siswa belum tersedia.');
    }
    echo json_encode(['ok'=>true,'rows'=>other_fee_payment_choices($koneksi,$noInduk,false,$editId)],JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    http_response_code(400);
    error_log('Pilihan Biaya Lain: '.get_class($error));
    echo json_encode(['ok' => false, 'message' => 'Pilihan biaya belum dapat dimuat. Periksa siswa dan unit, lalu coba lagi.'], JSON_UNESCAPED_UNICODE);
}
