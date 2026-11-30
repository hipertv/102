<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/permissions.php';

panelStartSession();
$user = panelRequireLogin(true);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function favOut(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    favOut(['ok'=>false,'error'=>'Método inválido.'], 405);
}

if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    favOut(['ok'=>false,'error'=>'Sessão expirada. Atualize a página.'], 419);
}

$key = trim((string)($_POST['menu_key'] ?? ''));
$favorite = (int)($_POST['favorite'] ?? 0) === 1;

try {
    panelSetMenuFavorite($key, $favorite, $user);
    favOut([
        'ok'=>true,
        'favorite'=>$favorite,
        'favorites'=>panelMenuFavoriteKeys($user),
    ]);
} catch (Throwable $e) {
    favOut(['ok'=>false,'error'=>$e->getMessage()], 422);
}
