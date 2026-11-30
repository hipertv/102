<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/account.php';
panelStartSession();
$user = panelRequireLogin(true);
header('Content-Type: application/json; charset=UTF-8');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Método inválido.');
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) { http_response_code(419); throw new RuntimeException('Sessão expirada.'); }
    $data = $_POST;
    foreach (['show_telegram_resellers','show_telegram_clients','show_whatsapp_resellers','show_whatsapp_clients','master_can_renew_memberships','master_can_view_personal','show_earnings_dashboard','remember_filters'] as $key) {
        $data[$key] = ((string)($data[$key] ?? '0') === '1') ? 1 : 0;
    }
    $profile = panelSaveAccountProfile($data, $user);
    echo json_encode(['ok'=>true,'message'=>'Perfil atualizado com sucesso.','profile'=>$profile],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    if (http_response_code()===200) http_response_code($e instanceof InvalidArgumentException?422:400);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
}
