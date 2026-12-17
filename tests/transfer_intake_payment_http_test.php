<?php
ob_start();
define('WORKFLOW_HELPERS_ONLY', true);
require __DIR__.'/workflow_update_http_test.php';
require_once __DIR__.'/../includes/special_classes.php';

function transfer_payment_session(int $actor, int $unit): array {
    session_save_path(getenv('SPP_QA_SESSION_PATH'));
    session_id('transfer'.bin2hex(random_bytes(12)));
    session_start();
    $csrf = bin2hex(random_bytes(32));
    $_SESSION = [
        'admin_id'=>$actor, 'admin_role'=>'super_admin', 'active_unit_id'=>$unit,
        'csrf_master_kelas'=>$csrf, 'csrf_payment'=>$csrf, 'csrf_transaction_authorization'=>$csrf,
    ];
    $session = ['id'=>session_id(), 'csrf'=>$csrf];
    session_write_close();
    return $session;
}

$db = $koneksi;
wf_assert(class_transfer_intake_ready($db), 'Run the special classes installer on the clone first');
unit_set_context($db,0);
$actor = (int)hp_one($db,"SELECT id FROM admin WHERE role='super_admin' AND is_active=1 ORDER BY id LIMIT 1")['id'];
$formPath = 'pembayaran/form.php';
$postPath = 'pembayaran/proses.php';
$today = date('Y-m-d');

foreach ([1,2,3] as $unit) {
    $session = transfer_payment_session($actor,$unit);
    $_SESSION = ['admin_id'=>$actor,'admin_role'=>'super_admin','active_unit_id'=>$unit];
    unit_set_context($db,$unit);
    $suffix = bin2hex(random_bytes(4));
    $label = 'QA PINDAH '.$suffix;
    $ordinary = special_class_save($db,0,'QA Rekening '.$suffix,1);
    [$code,$masterForm] = wf_http($session['id'],'master_kelas.php?special_edit='.$ordinary);
    $master = wf_fields($masterForm,'is_transfer_intake');
    wf_assert($code===200 && str_contains($masterForm,'Kelas Pindahan'),'The existing class form offers the new setting');
    wf_http($session['id'],'master_kelas.php',array_replace($master,[
        'nama_custom'=>$label,'is_active'=>'1','is_transfer_intake'=>'1','_operational_unit'=>$unit,
    ]));
    $class = class_find($db,$ordinary);
    wf_assert(class_is_transfer_intake($class) && $class['tingkat']===null && $class['nama_custom']===$label,'Class becomes a transfer intake with the same ID');
    $classId = (int)$class['id'];
    $otherClass = special_class_save($db,0,'QA Tabungan '.$suffix,1);
    $students = [];
    $out = hp_one($db,"SELECT id FROM master_kelas WHERE jenis='out' LIMIT 1");
    foreach (['transfer'=>[$classId,'CUSTOM',1], 'other'=>[$otherClass,'CUSTOM',1], 'archived'=>[$classId,'CUSTOM',0],
        'out'=>[$out['id']??null,'OUT',0]] as $type=>[$id,$grade,$active]) {
        $nis = (string)random_int(9000000000,9999999999);
        ofb_write($db,'INSERT INTO siswa(NO_INDUK,NAMA,KELAS,master_kelas_id,PSB,is_active) VALUES(?,?,?,?,50000,?)',
            [$nis,'QA Intake '.$type.' '.$suffix,$grade,$id,$active]);
        $students[$type] = $nis;
    }
    $nis = $students['transfer'];
    $feeName = 'QA Formulir Pendaftaran '.$suffix;
    ofb_write($db,"INSERT INTO master_biaya_lain(nama,nominal,jenis_pembayaran,is_active) VALUES(?,0,'input_manual',1)",[$feeName]);
    $feeId = (int)$db->insert_id;
    [$code,$form] = wf_http($session['id'],$formPath);
    wf_assert($code===200 && str_contains($form,'cari_penerima.php'),'Payment form exposes scoped recipient search');
    foreach ($students as $kind=>$number) {
        [$lookupCode,$lookup] = wf_http($session['id'],'pembayaran/cari_penerima.php?'.http_build_query(['q'=>$number,'unit_id'=>$unit]));
        $matches = json_decode($lookup,true,512,JSON_THROW_ON_ERROR);
        wf_assert($lookupCode===200 && in_array($number,array_column($matches,'identity'),true),"$kind student is searchable");
        if ($kind==='transfer') wf_assert($matches[0]['class_label']===$label,'Transfer class appears with its name');
    }

    $post = array_replace(wf_fields($form,'request_key'),[
        'aksi'=>'input','_operational_unit'=>$unit,'no_induk'=>$nis,'payment_plan'=>'monthly',
        'tanggal_bayar'=>$today,'tahun_bayar'=>substr($today,0,4),'bulan_bayar'=>substr($today,5,2),'sistem_pembayaran'=>'Tunai',
        'uang_psb'=>'50000','uang_spp'=>'0','uang_komite'=>'0','uang_du'=>'0',
        'biaya_lain_tagihan_id'=>['master:'.$feeId],'biaya_lain_nominal'=>['125.000,50'],
    ]);
    foreach (['other','archived','out'] as $kind) {
        wf_http($session['id'],$postPath,array_replace($post,['no_induk'=>$students[$kind],'request_key'=>bin2hex(random_bytes(16))]));
        wf_assert((float)(hp_one($db,'SELECT total_jumlah FROM bayar WHERE NO_INDUK=?',[$students[$kind]])['total_jumlah'] ?? 0)===175000.50,
            "$kind student can pay PSB and a manual registration fee");
    }
    wf_http($session['id'],$postPath,$post);
    $receipt = hp_one($db,'SELECT * FROM bayar WHERE NO_INDUK=?',[$nis]);
    wf_assert($receipt && ofb_cents($receipt['total_jumlah'])===17500050 && ofb_cents($receipt['U_PSB'])===5000000
        && $receipt['kelas_rombel_snapshot']===$label && $receipt['riwayat_kelas_snapshot']===$label
        && (int)$receipt['master_kelas_id']===$classId,'Manual registration fee and recorded PSB are paid on the same receipt');
    $receiptId = (int)$receipt['id'];
    $item = hp_one($db,'SELECT id,nominal_snapshot,tagihan_biaya_lain_id FROM bayar_biaya_lain WHERE bayar_id=?',[$receiptId]);
    wf_assert($item['nominal_snapshot']==='125000.50' && (float)other_fee_bill_find($db,(int)$item['tagihan_biaya_lain_id'],$nis)['sisa']===0.0,
        'Official manual purchase bill is fully settled');
    wf_http($session['id'],$postPath,$post);
    wf_assert((int)hp_one($db,'SELECT COUNT(*) n FROM bayar WHERE NO_INDUK=?',[$nis])['n']===1,'Retry does not duplicate cash');
    wf_assert(!hp_one($db,'SELECT id FROM siswa_tahun_ajaran WHERE no_induk=?',[$nis]),'Payment does not create academic placement');

    if ($unit===1) {
        special_class_save($db,$classId,$label.' Baru',1);
        wf_assert(class_is_transfer_intake(class_find($db,$classId)),'Rename preserves the transfer setting');
        $regular = hp_one($db,"SELECT id,tingkat FROM master_kelas WHERE jenis='reguler' AND is_active=1 ORDER BY id LIMIT 1");
        ofb_write($db,'UPDATE siswa SET KELAS=?,master_kelas_id=? WHERE NO_INDUK=?',[$regular['tingkat'],$regular['id'],$nis]);
        [$code,$editForm] = wf_http($session['id'],'pembayaran/edit.php?id='.$receiptId);
        wf_assert($code===200,'The receipt can be edited after the student moves');
        wf_http($session['id'],$postPath,array_replace(wf_fields($editForm,'biaya_lain_detail_id[]'),$post,[
            'aksi'=>'update','id'=>$receiptId,'catatan'=>'QA transfer correction',
            'biaya_lain_detail_id'=>[$item['id']],'biaya_lain_nominal'=>['130.000,25'],
        ]));
        $corrected = hp_one($db,'SELECT total_jumlah,kelas_rombel_snapshot,master_kelas_id,KETERANGAN FROM bayar WHERE id=?',[$receiptId]);
        wf_assert(ofb_cents($corrected['total_jumlah'])===18000025 && $corrected['kelas_rombel_snapshot']===$label
            && (int)$corrected['master_kelas_id']===$classId && $corrected['KETERANGAN']==='QA transfer correction','Correction preserves the original class');
        [$code,$printed] = wf_http($session['id'],'laporan/cetak_struk.php?id='.$receiptId);
        wf_assert($code===200 && str_contains($printed,$label) && str_contains($printed,$feeName),'Receipt includes original class and registration fee');
        [$code,$report] = wf_http($session['id'],'laporan/template.php?'.http_build_query([
            'template'=>'penerimaan','unit'=>$unit,'rekap'=>1,'q'=>$nis,'tanggal_awal'=>$today,'tanggal_akhir'=>$today,
        ]));
        wf_assert($code===200 && str_contains($report,$label) && str_contains($report,$feeName),'Report includes original class and registration fee');

        wf_http($session['id'],$postPath,['aksi'=>'hapus','id'=>$receiptId,'csrf_token'=>$session['csrf'],
            '_operational_unit'=>$unit,'authorization_reason'=>'QA cancels transfer receipt']);
        wf_assert(!hp_one($db,'SELECT id FROM bayar WHERE id=?',[$receiptId])
            && hp_one($db,'SELECT status FROM tagihan_biaya_lain WHERE id=?',[$item['tagihan_biaya_lain_id']])['status']==='cancelled','Cancellation closes purchase and removes active cash');

        $year = du_current_academic_year();
        $startYear = substr($year,0,4);
        $end = $startYear.'-08';
        $regular = hp_one($db,"SELECT id,tingkat FROM master_kelas WHERE jenis='reguler' AND tingkat=6 AND is_active=1 ORDER BY id LIMIT 1");
        $arrearsNis = (string)random_int(9000000000,9999999999);
        $db->begin_transaction();
        ofb_write($db,'INSERT INTO siswa(NO_INDUK,NAMA,KELAS,master_kelas_id,SPP_PERBULAN,POMG,DAFTAR_ULANG,tot_du,is_active)
            VALUES(?,?,?,?,250000,15000,100000,100000,1)',[$arrearsNis,'QA Intake arrears '.$suffix,$regular['tingkat'],$regular['id']]);
        $placement = class_sync_student_current_year($db,$arrearsNis,(int)$regular['id'],250000,15000);
        $placementRow = hp_one($db,'SELECT p.*,s.potongan_spp_nominal FROM siswa_tahun_ajaran p
            JOIN siswa s ON s.no_induk=p.no_induk AND s.unit_id=p.unit_id WHERE p.id=?',[$placement]);
        $master = spp_master_ensure_year($db,$year,true);
        spp_publish_placement_periods($db,(int)$master['id'],$master,$placementRow,[6=>250000],'07',[$startYear.'-07',$end]);
        $duId = du_create_bill_for_placement($db,$placement);
        wf_assert($duId !== null,'Existing Daftar Ulang bill issued from regular placement');
        ofb_write($db,"UPDATE siswa SET KELAS='CUSTOM',master_kelas_id=? WHERE NO_INDUK=?",[$classId,$arrearsNis]);
        class_sync_student_current_year($db,$arrearsNis,$classId,0,0);
        $db->commit();

        [$code,$preview] = wf_http($session['id'],'pembayaran/pratinjau_periode.php?'.http_build_query([
            'unit_id'=>$unit,'no_induk'=>$arrearsNis,'mode'=>'range','choice'=>$end,
        ]));
        $plan = json_decode($preview,true,512,JSON_THROW_ON_ERROR);
        wf_assert($code===200 && $plan['total']===53000000 && $plan['version']!=='','Existing SPP and Komite appear in the multi-month preview');
        $du = du_find_bill_by_id($db,$duId);
        wf_http($session['id'],$postPath,array_replace($post,[
            'request_key'=>bin2hex(random_bytes(16)),'no_induk'=>$arrearsNis,'payment_plan'=>'range','period_choice'=>$end,
            'period_version'=>$plan['version'],'uang_psb'=>'0','uang_du'=>'10000','tagihan_daftar_ulang_id'=>$duId,
            'du_expected_total'=>$du['nominal_tagihan'],'du_expected_paid'=>$du['terbayar'],
            'biaya_lain_tagihan_id'=>[],'biaya_lain_nominal'=>[],
        ]));
        $historical = hp_one($db,'SELECT U_SPP,U_KOMITE,total_jumlah FROM bayar WHERE NO_INDUK=?',[$arrearsNis]);
        wf_assert($historical && ofb_cents($historical['U_SPP'])===50000000 && ofb_cents($historical['U_KOMITE'])===3000000
            && ofb_cents($historical['total_jumlah'])===54000000,'Existing SPP, Komite and Daftar Ulang can be paid from the transfer class');
    }
    echo 'PASS transfer intake lifecycle for unit '.$unit.PHP_EOL;
}
echo 'PASS '.$checks.' transfer intake checks.'.PHP_EOL;
