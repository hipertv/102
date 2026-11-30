<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/automatic_tests.php';

panelStartSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function autoInternalOut(array $data, int $status=200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $authUser = panelRequireLogin(true);
    if (!panelIsSuperAdmin($authUser) && !panelUserCan('chatbot.auto_test', $authUser)) {
        autoInternalOut(['ok'=>false,'error'=>'Sem permissão para Teste Automático.'],403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') autoInternalOut(['ok'=>false,'error'=>'Método inválido.'],405);
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) autoInternalOut(['ok'=>false,'error'=>'Sessão expirada.'],419);

    $action = (string)($_POST['action'] ?? '');
    if ($action !== 'regenerate') autoInternalOut(['ok'=>false,'error'=>'Ação inválida.'],400);

    $planId = (int)($_POST['plan_id'] ?? 0);
    $eligible = automaticTestEligiblePlans($authUser);
    $allowed = false;
    foreach ($eligible as $plan) {
        if ((int)$plan['id'] === $planId) { $allowed = true; break; }
    }
    if (!$allowed) autoInternalOut(['ok'=>false,'error'=>'Este plano não está disponível para sua conta.'],403);

    $link = automaticTestRegenerateLink(automaticTestOwnerId($authUser), $planId);
    autoInternalOut(['ok'=>true,'url'=>$link['url'],'message'=>'Nova URL gerada. A URL anterior foi invalidada.']);
} catch (Throwable $e) {
    autoInternalOut(['ok'=>false,'error'=>$e->getMessage()],400);
}
