<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_r12.php';
require_once __DIR__.'/includes/ws_saas_billing.php';
wsR12Admin();wsR12Schema();
try{
 $actor=wsSaasMessagingActor();
 if($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['action']??'')==='status')wsJson(['ok'=>true,'scope'=>'saas_admin']+wsStatus($actor));
 if($_SERVER['REQUEST_METHOD']!=='POST')wsJson(['ok'=>false,'error'=>'Método inválido.'],405);
 if(!panelCheckCsrf((string)($_POST['_csrf']??'')))wsJson(['ok'=>false,'error'=>'Sessão expirada.'],419);
 $action=(string)($_POST['action']??'');
 if($action==='save_evolution'){
  $url=rtrim(trim((string)($_POST['url']??'')),'/');$key=trim((string)($_POST['api_key']??''));
  if(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true)||parse_url($url,PHP_URL_USER)||parse_url($url,PHP_URL_QUERY)||parse_url($url,PHP_URL_FRAGMENT))throw new InvalidArgumentException('Informe a URL HTTP ou HTTPS da sua Evolution, sem credenciais ou parâmetros.');
  if(strlen($key)>4096||preg_match('/[\r\n]/',$key))throw new InvalidArgumentException('Chave inválida.');
  $db=panelDb();$cfg=$db->query('SELECT * FROM ws_r12_config WHERE id=1')->fetch(PDO::FETCH_ASSOC);
  $old=$cfg['evolution_url']?: (defined('WS_EVOLUTION_URL')?(string)WS_EVOLUTION_URL:'http://127.0.0.1:9280');
  if($url!==rtrim($old,'/') && wsDb()->query("SELECT COUNT(*) FROM ws_accounts WHERE state<>'unconfigured'")->fetchColumn())throw new InvalidArgumentException('Existem instâncias no servidor atual. A troca de servidor exige migração das instâncias; mantenha a URL atual para preservar as conexões.');
  $enc=$key!==''?panelEncryptSecret($key):$cfg['evolution_key_enc'];
  if($key!==''&&!str_starts_with($enc,'gcm:'))throw new InvalidArgumentException('Ative OpenSSL para armazenar a chave com criptografia.');
  $db->prepare('UPDATE ws_r12_config SET evolution_url=?,evolution_key_enc=? WHERE id=1')->execute([$url,$enc]);wsJson(['ok'=>true,'message'=>'Configuração Evolution salva.']);
 }
 if($action==='connect')wsJson(['ok'=>true]+wsConnect($actor));
 if($action==='disconnect'){
  $account=wsAccount($actor);if($account && $account['state']!=='unconfigured')wsEvolution('DELETE','/instance/logout/'.rawurlencode($account['instance_name']),null,$account);
  wsDb()->prepare("UPDATE ws_accounts SET state='close',checked_at=0 WHERE ".wsWhere())->execute(wsParams($actor));wsJson(['ok'=>true,'message'=>'WhatsApp desconectado.','state'=>'close']);
 }
 if($action==='test'){
  $key=(string)($_POST['template_key']??'');$templates=array_replace(wsSaasTemplates(),json_decode(wsSaasSettings()['templates_json'],true)?:[]);
  if(!isset($templates[$key]))throw new InvalidArgumentException('Selecione um template.');
  $phone=wsPhone((string)($_POST['phone']??''));
  if((string)($_POST['confirm']??'')!=='1')throw new InvalidArgumentException('Confirme o número de teste.');
  if(wsStatus($actor,true)['state']!=='open')throw new InvalidArgumentException('Conecte o WhatsApp antes do teste.');
  if(time()-(int)($_SESSION['ws12_last_test']??0)<60)throw new InvalidArgumentException('Aguarde um minuto antes do próximo teste.');
  $_SESSION['ws12_last_test']=time();
  $message=wsRender(str_replace('\\n',"\n",$templates[$key]),['name'=>'Cliente de teste','plan'=>'Plano de teste','price'=>'R$ 0,00','expires_at'=>'[data de teste]','pay_url'=>'[link de teste, sem cobrança]','panel_url'=>'[painel de teste]']);
  wsSend($actor,$phone,"[TESTE WEBSTREAM — SEM COBRANÇA]\n".$message);wsJson(['ok'=>true,'message'=>'Mensagem de teste enviada.']);
 }
 wsJson(['ok'=>false,'error'=>'Ação inválida.'],400);
}catch(InvalidArgumentException $e){wsJson(['ok'=>false,'error'=>$e->getMessage()],422);}
catch(Throwable $e){wsJson(['ok'=>false,'error'=>'Não foi possível confirmar a operação. Confira a configuração e a conexão. Em caso de envio, verifique o destinatário antes de repetir.'],503);}
