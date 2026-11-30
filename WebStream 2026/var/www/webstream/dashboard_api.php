<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

/*
|--------------------------------------------------------------------------
| API DO DASHBOARD - RESPOSTA JSON GARANTIDA
|--------------------------------------------------------------------------
| Evita que warnings/notices da hospedagem quebrem o JSON e façam o
| navegador mostrar apenas "O PHP retornou uma resposta inválida".
|--------------------------------------------------------------------------
*/

ob_start();

ini_set('display_errors', '0');
ini_set('html_errors', '0');
error_reporting(E_ALL);

$dashboardApiFinished = false;

function dashboardApiCleanBuffers(): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
}

function dashboardApiSafeJson(array $data): string
{
    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR
    );

    if ($json === false || $json === '') {
        return '{"ok":false,"error":"Falha ao montar a resposta JSON do PHP."}';
    }

    return $json;
}

function dashboardApiOut(array $data, int $status = 200): void
{
    global $dashboardApiFinished;

    $dashboardApiFinished = true;

    dashboardApiCleanBuffers();

    if (!headers_sent()) {
        http_response_code($status);
        header(
            'Content-Type: application/json; charset=UTF-8'
        );
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
    }

    echo dashboardApiSafeJson($data);
    exit;
}

function dashboardApiLog(string $message): void
{
    $dir = __DIR__ . '/data';

    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $safe = preg_replace(
        '/(?:api[_-]?key|token|password)\s*[=:]\s*[^\s&]+/i',
        '$1=[OCULTO]',
        $message
    ) ?? $message;

    @file_put_contents(
        $dir . '/dashboard_api_errors.log',
        '[' . date('Y-m-d H:i:s') . '] '
        . $safe
        . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

register_shutdown_function(
    static function (): void {
        global $dashboardApiFinished;

        if ($dashboardApiFinished) {
            return;
        }

        $error = error_get_last();

        if (!is_array($error)) {
            return;
        }

        $fatalTypes = [
            E_ERROR,
            E_PARSE,
            E_CORE_ERROR,
            E_COMPILE_ERROR,
            E_USER_ERROR,
        ];

        if (!in_array((int)$error['type'], $fatalTypes, true)) {
            return;
        }

        $message =
            'Erro fatal do PHP: '
            . (string)$error['message'];

        dashboardApiLog($message);

        dashboardApiCleanBuffers();

        if (!headers_sent()) {
            http_response_code(500);
            header(
                'Content-Type: application/json; charset=UTF-8'
            );
        }

        echo dashboardApiSafeJson([
            'ok' => false,
            'error' => 'Erro interno do PHP. Consulte o log protegido do servidor.',
        ]);
    }
);

try {
    require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/resellers.php';
    require_once __DIR__ . '/includes/panel_db.php';
    require_once __DIR__ . '/includes/client_ownership.php';
    require_once __DIR__ . '/includes/xuione_api.php';
    require_once __DIR__ . '/includes/trial_blocker.php';

    panelStartSession();
    $authUser = panelRequireLogin(true);
    panelEnsureClientOwnershipSchema();

    function dashboardDnsForTest(array $server): string
    {
        $main = trim(
            (string)($server['dns_main'] ?? '')
        );

        $randomRaw = trim(
            (string)($server['dns_random'] ?? '')
        );

        if (xuioneAtualizaServer($server) && $main !== '') return rtrim($main, '/');

        if ($randomRaw !== '') {
            $items = preg_split(
                '/\R+/',
                $randomRaw
            ) ?: [];

            $items = array_values(
                array_filter(
                    array_map('trim', $items),
                    static function (string $value): bool {
                        return $value !== '';
                    }
                )
            );

            if ($items) {
                return rtrim(
                    (string)$items[
                        random_int(
                            0,
                            count($items) - 1
                        )
                    ],
                    '/'
                );
            }
        }

        if ($main !== '') {
            return rtrim($main, '/');
        }

        return rtrim(
            (string)($server['base_url'] ?? ''),
            '/'
        );
    }

    function dashboardDnsHost(string $dns): string
    {
        $host = parse_url(
            $dns,
            PHP_URL_HOST
        );

        if (
            is_string($host)
            && $host !== ''
        ) {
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
                ?? $clean
            )
        );
    }

    function dashboardExpiryText(string $raw): string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return '';
        }

        if (
            ctype_digit($raw)
            && (int)$raw > 0
        ) {
            return date(
                'd/m/Y H:i:s',
                (int)$raw
            );
        }

        try {
            return (
                new DateTimeImmutable($raw)
            )->format('d/m/Y H:i:s');
        } catch (Throwable $e) {
            return $raw;
        }
    }

    function dashboardNormalizePlanName(string $value): string
    {
        $value = trim(
            function_exists('mb_strtolower')
                ? mb_strtolower(
                    $value,
                    'UTF-8'
                )
                : strtolower($value)
        );

        $map = [
            'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
            'ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u',
            'ç'=>'c',
        ];

        $value = strtr(
            $value,
            $map
        );

        $value = str_replace(
            [
                'com adultos',
                'c adultos',
                'c/ adultos',
                'c/adultos',
                'c/adulto',
            ],
            ' com adulto ',
            $value
        );

        $value = str_replace(
            [
                'sem adultos',
                's adultos',
                's/ adultos',
                's/adultos',
                's/adulto',
            ],
            ' sem adulto ',
            $value
        );

        $value = preg_replace(
            '/[^a-z0-9]+/',
            ' ',
            $value
        ) ?? $value;

        return trim(
            preg_replace(
                '/\s+/',
                ' ',
                $value
            ) ?? $value
        );
    }

    function dashboardRepairPlanRemotePackage(
        array $server,
        array $plan
    ): array {
        if (
            trim(
                (string)(
                    $plan['remote_package_id']
                    ?? ''
                )
            ) !== ''
        ) {
            return $plan;
        }

        $packages = xuioneGetPackages(
            $server
        );

        if (!$packages) {
            throw new RuntimeException(
                'O servidor não retornou os IDs dos planos.'
            );
        }

        $localCandidates = array_values(
            array_filter(
                [
                    trim(
                        (string)(
                            $plan['remote_package_name']
                            ?? ''
                        )
                    ),
                    trim(
                        (string)(
                            $plan['name']
                            ?? ''
                        )
                    ),
                ],
                static function (string $value): bool {
                    return $value !== '';
                }
            )
        );

        $match = null;

        /*
         * 1) Correspondência exata normalizada.
         */
        foreach ($localCandidates as $candidate) {
            $needle = dashboardNormalizePlanName(
                $candidate
            );

            foreach ($packages as $package) {
                $remote = dashboardNormalizePlanName(
                    (string)(
                        $package['name']
                        ?? ''
                    )
                );

                if (
                    $needle !== ''
                    && $remote === $needle
                ) {
                    $match = $package;
                    break 2;
                }
            }
        }

        /*
         * 2) Correspondência parcial somente quando for ÚNICA.
         */
        if ($match === null) {
            foreach ($localCandidates as $candidate) {
                $needle = dashboardNormalizePlanName(
                    $candidate
                );

                if ($needle === '') {
                    continue;
                }

                $possible = [];

                foreach ($packages as $package) {
                    $remote = dashboardNormalizePlanName(
                        (string)(
                            $package['name']
                            ?? ''
                        )
                    );

                    if (
                        $remote !== ''
                        && (
                            strpos($remote, $needle) !== false
                            || strpos($needle, $remote) !== false
                        )
                    ) {
                        $possible[] = $package;
                    }
                }

                if (count($possible) === 1) {
                    $match = $possible[0];
                    break;
                }
            }
        }

        if ($match === null) {
            throw new RuntimeException(
                'Este plano foi criado antes da integração dos IDs. '
                . 'Abra Planos > Editar, selecione novamente o ID do plano XUIONE e salve.'
            );
        }

        $remoteId = trim(
            (string)(
                $match['id']
                ?? ''
            )
        );

        if ($remoteId === '') {
            throw new RuntimeException(
                'O XUIONE encontrou o plano, mas não devolveu o ID.'
            );
        }

        try {
            $details = xuioneGetPackageDetails(
                $server,
                $remoteId,
                !empty($plan['is_test']),
                $match
            );
        } catch (Throwable $e) {
            $details = xuionePackageDetailsFromSnapshot(
                $server,
                $match
            );
        }

        $bouquets = is_array(
            $details['bouquets']
            ?? null
        )
            ? $details['bouquets']
            : [];

        $remoteName = trim(
            (string)(
                $match['name']
                ?? ''
            )
        );

        $st = panelDb()->prepare(
            'UPDATE plans SET
                remote_package_id = :remote_package_id,
                remote_package_name = :remote_package_name,
                remote_bouquets_json = :remote_bouquets_json,
                remote_package_json = :remote_package_json,
                updated_at = :updated_at
             WHERE id = :id'
        );

        $st->execute([
            ':remote_package_id' => $remoteId,
            ':remote_package_name' => $remoteName,
            ':remote_bouquets_json' => json_encode(
                $bouquets,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_INVALID_UTF8_SUBSTITUTE
            ) ?: '[]',
            ':remote_package_json' => json_encode(
                [
                    'list' => $match,
                    'details' => $details['data'] ?? [],
                    'source_action' =>
                        $details['source_action']
                        ?? 'repair',
                ],
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_INVALID_UTF8_SUBSTITUTE
            ) ?: '{}',
            ':updated_at' => date('Y-m-d H:i:s'),
            ':id' => (int)$plan['id'],
        ]);

        $reloaded = panelGetPlan(
            (int)$plan['id']
        );

        if (!$reloaded) {
            throw new RuntimeException(
                'O ID foi recuperado, mas não foi possível recarregar o plano.'
            );
        }

        dashboardApiLog(
            'Plano '
            . (int)$plan['id']
            . ' reparado automaticamente com XUIONE package ID '
            . $remoteId
        );

        return $reloaded;
    }

    function dashboardRenderTemplate(
        string $template,
        array $values
    ): string {
        if (trim($template) === '') {
            $template = panelDefaultTemplate();
        }

        $replace = [];

        foreach ($values as $key => $value) {
            $replace[
                '{' . $key . '}'
            ] = (string)$value;
        }

        return strtr(
            $template,
            $replace
        );
    }


    /* Resumo do cadastro deste painel; conexões são sessões ao vivo,
       nunca a soma dos limites max_connections dos acessos. */
    require_once __DIR__ . '/includes/ws_dashboard_clients.php';

    function dashboardStatsHandle(): void
    {
        @set_time_limit(35);
        dashboardApiOut(wsDashboardClientMetrics(panelCurrentUser(false) ?: []));
    }

    function dashboardResellerStatsHandle(): void
    {
        $db = panelDb();
        $authUser = panelCurrentUser(false);

        $tableExists = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='resellers' LIMIT 1")->fetchColumn();
        if (!$tableExists) {
            dashboardApiOut([
                'ok' => true,
                'stats' => [
                    'own' => ['active'=>0,'inactive'=>0,'total'=>0],
                    'sub' => ['active'=>0,'inactive'=>0,'total'=>0],
                    'total' => ['active'=>0,'inactive'=>0,'total'=>0],
                    'new_30_days' => 0,
                    'new_resellers_chart' => ['labels'=>[],'current'=>[],'previous'=>[]],
                ],
                'generated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $allRows = $db->query("SELECT id,master_reseller_id,status,created_at FROM resellers ORDER BY id ASC")->fetchAll() ?: [];
        $byId = [];
        foreach ($allRows as $row) {
            $byId[(int)$row['id']] = $row;
        }

        $directIds = [];
        $subIds = [];
        $visibleIds = [];

        if (!$authUser || panelIsSuperAdmin($authUser)) {
            foreach ($allRows as $row) {
                $id = (int)$row['id'];
                $visibleIds[$id] = true;
                if ($row['master_reseller_id'] === null || (int)$row['master_reseller_id'] <= 0) {
                    $directIds[$id] = true;
                } else {
                    $subIds[$id] = true;
                }
            }
        } else {
            $selfId = (int)$authUser['account_id'];
            $descendants = panelDescendantResellerIds($selfId, false);
            foreach ($descendants as $id) {
                $id = (int)$id;
                if ($id <= 0 || !isset($byId[$id])) continue;
                $visibleIds[$id] = true;
                if ((int)($byId[$id]['master_reseller_id'] ?? 0) === $selfId) {
                    $directIds[$id] = true;
                } else {
                    $subIds[$id] = true;
                }
            }
        }

        $bucket = static function (array $ids, array $byId): array {
            $active = 0;
            $inactive = 0;
            foreach (array_keys($ids) as $id) {
                $row = $byId[(int)$id] ?? null;
                if (!$row) continue;
                if ((string)($row['status'] ?? '') === 'active') $active++;
                else $inactive++;
            }
            return ['active'=>$active,'inactive'=>$inactive,'total'=>$active+$inactive];
        };

        $own = $bucket($directIds, $byId);
        $sub = $bucket($subIds, $byId);
        $total = $bucket($visibleIds, $byId);

        $today = strtotime(date('Y-m-d 00:00:00')) ?: time();
        $currentStart = $today - (29 * 86400);
        $previousStart = $today - (59 * 86400);
        $previousEnd = $currentStart - 1;
        $current = array_fill(0, 30, 0);
        $previous = array_fill(0, 30, 0);
        $labels = [];
        for ($i=0; $i<30; $i++) {
            $labels[] = date('d/m', $currentStart + ($i * 86400));
        }

        $new30 = 0;
        foreach (array_keys($visibleIds) as $id) {
            $row = $byId[(int)$id] ?? null;
            if (!$row) continue;
            $ts = strtotime((string)($row['created_at'] ?? '')) ?: 0;
            if ($ts >= $currentStart && $ts <= time()) {
                $idx = (int)floor(($ts - $currentStart) / 86400);
                if ($idx >= 0 && $idx < 30) $current[$idx]++;
                $new30++;
            } elseif ($ts >= $previousStart && $ts <= $previousEnd) {
                $idx = (int)floor(($ts - $previousStart) / 86400);
                if ($idx >= 0 && $idx < 30) $previous[$idx]++;
            }
        }

        dashboardApiOut([
            'ok' => true,
            'stats' => [
                'own' => $own,
                'sub' => $sub,
                'total' => $total,
                'new_30_days' => $new30,
                'new_resellers_chart' => [
                    'labels' => $labels,
                    'current' => $current,
                    'previous' => $previous,
                ],
            ],
            'generated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    @set_time_limit(15);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        dashboardApiOut([
            'ok' => false,
            'error' => 'Método inválido.',
        ], 405);
    }

    if (
        !panelCheckCsrf(
            (string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')
        )
    ) {
        dashboardApiOut([
            'ok' => false,
            'error' => 'Sessão inválida. Atualize a página.',
        ], 419);
    }

    $action = trim(
        (string)($_POST['action'] ?? '')
    );

    if ($action === 'reseller_stats') {
        dashboardResellerStatsHandle();
    }

    if ($action === 'stats') {
        dashboardStatsHandle();
    }

    if ($action !== 'generate_test') {
        throw new InvalidArgumentException(
            'Ação não reconhecida.'
        );
    }

    // Bloqueio global: vale para Teste Rápido em qualquer nível, inclusive Super Admin.
    // A checagem é síncrona no backend, então começa e termina automaticamente
    // nos horários configurados, sem depender de cron ou JavaScript.
    panelTrialBlockerAssertGenerationAllowed();

    /*
     * Regra de crédito do Teste Rápido:
     * - Super Admin: sempre liberado;
     * - perfil com credits.infinite: sempre liberado;
     * - demais contas: precisam ter pelo menos 1 crédito.
     * A verificação é feita no backend para não poder ser burlada pelo navegador.
     */
    $quickAuth = panelCurrentUser(false);
    if ($quickAuth && !panelIsSuperAdmin($quickAuth) && !panelUserCan('credits.infinite', $quickAuth)) {
        $balanceSt = panelDb()->prepare("SELECT credits FROM resellers WHERE id=:id AND tenant_id=:tenant_id AND status='active' LIMIT 1");
        $balanceSt->execute([':id' => (int)$quickAuth['account_id']]);
        $quickBalance = (float)($balanceSt->fetchColumn() ?: 0);
        $requiredCredits = panelResellerRequiredTestCredits();
        if ($quickBalance < $requiredCredits) {
            dashboardApiOut([
                'ok' => false,
                'error' => 'Você precisa ter pelo menos ' . number_format($requiredCredits, 0, ',', '.') . ' crédito(s) para realizar um Teste Rápido.',
                'code' => 'INSUFFICIENT_CREDITS',
                'credits' => $quickBalance,
                'required_credits' => $requiredCredits,
            ], 402);
        }
    }

    $planId = (int)(
        $_POST['plan_id']
        ?? 0
    );

    $plan = panelGetPlan(
        $planId
    );

    if (!$plan) {
        throw new RuntimeException(
            'Plano de teste não encontrado.'
        );
    }

    if (
        (string)$plan['status'] !== 'active'
        || empty($plan['is_test'])
        || empty($plan['show_quick_test'])
    ) {
        throw new RuntimeException(
            'Este plano não está liberado para o Teste Rápido.'
        );
    }

    $server = panelGetServer(
        (int)$plan['server_id']
    );

    if (!$server) {
        throw new RuntimeException(
            'Servidor do plano não encontrado.'
        );
    }

    if ((string)$server['status'] !== 'active') {
        throw new RuntimeException(
            'O servidor deste plano está inativo.'
        );
    }

    $quickAuth = panelCurrentUser(false);
    if ($quickAuth && !panelIsSuperAdmin($quickAuth)) {
        resellerEnsureGlobalServerAccess();
        if (!resellerCanAccessServer((int)$quickAuth['account_id'], (int)$server['id'])) {
            throw new RuntimeException('Este servidor não está liberado para a sua conta.');
        }
    }

    /*
     * Não bloqueia apenas porque connection_ok ficou antigo.
     * Antes de criar, a própria chamada real ao XUIONE é que decide.
     */

    /*
     * Não fazemos get_package/get_bouquets aqui.
     * O clique precisa ser rápido e create_line usa diretamente o
     * package_id já salvo no plano.
     */

    /*
     * CRIAÇÃO REAL DO TESTE.
     */
    $line = xuioneCreateTestLine(
        $server,
        $plan
    );

    $dns = dashboardDnsForTest(
        $server
    );

    $dnsHost = dashboardDnsHost(
        $dns
    );

    $expiresText = dashboardExpiryText(
        (string)($line['exp_date'] ?? '')
    );

    $template = (string)($plan['template_text'] ?? '');

    if (trim($template) === '') {
        $template = (string)($server['template_text'] ?? '');
    }

    $message = dashboardRenderTemplate(
        $template,
        [
            'username' => (string)$line['username'],
            'password' => (string)$line['password'],
            'package' => (string)$plan['name'],
            'pay_url' => '',
            'plan_price' => 'R$ 0,00',
            'expires_at' => $expiresText,
            'connections' => (string)(
                (int)$plan['connections']
            ),
            'dns' => $dns,
            'dns_host' => $dnsHost,
        ]
    );

    if (empty($line['remote_confirmed'])) {
        throw new RuntimeException(
            'O teste não foi confirmado no servidor XUIONE.'
        );
    }

    $db = panelDb();

    /*
     * Só registra localmente depois de o XUIONE confirmar a criação.
     */
    $st = $db->prepare(
        'INSERT INTO generated_tests(
            plan_id,
            server_id,
            remote_line_id,
            username,
            password_enc,
            expires_at,
            response_json,
            reseller_id,
            reseller_name,
            created_at
         ) VALUES(
            :plan_id,
            :server_id,
            :remote_line_id,
            :username,
            :password_enc,
            :expires_at,
            :response_json,
            :reseller_id,
            :reseller_name,
            :created_at
         )'
    );

    $testOwner = panelClientOwnerForUser($quickAuth);
    $createdAt = date('Y-m-d H:i:s');
    $passwordEnc = panelEncryptSecret((string)$line['password']);
    $responseJson = json_encode(
        $line['raw'] ?? [],
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?: '{}';

    $st->execute([
        ':plan_id' => (int)$plan['id'],
        ':server_id' => (int)$server['id'],
        ':remote_line_id' => (string)($line['id'] ?? ''),
        ':username' => (string)$line['username'],
        ':password_enc' => $passwordEnc,
        ':expires_at' => (string)($line['exp_date'] ?? ''),
        ':response_json' => $responseJson,
        ':reseller_id' => $testOwner['id'],
        ':reseller_name' => (string)$testOwner['name'],
        ':created_at' => $createdAt,
    ]);

    $generatedTestId = (int)$db->lastInsertId();

    /*
     * Registra o teste imediatamente em clients com o dono correto.
     * Assim ele aparece no próprio revenda e em todos os níveis acima dele,
     * sem vazar para irmãos ou outros ramos da hierarquia.
     */
    $clientInsert = $db->prepare(
        "INSERT OR IGNORE INTO clients(
            generated_test_id,server_id,plan_id,remote_line_id,username,password_enc,
            is_test,status,connections,expires_at,reseller_id,reseller_name,price,
            customer_name,email,telegram,whatsapp,notes,remote_json,last_sync_at,
            last_error,created_at,updated_at
        ) VALUES(
            :gt,:server,:plan,:remote,:username,:password,1,'active',:connections,
            :expires,:reseller_id,:reseller_name,0,'','','','','',:remote_json,
            :sync_at,'',:created,:updated
        )"
    );
    $clientInsert->execute([
        ':gt'=>$generatedTestId,
        ':server'=>(int)$server['id'],
        ':plan'=>(int)$plan['id'],
        ':remote'=>(string)($line['id'] ?? ''),
        ':username'=>(string)$line['username'],
        ':password'=>$passwordEnc,
        ':connections'=>max(1,(int)($plan['connections'] ?? 1)),
        ':expires'=>(string)($line['exp_date'] ?? ''),
        ':reseller_id'=>$testOwner['id'],
        ':reseller_name'=>(string)$testOwner['name'],
        ':remote_json'=>$responseJson,
        ':sync_at'=>$createdAt,
        ':created'=>$createdAt,
        ':updated'=>$createdAt,
    ]);

    panelServerAudit(
        (int)$server['id'],
        'quick_test_created',
        'Teste criado no plano '
        . (string)$plan['name']
        . ' | usuário '
        . (string)$line['username']
    );

    dashboardApiOut([
        'ok' => true,
        'message' => 'Teste criado com sucesso.',
        'test' => [
            'remote_line_id' => (string)($line['id'] ?? ''),
            'username' => (string)$line['username'],
            'password' => (string)$line['password'],
            'expires_at' => $expiresText,
            'server_name' => (string)$server['name'],
            'plan_name' => (string)$plan['name'],
            'remote_package_id' => (string)$plan['remote_package_id'],
            'dns' => $dns,
            'template' => $message,
        ],
    ]);
} catch (Throwable $e) {
    dashboardApiLog(
        get_class($e)
        . ': '
        . $e->getMessage()
    );

    dashboardApiOut([
        'ok' => false,
        'error' => $e instanceof PDOException
            ? 'Falha ao registrar os dados. Confira a última linha no XUI antes de tentar novamente e consulte o log protegido.'
            : $e->getMessage(),
    ], 400);
}
