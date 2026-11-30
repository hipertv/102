<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/referrals.php';

panelStartSession();
$authUser = panelRequireLogin(true);
panelEnsureReferralSchema();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function referralJson(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new RuntimeException('Método inválido.');
    }
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        referralJson(['ok' => false, 'error' => 'Sessão expirada. Atualize a página.'], 419);
    }

    $action = trim((string)($_POST['action'] ?? ''));
    $db = panelDb();

    if ($action === 'dismiss_welcome') {
        if (panelIsSuperAdmin($authUser) || (string)$authUser['account_type'] !== 'reseller') {
            throw new RuntimeException('Nenhuma mensagem pendente.');
        }
        panelReferralDismissWelcome((int)$authUser['account_id'], (string)($_POST['dismiss_action'] ?? 'delete'));
        referralJson(['ok' => true]);
    }

    if (!panelReferralCanUse($authUser)) {
        throw new RuntimeException('Você não tem permissão para usar Link de Indicação.');
    }

    $settings = panelReferralEnsureSettings($authUser);
    $type = (string)$authUser['account_type'];
    $id = (int)$authUser['account_id'];

    if ($action === 'save_message') {
        $message = trim((string)($_POST['welcome_message'] ?? ''));
        if ($message === '') {
            $message = panelReferralDefaultMessage();
        }
        if (function_exists('mb_strlen')) {
            if (mb_strlen($message, 'UTF-8') > 8000) throw new InvalidArgumentException('A mensagem pode ter no máximo 8000 caracteres.');
        } elseif (strlen($message) > 16000) {
            throw new InvalidArgumentException('A mensagem está muito grande.');
        }

        $st = $db->prepare("UPDATE reseller_referral_settings
            SET welcome_message=:message,updated_at=:updated
            WHERE account_type=:type AND account_id=:id");
        $st->execute([
            ':message' => $message,
            ':updated' => date('Y-m-d H:i:s'),
            ':type' => $type,
            ':id' => $id,
        ]);
        referralJson(['ok' => true, 'message' => 'Mensagem salva com sucesso.']);
    }

    if ($action === 'save_settings') {
        $roleId = (int)($_POST['default_role_id'] ?? 0);
        if ($roleId <= 0 || !panelReferralOwnerCanCreateRole($authUser, $roleId)) {
            throw new InvalidArgumentException('Selecione uma permissão que você esteja autorizado a criar.');
        }

        $monthlyType = trim((string)($_POST['monthly_type'] ?? 'none'));
        if (!in_array($monthlyType, ['none','connection','fixed','plan'], true)) $monthlyType = 'none';
        // Quem possui resellers.referral_link pode configurar as regras do próprio link.

        $monthlyValue = max(0.0, (float)($_POST['monthly_value'] ?? 0));
        if ($monthlyType !== 'none' && $monthlyValue < 0) {
            throw new InvalidArgumentException('Informe um valor válido para o mensalista.');
        }

        $initialCredits = max(0.0, min(100000.0, (float)($_POST['initial_credits'] ?? 0)));
        if (resellerRoleHasInfiniteCredits($roleId)) $initialCredits = 0.0;

        $renewalDay = max(0, min(28, (int)($_POST['renewal_day'] ?? 0)));
        $recurrenceDays = max(1, min(3650, (int)($_POST['recurrence_days'] ?? 30)));
        $reloadCredits = max(0, min(100000, (int)($_POST['reload_credits'] ?? 0)));
        $reloadMode = (string)($_POST['reload_mode'] ?? 'difference');
        if (!in_array($reloadMode, ['difference','add'], true)) $reloadMode = 'difference';
        $minConnections = max(0, min(1000000, (int)($_POST['min_connections_charge'] ?? 0)));
        $maxClients = max(0, min(100000000, (int)($_POST['max_clients'] ?? 0)));

        $st = $db->prepare("UPDATE reseller_referral_settings SET
            default_role_id=:role,
            initial_credits=:initial,
            monthly_type=:monthly_type,
            monthly_value=:monthly_value,
            renewal_day=:renewal_day,
            recurrence_days=:recurrence,
            reload_credits=:reload,
            reload_mode=:reload_mode,
            min_connections_charge=:min_connections,
            max_clients=:max_clients,
            updated_at=:updated
            WHERE account_type=:type AND account_id=:id");
        $st->execute([
            ':role' => $roleId,
            ':initial' => $initialCredits,
            ':monthly_type' => $monthlyType,
            ':monthly_value' => $monthlyValue,
            ':renewal_day' => $renewalDay,
            ':recurrence' => $recurrenceDays,
            ':reload' => $reloadCredits,
            ':reload_mode' => $reloadMode,
            ':min_connections' => $minConnections,
            ':max_clients' => $maxClients,
            ':updated' => date('Y-m-d H:i:s'),
            ':type' => $type,
            ':id' => $id,
        ]);

        $fresh = panelReferralEnsureSettings($authUser);
        referralJson([
            'ok' => true,
            'message' => 'Configuração salva com sucesso.',
            'url' => panelReferralPublicUrl($fresh),
        ]);
    }

    throw new RuntimeException('Ação inválida.');
} catch (Throwable $e) {
    referralJson([
        'ok' => false,
        'error' => $e->getMessage(),
    ], $e instanceof InvalidArgumentException ? 422 : 400);
}
