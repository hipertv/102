<?php
declare(strict_types=1);

$pageTitle = 'Excluir Clientes em Massa';
$activeMenu = 'excluir_massa';
$pageStyles = ['assets/css/analytics.css?v=20260831-r23'];
$pageScripts = ['assets/js/mass-delete.js?v=20260831-r23'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/client_analytics.php';

panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserCan('clients.mass_delete', $user)) {
    http_response_code(403);
    exit('Você não tem permissão para excluir clientes em massa.');
}
panelEnsureClientAnalyticsSchema();
$db=panelDb();
$csrf=panelCsrfToken();
$resellers=panelAnalyticsAllowedResellers($user);
$selfId=panelIsSuperAdmin($user)?0:(int)$user['account_id'];

if (panelIsSuperAdmin($user)) {
    $servers=$db->query("SELECT id,name FROM servers WHERE status<>'hidden' ORDER BY sort_order,id")->fetchAll() ?: [];
} else {
    $st=$db->prepare("SELECT DISTINCT s.id,s.name FROM servers s
        LEFT JOIN reseller_servers rs ON rs.server_id=s.id AND rs.reseller_id=:root
        LEFT JOIN clients c ON c.server_id=s.id
        WHERE s.status<>'hidden' AND (
            rs.reseller_id IS NOT NULL OR c.reseller_id IN (
                WITH RECURSIVE tree(id) AS (
                    SELECT id FROM resellers WHERE id=:root2
                    UNION ALL SELECT r.id FROM resellers r INNER JOIN tree t ON r.master_reseller_id=t.id
                ) SELECT id FROM tree
            )
        ) ORDER BY s.sort_order,s.id");
    $st->execute([':root'=>$selfId,':root2'=>$selfId]);
    $servers=$st->fetchAll() ?: [];
}

require __DIR__ . '/includes/header.php';
?>
<section class="analytics-page mass-delete-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="analytics-toolbar simple danger-heading">
        <div><span class="eyebrow">Ação crítica</span><h1>Excluir Clientes em Massa</h1><p>A exclusão afeta apenas a sua árvore. Revendas de outros ramos nunca entram no processo.</p></div>
    </div>

    <form id="massDeleteForm" class="mass-delete-card">
        <div class="quick-config">
            <div><h2>Configuração Rápida</h2><p>Use um atalho ou configure os filtros manualmente.</p></div>
            <div class="quick-buttons">
                <button type="button" data-preset="all_tests">Todos testes</button>
                <button type="button" data-preset="expired_tests">Testes vencidos</button>
                <button type="button" data-preset="inactive_clients">Clientes inativos</button>
            </div>
        </div>

        <div class="mass-form-grid">
            <label class="mass-full">Revenda <em>*</em>
                <select name="reseller_id" required>
                    <option value="">Selecione</option>
                    <?php if (panelIsSuperAdmin($user)): ?><option value="0"><?= panelE(panelPrimaryUsername()) ?> / painel principal</option><?php endif; ?>
                    <?php foreach ($resellers as $r): ?>
                        <option value="<?= (int)$r['id'] ?>"><?= panelE((string)$r['username']) ?><?= (int)$r['id']===$selfId?' (você)':'' ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>Servidor
                <select name="server_id"><option value="0">Todos os servidores</option><?php foreach ($servers as $s): ?><option value="<?= (int)$s['id'] ?>"><?= panelE((string)$s['name']) ?></option><?php endforeach; ?></select>
            </label>

            <div class="mass-scope mass-full">
                <h3>Quais clientes considerar</h3>
                <label><input type="radio" name="tree_scope" value="self_desc" checked> Da revenda selecionada e de todas as subrevendas</label>
                <label><input type="radio" name="tree_scope" value="self"> Somente da revenda selecionada</label>
                <label><input type="radio" name="tree_scope" value="desc"> Somente das subrevendas</label>
            </div>

            <div class="mass-scope">
                <h3>Testes para Excluir</h3>
                <label><input type="radio" name="tests_mode" value="none" checked> Não excluir</label>
                <label><input type="radio" name="tests_mode" value="all"> Ativo e vencido</label>
                <label><input type="radio" name="tests_mode" value="active"> Somente ativo</label>
                <label><input type="radio" name="tests_mode" value="expired"> Somente vencidos</label>
            </div>

            <div class="mass-scope">
                <h3>Clientes para Excluir</h3>
                <label><input type="radio" name="clients_mode" value="none" checked> Não excluir</label>
                <label><input type="radio" name="clients_mode" value="active"> Somente ativo</label>
                <label><input type="radio" name="clients_mode" value="inactive"> Somente inativo</label>
                <label><input type="radio" name="clients_mode" value="all"> Ativo e inativo</label>
            </div>
        </div>

        <div class="mass-preview" id="massPreview"><i class="fa-solid fa-shield-halved"></i><div><strong>Selecione os filtros</strong><span>O painel mostrará quantos registros serão afetados antes de iniciar.</span></div></div>

        <label class="danger-consent"><input type="checkbox" name="agree" value="1" required><span><strong>Eu concordo com a exclusão permanente.</strong> Entendo que os clientes selecionados serão removidos do servidor e do painel.</span></label>

        <div class="mass-actions"><a href="clientes.php">Cancelar</a><button type="submit" id="massDeleteStart"><i class="fa-solid fa-trash"></i> Continuar</button></div>
    </form>
</section>

<div class="process-modal" id="massProcessModal" aria-hidden="true">
    <div class="process-dialog">
        <div class="process-icon"><i class="fa-solid fa-gears"></i></div>
        <h2 id="massProcessTitle">Preparando exclusão...</h2>
        <p id="massProcessText">Aguarde. Não feche esta página durante o processo.</p>
        <div class="process-progress"><span id="massProgressBar"></span></div>
        <div class="process-numbers"><strong id="massProcessed">0</strong><span>/</span><strong id="massTotal">0</strong></div>
        <div class="process-result"><span class="ok">Excluídos: <b id="massSuccess">0</b></span><span class="fail">Falhas: <b id="massFailed">0</b></span></div>
        <div class="process-errors" id="massErrors"></div>
        <button type="button" id="massProcessClose" hidden>Fechar</button>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
