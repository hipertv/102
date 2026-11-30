<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/xuione_api.php';

function panelEnsureResellersSchema(): void
{
    static $done = false;
    if ($done) return;
    panelEnsurePermissionsSchema();
    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS resellers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tenant_id INTEGER NOT NULL DEFAULT 0,
        username TEXT NOT NULL COLLATE NOCASE,
        password_enc TEXT NOT NULL DEFAULT '',
        force_password_change INTEGER NOT NULL DEFAULT 0,
        permission_role_id INTEGER NOT NULL,
        credits REAL NOT NULL DEFAULT 10,
        master_reseller_id INTEGER,
        status TEXT NOT NULL DEFAULT 'active',
        monthly_enabled INTEGER NOT NULL DEFAULT 0,
        monthly_type TEXT NOT NULL DEFAULT 'connection',
        monthly_value REAL NOT NULL DEFAULT 0,
        monthly_extra REAL NOT NULL DEFAULT 0,
        monthly_due_date TEXT NOT NULL DEFAULT '',
        monthly_due_time TEXT NOT NULL DEFAULT '23:30',
        recurrence_days INTEGER NOT NULL DEFAULT 30,
        reload_credits INTEGER NOT NULL DEFAULT 0,
        min_connections_charge INTEGER NOT NULL DEFAULT 0,
        max_clients INTEGER NOT NULL DEFAULT 0,
        deactivate_after_days INTEGER NOT NULL DEFAULT 0,
        customer_name TEXT NOT NULL DEFAULT '',
        email TEXT NOT NULL DEFAULT '',
        telegram TEXT NOT NULL DEFAULT '',
        whatsapp TEXT NOT NULL DEFAULT '',
        dns_json TEXT NOT NULL DEFAULT '{}',
        last_reload_at TEXT,
        last_access_at TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        FOREIGN KEY(permission_role_id) REFERENCES permission_roles(id) ON DELETE RESTRICT,
        FOREIGN KEY(master_reseller_id) REFERENCES resellers(id) ON DELETE SET NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS reseller_servers (
        reseller_id INTEGER NOT NULL,
        server_id INTEGER NOT NULL,
        remote_user_id TEXT NOT NULL DEFAULT '',
        remote_username TEXT NOT NULL DEFAULT '',
        sync_status TEXT NOT NULL DEFAULT 'pending',
        last_error TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        PRIMARY KEY(reseller_id, server_id),
        FOREIGN KEY(reseller_id) REFERENCES resellers(id) ON DELETE CASCADE,
        FOREIGN KEY(server_id) REFERENCES servers(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS reseller_credit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        reseller_id INTEGER NOT NULL,
        amount REAL NOT NULL,
        reference TEXT NOT NULL DEFAULT '',
        notes TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        FOREIGN KEY(reseller_id) REFERENCES resellers(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_resellers_status ON resellers(status, id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_resellers_master ON resellers(master_reseller_id, id)');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_resellers_tenant_username ON resellers(tenant_id,username)');
    panelEnsureTenantIsolationSchema($db);
    $done = true;
}

function resellerPasswordEncrypt(string $plain): string
{
    if (function_exists('panelEncryptSecret')) return panelEncryptSecret($plain);
    return base64_encode($plain);
}

function resellerPasswordDecrypt(string $value): string
{
    if (function_exists('panelDecryptSecret')) {
        try { return panelDecryptSecret($value); } catch (Throwable $e) {}
    }
    $decoded = base64_decode($value, true);
    return $decoded !== false ? $decoded : $value;
}

function resellerRoleHasInfiniteCredits(int $roleId): bool
{
    if ($roleId <= 0) {
        return false;
    }

    try {
        return panelPermissionAllowedForRole($roleId, 'credits.infinite');
    } catch (Throwable $e) {
        return false;
    }
}

function resellerTreeRows(int $rootId): array
{
    panelEnsureResellersSchema();
    if ($rootId <= 0) return [];

    $st = panelDb()->prepare("WITH RECURSIVE tree(id,username,status,master_reseller_id,depth,path) AS (
        SELECT id,username,status,master_reseller_id,0,',' || id || ','
        FROM resellers WHERE id=:root
        UNION ALL
        SELECT r.id,r.username,r.status,r.master_reseller_id,t.depth+1,t.path || r.id || ','
        FROM resellers r
        INNER JOIN tree t ON r.master_reseller_id=t.id
        WHERE instr(t.path, ',' || r.id || ',')=0
    )
    SELECT id,username,status,master_reseller_id,depth FROM tree ORDER BY depth ASC,id ASC");
    $st->execute([':root' => $rootId]);
    return $st->fetchAll() ?: [];
}

function resellerEffectiveAccessBlocked(int $resellerId): bool
{
    if ($resellerId <= 0) return false;

    try {
        $st = panelDb()->prepare("WITH RECURSIVE chain(id,master_reseller_id,status) AS (
            SELECT id,master_reseller_id,status FROM resellers WHERE id=:id AND tenant_id=:tenant_id
            UNION
            SELECT r.id,r.master_reseller_id,r.status
            FROM resellers r
            INNER JOIN chain c ON r.id=c.master_reseller_id
        )
        SELECT 1 FROM chain WHERE status<>'active' LIMIT 1");
        $st->execute([':id' => $resellerId]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Bloqueia/libera remotamente toda a árvore de uma revenda.
 *
 * Importante: os status individuais dos descendentes e clientes NÃO são
 * sobrescritos. Assim, ao liberar o nível superior, somente contas/clientes
 * que já eram ativos voltam a ser habilitados. Um descendente bloqueado
 * manualmente continua bloqueado.
 */
function resellerCascadeRemoteAccess(int $rootId, bool $blocking): array
{
    panelEnsureResellersSchema();
    $db = panelDb();
    $tree = resellerTreeRows($rootId);

    $result = [
        'resellers' => count($tree),
        'reseller_synced' => 0,
        'clients' => 0,
        'client_synced' => 0,
        'errors' => [],
    ];
    if (!$tree) return $result;

    $treeIds = array_map(static fn(array $row): int => (int)$row['id'], $tree);
    $treeNames = [];
    foreach ($tree as $row) {
        $treeNames[function_exists('mb_strtolower')
            ? mb_strtolower((string)$row['username'], 'UTF-8')
            : strtolower((string)$row['username'])] = (int)$row['id'];
    }

    /* Revendas: ao liberar, pai primeiro; ao bloquear, filhos primeiro. */
    $maps = $db->prepare("WITH RECURSIVE tree(id,depth,path) AS (
        SELECT id,0,',' || id || ',' FROM resellers WHERE id=:root
        UNION ALL
        SELECT r.id,t.depth+1,t.path || r.id || ','
        FROM resellers r
        INNER JOIN tree t ON r.master_reseller_id=t.id
        WHERE instr(t.path, ',' || r.id || ',')=0
    )
    SELECT rs.reseller_id,rs.remote_user_id,t.depth,s.*
    FROM tree t
    INNER JOIN reseller_servers rs ON rs.reseller_id=t.id
    INNER JOIN servers s ON s.id=rs.server_id
    WHERE trim(rs.remote_user_id)<>''
    ORDER BY t.depth " . ($blocking ? 'DESC' : 'ASC') . ", rs.server_id ASC");
    $maps->execute([':root' => $rootId]);

    foreach ($maps->fetchAll() ?: [] as $map) {
        $rid = (int)$map['reseller_id'];
        if (!$blocking && resellerEffectiveAccessBlocked($rid)) {
            continue;
        }

        try {
            resellerRemoteRequest(
                $map,
                $blocking ? 'disable_user' : 'enable_user',
                ['id' => (string)$map['remote_user_id']]
            );
            $result['reseller_synced']++;
        } catch (Throwable $e) {
            if (count($result['errors']) < 30) {
                $result['errors'][] = 'Revenda #' . $rid . ': ' . $e->getMessage();
            }
        }
    }

    $clientsTable = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='clients' LIMIT 1")->fetchColumn();
    if (!$clientsTable) return $result;

    $hasResellerId = false;
    foreach ($db->query('PRAGMA table_info(clients)')->fetchAll() ?: [] as $col) {
        if ((string)($col['name'] ?? '') === 'reseller_id') {
            $hasResellerId = true;
            break;
        }
    }

    $clientSql = "WITH RECURSIVE tree(id,username,path) AS (
        SELECT id,username,',' || id || ',' FROM resellers WHERE id=:root
        UNION ALL
        SELECT r.id,r.username,t.path || r.id || ','
        FROM resellers r
        INNER JOIN tree t ON r.master_reseller_id=t.id
        WHERE instr(t.path, ',' || r.id || ',')=0
    )
    SELECT
        c.id AS local_client_id,
        c.username AS local_username,
        c.status AS local_client_status,
        " . ($hasResellerId ? 'c.reseller_id AS local_reseller_id,' : 'NULL AS local_reseller_id,') . "
        c.reseller_name AS local_reseller_name,
        c.remote_line_id AS local_remote_line_id,
        c.server_id AS local_server_id,
        s.*
    FROM clients c
    LEFT JOIN servers s ON s.id=c.server_id
    WHERE ";

    if ($hasResellerId) {
        $clientSql .= "c.reseller_id IN (SELECT id FROM tree)
            OR (c.reseller_id IS NULL AND EXISTS(
                SELECT 1 FROM tree t WHERE lower(t.username)=lower(c.reseller_name)
            ))";
    } else {
        $clientSql .= "EXISTS(SELECT 1 FROM tree t WHERE lower(t.username)=lower(c.reseller_name))";
    }
    $clientSql .= ' ORDER BY c.id ASC';

    $clients = $db->prepare($clientSql);
    $clients->execute([':root' => $rootId]);
    $clientRows = $clients->fetchAll() ?: [];
    $result['clients'] = count($clientRows);

    foreach ($clientRows as $client) {
        $remoteId = trim((string)($client['local_remote_line_id'] ?? ''));
        if ($remoteId === '' || empty($client['local_server_id']) || empty($client['api_key_enc'])) {
            continue;
        }

        $ownerId = (int)($client['local_reseller_id'] ?? 0);
        if ($ownerId <= 0) {
            $nameKey = function_exists('mb_strtolower')
                ? mb_strtolower((string)($client['local_reseller_name'] ?? ''), 'UTF-8')
                : strtolower((string)($client['local_reseller_name'] ?? ''));
            $ownerId = (int)($treeNames[$nameKey] ?? 0);
        }

        if ($blocking && (string)($client['local_client_status'] ?? '') !== 'active') {
            /* Já estava bloqueado individualmente; não precisa nova chamada. */
            continue;
        }

        if (!$blocking) {
            if ((string)($client['local_client_status'] ?? '') !== 'active') {
                continue;
            }
            if ($ownerId > 0 && resellerEffectiveAccessBlocked($ownerId)) {
                continue;
            }
        }

        try {
            require_once __DIR__.'/ws_renew_xui.php';
            wsRenewReadLine($client,$remoteId,(string)$client['local_username']);
            xuioneClientLineAction(
                $client,
                $remoteId,
                $blocking ? 'disable_line' : 'enable_line'
            );
            if ($blocking) {
                try {
                    xuioneClientLineAction($client, $remoteId, 'kill_line');
                } catch (Throwable $e) {
                }
            }
            $result['client_synced']++;
        } catch (Throwable $e) {
            if (count($result['errors']) < 30) {
                $result['errors'][] = 'Cliente #' . (int)$client['local_client_id'] . ': ' . $e->getMessage();
            }
        }
    }

    /* Remove sessões visíveis da árvore; o security.php também bloqueia a
       sessão em memória no próximo request, inclusive em outra aba. */
    if ($blocking) {
        try {
            $ph = implode(',', array_fill(0, count($treeIds), '?'));
            $del = $db->prepare("DELETE FROM panel_login_sessions WHERE account_type='reseller' AND account_id IN ($ph)");
            foreach ($treeIds as $i => $rid) {
                $del->bindValue($i + 1, $rid, PDO::PARAM_INT);
            }
            $del->execute();
        } catch (Throwable $e) {
        }
    }

    return $result;
}

function resellerRemoteRequest(array $server, string $action, array $params): array
{
    $apiKey = xuioneServerApiKey($server);
    $last = null;
    foreach (xuioneServerEndpoints($server) as $endpoint) {
        try {
            $response = xuioneHttpPost($endpoint, $apiKey, $action, $params, !empty($server['use_proxy']), 20);
            $json = xuioneDecodeJsonResponse($response, $action);
            $err = xuioneApiStatusError($json);
            if ($err !== '') throw new RuntimeException($err);
            return $json;
        } catch (Throwable $e) {
            $last = $e;
            try {
                $response = xuioneHttpGet($endpoint, $apiKey, $action, !empty($server['use_proxy']), 20, $params);
                $json = xuioneDecodeJsonResponse($response, $action);
                $err = xuioneApiStatusError($json);
                if ($err !== '') throw new RuntimeException($err);
                return $json;
            } catch (Throwable $e2) { $last = $e2; }
        }
    }
    throw new RuntimeException($last ? $last->getMessage() : 'Falha ao comunicar com o servidor.');
}

function resellerRemoteId(array $json): string
{
    $data = xuioneResponseData($json);
    if (is_array($data)) {
        foreach (['id','user_id','member_id','reseller_id'] as $key) {
            if (isset($data[$key]) && (string)$data[$key] !== '') return (string)$data[$key];
        }
    }
    foreach (['id','user_id','member_id','reseller_id'] as $key) {
        if (isset($json[$key]) && (string)$json[$key] !== '') return (string)$json[$key];
    }
    return '';
}

function resellerSyncCreate(int $resellerId, array $serverIds): array
{
    panelEnsureResellersSchema();
    $db = panelDb();

    $st = $db->prepare("SELECT r.*, pr.name AS permission_name
        FROM resellers r
        LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id
        WHERE r.id=:id LIMIT 1");
    $st->execute([':id' => $resellerId]);
    $r = $st->fetch();
    if (!$r) {
        throw new RuntimeException('Revenda não encontrada.');
    }

    $masterId = (int)($r['master_reseller_id'] ?? 0);
    $parentServerMap = [];
    if ($masterId > 0) {
        $parentSt = $db->prepare("SELECT server_id,remote_user_id
            FROM reseller_servers
            WHERE reseller_id=:id AND sync_status='synced'");
        $parentSt->execute([':id' => $masterId]);
        foreach ($parentSt->fetchAll() ?: [] as $map) {
            $parentServerMap[(int)$map['server_id']] = (string)$map['remote_user_id'];
        }
    }

    if (!$serverIds) {
        if ($parentServerMap) {
            $serverIds = array_keys($parentServerMap);
        } else {
            $serverIds = array_map('intval', $db->query("SELECT id FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")->fetchAll(PDO::FETCH_COLUMN) ?: []);
        }
    }

    if ($parentServerMap) {
        $serverIds = array_values(array_filter(array_unique(array_map('intval', $serverIds)), static fn(int $id): bool => isset($parentServerMap[$id])));
    } else {
        $serverIds = array_values(array_unique(array_map('intval', $serverIds)));
    }

    $password = resellerPasswordDecrypt((string)$r['password_enc']);
    $ok = 0;
    $errors = [];

    $upsert = $db->prepare("INSERT INTO reseller_servers(
            reseller_id,server_id,remote_user_id,remote_username,sync_status,last_error,created_at,updated_at
        ) VALUES(:rid,:sid,:remote,:username,:status,:error,:created,:updated)
        ON CONFLICT(reseller_id,server_id) DO UPDATE SET
            remote_user_id=excluded.remote_user_id,
            remote_username=excluded.remote_username,
            sync_status=excluded.sync_status,
            last_error=excluded.last_error,
            updated_at=excluded.updated_at");

    foreach ($serverIds as $sid) {
        $ss = $db->prepare("SELECT * FROM servers WHERE id=:id AND status='active' LIMIT 1");
        $ss->execute([':id' => (int)$sid]);
        $server = $ss->fetch();
        if (!$server) continue;

        $now = date('Y-m-d H:i:s');
        try {
            $payload = [
                'username' => (string)$r['username'],
                'password' => $password,
                'name' => (string)($r['customer_name'] ?: $r['username']),
                'email' => (string)$r['email'],
                'member_group_id' => 2,
                'credits' => resellerRoleHasInfiniteCredits((int)$r['permission_role_id']) ? 999999999 : (float)$r['credits'],
                'enabled' => 1,
            ];

            if ($masterId > 0 && !empty($parentServerMap[(int)$sid])) {
                $payload['member_id'] = (string)$parentServerMap[(int)$sid];
                $payload['owner_id'] = (string)$parentServerMap[(int)$sid];
                $payload['created_by'] = (string)$parentServerMap[(int)$sid];
            }

            $json = resellerRemoteRequest($server, 'create_user', $payload);
            $remote = resellerRemoteId($json);
            $upsert->execute([
                ':rid' => $resellerId,
                ':sid' => (int)$sid,
                ':remote' => $remote,
                ':username' => (string)$r['username'],
                ':status' => 'synced',
                ':error' => '',
                ':created' => $now,
                ':updated' => $now,
            ]);
            $ok++;
        } catch (Throwable $e) {
            $errors[] = (string)$server['name'] . ': ' . $e->getMessage();
            $upsert->execute([
                ':rid' => $resellerId,
                ':sid' => (int)$sid,
                ':remote' => '',
                ':username' => (string)$r['username'],
                ':status' => 'error',
                ':error' => $e->getMessage(),
                ':created' => $now,
                ':updated' => $now,
            ]);
        }
    }

    return ['synced' => $ok, 'errors' => $errors];
}
function resellerClientStats(int $resellerId): array
{
    panelEnsureResellersSchema();
    $db = panelDb();

    $st = $db->prepare('SELECT username FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
    $st->execute([':id' => $resellerId]);
    $username = (string)($st->fetchColumn() ?: '');
    if ($username === '') return [];

    $descendantIds = [];
    try {
        $tree = $db->prepare("WITH RECURSIVE tree(id) AS (
            SELECT id FROM resellers WHERE id=:root
            UNION ALL
            SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
        ) SELECT id FROM tree WHERE id<>:root2");
        $tree->execute([':root' => $resellerId, ':root2' => $resellerId]);
        $descendantIds = array_values(array_unique(array_map('intval', $tree->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    } catch (Throwable $e) {
    }

    $subUsernames = [];
    if ($descendantIds) {
        $ph = implode(',', array_fill(0, count($descendantIds), '?'));
        $rs = $db->prepare("SELECT username FROM resellers WHERE id IN ($ph)");
        foreach ($descendantIds as $i => $id) $rs->bindValue($i + 1, $id, PDO::PARAM_INT);
        $rs->execute();
        $subUsernames = array_values(array_filter(array_map('strval', $rs->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    }

    $allIds = array_merge([$resellerId], $descendantIds);
    $serverIds = [];
    if ($allIds) {
        $ph = implode(',', array_fill(0, count($allIds), '?'));
        $srv = $db->prepare("SELECT DISTINCT server_id FROM reseller_servers WHERE reseller_id IN ($ph) ORDER BY server_id");
        foreach ($allIds as $i => $id) $srv->bindValue($i + 1, $id, PDO::PARAM_INT);
        $srv->execute();
        $serverIds = array_values(array_unique(array_map('intval', $srv->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    }

    if (!$serverIds) {
        $serverIds = array_map('intval', $db->query("SELECT id FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    $out = [];
    foreach ($serverIds as $serverId) {
        $srv = $db->prepare('SELECT id,name FROM servers WHERE id=:id LIMIT 1');
        $srv->execute([':id' => $serverId]);
        $server = $srv->fetch();
        if (!$server) continue;

        $own = $db->prepare("SELECT
            SUM(CASE WHEN status='active' AND is_test=0 THEN 1 ELSE 0 END) AS active,
            COALESCE(SUM(CASE WHEN status='active' THEN connections ELSE 0 END),0) AS connections,
            SUM(CASE WHEN is_test=1 THEN 1 ELSE 0 END) AS tests
            FROM clients WHERE server_id=:sid AND lower(reseller_name)=lower(:name)");
        $own->execute([':sid' => $serverId, ':name' => $username]);
        $ownData = $own->fetch() ?: [];

        $subActive = 0;
        $subConnections = 0;
        $subTests = 0;
        if ($subUsernames) {
            $ph = [];
            $params = [':sid' => $serverId];
            foreach ($subUsernames as $i => $name) {
                $key = ':u' . $i;
                $ph[] = $key;
                $params[$key] = $name;
            }
            $sub = $db->prepare("SELECT
                SUM(CASE WHEN status='active' AND is_test=0 THEN 1 ELSE 0 END) AS active,
                COALESCE(SUM(CASE WHEN status='active' THEN connections ELSE 0 END),0) AS connections,
                SUM(CASE WHEN is_test=1 THEN 1 ELSE 0 END) AS tests
                FROM clients WHERE server_id=:sid AND reseller_name IN (" . implode(',', $ph) . ")");
            $sub->execute($params);
            $subData = $sub->fetch() ?: [];
            $subActive = (int)($subData['active'] ?? 0);
            $subConnections = (int)($subData['connections'] ?? 0);
            $subTests = (int)($subData['tests'] ?? 0);
        }

        $active = (int)($ownData['active'] ?? 0);
        $connections = (int)($ownData['connections'] ?? 0);
        $tests = (int)($ownData['tests'] ?? 0) + $subTests;

        $out[] = [
            'server' => (string)$server['name'],
            'active' => $active,
            'sub_active' => $subActive,
            'total_active' => $active + $subActive,
            'connections' => $connections,
            'sub_connections' => $subConnections,
            'total_connections' => $connections + $subConnections,
            'tests' => $tests,
        ];
    }

    return $out;
}


/**
 * Garante que os servidores ativos fiquem disponíveis visualmente para
 * todas as revendas já cadastradas. O status "access" significa acesso
 * liberado no painel, mas ainda sem uma conta remota XUIONE vinculada.
 * Quando a revenda for sincronizada no servidor, resellerSyncCreate()
 * substitui esse status por "synced" e grava o remote_user_id.
 */
function resellerGrantServerAccessToAll(int $serverId): int
{
    panelEnsureResellersSchema();
    if ($serverId <= 0) return 0;

    $db = panelDb();
    $server = $db->prepare("SELECT id FROM servers WHERE id=:id AND status='active' LIMIT 1");
    $server->execute([':id' => $serverId]);
    if (!$server->fetchColumn()) return 0;

    $now = date('Y-m-d H:i:s');
    $sql = "INSERT OR IGNORE INTO reseller_servers(
                reseller_id,server_id,remote_user_id,remote_username,
                sync_status,last_error,created_at,updated_at
            )
            SELECT r.id,:sid,'',r.username,'access','',:created,:updated
            FROM resellers r";
    $st = $db->prepare($sql);
    $st->execute([
        ':sid' => $serverId,
        ':created' => $now,
        ':updated' => $now,
    ]);
    return $st->rowCount();
}

function resellerEnsureGlobalServerAccess(): int
{
    panelEnsureResellersSchema();
    $db = panelDb();
    $serverIds = array_values(array_filter(array_map(
        'intval',
        $db->query("SELECT id FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")
            ->fetchAll(PDO::FETCH_COLUMN) ?: []
    )));

    $added = 0;
    foreach ($serverIds as $serverId) {
        $added += resellerGrantServerAccessToAll($serverId);
    }
    return $added;
}

function resellerAccessibleServerIds(int $resellerId): array
{
    panelEnsureResellersSchema();
    if ($resellerId <= 0) return [];

    $st = panelDb()->prepare("SELECT DISTINCT rs.server_id
        FROM reseller_servers rs
        INNER JOIN servers s ON s.id=rs.server_id
        WHERE rs.reseller_id=:rid
          AND s.status='active'
          AND rs.sync_status IN ('synced','access','error')
        ORDER BY s.sort_order,s.id");
    $st->execute([':rid' => $resellerId]);
    return array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: [])));
}

function resellerCanAccessServer(int $resellerId, int $serverId): bool
{
    if ($resellerId <= 0 || $serverId <= 0) return false;
    $st = panelDb()->prepare("SELECT 1 FROM reseller_servers
        WHERE reseller_id=:rid AND server_id=:sid
          AND sync_status IN ('synced','access','error')
        LIMIT 1");
    $st->execute([':rid' => $resellerId, ':sid' => $serverId]);
    return (bool)$st->fetchColumn();
}


/**
 * Sincronização preguiçosa de uma conta em um servidor novo.
 * É usada quando uma revenda tenta criar uma subrevenda em um servidor que
 * acabou de ser liberado globalmente. Primeiro garante a conta do master e,
 * em seguida, a conta filha, preservando a hierarquia no XUIONE.
 */
function resellerEnsureRemoteOnServer(int $resellerId, int $serverId, array $visited = []): bool
{
    panelEnsureResellersSchema();
    if ($resellerId <= 0 || $serverId <= 0) return false;
    if (isset($visited[$resellerId])) return false;
    $visited[$resellerId] = true;

    $db = panelDb();
    $map = $db->prepare("SELECT remote_user_id,sync_status FROM reseller_servers
        WHERE reseller_id=:rid AND server_id=:sid LIMIT 1");
    $map->execute([':rid' => $resellerId, ':sid' => $serverId]);
    $current = $map->fetch();
    if ($current && (string)$current['sync_status'] === 'synced' && trim((string)$current['remote_user_id']) !== '') {
        return true;
    }

    $st = $db->prepare('SELECT master_reseller_id FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
    $st->execute([':id' => $resellerId]);
    $masterId = (int)($st->fetchColumn() ?: 0);

    if ($masterId > 0 && !resellerEnsureRemoteOnServer($masterId, $serverId, $visited)) {
        return false;
    }

    try {
        resellerSyncCreate($resellerId, [$serverId]);
    } catch (Throwable $e) {
        return false;
    }

    $map->execute([':rid' => $resellerId, ':sid' => $serverId]);
    $current = $map->fetch();
    return $current
        && (string)$current['sync_status'] === 'synced'
        && trim((string)$current['remote_user_id']) !== '';
}
