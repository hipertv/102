<?php
declare(strict_types=1);

$pageTitle = 'Vendas de Créditos';
$activeMenu = 'vendas_creditos';
$pageStyles = ['assets/css/financeiro.css?v=20260831-r38'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/finance.php';

panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserCan('credits.view_transactions', $user)) {
    http_response_code(403);
    exit('Você não tem permissão para visualizar vendas de créditos.');
}

$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'status' => trim((string)($_GET['status'] ?? '')),
    'period' => (string)($_GET['period'] ?? '30'),
    'date_from' => trim((string)($_GET['date_from'] ?? '')),
    'date_to' => trim((string)($_GET['date_to'] ?? '')),
    'reseller_id' => (int)($_GET['reseller_id'] ?? 0),
];

$filters['reseller_id'] = panelFinanceAllowedResellerId($user, $filters['reseller_id'], true);
$resellers = panelFinanceScopeResellers($user, true);
$rows = panelFinanceCreditOrdersAdvanced($user, $filters);
$last30Rows = panelFinanceCreditOrdersAdvanced($user, [
    'q' => $filters['q'],
    'status' => $filters['status'],
    'reseller_id' => $filters['reseller_id'],
    'period' => '30',
]);

if ((string)($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="vendas-creditos.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Revenda','Número do Pedido','Data da Compra','Situação','Data de Pagamento','Forma de Pagamento','ID da Transação','Créditos','Valor Unitário','Total'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [
            (string)($r['reseller_username'] ?? '—'),
            (string)($r['id'] ?? ''),
            !empty($r['created_at']) ? date('d/m/Y H:i:s', strtotime((string)$r['created_at'])) : '',
            (string)($r['status'] ?? ''),
            ((string)($r['status'] ?? '') === 'paid' && !empty($r['updated_at'])) ? date('d/m/Y H:i:s', strtotime((string)$r['updated_at'])) : '',
            (string)($r['provider'] ?? '—'),
            (string)($r['provider_reference'] ?? ''),
            (int)($r['credits'] ?? 0),
            number_format((float)($r['unit_price'] ?? 0), 2, ',', '.'),
            number_format((float)($r['total_amount'] ?? 0), 2, ',', '.'),
        ], ';');
    }
    fclose($out);
    exit;
}

$totalSelected = array_sum(array_map(static fn(array $r): float => (float)($r['total_amount'] ?? 0), $rows));
$totalLast30 = array_sum(array_map(static fn(array $r): float => (float)($r['total_amount'] ?? 0), $last30Rows));
$orderCount = count($rows);
$dailySeries = panelFinanceGroupByDay($last30Rows, 'created_at', 'total_amount', 30);
$monthlySeries = panelFinanceGroupByMonth($rows, 'created_at', 'total_amount');

function financeStatusLabel(string $status): string {
    return [
        'pending' => 'Aguardando Pagamento',
        'paid' => 'Pago',
        'cancelled' => 'Cancelado',
        'failed' => 'Falhou',
    ][$status] ?? ucfirst($status);
}

$queryCsv = $_GET;
$queryCsv['export'] = 'csv';
require __DIR__ . '/includes/header.php';
?>
<section class="finance-page">
    <div class="finance-header">
        <div>
            <span class="eyebrow">Financeiro</span>
            <h1>Vendas de Créditos</h1>
            <p>Página no layout oficial para exibir as vendas de créditos com os dados reais do cliente e da sua árvore.</p>
        </div>
    </div>

    <div class="finance-hero-grid">
        <article class="finance-chart-card">
            <div class="finance-chart-top">
                <div class="finance-mini-icon"><i class="fa-solid fa-money-bill-wave"></i></div>
                <div class="finance-kpi">
                    <strong>R$ <?= number_format($totalLast30, 2, ',', '.') ?></strong>
                    <span>Últimos 30 Dias</span>
                </div>
            </div>
            <div class="finance-chart-wrap"><canvas id="creditLast30Chart" class="finance-chart-canvas"></canvas></div>
        </article>

        <article class="finance-chart-card">
            <div class="finance-chart-top">
                <div class="finance-mini-icon"><i class="fa-solid fa-chart-line"></i></div>
                <div class="finance-kpi">
                    <strong>R$ <?= number_format($totalSelected, 2, ',', '.') ?></strong>
                    <span>Total para o período selecionado por mês</span>
                </div>
            </div>
            <div class="finance-chart-wrap"><canvas id="creditMonthlyChart" class="finance-chart-canvas"></canvas></div>
        </article>
    </div>

    <form method="get" class="finance-filter-card">
        <div class="finance-filter-grid">
            <div class="finance-field">
                <label>Situação</label>
                <select name="status">
                    <option value="">Todas</option>
                    <option value="pending" <?= $filters['status']==='pending' ? 'selected' : '' ?>>Aguardando Pagamento</option>
                    <option value="paid" <?= $filters['status']==='paid' ? 'selected' : '' ?>>Pago</option>
                    <option value="cancelled" <?= $filters['status']==='cancelled' ? 'selected' : '' ?>>Cancelado</option>
                    <option value="failed" <?= $filters['status']==='failed' ? 'selected' : '' ?>>Falhou</option>
                </select>
            </div>
            <div class="finance-field">
                <label>Revendas</label>
                <select name="reseller_id">
                    <option value="0">Todas</option>
                    <?php foreach ($resellers as $reseller): ?>
                        <option value="<?= (int)$reseller['id'] ?>" <?= $filters['reseller_id']===(int)$reseller['id'] ? 'selected' : '' ?>><?= panelE(str_repeat('— ', max(0, (int)($reseller['depth'] ?? 0))) . (string)$reseller['username']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="finance-field">
                <label>Pesquisar</label>
                <input type="text" name="q" value="<?= panelE($filters['q']) ?>" placeholder="Revenda, pedido ou transação">
            </div>
            <div class="finance-field">
                <label>Período</label>
                <select name="period">
                    <option value="7" <?= $filters['period']==='7' ? 'selected' : '' ?>>Últimos 7 dias</option>
                    <option value="30" <?= $filters['period']==='30' ? 'selected' : '' ?>>Últimos 30 dias</option>
                    <option value="90" <?= $filters['period']==='90' ? 'selected' : '' ?>>Últimos 90 dias</option>
                    <option value="365" <?= $filters['period']==='365' ? 'selected' : '' ?>>Últimos 12 meses</option>
                    <option value="all" <?= $filters['period']==='all' ? 'selected' : '' ?>>Todo o período</option>
                </select>
            </div>
            <div class="finance-field">
                <label>Data</label>
                <div class="finance-date-range">
                    <input type="date" name="date_from" value="<?= panelE($filters['date_from']) ?>">
                    <input type="date" name="date_to" value="<?= panelE($filters['date_to']) ?>">
                </div>
            </div>
            <div class="finance-actions">
                <button type="submit" class="finance-btn"><i class="fa-solid fa-filter"></i> Filtrar</button>
                <a class="finance-btn-ghost" href="?<?= panelE(http_build_query($queryCsv)) ?>"><i class="fa-solid fa-file-export"></i> Exportar</a>
                <a class="finance-btn-secondary" href="vendas-creditos.php"><i class="fa-solid fa-eraser"></i> Limpar Filtro</a>
            </div>
        </div>
    </form>

    <section class="finance-table-card">
        <div class="finance-table-header">
            <div>
                <h2>Pedidos de Créditos</h2>
                <span><?= $orderCount ?> registro(s) encontrado(s)</span>
            </div>
            <div class="finance-note">Mostrando os dados reais já registrados no painel.</div>
        </div>
        <div class="finance-table-wrap">
            <div class="finance-table">
                <div class="finance-row credit finance-head">
                    <span>Revenda</span>
                    <span>Número do Pedido</span>
                    <span>Data da Compra</span>
                    <span>Situação</span>
                    <span>Data de Pagamento</span>
                    <span>Forma de Pagamento</span>
                    <span>ID da Transação</span>
                </div>
                <?php foreach ($rows as $r): ?>
                    <?php $status = (string)($r['status'] ?? 'pending'); ?>
                    <div class="finance-row credit">
                        <span data-label="Revenda"><b><?= panelE((string)($r['reseller_username'] ?? '—')) ?></b></span>
                        <span data-label="Número do Pedido"><?= (int)($r['id'] ?? 0) ?></span>
                        <span data-label="Data da Compra"><?= !empty($r['created_at']) ? panelE(date('d/m/Y, H:i:s', strtotime((string)$r['created_at']))) : '—' ?></span>
                        <span data-label="Situação"><i class="finance-status <?= panelE($status) ?>"><?= panelE(financeStatusLabel($status)) ?></i></span>
                        <span data-label="Data de Pagamento"><?= ($status === 'paid' && !empty($r['updated_at'])) ? panelE(date('d/m/Y, H:i:s', strtotime((string)$r['updated_at']))) : '--' ?></span>
                        <span data-label="Forma de Pagamento"><?= panelE((string)($r['provider'] ?: 'Manual')) ?></span>
                        <span data-label="ID da Transação"><?= panelE((string)($r['provider_reference'] ?: '—')) ?></span>
                    </div>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <div class="finance-empty">Nenhuma venda de créditos encontrada com os filtros informados.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="finance-summary-strip">
            <span>Total de pedidos: <strong><?= $orderCount ?></strong></span>
            <span>Total financeiro: <strong>R$ <?= number_format($totalSelected, 2, ',', '.') ?></strong></span>
        </div>
    </section>
</section>
<script>
(() => {
    const buildCurrencyTicks = (value) => 'R$ ' + Number(value || 0).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const baseOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {legend: {display: false}},
        scales: {
            x: {ticks: {color: '#9ea7ba'}, grid: {display: false}},
            y: {ticks: {color: '#9ea7ba', callback: buildCurrencyTicks}, grid: {color: 'rgba(255,255,255,.07)'}}
        }
    };

    new Chart(document.getElementById('creditLast30Chart'), {
        type: 'line',
        data: {
            labels: <?= json_encode(array_keys($dailySeries), JSON_UNESCAPED_UNICODE) ?>,
            datasets: [{
                data: <?= json_encode(array_values($dailySeries)) ?>,
                borderColor: '#18d58c',
                backgroundColor: 'rgba(24,213,140,.18)',
                fill: true,
                tension: .35,
                pointRadius: 2,
                pointBackgroundColor: '#18d58c'
            }]
        },
        options: baseOptions
    });

    new Chart(document.getElementById('creditMonthlyChart'), {
        type: 'line',
        data: {
            labels: <?= json_encode(array_keys($monthlySeries), JSON_UNESCAPED_UNICODE) ?>,
            datasets: [{
                data: <?= json_encode(array_values($monthlySeries)) ?>,
                borderColor: '#18d58c',
                backgroundColor: 'rgba(24,213,140,.20)',
                fill: true,
                tension: .35,
                pointRadius: 0
            }]
        },
        options: baseOptions
    });
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
