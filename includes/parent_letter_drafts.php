<?php
require_once __DIR__.'/report_letters.php';
require_once __DIR__.'/parent_letter_principals.php';

const PARENT_LETTER_PREVIEW_SIZE=20;

function parent_letter_preview_page(int $recipients,mixed $requestedPage): array
{
    $pages=max(1,(int)ceil($recipients/PARENT_LETTER_PREVIEW_SIZE));
    $page=min($pages,max(1,(int)filter_var($requestedPage,FILTER_VALIDATE_INT)));
    return [$page,$pages,($page-1)*PARENT_LETTER_PREVIEW_SIZE,min($page*PARENT_LETTER_PREVIEW_SIZE,$recipients)];
}

function parent_letter_filters(mysqli $db,array $query,?array $classes=null): array
{
    return report_filters($db,array_intersect_key($query,array_flip(['kelas','q','siswa_status','student_id'])),true,[
        'classes'=>$classes??report_classes($db),
        'years'=>[['label'=>du_current_academic_year()]],
        'billingCategories'=>[],
    ]);
}

function parent_letter_debts(mysqli $db,array $filters,string $today): array
{
    $filters['_debt_current_roster']=true;
    $thread=$db->thread_id;
    $flags=['lb_read_projection','lb_report_compact'];
    $previous=[];
    foreach($flags as $flag){
        $previous[$flag]=$GLOBALS[$flag][$thread]??null;
        $GLOBALS[$flag][$thread]=true;
    }
    try{return report_student_debt_groups($db,$filters,'',[],$today);}
    finally{
        foreach($previous as $flag=>$value){
            if($value===null)unset($GLOBALS[$flag][$thread]);
            else $GLOBALS[$flag][$thread]=$value;
        }
    }
}

function parent_letter_collect(mysqli $db,array $query): array
{
    $mode=(string)($query['mode']??'single');
    if(!in_array($mode,['single','selected','class','all'],true))throw new InvalidArgumentException('Pilihan cetak tidak dikenal.');
    if(isset($query['letter_unit'])&&$query['letter_unit']!==(string)unit_active_id())throw new RuntimeException('Unit aktif berubah. Buka kembali daftar siswa sebelum membuat surat.');
    if($mode!=='class')unset($query['kelas'],$query['q']);
    $filters=parent_letter_filters($db,$query);
    if($mode==='class'&&$filters['kelas']===''&&filter_is_all($filters['_multi']['kelas']??['*']))throw new InvalidArgumentException('Pilih kelas atau rombel terlebih dahulu.');
    $today=report_letter_today();
    if(in_array($mode,['single','selected'],true)){
        $raw=$query['students']??$query['student_key']??$query['nis']??'';
        $submittedSelection=$mode==='selected'&&is_array($raw)&&array_is_list($raw);
        if($submittedSelection){
            foreach($raw as $key)if(!is_string($key)||$key==='')throw new InvalidArgumentException('Pilihan siswa tidak valid.');
            $requested=array_unique($raw);
        }else{
            if(!is_string($raw)||strlen($raw)>30000)throw new InvalidArgumentException('Pilihan siswa tidak valid atau terlalu banyak.');
            $requested=array_values(array_filter(array_map('trim',explode(',',$raw)),static fn($key)=>$key!==''));
            if($mode==='single')$requested=array_slice($requested,0,1);
        }
        if(!$requested)throw new InvalidArgumentException('Pilih siswa terlebih dahulu.');
        $byUnit=[];
        $units=unit_active_id()===0?[1,2,3]:[unit_active_id()];
        $unitKeys=array_map('strval',$units);
        foreach($requested as $key){
            if(str_contains($key,'|')){
                [$unit,$nis]=explode('|',$key,2);
                if($nis!==''&&in_array($unit,$unitKeys,true))$byUnit[(int)$unit][$nis]=true;
            }else foreach($units as $unit)$byUnit[$unit][$key]=true;
        }
        $filters['_debt_recipients']=$byUnit;
        $students=parent_letter_debts($db,$filters,$today);
        $byNis=[];
        foreach($students as $student)$byNis[$student['nis']][]=unit_student_key($student);
        $lookup=[];
        foreach($requested as $key){
            if(str_contains($key,'|')){$lookup[$key]=true;continue;}
            $matches=$byNis[$key]??[];
            if(count($matches)>1)throw new InvalidArgumentException('NIS terdapat di beberapa unit. Pilih siswa melalui daftar surat.');
            if($matches)$lookup[$matches[0]]=true;
        }
        $students=array_values(array_filter($students,static fn($s)=>isset($lookup[unit_student_key($s)])));
        if($submittedSelection&&count($students)!==count($requested))throw new RuntimeException('Pilihan siswa sudah berubah. Perbarui daftar tunggakan lalu pilih kembali siswa.');
    }else{
        $students=parent_letter_debts($db,$filters,$today);
    }
    if(!$students)throw new RuntimeException('Tidak ada tunggakan terbuka untuk pilihan ini. Perbarui daftar surat.');
    return ['students'=>$students,'today'=>$today,'unit'=>unit_active_id(),'signatories'=>plp_snapshots($db,$students,true),'layout_version'=>4];
}

function parent_letter_start_draft(mysqli $db,array $selection): string
{
    $owner=(int)$_SESSION['admin_id'];
    session_write_close();
    $data=parent_letter_collect($db,$selection);
    foreach($data['students'] as &$student){
        $student['debt']=report_parent_letter_debt_values($student,$data['layout_version']);
        unset($student['items']);
    }
    unset($student);
    session_start();
    if($owner!==(int)($_SESSION['admin_id']??0)||$data['unit']!==unit_active_id())throw new RuntimeException('Sesi atau unit aktif berubah. Susun ulang surat dari daftar siswa.');
    $token=parent_letter_draft_create($data);
    session_write_close();
    return $token;
}

function parent_letter_draft_create(array $data): string
{
    foreach($_SESSION['parent_letter_drafts']??[] as $key=>$draft)if(($draft['expires']??0)<time())unset($_SESSION['parent_letter_drafts'][$key]);
    if(count($_SESSION['parent_letter_drafts']??[])>=20)throw new RuntimeException('Terlalu banyak draf terbuka. Tunggu draf lama kedaluwarsa atau masuk ulang.');
    $token=bin2hex(random_bytes(24));
    $_SESSION['parent_letter_drafts'][$token]=$data+['owner'=>(int)$_SESSION['admin_id'],'expires'=>time()+7200,'messages'=>[]];
    return $token;
}

function parent_letter_draft_read(string $token): array
{
    $draft=$_SESSION['parent_letter_drafts'][$token]??null;
    if(!$draft || $draft['expires']<time() || $draft['owner']!==(int)$_SESSION['admin_id'])throw new RuntimeException('Draf surat sudah kedaluwarsa atau tidak ditemukan. Susun ulang surat dari daftar siswa.');
    if($draft['unit']!==unit_active_id())throw new RuntimeException('Unit aktif berbeda dari unit draf. Kembali ke unit saat draf dibuat.');
    return $draft;
}

function parent_letter_draft_recipient_keys(array $draft): array
{
    return array_fill_keys(array_map('unit_student_key',$draft['students']),true);
}

function parent_letter_draft_update(string $token,array $messages): array
{
    $draft=parent_letter_draft_read($token);$allowed=parent_letter_draft_recipient_keys($draft);
    foreach($messages as $key=>$message){
        if(!isset($allowed[$key]))throw new InvalidArgumentException('Penerima tidak termasuk dalam draf surat.');
        $draft['messages'][$key]=parent_letter_message_normalize($message);
    }
    $_SESSION['parent_letter_drafts'][$token]=$draft;return $draft;
}

function parent_letter_draft_apply(string $token,string $source,$message,array $targets,bool $overwrite=false): array {
    $draft=parent_letter_draft_read($token);
    $targetKeys=parent_letter_draft_copy_targets($draft,$source,$targets);
    $message=parent_letter_message_normalize($message);
    if(parent_letter_message_text($message)==='')throw new InvalidArgumentException('Tuliskan pesan sebelum menerapkannya ke penerima lain.');
    $draft['messages'][$source]=$message;$updated=[];$skipped=[];
    foreach($targetKeys as $key){
        if(!$overwrite&&parent_letter_message_text($draft['messages'][$key]??'')!==''){$skipped[]=$key;continue;}
        $draft['messages'][$key]=$message;$updated[$key]=$message;
    }
    $_SESSION['parent_letter_drafts'][$token]=$draft;
    return ['messages'=>[$source=>$message]+$updated,'updated'=>count($updated),'skipped'=>count($skipped)];
}

function parent_letter_draft_copy_targets(array $draft,string $source,array $targets): array
{
    $allowed=parent_letter_draft_recipient_keys($draft);
    if(!isset($allowed[$source])||!$targets||count($targets)>count($allowed))throw new InvalidArgumentException('Pilih penerima yang tersedia dalam draf.');
    $unique=[];
    foreach($targets as $key){
        if(!is_string($key)||!isset($allowed[$key])||$key===$source)throw new InvalidArgumentException('Penerima tidak termasuk dalam pilihan yang diizinkan.');
        $unique[$key]=true;
    }
    return array_keys($unique);
}

function parent_letter_draft_update_body(string $token,array $changes): array
{
    $draft=parent_letter_draft_read($token);
    $allowed=parent_letter_draft_recipient_keys($draft);
    $saved=[];
    foreach($changes as $key=>$sections){
        if(!isset($allowed[$key])||!is_array($sections)||!$sections)throw new InvalidArgumentException('Penerima atau bagian surat tidak valid.');
        foreach($sections as $section=>$message){
            if(!in_array($section,['opening','closing'],true))throw new InvalidArgumentException('Bagian surat tidak valid.');
            $saved[$key][$section]=parent_letter_message_normalize($message);
            $draft['body'][$key][$section]=$saved[$key][$section];
        }
    }
    $_SESSION['parent_letter_drafts'][$token]=$draft;
    return $saved;
}

function parent_letter_draft_apply_body(string $token,string $source,array $targets): int
{
    $draft=parent_letter_draft_read($token);
    $targetKeys=parent_letter_draft_copy_targets($draft,$source,$targets);
    $sections=$draft['body'][$source]??[];
    $message=$draft['messages'][$source]??'';
    if(!$sections&&parent_letter_message_text($message)==='')throw new InvalidArgumentException('Sesuaikan isi surat sebelum menerapkannya ke penerima lain.');
    foreach($targetKeys as $key){
        if($sections) $draft['body'][$key]=$sections;
        else unset($draft['body'][$key]);
        $draft['messages'][$key]=$message;
    }
    $_SESSION['parent_letter_drafts'][$token]=$draft;
    return count($targetKeys);
}
