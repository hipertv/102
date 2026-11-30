<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/tenant_context.php';

require_once __DIR__ . '/ws_saas_access.php';
wsSaasGuardRequest();

try {
    $panelTimezone = panelSetting('general.timezone', 'America/Sao_Paulo');
    if (in_array($panelTimezone, timezone_identifiers_list(), true)) date_default_timezone_set($panelTimezone);
} catch (Throwable $e) {}

function panelStartSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode','1');
        ini_set('session.use_only_cookies','1');
        session_name('WEBSTREAM_PANEL_SESSION');
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'path' => '/',
        ]);
        session_start();
    }
}

function panelCsrfToken(): string
{
    panelStartSession();
    if (empty($_SESSION['panel_csrf']) || !is_string($_SESSION['panel_csrf'])) {
        $_SESSION['panel_csrf'] = bin2hex(random_bytes(24));
    }
    return (string)$_SESSION['panel_csrf'];
}

function panelCheckCsrf(string $token): bool
{
    $saved = panelCsrfToken();
    return $token !== '' && hash_equals($saved, $token);
}

function panelAuthIdleTimeout(): int
{
    // Super Admin mantém o timeout técnico padrão. Para revendas, a duração
    // pode ser administrada em Configurações > Revendas.
    $type = (string)($_SESSION['panel_auth']['account_type'] ?? '');
    if ($type === 'reseller' && function_exists('panelSettingInt')) {
        $minutes = max(5, min(1440, panelSettingInt('resellers.idle_minutes', 30)));
        return $minutes * 60;
    }
    if (defined('PANEL_SESSION_IDLE_TIMEOUT')) {
        return max(300, (int)PANEL_SESSION_IDLE_TIMEOUT);
    }
    return 1800;
}

function panelEnsureAuthSchema(): void
{
    static $done = false;
    if ($done) return;

    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS panel_accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tenant_id INTEGER NOT NULL DEFAULT 0,
        username TEXT NOT NULL COLLATE NOCASE,
        email TEXT NOT NULL DEFAULT '',
        password_hash TEXT NOT NULL,
        account_type TEXT NOT NULL DEFAULT 'super_admin',
        status TEXT NOT NULL DEFAULT 'active',
        display_name TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        last_access_at TEXT
    )");

    try {
        $accountCols = $db->query('PRAGMA table_info(panel_accounts)')->fetchAll();
        $knownAccountCols = [];
        foreach ($accountCols as $col) $knownAccountCols[(string)($col['name'] ?? '')] = true;
        if (!isset($knownAccountCols['tenant_id'])) {
            $db->exec('ALTER TABLE panel_accounts ADD COLUMN tenant_id INTEGER NOT NULL DEFAULT 0');
        }
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_accounts_tenant_username ON panel_accounts(tenant_id,username)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_accounts_tenant ON panel_accounts(tenant_id)');
    } catch (Throwable $e) {}

    $db->exec("CREATE TABLE IF NOT EXISTS panel_login_sessions (
        session_hash TEXT PRIMARY KEY,
        account_type TEXT NOT NULL,
        account_id INTEGER NOT NULL,
        username TEXT NOT NULL,
        ip_address TEXT NOT NULL DEFAULT '',
        user_agent TEXT NOT NULL DEFAULT '',
        country_code TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        last_seen_at TEXT NOT NULL,
        expires_at TEXT NOT NULL
    )");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_panel_login_sessions_seen
        ON panel_login_sessions(last_seen_at, expires_at)");

    foreach (['panel_login_sessions','panel_login_logs'] as $tableName) {
        try {
            $cols = $db->query('PRAGMA table_info(' . $tableName . ')')->fetchAll();
            $known = [];
            foreach ($cols as $col) $known[(string)($col['name'] ?? '')] = true;
            if (!isset($known['country_code'])) {
                $db->exec('ALTER TABLE ' . $tableName . " ADD COLUMN country_code TEXT NOT NULL DEFAULT ''");
            }
        } catch (Throwable $e) {}
    }

    $db->exec("CREATE TABLE IF NOT EXISTS panel_login_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL DEFAULT '',
        account_type TEXT NOT NULL DEFAULT '',
        account_id INTEGER NOT NULL DEFAULT 0,
        success INTEGER NOT NULL DEFAULT 0,
        reason TEXT NOT NULL DEFAULT '',
        ip_address TEXT NOT NULL DEFAULT '',
        user_agent TEXT NOT NULL DEFAULT '',
        country_code TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    )");

    $done = true;
}

function panelClientIp(): string
{
    $value = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return substr($value, 0, 80);
}

function panelUserAgent(): string
{
    return substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 500);
}

function panelClientCountryCode(): string
{
    $candidates = [
        (string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''),
        (string)($_SERVER['HTTP_X_COUNTRY_CODE'] ?? ''),
    ];
    foreach ($candidates as $candidate) {
        $candidate = strtoupper(trim($candidate));
        if (preg_match('/^[A-Z]{2}$/', $candidate)) return $candidate;
    }
    return '';
}

function panelHasSuperAdmin(): bool
{
    panelEnsureAuthSchema();

    $tenantId = function_exists('whiteLabelCurrentTenantId')
        ? whiteLabelCurrentTenantId()
        : 0;

    $st = panelDb()->prepare(
        "SELECT COUNT(*)
         FROM panel_accounts
         WHERE account_type='super_admin'
         AND tenant_id=:tenant_id"
    );

    $st->execute([
        ':tenant_id' => $tenantId
    ]);

    return ((int)$st->fetchColumn()) > 0;
}

function panelBootstrapSuperAdmin(string $username, string $password): int
{
    panelEnsureAuthSchema();
    $username = trim($username);
    if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
        throw new InvalidArgumentException('Usuário do Super Admin inválido.');
    }
    if (strlen($password) < 8) {
        throw new InvalidArgumentException('A senha precisa ter no mínimo 8 caracteres.');
    }
    if (panelHasSuperAdmin()) {
        throw new RuntimeException('O Super Admin já foi configurado.');
    }

    $now = date('Y-m-d H:i:s');
    $tenantId = function_exists('whiteLabelCurrentTenantId')
        ? whiteLabelCurrentTenantId()
        : 0;

    $st = panelDb()->prepare("INSERT INTO panel_accounts(
        tenant_id,
        username,
        email,
        password_hash,
        account_type,
        status,
        display_name,
        created_at,
        updated_at
    ) VALUES(
        :tenant_id,
        :username,
        '',
        :password,
        'super_admin',
        'active',
        :display,
        :created,
        :updated
    )");

    $st->execute([
        ':tenant_id' => $tenantId,
        ':username' => $username,
        ':password' => password_hash($password, PASSWORD_DEFAULT),
        ':display' => $username,
        ':created' => $now,
        ':updated' => $now,
    ]);
    return (int)panelDb()->lastInsertId();
}

function panelLoginLog(string $username, bool $success, string $reason = '', string $type = '', int $id = 0): void
{
    panelEnsureAuthSchema();
    try {
        $st = panelDb()->prepare("INSERT INTO panel_login_logs(
            username,account_type,account_id,success,reason,ip_address,user_agent,country_code,created_at
        ) VALUES(:username,:type,:id,:success,:reason,:ip,:ua,:country,:created)");
        $st->execute([
            ':username' => $username,
            ':type' => $type,
            ':id' => $id,
            ':success' => $success ? 1 : 0,
            ':reason' => $reason,
            ':ip' => panelClientIp(),
            ':ua' => panelUserAgent(),
            ':country' => panelClientCountryCode(),
            ':created' => date('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {
    }
}

function panelCreateLoginSession(array $user): void
{
    panelStartSession();
    panelEnsureAuthSchema();

    session_regenerate_id(true);
    // Um login normal nunca herda autorizacao SaaS de outra sessao/conta.
    unset($_SESSION['admin_saas'], $_SESSION['admin_saas_id']);
    unset($_SESSION['panel_csrf']);

    $_SESSION['panel_auth'] = [
        'tenant_id' => whiteLabelCurrentTenantId(),
        'account_type' => (string)$user['account_type'],
        'account_id' => (int)$user['account_id'],
        'username' => (string)$user['username'],
        'role_id' => (int)($user['role_id'] ?? 0),
        'role_name' => (string)($user['role_name'] ?? ''),
        'logged_at' => time(),
        'saas_access_generation' => wsSaasSessionGeneration(whiteLabelCurrentTenantId()),
    ];
    $_SESSION['panel_last_activity'] = time();
    // O aviso global de login deve reaparecer somente em um novo login.
    unset($_SESSION['panel_global_login_popup_shown']);

    $hash = hash('sha256', session_id());
    $now = date('Y-m-d H:i:s');
    $expires = date('Y-m-d H:i:s', time() + panelAuthIdleTimeout());
    $st = panelDb()->prepare("INSERT OR REPLACE INTO panel_login_sessions(
        session_hash,account_type,account_id,username,ip_address,user_agent,country_code,created_at,last_seen_at,expires_at
    ) VALUES(:hash,:type,:id,:username,:ip,:ua,:country,:created,:seen,:expires)");
    $st->execute([
        ':hash' => $hash,
        ':type' => (string)$user['account_type'],
        ':id' => (int)$user['account_id'],
        ':username' => (string)$user['username'],
        ':ip' => panelClientIp(),
        ':ua' => panelUserAgent(),
        ':country' => panelClientCountryCode(),
        ':created' => $now,
        ':seen' => $now,
        ':expires' => $expires,
    ]);
}

function panelLoginRateLimitCheck(string $login): void
{
    panelEnsureAuthSchema();
    $login = trim($login);
    $st = panelDb()->prepare("SELECT COUNT(*) FROM panel_login_logs
        WHERE success=0
          AND datetime(created_at)>=datetime(:limit)
          AND (ip_address=:ip OR lower(username)=lower(:username))");
    $st->execute([
        ':ip' => panelClientIp(),
        ':limit' => date('Y-m-d H:i:s', time() - 900),
        ':username' => $login,
    ]);
    if ((int)$st->fetchColumn() >= 8) {
        throw new RuntimeException('Muitas tentativas de login. Aguarde alguns minutos e tente novamente.');
    }
}

function panelResellerHierarchyBlocked(int $resellerId, bool $includeSelf = true): bool
{
    if ($resellerId <= 0) {
        return false;
    }

    try {
        $db = panelDb();
        $exists = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='resellers' LIMIT 1")->fetchColumn();
        if (!$exists) {
            return false;
        }

        /*
         * UNION (sem ALL) evita loop caso uma instalação antiga tenha uma
         * referência circular acidental na árvore de revendas.
         */
        $sql = "WITH RECURSIVE chain(id,master_reseller_id,status) AS (
                    SELECT id,master_reseller_id,status FROM resellers WHERE id=:id AND tenant_id=:tenant_id
                    UNION
                    SELECT r.id,r.master_reseller_id,r.status
                    FROM resellers r
                    INNER JOIN chain c ON r.id=c.master_reseller_id
                )
                SELECT 1
                FROM chain
                WHERE status<>'active'";
        if (!$includeSelf) {
            $sql .= ' AND id<>:self_id';
        }
        $sql .= ' LIMIT 1';

        $st = $db->prepare($sql);
        $params = [':id' => $resellerId];
        if (!$includeSelf) {
            $params[':self_id'] = $resellerId;
        }
        $st->execute($params);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        /* Falha de verificação nunca deve derrubar o painel. */
        return false;
    }
}

function panelAuthenticate(string $login, string $password): array
{    panelEnsureAuthSchema();
    $db = panelDb();
    $login = trim($login);

    if ($login === '' || $password === '') {
        throw new InvalidArgumentException('Informe o usuário/e-mail e a senha.');
    }

    panelLoginRateLimitCheck($login);

    $tenantId = function_exists('whiteLabelCurrentTenantId')
        ? whiteLabelCurrentTenantId()
        : 0;

    $st = $db->prepare("SELECT * FROM panel_accounts
        WHERE tenant_id=:tenant_id
        AND (lower(username)=lower(:login) OR lower(email)=lower(:login))
        ORDER BY CASE WHEN lower(username)=lower(:login2) THEN 0 ELSE 1 END, id ASC
        LIMIT 1");

    $st->execute([
        ':tenant_id' => $tenantId,
        ':login' => $login,
        ':login2' => $login
    ]);
    $account = $st->fetch();

    if ($account) {
        if ((string)$account['status'] !== 'active') {
            panelLoginLog($login, false, 'Conta desativada', 'super_admin', (int)$account['id']);
            throw new RuntimeException('Esta conta está desativada.');
        }
        if (!password_verify($password, (string)$account['password_hash'])) {
            panelLoginLog($login, false, 'Senha inválida', 'super_admin', (int)$account['id']);
            throw new RuntimeException('Usuário/e-mail ou senha inválidos.');
        }

        $db->prepare('UPDATE panel_accounts SET last_access_at=:now WHERE id=:id')->execute([
            ':now' => date('Y-m-d H:i:s'), ':id' => (int)$account['id']
        ]);
        panelLoginLog($login, true, '', 'super_admin', (int)$account['id']);
        return [
            'account_type' => 'super_admin',
            'account_id' => (int)$account['id'],
            'username' => (string)$account['username'],
            'display_name' => (string)($account['display_name'] ?: $account['username']),
            'role_id' => 0,
            'role_name' => 'Super Admin',
            'credits' => null,
            'master_reseller_id' => null,
            'force_password_change' => 0,
        ];
    }

    // R30: em manutenção somente o Super Admin pode autenticar.
    if (function_exists('panelMaintenanceEnabled') && panelMaintenanceEnabled()) {
        panelLoginLog($login, false, 'Modo manutenção');
        throw new RuntimeException(panelMaintenanceMessage());
    }

    $tableExists = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='resellers' LIMIT 1")->fetchColumn();
    if (!$tableExists) {
        panelLoginLog($login, false, 'Conta não encontrada');
        throw new RuntimeException('Usuário/e-mail ou senha inválidos.');
    }

    $st = $db->prepare("SELECT r.*, pr.name AS role_name
        FROM resellers r
        LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id
        WHERE r.username=:login_exact OR lower(r.username)=lower(:login) OR lower(r.email)=lower(:login)
        ORDER BY CASE WHEN r.username=:login_exact2 THEN 0 WHEN lower(r.username)=lower(:login2) THEN 1 ELSE 2 END, r.id ASC
        LIMIT 1");
    $st->execute([
        ':login_exact' => $login,
        ':login' => $login,
        ':login_exact2' => $login,
        ':login2' => $login,
    ]);
    $reseller = $st->fetch();

    // SQLite NOCASE não cobre todos os caracteres acentuados. Se não localizar,
    // faz uma comparação Unicode no PHP para que usuários de qualquer nível
    // possam entrar mesmo usando variação de maiúsculas/minúsculas com acentos.
    if (!$reseller && function_exists('mb_strtolower')) {
        $wanted = mb_strtolower($login, 'UTF-8');
        $all = $db->query("SELECT r.*, pr.name AS role_name
            FROM resellers r
            LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id
            ORDER BY r.id ASC")->fetchAll() ?: [];
        foreach ($all as $candidate) {
            $u = mb_strtolower((string)($candidate['username'] ?? ''), 'UTF-8');
            $e = mb_strtolower((string)($candidate['email'] ?? ''), 'UTF-8');
            if ($u === $wanted || ($e !== '' && $e === $wanted)) {
                $reseller = $candidate;
                break;
            }
        }
    }

    if (!$reseller) {
        panelLoginLog($login, false, 'Conta não encontrada');
        throw new RuntimeException('Usuário/e-mail ou senha inválidos.');
    }

    if ((string)$reseller['status'] !== 'active') {
        panelLoginLog($login, false, 'Revenda desativada', 'reseller', (int)$reseller['id']);
        throw new RuntimeException(panelSetting('resellers.inactive_message', 'Esta revenda está desativada.'));
    }

    if (panelResellerHierarchyBlocked((int)$reseller['id'], false)) {
        panelLoginLog($login, false, 'Painel superior bloqueado', 'reseller', (int)$reseller['id']);
        throw new RuntimeException('Este painel está temporariamente bloqueado pelo nível superior.');
    }

    $plain = panelDecryptSecret((string)$reseller['password_enc']);
    if ($plain === '' || !hash_equals($plain, $password)) {
        panelLoginLog($login, false, 'Senha inválida', 'reseller', (int)$reseller['id']);
        throw new RuntimeException('Usuário/e-mail ou senha inválidos.');
    }

    if (!panelSettingBool('resellers.allow_login_zero_credits', true)
        && (float)($reseller['credits'] ?? 0) <= 0
        && !panelUserCan('credits.infinite', [
            'account_type'=>'reseller','account_id'=>(int)$reseller['id'],'role_id'=>(int)($reseller['permission_role_id']??0)
        ])) {
        panelLoginLog($login, false, 'Saldo zero bloqueado', 'reseller', (int)$reseller['id']);
        throw new RuntimeException('Seu painel está sem créditos. Entre em contato com o responsável para liberar o acesso.');
    }

    $db->prepare('UPDATE resellers SET last_access_at=:now,updated_at=:now2 WHERE id=:id')->execute([
        ':now' => date('Y-m-d H:i:s'), ':now2' => date('Y-m-d H:i:s'), ':id' => (int)$reseller['id']
    ]);
    panelLoginLog($login, true, '', 'reseller', (int)$reseller['id']);

    return [
        'account_type' => 'reseller',
        'account_id' => (int)$reseller['id'],
        'username' => (string)$reseller['username'],
        'display_name' => (string)($reseller['customer_name'] ?: $reseller['username']),
        'role_id' => (int)$reseller['permission_role_id'],
        'role_name' => (string)($reseller['role_name'] ?: 'Revenda'),
        'credits' => (float)$reseller['credits'],
        'master_reseller_id' => $reseller['master_reseller_id'] !== null ? (int)$reseller['master_reseller_id'] : null,
        'force_password_change' => (int)$reseller['force_password_change'],
    ];
}

function panelLogout(bool $destroy = true): void
{
    panelStartSession();
    panelEnsureAuthSchema();

    $hash = session_id() !== '' ? hash('sha256', session_id()) : '';
    if ($hash !== '') {
        try {
            panelDb()->prepare('DELETE FROM panel_login_sessions WHERE session_hash=:hash')->execute([':hash' => $hash]);
        } catch (Throwable $e) {
        }
    }

    $_SESSION = [];
    if ($destroy && session_status() === PHP_SESSION_ACTIVE) {
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'] ?: '/', $params['domain'] ?? '', (bool)$params['secure'], (bool)$params['httponly']);
        }
        session_destroy();
    }
}

function panelCurrentUser(bool $touch = true): ?array
{
    panelStartSession();
    panelEnsureAuthSchema();

    $auth = $_SESSION['panel_auth'] ?? null;
    if (!is_array($auth) || empty($auth['account_type']) || empty($auth['account_id'])) {
        return null;
    }
    if (isset($auth['tenant_id']) && (int)$auth['tenant_id'] !== whiteLabelCurrentTenantId()) {
        return null;
    }

    $sessionTenant = whiteLabelCurrentTenantId();
    if ($sessionTenant > 0 && (int)($auth['saas_access_generation'] ?? 0) !== wsSaasSessionGeneration($sessionTenant)) {
        return null;
    }

    $last = (int)($_SESSION['panel_last_activity'] ?? 0);
    if ($last > 0 && (time() - $last) > panelAuthIdleTimeout()) {
        return null;
    }

    $db = panelDb();
    $type = (string)$auth['account_type'];
    $id = (int)$auth['account_id'];

    // Uma sessão removida em Sessões Ativas deixa de ser válida imediatamente.
    try {
        $sessionHash = hash('sha256', session_id());
        $sessionCheck = $db->prepare("SELECT 1 FROM panel_login_sessions
            WHERE session_hash=:hash AND account_type=:type AND account_id=:id
              AND datetime(expires_at)>=datetime(:now) LIMIT 1");
        $sessionCheck->execute([
            ':hash'=>$sessionHash, ':type'=>$type, ':id'=>$id, ':now'=>date('Y-m-d H:i:s')
        ]);
        if (!$sessionCheck->fetchColumn()) return null;
    } catch (Throwable $e) {
        // Não aceitar uma sessão cuja revogação não pôde ser verificada.
        return null;
    }

    if ($type === 'super_admin') {
        $st = $db->prepare("SELECT * FROM panel_accounts WHERE id=:id AND tenant_id=:tenant_id AND account_type='super_admin' AND status='active' LIMIT 1");
        $st->execute([':id' => $id, ':tenant_id' => whiteLabelCurrentTenantId()]);
        $row = $st->fetch();
        if (!$row) return null;
        $user = [
            'account_type' => 'super_admin',
            'account_id' => $id,
            'username' => (string)$row['username'],
            'display_name' => (string)($row['display_name'] ?: $row['username']),
            'role_id' => 0,
            'role_name' => 'Super Admin',
            'credits' => null,
            'master_reseller_id' => null,
            'force_password_change' => 0,
        ];
    } elseif ($type === 'reseller') {
        $tableExists = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='resellers' LIMIT 1")->fetchColumn();
        if (!$tableExists) return null;
        $st = $db->prepare("SELECT r.*, pr.name AS role_name
            FROM resellers r LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id
            WHERE r.id=:id AND r.status='active' LIMIT 1");
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) return null;
        if (panelResellerHierarchyBlocked($id, false)) return null;
        $user = [
            'account_type' => 'reseller',
            'account_id' => $id,
            'username' => (string)$row['username'],
            'display_name' => (string)($row['customer_name'] ?: $row['username']),
            'role_id' => (int)$row['permission_role_id'],
            'role_name' => (string)($row['role_name'] ?: 'Revenda'),
            'credits' => (float)$row['credits'],
            'master_reseller_id' => $row['master_reseller_id'] !== null ? (int)$row['master_reseller_id'] : null,
            'force_password_change' => (int)$row['force_password_change'],
        ];
    } else {
        return null;
    }

    // R30: ao ativar manutenção, sessões de revendas já abertas também deixam
    // de acessar imediatamente. A sessão do Super Admin permanece válida.
    if (!panelIsSuperAdmin($user) && function_exists('panelMaintenanceEnabled') && panelMaintenanceEnabled()) {
        return null;
    }

    if ($touch) {
        $_SESSION['panel_last_activity'] = time();
        $_SESSION['panel_auth']['username'] = $user['username'];
        $_SESSION['panel_auth']['role_id'] = $user['role_id'];
        $_SESSION['panel_auth']['role_name'] = $user['role_name'];

        $hash = hash('sha256', session_id());
        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + panelAuthIdleTimeout());
        try {
            $db->prepare("UPDATE panel_login_sessions
                SET username=:username,last_seen_at=:seen,expires_at=:expires
                WHERE session_hash=:hash")->execute([
                    ':username' => $user['username'],
                    ':seen' => $now,
                    ':expires' => $expires,
                    ':hash' => $hash,
                ]);
        } catch (Throwable $e) {
        }
    }

    return $user;
}

function panelRequireLogin(bool $json = false): array
{
    panelStartSession();
    $authExists = isset($_SESSION['panel_auth']) && is_array($_SESSION['panel_auth']);
    $last = (int)($_SESSION['panel_last_activity'] ?? 0);
    $expired = $authExists && $last > 0 && (time() - $last) > panelAuthIdleTimeout();
    $hierarchyBlocked = false;
    $maintenanceBlocked = false;
    if ($authExists && (string)($_SESSION['panel_auth']['account_type'] ?? '') === 'reseller') {
        $hierarchyBlocked = panelResellerHierarchyBlocked((int)($_SESSION['panel_auth']['account_id'] ?? 0), true);
        $maintenanceBlocked = function_exists('panelMaintenanceEnabled') && panelMaintenanceEnabled();
    }

    $user = panelCurrentUser(true);
    if ($user) return $user;

    panelLogout();

    if ($json) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => false,
            'error' => $maintenanceBlocked
                ? panelMaintenanceMessage()
                : ($hierarchyBlocked
                    ? 'Este painel está bloqueado pelo nível superior.'
                    : ($expired ? 'Sua sessão expirou por inatividade.' : 'Faça login para continuar.')),
            'login_required' => true,
            'hierarchy_blocked' => $hierarchyBlocked,
            'maintenance' => $maintenanceBlocked,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $target = 'login.php' . ($maintenanceBlocked ? '?maintenance=1' : ($hierarchyBlocked ? '?blocked=1' : ($expired ? '?expired=1' : '')));
    header('Location: ' . $target);
    exit;
}

function panelIsSuperAdmin(?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    return is_array($user) && (string)($user['account_type'] ?? '') === 'super_admin';
}

function panelCurrentResellerId(): int
{
    $user = panelCurrentUser(false);
    return is_array($user) && (string)($user['account_type'] ?? '') === 'reseller'
        ? (int)$user['account_id']
        : 0;
}

function panelUserPermissionMap(?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) return [];
    if (panelIsSuperAdmin($user)) return ['*' => true];

    $roleId = (int)($user['role_id'] ?? 0);
    if ($roleId <= 0) return [];

    /*
     * Cache apenas durante ESTA requisição PHP.
     * Em cada nova requisição o banco é lido novamente, então qualquer
     * alteração feita na página Permissões passa a valer imediatamente.
     */
    static $requestCache = [];
    if (isset($requestCache[$roleId])) {
        return $requestCache[$roleId];
    }

    try {
        $st = panelDb()->prepare("SELECT permission_key
            FROM permission_role_values
            WHERE role_id=:role AND enabled=1
            ORDER BY permission_key");
        $st->execute([':role' => $roleId]);
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $key) {
            $map[(string)$key] = true;
        }
        $requestCache[$roleId] = $map;
        return $map;
    } catch (Throwable $e) {
        $requestCache[$roleId] = [];
        return [];
    }
}

function panelUserCan(string $permissionKey, ?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;

    $permissions = panelUserPermissionMap($user);
    return !empty($permissions[$permissionKey]);
}

function panelUserHasAnyPermission(array $keys, ?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;

    $permissions = panelUserPermissionMap($user);
    foreach ($keys as $key) {
        if (!empty($permissions[(string)$key])) return true;
    }
    return false;
}

function panelUserCanPrefix(string $prefix, ?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;

    foreach (panelUserPermissionMap($user) as $key => $enabled) {
        if ($enabled && str_starts_with((string)$key, $prefix)) {
            return true;
        }
    }
    return false;
}

function panelPermissionStateHash(?array $user = null): string
{
    $user ??= panelCurrentUser(false);
    if (!$user) return '';

    if (panelIsSuperAdmin($user)) {
        return hash('sha256', implode('|', [
            'super_admin',
            (string)($user['account_id'] ?? 0),
            (string)($user['username'] ?? ''),
            (string)($user['role_name'] ?? 'Super Admin'),
        ]));
    }

    $roleId = (int)($user['role_id'] ?? 0);
    $parts = [
        'reseller',
        (string)($user['account_id'] ?? 0),
        (string)$roleId,
        (string)($user['role_name'] ?? ''),
        (string)($user['credits'] ?? 0),
        (string)($user['master_reseller_id'] ?? 0),
    ];

    try {
        $st = panelDb()->prepare("SELECT permission_key, enabled
            FROM permission_role_values
            WHERE role_id=:role
            ORDER BY permission_key");
        $st->execute([':role' => $roleId]);
        foreach ($st->fetchAll() ?: [] as $row) {
            $parts[] = (string)$row['permission_key'] . '=' . ((int)$row['enabled'] === 1 ? '1' : '0');
        }
    } catch (Throwable $e) {
        $parts[] = 'permission-read-error';
    }

    return hash('sha256', implode('|', $parts));
}



function panelEnsureMenuFavoritesSchema(): void
{
    static $done = false;
    if ($done) return;

    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS panel_menu_favorites (
        account_type TEXT NOT NULL,
        account_id INTEGER NOT NULL,
        menu_key TEXT NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        PRIMARY KEY(account_type, account_id, menu_key)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_panel_menu_favorites_account
        ON panel_menu_favorites(account_type, account_id, sort_order, created_at)");
    $done = true;
}

function panelMenuFavoriteKeys(?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) return [];

    panelEnsureMenuFavoritesSchema();
    try {
        $st = panelDb()->prepare("SELECT menu_key FROM panel_menu_favorites
            WHERE account_type=:type AND account_id=:id
            ORDER BY sort_order ASC, created_at ASC, menu_key ASC");
        $st->execute([
            ':type' => (string)($user['account_type'] ?? ''),
            ':id' => (int)($user['account_id'] ?? 0),
        ]);
        return array_values(array_unique(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    } catch (Throwable $e) {
        return [];
    }
}

function panelSetMenuFavorite(string $menuKey, bool $favorite, ?array $user = null): void
{
    $user ??= panelCurrentUser(false);
    if (!$user) throw new RuntimeException('Sessão inválida.');

    $menuKey = trim($menuKey);
    if (!preg_match('/^[a-z0-9_\-]{2,80}$/', $menuKey)) {
        throw new InvalidArgumentException('Item de menu inválido.');
    }

    panelEnsureMenuFavoritesSchema();
    $db = panelDb();
    $params = [
        ':type' => (string)($user['account_type'] ?? ''),
        ':id' => (int)($user['account_id'] ?? 0),
        ':key' => $menuKey,
    ];

    if ($favorite) {
        $st = $db->prepare("SELECT COALESCE(MAX(sort_order),0)+10 FROM panel_menu_favorites
            WHERE account_type=:type AND account_id=:id");
        $st->execute([':type'=>$params[':type'], ':id'=>$params[':id']]);
        $order = (int)($st->fetchColumn() ?: 10);
        $ins = $db->prepare("INSERT OR IGNORE INTO panel_menu_favorites(
            account_type,account_id,menu_key,sort_order,created_at
        ) VALUES(:type,:id,:key,:sort_order,:created_at)");
        $ins->execute($params + [':sort_order'=>$order, ':created_at'=>date('Y-m-d H:i:s')]);
    } else {
        $del = $db->prepare("DELETE FROM panel_menu_favorites
            WHERE account_type=:type AND account_id=:id AND menu_key=:key");
        $del->execute($params);
    }
}

function panelDescendantResellerIds(int $resellerId, bool $includeSelf = false): array
{
    if ($resellerId <= 0) return [];
    try {
        $st = panelDb()->prepare("WITH RECURSIVE tree(id) AS (
            SELECT id FROM resellers WHERE id=:root
            UNION ALL
            SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
        ) SELECT id FROM tree");
        $st->execute([':root' => $resellerId]);
        $ids = array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: [])));
        if (!$includeSelf) {
            $ids = array_values(array_filter($ids, static fn(int $id): bool => $id !== $resellerId));
        }
        return $ids;
    } catch (Throwable $e) {
        return $includeSelf ? [$resellerId] : [];
    }
}

function panelAccessibleResellerUsernames(bool $includeSelf = true): array
{
    $user = panelCurrentUser(false);
    if (!$user || panelIsSuperAdmin($user)) return [];
    $root = (int)$user['account_id'];
    if ($root <= 0) return [];

    /* Recursive CTE avoids SQLite's variable limit on large reseller trees. */
    $sql = "WITH RECURSIVE tree(id) AS (
        SELECT id FROM resellers WHERE id=:root
        UNION ALL
        SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
    )
    SELECT username FROM resellers
    WHERE id IN (SELECT id FROM tree)";
    if (!$includeSelf) $sql .= ' AND id<>:root_exclude';
    $sql .= ' ORDER BY username';

    $st = panelDb()->prepare($sql);
    $st->bindValue(':root', $root, PDO::PARAM_INT);
    if (!$includeSelf) $st->bindValue(':root_exclude', $root, PDO::PARAM_INT);
    $st->execute();
    return array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: [])));
}

function panelCanAccessResellerUsername(string $username): bool
{
    $user = panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;
    $allowed = panelAccessibleResellerUsernames(true);
    foreach ($allowed as $candidate) {
        if (strcasecmp($candidate, $username) === 0) return true;
    }
    return false;
}

function panelCanManageResellerId(int $targetId): bool
{
    $user = panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;
    $root = (int)$user['account_id'];
    return in_array($targetId, panelDescendantResellerIds($root, false), true);
}

function panelOnlineUsersCount(?array $user = null): ?int
{
    $user ??= panelCurrentUser(false);
    if (!$user) return 0;
    $tenantId = whiteLabelCurrentTenantId();
    if ($tenantId < 0) return 0;
    try {
        panelEnsureAuthSchema();
        $db = panelDb();
        $params = [
            ':current_tenant' => $tenantId,
            ':limit' => date('Y-m-d H:i:s', time() - 300),
            ':now' => date('Y-m-d H:i:s'),
        ];
        $scope = [];
        if (panelIsSuperAdmin($user)) {
            $scope[] = "(s.account_type='super_admin' AND EXISTS (
                SELECT 1 FROM panel_accounts a WHERE a.id=s.account_id
                AND a.tenant_id=:current_tenant AND a.account_type='super_admin' AND a.status='active'))";
        }
        $hasResellers = $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='resellers'")->fetchColumn();
        if ($hasResellers) {
            $resellerScope = '';
            if (!panelIsSuperAdmin($user)) {
                $ids = array_values(array_unique(array_filter(array_map('intval', panelDescendantResellerIds((int)$user['account_id'], true)), static fn(int $id): bool => $id > 0)));
                $resellerScope = $ids ? ' AND s.account_id IN (' . implode(',', $ids) . ')' : ' AND 1=0';
            }
            $scope[] = "(s.account_type='reseller'" . $resellerScope . " AND EXISTS (
                SELECT 1 FROM resellers r WHERE r.id=s.account_id
                AND r.tenant_id=:current_tenant AND r.status='active'))";
        }
        if (!$scope) return 0;
        // Pessoas conectadas, não abas/sessões duplicadas; somente a árvore visível.
        $st = $db->prepare("SELECT COUNT(*) FROM (
            SELECT s.account_type,s.account_id FROM panel_login_sessions s
            WHERE datetime(s.last_seen_at)>=datetime(:limit) AND datetime(s.expires_at)>=datetime(:now)
            AND (" . implode(' OR ', $scope) . ") GROUP BY s.account_type,s.account_id
        ) online_accounts");
        $st->execute($params);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}

function panelPrimaryUsername(): string {
    panelEnsureAuthSchema();
    $st=panelDb()->prepare("SELECT username FROM panel_accounts WHERE tenant_id=:tenant_id AND account_type='super_admin' ORDER BY id LIMIT 1");
    $st->execute([':tenant_id'=>whiteLabelCurrentTenantId()]);
    return trim((string)$st->fetchColumn()) ?: 'Conta principal';
}
