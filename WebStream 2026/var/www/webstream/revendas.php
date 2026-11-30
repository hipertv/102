<?php
declare(strict_types=1);

$pageTitle = 'Revendas';
$activeMenu = 'revendas';
$pageStyles = ['assets/css/resellers.css?v=20260831-r14'];
$pageScripts = ['assets/js/resellers.js?v=20260831-r29'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/resellers.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/monthly.php';

panelStartSession();

$tenantId = function_exists('whiteLabelCurrentTenantId')
    ? whiteLabelCurrentTenantId()
    : 0;
$authUser = panelRequireLogin();
$minCreateResellerCredits = max(0, panelSettingInt('resellers.min_create_credits', 10));
panelEnsureResellersSchema();
panelEnsureMonthlySchema();
resellerEnsureGlobalServerAccess();

$csrf = panelCsrfToken();
$db = panelDb();
$monthlyPlans = panelMonthlyPlansForOwner($authUser, true);

$q = trim((string)($_GET['q'] ?? ''));
$roleId = (int)($_GET['role_id'] ?? 0);
$status = trim((string)($_GET['status'] ?? ''));
$credits = trim((string)($_GET['credits'] ?? ''));
$reloadFrom = trim((string)($_GET['reload_from'] ?? ''));
$reloadTo = trim((string)($_GET['reload_to'] ?? ''));
$createdFrom = trim((string)($_GET['created_from'] ?? ''));
$createdTo = trim((string)($_GET['created_to'] ?? ''));
$monthly = trim((string)($_GET['monthly'] ?? ''));
$masterId = (int)($_GET['master_id'] ?? -1);

$where = [];
$params = [];

if (!panelIsSuperAdmin($authUser) && !panelUserHasAnyPermission([
    'resellers.pages','resellers.create','resellers.edit','resellers.edit_master',
    'resellers.delete','resellers.block','resellers.unblock'
], $authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Revendas.');
}

$visibleResellerIds = [];
if (!panelIsSuperAdmin($authUser)) {
    $rootScopeId = (int)$authUser['account_id'];
    $visibleResellerIds = panelDescendantResellerIds($rootScopeId, false);
    if (!$visibleResellerIds) {
        $where[] = '1 = 0';
    } else {
        /* One parameter regardless of hierarchy size. */
        $params[':scope_root'] = $rootScopeId;
        $where[] = "r.id IN (
            WITH RECURSIVE tree(id) AS (
                SELECT id FROM resellers WHERE id=:scope_root
                UNION ALL
                SELECT rr.id FROM resellers rr INNER JOIN tree t ON rr.master_reseller_id=t.id
            ) SELECT id FROM tree WHERE id<>:scope_root
        )";
    }
}

if ($q !== '') {
    $where[] = '(r.username LIKE :q OR r.customer_name LIKE :q OR r.email LIKE :q)';
    $params[':q'] = '%' . $q . '%';
}
if ($roleId > 0) {
    $where[] = 'r.permission_role_id = :role';
    $params[':role'] = $roleId;
}
if (in_array($status, ['active', 'blocked'], true)) {
    $where[] = 'r.status = :status';
    $params[':status'] = $status;
}
$infiniteCreditSql = "EXISTS(
    SELECT 1 FROM permission_role_values piv
    WHERE piv.role_id = r.permission_role_id
      AND piv.permission_key = 'credits.infinite'
      AND piv.enabled = 1
)";
if ($credits === 'zero') {
    $where[] = 'NOT (' . $infiniteCreditSql . ') AND r.credits <= 0';
} elseif ($credits === 'positive') {
    $where[] = '((' . $infiniteCreditSql . ') OR r.credits > 0)';
} elseif ($credits === 'infinite') {
    $where[] = $infiniteCreditSql;
}
if ($monthly === '1') {
    $where[] = 'r.monthly_enabled = 1';
} elseif ($monthly === '0') {
    $where[] = 'r.monthly_enabled = 0';
}
if ($reloadFrom !== '') {
    $where[] = 'datetime(r.last_reload_at) >= datetime(:rf)';
    $params[':rf'] = $reloadFrom . ' 00:00:00';
}
if ($reloadTo !== '') {
    $where[] = 'datetime(r.last_reload_at) <= datetime(:rt)';
    $params[':rt'] = $reloadTo . ' 23:59:59';
}
if ($createdFrom !== '') {
    $where[] = 'datetime(r.created_at) >= datetime(:cf)';
    $params[':cf'] = $createdFrom . ' 00:00:00';
}
if ($createdTo !== '') {
    $where[] = 'datetime(r.created_at) <= datetime(:ct)';
    $params[':ct'] = $createdTo . ' 23:59:59';
}
if ($masterId === 0) {
    $where[] = 'r.master_reseller_id IS NULL';
} elseif ($masterId > 0) {
    $where[] = 'r.master_reseller_id = :master';
    $params[':master'] = $masterId;
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$count = $db->prepare('SELECT COUNT(*) FROM resellers r ' . $whereSql);
$count->execute($params);
$total = (int)$count->fetchColumn();

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
$pages = max(1, (int)ceil(max(1, $total) / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$sql = "SELECT
            r.*,
            pr.name AS permission_name,
            m.username AS master_name,
            CASE WHEN EXISTS(
                SELECT 1 FROM permission_role_values piv
                WHERE piv.role_id = r.permission_role_id
                  AND piv.permission_key = 'credits.infinite'
                  AND piv.enabled = 1
            ) THEN 1 ELSE 0 END AS infinite_credits,
            (SELECT COUNT(*) FROM clients c WHERE c.reseller_name = r.username) AS client_count
        FROM resellers r
        LEFT JOIN permission_roles pr ON pr.id = r.permission_role_id
        LEFT JOIN resellers m ON m.id = r.master_reseller_id
        $whereSql
        ORDER BY r.id DESC
        LIMIT :lim OFFSET :off";
$st = $db->prepare($sql);
foreach ($params as $k => $v) {
    $st->bindValue($k, $v);
}
$st->bindValue(':lim', $perPage, PDO::PARAM_INT);
$st->bindValue(':off', $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll() ?: [];

$resellerServerMap = [];
if ($rows) {
    $rowIds = array_map(static fn(array $row): int => (int)$row['id'], $rows);
    $ph = implode(',', array_fill(0, count($rowIds), '?'));
    $mapSt = $db->prepare("SELECT reseller_id, server_id FROM reseller_servers WHERE reseller_id IN ($ph) AND sync_status = 'synced' ORDER BY server_id");
    foreach ($rowIds as $i => $rowId) {
        $mapSt->bindValue($i + 1, $rowId, PDO::PARAM_INT);
    }
    $mapSt->execute();
    foreach ($mapSt->fetchAll() ?: [] as $mapRow) {
        $rid = (int)$mapRow['reseller_id'];
        $resellerServerMap[$rid] ??= [];
        $resellerServerMap[$rid][] = (int)$mapRow['server_id'];
    }
    foreach ($rows as &$row) {
        $row['server_ids'] = $resellerServerMap[(int)$row['id']] ?? [];
    }
    unset($row);
}

$parentMap = [];
$statusMap = [];
foreach ($db->query('SELECT id,master_reseller_id,status FROM resellers WHERE tenant_id=:tenant_id')->fetchAll() ?: [] as $parentRow) {
    $parentMap[(int)$parentRow['id']] = $parentRow['master_reseller_id'] !== null ? (int)$parentRow['master_reseller_id'] : 0;
    $statusMap[(int)$parentRow['id']] = (string)($parentRow['status'] ?? 'active');
}
$levelMap = [];
$ancestorBlockedMap = [];
foreach ($rows as $levelRow) {
    $rid = (int)$levelRow['id'];
    $level = 1;
    $seen = [$rid => true];
    $parent = (int)($parentMap[$rid] ?? 0);
    $ancestorBlocked = false;
    while ($parent > 0 && !isset($seen[$parent]) && $level < 50) {
        $seen[$parent] = true;
        if (($statusMap[$parent] ?? 'active') !== 'active') {
            $ancestorBlocked = true;
        }
        $level++;
        $parent = (int)($parentMap[$parent] ?? 0);
    }
    $levelMap[$rid] = $level;
    $ancestorBlockedMap[$rid] = $ancestorBlocked;
}

$roles = panelPermissionRoles();
foreach ($roles as &$roleMeta) {
    $roleMeta['infinite_credits'] = resellerRoleHasInfiniteCredits((int)$roleMeta['id']) ? 1 : 0;
}
unset($roleMeta);
if (panelIsSuperAdmin($authUser)) {
    $servers = $db->query("SELECT id,name,dns_main FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")->fetchAll() ?: [];
} else {
    $srvSt = $db->prepare("SELECT s.id,s.name,s.dns_main FROM servers s
        INNER JOIN reseller_servers rs ON rs.server_id=s.id
        WHERE rs.reseller_id=:rid AND rs.sync_status IN ('synced','access','error') AND s.status='active'
        ORDER BY s.sort_order,s.id");
    $srvSt->execute([':rid'=>(int)$authUser['account_id']]);
    $servers = $srvSt->fetchAll() ?: [];
}

if (panelIsSuperAdmin($authUser)) {
    $masters = $db->query("SELECT id, username FROM resellers WHERE status = 'active' ORDER BY username")->fetchAll() ?: [];
    $createMasters = $masters;
    $masterRootLabel = panelPrimaryUsername();
    $masterRootValue = 0;
} else {
    $rootId = (int)$authUser['account_id'];
    $masterIds = panelDescendantResellerIds($rootId, true);
    $masters = [];
    if ($masterIds) {
        $mst = $db->prepare("WITH RECURSIVE tree(id) AS (
            SELECT id FROM resellers WHERE id=:root
            UNION ALL
            SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
        ) SELECT id,username FROM resellers
          WHERE id IN (SELECT id FROM tree) AND status='active' ORDER BY username");
        $mst->execute([':root'=>$rootId]);
        $masters = $mst->fetchAll() ?: [];
    }
    $masterRootLabel = (string)$authUser['username'];
    $masterRootValue = $rootId;
    $createMasters = panelUserCan('resellers.edit_master', $authUser)
        ? $masters
        : array_values(array_filter($masters, static fn(array $m): bool => (int)$m['id'] === $rootId));
}

$roleCreatePermissionMap = [
    'admin' => 'permissions.create_admin',
    'atendimento-cliente' => 'permissions.create_support',
    'dono-servidor' => 'permissions.create_server_owner',
    'revenda' => 'permissions.create_reseller',
    'revenda-master' => 'permissions.create_master',
    'revenda-ultra' => 'permissions.create_ultra',
];
$creatableRoles = [];
foreach ($roles as $role) {
    if (panelIsSuperAdmin($authUser)) {
        $creatableRoles[] = $role;
        continue;
    }
    $perm = $roleCreatePermissionMap[(string)$role['slug']] ?? 'permissions.create_reseller';
    if (panelUserCan($perm, $authUser)) $creatableRoles[] = $role;
}

$canCreateReseller = panelIsSuperAdmin($authUser) || panelUserCan('resellers.create', $authUser);
$canAddCredits = panelIsSuperAdmin($authUser) || panelUserHasAnyPermission(['credits.sell','credits.transfer','credits.infinite'], $authUser);
$canBlockReseller = panelIsSuperAdmin($authUser) || panelUserCan('resellers.block', $authUser);
$canUnblockReseller = panelIsSuperAdmin($authUser) || panelUserCan('resellers.unblock', $authUser);
$canEditReseller = panelIsSuperAdmin($authUser) || panelUserCan('resellers.edit', $authUser);
$canDeleteReseller = panelIsSuperAdmin($authUser) || panelUserCan('resellers.delete', $authUser);
$canImpersonate = panelIsSuperAdmin($authUser) || panelUserCan('resellers.impersonate', $authUser);

require __DIR__ . '/includes/header.php';
?>
<section class="resellers-page" data-csrf="<?= panelE($csrf) ?>">
    <form class="reseller-filter" method="get">
        <div class="mobile-filter-heading">
            <strong>Filtros de revendas</strong>
            <small>Pesquise e refine a lista sem sair da página.</small>
        </div>
        <div class="rf-grid">
            <label class="field field-search">
                <span>Pesquisar</span>
                <div class="field-control rf-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input name="q" value="<?= panelE($q) ?>" placeholder="Usuário, nome ou e-mail">
                </div>
            </label>

            <label class="field">
                <span>Revendas</span>
                <select name="master_id">
                    <option value="-1" <?= $masterId === -1 ? 'selected' : '' ?>>Todas</option>
                    <?php if (panelIsSuperAdmin($authUser)): ?>
                        <option value="0" <?= $masterId === 0 ? 'selected' : '' ?>><?= panelE(panelPrimaryUsername()) ?></option>
                    <?php endif; ?>
                    <?php foreach ($masters as $m): ?>
                        <option value="<?= (int)$m['id'] ?>" <?= $masterId === (int)$m['id'] ? 'selected' : '' ?>><?= panelE((string)$m['username']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="field field-range mobile-reload-range">
                <span>Última recarga</span>
                <div class="rf-range">
                    <i class="fa-regular fa-calendar"></i>
                    <input type="date" name="reload_from" value="<?= panelE($reloadFrom) ?>" aria-label="Última recarga de">
                    <span>-</span>
                    <input type="date" name="reload_to" value="<?= panelE($reloadTo) ?>" aria-label="Última recarga até">
                </div>
            </label>

            <label class="field field-range">
                <span>Criado de / até</span>
                <div class="rf-range">
                    <i class="fa-regular fa-calendar"></i>
                    <input type="date" name="created_from" value="<?= panelE($createdFrom) ?>">
                    <span>-</span>
                    <input type="date" name="created_to" value="<?= panelE($createdTo) ?>">
                </div>
            </label>

            <label class="field">
                <span>Situação</span>
                <select name="status">
                    <option value="">Todas</option>
                    <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Ativo</option>
                    <option value="blocked" <?= $status === 'blocked' ? 'selected' : '' ?>>Desativado</option>
                </select>
            </label>

            <label class="field">
                <span>Revenda Mensalista</span>
                <select name="monthly">
                    <option value="">Todas</option>
                    <option value="1" <?= $monthly === '1' ? 'selected' : '' ?>>Sim</option>
                    <option value="0" <?= $monthly === '0' ? 'selected' : '' ?>>Não</option>
                </select>
            </label>

            <label class="field">
                <span>Permissão</span>
                <select name="role_id">
                    <option value="0">Todas</option>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= (int)$r['id'] ?>" <?= $roleId === (int)$r['id'] ? 'selected' : '' ?>><?= panelE((string)$r['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="field">
                <span>Créditos</span>
                <select name="credits">
                    <option value="">Todos</option>
                    <option value="positive" <?= $credits === 'positive' ? 'selected' : '' ?>>Com créditos</option>
                    <option value="zero" <?= $credits === 'zero' ? 'selected' : '' ?>>Sem créditos</option>
                    <option value="infinite" <?= $credits === 'infinite' ? 'selected' : '' ?>>Créditos ilimitados</option>
                </select>
            </label>
        </div>

        <div class="rf-actions">
            <button class="clear" type="button" data-reset-filters><i class="fa-solid fa-circle-xmark"></i> Limpar Filtro</button>
            <?php if ($canCreateReseller && $creatableRoles): ?><button class="add" type="button" id="addResellerBtn"><i class="fa-solid fa-circle-plus"></i> Adicionar</button><?php endif; ?>
            <button class="cards" type="button"><i class="fa-solid fa-table-cells"></i><span class="desktop-card-label">Mudar para Cards</span><span class="mobile-card-label">Mudar para Tabela</span></button>
            <button class="message" type="button"><i class="fa-solid fa-envelope"></i> Enviar Mensagem</button>
            <button class="apply" type="submit">Aplicar filtro</button>
        </div>
    </form>

    <div class="reseller-list-head">
        <select>
            <option>20</option>
        </select>

        <div class="pager">
            <?php if ($page > 1): ?>
                <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>"><i class="fa-solid fa-angle-left"></i></a>
            <?php endif; ?>
            <?php for ($i = max(1, $page - 2); $i <= min($pages, $page + 3); $i++): ?>
                <a class="<?= $i === $page ? 'active' : '' ?>" href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"><?= $i ?></a>
            <?php endfor; ?>
            <?php if ($page < $pages): ?>
                <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>"><i class="fa-solid fa-angle-right"></i></a>
            <?php endif; ?>
        </div>

        <span><?= $total > 0 ? ($offset + 1) : 0 ?> até <?= min($total, $offset + $perPage) ?> de <?= $total ?></span>
    </div>

    <div class="reseller-table">
        <div class="rt-head">
            <span>USUÁRIO</span>
            <span>CRÉDITOS</span>
            <span>DATAS</span>
            <span>SITUAÇÃO</span>
            <span>REVENDA</span>
            <span>DETALHES</span>
            <span>AÇÕES</span>
        </div>

        <?php if (!$rows): ?>
            <div class="empty-state">
                <i class="fa-regular fa-folder-open"></i>
                <strong>Nenhuma revenda encontrada</strong>
                <p>Tente ajustar os filtros ou crie uma nova revenda.</p>
            </div>
        <?php endif; ?>

        <?php foreach ($rows as $r): ?>
            <article class="rt-row" data-id="<?= (int)$r['id'] ?>">
                <div class="rt-user">
                    <a><?= panelE((string)$r['username']) ?></a>
                    <b><?= panelE((string)$r['permission_name']) ?></b>
                    <em>2FA Desativada</em>
                    <small>Nível <?= (int)($levelMap[(int)$r['id']] ?? 1) ?></small>
                </div>

                <div class="rt-credits <?= !empty($r['infinite_credits']) ? 'unlimited' : '' ?>">
                    <?php if (!empty($r['infinite_credits'])): ?>
                        <span class="unlimited-credit"><i class="fa-solid fa-infinity"></i> Ilimitado</span>
                    <?php else: ?>
                        <?= number_format((float)$r['credits'], 0, ',', '.') ?>
                    <?php endif; ?>
                </div>

                <div class="rt-dates">
                    <div><span>Última recarga</span><strong><?= panelE((string)($r['last_reload_at'] ?: '-')) ?></strong></div>
                    <div><span>Criado em</span><strong><?= panelE((string)$r['created_at']) ?></strong></div>
                    <div><span>Último acesso</span><strong><?= panelE((string)($r['last_access_at'] ?: '-')) ?></strong></div>
                </div>

                <?php
                    $ancestorBlocked = !empty($ancestorBlockedMap[(int)$r['id']]);
                    $effectiveBlocked = $r['status'] !== 'active' || $ancestorBlocked;
                ?>
                <div class="rt-status-wrap">
                    <span class="status <?= $effectiveBlocked ? 'blocked' : 'active' ?>">
                        <?= $r['status'] !== 'active'
                            ? 'Desativado'
                            : ($ancestorBlocked ? 'Bloqueado pelo superior' : 'Ativo') ?>
                    </span>
                </div>

                <div class="rt-master"><?= panelE((string)($r['master_name'] ?: panelPrimaryUsername())) ?></div>

                <div class="rt-details">
                    <span><?= !empty($r['monthly_enabled']) ? 'Mensalista' : 'Créditos' ?></span>
                    <small><?= (int)$r['client_count'] ?> cliente(s)</small>
                </div>

                <div class="rt-actions">
                    <div class="icon-actions">
                        <?php if ($canEditReseller): ?><button class="edit" type="button" data-edit="<?= (int)$r['id'] ?>" title="Editar"><i class="fa-solid fa-pen"></i></button><?php endif; ?>
                        <?php if ($canAddCredits && empty($r['infinite_credits'])): ?><button class="credit" type="button" data-credit="<?= (int)$r['id'] ?>" title="Adicionar créditos"><i class="fa-solid fa-circle-plus"></i></button><?php endif; ?>
                        <button type="button" title="Enviar mensagem"><i class="fa-solid fa-envelope"></i></button>
                        <button type="button" title="Assistente"><i class="fa-solid fa-robot"></i></button>
                        <button type="button" title="Ver detalhes"><i class="fa-solid fa-eye"></i></button>
                        <button class="actions" type="button" data-actions="<?= (int)$r['id'] ?>" title="Ações"><i class="fa-regular fa-rectangle-list"></i></button>
                    </div>

                    <button class="client-stats" type="button" data-stats="<?= (int)$r['id'] ?>">Ver número de clientes</button>

                    <div class="action-menu" data-menu="<?= (int)$r['id'] ?>">
                        <?php if ($canEditReseller): ?><button type="button" data-edit="<?= (int)$r['id'] ?>">Editar</button><?php endif; ?>
                        <?php if ($canAddCredits && empty($r['infinite_credits'])): ?><button type="button" data-credit="<?= (int)$r['id'] ?>">Adicionar Créditos</button><?php endif; ?>
                        <button type="button">Remover Créditos</button>
                        <?php if ($canImpersonate): ?><button type="button" data-impersonate="<?= (int)$r['id'] ?>">Logar como o Revenda</button><?php endif; ?>
                        <hr>
                        <?php if (((string)$r['status'] === 'active' && $canBlockReseller) || ((string)$r['status'] !== 'active' && $canUnblockReseller)): ?>
                            <button type="button" data-toggle="<?= (int)$r['id'] ?>"><?= $r['status'] === 'active' ? 'Desativar' : 'Ativar' ?></button>
                        <?php endif; ?>
                        <?php if ($canDeleteReseller): ?><button type="button" class="danger" data-delete="<?= (int)$r['id'] ?>">Excluir</button><?php endif; ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<div class="toast-wrap" id="toastWrap" aria-live="polite" aria-atomic="true"></div>

<div class="reseller-modal" id="resellerModal" aria-hidden="true">
    <div class="reseller-dialog">
        <div class="modal-head">
            <strong id="resellerModalTitle">Adicionar Revenda</strong>
            <button type="button" data-close-modal><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form id="resellerForm" class="reseller-form">
            <input type="hidden" name="id" id="resellerId">
            <input type="hidden" name="_csrf" value="<?= panelE($csrf) ?>">

            <div class="tab-title">Detalhes</div>

            <label>Usuário <em>*</em>
                <input name="username" id="resellerUsername" required minlength="6" maxlength="64" autocomplete="off" placeholder="Obrigatório">
            </label>
            <div class="info-box">• O usuário aceita letras com ou sem acentos, números, ponto, traço e sublinhado.<br>• Use de 6 a 64 caracteres.</div>

            <label>Senha <em id="passwordReq">*</em>
                <div class="password-row">
                    <input name="password" id="resellerPassword" minlength="8">
                    <button type="button" id="generatePassword"><i class="fa-solid fa-rotate"></i></button>
                </div>
            </label>
            <div class="info-box">• A senha precisa ter no mínimo 8 caracteres.<br>• Pelo menos 8 caracteres, mas 14 ou mais é melhor.<br>• Use letras maiúsculas, minúsculas, números e símbolos.</div>

            <label class="check"><input type="checkbox" name="force_password_change" value="1"> Forçar revenda a mudar a senha no próximo login</label>

            <label>Permissão <em>*</em>
                <select name="permission_role_id" id="resellerRole" required>
                    <option value="">Selecione</option>
                    <?php foreach ($creatableRoles as $role): ?>
                        <option value="<?= (int)$role['id'] ?>" data-infinite-credits="<?= !empty($role['infinite_credits']) ? '1' : '0' ?>"><?= panelE((string)$role['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <div class="credits-field" id="resellerCreditsField">
                <label>Créditos <em>*</em>
                    <input type="number" name="credits" id="resellerCredits" min="<?= (int)$minCreateResellerCredits ?>" value="<?= (int)$minCreateResellerCredits ?>" required>
                    <small id="resellerCreditsHelp">Mínimo de <?= (int)$minCreateResellerCredits ?> créditos</small>
                </label>
                <div class="unlimited-credit-box" id="resellerUnlimitedCredits" hidden>
                    <i class="fa-solid fa-infinity"></i>
                    <div><strong>Créditos ilimitados</strong><small>Este nível possui a permissão de crédito infinito e não consome saldo.</small></div>
                </div>
            </div>

            <div class="server-picker" id="resellerServerPicker">
                <div class="server-picker-head">
                    <div>
                        <strong>Servidores <span>(Opcional)</span></strong>
                        <small>Escolha em quais servidores esta revenda poderá operar.</small>
                    </div>
                    <?php if ($servers): ?>
                        <button type="button" class="server-select-all" id="selectAllServers">Selecionar todos</button>
                    <?php endif; ?>
                </div>

                <?php if ($servers): ?>
                    <div class="server-picker-grid">
                        <?php foreach ($servers as $s): ?>
                            <label class="server-option">
                                <input type="checkbox" name="server_ids[]" value="<?= (int)$s['id'] ?>">
                                <span class="server-option-check"><i class="fa-solid fa-check"></i></span>
                                <span class="server-option-info">
                                    <strong><?= panelE((string)$s['name']) ?></strong>
                                    <small><?= panelE((string)($s['dns_main'] ?: 'DNS padrão não informado')) ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="server-picker-summary" id="serverPickerSummary">Nenhum servidor selecionado.</div>
                    <small class="server-picker-help">Se nenhum servidor for marcado, serão usados todos os servidores liberados para sua conta.</small>
                <?php else: ?>
                    <div class="server-picker-empty">
                        <i class="fa-solid fa-server"></i>
                        <span>Nenhum servidor disponível para esta conta.</span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="dns-box">
                <h3>DNS do Servidor (Opcional)</h3>
                <label class="check"><input type="checkbox" disabled> Atualize o DNS para todos os revendas abaixo desse revenda</label>
                <?php foreach ($servers as $s): ?>
                    <label><?= panelE((string)$s['name']) ?>
                        <input name="dns[<?= (int)$s['id'] ?>]" placeholder="Opcional">
                        <small>Padrão: <?= panelE((string)($s['dns_main'] ?: '-')) ?></small>
                    </label>
                <?php endforeach; ?>
            </div>

            <label>Revenda Master
                <select name="master_reseller_id">
                    <?php if (panelIsSuperAdmin($authUser)): ?>
                        <option value="0"><?= panelE(panelPrimaryUsername()) ?></option>
                    <?php endif; ?>
                    <?php foreach ($createMasters as $m): ?>
                        <option value="<?= (int)$m['id'] ?>" <?= !panelIsSuperAdmin($authUser) && (int)$m['id'] === (int)$authUser['account_id'] ? 'selected' : '' ?>><?= panelE((string)$m['username']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>Desativar login se não recarregar - em dias
                <input type="number" name="deactivate_after_days" min="0" value="0">
                <small>Deixe 0 para desativar essa opção</small>
            </label>

            <div class="monthly-block">
                <label class="monthly-toggle"><input type="checkbox" name="monthly_enabled" value="1" id="monthlyEnabled"> Configuração de Revenda Mensalista</label>
                <div id="monthlyFields">
                    <h3>Tipo de Mensalista</h3>
                    <div class="radio-row">
                        <label><input type="radio" name="monthly_type" value="connection" checked> Valor por Conexão</label>
                        <label><input type="radio" name="monthly_type" value="fixed"> Valor Fixo</label>
                        <label><input type="radio" name="monthly_type" value="plan"> Plano Mensalista</label>
                    </div>
                    <label class="monthly-plan-select" id="monthlyPlanSelect" style="display:none">Plano Mensalista
                        <select name="monthly_plan_id">
                            <option value="0">Selecione</option>
                            <?php foreach ($monthlyPlans as $mp): ?>
                                <option value="<?= (int)$mp['id'] ?>"><?= panelE((string)$mp['name']) ?> — R$ <?= number_format((float)$mp['value'],2,',','.') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small>Os planos desta lista são os planos mensalistas cadastrados por você.</small>
                    </label>
                    <label>Valor <em>*</em><input type="number" step="0.01" name="monthly_value" value="0"></label>
                    <label>Valor Adicional a Cobrar (Opcional)<input type="number" step="0.01" name="monthly_extra" value="0"></label>
                    <label>Vencimento <em>*</em><input type="date" name="monthly_due_date"></label>
                    <label>Hora de Vencimento <em>*</em><input type="time" name="monthly_due_time" value="23:30"></label>
                    <label>Dias de Recorrência<input type="number" name="recurrence_days" min="1" max="3650" value="30"></label>
                    <label>Créditos para Recarregar<input type="number" name="reload_credits" min="0" value="0"></label>
                    <label>Mínimo de Conexões a Cobrar<input type="number" name="min_connections_charge" min="0" value="0"></label>
                    <div class="info-box">Por exemplo, se você definir este campo como 5, eles sempre serão cobrados por um mínimo de 5 clientes, mesmo que tenham menos de 5.</div>
                    <label>Número Máximo de Clientes<input type="number" name="max_clients" min="0" value="0"><small>Deixe 0 para permitir clientes ilimitados.</small></label>
                    <div class="warning-box">O número de clientes ativos também inclui os clientes dos subrevendas.</div>
                </div>
            </div>

            <div class="personal-box">
                <div class="success-box">Apenas você pode visualizar os detalhes pessoais desta revenda.</div>
                <label>Nome<input name="customer_name" placeholder="Opcional"></label>
                <label>E-mail<input name="email" type="email" placeholder="Opcional"></label>
                <label>Telegram<input name="telegram" placeholder="Opcional"></label>
                <label>WhatsApp<input name="whatsapp" placeholder="Opcional"></label>
            </div>

            <div class="modal-actions">
                <button type="button" data-close-modal>Cancelar</button>
                <button type="submit" class="save" data-default-label="Salvar">Salvar</button>
            </div>
        </form>
    </div>
</div>

<div class="reseller-modal small" id="creditModal" aria-hidden="true">
    <div class="reseller-dialog small">
        <div class="modal-head">
            <strong>Adicionar Créditos</strong>
            <button type="button" data-close-modal><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="creditForm" class="credit-form">
            <input type="hidden" name="id" id="creditResellerId">
            <input type="hidden" name="_csrf" value="<?= panelE($csrf) ?>">
            <div class="info-box">Essa função é para ADICIONAR créditos, não REMOVER. Não digite um número negativo.</div>
            <label>Créditos <em>*</em><input type="number" name="amount" min="0.01" step="0.01" required></label>
            <div class="info-box">∞ Você tem créditos ilimitados</div>
            <label>Referência<input name="reference"></label>
            <label>Observação particular<textarea name="notes"></textarea></label>
            <div class="modal-actions">
                <button type="button" data-close-modal>Cancelar</button>
                <button type="submit" class="save" data-default-label="Salvar">Salvar</button>
            </div>
        </form>
    </div>
</div>

<div class="reseller-modal small" id="statsModal" aria-hidden="true">
    <div class="reseller-dialog small">
        <div class="modal-head">
            <strong>Número de Clientes</strong>
            <button type="button" data-close-modal><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div id="statsContent" class="stats-content"></div>
    </div>
</div>

<script>
window.WEBSTREAM_RESELLERS = {
    csrf: <?= json_encode($csrf) ?>,
    rows: <?= json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
};
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
