<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/automatic_tests.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, User-Agent');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function automaticPublicOut(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function automaticPublicInput(): array
{
    $raw = file_get_contents('php://input');
    $payload = [];

    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }

    if (!$payload && !empty($_POST)) {
        $payload = $_POST;
    }

    return is_array($payload) ? $payload : [];
}

function automaticPublicPhone(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';

    $plus = str_starts_with($value, '+') ? '+' : '';
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    return $plus . $digits;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        automaticPublicOut([
            'success' => false,
            'ok' => false,
            'error' => 'Use POST com JSON para gerar o teste.',
            'requiredPayload' => [
                'appName' => 'com.whatsapp',
                'messageDateTime' => time(),
                'devicePhone' => '0000000000',
                'deviceName' => 'Web',
                'senderName' => 'Nome do cliente',
                'senderMessage' => 'GERAR TESTE',
                'senderPhone' => '5511999999999',
                'userAgent' => 'BotBot.Chat',
            ],
        ], 405);
    }

    $token = trim((string)($_GET['token'] ?? ''));
    $link = automaticTestLinkByToken($token);
    if (!$link) {
        automaticPublicOut([
            'success' => false,
            'ok' => false,
            'error' => 'Link de Teste Automático inválido ou desativado.',
        ], 404);
    }

    $data = automaticPublicInput();

    // Compatível com o payload do BotBot e com aliases simples.
    $senderName = trim((string)($data['senderName'] ?? $data['nome'] ?? $data['name'] ?? ''));
    $senderPhone = automaticPublicPhone((string)($data['senderPhone'] ?? $data['whatsapp'] ?? $data['phone'] ?? ''));
    $senderMessage = trim((string)($data['senderMessage'] ?? $data['message'] ?? 'GERAR TESTE'));

    if ($senderName === '' || $senderPhone === '') {
        automaticPublicOut([
            'success' => false,
            'ok' => false,
            'error' => 'Nome ou WhatsApp não informado.',
            'expectedFields' => ['senderName', 'senderPhone'],
        ], 422);
    }

    $context = [
        'appName' => trim((string)($data['appName'] ?? 'com.whatsapp')),
        'messageDateTime' => (int)($data['messageDateTime'] ?? time()),
        'devicePhone' => trim((string)($data['devicePhone'] ?? '')),
        'deviceName' => trim((string)($data['deviceName'] ?? '')),
        'senderName' => $senderName,
        'senderMessage' => $senderMessage,
        'senderPhone' => $senderPhone,
        'userAgent' => trim((string)($data['userAgent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''))),
    ];

    $test = automaticTestCreate($link, $context);

    // Resposta no formato esperado pelo app informado pelo usuário.
    automaticPublicOut([
        'success' => true,
        'ok' => true,
        'message' => 'Teste criado com sucesso.',
        'username' => $test['username'],
        'password' => $test['password'],
        'payUrl' => $test['payUrl'] ?? '',
        'server' => $test['server'],
        'plan' => $test['plan'],
        'expiresAt' => $test['expires_at'],
        'connections' => $test['connections'],
        'dns' => $test['dns'],
        'm3u' => $test['m3u'],
        'template' => $test['template'],
        'customer' => [
            'name' => $senderName,
            'whatsapp' => $senderPhone,
        ],
    ]);
} catch (Throwable $e) {
    $message = $e->getMessage();
    $status = str_contains($message, 'Aguarde alguns segundos') ? 429
        : (str_contains($message, 'pelo menos 1 crédito') ? 402
        : (str_contains($message, 'temporariamente bloqueada') ? 423 : 400));

    automaticPublicOut([
        'success' => false,
        'ok' => false,
        'error' => $message,
    ], $status);
}
