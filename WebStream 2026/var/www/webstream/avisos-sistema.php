<?php
declare(strict_types=1);

$pageTitle = 'Avisos';
$activeMenu = 'avisos_sistema';
$pageStyles = ['assets/css/notices.css?v=20260831-r20'];
$pageScripts = ['assets/js/notices.js?v=20260831-r20'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/notices.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) {
    http_response_code(403);
    exit('Somente o Super Admin pode gerenciar avisos do sistema.');
}

panelEnsureNoticesSchema();
$db = panelDb();
$csrf = panelCsrfToken();
$q = trim((string)($_GET['q'] ?? ''));
$where = '';
$params = [];
if ($q !== '') {
    $where = 'WHERE title LIKE :q OR body_html LIKE :q';
    $params[':q'] = '%' . $q . '%';
}

$countSt = $db->prepare('SELECT COUNT(*) FROM panel_notices ' . $where);
$countSt->execute($params);
$total = (int)$countSt->fetchColumn();
$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
$pages = max(1, (int)ceil(max(1, $total) / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$st = $db->prepare("SELECT * FROM panel_notices $where ORDER BY sort_order ASC,id DESC LIMIT :limit OFFSET :offset");
foreach ($params as $key => $value) {
    $st->bindValue($key, $value);
}
$st->bindValue(':limit', $perPage, PDO::PARAM_INT);
$st->bindValue(':offset', $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll() ?: [];

require __DIR__ . '/includes/header.php';
?>
<section class="notices-admin-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="notices-admin-card">
        <div class="notices-admin-toolbar">
            <form method="get" class="notice-search-form">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input name="q" value="<?= panelE($q) ?>" placeholder="Pesquisar">
            </form>
            <button class="notice-add-btn" type="button" id="addNoticeBtn">
                <i class="fa-solid fa-circle-plus"></i>
                Adicionar
            </button>
        </div>

        <div class="notices-admin-meta">
            <div class="notice-pager">
                <?php if ($page > 1): ?>
                    <a href="?<?= panelE(http_build_query(array_merge($_GET, ['page'=>$page-1]))) ?>"><i class="fa-solid fa-angle-left"></i></a>
                <?php endif; ?>
                <?php for ($i = max(1, $page - 2); $i <= min($pages, $page + 2); $i++): ?>
                    <a class="<?= $i === $page ? 'active' : '' ?>" href="?<?= panelE(http_build_query(array_merge($_GET, ['page'=>$i]))) ?>"><?= $i ?></a>
                <?php endfor; ?>
                <?php if ($page < $pages): ?>
                    <a href="?<?= panelE(http_build_query(array_merge($_GET, ['page'=>$page+1]))) ?>"><i class="fa-solid fa-angle-right"></i></a>
                <?php endif; ?>
            </div>
            <span><?= $total > 0 ? ($offset + 1) : 0 ?> até <?= min($total, $offset + $perPage) ?> de <?= $total ?></span>
        </div>

        <div class="notices-table-wrap">
            <table class="notices-table">
                <thead>
                    <tr>
                        <th>TÍTULO</th>
                        <th>ORDEM</th>
                        <th>VISÍVEL DE</th>
                        <th>VISÍVEL ATÉ</th>
                        <th>LOCAL DE EXIBIÇÃO</th>
                        <th>AÇÕES</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$rows): ?>
                        <tr><td colspan="6"><div class="notices-empty admin-empty"><strong>Nenhum aviso encontrado</strong><span>Crie o primeiro aviso ou ajuste a pesquisa.</span></div></td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><button class="notice-title-link" type="button" data-edit-notice="<?= (int)$row['id'] ?>"><?= panelE((string)$row['title']) ?></button></td>
                            <td><?= (int)$row['sort_order'] ?></td>
                            <td><?= panelE(panelNoticeDateDisplay((string)$row['visible_from'])) ?></td>
                            <td><?= panelE(panelNoticeDateDisplay((string)$row['visible_until'])) ?></td>
                            <td><?= panelE(panelNoticePlacementLabel((string)$row['placement'])) ?></td>
                            <td class="notice-actions-cell">
                                <button class="notice-actions-btn" type="button" data-notice-actions="<?= (int)$row['id'] ?>">Ações</button>
                                <div class="notice-actions-menu" data-notice-menu="<?= (int)$row['id'] ?>">
                                    <button type="button" data-edit-notice="<?= (int)$row['id'] ?>"><i class="fa-solid fa-pen"></i> Editar</button>
                                    <button type="button" class="danger" data-delete-notice="<?= (int)$row['id'] ?>"><i class="fa-solid fa-trash"></i> Excluir</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="notices-admin-meta bottom">
            <div class="notice-pager">
                <?php if ($page > 1): ?><a href="?<?= panelE(http_build_query(array_merge($_GET, ['page'=>$page-1]))) ?>"><i class="fa-solid fa-angle-left"></i></a><?php endif; ?>
                <?php for ($i = max(1, $page - 2); $i <= min($pages, $page + 2); $i++): ?><a class="<?= $i === $page ? 'active' : '' ?>" href="?<?= panelE(http_build_query(array_merge($_GET, ['page'=>$i]))) ?>"><?= $i ?></a><?php endfor; ?>
                <?php if ($page < $pages): ?><a href="?<?= panelE(http_build_query(array_merge($_GET, ['page'=>$page+1]))) ?>"><i class="fa-solid fa-angle-right"></i></a><?php endif; ?>
            </div>
            <span><?= $total > 0 ? ($offset + 1) : 0 ?> até <?= min($total, $offset + $perPage) ?> de <?= $total ?></span>
        </div>
    </div>
</section>

<div class="notice-modal" id="noticeModal" aria-hidden="true">
    <div class="notice-dialog">
        <div class="notice-modal-head">
            <strong id="noticeModalTitle">Adicionar</strong>
            <button type="button" data-notice-close><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="noticeForm" class="notice-form">
            <input type="hidden" name="id" id="noticeId" value="0">
            <input type="hidden" name="_csrf" value="<?= panelE($csrf) ?>">

            <label>Título <em>*</em><input name="title" id="noticeTitle" required maxlength="180" placeholder="Obrigatório"></label>

            <label>Descrição <em>*</em></label>
            <div class="notice-editor-shell">
                <div class="notice-editor-toolbar">
                    <select id="noticeBlockFormat" aria-label="Formato do texto">
                        <option value="p">Normal</option>
                        <option value="h2">Título 2</option>
                        <option value="h3">Título 3</option>
                        <option value="blockquote">Citação</option>
                    </select>
                    <button type="button" data-editor-command="bold"><i class="fa-solid fa-bold"></i></button>
                    <button type="button" data-editor-command="italic"><i class="fa-solid fa-italic"></i></button>
                    <button type="button" data-editor-command="underline"><i class="fa-solid fa-underline"></i></button>
                    <button type="button" data-editor-command="strikeThrough"><i class="fa-solid fa-strikethrough"></i></button>
                    <button type="button" data-editor-command="insertUnorderedList"><i class="fa-solid fa-list-ul"></i></button>
                    <button type="button" data-editor-command="insertOrderedList"><i class="fa-solid fa-list-ol"></i></button>
                    <button type="button" data-editor-link><i class="fa-solid fa-link"></i></button>
                    <button type="button" data-editor-command="removeFormat"><i class="fa-solid fa-text-slash"></i></button>
                </div>
                <div id="noticeEditor" class="notice-editor" contenteditable="true" role="textbox" aria-multiline="true"></div>
                <textarea name="body_html" id="noticeBodyHtml" hidden></textarea>
            </div>

            <label>Ordem <em>*</em><input type="number" name="sort_order" id="noticeSortOrder" value="0" required><small>Um número menor faz com que esse aviso seja mostrado no topo. Você pode usar números negativos.</small></label>

            <fieldset class="notice-placement">
                <legend>Local de Exibição</legend>
                <label><input type="radio" name="placement" value="list" checked> Mostrar apenas na lista de avisos</label>
                <label><input type="radio" name="placement" value="panel"> Mostrar apenas no painel</label>
                <label><input type="radio" name="placement" value="both"> Mostrar em ambos os locais</label>
            </fieldset>

            <label>Cor
                <select name="color" id="noticeColor">
                    <option value="blue">Azul</option>
                    <option value="red">Vermelho</option>
                    <option value="green">Verde</option>
                    <option value="yellow">Amarelo</option>
                    <option value="purple">Roxo</option>
                    <option value="gray">Cinza</option>
                </select>
            </label>

            <div class="notice-date-grid">
                <label>Visível de <em>*</em><input type="datetime-local" name="visible_from" id="noticeVisibleFrom" required></label>
                <label>Visível até <em>*</em><input type="datetime-local" name="visible_until" id="noticeVisibleUntil" required></label>
            </div>

            <div class="notice-form-actions">
                <button type="button" class="secondary" data-notice-close>Cancelar</button>
                <button type="submit" class="primary"><i class="fa-solid fa-floppy-disk"></i> Salvar</button>
            </div>
        </form>
    </div>
</div>

<div class="notice-toast-wrap" id="noticeToastWrap" aria-live="polite"></div>
<script>
window.WEBSTREAM_NOTICES_ADMIN = {
    csrf: <?= json_encode($csrf) ?>,
    rows: <?= json_encode(array_map(static function(array $row): array {
        $row['visible_from_input'] = panelNoticeDateInput((string)$row['visible_from']);
        $row['visible_until_input'] = panelNoticeDateInput((string)$row['visible_until']);
        return $row;
    }, $rows), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>
};
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
