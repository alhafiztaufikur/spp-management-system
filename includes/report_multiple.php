<?php
require_once __DIR__.'/filter_choices.php';
function report_multiple_normalize(mysqli $db,array &$source,?array $catalog=null):array{
    $classes=[];$bounds=($GLOBALS['app_unit_id']??1)===0?[1,12]:report_query_level_bounds();foreach(range(...$bounds) as $level)$classes['tingkat:'.$level]='Tingkat '.$level;
    $usePsbDefault = ($source['template'] ?? '') === 'psb' && !array_key_exists('kelas', $source);
    $psbClasses = [];
    foreach ($catalog['classes'] ?? report_classes($db) as $class) {
        $key = 'rombel:'.$class['id'];
        $classes[$key] = $class['label'];
        if ($usePsbDefault && class_kind($class) === 'psb') $psbClasses[] = $key;
    }
    if ($psbClasses) $source['kelas'] = $psbClasses;
    $years=array_column($catalog['years']??report_years($db),'label','label');
    $operatorPicker=in_array($source['template']??'',['penerimaan','tabungan-siswa','setoran','kas-tabungan'],true)||isset($source['operator']);
    $operators=$catalog['operators']??($operatorPicker?(($source['template']??'')==='tabungan-siswa'?savings_operator_options($db,false):array_column(report_operator_options($db),'nama','id')):[]);
    $categoryPicker=in_array($source['template']??'',['status','per-item','penerimaan'],true)||isset($source['kategori']);
    $spec=[
        'kategori'=>[$categoryPicker?($catalog['categories']??report_categories($db)):['spp'=>'SPP'],($source['template']??'')==='penerimaan'?'semua':'spp','semua'],
        'kelas'=>[$classes,'',''], 'tahun_ajaran'=>[$years,du_current_academic_year(),array_key_first($years)??du_current_academic_year()],
        'bulan_awal'=>[report_status_months(),date('m'),date('m')],
        'status'=>[array_fill_keys(['tidak_ditagihkan','belum_bayar','cicilan','lunas','covered_psb','rekonsiliasi','ada_pembayaran','tunggakan','dibatalkan'],''),'',''],
        'siswa_status'=>[['active'=>'Aktif','archived'=>'Arsip/Lulus'],($source['template']??'')==='riwayat-tagihan'?'all':'active','all'],
        'metode'=>[['Tunai'=>'Tunai','VA'=>'VA','Qris'=>'QRIS','Legacy'=>'Histori Legacy'],'',''], 'mutasi'=>[['masuk'=>'Masuk','keluar'=>'Keluar'],'',''],
        'saldo_status'=>[['ada_saldo'=>'Ada Saldo','saldo_nol'=>'Saldo Nol'],'',''], 'operator'=>[$operators,'',''],
        'komponen_tagihan'=>[$catalog['billingCategories']??report_billing_categories($db),'',''],
    ];$multi=[];
    foreach($spec as $key=>[$options,$default,$all]){
        // Range boundary months are scalar; only Status has a month selection filter.
        if($key==='bulan_awal'&&($source['template']??'')!=='status')continue;
        $values=filter_register($key,$source[$key]??null,$options,$default,$all);
        if(is_array($source[$key]??null)||($source[$key]??null)==='*'){$multi[$key]=$values;$source[$key]=filter_scalar($values,$all);}
    }
    return $multi;
}
function report_multiple_values(array $filters,string $name):array{return $filters['_multi'][$name]??[(string)($filters[$name]??'')];}
function report_multi_operator_sql(array $filters,string $expression):string{
    $values=$filters['_multi']['operator']??['*'];if(filter_is_all($values))return '';
    return ' AND EXISTS (SELECT 1 FROM admin mop WHERE ('.report_sql_ci_eq('CAST(mop.id AS CHAR)','CAST('.$expression.' AS CHAR)').' OR '.report_sql_ci_eq('mop.username','CAST('.$expression.' AS CHAR)').' OR '.report_sql_ci_eq('mop.nama','CAST('.$expression.' AS CHAR)').')'.filter_sql_values($values,'mop.id').')';
}
function report_multiple_sections(mysqli $db,string $template,array $filters):?array{
    // Receipts already have one column per selected component. Expanding an
    // all-category checkbox into one full database read per component is redundant.
    if($template==='penerimaan')return null;
    if(!empty($filters['_multiple_leaf'])||!array_intersect(['kategori','tahun_ajaran','bulan_awal'],array_keys($filters['_multi']??[])))return null;
    if(!in_array($template,['status','per-item','penerimaan','spp-tahunan'],true))return null;
    $categories=in_array($template,['status','per-item','penerimaan'],true)?report_multiple_values($filters,'kategori'):['spp'];
    if(filter_is_all($categories)||$categories===['semua']){$categories=array_keys(report_categories($db));if($template==='penerimaan')$categories[]='potongan';}
    $years=report_multiple_values($filters,'tahun_ajaran');if(filter_is_all($years))$years=array_column(report_years($db),'label');
    $selectedMonths=report_multiple_values($filters,'bulan_awal');
    $academicMonths=array_map('strval',array_keys(report_status_months()));
    $months=filter_is_all($selectedMonths)?$academicMonths:array_values(array_intersect($academicMonths,$selectedMonths));
    $parts=[];
    foreach($categories as $category){
        $yearBased=$template!=='penerimaan'&&($template==='spp-tahunan'||($template==='status'&&in_array($category,['spp','komite'],true))||report_item_is_annual_category($category));
        foreach($yearBased?$years:[''] as $year)foreach($template==='status'&&in_array($category,['spp','komite'],true)?$months:[''] as $month){
            $leaf=$filters;$leaf['_multiple_leaf']=true;$leaf['kategori']=$category;if($year!=='')$leaf['tahun_ajaran']=$year;if($month!=='')$leaf['bulan_awal']=$month;
            unset($leaf['_multi']['kategori'],$leaf['_multi']['tahun_ajaran'],$leaf['_multi']['bulan_awal']);
            $part=report_build($db,$template,$leaf);$part['section_title']=($category==='potongan'?'Potongan SPP':(report_categories($db)[$category]??$part['title'])).($year!==''?' — '.$year:'');
            if($month!==''&&$year!==''){
                [$monthCode,$calendarYear]=report_period_from_academic($year,$month);
                $part['section_title'].=' · '.report_months()[$monthCode].' '.$calendarYear;
            }
            if($template==='per-item'&&report_item_is_monthly_category($category)){
                $matrixYears=array_values(array_unique(array_column($part['rows'],'tahun_ajaran')));sort($matrixYears);
                if(count($matrixYears)>1){foreach($matrixYears as $matrixYear){$sub=$part;$sub['section_title'].=' | '.$matrixYear;$sub['rows']=array_values(array_filter($part['rows'],static fn($r)=>$r['tahun_ajaran']===$matrixYear));$parts[]=$sub;}continue;}
            }
            $parts[]=$part;
        }
    }
    if(count($parts)===1)return $parts[0];
    $report=['title'=>report_registry()[$template]['label'],'subtitle'=>'Beberapa pilihan · '.count($parts).' bagian laporan','columns'=>[],'rows'=>[],'sections'=>$parts];$keys=[];
    foreach($parts as $index=>$part){foreach($part['columns'] as $column)if(!isset($keys[$column[0]])){$keys[$column[0]]=true;$report['columns'][]=$column;}
        foreach($part['rows'] as $row){$row['_section']=$index;$report['rows'][]=$row;}}
    $identities=[];foreach($report['rows'] as $row)$identities[unit_student_key($row)]=true;$report['student_count']=count($identities);
    return report_evidence_notes($report,$template,$filters);
}
function report_multiple_query(array $filters):array{
    $query=$filters;unset($query['_multi'],$query['_multiple_leaf'],$query['_template'],$query['include_undated']);foreach($filters['_multi']??[] as $key=>$values)$query[$key]=$values;return $query;
}
function report_section_html(array $section,int $start=0):string{
    require_once __DIR__.'/global_report_ui.php';
    ob_start(); ?>
    <section class="report-multiple-section"><header class="report-section-heading"><h3><?= report_e($section['section_title']??$section['title']) ?></h3><p><?= report_e($section['subtitle']) ?></p></header>
    <div class="table-container report-standard-scroll report-template-table-wrap"><table class="payment-table data report-template-table"><thead><tr><th class="report-col-no" scope="col">No</th><?php foreach($section['columns'] as $column): ?><th class="<?= global_report_column_class($column) ?>" scope="col"><?= report_e($column[1]) ?></th><?php endforeach; ?></tr></thead>
    <tbody><?php if(!$section['rows']): ?><tr><td colspan="<?= count($section['columns'])+1 ?>">Tidak ada data sesuai filter.</td></tr><?php endif; ?>
    <?php foreach($section['rows'] as $index=>$row): ?><tr><td class="report-col-no"><?= $start+$index+1 ?></td><?php foreach($section['columns'] as $column): $key=$column[0];$value=$row[$key]??'';$type=$column[2]??'text'; ?><td class="<?= global_report_column_class($column).(in_array($type,['money','money_optional'],true)?' money':'').(is_numeric($value)&&(float)$value<0?' report-negative negative':'') ?>"><?= global_report_cell($value,$type,$row,$key) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
    <div class="report-multiple-subtotals"><?php foreach($section['section_totals']??report_money_totals($section) as $total): ?><span><?= report_e($total['label']) ?><strong><?= report_money($total['value']) ?></strong></span><?php endforeach; ?></div></section>
    <?php return ob_get_clean();
}
