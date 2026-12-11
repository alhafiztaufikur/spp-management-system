<?php
session_start();
if (!isset($_SESSION['admin_id'])) { header('Location: login.php'); exit; }
require_once 'koneksi.php';
require_once 'includes/auth.php';
require_once 'includes/daftar_ulang.php';
require_once 'includes/du_master_service.php';
require_once 'includes/master_workspace_ui.php';
require_once 'includes/master_year_limit.php';
requireRole(['admin', 'kasir']);

if (empty($_SESSION['csrf_master_du'])) $_SESSION['csrf_master_du'] = bin2hex(random_bytes(32));


function master_du_e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

function master_du_redirect(string $year): void { header('Location: master_daftar_ulang.php?tahun=' . urlencode($year), true, 303); exit; }
function master_du_ensure_year(mysqli $db, string $label): void {
    [$start, $end] = du_year_dates($label);
    $stmt = $db->prepare("INSERT INTO tahun_ajaran (label, tanggal_mulai, tanggal_selesai, status) VALUES (?, ?, ?, 'draft') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
    $stmt->bind_param('sss', $label, $start, $end); $stmt->execute(); $stmt->close();
}

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$rawYear = $isPost ? ($_POST['tahun_ajaran'] ?? null) : ($_GET['tahun'] ?? du_current_academic_year());
$selectedYear = is_string($rawYear) ? trim($rawYear) : '';
try { $selectedYear = du_normalize_academic_year($selectedYear); }
catch (Throwable $e) {
    if ($isPost) {
        $_SESSION['flash'] = ['type'=>'error', 'msg'=>'Tahun ajaran pada formulir tidak valid. Muat ulang halaman.'];
        master_du_redirect(du_current_academic_year());
    }
    $selectedYear = du_current_academic_year();
}

master_year_check($selectedYear, 'master_daftar_ulang.php', 'Daftar Ulang', $_SESSION['csrf_master_du']);
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if ($isPost) {
    unset($_SESSION['du_rate_input']);
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['csrf_master_du'], $token)) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Permintaan tidak valid atau sesi telah kedaluwarsa.'];
        master_du_redirect($selectedYear);
    }
    $action = $_POST['aksi'] ?? null;
    $saveRates = in_array($action, ['simpan_lengkapi','simpan_dan_terbitkan','terbitkan','simpan_tarif'], true);
    $rateInput = $_POST['jumlah'] ?? [];
    $versionMatches = false;
    try {
        $koneksi->begin_transaction();
        if ($saveRates && du_publishable_year($selectedYear)) {
            master_du_ensure_year($koneksi, $selectedYear);
        }
        $year = hp_one($koneksi, 'SELECT id,label,status FROM tahun_ajaran WHERE label=? FOR UPDATE', [$selectedYear]);
        if (!$year) throw new DomainException('Tahun ajaran tidak ditemukan.');
        $yearId = (int)$year['id'];
        $expectedVersion = $_POST['expected_du_master'] ?? null;
        $version = du_master_version($koneksi, $year, du_master_rates($koneksi, $yearId));
        if (!is_string($expectedVersion) || !hash_equals($version, $expectedVersion)) {
            throw new DomainException('Tarif atau status tahun ajaran sudah berubah. Periksa data terbaru sebelum menyimpan kembali.');
        }
        $versionMatches = true;
        if ($action === 'simpan_dan_terbitkan' && $year['status'] !== 'draft') {
            throw new RuntimeException('Tahun ajaran sudah berubah sejak formulir dibuka. Muat ulang halaman.');
        }

        if ($saveRates) {
            $result=du_master_save_and_complete($koneksi,$yearId,$selectedYear,$rateInput,(int)$_SESSION['admin_id']);
            $details=[];
            foreach(['rates_saved'=>'Tarif disimpan','created'=>'Tagihan baru','existing'=>'Tagihan existing dipertahankan','covered_psb'=>'Siswa tercakup PSB','conflicts'=>'Konflik DU tersendiri','unpaid_bills_aligned'=>'Tagihan belum dibayar disesuaikan','unknown'=>'Siswa belum dapat diterbitkan'] as $key=>$label){
                $details[]=['label'=>$label,'value'=>(int)$result[$key]];
            }
            $_SESSION['flash']=['type'=>($result['unknown']||$result['conflicts'])?'warning':'success',
                'msg'=>'Proses tarif dan kelengkapan tagihan tahun ajaran '.$selectedYear.' selesai.',
                'details'=>$details];
        } elseif ($action === 'tutup') {
            if ($year['status'] !== 'published') throw new RuntimeException('Hanya tahun ajaran terbit yang dapat ditutup.');
            $stmt = $koneksi->prepare("UPDATE tahun_ajaran SET status='closed',closed_at=NOW() WHERE id=?");
            $stmt->bind_param('i', $yearId); $stmt->execute(); $stmt->close();
            du_write_audit($koneksi, $yearId, null, 'tutup_tahun', ['status'=>'published'], ['status'=>'closed']);
            $_SESSION['flash'] = ['type'=>'success','msg'=>'Tahun ajaran ditutup. Tunggakan yang sudah terbit tetap dapat dilunasi.'];
        } elseif ($action === 'buka') {
            if ($year['status'] !== 'closed') throw new RuntimeException('Hanya tahun ajaran tertutup yang dapat dibuka kembali.');
            $stmt = $koneksi->prepare("UPDATE tahun_ajaran SET status='published',closed_at=NULL WHERE id=?");
            $stmt->bind_param('i', $yearId); $stmt->execute(); $stmt->close();
            du_write_audit($koneksi, $yearId, null, 'buka_tahun', ['status'=>'closed'], ['status'=>'published']);
            $_SESSION['flash'] = ['type'=>'success','msg'=>'Tahun ajaran dibuka kembali. Histori pembayaran tetap dipertahankan.'];
        } else {
            throw new RuntimeException('Aksi Master Daftar Ulang tidak dikenal.');
        }
        $koneksi->commit();
    } catch (Throwable $error) {
        $koneksi->rollback();
        $_SESSION['flash'] = ['type'=>'error','msg'=>$error->getMessage()];
        if ($versionMatches && $saveRates && du_publishable_year($selectedYear) && is_array($rateInput)) {
            $_SESSION['du_rate_input'] = ['version'=>$version, 'amounts'=>$rateInput];
        }
    }
    master_du_redirect($selectedYear);
}

$inputState=$_SESSION['du_rate_input']??null;unset($_SESSION['du_rate_input']);
require_once __DIR__.'/includes/read_session.php';read_session_release();
$yearRowsByLabel = array_column(hp_rows($koneksi, 'SELECT id,label,status FROM tahun_ajaran'), null, 'label');
$year = $yearRowsByLabel[$selectedYear] ?? ['id'=>0,'label'=>$selectedYear,'status'=>'draft'];
$yearId = (int)$year['id'];
$currentYear = du_current_academic_year();
$currentStart = (int)substr($currentYear, 0, 4);
for ($offset=-2; $offset<=3; $offset++) {
    $start=$currentStart+$offset; $label=$start.'/'.($start+1);
    if (!isset($yearRowsByLabel[$label])) $yearRowsByLabel[$label]=['label'=>$label,'status'=>'draft'];
}
if (!isset($yearRowsByLabel[$selectedYear])) $yearRowsByLabel[$selectedYear]=$year;
krsort($yearRowsByLabel); $yearRows=array_values($yearRowsByLabel);

[$firstLevel, $lastLevel] = unit_level_bounds();
$rates = du_master_rates($koneksi, $yearId);
$version = du_master_version($koneksi, $year, $rates);
$summary = du_master_summary($koneksi, $yearId, $selectedYear);
$masterBases = $rates ? ldu_master_bases($koneksi, $yearId) : [];
$hasPsbCard = false;
if (du_psb_schema_ready($koneksi)) {
    $hasPsbCard = $selectedYear >= $currentYear;
    $firstRate = lf_cents($rates[$firstLevel]['Jumlah'] ?? '0');
    if (!$hasPsbCard && $yearId && !$firstRate && !isset($summary['totals'][$firstLevel])) {
        $GLOBALS['lb_read_projection'][$koneksi->thread_id] = true;
        lb_master_read($koneksi, $selectedYear, 'du');
        foreach (du_psb_states($koneksi, $selectedYear, savedOnly:true) as $state) {
            if ($state['covered_psb'] && $state['placement']['is_active']) {
                $hasPsbCard = true;
                break;
            }
        }
    }
}
$canEdit=$year['status']!=='closed'&&du_publishable_year($selectedYear)&&($selectedYear!==du_next_year()||du_advance_schema_ready($koneksi));
?>
<!DOCTYPE html>
<html lang="id" data-palette="<?= unit_palette_for_view(isset($reportUnitId) ? (int)$reportUnitId : null) ?>">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Master Daftar Ulang | SistemSPP</title>
<link rel="icon" type="image/png" href="assets/img/favicon.png?v=2">
<link rel="stylesheet" href="assets/css/style.css?v=unitpalette4&amp;mtime=<?= filemtime(__DIR__.'/assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/date_controls.css?v=<?= filemtime(__DIR__.'/assets/css/date_controls.css') ?>">
<link rel="stylesheet" href="assets/css/master_workspace.css?v=<?= filemtime(__DIR__.'/assets/css/master_workspace.css') ?>">
<link rel="stylesheet" href="assets/css/workspace_readability.css?v=<?= filemtime(__DIR__.'/assets/css/workspace_readability.css') ?>">
<script>(function(){var t=localStorage.getItem('spp_theme')||'light';document.documentElement.setAttribute('data-theme',t);})();</script>
<link rel="stylesheet" href="assets/css/menu_refinements.css?v=<?= filemtime(__DIR__.'/assets/css/menu_refinements.css') ?>">
<link rel="stylesheet" href="assets/css/master_du.css?v=<?= filemtime(__DIR__.'/assets/css/master_du.css') ?>"></head><body data-readable-workspace="master-registration">
<div class="bg-orbs"><div class="orb orb-1"></div><div class="orb orb-2"></div><div class="orb orb-3"></div></div><div class="layout"><?php include 'includes/sidebar.php'; ?><main class="main-content du-workspace">
<div class="topbar"><button class="sidebar-toggle" onclick="toggleSidebar()" id="btn-sidebar-toggle" aria-label="Buka navigasi"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button><div class="topbar-title"><h2>Master Daftar Ulang</h2><span class="breadcrumb">SistemSPP / Tahun Ajaran / Daftar Ulang</span></div><div class="clock-badge" id="liveClock">--:--:--</div></div>
<?php if($flash): ?><div class="alert alert-<?= master_du_e($flash['type']) ?>" id="flash-msg" data-operation-focus="#du-rate-submit" data-operation-message="<?= master_du_e($flash['msg']) ?>" data-operation-details="<?= master_du_e(json_encode($flash['details']??[],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?>">
  <?= master_du_e($flash['msg']) ?>
  <?php if(!empty($flash['details'])): ?><dl><?php foreach($flash['details'] as $detail): ?><div><dt><?= master_du_e($detail['label']) ?></dt><dd><?= (int)$detail['value'] ?></dd></div><?php endforeach; ?></dl><?php endif; ?>
</div><?php endif; ?>
<section class="main-card du-master-hero master-modern-shell" aria-labelledby="du-year-title">
  <div class="du-hero-copy">
    <label class="recap-class-overline" for="du-year-select">Tahun ajaran</label><h1 id="du-year-title"><?= master_du_e($selectedYear) ?></h1>
    <div class="du-master-year-tools">
      <form method="get" class="du-year-picker"><span class="du-year-picker-icon" aria-hidden="true"><?= master_workspace_icon('calendar') ?></span><select id="du-year-select" class="field-input field-select" name="tahun" aria-label="Pilih tahun ajaran" data-master-year-choice="<?= master_du_e($selectedYear) ?>">
        <?php foreach($yearRows as $yr): ?><option value="<?= master_du_e($yr['label']) ?>" <?= $yr['label']===$selectedYear?'selected':'' ?>><?= master_du_e($yr['label']) ?></option><?php endforeach; ?>
      </select><noscript><button type="submit" class="btn btn-ghost">Tampilkan</button></noscript></form>
      <div class="du-year-state"><span class="du-year-state-label">Status:</span><span class="du-year-status is-<?= master_du_e($year['status']) ?>"><span class="du-year-status-dot" aria-hidden="true"></span><?= master_du_e(['draft'=>'Belum terbit','published'=>'Sudah terbit','closed'=>'Tertutup'][$year['status']]) ?></span></div>
      <?php if($year['status']==='published' || $year['status']==='closed'):
        $closing = $year['status']==='published'; ?>
      <form method="post" data-dialog-confirm="<?= $closing?'Tutup tahun ajaran? Tarif dan penerbitan akan dikunci. Tunggakan tetap dapat dibayar.':'Buka kembali tahun ajaran? Histori pembayaran tetap dipertahankan.' ?>">
        <input type="hidden" name="csrf_token" value="<?= master_du_e($_SESSION['csrf_master_du']) ?>">
        <input type="hidden" name="aksi" value="<?= $closing?'tutup':'buka' ?>">
        <input type="hidden" name="tahun_ajaran" value="<?= master_du_e($selectedYear) ?>">
        <input type="hidden" name="expected_du_master" value="<?= master_du_e($version) ?>">
        <button class="btn btn-ghost" type="submit"><?= master_workspace_icon($closing?'lock':'reset') ?><?= $closing?'Tutup Tahun Ajaran':'Buka Kembali' ?></button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</section>
<section class="main-card master-modern-card master-modern-form" id="du-rate-section">
  <div class="student-panel-heading"><div><h2 class="du-section-title">Tarif daftar ulang per kelas</h2></div></div>
  <form method="post" id="du-rate-form">
    <input type="hidden" name="csrf_token" value="<?= master_du_e($_SESSION['csrf_master_du']) ?>">
    <input type="hidden" name="aksi" value="simpan_lengkapi">
    <input type="hidden" name="tahun_ajaran" value="<?= master_du_e($selectedYear) ?>">
    <input type="hidden" name="expected_du_master" value="<?= master_du_e($version) ?>">
    <div class="du-rate-grid">
      <?php for($c=$firstLevel;$c<=$lastLevel;$c++):
        $rate = isset($rates[$c]) ? lf_cents($rates[$c]['Jumlah']) : 0;
        $basis = $rate>0 ? (isset($masterBases[$rates[$c]['id']]) ? 'Tarif admin' : 'Tarif Legacy') : 'Belum ditetapkan';
        $savedValue = $rate>0 ? du_master_money($rate) : '';
        $value = $savedValue;
        $draft = $inputState['amounts'][$c] ?? null;
        if (($inputState['version'] ?? '') === $version && is_scalar($draft)) $value=mb_substr((string)$draft,0,80);
        $active = $summary['active'][$c] ?? 0;
      ?>
      <?php if($c===$firstLevel&&$hasPsbCard): ?>
      <article class="du-rate-card du-psb-card" data-du-rate-card>
        <div class="du-rate-card-heading"><div><h3>Kelas <?= $c ?></h3><small><?= $active ?> siswa aktif</small></div></div>
        <div class="du-psb-heading"><span><?= master_workspace_icon('layers') ?></span><h4>Tercakup PSB</h4></div>
        <input type="hidden" name="jumlah[<?= $c ?>]" value="0">
      </article>
      <?php continue; endif; ?>
      <article class="du-rate-card <?= $rate<=0?'du-rate-unset':'' ?>" data-du-rate-card>
        <div class="du-rate-card-heading"><div><h3>Kelas <?= $c ?></h3><small><?= $active ?> siswa aktif</small></div><span class="du-tariff-basis"><?= master_du_e($basis) ?></span></div>
        <label class="du-rate-label" for="du-rate-<?= $c ?>">Tarif per siswa</label>
        <div class="du-rate-input-wrap"><span aria-hidden="true">Rp</span><input id="du-rate-<?= $c ?>" class="field-input rupiah-input" name="jumlah[<?= $c ?>]" inputmode="decimal" autocomplete="off" value="<?= master_du_e($value) ?>" placeholder="Masukkan nominal" data-saved-value="<?= master_du_e($savedValue) ?>" <?= !$canEdit?'disabled':'' ?>></div>
        <p class="du-class-progress"><?php if($active>0): ?><strong><?= $summary['issued'][$c] ?? 0 ?> dari <?= $active ?> siswa</strong> memiliki tagihan<?php else: ?>Belum ada siswa aktif di kelas ini.<?php endif; ?></p>
        <div class="du-rate-estimate"><span>Total tagihan tercatat</span><strong><?= isset($summary['totals'][$c])?'Rp '.du_master_money($summary['totals'][$c]):'-' ?></strong></div>
      </article>
      <?php endfor; ?>
    </div>
    <div class="du-save-footer">
      <div><span>Total Tagihan DU Terpisah</span><strong data-du-issued-total>Rp <?= du_master_money($summary['total']) ?></strong></div>
      <div class="du-save-action">
        <?php if($canEdit): ?><button class="btn btn-primary" type="submit" id="du-rate-submit"><?= master_workspace_icon('save') ?><span data-du-submit-label>Simpan Tarif &amp; Lengkapi Tagihan</span></button><small data-du-unsaved hidden role="status">Perubahan belum disimpan.</small><?php else: ?><span class="recap-status is-unpaid"><?= $year['status']==='closed'?'Tahun ajaran tertutup':'Hanya baca' ?></span><?php endif; ?>
      </div>
    </div>
  </form>
</section>
</main></div><?php master_year_limit_dialog('master_daftar_ulang.php', 'Daftar Ulang'); ?><script src="assets/js/date_format.js?v=<?= filemtime(__DIR__ . '/assets/js/date_format.js') ?>"></script>
  <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script><script>document.querySelectorAll('.rupiah-input').forEach(function(el){el.addEventListener('blur',function(){if(!/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/.test(this.value))return;var parts=this.value.split(','),n=parts[0].replace(/\./g,'');this.value=n.replace(/\B(?=(\d{3})+(?!\d))/g,'.')+(parts.length>1?','+parts[1]:'');});});autoHideFlash();</script><script src="assets/js/master_workspace.js?v=<?= filemtime(__DIR__.'/assets/js/master_workspace.js') ?>"></script></body></html>
