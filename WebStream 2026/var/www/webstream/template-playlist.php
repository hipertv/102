<?php
declare(strict_types=1);

$pageTitle = 'Template de Playlist Padrão';
$activeMenu = 'template_playlist';

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/panel_db.php';

panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Template de Playlist Padrão.');
}

$db = panelDb();
$csrf = panelCsrfToken();
$servers = $db->query("SELECT id,name,connection_type,template_language,template_text,status FROM servers WHERE tenant_id=:tenant_id ORDER BY sort_order ASC,id ASC")->fetchAll();
$defaultTemplate = panelDefaultTemplate();

require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="assets/css/playlist-template.css?r22=1">
<section class="playlist-template-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="playlist-template-card">
        <div class="playlist-template-meta">
            <span><?= count($servers) ?> servidor(es)</span>
            <p>O template salvo em cada servidor é usado nas playlists e nos dados enviados ao cliente.</p>
        </div>
        <div class="playlist-template-list">
        <?php if (!$servers): ?><div class="template-empty">Nenhum servidor cadastrado.</div><?php endif; ?>
        <?php foreach ($servers as $server):
            $custom = trim((string)$server['template_text']);
            $effective = $custom !== '' ? $custom : $defaultTemplate;
        ?>
            <article class="playlist-template-row">
                <div class="template-server">
                    <strong><?= panelE((string)$server['name']) ?></strong>
                    <span><?= panelE((string)($server['connection_type'] ?: 'IPTV')) ?></span>
                </div>
                <pre class="template-preview"><?= panelE($effective) ?></pre>
                <div class="template-actions">
                    <button type="button" class="edit-template-btn"
                        data-id="<?= (int)$server['id'] ?>"
                        data-name="<?= panelE((string)$server['name']) ?>"
                        data-language="<?= panelE((string)($server['template_language'] ?: 'pt-BR')) ?>"
                        data-template="<?= panelE((string)$server['template_text']) ?>">Editar</button>
                </div>
            </article>
        <?php endforeach; ?>
        </div>
    </div>
</section>

<div class="template-modal" id="templateModal" hidden data-default-template="<?= panelE($defaultTemplate) ?>">
    <div class="template-modal-backdrop" data-close-template></div>
    <div class="template-dialog" role="dialog" aria-modal="true" aria-labelledby="templateDialogTitle">
        <div class="template-dialog-head">
            <div><h2 id="templateDialogTitle">Editar Template de Playlist Padrão</h2><p>Edite somente o template do servidor selecionado.</p></div>
            <button type="button" data-close-template aria-label="Fechar"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="templateForm">
            <input type="hidden" name="csrf" value="<?= panelE($csrf) ?>">
            <input type="hidden" name="action" value="save_template">
            <input type="hidden" name="server_id" id="templateServerId">
            <label>Nome <b>*</b></label>
            <input type="text" id="templateServerName" readonly>
            <label>Template <b>*</b></label>
            <select name="template_language" id="templateLanguage"><option value="pt-BR">🇧🇷 Português</option></select>
            <textarea name="template_text" id="templateText" rows="18" required></textarea>

            <div class="default-template-box">
                <div class="default-template-head"><div><strong>Template padrão do painel</strong><span>Você pode copiar o padrão e personalizar.</span></div><button type="button" id="copyDefaultTemplate"><i class="fa-regular fa-copy"></i> Copiar padrão</button></div>
                <pre id="defaultTemplatePreview"><?= panelE($defaultTemplate) ?></pre>
            </div>
            <div class="template-modal-actions"><button type="button" class="btn-template-cancel" data-close-template>Cancelar</button><button type="submit" class="btn-template-save"><i class="fa-solid fa-floppy-disk"></i> Salvar</button></div>
        </form>
    </div>
</div>
<script src="assets/js/playlist-template.js?r22=1"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
