<?php
require_once __DIR__.'/registration_combined.php';
require_once __DIR__.'/registration_combined_ui.php';
require_once __DIR__.'/registration_history_nav.php';
if(($_SERVER['REQUEST_METHOD']??'')==='GET'){
    $GLOBALS['lb_report_compact'][$koneksi->thread_id]=true;
    $GLOBALS['lb_read_projection'][$koneksi->thread_id]=true;
}
$export=($_GET['output']??'')==='excel';
$flash=null;
if(!$export){
    $flash=$_SESSION['flash']??null;
    unset($_SESSION['flash']);
}
if($export||unit_all_readonly()){
    require_once __DIR__.'/read_session.php';
    read_session_release();
}
$currentYear = du_current_academic_year();
$data=rc_page($koneksi,$_GET,$currentYear,$export);
$e='authorization_escape';
$query=array_replace($_GET,['page'=>$data['page'],'source'=>$data['source'],'year'=>$data['yearValues']]);
unset($query['view'],$query['tahun_ajaran']);
$archiveYears = array_column($koneksi->query("SELECT label FROM tahun_ajaran WHERE status IN ('published','closed')")->fetch_all(MYSQLI_ASSOC),'label','label');
$archiveYears[$currentYear] = $currentYear;
$selected=(int)($_GET['selected']??0);$chosen=null;
foreach($data['rows'] as $r)if((int)$r['id']===$selected&&(!(int)($_GET['selected_unit']??0)||(int)$r['unit_id']===(int)$_GET['selected_unit'])&&(!array_key_exists('selected_year',$_GET)||(string)($r['th_ajaran']??'')===$_GET['selected_year'])){$chosen=$r;break;}
$chosen??=$data['rows'][0]??null;
if($export){
    require_once __DIR__.'/../vendor/autoload.php';$book=new \PhpOffice\PhpSpreadsheet\Spreadsheet();$sheet=$book->getActiveSheet();$sheet->fromArray([['Unit','Pemilik','Identitas','Jenis','Kelas','Tahun Ajaran','Tagihan Operasional','Bayar Operasional','Bayar Legacy','Status Historis','Tarif Historis','Sisa Historis','Keterangan']],null,'A1');$line=2;
    foreach($data['rows'] as $g){$ev=rc_tariff_evidence($koneksi,$g);$values=[unit_label((int)$g['unit_id']),$g['name'],$g['identity'],$g['student_id']?'Siswa':'Pemilik non-siswa',$g['kelas']?:'Tidak tercatat',$g['th_ajaran']?:'Tidak tercatat',(float)$g['native_total'],(float)$g['native_paid'],(float)$g['legacy_paid'],$ev['status'],$ev['tariff'],$ev['remaining'],$ev['reason']];foreach($values as $col=>$v)$sheet->setCellValueExplicit([$col+1,$line],$v,is_int($v)||is_float($v)?\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC:\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);$line++;}
    $sheet->freezePane('A2');$sheet->setAutoFilter('A1:M'.($line-1));$sheet->getStyle('A1:M1')->getFont()->setBold(true);$sheet->getStyle('G2:I'.max(2,$line-1))->getNumberFormat()->setFormatCode('#,##0.00');$sheet->getColumnDimension('B')->setWidth(32);$sheet->getColumnDimension('M')->setWidth(70);$sheet->getStyle('M1:M'.($line-1))->getAlignment()->setWrapText(true);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="riwayat-daftar-ulang.xlsx"');(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');exit;
}
filter_output_start();
?><!doctype html><html lang="id" data-theme="light" data-palette="<?= unit_palette_for_view() ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Riwayat Daftar Ulang | SistemSPP</title><script>document.documentElement.setAttribute('data-theme',localStorage.getItem('spp_theme')||'light')</script><?php foreach(['style','payment_history','payment_details','registration_history','workspace_readability'] as $css): if(is_file(__DIR__.'/../assets/css/'.$css.'.css')): ?><link rel="stylesheet" href="../assets/css/<?= $css ?>.css?v=<?= filemtime(__DIR__.'/../assets/css/'.$css.'.css') ?>"><?php endif; endforeach; ?><link rel="stylesheet" href="../assets/css/legacy_unified_workspaces.css?v=<?= filemtime(__DIR__.'/../assets/css/legacy_unified_workspaces.css') ?>"><link rel="stylesheet" href="../assets/css/payment_workspace_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/payment_workspace_refinement.css') ?>"><link rel="stylesheet" href="../assets/css/payment_content_plain.css?v=<?= filemtime(__DIR__.'/../assets/css/payment_content_plain.css') ?>"><link rel="stylesheet" href="../assets/css/desktop_readability.css?v=<?= filemtime(__DIR__.'/../assets/css/desktop_readability.css') ?>"><link rel="stylesheet" href="../assets/css/registration_combined.css?v=<?= filemtime(__DIR__.'/../assets/css/registration_combined.css') ?>"></head><body class="payment-content-plain ui-time-polish payment-history-page legacy-unified unified-registration"><div class="layout"><?php include __DIR__.'/sidebar.php'; ?><main class="main-content"><div class="topbar"><button class="sidebar-toggle" onclick="toggleSidebar()" aria-label="Buka menu"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button><div class="topbar-title"><h2>Riwayat Daftar Ulang</h2><span class="breadcrumb">SistemSPP / Pembayaran / Daftar Ulang</span></div><div class="clock-badge" id="liveClock">--:--:--</div></div><div class="ph-page-content"><?php if($flash): ?><div data-operation-result class="alert alert-<?= $e($flash['type']??'error') ?>" role="status"><?= $e($flash['msg']??'') ?></div><?php endif; ?><header class="ph-hero"><div class="ph-hero-copy"><div><h1>Riwayat Daftar Ulang</h1></div></div><?= registration_history_navigation(array_replace($query,['q'=>$data['q'],'year'=>$data['yearValues'],'class_id'=>$data['classValues'],'status_filter'=>$data['statusValues'],'operator'=>$data['operators'],'per_page'=>$data['size']]),$data['source']==='legacy'?'legacy':'active',$archiveYears) ?></header>
<section class="ph-filter-card">
<form method="get" class="ph-filter-form">
<label class="field-row">Cari nama / identitas<div class="search-box"><svg class="payment-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m17 17 4 4"/></svg><input id="registration-history-search" data-history-search="du" data-history-unit="<?= unit_active_id() ?>" class="field-input" name="q" value="<?= $e($data['q']) ?>" placeholder="Nama, NIS, atau identitas sumber"></div></label>
<label class="field-row">Sumber<select class="field-input" name="source"><?php foreach(['all'=>'Semua','system'=>'SistemSPP','legacy'=>'Legacy'] as $v=>$t): ?><option value="<?= $v ?>" <?= $data['source']===$v?'selected':'' ?>><?= $t ?></option><?php endforeach; ?></select></label>
<?php foreach(['year'=>'Tahun ajaran','class_id'=>'Kelas / kelompok','status_filter'=>'Status','operator'=>'Operator'] as $name=>$label): $options=match($name){'year'=>$data['yearOptions'],'class_id'=>$data['classOptions'],'status_filter'=>$data['statusOptions'],'operator'=>$data['operatorOptions']}; ?><label class="field-row"><?= $label ?><select class="field-input" name="<?= $name ?>" data-filter-multiple data-filter-label="<?= $label ?>"><option value=""><?= $name === 'year' ? 'Semua tahun ajaran' : 'Semua pilihan' ?></option><?php foreach($options as $v=>$text): ?><option value="<?= $e($v) ?>"><?= $e($text) ?></option><?php endforeach; ?></select></label><?php endforeach; ?>
<label class="field-row">Data per halaman<select class="field-input" name="per_page"><?php foreach([10,25,50,100] as $n): ?><option value="<?= $n ?>" <?= $data['size']===$n?'selected':'' ?>><?= $n ?> / halaman</option><?php endforeach; ?></select></label>
<div class="ph-filter-actions">
    <button class="btn btn-primary" type="submit">Tampilkan Rekap</button>
    <a class="btn btn-ghost" href="riwayat_daftar_ulang.php">Reset</a>
</div>
<div class="du-filter-export">
    <a class="btn btn-ghost" href="?<?= $e(http_build_query(array_replace($query,['output'=>'excel']))) ?>">Excel · Semua Hasil Filter</a>
</div>
</form>
</section>
<?php if($data['source']!=='all'): ?><p class="du-summary-caption">Sumber memilih pemilik/periode. Ringkasan dan status tetap menghitung seluruh pembayaran sah pada kewajiban yang sama.</p><?php endif; ?><?php if(!filter_is_all($data['operators'])): ?><p class="du-summary-caption">Pemilik/periode dipilih melalui operator transaksi. Ringkasan dan status menghitung seluruh pembayaran pada periode yang sama.</p><?php endif; ?><section class="du-summary"><?php foreach(['Pemilik / Periode'=>$data['total'],'Tagihan Operasional'=>payment_history_money($data['summary']['bill']),'Pembayaran Operasional'=>payment_history_money($data['summary']['native_paid']),'Pembayaran Legacy'=>payment_history_money($data['summary']['legacy_paid'])] as $label=>$value): ?><div><small><?= $label ?></small><strong><?= $e($value) ?></strong></div><?php endforeach; ?></section>
<div class="ph-workspace" data-registration-workspace data-registration-scope="combined">
<section class="ph-list-panel"><header class="ph-panel-heading"><h3>Daftar Pemilik / Periode</h3></header>
<div class="ph-record-list"><?php foreach($data['rows'] as $i=>$r):rc_render_record($koneksi,$r,$query,$chosen&&$r['id']===$chosen['id']&&$r['unit_id']===$chosen['unit_id']&&$r['th_ajaran']===$chosen['th_ajaran'],$data['offset']+$i+1);endforeach; ?>
<?php if(!$data['rows']): ?><div class="ph-empty">Tidak ada riwayat sesuai filter. Ubah pencarian atau tahun ajaran.</div><?php endif; ?></div>
<?php render_pagination('riwayat_daftar_ulang.php',array_diff_key($query,['selected'=>true,'selected_unit'=>true,'selected_year'=>true]),$data['page'],$data['pages'],$data['total'],$data['size'],'pemilik/periode'); ?></section>
<section class="ph-detail-panel" data-registration-detail-panel><header class="ph-panel-heading"><h3>Detail Daftar Ulang</h3><div class="ph-detail-nav"><button type="button" class="btn btn-ghost btn-sm" data-registration-prev aria-label="Catatan sebelumnya">Sebelumnya</button><button type="button" class="btn btn-ghost btn-sm" data-registration-next aria-label="Catatan berikutnya">Berikutnya</button><button type="button" class="btn btn-ghost btn-sm" data-registration-close aria-label="Tutup detail">Tutup</button></div></header>
<div class="ph-detail-body" data-registration-detail aria-live="polite"><?php if($chosen):rc_render_detail(rc_detail_model($koneksi,$chosen,$data['source'],$data['operators']),$query);else: ?><p class="ph-empty">Pilih pemilik untuk melihat rincian.</p><?php endif; ?></div></section>
</div></div></main></div><script src="../assets/js/app.js"></script><script src="../assets/js/history_search.js?v=<?= filemtime(__DIR__.'/../assets/js/history_search.js') ?>"></script><script src="../assets/js/registration_history.js?v=<?= filemtime(__DIR__.'/../assets/js/registration_history.js') ?>"></script></body></html>
