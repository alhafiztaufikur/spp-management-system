<?php
if (!isset($report, $filters, $reportUnitId, $exportQuery, $classes, $classLevels, $koneksi)) {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/letter_workspace.php';

$principalApplied = ($letterMode ?? '') !== 'deferred' && empty($report['error']);
$principalRows = $report['rows'] ?? [];
$principalStudentCount = array_sum(array_column($principalRows, 'jumlah_siswa'));
$principalTotal = array_sum(array_column($principalRows, 'total_tunggakan'));
$principalAverage = $principalStudentCount > 0 ? $principalTotal / $principalStudentCount : 0;
$principalDate = (string)($report['as_of_date'] ?? report_letter_today());
$scopeLabel = report_principal_scope_label($filters, $classes);
$hasClassFilter = $filters['kelas'] !== '' || (isset($filters['_multi']['kelas']) && !filter_is_all($filters['_multi']['kelas']));
$scope = global_report_unit_value($reportUnitId);
$letterQuery = $exportQuery;
unset($letterQuery['view'], $letterQuery['detail'], $letterQuery['mode'], $letterQuery['nis'], $letterQuery['q'], $letterQuery['format'], $letterQuery['download']);
$letterQuery['template'] = 'tunggakan-siswa';
$letterQuery['unit'] = $scope;
$letterQuery['rekap'] = '1';
$recapUrl = 'template.php?' . filter_build_query($letterQuery);
$previewPageUrl = 'template.php?' . filter_build_query(array_merge($letterQuery, ['view'=>'preview', 'mode'=>'filtered']));
$exportQueryBase = array_merge($letterQuery, ['mode'=>'filtered']);
unset($exportQueryBase['letter_full'], $exportQueryBase['rekap']);
$filteredPreview = 'export_global.php?' . filter_build_query(array_merge($exportQueryBase, ['format'=>'preview']));
$allPreview = 'export_global.php?' . filter_build_query(array_merge($exportQueryBase, ['format'=>'preview', 'mode'=>'all', 'kelas'=>['*']]));
$excelPreview = 'export_global.php?' . filter_build_query(array_merge($exportQueryBase, ['format'=>'excel']));
$downloadPdf = 'export_global.php?' . filter_build_query(array_merge($exportQueryBase, ['format'=>'pdf', 'download'=>'1']));

$view = $principalView ?? 'summary';
$detailRow = $principalDetail['row'] ?? null;

$previewLetterHtml = '';
if ($view === 'preview' && $principalRows) {
    require_once __DIR__ . '/report_letters.php';
    $previewLetterHtml = report_principal_letter_html($principalRows, $principalDate, $scopeLabel);
}
?>
<?php if (!empty($report['error'])): ?><div class="principal-error" role="alert">Data rekap gagal dimuat. Silakan coba kembali.</div><?php endif; ?>
<?php if ($view === 'summary'): ?>
        <header class="principal-page-header">
            <span class="recap-class-overline">SURAT KE KEPALA SEKOLAH · <?= report_e(unit_label($reportUnitId)) ?></span>
            <h1>Surat Laporan ke Kepala Sekolah</h1>
            <p>Rekap data tunggakan siswa sebagai bahan pembuatan surat resmi ke kepala sekolah.</p>
        </header>

        <section class="principal-metrics" aria-label="Ringkasan tunggakan">
            <?php
            $statusLabel = ['active'=>'aktif','archived'=>'arsip/lulus','all'=>'semua'][$filters['siswa_status']] ?? 'aktif';
            $metrics = [
                ['Total Tunggakan', report_money($principalTotal), number_format($principalStudentCount).' siswa menunggak', true],
                ['Rombel Menunggak', number_format(count($principalRows)), 'pada cakupan pilihan', false],
                ['Siswa Menunggak', number_format($principalStudentCount), 'status '.$statusLabel, false],
                ['Rata-rata Tunggakan', report_money($principalAverage), 'per siswa menunggak', true],
            ];
            foreach ($metrics as $index => [$label, $value, $note, $money]): ?>
                <article class="principal-metric<?= $index === 0 ? ' principal-metric--primary' : '' ?>"><div>
                    <span class="principal-metric-label"><?= report_e($label) ?></span>
                    <span class="letter-skeleton-value letter-skeleton-value--large<?= $money ? '' : ' letter-skeleton-value--number' ?>" data-letter-pending aria-hidden="true"<?= $principalApplied ? ' hidden' : '' ?>></span>
                    <?php if ($principalApplied): ?><strong class="principal-metric-value" data-letter-data><?= report_e($value) ?></strong><?php endif; ?>
                    <?php if ($index !== 0 || $principalApplied): ?><small class="principal-metric-note"<?= $index === 0 ? ' data-letter-data' : '' ?>><?= report_e($note) ?></small><?php endif; ?>
                </div></article>
            <?php endforeach; ?>
        </section>

        <section class="principal-panel principal-filter-card" aria-labelledby="principal-filter-title">
            <div class="principal-section-heading"><div><h2 id="principal-filter-title">Filter Data</h2><p>Pilih cakupan dan status siswa untuk memperbarui seluruh rekap.</p></div></div>
            <form method="get" class="principal-filter-form" data-letter-filter><input type="hidden" name="rekap" value="1">
                <input type="hidden" name="template" value="tunggakan-siswa"><input type="hidden" name="unit" value="<?= report_e($scope) ?>">
                <div class="field-row"><label class="field-label" for="principal-class">Cakupan Kelas/Rombel</label><select class="field-input field-select" id="principal-class" name="kelas" data-filter-multiple><option value="">Seluruh Kelas/Rombel</option><?php foreach ($classLevels as $level): ?><option value="tingkat:<?= report_e($level) ?>" <?= $filters['kelas'] === 'tingkat:' . $level ? 'selected' : '' ?>>Seluruh Rombel Kelas <?= report_e($level) ?></option><?php endforeach; ?><?php foreach ($classes as $class): ?><option value="rombel:<?= (int)$class['id'] ?>" <?= $filters['kelas'] === 'rombel:' . (int)$class['id'] ? 'selected' : '' ?>>Rombel <?= report_e($class['label']) ?></option><?php endforeach; ?></select></div>
                <div class="field-row"><label class="field-label" for="principal-status">Status Siswa</label><select class="field-input field-select" id="principal-status" name="siswa_status" data-filter-multiple><?php foreach (['active'=>'Aktif','archived'=>'Arsip/Lulus','all'=>'Semua'] as $key=>$label): ?><option value="<?= $key ?>" <?= $filters['siswa_status'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
                <div class="principal-filter-date"><span>Jumlah dihitung sampai</span><strong><?= report_e(report_date_label($principalDate)) ?></strong></div>
                <div class="principal-filter-actions"><button class="btn btn-primary" type="submit">Tampilkan Rekap</button><a class="btn btn-ghost" href="template.php?template=tunggakan-siswa&amp;unit=<?= report_e($scope) ?>">Reset</a></div>
            </form>
        </section>

        <section class="principal-panel principal-recap-card" data-letter-pending<?= $principalApplied ? ' hidden' : '' ?> aria-labelledby="principal-wait-title">
            <div class="principal-section-heading"><h2 id="principal-wait-title">Rekap Tunggakan per Kelas/Rombel</h2></div>
            <?php letter_results_placeholder('Pilih filter, lalu klik Tampilkan Rekap.', $principalApplied); ?>
        </section>
        <?php if ($principalApplied): ?>
        <section class="principal-panel principal-recap-card" data-letter-data aria-labelledby="principal-recap-title">
            <div class="principal-section-heading"><div><h2 id="principal-recap-title">Rekap Tunggakan per Kelas/Rombel</h2><p>Jumlah siswa menunggak dan total nominal per rombel pada <?= report_e($scopeLabel) ?>.</p></div><div class="principal-recap-tools"><label class="principal-search"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg><span class="sr-only">Cari kelas atau rombel</span><input type="search" placeholder="Cari kelas/rombel..." aria-label="Cari kelas atau rombel" data-principal-search></label><a class="btn btn-ghost" target="_blank" rel="noopener" href="<?= report_e($excelPreview) ?>">Preview Excel</a></div></div>
            <p class="principal-search-note">Pencarian hanya menyaring baris di layar. Surat dan Excel mengikuti filter data di atas.</p>
            <div class="principal-table-scroll" role="region" tabindex="0" aria-label="Rekap tunggakan per rombel"><table class="data-table principal-summary-table"><thead><tr><th>No</th><th>Kelas/Rombel</th><th>Siswa Menunggak</th><th>Total Tunggakan</th><th>Porsi Tunggakan</th><th>Aksi</th></tr></thead><tbody>
                <?php foreach ($principalRows as $index=>$row): $percent = $principalTotal > 0 ? 100 * (float)$row['total_tunggakan'] / $principalTotal : 0; $detailUrl = 'template.php?' . filter_build_query(array_merge($letterQuery, ['view'=>'detail', 'detail'=>report_principal_detail_key($row, $reportUnitId === 0)])); ?>
                <tr data-principal-row data-search-text="<?= report_e($row['kelas']) ?>"><td data-label="No"><?= $index + 1 ?></td><td data-label="Kelas/Rombel"><strong><?= report_e($row['kelas']) ?></strong></td><td data-label="Siswa Menunggak"><?= number_format((int)$row['jumlah_siswa']) ?> siswa</td><td data-label="Total Tunggakan" class="money"><?= report_e(report_money($row['total_tunggakan'])) ?></td><td data-label="Porsi Tunggakan"><div class="principal-progress"><span class="principal-progress-track"><span style="width:<?= max(0, min(100, $percent)) ?>%"></span></span><span><?= number_format($percent, 1, ',', '.') ?>%</span></div></td><td data-label="Aksi"><a class="principal-row-action" href="<?= report_e($detailUrl) ?>">Lihat Detail <span aria-hidden="true">&rsaquo;</span></a></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
            <?php if (!$principalRows): ?><div class="principal-empty">Tidak ada siswa yang memiliki tunggakan pada filter ini. <a href="template.php?template=tunggakan-siswa&amp;unit=<?= report_e($scope) ?>">Reset filter</a></div><?php endif; ?>
            <div class="principal-empty principal-search-empty" data-principal-search-empty hidden>Tidak ditemukan kelas/rombel dengan kata kunci tersebut.</div>
            <div class="principal-recap-footer"><span><strong><?= number_format(count($principalRows)) ?></strong> rombel menunggak</span><span><strong><?= number_format($principalStudentCount) ?></strong> siswa menunggak</span><span>Total <strong><?= report_e(report_money($principalTotal)) ?></strong></span></div>
        </section>

        <section class="principal-panel principal-preview-card" data-letter-data><div class="principal-section-heading"><div><h2>Surat untuk <?= report_e($scopeLabel) ?></h2><p>Dokumen resmi memuat total per rombel dan total pilihan, tanpa daftar nama siswa.</p></div><div class="principal-preview-actions"><?php if ($principalRows): ?><a class="btn btn-primary" href="<?= report_e($previewPageUrl) ?>">Pratinjau Surat Pilihan</a><?php else: ?><button class="btn btn-primary" type="button" disabled>Pratinjau Surat Pilihan</button><?php endif; ?><?php if ($hasClassFilter): ?><a class="btn btn-ghost" target="_blank" rel="noopener" href="<?= report_e($allPreview) ?>">Pratinjau Seluruh Kelas</a><?php endif; ?></div></div></section>
        <?php endif; ?>

        <?php elseif ($view === 'detail' && !$detailRow): ?>
        <header class="principal-page-header"><h1>Detail Tunggakan</h1><a class="btn btn-ghost" href="<?= report_e($recapUrl) ?>">&larr; Kembali ke Rekap</a></header>
        <?php if (empty($report['error'])): ?><p class="principal-empty">Rombel ini tidak memiliki tunggakan pada cakupan yang dipilih.</p><?php endif; ?>
        <?php elseif ($view === 'detail'): ?>
        <?php
        $totalClassStudents = $principalDetail['total_students'];
        $detailExcel = 'export_global.php?'.filter_build_query(array_merge($exportQueryBase, [
            'format'=>'excel','view'=>'detail','detail'=>report_principal_detail_key($detailRow, $reportUnitId === 0),
        ]));
        ?>
        <header class="principal-page-header"><span class="recap-class-overline">DETAIL ROMBEL · <?= report_e(unit_label($reportUnitId)) ?></span><h1>Detail Tunggakan — <?= report_e($detailRow['kelas']) ?></h1><p>Daftar siswa yang mempunyai tunggakan pada rombel ini sampai <?= report_e(report_date_label($principalDate)) ?>.</p><a class="btn btn-ghost" href="<?= report_e($recapUrl) ?>">&larr; Kembali ke Rekap</a></header>
        <section class="principal-metrics principal-detail-metrics" aria-label="Ringkasan rombel"><article class="principal-metric"><span class="principal-metric-label">Total Siswa</span><strong class="principal-metric-value"><?= $totalClassStudents === null ? '—' : number_format($totalClassStudents) ?></strong><small class="principal-metric-note">sesuai status pilihan</small></article><article class="principal-metric"><span class="principal-metric-label">Siswa Menunggak</span><strong class="principal-metric-value"><?= number_format((int)$detailRow['jumlah_siswa']) ?></strong><small class="principal-metric-note">pada rombel ini</small></article><article class="principal-metric principal-metric--primary"><span class="principal-metric-label">Total Tunggakan</span><strong class="principal-metric-value"><?= report_e(report_money($detailRow['total_tunggakan'])) ?></strong><small class="principal-metric-note">hingga <?= report_e(report_date_label($principalDate)) ?></small></article></section>
        <section class="principal-panel principal-detail-card"><div class="principal-section-heading"><div><h2>Daftar Siswa Menunggak</h2><p>Rincian ini untuk pemeriksaan operator. Surat kepala sekolah tetap berupa rekap rombel.</p></div><div class="principal-recap-tools"><label class="principal-search"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg><span class="sr-only">Cari nama atau NIS</span><input type="search" placeholder="Cari nama / NIS..." aria-label="Cari nama atau NIS" data-principal-search></label><a class="btn btn-ghost" href="<?= report_e($detailExcel) ?>">Export Excel</a></div></div><div class="principal-table-scroll" role="region" tabindex="0" aria-label="Daftar siswa menunggak"><table class="data-table principal-detail-table"><thead><tr><th>No</th><th>NIS</th><th>Nama Siswa</th><th>Jumlah Tunggakan</th><th>Periode Tagihan</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
            <?php foreach ($principalDetail['students'] as $index=>$student):
                $periodLabels = report_principal_periods($student);
                $periodText = implode(', ', array_slice($periodLabels, 0, 3));
                if (count($periodLabels) > 3) $periodText .= ' +' . (count($periodLabels) - 3);
                $historyUrl = 'template.php?' . http_build_query(['template'=>'riwayat-tagihan','unit'=>$student['unit_id'],
                    'siswa_status'=>$filters['siswa_status'],'student_id'=>$student['student_id'],'rekap'=>'1']); ?>
            <tr data-principal-row data-search-text="<?= report_e($student['nama'] . ' ' . $student['nis'] . ' ' . ($student['nis_diknas'] ?? '')) ?>"><td data-label="No"><?= $index + 1 ?></td><td data-label="NIS"><?= report_e($student['nis']) ?></td><td data-label="Nama Siswa"><strong><?= report_e($student['nama']) ?></strong></td><td data-label="Jumlah Tunggakan" class="money"><?= report_e(report_money($student['total_tunggakan'])) ?></td><td data-label="Periode Tagihan"><?= report_e($periodText !== '' ? $periodText : '—') ?></td><td data-label="Status"><span class="principal-status-badge">Menunggak</span></td><td data-label="Aksi"><a class="principal-row-action" href="<?= report_e($historyUrl) ?>">Riwayat Tagihan <span aria-hidden="true">&rsaquo;</span></a></td></tr>
            <?php endforeach; ?>
        </tbody></table></div><div class="principal-empty principal-search-empty" data-principal-search-empty hidden>Tidak ditemukan siswa dengan kata kunci tersebut.</div></section>

        <?php else: ?>
        <header class="principal-page-header"><span class="recap-class-overline">PRATINJAU SURAT · <?= report_e(unit_label($reportUnitId)) ?></span><h1>Preview Surat Laporan</h1><p>Periksa isi surat untuk <?= report_e($scopeLabel) ?> sebelum mengunduh PDF.</p><a class="btn btn-ghost" href="<?= report_e($recapUrl) ?>">&larr; Kembali ke Rekap</a></header>
        <section class="principal-panel principal-preview-card"><div class="principal-section-heading"><div><h2>Surat Laporan ke Kepala Sekolah</h2><p>Format standar sekolah · <?= report_e(report_date_label($principalDate)) ?> · <?= number_format(count($principalRows)) ?> rombel</p></div><?php if ($principalRows): ?><div class="principal-preview-actions"><a class="btn btn-ghost" target="_blank" rel="noopener" href="<?= report_e($filteredPreview) ?>">Buka Pratinjau Penuh</a><a class="btn btn-primary" href="<?= report_e($downloadPdf) ?>">Download PDF</a></div><?php endif; ?></div><?php if ($previewLetterHtml !== ''): ?><div class="principal-preview-stage"><iframe class="principal-preview-frame" title="Pratinjau surat laporan kepala sekolah" srcdoc="<?= report_e($previewLetterHtml) ?>"></iframe></div><?php elseif (empty($report['error'])): ?><div class="principal-empty">Tidak ada tunggakan pada pilihan ini. Pilih cakupan lain untuk membuat surat.</div><?php endif; ?></section>
        <?php endif; ?>
