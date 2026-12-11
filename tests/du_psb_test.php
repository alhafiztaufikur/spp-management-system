<?php
require_once __DIR__.'/../includes/daftar_ulang.php';
require_once __DIR__.'/../includes/du_master_service.php';
require_once __DIR__.'/../includes/legacy_alumni_du_psb.php';
$checks=0;
function dpp_check(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
$year=du_current_academic_year();
foreach([1=>1,2=>7,3=>10] as $unit=>$first){
    $p=['unit_id'=>$unit,'kelas'=>(string)$first,'status'=>'aktif','is_active'=>1,'year_status'=>'draft','du_covered_by_psb'=>0];
    dpp_check(du_psb_decision($p,$year)['covered_psb'],'Initial placement is included even before publication or PSB settlement');
    foreach([[true,false],[false,true],[true,true]] as [$bill,$cash])dpp_check(du_psb_decision($p,$year,$bill,$cash)['conflict'],'Separate evidence conflicts without erasing history');
    dpp_check(du_psb_decision(array_replace($p,['kelas'=>(string)($first+1)]),$year)['status']==='normal','Promotion uses regular DU');
    dpp_check(!du_psb_decision(array_replace($p,['is_active'=>0]),$year)['covered_psb'],'Inactive pupils are not backfilled');
    dpp_check(!du_psb_decision(array_replace($p,['year_status'=>'closed']),$year)['covered_psb'],'Closed years are preserved');
    dpp_check(!du_psb_decision($p,'2025/2026')['covered_psb'],'Older unsaved history is preserved');
    dpp_check(du_psb_decision(array_replace($p,['du_covered_by_psb'=>1,'is_active'=>0,'year_status'=>'closed']),'2026/2027')['covered_psb'],'Saved coverage remains a historical snapshot');
    dpp_check(!du_psb_decision(array_replace($p,['status'=>'dibatalkan','du_covered_by_psb'=>1]),$year)['covered_psb'],'Cancelled placement does not grant coverage');
    dpp_check(legacy_alumni_du_psb_grade($unit,null,[(string)$first],[])===$first,'Historical DU recap confirms the initial grade without a separate tariff');
    dpp_check(legacy_alumni_du_psb_grade($unit,(string)$first,['','0'],[])===$first,'Missing recap grades do not erase a known initial placement');
    dpp_check(legacy_alumni_du_psb_grade($unit,(string)$first,[(string)($first+1)],[])===null,'Conflicting grades remain unresolved');
    dpp_check(legacy_alumni_du_psb_grade($unit,(string)($first+1),[(string)$first],[(string)$first])===$first,'DU recap and receipts agree on initial grade');
    dpp_check(legacy_alumni_du_psb_grade($unit,(string)($first+1),[(string)($first+1)],[])===null,'Subsequent grades are not covered');
}
echo "PASS $checks pure DU/PSB policy checks.\n";
