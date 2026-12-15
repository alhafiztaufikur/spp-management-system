<?php
/** Publish real bills only on the disposable database declared in the test manifest. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require_once __DIR__.'/../koneksi.php';
require_once __DIR__.'/http_form_scope.php';
require_once __DIR__.'/../includes/biaya_lain.php';
require_once __DIR__.'/../includes/migrated_history.php';
spp_test_isolated_manifest($koneksi);

function fee_publish_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$db = $koneksi;
$actor = (int)hp_one($db,"SELECT id FROM admin WHERE role='super_admin' AND is_active=1 ORDER BY id LIMIT 1")['id'];
foreach ([1,2,3] as $unit) {
    unit_set_context($db,$unit);
    $_SESSION = ['admin_id'=>$actor,'admin_role'=>'super_admin','active_unit_id'=>$unit];
    $source = mh_students_source($db);
    $roster = hp_rows($db,"SELECT s.id,s.NO_INDUK,s.master_kelas_id FROM $source s
        WHERE s.is_active=1 AND s.legacy_pending=0 AND s.KELAS NOT IN ('CUSTOM','OUT') ORDER BY s.id");
    $psb = (int)hp_one($db,"SELECT id FROM master_kelas WHERE jenis='psb' AND is_active=1 ORDER BY id LIMIT 1")['id'];
    $classRoster = array_values(array_filter($roster,static fn($student)=>(int)$student['master_kelas_id']===$psb));
    fee_publish_assert((bool)$classRoster, 'Restore a clone containing the PSB roster.');
    $scopes = ['all'=>[[],$roster],'rombel'=>[[$psb],$classRoster],'siswa'=>[[(int)$classRoster[0]['id']],[$classRoster[0]]]];

    $db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $db->begin_transaction();
    try {
        foreach ($scopes as $scope=>[$targetIds,$students]) {
            ofb_write($db,"INSERT INTO master_biaya_lain(nama,nominal,is_active,jenis_pembayaran)
                VALUES(?,25000,1,'tidak_berulang')",['QA Scope '.bin2hex(random_bytes(8))]);
            $masterId = (int)$db->insert_id;
            $master = hp_one($db,'SELECT * FROM master_biaya_lain WHERE id=?',[$masterId]);
            $version = other_fee_master_version($master);
            $expected = array_column($students,'id');
            $issued = other_fee_publish($db,$masterId,$scope,$targetIds,$version,$expected);
            fee_publish_assert($issued['created']===count($students), "Unit $unit $scope created incomplete roster.");
            $bills = hp_rows($db,'SELECT id,no_induk,master_kelas_id FROM tagihan_biaya_lain WHERE master_biaya_lain_id=? ORDER BY no_induk',[$masterId]);
            $expectedNis = array_column($students,'NO_INDUK');
            $actualNis = array_column($bills,'no_induk');
            sort($expectedNis,SORT_STRING);
            sort($actualNis,SORT_STRING);
            fee_publish_assert($actualNis===$expectedNis, "Unit $unit $scope issued outside its roster.");
            if ($scope === 'rombel') {
                fee_publish_assert(array_unique(array_map('intval',array_column($bills,'master_kelas_id')))===[$psb], 'PSB class snapshot lost.');
            }
            $repeat = other_fee_publish($db,$masterId,$scope,$targetIds,$version,$expected);
            fee_publish_assert($repeat['created']===0 && $repeat['existing']['open']===count($students), "Unit $unit $scope replay changed bills.");

            $bill = $bills[0];
            $choices = static fn() => array_column(other_fee_payment_choices($db,$bill['no_induk'],false),'id');
            fee_publish_assert(in_array((int)$bill['id'],$choices(),true),'Newly issued bill is missing from payment.');
            ofb_write($db,'UPDATE master_biaya_lain SET is_active=0 WHERE id=?',[$masterId]);
            fee_publish_assert(!in_array((int)$bill['id'],$choices(),true),'Inactive master still appears in payment.');
            ofb_write($db,'UPDATE master_biaya_lain SET is_active=1 WHERE id=?',[$masterId]);
            fee_publish_assert(in_array((int)$bill['id'],$choices(),true),'Reactivation did not restore the original bill.');
        }
    } finally {
        $db->rollback();
    }
    echo "PASS unit $unit: all, rombel PSB, siswa, replay, active/inactive payment choices.\n";
}
