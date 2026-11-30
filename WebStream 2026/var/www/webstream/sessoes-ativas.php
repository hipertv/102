<?php
declare(strict_types=1);
$pageTitle = 'Sessões Ativas';
$activeMenu = 'sessoes_ativas';
$pageStyles = ['assets/css/account.css?v=20260831-r22'];
$pageScripts = ['assets/js/account.js?v=20260831-r31'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/account.php';
panelStartSession();
$user = panelRequireLogin();
$sessions = panelAccountSessions($user);
$csrf = panelCsrfToken();
require __DIR__ . '/includes/header.php';
?>
<section class="account-page sessions-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="sessions-grid">
        <?php foreach ($sessions as $session): ?>
        <article class="session-card">
            <div class="session-device-icon"><i class="fa-solid <?= $session['device_label']==='Celular'?'fa-mobile-screen-button':'fa-desktop' ?>"></i></div>
            <div class="session-device-title"><strong><?= panelE((string)$session['os_label']) ?></strong><span><?= panelE((string)$session['device_label']) ?></span></div>
            <div class="session-details">
                <div><b>Sistema Operacional:</b><span><?= panelE((string)$session['os_label']) ?></span></div>
                <div><b>Navegador:</b><span><?= panelE((string)$session['browser_label']) ?></span></div>
                <div><b>Localização:</b><span><?= panelE((string)$session['country_label']) ?></span></div>
                <div><b>Logou às:</b><span><?= panelE((string)$session['created_at']) ?></span></div>
                <div><b>Última Atividade:</b><span><?= panelE((string)$session['last_seen_at']) ?></span></div>
                <div><b>Endereço IP:</b><span><?= panelE((string)$session['ip_address']) ?></span></div>
            </div>
            <div class="session-actions">
                <?php if (!empty($session['current'])): ?><span class="current-session">Sessão Atual</span>
                <?php else: ?><button type="button" data-terminate-session="<?= panelE((string)$session['session_hash']) ?>"><i class="fa-solid fa-right-from-bracket"></i> Encerrar sessão</button><?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </div>

</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
