<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/ws_saas_billing.php';
$user = wsSaasRequireOwner();
$tenantId = whiteLabelCurrentTenantId();
$sub = wsSaasSubscription($tenantId);
$plans = wsSaasPlans();
$access = wsSaasAccessState();
$administrative = $access['reason'] === 'blocked';
$error = '';
$order = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!panelCheckCsrf((string)($_POST['_csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Atualize e tente novamente.');
        if ($administrative) throw new RuntimeException('Este painel foi suspenso pela administração. Entre em contato com o atendimento para liberar o acesso.');
        $order = wsSaasCreateInvoice($tenantId, (int)($_POST['plan_id'] ?? 0));
    } catch (Throwable $e) { $error = $e->getMessage(); }
}
$currentPlan = null;
if ($sub && (int)$sub['plan_id'] > 0) {
    $s = panelDb()->prepare('SELECT name FROM ws_saas_plans WHERE id=?');
    $s->execute([(int)$sub['plan_id']]);
    $currentPlan = (string)($s->fetchColumn() ?: 'Plano contratado');
}
$valid = (int)($sub['expires_at'] ?? 0);
$isTrial = (bool)$access['is_trial'];
$status = $access['allowed'] ? ($isTrial ? 'Em teste grátis' : 'Assinatura ativa') : ($administrative ? 'Suspenso pela administração' : ($access['reason'] === 'unconfigured' ? 'Sem prazo cadastrado' : 'Assinatura vencida'));
$remaining = $valid > time() ? (int)ceil(($valid - time()) / 86400) : 0;
$empresa = panelBrandName();
$logoLight = panelBrandLogoUrl('light');
$logoDark = panelBrandLogoUrl('dark');
$contact = trim(panelGlobalSetting('general.whatsapp_url', ''));
if (!filter_var($contact, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($contact, PHP_URL_SCHEME)), ['https', 'http'], true)) $contact = '';
$selectedPlan = (int)($_GET['plano'] ?? 0);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$pageTitle='Minha assinatura';$activeMenu='ws_subscription';$pageStyles=['assets/css/ws-r11-subscription.css'];
require __DIR__.'/includes/header.php';
?>
<main class="ws11-subscription-shell">
    <header class="ws11-subscription-header">
        <a class="ws11-brand" href="/dashboard.php">
            <img class="ws11-logo-light" src="/<?=htmlspecialchars($logoLight, ENT_QUOTES, 'UTF-8')?>" alt="" width="140" height="44">
            <img class="ws11-logo-dark" src="/<?=htmlspecialchars($logoDark, ENT_QUOTES, 'UTF-8')?>" alt="" width="140" height="44">
            <span><?=htmlspecialchars($empresa, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></span>
        </a>
        <nav aria-label="Acesso ao painel"><a class="ws11-text-link" href="/dashboard.php">Acessar painel</a><a class="ws11-text-link" href="/logout.php">Sair</a></nav>
    </header>
    <div class="ws11-subscription-layout">
        <section class="ws11-subscription-summary" aria-labelledby="subscriptionTitle">
            <span class="ws11-status<?=$access['allowed'] ? ' is-active' : ' is-warning'?>"><?=htmlspecialchars($status, ENT_QUOTES, 'UTF-8')?></span>
            <h1 id="subscriptionTitle"><?=$access['allowed'] ? 'Minha assinatura' : ($administrative ? 'Acesso suspenso' : 'Renove seu painel')?></h1>
            <p><?=$administrative ? 'Entre em contato com a administração do aluguel para regularizar seu acesso.' : 'Escolha o período desejado. Seu painel é liberado automaticamente após a confirmação do pagamento.'?></p>
            <dl class="ws11-subscription-details">
                <div><dt>Plano atual</dt><dd><?=htmlspecialchars($currentPlan ?: ($isTrial ? 'Teste grátis' : 'Período administrado'), ENT_QUOTES, 'UTF-8')?></dd></div>
                <div><dt>Vencimento</dt><dd><?=$valid > 0 ? htmlspecialchars(date('d/m/Y H:i', $valid), ENT_QUOTES, 'UTF-8') : 'A confirmar'?></dd></div>
                <div><dt>Tempo restante</dt><dd><?=$remaining > 0 ? $remaining . ' dia(s)' : 'Vencido / não definido'?></dd></div>
            </dl>
            <?php if ($administrative): ?><p class="ws11-account-note">Um pagamento não remove uma suspensão administrativa.</p><?php endif; ?>
            <div class="ws11-summary-actions">
                <a class="ws11-button is-secondary" href="/dashboard.php">Conferir acesso ao painel</a>
                <?php if ($contact !== ''): ?><a class="ws11-text-link" href="<?=htmlspecialchars($contact, ENT_QUOTES, 'UTF-8')?>" target="_blank" rel="noopener noreferrer">Falar com o atendimento</a><?php endif; ?>
            </div>
        </section>
        <section class="ws11-subscription-plans" aria-labelledby="plansTitle">
            <div class="ws11-plans-heading"><span class="ws11-eyebrow">ESCOLHA SEU PERÍODO</span><h2 id="plansTitle">Planos disponíveis</h2><p>Valores publicados pela administração.</p></div>
            <?php if ($error !== ''): ?><div class="ws11-alert is-error" role="alert"><?=htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></div><?php endif; ?>
            <?php if ($order): ?><div class="ws11-alert is-success" role="status"><strong>Cobrança preparada.</strong> <a href="/pagar/<?=htmlspecialchars((string)$order['public_token'], ENT_QUOTES, 'UTF-8')?>">Abrir pagamento seguro</a>. O acesso será liberado após a confirmação do pagamento.</div><?php endif; ?>
            <div class="ws11-plan-grid">
                <?php foreach ($plans as $plan): $regular = (int)$plan['amount_cents']; $sale = wsUpgradePlanPrice($plan); ?>
                <form method="post" class="ws11-plan-card<?=$selectedPlan === (int)$plan['id'] ? ' is-selected' : ''?>">
                    <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8')?>">
                    <input type="hidden" name="plan_id" value="<?=(int)$plan['id']?>">
                    <h3><?=htmlspecialchars(wsV17Period((int)$plan['duration_days']).' · '.$plan['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></h3>
                    <div class="ws11-plan-pricing">
                        <?php if ($sale < $regular): ?><span class="ws11-regular-price"><s>R$ <?=number_format($regular / 100, 2, ',', '.')?></s><span><?=wsUpgradeDiscountForPlan((int)$plan['id'])?>% de desconto</span></span><?php endif; ?>
                        <strong class="ws11-price">R$ <?=number_format($sale / 100, 2, ',', '.')?></strong>
                        <span class="ws11-plan-duration"><?= (int)$plan['duration_days'] ?> dias de acesso</span>
                    </div>
                    <p class="ws11-plan-description"><?=htmlspecialchars((string)$plan['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></p>
                    <button class="ws11-button" type="submit"<?=$administrative ? ' disabled' : ''?>><?=$administrative ? 'Liberação administrativa' : 'Gerar cobrança Pix'?></button>
                </form>
                <?php endforeach; ?>
            </div>
            <?php if (!$plans): ?><div class="ws11-empty">Nenhum plano está publicado no momento. Consulte a administração para renovar seu painel.</div><?php endif; ?>
            <p class="ws11-payment-note"><?=$administrative ? 'A renovação está indisponível enquanto houver uma suspensão administrativa.' : 'A validade é acrescentada ao maior prazo entre o vencimento atual e a confirmação do pagamento.'?></p>
        </section>
    </div>
    <footer class="ws11-subscription-footer">Seu painel, clientes e configurações continuam preservados.</footer>
</main>
<?php require __DIR__.'/includes/footer.php'; ?>
