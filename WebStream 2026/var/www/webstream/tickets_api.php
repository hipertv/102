<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/support.php';
panelStartSession();
$user = panelRequireLogin(true);
if (!panelSettingBool('general.tickets_enabled', true)) { http_response_code(403); header('Content-Type: application/json; charset=UTF-8'); echo json_encode(['ok'=>false,'error'=>'Os Tickets de Suporte estão desativados.'],JSON_UNESCAPED_UNICODE); exit; }
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function supportOut(array $data, int $status=200): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); exit; }

try {
    $action = (string)($_REQUEST['action'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) supportOut(['ok'=>false,'error'=>'Sessão expirada.'],419);

    if ($action === 'send') {
        if (panelIsSuperAdmin($user)) {
            $threadId = (int)($_POST['thread_id'] ?? 0);
        } else {
            $thread = panelSupportThreadForReseller((int)$user['account_id'], true);
            $threadId = (int)($thread['id'] ?? 0);
        }
        panelSupportSendMessage($threadId, (string)($_POST['body'] ?? ''), $user);
        supportOut(['ok'=>true,'message'=>'Mensagem enviada.','unread'=>panelSupportUnreadCount($user)]);
    }
    if ($action === 'status') {
        if (!panelIsSuperAdmin($user)) throw new RuntimeException('Acesso restrito.');
        panelSupportAdminSetStatus((int)($_POST['thread_id'] ?? 0), (string)($_POST['status'] ?? ''));
        supportOut(['ok'=>true,'message'=>'Atendimento atualizado.']);
    }
    if ($action === 'delete_all') {
        panelSupportDeleteAll();
        supportOut(['ok'=>true,'message'=>'Todos os tickets foram excluídos.']);
    }
    if ($action === 'unread') {
        supportOut(['ok'=>true,'count'=>panelSupportUnreadCount($user)]);
    }
    supportOut(['ok'=>false,'error'=>'Ação inválida.'],400);
} catch (Throwable $e) {
    supportOut(['ok'=>false,'error'=>$e->getMessage()], $e instanceof InvalidArgumentException ? 422 : 400);
}
