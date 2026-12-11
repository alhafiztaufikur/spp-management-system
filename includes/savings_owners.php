<?php
require_once __DIR__.'/migrated_history.php';
require_once __DIR__.'/pagination.php';
require_once __DIR__.'/kelas.php';
/** Savings presentation only; keep the recorded class and graduation year intact. */
function so_class_label(array $class):string {
    if(!class_is_alumni($class))return class_label($class);
    if(!empty($class['graduation_year']))return 'Alumni '.(int)$class['graduation_year'];
    return preg_replace('/^Alumni(20[0-9]{2})$/i','Alumni $1',(string)($class['kode_rombel']?:'Alumni'));
}
/** Accept normal rupiah input while preserving exact cents. */
function so_amount(string $raw): string {
    $raw=trim($raw);
    if(preg_match('/^[1-9][0-9]{0,2}(?:\.[0-9]{3})+(?:,[0-9]{1,2})?$/D',$raw))$raw=str_replace(['.',','],['','.'],$raw);
    elseif(preg_match('/^[0-9]+(?:[.,][0-9]{1,2})?$/D',$raw))$raw=str_replace(',','.',$raw);
    else throw new DomainException('Gunakan nominal rupiah dengan maksimal dua desimal.');
    $cents=lf_cents($raw);if($cents<=0)throw new DomainException('Nominal harus lebih dari nol.');return lf_money($cents);
}
function so_source(mysqli $db,string $type='all',bool $details=true): string {
    $parts=[];
    $withAccounts=$type!=='student'&&lop_ready($db);
    // Unit views still enforce access. The explicit unit lets the directory use its compound indexes.
    $unit=(int)($GLOBALS['app_unit_id']??0);
    if($type!=='account'||!$withAccounts){
        $condition=$type==='account'?' AND 1=0':($unit>0?" AND s.unit_id=$unit":'');
        $parts[]="SELECT s.id student_id,0 owner_id,s.unit_id,s.NO_INDUK identity,s.NO_induk_diknas,s.NAMA name,
            s.master_kelas_id,s.KELAS,'student' owner_type,s.is_active,0 account_ready
            FROM siswa s WHERE s.legacy_pending=0$condition";
    }
    if($withAccounts){
        $scope=$unit>0?" AND o.unit_id=$unit":'';
        $parts[]="SELECT 0 student_id,o.id owner_id,o.unit_id,o.source_identity identity,'' NO_induk_diknas,o.name,
            g.master_kelas_id,o.source_class KELAS,'account' owner_type,1 is_active,(o.state='ready' AND o.kind<>'out') account_ready
            FROM legacy_op_owners o LEFT JOIN legacy_op_groups g ON g.id=o.group_id AND g.unit_id=o.unit_id
            JOIN legacy_full_batches b ON b.id=o.batch_id AND b.unit_id=o.unit_id
            WHERE o.student_id IS NULL AND b.state='completed'$scope";
    }
    $source='('.implode(' UNION ALL ',$parts).')';
    return $details?so_owner_details($db,$source,$type):$source;
}

function so_owner_details(mysqli $db,string $source,string $type):string {
    $balance='COALESCE(t.SALDO,0)';
    $state="IF(x.is_active=1 OR t.NO_INDUK IS NOT NULL,'ready','archived')";
    $joins=' LEFT JOIN tabungan t ON x.student_id<>0 AND t.NO_INDUK=x.identity AND t.unit_id=x.unit_id';
    if($type!=='student'&&lop_ready($db)){
        $joins.=' LEFT JOIN legacy_op_accounts a ON x.owner_id<>0 AND a.owner_id=x.owner_id AND a.unit_id=x.unit_id';
        $balance="IF(x.student_id<>0,$balance,a.balance)";
        $state="IF(x.student_id<>0,$state,IF(x.account_ready AND a.id IS NOT NULL,'ready','held'))";
    }
    return "(SELECT x.student_id,x.owner_id,x.unit_id,x.identity,x.NO_induk_diknas,x.name,x.master_kelas_id,x.KELAS,
        $balance balance,x.owner_type,$state state,x.is_active,mk.jenis rombel_jenis,mk.nama_custom rombel_nama,mk.tingkat,mk.kode_rombel,
        mk.is_placeholder,mk.legacy_kind,mk.graduation_year FROM $source x
        $joins LEFT JOIN master_kelas mk ON mk.id=x.master_kelas_id AND mk.unit_id=x.unit_id)";
}

function so_page(mysqli $db,array $input): array {
    $q=mb_substr(trim(is_string($input['q']??null)?$input['q']:''),0,100);
    $type=mh_choice($input,'owner_type',['all','student','account'],'all');
    $class=filter_var($input['class_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]])?:0;
    $page=filter_var($input['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1;
    $where=' WHERE 1=1';$args=[];
    if($q!==''){
        $where.=" AND (name LIKE ? ESCAPE '!' OR identity LIKE ? ESCAPE '!' OR NO_induk_diknas LIKE ? ESCAPE '!')";
        $args=array_fill(0,3,'%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%');
    }
    if($class){$where.=' AND master_kelas_id=?';$args[]=$class;}
    $source=so_source($db,$type,false);
    $order='ORDER BY name,unit_id,student_id,owner_id';
    $slice="SELECT x.* FROM $source x $where $order";
    // Only the returned page needs balance and class joins.
    $readPage=static function(int $limit,int $offset)use($db,$slice,$type,$args,$order):array{
        $details=so_owner_details($db,"($slice LIMIT $limit OFFSET $offset)",$type);
        return lf_rows($db,"SELECT x.* FROM $details x $order",$args);
    };
    $rows=$page===1?$readPage(26,0):[];
    if($page===1&&count($rows)<=25){
        $total=count($rows);$pages=1;$offset=0;
    }else{
        $total=(int)lf_one($db,"SELECT COUNT(*) n FROM $source x $where",$args)['n'];
        $pages=max(1,(int)ceil($total/25));$page=min($pages,$page);$offset=($page-1)*25;
        $rows=$offset===0&&$rows?array_slice($rows,0,25):$readPage(25,$offset);
    }
    foreach($rows as &$r){
        $r['class_label']=so_class_label($r);
        $r['alumni_label']=class_is_alumni($r)?$r['class_label']:'';
        if($r['rombel_jenis']==='out'||$r['KELAS']==='OUT')$r['state']='held';
    }
    unset($r);
    return compact('rows','total','page','pages','offset','q','type','class');
}
function so_resolve(mysqli $db,array $input,bool $write=false): array {
    $owner=filter_var($input['owner_id']??0,FILTER_VALIDATE_INT);$student=filter_var($input['student_id']??0,FILTER_VALIDATE_INT);$nis=$input['nis']??$input['no_induk']??'';
    if($owner===false||$student===false||$owner<0||$student<0||!is_string($nis)||mb_strlen($nis)>255)throw new DomainException('Identitas rekening tidak valid.');$nis=trim($nis);
    $source=so_source($db,$owner?'account':'student');$where='';$args=[];
    if($owner){$where='owner_id=?';$args=[$owner];}elseif($student){$where='student_id=?';$args=[$student];}elseif($nis!==''){$where="owner_type='student' AND identity=?";$args=[$nis];}else throw new DomainException('Pilih siswa / pemilik rekening.');
    $rows=lf_rows($db,"SELECT * FROM $source x WHERE $where",$args);if(count($rows)!==1)throw new DomainException('Rekening tidak ditemukan atau identitas tidak unik pada unit ini.');$r=$rows[0];
    if(($student&&(int)$r['student_id']!==$student)||($owner&&(int)$r['owner_id']!==$owner)||($nis!==''&&$nis!==$r['identity']))throw new DomainException('Pilihan identitas rekening bertentangan.');
    if($write&&(unit_active_id()===0||(int)$r['unit_id']!==unit_active_id()))throw new DomainException('Pilih satu unit rekening.');
    if($write&&$r['state']!=='ready')throw new DomainException('Rekening belum siap atau diblokir. Selesaikan pemeriksaan rekening terlebih dahulu.');
    if($r['student_id']){lop_bank_assert_ready($db,$r['identity'],(int)$r['unit_id']);if(lop_ready($db)&&lf_one($db,"SELECT id FROM legacy_op_owners WHERE student_id=? AND state<>'ready'",[$r['student_id']]))throw new DomainException('Rekening belum siap.');}
    if($write&&$r['student_id']){
        require_once __DIR__.'/student_out.php';
        sout_assert_student($db,$r['identity'],false);
    }
    $r['class_label']=so_class_label($r);$r['alumni_label']=class_is_alumni($r)?$r['class_label']:'';return $r;
}
