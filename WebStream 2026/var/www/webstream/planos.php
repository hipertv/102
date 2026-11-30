<?php
declare(strict_types=1);

$pageTitle = 'Planos';
$activeMenu = 'planos';

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/panel_db.php';

panelStartSession();

$tenantId = function_exists('whiteLabelCurrentTenantId')
    ? whiteLabelCurrentTenantId()
    : 0;
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Planos.');
}

$csrf = panelCsrfToken();

$bootstrapError = '';

try {
    $db = panelDb();

    $connectedServers = $db->query(
        'SELECT
            id,
            name,
            type,
            status,
            connection_ok,
            sort_order
         FROM servers
         WHERE connection_ok = 1
         ORDER BY sort_order ASC, id ASC'
    )->fetchAll();
} catch (Throwable $e) {
    $connectedServers = [];
    $bootstrapError = $e->getMessage();
}

$search = trim((string)($_GET['q'] ?? ''));
$filterServer = max(0, (int)($_GET['server'] ?? 0));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterTest = trim((string)($_GET['test'] ?? ''));
$filterCredits = trim((string)($_GET['credits'] ?? ''));
$filterConnections = trim((string)($_GET['connections'] ?? ''));
$filterDuration = trim((string)($_GET['duration'] ?? ''));
$filterAdult = trim((string)($_GET['adult'] ?? ''));

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$plans = [];
$total = 0;

if ($bootstrapError === '') {
    $where = ['1=1'];
    $params = [];

    if ($search !== '') {
        $where[] = '(p.name LIKE :search OR s.name LIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }

    if ($filterServer > 0) {
        $where[] = 'p.server_id = :server_id';
        $params[':server_id'] = $filterServer;
    }

    if (in_array($filterStatus, ['active', 'inactive'], true)) {
        $where[] = 'p.status = :status';
        $params[':status'] = $filterStatus;
    }

    if (in_array($filterTest, ['0', '1'], true)) {
        $where[] = 'p.is_test = :is_test';
        $params[':is_test'] = (int)$filterTest;
    }

    if ($filterCredits !== '' && ctype_digit($filterCredits)) {
        $where[] = 'p.credits = :credits';
        $params[':credits'] = (int)$filterCredits;
    }

    if ($filterConnections !== '' && ctype_digit($filterConnections)) {
        $where[] = 'p.connections = :connections';
        $params[':connections'] = (int)$filterConnections;
    }

    if (
        in_array(
            $filterDuration,
            ['minutes', 'hours', 'days', 'months', 'years'],
            true
        )
    ) {
        $where[] = 'p.duration_unit = :duration_unit';
        $params[':duration_unit'] = $filterDuration;
    }

    if (in_array($filterAdult, ['0', '1'], true)) {
        $where[] = 'p.adult_content = :adult_content';
        $params[':adult_content'] = (int)$filterAdult;
    }

    $whereSql = implode(' AND ', $where);

    $countSt = $db->prepare(
        'SELECT COUNT(*)
         FROM plans AS p
         INNER JOIN servers AS s
            ON s.id = p.server_id
         WHERE ' . $whereSql
    );

    $countSt->execute($params);
    $total = (int)$countSt->fetchColumn();

    $sql =
        'SELECT
            p.*,
            s.name AS server_name,
            s.type AS server_type,
            s.status AS server_status,
            s.connection_ok AS server_connection_ok
         FROM plans AS p
         INNER JOIN servers AS s
            ON s.id = p.server_id
         WHERE ' . $whereSql . '
         ORDER BY
            s.sort_order ASC,
            p.sort_order ASC,
            p.id ASC
         LIMIT :limit OFFSET :offset';

    $st = $db->prepare($sql);

    foreach ($params as $key => $value) {
        $st->bindValue(
            $key,
            $value,
            is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
        );
    }

    $st->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $st->bindValue(':offset', $offset, PDO::PARAM_INT);
    $st->execute();

    $plans = $st->fetchAll();
}

$pages = max(1, (int)ceil($total / $perPage));

function planDurationLabel(int $value, string $unit): string
{
    $labels = [
        'minutes' => ['Minuto', 'Minutos'],
        'hours' => ['Hora', 'Horas'],
        'days' => ['Dia', 'Dias'],
        'months' => ['Mês', 'Meses'],
        'years' => ['Ano', 'Anos'],
    ];

    $label = $labels[$unit] ?? [$unit, $unit];

    return $value
        . ' '
        . ($value === 1 ? $label[0] : $label[1]);
}

require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="assets/css/plans.css?r22=1">

<section class="plans-page" id="plansPage">

    <?php if ($bootstrapError !== ''): ?>
        <div class="plans-error">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <div>
                <strong>Não foi possível carregar os planos.</strong>
                <span><?= panelE($bootstrapError) ?></span>
            </div>
        </div>
    <?php endif; ?>

    <div class="plans-card">

        <div class="plans-list-heading">
            <h2>Planos cadastrados</h2>
            <span><?= (int)$total ?> <?= $total === 1 ? 'plano' : 'planos' ?></span>
        </div>
        <form class="plans-filters" method="get">

            <div class="filter-search">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input
                    type="search"
                    name="q"
                    value="<?= panelE($search) ?>"
                    aria-label="Pesquisar por plano ou servidor" placeholder="Plano ou servidor"
                >
            </div>

            <select name="server">
                <option value="0">Servidor</option>
                <?php foreach ($connectedServers as $server): ?>
                    <option
                        value="<?= (int)$server['id'] ?>"
                        <?= $filterServer === (int)$server['id'] ? 'selected' : '' ?>
                    >
                        <?= panelE((string)$server['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="test">
                <option value="">Teste</option>
                <option value="1" <?= $filterTest === '1' ? 'selected' : '' ?>>Sim</option>
                <option value="0" <?= $filterTest === '0' ? 'selected' : '' ?>>Não</option>
            </select>

            <select name="status">
                <option value="">Situação</option>
                <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Ativo</option>
                <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>Inativo</option>
            </select>

            <select name="credits">
                <option value="">Créditos</option>
                <?php for ($i = 0; $i <= 10; $i++): ?>
                    <option
                        value="<?= $i ?>"
                        <?= $filterCredits === (string)$i ? 'selected' : '' ?>
                    >
                        <?= $i ?>
                    </option>
                <?php endfor; ?>
            </select>

            <select name="connections">
                <option value="">Conexões</option>
                <?php for ($i = 1; $i <= 10; $i++): ?>
                    <option
                        value="<?= $i ?>"
                        <?= $filterConnections === (string)$i ? 'selected' : '' ?>
                    >
                        <?= $i ?>
                    </option>
                <?php endfor; ?>
            </select>

            <select name="duration">
                <option value="">Duração</option>
                <option value="minutes" <?= $filterDuration === 'minutes' ? 'selected' : '' ?>>Minutos</option>
                <option value="hours" <?= $filterDuration === 'hours' ? 'selected' : '' ?>>Horas</option>
                <option value="days" <?= $filterDuration === 'days' ? 'selected' : '' ?>>Dias</option>
                <option value="months" <?= $filterDuration === 'months' ? 'selected' : '' ?>>Meses</option>
                <option value="years" <?= $filterDuration === 'years' ? 'selected' : '' ?>>Anos</option>
            </select>

            <select name="adult">
                <option value="">Conteúdo Adulto</option>
                <option value="1" <?= $filterAdult === '1' ? 'selected' : '' ?>>Sim</option>
                <option value="0" <?= $filterAdult === '0' ? 'selected' : '' ?>>Não</option>
            </select>

            <button class="filter-apply-btn" type="submit">
                <i class="fa-solid fa-filter"></i>
                Filtrar
            </button>

            <a class="filter-clear-btn" href="planos.php">
                <i class="fa-solid fa-circle-xmark"></i>
                Limpar Filtro
            </a>

            <button
                class="plan-add-btn"
                type="button"
                id="addPlanBtn"
                <?= (!$connectedServers || $bootstrapError !== '') ? 'disabled' : '' ?>
            >
                <i class="fa-solid fa-circle-plus"></i>
                Adicionar
            </button>

        </form>

        <?php if (!$connectedServers && $bootstrapError === ''): ?>
            <div class="plans-warning">
                <i class="fa-solid fa-server"></i>
                Conecte e salve um servidor XUIONE antes de criar planos.
            </div>
        <?php endif; ?>

        <div class="plans-table-wrap">

            <table class="plans-table">

                <thead>
                    <tr>
                        <th>SERVIDOR</th>
                        <th>PLANO</th>
                        <th>SITUAÇÃO</th>
                        <th>TESTE</th>
                        <th>VALOR DO PLANO</th>
                        <th>CRÉDITOS</th>
                        <th>CONEXÕES</th>
                        <th>DURAÇÃO</th>
                        <th>ORDEM</th>
                        <th>AÇÕES</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$plans): ?>

                    <tr>
                        <td colspan="10">
                            <div class="plans-empty">
                                Nenhum dado para mostrar
                            </div>
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($plans as $plan): ?>

                        <tr>
                            <td>
                                <span class="plan-server-name">
                                    <?= panelE((string)$plan['server_name']) ?>
                                </span>
                            </td>

                            <td>
                                <button
                                    type="button"
                                    class="plan-name-link edit-plan-btn"
                                    data-id="<?= (int)$plan['id'] ?>"
                                >
                                    <?= panelE((string)$plan['name']) ?>
                                </button>

                                <?php if (!empty($plan['remote_package_id'])): ?>
                                    <span
                                        class="remote-package-mini"
                                        title="ID do plano no XUIONE"
                                    >
                                        XUI #<?= panelE((string)$plan['remote_package_id']) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($plan['adult_content'])): ?>
                                    <span class="adult-tag" title="Conteúdo adulto">+18</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <span
                                    class="plan-status <?= $plan['status'] === 'active' ? 'active' : 'inactive' ?>"
                                >
                                    <?= $plan['status'] === 'active' ? 'Ativo' : 'Inativo' ?>
                                </span>
                            </td>

                            <td>
                                <span
                                    class="test-pill <?= !empty($plan['is_test']) ? 'yes' : 'no' ?>"
                                >
                                    <?= !empty($plan['is_test']) ? 'Sim' : 'Não' ?>
                                </span>
                            </td>

                            <td>
                                <?php if (!empty($plan['is_test'])): ?>
                                    <span class="muted-value">—</span>
                                <?php else: ?>
                                    R$ <?= number_format((float)$plan['price'], 2, ',', '.') ?>
                                <?php endif; ?>
                            </td>

                            <td><?= (int)$plan['credits'] ?></td>
                            <td><?= (int)$plan['connections'] ?></td>

                            <td>
                                <?= panelE(
                                    planDurationLabel(
                                        (int)$plan['duration_value'],
                                        (string)$plan['duration_unit']
                                    )
                                ) ?>
                            </td>

                            <td>
                                <div class="plan-order-cell">
                                    <span><?= (int)$plan['sort_order'] ?></span>

                                    <div>
                                        <button
                                            type="button"
                                            class="plan-order-btn"
                                            data-direction="up"
                                            data-id="<?= (int)$plan['id'] ?>"
                                        >
                                            <i class="fa-solid fa-arrow-up"></i>
                                        </button>

                                        <button
                                            type="button"
                                            class="plan-order-btn"
                                            data-direction="down"
                                            data-id="<?= (int)$plan['id'] ?>"
                                        >
                                            <i class="fa-solid fa-arrow-down"></i>
                                        </button>
                                    </div>
                                </div>
                            </td>

                            <td>
                                <div class="plan-actions-wrap">

                                    <button
                                        type="button"
                                        class="plan-actions-btn"
                                        data-actions-id="<?= (int)$plan['id'] ?>"
                                    >
                                        Ações
                                    </button>

                                    <div
                                        class="plan-actions-menu"
                                        id="planActions<?= (int)$plan['id'] ?>"
                                    >
                                        <button
                                            type="button"
                                            class="edit-plan-btn"
                                            data-id="<?= (int)$plan['id'] ?>"
                                        >
                                            Editar
                                        </button>

                                        <button
                                            type="button"
                                            class="delete-plan-btn"
                                            data-id="<?= (int)$plan['id'] ?>"
                                            data-name="<?= panelE((string)$plan['name']) ?>"
                                        >
                                            Excluir
                                        </button>
                                    </div>

                                </div>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <?php if ($pages > 1): ?>

            <div class="plans-pagination">
                <?php
                $queryBase = $_GET;
                ?>

                <?php for (
                    $p = max(1, $page - 2);
                    $p <= min($pages, $page + 2);
                    $p++
                ): ?>
                    <?php
                    $queryBase['page'] = $p;
                    $url = 'planos.php?' . http_build_query($queryBase);
                    ?>

                    <a
                        class="<?= $p === $page ? 'active' : '' ?>"
                        href="<?= panelE($url) ?>"
                    >
                        <?= $p ?>
                    </a>
                <?php endfor; ?>
            </div>

        <?php endif; ?>

        <div class="plans-total">
            <?= count($plans) ?> de <?= $total ?>
        </div>

    </div>

</section>

<div class="plan-modal" id="planModal" aria-hidden="true">

    <div class="plan-modal-dialog">

        <div class="plan-modal-head">
            <h2 id="planModalTitle">Adicionar</h2>

            <button
                type="button"
                class="plan-modal-close"
                data-close-plan
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form id="planForm" class="plan-form" autocomplete="off">

            <input
                type="hidden"
                name="csrf"
                value="<?= panelE($csrf) ?>"
            >

            <input
                type="hidden"
                name="plan_id"
                id="planId"
                value="0"
            >

            <div class="plan-field">
                <label>Nome <em>*</em></label>

                <input
                    type="text"
                    name="name"
                    id="planName"
                    placeholder="Obrigatório"
                    required
                >

                <div class="plan-info yellow">
                    O nome do plano ficará visível para clientes e revendas.
                </div>
            </div>

            <div class="plan-field">
                <label>Servidor <em>*</em></label>

                <div class="server-choice-list" id="serverChoiceList">

                    <?php foreach ($connectedServers as $server): ?>
                        <label class="server-choice">
                            <input
                                type="radio"
                                name="server_id"
                                value="<?= (int)$server['id'] ?>"
                            >

                            <span><?= panelE((string)$server['name']) ?></span>
                        </label>
                    <?php endforeach; ?>

                </div>

                <div class="plan-info yellow" id="serverLockedInfo">
                    O servidor não pode ser alterado depois que o plano for salvo.
                </div>
            </div>

            <div
                class="plan-field"
                id="remotePackageField"
            >
                <label>
                    ID do Plano no Servidor
                    <em>*</em>
                </label>

                <div
                    class="remote-package-state"
                    id="remotePackageState"
                >
                    Selecione um servidor para carregar os planos reais do XUIONE.
                </div>

                <div
                    class="remote-package-list"
                    id="remotePackageList"
                ></div>

                <div
                    class="remote-bouquets-box"
                    id="remoteBouquetsBox"
                    hidden
                >
                    <div class="remote-bouquets-title">
                        Bouquets:
                    </div>

                    <div
                        class="remote-bouquets-list"
                        id="remoteBouquetsList"
                    ></div>
                </div>

                <div class="plan-info blue">
                    Estes IDs e bouquets são puxados diretamente
                    do servidor XUIONE conectado.
                </div>
            </div>

            <div class="plan-field">
                <label>Ordem</label>

                <input
                    type="number"
                    name="sort_order"
                    id="planSortOrder"
                    value="0"
                >

                <div class="plan-info blue">
                    Um número menor faz o plano aparecer primeiro.
                    Você pode usar números negativos.
                </div>
            </div>

            <div class="plan-field">
                <label>Situação <em>*</em></label>

                <div class="plan-radio-row">
                    <label>
                        <input type="radio" name="status" value="active" checked>
                        Ativo
                    </label>

                    <label>
                        <input type="radio" name="status" value="inactive">
                        Inativo
                    </label>
                </div>
            </div>

            <div class="plan-field">
                <label>Teste <em>*</em></label>

                <div class="plan-radio-row">
                    <label>
                        <input type="radio" name="is_test" value="0" checked>
                        Não
                    </label>

                    <label>
                        <input type="radio" name="is_test" value="1">
                        Sim
                    </label>
                </div>
            </div>

            <div class="plan-field" id="quickTestField" hidden>
                <label>
                    Mostrar na parte de Teste Rápido do Dashboard
                    <em>*</em>
                </label>

                <div class="plan-radio-row">
                    <label>
                        <input
                            type="radio"
                            name="show_quick_test"
                            value="0"
                            checked
                        >
                        Não
                    </label>

                    <label>
                        <input
                            type="radio"
                            name="show_quick_test"
                            value="1"
                        >
                        Sim
                    </label>
                </div>

                <div class="plan-info blue">
                    Se escolher Sim, este teste entra automaticamente
                    no card Teste Rápido do Dashboard e aparece
                    agrupado pelo servidor real.
                </div>
            </div>

            <div class="plan-field" id="priceField">
                <label>
                    Valor do Plano
                    <em id="priceRequired">*</em>
                </label>

                <input
                    type="text"
                    inputmode="decimal"
                    name="price"
                    id="planPrice"
                    placeholder="Ex.: 29,90"
                >

                <small id="priceHelp">
                    Obrigatório para plano mensal.
                </small>
            </div>

            <div class="plan-two-cols">

                <div class="plan-field">
                    <label>Créditos <em>*</em></label>

                    <input
                        type="number"
                        min="0"
                        name="credits"
                        id="planCredits"
                        value="1"
                    >
                </div>

                <div class="plan-field">
                    <label>Conexões <em>*</em></label>

                    <input
                        type="number"
                        min="1"
                        name="connections"
                        id="planConnections"
                        value="1"
                    >
                </div>

            </div>

            <fieldset class="duration-box">

                <legend id="durationLegend">
                    Duração <em>*</em>
                </legend>

                <div class="duration-stepper">
                    <button type="button" id="durationMinus">−</button>

                    <input
                        type="number"
                        min="1"
                        name="duration_value"
                        id="durationValue"
                        value="1"
                    >

                    <button type="button" id="durationPlus">+</button>
                </div>

                <div class="duration-units">

                    <label>
                        <input type="radio" name="duration_unit" value="minutes">
                        Minutos
                    </label>

                    <label>
                        <input type="radio" name="duration_unit" value="hours">
                        Horas
                    </label>

                    <label>
                        <input type="radio" name="duration_unit" value="days">
                        Dias
                    </label>

                    <label>
                        <input
                            type="radio"
                            name="duration_unit"
                            value="months"
                            checked
                        >
                        Meses
                    </label>

                    <label>
                        <input type="radio" name="duration_unit" value="years">
                        Anos
                    </label>

                </div>

            </fieldset>

            <div class="plan-field">
                <label>Conteúdo Adulto</label>

                <div class="plan-radio-row">
                    <label>
                        <input
                            type="radio"
                            name="adult_content"
                            value="0"
                            checked
                        >
                        Não
                    </label>

                    <label>
                        <input type="radio" name="adult_content" value="1">
                        Sim
                    </label>
                </div>
            </div>

            <div class="plan-field">
                <label>Template <span>(Opcional)</span></label>

                <div class="plan-info yellow">
                    Deixe em branco para usar o template padrão
                    cadastrado no servidor.
                </div>

                <textarea
                    name="template_text"
                    id="planTemplate"
                    rows="7"
                    placeholder="Opcional"
                ></textarea>
            </div>

            <div class="plan-form-footer">
                <button
                    type="button"
                    class="plan-cancel-btn"
                    data-close-plan
                >
                    Cancelar
                </button>

                <button
                    type="submit"
                    class="plan-save-btn"
                    id="savePlanBtn"
                >
                    <i class="fa-solid fa-floppy-disk"></i>
                    Salvar
                </button>
            </div>

        </form>

    </div>

</div>

<script>
window.WEBSTREAM_PLANS = {
    csrf: <?= json_encode($csrf) ?>
};
</script>

<script src="assets/js/plans.js?r22=1"></script>

<?php
require __DIR__ . '/includes/footer.php';
