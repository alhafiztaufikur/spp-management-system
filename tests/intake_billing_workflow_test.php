<?php
require_once __DIR__.'/http_form_scope.php';
spp_test_assert_database_target();
require_once __DIR__.'/../koneksi.php';
spp_test_assert_database_target($koneksi);
require_once __DIR__.'/../includes/kelas.php';
require_once __DIR__.'/../includes/du_master_service.php';
require_once __DIR__.'/../includes/reports.php';
require_once __DIR__.'/../includes/psb_placement.php';
$db = $koneksi;
$identity = $db->query('SELECT @@server_uuid AS uuid,@@port AS port')->fetch_assoc();
if ($identity['uuid'] !== getenv('SPP_MIGRATION_TEST_UUID') || (int)$identity['port'] === 3306
    || !intake_billing_ready($db)) throw new RuntimeException('Skema uji penerimaan dan server salinan terpisah diperlukan.');

function intake_expect(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

$year = du_current_academic_year();
$next = du_next_year();
foreach ([1,2,3] as $unit) {
    $_SESSION=['admin_id'=>1,'admin_role'=>'super_admin','active_unit_id'=>$unit];
    unit_set_context($db,$unit);
    [$first] = unit_level_bounds();
    $nis = (string)random_int(9500000000,9999999999);
    $db->begin_transaction();
    try {
        $source = hp_one($db,"SELECT id FROM master_kelas WHERE jenis='custom' AND is_transfer_intake=1 LIMIT 1");
        if (!$source) {
            lf_query($db,"INSERT INTO master_kelas(tingkat,kode_rombel,jenis,nama_custom,is_active,is_transfer_intake)
                VALUES(NULL,'QA-PNDH','custom','QA PNDH',1,1)");
            $source = ['id'=>$db->insert_id];
        }
        $classes=[];
        foreach([$first+1,$first+2] as $grade) {
            $classes[$grade] = hp_one($db,"SELECT id FROM master_kelas
                WHERE tingkat=? AND is_active=1 AND is_placeholder=0 AND jenis='reguler' LIMIT 1",[$grade]);
            if (!$classes[$grade]) {
                lf_query($db,"INSERT INTO master_kelas(tingkat,kode_rombel,jenis,is_active,is_placeholder)
                    VALUES(?,'ZTI','reguler',1,0)",[$grade]);
                $classes[$grade]=['id'=>$db->insert_id];
            }
        }
        $currentId=class_ensure_academic_year($db,$year);
        $nextId=class_ensure_academic_year($db,$next);
        lf_query($db,"UPDATE tahun_ajaran SET status='published' WHERE id IN (?,?)",[$currentId,$nextId]);
        lf_query($db,"INSERT INTO siswa(NO_INDUK,NAMA,KELAS,master_kelas_id,POMG,is_active)
            VALUES(?,'QA Tagihan Pindahan','CUSTOM',?,15000,1)",[$nis,$source['id']]);
        $studentId=(int)$db->insert_id;
        intake_billing_save($db,$studentId,$nis,$year,'transfer',(int)$source['id'],'01');
        intake_expect(!hp_one($db,'SELECT id FROM siswa_tahun_ajaran WHERE no_induk=?',[$nis]),'Saving the intake month cannot create a placement');
        $originGrade=$first+1;
        $targetGrade=$first+2;
        lf_query($db,'UPDATE siswa SET KELAS=?,master_kelas_id=? WHERE id=?',[(string)$originGrade,$classes[$originGrade]['id'],$studentId]);
        $sync=null;
        $placement=class_sync_student_current_year($db,$nis,(int)$classes[$originGrade]['id'],250000,15000,true,$sync,'01');
        intake_expect((bool)$placement,'Transfer has an active placement');
        foreach (['spp','komite','daftar_ulang'] as $kind) {
            intake_expect(!hp_one($db,"SELECT id FROM tagihan_$kind WHERE no_induk=?",[$nis]),'Placement saved without premature billing for '.$kind);
        }

        foreach ([$currentId=>$originGrade,$nextId=>$targetGrade] as $id=>$grade) {
            $label=$id===$currentId?$year:$next;
            lf_query($db,'INSERT INTO Daftar_ulang(tahun_ajaran_id,th_ajaran,kelas,Jumlah) VALUES(?,?,?,500000)
                ON DUPLICATE KEY UPDATE Jumlah=VALUES(Jumlah)',[$id,$label,(string)$grade]);
        }
        intake_expect(du_create_bill_for_placement($db,$placement)===null,'DU is suppressed on the first placement');
        intake_expect(!isset(du_target_roster($db,$year)[$nis]),'The monthly intake exemption excludes the student from DU due this academic year');
        if ($unit===1) {
            du_publish_year_from_active_students($db,$currentId,$year);
            intake_expect(!du_find_bill($db,$nis,7,(int)$year),'Saving Master DU does not create DU in the year of intake');
        }

        $master=spp_master_ensure_year($db,$year,true);
        lf_query($db,'INSERT INTO master_spp_tarif(master_spp_tahun_id,tingkat,nominal_dasar) VALUES(?,?,250000)
            ON DUPLICATE KEY UPDATE nominal_dasar=VALUES(nominal_dasar)',[$master['id'],$originGrade]);
        $issued=spp_publish_students($db,(int)$master['id'],[$nis],intakeOnly:true);
        intake_expect($issued['created']===6,'January issuance prepares six months');
        foreach (['spp','komite'] as $kind) {
            $periods=array_column(hp_rows($db,"SELECT CONCAT(tahun,'-',bulan) AS period FROM tagihan_$kind
                WHERE no_induk=? AND tahun_ajaran_id=? ORDER BY tahun,bulan",[$nis,$currentId]),'period');
            $expected=array_map(static fn($month)=>substr($year,5).'-0'.$month,range(1,6));
            intake_expect($periods===$expected,'Issued periods match in '.$kind);
        }
        $replay=spp_publish_students($db,(int)$master['id'],[$nis],intakeOnly:true);
        intake_expect($replay['created']===0 && $replay['existing']===6,'Reissuing does not duplicate the invoices');
        $roster=du_target_roster($db,$next);
        intake_expect((int)$roster[$nis]['source_placement_id']===$placement && $roster[$nis]['grade']===$targetGrade,
            'Advance DU projects the promotion from the admission placement');
        if ($unit===1) {
            du_publish_advance($db,$nextId,$next,1);
            $projected=hp_one($db,'SELECT id,penempatan_id,penempatan_asal_id FROM tagihan_daftar_ulang
                WHERE no_induk=? AND tahun_ajaran_id=?',[$nis,$nextId]);
            intake_expect($projected && !$projected['penempatan_id'] && (int)$projected['penempatan_asal_id']===$placement,
                'Advance DU was published before promotion');
            $promoted=promotion_apply_student($db,$nis,(int)$classes[$targetGrade]['id'],promotion_context($db,$currentId),$placement,$originGrade);
            $bound=du_find_bill_by_id($db,(int)$projected['id']);
            intake_expect((int)$bound['penempatan_id']===$promoted['target_placement_id'],'Promotion binds the original DU invoice');
        }
    } finally {
        $db->rollback();
        lb_cache($db,true);
        du_psb_invalidate($db);
    }
}
$_SESSION=['admin_id'=>1,'admin_role'=>'super_admin','active_unit_id'=>1];
unit_set_context($db,1);
$db->begin_transaction();
try {
    $psb=(int)hp_one($db,"SELECT id FROM master_kelas WHERE jenis='psb' AND is_active=1 LIMIT 1")['id'];
    $regular=(int)hp_one($db,"SELECT id FROM master_kelas WHERE tingkat=1 AND jenis='reguler' AND is_active=1 AND is_placeholder=0 LIMIT 1")['id'];
    $nis=(string)random_int(9500000000,9999999999);
    lf_query($db,"INSERT INTO siswa(NO_INDUK,NAMA,KELAS,master_kelas_id,POMG,is_active,asal_psb)
        VALUES(?,'QA Jadwal PSB','0',?,15000,1,1)",[$nis,$psb]);
    $studentId=(int)$db->insert_id;
    intake_billing_save($db,$studentId,$nis,$next,'psb',$psb,'08');
    pspp_save($db,$studentId,'250000.00','15000.00',$next);
    $before=[];
    foreach (['spp','komite'] as $kind) {
        $before[$kind]=hp_rows($db,"SELECT id,bulan,tahun,nominal_tagihan FROM tagihan_$kind WHERE no_induk=? ORDER BY tahun,bulan",[$nis]);
        intake_expect(count($before[$kind])===11 && $before[$kind][0]['bulan']==='08','PSB starts both components in August before placement');
    }
    $_SERVER['HTTP_X_SPP_TEST_CURRENT_YEAR']=$next;
    intake_expect(du_current_academic_year()===$next,'PSB test rollover must use a flagged audit clone');
    $result=psb_placement_apply($db,$nis,$regular,$next,['id'=>1,'nama'=>'Super Admin']);
    $placementId=(int)$result['target_placement_id'];
    intake_expect(hp_one($db,'SELECT komite_mulai_bulan FROM siswa_tahun_ajaran WHERE id=?',[$placementId])['komite_mulai_bulan']==='08',
        'PSB placement carries forward the same billing start');
    foreach (['spp','komite'] as $kind) {
        intake_expect($before[$kind]===hp_rows($db,"SELECT id,bulan,tahun,nominal_tagihan FROM tagihan_$kind
            WHERE no_induk=? AND penempatan_id=? ORDER BY tahun,bulan",[$nis,$placementId]),'PSB placement preserves published '.$kind.' billing snapshots');
    }
} finally {
    unset($_SERVER['HTTP_X_SPP_TEST_CURRENT_YEAR']);
    $db->rollback();
}
echo "PASS intake scheduling, paired publication and DU policy on SD, SMP and SMA fixtures.\n";
