<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/ws_otp.php';
require_once __DIR__ . '/includes/ws_signup_telegram.php';
require_once __DIR__ . '/includes/ws_signup_flow.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || whiteLabelCurrentTenantId() !== 0) {
    http_response_code(404);
    echo '{"ok":false}';
    exit;
}
if (!panelCheckCsrf((string)($_POST['_csrf'] ?? ''))) {
    http_response_code(419);
    echo json_encode(['ok'=>false,'message'=>'Sessão expirada.']);
    exit;
}
// A API anterior enviava OTP com apenas um telefone. Agora só é possível
// reenviar para o número previamente validado no cadastro completo.
$pending = wsSignupPending();
if (!$pending) {
    http_response_code(409);
    echo json_encode(['ok'=>false,'message'=>'Preencha todos os dados e clique em Criar minha conta antes de solicitar o código.'], JSON_UNESCAPED_UNICODE);
    exit;
}
try {
    if (($pending['verification_channel'] ?? 'whatsapp') === 'telegram') {
        wsSignupTelegramResend((string)($pending['telegram_link_token'] ?? ''));
        $message = 'Novo código enviado ao Telegram vinculado.';
    } else {
        wsUpgradeSendOtp((string)$pending['whatsapp'], (string)$pending['ip']);
        $message = 'Novo código enviado ao WhatsApp cadastrado.';
    }
    echo json_encode(['ok'=>true,'message'=>$message], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(422);
    $known = $e instanceof InvalidArgumentException || $e->getMessage() === 'Limite de solicitações atingido. Tente novamente mais tarde.';
    echo json_encode(['ok'=>false,'message'=>$known ? $e->getMessage() : 'Não foi possível enviar o código. Confira a conexão do WhatsApp.'], JSON_UNESCAPED_UNICODE);
}
