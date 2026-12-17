<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$options = getopt('', ['database:', 'port:', 'mode:', 'backup-proof:']);
$database = $options['database'] ?? '';
$port = (int)($options['port'] ?? 3306);
$mode = $options['mode'] ?? 'preview';
if (!preg_match('/^db_spp(?:_[a-z0-9_]+)?$/D',$database) || $port < 1 || $port > 65535
    || !in_array($mode,['preview','apply'],true)) {
    throw new InvalidArgumentException('Gunakan --database=db_spp --port=3306 --mode=preview|apply.');
}
putenv('SPP_DB_HOST=127.0.0.1');
putenv('SPP_DB_NAME='.$database);
putenv('SPP_DB_PORT='.$port);
$_SESSION = ['active_unit_id'=>0];
require __DIR__.'/../koneksi.php';
require_once __DIR__.'/../includes/legacy_full.php';
require_once __DIR__.'/../includes/legacy_migration_verification.php';
require_once __DIR__.'/../includes/payment_recipient_schema.php';

$target = lmr_target($koneksi);
if ($target['database_name'] !== $database || (int)$target['port'] !== $port) throw new RuntimeException('Koneksi target berbeda.');
$result = ['target'=>$target,'mode'=>$mode,'changes'=>0];
if ($mode === 'apply') {
    $access = lful_wait_access(database_access_paths($database,$port),static fn()=>fwrite(STDERR,"Menunggu akses aplikasi...\n"));
    try {
        lmr_backup_check($koneksi,$options['backup-proof'] ?? '');
        $before = lmr_snapshot($koneksi);
        $result['changes'] = payment_recipient_schema_apply($koneksi);
        if (lmr_snapshot($koneksi) !== $before) throw new RuntimeException('Data terlindungi berubah saat skema diperbarui.');
    } finally {
        database_access_release($access);
    }
}
$result['ready'] = payment_recipient_schema_ready($koneksi);
echo json_encode($result,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
