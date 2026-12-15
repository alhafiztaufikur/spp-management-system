<?php
session_start();
if (!isset($_SESSION['admin_id'])) { header('Location: login.php'); exit; }
require_once 'koneksi.php';
require_once 'includes/auth.php';
require_once 'includes/biaya_lain.php';
require_once 'includes/other_fee_usage.php';
require_once 'includes/legacy_finance.php';
require_once 'includes/pagination.php';
require_once 'includes/master_workspace_ui.php';
requireRole(['admin', 'kasir']);

if (empty($_SESSION['csrf_master_biaya_lain'])) $_SESSION['csrf_master_biaya_lain'] = bin2hex(random_bytes(32));

const MASTER_FEE_TYPES = [
    'berulang'=>'Berulang',
    'tidak_berulang'=>'Tidak Berulang',
    'input_manual'=>'Input Manual',
];

function master_list_query(array $source): array {
    $query = [];
    $search = $source['q'] ?? '';
    $type = $source['fee_type'] ?? '';
    if (is_string($search) && trim($search) !== '') $query['q'] = mb_substr(trim($search), 0, 100);
    if (is_string($type) && isset(MASTER_FEE_TYPES[$type])) $query['fee_type'] = $type;
    return $query;
}

$listQuery = master_list_query($_GET);
$masterSearch = $listQuery['q'] ?? '';
$masterType = $listQuery['fee_type'] ?? '';
$typeQuery = array_intersect_key($listQuery, ['fee_type'=>true]);
$masterTab = $_GET['master_tab'] ?? ($masterSearch === '' ? 'aktif' : 'cari');
if (!in_array($masterTab, ['aktif','nonaktif','hapus','cari'], true)) $masterTab = 'aktif';
if ($masterTab === 'cari' && $masterSearch === '') $masterTab = 'aktif';
$section = $_SERVER['REQUEST_METHOD'] === 'GET' ? ($_GET['section'] ?? '') : '';
if (in_array($section, ['usage','roster'], true)) {
    header('Cache-Control: private, no-store');
    if (($_GET['scope'] ?? null) !== (string)unit_active_id()) {
        http_response_code(409);
        exit;
    }
    session_write_close();
}

if ($section === 'roster') {
    if (unit_all_readonly()) { http_response_code(403); exit; }
    header('Content-Type: application/json; charset=utf-8');
    try {
        $classes = array_values(array_filter(class_all($koneksi, true), static fn($class) => in_array(class_kind($class), ['reguler','psb'], true)));
        $students = other_fee_publish_students($koneksi);
        usort($students, static fn($a,$b) => [mb_strtolower($a['NAMA']),$a['id']] <=> [mb_strtolower($b['NAMA']),$b['id']]);
        echo json_encode([
            'classes' => array_map(static fn($c) => ['id'=>(int)$c['id'],'label'=>$c['label']], $classes),
            'students' => array_map(static fn($s) => ['id'=>(int)$s['id'],'name'=>$s['NAMA'],'nis'=>$s['NO_INDUK'],'class_id'=>(int)$s['master_kelas_id']], $students),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $error) {
        error_log('Sasaran penerbitan Biaya Lain: '.$error->getMessage());
        http_response_code(503);
        echo '{}';
    }
    exit;
}

$feeModes = MASTER_FEE_TYPES;
if (!ofb_manual_ready($koneksi)) unset($feeModes['input_manual']);

function master_assert_version(mysqli $db, array $master): void {
    if (lf_reserved_master($db,(int)$master['id'])) {
        throw new DomainException('Tunggakan Legacy dikelola melalui peninjauan per siswa.');
    }
    $version = $_POST['expected_master'] ?? null;
    if (!is_string($version) || !hash_equals(other_fee_master_version($master), $version)) {
        throw new DomainException('Master biaya sudah berubah. Muat ulang formulir dan periksa kembali.');
    }
}

function master_redirect(int $editId = 0): void {
    $tab=$_POST['master_tab']??$_GET['master_tab']??'aktif';if(!in_array($tab,['aktif','nonaktif','hapus','cari'],true))$tab='aktif';
    $page = (int)($_POST['page'] ?? $_GET['page'] ?? 1);
    $query = ['master_tab'=>$tab]+master_list_query($_POST+$_GET);
    if ($editId) $query['edit'] = $editId;
    header('Location: '.page_url('master_biaya_lain.php', $query, $page).($editId ? '#form-master-biaya' : '#daftar-master-biaya'));
    exit;
}

$flash = null;
if ($section !== 'usage') {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? null;
    if (!is_string($csrf) || !hash_equals($_SESSION['csrf_master_biaya_lain'], $csrf)) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Permintaan tidak valid atau sesi telah kedaluwarsa.'];
        master_redirect();
    }
    $aksi = $_POST['aksi'] ?? '';
    $rawId = $aksi === 'terbitkan_tagihan' ? ($_POST['master_id'] ?? null) : ($_POST['id'] ?? null);
    $id = $aksi === 'tambah' ? 0 : filter_var($rawId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!is_string($aksi) || !in_array($aksi,['tambah','update','toggle','hapus','terbitkan_tagihan'],true) || $id === false) {
        $_SESSION['flash']=['type'=>'error','msg'=>'Aksi atau master biaya tidak valid. Muat ulang halaman.'];
        master_redirect();
    }

    if ($aksi === 'terbitkan_tagihan') {
        try {
            $targets = master_publish_ids('target_ids', []);
            $expected = master_publish_ids('expected_student_ids');
            if(!is_string($_POST['target']??null)||!is_string($_POST['expected_master']??null))throw new RuntimeException('Formulir penerbitan tidak valid.');
            $koneksi->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $koneksi->begin_transaction();
            $result=other_fee_publish($koneksi,$id,$_POST['target'],$targets,$_POST['expected_master'],$expected);
            $koneksi->commit();
            $existing = $result['existing'];
            $_SESSION['flash']=['type'=>'success','msg'=>$result['created'].' tagihan baru diterbitkan. Tagihan sebelumnya: '
                .$existing['open'].' masih bersisa, '.$existing['paid'].' lunas, '.$existing['cancelled'].' dibatalkan.'];
        }catch(Throwable $error){$koneksi->rollback();$_SESSION['flash']=['type'=>'error','msg'=>$error instanceof mysqli_sql_exception?'Penerbitan gagal. Muat ulang dan coba lagi.':$error->getMessage()];}
        master_redirect();
    }

    if ($aksi === 'tambah' || $aksi === 'update') {
        try {
            $nama = is_string($_POST['nama'] ?? null) ? trim($_POST['nama']) : '';
            if ($nama === '' || mb_strlen($nama) > 100) throw new DomainException('Nama biaya wajib diisi dan maksimal 100 karakter.');
            if (legacy_finance_ready($koneksi) && preg_match('/^Tunggakan Legacy(?:\s|[?:]|$)/iu',$nama)) {
                throw new DomainException('Nama Tunggakan Legacy khusus untuk pengesahan melalui Import Legacy.');
            }
            $jenis = $_POST['jenis_pembayaran'] ?? 'berulang';
            if (!is_string($jenis) || !isset($feeModes[$jenis])) throw new DomainException('Jenis pembayaran tidak valid.');
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $manual = $jenis === 'input_manual';
            $nominal = $manual ? 0 : ofb_input_cents($_POST['nominal'] ?? '0');
            $unit = unit_active_id();
            $current = null;

            if ($aksi === 'update') {
                $koneksi->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $koneksi->begin_transaction();
                $current = lf_one($koneksi,'SELECT * FROM master_biaya_lain WHERE id=? AND unit_id=? FOR UPDATE',[$id,$unit]);
                if (!$current) throw new DomainException('Master biaya tidak ditemukan.');
                master_assert_version($koneksi,$current);
            }

            $pending = !empty($current['legacy_tariff_pending']);
            if ($manual && $pending) throw new DomainException('Tetapkan tarif master Legacy sebelum mengubah jenis pembayaran.');
            if (!$manual && $nominal === 0 && !($pending && !$isActive)) {
                throw new DomainException('Nominal biaya harus lebih dari Rp 0.');
            }
            if (lf_one($koneksi,'SELECT id FROM master_biaya_lain WHERE unit_id=? AND LOWER(nama)=LOWER(?) AND id<>? LIMIT 1',[$unit,$nama,$id])) {
                throw new DomainException('Nama biaya tersebut sudah tersedia di master.');
            }

            $flashType = 'success';
            if ($aksi === 'tambah') {
                ofb_write($koneksi,'INSERT INTO master_biaya_lain(nama,nominal,is_active,jenis_pembayaran) VALUES(?,?,?,?)',
                    [$nama,ofb_money($nominal),$isActive,$jenis]);
                $message = "Biaya $nama berhasil ditambahkan.";
            } else {
                $clearPending = $nominal > 0 && array_key_exists('legacy_tariff_pending',$current);
                ofb_write($koneksi,'UPDATE master_biaya_lain SET nama=?,nominal=?,is_active=?,jenis_pembayaran=?'
                    .($clearPending ? ', legacy_tariff_pending=0' : '').' WHERE id=? AND unit_id=?',
                    [$nama,ofb_money($nominal),$isActive,$jenis,$id,$unit]);

                $message = "Biaya $nama berhasil diperbarui.";
                if ($jenis === 'tidak_berulang' && $nominal > 0) {
                    $result = other_fee_update_issued_tariff($koneksi,$id,$unit,$nominal);
                    $message .= ' '.$result['updated'].' tagihan diperbarui.';
                    if ($result['skipped']) {
                        $flashType = 'warning';
                        $message .= ' '.$result['skipped'].' tagihan dilewati karena pembayaran yang diterima melebihi tarif baru.';
                    }
                }
                $koneksi->commit();
            }
            $_SESSION['flash'] = ['type'=>$flashType,'msg'=>$message];
        } catch (Throwable $error) {
            if ($aksi === 'update') $koneksi->rollback();
            $duplicate = $error instanceof mysqli_sql_exception && $error->getCode() === 1062;
            if (!$duplicate && !($error instanceof DomainException)) error_log('Penyimpanan Master Biaya Lain: '.$error->getMessage());
            $_SESSION['flash'] = ['type'=>'error','msg'=>$duplicate ? 'Nama biaya tersebut sudah tersedia di master.'
                : ($error instanceof DomainException ? $error->getMessage() : 'Master biaya gagal disimpan. Muat ulang dan coba lagi.')];
            master_redirect($aksi === 'update' ? $id : 0);
        }
        master_redirect();
    }

    if ($aksi === 'toggle') {
        $targetStatus = $_POST['target_active'] ?? null;
        if (!in_array($targetStatus, ['0', '1'], true)) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Status tujuan master biaya tidak valid. Muat ulang halaman.'];
            master_redirect();
        }
        try {
            $koneksi->begin_transaction();
            $stmt = $koneksi->prepare('SELECT * FROM master_biaya_lain WHERE id=? FOR UPDATE');
            $stmt->bind_param('i', $id); $stmt->execute();
            $current = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$current) throw new DomainException('Master biaya tidak ditemukan.');
            master_assert_version($koneksi,$current);
            if($targetStatus&&$current['jenis_pembayaran']!=='input_manual'&&(float)$current['nominal']<=0)throw new DomainException('Isi tarif positif sebelum mengaktifkan master ini.');
            if ((int)$current['is_active'] === (int)$targetStatus) {
                $koneksi->commit();
                $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'Status master biaya sudah sesuai. Tidak ada perubahan.'];
            } else {
                $newStatus = (int)$targetStatus;
                $stmt = $koneksi->prepare('UPDATE master_biaya_lain SET is_active=? WHERE id=?');
                $stmt->bind_param('ii', $newStatus, $id); $stmt->execute(); $stmt->close();
                $koneksi->commit();
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Status master biaya berhasil diubah.'];
            }
        } catch (Throwable $error) {
            try { $koneksi->rollback(); } catch (Throwable $ignored) {}
            $_SESSION['flash'] = ['type' => 'error', 'msg' => $error->getMessage()];
        }
        master_redirect();
    }

    if ($aksi === 'hapus') {
        try {
            $koneksi->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $koneksi->begin_transaction();
            // Penerbitan mengambil kunci master sebelum membuat tagihan. Hapus harus
            // mengambil kunci yang sama sebelum menghitung relasi dan menghapus.
            $stmt = $koneksi->prepare('SELECT * FROM master_biaya_lain WHERE id=? FOR UPDATE');
            $stmt->bind_param('i', $id); $stmt->execute();
            $master = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$master) {
                $koneksi->commit();
                $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'Master biaya sudah tidak tersedia.'];
                master_redirect();
            }

            master_assert_version($koneksi,$master);
            if (!other_fee_deletable($koneksi,$id)) {
                $koneksi->commit();
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Master memiliki tagihan, transaksi, atau catatan audit. Gunakan Nonaktifkan untuk menghentikan pemakaian baru.'];
            } else {
                $stmt = $koneksi->prepare('DELETE FROM master_biaya_lain WHERE id=?');
                $stmt->bind_param('i', $id); $stmt->execute(); $stmt->close();
                $koneksi->commit();
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Master biaya berhasil dihapus.'];
            }
        } catch (Throwable $error) {
            try { $koneksi->rollback(); } catch (Throwable $ignored) {}
            $_SESSION['flash'] = ['type' => 'error', 'msg' => $error instanceof DomainException ? $error->getMessage() : 'Master biaya gagal dihapus karena masih dipakai atau data berubah.'];
        }
        master_redirect();
    }
}

function master_publish_ids(string $name, ?array $default = null): array {
    $json = $_POST[$name.'_json'] ?? null;
    $ids = $json === null || $json === '' ? ($_POST[$name] ?? $default)
        : (is_string($json) && strlen($json) <= 1000000 ? json_decode($json, false, 8) : null);
    if (!is_array($ids) || !array_is_list($ids)) throw new RuntimeException('Formulir penerbitan tidak valid.');
    return $ids;
}

function master_tab_counts(mysqli $db, string $type): array {
    $counts = ['aktif'=>0, 'nonaktif'=>0];
    $where = $type === '' ? '' : ' WHERE jenis_pembayaran=?';
    foreach (hp_rows($db, "SELECT is_active,COUNT(*) total FROM master_biaya_lain$where GROUP BY is_active", $type === '' ? [] : [$type]) as $row) {
        $counts[$row['is_active'] ? 'aktif' : 'nonaktif'] = (int)$row['total'];
    }
    return $counts;
}

$perPage = 25;
$masterRows = [];
$masterPage = 1;
$masterPages = 1;
$detailsReady = $section === 'usage' || ($_GET['rincian'] ?? null) === '1';
try {
    $koneksi->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $masterCounts = master_tab_counts($koneksi, $masterType);
    $masterTotal = 0;
    $pattern = $masterSearch === '' ? null : '%'.strtr($masterSearch, ['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    if ($masterTab === 'hapus' && $detailsReady) {
        $deletable = other_fee_deletable($koneksi, searchPattern: $pattern);
        if ($masterType !== '') {
            $deletable = array_values(array_filter($deletable, static fn($row) => $row['jenis_pembayaran'] === $masterType));
        }
        $masterTotal = count($deletable);
    } elseif ($masterTab !== 'hapus') {
        $where = [];
        $params = [];
        if ($masterTab !== 'cari') {
            $where[] = 'is_active=?';
            $params[] = (int)($masterTab === 'aktif');
        }
        if ($masterType !== '') {
            $where[] = 'jenis_pembayaran=?';
            $params[] = $masterType;
        }
        if ($pattern !== null) {
            $where[] = "nama LIKE ? ESCAPE '!'";
            $params[] = $pattern;
        }
        $criteria = $where ? ' WHERE '.implode(' AND ', $where) : '';
        $masterTotal = (int)hp_one($koneksi, 'SELECT COUNT(*) AS total FROM master_biaya_lain'.$criteria, $params)['total'];
    }
    $masterPages = total_pages($masterTotal, $perPage);
    $masterPage = min(page_int_param('page'), $masterPages);
    $offset = ($masterPage - 1) * $perPage;
    if ($masterTab === 'hapus') {
        if ($detailsReady) $masterRows = array_slice($deletable, $offset, $perPage);
    } elseif ($masterTotal > 0) {
        $masterRows = hp_rows($koneksi, "SELECT * FROM master_biaya_lain$criteria ORDER BY nama,id LIMIT $perPage OFFSET $offset", $params);
        if ($detailsReady) {
            $usage = array_column(other_fee_master_usage($koneksi, array_column($masterRows, 'id')), null, 'id');
            $masterRows = array_values(array_filter(array_map(static fn($row) => $usage[$row['id']] ?? null, $masterRows)));
        }
    }
    $koneksi->commit();
} catch (Throwable $error) {
    $koneksi->rollback();
    error_log('Pembacaan pemakaian master biaya: '.$error->getMessage());
    http_response_code(503);
    exit('Pemakaian master biaya belum dapat dibaca.');
}
if ($section === 'usage') {
    header('Content-Type: text/html; charset=utf-8');
    require __DIR__.'/includes/other_fee_master_list.php';
    exit;
}

$editData = null;
$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($editId > 0 && !unit_all_readonly()) {
    if(lf_reserved_master($koneksi,$editId))master_redirect();
    $stmt = $koneksi->prepare('SELECT * FROM master_biaya_lain WHERE id = ?');
    $stmt->bind_param('i', $editId);
    $stmt->execute();
    $editData = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$editData) {
        $_SESSION['flash'] = ['type'=>'error','msg'=>'Master biaya tidak ditemukan pada unit ini.'];
        master_redirect();
    }
}

$activeMasters = unit_all_readonly() ? [] : hp_rows($koneksi, "SELECT * FROM master_biaya_lain WHERE is_active=1 AND jenis_pembayaran='tidak_berulang' AND nominal>0 ORDER BY nama,id");
$activeMasters = array_values(array_filter($activeMasters, static fn($master) => !lf_reserved_master($koneksi, (int)$master['id'])));
$usageQuery = ['master_tab'=>$masterTab,'scope'=>unit_active_id(),'section'=>'usage','page'=>page_int_param('page')]+$listQuery;
$fallbackQuery = ['master_tab'=>$masterTab,'rincian'=>'1','page'=>$masterPage]+$listQuery;
?>
<!DOCTYPE html>
<html lang="id" data-palette="<?= unit_palette_for_view(isset($reportUnitId) ? (int)$reportUnitId : null) ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Master Biaya Lain | SistemSPP</title>
  <link rel="icon" type="image/png" href="assets/img/favicon.png?v=2" />
  <link rel="stylesheet" href="assets/css/style.css?v=unitpalette4&amp;mtime=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>" />
  <link rel="stylesheet" href="assets/css/date_controls.css?v=unitpalette4&amp;mtime=<?= filemtime(__DIR__ . '/assets/css/date_controls.css') ?>" />
  <link rel="stylesheet" href="assets/css/master_biaya_lain.css?v=<?= filemtime(__DIR__ . '/assets/css/master_biaya_lain.css') ?>" />
  <link rel="stylesheet" href="assets/css/workspace_readability.css?v=<?= filemtime(__DIR__ . '/assets/css/workspace_readability.css') ?>" />
  <script>(function(){var t=localStorage.getItem('spp_theme')||'light';document.documentElement.setAttribute('data-theme',t);})();</script>
<link rel="stylesheet" href="assets/css/rombel_payment_refinement.css?v=<?= filemtime(__DIR__.'/assets/css/rombel_payment_refinement.css') ?>">
<link rel="stylesheet" href="assets/css/payment_ui_polish.css?v=<?= filemtime(__DIR__ . '/assets/css/payment_ui_polish.css') ?>">
<link rel="stylesheet" href="assets/css/menu_refinements.css?v=<?= filemtime(__DIR__.'/assets/css/menu_refinements.css') ?>"></head>
<body data-readable-workspace="master-fees">
  <div class="bg-orbs"><div class="orb orb-1"></div><div class="orb orb-2"></div><div class="orb orb-3"></div></div>
  <div class="layout">
    <?php include 'includes/sidebar.php'; ?>
    <main class="main-content fee-workspace">
      <div class="topbar">
        <button class="sidebar-toggle" onclick="toggleSidebar()" id="btn-sidebar-toggle" title="Toggle Sidebar">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>
        <div class="topbar-title"><h2>Master Biaya Lain</h2><span class="breadcrumb">SistemSPP / Master Biaya Lain</span></div>
        <div class="clock-badge" id="liveClock">--:--:--</div>
      </div>

      <?php if ($flash): ?>
      <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" id="flash-msg"><?= htmlspecialchars($flash['msg']) ?></div>
      <?php endif; ?>

      <div class="fee-workspace-content">
      <section class="main-card fee-overview" aria-labelledby="fee-page-title">
        <h1 id="fee-page-title">Master Biaya Lain</h1>
        <dl><dt>Biaya Aktif</dt><dd><?= number_format($masterCounts['aktif'], 0, ',', '.') ?></dd></dl>
      </section>

      <?php if (!unit_all_readonly()): ?>
      <div class="fee-panel-grid">
      <div class="main-card master-modern-card master-modern-form fee-panel">
        <div class="card-title-row fee-panel-heading">
          <div><h2><?= $editData ? 'Edit Master Biaya' : 'Tambah Master Biaya' ?></h2><?php if(($editData['jenis_pembayaran'] ?? '') === 'tidak_berulang'): ?><p>Tarif baru berlaku untuk tagihan Tidak Berulang yang masih bersisa.</p><?php endif; ?></div>
        </div>
        <form method="POST" action="master_biaya_lain.php" id="form-master-biaya">
          <input type="hidden" name="master_tab" value="<?= htmlspecialchars($masterTab) ?>"><input type="hidden" name="page" value="<?= $masterPage ?>"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_master_biaya_lain']) ?>" />
          <?php foreach ($listQuery as $key => $value): ?><input type="hidden" name="<?= $key ?>" value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"><?php endforeach; ?>
          <input type="hidden" name="aksi" value="<?= $editData ? 'update' : 'tambah' ?>" />
          <input type="hidden" name="id" value="<?= (int)($editData['id'] ?? 0) ?>" />
          <?php if ($editData): ?><input type="hidden" name="expected_master" value="<?= other_fee_master_version($editData) ?>"><?php endif; ?>
          <div class="fields-grid master-fee-form">
            <div class="field-row">
              <label class="field-label" for="nama-biaya">Nama Biaya</label>
              <input class="field-input" id="nama-biaya" name="nama" maxlength="100" required
                placeholder="Contoh: Biaya Ekstrakurikuler" value="<?= htmlspecialchars($editData['nama'] ?? '') ?>" />
            </div>
            <div class="field-row">
              <label class="field-label" for="jenis-pembayaran">Jenis Pembayaran</label>
              <select class="field-input field-select" id="jenis-pembayaran" name="jenis_pembayaran"><?php foreach($feeModes as $mode=>$label): ?>
                <option value="<?= $mode ?>" <?= ($editData['jenis_pembayaran']??'berulang')===$mode?'selected':'' ?>><?= $label ?></option>
              <?php endforeach; ?></select>
              <small class="payment-auto-note" id="fee-manual-note" <?= ($editData['jenis_pembayaran']??'')==='input_manual'?'':'hidden' ?>>Nominal diisi saat pembayaran.</small>
            </div>
            <?php $manualEdit = ($editData['jenis_pembayaran'] ?? '') === 'input_manual'; ?>
            <div class="field-row" id="fee-amount-row" <?= $manualEdit?'hidden':'' ?>>
              <label class="field-label" for="nominal-biaya">Nominal</label>
              <div class="fee-amount-control"><span aria-hidden="true">Rp</span>
              <input class="field-input rupiah-input" id="nominal-biaya" name="nominal" inputmode="decimal" <?= $manualEdit?'disabled':'required' ?>
                placeholder="0" value="<?= $editData && !$manualEdit ? ofb_amount_label($editData['nominal']) : '' ?>" />
              </div>
            </div>
            <label class="master-active-check">
              <input type="checkbox" name="is_active" value="1" <?= !$editData || (int)$editData['is_active'] === 1 ? 'checked' : '' ?> />
              <span class="fee-switch-track" aria-hidden="true"></span>
              <span>Aktif</span>
            </label>
          </div>
          <div class="action-bar" style="margin-top:16px">
            <button type="submit" class="btn btn-primary"><?= master_workspace_icon($editData ? 'save' : 'plus') ?><?= $editData ? 'Simpan Perubahan' : 'Tambah Biaya' ?></button>
            <?php if ($editData): ?><a href="<?= htmlspecialchars(page_url('master_biaya_lain.php', ['master_tab'=>$masterTab]+$listQuery, $masterPage), ENT_QUOTES, 'UTF-8') ?>#daftar-master-biaya" class="btn btn-ghost">Batal</a><?php endif; ?>
          </div>
        </form>
      </div>

      <?php include __DIR__.'/includes/other_fee_publish_ui.php'; ?>
      </div>
      <?php endif; ?>

      <section class="main-card master-modern-card master-modern-list fee-list-panel" id="daftar-master-biaya"
          data-usage-url="<?= htmlspecialchars('master_biaya_lain.php?'.http_build_query($usageQuery), ENT_QUOTES, 'UTF-8') ?>"
          data-load-usage="<?= !$detailsReady && ($masterRows || $masterTab === 'hapus') ? '1' : '0' ?>">
        <div class="card-title-row fee-panel-heading"><h2>Daftar Master Biaya</h2></div>
        <div class="fee-master-toolbar">
          <nav class="fee-master-tabs" aria-label="Bagian master biaya">
            <?php $tabs = $masterSearch !== '' ? ['cari'=>'Semua Hasil'] : []; $tabs += ['aktif'=>'Aktif','nonaktif'=>'Nonaktif']; ?>
            <?php foreach ($tabs as $tab => $label): ?>
              <a href="master_biaya_lain.php?<?= htmlspecialchars(http_build_query(['master_tab'=>$tab]+$listQuery), ENT_QUOTES, 'UTF-8') ?>#daftar-master-biaya" <?= $masterTab===$tab?'aria-current="page"':'' ?>>
                <?= $label ?><?php if (isset($masterCounts[$tab])): ?>
                  <span class="badge-count"><?= $masterCounts[$tab] ?></span>
                <?php endif; ?>
              </a>
            <?php endforeach; ?>
          </nav>
          <form class="fee-master-type" method="get" action="master_biaya_lain.php#daftar-master-biaya">
            <input type="hidden" name="master_tab" value="<?= $masterTab ?>">
            <?php if ($masterSearch !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($masterSearch, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <select class="field-input field-select" id="fee-master-type" name="fee_type" aria-label="Jenis biaya">
              <option value="">Semua jenis</option>
              <?php foreach (MASTER_FEE_TYPES as $type => $label): ?>
                <option value="<?= $type ?>" <?= $masterType === $type ? 'selected' : '' ?>><?= $label ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button class="btn btn-ghost" type="submit">Terapkan</button></noscript>
          </form>
          <form class="fee-master-search" method="get" action="master_biaya_lain.php#daftar-master-biaya" role="search">
            <input type="hidden" name="master_tab" value="cari">
            <?php if ($masterType !== ''): ?><input type="hidden" name="fee_type" value="<?= $masterType ?>"><?php endif; ?>
            <input class="field-input" type="search" id="fee-master-search" name="q" maxlength="100"
              aria-label="Cari nama biaya" placeholder="Cari nama biaya" value="<?= htmlspecialchars($masterSearch, ENT_QUOTES, 'UTF-8') ?>">
            <button class="btn btn-primary" type="submit"><?= master_workspace_icon('search') ?>Cari</button>
            <?php if ($masterSearch !== ''): ?><a class="btn btn-ghost" href="<?= htmlspecialchars(page_url('master_biaya_lain.php', $typeQuery, 1), ENT_QUOTES, 'UTF-8') ?>#daftar-master-biaya">Reset</a><?php endif; ?>
          </form>
        </div>
        <div class="fee-usage-feedback" <?= !$detailsReady && ($masterRows || $masterTab === 'hapus') ? '' : 'hidden' ?>>
          <p id="fee-usage-status" role="status">Memuat rincian pemakaian…</p>
          <button type="button" class="btn btn-ghost btn-sm" id="fee-usage-retry" hidden>Coba Lagi</button>
          <noscript><a href="<?= htmlspecialchars('master_biaya_lain.php?'.http_build_query($fallbackQuery), ENT_QUOTES, 'UTF-8') ?>#daftar-master-biaya">Muat rincian pemakaian</a></noscript>
        </div>
        <?php require __DIR__.'/includes/other_fee_master_list.php'; ?>
      </section>
      </div>
    </main>
  </div>
  <script src="assets/js/date_format.js?v=<?= filemtime(__DIR__ . '/assets/js/date_format.js') ?>"></script>
  <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
  <script src="assets/js/other_fee_publish.js?v=<?= filemtime(__DIR__.'/assets/js/other_fee_publish.js') ?>"></script>
  <script src="assets/js/other_fee_master.js?v=<?= filemtime(__DIR__.'/assets/js/other_fee_master.js') ?>"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function () {
      var nominal = document.getElementById('nominal-biaya');
      const mode = document.getElementById('jenis-pembayaran');
      const amountRow = document.getElementById('fee-amount-row');
      const manualNote = document.getElementById('fee-manual-note');
      const syncFeeMode = () => {
        const manual = mode.value === 'input_manual';
        amountRow.hidden = manual;
        nominal.disabled = manual;
        nominal.required = !manual;
        manualNote.hidden = !manual;
      };
      mode?.addEventListener('change', syncFeeMode);
      if (mode) syncFeeMode();
      autoHideFlash();
    });
  </script>
</body>
</html>
