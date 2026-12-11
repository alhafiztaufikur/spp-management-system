<?php
session_start();
require_once __DIR__.'/../koneksi.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/parent_letter_drafts.php';
require_once __DIR__.'/../includes/account_letter_ui.php';
require_once __DIR__.'/../includes/read_session.php';
requireRole(['admin','bendahara','kasir']);
header('Cache-Control: no-store, private');
try {
    if(isset($_GET['draft'])&&!is_string($_GET['draft']))throw new InvalidArgumentException('Draf tidak valid.');
    $token=$_GET['draft']??'';
    if($token===''){
        $token=parent_letter_start_draft($koneksi,$_GET);
        header('Location: surat_orang_tua_susun.php?draft='.$token);exit;
    }
    $draft=parent_letter_draft_read($token);
}catch(Throwable $e){http_response_code(400);echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Surat tidak tersedia</title><p>'.report_e($e->getMessage()).'</p><a href="surat_orang_tua.php">Kembali ke daftar surat</a></html>';exit;}
if(empty($_SESSION['csrf_parent_letter']))$_SESSION['csrf_parent_letter']=bin2hex(random_bytes(32));
read_session_release();
$preview=($_GET['preview']??'')==='1';$pdfUrl='surat_orang_tua_pdf.php?draft='.$token;
$recipientCount=count($draft['students']);
[$previewPage,$previewPages,$previewStart,$previewEnd]=parent_letter_preview_page($recipientCount,$_GET['page']??1);
$previewPdf=$previewPages>1?$pdfUrl.'&preview_page='.$previewPage:$pdfUrl;
$layoutVersion=$draft['layout_version']??1;
$recipients=[];
if(!$preview){
    foreach($draft['students'] as $student){
        $recipients[]=['key'=>unit_student_key($student),'name'=>$student['nama'],'nis'=>$student['nis'],'class'=>$student['kelas'],
            'unit'=>unit_label((int)$student['unit_id']),'debt'=>report_parent_letter_debt_values($student,$layoutVersion)];
    }
    $defaults=report_parent_letter_body_defaults($draft['today'],$layoutVersion);
    $defaultBody=['opening'=>$defaults['opening'],'closing'=>$defaults['closing_intro'].$defaults['closing_end']];
    $legacyClosing=array_map('parent_letter_message_markup',$draft['messages']);
}
?>
<!doctype html><html lang="id" data-palette="<?= unit_palette_for_view() ?>"<?= $preview?'':' class="parent-letter-compose-page"' ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $preview?'Pratinjau':'Susun' ?> Surat Orang Tua | SistemSPP</title>
<link rel="icon" href="../assets/img/favicon.png"><link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__.'/../assets/css/style.css') ?>"><link rel="stylesheet" href="../assets/css/parent_letter_workspace.css?v=<?= filemtime(__DIR__.'/../assets/css/parent_letter_workspace.css') ?>">
<link rel="stylesheet" href="../assets/css/workspace_readability.css?v=<?= filemtime(__DIR__.'/../assets/css/workspace_readability.css') ?>">
<?php if($preview): ?><link rel="stylesheet" href="../assets/css/global_report_scope.css?v=<?= filemtime(__DIR__.'/../assets/css/global_report_scope.css') ?>"><?php endif; ?>
<script>document.documentElement.dataset.theme=localStorage.getItem('spp_theme')||'light';</script></head><body class="parent-letter-workspace" data-readable-workspace="parent"><div class="layout"><?php include __DIR__.'/../includes/sidebar.php'; ?><main class="main-content">
<div class="topbar"><button class="sidebar-toggle" onclick="toggleSidebar()" aria-label="Buka menu"><?= account_letter_icon('menu') ?></button><div class="topbar-title"><h2><?= $preview?'Pratinjau':'Susun' ?> Surat Orang Tua</h2><span class="breadcrumb">Surat Laporan / Orang Tua</span></div><div id="liveClock" class="clock-badge"></div></div>
<div class="parent-compose"><a class="btn btn-ghost parent-back-list" href="surat_orang_tua.php"><?= account_letter_icon('left') ?>Kembali ke daftar</a><section class="main-card parent-letter-card"><header class="parent-compose-header"><div><h1><?= $preview?'Periksa surat sebelum mencetak':'Susun surat untuk setiap siswa' ?></h1><p><?= $recipientCount ?> penerima · Tunggakan sampai <?= report_e(report_date_label($draft['today'])) ?><?= $preview?' · Draf berlaku dua jam sejak dibuat.':'' ?></p></div></header>
<?php if($preview): ?>
<?php require_once __DIR__.'/../includes/report_skeleton.php'; ?>
<div class="parent-compose-actions parent-preview-actions"><a class="btn btn-ghost" href="?draft=<?= report_e($token) ?>"><?= account_letter_icon('left') ?>Kembali ke penyusunan</a><button class="btn btn-primary" type="button" id="parent-print" disabled><?= account_letter_icon('print') ?>Cetak</button><a class="btn btn-ghost" id="parent-download" href="<?= report_e($pdfUrl.'&download=1') ?>"><?= account_letter_icon('download') ?>Unduh PDF</a><a class="btn btn-ghost parent-open-pdf" id="parent-open-pdf" href="<?= report_e($pdfUrl) ?>" target="_blank" rel="noopener" title="Buka PDF di tab baru" aria-label="Buka PDF di tab baru"><?= account_letter_icon('external') ?>Buka PDF</a><span class="parent-compose-status" id="parent-pdf-status" role="status">Menyiapkan PDF…</span></div>
<?php if($previewPages>1): $pageUrl='?draft='.$token.'&preview=1&page='; ?>
<nav class="parent-preview-nav" aria-label="Halaman penerima pratinjau">
  <?php if($previewPage>1): ?><a class="btn btn-ghost" href="<?= report_e($pageUrl.($previewPage-1)) ?>"><?= account_letter_icon('left') ?>Sebelumnya</a><?php endif; ?>
  <span>Penerima <?= $previewStart+1 ?>–<?= $previewEnd ?> dari <?= $recipientCount ?></span>
  <?php if($previewPage<$previewPages): ?><a class="btn btn-ghost" href="<?= report_e($pageUrl.($previewPage+1)) ?>">Berikutnya<?= account_letter_icon('right') ?></a><?php endif; ?>
</nav>
<?php endif; ?>
<div class="parent-preview-viewer" id="parent-preview-viewer" aria-busy="true">
  <div class="report-preview-placeholder" id="parent-pdf-placeholder"><?php report_skeleton_rows(); ?></div>
  <button class="btn btn-ghost" type="button" id="parent-pdf-retry" hidden>Coba Lagi</button>
  <iframe title="Pratinjau PDF surat orang tua" class="parent-preview-frame" id="parent-pdf-frame" data-url="<?= report_e($previewPdf) ?>" hidden></iframe>
  <noscript><a href="<?= report_e($previewPdf) ?>">Buka pratinjau PDF</a></noscript>
</div>
<div class="parent-preview-note"><?= account_letter_icon('info') ?><span><strong>Catatan</strong>Ini adalah pratinjau surat. Pastikan seluruh data dan pesan sudah sesuai sebelum dicetak atau diunduh.</span></div>
<script>
(() => {
  const frame = document.getElementById('parent-pdf-frame');
  const print = document.getElementById('parent-print');
  const download = document.getElementById('parent-download');
  const open = document.getElementById('parent-open-pdf');
  const status = document.getElementById('parent-pdf-status');
  const viewer = document.getElementById('parent-preview-viewer');
  const placeholder = document.getElementById('parent-pdf-placeholder');
  const retry = document.getElementById('parent-pdf-retry');
  const preview = frame.dataset.url;
  const full = open.getAttribute('href');
  const view = '#toolbar=1&navpanes=1&view=FitH';
  let fullRequest, downloading = false, fullShown = false;
  frame.addEventListener('load', () => {
    if (!frame.getAttribute('src')) return;
    frame.hidden = false;
    placeholder.hidden = true;
    viewer.setAttribute('aria-busy', 'false');
    print.disabled = false;
    status.textContent = 'Surat memakai data saat draf dibuat.';
  });

  async function loadPdf(url) {
    const response = await fetch(url, {headers:{Accept:'application/pdf'}});
    if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/pdf')) throw Error('PDF belum tersedia.');
    const filename = response.headers.get('Content-Disposition')?.match(/filename="([^"]+\.pdf)"/i);
    return {url:URL.createObjectURL(await response.blob()), name:filename?.[1] || 'surat-orang-tua.pdf'};
  }

  function linkFull(file) {
    download.href = open.href = file.url;
    download.download = file.name;
    return file;
  }

  function loadFull() {
    if (!fullRequest) {
      status.textContent = 'Menyiapkan PDF lengkap…';
      fullRequest = loadPdf(full).then(linkFull).catch(error => {
        fullRequest = null;
        status.textContent = error.message + ' Coba lagi.';
        throw error;
      });
    }
    return fullRequest;
  }

  function printFrame() {
    try { frame.contentWindow.focus(); frame.contentWindow.print(); }
    catch { window.open(open.href,'_blank','noopener'); }
  }

  print.addEventListener('click', async () => {
    if (fullShown || preview === full) { printFrame(); return; }
    print.disabled = true;
    try {
      const file = await loadFull();
      fullShown = true;
      frame.addEventListener('load', printFrame, {once:true});
      frame.src = file.url + view;
    } catch { print.disabled = false; }
  });

  download.addEventListener('click', async event => {
    if (download.hasAttribute('download')) return;
    event.preventDefault();
    if (downloading) return;
    downloading = true;
    try {
      await loadFull();
      download.click();
      status.textContent = 'PDF lengkap siap diunduh.';
    } catch {} finally { downloading = false; }
  });

  function loadPreview() {
    viewer.setAttribute('aria-busy', 'true');
    placeholder.hidden = false;
    retry.hidden = true;
    status.textContent = 'Menyiapkan PDF…';
    (preview === full ? loadFull() : loadPdf(preview)).then(file => {
      frame.src = file.url + view;
    }).catch(() => {
      viewer.setAttribute('aria-busy', 'false');
      placeholder.hidden = true;
      retry.hidden = false;
      status.textContent = 'Pratinjau PDF belum dapat dimuat.';
    });
  }
  retry.addEventListener('click', loadPreview);
  loadPreview();
})();
</script>
<?php else: ?>
<div class="parent-compose-layout">
<aside class="parent-recipients"><h2>Daftar Penerima</h2><label class="parent-search"><?= account_letter_icon('search') ?><input class="field-input" id="recipient-search" placeholder="Cari nama, NIS, atau kelas..." aria-label="Cari penerima"></label><div class="parent-recipient-list"<?= count($recipients)>50?' data-many':'' ?>>
<?php foreach($recipients as $recipient): $key=$recipient['key']; ?><button type="button" class="parent-recipient" data-key="<?= report_e($key) ?>" aria-pressed="false"><span class="parent-recipient-avatar"><?= account_letter_icon('user') ?></span><span><strong><?= report_e($recipient['name']) ?></strong><small><?= report_e($recipient['unit'].' · '.$recipient['nis'].' · '.$recipient['class']) ?></small><small data-message-status><?= !empty($draft['body'][$key])||!empty($legacyClosing[$key])?'Teks disesuaikan':'Teks bawaan' ?></small></span></button><?php endforeach; ?>
</div><p class="parent-recipient-count" id="parent-recipient-count">Menampilkan <?= count($recipients) ?> dari <?= count($recipients) ?> penerima</p></aside>
<section class="parent-editor parent-body-editor" aria-label="Isi surat untuk penerima terpilih">
<?php foreach(['opening'=>'Pembuka','closing'=>'Penutup'] as $section=>$label): ?>
<?php if($section==='closing'): ?>
<section class="parent-debt-card" aria-labelledby="parent-debt-title">
  <header><h2 id="parent-debt-title">Tabel Tunggakan</h2><span class="parent-compose-status">Dari data tunggakan siswa</span></header>
  <div id="parent-debt-table" class="parent-debt-table"><?= report_parent_letter_debt_table($draft['students'][0],$layoutVersion,$recipients[0]['debt']) ?></div>
</section>
<?php endif; ?>
<section class="parent-body-section" data-section="<?= $section ?>">
  <h2 id="parent-<?= $section ?>-title"><?= $label ?></h2>
  <div class="parent-rich-editor">
    <div class="parent-editor-toolbar" role="group" aria-label="Format <?= strtolower($label) ?>">
      <button type="button" data-format="formatBlock" data-value="p" title="Paragraf">Paragraf</button>
      <button type="button" data-format="bold" aria-label="Tebal" aria-pressed="false"><strong>B</strong></button>
      <button type="button" data-format="italic" aria-label="Miring" aria-pressed="false"><em>I</em></button>
      <button type="button" data-format="underline" aria-label="Garis bawah" aria-pressed="false"><u>U</u></button>
      <button type="button" data-format="insertUnorderedList" aria-label="Daftar berpoin" aria-pressed="false">• ≡</button>
      <button type="button" data-format="insertOrderedList" aria-label="Daftar bernomor" aria-pressed="false">1. ≡</button>
    </div>
    <div id="<?= $section==='closing'?'parent-message':'parent-opening' ?>" class="parent-message" contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="parent-<?= $section ?>-title" aria-describedby="parent-<?= $section ?>-count" data-placeholder="Tulis <?= strtolower($label) ?> surat…"></div>
  </div>
  <div class="parent-editor-footer"><span id="parent-<?= $section ?>-count" class="parent-compose-status" data-section-count></span></div>
</section>
<?php endforeach; ?>
<?php if(count($recipients)>1): ?><div class="parent-copy-action"><div><strong>Gunakan isi surat yang sama</strong></div><button type="button" class="parent-copy-button" id="parent-copy"><?= account_letter_icon('copy') ?><span>Terapkan ke Penerima Lain</span><?= account_letter_icon('right') ?></button></div><?php endif; ?>
<div class="parent-editor-actions"><button type="button" class="btn btn-primary" id="parent-preview"><?= account_letter_icon('document') ?>Pratinjau Surat<?= account_letter_icon('right') ?></button><span id="parent-save-status" class="parent-compose-status" role="status" aria-live="polite"></span></div></section>
</div>
<?php if(count($recipients)>1): ?>
<dialog id="parent-copy-dialog" class="parent-copy-dialog" aria-labelledby="parent-copy-title"><header><span class="parent-dialog-icon"><?= account_letter_icon('copy') ?></span><div><h2 id="parent-copy-title">Terapkan isi surat ke penerima lain</h2></div><button type="button" data-copy-close aria-label="Tutup dialog"><?= account_letter_icon('close') ?></button></header><div class="parent-copy-content"><div class="parent-copy-source"><small>Sumber isi surat</small><strong id="copy-source-name"></strong></div><label class="parent-search"><?= account_letter_icon('search') ?><input id="copy-recipient-search" class="field-input" placeholder="Cari penerima..." aria-label="Cari penerima lain"></label><label class="parent-copy-all"><input type="checkbox" id="copy-select-all">Pilih Semua <span id="copy-total"></span></label><div id="copy-recipient-list" class="parent-copy-list"></div><p class="parent-copy-help">Pembuka dan Penutup penerima yang dipilih akan diganti.</p><p id="copy-result" class="parent-compose-status" role="status"></p></div><footer><span id="copy-selected-count"></span><button type="button" class="btn btn-ghost" data-copy-close>Batal</button><button type="button" class="btn btn-primary" id="copy-apply">Terapkan &amp; Pratinjau</button></footer></dialog>
<?php endif; ?>
<script id="parent-draft-data" type="application/json"><?= json_encode(['token'=>$token,'csrf'=>$_SESSION['csrf_parent_letter'],'body'=>$draft['body']??[],'defaults'=>$defaultBody,'legacyClosing'=>$legacyClosing,'recipients'=>$recipients],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE) ?></script><script src="../assets/js/parent_letter_editor.js?v=<?= filemtime(__DIR__.'/../assets/js/parent_letter_editor.js') ?>"></script>
<?php endif; ?></section></div></main></div><script src="../assets/js/date_format.js"></script><script src="../assets/js/app.js"></script></body></html>
