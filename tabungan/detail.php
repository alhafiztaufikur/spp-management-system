<?php
session_start();
require_once '../koneksi.php';
require_once '../includes/auth.php';
require_once '../includes/savings_workspace.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
if (empty($_SESSION['admin_id'])) { http_response_code(401);echo json_encode(['error'=>'Silakan masuk kembali.']);exit; }
if (!hasRole(['admin','kasir','bendahara'])) { http_response_code(403);echo json_encode(['error'=>'Akses tidak diizinkan.']);exit; }
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405);header('Allow: GET');echo json_encode(['error'=>'Gunakan GET.']);exit; }
try {
    [$kind,$id]=savings_http_identity();
    if(empty($_SESSION['csrf_savings']))$_SESSION['csrf_savings']=bin2hex(random_bytes(32));
    session_write_close();
    $row=savings_transaction($koneksi,$kind,$id);
    $view=$_GET['view']??null;
    if (!$row || ($view==='archive'&&empty($row['deleted'])) || ($view==='active'&&!empty($row['deleted']))) {
        http_response_code(404);echo json_encode(['error'=>'Transaksi tidak ditemukan pada riwayat yang dipilih.']);exit;
    }
    echo json_encode(['ok'=>true,'transaction'=>$row,'html'=>savings_detail_html($row)],JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $e) {http_response_code(400);echo json_encode(['error'=>$e->getMessage()]);}
catch(Throwable $error){
    error_log('Detail Tabungan gagal: '.get_class($error));
    http_response_code(503);echo json_encode(['error'=>'Detail belum dapat dimuat. Coba lagi.']);
}
