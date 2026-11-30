<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/security.php';
require_once dirname(__DIR__) . '/includes/ws_saas_schema.php';
require_once dirname(__DIR__) . '/includes/ws_upgrade.php';
require_once dirname(__DIR__) . '/includes/ws_otp.php';
require_once dirname(__DIR__) . '/includes/ws_signup_telegram.php';
require_once dirname(__DIR__) . '/includes/ws_signup_flow.php';
panelStartSession();
require_once dirname(__DIR__) . '/includes/ws_v17.php';
wsV17Schema();
if (isset($_GET['ref']) && preg_match('/^[a-f0-9]{32}$/D', (string)$_GET['ref'])) {
    $_SESSION['ws_ref'] = (string)$_GET['ref'];
}
panelEnsureAuthSchema();
wsEnsureSaasSchema();

$db = panelDb();
$msg = '';
$msgType = 'error';
$sucesso = false;
$dados = [];
$deliveryWarning = '';
$formValues = $_POST;
$telegramAvailable = wsSignupTelegramAvailable();
$deliveryChannel = 'whatsapp';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['signup_action'] ?? '');
    try {
        if (!panelCheckCsrf((string)($_POST['_csrf'] ?? ''))) {
            throw new RuntimeException('Sessão expirada. Atualize a página e tente novamente.');
        }
        if ($action === 'start') {
            // Um preenchimento completo cria apenas um rascunho de curta duração.
            // O painel e o período de teste só são criados APÓS confirmar o WhatsApp.
            unset($_SESSION['ws_signup_pending'], $_SESSION['ws_signup_otp']);
            $draft = wsSignupFromForm($_POST, trim((string)($_SERVER['REMOTE_ADDR'] ?? '')));
            wsSignupCheckAvailable($db, $draft);
            session_regenerate_id(true);
            $_SESSION['ws_signup_pending'] = $draft;
            try {
                if ($draft['verification_channel'] === 'telegram') {
                    $linkToken = bin2hex(random_bytes(16));
                    wsSignupTelegramCreateLink($linkToken, (string)$draft['ip']);
                    $_SESSION['ws_signup_pending']['telegram_link_token'] = $linkToken;
                    $msg = 'Abra o bot do Telegram e toque em Iniciar para receber seu código de seis dígitos.';
                } else {
                    wsUpgradeSendOtp($draft['whatsapp'], $draft['ip']);
                    $msg = 'Enviamos o código de seis dígitos para o WhatsApp informado.';
                }
            } catch (Throwable $e) {
                unset($_SESSION['ws_signup_pending'], $_SESSION['ws_signup_otp']);
                if ($e instanceof InvalidArgumentException || str_contains($e->getMessage(), 'Limite')) throw $e;
                throw new RuntimeException('Não foi possível preparar o envio do código. Confira o canal escolhido e tente novamente.');
            }
            $msgType = 'success';
        } elseif ($action === 'resend') {
            $draft = wsSignupPending();
            if (!$draft) throw new RuntimeException('O cadastro expirou. Preencha seus dados novamente.');
            if (($draft['verification_channel'] ?? 'whatsapp') === 'telegram') {
                wsSignupTelegramResend((string)($draft['telegram_link_token'] ?? ''));
                $msg = 'Novo código enviado ao Telegram vinculado.';
            } else {
                wsUpgradeSendOtp((string)$draft['whatsapp'], (string)$draft['ip']);
                $msg = 'Novo código enviado para o mesmo número de WhatsApp.';
            }
            $msgType = 'success';
        } elseif ($action === 'confirm') {
            $draft = wsSignupPending();
            if (!$draft) throw new RuntimeException('O cadastro expirou. Preencha seus dados novamente.');
            $code = trim((string)($_POST['whatsapp_code'] ?? ''));
            $deliveryChannel = (string)($draft['verification_channel'] ?? 'whatsapp');
            $telegramVerified = null;
            if ($deliveryChannel === 'telegram') {
                $telegramVerified = wsSignupTelegramVerify((string)($draft['telegram_link_token'] ?? ''), $code);
                if (!$telegramVerified) {
                    throw new RuntimeException('Código do Telegram inválido, expirado ou ainda não enviado. Inicie o bot e confira os seis dígitos.');
                }
                $actualUsername = trim((string)$telegramVerified['username']);
                $draft['telegram'] = $actualUsername !== '' ? '@' . $actualUsername : '';
            } elseif (!wsUpgradeVerifyOtp((string)$draft['whatsapp'], $code)) {
                throw new RuntimeException('Código do WhatsApp inválido ou expirado. Confira os seis dígitos ou solicite outro código.');
            }
            $dados = wsSignupCreateTenant($db, $draft);
            $sucesso = true;
            $msgType = 'success';
            unset($_SESSION['ws_signup_pending'], $_SESSION['ws_signup_otp'], $_SESSION['ws_ref']);
            if ($telegramVerified !== null) {
                try { wsSignupTelegramClear((string)$draft['telegram_link_token']); }
                catch (Throwable $e) { error_log('[WebStream signup] Falha ao invalidar vínculo Telegram já confirmado.'); }
            }
            try {
                if ($telegramVerified !== null) {
                    wsSignupTelegramSend((string)$telegramVerified['chat_id'], wsSignupWelcomeMessage($dados));
                } else {
                    wsSend(wsSaasMessagingActor(), $dados['whatsapp'], wsSignupWelcomeMessage($dados));
                }
            } catch (Throwable $e) {
                // O cadastro está confirmado; NUNCA desfazer o COMMIT ou duplicar a conta.
                error_log('[WebStream signup] Falha na mensagem de boas-vindas pelo canal escolhido.');
                $deliveryWarning = 'Painel criado, mas não foi possível confirmar a entrega pelo canal escolhido. Guarde os dados de acesso exibidos abaixo.';
            }
        } elseif ($action === 'back') {
            $draft = wsSignupPending();
            if ($draft) {
                foreach (['empresa','responsavel','email','whatsapp','telegram','usuario','subdominio','verification_channel'] as $field) {
                    $formValues[$field] = (string)($draft[$field] ?? '');
                }
            }
            if ($draft && ($draft['verification_channel'] ?? '') === 'telegram' && !empty($draft['telegram_link_token'])) {
                wsSignupTelegramClear((string)$draft['telegram_link_token']);
            }
            unset($_SESSION['ws_signup_pending'], $_SESSION['ws_signup_otp']);
            $msg = 'Você pode corrigir seus dados. Informe a senha novamente antes de continuar.';
            $msgType = 'success';
        } else {
            throw new RuntimeException('Ação de cadastro inválida. Atualize a página.');
        }
    } catch (Throwable $e) {
        $msg = $e instanceof PDOException
            ? 'Não foi possível concluir o cadastro. Confira os dados e tente novamente.'
            : $e->getMessage();
        $msgType = 'error';
    }
}
$pendingSignup = $sucesso ? null : wsSignupPending();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
<title>Criar Painel - WebStream</title>
<style>
*{box-sizing:border-box;font-family:Arial,Helvetica,sans-serif}
body{
    margin:0;
    background:linear-gradient(135deg,#06080d,#0d1422 45%,#101a2d);
    color:#fff;
    min-height:100vh;
}
.wrap{
    width:100%;
    min-height:100vh;
    display:flex;
    align-items:center;
    justify-content:center;
    padding:30px 16px;
}
.card{
    width:100%;
    max-width:860px;
    background:rgba(12,18,30,.96);
    border:1px solid rgba(22,140,255,.25);
    border-radius:26px;
    box-shadow:0 20px 60px rgba(0,0,0,.45);
    overflow:hidden;
}
.top{
    padding:34px 34px 10px;
    text-align:center;
}
.logo{
    font-size:46px;
    font-weight:900;
    line-height:1;
    letter-spacing:1px;
    margin-bottom:16px;
}
.logo span{color:#1f8fff}
.subtitle{
    color:#bfc9d8;
    font-size:17px;
    line-height:1.6;
    max-width:680px;
    margin:0 auto;
}
.content{
    padding:24px 34px 36px;
}
.notice{
    margin:0 0 18px;
    padding:14px 16px;
    border-radius:14px;
    font-size:14px;
    line-height:1.5;
}
.notice.error{
    background:rgba(214,55,55,.12);
    border:1px solid rgba(214,55,55,.35);
    color:#ffd5d5;
}
.success-box{
    background:linear-gradient(180deg,rgba(22,140,255,.14),rgba(22,140,255,.05));
    border:1px solid rgba(22,140,255,.35);
    border-radius:22px;
    padding:28px;
}
.success-box h2{
    margin:0 0 10px;
    font-size:30px;
}
.success-box p{
    margin:0 0 22px;
    color:#c9d4e4;
    line-height:1.6;
}
.grid{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:14px;
}
.info{
    background:#121b2b;
    border:1px solid rgba(255,255,255,.05);
    border-radius:16px;
    padding:16px;
}
.label{
    display:block;
    font-size:12px;
    color:#8ea0ba;
    margin-bottom:8px;
    text-transform:uppercase;
    letter-spacing:.8px;
}
.value{
    font-size:16px;
    font-weight:700;
    color:#fff;
    word-break:break-word;
}
.actions{
    display:flex;
    flex-wrap:wrap;
    gap:12px;
    margin-top:22px;
}
.btn{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    padding:14px 18px;
    border:none;
    border-radius:14px;
    text-decoration:none;
    font-weight:700;
    cursor:pointer;
    transition:.2s;
}
.btn.primary{
    background:#168cff;
    color:#fff;
}
.btn.primary:hover{background:#0a79e8}
.btn.secondary{
    background:#1a2436;
    color:#d6e2f3;
    border:1px solid rgba(255,255,255,.08);
}
.btn.secondary:hover{background:#202c42}
.form-grid{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:16px;
}
.field{display:flex;flex-direction:column}
.field.full{grid-column:1/-1}
label{
    font-size:13px;
    color:#d7e1ef;
    margin:0 0 8px;
}
input{
    width:100%;
    height:52px;
    background:#162235;
    border:1px solid rgba(255,255,255,.08);
    border-radius:14px;
    color:#fff;
    padding:0 16px;
    outline:none;
    font-size:15px;
}
input:focus{
    border-color:#168cff;
    box-shadow:0 0 0 3px rgba(22,140,255,.12);
}
.help{
    margin-top:6px;
    font-size:12px;
    color:#8da0bc;
}
.submit-wrap{
    margin-top:22px;
    display:flex;
    gap:12px;
    flex-wrap:wrap;
}
.tag{
    display:inline-block;
    margin-top:8px;
    padding:8px 12px;
    background:rgba(22,140,255,.12);
    color:#9ed0ff;
    border:1px solid rgba(22,140,255,.25);
    border-radius:999px;
    font-size:12px;
    font-weight:700;
}
.back-link{
    display:inline-block;
    margin-top:18px;
    color:#8dc5ff;
    text-decoration:none;
}
.back-link:hover{text-decoration:underline}
@media (max-width: 760px){
    .top,.content{padding-left:20px;padding-right:20px}
    .grid,.form-grid{grid-template-columns:1fr}
    .logo{font-size:38px}
}
</style>
<link rel="stylesheet" href="/assets/css/webstream-cadastro.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-mega-login.css?r22=1">
<link rel="icon" href="/assets/img/ws-favicon-v18.png" type="image/png">
<link rel="stylesheet" href="/assets/css/ws-auth-saas-r5.css?v=20261113-01">
<link rel="stylesheet" href="/assets/css/ws-auth-stability-r6.css?v=20261114-01">
<link rel="stylesheet" href="/assets/css/ws-cadastro-loja-r7.css?v=20261114-07">
<link rel="stylesheet" href="/assets/css/ws-r12.css?v=12">
<link rel="stylesheet" href="/assets/css/ws-cadastro-v19.css?v=19">
<style>
.ws-r4-verify{max-width:580px;padding:25px;border:1px solid #d9e5fd;border-radius:18px;background:#f7faff;color:#172a4e}
.ws-r4-verify h3{font-size:25px;margin:9px 0}
.ws-r4-verify p{color:#475c7d;line-height:1.5}
.ws-r4-verify label{display:block;font-weight:700;margin:16px 0 7px}
.ws-r4-verify .ws-r4-icon{font-size:29px;color:#18a767}
.ws-r4-verify .ws-r4-code{width:100%;max-width:280px;height:65px;background:#fff;border:1px solid #b6c7ed;border-radius:12px;text-align:center;font-size:30px;letter-spacing:8px;font-weight:700;color:#172a4e}
.ws-r4-verify form:first-of-type button{display:block;margin-top:18px}
.ws-r4-secondary-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.ws-r4-secondary-actions button{font-size:13px}
</style>
<link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head>
<body class="ws-signup-r5 ws-signup-r7">
<div class="wrap">
    <div class="card">
        <aside class="top" aria-label="Conheça a WebStream">
          <a class="ws-r7-hero-return" href="/"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Voltar à loja WebStream</a>
          <div class="ws-r5-signup-brand"><img src="/assets/img/webstream-mark.svg" width="52" height="52" alt=""><span>WEB<strong>STREAM</strong></span></div>
          <span class="ws-r7-hero-eyebrow">SEU NEGÓCIO NO PRÓXIMO NÍVEL</span>
          <h1>Seu próprio painel. <em>Mais controle para crescer.</em></h1>
          <p class="subtitle">Crie seu espaço, organize clientes e revendas e comece com um teste grátis de <?= (int)wsUpgradeTrialHours() ?> horas.</p>
          <div class="ws-r7-hero-art" aria-hidden="true"><img src="/assets/img/ws-rocket-r7.svg" alt="" width="480" height="430" decoding="async"></div>
          <div class="ws-r7-hero-footer"><span><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Acesso protegido</span><span><i class="fa-solid fa-bolt" aria-hidden="true"></i> Sem cartão para começar</span></div>
        </aside>

        <div class="content">
          <nav class="ws-r7-form-nav" aria-label="Navegação do cadastro">
            <a href="/" class="ws-r7-form-brand"><img src="/assets/img/webstream-mark.svg" width="29" height="29" alt=""> <strong>Web<span>Stream</span></strong></a>
            <div class="ws-r7-nav-actions"><a href="/" class="ws-r7-store-link"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Voltar à loja</a><a href="/login.php" class="ws-r7-login-link">Já tenho acesso <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a></div>
          </nav>
          <div class="ws-r7-form-heading"><span class="ws-r7-step">CADASTRO DE PAINEL</span><h2>Crie sua conta</h2><p>Preencha os dados abaixo para criar seu painel WebStream.</p></div>
            <?php if (!$sucesso): ?>
                <?php if ($msg !== ''): ?>
                    <div class="notice <?= $msgType === 'error' ? 'error' : '' ?>">
                        <?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <?php if ($pendingSignup): ?>
                    <?php $isTelegramVerify = ($pendingSignup['verification_channel'] ?? 'whatsapp') === 'telegram'; ?>
                    <div class="ws-r4-verify" role="region" aria-label="Confirmação do <?= $isTelegramVerify ? 'Telegram' : 'WhatsApp' ?>">
                        <span class="ws-r4-icon"><i class="fa-brands fa-<?= $isTelegramVerify ? 'telegram' : 'whatsapp' ?>" aria-hidden="true"></i></span>
                        <h3>Confirme seu <?= $isTelegramVerify ? 'Telegram' : 'WhatsApp' ?></h3>
                        <?php if ($isTelegramVerify): ?>
                            <p>Para receber o código, abra o bot oficial do WebStream e toque em <strong>Iniciar</strong>. O código será enviado <strong>no chat do Telegram</strong>, não por SMS ou número de telefone.</p>
                            <a class="ws-r5-tg-link" href="<?= htmlspecialchars(wsSignupTelegramLinkUrl((string)$pendingSignup['telegram_link_token']), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><i class="fa-brands fa-telegram" aria-hidden="true"></i> ABRIR BOT E RECEBER CÓDIGO</a>
                        <?php else: ?>
                            <p>Enviamos um código de <strong>6 dígitos</strong> para o WhatsApp cadastrado
                                <strong><?= htmlspecialchars(wsSignupMaskedPhone((string)$pendingSignup['whatsapp']), ENT_QUOTES, 'UTF-8') ?></strong>.</p>
                        <?php endif; ?>
                        <p>Digite o código abaixo para confirmar seu cadastro. Seu painel só será criado depois da confirmação.</p>
                        <form method="post" autocomplete="off">
                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="signup_action" value="confirm">
                            <label for="wsR4Code">Código de confirmação *</label>
                            <input id="wsR4Code" class="ws-r4-code" name="whatsapp_code" type="text"
                                   inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6"
                                   autocomplete="one-time-code" placeholder="000000" required autofocus>
                            <button class="btn primary" type="submit"><i class="fa-solid fa-check" aria-hidden="true"></i> CONFIRMAR CÓDIGO E CRIAR PAINEL</button>
                        </form>
                        <p class="help">O código vale por 10 minutos. Por segurança, não compartilhe com ninguém.</p>
                        <div class="ws-r4-secondary-actions">
                            <form method="post"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="signup_action" value="resend"><button class="btn secondary" type="submit">Reenviar código</button></form>
                            <form method="post"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="signup_action" value="back"><button class="btn secondary" type="submit">Corrigir dados</button></form>
                        </div>
                    </div>
                <?php else: ?>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8')?>">
                    <input type="hidden" name="signup_action" value="start">
                    <div class="form-grid">
                        <div class="field">
                            <label>Nome da empresa *</label>
                            <input type="text" name="empresa" maxlength="120" value="<?= htmlspecialchars((string)($formValues['empresa'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="field">
                            <label>Responsável *</label>
                            <input type="text" name="responsavel" maxlength="120" value="<?= htmlspecialchars((string)($formValues['responsavel'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="field">
                            <label>E-mail *</label>
                            <input type="email" name="email" maxlength="254" value="<?= htmlspecialchars((string)($formValues['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="field full">
                            <label>Onde deseja receber o código de confirmação? *</label>
                            <div class="ws-r5-channel" role="radiogroup" aria-label="Canal de confirmação">
                                <label><input type="radio" name="verification_channel" value="whatsapp" <?= ($formValues['verification_channel'] ?? 'whatsapp') === 'whatsapp' ? 'checked' : '' ?>> <i class="fa-brands fa-whatsapp"></i> WhatsApp</label>
                                <label><input type="radio" name="verification_channel" value="telegram" <?= ($formValues['verification_channel'] ?? '') === 'telegram' ? 'checked' : '' ?> <?= !$telegramAvailable ? 'disabled' : '' ?>> <i class="fa-brands fa-telegram"></i> Telegram</label>
                            </div>
                            <?php if (!$telegramAvailable): ?><div class="help">Telegram ainda precisa ser configurado no servidor; o cadastro por WhatsApp continua disponível.</div><?php endif; ?>
                        </div>
                        <div class="field" id="wsR5WhatsappField">
                            <label for="wsSignupPhone">Número de WhatsApp *</label>
                            <input type="tel" name="whatsapp" id="wsSignupPhone" autocomplete="tel"
                                placeholder="55 + DDD + número" value="<?= htmlspecialchars((string)($formValues['whatsapp'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            <div class="help">Informe um número que realmente receba mensagens de WhatsApp.</div>
                        </div>
                        <div class="field">
                            <label>Usuário administrador *</label>
                            <input type="text" name="usuario" maxlength="64" value="<?= htmlspecialchars((string)($formValues['usuario'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="field">
                            <label>Senha *</label>
                            <div class="ws-r5-password-field"><input id="wsR5SignupPassword" type="password" name="senha" minlength="12" maxlength="256" autocomplete="new-password" required><button type="button" class="ws-r5-password-toggle" data-target="wsR5SignupPassword" aria-label="Mostrar senha"><i class="fa-regular fa-eye"></i></button></div>
                            <div class="help">Mínimo de 12 caracteres. Sua senha não será enviada em mensagens.</div>
                        </div>
                        <div class="field full">
                            <label>Usuário Telegram (opcional)</label>
                            <input type="text" name="telegram" placeholder="@seuusuario" maxlength="33" value="<?= htmlspecialchars((string)($formValues['telegram'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            <div class="help">Para confirmar pelo Telegram, você precisará iniciar o bot após clicar em Criar conta. O bot identifica sua conta pelo chat, não pelo número de telefone.</div>
                        </div>
                        <div class="field full">
                            <label>Subdomínio *</label>
                            <div class="ws-r5-domain-group"><input type="text" name="subdominio" value="<?= htmlspecialchars((string)($formValues['subdominio'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="suaempresa" required><span>.webstream.com.br</span></div>
                            <div class="help">Escolha o identificador do painel. Exemplo: <strong>minhaempresa.webstream.com.br</strong></div>
                            <div class="tag">1 teste grátis por IP • validade inicial de <?= (int)wsUpgradeTrialHours() ?> horas</div>
                        </div>
                    </div>
                    <div class="submit-wrap">
                        <button class="btn primary" type="submit"><i class="fa-solid fa-rocket" aria-hidden="true"></i> CRIAR MINHA CONTA</button>
                        <a class="btn secondary" href="/"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> VOLTAR À LOJA</a>
                    </div>
                </form>
                <?php endif; ?>
            <?php else: ?>
                <div class="success-box">
                    <h2>Painel criado com sucesso!</h2>
                    <?php if ($deliveryWarning !== ''): ?>
                        <div class="notice error" role="alert"><?= htmlspecialchars($deliveryWarning, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php else: ?>
                        <div class="notice" role="status">Enviamos o endereço e o usuário de acesso para o seu <?= $deliveryChannel === 'telegram' ? 'Telegram' : 'WhatsApp' ?> cadastrado. Use a senha que você criou.</div>
                    <?php endif; ?>
                    <p>
                        Seu painel foi provisionado e já está pronto para acesso.
                        Guarde os dados abaixo para entrar no sistema.
                    </p>

                    <div class="grid">
                        <div class="info">
                            <span class="label">Empresa</span>
                            <div class="value"><?= htmlspecialchars($dados['empresa'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>

                        <div class="info">
                            <span class="label">Responsável</span>
                            <div class="value"><?= htmlspecialchars($dados['responsavel'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>

                        <div class="info">
                            <span class="label">URL do painel</span>
                            <div class="value"><?= htmlspecialchars($dados['acesso'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>

                        <div class="info">
                            <span class="label">Usuário administrador</span>
                            <div class="value"><?= htmlspecialchars($dados['usuario'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>

                        <div class="info">
                            <span class="label">Teste válido até</span>
                            <div class="value"><?= htmlspecialchars($dados['expira'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>

                        <div class="info">
                            <span class="label">E-mail</span>
                            <div class="value"><?= htmlspecialchars($dados['email'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    </div>

                    <div class="actions">
                        <a class="btn primary" href="<?= htmlspecialchars($dados['acesso'], ENT_QUOTES, 'UTF-8') ?>">ACESSAR MEU PAINEL</a>
                        <a class="btn secondary" href="/cadastro">CRIAR OUTRO TESTE</a>
                    </div>

                    <a class="back-link" href="/">← Voltar para a loja WebStream</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
(function(){
  var field=document.getElementById('wsR5WhatsappField');
  var phone=document.getElementById('wsSignupPhone');
  var opts=document.querySelectorAll('input[name="verification_channel"]');
  if (!field || !phone || !opts.length) return;
  function sync(){
    var selected=document.querySelector('input[name="verification_channel"]:checked');
    var telegram=!!selected && selected.value==='telegram';
    field.hidden=telegram;
    phone.required=!telegram;
  }
  opts.forEach(function(input){input.addEventListener('change',sync)});
  sync();
})();
document.querySelectorAll('.ws-r5-password-toggle').forEach(function(button){button.addEventListener('click',function(){var field=document.getElementById(button.dataset.target);if(!field)return;var showing=field.type==='text';field.type=showing?'password':'text';button.setAttribute('aria-label',showing?'Mostrar senha':'Ocultar senha');var icon=button.querySelector('i');if(icon)icon.className=showing?'fa-regular fa-eye':'fa-regular fa-eye-slash';});});
</script>
</body>
</html>
