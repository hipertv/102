<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/resellers.php';
require_once __DIR__ . '/includes/reseller_analytics.php';
require_once __DIR__ . '/includes/monthly.php';
require_once __DIR__ . '/includes/client_ownership.php';

panelStartSession();

$tenantId = function_exists('whiteLabelCurrentTenantId')
    ? whiteLabelCurrentTenantId()
    : 0;
$authUser = panelRequireLogin(true);
panelEnsureResellersSchema();
panelEnsureMonthlySchema();
panelEnsureClientOwnershipSchema();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ro($data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function normalizeResellerUsername(string $value): string
{
    $value = trim($value);

    if (class_exists('Normalizer')) {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);
        if (is_string($normalized)) {
            $value = $normalized;
        }
    }

    return $value;
}

function resellerUsernameKey(string $value): string
{
    $value = normalizeResellerUsername($value);
    return function_exists('mb_strtolower')
        ? mb_strtolower($value, 'UTF-8')
        : strtolower($value);
}

function resellerIdByUsername(PDO $db, string $username, ?int $ignoreId = null): int
{
    $wanted = resellerUsernameKey($username);
    $st = $db->query('SELECT id, username FROM resellers WHERE tenant_id=:tenant_id ORDER BY id ASC');

    foreach ($st->fetchAll() ?: [] as $row) {
        $id = (int)($row['id'] ?? 0);
        if ($ignoreId !== null && $ignoreId > 0 && $id === $ignoreId) {
            continue;
        }
        if (resellerUsernameKey((string)($row['username'] ?? '')) === $wanted) {
            return $id;
        }
    }

    return 0;
}

function collectDnsPayload(array $input): string
{
    $dns = [];
    foreach ($input as $sid => $value) {
        $value = trim((string)$value);
        if ($value !== '') $dns[(string)$sid] = $value;
    }
    return json_encode($dns, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
}

function resellerPayloadFromRequest(array $source, array $old = []): array
{
    $monthlyType = (string)($source['monthly_type'] ?? ($old['monthly_type'] ?? 'connection'));
    if (!in_array($monthlyType, ['connection','fixed','plan'], true)) $monthlyType = 'connection';

    return [
        'username' => normalizeResellerUsername((string)($source['username'] ?? ($old['username'] ?? ''))),
        'password' => (string)($source['password'] ?? ''),
        'force_password_change' => !empty($source['force_password_change']) ? 1 : 0,
        'permission_role_id' => (int)($source['permission_role_id'] ?? ($old['permission_role_id'] ?? 0)),
        'credits' => (float)($source['credits'] ?? ($old['credits'] ?? 10)),
        'master_reseller_id' => (int)($source['master_reseller_id'] ?? ($old['master_reseller_id'] ?? 0)),
        'monthly_enabled' => !empty($source['monthly_enabled']) ? 1 : 0,
        'monthly_type' => $monthlyType,
        'monthly_value' => (float)($source['monthly_value'] ?? ($old['monthly_value'] ?? 0)),
        'monthly_plan_id' => max(0, (int)($source['monthly_plan_id'] ?? ($old['monthly_plan_id'] ?? 0))),
        'monthly_extra' => (float)($source['monthly_extra'] ?? ($old['monthly_extra'] ?? 0)),
        'monthly_due_date' => trim((string)($source['monthly_due_date'] ?? ($old['monthly_due_date'] ?? ''))),
        'monthly_due_time' => trim((string)($source['monthly_due_time'] ?? ($old['monthly_due_time'] ?? '23:30'))),
        'recurrence_days' => max(1, (int)($source['recurrence_days'] ?? ($old['recurrence_days'] ?? 30))),
        'reload_credits' => max(0, (int)($source['reload_credits'] ?? ($old['reload_credits'] ?? 0))),
        'min_connections_charge' => max(0, (int)($source['min_connections_charge'] ?? ($old['min_connections_charge'] ?? 0))),
        'max_clients' => max(0, (int)($source['max_clients'] ?? ($old['max_clients'] ?? 0))),
        'deactivate_after_days' => max(0, (int)($source['deactivate_after_days'] ?? ($old['deactivate_after_days'] ?? 0))),
        'customer_name' => trim((string)($source['customer_name'] ?? ($old['customer_name'] ?? ''))),
        'email' => trim((string)($source['email'] ?? ($old['email'] ?? ''))),
        'telegram' => trim((string)($source['telegram'] ?? ($old['telegram'] ?? ''))),
        'whatsapp' => trim((string)($source['whatsapp'] ?? ($old['whatsapp'] ?? ''))),
        'dns_json' => collectDnsPayload((array)($source['dns'] ?? [])),
        'server_ids' => array_values(array_filter(array_map('intval', (array)($source['server_ids'] ?? [])))),
    ];
}

function roleCreatePermission(array $role): string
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

function assertRoleCanBeAssigned(int $roleId, array $authUser): array
{
    $role = panelPermissionRole($roleId);
    if (!$role) throw new InvalidArgumentException('Selecione uma permissão válida.');
    if (!panelIsSuperAdmin($authUser) && !panelUserCan(roleCreatePermission($role), $authUser)) {
        throw new RuntimeException('Você não tem permissão para criar uma revenda com esse nível.');
    }
    return $role;
}

function validateResellerPayload(PDO $db, array $payload, array $authUser, bool $creating = true, ?int $ignoreId = null, ?int $existingRoleId = null): void
{
    if (!preg_match('/^[\p{L}\p{N}._-]{6,64}$/u', (string)$payload['username'])) {
        throw new InvalidArgumentException('Usuário deve ter de 6 a 64 caracteres e usar somente letras (inclusive com acentos), números, ponto, traço ou sublinhado.');
    }
    if ($creating && strlen((string)$payload['password']) < 8) {
        throw new InvalidArgumentException('A senha precisa ter no mínimo 8 caracteres.');
    }
    if (!$creating && (string)$payload['password'] !== '' && strlen((string)$payload['password']) < 8) {
        throw new InvalidArgumentException('A nova senha precisa ter no mínimo 8 caracteres.');
    }
    if (panelSettingBool('resellers.require_password_symbol', true)
        && (string)$payload['password'] !== ''
        && !preg_match('/[^\p{L}\p{N}]/u', (string)$payload['password'])) {
        throw new InvalidArgumentException('A senha precisa ter pelo menos 1 símbolo.');
    }
    if ($creating || $existingRoleId === null || (int)$payload['permission_role_id'] !== $existingRoleId) {
        assertRoleCanBeAssigned((int)$payload['permission_role_id'], $authUser);
    } elseif (!panelPermissionRole((int)$payload['permission_role_id'])) {
        throw new RuntimeException('Permissão de hierarquia inválida.');
    }
    $targetInfiniteCredits = resellerRoleHasInfiniteCredits((int)$payload['permission_role_id']);
    $minCreateCredits = max(0, panelSettingInt('resellers.min_create_credits', 10));
    if ($creating && !$targetInfiniteCredits && (float)$payload['credits'] < $minCreateCredits) {
        throw new InvalidArgumentException('O mínimo é ' . $minCreateCredits . ' créditos.');
    }
    if ($payload['email'] !== '' && !filter_var($payload['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Informe um e-mail válido.');
    }
    if (resellerIdByUsername($db, (string)$payload['username'], $ignoreId) > 0) {
        throw new InvalidArgumentException('Já existe uma revenda com esse usuário.');
    }
}

function resolveMasterForWrite(array $payload, array $authUser, ?array $old = null): ?int
{
    if (panelIsSuperAdmin($authUser)) {
        $master = (int)$payload['master_reseller_id'];
        return $master > 0 ? $master : null;
    }

    $selfId = (int)$authUser['account_id'];
    if ($old !== null && !panelUserCan('resellers.edit_master', $authUser)) {
        return (int)($old['master_reseller_id'] ?? $selfId) ?: $selfId;
    }

    if (!panelUserCan('resellers.edit_master', $authUser)) {
        return $selfId;
    }

    $requested = (int)$payload['master_reseller_id'];
    if ($requested <= 0) return $selfId;
    if ($requested === $selfId) return $selfId;
    $allowed = panelDescendantResellerIds($selfId, true);
    if (!in_array($requested, $allowed, true)) {
        throw new RuntimeException('A Revenda Master selecionada não pertence à sua hierarquia.');
    }
    return $requested;
}

function assertTargetManageable(int $id, array $authUser): void
{
    if ($id <= 0) throw new InvalidArgumentException('Revenda inválida.');
    if (panelIsSuperAdmin($authUser)) return;
    if (!panelCanManageResellerId($id)) {
        throw new RuntimeException('Esta revenda não pertence à sua hierarquia.');
    }
}

function availableServerIdsForCreator(array $authUser): array
{
    $db = panelDb();
    if (panelIsSuperAdmin($authUser)) {
        return array_map('intval', $db->query("SELECT id FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }
    $st = $db->prepare("SELECT server_id FROM reseller_servers WHERE reseller_id=:id AND sync_status IN ('synced','access','error') ORDER BY server_id");
    $st->execute([':id' => (int)$authUser['account_id']]);
    return array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: [])));
}

function debitCreatorCredits(PDO $db, array $authUser, float $amount): void
{
    if (panelIsSuperAdmin($authUser) || panelUserCan('credits.infinite', $authUser)) return;
    if ($amount <= 0) return;
    $creatorId = (int)$authUser['account_id'];
    $st = $db->prepare('SELECT credits FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
    $st->execute([':id' => $creatorId]);
    $balance = (float)($st->fetchColumn() ?: 0);
    if ($balance < $amount) {
        throw new RuntimeException('Créditos insuficientes. Saldo disponível: ' . number_format($balance, 0, ',', '.') . '.');
    }
    $db->prepare('UPDATE resellers SET credits=credits-:amount,updated_at=:now WHERE id=:id')->execute([
        ':amount' => $amount,
        ':now' => date('Y-m-d H:i:s'),
        ':id' => $creatorId,
    ]);
}

try {
    $action = (string)($_REQUEST['action'] ?? '');
    $db = panelDb();

    // GET só consulta estatísticas: qualquer mudança requer POST com CSRF.
    if ($action !== 'stats' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        ro(['ok'=>false,'error'=>'Método não permitido.'], 405);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        ro(['ok'=>false,'error'=>'Sessão expirada. Atualize a página.'], 419);
    }

    if ($action === 'stats') {
        $id = (int)($_GET['id'] ?? 0);
        assertTargetManageable($id, $authUser);
        ro(['ok'=>true,'servers'=>resellerClientStats($id)]);
    }

    if ($action === 'create') {
        if (!panelIsSuperAdmin($authUser) && !panelUserCan('resellers.create', $authUser)) {
            throw new RuntimeException('Você não tem permissão para criar revendas.');
        }

        $payload = resellerPayloadFromRequest($_POST);
        validateResellerPayload($db, $payload, $authUser, true, null);
        $targetInfiniteCredits = resellerRoleHasInfiniteCredits((int)$payload['permission_role_id']);
        if ($targetInfiniteCredits) {
            $payload['credits'] = 0.0;
        }
        $masterId = resolveMasterForWrite($payload, $authUser, null);

        $availableServerIds = availableServerIdsForCreator($authUser);
        if (!panelIsSuperAdmin($authUser) && !$availableServerIds) {
            throw new RuntimeException('Sua revenda não possui nenhum servidor liberado para criar subrevendas.');
        }

        if ($payload['server_ids']) {
            $requestedServerIds = $payload['server_ids'];
            $payload['server_ids'] = array_values(array_intersect($requestedServerIds, $availableServerIds));
            if (!$payload['server_ids'] && $requestedServerIds) {
                throw new RuntimeException('Nenhum dos servidores selecionados está liberado para sua conta.');
            }
        } else {
            // Sem seleção explícita = todos os servidores que o criador pode usar.
            // Isso impede uma subrevenda de herdar servidores fora da própria hierarquia.
            $payload['server_ids'] = $availableServerIds;
        }

        $now = date('Y-m-d H:i:s');
        $id = 0;

        try {
            $db->beginTransaction();
            if (!$targetInfiniteCredits) {
                debitCreatorCredits($db, $authUser, (float)$payload['credits']);
            }

            $st = $db->prepare("INSERT INTO resellers(
                username,password_enc,force_password_change,permission_role_id,credits,
                master_reseller_id,status,monthly_enabled,monthly_type,monthly_value,
                monthly_extra,monthly_plan_id,monthly_due_date,monthly_due_time,recurrence_days,
                reload_credits,min_connections_charge,max_clients,deactivate_after_days,
                customer_name,email,telegram,whatsapp,dns_json,created_at,updated_at
            ) VALUES(
                :username,:password,:force,:role,:credits,:master,'active',:me,:mt,:mv,
                :mx,:mpid,:md,:mh,:rec,:reload,:minc,:maxc,:deact,:name,:email,:telegram,
                :whatsapp,:dns,:created,:updated
            )");
            $st->execute([
                ':username'=>$payload['username'], ':password'=>resellerPasswordEncrypt((string)$payload['password']),
                ':force'=>$payload['force_password_change'], ':role'=>$payload['permission_role_id'],
                ':credits'=>$payload['credits'], ':master'=>$masterId, ':me'=>$payload['monthly_enabled'],
                ':mt'=>$payload['monthly_type'], ':mv'=>$payload['monthly_value'], ':mx'=>$payload['monthly_extra'], ':mpid'=>$payload['monthly_plan_id'],
                ':md'=>$payload['monthly_due_date'], ':mh'=>$payload['monthly_due_time'] ?: '23:30',
                ':rec'=>$payload['recurrence_days'], ':reload'=>$payload['reload_credits'],
                ':minc'=>$payload['min_connections_charge'], ':maxc'=>$payload['max_clients'],
                ':deact'=>$payload['deactivate_after_days'], ':name'=>$payload['customer_name'],
                ':email'=>$payload['email'], ':telegram'=>$payload['telegram'], ':whatsapp'=>$payload['whatsapp'],
                ':dns'=>$payload['dns_json'], ':created'=>$now, ':updated'=>$now,
            ]);
            $id = (int)$db->lastInsertId();

            $pa = $db->prepare("INSERT OR REPLACE INTO permission_assignments(
                subject_type,subject_id,role_id,created_at,updated_at
            ) VALUES('reseller',:sid,:role,:created,:updated)");
            $pa->execute([':sid'=>(string)$id, ':role'=>$payload['permission_role_id'], ':created'=>$now, ':updated'=>$now]);

            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if (stripos($e->getMessage(), 'resellers.username') !== false) {
                $existingId = resellerIdByUsername($db, (string)$payload['username']);
                if ($existingId > 0 && (panelIsSuperAdmin($authUser) || panelCanManageResellerId($existingId))) {
                    ro([
                        'ok'=>true,
                        'message'=>'Revenda já havia sido criada. O envio duplicado foi ignorado.',
                        'id'=>$existingId,
                        'sync'=>['synced'=>0,'errors'=>[]],
                    ]);
                }
                throw new InvalidArgumentException('Já existe uma revenda com esse usuário.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        $preSyncErrors = [];
        if ($masterId !== null && $masterId > 0) {
            foreach ($payload['server_ids'] as $serverId) {
                if (!resellerEnsureRemoteOnServer($masterId, (int)$serverId)) {
                    $serverNameSt = $db->prepare('SELECT name FROM servers WHERE id=:id LIMIT 1');
                    $serverNameSt->execute([':id'=>(int)$serverId]);
                    $preSyncErrors[] = (string)($serverNameSt->fetchColumn() ?: ('Servidor #' . (int)$serverId))
                        . ': não foi possível sincronizar a conta master neste servidor.';
                }
            }
        }

        $sync = resellerSyncCreate($id, $payload['server_ids']);
        if ($preSyncErrors) {
            $sync['errors'] = array_values(array_merge($preSyncErrors, (array)($sync['errors'] ?? [])));
        }
        $message = 'Revenda criada com sucesso.';
        if (!empty($sync['errors'])) $message .= ' Alguns servidores retornaram aviso na sincronização.';
        ro(['ok'=>true,'message'=>$message,'id'=>$id,'sync'=>$sync]);
    }

    if ($action === 'update') {
        if (!panelIsSuperAdmin($authUser) && !panelUserCan('resellers.edit', $authUser)) {
            ro(['ok'=>false,'error'=>'Sua hierarquia não tem permissão para editar revendas.'], 403);
        }
        $id = (int)($_POST['id'] ?? 0);
        assertTargetManageable($id, $authUser);

        $st = $db->prepare('SELECT * FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
        $st->execute([':id'=>$id]);
        $old = $st->fetch();
        if (!$old) throw new RuntimeException('Revenda não encontrada.');

        $payload = resellerPayloadFromRequest($_POST, $old);
        validateResellerPayload($db, $payload, $authUser, false, $id, (int)$old['permission_role_id']);
        // Opções independentes não devem poder ser alteradas via POST sem direito.
        if (!panelIsSuperAdmin($authUser)) {
            if (!panelUserCan('resellers.edit_dns', $authUser)) {
                $payload['dns_json'] = (string)($old['dns_json'] ?? '{}');
            }
            if (!panelUserCan('resellers.monthly', $authUser)) {
                foreach (['monthly_enabled','monthly_type','monthly_value','monthly_plan_id',
                          'monthly_extra','monthly_due_date','monthly_due_time','recurrence_days',
                          'reload_credits','min_connections_charge','max_clients'] as $field) {
                    $payload[$field] = $old[$field] ?? $payload[$field];
                }
            }
        }
        $masterId = resolveMasterForWrite($payload, $authUser, $old);
        if ($masterId === $id) throw new InvalidArgumentException('Uma revenda não pode ser master dela mesma.');

        $passEnc = (string)$old['password_enc'];
        if ((string)$payload['password'] !== '') $passEnc = resellerPasswordEncrypt((string)$payload['password']);

        $now = date('Y-m-d H:i:s');
        $up = $db->prepare("UPDATE resellers SET
            username=:username,password_enc=:password,force_password_change=:force,
            permission_role_id=:role,master_reseller_id=:master,monthly_enabled=:me,
            monthly_type=:mt,monthly_value=:mv,monthly_extra=:mx,monthly_plan_id=:mpid,monthly_due_date=:md,
            monthly_due_time=:mh,recurrence_days=:rec,reload_credits=:reload,
            min_connections_charge=:minc,max_clients=:maxc,deactivate_after_days=:deact,
            customer_name=:name,email=:email,telegram=:telegram,whatsapp=:whatsapp,
            dns_json=:dns,updated_at=:updated WHERE id=:id");
        $up->execute([
            ':username'=>$payload['username'], ':password'=>$passEnc, ':force'=>$payload['force_password_change'],
            ':role'=>$payload['permission_role_id'], ':master'=>$masterId, ':me'=>$payload['monthly_enabled'],
            ':mt'=>$payload['monthly_type'], ':mv'=>$payload['monthly_value'], ':mx'=>$payload['monthly_extra'], ':mpid'=>$payload['monthly_plan_id'],
            ':md'=>$payload['monthly_due_date'], ':mh'=>$payload['monthly_due_time'] ?: '23:30',
            ':rec'=>$payload['recurrence_days'], ':reload'=>$payload['reload_credits'],
            ':minc'=>$payload['min_connections_charge'], ':maxc'=>$payload['max_clients'],
            ':deact'=>$payload['deactivate_after_days'], ':name'=>$payload['customer_name'],
            ':email'=>$payload['email'], ':telegram'=>$payload['telegram'], ':whatsapp'=>$payload['whatsapp'],
            ':dns'=>$payload['dns_json'], ':updated'=>$now, ':id'=>$id,
        ]);

        $pa = $db->prepare("INSERT OR REPLACE INTO permission_assignments(
            subject_type,subject_id,role_id,created_at,updated_at
        ) VALUES(
            'reseller',:sid,:role,
            COALESCE((SELECT created_at FROM permission_assignments WHERE subject_type='reseller' AND subject_id=:sid2),:created),
            :updated
        )");
        $pa->execute([':sid'=>(string)$id, ':sid2'=>(string)$id, ':role'=>$payload['permission_role_id'], ':created'=>$now, ':updated'=>$now]);

        /* Mantém clientes e testes vinculados pelo ID mesmo após renomear a revenda. */
        if (strcasecmp((string)$old['username'], (string)$payload['username']) !== 0) {
            $db->prepare('UPDATE clients SET reseller_name=:name,updated_at=:updated WHERE reseller_id=:id')
                ->execute([':name'=>(string)$payload['username'], ':updated'=>$now, ':id'=>$id]);
            $db->prepare('UPDATE generated_tests SET reseller_name=:name WHERE reseller_id=:id')
                ->execute([':name'=>(string)$payload['username'], ':id'=>$id]);
            $db->prepare('UPDATE reseller_servers SET remote_username=:name,updated_at=:updated WHERE reseller_id=:id')
                ->execute([':name'=>(string)$payload['username'], ':updated'=>$now, ':id'=>$id]);
        }

        ro(['ok'=>true,'message'=>'Revenda atualizada com sucesso.']);
    }

    if ($action === 'add_credits') {
        $id = (int)($_POST['id'] ?? 0);
        assertTargetManageable($id, $authUser);
        if (!panelIsSuperAdmin($authUser) && !panelUserHasAnyPermission(['credits.sell','credits.transfer','credits.infinite'], $authUser)) {
            throw new RuntimeException('Você não tem permissão para adicionar créditos.');
        }

        $targetRoleSt = $db->prepare('SELECT permission_role_id FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
        $targetRoleSt->execute([':id'=>$id]);
        $targetRoleId = (int)($targetRoleSt->fetchColumn() ?: 0);
        if (resellerRoleHasInfiniteCredits($targetRoleId)) {
            ro(['ok'=>true,'message'=>'Esta conta possui créditos ilimitados e não precisa receber recarga.','warnings'=>[]]);
        }

        $amount = (float)($_POST['amount'] ?? 0);
        if ($amount <= 0) throw new InvalidArgumentException('Informe uma quantidade de créditos maior que zero.');

        $db->beginTransaction();
        debitCreatorCredits($db, $authUser, $amount);
        $now = date('Y-m-d H:i:s');
        $up = $db->prepare('UPDATE resellers SET credits=credits+:amount,last_reload_at=:now,updated_at=:now2 WHERE id=:id');
        $up->execute([':amount'=>$amount, ':now'=>$now, ':now2'=>$now, ':id'=>$id]);
        if (!$up->rowCount()) throw new RuntimeException('Revenda não encontrada.');
        $lg = $db->prepare('INSERT INTO reseller_credit_logs(reseller_id,amount,reference,notes,created_at) VALUES(:id,:amount,:ref,:notes,:created)');
        $lg->execute([
            ':id'=>$id, ':amount'=>$amount, ':ref'=>trim((string)($_POST['reference'] ?? '')),
            ':notes'=>trim((string)($_POST['notes'] ?? '')), ':created'=>$now,
        ]);
        $db->commit();

        $maps = $db->prepare("SELECT rs.remote_user_id,s.* FROM reseller_servers rs
            INNER JOIN servers s ON s.id=rs.server_id
            WHERE rs.reseller_id=:id AND rs.sync_status='synced'");
        $maps->execute([':id'=>$id]);
        $warn = [];
        foreach ($maps->fetchAll() ?: [] as $m) {
            try {
                resellerRemoteRequest($m, 'adjust_credits', ['id'=>(string)$m['remote_user_id'],'amount'=>$amount,'credits'=>$amount]);
            } catch (Throwable $e) {
                $warn[] = (string)$m['name'];
            }
        }
        ro(['ok'=>true,'message'=>'Créditos adicionados com sucesso.','warnings'=>$warn]);
    }

    if ($action === 'impersonate') {
        $id = (int)($_POST['id'] ?? 0);
        assertTargetManageable($id, $authUser);
        if (!panelIsSuperAdmin($authUser) && !panelUserCan('resellers.impersonate', $authUser)) {
            throw new RuntimeException('Você não tem permissão para entrar como outra revenda.');
        }

        $st = $db->prepare("SELECT r.*,pr.name AS role_name FROM resellers r
            LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id
            WHERE r.id=:id AND r.status='active' LIMIT 1");
        $st->execute([':id'=>$id]);
        $target = $st->fetch();
        if (!$target) throw new RuntimeException('Revenda não encontrada ou desativada.');

        $_SESSION['panel_impersonator'] = $_SESSION['panel_auth'] ?? null;
        panelCreateLoginSession([
            'account_type'=>'reseller',
            'account_id'=>(int)$target['id'],
            'username'=>(string)$target['username'],
            'display_name'=>(string)($target['customer_name'] ?: $target['username']),
            'role_id'=>(int)$target['permission_role_id'],
            'role_name'=>(string)($target['role_name'] ?: 'Revenda'),
            'credits'=>(float)$target['credits'],
            'master_reseller_id'=>$target['master_reseller_id'] !== null ? (int)$target['master_reseller_id'] : null,
            'force_password_change'=>(int)$target['force_password_change'],
        ]);
        ro(['ok'=>true,'message'=>'Login alterado para a revenda selecionada.']);
    }

    if (in_array($action, ['toggle','delete'], true)) {
        $id = (int)($_POST['id'] ?? 0);
        assertTargetManageable($id, $authUser);

        if ($action === 'delete' && !panelIsSuperAdmin($authUser) && !panelUserCan('resellers.delete', $authUser)) {
            throw new RuntimeException('Você não tem permissão para excluir revendas.');
        }

        $st = $db->prepare('SELECT * FROM resellers WHERE id=:id AND tenant_id=:tenant_id');
        $st->execute([':id'=>$id]);
        $r = $st->fetch();
        if (!$r) throw new RuntimeException('Revenda não encontrada.');

        if ($action === 'toggle') {
            $new = (string)$r['status'] === 'active' ? 'blocked' : 'active';
            $requiredPermission = $new === 'blocked' ? 'resellers.block' : 'resellers.unblock';
            if (!panelIsSuperAdmin($authUser) && !panelUserCan($requiredPermission, $authUser)) {
                ro(['ok'=>false,'error'=>'Ação não autorizada para sua hierarquia.'], 403);
            }
            $blocking = $new === 'blocked';

            $db->prepare('UPDATE resellers SET status=:s,updated_at=:u WHERE id=:id')->execute([
                ':s'=>$new, ':u'=>date('Y-m-d H:i:s'), ':id'=>$id
            ]);

            /*
             * O status próprio é alterado apenas na revenda selecionada.
             * Os descendentes mantêm seus status individuais, porém ficam
             * efetivamente bloqueados enquanto existir um superior bloqueado.
             * Isso permite restaurar a árvore sem liberar contas que já
             * estavam bloqueadas manualmente antes.
             */
            @ignore_user_abort(true);
            @set_time_limit(0);
            $cascade = resellerCascadeRemoteAccess($id, $blocking);

            $errorCount = count((array)($cascade['errors'] ?? []));
            if ($blocking) {
                $message = 'Painel bloqueado. A árvore inteira ficou sem acesso: '
                    . (int)($cascade['resellers'] ?? 0) . ' revenda(s) e '
                    . (int)($cascade['clients'] ?? 0) . ' cliente(s).';
            } else {
                if (resellerEffectiveAccessBlocked($id)) {
                    $message = 'Esta revenda foi liberada individualmente, mas continua bloqueada porque existe um nível superior desativado.';
                } else {
                    $message = 'Painel liberado. Revendas e clientes ativos da árvore foram restaurados, respeitando bloqueios individuais.';
                }
            }
            if ($errorCount > 0) {
                $message .= ' ' . $errorCount . ' sincronização(ões) com servidor retornaram aviso.';
            }

            ro([
                'ok'=>true,
                'message'=>$message,
                'status'=>$new,
                'cascade'=>$cascade,
            ]);
        }

        $remoteAction = 'delete_user';
        $maps = $db->prepare('SELECT rs.remote_user_id,s.* FROM reseller_servers rs INNER JOIN servers s ON s.id=rs.server_id WHERE rs.reseller_id=:id');
        $maps->execute([':id'=>$id]);
        foreach ($maps->fetchAll() ?: [] as $m) {
            try { resellerRemoteRequest($m, $remoteAction, ['id'=>(string)$m['remote_user_id']]); } catch (Throwable $e) {}
        }

        try {
            $roleSt=$db->prepare('SELECT name FROM permission_roles WHERE id=:id LIMIT 1');
            $roleSt->execute([':id'=>(int)($r['permission_role_id']??0)]);
            $r['role_name']=(string)($roleSt->fetchColumn()?:'');
            panelLogResellerDeletion($r,$authUser);
        } catch (Throwable $ignored) {}

        $db->prepare('DELETE FROM resellers WHERE id=:id AND tenant_id=:tenant_id')->execute([':id'=>$id]);
        ro(['ok'=>true,'message'=>'Revenda excluída com sucesso.']);
    }

    ro(['ok'=>false,'error'=>'Ação inválida.'], 400);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) $db->rollBack();
    ro(['ok'=>false,'error'=>$e->getMessage()], $e instanceof InvalidArgumentException ? 422 : 400);
}
