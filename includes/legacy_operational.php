<?php
require_once __DIR__.'/legacy_operational_schema.php';
require_once __DIR__.'/legacy_operational_preview.php';
require_once __DIR__.'/legacy_operational_setup.php';
require_once __DIR__.'/legacy_operational_review_support.php';
require_once __DIR__.'/legacy_operational_bulk.php';
require_once __DIR__.'/legacy_operational_additional.php';
require_once __DIR__.'/legacy_operational_checks.php';
require_once __DIR__.'/legacy_operational_resolution.php';
require_once __DIR__.'/legacy_migration_automation.php';
require_once __DIR__.'/legacy_class_links.php';
const LOP_VERSION=19;
const LOP_ID_OFFSET=1000000000;
function lop_date(mixed $value): ?string {if(is_string($value)&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$value))$value.=':00';return lful_date($value);}
function lop_require(mysqli $db): void {if(!lop_ready($db))throw new DomainException('Pasang skema operasional Legacy melalui CLI.');}
function lop_actor(mysqli $db,int $actor,int $unit,bool $lock=false): void {lf_actor($db,$actor,$unit,true,$lock);}
function lop_group(string $raw,int $unit): array {
    $code=mb_strtoupper(trim($raw));$kind='legacy';$level=null;$rombel=null;
    if(preg_match('/^(1[0-2]|[1-9])\s*([A-Z])$/D',$code,$m)){
        [$min,$max]=[1=>[1,6],2=>[7,9],3=>[10,12]][$unit];if((int)$m[1]>=$min&&(int)$m[1]<=$max){$kind='academic';$level=(int)$m[1];$rombel=$m[2];$code=$level.$rombel;}
    }
    elseif(lop_alumni_year($code)!==null)$kind='alumni';
    elseif($code==='PSB')$kind='psb';elseif($code==='OUT')$kind='out';elseif(in_array($code,['GK','TABGJ'],true))$kind='account';
    return ['code'=>$code?:'TANPA KELAS','label'=>$code?:'Tanpa kelas tercatat','kind'=>$kind,'level'=>$level,'rombel'=>$rombel,'graduation_year'=>lop_alumni_year($code)];
}
function lop_entry_year(string $nis): ?string {
    if(!preg_match('/^([0-9]{2})([0-9]{2})[0-9]+$/D',$nis,$m)||(int)$m[2]!==((int)$m[1]+1)%100)return null;
    $year=2000+(int)$m[1];return $year.'/'.($year+1);
}
function lop_source_labels(array $job): array {
    $labels=[];$conflicts=[];$file=fopen(legacy_root().'/'.$job['id'].'/finance.jsonl','rb');try{while(($line=fgets($file))!==false){$r=json_decode($line,true,512,JSON_THROW_ON_ERROR);if($r['table']!=='kelas')continue;$raw=$r['raw'];$code=lful_identity($raw['kode']??$raw['KODE']??'');$name=trim((string)($raw['nama']??$raw['NAMA']??''));if($code!==''&&$name!==''&&mb_strlen($name)<=150){if(isset($labels[$code])&&$labels[$code]!==$name)$conflicts[$code]=true;else $labels[$code]=$name;}}}finally{fclose($file);}return array_diff_key($labels,$conflicts);
}
function lop_pending(string $identity,string $row,string $section,string $code,string $message,array $payload=[]): array {if(isset($payload['raw']))$payload=['source_table'=>$payload['table'],'row_key'=>$payload['row_key']];return compact('identity','row','section','code','message','payload');}
function lop_coverage_plan(array $coverage,array $payments,string $identity,string $cutoff): array {
    require_once __DIR__.'/legacy_operational_corrections.php';$valid=[];$pending=[];$seen=[];
    foreach($coverage as $n=>$c){try{
        if(!is_array($c))throw new DomainException('Rincian kewajiban tidak valid.');$category=(string)($c['category']??'');$period=(string)($c['period']??'');$key=$category.'|'.$period;
        if(isset($seen[$key])||!lful_period($period)||mb_strlen(trim((string)($c['evidence']??'')))<10||!in_array($c['disposition']??'',['settled','legacy_debt','not_applicable'],true)||(!in_array($category,['spp','komite','daftar_ulang','psb'],true)&&!preg_match('/^(biaya_lain:[1-9][0-9]*|biaya_baru:m_[a-f0-9]{16})$/D',$category)))throw new DomainException('Lengkapi komponen, periode, status dan bukti kewajiban tanpa duplikasi.');
        $seen[$key]=true;if(in_array($category,['spp','komite'],true)&&(strlen($period)!==7||($period>substr($cutoff,0,7)&&$c['disposition']!=='settled')))throw new DomainException('Periode setelah peralihan hanya dapat dicatat sebagai pembayaran di muka yang terbukti lunas.');
        $paid=0;foreach($payments as $p)if($p['identity']===$identity)foreach($p['items'] as $item){$itemPeriod=lma_item_period($item,$p['period']);if($item['category']===$category&&(in_array($category,['spp','komite'],true)?lop_month($itemPeriod)===$period:str_contains($itemPeriod,$period)))$paid+=lf_cents($item['amount']);}
        $remaining=$c['disposition']==='legacy_debt'?lf_cents($c['amount']??null):0;$principal=isset($c['principal'])?lf_cents($c['principal']):$paid+$remaining;
        if($principal!==$paid+$remaining||($c['disposition']==='not_applicable'&&$paid>0))throw new DomainException('Pokok kewajiban harus sama dengan pembayaran terkait ditambah sisa yang disahkan.');$valid[]=$c;
    }catch(DomainException $e){$pending[]=lop_pending($identity,hash('sha256','coverage:'.$identity.':'.$n),'obligations','obligation_review',$e->getMessage(),is_array($c)?$c:[]);}}
    return [$valid,$pending];
}
/** Pure planning: no master, student, bill or account is written by simulation. */
function lop_prepare(array $records,array $cfg,int $unit,?string $sourceDate,array $masters=[],?array $automation=null): array {
    $closures=$cfg['_exception_closures']??[];
    if(!empty($closures['owners']))$records=array_values(array_filter($records,static fn($r)=>!isset($closures['owners'][lful_identity(legacy_source_identity($r['raw']))])));
    if($automation===null)[$cfg,$automation]=lma_configure($records,$cfg,$unit,array_map(static fn($id,$name)=>['id'=>$id,'nama'=>$name],array_keys($masters),array_values($masters)));
    if(lma_enabled($cfg))$cfg['_du_matches']=$automation['du']??[];
    [$records,$history,$references,$resolutions]=lop_resolved_source_rows($records,$cfg,$sourceDate);$automatic=[];
    $replacementErrors=[];
    $cfg=lop_replace_main_banks($records,$cfg,$sourceDate,$replacementErrors);
    $sourceComponents=lful_catalog($records,$cfg);$cfg=lcs_configure($cfg,$sourceComponents);foreach($sourceComponents as $key=>$c){$cfg['_component_names'][$key]=$c['name'];if(!empty($c['ambiguous']))$cfg['_component_conflicts'][$key]=$c['source_names'];}
    $groups=[];$by=[];$pending=$replacementErrors;$owners=[];$payments=[];$journals=[];$sum=0;$balances=0;
    foreach($records as $r){if($r['reference_only']&&!legacy_source_additional_savings($r))continue;if(legacy_source_additional_savings($r))continue;$identity=lful_identity(legacy_source_identity($r['raw']));if($identity===''){$pending[]=lop_pending('',(string)$r['row_key'],'identity','identity_missing','Identitas sumber belum tercatat.',$r);continue;}$by[$identity][]=$r;
        if($r['table']==='siswa'){$g=lop_group((string)($r['raw']['KELAS']??''),$unit);$groups[$g['code']]??=$g+['aliases'=>[],'identities'=>[]];$groups[$g['code']]['aliases'][(string)($r['raw']['KELAS']??'')]=true;$groups[$g['code']]['identities'][]=$identity;}}
    foreach($by as $identity=>$rows){$identity=(string)$identity;$source=array_values(array_filter($rows,fn($r)=>$r['table']==='siswa'));$decision=$cfg['students'][$identity]??[];
        $unmatched=!$source&&!empty($cfg['op_import_unmatched']);
        if($unmatched){
            $name='';foreach($rows as $v)if(trim((string)($v['raw']['NAMA']??''))!==''){$name=trim($v['raw']['NAMA']);break;}
            $source=[['table'=>'siswa','raw'=>['NO_INDUK'=>$identity,'NAMA'=>$name?:'Pemilik Legacy '.$identity,'KELAS'=>'ARSIP TANPA SISWA'],'row_key'=>hash('sha256','unmatched:'.$identity),'student_ordinal'=>0]];
            $groups['ARSIP TANPA SISWA']??=['code'=>'ARSIP TANPA SISWA','label'=>'Pemilik Legacy tanpa master siswa','kind'=>'account','level'=>null,'rombel'=>null,'graduation_year'=>null,'aliases'=>[],'identities'=>[]];
            $groups['ARSIP TANPA SISWA']['identities'][]=$identity;
        }
        if(count($source)!==1||legacy_source_identity_issues($source[0]['raw'])){$pending[]=lop_pending($identity,hash('sha256','identity:'.$identity),'identity','identity_ambiguous','Periksa identitas sumber dan pasangan siswa.',['rows'=>count($rows)]);continue;}
        $r=$source[0];$raw=$r['raw'];$g=lop_group((string)($raw['KELAS']??''),$unit);$policy=$cfg['op_groups'][$g['code']]??[];
        if(isset($policy['level'],$policy['rombel'])){$g['level']=(int)$policy['level'];$g['rombel']=$policy['rombel'];$groups[$g['code']]['level']=$g['level'];$groups[$g['code']]['rombel']=$g['rombel'];}
        if($unmatched)$policy=['kind'=>'account','confirmed'=>true,'source_accepted'=>true,'evidence'=>'Pemilik berdasarkan identitas transaksi sumber; tidak dibuat sebagai siswa baru.','fingerprint'=>hash('sha256',lf_json([$g['code'],array_values($groups[$g['code']]['identities']),$cfg['source_fingerprint']??'']))];
        $kind=$policy['kind']??$g['kind'];if(!empty($decision['testing_confirmed'])&&lop_testing_identity($raw))$kind='account';if(!in_array($kind,['academic','psb','out','alumni','account','legacy'],true))throw new DomainException('Jenis kelompok tidak valid.');
        $approved=($policy['confirmed']??false)===true&&mb_strlen(trim((string)($policy['evidence']??'')))>=10;
        $expected=hash('sha256',lf_json([$g['code'],array_values($groups[$g['code']]['identities']),$cfg['source_fingerprint']??'']));
        $approved=$approved&&hash_equals($expected,(string)($policy['fingerprint']??''))&&(empty($policy['_class_unavailable'])||($decision['_already_ready']??false)===true);
        if($kind==='academic'&&$g['level']===null)$approved=false;
        $graduation=$policy['graduation_year']??$g['graduation_year'];if($kind==='alumni'&&(!is_scalar($graduation)||!preg_match('/^20[0-9]{2}$/D',(string)$graduation)||(int)$graduation>(int)substr($cfg['cutoff']??date('Y'),0,4)))$approved=false;
        $targetKind=$kind==='academic'?'active':$kind;$name=trim((string)($decision['name']??$raw['NAMA']??''));$nis=trim((string)($decision['nis']??$identity));
        $isStudent=in_array($kind,['academic','psb','out','alumni'],true);
        if($name===''||mb_strlen($name)>255||($isStudent&&!lop_testing_identity($raw)&&(!preg_match('/^[0-9]{1,10}$/D',$nis)||mb_strlen($name)>100))){$pending[]=lop_pending($identity,$r['row_key'],'identity','identity_invalid','Lengkapi nama atau identitas tujuan.',$raw);continue;}
        $spp=null;$komite=null;try{$spp=lf_money(lf_cents($raw['SPP_PERBULAN']??null));$komite=legacy_source_komite($raw);}catch(DomainException $e){}
        $reviewed=($decision['obligations_attested']??false)===true||($policy['obligations_attested']??false)===true;
        $sourceAccepted=$approved&&($policy['source_accepted']??false)===true;
        $ready=$approved&&$kind!=='legacy'&&(!lop_testing_identity($raw)||!empty($decision['testing_confirmed']))&&(!$isStudent||$kind!=='academic'||($spp!==null&&$komite!==null&&($reviewed||$sourceAccepted)));
        $owners[$identity]=['identity'=>$identity,'nis'=>$nis,'name'=>$name,'kind'=>$targetKind,'student'=>$isStudent,'group'=>$g['code'],'source_class'=>(string)($raw['KELAS']??''),'testing_candidate'=>lop_testing_identity($raw),'testing'=>!empty($decision['testing_confirmed'])&&lop_testing_identity($raw),'graduation_year'=>$kind==='alumni'?(int)$graduation:null,'entry_year'=>lop_entry_year($identity),'spp'=>$spp,'komite'=>$komite,'ready'=>$ready,'raw'=>$raw,'ordinal'=>$r['student_ordinal'],'source_key'=>$r['row_key'],'decision'=>$decision,'group_policy'=>$policy];
        if(!$ready)$pending[]=lop_pending($identity,$r['row_key'],'owner','owner_review','Sahkan jenis kelompok, tarif dan sisa kewajiban sebelum rekening digunakan.',['group'=>$g['code']]);
        $bankRows=array_values(array_filter($rows,fn($v)=>in_array($v['table'],['tabungan','transaksi_m','transaksi_k'],true)));$originalBank=$bankRows?lf_reconcile($bankRows,$sourceDate):null;$bankError=null;
        $fix=$cfg['op_savings'][$identity]??[];
        try{$rows=lop_effective_bank_rows($rows,$cfg);[$rows,$fix]=lop_resolve_bank($rows,$fix,$sourceDate,$identity,$resolutions,$originalBank?(lf_cents($originalBank['incoming'])-lf_cents($originalBank['outgoing'])):null,empty($cfg['op_preserve_unproven_balances']));}catch(DomainException $e){$bankError=$e->getMessage();}
        $bankRows=array_values(array_filter($rows,fn($v)=>in_array($v['table'],['tabungan','transaksi_m','transaksi_k'],true)));
        $bank=$bankRows?lf_reconcile($bankRows,$sourceDate):null;
        if($bank)try{$bank=lop_fixed_bank($bankRows,$sourceDate,$fix);$bank['source_balance']=$originalBank['balance']??$bank['source_balance'];}catch(DomainException $e){$bankError=$e->getMessage();}
        if($bank&&$bankError){$bank['ready']=false;$bank['issues'][]=$bankError;}
        $owners[$identity]['bank_summary']=lop_bank_summary($rows,$fix);
        $savingsApproved=!empty($fix['confirmed'])||!empty($cfg['op_accept_matching_savings'])||$sourceAccepted||($decision['savings_attested']??false)===true||($policy['savings_attested']??false)===true;
        if($bank&&(!$bank['ready']||!$savingsApproved||!$ready)){$pending[]=lop_pending($identity,hash('sha256','bank:'.$identity),'savings','savings_review','Periksa saldo sumber, jurnal, serta pengesahan rekening.',$bank);$bank=null;}
        $owners[$identity]['savings']=$bank;$owners[$identity]['balance_fix']=$fix;if($bank)$balances+=lf_cents($bank['balance']);
        if($bank&&lf_cents($bank['adjustment']??'0',true)!==0){$delta=lf_cents($bank['adjustment'],true);$journals[]=['identity'=>$identity,'row_key'=>hash('sha256','adjustment:'.$identity.':'.($cfg['source_fingerprint']??'')),'date'=>lop_date($cfg['cutoff']),'operator'=>null,'incoming'=>lf_money(max(0,$delta)),'outgoing'=>lf_money(max(0,-$delta)),'origin'=>'adjustment','note'=>mb_substr('Penyesuaian Saldo Migrasi - '.($fix['evidence']??''),0,1000)];}
        foreach($rows as $v){
            if(legacy_source_additional_savings($v)){$pending[]=lop_pending($identity,$v['row_key'],'additional_savings','additional_savings_review','Rekening tambahan tetap terpisah; periksa hubungannya sebelum digunakan.',$v);continue;}
            if(in_array($v['table'],['bayar','bayar_du'],true)){
                if(!$ready){$pending[]=lop_pending($identity,$v['row_key'],'payment','owner_review','Sahkan pemilik sebelum menerapkan transaksi.');continue;}
                try{
                    $config=$cfg;foreach(lful_catalog([$v]) as $key=>$c)if(!isset($config['components'][$key]))$config['components'][$key]=['category'=>$c['suggestion']?:lful_history_category($key),'reason'=>$cfg['accounting_reason']??''];
                    $auto=lop_payment_auto_check($v,$config);if($auto)$config['other_policy']='source_details';
                    $p=lma_payment($v,$config,$masters,$automation??[]);if($p===null)continue;
                    if($p['date']&&$p['date']>($cfg['cutoff']??''))throw new DomainException('Tanggal transaksi melewati waktu peralihan.');
                    $status=trim((string)($v['raw']['rstatus']??''));if($status!==''){$rule=$cfg['op_status_rules'][$status]??[];if(mb_strlen(trim((string)($rule['evidence']??'')))<10||!in_array($rule['action']??'',['include','reference'],true))throw new DomainException('Sahkan arti status transaksi sumber terlebih dahulu.');if($rule['action']==='reference')continue;}
                    $p['identity']=$identity;$p['method']=trim((string)($v['raw']['cara_bayar']??''))?:null;$p['note']=(string)($v['raw']['KETERANGAN']??'');if(mb_strlen($p['note'])>1000||mb_strlen((string)$p['method'])>100||mb_strlen($p['period'])>100||mb_strlen($p['class'])>100)throw new DomainException('Rincian sumber melebihi batas penyimpanan; periksa transaksi ini.');$payments[]=$p;if($auto)$automatic[$v['row_key']]=$auto;$sum+=lf_cents($p['total']);
                }catch(DomainException $e){$feeHeld=lfet_source_has_fees($v);$pending[]=lop_pending($identity,$v['row_key'],'payment',$feeHeld?'fee_transaction_held':'payment_review',($feeHeld?'Diarsipkan otomatis; transaksi valid lain tetap diproses. ':'').$e->getMessage(),$v);}
            }elseif($bank&&in_array($v['table'],['transaksi_m','transaksi_k'],true)){$journals[]=['identity'=>$identity,'row_key'=>$v['row_key'],'date'=>lful_date($v['raw']['TANGGAL']),'operator'=>$v['raw']['user_id']??null,'incoming'=>lf_money(lf_cents($v['raw']['MASUK']??'0')),'outgoing'=>lf_money(lf_cents($v['raw']['KELUAR']??'0'))];}
        }
    }
    lop_review_extra_banks($records,$cfg,$sourceDate,$owners,$pending);
    $targetNis=[];foreach($owners as $identity=>$owner)if($owner['student'])$targetNis[$owner['nis']][]=(string)$identity;
    foreach($targetNis as $identities)if(count($identities)>1)foreach($identities as $identity){$owners[$identity]['ready']=false;$owners[$identity]['savings']=null;$pending[]=lop_pending($identity,hash('sha256','nis:'.$identity),'identity','nis_duplicate','Nomor induk tujuan bertabrakan dalam unit. Pilih nomor induk yang berbeda.');}
    foreach($owners as &$owner)if(isset($owner['parent_identity'])&&empty($owners[$owner['parent_identity']]['ready'])){$owner['ready']=false;$owner['savings']=null;}unset($owner);
    $payments=array_values(array_filter($payments,fn($p)=>$owners[$p['identity']]['ready']));$journals=array_values(array_filter($journals,fn($j)=>$owners[$j['identity']]['ready']));$sum=0;$balances=0;foreach($payments as $p)$sum+=lf_cents($p['total']);foreach($owners as &$owner){if($owner['savings'])$balances+=lf_cents($owner['savings']['balance']);$requested=$owner['decision']['coverage']??[];$blockedPayment=$requested&&(bool)array_filter($pending,fn($p)=>$p['identity']===$owner['identity']&&$p['section']==='payment');if($requested&&$blockedPayment){$coverage=[];$held=[lop_pending($owner['identity'],hash('sha256','coverage-payment:'.$owner['identity']),'obligations','obligation_payment_review','Periksa pembayaran yang tertahan milik pemilik ini sebelum menerapkan sisa kewajiban.')];}else{[$coverage,$held]=lop_coverage_plan($requested,$payments,$owner['identity'],$cfg['cutoff']??'');}$owner['decision']['coverage']=$coverage;$pending=array_merge($pending,$held);}unset($owner);
    foreach($groups as &$g){$g['label']=$cfg['_class_labels'][$g['code']]??$g['label'];$gp=$cfg['op_groups'][$g['code']]??[];if(($gp['kind']??$g['kind'])==='alumni'&&($gy=$gp['graduation_year']??$g['graduation_year']))$g['label']='Alumni'.$gy;$g['aliases']=array_keys($g['aliases']);$g['fingerprint']=hash('sha256',lf_json([$g['code'],array_values($g['identities']),$cfg['source_fingerprint']??'']));}unset($g);
    $summary=['students'=>count(array_filter($owners,fn($o)=>$o['student']&&$o['ready'])),'active'=>count(array_filter($owners,fn($o)=>$o['kind']==='active'&&$o['ready'])),'alumni'=>count(array_filter($owners,fn($o)=>in_array($o['kind'],['out','alumni'],true)&&$o['ready'])),'accounts'=>count(array_filter($owners,fn($o)=>!$o['student']&&$o['ready'])),'payments'=>count($payments),'journals'=>count($journals),'payment_total'=>lf_money($sum),'savings_total'=>lf_money($balances),'pending'=>count($pending),'undated'=>count(array_filter($payments,fn($p)=>$p['date']===null)),'debt_total'=>'0.00','new_masters'=>0,'adjustments'=>count(array_filter($journals,fn($j)=>($j['origin']??'legacy')==='adjustment'))];
    $summary['review_tasks']=count(lop_pending_groups(['owners'=>$owners,'pending'=>$pending]));
    $summary['obligations_unreviewed']=count(array_filter($owners,fn($o)=>$o['kind']==='active'&&$o['ready']&&empty($o['decision']['obligations_attested'])&&empty($o['group_policy']['obligations_attested'])));
    $debts=0;foreach($owners as $o)if($o['ready'])foreach($o['decision']['coverage']??[] as $c)if($c['disposition']==='legacy_debt')$debts+=lf_cents($c['amount']);$summary['debt_total']=lf_money($debts);
    $readyKeys=array_fill_keys(array_column($payments,'row_key'),true);$automatic=array_intersect_key($automatic,$readyKeys);
    $summary['automatic_payments']=count($automatic);$summary['accepted_history']=count($history);
    $summary['separate_references']=count($references);$summary['unidentified_records']=count(array_filter($references,fn($r)=>$r['kind']==='unidentified'));$summary['du_anomalies']=count(array_filter($references,fn($r)=>$r['kind']==='du_anomaly'));$summary['zero_references']=count(array_filter($references,fn($r)=>$r['kind']==='zero_journal'));
    $summary['normalized_balances']=count(array_filter($resolutions,fn($r)=>$r['kind']==='precision_balance'));$summary['source_balance_fixes']=count(array_filter($resolutions,fn($r)=>$r['kind']==='source_balance_fix'));$summary['promoted_accounts']=count(array_filter($resolutions,fn($r)=>$r['kind']==='promoted_account'));
    if(lma_enabled($cfg)){
        $summary['automation_version']=LMA_VERSION;$summary['fee_direct']=$summary['fee_inferred']=$summary['fee_manual']=$summary['fee_closed']=$summary['fee_unresolved']=$summary['fee_unresolved_priority']=$summary['fee_unresolved_historical']=0;
        foreach($payments as $p)foreach($p['items'] as $item)if(preg_match('/^JUMLAH[1-4]$/D',$item['column'])){$state=$item['migration']['status']??'unresolved';$summary['fee_'.(in_array($state,['direct','inferred','manual','closed'],true)?$state:'unresolved')]++;if($state==='unresolved')$summary['fee_unresolved_'.(($item['migration']['priority']??'historical')==='priority'?'priority':'historical')]++;}
        $summary['du_reconciled']=count(array_filter($references,fn($r)=>$r['kind']==='du_reconciled'));$summary['du_unresolved']=count(array_filter($references,fn($r)=>$r['kind']==='du_unresolved'));
        $summary['primary_banks_retained']=count(array_filter($cfg['additional_savings']??[],fn($d)=>in_array($d['reason']??'',['keep_main','historical_snapshot'],true)));
        $summary['additional_bank_exceptions']=count(array_filter($cfg['additional_savings']??[],fn($d)=>!empty($d['additional_issues'])));
    }
    require_once __DIR__.'/legacy_billing.php';
    $monthlyPayments=[];$sourceRaw=[];$monthly=[];$monthlyExceptions=0;
    foreach($records as $record)$sourceRaw[$record['row_key']]=$record['raw'];
    foreach($payments as $payment)$monthlyPayments[$payment['identity']][]=['row_key'=>$payment['row_key'],'source_period'=>$payment['period'],'class_snapshot'=>$payment['class'],'items'=>$payment['items'],'raw'=>$sourceRaw[$payment['row_key']]??[],'cancelled'=>false];
    foreach($owners as $identity=>$owner)if(empty($cfg['_monthly_partial'])&&$owner['ready']&&$owner['student']){
        $context=['id'=>0,'unit_id'=>$unit,'student_id'=>1,'NO_INDUK'=>$owner['nis'],'kind'=>$owner['kind'],'raw'=>$owner['raw'],'migration_year'=>$cfg['_monthly_year']??lb_payment_year(substr($cfg['cutoff'],0,7))];
        $planned=lmp_plan($context,$monthlyPayments[$identity]??[]);$monthly[$identity]=$planned;
        foreach($planned['exceptions'] as $exception){$reviewed=false;foreach($owner['decision']['coverage']??[] as $decision)if(($decision['category']??'')===$exception['category']&&($decision['period']??'')===$exception['period']){$reviewed=true;break;}if($reviewed)continue;$monthlyExceptions++;$pending[]=lop_pending((string)$identity,hash('sha256','monthly|'.$identity.'|'.$exception['category'].'|'.$exception['period']),'obligations','monthly_evidence',$exception['reason'],$exception);}
    }
    $summary['monthly_rule']=LMP_VERSION;$summary['monthly_positions']=array_sum(array_map(static fn($p)=>count($p['positions']),$monthly));$summary['monthly_exceptions']=$monthlyExceptions;
    require_once __DIR__.'/daftar_ulang.php';$summary['du_plan']=ldu_source_preview($records,$owners,$payments,$cfg['du_target_year']??du_current_academic_year(),$unit);
    $summary['pending']=count($pending);$summary['review_tasks']=count(lop_pending_groups(['owners'=>$owners,'pending'=>$pending]));
    $summary['fee_trace']=lfet_summary($payments,$pending);
    $result=compact('owners','groups','payments','journals','pending','summary','history','automatic','references','resolutions','monthly');
    foreach($payments as $p)foreach($p['items'] as $item)if(($item['migration']['status']??'')==='closed')$result['closed_fee_keys'][$item['migration']['detail_key']]=true;
    if(lma_enabled($cfg))$result['migration_evidence']=['banks'=>array_filter($cfg['additional_savings']??[],fn($d)=>in_array($d['reason']??'',['keep_main','historical_snapshot'],true))];
    return $result;
}
function lop_simulate(mysqli $db,string $id,bool $persist=true): array {
    lop_require($db);$d=lful_draft($id);$unit=(int)$d['job_info']['unit'];unit_set_context($db,$unit);if(PHP_SAPI==='cli')$_SESSION['active_unit_id']=$unit;
    [$records,$manifest]=lf_extract_read($d['job_info'],true,true);$cfg=$d['settings'];$cfg['source_fingerprint']=$manifest['fingerprint'];$cfg['_fee_source_key']=$d['job_info']['hash'];$cfg['_class_labels']=lop_source_labels($d['job_info']);$issues=[];
    $batch=lf_one($db,'SELECT * FROM legacy_full_batches WHERE id=?',[$id]);if(!$batch)try{lful_empty($db,$unit);}catch(DomainException $e){$issues[]=legacy_ui_issue('Unit',$e->getMessage(),'unit_not_empty');}
    if($batch){$existingManifest=json_decode($batch['manifest'],true);$resolved=$existingManifest['resolved_masters']??[];foreach($cfg['components']??[] as $key=>$component){$cfg['components'][$key]['category']=$resolved[$component['category']]??$component['category'];}foreach($cfg['students']??[] as $identity=>$student)foreach($student['coverage']??[] as $n=>$c)$cfg['students'][$identity]['coverage'][$n]['category']=$resolved[$c['category']]??$c['category'];}
    foreach($cfg['students']??[] as $identity=>$student)unset($cfg['students'][$identity]['_already_ready']);if($batch)foreach(lf_rows($db,"SELECT source_identity FROM legacy_op_owners WHERE batch_id=? AND state='ready'",[$id]) as $owner)$cfg['students'][$owner['source_identity']]['_already_ready']=true;
    $cutoff=lop_date($cfg['cutoff']??null);if(!$cutoff||$cutoff>date('Y-m-d H:i:s')||$cutoff<lful_date($manifest['source_date']))$issues[]=legacy_ui_issue('Unit','Periksa waktu peralihan.','transition_invalid');
    $year=lf_one($db,"SELECT * FROM tahun_ajaran WHERE id=? AND status<>'closed'",[(int)($cfg['year_id']??0)]);if(!$year)$issues[]=legacy_ui_issue('Unit','Pilih tahun ajaran terbuka.','year_missing');
    if($year&&lf_one($db,"SELECT id FROM master_spp_tahun WHERE tahun_ajaran_id=? AND status='closed'",[$year['id']]))$issues[]=legacy_ui_issue('Unit','Tahun penerbitan SPP masih ditutup. Buka kembali melalui Master SPP.','year_missing');
    if(mb_strlen(trim((string)($cfg['evidence']??'')))<10)$issues[]=legacy_ui_issue('Unit','Isi bukti peralihan.','transition_evidence');
    require_once __DIR__.'/daftar_ulang.php';$cfg['du_target_year']??=du_current_academic_year();
    if($cfg['du_target_year']!==du_current_academic_year())$issues[]=legacy_ui_issue('DU','Tahun DU berubah sejak persiapan. Jalankan simulasi dengan tahun ajaran berjalan.','year_missing');
    $cfg['cutoff']=$cutoff;$cfg['_monthly_year']=$year['label']??'';$names=[];foreach(lf_rows($db,'SELECT id,nama FROM master_biaya_lain') as $m)$names[(int)$m['id']]=$m['nama'];
    [$cfg,$automation]=lma_configure($records,$cfg,$unit,array_map(static fn($id,$name)=>['id'=>$id,'nama'=>$name],array_keys($names),array_values($names)));
    $proposals=[];try{$proposals=lful_proposals($db,$cfg);}catch(DomainException $e){$issues[]=legacy_ui_issue('Komponen',$e->getMessage(),'components_invalid');}
    foreach($cfg['op_groups']??[] as $code=>$policy){$g=lop_group((string)$code,$unit);$level=$policy['level']??$g['level'];$rombel=$policy['rombel']??$g['rombel'];$cfg['op_groups'][$code]['_class_unavailable']=false;if(($policy['kind']??$g['kind'])==='academic'&&$level!==null){$class=lf_one($db,'SELECT is_active,is_placeholder FROM master_kelas WHERE tingkat=? AND kode_rombel=?',[$level,$rombel]);$cfg['op_groups'][$code]['_class_unavailable']=$class&&(!$class['is_active']||$class['is_placeholder']);}}
    $plan=lop_prepare($records,$cfg,$unit,$manifest['source_date'],$names,$automation);unset($records);$plan['summary']['new_masters']=count($proposals);if(!array_filter($plan['owners'],fn($o)=>$o['ready']))$issues[]=legacy_ui_issue('Unit','Sahkan sedikitnya satu kelompok yang siap.','no_students');
    if($batch)foreach($plan['owners'] as $identity=>&$person){$coverages=$cfg['students'][$identity]['coverage']??[];if(!$coverages)continue;$liveOwner=lf_one($db,'SELECT id FROM legacy_op_owners WHERE batch_id=? AND source_identity=?',[$id,(string)$identity]);if(!$liveOwner)continue;$existing=[];foreach(lf_rows($db,'SELECT category,period FROM legacy_op_obligations WHERE owner_id=?',[$liveOwner['id']]) as $c)$existing[$c['category'].'|'.$c['period']]=true;$old=[];$new=[];foreach($coverages as $c){if(isset($existing[$c['category'].'|'.$c['period']]))$old[]=$c;else $new[]=$c;}$livePayments=[];foreach(lf_rows($db,'SELECT source_period,items FROM legacy_op_payments WHERE owner_id=? AND cancelled=0',[$liveOwner['id']]) as $p)$livePayments[]=['identity'=>(string)$identity,'period'=>$p['source_period'],'items'=>json_decode($p['items'],true)];[$valid,$held]=lop_coverage_plan($new,$livePayments,(string)$identity,$cutoff);$person['decision']['coverage']=array_merge($old,$valid);$plan['pending']=array_values(array_filter($plan['pending'],fn($p)=>$p['identity']!==(string)$identity||$p['section']!=='obligations'));$plan['pending']=array_merge($plan['pending'],$held);}unset($person);$plan['summary']['pending']=count($plan['pending']);$plan['summary']['review_tasks']=count(lop_pending_groups($plan));
    if($year&&$cutoff&&(lful_next_period($cutoff)<substr($year['tanggal_mulai'],0,7)||lful_next_period($cutoff)>substr($year['tanggal_selesai'],0,7)))$issues[]=legacy_ui_issue('Unit','Pilih tahun ajaran yang memuat awal penagihan sesudah peralihan.','transition_year');
    if($batch){
        [$publishedPayments,$publishedJournals,$paymentKeys,$journalKeys]=lop_projection($db,$id);foreach($plan['payments'] as $p)if(!isset($paymentKeys[$p['row_key']]))$publishedPayments[]=$p;foreach($plan['journals'] as $j)if(!isset($journalKeys[$j['row_key']]))$publishedJournals[]=$j;$total=0;foreach($publishedPayments as $p)$total+=lf_cents($p['total']);$plan['summary']['payments']=count($publishedPayments);$plan['summary']['journals']=count($publishedJournals);$plan['summary']['payment_total']=lf_money($total);$plan['summary']['undated']=count(array_filter($publishedPayments,fn($p)=>$p['date']===null));unset($publishedPayments,$publishedJournals,$paymentKeys,$journalKeys);
        $openings=0;$accounts=[];foreach(lf_rows($db,'SELECT o.source_identity,a.opening FROM legacy_op_accounts a JOIN legacy_op_owners o ON o.id=a.owner_id AND o.unit_id=a.unit_id WHERE o.batch_id=?',[$id]) as $a){$accounts[$a['source_identity']]=true;$openings+=lf_cents($a['opening']);}foreach($plan['owners'] as $identity=>$o)if($o['ready']&&$o['savings']&&!isset($accounts[$identity]))$openings+=lf_cents($o['savings']['balance']);$plan['summary']['savings_total']=lf_money($openings);
        require_once __DIR__.'/legacy_operational_corrections.php';$remaining=0;$obligations=[];foreach(lf_rows($db,'SELECT ob.*,o.source_identity FROM legacy_op_obligations ob JOIN legacy_op_owners o ON o.id=ob.owner_id AND o.unit_id=ob.unit_id WHERE o.batch_id=?',[$id]) as $ob){$obligations[$ob['source_identity'].'|'.$ob['category'].'|'.$ob['period']]=true;$remaining+=lf_cents($ob['principal'])-lop_obligation_paid($db,(int)$ob['id']);}foreach($plan['owners'] as $identity=>$o)if($o['ready'])foreach($o['decision']['coverage']??[] as $c)if($c['disposition']==='legacy_debt'&&!isset($obligations[$identity.'|'.$c['category'].'|'.$c['period']]))$remaining+=lf_cents($c['amount']);$plan['summary']['debt_total']=lf_money($remaining);
    }
    $masters=lful_masters_digest($db);$live=[$batch?lop_working_digest($db,$id):'',lop_native_digest($db)];
    $digest=lf_json_digest([$d['version'],$cfg,$manifest['fingerprint'],$masters,$plan,$live,LOP_VERSION]);
    $result=['ready'=>!$issues,'version'=>(int)$d['version'],'digest'=>$digest,'summary'=>$plan['summary'],'issues'=>$issues,'notes'=>[],'source_fingerprint'=>$manifest['fingerprint'],'masters_digest'=>$masters,'checked_at'=>time(),'mode'=>'operational','rules_version'=>LOP_VERSION];
    $result['confirmation_context']=['rows_sha256'=>$manifest['rows_sha256'],'source_hash'=>$d['job_info']['hash'],'native_digest'=>$live[1],'working_digest'=>$live[0]];
    if($persist){lful_store()->prepare('UPDATE full_drafts SET simulation=?,confirmed=NULL WHERE job=? AND version=?')->execute([lf_json($result),$id,$d['version']]);lop_preview_store($id,$plan,(int)$d['version'],$manifest['fingerprint']);}
    return $result+$plan+['manifest'=>$manifest,'cutoff'=>$cutoff,'year'=>$year,'config'=>$cfg,'new_masters'=>$proposals];
}
function lop_working_digest(mysqli $db,string $batch): string {
    require_once __DIR__.'/history_performance.php';
    $hash=hash_init('sha256');
    foreach(['owners','payments','journals','accounts','obligations','tariffs'] as $kind){
        $sql=in_array($kind,['owners','payments','journals'],true)
            ?"SELECT * FROM legacy_op_$kind WHERE batch_id=? ORDER BY id"
            :"SELECT a.* FROM legacy_op_$kind a JOIN legacy_op_owners o ON o.id=a.owner_id AND o.unit_id=a.unit_id WHERE o.batch_id=? ORDER BY a.id";
        $stmt=$db->prepare(hp_sql($db,$sql,true));
        try{
            $stmt->bind_param('s',$batch);
            $stmt->execute();
            $metadata=$stmt->result_metadata();
            $row=[];$bound=[];
            foreach($metadata->fetch_fields() as $field){
                $row[$field->name]=null;
                $bound[]=&$row[$field->name];
            }
            $metadata->free();
            $stmt->bind_result(...$bound);
            // Hash the row before the next fetch overwrites the bound values.
            while($stmt->fetch())hash_update($hash,lf_json($row));
        }finally{$stmt->close();}
    }
    return hash_final($hash);
}

/** The caller holds the batch row lock within the same transaction. */
function lop_refresh_bank_digest(mysqli $db,string $batch): void {
    $digest=lop_working_digest($db,$batch);
    lf_query($db,"UPDATE legacy_full_batches SET manifest=JSON_SET(manifest,'$.working_digest',?) WHERE id=?",[$digest,$batch]);
}
function lop_native_digest(mysqli $db): string {
    $hash=hash_init('sha256');foreach(['siswa','siswa_tahun_ajaran','bayar','bayar_du','bayar_biaya_lain','transaksi_m','transaksi_k','tabungan','tagihan_spp','tagihan_komite','tagihan_daftar_ulang','tagihan_biaya_lain'] as $table){hash_update($hash,$table);foreach(lf_iter_rows($db,"SELECT * FROM $table ORDER BY id") as $row)hash_update($hash,lf_json($row));}return hash_final($hash);
}
function lop_projection(mysqli $db,string $batch): array {
    require_once __DIR__.'/history_performance.php';
    $payments=[];$journals=[];$paymentKeys=[];$journalKeys=[];
    foreach(hp_rows($db,'SELECT p.*,o.source_identity FROM legacy_op_payments p JOIN legacy_op_owners o ON o.id=p.owner_id AND o.unit_id=p.unit_id WHERE p.batch_id=? ORDER BY p.id',[$batch]) as $p){$paymentKeys[$p['row_key']]=true;if($p['cancelled'])continue;$payments[]=['identity'=>$p['source_identity'],'row_key'=>$p['row_key'],'source_table'=>$p['source_table'],'date'=>$p['source_date'],'operator'=>$p['source_operator'],'period'=>$p['source_period'],'class'=>$p['class_snapshot'],'total'=>$p['total'],'items'=>json_decode($p['items'],true)];}
    foreach(hp_rows($db,'SELECT j.*,o.source_identity FROM legacy_op_journals j JOIN legacy_op_owners o ON o.id=j.owner_id AND o.unit_id=j.unit_id WHERE j.batch_id=? ORDER BY j.id',[$batch]) as $j){$journalKeys[$j['row_key']]=true;if($j['cancelled'])continue;$journals[]=['identity'=>$j['source_identity'],'row_key'=>$j['row_key'],'date'=>$j['source_date'],'operator'=>$j['source_operator'],'incoming'=>$j['incoming'],'outgoing'=>$j['outgoing']];}return [$payments,$journals,$paymentKeys,$journalKeys];
}
function lop_check_result(mysqli $db,string $id): array {
    require_once __DIR__.'/history_performance.php';
    $batch=hp_one($db,'SELECT * FROM legacy_full_batches WHERE id=?',[$id]);if(!$batch)throw new DomainException('Batch tidak ditemukan.');$m=json_decode($batch['manifest'],true,512,JSON_THROW_ON_ERROR);
    // Billing evidence is keyed by unit and NIS. All-unit audits must use the
    // batch's own scope, then restore the caller's connection context.
    if((int)($GLOBALS['app_unit_id']??unit_active_id())===0){
        unit_set_context($db,(int)$batch['unit_id']);
        try{return lop_check_result($db,$id);}finally{unit_set_context($db,0);}
    }
    // Restore verification also audits the committed batch before publication.
    // This opt-in is local to this exact check; normal reads still require completed.
    if($batch['state']!=='completed'&&($GLOBALS['lb_pending_batch']??null)!==$id){
        require_once __DIR__.'/legacy_billing.php';$previous=$GLOBALS['lb_pending_batch']??null;$GLOBALS['lb_pending_batch']=$id;lb_cache($db,true);
        try{return lop_check_result($db,$id);}finally{if($previous===null)unset($GLOBALS['lb_pending_batch']);else $GLOBALS['lb_pending_batch']=$previous;lb_cache($db,true);}
    }
    $source=lf_source_fingerprint($db,(int)$batch['unit_id'],(int)$batch['source_id']);if(!hash_equals($m['source_fingerprint'],$source['fingerprint']))throw new DomainException('Fingerprint arsip sumber berbeda.');
    if(!hash_equals($m['working_digest'],lop_working_digest($db,$id))){require_once __DIR__.'/legacy_billing_digest.php';$prior=lop_prior_billing_digest($db,$id);if(!$prior||!hash_equals($m['working_digest'],$prior['digest']))throw new DomainException('Fingerprint sumber atau hasil kerja berbeda.');$m['verified_prior_spp_sync']=$prior['derived_rows'];}
    foreach(hp_rows($db,'SELECT p.* FROM legacy_op_payments p WHERE batch_id=?',[$id]) as $p){$p['items']=json_decode($p['items'],true,512,JSON_THROW_ON_ERROR);lfet_validate_payment($p);}
    lec_verify($db,$id,$m['exception_closures']??[]);
    foreach(hp_rows($db,'SELECT a.*,o.student_id,o.batch_id FROM legacy_op_accounts a JOIN legacy_op_owners o ON o.id=a.owner_id AND o.unit_id=a.unit_id WHERE o.batch_id=?',[$id]) as $a){$legacy=0;$new=0;foreach(hp_rows($db,'SELECT * FROM legacy_op_journals WHERE owner_id=? AND cancelled=0',[$a['owner_id']]) as $j){$v=lf_cents($j['incoming'])-lf_cents($j['outgoing']);if(in_array($j['origin'],['legacy','adjustment'],true))$legacy+=$v;else $new+=$v;}if($legacy!==lf_cents($a['opening'])||(!$a['student_id']&&$legacy+$new!==lf_cents($a['balance'])))throw new DomainException('Saldo dan jurnal hasil kerja tidak cocok.');}
    require_once __DIR__.'/legacy_operational_corrections.php';
    foreach(hp_rows($db,'SELECT ob.* FROM legacy_op_obligations ob JOIN legacy_op_owners o ON o.id=ob.owner_id AND o.unit_id=ob.unit_id WHERE o.batch_id=?',[$id]) as $ob){require_once __DIR__.'/legacy_billing.php';$position=lb_obligation_position($db,$ob);if($position){if($position['principal']!==lf_cents($ob['principal']))throw new DomainException('Pokok kewajiban belum sesuai bukti sumber.');$remaining=$position['remaining'];}else{$remaining=lf_cents($ob['principal'])-lop_obligation_paid($db,(int)$ob['id']);if($remaining<0)throw new DomainException('Kewajiban terbayar melebihi pokok.');}if(lf_cents($ob['remaining'])!==$remaining)throw new DomainException('Catatan sisa kewajiban belum sesuai dengan pembayaran.');if($ob['bill_id']){$bill=hp_one($db,'SELECT nominal_tagihan,origin FROM tagihan_biaya_lain WHERE id=?',[$ob['bill_id']]);$native=hp_one($db,'SELECT COALESCE(SUM(nominal_snapshot),0) paid FROM bayar_biaya_lain WHERE tagihan_biaya_lain_id=?',[$ob['bill_id']]);if($bill&&$bill['origin']==='legacy'){require_once __DIR__.'/other_fee_billing.php';$native['paid']=ofb_paid($db,(int)$ob['bill_id']);}if(!$bill||lf_cents((string)$bill['nominal_tagihan'])-lf_cents((string)$native['paid'])!==$remaining)throw new DomainException('Sisa kewajiban dan tagihan tidak cocok.');}}
    if(isset($m['monthly_reconstruction']['du'])){require_once __DIR__.'/legacy_du.php';ldu_verify($db);}
    return $m['summary'];
}
/** Each publication/resume is atomic. Ready entities are never overwritten by a retry. */
function lop_apply(mysqli $db,array $job,array $sim,string $backup): void {
    if(PHP_SAPI!=='cli')throw new LogicException('Penerapan melalui worker.');$id=$job['id'];$unit=(int)$job['unit'];$actor=(int)$job['actor'];
    require_once __DIR__.'/database_backup.php';db_backup_archive(db_backup_store(),$backup);
    require_once __DIR__.'/daftar_ulang.php';if(($sim['config']['du_target_year']??du_current_academic_year())!==du_current_academic_year())throw new DomainException('Tahun DU berganti; simulasi ulang diperlukan sebelum menerapkan.');
    $db->begin_transaction();$db->query('SET @legacy_full_apply=1');try{
        lop_actor($db,$actor,$unit,true);$draft=lful_draft($id);$confirmation=$draft['confirmed'];if(!$confirmation||$confirmation['expires']<time()||$confirmation['actor']!==$actor||$confirmation['unit']!==$unit||$confirmation['version']!==(int)$draft['version']||!hash_equals($confirmation['digest'],$sim['digest']))throw new DomainException('Konfirmasi berubah atau kedaluwarsa sebelum penerapan.');$prior=lf_one($db,'SELECT * FROM legacy_full_batches WHERE id=? FOR UPDATE',[$id]);if(!$prior)lful_empty($db,$unit,true);
        foreach(['tahun_ajaran','master_kelas','master_spp_tahun','master_spp_tarif','master_biaya_lain'] as $table)lf_rows($db,"SELECT id FROM $table FOR UPDATE");
        $expectedDigest=$sim['digest'];unset($sim);$fresh=lop_simulate($db,$id,false);if(!$fresh['ready']||!hash_equals($fresh['digest'],$expectedDigest))throw new DomainException('Sumber atau data tujuan berubah. Periksa ulang.');$sim=$fresh;unset($fresh);$cfg=$sim['config'];
        if(!$prior){lf_publish($db,$job,true);$source=lf_one($db,'SELECT id FROM legacy_finance_sources WHERE backup_hash=?',[$job['hash']]);$manifest=['mode'=>'operational','mapping'=>$cfg,'summary'=>$sim['summary'],'source_fingerprint'=>$sim['source_fingerprint'],'source_hash'=>$job['hash']];lf_query($db,'INSERT INTO legacy_full_batches(id,unit_id,source_id,version,digest,cutoff,year_id,manifest,before_backup,actor_id) VALUES(?,?,?,?,?,?,?,?,?,?)',[$id,$unit,$source['id'],$sim['version'],$sim['digest'],$sim['cutoff'],$cfg['year_id'],lf_json($manifest),$backup,$actor]);}
        else{$manifest=json_decode($prior['manifest'],true,512,JSON_THROW_ON_ERROR);if(($manifest['mode']??'')!=='operational'||$manifest['source_hash']!==$job['hash'])throw new DomainException('Batch sumber tidak sesuai.');lf_query($db,"UPDATE legacy_full_batches SET state='verifying' WHERE id=?",[$id]);$source=['id'=>$prior['source_id']];}
        $resolved=lful_create_proposals($db,$unit,$sim['new_masters']??[]);$manifest['resolved_masters']=array_merge($manifest['resolved_masters']??[],$resolved);
        foreach($sim['payments'] as &$payment)foreach($payment['items'] as &$item)$item=lfet_resolve_item($item,$resolved);unset($payment,$item);foreach($sim['owners'] as &$person)foreach($person['decision']['coverage']??[] as $n=>$coverage)$person['decision']['coverage'][$n]['category']=$resolved[$coverage['category']]??$coverage['category'];unset($person);
        [$expectedPayments,$expectedJournals,$paymentKeys,$journalKeys]=lop_projection($db,$id);foreach($sim['payments'] as $payment)if(!isset($paymentKeys[$payment['row_key']]))$expectedPayments[]=$payment;foreach($sim['journals'] as $journal)if(!isset($journalKeys[$journal['row_key']]))$expectedJournals[]=$journal;$expectedProjection=lful_projection_fingerprint($expectedPayments,$expectedJournals,$manifest['resolved_masters']);unset($expectedPayments,$expectedJournals,$paymentKeys,$journalKeys);
        lful_test_point($db,'after_masters');
        $groupIds=[];foreach($sim['groups'] as $code=>$g){$policy=$cfg['op_groups'][$code]??[];$kind=$policy['kind']??$g['kind'];$classId=null;$hasReady=false;foreach($sim['owners'] as $o)if($o['ready']&&$o['group']===$code&&$o['student']){$hasReady=true;break;}
            if($hasReady&&$kind==='alumni'){$grad=(int)($policy['graduation_year']??$g['graduation_year']??0);if($grad>=2000&&$grad<=(int)substr($sim['cutoff'],0,4)){$label='Alumni'.$grad;lf_query($db,"INSERT IGNORE INTO master_kelas(unit_id,tingkat,kode_rombel,is_placeholder,is_active,legacy_kind,graduation_year) VALUES(?,0,?,0,0,'alumni',?)",[$unit,$label,$grad]);$classId=(int)lf_one($db,"SELECT id FROM master_kelas WHERE unit_id=? AND tingkat=0 AND kode_rombel=? AND legacy_kind='alumni'",[$unit,$label])['id'];}}
            if($hasReady&&$kind==='academic'&&$g['level']!==null){lf_query($db,'INSERT IGNORE INTO master_kelas(unit_id,tingkat,kode_rombel,is_placeholder,is_active) VALUES(?,?,?,0,1)',[$unit,$g['level'],$g['rombel']]);$classId=lf_one($db,'SELECT id FROM master_kelas WHERE unit_id=? AND tingkat=? AND kode_rombel=?',[$unit,$g['level'],$g['rombel']])['id'];}
            if(in_array($kind,['account','out'],true)){$linked=legacy_class_target($db,['unit_id'=>$unit,'kind'=>$kind,'code'=>$code,'label'=>$g['label']],true);$classId=$linked['id']??null;}
            lf_query($db,'INSERT INTO legacy_op_groups(unit_id,code,label,kind,aliases,master_kelas_id) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE kind=VALUES(kind),aliases=VALUES(aliases),master_kelas_id=VALUES(master_kelas_id)',[$unit,$code,$g['label'],$kind,lf_json($g['aliases']),$classId]);$groupIds[$code]=lf_one($db,'SELECT * FROM legacy_op_groups WHERE code=?',[$code]);
        }
        $testGroup=null;foreach($sim['owners'] as $o)if(!empty($o['testing'])&&$o['ready']){lf_query($db,"INSERT INTO legacy_op_groups(unit_id,code,label,kind,aliases) VALUES(?,'REKENING_UJI','Rekening Uji Legacy','account',?) ON DUPLICATE KEY UPDATE id=id",[$unit,lf_json(['test'])]);$testGroup=lf_one($db,"SELECT * FROM legacy_op_groups WHERE code='REKENING_UJI'");$testClass=legacy_class_target($db,$testGroup,true);lf_query($db,'UPDATE legacy_op_groups SET master_kelas_id=? WHERE id=?',[$testClass['id'],$testGroup['id']]);break;}
        $targets=[];foreach($sim['owners'] as $identity=>$o){$existing=lf_one($db,'SELECT * FROM legacy_op_owners WHERE batch_id=? AND source_identity=? FOR UPDATE',[$id,(string)$identity]);
            if($existing&&$existing['state']==='ready'){$targets[$identity]=$existing;continue;}
            $student=$existing['student_id']??null;$group=!empty($o['testing'])&&$testGroup?$testGroup:$groupIds[$o['group']];$active=$o['kind']==='active'&&$o['ready'];$isPsb=$o['kind']==='psb'&&$o['ready'];$class=($active||$o['kind']==='alumni')?$group['master_kelas_id']:null;
            if($o['student']&&$o['ready']&&!$student){lf_query($db,'INSERT INTO siswa(unit_id,NO_INDUK,NAMA,KELAS,master_kelas_id,is_active,legacy_pending,SPP_PERBULAN,POMG,asal_psb) VALUES(?,?,?,?,?,?,?,?,?,?)',[$unit,$o['nis'],$o['name'],$active?(string)$sim['groups'][$o['group']]['level']:'0',$class,($active||$isPsb)?1:0,$o['ready']?0:1,$o['spp']??'0.00',$o['komite']??'0.00',$isPsb?1:0]);$student=(int)$db->insert_id;
                lf_query($db,'INSERT INTO legacy_student_import(student_id,unit_id,source_hash,source_row,source_name,source_class,raw_data,imported_by) VALUES(?,?,?,?,?,?,?,?)',[$student,$unit,$job['hash'],$o['ordinal'],$job['name'],$o['source_class'],lf_json($o['raw']),$actor]);}
            if(!$existing){lf_query($db,'INSERT INTO legacy_op_owners(unit_id,batch_id,source_identity,name,kind,group_id,student_id,entry_year,source_class,state) VALUES(?,?,?,?,?,?,?,?,?,?)',[$unit,$id,(string)$identity,$o['name'],$o['kind'],$group['id'],$student,$o['entry_year'],$o['source_class'],$o['ready']?'ready':'held']);$owner=(int)$db->insert_id;}
            else{$owner=(int)$existing['id'];lf_query($db,'UPDATE legacy_op_owners SET state=?,kind=?,group_id=?,student_id=?,name=? WHERE id=?',[$o['ready']?'ready':'held',$o['kind'],$group['id'],$student,$o['name'],$owner]);if($student&&$o['ready'])lf_query($db,'UPDATE siswa SET legacy_pending=0,is_active=?,master_kelas_id=?,KELAS=? WHERE id=?',[$active?1:0,$class,$active?(string)$sim['groups'][$o['group']]['level']:'0',$student]);}
            $targets[$identity]=['id'=>$owner,'student_id'=>$student];if(!$o['ready'])continue;
            if($student){lf_query($db,"UPDATE legacy_finance_maps SET student_id=?,match_status='full',reason=? WHERE source_id=? AND source_nis=?",[$student,$o['group_policy']['evidence'],$source['id'],(string)$identity]);$review=lf_one($db,'SELECT r.id FROM legacy_finance_reviews r JOIN legacy_finance_maps m ON m.id=r.map_id AND m.unit_id=r.unit_id WHERE m.source_id=? AND m.source_nis=?',[$source['id'],(string)$identity]);
                $settings=['start_period'=>lful_next_period($sim['cutoff']),'kind'=>$o['kind']];lf_query($db,'INSERT IGNORE INTO legacy_full_students(unit_id,batch_id,source_identity,student_id,review_id,settings) VALUES(?,?,?,?,?,?)',[$unit,$id,(string)$identity,$student,$review['id'],lf_json($settings)]);
                if($o['spp']!==null)lf_query($db,'INSERT IGNORE INTO legacy_op_tariffs(unit_id,student_id,owner_id,amount,source_amount) VALUES(?,?,?,?,?)',[$unit,$student,$owner,$o['spp'],$o['spp']]);
                if($active){$c=class_find($db,(int)$class);lf_query($db,"INSERT IGNORE INTO siswa_tahun_ajaran(tahun_ajaran_id,no_induk,kelas,master_kelas_id,kelas_rombel_snapshot,spp_perbulan_snapshot,komite_snapshot,komite_mulai_bulan,status) VALUES(?,?,?,?,?,?,?,?,'aktif')",[$cfg['year_id'],$o['nis'],(string)$c['tingkat'],$class,class_label($c),$o['spp'],$o['komite'],substr(lful_next_period($sim['cutoff']),5,2)]);}
            }
        }
        foreach($sim['payments'] as $p)lf_query($db,'INSERT INTO legacy_op_payments(unit_id,batch_id,owner_id,row_key,source_table,source_operator,source_date,source_period,class_snapshot,method,note,items,total) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',[$unit,$id,$targets[$p['identity']]['id'],$p['row_key'],$p['source_table'],$p['operator'],$p['date'],$p['period'],$p['class'],$p['method'],$p['note'],lf_json($p['items']),$p['total']]);
        lop_store_savings($db,$unit,$actor,$id,$sim,$targets);
        require_once __DIR__.'/legacy_operational_obligations.php';lop_apply_obligations($db,$unit,$actor,$id,$source['id'],$sim,$targets);
        [$actualPayments,$actualJournals]=lop_projection($db,$id);$actualProjection=lful_projection_fingerprint($actualPayments,$actualJournals,$manifest['resolved_masters']);
        if(!hash_equals($expectedProjection,$actualProjection)){
            $samples=[];
            foreach(['payments'=>[$sim['payments'],$actualPayments],'journals'=>[$sim['journals'],$actualJournals]] as $kind=>[$wanted,$stored]){
                $index=[];foreach($stored as $row)$index[$row['row_key']]=$row;
                foreach($wanted as $row){$actual=$index[$row['row_key']]??null;
                    $left=$kind==='payments'?lful_projection_fingerprint([$row],[],$manifest['resolved_masters']):lful_projection_fingerprint([],[$row]);
                    $right=$actual?($kind==='payments'?lful_projection_fingerprint([$actual],[],$manifest['resolved_masters']):lful_projection_fingerprint([],[$actual])):null;
                    if($left!==$right){$samples[]=['kind'=>$kind,'expected'=>$row,'actual'=>$actual];if(count($samples)>=10)break;}
                }
                if(count($samples)>=10)break;
            }
            file_put_contents(legacy_root().'/'.$id.'/projection-mismatch.json',lf_json(['expected_digest'=>$expectedProjection,'actual_digest'=>$actualProjection,'expected_counts'=>[count($sim['payments']),count($sim['journals'])],'actual_counts'=>[count($actualPayments),count($actualJournals)],'samples'=>$samples]));
            throw new DomainException('Jumlah atau isi transaksi hasil berbeda dari pratinjau yang disahkan.');
        }
        unset($actualPayments,$actualJournals);$manifest['publication_projection_fingerprint']=$actualProjection;
        lf_query($db,'UPDATE legacy_op_pending SET resolved=1 WHERE batch_id=?',[$id]);foreach($sim['pending'] as $p)lf_query($db,'INSERT INTO legacy_op_pending(unit_id,batch_id,source_identity,row_key,section,code,message,payload) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE message=VALUES(message),payload=VALUES(payload),version=version+1,resolved=0',[$unit,$id,$p['identity'],$p['row'],$p['section'],$p['code'],$p['message'],lf_json($p['payload'])]);
        require_once __DIR__.'/legacy_billing_reconstruction.php';
        $GLOBALS['lb_pending_batch']=$id;
        $manifest['monthly_reconstruction']=lbr_reconcile($db,$actor);$manifest['monthly_reconstruction_rule']=LMP_VERSION;$manifest['monthly_reconstruction_summary']=array_intersect_key($manifest['monthly_reconstruction'],array_flip(['psb_aligned','komite_recategorized','monthly_created','start_month_aligned','obligations_created','obligations_aligned']));
        $manifest['automatic_checks']=['rules_version'=>LOP_VERSION,'payments'=>$sim['automatic'],'accepted_history'=>$sim['history'],'references'=>$sim['references'],'resolutions'=>$sim['resolutions']];$manifest['summary']=$sim['summary'];$manifest['mapping']=$cfg;$manifest['working_digest']=lop_working_digest($db,$id);$manifest['pending']=(int)lf_one($db,'SELECT COUNT(*) n FROM legacy_op_pending WHERE batch_id=? AND resolved=0',[$id])['n'];lf_query($db,'UPDATE legacy_full_batches SET manifest=?,version=?,digest=? WHERE id=?',[lf_json($manifest),$sim['version'],$sim['digest'],$id]);
        lop_check_result($db,$id);lf_audit($db,$unit,$actor,null,'operational_apply',['batch'=>$id,'digest'=>$sim['digest'],'summary'=>$sim['summary']]);lful_test_point($db,'before_commit');$db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}finally{unset($GLOBALS['lb_pending_batch']);lb_cache($db,true);$db->query('SET @legacy_full_apply=0');}
}
function lop_run(mysqli $db,array $job): void {
    lop_require($db);$id=$job['id'];$actor=(int)$job['actor'];$unit=(int)$job['unit'];unit_set_context($db,$unit);if(PHP_SAPI==='cli')$_SESSION=array_replace($_SESSION??[],['admin_id'=>$actor,'admin_role'=>'super_admin','active_unit_id'=>$unit]);lop_actor($db,$actor,$unit);$paths=database_access_paths(DB_NAME,(int)$GLOBALS['dbPort']);$lock=lful_application_access($job,$paths);
    $verifying=false;try{$d=lful_draft($id);$c=$d['confirmed'];$prior=lf_one($db,'SELECT * FROM legacy_full_batches WHERE id=?',[$id]);
        if($prior&&$prior['state']==='completed'&&(int)$prior['version']===(int)$d['version']){lb_cache($db,true);lop_check_result($db,$id);return;}
        if(!$prior||(int)$prior['version']!==(int)$d['version']){if(!$c||$c['actor']!==$actor||$c['unit']!==$unit||$c['expires']<time()||$c['version']!==(int)$d['version'])throw new DomainException('Konfirmasi kedaluwarsa atau berubah.');$sim=lop_simulate($db,$id,false);if(!$sim['ready']||!hash_equals($sim['digest'],$c['digest']))throw new DomainException('Simulasi berubah.');$digest=$sim['digest'];unset($sim);$backup=lful_backup($db,$actor,$id,'before');lop_apply($db,$job,['digest'=>$digest],$backup);}
        $verifying=true;$batch=lf_one($db,'SELECT * FROM legacy_full_batches WHERE id=?',[$id]);$m=json_decode($batch['manifest'],true,512,JSON_THROW_ON_ERROR);$fp=lf_source_fingerprint($db,$unit,(int)$batch['source_id']);if(!hash_equals($m['source_fingerprint'],$fp['fingerprint'])||!hash_equals($m['working_digest'],lop_working_digest($db,$id)))throw new DomainException('Verifikasi isi hasil berbeda.');
        $after=lful_backup($db,$actor,$id,'after');lf_query($db,"UPDATE legacy_full_batches SET state='completed',after_backup=?,completed_at=NOW() WHERE id=?",[$after,$id]);lb_cache($db,true);if(isset($m['monthly_reconstruction']['du'])){require_once __DIR__.'/legacy_du.php';ldu_verify($db);}$pending=$m['pending'];legacy_update($id,['state'=>'imported','stage'=>$pending?'Siap digunakan â€” masih ada data perlu diperiksa':'Migrasi Selesai','message'=>$pending?$pending.' data ditahan terpisah; kelompok valid siap digunakan.':'Hasil dan backup terverifikasi.']);
    }catch(Throwable $e){$batch=lf_one($db,'SELECT id,state FROM legacy_full_batches WHERE id=?',[$id]);if($batch&&($verifying||$batch['state']!=='completed'))lf_query($db,"UPDATE legacy_full_batches SET state='blocked' WHERE id=?",[$id]);throw $e;}finally{database_access_release($lock);}
}

/** Shared by initial publication and explicit resumption of a held account. Caller owns transaction. */
function lop_store_savings(mysqli $db,int $unit,int $actor,string $id,array $sim,array $targets): void {
    $cfg=$sim['config']??[];
        foreach($sim['owners'] as $identity=>$o){$owner=$targets[$identity]['id'];if(!$o['ready']||!$o['savings'])continue;
            $account=lf_one($db,'SELECT id FROM legacy_op_accounts WHERE owner_id=? FOR UPDATE',[$owner]);if(!$account){$amount=$o['savings']['balance'];lf_query($db,'INSERT INTO legacy_op_accounts(unit_id,owner_id,source_balance,opening,balance,effective_date) VALUES(?,?,?,?,?,?)',[$unit,$owner,$o['savings']['source_balance']??$amount,$amount,$amount,substr($sim['cutoff'],0,10)]);if($student=$targets[$identity]['student_id'])lf_query($db,'INSERT INTO tabungan(unit_id,NO_INDUK,SALDO) SELECT unit_id,NO_INDUK,? FROM siswa WHERE id=?',[$amount,$student]);}}
        foreach($sim['journals'] as $j){lf_query($db,'INSERT INTO legacy_op_journals(unit_id,batch_id,owner_id,row_key,source_operator,source_date,incoming,outgoing,origin,note) VALUES(?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',[$unit,$id,$targets[$j['identity']]['id'],$j['row_key'],$j['operator'],$j['date'],$j['incoming'],$j['outgoing'],$j['origin']??'legacy',$j['note']??'']);
            if(($j['origin']??'')==='adjustment'){$fix=$sim['owners'][$j['identity']]['balance_fix']??$cfg['op_savings'][$j['identity']];$bank=$sim['owners'][$j['identity']]['savings'];$record=lf_one($db,'SELECT id FROM legacy_op_journals WHERE batch_id=? AND row_key=?',[$id,$j['row_key']]);lf_query($db,"INSERT IGNORE INTO legacy_op_audit(unit_id,actor_id,entity_type,entity_id,request_key,reason,before_data,after_data) VALUES(?,?,'balance_fix',?,?,?,?,?)",[$unit,$actor,$record['id'],hash('sha256','balance-fix:'.$id.':'.$j['row_key']),$fix['evidence'],lf_json(['source_balance'=>$bank['source_balance'],'source_balance_raw'=>$bank['source_balance_raw']??null,'journal_balance'=>lf_money(lf_cents($bank['incoming'])-lf_cents($bank['outgoing']))]),lf_json(['fixed_balance'=>$bank['balance'],'adjustment'=>$bank['adjustment'],'cutoff'=>$sim['cutoff']])]);}
        }
}
