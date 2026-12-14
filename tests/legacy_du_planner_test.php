<?php
require_once __DIR__.'/../includes/legacy_full.php';require_once __DIR__.'/../includes/legacy_billing.php';
require_once __DIR__.'/../includes/legacy_alumni_du.php';
$checks=0;function dup_check(bool $ok,string $message):void {global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
$student=['migration_year'=>'2026/2027','source_row_key'=>'header','raw'=>['KELAS'=>'8A','potong_du'=>'500','DAFTAR_ULANG'=>'4500','tot_du'=>'4000']];
$tariffs=['2026/2027'=>['8'=>[['Jumlah'=>'4500','_source_row_key'=>'tariff']]]];$p=ldu_source_proof($student,$tariffs,'2026/2027');
dup_check($p['known']&&(float)$p['gross']===4500.0&&(float)$p['discount']===500.0&&(float)$p['total']===4000.0,'Individual discount separates gross from net');
dup_check($p['tariff_row_keys']===['tariff'],'Tariff source row retained');
foreach([[400000,0,'lunas',0],[100000,0,'belum_lunas',300000],[100000,300000,'lunas',0],[0,0,'belum_lunas',400000],[500000,0,'lunas',0]] as [$legacy,$native,$status,$remaining]){$v=ldu_position($p,$legacy,$native);dup_check($v['status']===$status&&$v['remaining_cents']===$remaining,'Exact native and Legacy credit');}
dup_check(ldu_position($p,500000,0)['excess_cents']===100000,'Overpayment remains a separate credit');
$exempt=$student;$exempt['raw']['potong_du']='4500';$exempt['raw']['tot_du']='0';$proof=ldu_source_proof($exempt,$tariffs,'2026/2027');dup_check($proof['known']&&ldu_position($proof,0,0)['status']==='lunas','Explicit full exemption is known zero');
$missing=$student;unset($missing['raw']['potong_du']);dup_check(!ldu_source_proof($missing,$tariffs,'2026/2027')['known'],'Missing discount is not invented');
$conflict=$tariffs;$conflict['2026/2027']['8'][]=['Jumlah'=>'4600'];dup_check(ldu_source_proof($student,$conflict,'2026/2027')['known'],'Complete individual header is authoritative over conflicting class tariffs');$noHeader=$student;unset($noHeader['raw']['DAFTAR_ULANG'],$noHeader['raw']['tot_du']);dup_check(!ldu_source_proof($noHeader,$conflict,'2026/2027')['known'],'Conflicting class tariffs alone remain unresolved');
dup_check(!ldu_source_proof($student,$tariffs,'2025/2026')['known'],'Current discount cannot prove older year');
dup_check(!ldu_source_proof($student,$tariffs,'2027/2028')['known'],'Future-year debt is not invented');
$invalid=$student;$invalid['raw']['tot_du']='3500';dup_check(!ldu_source_proof($invalid,$tariffs,'2026/2027')['known'],'Conflicting declared net is rejected');
$zero=ldu_position(['known'=>false],0,0);dup_check($zero['principal_cents']===null&&$zero['remaining_cents']===null&&$zero['status']==='unknown','Unknown is distinct from paid zero');
dup_check(ldu_position(['known'=>false],10000,0,50000)['remaining_cents']===40000,'Existing explicit bill remains authoritative');
foreach([1,2,3,4,5] as $version)dup_check(lma_metadata_supported($version),'Old and new metadata stays readable');
$preview=ldu_source_preview([['table'=>'Daftar_ulang','raw'=>['kelas'=>'8','th_ajaran'=>'2026/2027','Jumlah'=>'4500']]],['0001'=>['ready'=>true,'kind'=>'active','student'=>true,'raw'=>$student['raw'],'source_key'=>'header']],[['identity'=>'0001','period'=>'10 2026','items'=>[['category'=>'daftar_ulang','amount'=>'4000','migration'=>['version'=>4,'period'=>'2027/2028']]]]],'2026/2027');
dup_check($preview['paid_cents']===0&&$preview['remaining_cents']===400000,'Future academic-year payment is never credited to current year');
$grade1=['migration_year'=>'2026/2027','source_row_key'=>'student-one','raw'=>['KELAS'=>'1C','DAFTAR_ULANG'=>'3500000','potong_du'=>'500000','tot_du'=>'3000000']];
$proof1=ldu_source_proof($grade1,[],'2026/2027');dup_check($proof1['known']&&$proof1['grade']===1&&(float)$proof1['total']===3000000.0,'Complete grade-one header needs no class tariff');
$grade1['raw']['DAFTAR_ULANG']=null;$grade1['raw']['tot_du']='0';$grade1['raw']['PSB']='11270000';$grade1['raw']['PANGKAL_BAYAR']='11270000';dup_check(!ldu_source_proof($grade1,['2017/2018'=>['1'=>[['Jumlah'=>'1895000']]]],'2026/2027')['known'],'Old tariff and settled PSB never invent current DU');
require_once __DIR__.'/../includes/du_master_service.php';require_once __DIR__.'/../includes/legacy_du_reconstruction.php';
foreach(['','   '] as $blank)dup_check(du_master_rate_cents($blank,1)===null,'Blank rate is unchanged');
foreach(['3.500.000'=>350000000,'3500000,25'=>350000025] as $text=>$money)dup_check(du_master_rate_cents($text,8)===$money,'Exact Indonesian amount');
foreach(['0','-1','1e6','12.34',[], '999999999999999999999'] as $bad){$reject=false;try{du_master_rate_cents($bad,8);}catch(Throwable $e){$reject=true;}dup_check($reject,'Invalid rate rejected');}
$fixture=[['table'=>'lain','row_key'=>'fee','raw'=>['KODE'=>'0001','NAMA'=>'Daftar Ulang']],['table'=>'bayar','row_key'=>'receipt','raw'=>['id'=>'42','NO_INDUK'=>'001','KELAS'=>'PSB','BULAN'=>'Oktober','TAHUN'=>'2025','th_ajaran'=>'2026/2027','kelas_du'=>'1','LAIN_LAIN1'=>'0001','JUMLAH1'=>'3500000']]];
$context=lma_context($fixture,1,str_repeat('a',64));dup_check(($context['fees']['receipt']['JUMLAH1']['category']??'')==='daftar_ulang','Explicit DU source master and obligation year classify slot automatically');
$item=['column'=>'JUMLAH1','category'=>'biaya_lain:55','label'=>'Daftar Ulang','amount'=>'3500000','migration'=>['version'=>4]];$receipt=['items'=>[$item]];
$mapped=ldu_reclassify_items($receipt,$fixture[1],$context);dup_check($mapped[0]['category']==='daftar_ulang'&&$mapped[0]['migration']['period']==='2026/2027','Existing slot uses obligation year instead of cash year');dup_check(($mapped[0]['migration']['original_code']??$mapped[0]['migration']['source_code']??'')==='0001','DU reclassification preserves original zero-prefixed code');
dup_check(ldu_reclassify_items($receipt,$fixture[1],$context,true)===$receipt['items'],'Corrected receipt never overwritten');dup_check(ldu_reclassify_items(['items'=>$mapped],$fixture[1],$context)===$mapped,'Repeated mapping is unchanged');
$admin=ldu_admin_proof(['known'=>false],['migration_year'=>'2026/2027','raw'=>['potong_du'=>'500000'],'source_row_key'=>'one'],[],['id'=>99,'kelas'=>'1','Jumlah'=>'3500000'],'2026/2027');dup_check($admin['basis']==='system'&&(float)$admin['total']===3000000.0,'Admin tariff preserves proven individual current-year discount without class source tariff');
$admin=ldu_admin_proof(['known'=>false],['migration_year'=>'2026/2027','raw'=>[],'source_row_key'=>'one'],[],['id'=>99,'kelas'=>'1','Jumlah'=>'3500000'],'2026/2027');dup_check($admin['basis']==='system'&&(float)$admin['total']===3500000.0,'Missing individual evidence uses explicit admin full-rate policy');
$free=ldu_admin_proof(['known'=>true,'gross'=>3000000,'discount'=>3000000,'total'=>0],['source_row_key'=>'exempt'],[],['id'=>99,'kelas'=>'1','Jumlah'=>'3500000'],'2026/2027');dup_check((float)$free['total']===0.0,'Complete individual exemption survives an admin class tariff');
$manual=ldu_admin_proof(['known'=>false],['settings'=>['billing_v1'=>['du_individual'=>['2026/2027'=>true]]]],['DAFTAR_ULANG'=>'0','potong_du'=>'0'],['id'=>99,'kelas'=>'1','Jumlah'=>'3500000'],'2026/2027');dup_check(!$manual['known'],'Explicit incomplete individual override is preserved rather than overwritten');
$invalidDiscount=ldu_admin_proof(['known'=>false],['migration_year'=>'2026/2027','raw'=>['potong_du'=>'-1']],[],['id'=>99,'kelas'=>'1','Jumlah'=>'3500000'],'2026/2027');dup_check(!$invalidDiscount['known'],'Invalid individual discount is isolated instead of becoming a full-rate bill');
$placements=['2019/2020'=>['kelas'=>'3'],'2020/2021'=>['kelas'=>'4'],'2021/2022'=>['kelas'=>'4'],'2022/2023'=>['kelas'=>'6']];
dup_check(legacy_alumni_du_cohort_grade(1,'171899001','171899001',2023,'2021/2022',$placements,['5'],[])===5,'Cohort and corroborated placements resolve historical DU grade');
dup_check(legacy_alumni_du_cohort_grade(1,'171899001','171899001',2023,'2017/2018',$placements,['1','2'],[])===1,'Corroborated cohort identifies first-grade PSB');
dup_check(legacy_alumni_du_cohort_grade(1,'171899001','181999001',2023,'2021/2022',$placements,['5'],[])===null,'A remapped NIS with a different prefix cannot establish historical grade');
dup_check(legacy_alumni_du_cohort_grade(1,'171899001','171899001',2024,'2021/2022',$placements,['5'],[])===null,'Nonstandard graduation span needs other evidence');
dup_check(legacy_alumni_du_cohort_grade(1,'171899001','171899001',2023,'2021/2022',$placements,['5'],['4'])===null,'An explicit conflicting receipt grade is preserved');
dup_check(legacy_alumni_du_cohort_grade(1,'171899001','171899001',2023,'2021/2022',[],['5'],[])===null,'NIS and recap without another placement remain unconfirmed');
$lagged=['2020/2021'=>['kelas'=>'7'],'2021/2022'=>['kelas'=>'7'],'2022/2023'=>['kelas'=>'8']];
$recaps=['2022/2023'=>[['grade'=>'9','amount'=>1000000]]];
dup_check(legacy_alumni_du_cohort_grade(2,'202107123','202107123',2023,'2021/2022',$lagged,['8'],[],$recaps,['2022/2023'=>1000000])===8,'Matching recap and cash for another year can substantiate a one-grade lag');
dup_check(legacy_alumni_du_cohort_grade(2,'202107123','202107123',2023,'2021/2022',$lagged,['8'],[],$recaps,['2022/2023'=>1000001])===null,'An unexplained receipt amount cannot substantiate a lag');
$transfer=['2019/2020'=>['kelas'=>'2'],'2020/2021'=>['kelas'=>'3'],'2021/2022'=>['kelas'=>'3'],'2022/2023'=>['kelas'=>'5']];
dup_check(legacy_alumni_du_cohort_grade(1,'192007123','192007123',2024,'2021/2022',$transfer,['4'],[])===4,'Shorter enrollment mapped by two separate placements');
dup_check(legacy_alumni_du_cohort_grade(1,'192007123','192007123',2024,'2021/2022',['2020/2021'=>['kelas'=>'3']],['4'],[])===null,'Shorter enrollment without two placement anchors remains unresolved');
$twoYearTransfer=['2024/2025'=>['kelas'=>'5'],'2025/2026'=>['kelas'=>'6']];
$nextRecap=['2025/2026'=>[['grade'=>'6','amount'=>436500000]]];
dup_check(legacy_alumni_du_cohort_grade(1,'242501123','242501123',2026,'2024/2025',$twoYearTransfer,['4','5'],[],$nextRecap,['2025/2026'=>436500000])===5,'A two-year transfer can be corroborated by both placements and next-year payment');
dup_check(legacy_alumni_du_cohort_grade(1,'242501123','242501123',2026,'2024/2025',$twoYearTransfer,['4','5'],[],$nextRecap,['2025/2026'=>430000000])===null,'A two-year transfer with an unexplained payment difference needs evidence');
dup_check(legacy_alumni_du_recap_matches_credit([['grade'=>'8','amount'=>232000000],['grade'=>'8','amount'=>232000000]],8,232000000),'Duplicate recap rows never multiply the DU payment');
dup_check(!legacy_alumni_du_recap_matches_credit([['grade'=>'8','amount'=>232000000],['grade'=>'8','amount'=>250000000]],8,232000000),'Contradictory recaps for the same class are excluded');

$activityMain = [['grade'=>'5','amount_cents'=>300000000,'row_key'=>'main','fingerprint'=>'original']];
$activityReferences = [
    ['grade'=>'5','amount_cents'=>300000000,'row_key'=>'copy','fingerprint'=>'original'],
    ['grade'=>'5','amount_cents'=>200000000,'row_key'=>'reference','fingerprint'=>'other'],
];
$activityRecaps = [['year'=>'2022/2023','grade'=>'5','amount_cents'=>300000000,'row_key'=>'old-recap']];
$activityRates = [5=>[['amount_cents'=>300000000,'row_key'=>'tariff']]];
$activity = legacy_alumni_du_classify_activity($activityMain,[$activityReferences[0]],$activityRecaps,$activityRates,'2024/2025','5');
dup_check($activity['status']==='possible_settled_year_conflict'&&$activity['activity_cents']===300000000,'Other-year recap is a lead and reference copies never count as more cash');
$mixedReferences = legacy_alumni_du_classify_activity($activityMain,$activityReferences,$activityRecaps,$activityRates,'2024/2025','5');
dup_check(array_column($mixedReferences['duplicate_references'],'main_row_key')===['main']&&array_column($mixedReferences['unmatched_references'],'row_key')===['reference']
    && $mixedReferences['status']==='reference_receipt_review','A competing reference receipt stays separate and requires review');
$competing = [...$activityRecaps,['year'=>'2022/2023','grade'=>'5','amount_cents'=>200000000,'row_key'=>'conflicting-recap']];
$conflict = legacy_alumni_du_classify_activity($activityMain,[],$competing,$activityRates,'2024/2025','5');
dup_check($conflict['status']==='recap_amount_conflict'&&array_column($conflict['conflicting_recaps'],'row_key')===['conflicting-recap'],'A conflicting recap amount is preserved and blocks the settled lead');
$context=['old-recap'=>[['role'=>'context','opening_credit_cents'=>0]]];
$selected=['old-recap'=>[['role'=>'selected','opening_credit_cents'=>0]]];
$postedActivity=['main'=>[['category'=>'biaya_lain:1','cancelled'=>false,'amount_cents'=>300000000]]];
dup_check(legacy_alumni_du_attach_references($activity,$context,$postedActivity)['status']==='possible_settled_year_conflict','A recap mentioned only as context does not indicate allocation');
dup_check(legacy_alumni_du_attach_references($activity,$selected,[])['status']==='prior_credit_review','A recap already selected in a different obligation is flagged');
dup_check(legacy_alumni_du_attach_references($activity,$context,[])['status']==='unposted_receipt_review','A missing operational receipt remains separately flagged');
dup_check(legacy_alumni_du_attach_references($activity,[],['main'=>[['category'=>'daftar_ulang','cancelled'=>false,'amount_cents'=>300000000]]])['status']==='prior_receipt_review','An archived receipt already classified as DU requires prior-use review');
dup_check(legacy_alumni_du_classify_activity($activityMain,[],$activityRecaps,$activityRates,'2024/2025','4')['status']==='placement_grade_conflict','A placement grade conflict cannot become a settled candidate');
$short=$activityMain;
$short[0]['amount_cents']=100000000;
dup_check(legacy_alumni_du_classify_activity($short,[],$activityRecaps,$activityRates,'2024/2025','5')['status']==='below_tariff','Activity below the archived rate is only partial evidence');
$blankRecap=[['year'=>'','grade'=>'5','amount_cents'=>300000000,'row_key'=>'empty-year']];
dup_check(legacy_alumni_du_classify_activity($activityMain,[],$blankRecap,$activityRates,'2024/2025','5')['status']==='unresolved','Unassigned recap year supplies no linked evidence');
dup_check(legacy_alumni_du_monthly_evidence(['spp'=>['2023-07'=>25000000,'2024-07'=>0],'du'=>['2024/2025'=>0]])===['2023/2024'=>['spp'=>['2023-07']]],'Only positive SPP or Komite adds monthly period evidence');
echo "PASS $checks DU planner checks; pure fixtures only.\n";
