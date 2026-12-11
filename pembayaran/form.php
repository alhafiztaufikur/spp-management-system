<?php
// ============================================
// pembayaran/form.php - Form Input Pembayaran
// ============================================
session_start();
if (!isset($_SESSION['admin_id'])) { header('Location: ../login.php'); exit; }
require_once '../koneksi.php';
require_once '../includes/auth.php';
require_once '../includes/daftar_ulang.php';
require_once '../includes/biaya_lain.php';
require_once '../includes/tagihan_tahunan.php';
require_once '../includes/tagihan_sekali.php';
require_once '../includes/spp_billing.php';
require_once '../includes/komite_billing.php';
require_once '../includes/payment_period_schema.php';
requireRole(['admin', 'kasir']);
if (empty($_SESSION['csrf_payment'])) $_SESSION['csrf_payment'] = bin2hex(random_bytes(32));
$paymentRequestKey = bin2hex(random_bytes(16));
$activeAcademicYear = du_current_academic_year();
$activeAcademicYearSql = $koneksi->real_escape_string($activeAcademicYear);
$transferEligibility = class_transfer_intake_ready($koneksi)
    ? " OR (mk.jenis='custom' AND mk.is_transfer_intake=1)" : '';

$siswa_sql = "
    SELECT
        s.id, s.NO_INDUK, s.NO_induk_diknas, s.NAMA, s.KELAS, s.SPP_PERBULAN, s.POMG,
        mk.tingkat, mk.kode_rombel, mk.is_placeholder, mk.legacy_kind,
        mk.jenis AS rombel_jenis, mk.nama_custom,
        (SELECT ta_l.label FROM siswa_tahun_ajaran sta_l
         JOIN tahun_ajaran ta_l ON ta_l.id=sta_l.tahun_ajaran_id
         WHERE sta_l.no_induk=s.NO_INDUK AND sta_l.unit_id=s.unit_id AND sta_l.status='lulus'
         ORDER BY ta_l.label DESC LIMIT 1) AS graduation_year
    FROM siswa s
    LEFT JOIN master_kelas mk ON mk.id=s.master_kelas_id AND mk.unit_id=s.unit_id
    WHERE s.legacy_pending=0 AND s.KELAS<>'OUT' AND COALESCE(mk.jenis,'')<>'out'
      AND ((s.KELAS<>'CUSTOM' AND COALESCE(mk.jenis,'')<>'custom')$transferEligibility)
      AND (s.is_active = 1 OR (
        (mk.legacy_kind='alumni' OR EXISTS(SELECT 1 FROM siswa_tahun_ajaran sta_l WHERE sta_l.no_induk=s.NO_INDUK AND sta_l.unit_id=s.unit_id AND sta_l.status='lulus'))
        AND (EXISTS(
            SELECT 1 FROM tagihan_daftar_ulang tdu_o
            LEFT JOIN bayar_du bd_o ON bd_o.tagihan_daftar_ulang_id=tdu_o.id
            WHERE tdu_o.no_induk=s.NO_INDUK AND tdu_o.unit_id=s.unit_id AND tdu_o.status='open'
              AND tdu_o.tahun_ajaran_snapshot<='$activeAcademicYearSql'
            GROUP BY tdu_o.id,tdu_o.nominal_tagihan
            HAVING tdu_o.nominal_tagihan-COALESCE(SUM(bd_o.jumlah),0)>.001
        ) OR EXISTS(SELECT 1 FROM tagihan_spp ts_o LEFT JOIN spp_alokasi a_o ON a_o.tagihan_spp_id=ts_o.id LEFT JOIN spp_alokasi_batch ab_o ON ab_o.id=a_o.batch_id WHERE ts_o.no_induk=s.NO_INDUK AND ts_o.unit_id=s.unit_id AND ts_o.status='open' GROUP BY ts_o.id HAVING MIN(ts_o.nominal_tagihan)-COALESCE(SUM(CASE WHEN ab_o.status='active' THEN a_o.nominal_dari_bayar ELSE 0 END),0)>.001)
          OR EXISTS(SELECT 1 FROM tagihan_komite tk_o LEFT JOIN bayar_komite bk_o ON bk_o.tagihan_komite_id=tk_o.id WHERE tk_o.no_induk=s.NO_INDUK AND tk_o.unit_id=s.unit_id AND tk_o.status='open' GROUP BY tk_o.id HAVING MIN(tk_o.nominal_tagihan)-COALESCE(SUM(bk_o.nominal),0)>.001))
    )
    ) ORDER BY s.NAMA ASC
";
$siswa_list = $koneksi->query(hp_sql($koneksi, $siswa_sql));
function month_code($value) {
    $map = [
        'Januari' => '01', 'Februari' => '02', 'Maret' => '03', 'April' => '04',
        'Mei' => '05', 'Juni' => '06', 'Juli' => '07', 'Agustus' => '08',
        'September' => '09', 'Oktober' => '10', 'November' => '11', 'Desember' => '12'
    ];
    if (isset($map[$value])) return $map[$value];
    return str_pad((string)$value, 2, '0', STR_PAD_LEFT);
}

function money_attr($value) {
    return htmlspecialchars((string)(float)$value, ENT_QUOTES, 'UTF-8');
}

function total_after_discount($total, $discount, $fallbackTotal = 0) {
    // $fallbackTotal dipertahankan agar kontrak pemanggil lama tidak putus,
    return max(0, (float)$total - (float)$discount);
}

// Flash message
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$savedPayment = $flash['print_payment'] ?? null;
$inputPaymentSaved = ($flash['type'] ?? '') === 'success' && is_array($savedPayment)
    && ($savedPayment['source'] ?? '') === 'input'
    && (int)($savedPayment['unit_id'] ?? 0) === unit_active_id()
    && (int)($savedPayment['actor_id'] ?? 0) === (int)$_SESSION['admin_id'];
$savedPaymentReceiptUrl = null;
if ($inputPaymentSaved) {
    require_once __DIR__.'/../includes/payment_permissions.php';
    try {
        $savedPaymentId = (int)($savedPayment['id'] ?? 0);
        $receipt = hp_one($koneksi, 'SELECT unit_id FROM bayar WHERE id=?', [$savedPaymentId]);
        if ($receipt && payment_print_allowed((int)$receipt['unit_id'])) {
            $savedPaymentReceiptUrl = '../laporan/cetak_struk.php?' . http_build_query(['id' => $savedPaymentId]);
        }
    } catch (Throwable $error) {
        error_log('Tautan struk setelah input pembayaran tidak tersedia: ' . $error->getMessage());
    }
}
$paymentDraft = $inputPaymentSaved ? null : ($_SESSION['payment_drafts_by_unit'][unit_active_id()] ?? $_SESSION['payment_draft'] ?? null);
$periodEnabled = payment_period_schema_ready($koneksi) && spp_billing_schema_ready($koneksi);
$periodMode = $paymentDraft['payment_plan'] ?? 'monthly';
$periodChoice = $paymentDraft['period_choice'] ?? '';
unset($_SESSION['payment_drafts_by_unit'][unit_active_id()]);
unset($_SESSION['payment_draft']);
?>
<!DOCTYPE html>
<html lang="id" data-palette="<?= unit_palette_for_view(isset($reportUnitId) ? (int)$reportUnitId : null) ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Input Pembayaran | SistemSPP</title>
  <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=2" />
  <meta name="description" content="Form input transaksi pembayaran siswa." />
<link rel="stylesheet" href="../assets/css/style.css?v=duselector8&amp;mtime=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" />
  <link rel="stylesheet" href="../assets/css/date_controls.css?v=duselector8&amp;mtime=<?= filemtime(__DIR__ . '/../assets/css/date_controls.css') ?>" />
  <link rel="stylesheet" href="../assets/css/payment_history.css?v=<?= filemtime(__DIR__ . "/../assets/css/payment_history.css") ?>">
  <link rel="stylesheet" href="../assets/css/payment_details.css?v=<?= filemtime(__DIR__ . "/../assets/css/payment_details.css") ?>">
  <link rel="stylesheet" href="../assets/css/payment_saved_feedback.css?v=<?= filemtime(__DIR__.'/../assets/css/payment_saved_feedback.css') ?>">
  <link rel="stylesheet" href="../assets/css/payment_period.css?v=<?= filemtime(__DIR__.'/../assets/css/payment_period.css') ?>">
  <!-- Prevent theme flash -->
  <script>(function(){var t=localStorage.getItem('spp_theme')||'light';document.documentElement.setAttribute('data-theme',t);})();</script>
<link rel="stylesheet" href="../assets/css/rombel_payment_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/rombel_payment_refinement.css') ?>">
<link rel="stylesheet" href="../assets/css/payment_ui_polish.css?v=<?= filemtime(__DIR__ . '/../assets/css/payment_ui_polish.css') ?>">
<link rel="stylesheet" href="../assets/css/history_rombel_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/history_rombel_refinement.css') ?>">
<link rel="stylesheet" href="../assets/css/payment_workspace_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/payment_workspace_refinement.css') ?>"><link rel="stylesheet" href="../assets/css/payment_content_plain.css?v=<?= filemtime(__DIR__ . '/../assets/css/payment_content_plain.css') ?>"><link rel="stylesheet" href="../assets/css/desktop_readability.css?v=<?= filemtime(__DIR__.'/../assets/css/desktop_readability.css') ?>"></head>
<body class="payment-content-plain payment-input-controls ui-time-polish">

  <div class="bg-orbs">
    <div class="orb orb-1"></div><div class="orb orb-2"></div><div class="orb orb-3"></div>
  </div>

  <div class="layout">
    <!-- Sidebar -->
    <?php include '../includes/sidebar.php'; ?>
    <?php session_write_close(); ?>

    <!-- Main -->
    <main class="main-content">
      <div class="topbar">
        <button class="sidebar-toggle" onclick="toggleSidebar()" id="btn-sidebar-toggle">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>
        <div class="topbar-title">
          <h2>Form Transaksi Pembayaran</h2>
          <span class="breadcrumb">SistemSPP / Pembayaran / Input</span>
        </div>
        <div class="clock-badge" id="liveClock">--:--:--</div>
      </div>

      <?php if ($flash && ($flash['scope'] ?? '') !== 'spp'): ?>
      <div class="alert alert-<?= $flash['type'] ?>" id="flash-msg"<?= $inputPaymentSaved ? ' data-operation-result-skip' : '' ?>>
        <?= htmlspecialchars($flash['msg']) ?>
        <?php if ($inputPaymentSaved && $savedPaymentReceiptUrl): ?>
        <a href="<?= htmlspecialchars($savedPaymentReceiptUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Cetak struk</a>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php require __DIR__.'/../includes/payment_nojs.php'; ?>
      <div class="main-card" id="payment-interactive-card">
        <div class="card-title-row">
          <div class="card-title">
            Input Pembayaran Siswa
          </div>
        </div>

        <form method="POST" action="../pembayaran/proses.php" id="form-bayar"<?= $periodEnabled ? ' class="payment-period-enabled"' : '' ?>>
          <input type="hidden" name="_operational_unit" value="<?= unit_active_id() ?>" />
          <input type="hidden" name="aksi" value="input" />
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_payment'], ENT_QUOTES, 'UTF-8') ?>" />
          <input type="hidden" name="request_key" value="<?= $paymentRequestKey ?>" />

          <!-- Pengaturan transaksi + ringkasan tagihan -->
          <div class="top-info-row payment-input-top">
            <div class="info-group payment-settings-group" aria-label="Pengaturan transaksi">
              <h3 class="payment-panel-kicker">
                <svg class="payment-control-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h13a2 2 0 0 0 2-2v-3M3 8h17a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-4a4 4 0 0 1 0-8m1 4h.01"/></svg>
                Pengaturan Transaksi
              </h3>
              <?php if (!$periodEnabled): ?><input type="hidden" name="payment_plan" value="monthly" /><?php endif; ?>
              <div class="payment-settings-grid">
                <div class="field-row payment-field-card payment-date-card">
                  <label class="field-label" for="tgl-bayar">
                    Tanggal Bayar
                  </label>
                  <input class="field-input" type="date" id="tgl-bayar" name="tanggal_bayar"
                    value="<?= htmlspecialchars($paymentDraft['tanggal_bayar'] ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>" required />
                </div>
                <div class="field-row payment-field-card payment-period-card<?= $periodEnabled ? ' payment-period-interactive' : '' ?>">
                  <?php if ($periodEnabled): ?><div class="payment-period-layout"><?php endif; ?>
                  <?php if ($periodEnabled) require __DIR__.'/../includes/payment_period_fields.php'; ?>
                  <fieldset class="payment-period-monthly-fieldset"<?= $periodEnabled ? ' data-payment-period-monthly' : '' ?>>
                  <label class="field-label" for="bulan-bayar" id="payment-period-label"<?= $periodEnabled ? ' hidden' : '' ?>>
                    Bulan Tagihan SPP &amp; Komite
                  </label>
                  <div class="field-group-inline payment-period-inputs">
                    <?php if ($periodEnabled): ?><label class="payment-period-caption" for="bulan-bayar">Bulan Tagihan</label><?php endif; ?>
                    <select class="field-input field-select month-code-select" id="bulan-bayar" name="bulan_bayar" required>
                      <?php
                      $month_labels = [
                          '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
                          '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
                          '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
                      ];
                      $cur = date('m');
                      foreach ($month_labels as $code => $label) {
                          echo "<option value=\"$code\" data-label=\"$label\"" . ((string)$code === $cur ? ' selected' : '') . ">$label</option>";
                      }
                      ?>
                    </select>
                    <div class="payment-year-picker">
                      <label class="payment-year-caption" for="tahun-bayar">Tahun Tagihan</label>
                      <input class="field-input payment-year-select" type="text" inputmode="numeric" pattern="\d{4}" maxlength="4"
                        id="tahun-bayar" name="tahun_bayar" value="<?= date('Y') ?>" autocomplete="off" required />
                      <div class="payment-year-options" role="listbox" aria-label="Tahun Tagihan">
                        <?php for ($y = (int)date('Y') - 6; $y <= (int)date('Y') + 10; $y++): ?>
                        <button type="button" class="payment-year-option" data-year="<?= $y ?>" role="option"><?= $y ?></button>
                        <?php endfor; ?>
                      </div>
                    </div>
                  </div>
                  </fieldset>
                  <?php if ($periodEnabled): ?></div><?php endif; ?>
                </div>
                <div class="field-row payment-field-card payment-method-card">
                  <label class="field-label" for="sistem-pembayaran">
                    Sistem Pembayaran
                  </label>
                  <select class="field-input field-select" id="sistem-pembayaran" name="sistem_pembayaran" required>
                    <option value="" selected disabled>Pilih metode</option>
                    <option value="Tunai">Tunai</option>
                    <option value="VA">VA</option>
                    <option value="Qris">Qris</option>
                  </select>
                </div>
              </div>
            </div>
            <section class="payment-overview-panel" aria-label="Ringkasan pembayaran">
              <div class="payment-current-total">
                <span>TOTAL BAYAR</span>
                <strong id="totalJumlah" aria-live="polite">Rp 0</strong>
                <input type="hidden" name="total_jumlah" id="hidden-total" value="0" />
              </div>
            </section>
          </div>

          <!-- Data Siswa -->
          <div class="section-divider"><span>Data Siswa</span></div>
          <div class="fields-grid">
            <div class="field-row full-span">
              <label class="field-label" for="siswa-search">Cari Siswa (Nama / NIS / NIS Diknas)</label>
              <div class="search-box">
                <svg class="payment-control-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m17 17 4 4"/></svg>
                <input type="text" id="siswa-search" list="siswa-list" placeholder="Ketik nama, NIS, atau NIS Diknas..." oninput="pilihSiswaDatalist(this)" autocomplete="off" />
              </div>
              <datalist id="siswa-list">
                <?php while ($s = $siswa_list->fetch_assoc()):
                    $s['is_placeholder'] ??= 1;
                    $classLabel = $s['graduation_year'] ? 'LULUS · TA '.$s['graduation_year'] : class_label($s);
                ?>
                <option value="<?= htmlspecialchars($s['NAMA'].' · NIS '.$s['NO_INDUK']) ?>"
                  data-nis="<?= htmlspecialchars($s['NO_INDUK']) ?>" data-student-id="<?= (int)$s['id'] ?>"
                  data-diknas="<?= htmlspecialchars((string)($s['NO_induk_diknas'] ?? '')) ?>"
                  data-nama="<?= htmlspecialchars($s['NAMA']) ?>"
                  data-kelas="<?= htmlspecialchars($classLabel) ?>"
                  data-is-graduate="<?= $s['graduation_year'] || $s['legacy_kind']==='alumni' ? '1' : '0' ?>"
                  data-graduation-year="<?= htmlspecialchars((string)$s['graduation_year']) ?>"
                  data-payment-details-lazy="1"
                  data-total-spp="<?= money_attr($s['SPP_PERBULAN']) ?>"
                  data-total-komite="<?= money_attr($s['POMG']) ?>">
                  <?= htmlspecialchars($s['NAMA']) ?> (<?= htmlspecialchars($classLabel) ?>)
                </option>
                <?php endwhile; ?>
              </datalist>
            </div>
            <div class="field-row">
              <label class="field-label" for="disp-nis">No. Induk</label>
              <input class="field-input" type="text" id="disp-nis" name="no_induk" placeholder="Otomatis terisi" readonly required />
            </div>
            <div class="field-row">
              <label class="field-label" for="disp-nama">Nama Siswa</label>
              <input class="field-input" type="text" id="disp-nama" placeholder="Otomatis terisi" readonly />
            </div>
            <div class="field-row">
              <label class="field-label" for="disp-kelas">Kelas</label>
              <input class="field-input" type="text" id="disp-kelas" placeholder="Otomatis terisi" readonly />
            </div>
          </div>

          <!-- Rincian Pembayaran -->
          <?php if ($periodEnabled) require __DIR__.'/../includes/payment_period_preview.php'; ?>
          <div class="section-divider"><span>Rincian Pembayaran</span></div>
          <div class="alert alert-warning payment-overpaid-alert" id="payment-overpaid-alert" hidden></div>
          <div class="alert alert-warning payment-input-overlimit-alert" id="payment-input-overlimit-alert" hidden></div>
          <div class="table-container">
            <table class="payment-table form-payment-table">
              <thead>
                <tr>
                  <th>Komponen Bayar</th>
                  <th>Total Tagihan (Rp)</th>
                  <th>Sudah Terbayar (Rp)</th>
                  <th>Sisa (Rp)</th>
                  <th>Input Bayar (Rp)</th>
                </tr>
              </thead>
              <tbody>
                <?php
                $komponen = [
                  ['psb', 'Uang PSB', 'uang_psb'],
                  ['spp', 'Uang SPP Diterima', 'uang_spp'],
                  ['komite', 'Uang Komite', 'uang_komite'],
                  ['du', 'Daftar Ulang', 'uang_du']
                ];
                foreach ($komponen as $i => $k):
                  [$key, $label, $name] = $k;
                ?>
                <tr class="<?= $i % 2 === 0 ? 'row-highlight' : '' ?>"<?= $periodEnabled && in_array($key, ['spp', 'komite'], true) ? ' data-payment-period-monthly-row' : '' ?>>
                  <td><?php if($key==='du'): ?><div class="du-bill-selector"><button type="button" class="du-selector-trigger" id="du-selector-trigger" aria-haspopup="listbox" aria-controls="du-selector-menu" aria-expanded="false"><span class="du-trigger-label"><?= $label ?></span><span class="du-arrear-warning" id="du-arrear-warning" role="img" hidden></span><span class="du-chevron" aria-hidden="true"><svg viewBox="0 0 16 16" focusable="false"><path d="M3.5 6 8 10 12.5 6"/></svg></span></button><div class="du-selector-menu" id="du-selector-menu" role="listbox" aria-label="Pilih tagihan Daftar Ulang" tabindex="-1" hidden></div></div><?php else: ?><span class="comp-label"<?= $key === 'spp' ? ' id="spp-component-label"' : '' ?>><?= $label ?></span><?php endif; ?><?php if($key==='spp'): ?><small class="du-inline-context du-context-label" id="spp-context-label">Pilih bulan tagihan.</small><?php endif; ?><?php if($key==='komite'): ?><small class="du-inline-context du-context-label" id="komite-context-label">Lunas penuh per bulan.</small><?php endif; ?><?php if(in_array($key,['psb'],true)): ?><small class="du-inline-context du-context-label" id="<?=$key?>-context-label">Pilih siswa untuk melihat tagihan.</small><?php endif; ?><?php if($key==='du'): ?><small class="du-inline-context du-context-label" id="du-context-label">Pilih siswa untuk melihat tagihan.</small><small class="du-inline-context du-master-warning" id="du-master-warning" hidden></small><?php endif; ?></td>
                  <td data-label="Total Tagihan"><input class="tbl-input tbl-system" type="text" value="0" id="<?=$key?>-total" readonly tabindex="-1" aria-readonly="true" /></td>
                  <td data-label="Sudah Terbayar"><input class="tbl-input tbl-system" type="text" value="0" id="<?=$key?>-bayar" readonly tabindex="-1" aria-readonly="true" /></td>
                  <td data-label="Sisa"><input class="tbl-input tbl-system tbl-system-sisa" type="text" value="0" id="<?=$key?>-sisa" readonly tabindex="-1" aria-readonly="true" /></td>
                  <td data-label="Input Bayar"><input class="tbl-input tbl-pay tbl-readonly" type="text" data-payment-entry-amount inputmode="decimal"
                        id="<?=$key?>-input" name="<?= $name ?>" placeholder="0" readonly aria-readonly="true" aria-describedby="<?=$key?>-context-label" /></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <input type="hidden" id="kelas-du" name="kelas_du" value="" />
          <input type="hidden" id="tahun-ajaran-du" name="tahun_ajaran_du" value="<?= htmlspecialchars($activeAcademicYear) ?>" />
          <input type="hidden" id="tagihan-daftar-ulang-id" name="tagihan_daftar_ulang_id" value="" />
          <input type="hidden" id="du-expected-total" name="du_expected_total" value="" />
          <input type="hidden" id="du-expected-paid" name="du_expected_paid" value="" />

          <!-- Lain-lain -->
          <div class="section-divider"><span>Lain-lain</span></div>
          <div class="alert alert-warning biaya-lain-overpaid-alert" id="biaya-lain-overpaid-alert" hidden></div>
          <div class="lainlain-grid" id="biaya-lain-list">
            <div class="lainlain-row biaya-lain-row">
              <span class="ll-num">1</span>
              <input type="hidden" name="biaya_lain_detail_id[]" value="" />
              <label class="ll-field ll-field-kind">
                <span class="ll-field-label">Jenis</span>
                <select class="field-input field-select biaya-lain-select" name="biaya_lain_tagihan_id[]">
                  <option value="">-- Pilih Biaya / Tagihan Lama --</option>
                </select>
              </label>
              <label class="ll-field"><span class="ll-field-label">Total</span><input class="field-input biaya-lain-total" type="text" value="0" placeholder="Total" readonly aria-label="Total biaya lain" /></label>
              <label class="ll-field"><span class="ll-field-label">Sudah Dibayar</span><input class="field-input biaya-lain-paid" type="text" value="0" placeholder="Sudah" readonly aria-label="Sudah dibayar biaya lain" /></label>
              <label class="ll-field"><span class="ll-field-label">Sisa</span><input class="field-input biaya-lain-sisa" type="text" value="0" placeholder="Sisa" readonly aria-label="Sisa biaya lain" /></label>
              <label class="ll-field"><span class="ll-field-label">Bayar</span><input class="field-input biaya-lain-nominal" type="text" data-payment-entry-amount inputmode="decimal" placeholder="0" name="biaya_lain_nominal[]" aria-label="Input bayar biaya lain" /></label>
              <button class="btn-icon-danger btn-remove-biaya-lain" type="button" title="Hapus baris" aria-label="Hapus baris">Hapus</button>
            </div>
          </div>
          <button class="btn btn-ghost btn-add-biaya-lain" id="btn-add-biaya-lain" type="button">
            Tambah Biaya Lain
          </button>
          <template id="biaya-lain-row-template">
            <div class="lainlain-row biaya-lain-row">
              <span class="ll-num"></span>
              <input type="hidden" name="biaya_lain_detail_id[]" value="" />
              <label class="ll-field ll-field-kind">
                <span class="ll-field-label">Jenis</span>
                <select class="field-input field-select biaya-lain-select" name="biaya_lain_tagihan_id[]">
                  <option value="">-- Pilih Biaya / Tagihan Lama --</option>
                </select>
              </label>
              <label class="ll-field"><span class="ll-field-label">Total</span><input class="field-input biaya-lain-total" type="text" value="0" placeholder="Total" readonly aria-label="Total biaya lain" /></label>
              <label class="ll-field"><span class="ll-field-label">Sudah Dibayar</span><input class="field-input biaya-lain-paid" type="text" value="0" placeholder="Sudah" readonly aria-label="Sudah dibayar biaya lain" /></label>
              <label class="ll-field"><span class="ll-field-label">Sisa</span><input class="field-input biaya-lain-sisa" type="text" value="0" placeholder="Sisa" readonly aria-label="Sisa biaya lain" /></label>
              <label class="ll-field"><span class="ll-field-label">Bayar</span><input class="field-input biaya-lain-nominal" type="text" data-payment-entry-amount inputmode="decimal" placeholder="0" name="biaya_lain_nominal[]" aria-label="Input bayar biaya lain" /></label>
              <button class="btn-icon-danger btn-remove-biaya-lain" type="button" title="Hapus baris" aria-label="Hapus baris">Hapus</button>
            </div>
          </template>

          <input type="hidden" id="potongan-spp" name="potongan_spp" value="0" />

          <input type="hidden" id="catatan" name="catatan" value="">
          <div class="section-divider"><span>History Transaksi Siswa</span></div>
          <?php require __DIR__.'/../includes/student_payment_history_ui.php'; ?>

          <!-- Action Buttons -->
          <div class="action-bar">
            <button type="submit" class="btn btn-primary" id="btn-input">
              <span id="payment-submit-label">Simpan</span>
            </button>
            <button type="reset" class="btn btn-ghost" id="btn-reset" onclick="resetForm()">
              Reset
            </button>
            <a href="../pembayaran/lihat.php" class="btn btn-warning" id="btn-lihat">
              Lihat Data
            </a>
            <a href="../dashboard.php" class="btn btn-ghost" id="btn-keluar">
              Keluar
            </a>
          </div>
        </form>
      </div>
    </main>
  </div>

  <?php $showPaymentNoticeIcons = true; include '../includes/spp_warning_modal.php'; ?>
  <?php if ($inputPaymentSaved) require __DIR__.'/../includes/payment_saved_feedback.php'; ?>
  </div>

  <script>
    window.sppDaftarUlangMasters = {};
    window.sppDaftarUlangHasMasters = true;
    window.sppPaymentHistoryUrl = 'history_siswa.php';
    window.sppPaymentHistoryUnit = <?= unit_active_id() ?>;
    window.sppOtherFeeBillsUrl = 'biaya_lain_siswa.php';
    window.sppOtherFeeMasters = <?= json_encode(other_fee_optional_choices($koneksi),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    window.sppPaymentStatusUrl = 'status_spp.php';
    window.sppPublishedBilling = true;
    window.sppFlashWarning = <?= json_encode(
      ($flash['scope'] ?? '') === 'spp' ? ($flash['spp_status'] ?? null) : null,
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>;
    window.paymentDraft = <?= json_encode($paymentDraft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    window.sppInputPaymentSaved = <?= $inputPaymentSaved ? 'true' : 'false' ?>;
  </script>
  <script src="../assets/js/date_format.js?v=<?= filemtime(__DIR__ . '/../assets/js/date_format.js') ?>"></script>
  <script src="../assets/js/other_fee_picker.js?v=<?= filemtime(__DIR__ . "/../assets/js/other_fee_picker.js") ?>"></script>
  <script src="../assets/js/student_payment_history.js?v=<?= filemtime(__DIR__ . '/../assets/js/student_payment_history.js') ?>"></script>
  <script src="../assets/js/app.js?v=<?= filemtime(__DIR__ . '/../assets/js/app.js') ?>"></script>
  <script>
    document.addEventListener('visibilitychange', () => {
      if (document.hidden || !matchMedia('(min-width: 1024px)').matches) return;
      const student = selectedStudentOption();
      if (student?.dataset.nis && student.dataset.paymentDetailsReady === '1') {
        refreshBiayaLainBillsFromServer(student.dataset.nis, true);
      }
    });
  </script>
  <?php if ($periodEnabled): ?><script src="../assets/js/payment_period.js?v=<?= filemtime(__DIR__.'/../assets/js/payment_period.js') ?>"></script><?php endif; ?>
  <?php if ($inputPaymentSaved): ?><script src="../assets/js/payment_saved_feedback.js?v=<?= filemtime(__DIR__.'/../assets/js/payment_saved_feedback.js') ?>"></script><?php endif; ?>
</body>
</html>

