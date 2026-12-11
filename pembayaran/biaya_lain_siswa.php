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
    $student = hp_one($koneksi,"SELECT s.is_active, (m.legacy_kind='alumni' OR EXISTS (
        SELECT 1 FROM siswa_tahun_ajaran p WHERE p.no_induk=s.NO_INDUK AND p.unit_id=s.unit_id AND p.status='lulus'
        )) AS alumni FROM siswa s LEFT JOIN master_kelas m ON m.id=s.master_kelas_id AND m.unit_id=s.unit_id
        WHERE s.NO_INDUK=? AND s.legacy_pending=0",[$noInduk]);
    $alumni = !empty($student['alumni']);
    if (!$alumni && empty($student['is_active'])) throw new RuntimeException('Siswa tidak ditemukan atau sudah tidak aktif.');

    $visibleBills = $_GET['visible_bills'] ?? '';
    $visibleBills = is_string($visibleBills) && strlen($visibleBills) < 4096 ? explode(',', $visibleBills) : [];
    $rows = [];
    foreach (other_fee_open_bills($koneksi, $noInduk) as $bill) {
        if ($alumni && $bill['origin']==='purchase') continue;
        if ((float)($bill['sisa'] ?? 0) <= 0.001 && !in_array((string)$bill['id'], $visibleBills, true)) continue;
        $rows[] = [
            'id' => (int)$bill['id'],
            'master_id' => (int)$bill['master_biaya_lain_id'],
            'nama' => (string)$bill['nama'],
            'nominal' => (float)$bill['nominal'],
            'paid' => (float)$bill['terbayar'],
            'sisa' => (float)$bill['sisa'],
            'optional' => false,
        ];
    }

    echo json_encode(['ok' => true, 'rows' => $alumni ? $rows : array_merge(other_fee_optional_choices($koneksi),$rows)], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    http_response_code(400);
    error_log('Pilihan Biaya Lain: '.get_class($error));
    echo json_encode(['ok' => false, 'message' => 'Pilihan biaya belum dapat dimuat. Periksa siswa dan unit, lalu coba lagi.'], JSON_UNESCAPED_UNICODE);
}
