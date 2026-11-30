<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

panelStartSession();
panelEnsureAuthSchema();

$existingUser = panelCurrentUser(false);
if ($existingUser) {
    header('Location: ' . wsSaasLoginTarget($existingUser));
    exit;
}

$error = '';
$info = '';
$loginValue = trim((string)($_POST['login'] ?? ''));
$firstAccess = !panelHasSuperAdmin();
$loginSaasState = wsSaasAccessState();
$setupAllowed = $firstAccess && $loginSaasState['allowed'];
$expired = !empty($_GET['expired']);
$blocked = !empty($_GET['blocked']);
$created = !empty($_GET['created']);
$maintenance = function_exists('panelMaintenanceEnabled') && panelMaintenanceEnabled();
$brandLogo = panelBrandLogoUrl('dark');
$brandName = panelBrandName();
$loginAppearance = panelLoginAppearance();
$loginShowRocket = ($loginAppearance['login_rocket_enabled'] ?? '1') === '1';
$wsMediaType = panelSetting('style.login_media_type', 'none');
$wsMediaUrl = panelSetting('style.login_media_url', '');
if (!preg_match('~^/assets/uploads/login/[a-zA-Z0-9.-]+$~D', $wsMediaUrl)) $wsMediaUrl = '';
$brandBg = function_exists('panelBrandAuthBackground') ? panelBrandAuthBackground('dark') : '#0D0F14';
$showBranding = function_exists('panelBrandShowBranding') ? panelBrandShowBranding() : true;

if (!$loginSaasState['allowed']) {
    $info = $loginSaasState['message'];
} elseif ($maintenance) {
    $info = panelMaintenanceMessage();
} elseif ($blocked) {
    $info = 'Este painel está bloqueado pelo nível superior. O acesso será liberado automaticamente quando o painel superior for reativado.';
} elseif ($expired) {
    $info = 'Sua sessão expirou por inatividade';
} elseif ($created) {
    $info = 'Sua conta foi criada com sucesso. Entre com o usuário e a senha que você cadastrou.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? ''))) {
        $error = 'Sessão inválida. Atualize a página e tente novamente.';
    } else {
        try {
            $action = (string)($_POST['action'] ?? 'login');

            if ($action === 'bootstrap' && $firstAccess) {
                if (!$loginSaasState['allowed']) {
                    throw new RuntimeException('Este painel está suspenso. A administração precisa regularizar o acesso antes de criar um administrador.');
                }
                $username = trim((string)($_POST['username'] ?? ''));
                $password = (string)($_POST['password'] ?? '');
                $confirm = (string)($_POST['confirm_password'] ?? '');
                if ($password !== $confirm) {
                    throw new InvalidArgumentException('As senhas não conferem.');
                }
                if ($username === '') {
                    throw new InvalidArgumentException('Informe o usuário do administrador.');
                }

                $id = panelBootstrapSuperAdmin($username, $password);
                $user = [
                    'account_type' => 'super_admin',
                    'account_id' => $id,
                    'username' => $username,
                    'display_name' => $username,
                    'role_id' => 0,
                    'role_name' => 'Super Admin',
                    'credits' => null,
                    'master_reseller_id' => null,
                    'force_password_change' => 0,
                ];
                panelCreateLoginSession($user);
                header('Location: ' . wsSaasLoginTarget($user));
                exit;
            }

            if (empty($_POST['verified'])) {
                throw new InvalidArgumentException('Marque a opção Verificado para continuar.');
            }

            $user = panelAuthenticate(
                (string)($_POST['login'] ?? ''),
                (string)($_POST['password'] ?? '')
            );
            panelCreateLoginSession($user);

            $next = trim((string)($_GET['next'] ?? ''));
            if ($next === '' || preg_match('/^(?:https?:)?\/\//i', $next) || str_contains($next, '..')) {
                $next = 'dashboard.php';
            }
            if (!$loginSaasState['allowed']) $next = wsSaasLoginTarget($user);
            header('Location: ' . $next);
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$csrf = panelCsrfToken();
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#0c0e13">
<title><?= htmlspecialchars($brandName !== '' ? $brandName . ' — Login' : 'Login', ENT_QUOTES, 'UTF-8') ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
<link rel="stylesheet" href="assets/css/login.css?r22=1">
<link rel="stylesheet" href="assets/css/webstream-login.css?r22=1">
<link rel="stylesheet" href="assets/css/ws-functional-v3.css?r22=1">
<link rel="stylesheet" href="assets/css/ws-mega-login.css?r22=1">
<link rel="icon" href="<?= htmlspecialchars($brandLogo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<link rel="stylesheet" href="/assets/css/ws-reference-login-v4.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-auth-saas-r5.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-auth-stability-r6.css?r22=1">
<link rel="stylesheet" href="assets/css/ws-r9-login.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-r12.css?r22=1">
</head>
<body class="login-page ws-login-r5 ws-login-r9 <?= $wsMediaUrl !== '' ? 'has-login-media' : '' ?>" style="--webstream-login-bg: <?= htmlspecialchars($brandBg, ENT_QUOTES, 'UTF-8') ?>;">
<?php if ($wsMediaUrl !== '' && $wsMediaType === 'video'): ?>
<video class="ws-auth-media" autoplay muted loop playsinline preload="metadata" aria-hidden="true"><source src="<?=htmlspecialchars($wsMediaUrl, ENT_QUOTES, 'UTF-8')?>"></video>
<?php elseif ($wsMediaUrl !== '' && $wsMediaType === 'image'): ?>
<img class="ws-auth-media" src="<?=htmlspecialchars($wsMediaUrl, ENT_QUOTES, 'UTF-8')?>" alt="">
<?php endif; ?>
<div class="login-shell">
    <aside class="ws-login-intro" aria-label="<?= htmlspecialchars($brandName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
      <?php if ($showBranding): ?>
      <a href="/" class="ws-login-brand"><img src="<?= htmlspecialchars($brandLogo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="58" height="58"><span><?= htmlspecialchars($brandName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?php if ($loginAppearance['login_tagline'] !== ''): ?><small><?= htmlspecialchars($loginAppearance['login_tagline'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></small><?php endif; ?></span></a>
      <?php endif; ?>
      <div class="ws-r5-intro-content">
        <?php if ($loginShowRocket): ?>
        <img class="ws-r9-login-rocket" src="assets/img/ws-rocket-r7.svg" alt="Ilustração de um foguete" width="520" height="475" decoding="async">
        <?php endif; ?>
        <?php if ($loginAppearance['login_title'] !== ''): ?><h1><?= nl2br(htmlspecialchars($loginAppearance['login_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></h1><?php endif; ?>
        <?php if ($loginAppearance['login_description'] !== ''): ?><p><?= nl2br(htmlspecialchars($loginAppearance['login_description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></p><?php endif; ?>
        <div class="ws-r5-feature-grid" aria-label="Recursos do painel">
           <?php foreach (['clients' => 'users', 'reports' => 'chart-line', 'security' => 'shield-halved', 'support' => 'headset'] as $feature => $icon): ?>
           <?php if ($loginAppearance['login_feature_' . $feature] !== ''): ?>
           <div><i class="fa-solid fa-<?= $icon ?>" aria-hidden="true"></i><span><?= htmlspecialchars($loginAppearance['login_feature_' . $feature], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></div>
           <?php endif; ?>
           <?php endforeach; ?>
        </div>
      </div>
      <?php if ($loginAppearance['login_footer'] !== ''): ?><p class="ws-r5-intro-foot"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= htmlspecialchars($loginAppearance['login_footer'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
    </aside>
    <main class="login-card"><div class="ws-login-welcome">
       <?php if ($showBranding): ?><div class="ws-r5-welcome-brand"><img src="<?= htmlspecialchars($brandLogo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="54" height="54"><strong><?= htmlspecialchars($brandName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong></div><?php endif; ?>
       <?php if ($loginAppearance['login_access_title'] !== ''): ?><p class="ws-r5-access-title"><?= htmlspecialchars($loginAppearance['login_access_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
       <?php if ($loginAppearance['login_welcome_title'] !== ''): ?><h2><?= htmlspecialchars($loginAppearance['login_welcome_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h2><?php endif; ?>
       <?php if ($loginAppearance['login_welcome_message'] !== ''): ?><p><?= htmlspecialchars($loginAppearance['login_welcome_message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
    </div>

        <?php if ($setupAllowed): ?>
            <div class="login-alert setup-alert">
                <i class="fa-solid fa-shield-halved"></i>
                <span>Primeiro acesso: defina a senha do Super Admin.</span>
            </div>
        <?php elseif ($info !== ''): ?>
            <div class="login-alert <?= $maintenance ? 'maintenance-alert' : 'warning-alert' ?>">
                <?php if ($maintenance): ?><i class="fa-solid fa-screwdriver-wrench"></i><?php endif; ?>
                <span><?= htmlspecialchars($info, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <?php if ($maintenance): ?><div class="maintenance-superadmin-note">Modo manutenção ativo. Somente o Super Admin consegue entrar.</div><?php endif; ?>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="login-alert error-alert">
                <i class="fa-solid fa-circle-exclamation"></i>
                <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <?php if ($setupAllowed): ?>
            <form method="post" class="login-form" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="bootstrap">

                <label>
                    <span>Usuário</span>
                    <input type="text" name="username" placeholder="Usuário administrador" required>
                </label>

                <label>
                    <span>Nova senha</span>
                    <div class="password-control">
                        <input id="setupPassword" name="password" type="password" minlength="8" required autocomplete="new-password">
                        <button type="button" class="toggle-password" data-target="setupPassword" aria-label="Mostrar senha"><i class="fa-regular fa-eye"></i></button>
                    </div>
                </label>

                <label>
                    <span>Confirmar senha</span>
                    <div class="password-control">
                        <input id="setupConfirm" name="confirm_password" type="password" minlength="8" required autocomplete="new-password">
                        <button type="button" class="toggle-password" data-target="setupConfirm" aria-label="Mostrar senha"><i class="fa-regular fa-eye"></i></button>
                    </div>
                </label>

                <button class="continue-btn" type="submit">Criar acesso e continuar</button>
            </form>
        <?php elseif (!$firstAccess): ?>
            <form method="post" class="login-form" autocomplete="on">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="login">

                <label>
                    <span>Usuário ou E-mail</span>
                    <input name="login" value="<?= htmlspecialchars($loginValue, ENT_QUOTES, 'UTF-8') ?>" required autofocus autocomplete="username">
                </label>

                <label>
                    <span class="label-row"><span>Senha</span><a href="recuperar-senha.php">Esqueceu a senha?</a></span>
                    <div class="password-control">
                        <input id="loginPassword" name="password" type="password" required autocomplete="current-password">
                        <button type="button" class="toggle-password" data-target="loginPassword" aria-label="Mostrar senha"><i class="fa-regular fa-eye"></i></button>
                    </div>
                    <button type="button" class="show-password-text toggle-password" data-target="loginPassword">Mostrar senha</button>
                </label>

                <label class="verified-box">
                    <input type="checkbox" name="verified" value="1" checked>
                    <span>Verificado</span>
                </label>

                <button class="continue-btn" type="submit"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i> Entrar</button>
            </form>
        <?php endif; ?>

        <div class="login-foot">
          <?php if ($loginAppearance['login_protection_text'] !== ''): ?><span><i class="fa-solid fa-lock" aria-hidden="true"></i> <?= htmlspecialchars($loginAppearance['login_protection_text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span><?php endif; ?>
          <?php if ($loginAppearance['login_roles_text'] !== ''): ?><small><?= htmlspecialchars($loginAppearance['login_roles_text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></small><?php endif; ?>
          <p class="ws-r5-signup-link">Ainda não tem um painel? <a href="/cadastro">Cadastre-se</a></p>
        </div>
    </main>
</div>
<script>
document.querySelectorAll('.toggle-password').forEach(function(button){
    button.addEventListener('click', function(){
        var input = document.getElementById(button.dataset.target || '');
        if (!input) return;
        var showing = input.type === 'text';
        input.type = showing ? 'password' : 'text';
        document.querySelectorAll('[data-target="'+button.dataset.target+'"]').forEach(function(peer){
            if (peer.classList.contains('show-password-text')) peer.textContent = showing ? 'Mostrar senha' : 'Ocultar senha';
            var icon = peer.querySelector('i');
            if (icon) icon.className = showing ? 'fa-regular fa-eye' : 'fa-regular fa-eye-slash';
        });
    });
});
</script>
</body>
</html>
