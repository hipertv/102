<?php
declare(strict_types=1);

/** Estado de acesso do aluguel; nenhuma ação sobre clientes, créditos ou integrações. */
require_once __DIR__ . '/ws_saas_schema.php';
require_once __DIR__ . '/ws_upgrade.php';

function wsSaasAccessState(?array $tenant = null, ?int $now = null): array
{
    $now ??= time();
    if ($tenant === null) {
        $tenant = function_exists('whiteLabelTenantByHost') ? whiteLabelTenantByHost() : null;
        // Workers mantêm o host resolvido em cache; o estado administrativo
        // precisa ser lido novamente entre as tarefas do mesmo processo.
        if ((int)($tenant['id'] ?? 0) > 0) {
            $q = panelDb()->prepare('SELECT * FROM white_label_tenants WHERE id=?');
            $q->execute([(int)$tenant['id']]);
            $tenant = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }
    $id = (int)($tenant['id'] ?? 0);
    if ($id <= 0) {
        $master = function_exists('whiteLabelCurrentTenantId') && whiteLabelCurrentTenantId() === 0;
        return ['tenant_id'=>0,'allowed'=>$master,'reason'=>$master?'active':'unknown',
            'message'=>$master?'':'Painel não encontrado.','expires_at'=>null,'is_trial'=>false,'automatic'=>false];
    }
    $sub = wsSaasSubscription($id);
    if (!$sub) throw new RuntimeException('Assinatura não encontrada.');
    $expires = wsSaasCanonicalExpiry($sub['expires_at']);
    $trialQ = panelDb()->prepare('SELECT status FROM saas_trials WHERE tenant_id=? ORDER BY id DESC LIMIT 1');
    $trialQ->execute([$id]);
    $trial = (int)$sub['plan_id'] === 0 && (string)$trialQ->fetchColumn() === 'active';
    $st = panelDb()->prepare("SELECT action FROM saas_logs WHERE tenant_id=? AND action IN ('renew_30','subscription_paid','tenant_created') ORDER BY id DESC LIMIT 1");
    $st->execute([$id]);
    if ((string)$st->fetchColumn() === 'renew_30') $trial = false;
    if (!$trial && $expires !== null) $expires = wsSaasEndOfDay($expires);
    $status = (string)($tenant['status'] ?? '');
    $automatic = $status === 'blocked' && wsUpgradeAutoSuspended($id);
    $expired = $expires !== null && $expires <= $now;
    $reason = $status !== 'active' ? ($automatic && $expired ? 'expired' : 'blocked') : ($expires === null ? 'unconfigured' : ($expired ? 'expired' : 'active'));
    $message = $reason === 'expired'
        ? ($trial ? 'O teste gratuito deste painel terminou. O responsável pode entrar para renovar a assinatura.' : 'A assinatura deste painel venceu. O responsável pode entrar para regularizar a renovação.')
        : ($reason === 'blocked' ? 'Este painel foi suspenso pela administração. Entre em contato com o responsável pelo aluguel.' : ($reason === 'unconfigured' ? 'Este painel está sem um período de acesso cadastrado. O responsável deve regularizar a assinatura com a administração.' : ''));
    return ['tenant_id'=>$id,'allowed'=>$reason==='active','reason'=>$reason,'message'=>$message,
        'expires_at'=>$expires,'is_trial'=>$trial,'automatic'=>$automatic];
}

function wsSaasLoginTarget(array $user): string
{
    $state = wsSaasAccessState();
    if ($state['allowed']) return 'dashboard.php';
    return (string)($user['account_type'] ?? '') === 'super_admin' ? 'renovar-assinatura.php' : 'painel-suspenso.php';
}

function wsSaasOperationalAllowed(): bool
{
    if (whiteLabelCurrentTenantId() === 0) return true;
    return wsSaasAccessState()['allowed'];
}

function wsSaasSessionGeneration(int $tenantId): int
{
    if ($tenantId <= 0) return 0;
    panelEnsureSettingsSchema();
    $q = panelDb()->prepare('SELECT setting_value FROM panel_settings WHERE setting_key=?');
    $q->execute(['__tenant.' . $tenantId . '.security.saas_session_generation']);
    return max(0, (int)$q->fetchColumn());
}

/** Só chamado pela ação validada do Master/worker; a transação pertence ao chamador. */
function wsSaasRevokeTenantSessions(int $tenantId): void
{
    if ($tenantId <= 0 || whiteLabelCurrentTenantId() !== 0) throw new RuntimeException('Contexto Master obrigatório.');
    $db = panelDb();
    $key = '__tenant.' . $tenantId . '.security.saas_session_generation';
    $db->prepare("INSERT INTO panel_settings(setting_key,setting_value,updated_at) VALUES(?,'1',datetime('now'))
        ON CONFLICT(setting_key) DO UPDATE SET setting_value=CAST(CAST(setting_value AS INTEGER)+1 AS TEXT),updated_at=excluded.updated_at")->execute([$key]);
    $exists = $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='panel_login_sessions'")->fetchColumn();
    if (!$exists) return;
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='panel_accounts'")->fetchColumn()) {
        $db->prepare("DELETE FROM panel_login_sessions WHERE account_type='super_admin' AND account_id IN (SELECT id FROM panel_accounts WHERE tenant_id=?)")->execute([$tenantId]);
    }
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='resellers'")->fetchColumn()) return;
    // O PDO principal limita resellers ao host atual. Leitura global apenas dos IDs
    // deste tenant, após autorização Master, sem burlar seu isolamento operacional.
    $lookup = new PDO('sqlite:' . PANEL_DB_FILE, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $q = $lookup->prepare('SELECT id FROM resellers WHERE tenant_id=?');
    $q->execute([$tenantId]);
    foreach (array_chunk(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), 100) as $ids) {
        if (!$ids) continue;
        $db->prepare("DELETE FROM panel_login_sessions WHERE account_type='reseller' AND account_id IN (" . implode(',', array_fill(0,count($ids),'?')) . ')')->execute($ids);
    }
}

/** Ativar não compra tempo: vencidos exigem a ação explícita Renovar 30 dias. */
function wsSaasAdminTenantAction(int $tenantId, string $action): void
{
    if (whiteLabelCurrentTenantId() !== 0 || $tenantId <= 0 || !in_array($action,['block','activate','renew_30'],true)) {
        throw new InvalidArgumentException('Ação de painel inválida.');
    }
    wsSaasSchema(); panelEnsureSettingsSchema();
    $db = panelDb();
    $q = $db->prepare('SELECT * FROM white_label_tenants WHERE id=?'); $q->execute([$tenantId]);
    $tenant = $q->fetch(PDO::FETCH_ASSOC);
    if (!$tenant) throw new InvalidArgumentException('Painel não encontrado.');
    wsSaasSubscription($tenantId); // Preparação fora da transação (schema/lazy legado).
    $db->beginTransaction();
    try {
        $q->execute([$tenantId]); $tenant = $q->fetch(PDO::FETCH_ASSOC);
        if (!$tenant) throw new InvalidArgumentException('Painel não encontrado.');
        $state = wsSaasAccessState($tenant);
        if ($action === 'activate' && ($state['expires_at'] === null || $state['expires_at'] <= time())) {
            throw new InvalidArgumentException('O painel está vencido ou sem prazo cadastrado. Use Renovar 30 dias para liberar um novo período.');
        }
        $details = '';
        if ($action === 'renew_30') {
            $expires = wsSaasEndOfDay(max(time(), (int)($state['expires_at'] ?? 0)) + 30 * 86400);
            $db->prepare('UPDATE ws_saas_subscriptions SET expires_at=?,updated_at=? WHERE tenant_id=?')->execute([$expires,time(),$tenantId]);
            $date = (new DateTimeImmutable('@'.$expires))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:s');
            $db->prepare("UPDATE saas_trials SET expires_at=?,status='converted' WHERE id=(SELECT id FROM saas_trials WHERE tenant_id=? ORDER BY id DESC LIMIT 1)")->execute([$date,$tenantId]);
            $details = 'Renovado por 30 dias até ' . $date;
        } elseif ($action === 'block') {
            wsSaasRevokeTenantSessions($tenantId);
            $details = 'Painel suspenso pelo administrador; sessões anteriores revogadas.';
        } else {
            $details = 'Painel reativado pelo administrador; prazo existente preservado.';
        }
        $status = $action === 'block' ? 'blocked' : 'active';
        $db->prepare('UPDATE white_label_tenants SET status=? WHERE id=?')->execute([$status,$tenantId]);
        $logAction = ['block'=>'blocked','activate'=>'activated','renew_30'=>'renew_30'][$action];
        $db->prepare("INSERT INTO saas_logs(tenant_id,action,details,created_at) VALUES(?,?,?,datetime('now'))")->execute([$tenantId,$logAction,$details]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** O vencimento operacional não depende do WhatsApp nem do envio de avisos. */
function wsSaasSuspendExpired(): int
{
    if (whiteLabelCurrentTenantId() !== 0) throw new RuntimeException('Contexto Master obrigatório.');
    wsSaasSchema(); panelEnsureSettingsSchema();
    $db = panelDb(); $count = 0;
    foreach ($db->query("SELECT * FROM white_label_tenants WHERE status='active'")->fetchAll(PDO::FETCH_ASSOC) as $tenant) {
        wsSaasSubscription((int)$tenant['id']);
        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT * FROM white_label_tenants WHERE id=?'); $q->execute([(int)$tenant['id']]);
            $current = $q->fetch(PDO::FETCH_ASSOC);
            if ($current && $current['status']==='active' && wsSaasAccessState($current)['reason']==='expired') {
                $db->prepare("UPDATE white_label_tenants SET status='blocked' WHERE id=? AND status='active'")->execute([(int)$tenant['id']]);
                wsSaasRevokeTenantSessions((int)$tenant['id']);
                $db->prepare("INSERT INTO saas_logs(tenant_id,action,details,created_at) VALUES(?,'billing_suspended',?,datetime('now'))")->execute([(int)$tenant['id'],'Prazo de aluguel ou teste encerrado; acesso suspenso independentemente dos avisos.']);
                $state = wsSaasAccessState($current);
                $sub = wsSaasSubscription((int)$tenant['id']);
                $db->prepare('INSERT OR IGNORE INTO ws_saas_notices(tenant_id,cycle,kind,created_at) VALUES(?,?,?,?)')
                    ->execute([(int)$tenant['id'],(string)$sub['expires_at'],$state['is_trial']?'trial_end':'suspended',time()]);
                $count++;
            }
            $db->commit();
        } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
    }
    return $count;
}

function wsSaasJsonRequest(): bool
{
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? $_SERVER['SCRIPT_FILENAME'] ?? ''));
    return (bool)preg_match('~(?:_api|-api)\.php$~i',$script)
        || in_array($script,['auth_state.php','csrf_token.php','automatic_test_public.php','verificar-whatsapp.php'],true)
        || stripos((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')!==false
        || stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')!==false
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))==='xmlhttprequest';
}

function wsSaasDenyRequest(int $status, array $state): never
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    if (wsSaasJsonRequest()) {
        if (basename((string)($_SERVER['SCRIPT_NAME']??'')) === 'automatic_test_public.php') {
            header('Access-Control-Allow-Origin: *');
            header('Access-Control-Allow-Methods: POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Accept, User-Agent');
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok'=>false,'success'=>false,'error'=>$state['message'],
            'code'=>$status===404?'TENANT_NOT_FOUND':($status===503?'SAAS_ACCESS_UNAVAILABLE':'SAAS_SUSPENDED'),
            'tenant_status'=>$state['reason'],'subscription_expired'=>$state['reason']==='expired',
            'redirect'=>'/painel-suspenso.php'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    } elseif ($status === 423) {
        $user = panelCurrentUser(false);
        header('Location: /' . ($user && $user['account_type']==='super_admin' ? 'renovar-assinatura.php' : 'painel-suspenso.php'),true,302);
    } else {
        http_response_code($status);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $state['message'];
    }
    exit;
}

function wsSaasGuardRequest(): void
{
    $id = whiteLabelCurrentTenantId();
    if ($id === 0) return;
    if ($id < 0) wsSaasDenyRequest(404,['reason'=>'unknown','message'=>'Painel não encontrado.']);
    if (PHP_SAPI === 'cli') return;
    try {$state=wsSaasAccessState();}
    catch (Throwable $e) {
        error_log('WEBSTREAM SaaS access: ' . get_class($e));
        wsSaasDenyRequest(503,['reason'=>'unavailable','message'=>'Não foi possível validar o acesso ao painel. Tente novamente.']);
    }
    if ($state['allowed']) return;
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    // Estas telas mantêm suas próprias autenticações e verificações de proprietário.
    if (in_array($script,['login.php','logout.php','renovar-assinatura.php','painel-suspenso.php','indicacoes-painel.php'],true)) return;
    wsSaasDenyRequest(423,$state);
}
