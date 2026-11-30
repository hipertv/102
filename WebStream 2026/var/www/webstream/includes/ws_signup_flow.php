<?php
declare(strict_types=1);
/** Fluxo de cadastro em duas etapas: preencher dados -> confirmar canal escolhido -> criar painel. */

function wsSignupFromForm(array $post, string $ip): array
{
    $empresa = trim((string)($post['empresa'] ?? ''));
    $responsavel = trim((string)($post['responsavel'] ?? ''));
    $email = trim((string)($post['email'] ?? ''));
    $whatsappRaw = trim((string)($post['whatsapp'] ?? ''));
    $channel = trim((string)($post['verification_channel'] ?? 'whatsapp'));
    if (!in_array($channel, ['whatsapp', 'telegram'], true)) {
        throw new InvalidArgumentException('Selecione WhatsApp ou Telegram para confirmar o cadastro.');
    }
    if ($channel === 'telegram' && !wsSignupTelegramAvailable()) {
        throw new InvalidArgumentException('Confirmação por Telegram não está configurada. Escolha WhatsApp.');
    }
    $usuario = trim((string)($post['usuario'] ?? ''));
    $senha = (string)($post['senha'] ?? '');
    $sub = strtolower(trim((string)($post['subdominio'] ?? '')));
    $telegram = trim((string)($post['telegram'] ?? ''));

    if ($empresa === '' || $responsavel === '' || $email === '' || ($channel === 'whatsapp' && $whatsappRaw === '') ||
        $usuario === '' || $senha === '' || $sub === '') {
        throw new InvalidArgumentException('Preencha todos os campos obrigatórios.');
    }
    $length = static fn(string $value): int => function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    if ($length($empresa) > 120 || $length($responsavel) > 120 ||
        strlen($email) > 254 || $length($usuario) > 64) {
        throw new InvalidArgumentException('Um dos campos excedeu o tamanho permitido.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Informe um e-mail válido.');
    }
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/D', $sub)) {
        throw new InvalidArgumentException('Subdomínio inválido. Use letras, números e hífen, entre 3 e 30 caracteres.');
    }
    if (in_array($sub, ['www','admin','painel','criarpainel','cadastro','api','app','site','suporte','root','mail','ftp'], true)) {
        throw new InvalidArgumentException('Esse subdomínio não está disponível.');
    }
    if (strlen($senha) < 12 || strlen($senha) > 256) {
        throw new InvalidArgumentException('A senha deve ter entre 12 e 256 caracteres.');
    }
    if ($telegram !== '' && !preg_match('/^@?[A-Za-z0-9_]{5,32}$/D', $telegram)) {
        throw new InvalidArgumentException('Telegram inválido. Informe seu @usuário (5 a 32 caracteres).');
    }
    // Normaliza antes de gerar/enviar o OTP, mantendo o mesmo telefone nas duas etapas.
    $whatsapp = $whatsappRaw !== '' ? wsPhone($whatsappRaw) : ''; // Número opcional no modo Telegram. O bot identifica o chat, não o telefone.
    return [
        'empresa' => $empresa,
        'responsavel' => $responsavel,
        'email' => $email,
        'whatsapp' => $whatsapp,
        'verification_channel' => $channel,
        'telegram' => $telegram,
        'usuario' => $usuario,
        'password_hash' => password_hash($senha, PASSWORD_DEFAULT),
        'subdominio' => $sub,
        'ip' => $ip,
        'ref' => (string)($_SESSION['ws_ref'] ?? ''),
        'expires' => time() + 900,
    ];
}

/** A mesma validação é repetida após o código: só confirmar não reserva endereço. */
function wsSignupCheckAvailable(PDO $db, array $draft): void
{
    $sub = (string)$draft['subdominio'];
    $user = (string)$draft['usuario'];
    $ip = (string)$draft['ip'];
    $checks = [
        ["SELECT id FROM white_label_tenants WHERE lower(subdomain)=lower(?) LIMIT 1", [$sub], 'Esse subdomínio já está em uso.'],
        ["SELECT id FROM white_label_tenants WHERE lower(trim(coalesce(custom_domain,'')))=? LIMIT 1", [$sub . '.webstream.com.br'], 'Esse subdomínio já está em uso.'],
        ["SELECT id FROM panel_accounts WHERE lower(username)=lower(?) LIMIT 1", [$user], 'Esse usuário já está em uso. Escolha outro.'],
        ["SELECT id FROM saas_trials WHERE ip_address=? LIMIT 1", [$ip], 'Este IP já utilizou o teste grátis.'],
    ];
    foreach ($checks as [$sql, $params, $error]) {
        $st = $db->prepare($sql);
        $st->execute($params);
        if ($st->fetchColumn() !== false) throw new InvalidArgumentException($error);
    }
}

function wsSignupPending(): ?array
{
    panelStartSession();
    $pending = $_SESSION['ws_signup_pending'] ?? null;
    if (!is_array($pending)) return null;
    if ((int)($pending['expires'] ?? 0) < time() || !isset(
        $pending['empresa'], $pending['responsavel'], $pending['email'], $pending['whatsapp'],
        $pending['usuario'], $pending['password_hash'], $pending['subdominio'], $pending['ip'], $pending['verification_channel']
    )) {
        unset($_SESSION['ws_signup_pending'], $_SESSION['ws_signup_otp']);
        return null;
    }
    return $pending;
}

function wsSignupMaskedPhone(string $phone): string
{
    $len = strlen($phone);
    return $len > 4 ? substr($phone, 0, 4) . str_repeat('*', max(0, $len - 8)) . substr($phone, -4) : '****';
}

/** Só pode ser chamada depois de validar o código de seis dígitos. */
function wsSignupCreateTenant(PDO $db, array $draft): array
{
    $db->beginTransaction();
    try {
        // Todos os valores são revalidados no momento de efetivar o cadastro.
        wsSignupCheckAvailable($db, $draft);
        $st = $db->prepare("INSERT INTO white_label_tenants(name,subdomain,status,created_at)
                            VALUES(?,?,'active',datetime('now'))");
        $st->execute([$draft['empresa'], $draft['subdominio']]);
        $tenantId = (int)$db->lastInsertId();
        $st = $db->prepare("INSERT INTO panel_accounts(
            tenant_id,username,email,password_hash,account_type,status,display_name,created_at,updated_at
        ) VALUES(?,?,?,?,'super_admin','active',?,datetime('now'),datetime('now'))");
        $st->execute([$tenantId, $draft['usuario'], $draft['email'], $draft['password_hash'], $draft['responsavel']]);
        $hours = wsUpgradeTrialHours();
        $expires = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))
            ->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');
        $st = $db->prepare("INSERT INTO saas_trials(tenant_id,ip_address,email,created_at,expires_at,status)
                             VALUES(?,?,?,datetime('now'),?,'active')");
        $st->execute([$tenantId, $draft['ip'], $draft['email'], $expires]);
        $st = $db->prepare("INSERT INTO saas_orders(tenant_id,customer_name,email,plan,status,expires_at,created_at)
                             VALUES(?,?,?,?,'trial',?,datetime('now'))");
        $st->execute([$tenantId, $draft['responsavel'], $draft['email'], 'trial_' . $hours . 'h', $expires]);
        $details = [
            'empresa' => $draft['empresa'], 'responsavel' => $draft['responsavel'],
            'email' => $draft['email'], 'whatsapp' => $draft['whatsapp'],
            'verification_channel' => $draft['verification_channel'] ?? 'whatsapp',
            'telegram' => (string)($draft['telegram'] ?? ''),
            'usuario' => $draft['usuario'], 'subdominio' => $draft['subdominio'],
            'ip' => $draft['ip'],
        ];
        $st = $db->prepare("INSERT INTO saas_logs(tenant_id,action,details,created_at)
                             VALUES(?,'tenant_created',?,datetime('now'))");
        $st->execute([$tenantId, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        $ref = (string)($draft['ref'] ?? '');
        if ($ref !== '') wsV17AttachReferral($tenantId, $ref);
        $db->commit();
        return [
            'empresa' => $draft['empresa'], 'responsavel' => $draft['responsavel'],
            'email' => $draft['email'], 'whatsapp' => $draft['whatsapp'],
            'verification_channel' => $draft['verification_channel'] ?? 'whatsapp',
            'usuario' => $draft['usuario'], 'subdominio' => $draft['subdominio'],
            'acesso' => 'https://' . $draft['subdominio'] . '.webstream.com.br',
            'expira' => $expires,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Entrega após COMMIT; falha da Evolution não desfaz nem duplica o painel criado. */
function wsSignupWelcomeMessage(array $created): string
{
    return "✅ *Seu painel WebStream foi criado!*\n\n"
        . "🏢 Empresa: {$created['empresa']}\n"
        . "🔗 Endereço: {$created['acesso']}\n"
        . "👤 Usuário: {$created['usuario']}\n"
        . "🔐 Senha: a que você definiu no cadastro (por segurança, não enviamos senhas em mensagens).\n"
        . "📅 Teste válido até: {$created['expira']}\n\n"
        . 'Nunca compartilhe sua senha ou código de verificação.';
}
