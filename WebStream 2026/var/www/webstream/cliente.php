<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/panel_db.php';
require_once __DIR__ . '/includes/client_ownership.php';

panelStartSession();
$authUser = panelRequireLogin();
panelEnsureClientOwnershipSchema();
if (!panelIsSuperAdmin($authUser) && !panelUserCanPrefix('clients.', $authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Clientes.');
}

$clientId = max(0, (int)($_GET['id'] ?? 0));
$isEdit = $clientId > 0;

$client = $isEdit
    ? panelGetClient($clientId)
    : null;

if ($isEdit && !$client) {
    http_response_code(404);
    exit('Cliente não encontrado.');
}

if ($isEdit && !panelClientCanManageInTree($client, $authUser)) {
    http_response_code(403);
    exit('Você não pode gerenciar este cliente.');
}

$pageTitle = $isEdit
    ? 'Editar Cliente'
    : 'Adicionar Cliente';

$activeMenu = 'clientes';
$csrf = panelCsrfToken();
$db = panelDb();

if (panelIsSuperAdmin($authUser)) {
    $servers = $db->query(
        "SELECT * FROM servers WHERE tenant_id=:tenant_id AND status='active' AND connection_ok=1 ORDER BY sort_order ASC,id ASC"
    )->fetchAll();
} else {
    $srv = $db->prepare("SELECT s.* FROM servers s
        INNER JOIN reseller_servers rs ON rs.server_id=s.id
        WHERE rs.reseller_id=:rid AND rs.sync_status='synced'
          AND s.status='active' AND s.connection_ok=1
        ORDER BY s.sort_order,s.id");
    $srv->execute([':rid'=>(int)$authUser['account_id']]);
    $servers = $srv->fetchAll() ?: [];
}

$clientResellers = panelIsSuperAdmin($authUser)
    ? array_merge([panelPrimaryUsername()], array_map(static fn(array $r): string => (string)$r['username'], $db->query("SELECT username FROM resellers WHERE status='active' ORDER BY username")->fetchAll() ?: []))
    : panelAccessibleResellerUsernames(true);

$canChangeClientReseller = panelIsSuperAdmin($authUser)
    || panelUserCan('clients.edit_reseller', $authUser)
    || panelUserCan('clients.edit_any', $authUser)
    || panelUserCan('clients.edit_all_clients_resellers', $authUser);

$plan = null;

if ($isEdit) {
    $plan = panelGetPlan(
        (int)$client['plan_id']
    );
}

$password = $isEdit
    ? panelDecryptSecret(
        (string)$client['password_enc']
    )
    : '';

function inputDateTimeValue(string $value): string
{
    $value = trim($value);

    if ($value === '') {
        return '';
    }

    if (ctype_digit($value) && (int)$value > 100000) {
        return date('Y-m-d\TH:i', (int)$value);
    }

    try {
        return (
            new DateTimeImmutable($value)
        )->format('Y-m-d\TH:i');
    } catch (Throwable $e) {
        return '';
    }
}

require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="assets/css/clients.css?r22=1">

<section class="client-form-page">

    <div class="client-form-tabs">
        <span class="active">Detalhes</span>

        <?php if ($isEdit): ?>
            <span class="disabled-tab">
                Auditoria
            </span>
        <?php endif; ?>
    </div>

    <div class="client-form-card">

        <form id="clientForm" autocomplete="off">
            <input
                type="hidden"
                name="csrf"
                value="<?= panelE($csrf) ?>"
            >

            <input
                type="hidden"
                name="client_id"
                value="<?= $clientId ?>"
            >

            <div class="client-field">
                <label>
                    Servidor
                    <em>*</em>
                </label>

                <?php if ($isEdit): ?>
                    <?php
                    $server = panelGetServer(
                        (int)$client['server_id']
                    );
                    ?>

                    <select disabled>
                        <option>
                            <?= panelE((string)($server['name'] ?? 'Servidor')) ?>
                        </option>
                    </select>

                    <input
                        type="hidden"
                        name="server_id"
                        id="clientServerId"
                        value="<?= (int)$client['server_id'] ?>"
                    >

                    <div class="client-info yellow">
                        O servidor não pode ser alterado aqui.
                        Para mudar de servidor será usada a função Migrar Servidor.
                    </div>
                <?php else: ?>
                    <select
                        name="server_id"
                        id="clientServerId"
                        required
                    >
                        <option value="">Selecione</option>

                        <?php foreach ($servers as $server): ?>
                            <option value="<?= (int)$server['id'] ?>">
                                <?= panelE((string)$server['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>

            <div class="client-field">
                <label>
                    Plano
                    <em>*</em>
                </label>

                <?php if ($isEdit): ?>
                    <select disabled>
                        <option>
                            <?= panelE((string)($plan['name'] ?? 'Plano')) ?>
                        </option>
                    </select>

                    <input
                        type="hidden"
                        name="plan_id"
                        id="clientPlanId"
                        value="<?= (int)$client['plan_id'] ?>"
                    >

                    <div class="client-info yellow">
                        O plano não pode ser alterado aqui.
                        Na lista de clientes use Renovar ou Alterar Plano.
                    </div>
                <?php else: ?>
                    <select
                        name="plan_id"
                        id="clientPlanId"
                        required
                        disabled
                    >
                        <option value="">
                            Selecione primeiro o servidor
                        </option>
                    </select>

                    <div class="client-info blue">
                        Aqui aparecem somente os planos ativos que não são teste.
                    </div>
                <?php endif; ?>
            </div>

            <div
                class="client-create-details"
                id="clientCreateDetails"
                <?= !$isEdit ? 'hidden' : '' ?>
            >
                <div class="client-field">
                    <label>
                        Usuário
                        <em>*</em>
                    </label>

                    <div class="client-input-action">
                        <input
                            type="text"
                            name="username"
                            id="clientUsername"
                            value="<?= $isEdit ? panelE((string)$client['username']) : '' ?>"
                            minlength="6"
                            maxlength="32"
                            required
                        >

                        <button
                            type="button"
                            id="generateClientUsername"
                            title="Gerar usuário"
                        >
                            <i class="fa-solid fa-arrows-rotate"></i>
                        </button>
                    </div>

                    <div class="client-info blue compact">
                        O usuário pode conter letras, números, traços e underscore.
                        Mínimo de 6 caracteres.
                    </div>
                </div>

                <div class="client-field">
                    <label>
                        Senha
                        <em>*</em>
                    </label>

                    <div class="client-input-action">
                        <input
                            type="text"
                            name="password"
                            id="clientPassword"
                            value="<?= panelE($password) ?>"
                            minlength="8"
                            maxlength="64"
                            required
                        >

                        <button
                            type="button"
                            id="generateClientPassword"
                            title="Gerar senha"
                        >
                            <i class="fa-solid fa-arrows-rotate"></i>
                        </button>
                    </div>

                    <div class="client-info blue compact">
                        A senha deve ter no mínimo 8 caracteres.
                    </div>
                </div>

                <div class="client-field">
                    <label>Revenda</label>

                    <?php if ($isEdit && !$canChangeClientReseller): ?>
                        <select disabled>
                            <option><?= panelE((string)$client['reseller_name']) ?></option>
                        </select>
                        <input type="hidden" name="reseller_name" value="<?= panelE((string)$client['reseller_name']) ?>">
                    <?php else: ?>
                        <select name="reseller_name">
                            <?php foreach ($clientResellers as $resellerName): ?>
                                <option value="<?= panelE((string)$resellerName) ?>" <?= ($isEdit ? (string)$client['reseller_name'] : (string)$authUser['username']) === (string)$resellerName ? 'selected' : '' ?>>
                                    <?= panelE((string)$resellerName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>

                <div class="client-field">
                    <label>
                        Vencimento
                        <span>(Opcional)</span>
                    </label>

                    <input
                        type="datetime-local"
                        name="expires_at"
                        value="<?= $isEdit ? panelE(inputDateTimeValue((string)$client['expires_at'])) : '' ?>"
                    >

                    <?php if ($isEdit): ?>
                        <div class="client-info green">
                            Alterar esta data atualiza o vencimento no XUIONE.
                        </div>
                    <?php endif; ?>
                </div>

                <div class="client-field">
                    <label>Valor do Plano</label>

                    <input
                        type="number"
                        min="0"
                        step="0.01"
                        name="price"
                        id="clientPrice"
                        value="<?= $isEdit ? panelE(number_format((float)$client['price'], 2, '.', '')) : '' ?>"
                        placeholder="Opcional, usar o valor do plano"
                    >
                </div>

                <div class="client-personal-box">
                    <div class="client-info green">
                        Dados pessoais são armazenados apenas neste painel.
                    </div>

                    <div class="client-field">
                        <label>Nome</label>

                        <input
                            type="text"
                            name="customer_name"
                            value="<?= $isEdit ? panelE((string)$client['customer_name']) : '' ?>"
                            placeholder="Opcional"
                        >
                    </div>

                    <div class="client-field">
                        <label>E-mail</label>

                        <input
                            type="email"
                            name="email"
                            value="<?= $isEdit ? panelE((string)$client['email']) : '' ?>"
                            placeholder="Opcional"
                        >
                    </div>

                    <div class="client-field">
                        <label>Telegram</label>

                        <input
                            type="text"
                            name="telegram"
                            value="<?= $isEdit ? panelE((string)$client['telegram']) : '' ?>"
                            placeholder="Opcional"
                        >
                    </div>

                    <div class="client-field">
                        <label>WhatsApp</label>

                        <input
                            type="text"
                            name="whatsapp"
                            value="<?= $isEdit ? panelE((string)$client['whatsapp']) : '' ?>"
                            placeholder="Opcional"
                        >
                    </div>
                </div>

                <div class="client-field">
                    <label>Observações</label>

                    <textarea
                        name="notes"
                        rows="5"
                        placeholder="Opcional"
                    ><?= $isEdit ? panelE((string)$client['notes']) : '' ?></textarea>
                </div>

                <div class="client-form-actions">
                    <a
                        href="clientes.php"
                        class="client-secondary-btn"
                    >
                        Cancelar
                    </a>

                    <button
                        type="submit"
                        class="client-primary-btn"
                        id="saveClientBtn"
                    >
                        <i class="fa-solid fa-floppy-disk"></i>
                        Salvar
                    </button>
                </div>
            </div>
        </form>
    </div>
</section>

<div class="client-modal" id="createdClientModal" role="dialog" aria-modal="true" aria-labelledby="detailsTitle" aria-hidden="true">
    <div class="client-modal-dialog template-dialog">
        <div class="client-modal-head">
            <strong id="detailsTitle"><i class="fa-solid fa-address-card" aria-hidden="true"></i> Detalhes do Cliente</strong>

            <button
                type="button"
                class="client-modal-close" aria-label="Fechar"
                id="closeCreatedClientTop"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="client-modal-body">
            <pre class="access-message" id="createdClientTemplateMessage" tabindex="0" aria-label="Mensagem do cliente"></pre>

            <div class="client-modal-actions">
                <button
                    type="button"
                    class="client-secondary-btn"
                    id="closeCreatedClient"
                >
                    Fechar
                </button>

                <button
                    type="button"
                    class="client-primary-btn"
                    id="copyCloseCreatedClient"
                >
                    <i class="fa-solid fa-copy"></i>
                    Copiar e Fechar
                </button>
            </div>
        </div>
    </div>
</div>

<script>
window.WEBSTREAM_CLIENT_FORM = {
    csrf: <?= json_encode($csrf) ?>,
    isEdit: <?= $isEdit ? 'true' : 'false' ?>,
    clientId: <?= $clientId ?>
};
</script>

<script src="assets/js/client-form.js?v=20261118"></script>

<?php
require __DIR__ . '/includes/footer.php';
