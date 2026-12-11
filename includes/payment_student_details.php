<?php
require_once __DIR__.'/tagihan_tahunan.php';
require_once __DIR__.'/biaya_lain.php';
require_once __DIR__.'/payment_period.php';

/** The same option payloads as the payment form, bounded to one resolved student. */
function payment_student_details(mysqli $db,string $nis,int $excludePaymentId=0,?array $otherBills=null): array {
    require_once __DIR__.'/psb_spp.php';
    $student=hp_one($db,"SELECT s.id,s.KELAS,m.legacy_kind,m.kode_rombel, EXISTS(
        SELECT 1 FROM siswa_tahun_ajaran p WHERE p.no_induk=s.NO_INDUK AND p.unit_id=s.unit_id AND p.status='lulus'
        ) AS graduated FROM siswa s
        LEFT JOIN master_kelas m ON m.id=s.master_kelas_id AND m.unit_id=s.unit_id WHERE s.NO_INDUK=?",[$nis]);
    $alumni=$student && (class_is_alumni($student) || $student['graduated']);
    $admission=$student&&!$alumni?pspp_find($db,(int)$student['id']):null;$admissionPeriod=null;
    $komiteBilling = komite_payment_payload($db,$excludePaymentId,$nis)[$nis] ?? [];
    if($admission&&in_array((string)$student['KELAS'],['0','PSB'],true)){
        $unpaid=[];
        foreach(spp_open_bills($db,$nis) as $bill)if((int)($bill['rencana_masuk_id']??0)===(int)$admission['id'])$unpaid[]=['bulan'=>$bill['bulan'],'tahun'=>$bill['tahun']];
        foreach($komiteBilling as $key=>$bill)if((float)$bill['total']-(float)$bill['paid']>.001){[$month,$year]=explode('-',$key);if(komite_academic_year($month,$year)===$admission['label'])$unpaid[]=['bulan'=>$month,'tahun'=>$year];}
        usort($unpaid,static fn($a,$b)=>[$a['tahun'],$a['bulan']]<=>[$b['tahun'],$b['bulan']]);$admissionPeriod=$unpaid[0]??null;
    }
    $psb=one_time_fee_status($db,$nis,$excludePaymentId)['psb'];
    $periods=['spp'=>[],'komite'=>[]];
    foreach(payment_period_paid_components($db,$excludePaymentId,$nis) as $row){
        $key=spp_sequence_month_code((string)$row['BULAN']).'-'.$row['TAHUN'];
        foreach(['spp','komite'] as $kind)$periods[$kind][$key]=($periods[$kind][$key]??0)+(float)$row[$kind];
    }
    $stmt=$db->prepare("SELECT ta.label tahun_ajaran,sta.spp_perbulan_snapshot tarif,sta.spp_covered_by_psb covered_by_psb FROM siswa_tahun_ajaran sta JOIN tahun_ajaran ta ON ta.id=sta.tahun_ajaran_id AND ta.unit_id=sta.unit_id WHERE sta.no_induk=? AND sta.status='aktif' ORDER BY ta.label");
    $stmt->bind_param('s',$nis);$stmt->execute();$placements=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
    $other=[];
    foreach($otherBills ?? other_fee_open_bills($db,$nis,$excludePaymentId) as $bill){
        if((float)$bill['sisa']<=.001||($alumni&&$bill['origin']==='purchase'))continue;
        $other[]=['id'=>(int)$bill['id'],'master_id'=>(int)$bill['master_biaya_lain_id'],'nama'=>$bill['nama'],'nominal'=>(float)$bill['nominal'],'paid'=>(float)$bill['terbayar'],'sisa'=>(float)$bill['sisa'],'optional'=>false];
    }
    return ['admissionPlan'=>$admission?['id'=>(int)$admission['id'],'year'=>$admission['label'],'grade'=>(int)$admission['tingkat'],'oldest_period'=>$admissionPeriod]:null,'psbKnown'=>$psb['known']?'1':'0','totalPsb'=>$psb['total'],'paidPsb'=>$psb['paid'],
        'paidSppPeriods'=>$periods['spp'],'paidKomitePeriods'=>$periods['komite'],'sppPlacements'=>$placements,
        'sppBilling'=>spp_payment_payload($db,$excludePaymentId,$nis)[$nis]??['tagihan'=>[]],
        'komiteBilling'=>$komiteBilling,
        'duBills'=>du_selectable_bills_payload($db,$excludePaymentId,0,$nis)[$nis]??[],
        'duCoveredPsb'=>du_psb_state($db,$nis,du_current_academic_year(),singleStudent:true)['covered_psb']?'1':'0',
        'annualFees'=>annual_fee_payload_for_options($db,$excludePaymentId,$nis)[$nis]??[],
        'biayaLainBills'=>$alumni?$other:array_merge(other_fee_optional_choices($db),$other)];
}
