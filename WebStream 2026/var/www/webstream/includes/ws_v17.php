<?php
declare(strict_types=1);
require_once __DIR__.'/ws_core.php';
function wsSaasMessagingActor(): array { return ['tenant_id'=>0,'actor_type'=>'saas_admin','actor_id'=>1]; }
function wsV17Schema(): void {
 static $done=false;if($done)return;$db=panelDb();
 $db->exec("CREATE TABLE IF NOT EXISTS ws17_rules(kind TEXT PRIMARY KEY,enabled INTEGER NOT NULL DEFAULT 1,send_time TEXT NOT NULL DEFAULT '')");
 $db->exec("CREATE TABLE IF NOT EXISTS ws17_config(id INTEGER PRIMARY KEY CHECK(id=1),reward_cents INTEGER NOT NULL DEFAULT 0)");
 $db->exec('INSERT OR IGNORE INTO ws17_config(id) VALUES(1)');
 $db->exec("CREATE TABLE IF NOT EXISTS ws17_wallet(tenant_id INTEGER PRIMARY KEY,code TEXT NOT NULL UNIQUE,balance INTEGER NOT NULL DEFAULT 0 CHECK(balance>=0),use_credit INTEGER NOT NULL DEFAULT 0)");
 $db->exec('CREATE TABLE IF NOT EXISTS ws17_referrals(tenant_id INTEGER PRIMARY KEY,referrer INTEGER NOT NULL,reward_cents INTEGER NOT NULL,order_id TEXT UNIQUE,created_at INTEGER NOT NULL)');
 $db->exec("CREATE TABLE IF NOT EXISTS ws17_ledger(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,amount INTEGER NOT NULL,kind TEXT NOT NULL,reference TEXT NOT NULL UNIQUE,created_at INTEGER NOT NULL)");
 $db->exec("CREATE TABLE IF NOT EXISTS ws17_withdrawals(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,amount INTEGER NOT NULL,pix TEXT NOT NULL,status TEXT NOT NULL DEFAULT 'pending',receipt TEXT NOT NULL DEFAULT '',created_at INTEGER NOT NULL)");
 $db->exec("CREATE TABLE IF NOT EXISTS ws17_files(news_id INTEGER PRIMARY KEY,name TEXT NOT NULL,body BLOB NOT NULL)");
 $done=true;
}
function wsV17Rule(string $kind): array {wsV17Schema();$q=panelDb()->prepare('SELECT * FROM ws17_rules WHERE kind=?');$q->execute([$kind]);return $q->fetch(PDO::FETCH_ASSOC)?:['enabled'=>1,'send_time'=>''];}
function wsV17Due(int $timestamp,string $clock): int {
 if($clock==='')return $timestamp;
 if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$clock))throw new InvalidArgumentException('Horário inválido.');
 [$h,$m]=array_map('intval',explode(':',$clock));return (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->setTime($h,$m)->getTimestamp();
}
function wsV17SaveRules(array $post): void {
 wsV17Schema();$rules=[];foreach(array_keys(wsSaasTemplates()) as $key){$clock=in_array($key,['before_5','before_3','due','after_3'],true)?(string)($post['rule_time'][$key]??''):'';wsV17Due(time(),$clock);$rules[]=[$key,isset($post['rule_enabled'][$key])?1:0,$clock];}
 $db=panelDb();$db->beginTransaction();try{foreach($rules as $r)$db->prepare('INSERT INTO ws17_rules(kind,enabled,send_time) VALUES(?,?,?) ON CONFLICT(kind) DO UPDATE SET enabled=excluded.enabled,send_time=excluded.send_time')->execute($r);$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}
}
function wsV17Wallet(int $id): array {wsV17Schema();$db=panelDb();$db->prepare('INSERT OR IGNORE INTO ws17_wallet(tenant_id,code) VALUES(?,?)')->execute([$id,bin2hex(random_bytes(16))]);$q=$db->prepare('SELECT * FROM ws17_wallet WHERE tenant_id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);}
function wsV17AttachReferral(int $id,string $code): void {
 if($code==='')return;$db=panelDb();$q=$db->prepare('SELECT tenant_id FROM ws17_wallet WHERE code=? AND tenant_id<>?');$q->execute([$code,$id]);$found=$q->fetchColumn();if($found===false)return;$ref=(int)$found;
 $amount=(int)$db->query('SELECT reward_cents FROM ws17_config WHERE id=1')->fetchColumn();
 $db->prepare('INSERT OR IGNORE INTO ws17_referrals(tenant_id,referrer,reward_cents,created_at) VALUES(?,?,?,?)')->execute([$id,$ref,$amount,time()]);
}
// Executada dentro da mesma transação que confirma a renovação, nunca pelo navegador.
function wsV17Reward(array $order): void {
 if($order['state']!=='paid'||$order['subject_type']!=='saas')return;
 $db=panelDb();$q=$db->prepare('SELECT * FROM ws17_referrals WHERE tenant_id=? AND order_id IS NULL');$q->execute([$order['subject_id']]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r)return;
 $q=$db->prepare('UPDATE ws17_referrals SET order_id=? WHERE tenant_id=? AND order_id IS NULL');$q->execute([$order['id'],$r['tenant_id']]);if(!$q->rowCount())return;
 $db->prepare('UPDATE ws17_wallet SET balance=balance+? WHERE tenant_id=?')->execute([$r['reward_cents'],$r['referrer']]);
 $db->prepare("INSERT INTO ws17_ledger(tenant_id,amount,kind,reference,created_at) VALUES(?,?,'reward',?,?)")->execute([$r['referrer'],$r['reward_cents'],'reward:'.$order['id'],time()]);
}
// Chamado dentro da transação de criação da fatura, antes de qualquer chamada externa.
function wsV17ApplyCredit(int $tenant,int $amount,string $order): int {
 $db=panelDb();$db->prepare('UPDATE ws17_wallet SET use_credit=use_credit WHERE tenant_id=?')->execute([$tenant]);$q=$db->prepare('SELECT balance,use_credit FROM ws17_wallet WHERE tenant_id=?');$q->execute([$tenant]);$w=$q->fetch(PDO::FETCH_ASSOC);$credit=$w&&$w['use_credit']?min((int)$w['balance'],max(0,$amount-100)):0;
 if(!$credit)return 0;
 $db->prepare('UPDATE ws17_wallet SET balance=balance-?,use_credit=0 WHERE tenant_id=?')->execute([$credit,$tenant]);
 $db->prepare("INSERT INTO ws17_ledger(tenant_id,amount,kind,reference,created_at) VALUES(?,?,'invoice',?,?)")->execute([$tenant,-$credit,'invoice:'.$order,time()]);return $credit;
}
function wsV17Period(int $days): string {return [30=>'Mensal',60=>'Bimestral',90=>'Trimestral',180=>'Semestral',365=>'Anual',360=>'Anual'][$days]??$days.' dias';}
