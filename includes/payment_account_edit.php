<?php
$e = static fn($value) => htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$lines = hp_rows($koneksi,'SELECT d.*,t.provenance,t.origin FROM bayar_biaya_lain d
    LEFT JOIN tagihan_biaya_lain t ON t.id=d.tagihan_biaya_lain_id AND t.unit_id=d.unit_id
    WHERE d.bayar_id=? ORDER BY d.urutan,d.id',[$id]);
$masters = other_fee_optional_choices($koneksi);
$choices = array_column($masters,null,'id');
$historyEdit = transaction_authorization_requires_request();
$title = $historyEdit ? 'Ajukan Koreksi Pembayaran' : 'Koreksi Pembayaran';
$date = substr($d['TGL_BYR'],0,10);
$rows = [...$lines, []];
?>
<!doctype html>
<html lang="id" data-palette="<?= $e(unit_palette_for_view()) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($title) ?></title>
  <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__.'/../assets/css/style.css') ?>">
</head>
<body class="sidebar-ready">
<div class="layout">
  <?php include __DIR__.'/sidebar.php'; ?>
  <main class="main-content">
    <div class="main-card">
      <h1><?= $e($title) ?></h1>
      <p><?= $e($d['NAMA']) ?> · Rekening <?= $e($d['owner_code']) ?></p>
      <?php if ($flash): ?><p role="status"><?= $e($flash['msg']) ?></p><?php endif; ?>
      <form method="post" action="proses.php">
        <input type="hidden" name="aksi" value="update">
        <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
        <input type="hidden" name="no_induk" value="">
        <input type="hidden" name="_operational_unit" value="<?= unit_active_id() ?>">
        <input type="hidden" name="csrf_token" value="<?= $e($_SESSION['csrf_payment']) ?>">
        <input type="hidden" name="return_context" value="<?= $e($returnContext) ?>">
        <input type="hidden" name="activity_request_key" value="<?= bin2hex(random_bytes(16)) ?>">
        <div class="fields-grid">
          <div class="field-row"><label class="field-label" for="account-edited-date">Tanggal bayar</label>
            <input id="account-edited-date" class="field-input" type="date" name="tanggal_bayar" value="<?= $e($date) ?>" required></div>
          <div class="field-row"><label class="field-label" for="account-edited-method">Metode</label>
            <select id="account-edited-method" class="field-input field-select" name="sistem_pembayaran">
              <?php foreach (['Tunai','VA','Qris'] as $method): ?><option <?= $d['sistem_pembayaran']===$method?'selected':'' ?>><?= $method ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="section-divider"><span>Biaya Lain</span></div>
        <?php foreach ($rows as $index=>$line):
            $selection = isset($line['master_biaya_lain_id']) ? 'master:'.$line['master_biaya_lain_id'] : '';
        ?>
        <input type="hidden" name="biaya_lain_detail_id[]" value="<?= (int)($line['id'] ?? 0) ?>">
        <div class="fields-grid">
          <div class="field-row"><label class="field-label" for="account-fee-<?= $index ?>">Jenis biaya</label>
            <select id="account-fee-<?= $index ?>" name="biaya_lain_tagihan_id[]" class="field-input field-select">
              <option value="">Pilih biaya</option>
              <?php if ($selection && !isset($choices[$selection])): ?>
                <option value="<?= $e($selection) ?>" selected><?= $e($line['nama_biaya_snapshot']) ?></option>
              <?php endif; ?>
              <?php foreach ($masters as $master): ?>
                <option value="<?= $e($master['id']) ?>" <?= $selection===$master['id']?'selected':'' ?>><?= $e($master['nama']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field-row"><label class="field-label" for="account-amount-<?= $index ?>">Nominal dibayar</label>
            <input id="account-amount-<?= $index ?>" name="biaya_lain_nominal[]" class="field-input" inputmode="decimal"
              placeholder="0" value="<?= isset($line['nominal_snapshot'])?$e(number_format((float)$line['nominal_snapshot'],2,',','.')):'' ?>">
          </div>
        </div>
        <?php endforeach; ?>
        <div class="field-row"><label class="field-label" for="account-note">Catatan</label>
          <input id="account-note" name="catatan" class="field-input" maxlength="255" value="<?= $e($d['KETERANGAN'] ?? '') ?>"></div>
        <?php if ($historyEdit): ?>
          <div class="field-row"><label class="field-label" for="account-reason">Alasan koreksi</label>
            <textarea id="account-reason" name="authorization_reason" class="field-input" minlength="5" maxlength="500" required></textarea></div>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary"><?= $historyEdit?'Ajukan Koreksi':'Simpan Perubahan' ?></button>
        <a class="btn btn-ghost" href="<?= $e($returnUrl) ?>">Kembali</a>
      </form>
    </div>
  </main>
</div>
<script src="../assets/js/app.js?v=<?= filemtime(__DIR__.'/../assets/js/app.js') ?>"></script>
</body>
</html>
