<?php
/** UI context only; account authorization and money handling stay in the existing controller. */
function savings_entry_context(array $input, string $prefix = ''): array {
    $context=[];
    $q=$input[$prefix.'q']??'';
    if(is_string($q)&&trim($q)!=='')$context['q']=mb_substr(trim($q),0,100);
    $type=$input[$prefix.'owner_type']??'all';
    if(is_string($type)&&in_array($type,['all','student','account'],true))$context['owner_type']=$type;
    foreach(['class_id'=>0,'page'=>1] as $key=>$default){
        $value=filter_var($input[$prefix.$key]??$default,FILTER_VALIDATE_INT,['options'=>['min_range'=>$default]]);
        if($value!==false)$context[$key]=$value;
    }
    return $context;
}
function savings_entry_identity(array $input): array {
    $identity=[];
    foreach(['student_id','owner_id'] as $key){
        $id=filter_var($input[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id!==false)$identity[$key]=$id;
    }
    $nis=$input['nis']??$input['no_induk']??null;
    if(!$identity&&is_string($nis)&&trim($nis)!==''&&mb_strlen($nis)<=255)$identity['nis']=trim($nis);
    return $identity;
}

function savings_entry_return_url(string $kind,array $identity,array $context,?string $result=null): string {
    $query=savings_entry_context($context)+savings_entry_identity($identity);
    if($result!==null)$query['entry_result']=$result;
    return ($kind==='keluar'?'keluar.php':'masuk.php').'?'.http_build_query($query);
}

/** Each response owns its fields even when the cashier submits from several tabs. */
function savings_entry_redirect(string $kind,array $identity,array $context,string $type,string $message,array $fields=[]): never {
    $result=bin2hex(random_bytes(16));
    $draft=[];
    foreach(['nominal'=>60,'keterangan'=>255,'tanggal'=>10,'request_key'=>32,'request_time'=>19] as $field=>$limit){
        if(!is_string($fields[$field]??null))continue;
        if(mb_strlen($fields[$field])<=$limit)$draft[$field]=$fields[$field];
    }
    if(isset($draft['request_key'])&&!preg_match('/^[a-f0-9]{32}$/D',$draft['request_key']))unset($draft['request_key']);
    if(isset($draft['request_time'])){
        $stamp=$draft['request_time'];
        $parsed=preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$stamp)
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$stamp):false;
        if(!$parsed||$parsed->format('Y-m-d H:i:s')!==$stamp)unset($draft['request_time']);
    }
    $results=$_SESSION['savings_entry_results']??[];
    $results[$result]=['unit'=>unit_active_id(),'kind'=>$kind,'identity'=>savings_entry_identity($identity),
        'flash'=>['type'=>$type,'msg'=>$message],'draft'=>$draft];
    $_SESSION['savings_entry_results']=array_slice($results,-8,null,true);
    header('Location: '.savings_entry_return_url($kind,$identity,$context,$result));
    exit;
}

function savings_entry_take_result(string $kind,array $input): array {
    $key=$input['entry_result']??null;
    if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))return [];
    $result=$_SESSION['savings_entry_results'][$key]??null;
    if(!$result||$result['unit']!==unit_active_id()||$result['kind']!==$kind
        ||$result['identity']!==savings_entry_identity($input))return [];
    unset($_SESSION['savings_entry_results'][$key]);
    return $result;
}
