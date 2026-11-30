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
    $action=(string)($_POST['action']??'');
    if ($action!=='terminate') throw new RuntimeException('Ação inválida.');
    $ok=panelTerminateAccountSession((string)($_POST['session_hash']??''),$user);
    echo json_encode(['ok'=>true,'message'=>$ok?'Sessão encerrada com sucesso.':'A sessão já estava encerrada.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
} catch(Throwable $e){ if(http_response_code()===200) http_response_code($e instanceof InvalidArgumentException?422:400); echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); }
