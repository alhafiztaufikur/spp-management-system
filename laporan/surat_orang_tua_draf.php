<?php
session_start();header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, private');
if(empty($_SESSION['admin_id'])){http_response_code(401);echo json_encode(['ok'=>false,'message'=>'Silakan masuk kembali.']);exit;}
require_once __DIR__.'/../koneksi.php';require_once __DIR__.'/../includes/auth.php';require_once __DIR__.'/../includes/parent_letter_drafts.php';
// This endpoint saves only a session draft, including read-only combined reports.
// Database identity/unit bootstrap, role, CSRF, and draft ownership checks still apply.
if(!hasRole(['admin','bendahara','kasir'])){http_response_code(403);echo json_encode(['ok'=>false,'message'=>'Akses tidak diizinkan.']);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');echo json_encode(['ok'=>false,'message'=>'Gunakan POST.']);exit;}
if(str_starts_with($_SERVER['CONTENT_TYPE']??'','application/x-www-form-urlencoded')){
    try{
        $csrf=$_POST['csrf']??'';
        if(!is_string($csrf)||empty($_SESSION['csrf_parent_letter'])||!hash_equals($_SESSION['csrf_parent_letter'],$csrf)){
            http_response_code(403);
            throw new RuntimeException('Sesi penyusunan tidak valid. Muat ulang daftar siswa.');
        }
        $raw=$_POST['students']??null;
        if(!is_string($raw)||strlen($raw)>1000000)throw new InvalidArgumentException('Pilihan siswa tidak valid atau terlalu banyak.');
        $keys=json_decode($raw,true,4);
        if(!is_array($keys)||!array_is_list($keys)||!is_string($_POST['letter_unit']??null))throw new InvalidArgumentException('Pilihan siswa tidak valid.');
        $token=parent_letter_start_draft($koneksi,['mode'=>'selected','students'=>$keys,'letter_unit'=>$_POST['letter_unit'],'siswa_status'=>$_POST['siswa_status']??'active']);
        header('Location: surat_orang_tua_susun.php?draft='.$token,true,303);
    }catch(Throwable $e){
        if(http_response_code()!==403)http_response_code(400);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Surat tidak tersedia</title><p>'.report_e($e->getMessage()).'</p><a href="surat_orang_tua.php">Kembali ke daftar surat</a></html>';
    }
    exit;
}
try{
    if(empty($_SESSION['csrf_parent_letter'])||!hash_equals($_SESSION['csrf_parent_letter'],(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''))){http_response_code(403);throw new RuntimeException('Sesi penyusunan tidak valid. Muat ulang halaman.');}
    $raw=file_get_contents('php://input',false,null,0,8000001);
    if(strlen($raw)>8000000)throw new InvalidArgumentException('Draf terlalu besar. Simpan pesan dalam beberapa tahap.');
    $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($data)||!is_string($data['draft']??null))throw new InvalidArgumentException('Draf surat tidak valid.');
    if(($data['action']??'')==='save_body'){
        if(!is_array($data['body']??null))throw new InvalidArgumentException('Isi surat tidak valid.');
        $body=parent_letter_draft_update_body($data['draft'],$data['body']);
        echo json_encode(['ok'=>true,'body'=>$body],JSON_UNESCAPED_UNICODE);exit;
    }
    if(($data['action']??'')==='apply_body'){
        if(!is_string($data['source_key']??null)||!is_array($data['targets']??null))throw new InvalidArgumentException('Pilihan penerima tidak valid.');
        $updated=parent_letter_draft_apply_body($data['draft'],$data['source_key'],$data['targets']);
        echo json_encode(['ok'=>true,'updated'=>$updated]);exit;
    }
    if(($data['action']??'save')==='apply_message'){
        if(!is_string($data['draft']??null)||!is_string($data['source_key']??null)||!is_array($data['targets']??null)||!is_bool($data['overwrite']??false))throw new InvalidArgumentException('Pilihan penerima tidak valid.');
        $result=parent_letter_draft_apply($data['draft'],$data['source_key'],$data['message']??null,$data['targets'],$data['overwrite']??false);
        echo json_encode(['ok'=>true]+$result,JSON_UNESCAPED_UNICODE);exit;
    }
    if(($data['action']??'save')!=='save'||!is_string($data['draft']??null)||!is_array($data['messages']??null))throw new InvalidArgumentException('Pesan surat tidak valid.');
    $draft=parent_letter_draft_update((string)($data['draft']??''),$data['messages']);
    echo json_encode(['ok'=>true,'saved'=>count($data['messages']),'messages'=>array_intersect_key($draft['messages'],$data['messages'])],JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){if(http_response_code()===200)http_response_code(400);echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);}
