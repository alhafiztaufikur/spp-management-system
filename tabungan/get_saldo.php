<?php
// tabungan/get_saldo.php — AJAX: ambil saldo tabungan siswa
session_start();
require_once '../koneksi.php';
require_once '../includes/auth.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
if (!isset($_SESSION['admin_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Silakan masuk kembali.']);
    exit;
}
if (!hasRole(['admin', 'kasir'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Akses saldo tabungan tidak diizinkan.']);
    exit;
}

require_once __DIR__.'/../includes/savings_owners.php';
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
$dated=array_key_exists('tanggal',$_GET);
$reading=false;
try{
    if(isset($_GET['unit_id'])&&$_GET['unit_id']!==(string)unit_active_id()){
        throw new DomainException('Unit rekening berubah. Pilih kembali rekening pada unit yang aktif.');
    }
    if(!$dated&&empty($_GET['owner_id'])&&empty($_GET['student_id'])&&($_GET['nis']??'')===''){
        echo json_encode(['saldo'=>0,'raw_saldo'=>0,'saldo_minus'=>false,'warning'=>'']);
        exit;
    }
    if($dated){
        // The balance and its journal must be read from the same snapshot.
        $koneksi->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $koneksi->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $reading=true;
    }
    $account=so_resolve($koneksi,$_GET,$dated);
    $raw=(float)$account['balance'];
    $stored=(int)round($raw*100);
    $response=['saldo'=>max(0,$raw),'raw_saldo'=>$raw,'balance_exact'=>lf_money($stored),'saldo_minus'=>$raw<0,
        'warning'=>$account['state']!=='ready'?'Rekening belum siap atau diblokir.':($raw<0?'Saldo perlu direkonsiliasi.':''),
        'owner_id'=>(int)$account['owner_id'],'student_id'=>(int)$account['student_id'],'owner_type'=>$account['owner_type'],
        'unit_id'=>(int)$account['unit_id'],'state'=>$account['state']];
    if($dated){
        require_once __DIR__.'/../includes/transaction_entry_date.php';
        require_once __DIR__.'/../includes/savings_authorization.php';
        $time=$_GET['request_time']??null;
        if($account['owner_type']==='account'&&!is_string($time))throw new DomainException('Waktu formulir tidak valid. Muat ulang formulir.');
        $timestamp=transaction_entry_timestamp($_GET['tanggal'],$account['owner_type']==='account'?$time:null);
        $unit=(int)$account['unit_id'];
        $limit=$account['owner_type']==='account'
            ? savings_account_withdrawal_limit($koneksi,$account,$stored,$timestamp)
            : savings_student_withdrawal_limit(savings_student_journal($koneksi,$account['identity'],$unit),
                savings_student_opening($koneksi,(int)$account['student_id'],$unit),$stored,$timestamp);
        $response['withdrawal_limit']=lf_money($limit);
        $koneksi->commit();
        $reading=false;
    }
    echo json_encode($response);
}catch(DomainException $e){
    http_response_code(409);echo json_encode(['error'=>$e->getMessage()]);
}catch(mysqli_sql_exception $e){
    error_log('Gagal memuat saldo tabungan: kode database '.$e->getCode());http_response_code(500);echo json_encode(['error'=>'Saldo tabungan belum dapat dimuat. Coba lagi.']);
}finally{
    if($reading)$koneksi->rollback();
}
