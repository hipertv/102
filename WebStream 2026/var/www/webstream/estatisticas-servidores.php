<?php
declare(strict_types=1);

$pageTitle = 'Estatísticas dos Servidores';
$activeMenu = 'estatisticas_servidores';
$pageStyles = ['assets/css/analytics.css?v=20260831-r23'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/client_analytics.php';

panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserCan('servers.view_statistics_counters', $user)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar as Estatísticas dos Servidores.');
}

panelEnsureClientAnalyticsSchema();
$db = panelDb();
$allowedRows = panelAnalyticsAllowedResellers($user);
$allowedIds = array_map(static fn(array $r): int => (int)$r['id'], $allowedRows);
$selfId = panelIsSuperAdmin($user) ? 0 : (int)($user['account_id'] ?? 0);
$descIds = panelIsSuperAdmin($user)
    ? $allowedIds
    : array_values(array_filter($allowedIds, static fn(int $id): bool => $id !== $selfId));

if (panelIsSuperAdmin($user)) {
    $servers = $db->query("SELECT id,name,status,connection_ok,sort_order FROM servers WHERE status<>'hidden' ORDER BY sort_order,id")->fetchAll() ?: [];
} else {
    $st = $db->prepare("SELECT DISTINCT s.id,s.name,s.status,s.connection_ok,s.sort_order
        FROM servers s
        LEFT JOIN reseller_servers rs ON rs.server_id=s.id AND rs.reseller_id=:rid
        LEFT JOIN clients c ON c.server_id=s.id
        WHERE s.status<>'hidden' AND (rs.reseller_id IS NOT NULL OR c.reseller_id IN (
            WITH RECURSIVE tree(id) AS (
                SELECT id FROM resellers WHERE id=:root
                UNION ALL SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
            ) SELECT id FROM tree
        ))
        ORDER BY s.sort_order,s.id");
    $st->execute([':rid'=>$selfId, ':root'=>$selfId]);
    $servers = $st->fetchAll() ?: [];
}

function serverStatsAggregate(PDO $db, int $serverId, array $ids, bool $primeOnly = false): array
{
    $params=[':server'=>$serverId];
    $where=['c.server_id=:server'];
    if ($primeOnly) {
        $where[]='(c.reseller_id IS NULL OR c.reseller_id=0)';
    } elseif ($ids) {
        $ph=panelAnalyticsSqlPlaceholders($ids,'agg_',$params);
        $where[]="c.reseller_id IN ($ph)";
    } else {
        $where[]='1=0';
    }
    $sql="SELECT
        SUM(CASE WHEN c.status='active' THEN 1 ELSE 0 END) active,
        SUM(CASE WHEN c.status<>'active' THEN 1 ELSE 0 END) inactive,
        COUNT(*) total,
        COALESCE(SUM(c.connections),0) connections
        FROM clients c WHERE ".implode(' AND ',$where);
    $st=$db->prepare($sql);
    foreach ($params as $k=>$v) $st->bindValue($k,$v,PDO::PARAM_INT);
    $st->execute();
    $row=$st->fetch() ?: [];
    return [
        'active'=>(int)($row['active']??0),
        'inactive'=>(int)($row['inactive']??0),
        'total'=>(int)($row['total']??0),
        'connections'=>(int)($row['connections']??0),
    ];
}

function renderServerMetricCard(string $title, array $stats): void
{
    ?>
    <article class="server-metric-card">
        <h3><?= panelE($title) ?></h3>
        <div class="server-metrics">
            <div><i class="fa-solid fa-user-group green"></i><strong><?= number_format($stats['active'],0,',','.') ?></strong><small>Ativo</small></div>
            <div><i class="fa-solid fa-user-group red"></i><strong><?= number_format($stats['inactive'],0,',','.') ?></strong><small>Inativo</small></div>
            <div><i class="fa-solid fa-user-group gray"></i><strong><?= number_format($stats['total'],0,',','.') ?></strong><small>Total</small></div>
            <div><i class="fa-solid fa-user-group gold"></i><strong><?= number_format($stats['connections'],0,',','.') ?></strong><small>Limite de conexões</small></div>
        </div>
    </article>
    <?php
}

require __DIR__ . '/includes/header.php';
?>
<section class="analytics-page server-stats-page">
    <div class="analytics-toolbar simple">
        <div><span class="eyebrow">Dados do cadastro</span><h1>Estatísticas dos Servidores</h1><p>Cada nível visualiza somente os clientes da própria árvore e das revendas abaixo dele.</p></div>
    </div>

    <?php if (!$servers): ?>
        <div class="analytics-empty large">Nenhum servidor disponível para a sua conta.</div>
    <?php endif; ?>

    <?php foreach ($servers as $server):
        $sid=(int)$server['id'];
        if (panelIsSuperAdmin($user)) {
            $own=serverStatsAggregate($db,$sid,[],true);
            $sub=serverStatsAggregate($db,$sid,$allowedIds,false);
            $totalParams=['active'=>$own['active']+$sub['active'],'inactive'=>$own['inactive']+$sub['inactive'],'total'=>$own['total']+$sub['total'],'connections'=>$own['connections']+$sub['connections']];
        } else {
            $own=serverStatsAggregate($db,$sid,[$selfId],false);
            $sub=serverStatsAggregate($db,$sid,$descIds,false);
            $totalParams=['active'=>$own['active']+$sub['active'],'inactive'=>$own['inactive']+$sub['inactive'],'total'=>$own['total']+$sub['total'],'connections'=>$own['connections']+$sub['connections']];
        }

        $detailParams=[':server'=>$sid];
        $detailWhere=['c.server_id=:server'];
        if (panelIsSuperAdmin($user)) {
            // all real clients, including prime
        } elseif ($allowedIds) {
            $ph=panelAnalyticsSqlPlaceholders($allowedIds,'detail_',$detailParams);
            $detailWhere[]="c.reseller_id IN ($ph)";
        } else {
            $detailWhere[]='1=0';
        }
        $detailSql="SELECT COALESCE(c.reseller_id,0) reseller_id,
                CASE WHEN c.reseller_id IS NULL OR c.reseller_id=0 THEN ".panelDb()->quote(panelPrimaryUsername())." ELSE COALESCE(r.username,c.reseller_name) END reseller_name,
                SUM(CASE WHEN c.status='active' THEN 1 ELSE 0 END) active,
                SUM(CASE WHEN c.status<>'active' THEN 1 ELSE 0 END) inactive,
                COUNT(*) total,COALESCE(SUM(c.connections),0) connections
            FROM clients c LEFT JOIN resellers r ON r.id=c.reseller_id
            WHERE ".implode(' AND ',$detailWhere)."
            GROUP BY COALESCE(c.reseller_id,0),reseller_name
            ORDER BY total DESC,reseller_name";
        $dst=$db->prepare($detailSql);
        foreach ($detailParams as $k=>$v) $dst->bindValue($k,$v,PDO::PARAM_INT);
        $dst->execute();
        $details=$dst->fetchAll() ?: [];
    ?>
        <section class="server-stat-section">
            <header class="server-stat-title">
                <div><h2><?= panelE((string)$server['name']) ?></h2><span class="server-health <?= !empty($server['connection_ok'])?'online':'offline' ?>"><i class="fa-solid fa-circle"></i><?= !empty($server['connection_ok'])?'Online':'Sem confirmação' ?></span></div>
            </header>
            <?php renderServerMetricCard('Clientes - Servidor',$totalParams); ?>
            <div class="server-two-grid">
                <?php renderServerMetricCard('Clientes - Próprios',$own); ?>
                <?php renderServerMetricCard('Clientes - Subrevendas',$sub); ?>
            </div>

            <details class="server-reseller-details">
                <summary><i class="fa-solid fa-sitemap"></i> Ver dados por revenda <span><?= count($details) ?> conta(s)</span></summary>
                <div class="reseller-detail-table">
                    <div class="detail-head"><span>Revenda</span><span>Ativos</span><span>Inativos</span><span>Total</span><span>Limite de conexões</span></div>
                    <?php foreach ($details as $row): ?>
                        <div class="detail-row"><strong><?= panelE((string)$row['reseller_name']) ?></strong><span class="green"><?= (int)$row['active'] ?></span><span class="red"><?= (int)$row['inactive'] ?></span><span><?= (int)$row['total'] ?></span><span class="gold"><?= (int)$row['connections'] ?></span></div>
                    <?php endforeach; ?>
                    <?php if (!$details): ?><div class="analytics-empty">Nenhum cliente desse servidor na sua árvore.</div><?php endif; ?>
                </div>
            </details>
        </section>
    <?php endforeach; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
