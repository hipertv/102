<?php
declare(strict_types=1);

$pageTitle = 'Dashboard';
$activeMenu = 'dashboard';
$pageStyles = ['assets/css/notices.css?v=20260831-r20','assets/css/settings.css?v=20260831-r29'];

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$pageScripts = [
    'assets/js/dashboard.js?v=20261114-r11',
    'assets/js/dashboard-real.js?v=20261118',
    'assets/js/ws-reference-dashboard.js',
    'assets/js/ws-r9-dashboard.js',
];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/panel_db.php';
require_once __DIR__ . '/includes/resellers.php';
require_once __DIR__ . '/includes/notices.php';
require_once __DIR__ . '/includes/account.php';
require_once __DIR__ . '/includes/trial_blocker.php';
require_once __DIR__ . '/includes/settings.php';

panelStartSession();
$authUser = panelRequireLogin();

require_once __DIR__.'/includes/ws_dashboard_metrics.php';
$wsMetrics=wsDashboardMetrics($authUser);
$dashboardCsrf = panelCsrfToken();
$dashboardGlobalLoginPopup = panelGlobalLoginPopupForCurrentSession($authUser);
$dashboardProfile = panelAccountProfile($authUser);
$dashboardShowEarnings = !empty($dashboardProfile['show_earnings_dashboard']);

$dashboardHasInfiniteCredits = panelIsSuperAdmin($authUser) || panelUserCan('credits.infinite', $authUser);
$dashboardCreditBalance = 0.0;
if (!$dashboardHasInfiniteCredits && (string)($authUser['account_type'] ?? '') === 'reseller') {
    try {
        $balanceSt = panelDb()->prepare('SELECT credits FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
        $balanceSt->execute([':id' => (int)$authUser['account_id']]);
        $balanceValue = $balanceSt->fetchColumn();
        $dashboardCreditBalance = $balanceValue === false ? 0.0 : (float)$balanceValue;
    } catch (Throwable $e) {
        $dashboardCreditBalance = (float)($authUser['credits'] ?? 0);
    }
}
$dashboardRequiredTestCredits = panelResellerRequiredTestCredits();
$dashboardCreditCanGenerateTest = $dashboardHasInfiniteCredits || $dashboardCreditBalance >= $dashboardRequiredTestCredits;
$dashboardTrialBlock = panelTrialBlockerActiveRule();
$dashboardTrialBlocked = is_array($dashboardTrialBlock);
$dashboardCanGenerateTest = $dashboardCreditCanGenerateTest && !$dashboardTrialBlocked;
$dashboardTestBlockedMessage = $dashboardTrialBlocked
    ? panelTrialBlockerMessage($dashboardTrialBlock)
    : (!$dashboardCreditCanGenerateTest ? ('Você pode usar o painel normalmente, mas precisa ter pelo menos ' . number_format($dashboardRequiredTestCredits, 0, ',', '.') . ' crédito(s) para realizar um Teste Rápido.') : '');

$dashboardPanelNotices = [];
try {
    if (panelIsSuperAdmin($authUser) || panelUserCan('notice.view', $authUser)) {
        $dashboardPanelNotices = panelNoticeActiveRows('panel', 10);
    }
} catch (Throwable $e) {
    $dashboardPanelNotices = [];
}

// Migração automática: qualquer servidor ativo passa a aparecer para todos
// os níveis, inclusive contas criadas antes desta atualização.
resellerEnsureGlobalServerAccess();

$quickTestsByServer = [];
$dashboardServers = [];
$quickTestsError = '';

$dashboardServerScopeSql = '';
if (!panelIsSuperAdmin($authUser)) {
    $scopeSt = panelDb()->prepare("SELECT DISTINCT server_id FROM reseller_servers WHERE reseller_id=:rid AND sync_status IN ('synced','access','error') ORDER BY server_id");
    $scopeSt->execute([':rid'=>(int)$authUser['account_id']]);
    $scopeIds = array_values(array_filter(array_map('intval', $scopeSt->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    if ($scopeIds) {
        $dashboardServerScopeSql = ' AND s.id IN (' . implode(',', $scopeIds) . ')';
    } else {
        $dashboardServerScopeSql = ' AND 1=0';
    }
}

try {
    $stQuickTests = panelDb()->query(
        "SELECT
            p.id,
            p.name,
            p.duration_value,
            p.duration_unit,
            p.connections,
            p.adult_content,
            s.id AS server_id,
            s.name AS server_name,
            s.sort_order AS server_order,
            p.sort_order AS plan_order
         FROM plans AS p
         INNER JOIN servers AS s ON s.id = p.server_id
         WHERE p.status = 'active'
           AND p.is_test = 1
           AND p.show_quick_test = 1
           AND s.status = 'active'
           AND s.connection_ok = 1"
        . $dashboardServerScopeSql
        . " ORDER BY s.sort_order ASC,s.id ASC,p.sort_order ASC,p.id ASC"
    );
    foreach ($stQuickTests->fetchAll() as $quickPlan) {
        $serverName = (string)$quickPlan['server_name'];

        if (!isset($quickTestsByServer[$serverName])) {
            $quickTestsByServer[$serverName] = [];
        }

        $quickTestsByServer[$serverName][] = $quickPlan;
    }
} catch (Throwable $e) {
    $quickTestsError = $e->getMessage();
}

try {
    $dashboardServers = panelDb()->query(
        "SELECT
            s.id,
            s.name,
            s.type,
            s.connection_type,
            s.status,
            s.connection_ok,
            s.last_test_at,
            s.last_error,
            s.sort_order
         FROM servers AS s
         WHERE s.status <> 'hidden'"
        . $dashboardServerScopeSql
        . " ORDER BY s.sort_order ASC, s.id ASC"
    )->fetchAll();
} catch (Throwable $e) {
    $dashboardServers = [];
}

// Mesmo quando ainda não existe um plano de Teste Rápido configurado,
// mostra o servidor liberado para a conta. Assim um servidor recém-adicionado
// nunca "some" do Dashboard de Admin/Master/Ultra/Revenda.
foreach ($dashboardServers as $dashboardServer) {
    if ((string)($dashboardServer['status'] ?? '') !== 'active') continue;
    $serverName = (string)($dashboardServer['name'] ?? 'Servidor');
    if (!array_key_exists($serverName, $quickTestsByServer)) {
        $quickTestsByServer[$serverName] = [];
    }
}

function dashboardDurationLabel(int $value, string $unit): string
{
    $labels = [
        'minutes' => ['MINUTO', 'MINUTOS'],
        'hours' => ['HORA', 'HORAS'],
        'days' => ['DIA', 'DIAS'],
        'months' => ['MÊS', 'MESES'],
        'years' => ['ANO', 'ANOS'],
    ];

    $label = $labels[$unit]
        ?? [strtoupper($unit), strtoupper($unit)];

    return $value
        . ' '
        . ($value === 1 ? $label[0] : $label[1]);
}

require __DIR__ . '/includes/header.php';
?>

<section class="dashboard-page">

    <?php if ($dashboardGlobalLoginPopup): ?>
    <div class="global-login-popup-overlay" id="globalLoginPopup" role="dialog" aria-modal="true" aria-labelledby="globalLoginPopupTitle">
        <div class="global-login-popup">
            <div class="global-login-popup-head">
                <strong id="globalLoginPopupTitle"><i class="fa-solid fa-bullhorn"></i> Aviso do painel</strong>
                <button type="button" class="global-login-popup-close" id="globalLoginPopupClose" aria-label="Fechar"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="global-login-popup-body"><?= (string)$dashboardGlobalLoginPopup['html'] ?></div>
        </div>
    </div>
    <script>document.getElementById('globalLoginPopupClose')?.addEventListener('click',()=>document.getElementById('globalLoginPopup')?.remove());</script>
    <?php endif; ?>


    <?php if ($dashboardPanelNotices): ?>
        <div class="dashboard-system-notices">
            <?php foreach ($dashboardPanelNotices as $dashboardNotice): ?>
                <article class="dashboard-system-notice notice-color-<?= panelE((string)$dashboardNotice['color']) ?>">
                    <h3><?= panelE((string)$dashboardNotice['title']) ?></h3>
                    <div class="notice-rich-content"><?= (string)$dashboardNotice['body_html'] ?></div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>



    <div class="dashboard-grid ws-reference-dashboard-grid" id="wsDashboardLayout">
        <div class="ws-r9-dashboard-main">
            <!-- Visualização espelhada de indicadores REAIS já apurados pelas APIs do painel.
           Nunca preenche valores fictícios; exibe traço até o resultado original chegar. -->
      <div class="ws-reference-stat-strip" aria-label="Resumo real de clientes">
        <article class="ws-reference-stat is-active"><span class="ws-ref-stat-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span><div><strong data-ws-ref-source="clientsTotalActive">—</strong><span>Clientes Ativos</span></div></article>
        <article class="ws-reference-stat is-inactive"><span class="ws-ref-stat-icon"><i class="fa-solid fa-users-slash" aria-hidden="true"></i></span><div><strong data-ws-ref-source="clientsTotalInactive">—</strong><span>Clientes Inativos</span></div></article>
        <article class="ws-reference-stat is-total"><span class="ws-ref-stat-icon"><i class="fa-solid fa-user-group" aria-hidden="true"></i></span><div><strong data-ws-ref-source="clientsTotalTotal">—</strong><span>Clientes Totais</span></div></article>
        <article class="ws-reference-stat is-connections"><span class="ws-ref-stat-icon"><i class="fa-solid fa-signal" aria-hidden="true"></i></span><div><strong data-ws-ref-source="clientsTotalConnections">—</strong><span>Conexões ao vivo</span></div></article>
      </div>
            <article class="panel-card chart-card ws-r9-main-chart">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <div class="metric-head">
                    <div class="metric-icon red">
                        <i class="fa-solid fa-coins"></i>
                    </div>

                    <div class="metric-value">
                        <strong><?= number_format($wsMetrics['credits'], 0, ',', '.') ?></strong>
                        <span>Créditos Consumidos – Últimos 30 Dias</span>
                    </div>
                </div>

                <div class="chart-legend">
                    <span><i class="legend-dot pink"></i>Período Atual</span>
                    <span><i class="legend-dot gray"></i>Período Anterior</span>
                </div>

                <div class="chart-wrap">
                    <canvas id="creditsChart"></canvas>
                </div>
            </article>
            <div class="ws-r9-client-summaries">
                <article class="panel-card summary-card client-stats-card">
                <span class="refresh-icon client-stats-refresh" title="Atualizar clientes reais"><i class="fa-solid fa-rotate-right"></i></span>

                <h3>Clientes - Próprios</h3>

                <div class="summary-grid">
                    <div class="summary-stat">
                        <div class="summary-icon green"><i class="fa-solid fa-users"></i></div>
                        <div><span class="summary-num" id="clientsOwnActive">—</span><span class="summary-label">Ativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon red"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="clientsOwnInactive">—</span><span class="summary-label">Inativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon gray"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="clientsOwnTotal">—</span><span class="summary-label">Total</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon yellow"><i class="fa-solid fa-users"></i></div>
                        <div><span class="summary-num" id="clientsOwnConnections">—</span><span class="summary-label">Ao vivo</span></div>
                    </div>
                </div>

                <div class="summary-link">
                    Clientes vinculados diretamente à conta principal
                </div>
            </article>
                <article class="panel-card summary-card client-stats-card">
                <span class="refresh-icon client-stats-refresh" title="Atualizar clientes reais"><i class="fa-solid fa-rotate-right"></i></span>

                <h3>Clientes - Subrevendas</h3>
                <div class="client-real-source" id="clientRealSource">Atualizando cadastro do painel e conexões ao vivo...</div>

                <div class="summary-grid">
                    <div class="summary-stat">
                        <div class="summary-icon green"><i class="fa-solid fa-users"></i></div>
                        <div><span class="summary-num" id="clientsSubActive">—</span><span class="summary-label">Ativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon red"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="clientsSubInactive">—</span><span class="summary-label">Inativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon gray"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="clientsSubTotal">—</span><span class="summary-label">Total</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon yellow"><i class="fa-solid fa-users"></i></div>
                        <div><span class="summary-num" id="clientsSubConnections">—</span><span class="summary-label">Ao vivo</span></div>
                    </div>
                </div>

                <div class="summary-link">
                    Clientes cadastrados neste painel e suas revendas
                </div>
            </article>
            </div>
            <div class="ws-r9-reseller-summaries">
                <article class="panel-card summary-card reseller-stats-card">
                <span class="refresh-icon reseller-stats-refresh"><i class="fa-solid fa-rotate-right"></i></span>

                <h3>Revendas - Próprias</h3>
                <div class="client-real-source" id="resellerRealSource" role="status" aria-live="polite">Atualizando revendas deste painel...</div>

                <div class="summary-grid three">
                    <div class="summary-stat">
                        <div class="summary-icon green"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersOwnActive">—</span><span class="summary-label">Ativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon red"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersOwnInactive">—</span><span class="summary-label">Inativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon gray"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersOwnTotal">—</span><span class="summary-label">Total</span></div>
                    </div>
                </div>
            </article>
                <article class="panel-card summary-card reseller-stats-card">
                <span class="refresh-icon reseller-stats-refresh"><i class="fa-solid fa-rotate-right"></i></span>

                <h3>Revendas - Subrevendas</h3>

                <div class="summary-grid three">
                    <div class="summary-stat">
                        <div class="summary-icon green"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersSubActive">—</span><span class="summary-label">Ativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon red"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersSubInactive">—</span><span class="summary-label">Inativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon gray"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersSubTotal">—</span><span class="summary-label">Total</span></div>
                    </div>
                </div>
            </article>
                <article class="panel-card summary-card reseller-stats-card">
                <span class="refresh-icon reseller-stats-refresh"><i class="fa-solid fa-rotate-right"></i></span>

                <h3>Revendas - Total</h3>

                <div class="summary-grid three">
                    <div class="summary-stat">
                        <div class="summary-icon green"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersTotalActive">—</span><span class="summary-label">Ativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon red"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersTotalInactive">—</span><span class="summary-label">Inativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon gray"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="resellersTotalTotal">—</span><span class="summary-label">Total</span></div>
                    </div>
                </div>
            </article>
            </div>
            <div class="ws-r9-dashboard-details">
                <article class="panel-card summary-card client-stats-card">
                <span class="refresh-icon client-stats-refresh" title="Atualizar clientes reais"><i class="fa-solid fa-rotate-right"></i></span>

                <h3>Clientes - Total</h3>

                <div class="summary-grid">
                    <div class="summary-stat">
                        <div class="summary-icon green"><i class="fa-solid fa-users"></i></div>
                        <div><span class="summary-num" id="clientsTotalActive">—</span><span class="summary-label">Ativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon red"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="clientsTotalInactive">—</span><span class="summary-label">Inativo</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon gray"><i class="fa-solid fa-user"></i></div>
                        <div><span class="summary-num" id="clientsTotalTotal">—</span><span class="summary-label">Total</span></div>
                    </div>

                    <div class="summary-stat">
                        <div class="summary-icon yellow"><i class="fa-solid fa-users"></i></div>
                        <div><span class="summary-num" id="clientsTotalConnections">—</span><span class="summary-label">Ao vivo</span></div>
                    </div>
                </div>

                <div class="summary-link">
                    Próprios + clientes das revendas/subrevendas
                </div>
            </article>
                <article class="panel-card expiring-card">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <h3>
                    Clientes que venceram nos últimos 7 dias e que vão vencer em 7 dias
                </h3>

                <div class="expiring-count">
                    <span id="dashboardExpiringClients">—</span> clientes
                </div>

                <div class="table-head">
                    <span>Usuário</span>
                    <span>Vencimento</span>
                    <span>Ações</span>
                </div>

                <div class="expiring-list" id="dashboardExpiringRows">
                    <div class="expiring-empty">Carregando clientes reais...</div>
                </div>
            </article>
                <article class="panel-card chart-card">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <div class="metric-head">
                    <div class="metric-icon">
                        <i class="fa-solid fa-users-medical"></i>
                    </div>

                    <div class="metric-value">
                        <strong id="dashboardNewClients30">—</strong>
                        <span>Novos Clientes - Últimos 30 Dias</span>
                    </div>
                </div>

                <div class="chart-legend">
                    <span><i class="legend-dot blue"></i>Período Atual</span>
                    <span><i class="legend-dot gray"></i>Período Anterior</span>
                </div>

                <div class="chart-wrap">
                    <canvas id="newClientsChart"></canvas>
                </div>
            </article>
                <article class="panel-card chart-card reseller-stats-card">
                <span class="refresh-icon reseller-stats-refresh"><i class="fa-solid fa-rotate-right"></i></span>

                <div class="metric-head">
                    <div class="metric-icon">
                        <i class="fa-solid fa-users"></i>
                    </div>

                    <div class="metric-value">
                        <strong id="dashboardNewResellers30">—</strong>
                        <span>Novos Revendas - Últimos 30 Dias</span>
                    </div>
                </div>

                <div class="chart-legend">
                    <span><i class="legend-dot blue"></i>Período Atual</span>
                    <span><i class="legend-dot gray"></i>Período Anterior</span>
                </div>

                <div class="chart-wrap">
                    <canvas id="newResellersChart"></canvas>
                </div>
            </article>
                <article class="panel-card chart-card">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <div class="metric-head">
                    <div class="metric-icon yellow">
                        <i class="fa-solid fa-users"></i>
                    </div>

                    <div class="metric-value">
                        <strong><?= (int)$wsMetrics['expiring'] ?></strong>
                        <span>Mensalistas Vencendo - Próximos 7 Dias</span>
                    </div>
                </div>

                <div class="chart-wrap tall">
                    <canvas id="expiringChart"></canvas>
                </div>
            </article>
                <article class="panel-card chart-card">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <div class="metric-head">
                    <div class="metric-icon purple">
                        <i class="fa-solid fa-user-check"></i>
                    </div>

                    <div class="metric-value">
                        <strong>+<?= (int)$wsMetrics['new'] ?> / <?= (int)$wsMetrics['inactive'] ?></strong>
                        <span>Mensalistas - Últimos 30 Dias</span>
                    </div>
                </div>

                <div class="chart-legend">
                    <span><i class="legend-dot green"></i>Novos Mensalistas</span>
                    <span><i class="legend-dot pink"></i>Mensalistas Inativos</span>
                </div>

                <div class="chart-wrap">
                    <canvas id="monthlyChart"></canvas>
                </div>
            </article>
                <article class="panel-card chart-card compact">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <div class="metric-head">
                    <div class="metric-icon">
                        <i class="fa-solid fa-chart-line"></i>
                    </div>

                    <div class="metric-value">
                        <strong>—</strong>
                        <span>Previsão não disponível — nenhuma estimativa será inventada</span>
                    </div>
                </div>

                <div class="chart-legend">
                    <span><i class="legend-dot green"></i>Período Atual</span>
                    <span><i class="legend-dot gray"></i>Período Anterior</span>
                </div>

                <div class="chart-wrap">
                    <canvas id="revenueForecastChart"></canvas>
                </div>
            </article>
                <article class="panel-card chart-card compact">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <div class="metric-head">
                    <div class="metric-icon red">
                        <i class="fa-solid fa-chart-line"></i>
                    </div>

                    <div class="metric-value">
                        <strong>—</strong>
                    </div>
                </div>

                <div class="chart-legend">
                    <span><i class="legend-dot pink"></i>Período Atual</span>
                    <span><i class="legend-dot gray"></i>Período Anterior</span>
                </div>

                <div class="chart-wrap">
                    <canvas id="revenueZeroChart"></canvas>
                </div>
            </article>
            </div>
        </div>
        <aside class="ws-r9-dashboard-aside" aria-label="Teste rápido e situação do painel">
            <article class="panel-card quick-test-card" id="teste-rapido">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <h2 class="card-title">Teste Rápido</h2>
                <p class="quick-test-intro">Escolha um plano para criar um acesso temporário.</p>

                <label class="quick-search" for="dashboardQuickSearch">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <span class="ws-dashboard-sr-only">Pesquisar servidor ou plano de teste</span>
                    <input id="dashboardQuickSearch" type="search" placeholder="Pesquisar" autocomplete="off" aria-controls="dashboardQuickGroups">
                </label>

                <?php if (!$dashboardCanGenerateTest): ?>
                    <div class="quick-credit-warning">
                        <i class="fa-solid fa-lock"></i>
                        <div>
                            <strong><?= $dashboardTrialBlocked ? 'Testes temporariamente bloqueados' : 'Saldo insuficiente para gerar teste' ?></strong>
                            <span><?= panelE($dashboardTestBlockedMessage) ?></span>
                        </div>
                    </div>
                <?php endif; ?>

                <div id="dashboardQuickGroups">
                <?php if ($quickTestsError !== ''): ?>

                    <div class="quick-empty">
                        Não foi possível carregar os planos de teste.
                    </div>

                <?php elseif (!$quickTestsByServer): ?>

                    <div class="quick-empty">
                        Nenhum plano de teste ativo foi marcado
                        para aparecer no Dashboard.
                    </div>

                <?php else: ?>

                    <?php $quickGroupNumber = 0; ?>
                    <?php foreach ($quickTestsByServer as $serverName => $quickPlans): ?>
                        <?php $quickGroupId = 'dashboardQuickPlans-' . (++$quickGroupNumber); ?>

                        <div class="quick-group" data-quick-group>
                            <button class="quick-label quick-group-toggle" type="button" aria-expanded="true" aria-controls="<?= panelE($quickGroupId) ?>" data-quick-toggle>
                                <span><?= panelE($serverName) ?></span>
                                <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                            </button>
                            <div class="quick-group-plans" id="<?= panelE($quickGroupId) ?>" data-quick-plans>

                            <?php if (!$quickPlans): ?>
                                <div class="quick-item quick-item-empty">
                                    Nenhum teste rápido configurado neste servidor.
                                </div>
                            <?php endif; ?>

                            <?php foreach ($quickPlans as $quickPlan): ?>

                                <button
                                    class="quick-item quick-test-generate<?= !$dashboardCanGenerateTest ? ' credit-blocked' : '' ?>"
                                    type="button"
                                    data-plan-id="<?= (int)$quickPlan['id'] ?>"
                                    data-credit-blocked="<?= !$dashboardCanGenerateTest ? '1' : '0' ?>"
                                    <?= !$dashboardCanGenerateTest ? 'disabled' : '' ?>
                                    title="<?= !$dashboardCanGenerateTest ? panelE($dashboardTestBlockedMessage) : 'Clique para gerar o teste' ?>"
                                >
                                    <span class="quick-test-name"><i class="fa-solid fa-bolt"></i><?= panelE((string)$quickPlan['name']) ?></span>

                                    <span class="quick-test-duration">
                                        <?= panelE(
                                            dashboardDurationLabel(
                                                (int)$quickPlan['duration_value'],
                                                (string)$quickPlan['duration_unit']
                                            )
                                        ) ?>

                                        <?php if (!empty($quickPlan['adult_content'])): ?>
                                            🤡
                                        <?php endif; ?>
                                    </span>
                                </button>

                            <?php endforeach; ?>
                            </div>
                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>
                </div>
                <p class="quick-search-empty" id="dashboardQuickSearchStatus" role="status" aria-live="polite" hidden>Nenhum teste encontrado para essa pesquisa.</p>
                <div class="quick-test-footer">
                    <a class="add-client-btn" href="clientes.php">
                <i class="fa-solid fa-circle-plus"></i>
                Adicionar Cliente
            </a>
                </div>
            </article>
            <article class="panel-card server-card">
                <button
                    class="refresh-icon refresh-server-button"
                    id="refreshServersBtn"
                    type="button"
                    title="Testar e atualizar servidores"
                >
                    <i class="fa-solid fa-rotate-right"></i>
                </button>

                <?php if (!$dashboardServers): ?>

                    <div class="dashboard-server-empty">
                        Nenhum servidor conectado.
                        <a href="servidores.php">Cadastrar servidor</a>
                    </div>

                <?php else: ?>

                    <?php foreach ($dashboardServers as $dashboardServer): ?>

                        <div class="server-row">
                            <span class="server-name">
                                <?= panelE((string)$dashboardServer['name']) ?>
                            </span>

                            <span class="server-type">
                                <?= panelE((string)$dashboardServer['connection_type']) ?>
                            </span>

                            <span class="server-time">
                                <?= !empty($dashboardServer['last_test_at'])
                                    ? panelE(
                                        date(
                                            'd/m/Y, H:i:s',
                                            strtotime(
                                                (string)$dashboardServer['last_test_at']
                                            )
                                        )
                                    )
                                    : 'Nunca testado'
                                ?>
                            </span>

                            <span
                                class="server-status <?= empty($dashboardServer['connection_ok']) ? 'offline' : '' ?>"
                                title="<?= empty($dashboardServer['connection_ok'])
                                    ? panelE((string)$dashboardServer['last_error'])
                                    : 'Conectado'
                                ?>"
                            ></span>
                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

                <div class="server-note">
                    Atualização automática dos servidores ativada a cada 5 minutos.
                </div>
            </article>
            <?php if ($dashboardShowEarnings): ?>
            <article class="panel-card revenue-card">
                <span class="refresh-icon"><i class="fa-solid fa-rotate-right"></i></span>

                <div>
                    <div class="revenue-icon">
                        <i class="fa-solid fa-users"></i>
                    </div>

                    <div class="revenue-amount" title="Ainda não há cálculo de rendimento configurado">
                        —
                    </div>

                    <div class="revenue-subtitle">
                        Previsão de rendimento indisponível — configure seus dados financeiros
                    </div>
                </div>
            </article>
            <?php else: ?>
            <article class="panel-card revenue-card ws-reference-revenue-unavailable" aria-label="Rendimento sem dados liberados">
              <div class="revenue-icon"><i class="fa-solid fa-coins" aria-hidden="true"></i></div>
              <div><strong class="revenue-amount">—</strong><div class="revenue-subtitle">Rendimento não disponível nesta conta</div></div>
            </article>
            <?php endif; ?>
            <?php // R11: oculta a prévia para os painéis que ainda não receberam a publicação.
              require_once __DIR__.'/includes/ws7_rollout.php';
              if (ws7ReleaseEnabled('ws11-automation-ui',$authUser)) {
                  require __DIR__.'/includes/ws_content_dashboard_r6.php';
              }
            ?>
        </aside>
    </div>

</section>


<div
    class="dashboard-test-modal"
    id="dashboardTestModal" role="dialog" aria-modal="true" aria-labelledby="detailsTitle"
    aria-hidden="true"
>
    <div class="dashboard-test-dialog">

        <div class="dashboard-test-head">
            <strong id="detailsTitle"><i class="fa-solid fa-address-card" aria-hidden="true"></i> Detalhes do Cliente</strong>

            <button
                type="button"
                id="closeGeneratedTestTop"
                aria-label="Fechar"
                title="Fechar"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="dashboard-test-body">

            <div
                class="generated-client-details"
                id="generatedClientDetails"
            >
                <pre class="access-message" id="generatedTemplateMessage" tabindex="0" aria-label="Mensagem do cliente"></pre>

                <div class="generated-test-actions">
                    <button
                        type="button"
                        class="generated-close-btn"
                        id="closeGeneratedTest"
                    >
                        Fechar
                    </button>

                    <button
                        type="button"
                        class="generated-copy-close-btn"
                        id="copyAndCloseGeneratedTest"
                    >
                        <i class="fa-solid fa-copy"></i>
                        Copiar e Fechar
                    </button>
                </div>
            </div>

        </div>

    </div>
</div>

<script>
window.WEBSTREAM_DASHBOARD_REAL = {
    csrf: <?= json_encode($dashboardCsrf) ?>,
    canGenerateTest: <?= $dashboardCanGenerateTest ? 'true' : 'false' ?>,
    creditBalance: <?= json_encode($dashboardHasInfiniteCredits ? null : $dashboardCreditBalance) ?>,
    infiniteCredits: <?= $dashboardHasInfiniteCredits ? 'true' : 'false' ?>,
    trialBlocked: <?= $dashboardTrialBlocked ? 'true' : 'false' ?>,
    blockedMessage: <?= json_encode($dashboardTestBlockedMessage, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>
};
</script>

<?php
?>
<script>window.WEBSTREAM_METRICS = <?=json_encode($wsMetrics, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script>
<?php require __DIR__ . '/includes/footer.php';
