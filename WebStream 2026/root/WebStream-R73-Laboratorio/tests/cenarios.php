<?php
declare(strict_types=1);
set_error_handler(static function(int $severity): bool {if (!(error_reporting() & $severity)) return false; throw new RuntimeException('fixture warning');},E_WARNING|E_NOTICE);
define('PANEL_APP_SECRET','synthetic-test-secret'); define('WS_R73_TEST_FIXTURE',true);
require $argv[1].'/includes/ws_renew_intent.php';
require $argv[1].'/includes/ws_r7_lab.php';
require dirname(__DIR__).'/lab.php';
class FakeDB extends PDO {public function __construct(){}}
class Result {function __construct(private mixed $v=false,private int $n=1){} function fetchColumn(){return $this->v;} function fetch($mode=null){return $this->v;}function rowCount(){return $this->n;}}
function wsRenewQuery($db,$sql,$params){
 if(str_starts_with($sql,'SELECT * FROM ws_r7_servers'))return new Result(['state'=>$GLOBALS['hold']?'hold':'active','generation'=>1]);
 if(str_starts_with($sql,'SELECT 1 FROM ws_r7_lab'))return new Result($GLOBALS['used']);
 if(str_starts_with($sql,'SELECT 1 FROM clients')||str_starts_with($sql,'SELECT 1 FROM generated_tests'))return new Result($GLOBALS['linked']);
 if(str_starts_with($sql,'SELECT'))return new Result(false);
 $GLOBALS['writes']++;
 if(str_starts_with($sql,'INSERT INTO ws_r7_lab')){if($GLOBALS['used'])throw new RuntimeException('duplicate');$GLOBALS['used']=true;$GLOBALS['stage']='r73-reserved';check(count($params)===10 && $params[8]===-1,'registro experimental sem custo presumido');}
 elseif(str_contains($sql,"stage='r73-observed'"))$GLOBALS['stage']='r73-observed';
 elseif(str_contains($sql,"stage='r73-inconclusive'"))$GLOBALS['stage']='r73-inconclusive';
 else throw new RuntimeException('unexpected write');
 return new Result;
}
function xuioneServerEndpoint($s){return 'http://fixture.invalid/api';}
function xuioneServerApiKey($s){return 'synthetic';}
function xuioneAtualizaServer($s){return false;}
function wsR71Transport($s){if($GLOBALS['transportFail'])throw new RuntimeException('transport');return ['mode'=>'http-approved'];}
function wsR71Binding($s){return $GLOBALS['binding'];}
function panelGetPlan($id){return $GLOBALS['plan'];}
function panelSettingBool(...$x){return true;}
function xuioneHttpGet($url,$key,$action,$proxy,$timeout,$params,...$rest){
 if($action==='get_line')$data=$GLOBALS['row'];
 elseif($action==='user_info')$data=['id'=>'1','credits'=>$GLOBALS['balance']];
 else throw new RuntimeException('unexpected GET: '.$action);
 return ['status'=>200,'body'=>json_encode(['status'=>'STATUS_SUCCESS','data'=>$data])];
}
function xuioneHttpPost($url,$key,$action,$fields,...$rest){
 $GLOBALS['posts']++;
 if($action!=='edit_line'||$GLOBALS['stage']!=='r73-reserved'||$GLOBALS['posts']!==1)throw new RuntimeException('unexpected POST');
 parse_str(xuioneEncodePostFields($url,$action,$fields),$decoded);
 check(!array_key_exists('package',$decoded)&&!array_key_exists('package_id',$decoded)&&!array_key_exists('trial',$decoded)&&$decoded['is_trial']==='0','corpo HTTP omite pacote e usa um controle candidato');
 check($decoded['username']===$GLOBALS['seed']['start']['user']&&$decoded['password']===$GLOBALS['seed']['start']['pass'],'credenciais explícitas');
 check(json_decode($decoded['bouquets_selected'],true)===[1,2,3,4,5,6,7,8]&&$decoded['access_output']===['1','2','3'],'todos os bouquets e saídas enviados');
 $r=&$GLOBALS['row'];$r['exp_date']=$fields['exp_date'];$r['is_trial']='0';$r['max_connections']=(string)$fields['max_connections'];
 if($GLOBALS['scenario']==='bouquet')$r['bouquet']=[1,2,3,4,5,6,8];
 if($GLOBALS['scenario']==='trial')$r['is_trial']='1';
 if($GLOBALS['scenario']==='pass')$r['password']='changed';
 if($GLOBALS['scenario']==='owner')$r['member_id']='2';
 if($GLOBALS['scenario']==='restriction')$r['allowed_ua']=['changed'];
 if($GLOBALS['scenario']==='package')$r['package_id']='1';
 if($GLOBALS['scenario']==='zero')$r['package_id']='0';
 if($GLOBALS['scenario']==='lost')throw new RuntimeException('lost reply');
 $GLOBALS['balance']='99';
 return ['status'=>200,'body'=>'{"status":"STATUS_SUCCESS"}'];
}
$n=0;
function check($v,$name){if(!$v)throw new RuntimeException('FAIL '.$name);echo 'OK: '.$name.PHP_EOL;$GLOBALS['n']++;}
function setup(){
 $GLOBALS['server']=['tenant_id'=>0,'id'=>1,'status'=>'active','timezone'=>'America/Sao_Paulo'];
 $GLOBALS['seed']=['scope'=>[0,1],'token'=>str_repeat('a',32),'at'=>time(),'start'=>['user'=>'wsr7_'.str_repeat('a',18),'pass'=>str_repeat('b',32)],'end'=>['user'=>'wsr7_'.str_repeat('c',18),'pass'=>str_repeat('d',32)]];
 $GLOBALS['seed']['seal']=hash_hmac('sha256',json_encode($GLOBALS['seed'],JSON_THROW_ON_ERROR),PANEL_APP_SECRET);
 $GLOBALS['row']=['id'=>'126','username'=>$GLOBALS['seed']['start']['user'],'password'=>$GLOBALS['seed']['start']['pass'],'is_trial'=>'1','disabled'=>'0','member_id'=>'1','exp_date'=>(string)(time()+3600),'max_connections'=>'1','bouquet'=>[1,2,3,4,5,6,7,8],'allowed_outputs'=>[1,2,3],'allowed_ips'=>[],'allowed_ua'=>[]];
 $GLOBALS['plan']=['tenant_id'=>0,'server_id'=>1,'status'=>'active','connections'=>1,'remote_package_id'=>'1','is_test'=>0,'duration_unit'=>'months','duration_value'=>1];
 $GLOBALS['cfg']=['line'=>'126','owner'=>'1','plan'=>30];$GLOBALS['hold']=true;$GLOBALS['used']=false;$GLOBALS['linked']=false;$GLOBALS['posts']=0;$GLOBALS['writes']=0;$GLOBALS['stage']='';$GLOBALS['scenario']='success';$GLOBALS['transportFail']=false;$GLOBALS['binding']='one';$GLOBALS['balance']='100';
}
$db=new FakeDB;
function prep(){return wsR73Prepare($GLOBALS['db'],$GLOBALS['server'],$GLOBALS['seed'],$GLOBALS['cfg']);}
function sendIt($p,$proof=null,$ack='ACEITO-UM-POST-CUSTO-DESCONHECIDO'){return wsR73Execute($GLOBALS['db'],$GLOBALS['server'],$p,$proof??$p['fingerprint'],$ack);}
function denied($f,$name){try{$f();}catch(RuntimeException $e){check($GLOBALS['posts']===0&&$GLOBALS['writes']===0,$name);return;}throw new RuntimeException('FAIL '.$name);}
setup();$p=prep();check($p['public']['post']===false&&$GLOBALS['posts']===0&&$GLOBALS['writes']===0,'prévia sem gravação ou POST');check($p['public']['bouquets_preservar']===[1,2,3,4,5,6,7,8],'bouquet 7 permanece');check(!isset($p['fields']['package_id'],$p['fields']['package']),'pacote de destino não utilizado');check(!str_contains(json_encode($p['public']),$seed['start']['user'])&&!str_contains(json_encode($p['public']),$seed['start']['pass']),'prévia não imprime credenciais');
foreach([null,'',0,'0'] as $v){setup();$GLOBALS['row']['package_id']=$v;check(wsR73Unassigned(wsRenewReadLine($server,'126',$seed['start']['user'])),'origem aceita '.json_encode($v));}
foreach([false,[], 'unknown',-1,'00','1'] as $v){setup();$GLOBALS['row']['package_id']=$v;denied(fn()=>prep(),'origem inválida recusada '.json_encode($v));}
setup();$GLOBALS['row']['package']='1';denied(fn()=>prep(),'alias contraditório');
setup();$GLOBALS['row']['is_trial']='0';denied(fn()=>prep(),'origem paga não entra no teste de conversão');
setup();$GLOBALS['seed']['seal']=str_repeat('0',64);denied(fn()=>prep(),'semente adulterada');
setup();$GLOBALS['row']['password']='wrong';denied(fn()=>prep(),'senha divergente');
setup();$GLOBALS['row']['member_id']='2';denied(fn()=>prep(),'dono divergente');
setup();$GLOBALS['row']['disabled']='1';denied(fn()=>prep(),'linha desativada');
setup();unset($GLOBALS['row']['allowed_ips']);denied(fn()=>prep(),'restrição ausente');
setup();$GLOBALS['row']['allowed_outputs']=[];denied(fn()=>prep(),'saídas ausentes');
setup();$GLOBALS['plan']['tenant_id']=3;denied(fn()=>prep(),'plano de outro tenant');
setup();$GLOBALS['plan']['server_id']=2;denied(fn()=>prep(),'plano de outro servidor');
setup();$GLOBALS['plan']['is_test']=1;denied(fn()=>prep(),'destino Trial recusado');
setup();$GLOBALS['linked']=true;denied(fn()=>prep(),'cliente real vinculado recusado');
setup();$GLOBALS['used']=true;denied(fn()=>prep(),'linha ou semente já utilizada');
setup();$GLOBALS['hold']=false;denied(fn()=>prep(),'servidor não isolado');
setup();$GLOBALS['transportFail']=true;denied(fn()=>prep(),'transporte não autorizado');
setup();$p=prep();denied(fn()=>sendIt($p,null,'NAO'),'envio sem consentimento');
setup();$p=prep();$GLOBALS['row']['bouquet']=[1,2];$p2=prep();denied(fn()=>sendIt($p2,$p['fingerprint']),'mudança de estado revoga prévia');
setup();$p=prep();$GLOBALS['binding']='two';$p2=prep();denied(fn()=>sendIt($p2,$p['fingerprint']),'mudança transporte revoga prévia');
setup();$p=prep();$GLOBALS['balance']='99';$p2=prep();denied(fn()=>sendIt($p2,$p['fingerprint']),'saldo mudou desde prévia');
setup();$p=prep();$v=sendIt($p);check($v['resultado']==='estado_remoto_confirmado'&&$GLOBALS['stage']==='r73-observed'&&$GLOBALS['posts']===1&&!$v['certificado']&&!$v['baixa_financeira'],'conversão simulada sem ativação ou baixa');
try{prep();throw new LogicException('replay accepted');}catch(RuntimeException $e){check($GLOBALS['posts']===1,'não repete após sucesso');}
foreach(['bouquet','trial','pass','owner','restriction','package','lost'] as $caseName){setup();$GLOBALS['scenario']=$caseName;$p=prep();$v=sendIt($p);check($v['resultado']==='inconclusivo'&&$GLOBALS['stage']==='r73-inconclusive'&&$GLOBALS['posts']===1&&!$v['reenvio_permitido'],'resultado parcial bloqueia novo envio: '.$caseName);try{prep();throw new LogicException('replay accepted');}catch(RuntimeException $e){check($GLOBALS['posts']===1,'sem reenvio: '.$caseName);}}
setup();$GLOBALS['scenario']='zero';$v=sendIt(prep());check($v['resultado']==='estado_remoto_confirmado','zero equivalente a ausência após releitura');
echo 'TOTAL: '.$n.PHP_EOL;
