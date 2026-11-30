<?php
declare(strict_types=1);

ob_start();

ini_set('display_errors', '0');
ini_set('html_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/panel_db.php';
require_once __DIR__ . '/includes/xuione_api.php';

panelStartSession();

$tenantId = function_exists('whiteLabelCurrentTenantId')
    ? whiteLabelCurrentTenantId()
    : 0;
$authUser = panelRequireLogin(true);
if (!panelIsSuperAdmin($authUser)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok'=>false,'error'=>'Você não tem permissão para acessar planos.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$plansApiFinished = false;

function plansApiCleanBuffers(): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
}

function plansApiLog(string $message): void
{
    $dir = __DIR__ . '/data';

    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    @file_put_contents(
        $dir . '/planos_api_errors.log',
        '[' . date('Y-m-d H:i:s') . '] '
        . $message
        . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function plansApiOut(array $data, int $status = 200): void
{
    global $plansApiFinished;

    $plansApiFinished = true;

    plansApiCleanBuffers();

    if (!headers_sent()) {
        http_response_code($status);
        header(
            'Content-Type: application/json; charset=UTF-8'
        );
        header(
            'Cache-Control: no-store, no-cache, must-revalidate'
        );
        header(
            'X-Content-Type-Options: nosniff'
        );
    }

    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR
    );

    if ($json === false || $json === '') {
        $json =
            '{"ok":false,"error":"Falha ao montar JSON da API de planos."}';
    }

    echo $json;
    exit;
}

register_shutdown_function(
    static function (): void {
        global $plansApiFinished;

        if ($plansApiFinished) {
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

        if (
            !in_array(
                (int)$error['type'],
                $fatalTypes,
                true
            )
        ) {
            return;
        }

        $message =
            'Erro fatal do PHP: '
            . (string)$error['message'];

        plansApiLog($message);

        plansApiCleanBuffers();

        if (!headers_sent()) {
            http_response_code(500);
            header(
                'Content-Type: application/json; charset=UTF-8'
            );
        }

        echo json_encode(
            [
                'ok' => false,
                'error' => $message,
            ],
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
);

function plansBoolPost(string $name): int
{
    return (
        isset($_POST[$name])
        && (string)$_POST[$name] === '1'
    ) ? 1 : 0;
}

function plansGetConnectedServer(int $serverId): array
{
    $server = panelGetServer($serverId);

    if (!$server) {
        throw new RuntimeException(
            'O servidor selecionado não existe.'
        );
    }

    if (empty($server['connection_ok'])) {
        throw new RuntimeException(
            'O servidor selecionado ainda não possui uma conexão XUIONE válida.'
        );
    }

    return $server;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    plansApiOut([
        'ok' => false,
        'error' => 'Método inválido.',
    ], 405);
}

if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    plansApiOut([
        'ok' => false,
        'error' => 'Sessão inválida. Atualize a página.',
    ], 419);
}

$action = trim((string)($_POST['action'] ?? ''));

try {
    if ($action === 'get_server_packages') {
        $serverId = (int)($_POST['server_id'] ?? 0);

        if ($serverId <= 0) {
            throw new InvalidArgumentException(
                'Selecione um servidor.'
            );
        }

        $server = plansGetConnectedServer($serverId);

        /*
         * Busca pacotes e bouquets em paralelo.
         * O usuário espera alguns segundos aqui e depois os bouquets
         * do ID selecionado ficam praticamente instantâneos.
         */
        $catalog = xuioneGetCatalogFast(
            $server
        );

        $packages = $catalog['packages'];
        $bouquetMap = $catalog['bouquet_map'];

        $_SESSION['xui_packages_cache'] ??= [];

        $_SESSION['xui_packages_cache'][
            (string)$serverId
        ] = [
            'saved_at' => time(),
            'packages' => $packages,
            'bouquet_map' => $bouquetMap,
        ];

        plansApiOut([
            'ok' => true,
            'server' => [
                'id' => (int)$server['id'],
                'name' => (string)$server['name'],
            ],
            'packages' => $packages,
            'count' => count($packages),
            'message' =>
                count($packages)
                . ' plano(s) encontrado(s) no servidor.',
        ]);
    }

    if ($action === 'get_remote_package') {
        $serverId = (int)($_POST['server_id'] ?? 0);
        $packageId = trim(
            (string)($_POST['remote_package_id'] ?? '')
        );
        $isTest = plansBoolPost('is_test');

        if ($serverId <= 0) {
            throw new InvalidArgumentException(
                'Selecione um servidor.'
            );
        }

        if ($packageId === '') {
            throw new InvalidArgumentException(
                'Selecione o ID do Plano no Servidor.'
            );
        }

        $server = plansGetConnectedServer($serverId);

        $cachedPackages = [];

        if (
            isset(
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['packages']
            )
            && is_array(
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['packages']
            )
        ) {
            $cachedPackages =
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['packages'];
        }

        $cachedBouquetMap = [];

        if (
            isset(
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['bouquet_map']
            )
            && is_array(
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['bouquet_map']
            )
        ) {
            $cachedBouquetMap =
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['bouquet_map'];
        }

        $snapshot = xuioneFindPackageSnapshot(
            $cachedPackages,
            $packageId
        );

        /*
         * Se get_packages já veio com bouquets, responde sem nova rede.
         */
        if (
            is_array($snapshot)
            && isset($snapshot['bouquets'])
            && is_array($snapshot['bouquets'])
            && !empty($snapshot['bouquet_ids'])
        ) {
            $details = [
                'id' => (string)$snapshot['id'],
                'name' => (string)$snapshot['name'],
                'bouquets' => $snapshot['bouquets'],
                'bouquet_ids' => $snapshot['bouquet_ids'],
                'data' => $snapshot['raw'] ?? $snapshot,
                'raw' => $snapshot['raw'] ?? $snapshot,
                'source_action' => 'get_packages_cache',
                'endpoint' => '',
                'warning' => '',
            ];
        } else {
            $details = xuioneGetPackageDetails(
                $server,
                $packageId,
                (bool)$isTest,
                $snapshot,
                $cachedBouquetMap
            );
        }

        plansApiOut([
            'ok' => true,
            'package' => $details,
            'warning' => (string)(
                $details['warning']
                ?? ''
            ),
        ]);
    }

    if ($action === 'get_plan') {
        $id = (int)($_POST['id'] ?? 0);

        $plan = panelGetPlan($id);

        if (!$plan) {
            throw new RuntimeException('Plano não encontrado.');
        }

        $plan['remote_bouquets'] = json_decode(
            (string)($plan['remote_bouquets_json'] ?? '[]'),
            true
        );

        if (!is_array($plan['remote_bouquets'])) {
            $plan['remote_bouquets'] = [];
        }

        plansApiOut([
            'ok' => true,
            'plan' => $plan,
        ]);
    }

    if ($action === 'save_plan') {
        $db = panelDb();

        $id = (int)($_POST['plan_id'] ?? 0);

        $existing = $id > 0
            ? panelGetPlan($id)
            : null;

        if ($id > 0 && !$existing) {
            throw new RuntimeException(
                'Plano para edição não encontrado.'
            );
        }

        $name = trim((string)($_POST['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException(
                'Informe o nome do plano.'
            );
        }

        /*
         * O servidor do plano é imutável depois de salvar.
         */
        $serverId = $existing
            ? (int)$existing['server_id']
            : (int)($_POST['server_id'] ?? 0);

        if ($serverId <= 0) {
            throw new InvalidArgumentException(
                'Selecione um servidor.'
            );
        }

        $server = plansGetConnectedServer($serverId);

        $remotePackageId = trim(
            (string)($_POST['remote_package_id'] ?? '')
        );

        if ($remotePackageId === '') {
            throw new InvalidArgumentException(
                'Selecione o ID do Plano no Servidor.'
            );
        }

        $status = trim(
            (string)($_POST['status'] ?? 'active')
        );

        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }

        $isTest = plansBoolPost('is_test');

        $showQuickTest = $isTest
            ? plansBoolPost('show_quick_test')
            : 0;

        /*
         * PRIMEIRO confirma o ID pela lista real do servidor.
         * Isso garante que remote_package_id seja salvo mesmo quando
         * get_package/get_bouquets não estiver disponível.
         */
        $availablePackages = [];

        if (
            isset(
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['packages']
            )
            && is_array(
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['packages']
            )
        ) {
            $availablePackages =
                $_SESSION['xui_packages_cache'][
                    (string)$serverId
                ]['packages'];
        }

        if (!$availablePackages) {
            $availablePackages = xuioneGetPackages(
                $server
            );
        }

        $packageFound = xuioneFindPackageSnapshot(
            $availablePackages,
            $remotePackageId
        );

        if ($packageFound === null) {
            throw new RuntimeException(
                'O ID do plano escolhido não existe mais no servidor XUIONE.'
            );
        }

        $remotePackageName = trim(
            (string)(
                $packageFound['name']
                ?? ''
            )
        );

        if ($remotePackageName === '') {
            $remotePackageName =
                'Plano ' . $remotePackageId;
        }

        /*
         * Bouquets são complementares.
         * Se a API não entregar o detalhe, o plano CONTINUA sendo salvo
         * com o ID real do XUIONE. Assim o Dashboard não perde package_id.
         */
        try {
            $saveBouquetMap = [];

            if (
                isset(
                    $_SESSION['xui_packages_cache'][
                        (string)$serverId
                    ]['bouquet_map']
                )
                && is_array(
                    $_SESSION['xui_packages_cache'][
                        (string)$serverId
                    ]['bouquet_map']
                )
            ) {
                $saveBouquetMap =
                    $_SESSION['xui_packages_cache'][
                        (string)$serverId
                    ]['bouquet_map'];
            }

            $remotePackage = xuioneGetPackageDetails(
                $server,
                $remotePackageId,
                (bool)$isTest,
                $packageFound,
                $saveBouquetMap
            );
        } catch (Throwable $e) {
            plansApiLog(
                'Bouquets não carregados no save do plano '
                . $remotePackageId
                . ': '
                . $e->getMessage()
            );

            $remotePackage = xuionePackageDetailsFromSnapshot(
                $server,
                $packageFound,
                $saveBouquetMap ?? []
            );

            $remotePackage['warning'] =
                $e->getMessage();
        }

        $priceRaw = trim((string)($_POST['price'] ?? ''));

        if (!$isTest && $priceRaw === '') {
            throw new InvalidArgumentException(
                'Informe o valor do plano.'
            );
        }

        $priceNormalized = str_replace(',', '.', $priceRaw);

        if (
            $priceRaw !== ''
            && !is_numeric($priceNormalized)
        ) {
            throw new InvalidArgumentException(
                'Valor do plano inválido.'
            );
        }

        $price = $priceRaw === ''
            ? 0.0
            : (float)$priceNormalized;

        if ($price < 0) {
            throw new InvalidArgumentException(
                'O valor do plano não pode ser negativo.'
            );
        }

        $credits = max(
            0,
            (int)($_POST['credits'] ?? 1)
        );

        $connections = max(
            1,
            (int)($_POST['connections'] ?? 1)
        );

        $durationValue = max(
            1,
            (int)($_POST['duration_value'] ?? 1)
        );

        $durationUnit = trim(
            (string)($_POST['duration_unit'] ?? 'months')
        );

        $validUnits = [
            'minutes',
            'hours',
            'days',
            'months',
            'years',
        ];

        if (!in_array($durationUnit, $validUnits, true)) {
            throw new InvalidArgumentException(
                'Unidade de duração inválida.'
            );
        }

        $adultContent = plansBoolPost('adult_content');

        $templateText = (string)(
            $_POST['template_text'] ?? ''
        );

        $sortOrder = (int)(
            $_POST['sort_order'] ?? 0
        );

        $remoteBouquets = is_array($remotePackage['bouquets'] ?? null)
            ? $remotePackage['bouquets']
            : [];

        $remotePackageRaw = [
            'list' => $packageFound,
            'details' => $remotePackage['data'] ?? [],
            'source_action' => $remotePackage['source_action'] ?? '',
        ];

        $now = date('Y-m-d H:i:s');

        $payload = [
            ':tenant_id'=>$tenantId,
            ':server_id' => $serverId,
            ':name' => $name,
            ':sort_order' => $sortOrder,
            ':status' => $status,
            ':is_test' => $isTest,
            ':show_quick_test' => $showQuickTest,
            ':price' => $price,
            ':credits' => $credits,
            ':connections' => $connections,
            ':duration_value' => $durationValue,
            ':duration_unit' => $durationUnit,
            ':adult_content' => $adultContent,
            ':template_text' => $templateText,
            ':remote_package_id' => $remotePackageId,
            ':remote_package_name' => $remotePackageName,
            ':remote_bouquets_json' => json_encode(
                $remoteBouquets,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            ':remote_package_json' => json_encode(
                $remotePackageRaw,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            ':updated_at' => $now,
        ];

        if ($existing) {
            $payload[':id'] = $id;

            $st = $db->prepare(
                'UPDATE plans SET
                    server_id = :server_id,
                    name = :name,
                    sort_order = :sort_order,
                    status = :status,
                    is_test = :is_test,
                    show_quick_test = :show_quick_test,
                    price = :price,
                    credits = :credits,
                    connections = :connections,
                    duration_value = :duration_value,
                    duration_unit = :duration_unit,
                    adult_content = :adult_content,
                    template_text = :template_text,
                    remote_package_id = :remote_package_id,
                    remote_package_name = :remote_package_name,
                    remote_bouquets_json = :remote_bouquets_json,
                    remote_package_json = :remote_package_json,
                    updated_at = :updated_at
                 WHERE id = :id'
            );

            $st->execute($payload);

            panelServerAudit(
                $serverId,
                'plan_update',
                'Plano atualizado: '
                . $name
                . ' | XUIONE package ID '
                . $remotePackageId
            );
        } else {
            $payload[':created_at'] = $now;

            $st = $db->prepare(
                'INSERT INTO plans(
                    server_id,
                    name,
                    sort_order,
                    status,
                    is_test,
                    show_quick_test,
                    price,
                    credits,
                    connections,
                    duration_value,
                    duration_unit,
                    adult_content,
                    template_text,
                    remote_package_id,
                    remote_package_name,
                    remote_bouquets_json,
                    remote_package_json,
                    created_at,
                    updated_at
                 ) VALUES(
                    :server_id,
                    :name,
                    :sort_order,
                    :status,
                    :is_test,
                    :show_quick_test,
                    :price,
                    :credits,
                    :connections,
                    :duration_value,
                    :duration_unit,
                    :adult_content,
                    :template_text,
                    :remote_package_id,
                    :remote_package_name,
                    :remote_bouquets_json,
                    :remote_package_json,
                    :created_at,
                    :updated_at
                 )'
            );

            $st->execute($payload);

            $id = (int)$db->lastInsertId();

            panelServerAudit(
                $serverId,
                'plan_create',
                'Plano criado: '
                . $name
                . ' | XUIONE package ID '
                . $remotePackageId
            );
        }

        plansApiOut([
            'ok' => true,
            'message' => 'Plano salvo com sucesso.',
            'plan_id' => $id,
            'remote_package_id' => $remotePackageId,
            'bouquets' => $remoteBouquets,
        ]);
    }

    if ($action === 'delete_plan') {
        $id = (int)($_POST['id'] ?? 0);

        $plan = panelGetPlan($id);

        if (!$plan) {
            throw new RuntimeException(
                'Plano não encontrado.'
            );
        }

        $st = panelDb()->prepare(
            'DELETE FROM plans
             WHERE id = :id'
        );

        $st->execute([
            ':id' => $id,
            ':tenant_id'=>$tenantId,
        ]);

        panelServerAudit(
            (int)$plan['server_id'],
            'plan_delete',
            'Plano excluído: ' . (string)$plan['name']
        );

        plansApiOut([
            'ok' => true,
            'message' => 'Plano excluído.',
        ]);
    }

    if ($action === 'move_order') {
        $id = (int)($_POST['id'] ?? 0);

        $direction = trim(
            (string)($_POST['direction'] ?? '')
        );

        if (!in_array($direction, ['up', 'down'], true)) {
            throw new InvalidArgumentException(
                'Direção inválida.'
            );
        }

        $plan = panelGetPlan($id);

        if (!$plan) {
            throw new RuntimeException(
                'Plano não encontrado.'
            );
        }

        $operator = $direction === 'up' ? '<' : '>';
        $sort = $direction === 'up' ? 'DESC' : 'ASC';

        $st = panelDb()->prepare(
            'SELECT *
             FROM plans
             WHERE server_id = :server_id
               AND (
                    sort_order ' . $operator . ' :sort_order
                    OR (
                        sort_order = :sort_order
                        AND id ' . $operator . ' :id
                    )
               )
             ORDER BY
                sort_order ' . $sort . ',
                id ' . $sort . '
             LIMIT 1'
        );

        $st->execute([
            ':server_id' => (int)$plan['server_id'],
            ':sort_order' => (int)$plan['sort_order'],
            ':id' => (int)$plan['id'],
        ]);

        $other = $st->fetch();

        if ($other) {
            $db = panelDb();
            $db->beginTransaction();

            try {
                $update = $db->prepare(
                    'UPDATE plans
                     SET sort_order = :sort_order,
                         updated_at = :updated_at
                     WHERE id = :id'
                );

                $now = date('Y-m-d H:i:s');

                $currentOrder = (int)$plan['sort_order'];
                $otherOrder = (int)$other['sort_order'];

                if ($currentOrder === $otherOrder) {
                    $newOrder = $direction === 'up'
                        ? $otherOrder - 1
                        : $otherOrder + 1;

                    $update->execute([
                        ':sort_order' => $newOrder,
                        ':updated_at' => $now,
                        ':id' => (int)$plan['id'],
                    ]);
                } else {
                    $update->execute([
                        ':sort_order' => $otherOrder,
                        ':updated_at' => $now,
                        ':id' => (int)$plan['id'],
                    ]);

                    $update->execute([
                        ':sort_order' => $currentOrder,
                        ':updated_at' => $now,
                        ':id' => (int)$other['id'],
                    ]);
                }

                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }
        }

        plansApiOut([
            'ok' => true,
        ]);
    }

    throw new InvalidArgumentException(
        'Ação não reconhecida.'
    );
} catch (Throwable $e) {
    plansApiLog(
        get_class($e)
        . ': '
        . $e->getMessage()
    );

    plansApiOut([
        'ok' => false,
        'error' => $e->getMessage(),
    ], 400);
}
