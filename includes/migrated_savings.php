<?php
require_once __DIR__.'/migrated_history.php';
require_once __DIR__.'/pagination.php';

/** Cached balances plus original ledgers; no balance is recomputed or written here. */

/** The history screen and exports share owner IDs, unit scoping and predicates. */
function mh_savings_read_query(mysqli $db,array $input,array $classFilter,array $operators,string $start,string $end,bool $keysOnly=false,bool $operatorDetails=true): array {
    $q=is_string($input['nis']??'')?trim($input['nis']??''):'';
    if($keysOnly&&$q===''&&(int)($input['owner_id']??0)<=0&&(int)($input['student_id']??0)<=0&&filter_is_all($classFilter['values'])&&filter_is_all($operators)){
        $parts=["SELECT t.id,'masuk' jenis,t.TANGGAL,t.MASUK nominal,0 keluar FROM transaksi_m t",
            "SELECT t.id,'keluar',t.TANGGAL,0,t.KELUAR FROM transaksi_k t"];
        if(lful_read_ready($db))$parts[]="SELECT -j.id,IF(j.incoming>0,'masuk','keluar'),j.source_date,j.incoming,j.outgoing FROM legacy_full_journals j JOIN siswa s ON s.id=j.student_id AND s.unit_id=j.unit_id JOIN legacy_full_batches b ON b.id=j.batch_id AND b.unit_id=j.unit_id WHERE b.state='completed'";
        if(lop_ready($db))$parts[]="SELECT -(1000000000+CAST(j.id AS SIGNED)),IF(j.incoming>0,'masuk','keluar'),j.source_date,IF(j.origin='adjustment',0,j.incoming),IF(j.origin='adjustment',0,j.outgoing) FROM legacy_op_journals j JOIN legacy_op_owners o ON o.id=j.owner_id AND o.unit_id=j.unit_id JOIN legacy_full_batches b ON b.id=j.batch_id AND b.unit_id=j.unit_id WHERE b.state='completed' AND j.cancelled=0";
        $source=hp_sql($db,'('.implode(' UNION ALL ',$parts).')');
    }else $source=mh_savings_source($db,(!$keysOnly&&$operatorDetails)||!filter_is_all($operators));
    $where=' WHERE 1=1';$args=[];
    if(($input['all_periods']??'')!=='1'){$where.=' AND t.TANGGAL>=? AND t.TANGGAL<?';$args=[$start,$end];}
    if($q!==''){
        $where.=" AND (t.NO_INDUK=? OR t.NO_induk_diknas=? OR t.NAMA LIKE ? ESCAPE '!')";
        array_push($args,$q,$q,mh_savings_search_pattern($q));
    }
    foreach(['owner_id'=>'legacy_owner_id','student_id'=>'student_id'] as $key=>$col)if((int)($input[$key]??0)>0){$where.=" AND t.$col=?";$args[]=(int)$input[$key];}
    $where.=filter_sql_values($classFilter['values'],'t.current_class_id');
    $where.=filter_sql_values(array_map(static fn($v)=>$v==='unknown'?'0':$v,$operators),'t.operator_key');
    $columns=$keysOnly?'t.id,t.jenis,t.TANGGAL,t.nominal,t.keluar':'t.*';
    return ['sql'=>"SELECT $columns FROM $source t $where",'args'=>$args];
}

function mh_savings_search_pattern(string $q):string {
    return '%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
}

function mh_savings_archive_query(mysqli $db,array $input,array $classFilter,array $operators,string $start,string $end): array {
    require_once __DIR__.'/savings_authorization.php';
    $allPeriods=($input['all_periods']??'')==='1';
    $student=max(0,(int)($input['student_id']??0));$owner=max(0,(int)($input['owner_id']??0));
    $q=is_string($input['nis']??null)?trim($input['nis']):'';
    $parts=[];$params=[];
    if(!$owner&&savings_authorization_ready($db)){
        $nis="JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.NO_INDUK'))";
        $date="JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.TANGGAL'))";
        $name="JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.NAMA'))";
        $operator=savings_operator_owner_sql('a.unit_id','a.jenis','a.transaction_id',"JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.user_id'))");
        $where='';$args=[];
        if(!$allPeriods){$where.=" AND $date>=? AND $date<?";$args=[$start,$end];}
        if($q!==''){
            $where.=" AND ($nis=? OR JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.NO_induk_diknas'))=? OR $name LIKE ? ESCAPE '!')";
            array_push($args,$q,$q,mh_savings_search_pattern($q));
        }
        if($student){$where.=" AND EXISTS(SELECT 1 FROM siswa s WHERE s.id=? AND s.unit_id=a.unit_id AND s.NO_INDUK=$nis)";$args[]=$student;}
        $where.=savings_operator_where($operators,$operator).history_class_archive_where($classFilter,'a.unit_id',$nis);
        $parts[]="SELECT a.transaction_id id,a.jenis,a.occurred_at archived_at,
            CAST(JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.MASUK')) AS DECIMAL(15,2)) nominal,
            CAST(JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.KELUAR')) AS DECIMAL(15,2)) keluar
            FROM tabungan_aktivitas a WHERE a.action='deleted' AND JSON_TYPE(JSON_EXTRACT(a.before_snapshot,'$.transaction'))='OBJECT'$where";
        array_push($params,...$args);
    }
    if(!$student&&lop_ready($db)){
        $source=mh_savings_account_source(!filter_is_all($operators),true);
        $where=' WHERE tx.student_id IS NULL';$args=[];
        if(!$allPeriods){$where.=' AND tx.TANGGAL>=? AND tx.TANGGAL<?';$args=[$start,$end];}
        if($q!==''){$where.=" AND (tx.NO_INDUK=? OR tx.NAMA LIKE ? ESCAPE '!')";array_push($args,$q,mh_savings_search_pattern($q));}
        if($owner){$where.=' AND tx.legacy_owner_id=?';$args[]=$owner;}
        $where.=filter_sql_values($classFilter['values'],'tx.current_class_id').savings_operator_where($operators,'tx.operator_key');
        $parts[]="SELECT tx.id,tx.jenis,
                (SELECT MAX(a.created_at) FROM legacy_op_audit a WHERE a.unit_id=tx.unit_id AND a.entity_type='journal'
                 AND a.entity_id=-1000000000-tx.id AND JSON_EXTRACT(a.after_data,'$.cancelled')=1) archived_at,tx.nominal,tx.keluar
            FROM ($source) tx $where";
        array_push($params,...$args);
    }
    return ['sql'=>$parts?hp_sql($db,implode(' UNION ALL ',$parts)):"SELECT 0 id,'' jenis,NULL archived_at,0 nominal,0 keluar WHERE FALSE",'args'=>$params];
}

function mh_savings_archived_rows(mysqli $db,array $input,array $classFilter,array $operators,string $start,string $end): array {
    $query=mh_savings_archive_query($db,$input,$classFilter,$operators,$start,$end);
    $keys=lf_rows($db,"SELECT * FROM ({$query['sql']}) a ORDER BY archived_at DESC,id DESC,jenis DESC",$query['args']);
    return mh_savings_hydrate_archive($db,$keys);
}

function mh_savings_hydrate_archive(mysqli $db,array $keys):array {
    $native=['masuk'=>[],'keluar'=>[]];$legacy=[];$byKey=[];
    foreach($keys as $key){
        $id=(int)$key['id'];
        if($id>0)$native[$key['jenis']][]=$id;
        elseif($id<-1000000000)$legacy[]=-1000000000-$id;
    }
    $match=[];
    foreach($native as $kind=>$ids)if($ids)$match[]="(a.jenis='$kind' AND a.transaction_id IN (".implode(',',$ids).'))';
    if($match)foreach(hp_rows($db,"SELECT a.before_snapshot,s.id student_id FROM tabungan_aktivitas a
        LEFT JOIN siswa s ON s.unit_id=a.unit_id
            AND s.NO_INDUK=JSON_UNQUOTE(JSON_EXTRACT(a.before_snapshot,'$.transaction.NO_INDUK'))
        WHERE a.action='deleted' AND (".implode(' OR ',$match).') ORDER BY a.id DESC') as $archive){
        $row=json_decode($archive['before_snapshot'],true)['transaction']??null;
        if($row)$byKey[$row['jenis'].'|'.$row['id']]??=$row+['nominal'=>$row['MASUK'],'keluar'=>$row['KELUAR'],'deleted'=>true,'student_id'=>$archive['student_id']];
    }
    if($legacy){
        $source=mh_savings_account_source(true,true).' AND j.id IN ('.implode(',',$legacy).')';
        foreach(hp_rows($db,"SELECT tx.*,1 deleted,mk.jenis rombel_jenis,mk.nama_custom rombel_nama,mk.tingkat,mk.kode_rombel,mk.is_placeholder
            FROM ($source) tx LEFT JOIN master_kelas mk ON mk.id=tx.current_class_id AND mk.unit_id=tx.unit_id") as $row){
            $byKey[$row['jenis'].'|'.$row['id']]=$row;
        }
    }
    $rows=[];
    foreach($keys as $key){
        $row=$byKey[$key['jenis'].'|'.$key['id']]??null;
        if(!$row)continue;
        $row['kelas_label']=class_label($row);
        $rows[]=$row+['archived_at'=>$key['archived_at']];
    }
    return savings_enrich_rows($db,$rows);
}

function mh_savings_history_page(mysqli $db,array $query,int $requested,int $size,string $kind,int $id,bool $archive):array {
    $source='('.$query['sql'].')';
    $args=$query['args'];
    $sort=$archive?'archived_at':'TANGGAL';
    $tieOrder=$archive?'id DESC,jenis DESC':'jenis,id DESC';
    $summary=lf_one($db,"SELECT COUNT(*) total,COALESCE(SUM(nominal),0) total_masuk,
        COALESCE(SUM(keluar),0) total_keluar FROM $source h",$args);
    $total=(int)$summary['total'];$pages=total_pages($total,$size);$page=min($requested,$pages);
    $read=static function(int $page)use($db,$source,$args,$sort,$tieOrder,$size):array{
        $offset=($page-1)*$size;
        return lf_rows($db,"SELECT * FROM $source h ORDER BY $sort DESC,$tieOrder LIMIT $size OFFSET $offset",$args);
    };
    $keys=$total?$read($page):[];
    if($total&&$id&&!array_filter($keys,static fn($row)=>(int)$row['id']===$id&&$row['jenis']===$kind)){
        $target=lf_one($db,"SELECT $sort FROM $source h WHERE id=? AND jenis=?",array_merge($args,[$id,$kind]));
        if($target){
            $tie=$archive?'id>? OR (id=? AND jenis>?)':'jenis<? OR (jenis=? AND id>?)';
            $tieArgs=$archive?[$id,$id,$kind]:[$kind,$kind,$id];
            $date=$target[$sort];
            $rank=lf_one($db,"SELECT COUNT(*) n FROM $source h WHERE $sort>? OR
                ($sort<=>? AND ($tie)) OR (? IS NULL AND $sort IS NOT NULL)",
                array_merge($args,[$date,$date],$tieArgs,[$date]));
            $page=intdiv((int)$rank['n'],$size)+1;
            $keys=$read($page);
        }
    }
    $rows=[];
    if($archive){
        $rows=mh_savings_hydrate_archive($db,$keys);
    }elseif($keys){
        $details=mh_savings_source($db,true,pageKeys:$keys);
        $rows=lf_rows($db,"SELECT * FROM $details h ORDER BY TANGGAL DESC,jenis,id DESC");
        foreach($rows as &$row)$row['kelas_label']=class_label($row);
        unset($row);
        $rows=savings_enrich_rows($db,$rows);
    }
    $offset=($page-1)*$size;
    return compact('rows','summary','page','pages','offset','total');
}

function mh_account_source(mysqli $db,bool $activity=true,bool $classDetails=true): string {
    $students=mh_students_source($db);
    $student="SELECT s.id student_id,0 legacy_owner_id,'' batch_id,s.unit_id,s.NO_INDUK,s.NO_induk_diknas,s.NAMA,s.KELAS,s.master_kelas_id,COALESCE(t.SALDO,0) SALDO,'student' owner_type FROM $students s LEFT JOIN tabungan t ON t.NO_INDUK=s.NO_INDUK AND t.unit_id=s.unit_id WHERE s.legacy_pending=0";
    if(lop_ready($db))$student.=" UNION ALL SELECT 0,o.id,o.batch_id,o.unit_id,o.source_identity,'',o.name,o.source_class,g.master_kelas_id,a.balance,'account' FROM legacy_op_owners o JOIN legacy_op_accounts a ON a.owner_id=o.id AND a.unit_id=o.unit_id LEFT JOIN legacy_op_groups g ON g.id=o.group_id AND g.unit_id=o.unit_id JOIN legacy_full_batches b ON b.id=o.batch_id AND b.unit_id=o.unit_id WHERE o.student_id IS NULL AND o.state='ready' AND b.state='completed'";
    if(!$activity)return hp_sql($db,$classDetails
        ? "(SELECT a.*,mk.jenis rombel_jenis,mk.nama_custom rombel_nama,mk.tingkat,mk.kode_rombel,mk.is_placeholder FROM ($student) a LEFT JOIN master_kelas mk ON mk.id=a.master_kelas_id AND mk.unit_id=a.unit_id)"
        : "($student)");
    $journal=mh_savings_source($db);
    // Student journals use the immutable student ID; source identity strings never join owners.
    $key="IF(student_id IS NOT NULL,CONCAT('s:',student_id),CONCAT('o:',legacy_owner_id))";
    return "(SELECT a.*,mk.jenis rombel_jenis,mk.nama_custom rombel_nama,mk.tingkat,mk.kode_rombel,mk.is_placeholder,j.last_activity,COALESCE(j.journal_count,0) journal_count FROM ($student) a LEFT JOIN master_kelas mk ON mk.id=a.master_kelas_id AND mk.unit_id=a.unit_id LEFT JOIN (SELECT unit_id,$key owner_key,MAX(TANGGAL) last_activity,COUNT(*) journal_count FROM $journal t WHERE origin<>'adjustment' GROUP BY unit_id,owner_key) j ON j.unit_id=a.unit_id AND j.owner_key=IF(a.student_id>0,CONCAT('s:',a.student_id),CONCAT('o:',a.legacy_owner_id)))";
}
/** Enrich only a bounded account page, without operator or class display joins. */
function mh_account_activity_many(mysqli $db,array $rows): array {
    if(!$rows)return [];$studentIds=[];$ownerIds=[];$parts=[];
    foreach($rows as $r){if($r['student_id'])$studentIds[]=(int)$r['student_id'];else $ownerIds[]=(int)$r['legacy_owner_id'];}
    if($studentIds){$ids=implode(',',array_unique($studentIds));
        foreach(['transaksi_m','transaksi_k'] as $table)$parts[]="SELECT s.unit_id,CONCAT('s:',s.id) owner_key,MAX(t.TANGGAL) last_activity,COUNT(*) journal_count FROM $table t JOIN siswa s ON s.NO_INDUK=t.NO_INDUK AND s.unit_id=t.unit_id WHERE s.id IN ($ids) GROUP BY s.unit_id,s.id";
        if(lful_read_ready($db))$parts[]="SELECT j.unit_id,CONCAT('s:',j.student_id) owner_key,MAX(j.source_date) last_activity,COUNT(*) journal_count FROM legacy_full_journals j JOIN legacy_full_batches b ON b.id=j.batch_id AND b.unit_id=j.unit_id WHERE j.student_id IN ($ids) AND b.state='completed' GROUP BY j.unit_id,j.student_id";
    }
    if(lop_ready($db)){
        $filters=[];if($studentIds)$filters[]='o.student_id IN ('.implode(',',array_unique($studentIds)).')';if($ownerIds)$filters[]='o.id IN ('.implode(',',array_unique($ownerIds)).')';
        $selectedOwners=array_column(hp_rows($db,'SELECT o.id FROM legacy_op_owners o WHERE '.implode(' OR ',$filters)),'id');
        if($selectedOwners){
            $selectedOwners=implode(',',array_map('intval',$selectedOwners));
            $parts[]="SELECT j.unit_id,IF(o.student_id IS NULL,CONCAT('o:',o.id),CONCAT('s:',o.student_id)) owner_key,MAX(j.source_date) last_activity,COUNT(*) journal_count FROM legacy_op_journals j JOIN legacy_op_owners o ON o.id=j.owner_id AND o.unit_id=j.unit_id JOIN legacy_full_batches b ON b.id=j.batch_id AND b.unit_id=j.unit_id WHERE j.owner_id IN ($selectedOwners) AND j.cancelled=0 AND j.origin<>'adjustment' AND b.state='completed' GROUP BY j.unit_id,owner_key";
        }
    }
    $activity=[];if($parts)foreach(hp_rows($db,'SELECT unit_id,owner_key,MAX(last_activity) last_activity,SUM(journal_count) journal_count FROM ('.implode(' UNION ALL ',$parts).') a GROUP BY unit_id,owner_key') as $j)$activity[$j['unit_id'].'|'.$j['owner_key']]=$j;
    foreach($rows as &$r){$j=$activity[$r['unit_id'].'|'.($r['student_id']?'s:'.$r['student_id']:'o:'.$r['legacy_owner_id'])]??[];$r['last_activity']=$j['last_activity']??null;$r['journal_count']=(int)($j['journal_count']??0);}unset($r);return $rows;
}

function mh_account_page(mysqli $db,array $input): array {
    $source=mh_account_source($db,false,false);$q=is_string($input['saldo_q']??'')?mb_substr(trim($input['saldo_q']??''),0,100):'';
    $where=' WHERE 1=1';$args=[];
    if($q!==''){$where.=" AND (a.NAMA LIKE ? ESCAPE '!' OR a.NO_INDUK LIKE ? ESCAPE '!' OR a.NO_induk_diknas LIKE ? ESCAPE '!')";$args=array_fill(0,3,mh_savings_search_pattern($q));}
    $statusInput=$input['saldo_status']??'all';if(is_array($statusInput))$statusInput=count($statusInput)===1?reset($statusInput):'all';
    $status=mh_choice(['saldo_status'=>$statusInput],'saldo_status',['all','positive','zero'],'all');
    if($status==='positive')$where.=' AND a.SALDO>0';elseif($status==='zero')$where.=' AND a.SALDO=0';
    $class=filter_var($input['saldo_class']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]])?:0;
    if($class){$where.=' AND a.master_kelas_id=?';$args[]=$class;}
    $summary=lf_one($db,"SELECT COUNT(*) n,COALESCE(SUM(SALDO),0) balance FROM $source a $where",$args);
    $requested=filter_var($input['saldo_page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1;
    $total=(int)$summary['n'];$size=25;$pages=total_pages($total,$size);$page=min($requested,$pages);$offset=($page-1)*$size;
    $order='a.NAMA,a.unit_id,a.student_id,a.legacy_owner_id';
    $slice="SELECT a.* FROM $source a $where ORDER BY $order LIMIT $size OFFSET $offset";
    $rows=$total?hp_rows($db,"SELECT a.*,mk.jenis rombel_jenis,mk.nama_custom rombel_nama,mk.tingkat,mk.kode_rombel,mk.is_placeholder
        FROM ($slice) a LEFT JOIN master_kelas mk ON mk.id=a.master_kelas_id AND mk.unit_id=a.unit_id ORDER BY $order",$args):[];
    $rows=mh_account_activity_many($db,$rows);
    return compact('rows','total','page','pages','offset','q','status','class','summary');
}
function mh_account_recap(mysqli $db,array $input): void {
    $p=mh_account_page($db,$input);$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $classes=class_all($db,false);$context=array_intersect_key($input,array_flip(['nis','student_id','owner_id','view','tanggal_awal','tanggal_akhir','operator','rombel','all_periods','per_page','page','id','jenis','back_context']));
    ?><section class="main-card savings-recap-card" id="account-recap"><header class="savings-recap-head"><div><span class="section-kicker">REKAP TABUNGAN</span><h3 class="card-title">Siswa &amp; Pemilik Rekening</h3><p><?= number_format($p['total'],0,',','.') ?> pemilik sesuai filter. Saldo peralihan tidak dihitung sebagai setoran.</p></div><div class="savings-recap-total"><span>Total saldo sesuai filter</span><strong><?= savings_money($p['summary']['balance']) ?></strong></div></header>
    <form method="get" class="mh-recap-filter">
    <?php foreach($context as $key=>$value)foreach(is_array($value)?$value:[$value] as $v): ?><input type="hidden" name="<?= $e($key).(is_array($value)?'[]':'') ?>" value="<?= $e($v) ?>"><?php endforeach; ?>
    <label>Nama / identitas<input class="field-input" name="saldo_q" value="<?= $e($p['q']) ?>" maxlength="100"></label><label>Kelas / kelompok<select class="field-input field-select" name="saldo_class"><option value="0">Semua kelas</option><?php foreach($classes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $p['class']===(int)$c['id']?'selected':'' ?>><?= $e((unit_all_readonly()?unit_label((int)$c['unit_id']).' · ':'').class_label($c)) ?></option><?php endforeach; ?></select></label><label>Saldo<select class="field-input field-select" name="saldo_status"><?php foreach(['all'=>'Semua saldo','positive'=>'Ada saldo','zero'=>'Saldo nol'] as $v=>$label): ?><option value="<?= $v ?>" <?= $p['status']===$v?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label><button class="btn btn-primary">Cari Rekening</button></form>
    <div class="table-container"><table class="payment-table responsive-table"><thead><tr><th>Pemilik</th><th>Kelas / kelompok</th><th>Saldo</th><th>Aktivitas terakhir</th><th>Tindakan</th></tr></thead><tbody>
    <?php foreach($p['rows'] as $r):$link='riwayat.php?'.http_build_query(['all_periods'=>'1']+($r['student_id']?['student_id'=>$r['student_id']]:['owner_id'=>$r['legacy_owner_id']])); ?><tr><td data-label="Pemilik"><strong><?= $e($r['NAMA']) ?></strong><small class="mh-block"><?= $e($r['NO_INDUK']) ?> · <?= $r['owner_type']==='student'?'Siswa':'Rekening non-siswa' ?></small><?= unit_record_badge($r) ?></td><td data-label="Kelompok"><?= $e(class_label($r)) ?></td><td data-label="Saldo"><?= savings_money($r['SALDO']) ?></td><td data-label="Aktivitas terakhir"><?= $r['last_activity']?$e(spp_date_label($r['last_activity'])):'Belum ada transaksi' ?><small class="mh-block"><?= (int)$r['journal_count'] ?> jurnal</small></td><td data-label="Tindakan"><a class="btn btn-ghost btn-sm" href="<?= $e($link) ?>">Riwayat</a><a class="btn btn-ghost btn-sm" href="cetak_buku.php?<?= $e(http_build_query($r['student_id']?['nis'=>$r['NO_INDUK'],'student_id'=>$r['student_id']]:['owner_id'=>$r['legacy_owner_id']])) ?>">Buku Tabungan</a></td></tr><?php endforeach; ?>
    <?php if(!$p['rows']): ?><tr><td colspan="5">Tidak ada rekening sesuai filter. Ubah nama, kelas, atau status saldo.</td></tr><?php endif; ?></tbody></table></div>
    <?php render_pagination('riwayat.php',$context+['saldo_q'=>$p['q'],'saldo_status'=>$p['status'],'saldo_class'=>$p['class']],$p['page'],$p['pages'],$p['total'],25,'pemilik','saldo_page'); ?></section><?php
}
