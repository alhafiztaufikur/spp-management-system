<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
if (empty($_SESSION['admin_id'])) { http_response_code(401); echo '[]'; exit; }
require_once '../koneksi.php';
require_once '../includes/auth.php';
require_once '../includes/payment_recipient.php';
requireRole(['admin','kasir']);
if ((string)unit_active_id() !== ($_GET['unit_id'] ?? null)) { http_response_code(409); echo '[]'; exit; }
$term = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,100) : '';
$classId = filter_var($_GET['class_id'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]) ?: 0;
session_write_close();
if (mb_strlen($term) < 2 && !$classId) { echo '[]'; exit; }
$rows = payment_recipient_search($koneksi,$term,$classId);
foreach ($rows as &$row) {
    $row['class_label'] = $row['master_kelas_id'] ? class_label($row) : 'Belum ada rombel';
}
unset($row);
echo json_encode($rows,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
