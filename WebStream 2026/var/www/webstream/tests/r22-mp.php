<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require_once dirname(__DIR__).'/includes/ws_mp_config.php';
function wsHttp(string $method,string $url,array $headers):array {
    if($method!=='GET'||$url!=='https://api.mercadopago.com/users/me')throw new Exception('Unexpected outbound operation');
    $GLOBALS['token_used']=$headers[0];
    if(isset($GLOBALS['failure']))throw new RuntimeException($GLOBALS['failure']);
    return ['id'=>123456];
}
function verify22(bool $ok,string $message):void{if(!$ok)throw new Exception('FAIL '.$message);echo "PASS $message\n";}
$saved=['access_token'=>'saved-token','webhook_secret'=>'saved-secret'];
$c=wsMpCredentials(['access_token'=>'new-token'],$saved);verify22($c['access_token']==='new-token'&&$c['webhook_secret']==='saved-secret','unsaved token with preserved secret');
wsMpTest($c);verify22($GLOBALS['token_used']==='Authorization: Bearer new-token','test uses entered token and read-only endpoint');
verify22(wsMpCredentials([],$saved)===$saved,'blank fields preserve saved credentials');
verify22(wsMpCredentials(['access_token'=>'token'],[],false)['webhook_secret']==='','token may be tested before entering webhook secret');
foreach([['access_token'=>'Bearer abc'],['access_token'=>"abc\r\ndef"],['access_token'=>['array']],['access_token'=>'']] as $input){try{wsMpCredentials($input,[],false);throw new Exception('Accepted malformed credential');}catch(InvalidArgumentException $e){echo "PASS malformed token rejected\n";}}
try{wsMpCredentials(['access_token'=>'token']);throw new Exception('Missing secret accepted for save');}catch(InvalidArgumentException $e){echo "PASS saving requires webhook secret\n";}
$GLOBALS['failure']='EXTERNAL_HTTP_401';try{wsMpTest($saved);throw new Exception('401 accepted');}catch(InvalidArgumentException $e){verify22(str_contains($e->getMessage(),'Token recusado')&&!str_contains($e->getMessage(),'saved-token'),'actionable 401 without credential disclosure');}
$GLOBALS['failure']='EXTERNAL_HTTP_500';try{wsMpTest($saved);throw new Exception('500 accepted');}catch(InvalidArgumentException $e){verify22(str_contains($e->getMessage(),'conexão de saída HTTPS'),'connection failure explained');}
echo "R22 MP PASSED; HTTP mocked, no payment created\n";
