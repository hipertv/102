<?php
declare(strict_types=1);

$pageTitle = 'Comprar Créditos';
$activeMenu = 'comprar_creditos';
$pageStyles = ['assets/css/credit-packages.css?v=20260831-r21'];
$pageScripts = ['assets/js/credit-packages.js?v=20260831-r21'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/credit_packages.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser) && !panelUserCan('credits.buy', $authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para comprar créditos.');
}

panelEnsureCreditPackagesSchema();
$packages = panelCreditPackages(true);
$isInfinite = panelIsSuperAdmin($authUser) || panelUserCan('credits.infinite', $authUser);
$csrf = panelCsrfToken();

$recentOrders = [];
if (!$isInfinite && (string)($authUser['account_type'] ?? '') === 'reseller') {
    $st = panelDb()->prepare("SELECT id,credits,total_amount,status,created_at
        FROM credit_purchase_orders WHERE reseller_id=:rid ORDER BY id DESC LIMIT 5");
    $st->execute([':rid' => (int)$authUser['account_id']]);
    $recentOrders = $st->fetchAll() ?: [];
}

require __DIR__ . '/includes/header.php';
?>
<section class="credit-purchase-page" data-credit-packages-page="purchase" data-csrf="<?= panelE($csrf) ?>">
    <?php if ($isInfinite): ?>
        <div class="credit-infinite-banner">
            <i class="fa-solid fa-infinity"></i>
            <div><strong>Sua conta possui créditos ilimitados</strong><span>Você não precisa comprar pacotes de créditos.</span></div>
        </div>
    <?php endif; ?>

    <?php if (!$packages): ?>
        <div class="credit-purchase-empty">
            <i class="fa-solid fa-wallet"></i>
            <strong>Nenhum pacote disponível</strong>
            <span>Assim que o Super Admin ativar um pacote, ele aparecerá aqui.</span>
        </div>
    <?php else: ?>
        <div class="credit-purchase-grid">
            <?php foreach ($packages as $index => $package): ?>
                <article class="credit-purchase-card <?= $index === 0 ? 'featured' : '' ?>">
                    <div class="credit-card-head">
                        <strong><?= number_format((int)$package['credits'], 0, ',', '.') ?> Créditos</strong>
                        <span>Total <?= panelE(panelCreditMoney((float)$package['total_amount'])) ?></span>
                    </div>
                    <div class="credit-card-price">
                        <strong><?= panelE(panelCreditMoney((float)$package['unit_price'])) ?></strong>
                        <span>cada crédito</span>
                    </div>
                    <button type="button" class="credit-buy-btn" data-buy-package="<?= (int)$package['id'] ?>" <?= $isInfinite ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-circle-dollar-to-slot"></i>
                        Comprar <?= number_format((int)$package['credits'], 0, ',', '.') ?> créditos por <?= panelE(panelCreditMoney((float)$package['total_amount'])) ?>
                    </button>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($recentOrders): ?>
        <div class="credit-orders-card">
            <div class="credit-orders-head"><strong>Pedidos recentes</strong><span>O saldo só é alterado depois da confirmação do pagamento.</span></div>
            <div class="credit-orders-list">
                <?php foreach ($recentOrders as $order): ?>
                    <div class="credit-order-row">
                        <span>#<?= (int)$order['id'] ?></span>
                        <strong><?= number_format((int)$order['credits'], 0, ',', '.') ?> créditos</strong>
                        <span><?= panelE(panelCreditMoney((float)$order['total_amount'])) ?></span>
                        <em class="<?= panelE((string)$order['status']) ?>"><?= panelE(ucfirst((string)$order['status'])) ?></em>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</section>

<div class="credit-confirm-modal" id="creditBuyModal" aria-hidden="true">
    <div class="credit-confirm-dialog">
        <div class="credit-modal-head"><strong>Confirmar compra</strong><button type="button" data-credit-buy-close><i class="fa-solid fa-xmark"></i></button></div>
        <div class="credit-confirm-body">
            <div class="credit-confirm-icon"><i class="fa-solid fa-coins"></i></div>
            <h2 id="creditBuyTitle">Comprar créditos</h2>
            <p id="creditBuySummary"></p>
            <div class="credit-confirm-note">O pedido será registrado como pendente. Os créditos só podem ser liberados após a confirmação do pagamento.</div>
            <div class="credit-modal-actions">
                <button type="button" class="secondary" data-credit-buy-close>Cancelar</button>
                <button type="button" class="primary" id="creditBuyConfirm">Confirmar pedido</button>
            </div>
        </div>
    </div>
</div>

<div class="credit-toast-wrap" id="creditToastWrap" aria-live="polite"></div>
<script>
window.WEBSTREAM_CREDIT_PACKAGES = {
    packages: <?= json_encode($packages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
    csrf: <?= json_encode($csrf, JSON_UNESCAPED_SLASHES) ?>,
    infinite: <?= $isInfinite ? 'true' : 'false' ?>
};
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
