<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/resellers.php';
require_once __DIR__ . '/client_ownership.php';
require_once __DIR__ . '/xuione_api.php';
require_once __DIR__ . '/trial_blocker.php';

function automaticTestEnsureSchema(): void
{
    static $done = false;
    if ($done) return;

    $db = panelDb();
    panelEnsurePermissionsSchema();
    panelEnsureResellersSchema();
    panelEnsureClientOwnershipSchema();

    $db->exec("CREATE TABLE IF NOT EXISTS automatic_test_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_reseller_id INTEGER NOT NULL DEFAULT 0,
        plan_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        token_enc TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 1,
        request_count INTEGER NOT NULL DEFAULT 0,
        last_used_at TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        UNIQUE(owner_reseller_id, plan_id)
    )");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_auto_test_links_owner
        ON automatic_test_links(owner_reseller_id, enabled, plan_id)");

    $db->exec("CREATE TABLE IF NOT EXISTS automatic_test_rate (
        link_id INTEGER NOT NULL,
        ip_hash TEXT NOT NULL,
        last_request_at TEXT NOT NULL,
        PRIMARY KEY(link_id, ip_hash)
    )");

    $done = true;
}

function automaticTestToken(): string
{
    return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
}

function automaticTestTokenHash(string $token): string
{
    return hash('sha256', $token);
}

function automaticTestBaseUrl(): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $scheme = $https ? 'https' : 'http';
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') $host = 'localhost';

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    $base = rtrim(dirname($script), '/.');
    if ($base === '') $base = '';

    return $scheme . '://' . $host . $base;
}

function automaticTestPublicUrl(string $token): string
{
    return automaticTestBaseUrl() . '/api/chatbot/' . rawurlencode($token);
}

function automaticTestEligiblePlans(?array $authUser = null): array
{
    automaticTestEnsureSchema();
    $authUser ??= function_exists('panelCurrentUser') ? panelCurrentUser(false) : null;
    if (!$authUser) return [];

    $db = panelDb();

    if (panelIsSuperAdmin($authUser)) {
        $st = $db->query("SELECT
                p.id,p.name,p.server_id,p.duration_value,p.duration_unit,p.connections,p.adult_content,
                s.name AS server_name,s.dns_main,s.sort_order AS server_order,p.sort_order AS plan_order
            FROM plans p
            INNER JOIN servers s ON s.id=p.server_id
            WHERE p.status='active' AND p.is_test=1 AND s.status='active'
            ORDER BY s.sort_order,s.id,p.sort_order,p.id");
        return $st->fetchAll() ?: [];
    }

    $rid = (int)($authUser['account_id'] ?? 0);
    if ($rid <= 0) return [];

    resellerEnsureGlobalServerAccess();
    $st = $db->prepare("SELECT
            p.id,p.name,p.server_id,p.duration_value,p.duration_unit,p.connections,p.adult_content,
            s.name AS server_name,s.dns_main,s.sort_order AS server_order,p.sort_order AS plan_order
        FROM plans p
        INNER JOIN servers s ON s.id=p.server_id
        INNER JOIN reseller_servers rs ON rs.server_id=s.id AND rs.reseller_id=:rid
        WHERE p.status='active' AND p.is_test=1 AND s.status='active'
          AND rs.sync_status IN ('synced','access','error')
        ORDER BY s.sort_order,s.id,p.sort_order,p.id");
    $st->execute([':rid'=>$rid]);
    return $st->fetchAll() ?: [];
}

function automaticTestOwnerId(?array $authUser = null): int
{
    $authUser ??= function_exists('panelCurrentUser') ? panelCurrentUser(false) : null;
    if (!$authUser || panelIsSuperAdmin($authUser)) return 0;
    return max(0, (int)($authUser['account_id'] ?? 0));
}

function automaticTestEnsureLink(int $ownerResellerId, int $planId): array
{
    automaticTestEnsureSchema();
    $db = panelDb();

    $st = $db->prepare("SELECT * FROM automatic_test_links
        WHERE owner_reseller_id=:owner AND plan_id=:plan LIMIT 1");
    $st->execute([':owner'=>$ownerResellerId, ':plan'=>$planId]);
    $row = $st->fetch();

    if ($row) {
        $token = panelDecryptSecret((string)$row['token_enc']);
        if ($token !== '') {
            $row['token'] = $token;
            $row['url'] = automaticTestPublicUrl($token);
            return $row;
        }
    }

    $token = automaticTestToken();
    $now = date('Y-m-d H:i:s');

    if ($row) {
        $up = $db->prepare("UPDATE automatic_test_links
            SET token_hash=:hash,token_enc=:enc,enabled=1,updated_at=:updated
            WHERE id=:id");
        $up->execute([
            ':hash'=>automaticTestTokenHash($token),
            ':enc'=>panelEncryptSecret($token),
            ':updated'=>$now,
            ':id'=>(int)$row['id'],
        ]);
        $id = (int)$row['id'];
    } else {
        $ins = $db->prepare("INSERT INTO automatic_test_links(
            owner_reseller_id,plan_id,token_hash,token_enc,enabled,created_at,updated_at
        ) VALUES(:owner,:plan,:hash,:enc,1,:created,:updated)");
        $ins->execute([
            ':owner'=>$ownerResellerId,
            ':plan'=>$planId,
            ':hash'=>automaticTestTokenHash($token),
            ':enc'=>panelEncryptSecret($token),
            ':created'=>$now,
            ':updated'=>$now,
        ]);
        $id = (int)$db->lastInsertId();
    }

    return [
        'id'=>$id,
        'owner_reseller_id'=>$ownerResellerId,
        'plan_id'=>$planId,
        'token'=>$token,
        'url'=>automaticTestPublicUrl($token),
        'enabled'=>1,
        'request_count'=>0,
        'last_used_at'=>null,
    ];
}

function automaticTestRegenerateLink(int $ownerResellerId, int $planId): array
{
    automaticTestEnsureSchema();
    $db = panelDb();
    $token = automaticTestToken();
    $now = date('Y-m-d H:i:s');

    $get = $db->prepare("SELECT id FROM automatic_test_links WHERE owner_reseller_id=:owner AND plan_id=:plan LIMIT 1");
    $get->execute([':owner'=>$ownerResellerId, ':plan'=>$planId]);
    $existingId = (int)($get->fetchColumn() ?: 0);

    if ($existingId > 0) {
        $st = $db->prepare("UPDATE automatic_test_links SET
            token_hash=:hash, token_enc=:enc, enabled=1, request_count=0, last_used_at=NULL, updated_at=:updated
            WHERE id=:id");
        $st->execute([
            ':hash'=>automaticTestTokenHash($token), ':enc'=>panelEncryptSecret($token),
            ':updated'=>$now, ':id'=>$existingId,
        ]);
        $id = $existingId;
    } else {
        $st = $db->prepare("INSERT INTO automatic_test_links(
            owner_reseller_id,plan_id,token_hash,token_enc,enabled,request_count,last_used_at,created_at,updated_at
        ) VALUES(:owner,:plan,:hash,:enc,1,0,NULL,:created,:updated)");
        $st->execute([
            ':owner'=>$ownerResellerId, ':plan'=>$planId, ':hash'=>automaticTestTokenHash($token),
            ':enc'=>panelEncryptSecret($token), ':created'=>$now, ':updated'=>$now,
        ]);
        $id = (int)$db->lastInsertId();
    }

    return [
        'id'=>$id,
        'owner_reseller_id'=>$ownerResellerId,
        'plan_id'=>$planId,
        'token'=>$token,
        'url'=>automaticTestPublicUrl($token),
        'enabled'=>1,
        'request_count'=>0,
        'last_used_at'=>null,
    ];
}

function automaticTestLinkByToken(string $token): ?array
{
    automaticTestEnsureSchema();
    $token = trim($token);
    if ($token === '') return null;

    $st = panelDb()->prepare("SELECT l.*,p.name AS plan_name,p.status AS plan_status,p.is_test,
            p.server_id,p.connections,p.duration_value,p.duration_unit,p.adult_content,
            s.name AS server_name,s.status AS server_status
        FROM automatic_test_links l
        INNER JOIN plans p ON p.id=l.plan_id
        INNER JOIN servers s ON s.id=p.server_id
        WHERE l.token_hash=:hash AND l.enabled=1 LIMIT 1");
    $st->execute([':hash'=>automaticTestTokenHash($token)]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

function automaticTestOwner(int $ownerResellerId): ?array
{
    if ($ownerResellerId <= 0) {
        return [
            'id'=>0,
            'username'=>panelPrimaryUsername(),
            'role_id'=>0,
            'status'=>'active',
            'credits'=>PHP_FLOAT_MAX,
            'infinite'=>1,
            'super_admin'=>1,
        ];
    }

    $st = panelDb()->prepare("SELECT r.id,r.username,r.permission_role_id AS role_id,r.status,r.credits
        FROM resellers r WHERE r.id=:id LIMIT 1");
    $st->execute([':id'=>$ownerResellerId]);
    $r = $st->fetch();
    if (!$r) return null;

    $roleId = (int)$r['role_id'];
    $r['infinite'] = panelPermissionAllowedForRole($roleId, 'credits.infinite') ? 1 : 0;
    $r['super_admin'] = 0;
    return $r;
}

function automaticTestOwnerCanUse(array $owner): void
{
    // Bloqueio global configurado em Sistema > Bloqueio de Teste.
    // Vale também para links públicos/API do BotBot.
    panelTrialBlockerAssertGenerationAllowed();
    if (!empty($owner['super_admin'])) return;

    $rid = (int)$owner['id'];
    if ((string)$owner['status'] !== 'active' || panelResellerHierarchyBlocked($rid, true)) {
        throw new RuntimeException('Esta conta está bloqueada no painel.');
    }

    if (!panelPermissionAllowedForRole((int)$owner['role_id'], 'chatbot.auto_test')) {
        throw new RuntimeException('O Teste Automático não está liberado para esta conta.');
    }

    $requiredTestCredits = panelSettingBool('clients.chatbot_unlimited_tests', false) ? 0.0 : panelResellerRequiredTestCredits();
    if (empty($owner['infinite']) && (float)$owner['credits'] < $requiredTestCredits) {
        throw new RuntimeException('É necessário ter pelo menos ' . number_format($requiredTestCredits, 0, ',', '.') . ' crédito(s) para gerar teste automático.');
    }
}

function automaticTestCheckRateLimit(int $linkId, string $identity = ''): void
{
    $identity = trim($identity);
    if ($identity !== '') {
        $source = 'sender:' . $identity;
    } else {
        $source = 'ip:' . trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    }
    $ipHash = hash_hmac('sha256', $source, PANEL_APP_SECRET);
    $db = panelDb();

    $st = $db->prepare("SELECT last_request_at FROM automatic_test_rate
        WHERE link_id=:link AND ip_hash=:ip LIMIT 1");
    $st->execute([':link'=>$linkId, ':ip'=>$ipHash]);
    $last = (string)($st->fetchColumn() ?: '');
    if ($last !== '') {
        $lastTs = strtotime($last) ?: 0;
        if ($lastTs > 0 && (time() - $lastTs) < 10) {
            throw new RuntimeException('Aguarde alguns segundos antes de gerar outro teste.');
        }
    }

    $now = date('Y-m-d H:i:s');
    $up = $db->prepare("INSERT OR REPLACE INTO automatic_test_rate(link_id,ip_hash,last_request_at)
        VALUES(:link,:ip,:at)");
    $up->execute([':link'=>$linkId, ':ip'=>$ipHash, ':at'=>$now]);
}

function automaticTestDns(array $server): string
{
    $main = trim((string)($server['dns_main'] ?? ''));
    $randomRaw = trim((string)($server['dns_random'] ?? ''));
    if (xuioneAtualizaServer($server) && $main !== '') return rtrim($main,'/');
    if ($randomRaw !== '') {
        $items = array_values(array_filter(array_map('trim', preg_split('/\R+/', $randomRaw) ?: [])));
        if ($items) return rtrim((string)$items[random_int(0, count($items)-1)], '/');
    }
    if ($main !== '') return rtrim($main, '/');
    return rtrim((string)($server['base_url'] ?? ''), '/');
}

function automaticTestExpiry(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    if (ctype_digit($raw) && (int)$raw > 0) return date('d/m/Y H:i:s', (int)$raw);
    try { return (new DateTimeImmutable($raw))->format('d/m/Y H:i:s'); }
    catch (Throwable $e) { return $raw; }
}

function automaticTestRenderTemplate(string $template, array $vars): string
{
    if ($template === '') {
        $template = "✅ *Usuário:* {username}\n✅ *Senha:* {password}\n📦 *Plano:* {package}\n🗓️ *Vencimento:* {expires_at}\n📶 *Conexões:* {connections}\n🟢 *Link (M3U):* {dns}/get.php?username={username}&password={password}&type=m3u_plus&output=mpegts";
    }
    foreach ($vars as $key=>$value) {
        $template = str_replace('{' . $key . '}', (string)$value, $template);
    }
    return $template;
}

function automaticTestCreate(array $link, array $context = []): array
{
    automaticTestEnsureSchema();
    $db = panelDb();

    $ownerId = (int)$link['owner_reseller_id'];
    $owner = automaticTestOwner($ownerId);
    if (!$owner) throw new RuntimeException('A revenda dona deste link não existe mais.');
    automaticTestOwnerCanUse($owner);

    $plan = panelGetPlan((int)$link['plan_id']);
    if (!$plan || (string)$plan['status'] !== 'active' || empty($plan['is_test'])) {
        throw new RuntimeException('Este plano de teste não está mais disponível.');
    }

    $server = panelGetServer((int)$plan['server_id']);
    if (!$server || (string)$server['status'] !== 'active') {
        throw new RuntimeException('O servidor deste teste está indisponível.');
    }

    if ($ownerId > 0) {
        resellerEnsureGlobalServerAccess();
        if (!resellerCanAccessServer($ownerId, (int)$server['id'])) {
            throw new RuntimeException('Este servidor não está liberado para esta revenda.');
        }
    }

    $senderPhone = trim((string)($context['senderPhone'] ?? ''));
    automaticTestCheckRateLimit((int)$link['id'], $senderPhone);

    $line = xuioneCreateTestLine($server, $plan);
    if (empty($line['remote_confirmed'])) {
        throw new RuntimeException('O teste não foi confirmado no servidor XUIONE.');
    }

    $dns = automaticTestDns($server);
    $expiresText = automaticTestExpiry((string)($line['exp_date'] ?? ''));
    $ownerName = $ownerId > 0 ? (string)$owner['username'] : panelPrimaryUsername();
    $ownerDbId = $ownerId > 0 ? $ownerId : null;
    $createdAt = date('Y-m-d H:i:s');
    $passwordEnc = panelEncryptSecret((string)$line['password']);
    $responseJson = json_encode(
        $line['raw'] ?? [],
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE
    ) ?: '{}';

    $gt = $db->prepare("INSERT INTO generated_tests(
        plan_id,server_id,remote_line_id,username,password_enc,expires_at,response_json,
        reseller_id,reseller_name,created_at
    ) VALUES(:plan,:server,:remote,:username,:password,:expires,:json,:owner,:owner_name,:created)");
    $gt->execute([
        ':plan'=>(int)$plan['id'], ':server'=>(int)$server['id'],
        ':remote'=>(string)($line['id'] ?? ''), ':username'=>(string)$line['username'],
        ':password'=>$passwordEnc, ':expires'=>(string)($line['exp_date'] ?? ''),
        ':json'=>$responseJson, ':owner'=>$ownerDbId, ':owner_name'=>$ownerName, ':created'=>$createdAt,
    ]);
    $generatedId = (int)$db->lastInsertId();

    $customerName = trim((string)($context['senderName'] ?? ''));
    $customerWhatsapp = trim((string)($context['senderPhone'] ?? ''));
    $autoNotesParts = [];
    foreach (['appName','deviceName','senderMessage','userAgent'] as $metaKey) {
        $metaValue = trim((string)($context[$metaKey] ?? ''));
        if ($metaValue !== '') $autoNotesParts[] = $metaKey . ': ' . $metaValue;
    }
    $autoNotes = $autoNotesParts ? ('Teste Automático | ' . implode(' | ', $autoNotesParts)) : 'Teste Automático';

    $ci = $db->prepare("INSERT OR IGNORE INTO clients(
        generated_test_id,server_id,plan_id,remote_line_id,username,password_enc,is_test,status,
        connections,expires_at,reseller_id,reseller_name,price,customer_name,email,telegram,whatsapp,
        notes,remote_json,last_sync_at,last_error,created_at,updated_at
    ) VALUES(:gt,:server,:plan,:remote,:username,:password,1,'active',:connections,:expires,
        :owner,:owner_name,0,:customer_name,'','',:whatsapp,:notes,:json,:sync,'',:created,:updated)");
    $ci->execute([
        ':gt'=>$generatedId, ':server'=>(int)$server['id'], ':plan'=>(int)$plan['id'],
        ':remote'=>(string)($line['id'] ?? ''), ':username'=>(string)$line['username'],
        ':password'=>$passwordEnc, ':connections'=>max(1,(int)($plan['connections'] ?? 1)),
        ':expires'=>(string)($line['exp_date'] ?? ''), ':owner'=>$ownerDbId,
        ':owner_name'=>$ownerName, ':customer_name'=>$customerName, ':whatsapp'=>$customerWhatsapp,
        ':notes'=>$autoNotes, ':json'=>$responseJson, ':sync'=>$createdAt,
        ':created'=>$createdAt, ':updated'=>$createdAt,
    ]);

    $db->prepare("UPDATE automatic_test_links
        SET request_count=request_count+1,last_used_at=:at,updated_at=:at2 WHERE id=:id")
        ->execute([':at'=>$createdAt, ':at2'=>$createdAt, ':id'=>(int)$link['id']]);

    panelServerAudit((int)$server['id'], 'automatic_test_created',
        'Teste automático | plano ' . (string)$plan['name'] . ' | revenda ' . $ownerName . ' | usuário ' . (string)$line['username']
        . ($customerWhatsapp !== '' ? ' | cliente ' . $customerWhatsapp : ''));

    $m3u = $dns !== ''
        ? $dns . '/get.php?username=' . rawurlencode((string)$line['username'])
            . '&password=' . rawurlencode((string)$line['password']) . '&type=m3u_plus&output=mpegts'
        : '';

    $template = automaticTestRenderTemplate(
        trim((string)($plan['template_text'] ?? '')) ?: trim((string)($server['template_text'] ?? '')),
        [
            'username'=>(string)$line['username'], 'password'=>(string)$line['password'],
            'package'=>(string)$plan['name'], 'expires_at'=>$expiresText,
            'connections'=>(string)max(1,(int)($plan['connections'] ?? 1)),
            'dns'=>$dns, 'pay_url'=>'', 'plan_price'=>'R$ 0,00',
        ]
    );

    return [
        'server'=>(string)$server['name'],
        'plan'=>(string)$plan['name'],
        'username'=>(string)$line['username'],
        'password'=>(string)$line['password'],
        'payUrl'=>'',
        'expires_at'=>$expiresText,
        'connections'=>max(1,(int)($plan['connections'] ?? 1)),
        'dns'=>$dns,
        'm3u'=>$m3u,
        'template'=>$template,
    ];
}
