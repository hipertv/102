<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/resellers.php';

function panelEnsureReferralSchema(): void
{
    static $done = false;
    if ($done) return;

    panelEnsureResellersSchema();
    $db = panelDb();

    $resellerColumns = [];
    foreach ($db->query('PRAGMA table_info(resellers)')->fetchAll() ?: [] as $column) {
        $resellerColumns[(string)($column['name'] ?? '')] = true;
    }
    if (!isset($resellerColumns['monthly_renewal_day'])) {
        $db->exec("ALTER TABLE resellers ADD COLUMN monthly_renewal_day INTEGER NOT NULL DEFAULT 0");
    }
    if (!isset($resellerColumns['reload_mode'])) {
        $db->exec("ALTER TABLE resellers ADD COLUMN reload_mode TEXT NOT NULL DEFAULT 'difference'");
    }

    $db->exec("CREATE TABLE IF NOT EXISTS reseller_referral_settings (
        account_type TEXT NOT NULL,
        account_id INTEGER NOT NULL,
        public_token TEXT NOT NULL UNIQUE,
        welcome_message TEXT NOT NULL DEFAULT '',
        default_role_id INTEGER NOT NULL DEFAULT 0,
        initial_credits REAL NOT NULL DEFAULT 0,
        monthly_type TEXT NOT NULL DEFAULT 'none',
        monthly_value REAL NOT NULL DEFAULT 0,
        renewal_day INTEGER NOT NULL DEFAULT 0,
        recurrence_days INTEGER NOT NULL DEFAULT 30,
        reload_credits INTEGER NOT NULL DEFAULT 0,
        reload_mode TEXT NOT NULL DEFAULT 'difference',
        min_connections_charge INTEGER NOT NULL DEFAULT 0,
        max_clients INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        PRIMARY KEY(account_type, account_id)
    )");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_referral_settings_token
        ON reseller_referral_settings(public_token)");

    $db->exec("CREATE TABLE IF NOT EXISTS reseller_referral_registrations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_account_type TEXT NOT NULL,
        owner_account_id INTEGER NOT NULL,
        new_reseller_id INTEGER NOT NULL,
        public_token TEXT NOT NULL,
        ip_address TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        FOREIGN KEY(new_reseller_id) REFERENCES resellers(id) ON DELETE CASCADE
    )");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_referral_registrations_owner
        ON reseller_referral_registrations(owner_account_type, owner_account_id, created_at)");

    $db->exec("CREATE TABLE IF NOT EXISTS reseller_referral_welcome (
        reseller_id INTEGER PRIMARY KEY,
        owner_account_type TEXT NOT NULL,
        owner_account_id INTEGER NOT NULL,
        message_template TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        dismissed_at TEXT,
        dismissed_action TEXT NOT NULL DEFAULT '',
        FOREIGN KEY(reseller_id) REFERENCES resellers(id) ON DELETE CASCADE
    )");

    $done = true;
}

function panelReferralDefaultMessage(): string
{
    return "🎉 *SEJA BEM-VINDO AO PAINEL!* 🎉\n\n"
        . "Olá, *{name}* 👋\n\n"
        . "Seu acesso foi criado com sucesso! Confira abaixo seus dados de acesso:\n\n"
        . "📌 *Usuário:* {username}\n"
        . "🔐 *Senha:* {password}\n"
        . "💌 *E-mail:* {email}\n"
        . "📱 *WhatsApp:* {whatsapp}\n\n"
        . "🌐 *Acesse seu painel:*\n{panel_url}";
}

function panelReferralToken(): string
{
    return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
}

function panelReferralBaseUrl(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $scheme = $https ? 'https' : 'http';
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') $host = 'localhost';

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    $dir = rtrim(dirname($script), '/.');
    if ($dir === '') $dir = '';

    return $scheme . '://' . $host . $dir;
}

function panelReferralPublicUrl(array $settings): string
{
    return panelReferralBaseUrl() . '/indicacao.php?ref=' . rawurlencode((string)$settings['public_token']);
}

function panelReferralRoleCreatePermission(array $role): string
{
    return match ((string)($role['slug'] ?? '')) {
        'admin' => 'permissions.create_admin',
        'atendimento-cliente' => 'permissions.create_support',
        'dono-servidor' => 'permissions.create_server_owner',
        'revenda-master' => 'permissions.create_master',
        'revenda-ultra' => 'permissions.create_ultra',
        default => 'permissions.create_reseller',
    };
}

function panelReferralCreatableRoles(array $user): array
{
    $roles = panelPermissionRoles();
    if (panelIsSuperAdmin($user)) return $roles;

    $out = [];
    foreach ($roles as $role) {
        if (panelUserCan(panelReferralRoleCreatePermission($role), $user)) {
            $out[] = $role;
        }
    }
    return $out;
}

function panelReferralCanUse(?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;
    if (function_exists('panelSettingBool') && !panelSettingBool('resellers.referral_enabled', true)) return false;
    return panelUserCan('resellers.referral_link', $user);
}

function panelReferralEnsureSettings(?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) throw new RuntimeException('Sessão inválida.');
    if (!panelReferralCanUse($user)) {
        throw new RuntimeException('Você não tem permissão para usar Link de Indicação.');
    }

    panelEnsureReferralSchema();
    $db = panelDb();
    $type = (string)$user['account_type'];
    $id = (int)$user['account_id'];

    $st = $db->prepare("SELECT * FROM reseller_referral_settings
        WHERE account_type=:type AND account_id=:id LIMIT 1");
    $st->execute([':type' => $type, ':id' => $id]);
    $row = $st->fetch();
    if ($row) return $row;

    $roles = panelReferralCreatableRoles($user);
    $defaultRoleId = 0;
    foreach ($roles as $role) {
        if ((string)($role['slug'] ?? '') === 'revenda') {
            $defaultRoleId = (int)$role['id'];
            break;
        }
    }
    if ($defaultRoleId <= 0 && $roles) $defaultRoleId = (int)$roles[0]['id'];

    $now = date('Y-m-d H:i:s');
    for ($i = 0; $i < 6; $i++) {
        try {
            $token = panelReferralToken();
            $ins = $db->prepare("INSERT INTO reseller_referral_settings(
                account_type,account_id,public_token,welcome_message,default_role_id,
                initial_credits,monthly_type,monthly_value,renewal_day,recurrence_days,
                reload_credits,reload_mode,min_connections_charge,max_clients,created_at,updated_at
            ) VALUES(
                :type,:id,:token,:message,:role,0,'none',0,0,30,0,'difference',0,0,:created,:updated
            )");
            $ins->execute([
                ':type' => $type,
                ':id' => $id,
                ':token' => $token,
                ':message' => panelReferralDefaultMessage(),
                ':role' => $defaultRoleId,
                ':created' => $now,
                ':updated' => $now,
            ]);
            break;
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'public_token') === false || $i >= 5) throw $e;
        }
    }

    $st->execute([':type' => $type, ':id' => $id]);
    $row = $st->fetch();
    if (!$row) throw new RuntimeException('Não foi possível criar o Link de Indicação.');
    return $row;
}

function panelReferralSettingsByToken(string $token): ?array
{
    panelEnsureReferralSchema();
    $token = trim($token);
    if ($token === '' || strlen($token) > 100) return null;
    $st = panelDb()->prepare('SELECT * FROM reseller_referral_settings WHERE public_token=:token LIMIT 1');
    $st->execute([':token' => $token]);
    $row = $st->fetch();
    return $row ?: null;
}

function panelReferralOwnerUser(array $settings): ?array
{
    panelEnsureReferralSchema();
    $db = panelDb();
    $type = (string)($settings['account_type'] ?? '');
    $id = (int)($settings['account_id'] ?? 0);
    if ($id <= 0) return null;

    if ($type === 'super_admin') {
        $st = $db->prepare("SELECT * FROM panel_accounts WHERE id=:id AND account_type='super_admin' LIMIT 1");
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row || (string)$row['status'] !== 'active') return null;
        return [
            'account_type' => 'super_admin',
            'account_id' => (int)$row['id'],
            'username' => (string)$row['username'],
            'display_name' => (string)($row['display_name'] ?: $row['username']),
            'role_id' => 0,
            'role_name' => 'Super Admin',
            'credits' => null,
            'master_reseller_id' => null,
        ];
    }

    if ($type !== 'reseller') return null;
    $st = $db->prepare("SELECT r.*,pr.name AS role_name
        FROM resellers r LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id
        WHERE r.id=:id LIMIT 1");
    $st->execute([':id' => $id]);
    $r = $st->fetch();
    if (!$r || (string)$r['status'] !== 'active') return null;
    if (panelResellerHierarchyBlocked((int)$r['id'], false)) return null;

    return [
        'account_type' => 'reseller',
        'account_id' => (int)$r['id'],
        'username' => (string)$r['username'],
        'display_name' => (string)($r['customer_name'] ?: $r['username']),
        'role_id' => (int)$r['permission_role_id'],
        'role_name' => (string)($r['role_name'] ?: 'Revenda'),
        'credits' => (float)$r['credits'],
        'master_reseller_id' => $r['master_reseller_id'] !== null ? (int)$r['master_reseller_id'] : null,
    ];
}

function panelReferralOwnerCanCreateRole(array $owner, int $roleId): bool
{
    $role = panelPermissionRole($roleId);
    if (!$role) return false;
    if (panelIsSuperAdmin($owner)) return true;
    return panelUserCan(panelReferralRoleCreatePermission($role), $owner);
}

function panelReferralAvailableServerIds(array $owner): array
{
    $db = panelDb();
    if (panelIsSuperAdmin($owner)) {
        return array_values(array_unique(array_map('intval',
            $db->query("SELECT id FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")
                ->fetchAll(PDO::FETCH_COLUMN) ?: []
        )));
    }

    $st = $db->prepare("SELECT server_id FROM reseller_servers
        WHERE reseller_id=:id AND sync_status IN ('synced','access','error') ORDER BY server_id");
    $st->execute([':id' => (int)$owner['account_id']]);
    return array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: [])));
}

function panelReferralUsernameKey(string $value): string
{
    $value = trim($value);
    if (class_exists('Normalizer')) {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);
        if (is_string($normalized)) $value = $normalized;
    }
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function panelReferralUsernameExists(string $username): bool
{
    $wanted = panelReferralUsernameKey($username);
    foreach (panelDb()->query('SELECT username FROM resellers ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) ?: [] as $existing) {
        if (panelReferralUsernameKey((string)$existing) === $wanted) return true;
    }
    return false;
}

function panelReferralDebitOwner(array $owner, float $amount): void
{
    if ($amount <= 0 || panelIsSuperAdmin($owner) || panelUserCan('credits.infinite', $owner)) return;

    $db = panelDb();
    $id = (int)$owner['account_id'];
    $st = $db->prepare('SELECT credits FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
    $st->execute([':id' => $id]);
    $balance = (float)($st->fetchColumn() ?: 0);
    if ($balance < $amount) {
        throw new RuntimeException('O responsável pelo link não possui créditos suficientes para concluir este cadastro.');
    }
    $db->prepare('UPDATE resellers SET credits=credits-:amount,updated_at=:now WHERE id=:id')->execute([
        ':amount' => $amount,
        ':now' => date('Y-m-d H:i:s'),
        ':id' => $id,
    ]);
}

function panelReferralDueDate(int $renewalDay, int $recurrenceDays): string
{
    $now = new DateTimeImmutable('now');
    $recurrenceDays = max(1, min(3650, $recurrenceDays));
    if ($renewalDay <= 0) {
        return $now->modify('+' . $recurrenceDays . ' days')->format('Y-m-d');
    }

    $renewalDay = max(1, min(28, $renewalDay));
    $year = (int)$now->format('Y');
    $month = (int)$now->format('m');
    $candidate = $now->setDate($year, $month, $renewalDay)->setTime(23, 30);
    if ($candidate <= $now) {
        $next = $now->modify('first day of next month');
        $candidate = $next->setDate((int)$next->format('Y'), (int)$next->format('m'), $renewalDay)->setTime(23, 30);
    }
    return $candidate->format('Y-m-d');
}

function panelReferralRegister(array $settings, array $input): array
{
    panelEnsureReferralSchema();
    $db = panelDb();
    $owner = panelReferralOwnerUser($settings);
    if (!$owner || !panelReferralCanUse($owner)) {
        throw new RuntimeException('Este link de indicação não está disponível no momento.');
    }

    $roleId = (int)($settings['default_role_id'] ?? 0);
    if ($roleId <= 0 || !panelReferralOwnerCanCreateRole($owner, $roleId)) {
        throw new RuntimeException('O responsável por este link precisa configurar uma permissão válida antes de receber novos cadastros.');
    }

    $username = trim((string)($input['username'] ?? ''));
    if (class_exists('Normalizer')) {
        $normalized = Normalizer::normalize($username, Normalizer::FORM_C);
        if (is_string($normalized)) $username = $normalized;
    }
    if (!preg_match('/^[\p{L}\p{N}._-]{6,64}$/u', $username)) {
        throw new InvalidArgumentException('O usuário deve ter de 6 a 64 caracteres e usar letras, números, ponto, traço ou sublinhado.');
    }
    if (panelReferralUsernameExists($username)) {
        throw new InvalidArgumentException('Este usuário já está em uso. Escolha outro.');
    }

    $password = (string)($input['password'] ?? '');
    $confirm = (string)($input['confirm_password'] ?? '');
    if (strlen($password) < 8) throw new InvalidArgumentException('A senha precisa ter no mínimo 8 caracteres.');
    if (!hash_equals($password, $confirm)) throw new InvalidArgumentException('As senhas não conferem.');

    $name = trim((string)($input['name'] ?? ''));
    $email = trim((string)($input['email'] ?? ''));
    $whatsapp = trim((string)($input['whatsapp'] ?? ''));
    if ($name === '') throw new InvalidArgumentException('Informe seu nome.');
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Informe um e-mail válido.');
    if ($whatsapp === '') throw new InvalidArgumentException('Informe seu WhatsApp.');

    $targetInfinite = resellerRoleHasInfiniteCredits($roleId);
    $initialCredits = $targetInfinite ? 0.0 : max(0.0, min(100000.0, (float)($settings['initial_credits'] ?? 0)));
    $monthlyType = (string)($settings['monthly_type'] ?? 'none');
    if (!in_array($monthlyType, ['none','connection','fixed','plan'], true)) $monthlyType = 'none';
    $monthlyEnabled = $monthlyType === 'none' ? 0 : 1;
    $recurrence = max(1, min(3650, (int)($settings['recurrence_days'] ?? 30)));
    $dueDate = $monthlyEnabled ? panelReferralDueDate((int)($settings['renewal_day'] ?? 0), $recurrence) : '';

    $serverIds = panelReferralAvailableServerIds($owner);
    if (!panelIsSuperAdmin($owner) && !$serverIds) {
        throw new RuntimeException('O responsável por este link não possui servidor liberado para criar novas revendas.');
    }

    $now = date('Y-m-d H:i:s');
    $masterId = panelIsSuperAdmin($owner) ? null : (int)$owner['account_id'];
    $newId = 0;

    try {
        $db->beginTransaction();
        panelReferralDebitOwner($owner, $initialCredits);

        $st = $db->prepare("INSERT INTO resellers(
            username,password_enc,force_password_change,permission_role_id,credits,
            master_reseller_id,status,monthly_enabled,monthly_type,monthly_value,
            monthly_extra,monthly_due_date,monthly_due_time,recurrence_days,reload_credits,monthly_renewal_day,reload_mode,
            min_connections_charge,max_clients,deactivate_after_days,customer_name,email,
            telegram,whatsapp,dns_json,created_at,updated_at
        ) VALUES(
            :username,:password,0,:role,:credits,:master,'active',:monthly_enabled,:monthly_type,
            :monthly_value,0,:due_date,'23:30',:recurrence,:reload,:renewal_day,:reload_mode,:min_connections,:max_clients,
            0,:name,:email,'',:whatsapp,'{}',:created,:updated
        )");
        $st->execute([
            ':username' => $username,
            ':password' => resellerPasswordEncrypt($password),
            ':role' => $roleId,
            ':credits' => $initialCredits,
            ':master' => $masterId,
            ':monthly_enabled' => $monthlyEnabled,
            ':monthly_type' => $monthlyType === 'none' ? 'connection' : $monthlyType,
            ':monthly_value' => max(0.0, (float)($settings['monthly_value'] ?? 0)),
            ':due_date' => $dueDate,
            ':recurrence' => $recurrence,
            ':reload' => max(0, min(100000, (int)($settings['reload_credits'] ?? 0))),
            ':renewal_day' => max(0, min(28, (int)($settings['renewal_day'] ?? 0))),
            ':reload_mode' => in_array((string)($settings['reload_mode'] ?? 'difference'), ['difference','add'], true) ? (string)$settings['reload_mode'] : 'difference',
            ':min_connections' => max(0, (int)($settings['min_connections_charge'] ?? 0)),
            ':max_clients' => max(0, (int)($settings['max_clients'] ?? 0)),
            ':name' => $name,
            ':email' => $email,
            ':whatsapp' => $whatsapp,
            ':created' => $now,
            ':updated' => $now,
        ]);
        $newId = (int)$db->lastInsertId();

        $pa = $db->prepare("INSERT OR REPLACE INTO permission_assignments(
            subject_type,subject_id,role_id,created_at,updated_at
        ) VALUES('reseller',:sid,:role,:created,:updated)");
        $pa->execute([
            ':sid' => (string)$newId,
            ':role' => $roleId,
            ':created' => $now,
            ':updated' => $now,
        ]);

        $reg = $db->prepare("INSERT INTO reseller_referral_registrations(
            owner_account_type,owner_account_id,new_reseller_id,public_token,ip_address,created_at
        ) VALUES(:type,:owner,:new_id,:token,:ip,:created)");
        $reg->execute([
            ':type' => (string)$settings['account_type'],
            ':owner' => (int)$settings['account_id'],
            ':new_id' => $newId,
            ':token' => (string)$settings['public_token'],
            ':ip' => panelClientIp(),
            ':created' => $now,
        ]);

        $welcome = $db->prepare("INSERT OR REPLACE INTO reseller_referral_welcome(
            reseller_id,owner_account_type,owner_account_id,message_template,created_at,dismissed_at,dismissed_action
        ) VALUES(:rid,:type,:owner,:message,:created,NULL,'')");
        $welcome->execute([
            ':rid' => $newId,
            ':type' => (string)$settings['account_type'],
            ':owner' => (int)$settings['account_id'],
            ':message' => (string)($settings['welcome_message'] ?: panelReferralDefaultMessage()),
            ':created' => $now,
        ]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    $preErrors = [];
    if ($masterId !== null && $masterId > 0) {
        foreach ($serverIds as $serverId) {
            if (!resellerEnsureRemoteOnServer($masterId, (int)$serverId)) {
                $preErrors[] = 'Não foi possível preparar a conta responsável no servidor #' . (int)$serverId . '.';
            }
        }
    }
    $sync = resellerSyncCreate($newId, $serverIds);
    if ($preErrors) {
        $sync['errors'] = array_merge($preErrors, (array)($sync['errors'] ?? []));
    }

    /*
     * A criação pelo Link de Indicação deve respeitar EXATAMENTE o saldo
     * inicial configurado pelo dono do link. Se ele deixou 0, a nova conta
     * nasce com 0 — nunca herdamos o DEFAULT 10 da tabela nem um valor remoto.
     */
    if (!$targetInfinite) {
        $fixCredits = $db->prepare('UPDATE resellers SET credits=:credits,updated_at=:now WHERE id=:id');
        $fixCredits->execute([
            ':credits' => $initialCredits,
            ':now' => date('Y-m-d H:i:s'),
            ':id' => $newId,
        ]);
    }

    return [
        'id' => $newId,
        'username' => $username,
        'sync' => $sync,
    ];
}

function panelReferralWelcomeData(?array $user = null): ?array
{
    $user ??= panelCurrentUser(false);
    if (!$user || panelIsSuperAdmin($user) || (string)($user['account_type'] ?? '') !== 'reseller') return null;

    panelEnsureReferralSchema();
    $db = panelDb();
    $rid = (int)$user['account_id'];
    $st = $db->prepare("SELECT w.*,r.username,r.customer_name,r.email,r.whatsapp,r.password_enc
        FROM reseller_referral_welcome w
        INNER JOIN resellers r ON r.id=w.reseller_id
        WHERE w.reseller_id=:id AND w.dismissed_at IS NULL LIMIT 1");
    $st->execute([':id' => $rid]);
    $row = $st->fetch();
    if (!$row) return null;

    $template = (string)($row['message_template'] ?: panelReferralDefaultMessage());
    $replace = [
        '{name}' => (string)($row['customer_name'] ?: $row['username']),
        '{username}' => (string)$row['username'],
        '{email}' => (string)$row['email'],
        '{whatsapp}' => (string)$row['whatsapp'],
        '{password}' => resellerPasswordDecrypt((string)$row['password_enc']),
        '{panel_url}' => panelReferralBaseUrl() . '/login.php',
    ];
    $row['rendered_message'] = strtr($template, $replace);
    return $row;
}

function panelReferralDismissWelcome(int $resellerId, string $action): void
{
    panelEnsureReferralSchema();
    if ($resellerId <= 0) return;
    $action = in_array($action, ['copy','delete'], true) ? $action : 'delete';
    $st = panelDb()->prepare("UPDATE reseller_referral_welcome
        SET dismissed_at=:now,dismissed_action=:action
        WHERE reseller_id=:id AND dismissed_at IS NULL");
    $st->execute([
        ':now' => date('Y-m-d H:i:s'),
        ':action' => $action,
        ':id' => $resellerId,
    ]);
}
