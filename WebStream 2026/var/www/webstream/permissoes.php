<?php
declare(strict_types=1);

$pageTitle = 'Permissões';
$activeMenu = 'permissoes';
$pageStyles = ['assets/css/permissions.css?v=20260831-permissions-r7'];
$pageScripts = ['assets/js/permissions.js?v=20260831-permissions-r7'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/permissions.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para gerenciar permissões.');
}
$permissionsCsrf = panelCsrfToken();
panelEnsurePermissionsSchema();

$roles = panelPermissionRoles();
$definitions = panelPermissionDefinitions();
$valuesByRole = [];
foreach ($roles as $role) {
    $valuesByRole[(int)$role['id']] = panelPermissionRoleValues((int)$role['id']);
}

$grouped = [];
foreach ($definitions as $def) {
    $grouped[(string)$def['category']][] = $def;
}

$selectedRoleId = (int)($_GET['role'] ?? 0);
if ($selectedRoleId <= 0 && $roles) {
    $selectedRoleId = (int)$roles[0]['id'];
}

require __DIR__ . '/includes/header.php';
?>

<section class="permissions-page" data-csrf="<?= panelE($permissionsCsrf) ?>">
    <div class="permissions-toolbar">
        <button class="perm-btn perm-btn-migrate" id="permissionsMigrateBtn" type="button">
            <i class="fa-solid fa-right-left"></i>
            <span>Migrar</span>
        </button>

        <button class="perm-btn perm-btn-add" id="permissionsAddBtn" type="button">
            <i class="fa-solid fa-circle-plus"></i>
            <span>Adicionar</span>
        </button>
    </div>

    <div class="permissions-filter-card">
        <label class="permissions-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input id="permissionsFilter" type="search" placeholder="Filtrar Permissões" autocomplete="off">
        </label>
    </div>

    <div class="risk-alert" id="riskAlert">
        <div class="risk-icon"><i class="fa-solid fa-shield-halved"></i></div>
        <div class="risk-body">
            <strong>Permissões de risco ativadas</strong>
            <p>Revise essas permissões críticas ou de abrangência geral antes de atribuir usuários a esses papéis.</p>
            <div id="riskSummary"></div>
        </div>
    </div>

    <div class="permission-role-list" id="permissionRoleList">
        <?php foreach ($roles as $role):
            $roleId = (int)$role['id'];
            $roleSearch = strtolower((string)$role['name']);
            foreach ($definitions as $def) {
                $roleSearch .= ' ' . strtolower((string)$def['label']);
            }
        ?>
            <article class="permission-role" data-role-id="<?= $roleId ?>" data-role-search="<?= panelE($roleSearch) ?>">
                <div class="permission-role-row <?= $roleId === $selectedRoleId ? 'open' : '' ?>" data-role-toggle="<?= $roleId ?>">
                    <div class="permission-role-title">
                        <i class="fa-solid fa-chevron-down role-chevron"></i>
                        <strong><?= panelE((string)$role['name']) ?></strong>
                        <span class="role-count"><?= (int)$role['assigned_count'] ?> revendas</span>
                    </div>

                    <div class="permission-role-actions">
                        <?php if ((int)$role['is_system'] === 1): ?>
                            <span class="system-badge">Permissão do sistema</span>
                        <?php else: ?>
                            <button class="role-action rename" type="button" data-rename-role="<?= $roleId ?>" data-role-name="<?= panelE((string)$role['name']) ?>">
                                <i class="fa-solid fa-pen"></i> Renomear
                            </button>
                            <?php if ((int)$role['can_delete'] === 1): ?>
                                <button class="role-action delete" type="button" data-delete-role="<?= $roleId ?>" data-role-name="<?= panelE((string)$role['name']) ?>">
                                    <i class="fa-solid fa-trash"></i> Excluir
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="permission-role-detail <?= $roleId === $selectedRoleId ? 'open' : '' ?>" data-role-detail="<?= $roleId ?>">
                    <div class="role-detail-head">
                        <div>
                            <strong><?= panelE((string)$role['name']) ?></strong>
                            <span><?= (int)$role['assigned_count'] ?> revendas</span>
                        </div>
                        <?php if ((int)$role['is_system'] === 1): ?>
                            <span class="system-badge">Permissão do sistema</span>
                        <?php endif; ?>
                    </div>

                    <div class="role-bulk-actions">
                        <button type="button" data-bulk-role="<?= $roleId ?>" data-bulk-mode="restore_admin"><i class="fa-solid fa-rotate-left"></i> Padrão Admin</button>
                        <button type="button" data-bulk-role="<?= $roleId ?>" data-bulk-mode="enable_all"><i class="fa-solid fa-check-double"></i> Marcar todas</button>
                        <button type="button" data-bulk-role="<?= $roleId ?>" data-bulk-mode="disable_all"><i class="fa-regular fa-square"></i> Desmarcar todas</button>
                    </div>

                    <div class="role-permissions" data-role-permissions="<?= $roleId ?>">
                        <?php foreach ($grouped as $category => $items): ?>
                            <section class="permission-category" data-category="<?= panelE(strtolower($category)) ?>">
                                <h3><?= panelE($category) ?></h3>
                                <div class="permission-options">
                                    <?php foreach ($items as $def):
                                        $key = (string)$def['permission_key'];
                                        $checked = !empty($valuesByRole[$roleId][$key]);
                                        $risk = (string)$def['risk_level'];
                                    ?>
                                        <label class="permission-option <?= $checked ? 'checked' : '' ?>" data-permission-search="<?= panelE(strtolower((string)$def['label'].' '.(string)$def['description'].' '.$category)) ?>" data-risk="<?= panelE($risk) ?>" data-risk-label="<?= panelE((string)$def['label']) ?>" data-role-name="<?= panelE((string)$role['name']) ?>">
                                            <input
                                                type="checkbox"
                                                data-permission-toggle
                                                data-role-id="<?= $roleId ?>"
                                                data-permission-key="<?= panelE($key) ?>"
                                                <?= $checked ? 'checked' : '' ?>
                                            >
                                            <span class="permission-option-copy">
                                                <span class="permission-option-title">
                                                    <?= panelE((string)$def['label']) ?>
                                                    <?php if ($risk === 'critical'): ?>
                                                        <em class="risk-chip critical">Crítico</em>
                                                    <?php elseif ($risk === 'global'): ?>
                                                        <em class="risk-chip global">Afeta todos os revendas</em>
                                                    <?php endif; ?>
                                                </span>
                                                <small><?= panelE((string)$def['description']) ?></small>
                                            </span>
                                            <span class="permission-saving" aria-hidden="true"><i class="fa-solid fa-circle-notch fa-spin"></i></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<div class="permissions-modal" id="createPermissionModal" aria-hidden="true">
    <div class="permissions-modal-dialog">
        <div class="permissions-modal-head">
            <h2>Criar Nova Permissão</h2>
            <button type="button" class="modal-close" data-close-permissions-modal aria-label="Fechar"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="createPermissionForm" class="permissions-modal-body">
            <label class="modal-field">
                <span><b>*</b> Nome da permissão</span>
                <input type="text" name="name" id="newPermissionName" maxlength="80" required>
                <small id="permissionNameError"></small>
            </label>

            <label class="modal-field">
                <span><b>*</b> Copiar Permissões De</span>
                <select name="copy_from" id="copyPermissionFrom" required>
                    <?php foreach ($roles as $role): ?>
                        <option value="<?= (int)$role['id'] ?>"><?= panelE((string)$role['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <small>O novo perfil nasce com as mesmas opções marcadas do perfil escolhido.</small>
            </label>

            <div class="modal-actions">
                <button type="button" class="modal-cancel" data-close-permissions-modal>Cancelar</button>
                <button type="submit" class="modal-submit"><i class="fa-solid fa-circle-plus"></i> Adicionar</button>
            </div>
        </form>
    </div>
</div>

<div class="permission-toast" id="permissionToast" role="status" aria-live="polite"></div>

<?php require __DIR__ . '/includes/footer.php'; ?>
