<?php
declare(strict_types=1);

$pageTitle = 'Estatísticas de Clientes';
$activeMenu = 'estatisticas_clientes';
$pageStyles = ['assets/css/analytics.css?v=20260831-r23'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/client_analytics.php';

panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserHasAnyPermission(['resellers.connection_counter','resellers.live_connections','servers.view_statistics_counters'], $user)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar as Estatísticas de Clientes.');
}

panelEnsureClientAnalyticsSchema();
$db = panelDb();
$period = trim((string)($_GET['period'] ?? '30'));
if (!in_array($period, ['7','30','90','365','all'], true)) $period = '30';
$selectedReseller = (int)($_GET['reseller_id'] ?? -1);
$allowedRows = panelAnalyticsAllowedResellers($user);
$allowedIds = array_map(static fn(array $r): int => (int)$r['id'], $allowedRows);

if (!panelIsSuperAdmin($user) && $selectedReseller >= 0 && !in_array($selectedReseller, $allowedIds, true)) {
    $selectedReseller = -1;
}

$params = [];
$scopeCreated = [];
$scopeDeleted = [];

if (!panelIsSuperAdmin($user)) {
    if (!$allowedIds) {
        $scopeCreated[] = '1=0';
        $scopeDeleted[] = '1=0';
    } else {
        $ph = panelAnalyticsSqlPlaceholders($allowedIds, 'scope_', $params);
        $scopeCreated[] = "c.reseller_id IN ($ph)";
        // use separate placeholders because PDO cannot reliably reuse a named parameter in every driver setup
        $delParams = [];
        $phDel = panelAnalyticsSqlPlaceholders($allowedIds, 'dscope_', $delParams);
        $params += $delParams;
        $scopeDeleted[] = "d.reseller_id IN ($phDel)";
    }
}

if ($selectedReseller === 0 && panelIsSuperAdmin($user)) {
    $scopeCreated[] = '(c.reseller_id IS NULL OR c.reseller_id=0)';
    $scopeDeleted[] = '(d.reseller_id IS NULL OR d.reseller_id=0)';
} elseif ($selectedReseller > 0) {
    $scopeCreated[] = 'c.reseller_id=:selected_reseller';
    $scopeDeleted[] = 'd.reseller_id=:selected_reseller_del';
    $params[':selected_reseller'] = $selectedReseller;
    $params[':selected_reseller_del'] = $selectedReseller;
}

$start = panelAnalyticsPeriodStart($period);
if ($start !== null) {
    $scopeCreated[] = 'datetime(c.created_at)>=datetime(:period_created)';
    $scopeDeleted[] = 'datetime(d.deleted_at)>=datetime(:period_deleted)';
    $params[':period_created'] = $start;
    $params[':period_deleted'] = $start;
}

$createdSql = "SELECT COALESCE(c.reseller_id,0) reseller_id,
                     CASE WHEN c.reseller_id IS NULL OR c.reseller_id=0 THEN ".panelDb()->quote(panelPrimaryUsername())." ELSE COALESCE(r.username,c.reseller_name,'') END reseller_name,
                     COUNT(*) total
              FROM clients c
              LEFT JOIN resellers r ON r.id=c.reseller_id
              " . ($scopeCreated ? 'WHERE '.implode(' AND ', $scopeCreated) : '') . "
              GROUP BY COALESCE(c.reseller_id,0), reseller_name";
$createdSt = $db->prepare($createdSql);
foreach ($params as $k=>$v) {
    if (str_contains($createdSql, $k)) $createdSt->bindValue($k, $v);
}
$createdSt->execute();
$created = $createdSt->fetchAll() ?: [];

/* Clientes que foram criados no período e depois excluídos também contam como criação real. */
$createdDeletedWhere=[];
$createdDeletedParams=[];
if (!panelIsSuperAdmin($user)) {
    if (!$allowedIds) {
        $createdDeletedWhere[]='1=0';
    } else {
        $ph=panelAnalyticsSqlPlaceholders($allowedIds,'cdscope_',$createdDeletedParams);
        $createdDeletedWhere[]="d.reseller_id IN ($ph)";
    }
}
if ($selectedReseller===0 && panelIsSuperAdmin($user)) {
    $createdDeletedWhere[]='(d.reseller_id IS NULL OR d.reseller_id=0)';
} elseif ($selectedReseller>0) {
    $createdDeletedWhere[]='d.reseller_id=:cd_selected';
    $createdDeletedParams[':cd_selected']=$selectedReseller;
}
if ($start!==null) {
    $createdDeletedWhere[]="trim(d.client_created_at)<>'' AND datetime(d.client_created_at)>=datetime(:cd_period)";
    $createdDeletedParams[':cd_period']=$start;
}
$createdDeletedSql="SELECT COALESCE(d.reseller_id,0) reseller_id,
        CASE WHEN d.reseller_id IS NULL OR d.reseller_id=0 THEN ".panelDb()->quote(panelPrimaryUsername())." ELSE COALESCE(r.username,d.reseller_name,'') END reseller_name,
        COUNT(*) total
    FROM client_delete_log d LEFT JOIN resellers r ON r.id=d.reseller_id
    ".($createdDeletedWhere?'WHERE '.implode(' AND ',$createdDeletedWhere):'')."
    GROUP BY COALESCE(d.reseller_id,0),reseller_name";
$cdSt=$db->prepare($createdDeletedSql);
foreach($createdDeletedParams as $k=>$v) $cdSt->bindValue($k,$v);
$cdSt->execute();
$createdDeleted=$cdSt->fetchAll() ?: [];

$deletedSql = "SELECT COALESCE(d.reseller_id,0) reseller_id,
                     CASE WHEN d.reseller_id IS NULL OR d.reseller_id=0 THEN ".panelDb()->quote(panelPrimaryUsername())." ELSE COALESCE(r.username,d.reseller_name,'') END reseller_name,
                     COUNT(*) total
              FROM client_delete_log d
              LEFT JOIN resellers r ON r.id=d.reseller_id
              " . ($scopeDeleted ? 'WHERE '.implode(' AND ', $scopeDeleted) : '') . "
              GROUP BY COALESCE(d.reseller_id,0), reseller_name";
$deletedSt = $db->prepare($deletedSql);
foreach ($params as $k=>$v) {
    if (str_contains($deletedSql, $k)) $deletedSt->bindValue($k, $v);
}
$deletedSt->execute();
$deleted = $deletedSt->fetchAll() ?: [];

$map = [];
foreach ($created as $row) {
    $id=(int)$row['reseller_id'];
    $map[$id] = ['id'=>$id,'name'=>(string)$row['reseller_name'],'created'=>(int)$row['total'],'deleted'=>0];
}
foreach ($createdDeleted as $row) {
    $id=(int)$row['reseller_id'];
    if (!isset($map[$id])) $map[$id]=['id'=>$id,'name'=>(string)$row['reseller_name'],'created'=>0,'deleted'=>0];
    $map[$id]['created'] += (int)$row['total'];
}
foreach ($deleted as $row) {
    $id=(int)$row['reseller_id'];
    if (!isset($map[$id])) $map[$id] = ['id'=>$id,'name'=>(string)$row['reseller_name'],'created'=>0,'deleted'=>0];
    $map[$id]['deleted']=(int)$row['total'];
}

$levels=[0=>0];
foreach ($allowedRows as $r) $levels[(int)$r['id']] = (int)($r['depth'] ?? 0) + 1;
$rows=array_values($map);
foreach ($rows as &$row) {
    $row['performance']=$row['created']-$row['deleted'];
    $row['level']=$levels[$row['id']] ?? 1;
}
unset($row);

$byPerformance=$rows;
usort($byPerformance, static fn($a,$b)=>($b['performance']<=>$a['performance']) ?: ($b['created']<=>$a['created']));
$byCreated=$rows;
usort($byCreated, static fn($a,$b)=>($b['created']<=>$a['created']) ?: strcmp($a['name'],$b['name']));
$byDeleted=$rows;
usort($byDeleted, static fn($a,$b)=>($b['deleted']<=>$a['deleted']) ?: strcmp($a['name'],$b['name']));
$byPerformance=array_slice($byPerformance,0,10);
$byCreated=array_slice($byCreated,0,10);
$byDeleted=array_slice($byDeleted,0,10);

$totalCreated=array_sum(array_column($rows,'created'));
$totalDeleted=array_sum(array_column($rows,'deleted'));
$totalNet=$totalCreated-$totalDeleted;

function statsLevelBadge(array $row): string {
    if ((int)$row['id']===0) return 'Painel principal';
    return 'Nível '.max(1,(int)$row['level']);
}

require __DIR__ . '/includes/header.php';
?>
<section class="analytics-page client-stats-page">
    <div class="analytics-toolbar">
        <div>
            <span class="eyebrow">Top 10</span>
            <h1>Desempenho real de clientes</h1>
            <p>Dados limitados à sua árvore de revendas. O Super Admin visualiza o painel completo.</p>
        </div>
        <form method="get" class="analytics-filters">
            <select name="reseller_id" aria-label="Revenda">
                <option value="-1">Todas as revendas</option>
                <?php if (panelIsSuperAdmin($user)): ?><option value="0" <?= $selectedReseller===0?'selected':'' ?>><?= panelE(panelPrimaryUsername()) ?></option><?php endif; ?>
                <?php foreach ($allowedRows as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= $selectedReseller===(int)$r['id']?'selected':'' ?>><?= panelE((string)$r['username']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="period" aria-label="Período">
                <option value="7" <?= $period==='7'?'selected':'' ?>>Últimos 7 dias</option>
                <option value="30" <?= $period==='30'?'selected':'' ?>>Últimos 30 dias</option>
                <option value="90" <?= $period==='90'?'selected':'' ?>>Últimos 90 dias</option>
                <option value="365" <?= $period==='365'?'selected':'' ?>>Últimos 12 meses</option>
                <option value="all" <?= $period==='all'?'selected':'' ?>>Todo o período</option>
            </select>
            <button type="submit" class="filter-btn"><i class="fa-solid fa-filter"></i> Filtrar</button>
            <a href="estatisticas-clientes.php" class="clear-btn"><i class="fa-solid fa-circle-xmark"></i> Limpar Filtro</a>
        </form>
    </div>

    <div class="analytics-summary">
        <article><span class="summary-icon green"><i class="fa-solid fa-user-plus"></i></span><div><strong><?= number_format($totalCreated,0,',','.') ?></strong><small>Clientes criados</small></div></article>
        <article><span class="summary-icon red"><i class="fa-solid fa-user-minus"></i></span><div><strong><?= number_format($totalDeleted,0,',','.') ?></strong><small>Clientes excluídos</small></div></article>
        <article><span class="summary-icon blue"><i class="fa-solid fa-chart-line"></i></span><div><strong><?= ($totalNet>=0?'+':'').number_format($totalNet,0,',','.') ?></strong><small>Saldo do período</small></div></article>
    </div>

    <div class="stats-top-grid">
        <article class="ranking-card">
            <header><h2>Desempenho</h2><span>Criados − excluídos</span></header>
            <div class="ranking-head"><span>Revenda</span><span>Criado</span><span>Excluído</span><span>Saldo</span></div>
            <?php foreach ($byPerformance as $row): ?>
                <div class="ranking-row">
                    <div><strong><?= panelE($row['name']) ?></strong><small><?= panelE(statsLevelBadge($row)) ?></small></div>
                    <b class="metric green"><?= $row['created'] ?></b><b class="metric red"><?= $row['deleted'] ?></b><b class="metric blue"><?= ($row['performance']>=0?'+':'').$row['performance'] ?></b>
                </div>
            <?php endforeach; ?>
            <?php if (!$byPerformance): ?><div class="analytics-empty">Ainda não há dados nesse período.</div><?php endif; ?>
        </article>

        <article class="ranking-card">
            <header><h2>Clientes Criados</h2><span>Top 10</span></header>
            <div class="ranking-head two"><span>Revenda</span><span>Criado</span></div>
            <?php foreach ($byCreated as $row): ?>
                <div class="ranking-row two"><div><strong><?= panelE($row['name']) ?></strong><small><?= panelE(statsLevelBadge($row)) ?></small></div><b class="metric green"><?= $row['created'] ?></b></div>
            <?php endforeach; ?>
            <?php if (!$byCreated): ?><div class="analytics-empty">Nenhum cliente criado nesse período.</div><?php endif; ?>
        </article>

        <article class="ranking-card">
            <header><h2>Clientes Excluídos</h2><span>Top 10</span></header>
            <div class="ranking-head two"><span>Revenda</span><span>Excluído</span></div>
            <?php foreach ($byDeleted as $row): ?>
                <div class="ranking-row two"><div><strong><?= panelE($row['name']) ?></strong><small><?= panelE(statsLevelBadge($row)) ?></small></div><b class="metric red"><?= $row['deleted'] ?></b></div>
            <?php endforeach; ?>
            <?php if (!$byDeleted): ?><div class="analytics-empty">Nenhuma exclusão registrada nesse período.</div><?php endif; ?>
        </article>
    </div>
    <p class="analytics-note"><i class="fa-solid fa-circle-info"></i> As exclusões passam a ser registradas a partir desta atualização. Os clientes criados são lidos diretamente dos cadastros reais do painel.</p>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
