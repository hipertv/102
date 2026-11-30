<?php
declare(strict_types=1);

$pageTitle = 'Renovações de Clientes';
$activeMenu = 'renovacoes_clientes';
$pageStyles = ['assets/css/financeiro.css?v=20260831-r38'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/finance.php';

panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserHasAnyPermission(['clients.edit_expiry','clients.edit_any','clients.edit_all_clients_resellers'], $user)) {
    http_response_code(403);
    exit('Você não tem permissão para visualizar renovações de clientes.');
}

$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'period' => (string)($_GET['period'] ?? '30'),
    'date_from' => trim((string)($_GET['date_from'] ?? '')),
    'date_to' => trim((string)($_GET['date_to'] ?? '')),
    'reseller_id' => (int)($_GET['reseller_id'] ?? 0),
    'plan_id' => (int)($_GET['plan_id'] ?? 0),
];

$filters['reseller_id'] = panelFinanceAllowedResellerId($user, $filters['reseller_id'], true);
$resellers = panelFinanceScopeResellers($user, true);
$plans = panelFinancePlansScope($user);
$planIds = array_map(static fn(array $p): int => (int)($p['id'] ?? 0), $plans);
if ($filters['plan_id'] > 0 && !in_array($filters['plan_id'], $planIds, true)) $filters['plan_id'] = 0;

$rows = panelFinanceClientRenewalsAdvanced($user, $filters);
$last30Rows = panelFinanceClientRenewalsAdvanced($user, [
    'q' => $filters['q'],
    'reseller_id' => $filters['reseller_id'],
    'plan_id' => $filters['plan_id'],
    'period' => '30',
]);
$forecastRows = panelFinanceClientRenewalForecast($user, [
    'reseller_id' => $filters['reseller_id'],
    'plan_id' => $filters['plan_id'],
]);

if ((string)($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="renovacoes-clientes.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Cliente','Revenda','Servidor','Plano','Vencimento Anterior','Novo Vencimento','Valor','Data'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [
            (string)($r['username'] ?? ''),
            (string)($r['reseller_username'] ?? '—'),
            (string)($r['server_name'] ?? '—'),
            (string)($r['plan_name'] ?? '—'),
            !empty($r['old_expires_at']) ? date('d/m/Y H:i:s', strtotime((string)$r['old_expires_at'])) : '',
            !empty($r['new_expires_at']) ? date('d/m/Y H:i:s', strtotime((string)$r['new_expires_at'])) : '',
            number_format((float)($r['amount'] ?? 0), 2, ',', '.'),
            !empty($r['created_at']) ? date('d/m/Y H:i:s', strtotime((string)$r['created_at'])) : '',
        ], ';');
    }
    fclose($out);
    exit;
}

$totalSelected = array_sum(array_map(static fn(array $r): float => (float)($r['amount'] ?? 0), $rows));
$totalLast30 = array_sum(array_map(static fn(array $r): float => (float)($r['amount'] ?? 0), $last30Rows));
$forecastTotal = array_sum(array_map(static fn(array $r): float => (float)($r['price'] ?? 0), $forecastRows));
$dailySeries = panelFinanceGroupByDay($last30Rows, 'created_at', 'amount', 30);
$monthlySeries = panelFinanceGroupByMonth($rows, 'created_at', 'amount');
$forecastSeries = panelFinanceGroupByDay($forecastRows, 'expires_at', 'price', 30);

$queryCsv = $_GET;
$queryCsv['export'] = 'csv';
require __DIR__ . '/includes/header.php';
?>
<section class="finance-page">
    <div class="finance-header">
        <div>
            <span class="eyebrow">Financeiro</span>
            <h1>Renovações de Clientes</h1>
            <p>Histórico real de renovações já executadas e previsão dos próximos 30 dias com os dados do cliente dentro da sua árvore.</p>
        </div>
    </div>

    <div class="finance-grid-3">
        <article class="finance-wide-card finance-chart-card">
            <div class="finance-chart-top">
                <div class="finance-mini-icon"><i class="fa-solid fa-user-check"></i></div>
                <div class="finance-kpi">
                    <strong>R$ <?= number_format($totalLast30, 2, ',', '.') ?></strong>
                    <span>Últimos 30 Dias</span>
                </div>
            </div>
            <div class="finance-chart-wrap"><canvas id="clientLast30Chart" class="finance-chart-canvas"></canvas></div>
        </article>
        <article class="finance-wide-card finance-chart-card">
            <div class="finance-chart-top">
                <div class="finance-mini-icon"><i class="fa-solid fa-calendar-days"></i></div>
                <div class="finance-kpi">
                    <strong>R$ <?= number_format($totalSelected, 2, ',', '.') ?></strong>
                    <span>Total para o período selecionado por mês</span>
                </div>
            </div>
            <div class="finance-chart-wrap"><canvas id="clientMonthlyChart" class="finance-chart-canvas"></canvas></div>
        </article>
        <article class="finance-wide-card finance-chart-card">
            <div class="finance-chart-top">
                <div class="finance-mini-icon"><i class="fa-solid fa-sack-dollar"></i></div>
                <div class="finance-kpi">
                    <strong>R$ <?= number_format($forecastTotal, 2, ',', '.') ?></strong>
                    <span>Previsão de Recebimento nos próximos 30 Dias</span>
                </div>
            </div>
            <div class="finance-chart-wrap"><canvas id="clientForecastChart" class="finance-chart-canvas"></canvas></div>
        </article>
    </div>

    <form method="get" class="finance-filter-card">
        <div class="finance-filter-grid" style="grid-template-columns:1.2fr 1fr 1fr 1fr 1fr auto auto">
            <div class="finance-field">
                <label>Pesquisar Cliente</label>
                <input type="text" name="q" value="<?= panelE($filters['q']) ?>" placeholder="Cliente, revenda, plano ou servidor">
            </div>
            <div class="finance-field">
                <label>Revenda</label>
                <select name="reseller_id">
                    <option value="0">Todas</option>
                    <?php foreach ($resellers as $reseller): ?>
                        <option value="<?= (int)$reseller['id'] ?>" <?= $filters['reseller_id']===(int)$reseller['id'] ? 'selected' : '' ?>><?= panelE(str_repeat('— ', max(0, (int)($reseller['depth'] ?? 0))) . (string)$reseller['username']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="finance-field">
                <label>Plano</label>
                <select name="plan_id">
                    <option value="0">Todos</option>
                    <?php foreach ($plans as $plan): ?>
                        <option value="<?= (int)$plan['id'] ?>" <?= $filters['plan_id']===(int)$plan['id'] ? 'selected' : '' ?>><?= panelE((string)$plan['name']) ?></option>
                    <?php endforeach; ?>
                </select>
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
                <a class="finance-btn-secondary" href="renovacoes-clientes.php"><i class="fa-solid fa-eraser"></i> Limpar Filtro</a>
            </div>
        </div>
    </form>

    <section class="finance-table-card">
        <div class="finance-table-header">
            <div>
                <h2>Histórico de Renovações de Clientes</h2>
                <span><?= count($rows) ?> registro(s) encontrado(s)</span>
            </div>
            <div class="finance-note">As novas renovações entram automaticamente neste relatório.</div>
        </div>
        <div class="finance-table-wrap">
            <div class="finance-table">
                <div class="finance-row client finance-head">
                    <span>Cliente</span>
                    <span>Revenda</span>
                    <span>Plano</span>
                    <span>Servidor</span>
                    <span>Vencimento Anterior</span>
                    <span>Novo Vencimento</span>
                    <span>Valor</span>
                    <span>Data</span>
                </div>
                <?php foreach ($rows as $r): ?>
                    <div class="finance-row client">
                        <span data-label="Cliente"><b><?= panelE((string)($r['username'] ?? '—')) ?></b></span>
                        <span data-label="Revenda"><?= panelE((string)($r['reseller_username'] ?? '—')) ?></span>
                        <span data-label="Plano"><?= panelE((string)($r['plan_name'] ?? '—')) ?></span>
                        <span data-label="Servidor"><?= panelE((string)($r['server_name'] ?? '—')) ?></span>
                        <span data-label="Vencimento Anterior"><?= !empty($r['old_expires_at']) ? panelE(date('d/m/Y H:i', strtotime((string)$r['old_expires_at']))) : '—' ?></span>
                        <span data-label="Novo Vencimento"><?= !empty($r['new_expires_at']) ? panelE(date('d/m/Y H:i', strtotime((string)$r['new_expires_at']))) : '—' ?></span>
                        <span data-label="Valor"><b>R$ <?= number_format((float)($r['amount'] ?? 0), 2, ',', '.') ?></b></span>
                        <span data-label="Data"><?= !empty($r['created_at']) ? panelE(date('d/m/Y H:i', strtotime((string)$r['created_at']))) : '—' ?></span>
                    </div>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <div class="finance-empty">Nenhuma renovação de cliente encontrada com os filtros informados.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="finance-summary-strip">
            <span>Renovações encontradas: <strong><?= count($rows) ?></strong></span>
            <span>Total registrado: <strong>R$ <?= number_format($totalSelected, 2, ',', '.') ?></strong></span>
        </div>
    </section>
</section>
<script>
(() => {
    const money = (value) => 'R$ ' + Number(value || 0).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const baseOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {legend: {display: false}},
        scales: {
            x: {ticks: {color: '#9ea7ba'}, grid: {display: false}},
            y: {ticks: {color: '#9ea7ba', callback: money}, grid: {color: 'rgba(255,255,255,.07)'}}
        }
    };
    const build = (id, labels, data) => new Chart(document.getElementById(id), {
        type: 'line',
        data: {labels, datasets: [{data, borderColor: '#18d58c', backgroundColor: 'rgba(24,213,140,.18)', fill: true, tension: .35, pointRadius: 0}]},
        options: baseOptions
    });
    build('clientLast30Chart', <?= json_encode(array_keys($dailySeries), JSON_UNESCAPED_UNICODE) ?>, <?= json_encode(array_values($dailySeries)) ?>);
    build('clientMonthlyChart', <?= json_encode(array_keys($monthlySeries), JSON_UNESCAPED_UNICODE) ?>, <?= json_encode(array_values($monthlySeries)) ?>);
    build('clientForecastChart', <?= json_encode(array_keys($forecastSeries), JSON_UNESCAPED_UNICODE) ?>, <?= json_encode(array_values($forecastSeries)) ?>);
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
