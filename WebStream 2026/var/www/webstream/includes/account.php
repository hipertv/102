<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/resellers.php';

function panelEnsureAccountProfileSchema(): void
{
    static $done = false;
    if ($done) return;

    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS panel_account_profiles (
        account_type TEXT NOT NULL,
        account_id INTEGER NOT NULL,
        display_name TEXT NOT NULL DEFAULT '',
        email TEXT NOT NULL DEFAULT '',
        telegram TEXT NOT NULL DEFAULT '',
        whatsapp TEXT NOT NULL DEFAULT '',
        show_telegram_resellers INTEGER NOT NULL DEFAULT 0,
        show_telegram_clients INTEGER NOT NULL DEFAULT 0,
        show_whatsapp_resellers INTEGER NOT NULL DEFAULT 0,
        show_whatsapp_clients INTEGER NOT NULL DEFAULT 0,
        language TEXT NOT NULL DEFAULT 'pt-BR',
        master_can_renew_memberships INTEGER NOT NULL DEFAULT 0,
        master_can_view_personal INTEGER NOT NULL DEFAULT 0,
        show_earnings_dashboard INTEGER NOT NULL DEFAULT 1,
        remember_filters INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        PRIMARY KEY(account_type, account_id)
    )");
    $done = true;
}

function panelAccountProfile(?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) throw new RuntimeException('Sessão inválida.');

    panelEnsureAccountProfileSchema();
    $db = panelDb();
    $type = (string)$user['account_type'];
    $id = (int)$user['account_id'];

    $base = [
        'display_name' => (string)($user['display_name'] ?? $user['username'] ?? ''),
        'email' => '',
        'telegram' => '',
        'whatsapp' => '',
        'show_telegram_resellers' => 0,
        'show_telegram_clients' => 0,
        'show_whatsapp_resellers' => 0,
        'show_whatsapp_clients' => 0,
        'language' => 'pt-BR',
        'master_can_renew_memberships' => 0,
        'master_can_view_personal' => 0,
        'show_earnings_dashboard' => 1,
        'remember_filters' => 1,
    ];

    if ($type === 'super_admin') {
        $st = $db->prepare('SELECT display_name,email FROM panel_accounts WHERE id=:id LIMIT 1');
        $st->execute([':id'=>$id]);
        if ($row = $st->fetch()) {
            $base['display_name'] = (string)($row['display_name'] ?: $user['username']);
            $base['email'] = (string)$row['email'];
        }
    } elseif ($type === 'reseller') {
        panelEnsureResellersSchema();
        $st = $db->prepare('SELECT customer_name,email,telegram,whatsapp FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
        $st->execute([':id'=>$id]);
        if ($row = $st->fetch()) {
            $base['display_name'] = (string)($row['customer_name'] ?: $user['username']);
            $base['email'] = (string)$row['email'];
            $base['telegram'] = (string)$row['telegram'];
            $base['whatsapp'] = (string)$row['whatsapp'];
        }
    }

    $st = $db->prepare('SELECT * FROM panel_account_profiles WHERE account_type=:type AND account_id=:id LIMIT 1');
    $st->execute([':type'=>$type, ':id'=>$id]);
    $saved = $st->fetch();
    if ($saved) {
        foreach ($base as $key => $value) {
            if (array_key_exists($key, $saved)) {
                if (in_array($key, ['display_name','email','telegram','whatsapp'], true)) {
                    if ((string)$saved[$key] !== '') $base[$key] = (string)$saved[$key];
                } else {
                    $base[$key] = $saved[$key];
                }
            }
        }
    }

    return $base;
}

function panelSaveAccountProfile(array $data, ?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) throw new RuntimeException('Sessão inválida.');

    panelEnsureAccountProfileSchema();
    $db = panelDb();
    $type = (string)$user['account_type'];
    $id = (int)$user['account_id'];

    $display = trim((string)($data['display_name'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $telegram = trim((string)($data['telegram'] ?? ''));
    $whatsapp = trim((string)($data['whatsapp'] ?? ''));
    $language = trim((string)($data['language'] ?? 'pt-BR')) ?: 'pt-BR';

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Informe um e-mail válido.');
    }
    if ($display === '') $display = (string)$user['username'];
    $displayLength = function_exists('mb_strlen') ? mb_strlen($display, 'UTF-8') : strlen($display);
    if ($displayLength > 120) throw new InvalidArgumentException('Nome muito longo.');
    if (strlen($telegram) > 120 || strlen($whatsapp) > 60) throw new InvalidArgumentException('Dados de contato inválidos.');

    $flags = [
        'show_telegram_resellers','show_telegram_clients','show_whatsapp_resellers','show_whatsapp_clients',
        'master_can_renew_memberships','master_can_view_personal','show_earnings_dashboard','remember_filters'
    ];
    $values = [];
    foreach ($flags as $flag) $values[$flag] = !empty($data[$flag]) ? 1 : 0;

    $now = date('Y-m-d H:i:s');
    $db->beginTransaction();
    try {
        if ($type === 'super_admin') {
            $st = $db->prepare('UPDATE panel_accounts SET display_name=:display,email=:email,updated_at=:updated WHERE id=:id');
            $st->execute([':display'=>$display, ':email'=>$email, ':updated'=>$now, ':id'=>$id]);
        } elseif ($type === 'reseller') {
            $st = $db->prepare('UPDATE resellers SET customer_name=:display,email=:email,telegram=:telegram,whatsapp=:whatsapp,updated_at=:updated WHERE id=:id');
            $st->execute([
                ':display'=>$display, ':email'=>$email, ':telegram'=>$telegram, ':whatsapp'=>$whatsapp,
                ':updated'=>$now, ':id'=>$id
            ]);
        }

        $sql = "INSERT INTO panel_account_profiles(
            account_type,account_id,display_name,email,telegram,whatsapp,
            show_telegram_resellers,show_telegram_clients,show_whatsapp_resellers,show_whatsapp_clients,
            language,master_can_renew_memberships,master_can_view_personal,show_earnings_dashboard,remember_filters,
            created_at,updated_at
        ) VALUES(
            :type,:id,:display,:email,:telegram,:whatsapp,
            :str,:stc,:swr,:swc,:language,:renew,:personal,:earnings,:filters,:created,:updated
        ) ON CONFLICT(account_type,account_id) DO UPDATE SET
            display_name=excluded.display_name,email=excluded.email,telegram=excluded.telegram,whatsapp=excluded.whatsapp,
            show_telegram_resellers=excluded.show_telegram_resellers,show_telegram_clients=excluded.show_telegram_clients,
            show_whatsapp_resellers=excluded.show_whatsapp_resellers,show_whatsapp_clients=excluded.show_whatsapp_clients,
            language=excluded.language,master_can_renew_memberships=excluded.master_can_renew_memberships,
            master_can_view_personal=excluded.master_can_view_personal,show_earnings_dashboard=excluded.show_earnings_dashboard,
            remember_filters=excluded.remember_filters,updated_at=excluded.updated_at";
        $st = $db->prepare($sql);
        $st->execute([
            ':type'=>$type, ':id'=>$id, ':display'=>$display, ':email'=>$email, ':telegram'=>$telegram, ':whatsapp'=>$whatsapp,
            ':str'=>$values['show_telegram_resellers'], ':stc'=>$values['show_telegram_clients'],
            ':swr'=>$values['show_whatsapp_resellers'], ':swc'=>$values['show_whatsapp_clients'], ':language'=>$language,
            ':renew'=>$values['master_can_renew_memberships'], ':personal'=>$values['master_can_view_personal'],
            ':earnings'=>$values['show_earnings_dashboard'], ':filters'=>$values['remember_filters'],
            ':created'=>$now, ':updated'=>$now
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    return panelAccountProfile($user);
}

function panelAccountActiveSessionCount(?array $user = null): ?int
{
    $user ??= panelCurrentUser(false);
    if (!$user) return 0;
    $type = (string)($user['account_type'] ?? '');
    $id = (int)($user['account_id'] ?? 0);
    $tenant = whiteLabelCurrentTenantId();
    if ($tenant < 0 || $id <= 0 || !in_array($type, ['super_admin','reseller'], true)) return 0;
    try {
        panelEnsureAuthSchema();
        $table = $type === 'super_admin' ? 'panel_accounts' : 'resellers';
        if (!panelDb()->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='" . $table . "'")->fetchColumn()) return 0;
        $now = date('Y-m-d H:i:s');
        $st = panelDb()->prepare("SELECT COUNT(*) FROM panel_login_sessions s
            WHERE s.account_type=:type AND s.account_id=:id AND datetime(s.expires_at)>=datetime(:now)
            AND EXISTS (SELECT 1 FROM " . $table . " a WHERE a.id=s.account_id AND a.tenant_id=:current_tenant AND a.status='active')");
        $st->execute([':type'=>$type, ':id'=>$id, ':now'=>$now, ':current_tenant'=>$tenant]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}

function panelParseUserAgent(string $ua): array
{
    $os = 'Dispositivo desconhecido';
    if (preg_match('/Windows NT 10\.0/i', $ua)) $os = 'Windows';
    elseif (preg_match('/Windows/i', $ua)) $os = 'Windows';
    elseif (preg_match('/Android ([\d.]+)/i', $ua, $m)) $os = 'Android ' . $m[1];
    elseif (preg_match('/iPhone OS ([\d_]+)/i', $ua, $m)) $os = 'iPhone iOS ' . str_replace('_', '.', $m[1]);
    elseif (preg_match('/iPad; CPU OS ([\d_]+)/i', $ua, $m)) $os = 'iPadOS ' . str_replace('_', '.', $m[1]);
    elseif (preg_match('/Mac OS X ([\d_]+)/i', $ua, $m)) $os = 'macOS ' . str_replace('_', '.', $m[1]);
    elseif (preg_match('/Linux/i', $ua)) $os = 'Linux';

    $browser = 'Navegador desconhecido';
    if (preg_match('/Edg\/([\d.]+)/i', $ua, $m)) $browser = 'Edge ' . $m[1];
    elseif (preg_match('/OPR\/([\d.]+)/i', $ua, $m)) $browser = 'Opera ' . $m[1];
    elseif (preg_match('/Chrome\/([\d.]+)/i', $ua, $m)) $browser = 'Chrome ' . $m[1];
    elseif (preg_match('/Firefox\/([\d.]+)/i', $ua, $m)) $browser = 'Firefox ' . $m[1];
    elseif (preg_match('/Version\/([\d.]+).*Safari/i', $ua, $m)) $browser = 'Safari ' . $m[1];

    $device = str_contains(strtolower($ua), 'mobile') || str_contains(strtolower($ua), 'android') || str_contains(strtolower($ua), 'iphone')
        ? 'Celular' : 'Computador';
    return ['os'=>$os, 'browser'=>$browser, 'device'=>$device];
}

function panelCountryLabel(string $code): string
{
    $code = strtoupper(trim($code));
    $labels = ['BR'=>'Brasil','PT'=>'Portugal','US'=>'Estados Unidos','CA'=>'Canadá','AR'=>'Argentina','PY'=>'Paraguai','UY'=>'Uruguai'];
    return $labels[$code] ?? ($code !== '' ? $code : 'Não disponível');
}

function panelAccountSessions(?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) return [];
    panelEnsureAuthSchema();
    $db = panelDb();
    $now = date('Y-m-d H:i:s');
    $db->prepare('DELETE FROM panel_login_sessions WHERE datetime(expires_at)<datetime(:now)')->execute([':now'=>$now]);
    $st = $db->prepare("SELECT * FROM panel_login_sessions
        WHERE account_type=:type AND account_id=:id AND datetime(expires_at)>=datetime(:now)
        ORDER BY datetime(last_seen_at) DESC");
    $st->execute([':type'=>(string)$user['account_type'], ':id'=>(int)$user['account_id'], ':now'=>$now]);
    $currentHash = session_id() !== '' ? hash('sha256', session_id()) : '';
    $rows = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $parsed = panelParseUserAgent((string)$row['user_agent']);
        $row['current'] = hash_equals($currentHash, (string)$row['session_hash']);
        $row['os_label'] = $parsed['os'];
        $row['browser_label'] = $parsed['browser'];
        $row['device_label'] = $parsed['device'];
        $row['country_label'] = panelCountryLabel((string)($row['country_code'] ?? ''));
        $rows[] = $row;
    }
    return $rows;
}

function panelTerminateAccountSession(string $sessionHash, ?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) throw new RuntimeException('Sessão inválida.');
    if (!preg_match('/^[a-f0-9]{64}$/', $sessionHash)) throw new InvalidArgumentException('Sessão inválida.');
    $currentHash = hash('sha256', session_id());
    if (hash_equals($currentHash, $sessionHash)) throw new InvalidArgumentException('Use o botão Sair para encerrar a sessão atual.');
    $st = panelDb()->prepare('DELETE FROM panel_login_sessions WHERE session_hash=:hash AND account_type=:type AND account_id=:id');
    $st->execute([':hash'=>$sessionHash, ':type'=>(string)$user['account_type'], ':id'=>(int)$user['account_id']]);
    return $st->rowCount() > 0;
}

function panelAccountLoginHistory(?array $user = null, int $limit = 30): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) return [];
    panelEnsureAuthSchema();
    $st = panelDb()->prepare("SELECT * FROM panel_login_logs
        WHERE account_type=:type AND account_id=:id
        ORDER BY id DESC LIMIT :limit");
    $st->bindValue(':type', (string)$user['account_type']);
    $st->bindValue(':id', (int)$user['account_id'], PDO::PARAM_INT);
    $st->bindValue(':limit', max(1, min(100, $limit)), PDO::PARAM_INT);
    $st->execute();
    $rows = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $parsed = panelParseUserAgent((string)$row['user_agent']);
        $row['os_label'] = $parsed['os'];
        $row['browser_label'] = $parsed['browser'];
        $row['country_label'] = panelCountryLabel((string)($row['country_code'] ?? ''));
        $rows[] = $row;
    }
    return $rows;
}
