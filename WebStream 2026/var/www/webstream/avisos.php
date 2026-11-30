<?php
declare(strict_types=1);

$pageTitle = 'Avisos';
$activeMenu = 'avisos_cloud';
$pageStyles = ['assets/css/notices.css?v=20260831-r20'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/notices.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser) && !panelUserCan('notice.view', $authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para visualizar Avisos.');
}

$notices = panelNoticeActiveRows('list', 100);

require __DIR__ . '/includes/header.php';
?>
<section class="notices-feed-page">
    <?php if (panelIsSuperAdmin($authUser)): ?>
        <a class="notice-admin-shortcut" href="avisos-sistema.php">
            <i class="fa-solid fa-circle-info"></i>
            Clique aqui para adicionar ou gerenciar um aviso.
        </a>
    <?php endif; ?>

    <?php if (!$notices): ?>
        <div class="notices-empty">
            <i class="fa-regular fa-flag"></i>
            <strong>Nenhum aviso disponível</strong>
            <span>Os avisos publicados aparecerão aqui durante o período configurado.</span>
        </div>
    <?php else: ?>
        <div class="notice-timeline">
            <?php foreach ($notices as $notice): ?>
                <article class="notice-feed-item notice-color-<?= panelE((string)$notice['color']) ?>">
                    <div class="notice-timeline-marker">
                        <i class="fa-regular fa-flag"></i>
                    </div>
                    <div class="notice-feed-card">
                        <h2><?= panelE((string)$notice['title']) ?></h2>
                        <div class="notice-rich-content"><?= (string)$notice['body_html'] ?></div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
