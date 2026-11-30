<?php
declare(strict_types=1);
require_once __DIR__.'/panel_db.php';
function wsEnsureSaasSchema(): void {
 static $done=false; if($done)return;
 panelDb()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS saas_trials (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tenant_id INTEGER NOT NULL,
    ip_address TEXT NOT NULL,
    email TEXT NOT NULL,
    created_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active'
)
SQL
 );
 panelDb()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS saas_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tenant_id INTEGER NOT NULL,
    customer_name TEXT NOT NULL,
    email TEXT NOT NULL,
    plan TEXT NOT NULL DEFAULT 'trial',
    status TEXT NOT NULL DEFAULT 'active',
    expires_at TEXT,
    created_at TEXT NOT NULL
)
SQL
 );
 panelDb()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS saas_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tenant_id INTEGER,
    action TEXT NOT NULL,
    details TEXT DEFAULT '',
    created_at TEXT NOT NULL
)
SQL
 );
 panelDb()->exec('CREATE UNIQUE INDEX IF NOT EXISTS ws_saas_trial_ip ON saas_trials(ip_address)');
 $done=true;
}

function wsSaasSchema(): void {
 static $done=false;if($done)return;wsEnsureSaasSchema();$db=panelDb();
 $db->exec("CREATE TABLE IF NOT EXISTS ws_saas_plans(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL,amount_cents INTEGER NOT NULL CHECK(amount_cents>0),duration_days INTEGER NOT NULL CHECK(duration_days BETWEEN 1 AND 3660),description TEXT NOT NULL DEFAULT '',active INTEGER NOT NULL DEFAULT 0)");
 $db->exec("CREATE TABLE IF NOT EXISTS ws_saas_subscriptions(tenant_id INTEGER PRIMARY KEY,plan_id INTEGER NOT NULL DEFAULT 0,expires_at INTEGER,email TEXT NOT NULL DEFAULT '',whatsapp TEXT NOT NULL DEFAULT '',updated_at INTEGER NOT NULL DEFAULT 0)");
 $db->exec("CREATE TABLE IF NOT EXISTS ws_saas_settings(id INTEGER PRIMARY KEY CHECK(id=1),merchant_id INTEGER NOT NULL DEFAULT 0,notifications_enabled INTEGER NOT NULL DEFAULT 0,templates_json TEXT NOT NULL DEFAULT '{}')");
 $db->exec("INSERT OR IGNORE INTO ws_saas_settings(id) VALUES(1)");
 $db->exec("CREATE TABLE IF NOT EXISTS ws_saas_notices(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,cycle TEXT NOT NULL,kind TEXT NOT NULL,state TEXT NOT NULL DEFAULT 'pending',created_at INTEGER NOT NULL,sent_at INTEGER,error_code TEXT NOT NULL DEFAULT '',UNIQUE(tenant_id,cycle,kind))");
 if(!(int)$db->query('SELECT COUNT(*) FROM ws_saas_plans')->fetchColumn()){
  $s=$db->prepare('INSERT INTO ws_saas_plans(name,amount_cents,duration_days,description,active) VALUES(?,?,?,?,?)');
  $s->execute(['Mensal',10000,30,'Seu painel WebStream com gestão de clientes, revendas e integrações.',1]);
  $s->execute(['Trimestral',28500,90,'Plano trimestral — rascunho para revisão.',0]);
  $s->execute(['Semestral',54000,180,'Plano semestral — rascunho para revisão.',0]);
 }
 // Novos períodos são rascunhos: o administrador revisa valores antes de publicar.
 $base=(int)$db->query('SELECT amount_cents FROM ws_saas_plans ORDER BY duration_days,id LIMIT 1')->fetchColumn();
 foreach([[60,'Bimestral',2],[365,'Anual',12]] as [$days,$name,$factor]){
  $db->prepare('INSERT INTO ws_saas_plans(name,amount_cents,duration_days,description,active) SELECT ?,?,?,?,0 WHERE NOT EXISTS(SELECT 1 FROM ws_saas_plans WHERE duration_days=?)')->execute([$name,max(100,$base*$factor),$days,'Rascunho: revise o preço antes de ativar.',$days]);
 }
 $done=true;
}
/** INTEGER SQLite também aceita TEXT; um prefixo numérico não é um prazo válido. */
function wsSaasCanonicalExpiry(mixed $value): ?int {
 if($value===null)return null;
 if(is_int($value))return $value>0?$value:0;
 if(!is_string($value)||!preg_match('/^[0-9]+$/D',$value))return 0;
 $digits=ltrim($value,'0');if($digits==='')return 0;
 $limit=(string)PHP_INT_MAX;
 if(strlen($digits)>strlen($limit)||(strlen($digits)===strlen($limit)&&strcmp($digits,$limit)>0))return 0;
 return (int)$digits;
}
/** Datas legadas são locais de São Paulo, sem aceitar expressões relativas. */
function wsSaasLegacyExpiry(?string $value): ?int {
 $value=trim((string)$value);if($value==='')return null;
 if(str_contains($value,"\0"))return 0;
 $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('America/Sao_Paulo'));
 $errors=DateTimeImmutable::getLastErrors();
 if(!$date || ($errors!==false && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d H:i:s')!==$value)return 0;
 return $date->getTimestamp();
}
function wsSaasSubscription(int $tenantId): ?array {
 wsSaasSchema();$db=panelDb();$s=$db->prepare('SELECT * FROM ws_saas_subscriptions WHERE tenant_id=?');$s->execute([$tenantId]);$row=$s->fetch(PDO::FETCH_ASSOC);if($row){$row['expires_at']=wsSaasCanonicalExpiry($row['expires_at']);return $row;}
 $s=$db->prepare('SELECT id FROM white_label_tenants WHERE id=?');$s->execute([$tenantId]);if($tenantId<=0||!$s->fetchColumn())return null;
 $s=$db->prepare('SELECT email,expires_at FROM saas_trials WHERE tenant_id=? ORDER BY id DESC LIMIT 1');$s->execute([$tenantId]);$trial=$s->fetch(PDO::FETCH_ASSOC);
 $expires=wsSaasLegacyExpiry($trial['expires_at']??null);
 $email=(string)($trial['email']??'');$phone='';
 // Compatibilidade de aluguéis anteriores: recuperar somente um vencimento
 // efetivamente registrado; nunca criar dias grátis ou licença sem prazo.
 if($expires===null){
  $s=$db->prepare("SELECT email,expires_at FROM saas_orders WHERE tenant_id=? AND status IN ('active','paid') AND expires_at IS NOT NULL AND expires_at<>'' ORDER BY id DESC LIMIT 1");
  $s->execute([$tenantId]);$legacy=$s->fetch(PDO::FETCH_ASSOC);
  if($legacy){$expires=wsSaasLegacyExpiry($legacy['expires_at']);$email=(string)($legacy['email']??$email);}
 }
 if($email==='' && $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='panel_accounts'")->fetchColumn()){
  $s=$db->prepare("SELECT email FROM panel_accounts WHERE tenant_id=? AND account_type='super_admin' ORDER BY id LIMIT 1");
  $s->execute([$tenantId]);$email=(string)($s->fetchColumn()?:'');
 }

 $s=$db->prepare("SELECT details FROM saas_logs WHERE tenant_id=? AND action='tenant_created' ORDER BY id DESC LIMIT 1");$s->execute([$tenantId]);$details=json_decode((string)$s->fetchColumn(),true);if(is_array($details))$phone=(string)($details['whatsapp']??'');
 $db->prepare('INSERT OR IGNORE INTO ws_saas_subscriptions(tenant_id,expires_at,email,whatsapp,updated_at) VALUES(?,?,?,?,?)')->execute([$tenantId,$expires,$email,$phone,time()]);
 $s=$db->prepare('SELECT * FROM ws_saas_subscriptions WHERE tenant_id=?');$s->execute([$tenantId]);$row=$s->fetch(PDO::FETCH_ASSOC);if($row)$row['expires_at']=wsSaasCanonicalExpiry($row['expires_at']);return $row?:null;
}
function wsSaasExpired(int $tenantId): bool {
 $subscription=wsSaasSubscription($tenantId);return $subscription && $subscription['expires_at']!==null && (int)$subscription['expires_at']<=time();
}
function wsSaasPlans(bool $all=false): array {wsSaasSchema();return panelDb()->query('SELECT * FROM ws_saas_plans'.($all?'':' WHERE active=1').' ORDER BY duration_days,id')->fetchAll(PDO::FETCH_ASSOC);}

/** Fim do dia de vencimento do aluguel, no fuso comercial. */
function wsSaasEndOfDay(int $timestamp): int {
 return (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->setTime(23,59,59)->getTimestamp();
}
