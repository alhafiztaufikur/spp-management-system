<?php
session_start();
unset($_GET['undated'], $_GET['include_undated']);
require_once __DIR__.'/../koneksi.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/parent_letter_drafts.php';
requireRole(['admin','bendahara','kasir']);
require_once __DIR__.'/../includes/letter_workspace.php';
require_once __DIR__.'/../includes/read_session.php';
$letterMode = letter_workspace_mode();
if ($letterMode === 'shell') {
    $letterMode = ($_GET['rekap'] ?? '') === '1' ? 'full' : 'deferred';
}
$studentsApplied = $letterMode !== 'deferred';
require_once __DIR__.'/../includes/parent_letter_principals.php';
require_once __DIR__.'/../includes/account_letter_ui.php';
if(empty($_SESSION['csrf_parent_principal']))$_SESSION['csrf_parent_principal']=bin2hex(random_bytes(32));
if(empty($_SESSION['csrf_parent_letter']))$_SESSION['csrf_parent_letter']=bin2hex(random_bytes(32));
read_session_release();
$signerPanels=[];
foreach(['principal','finance'] as $signerRole){
    try{
        $states=[];
        if(plp_schema_ready($koneksi,$signerRole)){
            foreach(unit_active_id()===0?[1,2,3]:[unit_active_id()] as $unit)$states[]=plp_state($koneksi,$unit,$signerRole);
        }
        $signerPanels[$signerRole]=$states;
    }catch(Throwable $e){$signerPanels[$signerRole]=[];}
}
$classes=report_classes($koneksi);
$filters=parent_letter_filters($koneksi,$_GET,$classes);
filter_output_start();
$today=report_letter_today();
if ($studentsApplied) {
    $allFilters=$filters;
    $allFilters['kelas']='';$allFilters['q']='';unset($allFilters['_multi']['kelas']);
    $allStudents=parent_letter_debts($koneksi,$allFilters,$today);
    $students=[];
    $total=0.0;
    $letterUnit=unit_active_id();
    foreach($allStudents as $student){
        if(!report_class_matches_row($filters,$student)||!report_row_matches_query($student,$filters['q']))continue;
        $total+=$student['total_tunggakan'];
        $students[]=[
            'key'=>unit_student_key($student),'nama'=>$student['nama'],'nis'=>$student['nis'],
            'diknas'=>$student['nis_diknas'],'kelas'=>$student['kelas'],'tagihan'=>count($student['items']),
            'sisa'=>report_money($student['total_tunggakan']),
            'unit'=>$letterUnit===0?(int)$student['unit_id']:null,
        ];
    }
    $allCount=count($allStudents);
    unset($allStudents);
    $printFilters=['siswa_status'=>$filters['siswa_status'],'letter_unit'=>$letterUnit];
}
letter_workspace_open('parent',$letterMode,unit_active_id()); ?>
<section class="main-card letter-list-card"><div class="letter-list-head"><div class="letter-list-heading"><span class="recap-class-overline">SURAT KE ORANG TUA</span><h1>Pilih siswa yang akan dikirimi surat</h1><p>Tunggakan sampai <?= report_e(report_date_label($today)) ?>.</p></div>
    <div class="letter-total"><span>Siswa dengan tunggakan</span>
        <span class="letter-skeleton-value letter-skeleton-value--number letter-skeleton-value--large" data-letter-pending aria-hidden="true"<?= $studentsApplied ? ' hidden' : '' ?>></span>
        <span class="letter-skeleton-value" data-letter-pending aria-hidden="true"<?= $studentsApplied ? ' hidden' : '' ?>></span>
        <?php if ($studentsApplied): ?><strong data-letter-data><?= number_format(count($students)) ?></strong><span data-letter-data>Total <?= report_e(report_money($total)) ?></span><?php endif; ?>
    </div></div>
<?php include __DIR__.'/../includes/parent_letter_principal_panel.php'; ?>
<form method="get" class="letter-filters" data-letter-filter><input type="hidden" name="rekap" value="1"><div class="field-row"><label class="field-label" for="letter-class">Kelas/Rombel</label><select class="field-input field-select" id="letter-class" name="kelas" data-filter-multiple><option value="">Semua Rombel</option><?php foreach(range(...unit_level_bounds()) as $level): ?><option value="tingkat:<?= $level ?>" <?= $filters['kelas']==='tingkat:'.$level?'selected':'' ?>>Semua Kelas <?= $level ?></option><?php endforeach; ?><?php foreach($classes as $class): ?><option value="rombel:<?= (int)$class['id'] ?>" <?= $filters['kelas']==='rombel:'.(int)$class['id']?'selected':'' ?>><?= report_e($class['label']) ?></option><?php endforeach; ?></select></div><div class="field-row"><label class="field-label" for="letter-status">Status Siswa</label><select class="field-input field-select" id="letter-status" name="siswa_status" data-filter-multiple><?php foreach(['active'=>'Aktif','archived'=>'Arsip/Lulus','all'=>'Semua'] as $key=>$label): ?><option value="<?= $key ?>" <?= $filters['siswa_status']===$key?'selected':'' ?>><?= report_e($label) ?></option><?php endforeach; ?></select></div><div class="field-row letter-search"><label class="field-label" for="letter-q">Cari siswa</label><input class="field-input" id="letter-q" name="q" value="<?= report_e($filters['q']) ?>" placeholder="Nama, NIS, atau NIS Diknas"></div><button class="btn btn-primary" type="submit">Tampilkan Siswa</button></form>
<?php letter_results_placeholder('Pilih filter, lalu klik Tampilkan Siswa.', $studentsApplied); ?>
<?php if ($studentsApplied): ?><div data-letter-data>
<div class="letter-actions" aria-label="Pilihan cetak surat">
  <div class="letter-action-copy"><strong><?= number_format(count($students)) ?> surat sesuai filter</strong></div>
  <div class="letter-action-buttons">
    <form id="letter-selection" method="post" action="surat_orang_tua_draf.php" target="_blank" rel="noopener">
      <input type="hidden" name="csrf" value="<?= report_e($_SESSION['csrf_parent_letter']) ?>">
      <input type="hidden" name="letter_unit" value="<?= $letterUnit ?>">
      <input type="hidden" name="students" value="">
      <?php foreach($GLOBALS['spp_filter_choices']['siswa_status']['values'] as $status): ?><input type="hidden" name="siswa_status[]" value="<?= report_e($status) ?>"><?php endforeach; ?>
      <button type="submit" class="btn btn-ghost" id="print-selected" disabled>Cetak Dipilih (0)</button>
    </form>
    <a class="btn btn-primary <?= !$allCount?'is-disabled':'' ?>" target="_blank" rel="noopener" <?= $allCount?'':'aria-disabled="true" tabindex="-1"' ?> href="surat_orang_tua_susun.php?<?= report_e(filter_build_query(['mode'=>'all']+$printFilters)) ?>">Cetak Semua Rombel (<?= $allCount ?>)</a>
  </div>
</div>
<p class="letter-table-hint">Geser tabel ke samping untuk melihat sisa tagihan dan tombol cetak.</p>
<div class="table-container letter-table-wrap" role="region" tabindex="0" aria-label="Daftar siswa dengan tunggakan, dapat digeser ke samping"><table class="data-table letter-student-table"><thead><tr><th class="letter-select-cell"><label class="letter-select-all"><input type="checkbox" id="select-page" aria-label="Pilih semua siswa pada halaman ini"><span>Pilih</span></label></th><th>Siswa</th><th>Kelas</th><th>Jumlah Tagihan</th><th>Sisa Tagihan</th><th class="letter-action-cell">Surat</th></tr></thead><tbody id="letter-student-rows">
  <?php if(!$students): ?><tr><td colspan="6" class="letter-empty">Tidak ada siswa dengan tunggakan pada filter ini.</td></tr><?php endif; ?>
  <?php foreach(array_slice($students,0,25) as $student):
      $printUrl='surat_orang_tua_susun.php?'.filter_build_query(['mode'=>'single','student_key'=>$student['key']]+$printFilters); ?>
    <tr class="letter-student-row"><td class="letter-select-cell"><input type="checkbox" class="letter-select" value="<?= report_e($student['key']) ?>" aria-label="Pilih <?= report_e($student['nama']) ?>"></td>
      <td class="letter-student-name"><strong><?php if($student['unit']!==null): ?><span class="unit-record-pill" data-unit="<?= $student['unit'] ?>"><?= report_e(unit_label($student['unit'])) ?></span> <?php endif; ?><span data-student-name><?= report_e($student['nama']) ?></span></strong><small>NIS <?= report_e($student['nis']) ?><?= $student['diknas']!==''?' · Diknas '.report_e($student['diknas']):'' ?></small></td>
      <td><?= report_e($student['kelas']) ?></td><td><?= $student['tagihan'] ?> tagihan</td><td class="money"><?= report_e($student['sisa']) ?></td>
      <td class="letter-action-cell"><a class="btn btn-ghost btn-sm" target="_blank" rel="noopener" aria-label="Cetak surat untuk <?= report_e($student['nama']) ?>" href="<?= report_e($printUrl) ?>">Cetak Surat</a></td></tr>
  <?php endforeach; ?>
</tbody></table></div>
<div class="letter-pages"><span id="page-info"></span><div><button type="button" class="btn btn-ghost btn-sm" id="page-prev">Sebelumnya</button><button type="button" class="btn btn-ghost btn-sm" id="page-next">Berikutnya</button></div></div>
</div><?php endif; ?></section>
<?php if ($studentsApplied): ?>
<script id="letter-list-data" type="application/json"><?= json_encode(['students'=>array_slice($students,25),'total'=>count($students),'unitLabels'=>array_map('unit_label',[1=>1,2=>2,3=>3])],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<?php endif; ?>
<?php letter_workspace_close('parent',$letterMode); ?>
