<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!getenv('WEBSTREAM_DB_FILE'))exit('Use somente banco descartável de platform.php.');
$_SERVER['HTTP_HOST']='webstream.com.br';
require_once dirname(__DIR__).'/includes/ws_saas_billing.php';
$db=panelDb();if(!$db->query("SELECT name FROM sqlite_master WHERE name='ws_disposable_test_marker'")->fetchColumn())throw new RuntimeException('Disposable database required');
function verify($ok,$label){if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
wsSaasSchema();wsSchema();wsV17Schema();panelEnsureAuthSchema();
function tenantFixture(string $name,int $expiry,bool $trial=false): array{
 $db=panelDb();$db->prepare("INSERT INTO white_label_tenants(name,subdomain,status) VALUES(?,?,'active')")->execute([$name,$name]);$id=(int)$db->lastInsertId();
 $db->prepare('INSERT INTO ws_saas_subscriptions(tenant_id,plan_id,expires_at,email,whatsapp) VALUES(?,?,?,?,?)')->execute([$id,$trial?0:1,$expiry,'fixture@example.test','5511999999999']);
 if($trial)$db->prepare("INSERT INTO saas_trials(tenant_id,ip_address,email,created_at,expires_at,status) VALUES(?,?,?,datetime('now'),?,'active')")->execute([$id,'fixture-'.$id,'fixture@example.test',date('Y-m-d H:i:s',$expiry)]);
 return ['id'=>$id,'status'=>'active','name'=>$name,'subdomain'=>$name];
}
$base=strtotime('2026-11-14 10:30:00 America/Sao_Paulo');$end=strtotime('2026-11-14 23:59:59 America/Sao_Paulo');
$t=tenantFixture('r21-cutoff',$base);verify(wsSaasAccessState($t,$end-1)['allowed'],'paid rental allowed through 23:59');verify(!wsSaasAccessState($t,$end+1)['allowed'],'paid rental expires after due-date end');
$trial=tenantFixture('r21-trial',$base,true);verify(wsSaasAccessState($trial,$base-1)['allowed'],'trial valid before exact deadline');verify(!wsSaasAccessState($trial,$base)['allowed'],'trial expires at exact deadline without end-of-day extension');
$expired=tenantFixture('r21-expired',time()-3*86400);$trialExpired=tenantFixture('r21-trial-expired',time()-30,true);
wsSaasSuspendExpired();wsSaasSuspendExpired();
$q=$db->prepare("SELECT COUNT(*) FROM ws_saas_notices WHERE tenant_id=? AND kind=? AND state='pending'");$q->execute([$expired['id'],'suspended']);verify((int)$q->fetchColumn()===1,'suspension notice durably queued once without WhatsApp');$q->execute([$trialExpired['id'],'trial_end']);verify((int)$q->fetchColumn()===1,'trial-end notice durably queued once');
$manual=tenantFixture('r21-manual',time()-3*86400);wsSaasAdminTenantAction($manual['id'],'block');
$ref=wsV17Wallet($t['id']);$db->exec('UPDATE ws17_config SET reward_cents=1500 WHERE id=1');wsV17AttachReferral($expired['id'],$ref['code']);
function paidFixture(int $id,string $oid): void{
 $db=panelDb();$db->prepare("INSERT INTO ws_orders(id,public_token,tenant_id,actor_type,actor_id,subject_type,subject_id,cycle,plan_id,provider,amount_cents,state,created_at,fulfillment_json) VALUES(?,?,0,'super_admin',1,'saas',?,?,1,'mercadopago',10000,'paid',?,?)")->execute([$oid,'token-'.$oid,$id,'fixture-'.$oid,time(),json_encode(['kind'=>'saas_subscription','days'=>30,'amount_cents'=>10000])]);
}
paidFixture($expired['id'],'r21-paid');paidFixture($manual['id'],'r21-manual-paid');
verify(wsSaasFulfill()===2,'confirmed paid invoices fulfilled');verify(wsSaasFulfill()===0,'payment fulfillment idempotent');
$q=$db->prepare('SELECT status FROM white_label_tenants WHERE id=?');$q->execute([$expired['id']]);verify($q->fetchColumn()==='active','automatic suspension reactivated after payment');$q->execute([$manual['id']]);verify($q->fetchColumn()==='blocked','manual administrative block preserved after payment');
$sub=wsSaasSubscription($expired['id']);verify(date('H:i:s',(int)$sub['expires_at'])==='23:59:59','renewal records end-of-day expiry');
verify((int)wsV17Wallet($t['id'])['balance']===1500,'referral reward credited once with payment');
$q=$db->prepare("SELECT COUNT(*) FROM ws_saas_notices WHERE tenant_id=? AND kind='paid'");$q->execute([$expired['id']]);verify((int)$q->fetchColumn()===1,'single payment confirmation queued');
wsV17SaveRules(['rule_enabled'=>array_fill_keys(array_keys(wsSaasTemplates()),1),'rule_time'=>['trial_60'=>'23:59','trial_end'=>'23:59','suspended'=>'23:59','paid'=>'23:59','before_3'=>'14:25']]);
foreach(['trial_60','trial_end','suspended','paid'] as $k)verify(wsV17Rule($k)['send_time']==='','event clock rejected for '.$k);
verify(wsV17Rule('before_3')['send_time']==='14:25','paid reminder clock retained');
verify(wsV17Due($end-3*86400,'14:25')===strtotime('2026-11-11 14:25:00 America/Sao_Paulo'),'reminder scheduled in Brasilia time');
echo "SAAS EVENT REGRESSIONS PASSED; no external requests.\n";
