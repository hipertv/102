<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/security.php';

function panelClientLower(string $value): string
{
    return function_exists('mb_strtolower')
        ? mb_strtolower($value, 'UTF-8')
        : strtolower($value);
}

/**
 * Ownership of clients/tests is stored by reseller_id.
 * reseller_name is kept for display/backward compatibility only.
 * This prevents two branches from seeing each other's clients when names
 * change or when the same server is shared by several reseller levels.
 */
function panelEnsureClientOwnershipSchema(): void
{
    static $done = false;
    if ($done) return;

    $db = panelDb();

    $clientCols = [];
    foreach ($db->query('PRAGMA table_info(clients)')->fetchAll() ?: [] as $col) {
        $clientCols[(string)($col['name'] ?? '')] = true;
    }
    if (!isset($clientCols['reseller_id'])) {
        $db->exec('ALTER TABLE clients ADD COLUMN reseller_id INTEGER');
    }

    $testCols = [];
    foreach ($db->query('PRAGMA table_info(generated_tests)')->fetchAll() ?: [] as $col) {
        $testCols[(string)($col['name'] ?? '')] = true;
    }
    if (!isset($testCols['reseller_id'])) {
        $db->exec('ALTER TABLE generated_tests ADD COLUMN reseller_id INTEGER');
    }
    if (!isset($testCols['reseller_name'])) {
        $db->exec("ALTER TABLE generated_tests ADD COLUMN reseller_name TEXT NOT NULL DEFAULT ''");
    }

    $db->exec('CREATE INDEX IF NOT EXISTS idx_clients_reseller_id ON clients(reseller_id,id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_generated_tests_reseller_id ON generated_tests(reseller_id,id)');

    /* Fill IDs for legacy clients that already have a reseller username. */
    $db->exec("UPDATE clients
        SET reseller_id=(SELECT r.id FROM resellers r WHERE lower(r.username)=lower(clients.reseller_name) LIMIT 1)
        WHERE reseller_id IS NULL
          AND trim(reseller_name)<>''
          AND lower(reseller_name)<>'prime'
          AND EXISTS(SELECT 1 FROM resellers r2 WHERE lower(r2.username)=lower(clients.reseller_name))");

    /* Propagate ownership between generated_tests and clients when one side has it. */
    $db->exec("UPDATE generated_tests
        SET reseller_id=(SELECT c.reseller_id FROM clients c WHERE c.generated_test_id=generated_tests.id LIMIT 1),
            reseller_name=COALESCE((SELECT c.reseller_name FROM clients c WHERE c.generated_test_id=generated_tests.id LIMIT 1),reseller_name)
        WHERE reseller_id IS NULL
          AND EXISTS(SELECT 1 FROM clients c2 WHERE c2.generated_test_id=generated_tests.id AND c2.reseller_id IS NOT NULL)");

    $db->exec("UPDATE clients
        SET reseller_id=(SELECT gt.reseller_id FROM generated_tests gt WHERE gt.id=clients.generated_test_id LIMIT 1),
            reseller_name=COALESCE((SELECT NULLIF(gt.reseller_name,'') FROM generated_tests gt WHERE gt.id=clients.generated_test_id LIMIT 1),reseller_name)
        WHERE generated_test_id IS NOT NULL
          AND reseller_id IS NULL
          AND EXISTS(SELECT 1 FROM generated_tests gt2 WHERE gt2.id=clients.generated_test_id AND gt2.reseller_id IS NOT NULL)");

    /*
     * Best-effort repair for tests created before ownership was stored.
     * Some XUI.ONE responses include member_id/admin_id/owner_id. If present,
     * map that remote reseller ID back to the local reseller safely.
     */
    try {
        $legacy = $db->query("SELECT id,server_id,response_json FROM generated_tests
            WHERE reseller_id IS NULL
              AND (response_json LIKE '%member_id%' OR response_json LIKE '%admin_id%' OR response_json LIKE '%owner_id%' OR response_json LIKE '%reseller_id%')
            ORDER BY id DESC LIMIT 1000")->fetchAll() ?: [];
        $mapSt = $db->prepare("SELECT r.id,r.username
            FROM reseller_servers rs
            INNER JOIN resellers r ON r.id=rs.reseller_id
            WHERE rs.server_id=:sid AND rs.remote_user_id=:remote AND rs.sync_status='synced'
            LIMIT 1");
        $upGt = $db->prepare('UPDATE generated_tests SET reseller_id=:rid,reseller_name=:name WHERE id=:id AND reseller_id IS NULL');
        $upCl = $db->prepare("UPDATE clients SET reseller_id=:rid,reseller_name=:name WHERE generated_test_id=:id AND reseller_id IS NULL");

        $findRemoteOwner = static function ($value) use (&$findRemoteOwner): int {
            if (!is_array($value)) return 0;
            foreach (['member_id','admin_id','owner_id','reseller_id'] as $key) {
                if (array_key_exists($key, $value) && (int)$value[$key] > 0) {
                    return (int)$value[$key];
                }
            }
            foreach ($value as $child) {
                if (is_array($child)) {
                    $found = $findRemoteOwner($child);
                    if ($found > 0) return $found;
                }
            }
            return 0;
        };

        foreach ($legacy as $row) {
            $json = json_decode((string)($row['response_json'] ?? ''), true);
            if (!is_array($json)) continue;
            $remote = $findRemoteOwner($json);
            if ($remote <= 0) continue;
            $mapSt->execute([':sid'=>(int)$row['server_id'], ':remote'=>(string)$remote]);
            $owner = $mapSt->fetch();
            if (!$owner) continue;
            $rid = (int)$owner['id'];
            $name = (string)$owner['username'];
            $upGt->execute([':rid'=>$rid, ':name'=>$name, ':id'=>(int)$row['id']]);
            $upCl->execute([':rid'=>$rid, ':name'=>$name, ':id'=>(int)$row['id']]);
        }
    } catch (Throwable $e) {
        // Never break the panel because of a legacy repair attempt.
    }

    $rootName=panelPrimaryUsername();
    foreach(['clients','generated_tests'] as $table){
        $st=$db->prepare("UPDATE ".$table." SET reseller_name=:name WHERE tenant_id=:tenant_id AND (reseller_id IS NULL OR reseller_id=0) AND (lower(reseller_name)='prime' OR trim(reseller_name)='')");
        $st->execute([':name'=>$rootName,':tenant_id'=>whiteLabelCurrentTenantId()]);
    }
    $done = true;
}

function panelClientOwnerForUser(?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user || panelIsSuperAdmin($user)) {
        return ['id'=>null, 'name'=>panelPrimaryUsername()];
    }
    return [
        'id'=>(int)($user['account_id'] ?? 0),
        'name'=>(string)($user['username'] ?? ''),
    ];
}

function panelClientOwnerByUsername(string $username): ?array
{
    panelEnsureClientOwnershipSchema();
    $username = trim($username);
    if ($username === '' || strcasecmp($username, panelPrimaryUsername()) === 0 || strcasecmp($username, 'prime') === 0) {
        return ['id'=>null, 'name'=>panelPrimaryUsername()];
    }
    $st = panelDb()->prepare('SELECT id,username FROM resellers WHERE lower(username)=lower(:u) LIMIT 1');
    $st->execute([':u'=>$username]);
    $row = $st->fetch();
    return $row ? ['id'=>(int)$row['id'], 'name'=>(string)$row['username']] : null;
}

function panelClientResolveOwner(string $requested = '', ?array $user = null): array
{
    panelEnsureClientOwnershipSchema();
    $user ??= panelCurrentUser(false);
    $requested = trim($requested);

    if (!$user || panelIsSuperAdmin($user)) {
        $owner = panelClientOwnerByUsername($requested);
        return $owner ?? ['id'=>null, 'name'=>$requested !== '' ? $requested : panelPrimaryUsername()];
    }

    $self = panelClientOwnerForUser($user);
    if ($requested === '') return $self;

    if (panelUserCan('clients.edit_reseller', $user) && panelCanAccessResellerUsername($requested)) {
        $owner = panelClientOwnerByUsername($requested);
        if ($owner && $owner['id'] !== null) return $owner;
    }

    return $self;
}

function panelClientAccessibleResellerIds(?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user || panelIsSuperAdmin($user)) return [];
    return panelDescendantResellerIds((int)$user['account_id'], true);
}

function panelClientHierarchyBlocked(array $client): bool
{
    $rid = (int)($client['reseller_id'] ?? 0);
    if ($rid <= 0) {
        $owner = panelClientOwnerByUsername((string)($client['reseller_name'] ?? ''));
        $rid = (int)($owner['id'] ?? 0);
    }
    if ($rid <= 0) return false;

    if (function_exists('panelResellerHierarchyBlocked')) {
        return panelResellerHierarchyBlocked($rid, true);
    }

    try {
        $st = panelDb()->prepare("WITH RECURSIVE chain(id,master_reseller_id,status) AS (
            SELECT id,master_reseller_id,status FROM resellers WHERE id=:id AND tenant_id=:tenant_id
            UNION
            SELECT r.id,r.master_reseller_id,r.status FROM resellers r
            INNER JOIN chain c ON r.id=c.master_reseller_id
        ) SELECT 1 FROM chain WHERE status<>'active' LIMIT 1");
        $st->execute([':id'=>$rid]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function panelClientCanAccess(array $client, ?array $user = null): bool
{
    panelEnsureClientOwnershipSchema();
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;

    $rid = (int)($client['reseller_id'] ?? 0);
    if ($rid > 0) {
        return in_array($rid, panelClientAccessibleResellerIds($user), true);
    }

    $name = trim((string)($client['reseller_name'] ?? ''));
    if ($name === '') return false;
    $ids = panelClientAccessibleResellerIds($user);
    if (!$ids) return false;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = panelDb()->prepare("SELECT username FROM resellers WHERE id IN ($ph)");
    foreach ($ids as $i=>$id) $st->bindValue($i+1,$id,PDO::PARAM_INT);
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $candidate) {
        if (strcasecmp((string)$candidate, $name) === 0) return true;
    }
    return false;
}

/**
 * A conta logada pode gerenciar um cliente somente quando ele pertence ao
 * próprio ramo (a própria revenda ou qualquer descendente). O Super Admin é
 * o único usuário com alcance global.
 *
 * Esta função resolve apenas o ESCOPO. As permissões de ação (editar,
 * bloquear, excluir, renovar etc.) continuam sendo verificadas na API.
 */
function panelClientCanManageInTree(array $client, ?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;
    return panelClientCanAccess($client, $user);
}

/**
 * Ao editar um cliente existente, nunca muda silenciosamente o dono para a
 * conta que está editando. Se a conta não tiver permissão para trocar a
 * revenda, preserva o proprietário atual. Quando a troca é permitida, o novo
 * dono ainda precisa estar dentro da mesma árvore da conta logada.
 */
function panelClientResolveOwnerForExisting(array $client, string $requested = '', ?array $user = null): array
{
    panelEnsureClientOwnershipSchema();
    $user ??= panelCurrentUser(false);

    $currentId = isset($client['reseller_id']) && $client['reseller_id'] !== null
        ? (int)$client['reseller_id']
        : null;
    $currentName = trim((string)($client['reseller_name'] ?? ''));
    if ($currentName === '') $currentName = panelPrimaryUsername();

    if (!$user || panelIsSuperAdmin($user)) {
        $owner = panelClientOwnerByUsername($requested);
        return $owner ?? ['id'=>$currentId, 'name'=>$currentName];
    }

    $canChangeOwner = panelUserCan('clients.edit_reseller', $user)
        || panelUserCan('clients.edit_any', $user)
        || panelUserCan('clients.edit_all_clients_resellers', $user);

    if (!$canChangeOwner) {
        return ['id'=>$currentId, 'name'=>$currentName];
    }

    $requested = trim($requested);
    if ($requested === '') {
        return ['id'=>$currentId, 'name'=>$currentName];
    }

    if (!panelCanAccessResellerUsername($requested)) {
        return ['id'=>$currentId, 'name'=>$currentName];
    }

    $owner = panelClientOwnerByUsername($requested);
    if (!$owner || $owner['id'] === null) {
        return ['id'=>$currentId, 'name'=>$currentName];
    }

    return $owner;
}

/**
 * Appends a branch-safe WHERE fragment. Super Admin receives no fragment and
 * therefore is the only account that can see all clients from all branches.
 */
function panelClientAppendScope(array &$where, array &$params, string $alias = 'c', ?array $user = null, string $prefix = 'client_scope'): void
{
    panelEnsureClientOwnershipSchema();
    $user ??= panelCurrentUser(false);
    if (!$user || panelIsSuperAdmin($user)) return;

    $root = (int)($user['account_id'] ?? 0);
    if ($root <= 0) {
        $where[] = '1=0';
        return;
    }

    $rootKey = ':' . $prefix . '_root';
    $params[$rootKey] = $root;

    /*
     * One bind parameter no matter how many descendants exist. This remains
     * safe even with thousands of revendas and prevents branch mixing.
     */
    $tree = "WITH RECURSIVE tree(id) AS (
        SELECT id FROM resellers WHERE id=$rootKey
        UNION ALL
        SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
    ) SELECT id FROM tree";

    $nameTree = "WITH RECURSIVE tree(id) AS (
        SELECT id FROM resellers WHERE id=$rootKey
        UNION ALL
        SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
    ) SELECT username FROM resellers WHERE id IN (SELECT id FROM tree)";

    $where[] = "(
        $alias.reseller_id IN ($tree)
        OR (
            $alias.reseller_id IS NULL
            AND lower($alias.reseller_name) IN (SELECT lower(username) FROM ($nameTree))
        )
    )";
}

