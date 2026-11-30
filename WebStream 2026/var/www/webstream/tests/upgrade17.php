<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!getenv('WEBSTREAM_DB_FILE'))exit(1);
$_SERVER['HTTP_HOST']='webstream.com.br';
require_once dirname(__DIR__).'/includes/ws_saas_billing.php';
require_once dirname(__DIR__).'/includes/ws_otp.php';
panelStartSession();
function check17(bool $ok,string $name): void {if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name.PHP_EOL;}
panelEnsureAuthSchema();wsSaasSchema();wsV17Schema();$db=wsDb();
if(!$db->query("SELECT name FROM sqlite_master WHERE name='ws_disposable_test_marker'")->fetchColumn())throw new RuntimeException('Use o banco descartável de platform.php.');
$wallet=wsV17Wallet(100);$db->exec('UPDATE ws17_config SET reward_cents=2500');
$db->beginTransaction();wsV17AttachReferral(101,$wallet['code']);wsV17AttachReferral(100,$wallet['code']);$db->commit();
check17((int)$db->query('SELECT COUNT(*) FROM ws17_referrals WHERE tenant_id=100')->fetchColumn()===0,'self referral rejected');
$order=['id'=>'test17-order','state'=>'pending','subject_type'=>'saas','subject_id'=>101];
$db->beginTransaction();wsV17Reward($order);$db->commit();check17(wsV17Wallet(100)['balance']===0,'unpaid referral earns nothing');
$order['state']='paid';$db->beginTransaction();wsV17Reward($order);wsV17Reward($order);$db->commit();check17(wsV17Wallet(100)['balance']===2500,'verified referral credited exactly once');
$order['id']='test17-renewal';$db->beginTransaction();wsV17Reward($order);$db->commit();check17(wsV17Wallet(100)['balance']===2500,'renewals do not duplicate first-sale reward');
$actor=['tenant_id'=>0,'actor_type'=>'super_admin','actor_id'=>777];$credentials=panelEncryptSecret(json_encode(['pix_key'=>'fixture@example.test','name'=>'Fixture','city'=>'Sao Paulo']));
$db->prepare("INSERT INTO ws_gateways(tenant_id,actor_type,actor_id,provider,credentials_enc,enabled) VALUES(0,'super_admin',777,'pix_manual',?,1)")->execute([$credentials]);
$db->exec('UPDATE ws17_wallet SET use_credit=1 WHERE tenant_id=100');
$invoice=wsCreateOrder($actor,'saas',['id'=>100,'email'=>'test@example.test'],'fixture17',['id'=>1,'name'=>'Fixture','charge_amount'=>20],['provider'=>'pix_manual','fulfillment'=>['kind'=>'saas_subscription','days'=>30,'amount_cents'=>2000]]);
check17((int)$invoice['amount_cents']===100,'credit keeps minimum Pix amount');
check17((int)wsV17Wallet(100)['balance']===600,'remaining wallet balance preserved');
check17(json_decode($invoice['fulfillment_json'],true)['amount_cents']===100,'fulfillment snapshots discounted amount');
wsCreateOrder($actor,'saas',['id'=>100,'email'=>'test@example.test'],'fixture17',['id'=>1,'name'=>'Fixture','charge_amount'=>20],['provider'=>'pix_manual']);
check17((int)wsV17Wallet(100)['balance']===600,'invoice retry does not debit twice');
$db->exec('UPDATE ws17_wallet SET use_credit=1 WHERE tenant_id=100');$db->beginTransaction();wsV17ApplyCredit(100,500,'rollback-test');$db->rollBack();check17((int)wsV17Wallet(100)['balance']===600,'failed transaction restores wallet');
check17(wsSaasMessagingActor()['actor_type']!==$actor['actor_type'],'SaaS messaging independent from master');
check17(wsAccount(wsSaasMessagingActor(),true)['instance_name']!==wsAccount($actor,true)['instance_name'],'distinct Evolution instance');
check17(wsV17Period(60)==='Bimestral'&&wsV17Period(365)==='Anual','period labels');
$stamp=(new DateTimeImmutable('2026-11-14 21:00:00',new DateTimeZone('America/Sao_Paulo')))->getTimestamp();
check17((new DateTimeImmutable('@'.wsV17Due($stamp,'09:30')))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('H:i')==='09:30','schedule uses Brasilia');
try{wsV17Due($stamp,'25:99');check17(false,'invalid time');}catch(InvalidArgumentException $e){check17(true,'invalid time rejected');}
check17(wsUpgradeRequiresOtp(),'signup OTP mandatory');
$_SESSION['ws_signup_otp']=['phone_hash'=>wsUpgradeOtpHash('5511999999999'),'code_hash'=>wsUpgradeOtpHash('123456|5511999999999'),'expires'=>time()+600,'attempts'=>0];
check17(!wsUpgradeVerifyOtp('5511888888888','123456'),'OTP bound to phone');
check17(wsUpgradeVerifyOtp('5511999999999','123456'),'correct OTP accepted');
$_SESSION['ws_signup_otp']['attempts']=5;check17(!wsUpgradeVerifyOtp('5511999999999','123456'),'OTP attempt limit enforced');
echo "UPGRADE 1.7 REGRESSIONS PASSED; no external requests made.\n";
