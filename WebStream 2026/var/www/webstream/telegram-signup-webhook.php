<?php
declare(strict_types=1);
/** Endpoint do bot configurado: /telegram-signup-webhook.php */
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/ws_signup_telegram.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$cfg = wsSignupTelegramConfig();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$cfg || whiteLabelCurrentTenantId() !== 0) {
    http_response_code(404);
    exit('{"ok":false}');
}
$received = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if ($received === '' || !hash_equals($cfg['secret'], $received)) {
    http_response_code(403);
    exit('{"ok":false}');
}
$input = file_get_contents('php://input', false, null, 0, 16384);
$update = is_string($input) ? json_decode($input, true) : null;
if (!is_array($update)) {
    http_response_code(400);
    exit('{"ok":false}');
}
$message = $update['message'] ?? null;
if (is_array($message) && ($message['chat']['type'] ?? '') === 'private') {
    $text = (string)($message['text'] ?? '');
    $chat = (string)($message['chat']['id'] ?? '');
    // @botname no /start é tolerado em respostas privadas.
    if (preg_match('/^\/start(?:@[a-zA-Z0-9_]+)?\s+([0-9a-f]{32})\s*$/D', $text, $matches)
        && preg_match('/^[1-9][0-9]{1,19}$/D', $chat)) {
        $username = (string)($message['from']['username'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_]{5,32}$/D', $username)) $username = '';
        try {
            wsSignupTelegramHandleStart($matches[1], $chat, $username);
        } catch (Throwable $e) {
            // Não expor chat, código, configuração ou chave do bot nos logs.
            error_log('[WebStream telegram signup] Não foi possível concluir o vínculo ou envio.');
        }
    }
}
echo '{"ok":true}';
