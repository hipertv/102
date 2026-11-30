<?php
declare(strict_types=1);
require_once __DIR__.'/ws_payments.php';
require_once __DIR__.'/ws_saas_schema.php';
require_once __DIR__.'/ws_upgrade.php';
require_once __DIR__.'/ws_saas_access.php';
require_once __DIR__.'/ws_v17.php';

function wsSaasRequireMaster(): array {
 $user=panelRequireLogin();
 if(whiteLabelCurrentTenantId()!==0 || !panelIsSuperAdmin($user)){http_response_code(403);exit('Acesso exclusivo do administrador WebStream.');}
 return $user;
}
function wsSaasRequireOwner(): array {
 $user=panelRequireLogin();
 if(whiteLabelCurrentTenantId()<=0 || !panelIsSuperAdmin($user)){http_response_code(403);exit('Somente o responsável pelo painel pode renovar esta assinatura.');}
 return $user;
}
function wsSaasSettings(): array {wsSaasSchema();return panelDb()->query('SELECT * FROM ws_saas_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);}
function wsSaasMerchant(): array {
 $settings=wsSaasSettings();$s=panelDb()->prepare("SELECT id FROM panel_accounts WHERE tenant_id=0 AND account_type='super_admin' AND status='active' AND (CAST(? AS INTEGER)=0 OR id=?) ORDER BY id LIMIT 1");
 $s->execute([(int)$settings['merchant_id'],(int)$settings['merchant_id']]);$id=(int)$s->fetchColumn();
 if(!$id)throw new RuntimeException('Administrador de cobrança não configurado.');
 return ['tenant_id'=>0,'actor_type'=>'super_admin','actor_id'=>$id];
}
function wsSaasCreateInvoice(int $tenantId,int $planId): array {
 $db=panelDb();$sub=wsSaasSubscription($tenantId);if(!$sub)throw new RuntimeException('Assinatura não encontrada.');
 $s=$db->prepare('SELECT status FROM white_label_tenants WHERE id=?');$s->execute([$tenantId]);if($s->fetchColumn()!=='active' && !wsUpgradeAutoSuspended($tenantId))throw new RuntimeException('Este painel foi bloqueado administrativamente. Entre em contato com o atendimento.');
 $s=$db->prepare('SELECT * FROM ws_saas_plans WHERE id=? AND active=1');$s->execute([$planId]);$plan=$s->fetch(PDO::FETCH_ASSOC);if(!$plan)throw new RuntimeException('Plano indisponível.');
 if(!filter_var($sub['email'],FILTER_VALIDATE_EMAIL))throw new RuntimeException('Informe um e-mail válido para gerar o Pix.');
 $actor=wsSaasMerchant();$cycle='subscription:'.($sub['expires_at']??'initial');
 $amountCents=wsUpgradePlanPrice($plan);
 // An existing invoice remains authoritative even when prices or the selected plan change.
 // Every payment carries its original duration and price before any external API request.
 return wsCreateOrder($actor,'saas',['id'=>$tenantId,'email'=>$sub['email']],$cycle,
  ['id'=>$plan['id'],'name'=>'Aluguel do painel — '.$plan['name'],'charge_amount'=>$amountCents/100],
  ['provider'=>'mercadopago','fulfillment'=>['kind'=>'saas_subscription','days'=>(int)$plan['duration_days'],'amount_cents'=>$amountCents,'plan_name'=>$plan['name']]]);
}
function wsSaasFulfill(?string $onlyId=null): int {
 wsSaasSchema();wsV17Schema();$db=wsDb();$sql="SELECT id,subject_id FROM ws_orders WHERE tenant_id=0 AND actor_type='super_admin' AND subject_type='saas' AND provider='mercadopago' AND state='paid' AND fulfillment_state='pending'";
 $s=$db->prepare($sql.($onlyId!==null?' AND id=?':'').' LIMIT 50');$s->execute($onlyId!==null?[$onlyId]:[]);$orders=$s->fetchAll(PDO::FETCH_ASSOC);$count=0;
 foreach($orders as $candidate){
  wsSaasSubscription((int)$candidate['subject_id']);
  try{
   $db->beginTransaction();
   $claim=$db->prepare("UPDATE ws_orders SET fulfillment_state='processing' WHERE id=? AND state='paid' AND fulfillment_state='pending'");$claim->execute([$candidate['id']]);
   if(!$claim->rowCount()){$db->rollBack();continue;}
   $s=$db->prepare('SELECT * FROM ws_orders WHERE id=?');$s->execute([$candidate['id']]);$order=$s->fetch(PDO::FETCH_ASSOC);
   $intent=json_decode($order['fulfillment_json'],true);$days=(int)($intent['days']??0);
   if(($intent['kind']??'')!=='saas_subscription'||$days<1||$days>3660||(int)($intent['amount_cents']??0)!==(int)$order['amount_cents'])throw new RuntimeException('Invalid invoice snapshot');
   $s=$db->prepare('SELECT * FROM ws_saas_subscriptions WHERE tenant_id=?');$s->execute([$order['subject_id']]);$sub=$s->fetch(PDO::FETCH_ASSOC);if(!$sub)throw new RuntimeException('Subscription not found');
   $expires=wsSaasEndOfDay(max(time(),wsSaasCanonicalExpiry($sub['expires_at'])??0)+$days*86400);
   $db->prepare('UPDATE ws_saas_subscriptions SET plan_id=?,expires_at=?,updated_at=? WHERE tenant_id=?')->execute([$order['plan_id'],$expires,time(),$order['subject_id']]);
   $legacyDate=(new DateTimeImmutable('@'.$expires))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:s');
   $db->prepare("UPDATE saas_trials SET expires_at=?,status='converted' WHERE id=(SELECT id FROM saas_trials WHERE tenant_id=? ORDER BY id DESC LIMIT 1)")->execute([$legacyDate,$order['subject_id']]);
   $db->prepare("UPDATE ws_orders SET fulfillment_state='complete',fulfilled_at=? WHERE id=?")->execute([time(),$order['id']]);
   $db->prepare("INSERT INTO saas_logs(tenant_id,action,details,created_at) VALUES(?,'subscription_paid',?,datetime('now'))")->execute([$order['subject_id'],json_encode(['order'=>$order['id'],'expires_at'=>$expires])]);
   $db->prepare("INSERT OR IGNORE INTO ws_saas_notices(tenant_id,cycle,kind,created_at) VALUES(?,?,'paid',?)")->execute([$order['subject_id'],'payment:'.$order['id'],time()]);
   // Reativa somente suspensões automáticas, jamais bloqueios manuais do admin.
   $tenantQ=$db->prepare('SELECT status FROM white_label_tenants WHERE id=?');$tenantQ->execute([$order['subject_id']]);
   if ($tenantQ->fetchColumn()==='blocked' && wsUpgradeAutoSuspended((int)$order['subject_id'])) {
       $db->prepare("UPDATE white_label_tenants SET status='active' WHERE id=? AND status='blocked'")->execute([$order['subject_id']]);
       $db->prepare("INSERT INTO saas_logs(tenant_id,action,details,created_at) VALUES(?,'billing_reactivated',?,datetime('now'))")->execute([$order['subject_id'],'Renovado após quitação de fatura SaaS']);
   }
   wsV17Reward($order);
   // Bloqueios explícitos do administrador são preservados.
   $db->commit();$count++;
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$db->prepare("UPDATE ws_orders SET fulfillment_state='needs_review' WHERE id=? AND fulfillment_state='pending'")->execute([$candidate['id']]);}
 }
 return $count;
}
function wsSaasTemplates(): array {
 return [
 'manual'=>'Olá, {name}! Sua fatura WebStream está disponível.\n📦 {plan}\n💰 {price}\n📅 Vencimento: {expires_at}\nAcesse: {pay_url}',
 'before_5'=>'Olá, {name}! Seu painel WebStream vence em 5 dias.\n📦 {plan}\n💰 {price}\n📅 {expires_at}\nRenove aqui: {pay_url}',
 'before_3'=>'Olá, {name}! Faltam 3 dias para o vencimento do seu painel WebStream. Renove aqui: {pay_url}',
 'due'=>'Olá, {name}! Sua assinatura WebStream vence hoje. Renove para continuar: {pay_url}',
 'after_3'=>'Olá, {name}! Sua assinatura WebStream está vencida há 3 dias. Seus dados permanecem salvos. Regularize aqui: {pay_url}',
 'suspended'=>'Seu painel WebStream foi suspenso por falta de pagamento. Seus dados permanecem preservados. Regularize aqui: {pay_url}',
 'trial_60'=>'Olá, {name}! Seu teste do painel WebStream termina em 1 hora. Continue com seu painel: {pay_url}',
 'trial_end'=>'Olá, {name}! Seu teste do painel WebStream terminou. Assine para continuar: {pay_url}',
 'paid'=>'Pagamento confirmado, {name}! Seu painel WebStream foi renovado até {expires_at}. Acesse: {panel_url}',
 ];
}
function wsSaasWorker(bool $send): array {
 if(whiteLabelCurrentTenantId()!==0)throw new RuntimeException('Master context required');
 wsSaasSchema();wsSchema();$db=panelDb();$result=['verified'=>0,'renewed'=>0,'messages'=>0,'suspended'=>0];
 if($send){
  $s=$db->query("SELECT DISTINCT tenant_id,actor_type,actor_id FROM ws_orders WHERE subject_type='saas' AND tenant_id=0 AND provider='mercadopago' AND state='pending'");
  foreach($s->fetchAll(PDO::FETCH_ASSOC) as $actor)$result['verified']+=wsPollPayments($actor);
  $result['renewed']=wsSaasFulfill();
 }
 if($send) $result['suspended']=wsSaasSuspendExpired();
 $settings=wsSaasSettings();if(!$send)return $result;wsV17Schema();
 $actor=wsSaasMessagingActor();
 $db->prepare("UPDATE ws_saas_notices SET state='needs_review',error_code='INTERRUPTED_SEND' WHERE state='sending' AND created_at<?")->execute([time()-300]);
 $plans=wsSaasPlans();
 foreach($db->query("SELECT id,status FROM white_label_tenants WHERE status IN ('active','blocked')")->fetchAll(PDO::FETCH_ASSOC) as $tenant){
  if(!(int)$settings['notifications_enabled'])break;
  if($tenant['status']!=='active' && !wsUpgradeAutoSuspended((int)$tenant['id']))continue;
  $sub=wsSaasSubscription((int)$tenant['id']);if(!$sub||!$sub['expires_at']||!$sub['whatsapp'])continue;
  $access=wsSaasAccessState($tenant);$expiry=(int)$access['expires_at'];
  $offsets=$access['is_trial']?['trial_60'=>-3600]:['before_5'=>-5*86400,'before_3'=>-3*86400,'due'=>0,'after_3'=>3*86400];
  foreach($offsets as $kind=>$offset){$rule=wsV17Rule($kind);if(!$rule['enabled'])continue;
   // Trials are tied to their exact deadline; only rental reminders use a clock.
   $due=$kind==='trial_60'?$expiry-3600:wsV17Due($expiry+$offset,$rule['send_time']?:'09:00');
   $end=$kind==='trial_60'?$expiry:wsSaasEndOfDay($due)+1;
   if(time()<$due||time()>=$end)continue;
   $db->prepare('INSERT OR IGNORE INTO ws_saas_notices(tenant_id,cycle,kind,created_at) VALUES(?,?,?,?)')->execute([$tenant['id'],(string)$sub['expires_at'],$kind,time()]);
  }
 }
 if(wsStatus($actor,true)['state']!=='open')return $result;
 $templates=array_replace(wsSaasTemplates(),json_decode($settings['templates_json'],true)?:[]);
 $q=$db->prepare("SELECT n.* FROM ws_saas_notices n LEFT JOIN ws17_rules r ON r.kind=n.kind WHERE n.state='pending' AND (n.kind='manual' OR (CAST(? AS INTEGER)=1 AND COALESCE(r.enabled,1)=1)) ORDER BY n.id LIMIT 100");$q->execute([(int)$settings['notifications_enabled']]);$jobs=$q->fetchAll(PDO::FETCH_ASSOC);
 foreach($jobs as $job){
  if($result['messages']>=10)break;
  if($job['kind']!=='manual'){ $rule=wsV17Rule($job['kind']); if(!$rule['enabled'])continue; }
  $sub=wsSaasSubscription((int)$job['tenant_id']);$s=$db->prepare('SELECT * FROM white_label_tenants WHERE id=?');$s->execute([$job['tenant_id']]);$tenant=$s->fetch(PDO::FETCH_ASSOC);
  if(!$sub||!$tenant||(!$sub['whatsapp'])||($job['kind']!=='paid'&&(string)$sub['expires_at']!==$job['cycle'])){$db->prepare("UPDATE ws_saas_notices SET state='cancelled' WHERE id=?")->execute([$job['id']]);continue;}
  $access=wsSaasAccessState($tenant);$kind=$job['kind'];
  $obsolete=($tenant['status']!=='active'&&!wsUpgradeAutoSuspended((int)$tenant['id'])&&$kind!=='paid');
  if($kind==='trial_60')$obsolete=$obsolete||!$access['is_trial']||time()>=(int)$access['expires_at'];
  if(in_array($kind,['trial_end','suspended'],true))$obsolete=$obsolete||$access['reason']!=='expired'||($kind==='trial_end')!==$access['is_trial'];
  if(in_array($kind,['before_5','before_3','due','after_3'],true)){
   $offset=['before_5'=>-5,'before_3'=>-3,'due'=>0,'after_3'=>3][$kind];
   $due=wsV17Due((int)$access['expires_at']+$offset*86400,wsV17Rule($kind)['send_time']?:'09:00');
   $obsolete=$obsolete||$access['is_trial']||time()>=wsSaasEndOfDay($due)+1;
   if(!$obsolete&&time()<$due)continue;
  }
  if($obsolete){$db->prepare("UPDATE ws_saas_notices SET state='cancelled' WHERE id=?")->execute([$job['id']]);continue;}
  $needsInvoice=in_array($kind,['manual','before_5','before_3','due','after_3'],true);
  if($needsInvoice&&!$plans)continue;
  $claim=$db->prepare("UPDATE ws_saas_notices SET state='sending',created_at=? WHERE id=? AND state='pending'");$claim->execute([time(),$job['id']]);if(!$claim->rowCount())continue;
  try{
   $phone=wsPhone($sub['whatsapp']);$order=null;
   if($needsInvoice){
    $planId=(int)$sub['plan_id'];$available=array_column($plans,'id');if(!in_array($planId,array_map('intval',$available),true))$planId=(int)$plans[0]['id'];
    $order=wsSaasCreateInvoice((int)$sub['tenant_id'],$planId);
   }
   $url='https://'.$tenant['subdomain'].'.webstream.com.br';$intent=$order?json_decode($order['fulfillment_json'],true):[];
   $message=wsRender(str_replace('\\n',"\n",$templates[$job['kind']]??''),['name'=>$tenant['name'],'plan'=>$intent['plan_name']??'WebStream','price'=>$order?'R$ '.number_format($order['amount_cents']/100,2,',','.'):'','expires_at'=>(new DateTimeImmutable('@'.(int)$access['expires_at']))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i'),'panel_url'=>$url,'pay_url'=>$order?'https://webstream.com.br/pagar/'.$order['public_token']:$url.'/renovar-assinatura.php']);
   if($order&&$order['pix_code'])$message.="\n\nPix copia e cola:\n".$order['pix_code'];
   wsSend($actor,$phone,$message,$order&&$order['qr_base64']?$order['qr_base64']:null);
   $db->prepare("UPDATE ws_saas_notices SET state='sent',sent_at=? WHERE id=?")->execute([time(),$job['id']]);$result['messages']++;
  }catch(Throwable $e){$db->prepare("UPDATE ws_saas_notices SET state='needs_review',error_code=? WHERE id=?")->execute([get_class($e),$job['id']]);}
 }
 return $result;
}
