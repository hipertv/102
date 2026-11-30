<?php
declare(strict_types=1);

$pageTitle = 'Renovações de Mensalistas';
$activeMenu = 'renovacoes_mensalistas';
$pageStyles = ['assets/css/financeiro.css?v=20260831-r38'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/finance.php';

panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserCan('resellers.monthly', $user)) {
    http_response_code(403);
    exit('Você não tem permissão para visualizar renovações de mensalistas.');
}

$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'period' => (string)($_GET['period'] ?? '30'),
    'date_from' => trim((string)($_GET['date_from'] ?? '')),
    'date_to' => trim((string)($_GET['date_to'] ?? '')),
    'reseller_id' => (int)($_GET['reseller_id'] ?? 0),
];
$filters['reseller_id'] = panelFinanceAllowedResellerId($user, $filters['reseller_id'], true);
$resellers = panelFinanceScopeResellers($user, true);
$rows = panelFinanceMonthlyRenewalsAdvanced($user, $filters);
$last30Rows = panelFinanceMonthlyRenewalsAdvanced($user, [
    'q' => $filters['q'],
    'reseller_id' => $filters['reseller_id'],
    'period' => '30',
]);

if ((string)($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="renovacoes-mensalistas.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Revenda','Vencimento Anterior','Novo Vencimento','Conexões','Créditos Antes','Créditos Depois','Valor','Data'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [
            (string)($r['reseller_username'] ?? '—'),
            !empty($r['old_due_date']) ? date('d/m/Y', strtotime((string)$r['old_due_date'])) : '',
            !empty($r['new_due_date']) ? date('d/m/Y', strtotime((string)$r['new_due_date'])) : '',
            (int)($r['connections'] ?? 0),
            number_format((float)($r['old_credits'] ?? 0), 0, ',', '.'),
            number_format((float)($r['new_credits'] ?? 0), 0, ',', '.'),
            number_format((float)($r['amount'] ?? 0), 2, ',', '.'),
            !empty($r['created_at']) ? date('d/m/Y H:i:s', strtotime((string)$r['created_at'])) : '',
        ], ';');
    }
    fclose($out);
    exit;
}

$totalSelected = array_sum(array_map(static fn(array $r): float => (float)($r['amount'] ?? 0), $rows));
$totalLast30 = array_sum(array_map(static fn(array $r): float => (float)($r['amount'] ?? 0), $last30Rows));
$monthlySeries = panelFinanceGroupByMonth($rows, 'created_at', 'amount');
$dailySeries = panelFinanceGroupByDay($last30Rows, 'created_at', 'amount', 30);

$queryCsv = $_GET;
$queryCsv['export'] = 'csv';
require __DIR__ . '/includes/header.php';
?>
<section class="finance-page">
    <div class="finance-header">
        <div>
            <span class="eyebrow">Financeiro</span>
            <h1>Renovações de Mensalistas</h1>
            <p>Página padronizada no estilo oficial, puxando os dados reais de renovação dos mensalistas dentro da sua árvore.</p>
        </div>
    </div>

    <div class="finance-hero-grid">
        <article class="finance-chart-card">
            <div class="finance-chart-top">
                <div class="finance-mini-icon"><i class="fa-solid fa-coins"></i></div>
                <div class="finance-kpi">
                    <strong>R$ <?= number_format($totalSelected, 2, ',', '.') ?></strong>
                    <span>Total para o período selecionado por mês</span>
                </div>
            </div>
            <div class="finance-chart-wrap"><canvas id="monthlyRenewalChart" class="finance-chart-canvas"></canvas></div>
        </article>
        <article class="finance-chart-card">
            <div class="finance-chart-top">
                <div class="finance-mini-icon"><i class="fa-solid fa-clock-rotate-left"></i></div>
                <div class="finance-kpi">
                    <strong>R$ <?= number_format($totalLast30, 2, ',', '.') ?></strong>
                    <span>Últimos 30 Dias</span>
                </div>
            </div>
            <div class="finance-chart-wrap"><canvas id="monthlyLast30Chart" class="finance-chart-canvas"></canvas></div>
        </article>
    </div>

    <form method="get" class="finance-filter-card">
        <div class="finance-filter-grid">
            <div class="finance-field">
                <label>Pesquisar</label>
                <input type="text" name="q" value="<?= panelE($filters['q']) ?>" placeholder="Pesquisar revenda">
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
                <label>Pagamento</label>
                <div class="finance-date-range">
                    <input type="date" name="date_from" value="<?= panelE($filters['date_from']) ?>">
                    <input type="date" name="date_to" value="<?= panelE($filters['date_to']) ?>">
                </div>
            </div>
            <div class="finance-actions">
                <button type="submit" class="finance-btn"><i class="fa-solid fa-filter"></i> Filtrar</button>
                <a class="finance-btn-ghost" href="?<?= panelE(http_build_query($queryCsv)) ?>"><i class="fa-solid fa-file-export"></i> Exportar</a>
                <a class="finance-btn-secondary" href="renovacoes-mensalistas.php"><i class="fa-solid fa-eraser"></i> Limpar Filtro</a>
            </div>
        </div>
    </form>

    <section class="finance-table-card">
        <div class="finance-table-header">
            <div>
                <h2>Histórico de Renovações de Mensalistas</h2>
                <span><?= count($rows) ?> registro(s) encontrado(s)</span>
            </div>
            <div class="finance-note">Usando o histórico real gerado pelo sistema.</div>
        </div>
        <div class="finance-table-wrap">
            <div class="finance-table">
                <div class="finance-row monthly finance-head">
                    <span>Revenda</span>
                    <span>Vencimento Anterior</span>
                    <span>Novo Vencimento</span>
                    <span>Conexões</span>
                    <span>Créditos Antes</span>
                    <span>Créditos Depois</span>
                    <span>Valor</span>
                    <span>Data</span>
                </div>
                <?php foreach ($rows as $r): ?>
                    <div class="finance-row monthly">
                        <span data-label="Revenda"><b><?= panelE((string)($r['reseller_username'] ?? '—')) ?></b></span>
                        <span data-label="Vencimento Anterior"><?= !empty($r['old_due_date']) ? panelE(date('d/m/Y', strtotime((string)$r['old_due_date']))) : '—' ?></span>
                        <span data-label="Novo Vencimento"><?= !empty($r['new_due_date']) ? panelE(date('d/m/Y', strtotime((string)$r['new_due_date']))) : '—' ?></span>
                        <span data-label="Conexões"><?= number_format((int)($r['connections'] ?? 0), 0, ',', '.') ?></span>
                        <span data-label="Créditos Antes"><?= number_format((float)($r['old_credits'] ?? 0), 0, ',', '.') ?></span>
                        <span data-label="Créditos Depois"><?= number_format((float)($r['new_credits'] ?? 0), 0, ',', '.') ?></span>
                        <span data-label="Valor"><b>R$ <?= number_format((float)($r['amount'] ?? 0), 2, ',', '.') ?></b></span>
                        <span data-label="Data"><?= !empty($r['created_at']) ? panelE(date('d/m/Y H:i', strtotime((string)$r['created_at']))) : '—' ?></span>
                    </div>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <div class="finance-empty">Nenhuma renovação de mensalista encontrada com os filtros informados.</div>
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
    build('monthlyRenewalChart', <?= json_encode(array_keys($monthlySeries), JSON_UNESCAPED_UNICODE) ?>, <?= json_encode(array_values($monthlySeries)) ?>);
    build('monthlyLast30Chart', <?= json_encode(array_keys($dailySeries), JSON_UNESCAPED_UNICODE) ?>, <?= json_encode(array_values($dailySeries)) ?>);
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
