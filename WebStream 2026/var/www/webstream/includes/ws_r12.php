<?php
declare(strict_types=1);
require_once __DIR__.'/ws_core.php';
function wsR12Schema(): void {
 static $done=false;if($done)return;
 $db=panelDb();
 $db->exec("CREATE TABLE IF NOT EXISTS ws_r12_config(id INTEGER PRIMARY KEY CHECK(id=1), evolution_url TEXT NOT NULL DEFAULT '', evolution_key_enc TEXT NOT NULL DEFAULT '')");
 $db->exec('INSERT OR IGNORE INTO ws_r12_config(id) VALUES(1)');
 $db->exec("CREATE TABLE IF NOT EXISTS ws_r12_requests(id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, actor_id INTEGER NOT NULL, kind TEXT NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'recebido', response TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)");
 $db->exec('CREATE INDEX IF NOT EXISTS ws_r12_requests_owner ON ws_r12_requests(tenant_id,actor_id,id)');
 $db->exec("CREATE TABLE IF NOT EXISTS ws_r12_schedule(tenant_id INTEGER NOT NULL,actor_type TEXT NOT NULL,actor_id INTEGER NOT NULL,rule_key TEXT NOT NULL,send_time TEXT NOT NULL DEFAULT '',offset_minutes INTEGER, PRIMARY KEY(tenant_id,actor_type,actor_id,rule_key))");
 $done=true;
}
function wsR12Admin(): array {
 panelStartSession();
 $current=panelCurrentUser();
 if(!$current||!panelIsSuperAdmin($current)||(int)($current['account_id']??0)!==(int)($_SESSION['admin_saas_id']??0)){http_response_code(403);exit('Sessão inválida.');}
 if(whiteLabelCurrentTenantId()!==0 || empty($_SESSION['admin_saas']) || empty($_SESSION['admin_saas_id'])) {http_response_code(403);exit('Acesso exclusivo da central SaaS.');}
 $q=panelDb()->prepare("SELECT * FROM panel_accounts WHERE id=? AND tenant_id=0 AND account_type='super_admin' AND status='active'");$q->execute([(int)$_SESSION['admin_saas_id']]);$user=$q->fetch(PDO::FETCH_ASSOC);
 if(!$user){http_response_code(403);exit('Sessão inválida.');}return $user;
}
function wsR12Due(int $expiry,array $rule): int {
 $offset=isset($rule['offset_minutes'])?(int)$rule['offset_minutes']*60:(int)($rule['offset']??0);
 $due=$expiry+$offset;$clock=(string)($rule['send_time']??'');
 if($clock!=='' && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$clock)){
  $date=(new DateTimeImmutable('@'.$due))->setTimezone(new DateTimeZone(date_default_timezone_get()));
  [$h,$m]=array_map('intval',explode(':',$clock));$due=$date->setTime($h,$m)->getTimestamp();
 }
 return $due;
}
function wsR12Schedule(array $actor): array {
 wsR12Schema();$q=panelDb()->prepare('SELECT rule_key,send_time,offset_minutes FROM ws_r12_schedule WHERE '.wsWhere());$q->execute(wsParams($actor));return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'rule_key');
}
function wsR12RequestCreate(array $actor,string $kind,string $title,string $body): void {
 if($actor['actor_type']!=='super_admin')throw new InvalidArgumentException('Somente o responsável pelo painel pode enviar solicitações.');
 $title=trim($title);$body=trim($body);
 if(!in_array($kind,['upgrade','melhoria','correcao'],true)||$title===''||strlen($title)>180||$body===''||strlen($body)>6000)throw new InvalidArgumentException('Preencha o tipo, o título (até 180 caracteres) e a descrição (até 6000).');
 wsR12Schema();$q=panelDb()->prepare('INSERT INTO ws_r12_requests(tenant_id,actor_id,kind,title,body,created_at,updated_at) VALUES(?,?,?,?,?,?,?)');$q->execute([$actor['tenant_id'],$actor['actor_id'],$kind,$title,$body,time(),time()]);
}
function wsR12Requests(array $actor): array {
 wsR12Schema();$q=panelDb()->prepare('SELECT * FROM ws_r12_requests WHERE tenant_id=? AND actor_id=? ORDER BY id DESC LIMIT 100');$q->execute([$actor['tenant_id'],$actor['actor_id']]);return $q->fetchAll(PDO::FETCH_ASSOC);
}
