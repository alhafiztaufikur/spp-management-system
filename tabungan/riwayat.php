<?php
// ============================================
// tabungan/riwayat.php — Riwayat Transaksi Tabungan
// ============================================
session_start();
require_once '../koneksi.php';
require_once '../includes/auth.php';
require_once '../includes/pagination.php';
require_once '../includes/savings_workspace.php';
require_once '../includes/savings_authorization.php';
require_once '../includes/savings_operator.php';
require_once '../includes/history_class_filter.php';
require_once '../includes/migrated_savings.php';
requireRole(['admin', 'kasir', 'bendahara']);
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'&&($_GET['after_save']??'')==='1'){
    require __DIR__.'/../includes/savings_saved.php';exit;
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$prompt=$_SESSION['savings_print_prompt']??null;
unset($_SESSION['savings_print_prompt']);
if(empty($_SESSION['csrf_savings']))$_SESSION['csrf_savings']=bin2hex(random_bytes(32));
require_once __DIR__.'/../includes/read_session.php';
read_session_release();
$operatorOptions=savings_operator_options($koneksi);
try{$operators=history_operator_choices($_GET['operator']??null,$operatorOptions);}
catch(InvalidArgumentException $e){http_response_code(400);exit(savings_e($e->getMessage()));}
$rombelFilter=history_class_filter($koneksi,$_GET);

// Filter
$rawNis = $_GET['nis'] ?? '';
$filter_nis = is_string($rawNis) ? mb_substr(trim($rawNis),0,100) : '';
foreach(['student_id','owner_id'] as $key){
    $id=filter_var($_GET[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($id===false || (isset($_GET['bound_search'])&&$_GET['bound_search']!==$filter_nis))unset($_GET[$key]);
    else $_GET[$key]=$id;
}
unset($_GET['bound_search']);
$dateParam = static function (string $key): string {
    $raw = $_GET[$key.'_manual'] ?? $_GET[$key] ?? '';
    if (!is_string($raw)) return '';
    $value = trim($raw);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) && spp_date_value($value)?->format('Y-m-d') === $value
        ? $value : '';
};
$filter_tanggal_awal = $dateParam('tanggal_awal') ?: date('Y-m-d', strtotime('-1 month'));
$filter_tanggal_akhir = $dateParam('tanggal_akhir') ?: date('Y-m-d');
if ($filter_tanggal_awal > $filter_tanggal_akhir) {
    [$filter_tanggal_awal, $filter_tanggal_akhir] = [$filter_tanggal_akhir, $filter_tanggal_awal];
}
$historyInput = $_GET = array_replace(array_diff_key($_GET,['tanggal_awal_manual'=>true,'tanggal_akhir_manual'=>true]), [
    'nis'=>$filter_nis, 'tanggal_awal'=>$filter_tanggal_awal, 'tanggal_akhir'=>$filter_tanggal_akhir,
    'view'=>($_GET['view']??'')==='archive'?'archive':'active',
]);
$allowedPageSizes = [10, 25, 50];
$perPage = page_size_param('per_page', $allowedPageSizes, 10);
$requestedPage = page_int_param('page');
$periodStart=$filter_tanggal_awal.' 00:00:00';$periodEnd=date('Y-m-d H:i:s',strtotime($filter_tanggal_akhir.' +1 day'));
$requestedSelection=isset($_GET['id'])||isset($_GET['jenis']);
$wantedKind='';$wantedId=0;
if($requestedSelection){
    try{[$wantedKind,$wantedId]=savings_http_identity();}
    catch(InvalidArgumentException $error){http_response_code(400);}
}
$matchSelection=static fn(array $row): bool => (int)$row['id']===$wantedId&&$row['jenis']===$wantedKind;
$archiveView=($_GET['view']??'active')==='archive';
$query=$archiveView
    ? mh_savings_archive_query($koneksi,$historyInput,$rombelFilter,$operators,$periodStart,$periodEnd)
    : mh_savings_read_query($koneksi,$historyInput,$rombelFilter,$operators,$periodStart,$periodEnd,true);
$koneksi->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
try{
    $history=mh_savings_history_page($koneksi,$query,$requestedPage,$perPage,$wantedKind,$wantedId,$archiveView);
}finally{
    $koneksi->rollback();
}
$rows=$history['rows'];$totalHistoryRows=$history['total'];$totalPages=$history['pages'];
$page=$history['page'];$offset=$history['offset'];$historySummary=$history['summary'];
$_GET['page']=$historyInput['page']=$page;
$historyPaginationQuery = pagination_query([
    'tanggal_awal' => $filter_tanggal_awal,
    'tanggal_akhir' => $filter_tanggal_akhir,
    'nis' => $filter_nis,
    'per_page' => $perPage,
    'operator' => $operators,
    'rombel' => $rombelFilter['values'],
    'all_periods'=>($_GET['all_periods']??'')==='1'?'1':null,
    'owner_id'=>max(0,(int)($_GET['owner_id']??0)),
    'student_id'=>max(0,(int)($_GET['student_id']??0)),
    'back_context'=>is_string($_GET['back_context']??null)?$_GET['back_context']:null,
]);

if($archiveView)$historyPaginationQuery['view']='archive';
$total_masuk=(float)$historySummary['total_masuk'];$total_keluar=(float)$historySummary['total_keluar'];
$selectedTransaction=$rows[0]??null;
if($requestedSelection){
    $matching=array_filter($rows,$matchSelection);
    $selectedTransaction=$matching?reset($matching):null;
}
$originBack=$selectedTransaction&&!empty($selectedTransaction['student_id'])?mh_return_url($_GET['back_context']??null,(int)$selectedTransaction['unit_id'],'student',(int)$selectedTransaction['student_id']):null;
$printTransaction=null;
if(is_array($prompt) && (unit_all_readonly() || (int)$prompt['unit_id']===unit_active_id())){$candidate=$selectedTransaction&&(int)$selectedTransaction['id']===(int)$prompt['id']&&$selectedTransaction['jenis']===$prompt['jenis']?$selectedTransaction:savings_transaction($koneksi,(string)$prompt['jenis'],(int)$prompt['id']);if($candidate && $candidate['can_print'])$printTransaction=$candidate;}
unset($historyPaginationQuery['id'],$historyPaginationQuery['jenis']);
$firstShown = $totalHistoryRows > 0 ? $offset + 1 : 0;
$lastShown = $totalHistoryRows > 0 ? min($offset + count($rows), $totalHistoryRows) : 0;
$periodLabel = $filter_tanggal_awal === $filter_tanggal_akhir
    ? spp_date_label($filter_tanggal_awal)
    : spp_date_label($filter_tanggal_awal) . ' - ' . spp_date_label($filter_tanggal_akhir);
if(($_GET['all_periods']??'')==='1')$periodLabel='Semua periode';
?>
<!DOCTYPE html>
<html lang="id" data-palette="<?= unit_palette_for_view(isset($reportUnitId) ? (int)$reportUnitId : null) ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Riwayat Tabungan | SistemSPP</title>
  <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=2" />
<script>(function(){var t=localStorage.getItem('spp_theme')||'light';document.documentElement.setAttribute('data-theme',t);})();</script>
  <link rel="stylesheet" href="../assets/css/style.css?v=unitpalette4&amp;mtime=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" />
  <link rel="stylesheet" href="../assets/css/date_controls.css?v=unitpalette4&amp;mtime=<?= filemtime(__DIR__ . '/../assets/css/date_controls.css') ?>" />
<link rel="stylesheet" href="../assets/css/migrated_history.css?v=<?= filemtime(__DIR__.'/../assets/css/migrated_history.css') ?>">
<link rel="stylesheet" href="../assets/css/savings_workspace.css?v=<?= filemtime(__DIR__.'/../assets/css/savings_workspace.css') ?>">
<link rel="stylesheet" href="../assets/css/history_rombel_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/history_rombel_refinement.css') ?>">
<link rel="stylesheet" href="../assets/css/payment_workspace_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/payment_workspace_refinement.css') ?>"><link rel="stylesheet" href="../assets/css/menu_refinements.css?v=<?= filemtime(__DIR__.'/../assets/css/menu_refinements.css') ?>"><link rel="stylesheet" href="../assets/css/desktop_transaction_refinements.css?v=<?= filemtime(__DIR__.'/../assets/css/desktop_transaction_refinements.css') ?>"></head>
<body class="ui-time-polish savings-history-page">
<div class="bg-orbs"><div class="orb orb-1"></div><div class="orb orb-2"></div><div class="orb orb-3"></div></div>
<div class="layout">
  <?php include '../includes/sidebar.php'; ?>

  <main class="main-content">
    <div class="topbar">
      <button class="sidebar-toggle" onclick="toggleSidebar()" id="btn-sidebar-toggle">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
      </button>
      <div class="topbar-title">
        <h2>Riwayat Tabungan</h2>
        <span class="breadcrumb">SistemSPP / Tabungan / Riwayat</span>
      </div>
      <div class="clock-badge" id="liveClock">--:--:--</div>
    </div>

    <?php if ($flash): ?>
    <div id="flash-msg" class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'error' ?>" style="margin:16px 20px 0;">
      <?= htmlspecialchars($flash['msg']) ?>
    </div>
    <?php endif; ?>

    <div class="page-content sw-page">

<div class="sw-stats"><?php foreach([['up',$total_masuk,$archiveView?'Total Masuk (Arsip)':'Total Masuk','is-in'],['down',$total_keluar,$archiveView?'Total Keluar (Arsip)':'Total Keluar','is-out'],['document',$totalHistoryRows,'Total Transaksi','is-count']] as $stat): ?><div class="sw-card sw-stat <?= $stat[3] ?>"><span class="sw-head-icon"><?= savings_icon($stat[0]) ?></span><div><strong><?= $stat[0]==='document'?number_format($stat[1]):savings_money($stat[1]) ?></strong><small><?= $stat[2] ?></small></div></div><?php endforeach; ?></div>
<?php if($originBack): ?><p><a class="btn btn-ghost" href="../<?= savings_e($originBack) ?>">Kembali ke Data Siswa</a></p><?php endif; ?><section class="sw-card sw-filter-card">        <form method="GET" class="sw-filter-form"><input type="hidden" name="view" value="<?= $archiveView?'archive':'active' ?>">

          <div class="field-row report-date-range-field"><label class="field-label">Tanggal Transaksi</label><div class="report-date-range-control report-date-range-picker" data-range-picker data-empty-label="<?= htmlspecialchars($periodLabel) ?>"><input type="hidden" name="tanggal_awal" value="<?= htmlspecialchars($filter_tanggal_awal) ?>"><input type="hidden" name="tanggal_akhir" value="<?= htmlspecialchars($filter_tanggal_akhir) ?>"><button type="button" class="report-date-range-button" aria-expanded="false"><span class="report-date-range-icon" aria-hidden="true"><?= spp_calendar_icon() ?></span><span class="report-date-range-value"><?= htmlspecialchars($periodLabel) ?></span></button><div class="report-date-range-popover" hidden><label><span>Mulai</span><input type="date" value="<?= htmlspecialchars($filter_tanggal_awal) ?>" data-range-start></label><label><span>Sampai</span><input type="date" value="<?= htmlspecialchars($filter_tanggal_akhir) ?>" data-range-end></label><div class="report-date-range-popover-actions"><button type="button" class="btn btn-primary btn-sm" data-range-apply>Terapkan</button></div></div></div></div><div class="field-row sw-filter-student"><label class="field-label" for="savings-history-student">Cari Nama / NIS / Identitas Sumber</label><div class="search-box"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg><input type="text" id="savings-history-student" name="nis" placeholder="Ketik nama, NIS, atau NIS Diknas..." value="<?= savings_e($filter_nis) ?>" maxlength="100" autocomplete="off">
            <?php foreach(['owner_id','student_id'] as $identityKey): if(!empty($_GET[$identityKey])): ?><input type="hidden" name="<?= $identityKey ?>" value="<?= (int)$_GET[$identityKey] ?>"><?php endif; endforeach; ?>
            <input type="hidden" name="bound_search" value="<?= savings_e($filter_nis) ?>">
          </div></div><?php history_operator_field($operatorOptions,'savings-history-operator'); history_class_field($rombelFilter,'savings-history-rombel'); ?><div class="field-row tabungan-filter-page">
            <label class="field-label" for="history-per-page">Per Halaman</label>
            <select class="field-input field-select" id="history-per-page" name="per_page" aria-label="Jumlah transaksi tabungan per halaman">
              <?php foreach ($allowedPageSizes as $pageSize): ?>
              <option value="<?= $pageSize ?>" <?= $perPage === $pageSize ? 'selected' : '' ?>><?= $pageSize ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="sw-history-filter-submit" role="group" aria-label="Terapkan filter">
            <button type="submit" class="btn btn-primary">Tampilkan Rekap</button>
            <a href="riwayat.php" class="btn btn-ghost">Reset</a>
          </div>
          <div class="sw-filter-actions">
            <div class="sw-toolbar-group sw-toolbar-filter" role="group" aria-label="Filter riwayat">
              <a class="btn btn-ghost" href="riwayat.php?<?= savings_e(http_build_query(array_replace($historyPaginationQuery,['all_periods'=>'1','page'=>1]))) ?>">Semua Periode</a>
              <a class="btn btn-ghost" href="riwayat.php?<?= savings_e(http_build_query(array_replace($historyPaginationQuery,['view'=>$archiveView?'active':'archive','page'=>1]))) ?>"><?= $archiveView?'Transaksi Aktif':'Arsip Transaksi' ?></a>
            </div>
            <?php if(!$archiveView&&hasRole(['admin','kasir'])): ?>
            <div class="sw-toolbar-group sw-toolbar-export" role="group" aria-label="Ekspor dan cetak">
              <a class="btn btn-ghost" href="export_history.php?<?= savings_e(http_build_query(array_replace($historyPaginationQuery,['page'=>$page,'format'=>'xlsx']))) ?>">Excel - Semua Hasil</a>
              <a class="btn btn-ghost" href="export_history.php?<?= savings_e(http_build_query(array_replace($historyPaginationQuery,['page'=>$page,'format'=>'pdf']))) ?>">Cetak Halaman Ini</a>
              <a class="btn btn-ghost" href="<?= savings_e('../laporan/template.php?'.http_build_query(['template'=>'tabungan-siswa','tanggal_awal'=>$filter_tanggal_awal,'tanggal_akhir'=>$filter_tanggal_akhir,'q'=>$filter_nis,'student_id'=>$_GET['student_id']??0,'owner_id'=>$_GET['owner_id']??0,'all_periods'=>$_GET['all_periods']??'0','kelas'=>$rombelFilter['values'],'operator'=>$operators,'siswa_status'=>'all'])) ?>"><?= savings_icon('print') ?>Cetak Laporan</a>
            </div>
            <?php endif; ?>
          </div>
          <noscript><label>Tanggal mulai<input class="field-input" type="date" name="tanggal_awal_manual" value="<?= savings_e($filter_tanggal_awal) ?>"></label><label>Tanggal akhir<input class="field-input" type="date" name="tanggal_akhir_manual" value="<?= savings_e($filter_tanggal_akhir) ?>"></label></noscript>
        </form></section>
<?php include __DIR__.'/../includes/savings_history_list.php'; ?>
      <?php mh_account_recap($koneksi,$historyInput); ?>

    </div>
  </main>
</div>
<div class="toast" id="toast"><span id="toast-icon"></span><span id="toast-msg"></span></div>
<script defer src="../assets/js/date_format.js?v=<?= filemtime(__DIR__ . '/../assets/js/date_format.js') ?>"></script>
  <script defer src="../assets/js/app.js?v=<?= filemtime(__DIR__ . '/../assets/js/app.js') ?>"></script>

<script defer src="../assets/js/savings_history.js?v=<?= filemtime(__DIR__.'/../assets/js/savings_history.js') ?>"></script>
<?php if(is_file(__DIR__.'/../assets/js/savings_correction.js')): ?><script defer src="../assets/js/savings_correction.js?v=<?= filemtime(__DIR__.'/../assets/js/savings_correction.js') ?>"></script><?php endif; ?>
<script defer src="../assets/js/correction_datetime.js?v=<?= filemtime(__DIR__.'/../assets/js/correction_datetime.js') ?>"></script></body>
</html>
