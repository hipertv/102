</main>

</div>

<?php
$panelReferralWelcome = null;
try {
    require_once __DIR__ . '/referrals.php';
    $currentFooterUser = panelCurrentUser(false);
    if ($currentFooterUser) {
        $panelReferralWelcome = panelReferralWelcomeData($currentFooterUser);
    }
} catch (Throwable $e) {
    $panelReferralWelcome = null;
}
?>
<?php
$panelMonthlyReminder = null;
try {
    require_once __DIR__ . '/monthly.php';
    $footerUser = panelCurrentUser(false);
    if ($footerUser) $panelMonthlyReminder = panelMonthlyUnreadReminder($footerUser);
} catch (Throwable $e) { $panelMonthlyReminder = null; }
?>
<?php if ($panelMonthlyReminder): ?>
<link rel="stylesheet" href="assets/css/monthly.css?r22=1">
<div class="monthly-reminder-overlay" id="monthlyReminderOverlay" role="dialog" aria-modal="true">
  <div class="monthly-reminder-dialog">
    <div class="mr-icon"><i class="fa-solid fa-bell"></i></div>
    <h2>Lembrete de Mensalidade</h2>
    <p><?= nl2br(panelE((string)$panelMonthlyReminder['message'])) ?></p>
    <small>Enviado em <?= panelE(date('d/m/Y H:i', strtotime((string)$panelMonthlyReminder['created_at']))) ?></small>
    <button type="button" class="btn-primary" id="monthlyReminderDismiss">Entendi</button>
  </div>
</div>
<script>
(()=>{const b=document.getElementById('monthlyReminderDismiss');if(!b)return;b.addEventListener('click',async()=>{b.disabled=true;const fd=new FormData();fd.append('action','dismiss_reminder');fd.append('reminder_id',<?= (int)$panelMonthlyReminder['reminder_id'] ?>);fd.append('csrf',<?= json_encode(panelCsrfToken()) ?>);try{await fetch('mensalista_api.php',{method:'POST',body:fd,credentials:'same-origin'});}catch(e){}document.getElementById('monthlyReminderOverlay')?.remove();});})();
</script>
<?php endif; ?>

<?php if ($panelReferralWelcome): ?>
<div class="referral-welcome-overlay" id="referralWelcomeOverlay" role="dialog" aria-modal="true" aria-labelledby="referralWelcomeTitle">
    <div class="referral-welcome-dialog">
        <div class="referral-welcome-badge"><i class="fa-solid fa-sparkles"></i> PRIMEIRO ACESSO</div>
        <h2 id="referralWelcomeTitle">Bem-vindo ao seu painel</h2>
        <p class="referral-welcome-intro">O responsável pela sua conta deixou uma mensagem para você.</p>
        <div class="referral-welcome-message" id="referralWelcomeMessage"><?= nl2br(panelE((string)$panelReferralWelcome['rendered_message'])) ?></div>
        <div class="referral-welcome-actions">
            <button type="button" class="welcome-delete-btn" id="deleteReferralWelcome"><i class="fa-regular fa-trash-can"></i> Excluir</button>
            <button type="button" class="welcome-copy-btn" id="copyReferralWelcome"><i class="fa-regular fa-copy"></i> Copiar</button>
        </div>
        <small class="referral-welcome-note">Ao copiar ou excluir, esta mensagem deixa de aparecer nas próximas entradas.</small>
    </div>
</div>
<script>
window.WEBSTREAM_REFERRAL_WELCOME = {
    csrf: <?= json_encode(panelCsrfToken(), JSON_UNESCAPED_SLASHES) ?>,
    text: <?= json_encode((string)$panelReferralWelcome['rendered_message'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
};
</script>
<?php endif; ?>

<?php if (($activeMenu ?? '') === 'dashboard'): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<?php endif; ?>
<script src="<?=panelE(wsAssetVersion('assets/js/api-safe.js'))?>"></script>
<script src="<?=panelE(wsAssetVersion('assets/js/panel.js?v=20261114-r11'))?>"></script>
<?php if (!empty($pageScripts) && is_array($pageScripts)): ?>
    <?php foreach ($pageScripts as $script): ?>
        <?php
        $scriptUrl = (string)$script;
        if (!preg_match('~^https?://~i', $scriptUrl)) {
            $scriptUrl = wsAssetVersion($scriptUrl);
        }
        ?>
        <script src="<?= panelE($scriptUrl) ?>"></script>
    <?php endforeach; ?>
<?php endif; ?>
<script src="<?=panelE(wsAssetVersion('assets/js/webstream-ui.js'))?>" defer></script>
<?php
$wsNewsLatest = null;
try {
    require_once __DIR__ . '/ws_upgrade.php';
    $wsNewsItems = wsUpgradeNews(1);
    $wsNewsLatest = $wsNewsItems[0] ?? null;
} catch (Throwable $e) { $wsNewsLatest = null; }
?>
<footer class="ws-news-footer"><span class="ws12-credit">Desenvolvido por WebStream</span> · <a href="<?=panelE(panelLocalUrl('novidades.php'))?>">Novidades do WebStream</a></footer>
<?php if ($wsNewsLatest && ($activeMenu ?? '') !== 'ws_news'): ?>
<div class="ws-news-popup" data-ws-news-popup hidden aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="wsNewsTitle">
 <div class="ws-news-popup-content" tabindex="-1"><button type="button" class="ws18-popup-close" aria-label="Fechar comunicado" data-ws-news-dismiss>×</button><small>COMUNICADO OFICIAL · WEBSTREAM</small>
 <h2 id="wsNewsTitle"><?=panelE((string)$wsNewsLatest['title'])?></h2>
 <p><?=nl2br(panelE((string)$wsNewsLatest['body']))?></p>
 <div class="ws-news-popup-actions"><a href="<?=panelE(panelLocalUrl('novidades.php'))?>">Ver todas as novidades</a><button type="button" data-ws-news-dismiss>Entendi</button></div>
 </div>
</div>
<script>
(()=>{const popup=document.querySelector('[data-ws-news-popup]');if(!popup)return;
 const key='ws-news-seen-<?= (int)$wsNewsLatest['id'] ?>';
 try { if(localStorage.getItem(key)==='1')return; }catch(e){}
 const opener=document.activeElement;
 const close=()=>{popup.hidden=true;popup.setAttribute('aria-hidden','true');try{localStorage.setItem(key,'1')}catch(e){};opener?.focus?.();};
 popup.hidden=false;popup.setAttribute('aria-hidden','false');
 popup.querySelector('.ws-news-popup-content')?.focus();
 popup.querySelectorAll('[data-ws-news-dismiss]').forEach(button=>button.addEventListener('click',close));
 popup.addEventListener('click',event=>{if(event.target===popup)close()});
 document.addEventListener('keydown',event=>{if(!popup.hidden&&event.key==='Escape')close()});
})();
</script>
<?php endif; ?>
<!-- Correção visual R6; ao final do documento para vencer CSS específico da página. -->
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-r6-global.css'))?>">
<!-- WebStream R8: contraste por tema, apenas no conteúdo; menu e scripts preservados. -->
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-r8-contrast.css'))?>">
<!-- R9: acabamento somente no conteúdo; navegação e lógica existentes preservadas. -->
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-r9-internal.css'))?>">
<?php if (($activeMenu ?? '') === 'dashboard'): ?>
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-r9-dashboard.css'))?>">
<?php endif; ?>
<!-- R11: marca horizontal e paleta escura alinhada ao menu. -->
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-r11-theme.css'))?>">
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-r12.css'))?>">
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-v18-news.css'))?>">
<?php if(!empty($_SESSION['ws_r12_flash'])):?><div hidden data-ws12-flash><?=panelE((string)$_SESSION['ws_r12_flash'])?></div><?php unset($_SESSION['ws_r12_flash']);endif;?>
<script src="<?=panelE(wsAssetVersion('assets/js/ws-r12.js'))?>"></script>
<?php if(($activeMenu??'')==='servidores'):?><link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-servers-v17.css'))?>"><?php endif;?>
<link rel="stylesheet" href="/assets/css/ws-news-v19.css?v=19">
<style id="WS-FUNDO-MENU-FINAL-071A33">
html body[data-ws-page] aside#sidebar.sidebar {
    background: #071a33 !important;
    background-color: #071a33 !important;
    background-image: none !important;
}
html body[data-ws-page] aside#sidebar.sidebar .sidebar-head,
html body[data-ws-page] aside#sidebar.sidebar .sidebar-scroll {
    background: transparent !important;
    background-image: none !important;
}
</style>
<style><?php readfile(__DIR__.'/../assets/css/ws-r22-ui.css'); ?></style>
<?php if (in_array($activeMenu ?? '', ['dashboard', 'clientes', 'servidores', 'planos'], true)): ?>
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/access-panel.css'))?>">
<?php endif; ?>
</body>
</html>
