<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/referrals.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
panelStartSession();
panelEnsureReferralSchema();

$token = trim((string)($_GET['ref'] ?? $_POST['ref'] ?? ''));
$settings = panelReferralSettingsByToken($token);
$owner = $settings ? panelReferralOwnerUser($settings) : null;
$available = $settings && $owner && panelReferralCanUse($owner);
$error = '';
$success = null;

$values = [
    'name' => trim((string)($_POST['name'] ?? '')),
    'username' => trim((string)($_POST['username'] ?? '')),
    'email' => trim((string)($_POST['email'] ?? '')),
    'whatsapp' => trim((string)($_POST['whatsapp'] ?? '')),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $available) {
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? ''))) {
        $error = 'Sua sessão de cadastro expirou. Atualize a página e tente novamente.';
    } else {
        try {
            $success = panelReferralRegister($settings, $_POST);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$csrf = panelCsrfToken();
$ownerName = $owner ? (string)($owner['display_name'] ?: $owner['username']) : '';
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#090c12">
<title>Cadastro por Indicação</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
<link rel="stylesheet" href="assets/css/referral-public.css?r22=1">
<link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head>
<body>
<div class="public-referral-shell">
    <div class="public-referral-glow one"></div>
    <div class="public-referral-glow two"></div>

    <main class="public-referral-card">
        <div class="public-brand">
            <span class="public-brand-icon"><i class="fa-solid fa-bolt"></i></span>
            <div><strong>Crie seu acesso</strong><small>Cadastro seguro por indicação</small></div>
        </div>

        <?php if (!$available): ?>
            <section class="public-state error-state">
                <i class="fa-solid fa-link-slash"></i>
                <h1>Link indisponível</h1>
                <p>Este link de indicação não está ativo ou o responsável não possui mais permissão para receber novos cadastros.</p>
                <a href="login.php">Ir para o login</a>
            </section>
        <?php elseif ($success): ?>
            <section class="public-state success-state">
                <div class="success-check"><i class="fa-solid fa-check"></i></div>
                <span class="network-pill"><i class="fa-solid fa-user-group"></i> Rede de <?= htmlspecialchars($ownerName, ENT_QUOTES, 'UTF-8') ?></span>
                <h1>Conta criada com sucesso!</h1>
                <p>Seu usuário já foi criado e entrou na rede correta. Use os dados cadastrados para acessar o painel.</p>

                <div class="created-account-box">
                    <span>Seu usuário</span>
                    <strong><?= htmlspecialchars((string)$success['username'], ENT_QUOTES, 'UTF-8') ?></strong>
                </div>

                <?php if (!empty($success['sync']['errors'])): ?>
                    <div class="public-warning"><i class="fa-solid fa-triangle-exclamation"></i><span>A conta foi criada. Um ou mais servidores ainda podem estar concluindo a sincronização.</span></div>
                <?php endif; ?>

                <a class="public-primary-link" href="login.php?created=1"><i class="fa-solid fa-right-to-bracket"></i> Entrar no painel</a>
                <small class="first-login-note">Na primeira entrada você receberá a mensagem de boas-vindas configurada pelo responsável pelo link.</small>
            </section>
        <?php else: ?>
            <div class="public-heading">
                <span class="network-pill"><i class="fa-solid fa-user-group"></i> Convite de <?= htmlspecialchars($ownerName, ENT_QUOTES, 'UTF-8') ?></span>
                <h1>Complete seu cadastro</h1>
                <p>Crie seus dados de acesso. Sua conta será adicionada automaticamente à rede deste convite.</p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="public-error"><i class="fa-solid fa-circle-exclamation"></i><span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span></div>
            <?php endif; ?>

            <form method="post" class="public-referral-form" autocomplete="off">
                <input type="hidden" name="ref" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

                <label class="public-field">
                    <span>Nome <em>*</em></span>
                    <div class="public-input"><i class="fa-regular fa-user"></i><input name="name" value="<?= htmlspecialchars($values['name'], ENT_QUOTES, 'UTF-8') ?>" required maxlength="120" placeholder="Seu nome"></div>
                </label>

                <label class="public-field">
                    <span>Usuário <em>*</em></span>
                    <div class="public-input"><i class="fa-solid fa-at"></i><input name="username" value="<?= htmlspecialchars($values['username'], ENT_QUOTES, 'UTF-8') ?>" required minlength="6" maxlength="64" placeholder="Escolha seu usuário"></div>
                    <small>6 a 64 caracteres. Letras, números, ponto, traço e sublinhado.</small>
                </label>

                <div class="public-two-cols">
                    <label class="public-field">
                        <span>E-mail <em>*</em></span>
                        <div class="public-input"><i class="fa-regular fa-envelope"></i><input type="email" name="email" value="<?= htmlspecialchars($values['email'], ENT_QUOTES, 'UTF-8') ?>" required placeholder="voce@email.com"></div>
                    </label>
                    <label class="public-field">
                        <span>WhatsApp <em>*</em></span>
                        <div class="public-input"><i class="fa-brands fa-whatsapp"></i><input name="whatsapp" value="<?= htmlspecialchars($values['whatsapp'], ENT_QUOTES, 'UTF-8') ?>" required placeholder="5511999999999"></div>
                    </label>
                </div>

                <div class="public-two-cols">
                    <label class="public-field">
                        <span>Senha <em>*</em></span>
                        <div class="public-input password"><i class="fa-solid fa-lock"></i><input id="refPassword" type="password" name="password" minlength="8" required autocomplete="new-password" placeholder="Mínimo 8 caracteres"><button type="button" data-toggle-password="refPassword"><i class="fa-regular fa-eye"></i></button></div>
                    </label>
                    <label class="public-field">
                        <span>Confirmar senha <em>*</em></span>
                        <div class="public-input password"><i class="fa-solid fa-shield-halved"></i><input id="refPasswordConfirm" type="password" name="confirm_password" minlength="8" required autocomplete="new-password" placeholder="Repita sua senha"><button type="button" data-toggle-password="refPasswordConfirm"><i class="fa-regular fa-eye"></i></button></div>
                    </label>
                </div>

                <div class="public-security-note"><i class="fa-solid fa-shield-halved"></i><span>Seu cadastro ficará vinculado apenas à árvore do responsável por este convite.</span></div>

                <button class="public-submit" type="submit"><span>Criar minha conta</span><i class="fa-solid fa-arrow-right"></i></button>
            </form>

            <div class="public-login-link">Já possui uma conta? <a href="login.php">Entrar no painel</a></div>
        <?php endif; ?>
    </main>
</div>
<script>
document.querySelectorAll('[data-toggle-password]').forEach(function(button){
    button.addEventListener('click', function(){
        var input = document.getElementById(button.dataset.togglePassword || '');
        if (!input) return;
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        var icon = button.querySelector('i');
        if (icon) icon.className = show ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
    });
});
</script>
</body>
</html>
