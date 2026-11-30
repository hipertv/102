<?php
declare(strict_types=1);

$pageTitle = 'Clientes';
$activeMenu = 'clientes';

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/panel_db.php';
require_once __DIR__ . '/includes/client_ownership.php';

require_once __DIR__.'/includes/ws_renew_intent.php';

panelStartSession();

$tenantId = function_exists('whiteLabelCurrentTenantId')
    ? whiteLabelCurrentTenantId()
    : 0;
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser) && !panelUserCanPrefix('clients.', $authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Clientes.');
}

$csrf = panelCsrfToken();
$db = panelDb();
panelEnsureClientOwnershipSchema();

$q = trim((string)($_GET['q'] ?? ''));
$serverFilter = (int)($_GET['server_id'] ?? 0);
$statusFilter = trim((string)($_GET['status'] ?? ''));
$planFilter = (int)($_GET['plan_id'] ?? 0);
$testFilter = trim((string)($_GET['test'] ?? ''));
$resellerFilter = trim((string)($_GET['reseller_name'] ?? ''));
$connectionsFilter = trim((string)($_GET['connections'] ?? ''));
$createdFrom = trim((string)($_GET['created_from'] ?? ''));
$createdTo = trim((string)($_GET['created_to'] ?? ''));
$expiresFrom = trim((string)($_GET['expires_from'] ?? ''));
$expiresTo = trim((string)($_GET['expires_to'] ?? ''));

$where = [];
$params = [];

$allowedResellerNames = panelIsSuperAdmin($authUser)
    ? []
    : panelAccessibleResellerUsernames(true);

/*
 * Escopo por hierarquia real:
 * - o próprio revenda vê os clientes dele;
 * - os níveis acima veem os clientes dos descendentes;
 * - irmãos/ramos diferentes nunca se misturam;
 * - somente o Super Admin vê todos os clientes do painel.
 */
panelClientAppendScope($where, $params, 'c', $authUser, 'list_scope');

if ($q !== '') {
    $where[] =
        '(c.username LIKE :q
          OR c.customer_name LIKE :q
          OR c.email LIKE :q
          OR c.whatsapp LIKE :q)';
    $params[':q'] = '%' . $q . '%';
}

if ($serverFilter > 0) {
    $where[] = 'c.server_id = :server_id';
    $params[':server_id'] = $serverFilter;
}

if (in_array($statusFilter, ['active', 'blocked'], true)) {
    $where[] = 'c.status = :status';
    $params[':status'] = $statusFilter;
}

if ($planFilter > 0) {
    $where[] = 'c.plan_id = :plan_id';
    $params[':plan_id'] = $planFilter;
}

if ($testFilter === '1') {
    $where[] = 'c.is_test = 1';
} elseif ($testFilter === '0') {
    $where[] = 'c.is_test = 0';
}

if ($resellerFilter !== '') {
    $where[] = 'c.reseller_name = :reseller_name';
    $params[':reseller_name'] = $resellerFilter;
}

if (
    $connectionsFilter !== ''
    && ctype_digit($connectionsFilter)
) {
    $where[] = 'c.connections = :connections';
    $params[':connections'] = (int)$connectionsFilter;
}

if ($createdFrom !== '') {
    $where[] = 'datetime(c.created_at) >= datetime(:created_from)';
    $params[':created_from'] = $createdFrom . ' 00:00:00';
}

if ($createdTo !== '') {
    $where[] = 'datetime(c.created_at) <= datetime(:created_to)';
    $params[':created_to'] = $createdTo . ' 23:59:59';
}

if ($expiresFrom !== '') {
    $where[] = 'datetime(c.expires_at) >= datetime(:expires_from)';
    $params[':expires_from'] = $expiresFrom . ' 00:00:00';
}

if ($expiresTo !== '') {
    $where[] = 'datetime(c.expires_at) <= datetime(:expires_to)';
    $params[':expires_to'] = $expiresTo . ' 23:59:59';
}

$whereSql = $where
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

$countSt = $db->prepare(
    'SELECT COUNT(*)
     FROM clients AS c
     ' . $whereSql
);
$countSt->execute($params);
$total = (int)$countSt->fetchColumn();

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
$totalPages = max(1, (int)ceil(max(1, $total) / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sql =
    'SELECT
        c.*,
        s.name AS server_name,
        p.name AS plan_name,
        COALESCE(p.my_price,p.price) AS plan_price,
        p.adult_content
     FROM clients AS c
     LEFT JOIN servers AS s
        ON s.id = c.server_id
     LEFT JOIN plans AS p
        ON p.id = c.plan_id
     '
     . $whereSql
     . '
     ORDER BY c.id DESC
     LIMIT :limit OFFSET :offset';

$st = $db->prepare($sql);

foreach ($params as $key => $value) {
    $st->bindValue($key, $value);
}

$st->bindValue(':limit', $perPage, PDO::PARAM_INT);
$st->bindValue(':offset', $offset, PDO::PARAM_INT);
$st->execute();

$clients = $st->fetchAll();

foreach ($clients as &$clientRow) {
    $clientRow['hierarchy_blocked'] = panelClientHierarchyBlocked($clientRow) ? 1 : 0;
}
unset($clientRow);

if (panelIsSuperAdmin($authUser)) {
    $servers = $db->query(
        "SELECT id,name FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order ASC,id ASC"
    )->fetchAll();
    $plans = $db->query(
        "SELECT id,server_id,name,is_test FROM plans WHERE tenant_id=:tenant_id ORDER BY sort_order ASC,id ASC"
    )->fetchAll();
    $resellers = $db->query(
        "SELECT DISTINCT reseller_name FROM clients WHERE reseller_name<>'' ORDER BY reseller_name ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $paidPlans = $db->query(
        "SELECT id,server_id,name,COALESCE(my_price,price) AS price,is_test,credits,connections,duration_value,duration_unit,adult_content
         FROM plans WHERE status='active' ORDER BY sort_order ASC,id ASC"
    )->fetchAll();
} else {
    $currentResellerId = (int)$authUser['account_id'];
    $srv = $db->prepare("SELECT s.id,s.name FROM servers s
        INNER JOIN reseller_servers rs ON rs.server_id=s.id
        WHERE rs.reseller_id=:rid AND rs.sync_status='synced' AND s.status='active'
        ORDER BY s.sort_order,s.id");
    $srv->execute([':rid'=>$currentResellerId]);
    $servers = $srv->fetchAll() ?: [];
    $serverIds = array_map(static fn(array $r): int => (int)$r['id'], $servers ?: []);
    if ($serverIds) {
        $ph = implode(',', array_fill(0, count($serverIds), '?'));
        $pst = $db->prepare("SELECT id,server_id,name,is_test FROM plans WHERE server_id IN ($ph) ORDER BY sort_order,id");
        foreach ($serverIds as $i=>$sid) $pst->bindValue($i+1,$sid,PDO::PARAM_INT);
        $pst->execute();
        $plans = $pst->fetchAll() ?: [];

        $pp = $db->prepare("SELECT id,server_id,name,COALESCE(my_price,price) AS price,is_test,credits,connections,duration_value,duration_unit,adult_content
            FROM plans WHERE status='active' AND server_id IN ($ph) ORDER BY sort_order,id");
        foreach ($serverIds as $i=>$sid) $pp->bindValue($i+1,$sid,PDO::PARAM_INT);
        $pp->execute();
        $paidPlans = $pp->fetchAll() ?: [];
    } else {
        $plans = [];
        $paidPlans = [];
    }
    $resellers = $allowedResellerNames;
}

function clientExpiryDisplay(string $value): string
{
    $value = trim($value);

    if ($value === '') {
        return 'Sem vencimento';
    }

    if (ctype_digit($value) && (int)$value > 100000) {
        return date('d/m/Y, H:i:s', (int)$value);
    }

    try {
        return (
            new DateTimeImmutable($value)
        )->format('d/m/Y, H:i:s');
    } catch (Throwable $e) {
        return $value;
    }
}

require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="assets/css/clients.css?r22=1">

<section class="clients-page">

    <div
        class="official-toast"
        id="officialClientToast"
        role="status"
        aria-live="polite"
        aria-hidden="true"
    >
        <span class="official-toast-icon">
            <i class="fa-solid fa-check"></i>
        </span>

        <strong id="officialClientToastText">
            Concluído
        </strong>

        <button
            type="button"
            id="officialClientToastClose"
            aria-label="Fechar aviso"
        >
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>
    <div class="clients-card">

        <form class="clients-filters official-clients-filters" method="get">

            <div class="official-filter-row row-one">
                <div class="filter-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input
                        type="search"
                        name="q"
                        value="<?= panelE($q) ?>"
                        placeholder="Pesquisar"
                    >
                </div>

                <select name="reseller_name">
                    <option value="">Revendas</option>

                    <?php foreach ($resellers as $resellerName): ?>
                        <option
                            value="<?= panelE((string)$resellerName) ?>"
                            <?= $resellerFilter === (string)$resellerName ? 'selected' : '' ?>
                        >
                            <?= panelE((string)$resellerName) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <div class="official-date-range">
                    <i class="fa-regular fa-calendar"></i>
                    <input
                        type="date"
                        name="expires_from"
                        value="<?= panelE($expiresFrom) ?>"
                        aria-label="Vencimento de"
                    >
                    <span>-</span>
                    <input
                        type="date"
                        name="expires_to"
                        value="<?= panelE($expiresTo) ?>"
                        aria-label="Vencimento até"
                    >
                </div>

                <a class="clients-filter-clear" href="clientes.php">
                    <i class="fa-solid fa-circle-xmark"></i>
                    Limpar Filtro
                </a>

                <a class="clients-add-btn" href="cliente.php">
                    <i class="fa-solid fa-circle-plus"></i>
                    Adicionar
                </a>
            </div>

            <div class="official-filter-row row-two">
                <div class="official-date-range">
                    <i class="fa-regular fa-calendar"></i>
                    <input
                        type="date"
                        name="created_from"
                        value="<?= panelE($createdFrom) ?>"
                        aria-label="Criado de"
                    >
                    <span>-</span>
                    <input
                        type="date"
                        name="created_to"
                        value="<?= panelE($createdTo) ?>"
                        aria-label="Criado até"
                    >
                </div>

                <select name="status">
                    <option value="">Situação</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Ativo</option>
                    <option value="blocked" <?= $statusFilter === 'blocked' ? 'selected' : '' ?>>Bloqueado</option>
                </select>

                <select name="plan_id">
                    <option value="0">Plano</option>

                    <?php foreach ($plans as $plan): ?>
                        <option
                            value="<?= (int)$plan['id'] ?>"
                            <?= $planFilter === (int)$plan['id'] ? 'selected' : '' ?>
                        >
                            <?= panelE((string)$plan['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button class="official-blue-wide" id="clientsExportBtn" type="button" title="Baixar a lista filtrada em CSV">
                    <i class="fa-solid fa-file-arrow-down"></i>
                    Exportar CSV
                </button>
                <label class="official-blue-wide clients-import-label" title="Importar CSV">
                    <i class="fa-solid fa-file-arrow-up"></i> Importar CSV
                    <input id="clientsImportFile" type="file" accept=".csv,text/csv" hidden>
                </label>
            </div>

            <div class="official-filter-row row-three">
                <select name="test">
                    <option value="">Teste</option>
                    <option value="1" <?= $testFilter === '1' ? 'selected' : '' ?>>Sim</option>
                    <option value="0" <?= $testFilter === '0' ? 'selected' : '' ?>>Não</option>
                </select>

                <select name="server_id">
                    <option value="0">Servidor</option>

                    <?php foreach ($servers as $server): ?>
                        <option
                            value="<?= (int)$server['id'] ?>"
                            <?= $serverFilter === (int)$server['id'] ? 'selected' : '' ?>
                        >
                            <?= panelE((string)$server['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="connections">
                    <option value="">Conexões</option>
                    <?php foreach ([1,2,3,4,5] as $conn): ?>
                        <option
                            value="<?= $conn ?>"
                            <?= $connectionsFilter === (string)$conn ? 'selected' : '' ?>
                        >
                            <?= $conn ?> conexão<?= $conn > 1 ? 'ões' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button class="official-blue-wide" id="clientsCardsBtn" type="button" aria-pressed="false" title="Alternar visualização">
                    <i class="fa-solid fa-table-cells-large"></i>
                    Mudar para Cards
                </button>

                <button
                    class="clients-filter-submit official-hidden-submit"
                    type="submit"
                >
                    Filtrar
                </button>
            </div>

        </form>

        <div class="clients-table-top">
            <span>
                <?= $total > 0
                    ? (
                        ($offset + 1)
                        . ' até '
                        . min($offset + $perPage, $total)
                        . ' de '
                        . $total
                    )
                    : '0 clientes'
                ?>
            </span>
        </div>

        <div class="clients-table-wrap">
            <table class="clients-table">
                <thead>
                    <tr>
                        <th>USUÁRIO</th>
                        <th>DATAS</th>
                        <th>SITUAÇÃO</th>
                        <th>DETALHES</th>
                        <th>AÇÕES RÁPIDAS</th>
                        <th>AÇÕES</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (!$clients): ?>
                    <tr>
                        <td colspan="6">
                            <div class="clients-empty">
                                <i class="fa-solid fa-users"></i>
                                <strong>Nenhum cliente para mostrar</strong>
                                <span>
                                    Os testes criados no Dashboard aparecem aqui automaticamente.
                                </span>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>

                <?php foreach ($clients as $client): ?>
                    <tr>
                        <td>
                            <div class="client-main">
                                <a
                                    href="cliente.php?id=<?= (int)$client['id'] ?>"
                                    class="client-username"
                                >
                                    <?= panelE((string)$client['username']) ?>
                                </a>

                                <span>
                                    <?= panelE((string)($client['server_name'] ?? 'Servidor removido')) ?>
                                </span>

                                <span>
                                    <?= panelE((string)($client['plan_name'] ?? 'Plano removido')) ?>
                                    <?php if (!empty($client['adult_content'])): ?>
                                        🔞
                                    <?php endif; ?>
                                </span>

                                <?php
                                    $clientOwnerId = (int)($client['reseller_id'] ?? 0);
                                    $isOwnClient = !panelIsSuperAdmin($authUser)
                                        && $clientOwnerId > 0
                                        && $clientOwnerId === (int)$authUser['account_id'];
                                ?>
                                <span class="client-owner-line">
                                    <i class="fa-solid <?= $isOwnClient ? 'fa-user' : 'fa-code-branch' ?>"></i>
                                    <?php if ($isOwnClient): ?>
                                        Cliente próprio
                                    <?php else: ?>
                                        Revenda: <?= panelE((string)$client['reseller_name']) ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                        </td>

                        <td>
                            <div class="client-dates">
                                <strong>
                                    <?= panelE(
                                        clientExpiryDisplay(
                                            (string)$client['expires_at']
                                        )
                                    ) ?>
                                </strong>

                                <span>
                                    Criado em
                                    <?= panelE(
                                        clientExpiryDisplay(
                                            (string)$client['created_at']
                                        )
                                    ) ?>
                                </span>
                            </div>
                        </td>

                        <td>
                            <div class="client-badges">
                                <?php $clientEffectiveBlocked = $client['status'] === 'blocked' || !empty($client['hierarchy_blocked']); ?>
                                <span class="client-status <?= $clientEffectiveBlocked ? 'blocked' : 'active' ?>">
                                    <?= !empty($client['hierarchy_blocked'])
                                        ? 'Bloqueado pela revenda'
                                        : ($client['status'] === 'blocked' ? 'Bloqueado' : 'Ativo')
                                    ?>
                                </span>

                                <span class="client-type">IPTV</span>

                                <?php if (!empty($client['is_test'])): ?>
                                    <span class="client-test">Teste</span>
                                <?php endif; ?>
                            </div>
                        </td>

                        <td>
                            <div class="client-details">
                                <?php if (empty($client['is_test'])): ?>
                                    <span>
                                        Plano: R$
                                        <?= number_format(
                                            (float)$client['price'],
                                            2,
                                            ',',
                                            '.'
                                        ) ?>
                                    </span>
                                <?php endif; ?>

                                <span>
                                    Conexões:
                                    <?= max(1, (int)$client['connections']) ?>
                                </span>
                            </div>
                        </td>

                        <td>
                            <div class="client-quick-actions">
                                <a
                                    class="client-icon-btn gray"
                                    href="cliente.php?id=<?= (int)$client['id'] ?>"
                                    title="Editar"
                                >
                                    <i class="fa-solid fa-pen"></i>
                                </a>

                                <button
                                    class="client-icon-btn blue playlist-client-btn"
                                    type="button"
                                    data-client-id="<?= (int)$client['id'] ?>"
                                    title="Playlist / Template"
                                >
                                    <i class="fa-solid fa-desktop"></i>
                                </button>

                                <button
                                    class="client-icon-btn yellow renew-client-btn"
                                    data-version="<?= wsRenewVersion($client) ?>"
                                    data-test="<?= (int)$client['is_test'] ?>"
                                    type="button"
                                    data-client-id="<?= (int)$client['id'] ?>"
                                    data-server-id="<?= (int)$client['server_id'] ?>"
                                    title="Renovar"
                                >
                                    <i class="fa-solid fa-calendar-plus"></i>
                                </button>

                                <button
                                    class="client-icon-btn purple sync-client-btn"
                                    type="button"
                                    data-client-id="<?= (int)$client['id'] ?>"
                                    title="Sincronizar"
                                >
                                    <i class="fa-solid fa-arrows-rotate"></i>
                                </button>

                                <?php if ($client['status'] === 'blocked'): ?>
                                    <button
                                        class="client-icon-btn green client-toggle-btn"
                                        type="button"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                        data-action="enable"
                                        title="Ativar"
                                    >
                                        <i class="fa-solid fa-circle-play"></i>
                                    </button>
                                <?php else: ?>
                                    <button
                                        class="client-icon-btn green client-toggle-btn"
                                        type="button"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                        data-action="disable"
                                        title="Bloquear"
                                    >
                                        <i class="fa-solid fa-ban"></i>
                                    </button>
                                <?php endif; ?>

                                <button
                                    class="client-icon-btn red delete-client-btn"
                                    type="button"
                                    data-client-id="<?= (int)$client['id'] ?>"
                                    data-username="<?= panelE((string)$client['username']) ?>"
                                    title="Excluir"
                                >
                                    <i class="fa-solid fa-trash"></i>
                                </button>
                            </div>
                        </td>

                        <td>
                            <div class="client-actions-wrap">
                                <button
                                    type="button"
                                    class="client-actions-btn"
                                    data-actions-id="<?= (int)$client['id'] ?>"
                                >
                                    Ações
                                </button>

                                <div
                                    class="client-actions-menu"
                                    id="clientActions<?= (int)$client['id'] ?>"
                                >
                                    <a href="cliente.php?id=<?= (int)$client['id'] ?>">
                                        Editar
                                    </a>

                                    <button
                                        type="button"
                                        class="playlist-client-btn"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                    >
                                        Playlist / Template
                                    </button>

                                    <button
                                        type="button"
                                        class="renew-client-btn"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                    data-version="<?= wsRenewVersion($client) ?>"
                                    data-test="<?= (int)$client['is_test'] ?>"
                                        data-server-id="<?= (int)$client['server_id'] ?>"
                                    >
                                        Renovar
                                    </button>

                                    <button
                                        type="button"
                                        class="change-plan-client-btn"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                    data-version="<?= wsRenewVersion($client) ?>"
                                    data-test="<?= (int)$client['is_test'] ?>"
                                        data-server-id="<?= (int)$client['server_id'] ?>"
                                    >
                                        Alterar Plano
                                    </button>

                                    <button
                                        type="button"
                                        class="sync-client-btn"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                    >
                                        Sincronizar
                                    </button>

                                    <button
                                        type="button"
                                        class="client-toggle-btn"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                        data-action="<?= $client['status'] === 'blocked' ? 'enable' : 'disable' ?>"
                                    >
                                        <?= $client['status'] === 'blocked'
                                            ? 'Ativar'
                                            : 'Bloquear'
                                        ?>
                                    </button>

                                    <button
                                        type="button"
                                        disabled
                                        title="Migração será implementada na próxima etapa."
                                    >
                                        Migrar Servidor
                                    </button>

                                    <button
                                        type="button"
                                        class="delete-client-btn danger"
                                        data-client-id="<?= (int)$client['id'] ?>"
                                        data-username="<?= panelE((string)$client['username']) ?>"
                                    >
                                        Excluir
                                    </button>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="clients-pagination">
                <?php
                $query = $_GET;
                ?>

                <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
                    <?php
                    $query['page'] = $i;
                    ?>
                    <a
                        href="?<?= panelE(http_build_query($query)) ?>"
                        class="<?= $i === $page ? 'active' : '' ?>"
                    >
                        <?= $i ?>
                    </a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<div class="client-modal" id="clientTemplateModal" role="dialog" aria-modal="true" aria-labelledby="detailsTitle" aria-hidden="true">
    <div class="client-modal-dialog template-dialog">
        <div class="client-modal-head">
            <strong id="detailsTitle"><i class="fa-solid fa-address-card" aria-hidden="true"></i> Detalhes do Cliente</strong>

            <button
                type="button"
                class="client-modal-close" aria-label="Fechar"
                data-client-modal-close
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="client-modal-body">
            <pre class="access-message" id="clientTemplateTextMessage" tabindex="0" aria-label="Mensagem do cliente"></pre>

            <div class="client-modal-actions">
                <button
                    type="button"
                    class="client-secondary-btn"
                    data-client-modal-close
                >
                    Fechar
                </button>

                <button
                    type="button"
                    class="client-primary-btn"
                    id="copyClientTemplate"
                >
                    <i class="fa-solid fa-copy"></i>
                    Copiar
                </button>
            </div>
        </div>
    </div>
</div>

<div class="client-modal" id="clientRenewModal" aria-hidden="true">
    <div class="client-modal-dialog renew-dialog">
        <div class="client-modal-head">
            <strong id="renewModalTitle">Renovar</strong>

            <button
                type="button"
                class="client-modal-close"
                data-client-modal-close
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="client-modal-body">
            <input type="hidden" id="renewClientId" value="0">
            <input type="hidden" id="renewServerId" value="0">
            <input type="hidden" id="renewAction" value="renew">

            <label class="client-modal-label">
                Plano
                <em>*</em>
            </label>

            <select id="renewPlanSelect">
                <option value="">Selecione</option>
            </select>

            <div class="renew-plan-help">
                Selecione o plano de destino. Um plano pago converte o teste em cliente.
            </div>

            <div class="client-modal-actions">
                <button
                    type="button"
                    class="client-secondary-btn"
                    data-client-modal-close
                >
                    Cancelar
                </button>

                <button
                    type="button"
                    class="client-primary-btn"
                    id="confirmRenewClient"
                >
                    Renovar
                    <i class="fa-solid fa-arrow-right"></i>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
window.WEBSTREAM_CLIENTS = {
    csrf: <?= json_encode($csrf) ?>,
    paidPlans: <?= json_encode(
        $paidPlans,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?>
};
</script>

<script src="assets/js/clients.js?v=20261119-renew3"></script>
<div id="wsCsvModal" class="ws-csv-modal" hidden aria-hidden="true" role="dialog" aria-modal="true" aria-label="Importar clientes de CSV">
 <div class="ws-csv-dialog"><h2>Importar clientes por CSV</h2>
 <p>Prévia de até 20 clientes. Colunas obrigatórias: <code>username;server_id;plan_id</code>. Colunas opcionais: <code>password;customer_name;email;whatsapp;notes</code>.</p>
 <p class="ws-csv-warning">A confirmação cria linhas reais no XUI.one, podendo consumir créditos. Não repita importações parcialmente concluídas sem conferir.</p>
 <div data-csv-info aria-live="polite"></div><pre data-csv-preview></pre>
 <a id="wsCsvRefresh" href="clientes.php" hidden>Atualizar lista de clientes</a>
 <div class="ws-csv-buttons"><button type="button" data-csv-close>Fechar</button><button type="button" data-csv-start disabled>Confirmar importação</button></div></div>
</div>
<script src="assets/js/ws-clients-csv.js?r22=1"></script>


<?php
require __DIR__ . '/includes/footer.php';
