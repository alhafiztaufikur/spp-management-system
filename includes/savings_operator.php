<?php
require_once __DIR__.'/history_operator_filter.php';
require_once __DIR__.'/legacy_full_read.php';

/** The same evidence precedence as savings_enrich_rows; conflicting proof stays unknown. */
function savings_operator_owner_sql(string $unit,string $kind,string $id,string $user):string {
    $action=$kind==="'masuk'"||$kind==="'keluar'" ? "'tabungan_".trim($kind,"'")."'" : "CONCAT('tabungan_',LOWER($kind))";
    $match="r.unit_id=$unit AND r.aksi=$action AND r.referensi_id=$id";
    $fallback="CASE WHEN CAST($user AS CHAR) REGEXP '^[1-9][0-9]*$' THEN CAST($user AS UNSIGNED) ELSE 0 END";
    return "COALESCE((SELECT CASE WHEN COUNT(*)=0 THEN NULL WHEN COUNT(DISTINCT r.operator_id)=1
        THEN MIN(r.operator_id) ELSE 0 END FROM keuangan_request r WHERE $match),$fallback)";
}
function savings_operator_where(array $operators,string $owner):string {
    if(filter_is_all($operators))return '';
    $keys=[];foreach($operators as $id){
        if(is_string($id)&&preg_match('/^legacy:[123]:(?:[a-f0-9]{2})*$/D',$id)){$keys[]=$id;continue;}
        if($id!=='unknown'&&!preg_match('/^[1-9][0-9]*$/D',(string)$id))throw new InvalidArgumentException('Operator tidak valid.');
        $keys[]=$id==='unknown'?'0':(string)$id;
    }
    return $keys?filter_sql_values($keys,$owner):' AND 0=1';
}
function savings_operator_options(mysqli $db,bool $showUsername=true,bool $includeHistory=true):array {
    $options=[];$scope=(int)($GLOBALS['app_unit_id']??unit_active_id());
    static $names=[];$cacheKey=$db->thread_id.':'.$scope;
    if($includeHistory&&!$showUsername&&isset($names[$cacheKey]))return $names[$cacheKey];
    $where=$scope===0?'':" WHERE unit_id=$scope OR role IN ('super_admin','admin','kasir')";
    foreach($db->query('SELECT id,nama,username FROM admin'.$where)->fetch_all(MYSQLI_ASSOC) as $a)$options[(string)$a['id']]=$a['nama'].($showUsername&&$a['username']?' (@'.$a['username'].')':'');
    if (!$includeHistory) {
        natcasesort($options);
        return $options+['unknown'=>'Tidak tercatat'];
    }
    foreach(['transaksi_m'=>'masuk','transaksi_k'=>'keluar'] as $table=>$kind){
        $owner=savings_operator_owner_sql('t.unit_id',"'$kind'",'t.id','t.user_id');
        foreach($db->query("SELECT DISTINCT ($owner) owner_id FROM $table t")->fetch_all(MYSQLI_ASSOC) as $r)if((int)$r['owner_id']>0)$options[(string)$r['owner_id']]??='Operator #'.$r['owner_id'];
    }
    if((int)$db->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tabungan_aktivitas'")->fetch_row()[0]===1){
        foreach($db->query("SELECT actor_id,actor_name,actor_username FROM tabungan_aktivitas WHERE action IN ('created','baseline') AND actor_id>0 ORDER BY occurred_at,id")->fetch_all(MYSQLI_ASSOC) as $r){
            $key=(string)$r['actor_id'];if(!isset($options[$key])||str_starts_with($options[$key],'Operator #'))$options[$key]=($r['actor_name']?:'Operator #'.$key).($showUsername&&$r['actor_username']?' (@'.$r['actor_username'].')':'');
        }
        $user="JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.user_id'))";
        $owner=savings_operator_owner_sql('a.unit_id','a.jenis','a.transaction_id',$user);
        foreach($db->query("SELECT DISTINCT ($owner) owner_id FROM tabungan_aktivitas a WHERE a.action='deleted'")->fetch_all(MYSQLI_ASSOC) as $r)if((int)$r['owner_id']>0)$options[(string)$r['owner_id']]??='Operator #'.$r['owner_id'];
    }
    $parts=[];
    if(lful_read_ready($db)||lop_ready($db)){
        $completed=hp_completed_batch_predicate($db,'j');
        if(lful_read_ready($db))$parts[]="SELECT j.unit_id,HEX(COALESCE(j.source_operator,'')) code
            FROM legacy_full_journals j WHERE $completed GROUP BY j.unit_id,code";
        if(lop_ready($db))$parts[]="SELECT j.unit_id,HEX(COALESCE(j.source_operator,'')) code
            FROM legacy_op_journals j WHERE $completed AND j.origin='legacy' GROUP BY j.unit_id,code";
    }
    if($parts)foreach(lf_rows($db,hp_operator_sql($db,implode(' UNION ALL ',$parts))) as $row){
        $name=hex2bin($row['code']);
        $unit=(int)$row['unit_id'];
        $options[lful_operator_key($unit,$name)]='Legacy · '.unit_label($unit).' · '.($name?:'Tidak tercatat');
    }
    natcasesort($options);$options['unknown']='Tidak tercatat';if(!$showUsername)$names[$cacheKey]=$options;return $options;
}
