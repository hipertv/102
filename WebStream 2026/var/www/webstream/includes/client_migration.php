<?php
declare(strict_types=1);
require_once __DIR__.'/panel_db.php';
require_once __DIR__.'/security.php';
require_once __DIR__.'/resellers.php';
require_once __DIR__.'/client_ownership.php';
require_once __DIR__.'/xuione_api.php';
require_once __DIR__.'/settings.php';

function panelEnsureClientMigrationSchema(): void
{
    static $done=false; if($done)return; $db=panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS client_migrations(
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL DEFAULT 0, actor_username TEXT NOT NULL DEFAULT '',
      target_reseller_id INTEGER, target_reseller_name TEXT NOT NULL DEFAULT '', target_server_id INTEGER NOT NULL, target_plan_id INTEGER NOT NULL,
      status TEXT NOT NULL DEFAULT 'queued', total INTEGER NOT NULL DEFAULT 0, processed INTEGER NOT NULL DEFAULT 0, success_count INTEGER NOT NULL DEFAULT 0, failed_count INTEGER NOT NULL DEFAULT 0,
      created_at TEXT NOT NULL, updated_at TEXT NOT NULL, completed_at TEXT
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS client_migration_items(
      id INTEGER PRIMARY KEY AUTOINCREMENT, migration_id INTEGER NOT NULL, source_host TEXT NOT NULL DEFAULT '', source_username TEXT NOT NULL, source_password_enc TEXT NOT NULL DEFAULT '',
      target_password_enc TEXT NOT NULL DEFAULT '', remote_line_id TEXT NOT NULL DEFAULT '', client_id INTEGER, status TEXT NOT NULL DEFAULT 'queued', error TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
      FOREIGN KEY(migration_id) REFERENCES client_migrations(id) ON DELETE CASCADE
    )");
    $cols = $db->query('PRAGMA table_info(client_migration_items)')->fetchAll() ?: [];
    $known=[]; foreach($cols as $c)$known[(string)($c['name']??'')]=true;
    if(!isset($known['source_password_enc'])) $db->exec("ALTER TABLE client_migration_items ADD COLUMN source_password_enc TEXT NOT NULL DEFAULT ''");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_client_migration_items_job ON client_migration_items(migration_id,status,id)');
    $done=true;
}

function panelMigrationActorKey(array $user): array
{
    return ['type'=>(string)($user['account_type']??'reseller'),'id'=>(int)($user['account_id']??0),'username'=>(string)($user['username']??'')];
}

function panelMigrationAccessibleServers(array $user): array
{
    if(panelIsSuperAdmin($user)) return panelDb()->query("SELECT * FROM servers WHERE tenant_id=:tenant_id AND status='active' AND connection_ok=1 ORDER BY sort_order,id")->fetchAll()?:[];
    $ids=resellerAccessibleServerIds((int)($user['account_id']??0)); if(!$ids)return[];
    $ph=implode(',',array_fill(0,count($ids),'?'));$st=panelDb()->prepare("SELECT * FROM servers WHERE id IN ($ph) AND status='active' AND connection_ok=1 ORDER BY sort_order,id");
    foreach($ids as $i=>$id)$st->bindValue($i+1,$id,PDO::PARAM_INT);$st->execute();return $st->fetchAll()?:[];
}

function panelMigrationAccessibleOwners(array $user): array
{
    if(panelIsSuperAdmin($user)){
        $rows=panelDb()->query("SELECT id,username,master_reseller_id FROM resellers ORDER BY username LIMIT 5000")->fetchAll()?:[];
        array_unshift($rows,['id'=>0,'username'=>panelPrimaryUsername(),'master_reseller_id'=>null]); return $rows;
    }
    $root=(int)($user['account_id']??0); if($root<=0)return[];
    $st=panelDb()->prepare("WITH RECURSIVE tree(id) AS (SELECT id FROM resellers WHERE id=:root UNION ALL SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id) SELECT id,username,master_reseller_id FROM resellers WHERE id IN (SELECT id FROM tree) ORDER BY CASE WHEN id=:root2 THEN 0 ELSE 1 END, username");
    $st->execute([':root'=>$root,':root2'=>$root]); return $st->fetchAll()?:[];
}

function panelMigrationParseUrls(string $text): array
{
    $lines=preg_split('/\R+/',trim($text))?:[];$out=[];$seen=[];
    foreach($lines as $line){$line=trim($line);if($line==='')continue;if(count($out)>=100)break;
        if(!filter_var($line,FILTER_VALIDATE_URL))continue;$parts=parse_url($line);if(!is_array($parts))continue;$scheme=strtolower((string)($parts['scheme']??''));if(!in_array($scheme,['http','https'],true))continue;
        parse_str((string)($parts['query']??''),$q);$u=trim((string)($q['username']??$q['user']??''));$p=trim((string)($q['password']??$q['pass']??''));if($u===''||$p==='')continue;
        $host=(string)($parts['host']??'');$port=isset($parts['port'])?':'.(int)$parts['port']:'';$key=mb_strtolower($host.'|'.$u,'UTF-8');if(isset($seen[$key]))continue;$seen[$key]=true;
        $out[]=['host'=>$host.$port,'username'=>$u,'password'=>$p];
    }
    return $out;
}

function panelMigrationCanUseOwner(array $user,int $ownerId): bool
{
    if(panelIsSuperAdmin($user)) return $ownerId===0 || (bool)panelDb()->query('SELECT 1 FROM resellers WHERE id='.(int)$ownerId.' LIMIT 1')->fetchColumn();
    return in_array($ownerId,panelClientAccessibleResellerIds($user),true);
}

function panelMigrationCanUseServer(array $user,int $serverId): bool
{
    if(panelIsSuperAdmin($user))return (bool)panelGetServer($serverId);
    return resellerCanAccessServer((int)($user['account_id']??0),$serverId);
}

function panelMigrationExpiry(array $line,array $plan): string
{
    $raw=$line['exp_date']??$line['expires_at']??'';
    if(is_numeric($raw)&&(int)$raw>0)return date('Y-m-d H:i:s',(int)$raw);
    if(trim((string)$raw)!==''){$t=strtotime((string)$raw);if($t!==false)return date('Y-m-d H:i:s',$t);}
    $value=max(1,(int)($plan['duration_value']??30));$unit=(string)($plan['duration_unit']??'days');$map=['minutes'=>'minutes','hours'=>'hours','days'=>'days','months'=>'months','years'=>'years'];$u=$map[$unit]??'days';
    return (new DateTimeImmutable('now'))->modify('+'.$value.' '.$u)->format('Y-m-d H:i:s');
}
