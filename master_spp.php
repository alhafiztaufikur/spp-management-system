<?php
session_start();
require_once 'koneksi.php';
require_once 'includes/auth.php';
require_once 'includes/spp_billing.php';
require_once 'includes/filter_choices.php';
require_once 'includes/spp_rate_confirmation.php';
require_once 'includes/spp_advance.php';
require_once 'includes/master_year_limit.php';
require_once 'includes/spp_publish_request.php';
requireRole(['admin', 'kasir']);
if (!spp_billing_schema_ready($koneksi)) die('Schema Master SPP belum tersedia. Hubungi operator untuk migrasi skema.');
if (empty($_SESSION['csrf_master_spp'])) $_SESSION['csrf_master_spp']=bin2hex(random_bytes(32));
if (empty($_SESSION['csrf_prior_debt'])) $_SESSION['csrf_prior_debt']=bin2hex(random_bytes(32));

function mspp_e($value): string { return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8'); }
function mspp_money($value): string {
    $amount = round((float)$value, 2);
    return number_format($amount, floor($amount) === $amount ? 0 : 2, ',', '.');
}
function mspp_redirect(string $year): void { header('Location: master_spp.php?tahun='.urlencode($year));exit; }
function mspp_read_year(mysqli $db, string $label): array {
    $stmt = $db->prepare('SELECT mst.id,mst.status,mst.published_at,mst.closed_at,ta.id tahun_ajaran_id,ta.label,
        COALESCE((SELECT MAX(a.id) FROM spp_audit_log a WHERE a.master_spp_tahun_id=mst.id),0) audit_version,
        EXISTS(SELECT 1 FROM tagihan_spp ts WHERE ts.master_spp_tahun_id=mst.id AND ts.rencana_masuk_id IS NULL) AS has_bills
        FROM tahun_ajaran ta LEFT JOIN master_spp_tahun mst ON mst.tahun_ajaran_id=ta.id
        WHERE ta.label=? LIMIT 1');
    $stmt->bind_param('s', $label); $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    return $row && (int)($row['id'] ?? 0) > 0
        ? $row : ['id'=>0, 'tahun_ajaran_id'=>(int)($row['tahun_ajaran_id'] ?? 0),
            'label'=>$label, 'status'=>'draft'];
}

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$rawYear = $isPost ? ($_POST['tahun_ajaran'] ?? null) : ($_GET['tahun'] ?? du_current_academic_year());
$selectedYear = is_string($rawYear) ? trim($rawYear) : '';
try {
    $selectedYear=du_normalize_academic_year($selectedYear);
} catch (Throwable $e) {
    if ($isPost) {
        $_SESSION['flash']=['type'=>'error','msg'=>'Tahun ajaran pada formulir tidak valid. Muat ulang halaman.'];
        mspp_redirect(du_current_academic_year());
    }
    $selectedYear=du_current_academic_year();
}
master_year_check($selectedYear, 'master_spp.php', 'SPP', $_SESSION['csrf_master_spp']);
$master=mspp_read_year($koneksi,$selectedYear);$masterId=(int)$master['id'];
if (!$isPost && array_key_exists('tarif_siswa', $_GET)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    session_write_close();
    try {
        if (($_GET['unit_tarif'] ?? null) !== (string)unit_active_id()) {
            throw new DomainException('Unit formulir sudah berubah. Muat ulang Master SPP.');
        }
        $id = filter_var($_GET['tarif_siswa'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1], 'flags'=>FILTER_REQUIRE_SCALAR]);
        $student = $id ? hp_one($koneksi, 'SELECT NO_INDUK FROM siswa WHERE id=?', [$id]) : null;
        if (!$masterId || !$student || !sct_ready($koneksi)) throw new DomainException('Tarif siswa tidak tersedia pada tahun atau unit ini.');
        $GLOBALS['lb_read_projection'][$koneksi->thread_id] = true;
        lb_master_read($koneksi, $selectedYear, 'spp', [(string)$student['NO_INDUK']]);
        $context = sct_context_for_student($koneksi, $masterId, $id);
        echo json_encode(['ok'=>true, 'context'=>$context, 'rate_version'=>spp_master_rate_version($master, spp_master_rates($koneksi,$masterId))], JSON_THROW_ON_ERROR);
    } catch (RuntimeException $e) {
        http_response_code($e instanceof mysqli_sql_exception ? 500 : 409);
        echo json_encode(['ok'=>false, 'message'=>$e instanceof mysqli_sql_exception?'Rincian tarif belum dapat dibuka.':$e->getMessage()], JSON_THROW_ON_ERROR);
    } catch (DomainException $e) {
        http_response_code(422);
        echo json_encode(['ok'=>false, 'message'=>$e->getMessage()], JSON_THROW_ON_ERROR);
    }
    exit;
}
$flash=$_SESSION['flash']??null;unset($_SESSION['flash']);
$studentTariffRequest=$isPost&&is_string($_POST['aksi']??null)&&in_array($_POST['aksi'],['simpan_tarif_siswa','reset_tarif_siswa'],true);

if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!is_string($_POST['csrf_token']??null)||!hash_equals($_SESSION['csrf_master_spp'],$_POST['csrf_token']))throw new RuntimeException('Permintaan tidak valid atau sesi telah kedaluwarsa.');
        $action=$_POST['aksi']??'';if(!is_string($action))throw new RuntimeException('Aksi Master SPP tidak valid.');
        $guarded=in_array($action,['simpan_tarif','ubah_tarif_terbit','terbitkan'],true);
        if($guarded){
            $oldRates=spp_master_rates($koneksi,$masterId);$newRates=$oldRates;
            if(!is_string($_POST['expected_rate_version']??null))throw new RuntimeException('Versi tarif tidak valid. Muat ulang halaman.');
            if($action==='terbitkan'){
                $publicationInputs=spp_publish_selection($_POST);
                $_SESSION['spp_publish_inputs'][unit_active_id().'|'.$selectedYear]=$publicationInputs;
            }
            if($action==='simpan_tarif'&&!spp_master_rates_editable($master))throw new RuntimeException('Tarif terkunci. Gunakan Edit Tarif untuk koreksi tarif terbit.');
            if($action==='ubah_tarif_terbit'&&$master['status']!=='published')throw new RuntimeException('Buka kembali tahun sebelum mengoreksi tarif terbit.');
            if($action==='terbitkan'&&$master['status']==='closed')throw new RuntimeException('Tahun SPP sudah ditutup.');
            if($action!=='terbitkan'){
                $amounts=$_POST['jumlah']??[];if(!is_array($amounts))throw new RuntimeException('Tarif tidak valid.');
                [$first,$last]=unit_level_bounds();foreach(range($first+1,$last) as $level){$raw=$amounts[$level]??'0';if(!is_string($raw)&&!is_int($raw))throw new RuntimeException('Tarif tidak valid.');$newRates[$level]=(float)sct_amount((string)$raw);if($newRates[$level]<=0)throw new RuntimeException('Lengkapi tarif positif kelas '.$level.'.');}
            }else{
                [$firstLevel]=unit_level_bounds();
                foreach($oldRates as $level=>$amount){
                    if($level!==$firstLevel&&$amount<=0)throw new RuntimeException('Lengkapi tarif dasar kelas '.$level.' sebelum menerbitkan.');
                }
            }
            spp_assert_rate_version($_POST['expected_rate_version'],$master,$oldRates);
            $confirmation=$action==='terbitkan'?'confirm_spp_publish':'confirm_rate_change';
            if(($action!=='terbitkan'||$master['status']==='draft')&&($_POST[$confirmation]??'0')!=='1'){
                $_SESSION['spp_rate_inputs'][unit_active_id().'|'.$selectedYear]=['action'=>$action,'rates'=>$newRates];
                spp_rate_confirmation_screen($_POST,$oldRates,$newRates,$action);
            }
        }
        if($studentTariffRequest)$koneksi->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $koneksi->begin_transaction();
        $master=spp_master_ensure_year($koneksi,$selectedYear,true);$masterId=(int)$master['id'];
        if($guarded){$master=spp_master_state($koneksi,$masterId,true);spp_assert_rate_version((string)$_POST['expected_rate_version'],$master,spp_master_rates($koneksi,$masterId,true));}
        if (in_array($action,['tutup','buka'],true) && array_key_exists('expected_rate_version',$_POST)) {
            if (!is_string($_POST['expected_rate_version'])) throw new DomainException('Versi tahun SPP tidak valid. Muat ulang halaman.');
            spp_assert_rate_version($_POST['expected_rate_version'],spp_master_state($koneksi,$masterId,true),spp_master_rates($koneksi,$masterId,true));
        }
        if($studentTariffRequest){
            if(!is_string($_POST['expected_rate_version']??null))throw new DomainException('Versi tahun SPP tidak valid. Muat ulang halaman.');
            spp_assert_rate_version($_POST['expected_rate_version'],spp_master_state($koneksi,$masterId,true),spp_master_rates($koneksi,$masterId,true));
            $studentId=filter_var($_POST['student_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!$studentId||!is_string($_POST['start_period']??null)||!is_string($_POST['expected_student_version']??null))throw new DomainException('Data tarif siswa tidak valid.');
            $amount=$action==='reset_tarif_siswa'?null:sct_amount($_POST['nominal_akhir']??null);
            $reason=$action==='reset_tarif_siswa'?'Pengembalian tarif bawaan melalui Master Penerbitan SPP.':'Penerapan tarif khusus melalui Master Penerbitan SPP.';
            $result=sct_save($koneksi,$masterId,(int)$studentId,$_POST['start_period'],$amount,$reason,$_POST['expected_student_version']);
        }elseif($action==='ubah_tarif_terbit'){
            $result=spp_master_correct_published_rates($koneksi,$masterId,$newRates,(string)$_POST['expected_rate_version'],($_POST['confirm_rate_change']??'0')==='1');
            if($selectedYear===du_next_year())$result['publication']=spa_complete_year($koneksi,$masterId);
            $_SESSION['flash']=['type'=>'success','msg'=>'Perubahan tarif tersimpan. '.$result['bills_updated'].' tagihan diperbarui; '.$result['bills_locked'].' tagihan dipertahankan.'];
        }elseif($action==='simpan_tarif'){
            $result=spp_master_save_rates($koneksi,$masterId,$newRates);
            $publication=$selectedYear===du_next_year()?spa_complete_year($koneksi,$masterId):null;
            $_SESSION['flash']=['type'=>'success','msg'=>$publication?'Tarif tersimpan dan tagihan SPP–Komite dilengkapi untuk '.$publication['students'].' siswa.':'Tarif dasar SPP tersimpan.'];
        }elseif($action==='terbitkan'){
            $students=$publicationInputs['students'];
            if (($_POST['confirm_previous_debt'] ?? '0') !== '1') {
                require_once 'includes/reports.php';
                if (report_prior_debt_summary($koneksi,$selectedYear,$students)['has_debt']) {
                    $koneksi->rollback();spp_rate_confirmation_screen($_POST,$oldRates,$oldRates,'tunggakan');
                }
            }
            $result=spp_publish_students($koneksi,$masterId,$students,$publicationInputs['starts']);
            $message=$result['created'].' tagihan SPP baru diterbitkan; '.$result['existing'].' tagihan existing dipertahankan; '.($result['legacy_covered']??0).' periode dengan keputusan Legacy dipertahankan. Kredit pembayaran lama diperhitungkan pada bulannya.';
            if($result['ineligible'])$message.=' '.count($result['ineligible']).' siswa dilewati karena penempatannya belum valid.';
            $_SESSION['flash']=['type'=>$result['ineligible']?'warning':'success','msg'=>$message];
        }elseif($action==='tutup'){
            if($master['status']!=='published')throw new RuntimeException('Hanya tahun SPP berstatus Terbit yang dapat ditutup.');
            $stmt=$koneksi->prepare("UPDATE master_spp_tahun SET status='closed',closed_at=NOW() WHERE id=?");$stmt->bind_param('i',$masterId);$stmt->execute();$stmt->close();
            spp_write_audit($koneksi,$masterId,null,'tutup_tahun',['status'=>'published'],['status'=>'closed']);
            $_SESSION['flash']=['type'=>'success','msg'=>'Tahun SPP ditutup. Tunggakan tetap dapat dibayar, sedangkan tarif telah dikunci.'];
        }elseif($action==='buka'){
            if($master['status']!=='closed')throw new RuntimeException('Hanya tahun SPP tertutup yang dapat dibuka kembali.');
            $stmt=$koneksi->prepare("UPDATE master_spp_tahun SET status='published',closed_at=NULL WHERE id=?");$stmt->bind_param('i',$masterId);$stmt->execute();$stmt->close();
            spp_write_audit($koneksi,$masterId,null,'buka_tahun',['status'=>'closed'],['status'=>'published']);
            $_SESSION['flash']=['type'=>'success','msg'=>'Tahun SPP dibuka kembali.'];
        }elseif($action==='batalkan_mulai_bulan'){
            throw new DomainException('Pembatalan tagihan mengikuti keputusan OUT di Data Siswa. Muat ulang halaman.');
        }else throw new RuntimeException('Aksi Master SPP tidak dikenali.');
        if($studentTariffRequest)$studentTariffResponse=json_encode(['ok'=>true,'result'=>$result,'context'=>sct_context_for_student($koneksi,$masterId,(int)$studentId),'year_summary'=>sct_year_summary($koneksi,$masterId,$selectedYear),'rate_version'=>spp_master_rate_version(spp_master_state($koneksi,$masterId,true),spp_master_rates($koneksi,$masterId,true))],JSON_THROW_ON_ERROR);
        $koneksi->commit();
        if($studentTariffRequest){header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');echo $studentTariffResponse;exit;}
        unset($_SESSION['spp_rate_inputs'][unit_active_id().'|'.$selectedYear],$_SESSION['spp_publish_inputs'][unit_active_id().'|'.$selectedYear]);
    }catch(Throwable $e){try{$koneksi->rollback();}catch(Throwable $ignored){}
        if($studentTariffRequest){http_response_code($e instanceof mysqli_sql_exception?409:422);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'message'=>$e instanceof mysqli_sql_exception?'Data sedang berubah atau belum dapat disimpan. Muat ulang dan periksa kembali.':$e->getMessage()],JSON_THROW_ON_ERROR);exit;}
        if(in_array($action??'',['simpan_tarif','ubah_tarif_terbit'],true)&&isset($newRates))$_SESSION['spp_rate_inputs'][unit_active_id().'|'.$selectedYear]=['action'=>$action,'rates'=>$newRates];
        $_SESSION['flash']=['type'=>'error','msg'=>($e instanceof mysqli_sql_exception && in_array($e->getCode(),[1205,1213],true))?'Data sedang berubah. Periksa kembali tarif sebelum mencoba lagi.':$e->getMessage()];}

    mspp_redirect($selectedYear);
}

if(($_SERVER['REQUEST_METHOD']??'')==='GET')$GLOBALS['lb_read_projection'][$koneksi->thread_id]=true;
if(($_GET['cancel_tarif']??'')==='1')unset($_SESSION['spp_rate_inputs'][unit_active_id().'|'.$selectedYear]);
$publishDraft=$_SESSION['spp_publish_inputs'][unit_active_id().'|'.$selectedYear]??['students'=>[],'starts'=>[]];unset($_SESSION['spp_publish_inputs'][unit_active_id().'|'.$selectedYear]);
$rateDraft=$_SESSION['spp_rate_inputs'][unit_active_id().'|'.$selectedYear]??null;unset($_SESSION['spp_rate_inputs'][unit_active_id().'|'.$selectedYear]);
require_once __DIR__.'/includes/read_session.php';read_session_release();
$rates=spp_master_rates($koneksi,$masterId);[$firstLevel,$lastLevel]=unit_level_bounds();
$ratesEditable=spp_master_rates_editable($master);$rateVersion=spp_master_rate_version($master,$rates);
$rateEditing=$master['status']==='published'&&(($_GET['edit_tarif']??'')==='1'||($rateDraft['action']??'')==='ubah_tarif_terbit');
$rateValues=$rateDraft&&in_array($rateDraft['action'],['simpan_tarif','ubah_tarif_terbit'],true)?$rateDraft['rates']:$rates;
$years=[];$currentStart=(int)substr(du_current_academic_year(),0,4);for($offset=-2;$offset<=3;$offset++){$start=$currentStart+$offset;$label=$start.'/'.($start+1);$years[$label]=$label;}$res=$koneksi->query('SELECT label FROM tahun_ajaran ORDER BY label DESC');while($r=$res->fetch_assoc())$years[$r['label']]=$r['label'];krsort($years);
$rosterEvidence=[];$students=array_values(spa_roster($koneksi,$selectedYear,$rosterEvidence));
$tariffBills=$masterId ? sct_master_read_bills($koneksi,$masterId) : [];
lb_master_read($koneksi,$selectedYear,'spp',array_merge(array_column($students,'no_induk'),array_keys($tariffBills)));
$studentTariffReady=$masterId>0&&$students&&sct_ready($koneksi);
if ($students) lop_preview_tariffs($koneksi);
$tariffCoverage=$rosterEvidence['spp']??['coverage'=>[]];
$periods=spp_academic_periods($selectedYear);
$periodLabels=array_column($periods,'label','bulan');
$advanceYear=$selectedYear===du_next_year();
$selectedDraft=array_fill_keys($publishDraft['students'],true);
$rombelChoices=[];foreach($students as $student)$rombelChoices[(string)$student['kelas_rombel_snapshot']]=(string)$student['kelas_rombel_snapshot'];
ksort($rombelChoices);
filter_register('rombel_filter',$_GET['rombel_filter']??null,$rombelChoices);filter_output_start();
$stats=['bills'=>0,'paid_bills'=>0,'unpaid_bills'=>0];$legacyPaidBills=0;
foreach($tariffBills as $monthlyBills)foreach($monthlyBills as $b){
    $stats['bills']++;$paid=(float)$b['paid']+.001>=(float)$b['nominal_tagihan'];
    if($paid)$stats['paid_bills']++;
    elseif($b['status']==='open'){
        $stats['unpaid_bills']++;
        if((float)$b['paid']+lb_spp_credit($koneksi,$b['no_induk'],$b['bulan'],$b['tahun'])+.001>=(float)$b['nominal_tagihan'])$legacyPaidBills++;
    }
}
$stats['paid_bills']=$stats['bills']?(string)$stats['paid_bills']:null;
$stats['unpaid_bills']=$stats['bills']?(string)$stats['unpaid_bills']:null;
if($legacyPaidBills){$stats['paid_bills']+=$legacyPaidBills;$stats['unpaid_bills']-=$legacyPaidBills;}


require_once __DIR__ . '/includes/master_workspace_ui.php';
$activeYearStudents = array_values(array_filter($students, static fn(array $student): bool => (int)$student['is_active'] === 1));
$activeStudentCount = count($activeYearStudents);
$publishedStudentCount = count(array_filter($activeYearStudents, static fn(array $student): bool => $student['billing_complete']));
$pendingStudentCount = $activeStudentCount - $publishedStudentCount;
$publishedPercent = $activeStudentCount ? (int)round(100 * $publishedStudentCount / $activeStudentCount) : 0;
$pendingPercent = $activeStudentCount ? (int)round(100 * $pendingStudentCount / $activeStudentCount) : 0;
$yearStart = (int)substr($selectedYear, 0, 4);
?>
<!doctype html>
<html lang="id" data-palette="<?= unit_palette_for_view(isset($reportUnitId) ? (int)$reportUnitId : null) ?>">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Master Penerbitan SPP | SistemSPP</title>
  <link rel="icon" href="assets/img/favicon.png?v=2">
  <link rel="stylesheet" href="assets/css/style.css?v=unitpalette5&amp;mtime=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
  <link rel="stylesheet" href="assets/css/date_controls.css?v=unitpalette5&amp;mtime=<?= filemtime(__DIR__ . '/assets/css/date_controls.css') ?>">
  <link rel="stylesheet" href="assets/css/master_spp.css?v=<?= filemtime(__DIR__ . '/assets/css/master_spp.css') ?>">
  <link rel="stylesheet" href="assets/css/workspace_readability.css?v=<?= filemtime(__DIR__ . '/assets/css/workspace_readability.css') ?>">
  <script>if (location.hash === '#spp-rate-panel') document.documentElement.dataset.sppInitialTab = 'rates';</script>
  <script>(function(){var t=localStorage.getItem('spp_theme')||'light';document.documentElement.setAttribute('data-theme',t);})();</script>
</head>
<body data-readable-workspace="master-spp">
<div class="layout">
<?php include 'includes/sidebar.php'; ?>
<main class="main-content spp-workspace">
  <div class="topbar">
    <button class="sidebar-toggle" onclick="toggleSidebar()" aria-label="Buka navigasi"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M3 12h18M3 18h18"/></svg></button>
    <div class="topbar-title"><h2>Master Penerbitan SPP</h2><span class="breadcrumb">SistemSPP / Data Master / SPP</span></div>
    <div class="clock-badge" id="liveClock">--:--:--</div>
  </div>
  <?php if ($flash): ?><div class="alert alert-<?= mspp_e($flash['type']) ?>" id="flash-msg"><?= mspp_e($flash['msg']) ?></div><?php endif; ?>
  <script>window.priorDebtForms=[{id:'spp-publish-form',scope:'selected',csrf:<?= json_encode($_SESSION['csrf_prior_debt']) ?>}];</script>
  <script src="assets/js/prior-debt-warning.js?v=<?= filemtime(__DIR__ . '/assets/js/prior-debt-warning.js') ?>"></script>
  <?php include 'includes/prior_debt_modal.php'; include 'includes/spp_warning_modal.php'; ?>
  <div class="spp-workspace-content">
    <header class="spp-page-heading">
      <div class="spp-heading-copy"><span class="breadcrumb">Beranda <span aria-hidden="true">&rsaquo;</span> Penerbitan SPP</span><h1>Penerbitan SPP Juli–Juni</h1><p><?= $selectedYear===du_next_year()?'Siapkan SPP–Komite tahun berikutnya tanpa menunggu penempatan rombel.':'Terbitkan tagihan SPP untuk siswa yang memiliki penempatan pada tahun ajaran ini.' ?></p></div>
      <div class="spp-year-picker">
        <div class="spp-year-control">
          <a class="spp-icon-button" href="master_spp.php?tahun=<?= urlencode(($yearStart - 1) . '/' . $yearStart) ?>" aria-label="Tahun ajaran sebelumnya"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m14 6-6 6 6 6"/></svg></a>
          <form method="get"><label class="spp-sr-only" for="spp-year-choice">Tahun ajaran</label><select class="field-input field-select" id="spp-year-choice" name="tahun" data-master-year-choice="<?= mspp_e($selectedYear) ?>">
          <?php foreach ($years as $year): ?><option value="<?= mspp_e($year) ?>" <?= $year === $selectedYear ? 'selected' : '' ?>><?= mspp_e($year) ?></option><?php endforeach; ?>
          </select><noscript><button type="submit" class="btn btn-ghost">Tampilkan</button></noscript></form>
          <a class="spp-icon-button" href="master_spp.php?tahun=<?= urlencode(($yearStart + 1) . '/' . ($yearStart + 2)) ?>" data-master-year-link="<?= ($yearStart + 1) . '/' . ($yearStart + 2) ?>" aria-label="Tahun ajaran berikutnya"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m10 6 6 6-6 6"/></svg></a>
        </div>
        <span data-sct-year-status class="recap-status <?= $master['status'] === 'draft' ? 'is-partial' : ($master['status'] === 'published' ? 'is-paid' : 'is-unpaid') ?>"><?= mspp_e(strtoupper($master['status'])) ?></span>
      </div>
    </header>
    <section class="spp-summary-grid" aria-label="Ringkasan penerbitan SPP">
      <div class="spp-summary-card"><div><span>Total Siswa Aktif</span><strong data-sct-summary="active"><?= number_format($activeStudentCount) ?></strong><small>Siswa aktif pada tahun ajaran ini.</small></div></div>
      <div class="spp-summary-card"><div><span>Sudah Diterbitkan</span><strong data-sct-summary="published"><?= number_format($publishedStudentCount) ?></strong><div class="spp-progress-row"><div class="spp-progress-track"><span data-sct-progress="published" style="width:<?= $publishedPercent ?>%"></span></div><small data-sct-percent="published"><?= $publishedPercent ?>%</small></div><small>Siswa aktif dengan catatan tagihan.</small></div></div>
      <div class="spp-summary-card spp-summary-pending"><div><span>Belum Diterbitkan</span><strong data-sct-summary="pending"><?= number_format($pendingStudentCount) ?></strong><div class="spp-progress-row"><div class="spp-progress-track"><span data-sct-progress="pending" style="width:<?= $pendingPercent ?>%"></span></div><small data-sct-percent="pending"><?= $pendingPercent ?>%</small></div><small>Siswa aktif tanpa catatan tagihan.</small></div></div>
      <div class="spp-summary-card"><div><span>Total Tagihan</span><strong data-sct-summary="bills"><?= number_format((int)($stats['bills'] ?? 0)) ?></strong><small data-sct-unpaid><?= number_format((int)($stats['unpaid_bills'] ?? 0)) ?> tagihan belum bayar.</small></div></div>
    </section>
    <div class="spp-workspace-grid">
      <section class="main-card master-modern-card spp-main-panel">
        <nav class="spp-workspace-tabs" aria-label="Bagian Master SPP">
          <a href="#spp-rate-panel" data-spp-tab="rates"><?= master_workspace_icon('coins') ?>Tarif SPP</a>
          <a href="#spp-students-panel" data-spp-tab="students"><?= master_workspace_icon('students') ?>Pilih Siswa</a>
        </nav>
        <section class="spp-tab-panel" id="spp-rate-panel" data-spp-panel="rates">
          <div class="spp-section-heading"><h2>Tarif Dasar per Tingkat</h2></div>
          <form method="post" id="spp-rate-form" data-status="<?= mspp_e($master['status']) ?>" data-advance="<?= $selectedYear===du_next_year()?'true':'false' ?>" data-editing="<?= $rateEditing?'true':'false' ?>">
            <input type="hidden" name="csrf_token" value="<?= mspp_e($_SESSION['csrf_master_spp']) ?>"><input type="hidden" name="aksi" value="<?= $master['status']==='published'?'ubah_tarif_terbit':'simpan_tarif' ?>"><input type="hidden" name="expected_rate_version" value="<?= mspp_e($rateVersion) ?>"><input type="hidden" name="confirm_rate_change" value="0"><input type="hidden" name="tahun_ajaran" value="<?= mspp_e($selectedYear) ?>">
            <div class="spp-rate-grid">
              <?php for ($i = $firstLevel+1; $i <= $lastLevel; $i++): ?>
              <label class="field-row spp-grade-rate"><span class="spp-grade-roman" aria-hidden="true"><?= master_workspace_roman($i) ?></span><span class="field-label">Kelas <?= $i ?></span><input class="field-input rupiah-input" name="jumlah[<?= $i ?>]" inputmode="decimal" data-original="<?= mspp_e($rates[$i]) ?>" data-level="<?= $i ?>" value="<?= $rateValues[$i] > 0 ? mspp_money($rateValues[$i]) : '' ?>" placeholder="Rp 0" required <?= (!$ratesEditable&&!$rateEditing) ? 'disabled' : '' ?>></label>
              <?php endfor; ?>
            </div>
            <div class="action-bar spp-rate-actions">
            <?php if ($ratesEditable || $master['status']==='published'): ?>
              <a class="btn btn-primary" id="spp-rate-edit" href="?tahun=<?= urlencode($selectedYear) ?>&amp;edit_tarif=1#spp-rate-panel" <?= ($ratesEditable||$rateEditing)?'hidden':'' ?>><?= master_workspace_icon('edit') ?><span>Edit Tarif</span></a>
              <button class="btn btn-primary" type="submit" id="spp-rate-save" <?= $ratesEditable?'':'hidden' ?>><?= master_workspace_icon('save') ?><span><?= $selectedYear===du_next_year()?'Simpan Tarif & Lengkapi Tagihan':($ratesEditable?'Simpan Tarif':'Simpan Perubahan Tarif') ?></span></button>
              <noscript><?php if($rateEditing): ?><button class="btn btn-primary" type="submit"><?= master_workspace_icon('save') ?>Simpan Perubahan Tarif</button><?php endif; ?></noscript>
              <a class="btn btn-ghost" id="spp-rate-cancel" href="?tahun=<?= urlencode($selectedYear) ?>&amp;cancel_tarif=1#spp-rate-panel" <?= !$rateEditing?'hidden':'' ?>><?= master_workspace_icon('reset') ?><span>Batalkan</span></a>
            <?php endif; ?>
            </div>
            <?php if (!$ratesEditable): ?><p class="spp-info-note spp-rate-note" id="spp-rate-note" role="status" aria-live="polite" <?= $master['status']!=='closed'?'hidden':'' ?>><?= $master['status']==='closed'?'Buka kembali tahun untuk mengubah tarif.':'' ?></p><?php endif; ?>
          </form>
        </section>
        <section class="spp-tab-panel spp-publish-card" id="spp-students-panel" data-spp-panel="students">
          <h2 class="spp-sr-only">Pilih Siswa dan Terbitkan</h2>
          <div class="promotion-filter-bar">
            <div class="search-box"><span class="search-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m20 20-4.2-4.2"/></svg></span><input type="search" id="spp-student-search" placeholder="Cari nama, NIS, atau rombel..." aria-label="Cari siswa"></div>
            <select class="field-input field-select" id="spp-rombel-filter" name="rombel_filter" aria-label="Rombel" size="1" data-filter-multiple data-filter-persist><option value="">Semua rombel</option><?php foreach($rombelChoices as $r): ?><option value="<?= mspp_e($r) ?>"><?= mspp_e($r) ?></option><?php endforeach; ?></select>
          </div>

          <form method="post" id="spp-publish-form" data-first-publication="<?= $master['status']==='draft'?'true':'false' ?>">
            <input type="hidden" name="csrf_token" value="<?= mspp_e($_SESSION['csrf_master_spp']) ?>"><input type="hidden" name="aksi" value="terbitkan"><input type="hidden" name="expected_rate_version" value="<?= mspp_e($rateVersion) ?>"><input type="hidden" name="confirm_spp_publish" value="0"><input type="hidden" name="tahun_ajaran" value="<?= mspp_e($selectedYear) ?>"><input type="hidden" name="spp_selection_mode" value="legacy">
            <div class="promotion-selection-toolbar"><div><strong id="spp-visible-count"><?= count($students) ?> siswa</strong><span id="spp-selected-count">0 siswa dipilih</span></div><div><button class="btn btn-ghost" type="button" id="spp-select-visible"><?= master_workspace_icon('check') ?>Pilih yang Ditampilkan</button><button class="btn btn-ghost" type="button" id="spp-clear-selection"><?= master_workspace_icon('reset') ?>Kosongkan</button></div></div>
            <div class="spp-students-table-wrap">
              <div class="promotion-student-list" id="spp-student-list" tabindex="0" aria-label="Daftar siswa untuk penerbitan SPP">
              <div class="spp-students-table-head" aria-hidden="true"><span></span><span>Nama Siswa</span><span>NIS</span><span>Rombel</span><span>Kelas</span><span>Tarif Efektif</span><span>Mulai Tagihan</span><span>Status</span></div>
              <?php foreach ($students as $s):
                  $level=(int)$s['kelas'];
                  $nis=(string)$s['no_induk'];
                  $draftMonth=$publishDraft['starts'][$nis]??null;
                  $startMonth=!$advanceYear && isset($periodLabels[$draftMonth]) ? $draftMonth : $s['komite_mulai_bulan'];
                  $publishable=$master['status']!=='closed' && (int)$s['is_active']===1 && !(int)$s['legacy_pending'] && empty($s['issue_reason']);
                  $monthlyRates=$studentTariffReady?sct_period_details($koneksi,$selectedYear,$s,$rates,$tariffBills,$tariffCoverage,true):[];
                  [$effective,$badgeCode]=$monthlyRates[$startMonth]??[spp_net_tariff(lop_tariff($koneksi,$nis,$selectedYear)??(float)($rates[$level]??0),(float)$s['potongan_spp_nominal'])['net'],0];
                  $varies=count(array_unique(array_column($monthlyRates,0)))>1;
                  $monthData=$varies || count(array_unique(array_column($monthlyRates,1)))>1
                      ? json_encode($monthlyRates,JSON_THROW_ON_ERROR) : null;
                  $rateBadge=match($badgeCode){2=>'Tagihan dipertahankan',1=>'Tarif Khusus',default=>$varies?'Tarif Bervariasi':''};
                  $search=mb_strtolower($s['NAMA'].' '.$nis.' '.$s['kelas_rombel_snapshot'],'UTF-8');
                  $initials='';foreach(array_slice(preg_split('/\s+/u',trim((string)$s['NAMA'])),0,2) as $part)$initials.=mb_substr($part,0,1,'UTF-8');
              ?>
                <article class="promotion-student-row spp-publish-row" data-student-id="<?= (int)$s['student_id'] ?>" data-search="<?= mspp_e($search) ?>" data-rombel="<?= mspp_e($s['kelas_rombel_snapshot']) ?>"<?= $monthData?' data-monthly-rates="'.mspp_e($monthData).'"':'' ?>>
                  <label class="promotion-student-check"><input type="checkbox" name="selected_students[]" value="<?= mspp_e($nis) ?>" <?= !$publishable?'disabled':(isset($selectedDraft[$nis])?'checked':'') ?> aria-label="Pilih <?= mspp_e($s['NAMA']) ?>"><span></span></label>
                  <div class="promotion-student-identity"><span class="spp-student-avatar" aria-hidden="true"><?= mspp_e(mb_strtoupper($initials,'UTF-8')) ?></span><div><strong><?= mspp_e($s['NAMA']) ?></strong><small>Potongan Rp <?= mspp_money($s['potongan_spp_nominal']) ?></small><?php if (!(int)$s['is_active']): ?><small>Siswa diarsipkan</small><?php endif; ?></div></div>
                  <span class="spp-student-nis" data-label="NIS"><?= mspp_e($s['no_induk']) ?></span>
                  <span class="spp-student-rombel" data-label="Rombel"><?= mspp_e($s['kelas_rombel_snapshot']) ?></span>
                  <span class="kelas-badge" data-label="Kelas">Kelas <?= $level ?></span>
                  <div class="spp-rate-preview"><span>Tarif efektif</span><div class="sct-rate-line"><strong data-student-rate>Rp <?= mspp_money($effective) ?></strong><?php if($studentTariffReady): ?><button class="sct-edit-button" type="button" data-edit-student-tariff="<?= (int)$s['student_id'] ?>" <?= $master['status']==='closed'?'disabled title="Buka kembali tahun untuk mengedit tarif"':'title="Edit Tarif"' ?> aria-label="Edit tarif <?= mspp_e($s['NAMA'].' · NIS '.$s['no_induk']) ?>"><?= master_workspace_icon('edit') ?></button><?php endif; ?></div><small class="sct-rate-badge" data-student-rate-badge <?= $rateBadge===''?'hidden':'' ?>><?= mspp_e($rateBadge) ?></small></div>
                  <label class="promotion-target-field"><span class="spp-start-caption">Mulai tagihan</span><?php if ($advanceYear): ?><span class="spp-start-fixed" data-start-month="<?= mspp_e($startMonth) ?>"><?= mspp_e($periodLabels[$startMonth]) ?></span><?php else: ?><select class="field-input field-select" name="start_month[<?= mspp_e($nis) ?>]" data-native-select aria-label="Mulai tagihan <?= mspp_e($s['NAMA']) ?>" <?= !$publishable||$master['status']==='closed'?'disabled':'' ?>><?php foreach ($periods as $p): ?><option value="<?= $p['bulan'] ?>" <?= $p['bulan'] === $startMonth ? 'selected' : '' ?>><?= mspp_e($p['label']) ?></option><?php endforeach; ?></select><?php endif; ?></label>
                  <span data-student-bill-status class="master-status <?= (int)$s['bill_count'] > 0 ? 'is-active' : 'is-inactive' ?>"><?= (int)$s['bill_count'] > 0 ? number_format((int)$s['bill_count']).' bulan'.((int)$s['covered_count']>0?' · Tercakup PSB':((int)$s['waived_count']>0?' · Potongan Penuh':((int)$s['cancelled_count']===(int)$s['bill_count']?' · Dibatalkan':' · Lihat rincian tagihan'))) : 'Belum terbit' ?></span>
                </article>
              <?php endforeach; ?>
              <?php if (!$students): ?><div class="empty-state"><p>Belum ada penempatan siswa</p><span>Proses tahun ajaran pada Master Kelas/Rombel terlebih dahulu.</span></div><?php endif; ?>
              </div>
            </div>
            <p class="spp-info-note spp-search-empty" id="spp-search-empty" hidden>Tidak ada siswa yang cocok dengan pencarian atau rombel.</p>
            <div class="promotion-submit-bar"><span class="spp-workspace-icon"><?= master_workspace_icon('check') ?></span><div><strong id="spp-submit-summary">Belum ada siswa dipilih</strong><span>Penerbitan tidak akan membuat tagihan ganda.</span></div><?php if ($master['status'] !== 'closed' && $students): ?><button class="btn btn-primary" id="spp-submit-button" type="submit"><?= master_workspace_icon('send') ?>Terbitkan SPP</button><?php elseif ($master['status'] === 'closed'): ?><span class="recap-status is-unpaid">Tahun SPP ditutup</span><?php endif; ?></div>
            <input type="hidden" name="spp_selection_complete" value="1">
          </form>
        </section>
      </section>
      <aside class="spp-aside" aria-label="Informasi tarif dan status tahun">
        <section class="main-card master-modern-card spp-side-card"><div class="spp-side-heading"><div><h2>Tarif Dasar per Tingkat</h2></div></div><dl class="spp-rate-list"><?php for ($i=$firstLevel+1;$i<=$lastLevel;$i++): ?><div><dt>Kelas <?= $i ?></dt><dd>Rp <?= mspp_money($rates[$i]) ?></dd></div><?php endfor; ?></dl><a href="#spp-rate-panel" class="spp-side-link" data-spp-tab="rates">Lihat Pengaturan Tarif <span aria-hidden="true">&rarr;</span></a></section>
        <section class="spp-year-actions" aria-label="Tindakan tahun SPP">
          <div class="action-bar">
            <?php if ($master['status'] !== 'closed'): ?><form data-sct-close-year <?= $master['status']==='published'?'':'hidden' ?> method="post" data-dialog-confirm="Tutup tahun SPP ini?"><input type="hidden" name="csrf_token" value="<?= mspp_e($_SESSION['csrf_master_spp']) ?>"><input type="hidden" name="aksi" value="tutup"><input type="hidden" name="expected_rate_version" value="<?= mspp_e($rateVersion) ?>"><input type="hidden" name="tahun_ajaran" value="<?= mspp_e($selectedYear) ?>"><button class="btn btn-warning" type="submit"><?= master_workspace_icon('lock') ?>Tutup Tahun</button></form>
            <?php elseif ($master['status'] === 'closed'): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= mspp_e($_SESSION['csrf_master_spp']) ?>"><input type="hidden" name="aksi" value="buka"><input type="hidden" name="expected_rate_version" value="<?= mspp_e($rateVersion) ?>"><input type="hidden" name="tahun_ajaran" value="<?= mspp_e($selectedYear) ?>"><button class="btn btn-primary" type="submit"><?= master_workspace_icon('reset') ?>Buka Kembali</button></form><?php endif; ?>
          </div>
        </section>
      </aside>
    </div>
  </div>
</main></div>
<?php if($studentTariffReady): ?>
<dialog class="sct-dialog" id="student-tariff-dialog" aria-labelledby="sct-title">
  <header class="sct-dialog-head"><div><span class="sct-eyebrow">TARIF KHUSUS SISWA</span><h2 id="sct-title">Edit Tarif Efektif</h2></div><button type="button" class="sct-close" data-sct-close aria-label="Tutup">&times;</button></header>
  <form id="student-tariff-form" method="post" action="master_spp.php">
    <input type="hidden" name="_operational_unit" value="<?= unit_active_id() ?>"><input type="hidden" name="csrf_token" value="<?= mspp_e($_SESSION['csrf_master_spp']) ?>"><input type="hidden" name="aksi" value="simpan_tarif_siswa"><input type="hidden" name="tahun_ajaran" value="<?= mspp_e($selectedYear) ?>"><input type="hidden" name="student_id"><input type="hidden" name="expected_student_version"><input type="hidden" name="expected_rate_version" value="<?= mspp_e($rateVersion) ?>">
    <div class="sct-body"><div class="sct-student"><strong id="sct-student-name"></strong><span id="sct-student-detail"></span></div>
      <div class="sct-fields"><label class="field-row"><span class="field-label">Tarif akhir per bulan (Rp)</span><input class="field-input" name="nominal_akhir" inputmode="decimal" required aria-describedby="sct-amount-help"></label><label class="field-row"><span class="field-label" data-sct-start-label>Mulai berlaku</span><select class="field-input" name="start_period"><?php foreach($periods as $p): ?><option value="<?= $p['tahun'].'-'.$p['bulan'] ?>"><?= mspp_e($p['label']) ?></option><?php endforeach; ?></select></label><small id="sct-amount-help">Nominal akhir, tanpa potongan tambahan. Isi 0 untuk bebas SPP.</small></div>
      <p class="sct-notice">Berlaku sampai Juni <?= mspp_e(substr($selectedYear,5)) ?>. Tagihan yang memiliki pembayaran/kredit atau status terlindungi tetap dipertahankan.</p>
      <div class="sct-preview-head"><h3>Pratinjau perubahan</h3><span id="sct-preview-summary" aria-live="polite"></span></div>
      <div class="sct-preview-wrap"><table class="sct-preview"><thead><tr><th>Bulan</th><th>Saat ini</th><th>Sesudah</th><th>Keterangan</th></tr></thead><tbody id="sct-preview-body"></tbody></table></div>
      <p class="sct-feedback" id="sct-feedback" role="status" hidden></p>
    </div><footer class="sct-actions"><button class="btn btn-ghost" type="button" id="sct-reset">Gunakan Tarif Bawaan</button><div><button class="btn btn-ghost" type="button" data-sct-close>Batal</button><button class="btn btn-primary" type="submit" id="sct-save">Terapkan Tarif</button></div></footer>
  </form>
</dialog>
<script src="assets/js/student_spp_tariff.js?v=<?= filemtime(__DIR__.'/assets/js/student_spp_tariff.js') ?>"></script>
<?php endif; ?>
<script src="assets/js/date_format.js?v=<?= filemtime(__DIR__ . '/assets/js/date_format.js') ?>"></script>
<script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
<script id="spp-rate-confirmation-data" type="application/json"><?= json_encode(['year'=>$selectedYear,'unit'=>unit_label(unit_active_id()),'rates'=>array_diff_key($rates,[$firstLevel=>true]),'copy'=>array_combine(['simpan_tarif','ubah_tarif_terbit','terbitkan'],array_map(static fn($action)=>spp_rate_confirmation_copy($action,$selectedYear===du_next_year()),['simpan_tarif','ubah_tarif_terbit','terbitkan']))],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<script src="assets/js/spp_rate_confirmation.js?v=<?= filemtime(__DIR__.'/assets/js/spp_rate_confirmation.js') ?>"></script>
<script src="assets/js/master_spp.js?v=<?= filemtime(__DIR__ . '/assets/js/master_spp.js') ?>"></script>
<?php master_year_limit_dialog('master_spp.php', 'SPP'); ?>
</body></html>
