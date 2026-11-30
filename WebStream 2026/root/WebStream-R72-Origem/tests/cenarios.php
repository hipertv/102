<?php
declare(strict_types=1);
define('PANEL_APP_SECRET','synthetic-only-test-secret');
require $argv[1].'/includes/ws_renew_intent.php';
require $argv[1].'/includes/ws_r7_lab.php';
class FakeDB extends PDO { public function __construct() {} }
class Result { function __construct(private mixed $v=false){} function fetchColumn(){return $this->v;} function fetch($mode=null){return $this->v;} }
function wsRenewQuery($db,$sql,$params){
    if (str_starts_with($sql,'SELECT * FROM ws_r7_servers')) return new Result(['state'=>$GLOBALS['hold']?'hold':'active','generation'=>1]);
    if (str_starts_with($sql,'SELECT 1 FROM ws_r7_lab WHERE token')) return new Result($GLOBALS['used']);
    if (str_contains($sql,'SELECT 1 FROM clients')) return new Result($GLOBALS['linked']);
    if (str_starts_with($sql,'SELECT')) return new Result(false);
    $GLOBALS['writes']++;
    if (str_starts_with($sql,'INSERT INTO ws_r7_lab')) {if($GLOBALS['used'])throw new RuntimeException('duplicate');$GLOBALS['used']=true;}
    return new Result;
}
function xuioneServerEndpoint($s){return 'http://fixture.invalid/api';}
function xuioneServerApiKey($s){return 'synthetic-key';}
function xuioneAtualizaServer($s){return false;}
function wsR71Transport($s){return ['mode'=>'http-approved'];}
function wsR71CustomBinding($s){return ['synthetic'];}
function panelGetPlan($id){return $GLOBALS['plan'];}
function panelSettingBool(...$x){return true;}
function xuioneHttpGet($url,$key,$action,$proxy,$timeout,$params,...$rest){
    $data=match($action){'get_line'=>$GLOBALS['row'],'get_package'=>$GLOBALS['package'],default=>throw new RuntimeException('unexpected action')};
    return ['status'=>200,'body'=>json_encode(['status'=>'STATUS_SUCCESS','data'=>$data])];
}
function xuioneHttpPost($url,$key,$action,$fields,...$rest){
    if ($action!=='edit_line') throw new RuntimeException('unexpected post');
    $GLOBALS['posts']++;
    if ($GLOBALS['posts']!==1 || $fields['username']!=='fixture-user' || $fields['password']!=='fixture-pass') throw new RuntimeException('unexpected credentials/replay');
    $r=&$GLOBALS['row']; $r['package_id']=$fields['package_id']; $r['exp_date']=$fields['exp_date']; $r['is_trial']='0';
    return ['status'=>200,'body'=>'{"status":"STATUS_SUCCESS"}'];
}
function setup(){
    $GLOBALS['row']=['id'=>'126','username'=>'fixture-user','password'=>'fixture-pass','is_trial'=>'1','disabled'=>'0','member_id'=>'1','exp_date'=>(string)(time()+3600),'max_connections'=>'1','bouquet'=>[1,2],'allowed_outputs'=>[1,2],'allowed_ips'=>[],'allowed_ua'=>[]];
    $GLOBALS['package']=['id'=>'1','output_formats'=>[1,2,3],'bouquets'=>[1,2,3]];
    $GLOBALS['plan']=['tenant_id'=>0,'server_id'=>1,'status'=>'active','connections'=>1,'remote_package_id'=>'1','is_test'=>0,'duration_unit'=>'months','duration_value'=>1];
    $GLOBALS['hold']=true;$GLOBALS['used']=false;$GLOBALS['linked']=false;$GLOBALS['posts']=0;$GLOBALS['writes']=0;
}
$server=['tenant_id'=>0,'id'=>1,'timezone'=>'America/Sao_Paulo'];$db=new FakeDB;
$seed=['scope'=>[0,1],'token'=>'synthetic-token','at'=>time(),'start'=>['user'=>'fixture-user','pass'=>'fixture-pass'],'end'=>['user'=>'fixture-end','pass'=>'fixture-end-pass']];
$seed['seal']=hash_hmac('sha256',json_encode($seed,JSON_THROW_ON_ERROR),PANEL_APP_SECRET);
$cfg=['disposable'=>true,'line'=>'126','owner'=>'1','plan'=>30,'kind'=>'convert','build_role'=>'synthetic test','expected_credit_minor'=>100,'controls'=>['is_trial'=>'0']];
$n=0;function check($v,$name){if(!$v)throw new RuntimeException('FAIL '.$name);echo 'OK: '.$name.PHP_EOL;$GLOBALS['n']++;}
function denied($f,$name){try{$f();}catch(RuntimeException $e){check($GLOBALS['posts']===0 && $GLOBALS['writes']===0,$name);return;}throw new RuntimeException('FAIL '.$name);}
function preview(){return wsR7Lab($GLOBALS['db'],$GLOBALS['server'],$GLOBALS['cfg'],$GLOBALS['seed'],false,true);}
setup();$l=wsRenewReadLine($server,'126','fixture-user');check(wsR72UnassignedTrial($l),'ausência de pacote detectada');check(wsR72OriginMatches($l,'1','convert'),'conversão permite origem sem pacote');check(!wsR72OriginMatches($l,'1','trial')&&!wsR72OriginMatches($l,'1','paid'),'outros fluxos não herdam exceção');
check(!wsR72OriginMatches(array_replace($l,['package_id'=>'2']),'1','convert'),'pacote conhecido divergente recusado');
foreach ([null,'',0,'0'] as $v){$x=$l;$x['row']['package_id']=$v;$x['package_id']=(string)$v;check(wsR72UnassignedTrial($x),'representação aceita '.json_encode($v));}
foreach ([false,[], 'unknown',-1,'00'] as $v){$x=$l;$x['row']['package_id']=$v;check(!wsR72UnassignedTrial($x),'representação inválida recusada '.json_encode($v));}
$x=$l;$x['row']['package']='2';check(!wsR72UnassignedTrial($x),'alias contraditório recusado');
denied(fn()=>wsR7AccessProof($l),'prova estrita padrão mantém bloqueio');
denied(fn()=>wsR7AccessProof($l,['preserve'=>[]],true),'destino continua exigindo pacote');
$v=preview();check($v['fase']==='preflight-sem-post'&&$v['origem_sem_pacote_confirmado']&&$v['bouquets']===[1,2]&&$v['pacote_destino']==='1'&&$GLOBALS['posts']===0&&$GLOBALS['writes']===0,'prévia sem POST e sem reserva');
setup();$GLOBALS['row']['bouquet']=[1,2,7];denied(fn()=>preview(),'bouquet ausente no destino bloqueia');
setup();$GLOBALS['package']['output_formats']=[1];denied(fn()=>preview(),'formato ausente no destino bloqueia');
setup();$GLOBALS['plan']['remote_package_id']='0';denied(fn()=>preview(),'destino zero recusado');
setup();$GLOBALS['plan']['tenant_id']=3;denied(fn()=>preview(),'plano de outro tenant recusado');
setup();$GLOBALS['row']['password']='wrong';denied(fn()=>preview(),'senha divergente recusada');
setup();$GLOBALS['row']['member_id']='2';denied(fn()=>preview(),'proprietário divergente recusado');
setup();unset($GLOBALS['row']['allowed_ips']);denied(fn()=>preview(),'restrição ausente recusada');
setup();$GLOBALS['linked']=true;denied(fn()=>preview(),'cliente vinculado não é descartável');
setup();$GLOBALS['used']=true;denied(fn()=>preview(),'semente já consumida recusada');
setup();$GLOBALS['hold']=false;denied(fn()=>preview(),'servidor não isolado recusado');
setup();$cfg['kind']='repair-same';$cfg['expected_credit_minor']=0;denied(fn()=>preview(),'reparo não herda exceção');$cfg['kind']='convert';$cfg['expected_credit_minor']=100;
setup();$v=wsR7Lab($db,$server,$cfg,$seed);check($GLOBALS['posts']===1 && $GLOBALS['writes']===2 && $v['fase']==='validar extrato do ensaio','ensaio simulado: um POST, releitura e sem baixa financeira');
echo "TOTAL: $n\n";
