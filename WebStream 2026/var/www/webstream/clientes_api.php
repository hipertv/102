<?php
declare(strict_types=1);

ob_start();

ini_set('display_errors', '0');
ini_set('html_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/panel_db.php';
require_once __DIR__ . '/includes/client_ownership.php';
require_once __DIR__ . '/includes/client_analytics.php';
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/xuione_api.php';

require_once __DIR__.'/includes/ws_renew_intent.php';

panelStartSession();

$tenantId = function_exists('whiteLabelCurrentTenantId')
    ? whiteLabelCurrentTenantId()
    : 0;
$authUser = panelRequireLogin(true);
panelEnsureClientAnalyticsSchema();

$clientsApiFinished = false;

function clientsApiCleanBuffers(): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
}

function clientsApiOut(array $data, int $status = 200): void
{
    global $clientsApiFinished;

    $clientsApiFinished = true;

    clientsApiCleanBuffers();

    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
    }

    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR
    );

    echo $json !== false
        ? $json
        : '{"ok":false,"error":"Falha ao montar JSON."}';

    exit;
}

function clientsApiLog(string $message): void
{
    $dir = __DIR__ . '/data';

    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    @file_put_contents(
        $dir . '/clientes_api_errors.log',
        '[' . date('Y-m-d H:i:s') . '] '
        . $message
        . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

register_shutdown_function(
    static function (): void {
        global $clientsApiFinished;

        if ($clientsApiFinished) {
            return;
        }

        $error = error_get_last();

        if (!is_array($error)) {
            return;
        }

        if (
            !in_array(
                (int)$error['type'],
                [
                    E_ERROR,
                    E_PARSE,
                    E_CORE_ERROR,
                    E_COMPILE_ERROR,
                    E_USER_ERROR,
                ],
                true
            )
        ) {
            return;
        }

        clientsApiLog(
            'FATAL: ' . (string)$error['message']
        );

        clientsApiCleanBuffers();

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=UTF-8');
        }

        echo json_encode(
            [
                'ok' => false,
                'error' => 'Erro fatal do PHP: '
                    . (string)$error['message'],
            ],
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
);

function clientValidateCredentialPolicy(string $value, string $label): void
{
    $min = max(4, panelSettingInt('clients.min_credential_length', 9));
    $len = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    if ($len < $min) {
        throw new InvalidArgumentException($label . ' precisa ter no mínimo ' . $min . ' caracteres.');
    }

    $format = panelSetting('clients.credential_format', 'numeric');
    $valid = match ($format) {
        'letters' => (bool)preg_match('/^[\\p{L}]+$/u', $value),
        'alphanumeric' => (bool)preg_match('/^[\\p{L}\\p{N}]+$/u', $value),
        default => (bool)preg_match('/^[0-9]+$/', $value),
    };
    if (!$valid) {
        $expected = $format === 'letters' ? 'somente letras' : ($format === 'alphanumeric' ? 'somente letras e números' : 'somente números');
        throw new InvalidArgumentException($label . ' deve usar ' . $expected . ', conforme Configurações dos Clientes.');
    }

    $blocked = array_filter(array_map('trim', explode(',', panelSetting('clients.disallowed_sequences', ''))));
    foreach ($blocked as $sequence) {
        if ($sequence !== '' && stripos($value, $sequence) !== false) {
            throw new InvalidArgumentException($label . ' contém uma sequência bloqueada pelas configurações do painel.');
        }
    }
}

function clientExpiryConfiguredTimestamp(string $input): int
{
    $dt = new DateTimeImmutable($input);
    if (panelSettingBool('clients.expiry_at_2359', true)) {
        $dt = $dt->setTime(23, 59, 0);
    }
    return $dt->getTimestamp();
}

function clientAuthUser(): array
{
    global $authUser;
    return is_array($authUser) ? $authUser : panelRequireLogin(true);
}

function clientAuthAssertAccess(array $client): void
{
    $user = clientAuthUser();
    if (!panelClientCanManageInTree($client, $user)) {
        throw new RuntimeException('Você não pode gerenciar este cliente.');
    }
}

function clientAuthResolveOwner(string $requested): array
{
    return panelClientResolveOwner($requested, clientAuthUser());
}

function clientAuthResolveResellerName(string $requested): string
{
    $owner = clientAuthResolveOwner($requested);
    return (string)$owner['name'];
}

function clientAuthResolveResellerId(string $requested): ?int
{
    $owner = clientAuthResolveOwner($requested);
    return $owner['id'] !== null ? (int)$owner['id'] : null;
}

function clientAuthAssertServer(int $serverId): void
{
    $user = clientAuthUser();
    if (panelIsSuperAdmin($user)) return;
    $rid = (int)$user['account_id'];
    $st = panelDb()->prepare("SELECT 1 FROM reseller_servers
        WHERE reseller_id=:rid AND server_id=:sid AND sync_status='synced' LIMIT 1");
    $st->execute([':rid'=>$rid, ':sid'=>$serverId]);
    if (!$st->fetchColumn()) {
        throw new RuntimeException('Você não tem acesso a este servidor.');
    }
}

function clientAuthRequireAny(array $permissions, string $message): void
{
    $user = clientAuthUser();
    if (panelIsSuperAdmin($user)) return;
    if (!panelUserHasAnyPermission($permissions, $user)) {
        throw new RuntimeException($message);
    }
}

function clientServer(int $serverId): array
{
    clientAuthAssertServer($serverId);
    $server = panelGetServer($serverId);

    if (!$server) {
        throw new RuntimeException(
            'Servidor não encontrado.'
        );
    }

    if ((string)$server['status'] !== 'active') {
        throw new RuntimeException(
            'Este servidor está inativo.'
        );
    }

    return $server;
}

/**
 * Para um cliente que já existe, o acesso ao servidor acompanha o cliente e
 * a árvore de revendas. Assim um nível acima consegue administrar um cliente
 * descendente mesmo quando o vínculo local do servidor foi criado somente no
 * nível abaixo. Isso não libera servidores de outros ramos.
 */
function clientExistingServer(array $client): array
{
    $user = clientAuthUser();
    if (!panelClientCanManageInTree($client, $user)) {
        throw new RuntimeException('Você não pode gerenciar este cliente.');
    }

    $server = panelGetServer((int)($client['server_id'] ?? 0));
    if (!$server) {
        throw new RuntimeException('Servidor não encontrado.');
    }
    if ((string)$server['status'] !== 'active') {
        throw new RuntimeException('Este servidor está inativo.');
    }
    return $server;
}

function clientPlan(
    int $planId,
    ?int $serverId = null,
    ?bool $mustBeTest = null
): array {
    $plan = panelGetPlan($planId);

    if (!$plan) {
        throw new RuntimeException(
            'Plano não encontrado.'
        );
    }

    if ((string)$plan['status'] !== 'active') {
        throw new RuntimeException(
            'Este plano está inativo.'
        );
    }

    if (
        $serverId !== null
        && (int)$plan['server_id'] !== $serverId
    ) {
        throw new RuntimeException(
            'O plano não pertence ao servidor selecionado.'
        );
    }

    if (
        $mustBeTest !== null
        && (bool)$plan['is_test'] !== $mustBeTest
    ) {
        throw new RuntimeException(
            $mustBeTest
                ? 'Selecione um plano de teste.'
                : 'Selecione um plano mensal/pago.'
        );
    }

    if (
        trim(
            (string)($plan['remote_package_id'] ?? '')
        ) === ''
    ) {
        throw new RuntimeException(
            'O plano selecionado não possui ID real do XUIONE.'
        );
    }

    return $plan;
}

function clientExpiryTimestamp(string $value): int
{
    $value = trim($value);

    if ($value === '') {
        return 0;
    }

    if (
        ctype_digit($value)
        && (int)$value > 100000
    ) {
        return (int)$value;
    }

    try {
    panelEnsureClientOwnershipSchema();
        return (
            new DateTimeImmutable($value)
        )->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

function clientFormatExpiry(string $value): string
{
    $ts = clientExpiryTimestamp($value);

    return $ts > 0
        ? date('d/m/Y H:i:s', $ts)
        : '';
}

function clientAddDuration(
    int $baseTimestamp,
    int $value,
    string $unit,
    string $timezone = '',
    bool $clampMonth = false
): int {
    $value = max(1, $value);

    try {
        $tz = new DateTimeZone(
            in_array(
                $timezone,
                timezone_identifiers_list(),
                true
            )
                ? $timezone
                : date_default_timezone_get()
        );
    } catch (Throwable $e) {
        $tz = new DateTimeZone(
            date_default_timezone_get()
        );
    }

    $baseTimestamp = max(
        time(),
        $baseTimestamp
    );

    $dt = (
        new DateTimeImmutable(
            '@' . $baseTimestamp
        )
    )->setTimezone($tz);

    $word = [
        'minutes' => 'minutes',
        'hours' => 'hours',
        'days' => 'days',
        'months' => 'months',
        'years' => 'years',
    ][$unit] ?? 'months';

    if ($clampMonth && in_array($word, ['months','years'], true)) {
        $target = $dt->modify('first day of this month')->modify('+'.$value.' '.$word);
        return $target->setDate((int)$target->format('Y'), (int)$target->format('n'),
            min((int)$dt->format('j'), (int)$target->format('t')))->getTimestamp();
    }

    return $dt
        ->modify(
            '+'
            . $value
            . ' '
            . $word
        )
        ->getTimestamp();
}

function clientDns(array $server): string
{
    $dns = trim(
        (string)($server['dns_main'] ?? '')
    );

    return $dns !== ''
        ? rtrim($dns, '/')
        : rtrim(
            (string)($server['base_url'] ?? ''),
            '/'
        );
}

function clientDnsHost(string $dns): string
{
    $host = parse_url(
        $dns,
        PHP_URL_HOST
    );

    if (is_string($host) && $host !== '') {
        return $host;
    }

    $clean = preg_replace(
        '~^https?://~i',
        '',
        $dns
    ) ?? $dns;

    return trim(
        (string)(
            explode('/', $clean)[0]
            ?? ''
        )
    );
}

function clientTemplateText(
    array $client,
    array $server,
    array $plan
): string {
    $template = (string)($plan['template_text'] ?? '');

    if (trim($template) === '') {
        $template = (string)($server['template_text'] ?? '');
    }

    if (trim($template) === '') {
        $template = panelDefaultTemplate();
    }

    $dns = clientDns($server);

    return strtr(
        $template,
        [
            '{username}' => (string)$client['username'],
            '{password}' => panelDecryptSecret(
                (string)$client['password_enc']
            ),
            '{package}' => (string)$plan['name'],
            '{pay_url}' => '',
            '{plan_price}' => 'R$ '
                . number_format(
                    (float)$client['price'],
                    2,
                    ',',
                    '.'
                ),
            '{expires_at}' => clientFormatExpiry(
                (string)$client['expires_at']
            ),
            '{connections}' => (string)max(
                1,
                (int)$client['connections']
            ),
            '{dns}' => $dns,
            '{dns_host}' => clientDnsHost($dns),
        ]
    );
}

function clientLocalUpdateFromRemote(
    int $clientId,
    array $line,
    array $fallback = []
): array {
    $existing = panelGetClient($clientId);

    if (!$existing) {
        throw new RuntimeException(
            'Cliente local não encontrado.'
        );
    }

    $username = trim(
        (string)($line['username'] ?? '')
    );

    if ($username === '') {
        $username = (string)$existing['username'];
    }

    $password = trim(
        (string)($line['password'] ?? '')
    );

    $passwordEnc = $password !== ''
        ? panelEncryptSecret($password)
        : (string)$existing['password_enc'];

    $remoteId = trim(
        (string)($line['id'] ?? '')
    );

    if ($remoteId === '') {
        $remoteId = (string)$existing['remote_line_id'];
    }

    $exp = trim(
        (string)($line['exp_date'] ?? '')
    );

    if ($exp === '') {
        $exp = (string)$existing['expires_at'];
    }

    $connections = (int)(
        $line['max_connections']
        ?? 0
    );

    if ($connections <= 0) {
        $connections = max(
            1,
            (int)(
                $fallback['connections']
                ?? $existing['connections']
            )
        );
    }

    $status = (string)(
        $fallback['status']
        ?? $existing['status']
    );

    if (
        array_key_exists('disabled', $line)
        && $line['disabled'] !== null
    ) {
        $status = (int)$line['disabled'] === 1
            ? 'blocked'
            : 'active';
    }

    $st = panelDb()->prepare(
        'UPDATE clients SET
            remote_line_id = :remote_line_id,
            username = :username,
            password_enc = :password_enc,
            status = :status,
            connections = :connections,
            expires_at = :expires_at,
            remote_json = :remote_json,
            last_sync_at = :last_sync_at,
            last_error = \'\',
            updated_at = :updated_at
         WHERE id = :id'
    );

    $now = date('Y-m-d H:i:s');

    $st->execute([
        ':remote_line_id' => $remoteId,
        ':username' => $username,
        ':password_enc' => $passwordEnc,
        ':status' => $status,
        ':connections' => $connections,
        ':expires_at' => $exp,
        ':remote_json' => json_encode(
            $line['raw'] ?? $line,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE
        ) ?: '{}',
        ':last_sync_at' => $now,
        ':updated_at' => $now,
        ':id' => $clientId,
    ]);

    $updated = panelGetClient($clientId);

    if (!$updated) {
        throw new RuntimeException(
            'Não foi possível recarregar o cliente.'
        );
    }

    return $updated;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    clientsApiOut([
        'ok' => false,
        'error' => 'Método inválido.',
    ], 405);
}

if (
    !panelCheckCsrf(
        (string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')
    )
) {
    clientsApiOut([
        'ok' => false,
        'error' => 'Sessão inválida.',
    ], 419);
}

$action = trim(
    (string)($_POST['action'] ?? '')
);

try {
    if ($action === 'plans_for_server') {
        clientAuthRequireAny(['clients.create','clients.edit_any'], 'Você não tem permissão para consultar planos.');
        $serverId = (int)(
            $_POST['server_id']
            ?? 0
        );

        clientServer($serverId);

        $st = panelDb()->prepare(
            "SELECT
                id,
                server_id,
                name,
                COALESCE(my_price,price) AS price,
                credits,
                connections,
                duration_value,
                duration_unit,
                adult_content,
                remote_package_id
             FROM plans
             WHERE server_id = :server_id
               AND status = 'active'
               AND is_test = 0
             ORDER BY sort_order ASC, id ASC"
        );

        $st->execute([
            ':server_id' => $serverId,
        ]);

        clientsApiOut([
            'ok' => true,
            'plans' => $st->fetchAll(),
        ]);
    }

    if ($action === 'create_client') {
        clientAuthRequireAny(['clients.create'], 'Você não tem permissão para criar clientes.');
        $serverId = (int)(
            $_POST['server_id']
            ?? 0
        );

        $planId = (int)(
            $_POST['plan_id']
            ?? 0
        );

        $server = clientServer($serverId);
        $plan = clientPlan(
            $planId,
            $serverId,
            false
        );

        $username = trim(
            (string)($_POST['username'] ?? '')
        );

        $password = trim(
            (string)($_POST['password'] ?? '')
        );

        if ($username === '') {
            $username = xuioneRandomCredential(10);
        }

        if ($password === '') {
            $password = xuioneRandomCredential(10);
        }

        clientValidateCredentialPolicy($username, 'Usuário');
        clientValidateCredentialPolicy($password, 'Senha');

        $line = xuioneCreatePaidLine(
            $server,
            $plan,
            $username,
            $password
        );

        /*
         * Se o usuário escolheu um vencimento manual na criação,
         * aplica no XUIONE depois que a linha existir.
         */
        $createExpiryInput = trim(
            (string)($_POST['expires_at'] ?? '')
        );

        if ($createExpiryInput !== '') {
            try {
                $createExpiryTs = clientExpiryConfiguredTimestamp($createExpiryInput);
            } catch (Throwable $e) {
                throw new InvalidArgumentException(
                    'Data de vencimento inválida.'
                );
            }

            $createdRemoteId = trim(
                (string)($line['id'] ?? '')
            );

            if ($createdRemoteId !== '') {
                $line = xuioneEditClientLine(
                    $server,
                    $createdRemoteId,
                    [
                        'exp_date' => $createExpiryTs,
                    ]
                );

                $line['remote_confirmed'] = true;
            }
        }

        if (empty($line['remote_confirmed'])) {
            throw new RuntimeException(
                'O cliente não foi confirmado no servidor.'
            );
        }

        $remoteId = trim(
            (string)($line['id'] ?? '')
        );

        if ($remoteId === '') {
            throw new RuntimeException(
                'O XUIONE criou o cliente, mas não devolveu o ID remoto.'
            );
        }

        $remoteUsername = trim(
            (string)($line['username'] ?? '')
        ) ?: $username;

        $remotePassword = trim(
            (string)($line['password'] ?? '')
        ) ?: $password;

        $expiry = trim(
            (string)($line['exp_date'] ?? '')
        );

        if ($expiry === '' && (!xuioneAtualizaServer($server) || empty($plan['is_test']))) {
            $expiry = date(
                'Y-m-d H:i:s',
                clientAddDuration(
                    time(),
                    (int)$plan['duration_value'],
                    (string)$plan['duration_unit'],
                    (string)$server['timezone']
                )
            );
        }

        $connections = (int)(
            $line['max_connections']
            ?? 0
        );

        if ($connections <= 0) {
            $connections = max(
                1,
                (int)$plan['connections']
            );
        }

        $price = trim(
            (string)($_POST['price'] ?? '')
        );

        $priceValue = $price === ''
            ? panelPlanEffectivePrice($plan)
            : (float)str_replace(',', '.', $price);

        $now = date('Y-m-d H:i:s');

        $st = panelDb()->prepare(
            'INSERT INTO clients(
                generated_test_id,
                server_id,
                plan_id,
                remote_line_id,
                username,
                password_enc,
                is_test,
                status,
                connections,
                expires_at,
                reseller_id,
                reseller_name,
                price,
                customer_name,
                email,
                telegram,
                whatsapp,
                notes,
                remote_json,
                last_sync_at,
                last_error,
                created_at,
                updated_at
             ) VALUES(
                NULL,
                :server_id,
                :plan_id,
                :remote_line_id,
                :username,
                :password_enc,
                0,
                \'active\',
                :connections,
                :expires_at,
                :reseller_id,
                :reseller_name,
                :price,
                :customer_name,
                :email,
                :telegram,
                :whatsapp,
                :notes,
                :remote_json,
                :last_sync_at,
                \'\',
                :created_at,
                :updated_at
             )'
        );

        $st->execute([
            ':server_id' => $serverId,
            ':plan_id' => $planId,
            ':remote_line_id' => $remoteId,
            ':username' => $remoteUsername,
            ':password_enc' => panelEncryptSecret(
                $remotePassword
            ),
            ':connections' => $connections,
            ':expires_at' => $expiry,
            ':reseller_id' => clientAuthResolveResellerId(
                (string)($_POST['reseller_name'] ?? '')
            ),
            ':reseller_name' => clientAuthResolveResellerName(
                (string)($_POST['reseller_name'] ?? '')
            ),
            ':price' => $priceValue,
            ':customer_name' => trim(
                (string)($_POST['customer_name'] ?? '')
            ),
            ':email' => trim(
                (string)($_POST['email'] ?? '')
            ),
            ':telegram' => trim(
                (string)($_POST['telegram'] ?? '')
            ),
            ':whatsapp' => trim(
                (string)($_POST['whatsapp'] ?? '')
            ),
            ':notes' => trim(
                (string)($_POST['notes'] ?? '')
            ),
            ':remote_json' => json_encode(
                $line['raw'] ?? $line,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_INVALID_UTF8_SUBSTITUTE
            ) ?: '{}',
            ':last_sync_at' => $now,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        $clientId = (int)panelDb()->lastInsertId();
        $client = panelGetClient($clientId);

        if (!$client) {
            throw new RuntimeException(
                'Cliente criado, mas o cadastro local não foi encontrado.'
            );
        }

        clientsApiOut([
            'ok' => true,
            'message' => 'Cliente criado com sucesso.',
            'client_id' => $clientId,
            'template' => clientTemplateText(
                $client,
                $server,
                $plan
            ),
        ]);
    }

    if ($action === 'save_client') {
        $clientId = (int)(
            $_POST['client_id']
            ?? 0
        );

        $client = panelGetClient($clientId);

        if (!$client) {
            throw new RuntimeException(
                'Cliente não encontrado.'
            );
        }
        clientAuthAssertAccess($client);
        clientAuthRequireAny([
            'clients.edit_any','clients.edit_all_clients_resellers','clients.edit_username','clients.edit_password','clients.edit_expiry','clients.edit_reseller'
        ], 'Você não tem permissão para editar clientes.');

        $server = clientExistingServer($client);

        wsRenewSchema(panelDb());
        if (wsRenewLookup(panelDb(),$clientId)) throw new RuntimeException('Sincronize a renovação pendente antes desta operação.');
        $line = wsRenewReadLine(
            $server,
            (string)$client['remote_line_id'],
            (string)$client['username']
        );

        $remoteId = trim(
            (string)($line['id'] ?? '')
        );

        if ($remoteId === '') {
            throw new RuntimeException(
                'Não foi possível resolver o ID remoto deste cliente.'
            );
        }

        $username = trim(
            (string)($_POST['username'] ?? '')
        );

        $password = trim(
            (string)($_POST['password'] ?? '')
        );

        if ($username === '') {
            throw new InvalidArgumentException(
                'Informe o usuário.'
            );
        }

        $passwordWasProvided = $password !== '';
        if ($password === '') {
            $password = panelDecryptSecret(
                (string)$client['password_enc']
            );
        }

        if ($username !== (string)$client['username']) clientValidateCredentialPolicy($username, 'Usuário');
        if ($passwordWasProvided) clientValidateCredentialPolicy($password, 'Senha');

        $fields = [
            'username' => $username,
            'password' => $password,
        ];

        $expiryInput = trim(
            (string)($_POST['expires_at'] ?? '')
        );

        if ($expiryInput !== '') {
            try {
                $fields['exp_date'] = clientExpiryConfiguredTimestamp($expiryInput);
            } catch (Throwable $e) {
                throw new InvalidArgumentException(
                    'Data de vencimento inválida.'
                );
            }
        }

        $remote = xuioneEditClientLine(
            $server,
            $remoteId,
            $fields
        );

        $updated = clientLocalUpdateFromRemote(
            $clientId,
            $remote
        );

        $price = trim(
            (string)($_POST['price'] ?? '')
        );

        $priceValue = $price === ''
            ? (float)$updated['price']
            : (float)str_replace(',', '.', $price);

        $st = panelDb()->prepare(
            'UPDATE clients SET
                reseller_id = :reseller_id,
                reseller_name = :reseller_name,
                price = :price,
                customer_name = :customer_name,
                email = :email,
                telegram = :telegram,
                whatsapp = :whatsapp,
                notes = :notes,
                updated_at = :updated_at
             WHERE id = :id'
        );

        $resolvedOwner = panelClientResolveOwnerForExisting(
            $client,
            (string)($_POST['reseller_name'] ?? ''),
            clientAuthUser()
        );

        $st->execute([
            ':reseller_id' => $resolvedOwner['id'],
            ':reseller_name' => (string)$resolvedOwner['name'],
            ':price' => $priceValue,
            ':customer_name' => trim(
                (string)($_POST['customer_name'] ?? '')
            ),
            ':email' => trim(
                (string)($_POST['email'] ?? '')
            ),
            ':telegram' => trim(
                (string)($_POST['telegram'] ?? '')
            ),
            ':whatsapp' => trim(
                (string)($_POST['whatsapp'] ?? '')
            ),
            ':notes' => trim(
                (string)($_POST['notes'] ?? '')
            ),
            ':updated_at' => date('Y-m-d H:i:s'),
            ':id' => $clientId,
        ]);

        clientsApiOut([
            'ok' => true,
            'message' => 'Cliente atualizado.',
        ]);
    }

    if ($action === 'template') {
        $clientId = (int)(
            $_POST['client_id']
            ?? 0
        );

        $client = panelGetClient($clientId);

        if (!$client) {
            throw new RuntimeException(
                'Cliente não encontrado.'
            );
        }
        clientAuthAssertAccess($client);

        $server = panelGetServer(
            (int)$client['server_id']
        );

        $plan = panelGetPlan(
            (int)$client['plan_id']
        );

        if (!$server || !$plan) {
            throw new RuntimeException(
                'Servidor ou plano não encontrado.'
            );
        }

        clientsApiOut([
            'ok' => true,
            'template' => clientTemplateText(
                $client,
                $server,
                $plan
            ),
        ]);
    }

    if ($action === 'sync') {
        // WS_ATUALIZA_SYNC_EXISTING_BUTTONS_R1
        $clientId = (int)($_POST['client_id'] ?? 0);
        $client = panelGetClient($clientId);
        if (!$client) throw new RuntimeException('Cliente não encontrado.');
        clientAuthAssertAccess($client);
        $server = clientExistingServer($client);
        clientAuthRequireAny(['clients.edit_expiry','clients.edit_any','clients.edit_all_clients_resellers'],
            'Você não tem permissão para sincronizar a renovação.');
        wsRenewSync($client,$server,clientAuthUser());
        clientsApiOut(['ok'=>true,'message'=>'Cliente sincronizado.']);
    }

    if (
        $action === 'disable'
        || $action === 'enable'
    ) {
        $clientId = (int)(
            $_POST['client_id']
            ?? 0
        );

        $client = panelGetClient($clientId);

        if (!$client) {
            throw new RuntimeException(
                'Cliente não encontrado.'
            );
        }
        clientAuthAssertAccess($client);
        clientAuthRequireAny([
            $action === 'disable' ? 'clients.block' : 'clients.unblock'
        ], 'Você não tem permissão para alterar a situação deste cliente.');

        if ($action === 'enable' && panelClientHierarchyBlocked($client)) {
            throw new RuntimeException('Este cliente pertence a um painel bloqueado. Libere primeiro a revenda superior.');
        }

        $server = clientExistingServer($client);

        wsRenewSchema(panelDb());
        if (wsRenewLookup(panelDb(),$clientId)) throw new RuntimeException('Sincronize a renovação pendente antes desta operação.');
        $line = wsRenewReadLine(
            $server,
            (string)$client['remote_line_id'],
            (string)$client['username']
        );

        $remoteId = trim(
            (string)($line['id'] ?? '')
        );

        if ($remoteId === '') {
            throw new RuntimeException(
                'ID remoto do cliente não encontrado.'
            );
        }

        xuioneClientLineAction(
            $server,
            $remoteId,
            $action === 'disable'
                ? 'disable_line'
                : 'enable_line'
        );

        if ($action === 'disable') {
            try {
                xuioneClientLineAction(
                    $server,
                    $remoteId,
                    'kill_line'
                );
            } catch (Throwable $e) {
            }
        }

        $now = date('Y-m-d H:i:s');

        $st = panelDb()->prepare(
            'UPDATE clients SET
                status = :status,
                last_error = \'\',
                last_sync_at = :last_sync_at,
                updated_at = :updated_at
             WHERE id = :id'
        );

        $st->execute([
            ':status' => $action === 'disable'
                ? 'blocked'
                : 'active',
            ':last_sync_at' => $now,
            ':updated_at' => $now,
            ':id' => $clientId,
        ]);

        clientsApiOut([
            'ok' => true,
            'message' => $action === 'disable'
                ? 'Cliente bloqueado no XUIONE.'
                : 'Cliente ativado no XUIONE.',
        ]);
    }

    if ($action === 'delete') {
        $clientId = (int)(
            $_POST['client_id']
            ?? 0
        );

        $client = panelGetClient($clientId);

        if (!$client) {
            throw new RuntimeException(
                'Cliente não encontrado.'
            );
        }
        clientAuthAssertAccess($client);
        clientAuthRequireAny(['clients.delete','clients.delete_any'], 'Você não tem permissão para excluir clientes.');

        $server = clientExistingServer($client);

        wsRenewSchema(panelDb());
        if (wsRenewLookup(panelDb(),$clientId)) throw new RuntimeException('Sincronize a renovação pendente antes desta operação.');
        $line = wsRenewReadLine(
            $server,
            (string)$client['remote_line_id'],
            (string)$client['username']
        );

        $remoteId = trim(
            (string)($line['id'] ?? '')
        );

        if ($remoteId === '') {
            throw new RuntimeException(
                'ID remoto do cliente não encontrado.'
            );
        }

        xuioneClientLineAction(
            $server,
            $remoteId,
            'delete_line'
        );

        /*
         * Se veio do Teste Rápido, remove também o registro de origem.
         * Caso contrário ele seria importado novamente na próxima página.
         */
        $generatedTestId = (int)(
            $client['generated_test_id']
            ?? 0
        );

        if ($generatedTestId > 0) {
            $gt = panelDb()->prepare(
                'DELETE FROM generated_tests
                 WHERE id = :id'
            );

            $gt->execute([
                ':id' => $generatedTestId,
            ]);
        }

        $dbDelete = panelDb();
        $dbDelete->beginTransaction();
        try {
            panelLogClientDeletion($client, clientAuthUser(), 'single');

            $st = $dbDelete->prepare(
                'DELETE FROM clients
                 WHERE id = :id'
            );
            $st->execute([
                ':id' => $clientId,
            ]);
            $dbDelete->commit();
        } catch (Throwable $deleteError) {
            if ($dbDelete->inTransaction()) {
                $dbDelete->rollBack();
            }
            throw $deleteError;
        }

        clientsApiOut([
            'ok' => true,
            'message' => 'Cliente excluído do XUIONE e do painel.',
        ]);
    }

    if (
        $action === 'renew'
        || $action === 'change_plan'
    ) {
        $clientId = (int)(
            $_POST['client_id']
            ?? 0
        );

        $planId = (int)(
            $_POST['plan_id']
            ?? 0
        );

        $client = panelGetClient($clientId);

        if (!$client) {
            throw new RuntimeException(
                'Cliente não encontrado.'
            );
        }
        clientAuthAssertAccess($client);
        clientAuthRequireAny(['clients.edit_expiry','clients.edit_any','clients.edit_all_clients_resellers'], 'Você não tem permissão para renovar ou trocar o plano deste cliente.');

        $serverId = (int)$client['server_id'];

        $server = clientExistingServer($client);
        $plan = clientPlan($planId,$serverId,(int)$client['is_test'] && $action === 'renew' ? null : false);
        if ((int)$plan['is_test']) {
            require_once __DIR__.'/includes/trial_blocker.php';
            panelTrialBlockerAssertGenerationAllowed();
            $actor = clientAuthUser();
            if (!panelIsSuperAdmin($actor) && !panelUserCan('credits.infinite',$actor)) {
                $balance = wsRenewQuery(panelDb(),"SELECT credits FROM resellers WHERE id=? AND status='active'",
                    [$actor['account_id']])->fetchColumn();
                if ($balance === false || (float)$balance < panelResellerRequiredTestCredits()) {
                    throw new RuntimeException('Saldo insuficiente para renovar o teste.');
                }
            }
        }
        $price = (int)$plan['is_test'] ? 0.0 : ($action === 'renew' && !(int)$client['is_test'] && panelSettingBool('clients.ignore_plan_value_on_renew',false)
            ? (float)$client['price'] : panelPlanEffectivePrice($plan));
        wsRenewRun($client,$server,$plan,$action,(string)($_POST['operation'] ?? ''),
            (string)($_POST['version'] ?? ''),clientAuthUser(),$price);

        clientsApiOut([
            'ok' => true,
            'message' => $action === 'renew'
                ? 'Cliente renovado no servidor.'
                : 'Plano alterado no servidor.',
        ]);
    }

    throw new InvalidArgumentException(
        'Ação não reconhecida.'
    );
} catch (Throwable $e) {
    clientsApiLog(
        get_class($e)
        . ': '
        . $e->getMessage()
    );

    clientsApiOut([
        'ok' => false,
        'error' => $e->getMessage(),
    ], 400);
}
