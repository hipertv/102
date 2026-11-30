<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
// Execute the real worker with an in-memory database and isolated network/payment stubs.
$src=file_get_contents(dirname(__DIR__).'/includes/ws_saas_billing.php');$tokens=token_get_all($src);
for($i=0;$i<count($tokens);$i++)if(is_array($tokens[$i])&&$tokens[$i][0]===T_FUNCTION){$j=$i+1;while(is_array($tokens[$j])&&$tokens[$j][0]===T_WHITESPACE)$j++;if(($tokens[$j][1]??'')!=='wsSaasWorker')continue;$code='';$depth=0;$started=false;for(;$i<count($tokens);$i++){$t=$tokens[$i];$code.=is_array($t)?$t[1]:$t;if($t==='{'){$depth++;$started=true;}if($t==='}'&&--$depth===0&&$started)break;}eval($code);}
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$GLOBALS['db']=$db;$GLOBALS['enabled']=0;$GLOBALS['sent']=0;$GLOBALS['expiry']=time()+3*86400;
$db->exec("CREATE TABLE ws_orders(tenant_id,actor_type,actor_id,subject_type,provider,state);CREATE TABLE white_label_tenants(id INTEGER,name,subdomain,status);INSERT INTO white_label_tenants VALUES(1,'Fixture','fixture','active');CREATE TABLE ws_saas_notices(id INTEGER PRIMARY KEY,tenant_id,cycle,kind,state DEFAULT 'pending',created_at,sent_at,error_code DEFAULT '',UNIQUE(tenant_id,cycle,kind));CREATE TABLE ws17_rules(kind PRIMARY KEY,enabled,send_time);");
function panelDb(){return $GLOBALS['db'];}function whiteLabelCurrentTenantId(){return 0;}function wsSaasSchema(){}function wsSchema(){}function wsV17Schema(){}function wsSaasFulfill(){return 0;}function wsPollPayments($a){return 0;}function wsSaasSuspendExpired(){return 0;}
function wsSaasSettings(){return ['notifications_enabled'=>$GLOBALS['enabled'],'templates_json'=>'{}'];}function wsSaasMessagingActor(){return ['actor_type'=>'saas_admin'];}function wsStatus($a,$f){return ['state'=>$GLOBALS['online']??'open'];}function wsSaasPlans(){return $GLOBALS['plans']??[['id'=>1]];}function wsUpgradeAutoSuspended($id){return false;}
function wsSaasSubscription($id){return ['tenant_id'=>1,'expires_at'=>$GLOBALS['expiry'],'whatsapp'=>'5511999999999','plan_id'=>1];}function wsSaasAccessState($t){return ['is_trial'=>$GLOBALS['trial']??false,'expires_at'=>$GLOBALS['expiry'],'reason'=>($GLOBALS['expiry']<=time()?'expired':'active')];}function wsSaasEndOfDay($t){return strtotime(date('Y-m-d',$t).' 23:59:59');}
function wsV17Rule($k){$q=panelDb()->prepare('SELECT * FROM ws17_rules WHERE kind=?');$q->execute([$k]);return $q->fetch(PDO::FETCH_ASSOC)?:['enabled'=>1,'send_time'=>''];}function wsV17Due($t,$c){return $t;}function wsSaasTemplates(){return ['manual'=>'Fatura {pay_url}','before_3'=>'Aviso {pay_url}'];}function wsPhone($p){return $p;}function wsSaasCreateInvoice($t,$p){return ['fulfillment_json'=>'{}','amount_cents'=>100,'public_token'=>'fixture','pix_code'=>'','qr_base64'=>''];}function wsRender($m,$v){return $m;}function wsSend($a,$p,$m,$q){if($a['actor_type']!=='saas_admin')throw new RuntimeException('Wrong sender');$GLOBALS['sent']++;}
function assertSchedule($ok,$message){if(!$ok)throw new RuntimeException('FAIL '.$message);echo 'PASS '.$message.PHP_EOL;}
$db->prepare("INSERT INTO ws_saas_notices(tenant_id,cycle,kind,created_at) VALUES(1,?,'manual',?)")->execute([(string)$GLOBALS['expiry'],time()]);
$r=wsSaasWorker(true);assertSchedule($r['messages']===1,'manual sends with automatic notifications disabled');
wsSaasWorker(true);assertSchedule($GLOBALS['sent']===1,'manual queue retry is idempotent');
$GLOBALS['enabled']=1;$db->exec("INSERT INTO ws17_rules VALUES('before_3',0,'')");wsSaasWorker(true);assertSchedule($GLOBALS['sent']===1,'unchecked reminder does not send');
$db->exec("UPDATE ws17_rules SET enabled=1 WHERE kind='before_3'");wsSaasWorker(true);assertSchedule($GLOBALS['sent']===2,'enabled reminder sends');
wsSaasWorker(true);assertSchedule($GLOBALS['sent']===2,'automatic reminder deduplicated');
wsSaasWorker(false);assertSchedule($GLOBALS['sent']===2,'dry run never sends');
// Event clocks from older settings must never delay event messages.
$GLOBALS['trial']=true;$GLOBALS['expiry']=time()+1800;
$db->exec("INSERT INTO ws17_rules VALUES('trial_60',1,'23:59')");
$GLOBALS['online']='close';$before=$GLOBALS['sent'];wsSaasWorker(true);
assertSchedule($GLOBALS['sent']===$before,'offline connection never sends');
assertSchedule((int)$db->query("SELECT COUNT(*) FROM ws_saas_notices WHERE kind='trial_60' AND state='pending'")->fetchColumn()===1,'trial reminder queued even when disconnected');
$GLOBALS['online']='open';wsSaasWorker(true);
assertSchedule($GLOBALS['sent']===$before+1,'trial last-hour event ignores old manual clock');
$GLOBALS['expiry']=time()-20;
$db->prepare("INSERT INTO ws_saas_notices(tenant_id,cycle,kind,created_at) VALUES(1,?,'trial_60',?)")->execute([(string)$GLOBALS['expiry'],time()]);
wsSaasWorker(true);assertSchedule($GLOBALS['sent']===$before+1,'stale trial reminder cancelled after expiry');
$db->exec("INSERT INTO ws17_rules VALUES('paid',1,'23:59')");
$db->prepare("INSERT INTO ws_saas_notices(tenant_id,cycle,kind,created_at) VALUES(1,'payment:test','paid',?)")->execute([time()]);
$GLOBALS['plans']=[];wsSaasWorker(true);
assertSchedule($GLOBALS['sent']===$before+2,'payment confirmation ignores clock and works without active sales plans');
wsSaasWorker(true);assertSchedule($GLOBALS['sent']===$before+2,'payment confirmation not duplicated');
echo "SAAS SCHEDULER REGRESSIONS PASSED; no external requests made.\n";
