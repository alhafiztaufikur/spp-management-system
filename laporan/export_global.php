<?php
session_start();
unset($_GET['undated'], $_GET['include_undated']);
require_once '../koneksi.php'; require_once '../includes/auth.php'; require_once '../includes/reports.php';
requireRole(['admin','bendahara','kasir']);
require_once __DIR__.'/../includes/global_report_ui.php';
require_once __DIR__.'/../includes/global_report_print.php';
require_once __DIR__.'/../includes/global_report_matrix.php';
$globalScope=in_array($_GET['template']??'',global_report_templates(),true);
$isPrincipal=($_GET['template']??'')==='tunggakan-siswa';
$unitChoice=global_report_validate_choice($_GET['unit']??'');
$reportUnitId=$globalScope?global_report_scope($koneksi,$_GET)
    :($isPrincipal?report_principal_unit_scope($koneksi,$unitChoice):unit_report_scope($koneksi,$unitChoice));
$reportScopeQuery=$globalScope?global_report_unit_value($reportUnitId):($reportUnitId===0?'all':'active');
$registry=report_registry();$template=(string)($_GET['template']??'');if(!isset($registry[$template])){http_response_code(404);exit('Template tidak ditemukan.');}
// Authentication/bootstrap have persisted their session updates. Global exports only read
// the validated context from here, so rendering must not block this account's other tabs.
if(($globalScope||$isPrincipal)&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
$format=(string)($_GET['format']??'preview');if(!in_array($format,['preview','print','pdf','excel'],true))$format='preview';
if($globalScope&&($format==='print'||($_GET['preview_action']??'')==='print')){$format='pdf';$_GET['download']='0';}
$excelDownload=$format==='excel'&&($_GET['download']??'')==='1';
if($isPrincipal&&$format!=='excel'&&!in_array($_GET['mode']??'filtered',['filtered','class','all','harian'],true)){
    http_response_code(400);exit('Pilihan surat tidak dikenali.');
}
$isPrincipalDetail=$isPrincipal&&$format==='excel'&&($_GET['view']??'')==='detail';
if($format==='pdf'&&!$isPrincipal){require_once __DIR__.'/../includes/pdf.php';require_pdf_library();}
require_once __DIR__.'/../includes/report_artifact.php';report_perf_mark('validate');
if($globalScope)$koneksi->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
$principalClasses=$isPrincipal?report_principal_classes($koneksi):[];
$filters=$isPrincipal?report_principal_filters($koneksi,$_GET,$principalClasses):report_filters($koneksi,$_GET);
report_perf_mark('filter');if($template==='riwayat-tagihan'&&!isset($_GET['siswa_status']))$filters['siswa_status']='all';if(!isset($_GET['kategori'])&&$template==='penerimaan')$filters['kategori']='semua';
require_once __DIR__.'/../includes/report_history_page.php';$historyPage=$template==='riwayat-tagihan'?report_history_page_data($koneksi,$filters,true):null;$report=$isPrincipalDetail?[]:($historyPage['report']??report_build($koneksi,$template,$filters));if($template==='riwayat-tagihan')$report['_billing_view']=billing_history_view($koneksi,$report,$filters);if(!empty($report['notes']))$report['subtitle'].=' · '.implode(' · ',$report['notes']);if($globalScope)$koneksi->commit();report_perf_mark('query_model');
if($globalScope)$report=global_report_present($report,$template,$format==='excel'?'excel':'print');
$periodCaption=$globalScope?global_report_period_caption($koneksi,$filters,$template):'';
$matrix=$globalScope?global_report_matrix($report,$template,$reportUnitId):null;$generated=spp_date_label(new DateTimeImmutable('now'),true);$operator=(string)($_SESSION['admin_nama']??$_SESSION['admin_username']??'Pengguna');
if($isPrincipalDetail){
    $requestedDetail=$_GET['detail']??('rombel:'.report_class_filter_rombel_id($filters));
    $today=report_letter_today();
    $detail=is_string($requestedDetail)?report_principal_detail($koneksi,$filters,$today,$requestedDetail):null;
    if(!$detail){http_response_code(404);exit('Rombel tidak memiliki tunggakan pada cakupan laporan.');}
    $selectedClass=$detail['row'];$students=$detail['students'];
    require_once __DIR__.'/../includes/excel.php';
    $total=$selectedClass['total_tunggakan'];
    foreach($students as $index=>&$student){$student['no']=$index+1;$student['periods']=implode(', ',report_principal_periods($student));}unset($student);
    $columns=[spp_excel_column('no','No','number'),spp_excel_column('nis','NIS'),spp_excel_column('nis_diknas','NIS Diknas'),spp_excel_column('nama','Nama Siswa'),spp_excel_column('periods','Periode Tagihan'),spp_excel_column('total_tunggakan','Jumlah Tunggakan','money')];
    $doc=spp_excel_document('Rincian Tunggakan - '.$selectedClass['kelas'],'Tunggakan sampai '.report_date_label($today),$reportUnitId,[['name'=>'Rincian Tunggakan','sections'=>[spp_excel_section('Siswa Menunggak',$columns,$students,[['label'=>'Total Tunggakan','value'=>$total]])]]]);
    $query=$_GET;$query['download']='1';
    $back=$_GET;unset($back['format'],$back['download']);$back['detail']=$requestedDetail;$back['rekap']='1';
    $query['unit']=$back['unit']=global_report_unit_value($reportUnitId);
    $filename='rincian-tunggakan-rombel-'.$selectedClass['master_kelas_id'].'-'.date('Ymd-His');
    spp_excel_respond($doc,$excelDownload,$filename,'export_global.php?'.filter_build_query($query),'template.php?'.filter_build_query($back),count($students));
}
if($format==='excel'){
    require_once __DIR__.'/../includes/excel.php';$doc=$matrix?global_report_matrix_excel($matrix,$report,$template,$reportUnitId):spp_excel_report_document($report,$template,$reportUnitId);
    if($globalScope)$doc['presentation']='global';
    if($globalScope){$doc['period_caption']=$periodCaption;$doc['subtitle']=$periodCaption;}
    elseif($isPrincipal)$doc['subtitle'].=' | '.report_principal_scope_label($filters,$principalClasses);
    else{$filterText=spp_excel_filter_text($koneksi,$filters,$template);if($filterText!=='')$doc['subtitle'].=' | '.$filterText;}
    if($globalScope)$doc=global_report_clean_excel_document($doc,$template);
    $query=$_GET;$query['download']='1';$back=$_GET;unset($back['format'],$back['download']);if($globalScope||$isPrincipal)$back['rekap']='1';
    if($isPrincipal)$query['unit']=$back['unit']=global_report_unit_value($reportUnitId);
    spp_excel_respond($doc,$excelDownload,$template.'-'.date('Ymd-His'),'export_global.php?'.filter_build_query($query),'template.php?'.filter_build_query($back),$matrix?count($matrix['rows']):($template==='riwayat-tagihan'?count(report_history_groups($report)):count($report['rows'])));
}
if($isPrincipal){
    require_once __DIR__.'/../includes/report_letters.php';
    $today=$report['as_of_date']??report_letter_today();
    $letterRows=$report['rows'];
    if(!$letterRows){http_response_code(404);exit('Tidak ada tunggakan pada pilihan ini. Pilih cakupan lain untuk membuat surat.');}
    $letterHtml=report_principal_letter_html($letterRows,$today,report_principal_scope_label($filters,$principalClasses));
    if($format!=='pdf'){
        require_once __DIR__.'/../includes/report_preview.php';
        $downloadQuery=$_GET;$downloadQuery['format']='pdf';$downloadQuery['download']='1';unset($downloadQuery['preview_action']);
        $backQuery=$_GET;unset($backQuery['format'],$backQuery['download'],$backQuery['preview_action']);$backQuery['rekap']='1';
        $downloadQuery['unit']=$backQuery['unit']=global_report_unit_value($reportUnitId);
        render_report_pdf_preview($letterHtml,[
            'title'=>$report['title'],
            'subtitle'=>$report['subtitle'],
            'generated'=>$generated,
            'row_count'=>count($letterRows),
            'orientation'=>'portrait',
            'stage_width'=>'794px',
            'download_url'=>'export_global.php?'.filter_build_query($downloadQuery),
            'back_url'=>'template.php?'.filter_build_query(array_merge(['template'=>$template],$backQuery)),
            'auto_print'=>false,
        ]);
    }
    $artifact=report_artifact_get(['route'=>'principal-letter','unit'=>$reportUnitId],
        ['document'=>hash('sha256',$letterHtml)],'pdf',static function()use($letterHtml){
            require_once __DIR__.'/../includes/pdf.php';
            require_pdf_library();
            $options=new \Dompdf\Options();
            $options->set('isRemoteEnabled',false);
            $options->set('isHtml5ParserEnabled',true);
            $options->setDefaultMediaType('print');
            $options->setChroot(realpath(__DIR__.'/..'));
            $pdf=new \Dompdf\Dompdf($options);
            $pdf->loadHtml($letterHtml,'UTF-8');
            $pdf->setPaper('A4','portrait');
            $pdf->render();
            report_perf_mark('pdf');
            return $pdf->output();
        });
    report_artifact_stream($artifact,'surat-tunggakan-kepala-sekolah-'.str_replace('-','',$today).'.pdf','pdf',($_GET['download']??'')==='1');
}
$isCashRecap=in_array($template,['setoran','kas-tabungan'],true);$isSavingsCashRecap=$template==='kas-tabungan';
$billingGroups=$template==='riwayat-tagihan'?report_history_groups($report):[];
$billingColumns=$template==='riwayat-tagihan'?report_billing_history_component_columns($billingGroups):[];
$billingColumnWidth=$billingColumns?57/count($billingColumns):0;
$printMatrix=$template==='riwayat-tagihan'?null:($matrix??(!$isCashRecap?global_report_flat_print_matrix($report):null));
$cleanOutput=$globalScope&&global_report_clean_template($template);$hideOutputContext=$cleanOutput&&global_report_hide_context($template);
if($cleanOutput&&$printMatrix){$printMatrix['currency_prefix']=false;$printMatrix['report_template']=$template;if(!$matrix)$printMatrix['flat_header']=true;$printMatrix['_clean_layout']=global_report_print_layout($printMatrix);}
$printWidth=0;foreach($report['columns'] as $column)$printWidth+=global_report_column_width($column,true,$report['rows']);
$printOrientation=$printMatrix?global_report_print_orientation($printMatrix):($printWidth+22>538?'landscape':'portrait');
if($isCashRecap)$printOrientation='portrait';
if($template==='riwayat-tagihan')$printOrientation='landscape';
if($cleanOutput&&$printMatrix)$printOrientation=$printMatrix['_clean_layout']['orientation'];
require_once __DIR__.'/../includes/excel.php';
$appliedFilterText=$globalScope?'':global_report_filter_text($koneksi,$filters,$template,$report['notes']??[]);
$documentSubtitle=$globalScope?$periodCaption:($appliedFilterText?:$report['subtitle']);
if($template==='riwayat-tagihan'){require_once __DIR__.'/../includes/billing_history_print.php';$billingPrintFont=billing_history_print_font();}
$artifactIdentity=['route'=>'global','unit'=>$reportUnitId,'template'=>$template,'filters'=>$filters,'orientation'=>$printOrientation];
$artifactModel=['report'=>$report,'subtitle'=>$documentSubtitle,'school'=>unit_school_name($reportUnitId),'operator'=>$operator];
if($template==='riwayat-tagihan')$artifactModel['print_font']=$billingPrintFont['family'];
if($cleanOutput)$artifactModel['print_font']=billing_history_print_font()['family'];
report_perf_mark('layout');


$moneyTotals=report_money_totals($report,$template);if($template==='riwayat-tagihan')$moneyTotals=array_values(array_filter($moneyTotals,static fn($total)=>($total['key']??'')==='tagihan'));
function export_safe_text($value):string{
    $text=(string)$value;
    return report_e($text);
}
function export_cell($value,string $type,array $row=[],string $key=''):string{
    return global_report_cell($value,$type,$row,$key);
}
$documentPalette=[1=>['165C44','ECF8F0'],2=>['203E80','EEF2FF'],3=>['832A35','FFF0F1'],0=>['513080','F4EEFF']][$reportUnitId]??['165C44','ECF8F0'];
$pdfMatrixChunks=null;
ob_start(); if($template==='psb'){echo report_psb_print_document($report,$reportUnitId,$documentSubtitle,$generated,$operator,$format==='pdf');}else { ?>
<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title><?= report_e($report['title']) ?></title><style>
@page{margin:12mm;size:<?= $printOrientation==='landscape'?'A4 landscape':'A4 portrait' ?>}*{box-sizing:border-box}body{font-family:"Segoe UI",Arial,sans-serif;color:#17231d;font-size:9px;margin:0}.toolbar{padding:10px;background:#eef7f2;margin-bottom:12px}.toolbar button{padding:8px 14px;border:0;background:#108952;color:#fff;border-radius:6px;cursor:pointer}.kop{width:100%;border-bottom:3px double #15543c;padding-bottom:8px;margin-bottom:12px}.kop td{border:0}.kop img{width:58px;height:58px;object-fit:contain}.kop-logo-text{width:58px;height:58px;border:1px solid #15543c;color:#15543c;font-weight:bold;font-size:12px;text-align:center;line-height:58px}.kop h1{font-size:16px;margin:0;text-align:center}.kop p{text-align:center;margin:3px 0}.title{text-align:center;margin:10px 0 12px}.title h2{font-size:14px;margin:0 0 3px}.meta{width:100%;margin-bottom:8px}.meta td{border:0;padding:2px}table.data{border-collapse:collapse;width:100%}.data th,.data td{border:1px solid #9bb9aa;padding:4px;vertical-align:top}.data th{background:#12503a;color:white;text-transform:uppercase;font-size:8px}.data tr:nth-child(even){background:#f4f8f6}.money{text-align:right;white-space:nowrap}.total-table{margin-top:10px;max-width:420px;margin-left:auto}.total-table caption{text-align:left;font-weight:bold;margin-bottom:4px}.footer{position:fixed;bottom:-7mm;left:0;right:0;border-top:1px solid #aaa;padding-top:3px;color:#666;font-size:7px}.footer:after{content:" · Halaman " counter(page)}.signatures{width:100%;margin-top:24px}.signatures td{border:0;text-align:center;width:50%;height:70px;vertical-align:top}.negative{color:#b42318;font-weight:bold}.billing-group-row{page-break-inside:avoid}.billing-student strong{display:block;font-size:10px;margin-bottom:3px}.billing-student small,.billing-class{color:#52645b}.billing-summary div{margin-bottom:3px;white-space:nowrap}.billing-summary b{display:inline-block;min-width:54px}.billing-detail-item{padding:3px 0;border-bottom:1px solid #d8e5de;line-height:1.35}.billing-detail-item:last-child{border-bottom:0}.billing-detail-item b{display:inline-block;min-width:90px}.billing-detail-meta{color:#52645b}.billing-detail-money{white-space:nowrap}@media print{.toolbar{display:none}}
thead{display:table-header-group}tfoot{display:table-row-group}tr{page-break-inside:avoid}.title{padding:8px 10px;border:1px solid #d4e6dc;background:#f4faf7}.title div{color:#52645b;line-height:1.45}.meta{color:#52645b}.data tbody tr:nth-child(odd){background:#fff}.data tbody tr:nth-child(even){background:#f5faf7}.data tfoot th,.data tfoot td{background:#e7f4ed;color:#0c7042;font-weight:bold}.total-table{border-collapse:collapse}.total-table caption{padding:5px 0;color:#173b2d;font-size:9px}.signatures{page-break-inside:avoid}.footer{white-space:nowrap}@media screen{body{padding:28px;background:#fff}.footer{position:static;margin-top:18px}.billing-pdf-student+.billing-pdf-student{page-break-before:auto}}
<?php if($template==='riwayat-tagihan'): ?>

.billing-export-note{margin:7px 0 10px;padding:6px 8px;border:1px solid #c9e0d4;background:#f1f8f4;color:#52645b;font-size:8px}
.billing-export-overview{width:100%;margin:8px 0;border-collapse:separate;border-spacing:5px 0}
.billing-export-overview td{width:100%;padding:7px 9px;border:1px solid #c9e0d4;background:#f1f8f4}
.billing-export-overview span{display:block;color:#607269;font-size:7px;font-weight:bold;text-transform:uppercase}
.billing-export-overview strong{display:block;margin-top:3px;color:#12503a;font-size:11px}
.billing-export-table{table-layout:fixed}
.billing-export-table th,.billing-export-table td{padding:4px 4px;font-size:7.3px;line-height:1.25;overflow-wrap:anywhere}
.billing-export-table th{font-size:7px;vertical-align:middle}
.billing-export-table .billing-number{width:3%;text-align:center}
.billing-export-table .billing-nis{width:9%}
.billing-export-table .billing-name{width:14%}
.billing-export-table .billing-name strong{display:block;font-size:8px}
.billing-export-table .billing-nis small{display:block;margin-top:2px;color:#52645b;font-size:6.6px}
.billing-export-table .billing-class{width:5%}
.billing-export-table .billing-total{width:12%;background:#e9f5ed}
.billing-export-table thead .billing-total{background:#12503a;color:#fff}
.billing-export-table .billing-component{vertical-align:middle}
.billing-export-amount{display:block;font-size:9px;white-space:nowrap;text-align:right}
.billing-export-empty{color:#879b8f;text-align:center}
.billing-export-table tbody tr{page-break-inside:avoid}
<?php endif; ?>
.data thead th{text-align:center;vertical-align:middle}
.data tbody td.report-number,.data tbody td.report-center{text-align:center}
.billing-export-table tbody td.billing-class{text-align:center}
h3{font-size:12px;color:#<?= $documentPalette[0] ?>}.data tfoot th,.data tfoot td{background:#<?= $documentPalette[1] ?>;color:#<?= $documentPalette[0] ?>}.billing-export-overview strong{color:#<?= $documentPalette[0] ?>}.billing-export-overview td{background:#<?= $documentPalette[1] ?>}.data th{background:#<?= $documentPalette[0] ?>}.data th,.data td{border-color:#d3dfe0}.data tbody tr:nth-child(even){background:#<?= $documentPalette[1] ?>}.data td.report-col-money{text-align:right;white-space:nowrap}.data td.report-col-center,.data td.report-col-no,.data td.report-col-id{text-align:center}.report-date,.report-time{display:block;white-space:nowrap}.report-time{margin-top:4px}.badge-nis,.kelas-badge,.report-status{display:inline-block;border-radius:8px;padding:2px 5px;font-weight:bold;line-height:1.4}.badge-nis{color:#<?= $documentPalette[0] ?>;background:#<?= $documentPalette[1] ?>;border:1px solid #d3dfe0}.kelas-badge{color:#a66300;background:#fff4e4}.report-status{background:#eef1f4;color:#475569}.status-lunas{background:#dff5e8;color:#176b3e}.status-belum_bayar,.status-cicilan,.status-rekonsiliasi{background:#fff0e6;color:#b35a17}.report-secondary-id,.matrix-detail{display:block;font-size:7px;margin-top:3px;color:#53616e}.report-section-heading{margin:14px 0 7px;page-break-after:avoid}.report-section-heading h3{margin:0 0 3px;font-size:12px;color:#<?= $documentPalette[0] ?>}.report-section-heading p{margin:0;color:#53616e}.report-multiple-subtotals{margin:7px 0 14px;padding:6px;background:#<?= $documentPalette[1] ?>;color:#<?= $documentPalette[0] ?>}.report-multiple-subtotals>span{display:inline-block;margin-right:12px}.report-multiple-subtotals strong{margin-left:5px}.title{border-color:#d3dfe0;background:#<?= $documentPalette[1] ?>}.billing-export-table thead .billing-total{background:#<?= $documentPalette[0] ?>}.billing-export-table .billing-total{background:#<?= $documentPalette[1] ?>}
@media screen{h3{font-size:18px}.report-standard-scroll table.data{min-width:900px}.report-section-heading h3{font-size:18px}.report-section-heading p,.report-multiple-subtotals{font-size:13px}.data th{font-size:12px}.data td{font-size:14px;padding:11px 12px}.report-secondary-id,.matrix-detail{font-size:12px}.title h2{font-size:22px}.meta,.title div{font-size:13px}.report-standard-scroll{overflow:auto}.billing-export-table{min-width:1000px}.billing-export-table td{font-size:11px}.billing-export-table .billing-export-amount{font-size:11px}.billing-export-table .billing-nis small{font-size:10px}.report-detail-table{min-width:650px}body{overflow-wrap:break-word}.report-detail-table{display:table}@media(max-width:650px){body{padding:14px}.report-detail-table{font-size:11px}.report-detail-table th{font-size:9px}.report-detail-table td{font-size:11px;padding:7px}.report-detail-table{min-width:650px}}}
@media screen{.matrix-screen .matrix-identity{position:sticky;left:var(--matrix-left);min-width:var(--matrix-width);width:var(--matrix-width);z-index:2;background:#fff}.matrix-screen thead .matrix-identity{background:#<?= $documentPalette[0] ?>;z-index:3}.matrix-screen tbody tr:nth-child(even) .matrix-identity{background:#<?= $documentPalette[1] ?>}.matrix-screen .matrix-no{white-space:nowrap;padding-left:8px;padding-right:8px}}
.matrix-group-period{display:block;text-transform:none;font-size:8px;font-weight:normal;margin-top:3px}.report-horizontal-matrix .matrix-main{display:block}.report-horizontal-matrix{table-layout:fixed}.report-horizontal-matrix tfoot th{font-size:8px}.matrix-print-band{display:none}@media screen{.matrix-group-period{font-size:12px}}@media print{.matrix-screen{display:none}.matrix-print-band{display:block;page-break-before:always}.matrix-print-band-first{page-break-before:auto}.matrix-print-band .report-standard-scroll{overflow:visible}.report-matrix-print{table-layout:auto;width:100%}.report-matrix-print th,.report-matrix-print td{font-size:8.5px;padding:4px 3px;overflow-wrap:break-word;white-space:normal}.report-matrix-print .money{white-space:nowrap;font-size:8.5px}.report-matrix-print .report-secondary-id,.report-matrix-print .matrix-detail{font-size:7.5px}.report-matrix-print .badge-nis{padding:2px}.report-matrix-print .matrix-group-period{font-size:8px}}

@page{margin:10mm 10mm 14mm;size:A4 <?= $printOrientation ?>}
@media print{
 body{font-size:9pt;line-height:1.3;color:#17231d}
 .billing-export-overview strong{font-size:10pt}.billing-export-overview span{font-size:8pt}.billing-export-note{font-size:8pt}.kop h1{font-size:13pt}.kop p,.meta td,.title div{font-size:8pt}.title h2{font-size:15pt}.title p{margin:3px 0}
 h3,.report-section-heading h3{font-size:10pt}.data th,.data td{font-size:9pt;padding:5pt 4pt;line-height:1.3}
 .report-matrix-print th,.report-matrix-print td,.report-matrix-print .money{font-size:9pt;padding:5pt 4pt}
 .report-matrix-print .report-secondary-id,.report-matrix-print .matrix-group-period{font-size:9pt}.report-matrix-print .matrix-detail{font-size:9pt}
 .report-matrix-print .matrix-identity{position:static!important;left:auto!important}
 .report-matrix-print th{background:#e5eee9!important;color:#17231d!important;font-weight:bold;border-color:#7a9186}
 .report-matrix-print tfoot th,.report-matrix-print tfoot td{font-size:9pt}.report-matrix-print .badge-nis,.report-matrix-print .kelas-badge,.report-matrix-print .report-status{padding:1pt 2pt;color:#17231d!important;background:transparent!important;border:0}
.data td.report-col-name,.report-matrix-print .matrix-nama,.billing-matrix-name{text-align:center!important}.data tfoot th,.data tfoot td{background:#<?= global_report_summary_palette($reportUnitId)[0] ?>!important;color:#<?= global_report_summary_palette($reportUnitId)[1] ?>!important;border-top:2px solid #<?= global_report_summary_palette($reportUnitId)[1] ?>}.data.total-table tbody th,.data.total-table tbody td{background:#<?= global_report_summary_palette($reportUnitId)[1] ?>!important;color:#fff!important;font-weight:bold}.data td.report-col-money{white-space:nowrap}.report-secondary-id,.matrix-detail{font-size:8pt}.total-table{width:320pt!important;max-width:320pt;margin-left:0}.total-table caption{font-size:10pt}
 .footer{font-size:8pt;bottom:-9mm}.signatures{font-size:9pt}.data tbody td{color:#17231d}
}
@media screen{
 body{--bg-surface:#fff;--text-primary:#17231d;--text-secondary:#53616e;--matrix-stripe:#<?= $documentPalette[1] ?>;--unit-table-head-bg:#<?= $documentPalette[0] ?>;--accent:#<?= $documentPalette[0] ?>}
 <?= file_get_contents(__DIR__.'/../assets/css/global_report_matrix.css') ?>
}
<?php if($isCashRecap): ?><?= file_get_contents(__DIR__.'/../assets/css/cash_recap_print.css') ?><?php endif; ?>
<?php if($template==='riwayat-tagihan'){echo file_get_contents(__DIR__.'/../assets/css/billing_history_report.css');echo billing_history_print_styles($format==='pdf');} ?>
<?php if($cleanOutput)echo global_report_clean_styles($format==='pdf'); ?>
<?php if($cleanOutput&&$format==='pdf'): ?>.global-clean-report .footer{display:none!important}<?php endif; ?>
<?php if($template==='riwayat-tagihan'): ?>.footer{text-align:right}.footer:after{content:"Halaman " counter(page)}<?php endif; ?>
</style></head><body id="global-report-workspace" class="global-report-matrix-workspace<?= $template==='riwayat-tagihan'?' billing-history-document':'' ?><?= $cleanOutput?' global-clean-report':'' ?><?= in_array($template,['tabungan-siswa','penerimaan'],true)?' global-clean-address':'' ?><?= $cleanOutput&&global_report_large_address($template)?' global-clean-large-address':'' ?>">
<?= global_report_letterhead($reportUnitId,$format==='pdf') ?>
<div class="title <?= $template==='riwayat-tagihan'?'billing-plain-title':'' ?>"><?php if($template!=='riwayat-tagihan'&&!$hideOutputContext): ?><p>Unit <?= report_e(unit_label($reportUnitId)) ?></p><?php endif; ?><h2><?= report_e(strtoupper($report['title'])) ?></h2><?php if($documentSubtitle!==''): ?><div><?= report_e($documentSubtitle) ?></div><?php endif; ?></div><table class="meta"><tr><td>Dibuat: <?= report_e($generated) ?></td><td style="text-align:right">Petugas: <?= report_e($operator) ?></td></tr></table>

<?php if($isCashRecap):
  $componentRows=$report['component_rows']??($report['component_summary']??[]);
  $componentTitle=$isSavingsCashRecap?'Tabungan':'Komponen Pembayaran';
  $componentTotalLabel=$isSavingsCashRecap?'Mutasi Bersih':'Total Pembayaran';
  $summaryTitle=$isSavingsCashRecap?'Jumlah Transaksi':'Metode Pembayaran';
  $summaryItems=$isSavingsCashRecap
      ? array_map(static fn($item)=>['label'=>$item['label'],'value'=>$item['value'],'type'=>'count'],$report['transaction_summary']??[])
      : array_map(static fn($item)=>['label'=>$item['metode'],'value'=>$item['nominal'],'type'=>'money'],$report['method_summary']??[]);
  $totalLabel=$isSavingsCashRecap?'MUTASI BERSIH':'TOTAL SETORAN';
  $totalValue=$isSavingsCashRecap?(float)($report['mutasi_bersih']??0):(float)($report['total_setoran']??$report['component_total']??0);
?><h3><?= report_e($componentTitle) ?></h3><table class="data report-component-table"><thead><tr><th>No</th><th><?= report_e($componentTitle) ?></th><th>Nominal</th></tr></thead><tbody><?php if(!$componentRows): ?><tr><td colspan="3" style="text-align:center">Tidak ada transaksi pada filter terpilih.</td></tr><?php else: foreach($componentRows as $index=>$component): ?><tr><td class="report-number"><?= $index+1 ?></td><td><?= export_safe_text($component['komponen']) ?></td><td class="money <?= (float)$component['nominal']<0?'negative':'' ?>"><?= global_report_print_money($component['nominal'],!$cleanOutput) ?></td></tr><?php endforeach; endif; ?></tbody><tfoot><tr><th colspan="2"><?= report_e($componentTotalLabel) ?></th><th class="money <?= (float)($report['component_total']??0)<0?'negative':'' ?>"><?= global_report_print_money($report['component_total']??0,!$cleanOutput) ?></th></tr></tfoot></table><section class="cash-recap-closing"><h3><?= report_e($summaryTitle) ?></h3><table class="data report-cash-summary-table"><colgroup><col style="width:64%"><col style="width:36%"></colgroup><thead><tr><th>Ringkasan</th><th>Nilai</th></tr></thead><tbody><?php foreach($summaryItems as $item): ?><tr><td><?= export_safe_text($item['label']) ?></td><td class="money"><?= $item['type']==='money'?global_report_print_money($item['value'],!$cleanOutput):number_format((int)$item['value']) ?></td></tr><?php endforeach; ?></tbody></table><table class="data total-table"><colgroup><col style="width:64%"><col style="width:36%"></colgroup><tbody><tr><th><?= report_e(ucwords(strtolower($totalLabel))) ?></th><td class="money <?= $totalValue<0?'negative':'' ?>"><?= global_report_print_money($totalValue,!$cleanOutput) ?></td></tr></tbody></table><?php endif; ?>
<?php if(!$isCashRecap): ?>
<?php if($template==='riwayat-tagihan'):
    $view=$report['_billing_view'];
    if($format==='pdf'&&count($view['rows'])*(5+count($view['columns']))>4000){
        $pdfMatrixChunks=[];echo '<!--global-matrix-fragments-->';$blocks=array_chunk($view['rows'],80);
        foreach($blocks as $index=>$block)$pdfMatrixChunks[]=billing_history_print_table($view,$block,$index*80,true,$index===count($blocks)-1);
    }else echo billing_history_print_table($view);
?>
<?php elseif($cleanOutput&&$printMatrix): ?>
<?php $cleanBands=$template==='penerimaan'?global_report_receipt_print_bands($printMatrix,$printOrientation):[$printMatrix];
if($format==='pdf'&&(count($cleanBands)>1||count($printMatrix['rows'])*count($printMatrix['columns'])>4000)){
    $pdfMatrixChunks=[];echo '<!--global-matrix-fragments-->';$blocks=array_chunk($printMatrix['rows'],80);
    if(!$blocks)$blocks=[[]];
    foreach($cleanBands as $bandIndex=>$band)foreach($blocks as $i=>$block){
        $heading=count($cleanBands)>1?'<h3>Komponen '.($bandIndex+1).' dari '.count($cleanBands).'</h3>':'';
        $pdfMatrixChunks[]=$heading.global_report_clean_table($band,$block,$i*80,$i===count($blocks)-1);
    }
}else foreach($cleanBands as $bandIndex=>$band){
    if(count($cleanBands)>1)echo '<h3>Komponen '.($bandIndex+1).' dari '.count($cleanBands).'</h3>';
    echo global_report_clean_table($band);
} ?>
<?php elseif($printMatrix): ?>
<?php if($template==='riwayat-tagihan'): ?><div class="billing-export-note">Tanggal Uang PSB mengikuti tanggal data siswa dibuat.</div><?php endif; ?>
<?php if($format!=='pdf'): ?><div class="matrix-screen"><?= global_report_matrix_html($printMatrix) ?></div><?php else: ?>
<?php if(count($printMatrix['rows'])*count($printMatrix['columns'])>4000):
    $pdfMatrixChunks=[];echo '<!--global-matrix-fragments-->';
    foreach(global_report_matrix_bands($printMatrix,$printOrientation) as $bandIndex=>$band){
        $blocks=array_chunk($printMatrix['rows'],80);foreach($blocks as $blockIndex=>$block){
            $chunkMatrix=$printMatrix;if($blockIndex!==count($blocks)-1)$chunkMatrix['subtotals']=[];
            $pdfMatrixChunks[]='<section class="matrix-print-band matrix-print-band-first"><h3>'.report_e($report['title']).' · Kolom '.($bandIndex+1).'</h3>'.global_report_matrix_html($chunkMatrix,$block,$blockIndex*80,$band,true).'</section>';
        }
    }
else: foreach(global_report_matrix_bands($printMatrix,$printOrientation) as $bandIndex=>$band): ?><section class="matrix-print-band<?= $bandIndex===0?' matrix-print-band-first':'' ?>"><h3><?= report_e($report['title']) ?> · Kolom <?= $bandIndex+1 ?></h3><?= global_report_matrix_html($printMatrix,null,0,$band,true) ?></section><?php endforeach; endif; endif; ?>
<?php elseif(isset($report['sections'])): $sectionStart=0;foreach($report['sections'] as $section){echo report_section_html($section,$sectionStart);$sectionStart+=count($section['rows']);} ?>
<?php elseif($template==='riwayat-tagihan'): ?>
<div class="billing-export-note">Tanggal yang dipilih adalah tanggal tagihan dibuat. Untuk Uang PSB, tanggal mengikuti tanggal data siswa dibuat.</div>
<div class="report-standard-scroll"><table class="data billing-export-table">
<thead><tr>
  <th class="billing-number">No</th><th class="billing-nis">NIS</th><th class="billing-name">Nama Siswa</th><th class="billing-class">Kelas</th>
  <?php foreach($billingColumns as $column): ?><th class="billing-component" style="width:<?= $billingColumnWidth ?>%"><?= export_safe_text($column['komponen']) ?></th><?php endforeach; ?>
  <th class="billing-total">Total Tagihan</th>
</tr></thead>
<tbody>
<?php if(!$billingGroups): ?><tr><td colspan="<?= 5+count($billingColumns) ?>" style="text-align:center">Tidak ada data pada filter terpilih.</td></tr>
<?php else: foreach($billingGroups as $index=>$student): $componentMap=array_column($student['components'],null,'komponen_key'); ?>
<tr>
  <td class="billing-number"><?= $index+1 ?></td>
  <td class="billing-nis"><span class="badge-nis"><?= export_safe_text($student['nis']) ?></span><?php if($student['nis_diknas']!==''): ?><small>Diknas <?= export_safe_text($student['nis_diknas']) ?></small><?php endif; ?></td>
  <td class="billing-name"><strong><?= export_safe_text($student['nama']) ?></strong></td>
  <td class="billing-class"><span class="kelas-badge"><?= export_safe_text($student['kelas']) ?></span></td>
  <?php foreach($billingColumns as $column): $component=$componentMap[$column['komponen_key']]??null; ?>
  <td class="billing-component">
    <?php if($component): ?>
      <strong class="billing-export-amount"><?= report_money($component['tagihan']) ?></strong>
    <?php else: ?><div class="billing-export-empty">&mdash;</div><?php endif; ?>
  </td>
  <?php endforeach; ?>
  <td class="billing-total">
    <strong class="billing-export-amount"><?= report_money($student['total_tagihan']) ?></strong>
  </td>
</tr>
<?php endforeach; endif; ?>
</tbody>
</table></div>
<?php else: ?><div class="report-standard-scroll"><table class="data report-detail-table"><thead><tr><th>No</th><?php foreach($report['columns'] as $column): ?><th><?= report_e($column[1]) ?></th><?php endforeach; ?></tr></thead><tbody><?php if(!$report['rows']): ?><tr><td colspan="<?= count($report['columns'])+1 ?>" style="text-align:center">Tidak ada data pada filter terpilih.</td></tr><?php else: foreach($report['rows'] as $index=>$row): ?><tr><td class="report-number"><?= $index+1 ?></td><?php foreach($report['columns'] as $column): $type=$column[2]??'text';$key=$column[0];$value=$row[$key]??''; ?><td class="<?= in_array($type,['money','money_optional'],true)?'money':'' ?> <?= in_array($type,['status','html'],true)||in_array($key,['kelas','jenis','periode'],true)?'report-center':'' ?> <?= is_numeric($value)&&(float)$value<0?'negative':'' ?>"><?= export_cell($value,$type,$row,$key) ?></td><?php endforeach; ?></tr><?php endforeach; endif; ?></tbody></table></div><?php endif; ?>
<?php if($moneyTotals&&($template==='status'||global_report_compact_totals($template))): ?><?= global_report_totals_html($moneyTotals,$template,true,!$cleanOutput) ?><?php elseif($moneyTotals&&$template!=='riwayat-tagihan'): ?><table class="data total-table"><caption>Total Rupiah</caption><tbody><?php foreach($moneyTotals as $total): ?><tr><th><?= report_e($total['label']) ?></th><td class="money <?= (float)$total['value']<0?'negative':'' ?>"><?= global_report_print_money($total['value'],!$cleanOutput) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?><?php endif; ?>
<?php if($isCashRecap): ?><table class="signatures"><tr><td>Kasir/Petugas,<br><br><br><br>(________________________)</td><td>Bagian Keuangan,<br><br><br><br>(________________________)</td></tr></table></section><?php endif; ?><div class="footer"><?php if(!$cleanOutput&&$template!=='riwayat-tagihan'): ?>SistemSPP · Data laporan bersifat live dan mengikuti koreksi transaksi sampai saat laporan dibuat.<?php endif; ?></div><script src="../assets/js/global_report_workspace.js"></script></body></html>
<?php } $html=ob_get_clean();
$safeName=preg_replace('/[^a-z0-9_-]+/i','-',strtolower($template)).'-'.date('Ymd-His');
if(in_array($format,['preview','print'],true)){
    require_once __DIR__.'/../includes/report_preview.php';
    $downloadQuery=$_GET;$downloadQuery['format']='pdf';$downloadQuery['download']='1';$printQuery=$_GET;$printQuery['format']='print';unset($downloadQuery['preview_action']);
    $backQuery=$_GET;unset($backQuery['format'],$backQuery['preview_action']);if($globalScope)$backQuery['rekap']='1';
    render_report_pdf_preview($html,[
        'presentation'=>'global','unit'=>$reportUnitId,
        'document_label'=>'A4 '.($printOrientation==='landscape'?'Lanskap':'Potret').' · Tabel interaktif',
        'print_url'=>'export_global.php?'.filter_build_query($printQuery),
        'title'=>$report['title'],
        'subtitle'=>$documentSubtitle,
        'generated'=>$generated,
        'row_count'=>$matrix?count($matrix['rows']):($template==='riwayat-tagihan'?count($billingGroups):(int)($report['total']??count($report['rows']??[]))),
        'orientation'=>$printOrientation,
        'download_url'=>'export_global.php?'.filter_build_query($downloadQuery),
        'back_url'=>'template.php?'.filter_build_query(array_merge(['template'=>$template],$backQuery)),
        'auto_print'=>$format==='print'||($_GET['preview_action']??'')==='print',
    ]);
}
if($format==='pdf'){
    $renderPdf=static function()use($html,$printOrientation,$pdfMatrixChunks,$cleanOutput){
        if($pdfMatrixChunks!==null){
            [$prefix,$suffix]=explode('<!--global-matrix-fragments-->',$html,2);
            $prefix=str_replace('</head>','<style>.footer:after{content:none!important}</style></head>',$prefix);
            $continuationPrefix=substr($prefix,0,strpos($prefix,'>',strpos($prefix,'<body '))+1);
            $footer=substr($suffix,strpos($suffix,'<div class="footer">'));
            $documents=(static function()use($prefix,$continuationPrefix,$suffix,$footer,$pdfMatrixChunks){foreach($pdfMatrixChunks as $index=>$chunk)yield ($index===0?$prefix:$continuationPrefix).$chunk.($index===count($pdfMatrixChunks)-1?$suffix:$footer);})();
            $bytes=global_report_render_pdf_fragments($documents,$printOrientation,$cleanOutput);
        }else{$options=new \Dompdf\Options();$options->set('isRemoteEnabled',false);$options->set('isHtml5ParserEnabled',true);$options->setDefaultMediaType('print');$options->setChroot(realpath(__DIR__.'/..'));$dompdf=new \Dompdf\Dompdf($options);$dompdf->loadHtml($html,'UTF-8');$dompdf->setPaper('A4',$printOrientation);$dompdf->render();if($cleanOutput)global_report_pdf_page_numbers($dompdf->getCanvas());$bytes=$dompdf->output();}
        report_perf_mark('pdf');return $bytes;
    };
    $artifact=report_artifact_get($artifactIdentity,$artifactModel,'pdf',$renderPdf);
    report_artifact_stream($artifact,$safeName.'.pdf','pdf',($_GET['download']??'1')!=='0');
}
echo $html;
