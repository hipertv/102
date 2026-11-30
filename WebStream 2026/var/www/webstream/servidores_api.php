<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/panel_db.php';
require_once __DIR__ . '/includes/xuione_api.php';
require_once __DIR__ . '/includes/resellers.php';

panelStartSession();
$authUser = panelRequireLogin(true);
require_once __DIR__.'/includes/server_permissions.php';
$tenantId = (int)whiteLabelCurrentTenantId();

function wsScopedServer(int $id, int $tenantId): ?array
{
    if ($id <= 0) return null;
    $st = panelDb()->prepare('SELECT * FROM servers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
    $st->execute([':id'=>$id, ':tenant_id'=>$tenantId]);
    $result = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($result) ? $result : null;
}

$serverPermissions = [
    'servers.view','servers.create','servers.create_iptv',
    'servers.edit','servers.delete','servers.order','servers.resync','servers.check_status'
];
if (!panelUserHasAnyPermission($serverPermissions, $authUser)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok'=>false,'error'=>'Você não tem permissão para acessar servidores.'], JSON_UNESCAPED_UNICODE);
    exit;
}

header(
    'Content-Type: application/json; charset=UTF-8'
);

function apiOut(
    array $data,
    int $status = 200
): void {
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
    );

    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiOut([
        'ok' => false,
        'error' => 'Método inválido.',
    ], 405);
}

if (
    !panelCheckCsrf(
        (string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')
    )
) {
    apiOut([
        'ok' => false,
        'error' => 'Sessão inválida. Atualize a página.',
    ], 419);
}

$action = trim(
    (string)($_POST['action'] ?? '')
);

if (!panelServerCan($action, $authUser, (int)($_POST['server_id'] ?? 0))) {
    apiOut(['ok'=>false,'error'=>'Sua função não tem permissão para esta ação em servidores.'],403);
}
try {
    if ($action === 'check_status') {
        $server=panelGetServer((int)($_POST['id']??0));
        if(!$server)apiOut(['ok'=>false,'error'=>'Servidor não encontrado.'],404);
        xuioneTestConnection((string)$server['base_url'],panelDecryptSecret((string)$server['api_key_enc']),(int)$server['api_version'],!empty($server['use_proxy']));
        apiOut(['ok'=>true,'message'=>'Conexão verificada com sucesso.']);
    }
    if ($action === 'test_connection') {
        $serverId = (int)($_POST['server_id'] ?? 0);
        $apiKey = trim(
            (string)($_POST['api_key'] ?? '')
        );

        if ($serverId > 0 && $apiKey === '' && !panelUserCan('servers.edit', $authUser)) {
            apiOut(['ok'=>false,'error'=>'Sem permissão para reutilizar a chave de um servidor.'], 403);
        }

        if ($serverId > 0 && $apiKey === '') {
            $existing = wsScopedServer($serverId, $tenantId);

            if (!$existing) {
                throw new RuntimeException(
                    'Servidor não encontrado.'
                );
            }
            // Não enviar a chave existente para outro host ao testar.
            if (rtrim(trim((string)($_POST['base_url'] ?? '')), '/') !==
                rtrim(trim((string)$existing['base_url']), '/')) {
                apiOut(['ok'=>false,'error'=>'Ao mudar o endereço, informe a chave API novamente.'], 422);
            }

            $apiKey = panelDecryptSecret(
                (string)$existing['api_key_enc']
            );
        }

        $result = xuioneTestConnection(
            (string)($_POST['base_url'] ?? ''),
            $apiKey,
            (int)($_POST['api_version'] ?? 1),
            !empty($_POST['use_proxy'])
        );

        apiOut([
            'ok' => true,
            'connection' => $result,
        ]);
    }

    if ($action === 'get_server') {
        $id = (int)($_POST['id'] ?? 0);

        $server = wsScopedServer($id, $tenantId);

        if (!$server) {
            throw new RuntimeException(
                'Servidor não encontrado.'
            );
        }

        $server['renew_http_consent'] = wsR71HttpConsentMatches($server) ? 1 : 0;
        unset($server['api_key_enc']);

        $server['groups'] = json_decode(
            (string)$server['groups_json'],
            true
        );

        if (!is_array($server['groups'])) {
            $server['groups'] = [];
        }

        unset($server['groups_json']);

        apiOut([
            'ok' => true,
            'server' => $server,
        ]);
    }

    if ($action === 'save_server') {
        $requestedType = strtolower(trim((string)($_POST['type'] ?? 'iptv')));
        if (!in_array($requestedType, ['iptv', 'xuione'], true)) {
            apiOut(['ok'=>false,'error'=>'Tipo de servidor ainda não suportado nesta tela.'], 400);
        }
        $db = panelDb();

        $id = (int)($_POST['server_id'] ?? 0);

        $existing = $id > 0
            ? wsScopedServer($id, $tenantId)
            : null;

        if ($id > 0 && !$existing) {
            throw new RuntimeException(
                'Servidor para edição não encontrado.'
            );
        }

        if (
            $id <= 0
            && (int)panelDb()->query('SELECT COUNT(*) FROM servers WHERE tenant_id=' . (int)$tenantId)->fetchColumn() >= PANEL_MAX_SERVERS
        ) {
            throw new RuntimeException(
                'Você atingiu o limite de '
                . PANEL_MAX_SERVERS
                . ' servidores.'
            );
        }

        $name = trim(
            (string)($_POST['name'] ?? '')
        );

        if ($id<=0 && ($name==='' || strcasecmp($name,'prime')===0)) $name=panelPrimaryUsername();
        if ($name === '') {
            throw new InvalidArgumentException(
                'Informe o nome do servidor.'
            );
        }

        $baseUrl = (string)(
            $_POST['base_url']
            ?? ''
        );

        $apiKey = trim(
            (string)($_POST['api_key'] ?? '')
        );

        if (
            $apiKey === ''
            && $existing
        ) {
            if (rtrim(trim($baseUrl), '/') !==
                rtrim(trim((string)$existing['base_url']), '/')) {
                apiOut(['ok'=>false,'error'=>'Ao mudar o endereço, informe a chave API novamente.'], 422);
            }
            $apiKey = panelDecryptSecret(
                (string)$existing['api_key_enc']
            );
        }

        $apiVersion = (int)(
            $_POST['api_version']
            ?? 1
        );

        if (!in_array($apiVersion, [1, 2], true)) {
            $apiVersion = 1;
        }

        $useProxy = !empty(
            $_POST['use_proxy']
        );

        /*
         * SALVAR SÓ DEPOIS DE TESTAR DE VERDADE.
         */
        $connection = xuioneTestConnection(
            $baseUrl,
            $apiKey,
            $apiVersion,
            $useProxy
        );

        $selectedGroupId = trim(
            (string)(
                $_POST['reseller_group_id']
                ?? ''
            )
        );

        if ($selectedGroupId === '') {
            throw new InvalidArgumentException(
                'Selecione o ID do Grupo de Revenda.'
            );
        }

        $selectedGroup = null;

        foreach ($connection['groups'] as $group) {
            if (
                (string)$group['id']
                === $selectedGroupId
            ) {
                $selectedGroup = $group;
                break;
            }
        }

        if ($selectedGroup === null) {
            throw new RuntimeException(
                'O grupo selecionado não foi encontrado na resposta atual do servidor.'
            );
        }

        $status = trim(
            (string)($_POST['status'] ?? 'active')
        );

        if (
            !in_array(
                $status,
                ['active', 'inactive', 'hidden'],
                true
            )
        ) {
            $status = 'active';
        }

        $saveAction = trim(
            (string)($_POST['save_action'] ?? 'none')
        );

        if (
            !in_array(
                $saveAction,
                [
                    'none',
                    'remove_from_all_resellers',
                    'add_to_all_resellers',
                ],
                true
            )
        ) {
            $saveAction = 'none';
        }

        $timezone = trim(
            (string)($_POST['timezone'] ?? '')
        );

        if ($timezone === '') {
            $timezone = (string)$connection['timezone'];
        }

        if (
            !in_array(
                $timezone,
                timezone_identifiers_list(),
                true
            )
        ) {
            $timezone = (string)$connection['timezone'];
        }

        $templateText = (string)(
            $_POST['template_text']
            ?? ''
        );

        if ($templateText === '') {
            $templateText = panelDefaultTemplate();
        }

        $now = date('Y-m-d H:i:s');

        $payload = [
            ':tenant_id'=>$tenantId,
            ':type' => 'XUIONE',
            ':connection_type' => 'IPTV',
            ':name' => $name,
            ':base_url' => (string)$connection['base_url'],
            ':api_endpoint' => (string)$connection['endpoint'],
            ':api_key_enc' => panelEncryptSecret($apiKey),
            ':api_version' => $apiVersion,
            ':use_proxy' => $useProxy ? 1 : 0,
            ':reseller_group_id' => $selectedGroupId,
            ':reseller_group_name' => (string)$selectedGroup['name'],
            ':groups_json' => json_encode(
                $connection['groups'],
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
            ),
            ':sort_order' => (int)($_POST['sort_order'] ?? 0),
            ':status' => $status,
            ':timezone' => $timezone,
            ':timezone_source' => (string)$connection['timezone_source'],
            ':save_action' => $saveAction,
            ':dns_main' => trim((string)($_POST['dns_main'] ?? '')),
            ':dns_random' => trim((string)($_POST['dns_random'] ?? '')),
            ':default_client_password' => (string)($_POST['default_client_password'] ?? ''),
            ':template_language' => trim((string)($_POST['template_language'] ?? 'pt-BR')),
            ':template_text' => $templateText,
            ':charge_monthly_clients' => !empty($_POST['charge_monthly_clients']) ? 1 : 0,
            ':monthly_connection_deduction' => max(0, (int)($_POST['monthly_connection_deduction'] ?? 0)),
            ':save_clients_single_reseller' => !empty($_POST['save_clients_single_reseller']) ? 1 : 0,
            ':allow_restreamer' => !empty($_POST['allow_restreamer']) ? 1 : 0,
            ':allow_mass_migration' => !empty($_POST['allow_mass_migration']) ? 1 : 0,
            ':allow_multiserver' => !empty($_POST['allow_multiserver']) ? 1 : 0,
            ':max_connections' => max(0, (int)($_POST['max_connections'] ?? 0)),
            ':max_clients' => max(0, (int)($_POST['max_clients'] ?? 0)),
            ':connection_ok' => 1,
            ':last_test_at' => $now,
            ':last_error' => '',
            ':updated_at' => $now,
        ];

        $payload[':renew_http_consent'] = '';
        if (($_POST['renew_http_consent'] ?? '') === '1') {
            $candidate = [];
            foreach (['tenant_id','base_url','api_endpoint','api_key_enc','use_proxy','api_version'] as $k) {
                $candidate[$k]=$payload[':'.$k];
            }
            if (wsR71EndpointParts(xuioneServerEndpoint($candidate))['scheme']!=='http' || $useProxy) {
                throw new InvalidArgumentException('O aceite HTTP é exclusivo de uma conexão HTTP direta.');
            }
            $payload[':renew_http_consent']=wsR71HttpConsentDigest($candidate);
        }

        if ($existing) {
            $sql =
                'UPDATE servers SET
                    type = :type,
                    connection_type = :connection_type,
                    name = :name,
                    base_url = :base_url,
                    api_endpoint = :api_endpoint,
                    api_key_enc = :api_key_enc,
                    api_version = :api_version,
                    use_proxy = :use_proxy,
                    renew_http_consent = :renew_http_consent,
                    reseller_group_id = :reseller_group_id,
                    reseller_group_name = :reseller_group_name,
                    groups_json = :groups_json,
                    sort_order = :sort_order,
                    status = :status,
                    timezone = :timezone,
                    timezone_source = :timezone_source,
                    save_action = :save_action,
                    dns_main = :dns_main,
                    dns_random = :dns_random,
                    default_client_password = :default_client_password,
                    template_language = :template_language,
                    template_text = :template_text,
                    charge_monthly_clients = :charge_monthly_clients,
                    monthly_connection_deduction = :monthly_connection_deduction,
                    save_clients_single_reseller = :save_clients_single_reseller,
                    allow_restreamer = :allow_restreamer,
                    allow_mass_migration = :allow_mass_migration,
                    allow_multiserver = :allow_multiserver,
                    max_connections = :max_connections,
                    max_clients = :max_clients,
                    connection_ok = :connection_ok,
                    last_test_at = :last_test_at,
                    last_error = :last_error,
                    updated_at = :updated_at
                 WHERE id = :id
                 AND tenant_id = :tenant_id';

            $payload[':id'] = $id;
            $payload[':tenant_id'] = $tenantId;

            $st = $db->prepare($sql);
            $st->execute($payload);

            panelServerAudit(
                $id,
                'update',
                'Servidor atualizado e conexão validada.'
            );
        } else {
            $sql =
                'INSERT INTO servers(tenant_id,
                    type,
                    connection_type,
                    name,
                    base_url,
                    api_endpoint,
                    api_key_enc,
                    api_version,
                    use_proxy,
                    renew_http_consent,
                    reseller_group_id,
                    reseller_group_name,
                    groups_json,
                    sort_order,
                    status,
                    timezone,
                    timezone_source,
                    save_action,
                    dns_main,
                    dns_random,
                    default_client_password,
                    template_language,
                    template_text,
                    charge_monthly_clients,
                    monthly_connection_deduction,
                    save_clients_single_reseller,
                    allow_restreamer,
                    allow_mass_migration,
                    allow_multiserver,
                    max_connections,
                    max_clients,
                    connection_ok,
                    last_test_at,
                    last_error,
                    created_at,
                    updated_at
                 ) VALUES(
                    :tenant_id,
                    :type,
                    :connection_type,
                    :name,
                    :base_url,
                    :api_endpoint,
                    :api_key_enc,
                    :api_version,
                    :use_proxy,
                    :renew_http_consent,
                    :reseller_group_id,
                    :reseller_group_name,
                    :groups_json,
                    :sort_order,
                    :status,
                    :timezone,
                    :timezone_source,
                    :save_action,
                    :dns_main,
                    :dns_random,
                    :default_client_password,
                    :template_language,
                    :template_text,
                    :charge_monthly_clients,
                    :monthly_connection_deduction,
                    :save_clients_single_reseller,
                    :allow_restreamer,
                    :allow_mass_migration,
                    :allow_multiserver,
                    :max_connections,
                    :max_clients,
                    :connection_ok,
                    :last_test_at,
                    :last_error,
                    :created_at,
                    :updated_at
                 )';

            $payload[':tenant_id'] = $tenantId;
            $payload[':created_at'] = $now;

            $st = $db->prepare($sql);
            $st->execute($payload);

            $id = (int)$db->lastInsertId();

            panelServerAudit(
                $id,
                'create',
                'Servidor cadastrado e conexão validada.'
            );
        }

        // Todo servidor ativo passa a ficar disponível para todos os níveis
        // do painel imediatamente. A conta remota do revenda continua sendo
        // sincronizada apenas quando necessário, sem bloquear o cadastro.
        $accessGranted = 0;
        if ($status === 'active') {
            $accessGranted = resellerGrantServerAccessToAll($id);
        }

        apiOut([
            'ok' => true,
            'message' => 'Servidor salvo com sucesso e disponibilizado para todos os níveis.',
            'server_id' => $id,
            'access_granted' => $accessGranted,
        ]);
    }

    if ($action === 'delete_server') {
        $id = (int)($_POST['id'] ?? 0);

        $server = wsScopedServer($id, $tenantId);

        if (!$server) {
            throw new RuntimeException(
                'Servidor não encontrado.'
            );
        }

        $st = panelDb()->prepare(
            'DELETE FROM servers
             WHERE id = :id
             AND tenant_id = :tenant_id'
        );

        $st->execute([
            ':id' => $id,
            ':tenant_id' => $tenantId,
        ]);

        panelServerAudit(
            $id,
            'delete',
            'Servidor excluído: ' . (string)$server['name']
        );

        apiOut([
            'ok' => true,
            'message' => 'Servidor excluído.',
        ]);
    }

    if ($action === 'move_order') {
        $id = (int)($_POST['id'] ?? 0);
        $direction = (string)(
            $_POST['direction']
            ?? ''
        );

        if (
            !in_array(
                $direction,
                ['up', 'down'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Direção inválida.'
            );
        }

        $server = wsScopedServer($id, $tenantId);

        if (!$server) {
            throw new RuntimeException(
                'Servidor não encontrado.'
            );
        }

        $order = (int)$server['sort_order'];

        $operator = $direction === 'up'
            ? '<'
            : '>';

        $sort = $direction === 'up'
            ? 'DESC'
            : 'ASC';

        $st = panelDb()->prepare(
            'SELECT *
             FROM servers
             WHERE tenant_id = :tenant_id
             AND sort_order '
             . $operator
             . ' :sort_order
             ORDER BY sort_order '
             . $sort
             . ', id '
             . $sort
             . '
             LIMIT 1'
        );

        $st->execute([
            ':tenant_id' => $tenantId,
            ':sort_order' => $order,
        ]);

        $other = $st->fetch();

        if ($other) {
            $db = panelDb();
            $db->beginTransaction();

            try {
                $a = $db->prepare(
                    'UPDATE servers
                     SET sort_order = :sort_order
                     WHERE id = :id AND tenant_id = :tenant_id'
                );

                $a->execute([
                    ':sort_order' => (int)$other['sort_order'],
                    ':id' => $id,
                    ':tenant_id' => $tenantId,
                ]);

                $a->execute([
                    ':sort_order' => $order,
                    ':id' => (int)$other['id'],
                    ':tenant_id' => $tenantId,
                ]);

                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }
        }

        apiOut([
            'ok' => true,
        ]);
    }

    if ($action === 'sync_all') {
        $stSync = panelDb()->prepare(
            'SELECT * FROM servers WHERE tenant_id=:tenant_id ORDER BY sort_order ASC, id ASC'
        );
        $stSync->execute([':tenant_id' => whiteLabelCurrentTenantId()]);
        $servers = $stSync->fetchAll();

        $ok = 0;
        $failed = 0;
        $foundServer = null;

        foreach ($servers as $server) {
            $apiKey = panelDecryptSecret(
                (string)$server['api_key_enc']
            );

            try {
                $result = xuioneTestConnection(
                    (string)$server['base_url'],
                    $apiKey,
                    (int)$server['api_version'],
                    !empty($server['use_proxy'])
                );

                $st = panelDb()->prepare(
                    'UPDATE servers SET
                        api_endpoint = :api_endpoint,
                        groups_json = :groups_json,
                        timezone = :timezone,
                        timezone_source = :timezone_source,
                        connection_ok = 1,
                        last_test_at = :last_test_at,
                        last_error = \'\',
                        updated_at = :updated_at
                     WHERE id = :id AND tenant_id = :tenant_id'
                );

                $now = date('Y-m-d H:i:s');

                $st->execute([
                    ':api_endpoint' => (string)$result['endpoint'],
                    ':groups_json' => json_encode(
                        $result['groups'],
                        JSON_UNESCAPED_UNICODE
                        | JSON_UNESCAPED_SLASHES
                    ),
                    ':timezone' => (string)$result['timezone'],
                    ':timezone_source' => (string)$result['timezone_source'],
                    ':last_test_at' => $now,
                    ':updated_at' => $now,
                    ':id' => (int)$server['id'],
                    ':tenant_id' => $tenantId,
                ]);

                if (xuioneAtualizaServer($server)) $foundServer = $server;
                $ok++;
            } catch (Throwable $e) {
                $st = panelDb()->prepare(
                    'UPDATE servers SET
                        connection_ok = 0,
                        last_test_at = :last_test_at,
                        last_error = :last_error,
                        updated_at = :updated_at
                     WHERE id = :id AND tenant_id = :tenant_id'
                );

                $now = date('Y-m-d H:i:s');

                $st->execute([
                    ':last_test_at' => $now,
                    ':last_error' => $e->getMessage(),
                    ':updated_at' => $now,
                    ':id' => (int)$server['id'],
                    ':tenant_id' => $tenantId,
                ]);

                $failed++;
            }
        }

        // WS_ATUALIZA_SYNC_EXISTING_BUTTONS_R1 — keep existing server sync button.
        $syncSummary='';
        if (whiteLabelCurrentTenantId()===3 && $foundServer) {
            require_once __DIR__.'/includes/ws_atualiza_recover.php';
            // Five clients per HTTP request. Next click picks least recently synchronized.
            $stBatch=panelDb()->prepare(
                "SELECT c.* FROM clients c WHERE c.tenant_id=3 AND c.server_id=2 "
                . "ORDER BY COALESCE(c.last_sync_at,''),c.id LIMIT 5"
            );
            $stBatch->execute();
            $batch=$stBatch->fetchAll() ?: [];
            $linked=0;$created=0;$missing=0;$errors=0;
            if ($foundServer) foreach($batch as $c) {
                try {
                    $result=wsAtuRecoverLocalClient($c,$foundServer,false);
                    switch ($result['status']) {
                      case 'created': $created++; break;
                      case 'linked': $linked++; break;
                      default: $missing++; break;
                    }
                } catch(Throwable $e) {
                    $errors++;
                    $mark=panelDb()->prepare("UPDATE clients SET last_sync_at=?,last_error=? WHERE tenant_id=3 AND server_id=2 AND id=?");
                    $mark->execute([date('Y-m-d H:i:s'),'Conferência pendente no XUI. Use Sincronizar neste cliente.',(int)$c['id']]);
                }
            }
            $syncSummary=' | Clientes conferidos no lote: '.count($batch)
                .' | Vínculos: '.$linked.' | Recuperados: '.$created
                .' | Ausentes: '.$missing.' | Erros: '.$errors
                .' | Clique novamente para processar o próximo lote.';
        }

        panelServerAudit(
            null,
            'sync_all',
            'OK: '
            . $ok
            . ' | Falhas: '
            . $failed
        );

        apiOut([
            'ok' => true,
            'message' => 'Sincronização concluída.' . $syncSummary,
            'success' => $ok,
            'failed' => $failed,
        ]);
    }

    throw new InvalidArgumentException(
        'Ação não reconhecida.'
    );
} catch (Throwable $e) {
    apiOut([
        'ok' => false,
        'error' => $e->getMessage(),
    ], 400);
}
