<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/security.php';

$state = wsSaasAccessState();
if ($state['allowed']) { header('Location: /login.php'); exit; }
$empresa = panelBrandName();
$logoLight = panelBrandLogoUrl('light');
$logoDark = panelBrandLogoUrl('dark');
$user = panelCurrentUser(false);
$isOwner = $user && panelIsSuperAdmin($user) && whiteLabelCurrentTenantId() > 0;
$isReseller = $user && !$isOwner;
$canRenew = in_array($state['reason'], ['expired', 'unconfigured'], true);
$plans = $canRenew ? wsSaasPlans() : [];
$title = $state['reason'] === 'expired'
    ? ($state['is_trial'] ? 'Seu teste terminou' : 'Sua assinatura venceu')
    : ($canRenew ? 'Regularize seu painel' : 'Acesso suspenso');
$contact = trim(panelGlobalSetting('general.whatsapp_url', ''));
if (!filter_var($contact, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($contact, PHP_URL_SCHEME)), ['https', 'http'], true)) $contact = '';
$loginUrl = $isReseller ? '/logout.php' : '/login.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
http_response_code(403);
?>
<!doctype html>
<html lang="pt-BR" data-ws-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=htmlspecialchars($title . ' — ' . $empresa, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></title>
<script>try{document.documentElement.dataset.wsTheme=localStorage.getItem('webstream.theme')==='dark'?'dark':'light'}catch(e){}</script>
<link rel="stylesheet" href="/assets/css/ws-r11-subscription.css?r22=1">
<link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head>
<body class="ws11-subscription-page">
<main class="ws11-subscription-shell">
    <header class="ws11-subscription-header">
        <div class="ws11-brand">
            <img class="ws11-logo-light" src="/<?=htmlspecialchars($logoLight, ENT_QUOTES, 'UTF-8')?>" alt="" width="140" height="44">
            <img class="ws11-logo-dark" src="/<?=htmlspecialchars($logoDark, ENT_QUOTES, 'UTF-8')?>" alt="" width="140" height="44">
            <span><?=htmlspecialchars($empresa, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></span>
        </div>
        <a class="ws11-text-link" href="<?=$loginUrl?>"><?=$isReseller ? 'Trocar de conta' : 'Voltar ao login'?></a>
    </header>
    <div class="ws11-subscription-layout<?=$canRenew ? '' : ' is-administrative'?>">
        <section class="ws11-subscription-summary" aria-labelledby="suspensionTitle">
            <span class="ws11-status is-warning"><?=$canRenew ? 'Renovação disponível' : 'Suspenso pela administração'?></span>
            <h1 id="suspensionTitle"><?=htmlspecialchars($title, ENT_QUOTES, 'UTF-8')?></h1>
            <?php if ($canRenew): ?>
                <p>Escolha um plano para continuar com seu painel. O acesso é liberado automaticamente após a confirmação do pagamento.</p>
                <?php if ((int)($state['expires_at'] ?? 0) > 0): ?>
                    <dl class="ws11-subscription-details"><div><dt>Vencimento</dt><dd><?=htmlspecialchars(date('d/m/Y H:i', (int)$state['expires_at']), ENT_QUOTES, 'UTF-8')?></dd></div></dl>
                <?php endif; ?>
                <?php if (!$isOwner): ?><p class="ws11-account-note">A renovação deve ser feita pela conta responsável pelo painel.</p><?php endif; ?>
            <?php else: ?>
                <p>A liberação deste painel depende da administração do aluguel. Entre em contato com o atendimento para regularizar o acesso.</p>
                <p class="ws11-account-note">Um pagamento não remove uma suspensão administrativa.</p>
            <?php endif; ?>
            <div class="ws11-summary-actions">
                <?php if ($contact !== ''): ?><a class="ws11-button is-secondary" href="<?=htmlspecialchars($contact, ENT_QUOTES, 'UTF-8')?>" target="_blank" rel="noopener noreferrer">Falar com o atendimento</a><?php endif; ?>
                <?php if (!$isOwner): ?><a class="ws11-button<?=$contact !== '' ? ' is-quiet' : ''?>" href="<?=$loginUrl?>"><?=$isReseller ? 'Entrar com a conta responsável' : 'Entrar como responsável'?></a><?php endif; ?>
                <?php if ($isOwner): ?><a class="ws11-text-link" href="/renovar-assinatura.php">Ver minha assinatura</a><?php endif; ?>
            </div>
        </section>
        <?php if ($canRenew): ?>
        <section class="ws11-subscription-plans" aria-labelledby="plansTitle">
            <div class="ws11-plans-heading"><span class="ws11-eyebrow">CONTINUE COM SEU PAINEL</span><h2 id="plansTitle">Planos disponíveis</h2><p>Valores publicados pela administração.</p></div>
            <div class="ws11-plan-grid">
                <?php foreach ($plans as $plan): $regular = (int)$plan['amount_cents']; $sale = wsUpgradePlanPrice($plan); ?>
                <article class="ws11-plan-card">
                    <h3><?=htmlspecialchars((string)$plan['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></h3>
                    <div class="ws11-plan-pricing">
                        <?php if ($sale < $regular): ?><span class="ws11-regular-price"><s>R$ <?=number_format($regular / 100, 2, ',', '.')?></s><span><?=wsUpgradeDiscountForPlan((int)$plan['id'])?>% de desconto</span></span><?php endif; ?>
                        <strong class="ws11-price">R$ <?=number_format($sale / 100, 2, ',', '.')?></strong>
                        <span class="ws11-plan-duration"><?= (int)$plan['duration_days'] ?> dias de acesso</span>
                    </div>
                    <p class="ws11-plan-description"><?=htmlspecialchars((string)$plan['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></p>
                    <a class="ws11-button" href="<?=$isReseller ? '/logout.php' : '/renovar-assinatura.php?plano=' . (int)$plan['id']?>"><?=$isOwner ? 'Renovar este plano' : 'Entrar para renovar'?></a>
                </article>
                <?php endforeach; ?>
            </div>
            <?php if (!$plans): ?><div class="ws11-empty">Nenhum plano está publicado no momento. Consulte a administração para renovar seu painel.</div><?php endif; ?>
            <p class="ws11-payment-note">A renovação ocorre após a confirmação do pagamento. Nenhuma cobrança é feita ao abrir esta página.</p>
        </section>
        <?php endif; ?>
    </div>
    <footer class="ws11-subscription-footer">Seu painel e seus dados permanecem preservados durante a suspensão.</footer>
</main>
</body>
</html>
