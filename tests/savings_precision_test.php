<?php
if(PHP_SAPI!=='cli')exit(1);
require_once __DIR__.'/../includes/savings_authorization.php';
$checks=0;
foreach([['90000',9000000],['90.000',9000000],['90.000,50',9000050],['123,13',12313],['123.13',12313]] as [$raw,$expected]){
    if((int)round(savings_nominal_value($raw)*100)!==$expected)throw new RuntimeException('Amount precision lost.');$checks++;
}
if((int)round(savings_nominal_value(123.13)*100)!==12313)throw new RuntimeException('JSON approval precision lost.');$checks++;
foreach(['0','-1','1e5','12,345','1.23.45','1000000000000',INF,12.345] as $bad){$rejected=false;try{savings_nominal_value($bad);}catch(Throwable $e){$rejected=true;}if(!$rejected)throw new RuntimeException('Invalid amount accepted.');$checks++;}
$payload=savings_edit_payload(['nominal'=>'123,13','tanggal'=>'2026-01-01T09:00:00','keterangan'=>'Pecahan tetap'],'edit');
if((int)round($payload['nominal']*100)!==12313)throw new RuntimeException('Correction payload truncated.');$checks++;
$future=(new DateTimeImmutable('tomorrow',new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
$stored=['tanggal'=>$future,'nominal'=>123.13];
$payload=savings_edit_payload(['nominal'=>'124,15','tanggal'=>$future],'edit',$stored);
if($payload['tanggal']!==$future||$payload['nominal']!==124.15)throw new RuntimeException('Existing future date cannot be preserved during correction.');$checks++;
$rejected=false;
try{savings_edit_payload(['nominal'=>'124,15','tanggal'=>$future],'edit',['tanggal'=>'2026-01-01 09:00:00','nominal'=>123.13]);}
catch(RuntimeException $e){$rejected=true;}
if(!$rejected)throw new RuntimeException('New future date accepted during correction.');$checks++;
if(savings_nominal_value('1.000.000.000.000,25',1000000000000.25)!==1000000000000.25)
    throw new RuntimeException('Keeping the original amount dropped precision.');$checks++;
$moves=[
    ['2026-01-02 08:00:00',20025],['2026-01-05 08:00:00',-15000],['2026-01-07 08:00:00',70050],
];
foreach(['2026-01-01 08:00:00'=>0,'2026-01-03 08:00:00'=>5025,'2026-01-05 08:00:00'=>5025,'2026-01-07 08:00:00'=>75075] as $date=>$expected){
    if(savings_withdrawal_limit($moves,0,75075,$date)!==$expected)throw new RuntimeException('Withdrawal limit ignored a dated movement.');
    $checks++;
}
$sameTime='2026-01-05 08:00:00';
$native=[
    ['id'=>1,'jenis'=>'keluar','TANGGAL'=>$sameTime,'MASUK'=>0,'KELUAR'=>130.50],
    ['id'=>1,'jenis'=>'masuk','TANGGAL'=>$sameTime,'MASUK'=>125.75,'KELUAR'=>0],
];
if(savings_student_withdrawal_limit($native,5000,4525,$sameTime)!==4525)
    throw new RuntimeException('Same-time native movements or the legacy opening changed the limit.');$checks++;
try{
    savings_withdrawal_limit($moves,0,75074,'2026-01-07 08:00:00');
    throw new LogicException('Mismatched balance returned a withdrawal limit.');
}catch(DomainException $e){$checks++;}
echo "PASS $checks savings precision checks\n";
