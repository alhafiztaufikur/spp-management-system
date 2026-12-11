<?php
require_once __DIR__.'/report_skeleton.php';
require_once __DIR__.'/account_letter_ui.php';

function letter_workspace_mode(): string
{
    header('Cache-Control: private, no-store');
    header('Vary: X-Letter-Fragment, X-Letter-Unit');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_SERVER['HTTP_X_LETTER_FRAGMENT'] ?? '') === '1') {
        if (($_SERVER['HTTP_X_LETTER_UNIT'] ?? '') !== (string)unit_active_id()) {
            http_response_code(409);
            exit('Unit aktif berubah. Muat ulang halaman untuk melanjutkan.');
        }
        return 'fragment';
    }
    return ($_GET['letter_full'] ?? '') === '1' ? 'full' : 'shell';
}

function letter_workspace_open(string $kind, string $mode, int $reportUnit): void
{
    if ($mode === 'fragment') {
        header('X-Letter-Fragment: 1');
        return;
    }
    $principal = $kind === 'principal';
    $title = $principal ? 'Surat Laporan ke Kepala Sekolah' : 'Cetak Surat ke Orang Tua';
    $heading = $principal ? 'Kepala Sekolah' : 'Orang Tua';
    $message = $principal && ($_GET['view'] ?? '') === 'preview' ? 'Menyiapkan pratinjau surat…' : 'Memuat data tunggakan…';
    $styles = ['style', 'date_controls', 'global_report_scope'];
    if (!$principal) array_push($styles, 'parent_letter_principals', 'parent_letter_workspace');
    $fallbackQuery = http_build_query(array_replace($_GET, ['letter_full'=>'1']));
    ?>
    <!doctype html><html lang="id" data-palette="<?= report_e(unit_palette_for_view($reportUnit)) ?>">
    <head>
        <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
        <title><?= report_e($title) ?> | SistemSPP</title><link rel="icon" href="../assets/img/favicon.png?v=2">
        <?php foreach ($styles as $style): ?>
        <link rel="stylesheet" href="../assets/css/<?= $style ?>.css?v=<?= filemtime(__DIR__.'/../assets/css/'.$style.'.css') ?>">
        <?php endforeach; ?>
        <script>try{document.documentElement.dataset.theme=localStorage.getItem('spp_theme')||'light'}catch(e){}</script>
    </head>
    <body class="<?= $principal ? 'principal-report-page' : 'parent-letter-list' ?>">
    <?php if ($principal): ?><div class="bg-orbs"><div class="orb orb-1"></div><div class="orb orb-2"></div><div class="orb orb-3"></div></div><?php endif; ?>
    <div class="layout"><?php include __DIR__.'/sidebar.php'; ?><main class="main-content">
        <div class="topbar">
            <button class="sidebar-toggle" onclick="toggleSidebar()" aria-label="Buka navigasi"><?= account_letter_icon('menu') ?></button>
            <div class="topbar-title"><h2><?= report_e($title) ?></h2><span class="breadcrumb"><a href="surat_laporan.php">Surat Laporan</a> / <?= report_e($heading) ?></span></div>
            <div class="clock-badge" id="liveClock">--:--:--</div>
        </div>
        <div class="letter-list-shell<?= $principal ? ' principal-list-shell' : '' ?>" data-letter-workspace data-unit="<?= unit_active_id() ?>"<?= $mode === 'deferred' ? ' data-letter-deferred' : '' ?>>
            <a class="letter-back-link" href="surat_laporan.php">&larr; Kembali ke pilihan surat</a>
            <section class="main-card" data-letter-placeholder<?= $mode !== 'shell' ? ' hidden' : '' ?>>
                <div class="report-preview-placeholder">
                    <h2 role="status" data-letter-status><?= report_e($message) ?></h2>
                    <?php report_skeleton_rows(); ?>
                    <button class="btn btn-ghost" type="button" data-letter-retry hidden>Coba Lagi</button>
                    <?php if ($mode === 'shell'): ?><noscript><a class="btn btn-primary" href="?<?= report_e($fallbackQuery) ?>">Muat daftar surat</a></noscript><?php endif; ?>
                </div>
            </section>
            <div data-letter-results<?= $mode === 'shell' ? ' hidden aria-busy="true"' : '' ?>>
    <?php
}

function letter_results_placeholder(string $instruction, bool $applied): void
{
    ?>
    <div class="report-preview-placeholder" data-letter-pending<?= $applied ? ' hidden' : '' ?>>
        <h2 role="status" data-letter-inline-status><?= report_e($instruction) ?></h2>
        <?php report_skeleton_rows(); ?>
        <button class="btn btn-ghost" type="button" data-letter-retry hidden>Coba Lagi</button>
    </div>
    <?php
}

function letter_workspace_close(string $kind, string $mode): void
{
    if ($mode === 'fragment') return;
    $scripts = $kind === 'principal' ? ['principal_report'] : ['parent_letter_list', 'parent_letter_principals'];
    array_push($scripts, 'letter_workspace');
    ?>
        </div></div>
    </main></div>
    <?php foreach (['date_format', 'app'] as $script): ?>
    <script src="../assets/js/<?= $script ?>.js?v=<?= filemtime(__DIR__.'/../assets/js/'.$script.'.js') ?>"></script>
    <?php endforeach; foreach ($scripts as $script): ?>
    <script defer src="../assets/js/<?= $script ?>.js?v=<?= filemtime(__DIR__.'/../assets/js/'.$script.'.js') ?>"></script>
    <?php endforeach; ?>
    </body></html>
    <?php
}
