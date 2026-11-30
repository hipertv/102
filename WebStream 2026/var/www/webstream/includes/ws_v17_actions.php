<?php
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!panelCheckCsrf((string)($_POST['_csrf']??''))){http_response_code(419);exit('Sessão expirada.');}
 try{
 $action=(string)($_POST['action']??'');
 if($action==='save_saas_gateway'){
  require_once __DIR__.'/ws_mp_config.php';
  $actor=wsSaasMerchant();$old=wsGateway($actor,'mercadopago')?:[];
  $credentials=wsMpCredentials($_POST,$old);
  foreach($credentials as $value)if($value===''||strlen($value)>4096||preg_match('/[\r\n]/',$value))throw new RuntimeException('Informe credenciais válidas.');
  $enc=panelEncryptSecret(json_encode($credentials,JSON_THROW_ON_ERROR));if(!str_starts_with($enc,'gcm:'))throw new RuntimeException('OpenSSL é obrigatório.');
  $db->prepare("INSERT INTO ws_gateways(tenant_id,actor_type,actor_id,provider,credentials_enc,enabled) VALUES(?,?,?,'mercadopago',?,1) ON CONFLICT(tenant_id,actor_type,actor_id,provider) DO UPDATE SET credentials_enc=excluded.credentials_enc,enabled=1")->execute([$actor['tenant_id'],$actor['actor_type'],$actor['actor_id'],$enc]);saasRedirect();
 }
 if($action==='manual_rental'){
  $id=(int)($_POST['tenant_id']??0);$sub=wsSaasSubscription($id);if(!$sub||!$sub['whatsapp'])throw new RuntimeException('Painel ou WhatsApp indisponível.');
  $plan=(int)($_POST['plan_id']??0);wsSaasCreateInvoice($id,$plan);
  $db->prepare("INSERT OR IGNORE INTO ws_saas_notices(tenant_id,cycle,kind,created_at) VALUES(?,?,'manual',?)")->execute([$id,(string)$sub['expires_at'],time()]);
  $_SESSION['ws_saas_message']='Cobrança preparada e envio manual enfileirado. O worker enviará pela conexão do superadmin; consulte o histórico.';saasRedirect();
 }
 if($action==='save_referral_reward'){
  $raw=(string)($_POST['reward']??'');if(!preg_match('/^\d{1,5}(?:[.,]\d{1,2})?$/D',$raw))throw new RuntimeException('Valor inválido.');
  $db->prepare('UPDATE ws17_config SET reward_cents=? WHERE id=1')->execute([(int)round((float)str_replace(',','.',$raw)*100)]);saasRedirect();
 }
 if($action==='withdrawal_decision'){
  $decision=(string)($_POST['decision']??'');$receipt=trim((string)($_POST['receipt']??''));if(!in_array($decision,['paid','rejected'],true)||$receipt===''||strlen($receipt)>500)throw new RuntimeException('Informe o comprovante ou motivo (até 500 caracteres).');
  $db->beginTransaction();$q=$db->prepare("UPDATE ws17_withdrawals SET status=?,receipt=? WHERE id=? AND status='pending' RETURNING *");$q->execute([$decision,$receipt,(int)($_POST['withdrawal_id']??0)]);$w=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
  if($w&&$decision==='rejected'){$db->prepare('UPDATE ws17_wallet SET balance=balance+? WHERE tenant_id=?')->execute([$w['amount'],$w['tenant_id']]);$db->prepare("INSERT INTO ws17_ledger(tenant_id,amount,kind,reference,created_at) VALUES(?,?,'refund',?,?)")->execute([$w['tenant_id'],$w['amount'],'refund:'.$w['id'],time()]);}
  $db->commit();saasRedirect();
 }
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$_SESSION['ws_saas_message']=$e instanceof RuntimeException?$e->getMessage():'Não foi possível salvar a operação.';saasRedirect();}
}
