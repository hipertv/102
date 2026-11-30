<?php
declare(strict_types=1);

$pageTitle = 'Servidores';
$activeMenu = 'servidores';

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';
require_once __DIR__ . '/includes/panel_db.php';

panelStartSession();
$authUser = panelRequireLogin();
require_once __DIR__.'/includes/server_permissions.php';
$canViewServers = panelUserHasAnyPermission([
    'servers.view','servers.create','servers.create_iptv',
    'servers.edit','servers.delete','servers.order','servers.resync','servers.check_status'
], $authUser);
if (!$canViewServers) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Servidores.');
}
$canCreateServers = panelUserHasAnyPermission(['servers.create','servers.create_iptv'], $authUser);
$canEditServers = panelUserCan('servers.edit', $authUser);
$canDeleteServers = panelUserCan('servers.delete', $authUser);
$canOrderServers = panelUserCan('servers.order', $authUser);
$canSyncServers = panelUserCan('servers.resync', $authUser);

$csrf = panelCsrfToken();

$bootstrapError = '';

try {
    $tenantId = function_exists('whiteLabelCurrentTenantId')
        ? whiteLabelCurrentTenantId()
        : 0;

    $stServers = panelDb()->prepare(
        'SELECT *
         FROM servers
         WHERE tenant_id=:tenant_id
         ORDER BY sort_order ASC, id ASC'
    );

    $stServers->execute([
        ':tenant_id' => $tenantId
    ]);

    $servers = $stServers->fetchAll();
} catch (Throwable $e) {
    $servers = [];
    $bootstrapError = $e->getMessage();
}

$countServers = count($servers);

$timezones = timezone_identifiers_list();

require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="assets/css/servers.css?r22=1">

<section class="servers-page" id="serversPage">

    <?php if ($bootstrapError !== ''): ?>
        <div class="servers-bootstrap-error">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <div>
                <strong>Não foi possível iniciar o banco do painel.</strong>
                <span><?= panelE($bootstrapError) ?></span>
                <a href="diagnostico_servidores.php">Abrir diagnóstico</a>
            </div>
        </div>
    <?php endif; ?>

    <div class="servers-card">

        <div class="servers-toolbar">

            <div class="servers-toolbar-left">
                <button
                    <?= !$canSyncServers ? 'disabled title="Sem permissão para ressинcronizar"' : '' ?>
                    class="server-btn green"
                    type="button"
                    id="syncAllBtn" <?= !panelServerCan('sync_all',$authUser)?'disabled':'' ?>
                >
                    <i class="fa-solid fa-arrows-rotate"></i>
                    Sincronizar
                </button>

                <button
                    class="server-btn purple"
                    type="button"
                    disabled
                    title="A migração será implementada na próxima etapa."
                >
                    <i class="fa-solid fa-arrow-right-arrow-left"></i>
                    Migração
                </button>
            </div>

            <div class="servers-limit">
                <?php if ($countServers >= PANEL_MAX_SERVERS): ?>
                    Você atingiu o limite de <?= PANEL_MAX_SERVERS ?> servidores.
                <?php else: ?>
                    Você pode cadastrar até <?= PANEL_MAX_SERVERS ?> servidores.
                <?php endif; ?>

                <span class="purchase-note">
                    Conexões organizadas em um único lugar.
                </span>
            </div>

            <button
                class="server-btn blue"
                type="button"
                id="addServerBtn"
                <?= (!$canCreateServers || $countServers >= PANEL_MAX_SERVERS || $bootstrapError !== '') ? 'disabled' : '' ?>
            >
                <i class="fa-solid fa-circle-plus"></i>
                Adicionar
            </button>

        </div>

        <div class="servers-count"><?=$countServers?> de <?=PANEL_MAX_SERVERS?> servidores cadastrados</div>

        <div class="servers-table-wrap">

            <table class="servers-table">

                <thead>
                    <tr>
                        <th>NOME</th>
                        <th>SITUAÇÃO</th>
                        <th>TIPO</th>
                        <th>TIPO DE CONEXÃO</th>
                        <th>ORDEM</th>
                        <th>AÇÕES</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$servers): ?>

                    <tr>
                        <td colspan="6">
                            <div class="servers-empty">
                                <i class="fa-solid fa-server"></i>
                                <strong>Nenhum servidor cadastrado</strong>
                                <span>
                                    Clique em Adicionar, selecione XUIONE,
                                    teste a conexão e salve.
                                </span>
                            </div>
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($servers as $server): ?>

                        <?php
                        $statusMap = [
                            'active' => ['Ativo', 'active'],
                            'inactive' => ['Inativo', 'inactive'],
                            'hidden' => ['Oculto', 'hidden'],
                        ];

                        $statusInfo = $statusMap[
                            (string)$server['status']
                        ] ?? $statusMap['active'];
                        ?>

                        <tr>
                            <td>
                                <div class="server-name-cell">
                                    <?php if ($canEditServers): ?>
                                        <a href="#" class="edit-server-link" data-id="<?= (int)$server['id'] ?>">
                                            <?= panelE((string)$server['name']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span><?= panelE((string)$server['name']) ?></span>
                                    <?php endif; ?>

                                    <?php if (empty($server['connection_ok'])): ?>
                                        <span
                                            class="server-connection-error"
                                            title="<?= panelE((string)$server['last_error']) ?>"
                                        >
                                            <i class="fa-solid fa-triangle-exclamation"></i>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </td>

                            <td>
                                <span class="status-pill <?= panelE($statusInfo[1]) ?>">
                                    <?= panelE($statusInfo[0]) ?>
                                </span>
                            </td>

                            <td>
                                <?= panelE((string)$server['type']) ?>
                            </td>

                            <td>
                                <span class="connection-pill">
                                    <?= panelE((string)$server['connection_type']) ?>
                                </span>
                            </td>

                            <td>
                                <div class="order-cell">
                                    <span class="order-number">
                                        <?= (int)$server['sort_order'] ?>
                                    </span>

                                    <div class="order-buttons">
                                        <button
                                            type="button"
                                            class="order-btn"
                                            <?= !$canOrderServers ? 'disabled' : '' ?>
                                            data-move="up"
                                            data-id="<?= (int)$server['id'] ?>"
                                            title="Subir"
                                        >
                                            <i class="fa-solid fa-arrow-up"></i>
                                        </button>

                                        <button
                                            type="button"
                                            class="order-btn"
                                            <?= !$canOrderServers ? 'disabled' : '' ?>
                                            data-move="down"
                                            data-id="<?= (int)$server['id'] ?>"
                                            title="Descer"
                                        >
                                            <i class="fa-solid fa-arrow-down"></i>
                                        </button>
                                    </div>
                                </div>
                            </td>

                            <td>
                                <div class="actions-wrap">
                                    <button
                                        type="button"
                                        class="server-actions-btn"
                                        data-actions-id="<?= (int)$server['id'] ?>"
                                    >
                                        Ações
                                    </button>

                                    <div
                                        class="server-actions-menu"
                                        id="actionsMenu<?= (int)$server['id'] ?>"
                                    >
                                        <button
                                            type="button"
                                            class="edit-server-btn"
                                            <?= !$canEditServers ? 'disabled' : '' ?>
                                            data-id="<?= (int)$server['id'] ?>"
                                        >
                                            Editar
                                        </button>

                                        <button
                                            type="button"
                                            class="delete-server-btn"
                                            <?= !$canDeleteServers ? 'disabled' : '' ?>
                                            data-id="<?= (int)$server['id'] ?>"
                                            data-name="<?= panelE((string)$server['name']) ?>"
                                        >
                                            Excluir
                                        </button>
                                        <?php if(panelServerCan('check_status',$authUser)): ?><button type="button" class="check-server-btn" data-id="<?= (int)$server['id'] ?>">Verificar conexão</button><?php endif; ?>
                                    </div>
                                </div>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</section>

<!-- =========================================================
     MODAL: ESCOLHER TIPO
========================================================= -->

<div
    class="server-modal" role="dialog" aria-modal="true" aria-label="Escolher integração de servidor"
    id="typeModal"
    aria-hidden="true"
>
    <div class="server-modal-dialog type-dialog">

        <div class="modal-head">
            <h2>Adicionar</h2>

            <button
                type="button"
                class="modal-close" aria-label="Fechar janela"
                data-close-modal
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="modal-body">

            <h3 class="modal-section-title">
                Incluso na sua Licença
            </h3>

            <div class="connector-grid">

                <button class="connector-card" type="button" disabled>
                    <strong>1-STREAM</strong>
                    <span>IPTV</span>
                    <small>Em breve</small>
                </button>

                <button class="connector-card" type="button" disabled>
                    <strong>BINSTREAM</strong>
                    <span>P2P</span>
                    <small>Em breve</small>
                </button>

                <button class="connector-card" type="button" disabled>
                    <strong>DOLITOTT</strong>
                    <span>OTT</span>
                    <small>Em breve</small>
                </button>

                <button class="connector-card" type="button" disabled>
                    <strong>XTREAMUI/STREAMCREED</strong>
                    <span>IPTV</span>
                    <small>Em breve</small>
                </button>

                <button
                    class="connector-card active-connector"
                    type="button"
                    id="chooseXuioneBtn"
                >
                    <strong>XUIONE</strong>
                    <span>IPTV</span>
                    <small>Disponível</small>
                </button>

                <button class="connector-card" type="button" disabled>
                    <strong>GESTOR</strong>
                    <span>FINANCEIRO</span>
                    <small>Em breve</small>
                </button>

            </div>

            <h3 class="modal-section-title">
                Premium ⭐
            </h3>

            <div class="connector-grid premium">
                <button class="connector-card" type="button" disabled><strong>COREPLAYER</strong><span>MULTI APP</span></button>
                <button class="connector-card" type="button" disabled><strong>INFINITYPLAY</strong><span>MULTI APP</span></button>
                <button class="connector-card" type="button" disabled><strong>MAX PLAYER</strong><span>MULTI APP</span></button>
                <button class="connector-card" type="button" disabled><strong>UTMPLAY</strong><span>SMART TV</span></button>
                <button class="connector-card" type="button" disabled><strong>VIZZIONPLAY</strong><span>MULTI APP</span></button>
                <button class="connector-card" type="button" disabled><strong>MIDNIGHTSTREAMER</strong><span>IPTV</span></button>
            </div>

        </div>

        <div class="modal-footer">
            <button
                type="button"
                class="modal-secondary"
                data-close-modal
            >
                Cancelar
            </button>
        </div>

    </div>
</div>

<!-- =========================================================
     MODAL: FORMULÁRIO XUIONE
========================================================= -->


<style>
/* WEBSTREAM_SERVER_MODAL_R2 */

/* Rolagem independente da pagina e do tema */
html body #serverModal.server-modal.open {
    display: block !important;
    position: fixed !important;
    inset: 0 !important;

    width: 100% !important;
    height: 100vh !important;
    height: 100dvh !important;

    max-height: 100dvh !important;

    padding: 16px 12px 32px !important;

    margin: 0 !important;
    box-sizing: border-box !important;

    overflow-x: hidden !important;
    overflow-y: scroll !important;

    overscroll-behavior: contain;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;

    align-items: initial !important;
    justify-content: initial !important;
}

/* O formulario acompanha todo o conteudo */
html body #serverModal .server-form-dialog {
    display: block !important;
    position: relative !important;

    width: min(100%, 1000px) !important;
    max-width: 100% !important;

    height: auto !important;
    min-height: 0 !important;
    max-height: none !important;

    margin: 0 auto 24px !important;
    overflow: visible !important;
    box-sizing: border-box !important;
}

/* Remover limites internos que cortam campos */
html body #serverModal .modal-body,
html body #serverModal .modal-head,
html body #serverModal .modal-footer {
    max-height: none !important;
    overflow: visible !important;
    box-sizing: border-box !important;
}

html body #serverModal .form-section {
    max-width: 100% !important;
    box-sizing: border-box !important;
}

/* Responsividade */
@media (max-width: 650px) {
    html body #serverModal.server-modal.open {
        padding: 8px 8px 24px !important;
    }

    html body #serverModal .server-form-dialog {
        width: 100% !important;
        border-radius: 14px !important;
    }
}
</style>

<div
    class="server-modal" role="dialog" aria-modal="true" aria-labelledby="serverModalTitle"
    id="serverModal"
    aria-hidden="true"
>
    <div class="server-modal-dialog server-form-dialog">

        <div class="modal-head">
            <div>
                <h2 id="serverModalTitle">
                    Configurar XUIONE
                </h2>

                <p>
                    Teste a conexão antes de salvar.
                    Depois de validar o acesso, personalize os dados e as regras do servidor.
                </p>
            </div>

            <button
                type="button"
                class="modal-close" aria-label="Fechar janela"
                data-close-modal
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form
            id="serverForm"
            class="server-form"
            autocomplete="off"
        >

            <input
                type="hidden"
                name="csrf"
                value="<?= panelE($csrf) ?>"
            >

            <input
                type="hidden"
                name="server_id"
                id="serverId"
                value="0"
            >

            <section class="form-section connection-section">

                <div class="tutorial-box">
                    <div>
                        <strong>
                            <i class="fa-solid fa-display"></i>
                            Configurar XUIONE
                        </strong>

                        <span>
                            Faça o teste para liberar os campos do servidor.
                        </span>
                    </div>

                </div>

                <div class="field">
                    <label>
                        URL/IP
                        <em>*</em>
                    </label>

                    <div class="info-box blue">
                        O formato pode ser
                        http://123.456.789.110/subdir
                        ou
                        https://example.com/subdir.
                        Para a API configurada anteriormente,
                        pode usar
                        https://SEU-DOMINIO/xui-server/
                    </div>

                    <input
                        type="text"
                        name="base_url"
                        id="baseUrl"
                        placeholder="Obrigatório, ex. https://exemplo.com/xui-server/"
                        required
                    >
                </div>

                <div class="field">
                    <label>
                        Chave de API/Token
                        <em>*</em>
                    </label>

                    <input
                        type="password"
                        name="api_key"
                        id="apiKey"
                        placeholder="Obrigatório"
                    >

                    <small
                        class="edit-secret-note"
                        id="editSecretNote"
                        hidden
                    >
                        Na edição, deixe vazio para manter a chave atual.
                    </small>
                </div>

                <div class="field">
                    <label>
                        Versão da API
                        <em>*</em>
                    </label>

                    <div class="info-box yellow">
                        Recomendado: versão 1.
                        Se houver atraso/cache ao criar ou renovar clientes,
                        você poderá testar a versão 2.
                    </div>

                    <select
                        name="api_version"
                        id="apiVersion"
                    >
                        <option value="1">1</option>
                        <option value="2">2</option>
                    </select>
                </div>

                <div class="field">
                    <label>
                        Usar Proxy
                        <em>*</em>
                    </label>

                    <div class="radio-row">
                        <label>
                            <input
                                type="radio"
                                name="use_proxy"
                                value="0"
                                checked
                            >
                            Não
                        </label>

                        <label>
                            <input
                                type="radio"
                                name="use_proxy"
                                value="1"
                            >
                            Sim
                        </label>
                    </div>
                </div>

                <div class="field">
                    <label for="renewHttpConsent">
                        <input type="checkbox" id="renewHttpConsent" name="renew_http_consent" value="1">
                        Autorizar renovações por HTTP sem criptografia
                    </label>
                    <small>Opcional para servidores HTTP sem HTTPS. A chave da API e as credenciais podem ser interceptadas ou alteradas em trânsito. Prefira HTTPS quando disponível. Não exige alterações no XUI.</small>
                </div>

                <div class="connection-actions">
                    <button
                        type="button"
                        class="test-connection-btn"
                        id="testConnectionBtn"
                    >
                        <i class="fa-solid fa-network-wired"></i>
                        Testar Conexão
                    </button>

                    <div
                        class="connection-result"
                        id="connectionResult"
                    ></div>
                </div>

            </section>

            <div
                id="advancedFields"
                class="advanced-fields"
                hidden
            >

                <section class="form-section">

                    <div class="field">
                        <label>
                            Nome
                            <em>*</em>
                        </label>

                        <input
                            type="text"
                            name="name"
                            id="serverName"
                            placeholder="Obrigatório"
                            required
                        >
                    </div>

                    <div class="field">
                        <label>
                            ID do Grupo de Revenda
                            <em>*</em>
                        </label>

                        <select
                            name="reseller_group_id"
                            id="resellerGroupId"
                            required
                        >
                            <option value="">
                                Teste a conexão primeiro
                            </option>
                        </select>

                        <small id="groupHelp"></small>
                    </div>

                    <div class="field">
                        <label>Ordem</label>

                        <div class="info-box blue">
                            Um número menor faz o servidor aparecer primeiro.
                            Você também pode usar números negativos.
                        </div>

                        <input
                            type="number"
                            name="sort_order"
                            id="sortOrder"
                            value="0"
                        >
                    </div>

                    <div class="field">
                        <label>
                            Situação
                            <em>*</em>
                        </label>

                        <div class="radio-row">
                            <label>
                                <input
                                    type="radio"
                                    name="status"
                                    value="active"
                                    checked
                                >
                                Ativo
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="status"
                                    value="inactive"
                                >
                                Inativo
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="status"
                                    value="hidden"
                                >
                                Oculto
                            </label>
                        </div>
                    </div>

                    <div class="field">
                        <label>Fuso Horário</label>

                        <div class="info-box blue">
                            O sistema tenta puxar automaticamente o fuso
                            retornado pelo XUIONE.
                            Se a API não informar, usa o fuso do painel.
                        </div>

                        <select
                            name="timezone"
                            id="timezone"
                        >
                            <?php foreach ($timezones as $timezone): ?>
                                <option
                                    value="<?= panelE($timezone) ?>"
                                    <?= $timezone === date_default_timezone_get() ? 'selected' : '' ?>
                                >
                                    <?= panelE($timezone) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <small id="timezoneHelp"></small>
                    </div>

                    <div class="field">
                        <label>
                            Ação quando salvar esse servidor
                            <em>*</em>
                        </label>

                        <div class="info-box red">
                            Se permitir que suas revendas acessem todos
                            os servidores, deixe como "Não fazer nada".
                        </div>

                        <div class="radio-row vertical-mobile">
                            <label>
                                <input
                                    type="radio"
                                    name="save_action"
                                    value="none"
                                    checked
                                >
                                Não fazer nada
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="save_action"
                                    value="remove_from_all_resellers"
                                >
                                Remover de todos os revendas
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="save_action"
                                    value="add_to_all_resellers"
                                >
                                Adicionar em todos os revendas
                            </label>
                        </div>
                    </div>

                    <div class="field">
                        <label>
                            DNS Principal
                            <em>*</em>
                        </label>

                        <div class="info-box blue">
                            Usado na playlist e Player API.
                            Exemplo:
                            http://meuservidor.xyz:80
                        </div>

                        <input
                            type="text"
                            name="dns_main"
                            id="dnsMain"
                            placeholder="ex. http://meuservidor.exemplo.com:80"
                        >
                    </div>

                    <div class="field">
                        <label>
                            DNS Aleatório
                            <span>(opcional)</span>
                        </label>

                        <div class="info-box blue">
                            Digite um DNS por linha.
                            Ao gerar playlist, o painel poderá escolher
                            um deles aleatoriamente.
                        </div>

                        <textarea
                            name="dns_random"
                            id="dnsRandom"
                            rows="4"
                            placeholder="Um DNS por linha"
                        ></textarea>
                    </div>

                    <div class="field">
                        <label>
                            Senha Padrão de Cliente
                        </label>

                        <div class="info-box blue">
                            Se preencher, novos clientes poderão usar
                            essa senha padrão.
                        </div>

                        <input
                            type="text"
                            name="default_client_password"
                            id="defaultClientPassword"
                            placeholder="Opcional"
                        >
                    </div>

                </section>

                <section class="form-section">

                    <div class="field">
                        <label>
                            Template
                            <em>*</em>
                        </label>

                        <select
                            name="template_language"
                            id="templateLanguage"
                            class="template-language"
                        >
                            <option value="pt-BR">
                                🇧🇷 Português
                            </option>
                        </select>

                        <textarea
                            name="template_text"
                            id="templateText"
                            rows="9"
                        ></textarea>

                        <div class="template-tools">
                            <div>
                                <strong>Template</strong>
                                <span>
                                    Você pode copiar o exemplo
                                    ou escrever o seu.
                                </span>
                            </div>

                            <button
                                type="button"
                                class="apply-template-btn"
                                id="applyTemplateBtn"
                            >
                                <i class="fa-solid fa-thumbs-up"></i>
                                Aplicar Modelo
                            </button>
                        </div>

                        <pre class="template-example"><?= panelE(panelDefaultTemplate()) ?></pre>
                    </div>

                </section>

                <section class="form-section">

                    <div class="field">
                        <label>Cobrar Clientes de Revendas Mensalista</label>

                        <div class="radio-row">
                            <label>
                                <input
                                    type="radio"
                                    name="charge_monthly_clients"
                                    value="1"
                                >
                                Sim
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="charge_monthly_clients"
                                    value="0"
                                    checked
                                >
                                Não
                            </label>
                        </div>
                    </div>

                    <div class="field">
                        <label>
                            Conexões a subtrair da cobrança do mensalista
                        </label>

                        <div class="info-box blue">
                            O painel subtrai esse valor de cada cliente
                            antes da cobrança.
                        </div>

                        <input
                            type="number"
                            min="0"
                            name="monthly_connection_deduction"
                            id="monthlyConnectionDeduction"
                            value="0"
                        >
                    </div>

                    <div class="field">
                        <label>
                            Salvar clientes dentro de uma única revenda
                        </label>

                        <div class="info-box yellow">
                            Se você tem vários painéis ligados ao mesmo
                            servidor, esta opção pode organizar os novos
                            clientes dentro de uma única revenda.
                        </div>

                        <div class="radio-row">
                            <label>
                                <input
                                    type="radio"
                                    name="save_clients_single_reseller"
                                    value="1"
                                >
                                Sim
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="save_clients_single_reseller"
                                    value="0"
                                    checked
                                >
                                Não
                            </label>
                        </div>
                    </div>

                    <div class="field">
                        <label>
                            Permitir criar planos com opção restreamer
                        </label>

                        <div class="radio-row">
                            <label>
                                <input
                                    type="radio"
                                    name="allow_restreamer"
                                    value="1"
                                >
                                Sim
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="allow_restreamer"
                                    value="0"
                                    checked
                                >
                                Não
                            </label>
                        </div>
                    </div>

                    <div class="field">
                        <label>Permitir migração em massa</label>

                        <div class="radio-row">
                            <label>
                                <input
                                    type="radio"
                                    name="allow_mass_migration"
                                    value="1"
                                >
                                Sim
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="allow_mass_migration"
                                    value="0"
                                    checked
                                >
                                Não
                            </label>
                        </div>
                    </div>

                    <div class="field">
                        <label>Permitir multi-servidor</label>

                        <div class="radio-row">
                            <label>
                                <input
                                    type="radio"
                                    name="allow_multiserver"
                                    value="1"
                                >
                                Sim
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="allow_multiserver"
                                    value="0"
                                    checked
                                >
                                Não
                            </label>
                        </div>
                    </div>

                    <div class="field">
                        <label>
                            Número máximo de conexões
                            que um cliente pode ter
                        </label>

                        <div class="info-box blue">
                            Digite 0 para usar o padrão do painel.
                        </div>

                        <input
                            type="number"
                            min="0"
                            name="max_connections"
                            id="maxConnections"
                            value="0"
                        >
                    </div>

                    <div class="field">
                        <label>
                            Número máximo de clientes
                            que pode ser criado neste servidor
                        </label>

                        <div class="info-box blue">
                            Digite 0 para clientes ilimitados.
                        </div>

                        <input
                            type="number"
                            min="0"
                            name="max_clients"
                            id="maxClients"
                            value="0"
                        >
                    </div>

                </section>

            </div>

            <div class="server-form-footer">

                <button
                    type="button"
                    class="modal-secondary"
                    data-close-modal
                >
                    Cancelar
                </button>

                <button
                    type="submit"
                    class="save-server-btn"
                    id="saveServerBtn"
                    disabled
                >
                    <i class="fa-solid fa-floppy-disk"></i>
                    Salvar
                </button>

            </div>

        </form>

    </div>
</div>

<script>
window.WEBSTREAM_SERVERS = {
    defaultName: <?= json_encode(panelPrimaryUsername(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
    csrf: <?= json_encode($csrf) ?>,
    defaultTemplate: <?= json_encode(
        panelDefaultTemplate(),
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
    ) ?>
};
</script>

<script src="assets/js/servers.js?r71=1"></script>

<?php
require __DIR__ . '/includes/footer.php';
