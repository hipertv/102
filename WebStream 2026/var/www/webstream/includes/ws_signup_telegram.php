<?php
declare(strict_types=1);
/** Integração de cadastro via bot Telegram (opcional; desativada sem configuração privada). */

function wsSignupTelegramConfig(): ?array
{
    $localConfig = [];
    $privateFile = '/etc/webstream/telegram-signup.php';
    if (is_file($privateFile) && is_readable($privateFile)) {
        $loaded = require $privateFile;
        if (is_array($loaded)) $localConfig = $loaded;
    }
    $names = [
        'token' => 'WEBSTREAM_TELEGRAM_BOT_TOKEN',
        'username' => 'WEBSTREAM_TELEGRAM_BOT_USERNAME',
        'secret' => 'WEBSTREAM_TELEGRAM_WEBHOOK_SECRET',
    ];
    $values = [];
    foreach ($names as $name => $constant) {
        $values[$name] = trim((string)($localConfig[$name] ?? (defined($constant) ? constant($constant) : (getenv($constant) ?: ''))));
    }
    if (!preg_match('/^[0-9]{5,15}:[a-zA-Z0-9_-]{25,}$/D', $values['token'])
        || !preg_match('/^(?=.{5,32}$)[A-Za-z][A-Za-z0-9_]*bot$/iD', ltrim($values['username'], '@'))
        || !preg_match('/^[a-zA-Z0-9_-]{32,128}$/D', $values['secret'])
        || !function_exists('curl_init')) {
        return null;
    }
    $values['username'] = ltrim($values['username'], '@');
    return $values;
}

function wsSignupTelegramAvailable(): bool
{
    return wsSignupTelegramConfig() !== null;
}

function wsSignupTelegramTokenHash(string $token): string
{
    if (!preg_match('/^[0-9a-f]{32}$/D', $token)) {
        throw new InvalidArgumentException('Vínculo de Telegram inválido.');
    }
    return hash_hmac('sha256', 'webstream-signup-telegram:' . $token, PANEL_APP_SECRET);
}

function wsSignupTelegramSchema(): void
{
    static $done = false;
    if ($done) return;
    panelDb()->exec("CREATE TABLE IF NOT EXISTS ws_signup_telegram_links (
        token_hash TEXT PRIMARY KEY,
        ip_hash TEXT NOT NULL,
        chat_id TEXT NOT NULL DEFAULT '',
        chat_username TEXT NOT NULL DEFAULT '',
        code_hash TEXT NOT NULL DEFAULT '',
        attempts INTEGER NOT NULL DEFAULT 0,
        send_count INTEGER NOT NULL DEFAULT 0,
        last_sent_at INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL
    )");
    panelDb()->exec('CREATE INDEX IF NOT EXISTS ws_signup_telegram_links_ip ON ws_signup_telegram_links(ip_hash,created_at)');
    $done = true;
}

function wsSignupTelegramLinkUrl(string $token): string
{
    $cfg = wsSignupTelegramConfig();
    if (!$cfg) throw new RuntimeException('Cadastro pelo Telegram não está configurado.');
    return 'https://t.me/' . $cfg['username'] . '?start=' . $token;
}

function wsSignupTelegramCreateLink(string $token, string $ip): void
{
    if (!wsSignupTelegramAvailable()) throw new RuntimeException('Cadastro pelo Telegram indisponível. Escolha WhatsApp.');
    wsSignupTelegramSchema();
    $db = panelDb();
    $now = time();
    $ipHash = hash_hmac('sha256', 'signup-ip:' . $ip, PANEL_APP_SECRET);
    $db->prepare('DELETE FROM ws_signup_telegram_links WHERE expires_at < ?')->execute([$now]);
    $query = $db->prepare('SELECT COUNT(*) FROM ws_signup_telegram_links WHERE ip_hash=? AND created_at>=?');
    $query->execute([$ipHash, $now - 3600]);
    if ((int)$query->fetchColumn() >= 5) {
        throw new RuntimeException('Limite de tentativas de Telegram atingido. Tente mais tarde.');
    }
    $db->prepare('INSERT INTO ws_signup_telegram_links(token_hash,ip_hash,created_at,expires_at) VALUES(?,?,?,?)')
        ->execute([wsSignupTelegramTokenHash($token), $ipHash, $now, $now + 900]);
}

function wsSignupTelegramSend(string $chatId, string $text): void
{
    $cfg = wsSignupTelegramConfig();
    if (!$cfg) throw new RuntimeException('Telegram não configurado.');
    if (!preg_match('/^[1-9][0-9]{1,19}$/D', $chatId)) throw new InvalidArgumentException('Chat Telegram inválido.');
    $curl = curl_init('https://api.telegram.org/bot' . $cfg['token'] . '/sendMessage');
    if ($curl === false) throw new RuntimeException('Não foi possível preparar o envio do Telegram.');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['chat_id'=>$chatId,'text'=>$text,'disable_web_page_preview'=>'true']),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    try {
        $response = curl_exec($curl);
        $http = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    } finally {
        curl_close($curl);
    }
    $data = is_string($response) ? json_decode($response, true) : null;
    if ($http !== 200 || !is_array($data) || ($data['ok'] ?? null) !== true) {
        // Nunca imprimir a URL de API ou resposta completa: poderiam conter dados sensíveis.
        throw new RuntimeException('Não foi possível entregar a mensagem pelo Telegram.');
    }
}

function wsSignupTelegramCodeHash(string $key, string $chatId, string $code): string
{
    return hash_hmac('sha256', 'signup-telegram-otp|' . $key . '|' . $chatId . '|' . $code, PANEL_APP_SECRET);
}

/** Chamado SOMENTE por webhook autenticado. O bot não pode ser vinculado por número. */
function wsSignupTelegramHandleStart(string $token, string $chatId, string $username): void
{
    $key = wsSignupTelegramTokenHash($token);
    wsSignupTelegramSchema();
    $db = panelDb();
    $now = time();
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT * FROM ws_signup_telegram_links WHERE token_hash=? LIMIT 1');
        $stmt->execute([$key]);
        $link = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link) || (int)$link['expires_at'] <= $now) {
            $db->rollBack();
            wsSignupTelegramSend($chatId, 'O vínculo expirou. Volte ao cadastro WebStream e comece novamente.');
            return;
        }
        if ($link['chat_id'] !== '' && !hash_equals((string)$link['chat_id'], $chatId)) {
            $db->rollBack();
            // Nunca transferir um código já vinculado para outro chat.
            wsSignupTelegramSend($chatId, 'Este vínculo já pertence a outra conta Telegram. Volte ao cadastro para criar outro.');
            return;
        }
        if ((int)$link['send_count'] >= 3 || ($now - (int)$link['last_sent_at']) < 60) {
            $db->rollBack();
            wsSignupTelegramSend($chatId, 'Você já recebeu um código. Volte ao cadastro para confirmar ou aguarde antes de reenviar.');
            return;
        }
        $code = (string)random_int(100000, 999999);
        $stmt = $db->prepare('UPDATE ws_signup_telegram_links SET chat_id=?,chat_username=?,code_hash=?,attempts=0,send_count=send_count+1,last_sent_at=? WHERE token_hash=?');
        $stmt->execute([$chatId, $username, wsSignupTelegramCodeHash($key, $chatId, $code), $now, $key]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    wsSignupTelegramSend($chatId, 'WEBSTREAM: seu código de confirmação é ' . $code . '. Válido por até 10 minutos. Nunca compartilhe este código.');
}

function wsSignupTelegramResend(string $token): void
{
    wsSignupTelegramSchema();
    $key = wsSignupTelegramTokenHash($token);
    $db = panelDb();
    $now = time();
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT * FROM ws_signup_telegram_links WHERE token_hash=? LIMIT 1');
        $stmt->execute([$key]);
        $link = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link) || (int)$link['expires_at'] <= $now) {
            throw new RuntimeException('Seu cadastro expirou. Preencha os dados novamente.');
        }
        $chat = (string)$link['chat_id'];
        if ($chat === '') throw new RuntimeException('Abra o bot do Telegram e toque em Iniciar antes de solicitar o código.');
        if ((int)$link['send_count'] >= 3) throw new RuntimeException('Limite de envios do Telegram atingido para este cadastro.');
        if (($now - (int)$link['last_sent_at']) < 60) throw new RuntimeException('Aguarde um minuto antes de reenviar.');
        $code = (string)random_int(100000, 999999);
        $db->prepare('UPDATE ws_signup_telegram_links SET code_hash=?,attempts=0,send_count=send_count+1,last_sent_at=? WHERE token_hash=?')
            ->execute([wsSignupTelegramCodeHash($key, $chat, $code), $now, $key]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    wsSignupTelegramSend($chat, 'WEBSTREAM: seu novo código de confirmação é ' . $code . '. Nunca compartilhe este código.');
}

/** Retorna o chat efetivamente ligado pelo bot, nunca um @usuário digitado no formulário. */
function wsSignupTelegramVerify(string $token, string $code): ?array
{
    if (!preg_match('/^[0-9]{6}$/D', $code)) return null;
    wsSignupTelegramSchema();
    $key = wsSignupTelegramTokenHash($token);
    $db = panelDb();
    $now = time();
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT * FROM ws_signup_telegram_links WHERE token_hash=? LIMIT 1');
        $stmt->execute([$key]);
        $link = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link) || (int)$link['expires_at'] <= $now || (int)$link['attempts'] >= 5
            || (string)$link['chat_id'] === '' || (string)$link['code_hash'] === ''
            || (int)$link['last_sent_at'] + 600 < $now) {
            $db->rollBack();
            return null;
        }
        $db->prepare('UPDATE ws_signup_telegram_links SET attempts=attempts+1 WHERE token_hash=? AND attempts<5')->execute([$key]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if (!hash_equals((string)$link['code_hash'], wsSignupTelegramCodeHash($key, (string)$link['chat_id'], $code))) {
        return null;
    }
    return ['chat_id'=>(string)$link['chat_id'], 'username'=>(string)$link['chat_username']];
}

function wsSignupTelegramClear(string $token): void
{
    wsSignupTelegramSchema();
    panelDb()->prepare('DELETE FROM ws_signup_telegram_links WHERE token_hash=?')->execute([wsSignupTelegramTokenHash($token)]);
}
