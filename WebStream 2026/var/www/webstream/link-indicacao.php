<?php
declare(strict_types=1);

$pageTitle = 'Link de Indicação';
$activeMenu = 'link_indicacao';
$pageStyles = ['assets/css/referral.css?v=20260831-r15'];
$pageScripts = ['assets/js/referral.js?v=20260831-r31'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/referrals.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelReferralCanUse($authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para usar Link de Indicação.');
}

$settings = panelReferralEnsureSettings($authUser);
$roles = panelReferralCreatableRoles($authUser);
$referralUrl = panelReferralPublicUrl($settings);
$csrf = panelCsrfToken();
$canMonthly = true; // A permissão resellers.referral_link libera toda a configuração do link.

require __DIR__ . '/includes/header.php';
?>
<section class="referral-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="referral-intro">
        <div>
            <span class="eyebrow"><i class="fa-solid fa-link"></i> INDICAÇÃO DE REVENDA</span>
            <h2>Seu link, sua rede</h2>
            <p>Configure como novos revendas serão criados através do seu link. Cada cadastro entra diretamente na sua árvore e recebe as regras que você definir abaixo.</p>
        </div>
        <div class="referral-owner-chip">
            <span>Responsável pelo link</span>
            <strong><?= panelE((string)$authUser['username']) ?></strong>
        </div>
    </div>

    <article class="referral-card welcome-config-card">
        <div class="referral-card-head">
            <div>
                <span class="section-icon"><i class="fa-regular fa-message"></i></span>
                <div>
                    <h3>Mensagem de boas-vindas</h3>
                    <p>Essa mensagem aparecerá como um pop-up na primeira entrada do revenda criado pelo seu link.</p>
                </div>
            </div>
            <span class="saved-pill" id="messageSavedPill"><i class="fa-solid fa-check"></i> Salvo</span>
        </div>

        <form id="referralMessageForm" class="referral-form-block">
            <textarea name="welcome_message" id="welcomeMessage" maxlength="8000" rows="13"><?= panelE((string)$settings['welcome_message']) ?></textarea>

            <div class="tag-help">
                <div class="tag-help-title">
                    <strong>Tags disponíveis</strong>
                    <span>Clique em uma tag para copiar.</span>
                </div>
                <div class="tag-grid">
                    <?php
                    $tags = [
                        ['{name}', 'Nome completo', 'José da Silva'],
                        ['{username}', 'Usuário da conta', 'maria-paula'],
                        ['{email}', 'E-mail da conta', 'joao@exemplo.com.br'],
                        ['{whatsapp}', 'WhatsApp', '5511999999999'],
                        ['{password}', 'Senha de login', 'p@ssw0rd-123'],
                        ['{panel_url}', 'URL do painel', 'https://meu-painel.com'],
                    ];
                    foreach ($tags as [$tag, $label, $example]):
                    ?>
                    <button type="button" class="tag-card" data-copy-tag="<?= panelE($tag) ?>">
                        <span class="tag-code"><i class="fa-solid fa-file"></i> <?= panelE($tag) ?></span>
                        <strong><?= panelE($label) ?></strong>
                        <small>ex: <?= panelE($example) ?></small>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="form-actions-row">
                <span class="form-status" id="messageFormStatus"></span>
                <button type="submit" class="primary-save-btn"><i class="fa-solid fa-floppy-disk"></i> Salvar mensagem</button>
            </div>
        </form>
    </article>

    <article class="referral-card settings-config-card">
        <div class="referral-card-head">
            <div>
                <span class="section-icon violet"><i class="fa-solid fa-sliders"></i></span>
                <div>
                    <h3>Configuração dos novos cadastros</h3>
                    <p>Defina a permissão, créditos e regras de mensalista que serão aplicadas automaticamente aos revendas que entrarem pelo seu link.</p>
                </div>
            </div>
            <span class="saved-pill" id="settingsSavedPill"><i class="fa-solid fa-check"></i> Salvo</span>
        </div>

        <form id="referralSettingsForm" class="referral-settings-form">
            <section class="settings-section monthly-settings <?= !$canMonthly ? 'disabled-section' : '' ?>">
                <div class="settings-section-head">
                    <div>
                        <h4>Tipo de Mensalista</h4>
                        <p>Escolha como a conta criada pelo link será configurada.</p>
                    </div>
                    <?php if (!$canMonthly): ?>
                        <span class="permission-note"><i class="fa-solid fa-lock"></i> Sem permissão de mensalista</span>
                    <?php endif; ?>
                </div>
                <div class="radio-cards" id="monthlyTypeCards">
                    <?php
                    $monthlyOptions = [
                        'none' => ['Nenhum', 'Sem cobrança mensalista', 'fa-regular fa-circle-xmark'],
                        'connection' => ['Valor por Conexão', 'Cobrança por conexão', 'fa-solid fa-signal'],
                        'fixed' => ['Valor Fixo', 'Um valor fixo por ciclo', 'fa-solid fa-money-bill-wave'],
                        'plan' => ['Plano Mensalista', 'Configuração de plano', 'fa-solid fa-layer-group'],
                    ];
                    foreach ($monthlyOptions as $value => [$label, $desc, $icon]):
                        $checked = (string)$settings['monthly_type'] === $value;
                        if (!$canMonthly && $value === 'none') $checked = true;
                    ?>
                    <label class="radio-card <?= $checked ? 'selected' : '' ?>">
                        <input type="radio" name="monthly_type" value="<?= panelE($value) ?>" <?= $checked ? 'checked' : '' ?> <?= !$canMonthly && $value !== 'none' ? 'disabled' : '' ?>>
                        <i class="<?= panelE($icon) ?>"></i>
                        <span><strong><?= panelE($label) ?></strong><small><?= panelE($desc) ?></small></span>
                    </label>
                    <?php endforeach; ?>
                </div>

                <div class="responsive-fields" id="monthlyValueWrap">
                    <label class="form-field full">
                        <span id="monthlyValueLabel">Valor <em>*</em></span>
                        <div class="currency-input"><b>R$</b><input type="number" name="monthly_value" step="0.01" min="0" value="<?= panelE(number_format((float)$settings['monthly_value'], 2, '.', '')) ?>"></div>
                    </label>
                </div>
            </section>

            <section class="settings-section">
                <div class="settings-section-head">
                    <div>
                        <h4>Criação da conta</h4>
                        <p>Controle o nível e o saldo inicial que o novo revenda receberá.</p>
                    </div>
                </div>
                <div class="responsive-fields two-col">
                    <label class="form-field">
                        <span>Créditos na primeira criação</span>
                        <div class="stepper-input">
                            <button type="button" data-step-target="initialCredits" data-step="-1">−</button>
                            <input id="initialCredits" type="number" name="initial_credits" min="0" max="100000" step="1" value="<?= panelE((string)(int)$settings['initial_credits']) ?>">
                            <button type="button" data-step-target="initialCredits" data-step="1">+</button>
                        </div>
                        <small>Use 0 para não adicionar créditos. Máximo de 100000.</small>
                    </label>

                    <label class="form-field">
                        <span>Permissão <em>*</em></span>
                        <select name="default_role_id" required>
                            <option value="">Selecione</option>
                            <?php foreach ($roles as $role): ?>
                                <option value="<?= (int)$role['id'] ?>" <?= (int)$settings['default_role_id'] === (int)$role['id'] ? 'selected' : '' ?>><?= panelE((string)$role['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small>Somente níveis que você tem permissão para criar aparecem aqui.</small>
                    </label>
                </div>

                <div class="warning-panel">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                    <div><strong>Atenção ao crédito inicial</strong><span>Quando a conta criada não tiver crédito infinito, o crédito inicial será descontado do saldo do responsável pelo link. Isso impede criação de saldo sem origem.</span></div>
                </div>
            </section>

            <section class="settings-section recurring-settings" id="recurringSettings">
                <div class="settings-section-head">
                    <div>
                        <h4>Renovação e recorrência</h4>
                        <p>Essas regras serão gravadas no novo revenda quando o mensalista estiver ativo.</p>
                    </div>
                </div>

                <div class="responsive-fields two-col">
                    <label class="form-field">
                        <span>Dia da Renovação</span>
                        <select name="renewal_day">
                            <option value="0" <?= (int)$settings['renewal_day'] === 0 ? 'selected' : '' ?>>Dia atual + dias de recorrência</option>
                            <?php for ($day = 1; $day <= 28; $day++): ?>
                                <option value="<?= $day ?>" <?= (int)$settings['renewal_day'] === $day ? 'selected' : '' ?>>Todo dia <?= $day ?></option>
                            <?php endfor; ?>
                        </select>
                    </label>

                    <label class="form-field">
                        <span>Dias de Recorrência</span>
                        <div class="stepper-input">
                            <button type="button" data-step-target="recurrenceDays" data-step="-1">−</button>
                            <input id="recurrenceDays" type="number" name="recurrence_days" min="1" max="3650" value="<?= (int)$settings['recurrence_days'] ?>">
                            <button type="button" data-step-target="recurrenceDays" data-step="1">+</button>
                        </div>
                        <small>Mínimo 1 dia, máximo 3650 dias.</small>
                    </label>
                </div>

                <div class="responsive-fields two-col">
                    <label class="form-field">
                        <span>Créditos para Recarregar</span>
                        <div class="stepper-input">
                            <button type="button" data-step-target="reloadCredits" data-step="-1">−</button>
                            <input id="reloadCredits" type="number" name="reload_credits" min="0" max="100000" value="<?= (int)$settings['reload_credits'] ?>">
                            <button type="button" data-step-target="reloadCredits" data-step="1">+</button>
                        </div>
                    </label>

                    <label class="form-field">
                        <span>Mínimo de Conexões a Cobrar</span>
                        <div class="stepper-input">
                            <button type="button" data-step-target="minConnections" data-step="-1">−</button>
                            <input id="minConnections" type="number" name="min_connections_charge" min="0" value="<?= (int)$settings['min_connections_charge'] ?>">
                            <button type="button" data-step-target="minConnections" data-step="1">+</button>
                        </div>
                    </label>
                </div>

                <div class="reload-mode-row">
                    <label class="inline-radio"><input type="radio" name="reload_mode" value="difference" <?= (string)$settings['reload_mode'] === 'difference' ? 'checked' : '' ?>><span><strong>Recarregar até o limite</strong><small>Completa apenas a diferença de créditos.</small></span></label>
                    <label class="inline-radio"><input type="radio" name="reload_mode" value="add" <?= (string)$settings['reload_mode'] === 'add' ? 'checked' : '' ?>><span><strong>Adicionar ao saldo</strong><small>Soma o valor configurado ao saldo atual.</small></span></label>
                </div>

                <div class="info-panel"><i class="fa-solid fa-circle-info"></i><span>Se o saldo necessário não estiver disponível no nível responsável, a renovação automática não deverá liberar créditos sem saldo.</span></div>
            </section>

            <section class="settings-section">
                <div class="settings-section-head">
                    <div>
                        <h4>Limites da nova revenda</h4>
                        <p>Defina o tamanho máximo da operação criada por este link.</p>
                    </div>
                </div>
                <div class="responsive-fields two-col">
                    <label class="form-field">
                        <span>Número Máximo de Clientes</span>
                        <div class="stepper-input">
                            <button type="button" data-step-target="maxClients" data-step="-1">−</button>
                            <input id="maxClients" type="number" name="max_clients" min="0" value="<?= (int)$settings['max_clients'] ?>">
                            <button type="button" data-step-target="maxClients" data-step="1">+</button>
                        </div>
                        <small>0 permite clientes ilimitados.</small>
                    </label>
                </div>
                <div class="warning-panel subtle"><i class="fa-solid fa-users"></i><span>O número de clientes ativos também inclui os clientes das subrevendas da conta criada.</span></div>
            </section>

            <div class="form-actions-row settings-save-row">
                <span class="form-status" id="settingsFormStatus"></span>
                <button type="submit" class="primary-save-btn"><i class="fa-solid fa-floppy-disk"></i> Salvar configuração</button>
            </div>
        </form>
    </article>

    <article class="referral-card referral-link-card">
        <div class="referral-link-icon"><i class="fa-solid fa-link"></i></div>
        <div class="referral-link-copy">
            <h3>Seu Link de Indicação</h3>
            <p>Qualquer revenda criado com este link entrará diretamente na sua rede e receberá as configurações salvas acima.</p>
            <div class="link-warning"><i class="fa-solid fa-shield-halved"></i> Este link é exclusivo da sua conta. Compartilhe somente com quem você deseja trazer para sua árvore.</div>
            <div class="copy-url-row">
                <input id="referralUrl" type="text" value="<?= panelE($referralUrl) ?>" readonly>
                <button type="button" id="copyReferralUrl"><i class="fa-regular fa-copy"></i><span>Copiar URL</span></button>
            </div>
            <div class="referral-link-meta">
                <span><i class="fa-solid fa-user-tree"></i> Novos cadastros ficam abaixo de <?= panelE((string)$authUser['username']) ?></span>
                <span><i class="fa-solid fa-lock"></i> Link individual</span>
            </div>
        </div>
    </article>
</section>

<div class="referral-toast" id="referralToast" role="status" aria-live="polite"></div>

<script>
window.WEBSTREAM_REFERRAL = {
    csrf: <?= json_encode($csrf, JSON_UNESCAPED_SLASHES) ?>,
    canMonthly: <?= $canMonthly ? 'true' : 'false' ?>,
    monthlyType: <?= json_encode((string)$settings['monthly_type']) ?>
};
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
