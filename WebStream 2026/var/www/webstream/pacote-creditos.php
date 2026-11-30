<?php
declare(strict_types=1);

$pageTitle = 'Pacote de Créditos';
$activeMenu = 'pacote_creditos';
$pageStyles = ['assets/css/credit-packages.css?v=20260831-r21'];
$pageScripts = ['assets/js/credit-packages.js?v=20260831-r21', 'assets/js/ws-credit-review-r4.js'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/credit_packages.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Pacote de Créditos.');
}

panelEnsureCreditPackagesSchema();
$packages = panelCreditPackages(false);
$csrf = panelCsrfToken();

require __DIR__ . '/includes/header.php';
?>
<section class="credit-package-admin" data-credit-packages-page="admin" data-csrf="<?= panelE($csrf) ?>">
    <div class="credit-admin-card">
        <div class="credit-admin-toolbar">
            <div class="credit-admin-copy">
                <strong>Pacotes disponíveis</strong>
                <span>Configure a quantidade de créditos e o valor unitário exibido para suas revendas.</span>
            </div>
            <?php $activePackageCount = count(array_filter($packages, static fn(array $p): bool => (string)($p['status'] ?? '') === 'active')); ?>
            <?php if ($activePackageCount > 0): ?>
            <button type="button" class="ws-r4-deactivate" id="wsR4DisablePackages"
              data-count="<?= (int)$activePackageCount ?>"
              title="Desativa todos os pacotes ATIVOS deste painel, sem apagar pedidos ou histórico">
              <i class="fa-solid fa-eye-slash"></i> Ocultar os <?= (int)$activePackageCount ?> pacotes atuais
            </button>
            <?php endif; ?>
            <button type="button" class="credit-add-btn" id="creditPackageAdd">
                <i class="fa-solid fa-circle-plus"></i> Adicionar
            </button>
        </div>

        <div class="credit-table-wrap">
            <table class="credit-package-table">
                <thead>
                    <tr>
                        <th>CRÉDITOS</th>
                        <th>SITUAÇÃO</th>
                        <th>VALOR POR UNIDADE</th>
                        <th>TOTAL</th>
                        <th>AÇÕES</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$packages): ?>
                    <tr><td colspan="5"><div class="credit-empty"><i class="fa-solid fa-box-open"></i><strong>Nenhum pacote cadastrado</strong><span>Clique em Adicionar para criar o primeiro pacote.</span></div></td></tr>
                <?php endif; ?>
                <?php foreach ($packages as $package): ?>
                    <tr data-package-row="<?= (int)$package['id'] ?>">
                        <td><button type="button" class="credit-link" data-package-edit="<?= (int)$package['id'] ?>"><?= number_format((int)$package['credits'], 0, ',', '.') ?></button></td>
                        <td><span class="credit-status <?= $package['status'] === 'active' ? 'active' : 'inactive' ?>"><?= $package['status'] === 'active' ? 'Ativo' : 'Inativo' ?></span></td>
                        <td><?= panelE(panelCreditMoney((float)$package['unit_price'])) ?></td>
                        <td><strong><?= panelE(panelCreditMoney((float)$package['total_amount'])) ?></strong></td>
                        <td>
                            <div class="credit-actions-wrap">
                                <button type="button" class="credit-actions-btn" data-package-actions="<?= (int)$package['id'] ?>">Ações</button>
                                <div class="credit-actions-menu" data-package-menu="<?= (int)$package['id'] ?>">
                                    <button type="button" data-package-edit="<?= (int)$package['id'] ?>"><i class="fa-solid fa-pen"></i> Editar</button>
                                    <button type="button" data-package-toggle="<?= (int)$package['id'] ?>"><i class="fa-solid fa-power-off"></i> <?= $package['status'] === 'active' ? 'Desativar' : 'Ativar' ?></button>
                                    <button type="button" class="danger" data-package-delete="<?= (int)$package['id'] ?>"><i class="fa-solid fa-trash"></i> Excluir</button>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="credit-admin-footer">
            <span><?= count($packages) ? '1 até ' . count($packages) . ' de ' . count($packages) : '0 pacotes' ?></span>
        </div>
    </div>
</section>

<div class="credit-modal" id="creditPackageModal" aria-hidden="true">
    <div class="credit-modal-dialog">
        <div class="credit-modal-head">
            <strong id="creditPackageModalTitle">Adicionar Pacote</strong>
            <button type="button" data-credit-modal-close><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="creditPackageForm" class="credit-package-form">
            <input type="hidden" name="id" id="creditPackageId" value="0">
            <input type="hidden" name="_csrf" value="<?= panelE($csrf) ?>">

            <label>Créditos <em>*</em>
                <input type="number" name="credits" id="creditPackageCredits" min="1" step="1" required placeholder="Ex.: 100">
                <small>Quantidade de créditos incluída neste pacote.</small>
            </label>

            <label>Valor por Unidade <em>*</em>
                <div class="money-field"><span>R$</span><input type="number" name="unit_price" id="creditPackageUnitPrice" min="0.01" step="0.01" required placeholder="0,00"></div>
            </label>

            <div class="credit-total-preview">
                <span>Total do pacote</span>
                <strong id="creditPackageTotalPreview">R$ 0,00</strong>
            </div>

            <label>Situação
                <select name="status" id="creditPackageStatus">
                    <option value="active">Ativo</option>
                    <option value="inactive">Inativo</option>
                </select>
            </label>

            <label>Ordem
                <input type="number" name="sort_order" id="creditPackageSortOrder" step="1" value="0">
                <small>Pacotes com menor número aparecem primeiro.</small>
            </label>

            <div class="credit-modal-actions">
                <button type="button" class="secondary" data-credit-modal-close>Cancelar</button>
                <button type="submit" class="primary" data-default-label="Salvar"><i class="fa-solid fa-floppy-disk"></i> Salvar</button>
            </div>
        </form>
    </div>
</div>

<div class="credit-toast-wrap" id="creditToastWrap" aria-live="polite"></div>
<script>
window.WEBSTREAM_CREDIT_PACKAGES = {
    packages: <?= json_encode($packages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
    csrf: <?= json_encode($csrf, JSON_UNESCAPED_SLASHES) ?>
};
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
