<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/credit_packages.php';

panelStartSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function buyCreditJson(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $user = panelRequireLogin();
    if (panelIsSuperAdmin($user) || panelUserCan('credits.infinite', $user)) {
        throw new RuntimeException('Sua conta possui créditos ilimitados e não precisa comprar pacotes.');
    }
    if (!panelUserCan('credits.buy', $user)) {
        buyCreditJson(['ok' => false, 'error' => 'Você não tem permissão para comprar créditos.'], 403);
    }
    if ((string)($user['account_type'] ?? '') !== 'reseller' || (int)($user['account_id'] ?? 0) <= 0) {
        throw new RuntimeException('Esta conta não pode criar pedidos de crédito.');
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        buyCreditJson(['ok' => false, 'error' => 'Método inválido.'], 405);
    }
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        buyCreditJson(['ok' => false, 'error' => 'Sessão expirada. Atualize a página.'], 419);
    }

    $action = trim((string)($_POST['action'] ?? ''));
    if ($action !== 'create_order') {
        buyCreditJson(['ok' => false, 'error' => 'Ação inválida.'], 400);
    }

    $packageId = (int)($_POST['package_id'] ?? 0);
    $order = panelCreateCreditPurchaseOrder((int)$user['account_id'], $packageId);

    buyCreditJson([
        'ok' => true,
        'message' => 'Pedido #' . $order['id'] . ' criado com sucesso.',
        'order' => $order,
        'payment_ready' => false,
    ]);
} catch (Throwable $e) {
    buyCreditJson(['ok' => false, 'error' => $e->getMessage()], 400);
}
