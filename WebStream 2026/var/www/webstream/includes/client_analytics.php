<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/client_ownership.php';
require_once __DIR__ . '/resellers.php';

function panelEnsureClientAnalyticsSchema(): void
{
    static $done = false;
    if ($done) return;

    panelEnsureClientOwnershipSchema();
    panelEnsureResellersSchema();
    $db = panelDb();

    $db->exec("CREATE TABLE IF NOT EXISTS client_delete_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id INTEGER NOT NULL DEFAULT 0,
        reseller_id INTEGER,
        reseller_name TEXT NOT NULL DEFAULT '',
        server_id INTEGER NOT NULL DEFAULT 0,
        plan_id INTEGER NOT NULL DEFAULT 0,
        username TEXT NOT NULL DEFAULT '',
        is_test INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT '',
        connections INTEGER NOT NULL DEFAULT 0,
        expires_at TEXT NOT NULL DEFAULT '',
        client_created_at TEXT NOT NULL DEFAULT '',
        actor_account_type TEXT NOT NULL DEFAULT '',
        actor_account_id INTEGER NOT NULL DEFAULT 0,
        actor_username TEXT NOT NULL DEFAULT '',
        source TEXT NOT NULL DEFAULT 'single',
        deleted_at TEXT NOT NULL
    )");
    $deleteCols=[];
    foreach ($db->query('PRAGMA table_info(client_delete_log)')->fetchAll() ?: [] as $col) {
        $deleteCols[(string)($col['name'] ?? '')]=true;
    }
    if (!isset($deleteCols['client_created_at'])) {
        $db->exec("ALTER TABLE client_delete_log ADD COLUMN client_created_at TEXT NOT NULL DEFAULT ''");
    }

    $db->exec('CREATE INDEX IF NOT EXISTS idx_client_delete_log_owner ON client_delete_log(reseller_id,deleted_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_client_delete_log_server ON client_delete_log(server_id,deleted_at)');

    $db->exec("CREATE TABLE IF NOT EXISTS client_mass_delete_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        actor_account_type TEXT NOT NULL,
        actor_account_id INTEGER NOT NULL,
        actor_username TEXT NOT NULL DEFAULT '',
        config_json TEXT NOT NULL DEFAULT '{}',
        total INTEGER NOT NULL DEFAULT 0,
        processed INTEGER NOT NULL DEFAULT 0,
        success INTEGER NOT NULL DEFAULT 0,
        failed INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS client_mass_delete_items (
        job_id INTEGER NOT NULL,
        client_id INTEGER NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',
        error TEXT NOT NULL DEFAULT '',
        updated_at TEXT NOT NULL,
        PRIMARY KEY(job_id,client_id),
        FOREIGN KEY(job_id) REFERENCES client_mass_delete_jobs(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mass_delete_items_status ON client_mass_delete_items(job_id,status,client_id)');

    $done = true;
}

function panelLogClientDeletion(array $client, ?array $actor = null, string $source = 'single'): void
{
    panelEnsureClientAnalyticsSchema();
    $actor ??= panelCurrentUser(false) ?? [];

    $st = panelDb()->prepare("INSERT INTO client_delete_log(
        client_id,reseller_id,reseller_name,server_id,plan_id,username,is_test,status,
        connections,expires_at,client_created_at,actor_account_type,actor_account_id,actor_username,source,deleted_at
    ) VALUES(
        :client_id,:reseller_id,:reseller_name,:server_id,:plan_id,:username,:is_test,:status,
        :connections,:expires_at,:client_created_at,:actor_type,:actor_id,:actor_username,:source,:deleted_at
    )");
    $st->execute([
        ':client_id'=>(int)($client['id'] ?? 0),
        ':reseller_id'=>isset($client['reseller_id']) && (int)$client['reseller_id'] > 0 ? (int)$client['reseller_id'] : null,
        ':reseller_name'=>(string)($client['reseller_name'] ?? panelPrimaryUsername()),
        ':server_id'=>(int)($client['server_id'] ?? 0),
        ':plan_id'=>(int)($client['plan_id'] ?? 0),
        ':username'=>(string)($client['username'] ?? ''),
        ':is_test'=>(int)($client['is_test'] ?? 0),
        ':status'=>(string)($client['status'] ?? ''),
        ':connections'=>(int)($client['connections'] ?? 0),
        ':expires_at'=>(string)($client['expires_at'] ?? ''),
        ':client_created_at'=>(string)($client['created_at'] ?? ''),
        ':actor_type'=>(string)($actor['account_type'] ?? ''),
        ':actor_id'=>(int)($actor['account_id'] ?? 0),
        ':actor_username'=>(string)($actor['username'] ?? ''),
        ':source'=>$source,
        ':deleted_at'=>date('Y-m-d H:i:s'),
    ]);
}

function panelAnalyticsAllowedResellers(?array $user = null): array
{
    panelEnsureClientAnalyticsSchema();
    $user ??= panelCurrentUser(false);
    $db = panelDb();

    if (!$user) return [];

    if (panelIsSuperAdmin($user)) {
        $rows = $db->query("WITH RECURSIVE tree(id,username,master_reseller_id,depth,path) AS (
            SELECT id,username,master_reseller_id,1,','||id||',' FROM resellers WHERE master_reseller_id IS NULL
            UNION ALL
            SELECT r.id,r.username,r.master_reseller_id,t.depth+1,t.path||r.id||','
            FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
            WHERE instr(t.path,','||r.id||',')=0
        ) SELECT id,username,master_reseller_id,depth FROM tree ORDER BY depth,username")->fetchAll() ?: [];
        return $rows;
    }

    $root = (int)($user['account_id'] ?? 0);
    if ($root <= 0) return [];
    $st = $db->prepare("WITH RECURSIVE tree(id,username,master_reseller_id,depth,path) AS (
        SELECT id,username,master_reseller_id,0,','||id||',' FROM resellers WHERE id=:root
        UNION ALL
        SELECT r.id,r.username,r.master_reseller_id,t.depth+1,t.path||r.id||','
        FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
        WHERE instr(t.path,','||r.id||',')=0
    ) SELECT id,username,master_reseller_id,depth FROM tree ORDER BY depth,username");
    $st->execute([':root'=>$root]);
    return $st->fetchAll() ?: [];
}

function panelAnalyticsAllowedResellerIds(?array $user = null): array
{
    return array_values(array_map(static fn(array $r): int => (int)$r['id'], panelAnalyticsAllowedResellers($user)));
}

function panelAnalyticsCanTargetReseller(int $resellerId, ?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if ($resellerId === 0) return panelIsSuperAdmin($user);
    return in_array($resellerId, panelAnalyticsAllowedResellerIds($user), true);
}

function panelAnalyticsPeriodStart(string $period): ?string
{
    return match ($period) {
        '7' => date('Y-m-d H:i:s', strtotime('-7 days')),
        '30' => date('Y-m-d H:i:s', strtotime('-30 days')),
        '90' => date('Y-m-d H:i:s', strtotime('-90 days')),
        '365' => date('Y-m-d H:i:s', strtotime('-365 days')),
        default => null,
    };
}

function panelAnalyticsSqlPlaceholders(array $ids, string $prefix, array &$params): string
{
    $ph = [];
    foreach (array_values($ids) as $i=>$id) {
        $key = ':' . $prefix . $i;
        $ph[] = $key;
        $params[$key] = (int)$id;
    }
    return $ph ? implode(',', $ph) : 'NULL';
}

function panelAnalyticsExpirySql(string $alias = 'c'): string
{
    return "CASE
        WHEN trim($alias.expires_at)='' THEN NULL
        WHEN trim($alias.expires_at) GLOB '[0-9]*' AND CAST($alias.expires_at AS INTEGER)>100000
            THEN datetime(CAST($alias.expires_at AS INTEGER),'unixepoch')
        ELSE datetime($alias.expires_at)
    END";
}
