<?php
declare(strict_types=1);
$pageTitle = 'Novidades do WebStream';
$activeMenu = 'ws_news';
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/ws_upgrade.php';
require_once __DIR__.'/includes/ws_v17.php';
wsV17Schema();
$authUser = panelRequireLogin();
$noticias = wsUpgradeNews(50);
require __DIR__.'/includes/header.php';
?>
<style id="ws20-news-css-embutido">
<?php
$ws20NewsStyle = __DIR__ . '/assets/css/ws-news-v19.css';
if (is_readable($ws20NewsStyle)) {
    readfile($ws20NewsStyle);
}
?>
</style>
<section class="ws-news-page ws19-news-page" aria-labelledby="ws-news-title">
  <header class="ws-news-heading ws19-news-heading">
    <div class="ws19-news-title-group"><span class="ws-eyebrow">CENTRAL DE COMUNICADOS</span><h1 id="ws-news-title">Novidades do WebStream</h1><p>Acompanhe melhorias, avisos e atualizações oficiais publicadas pela administração.</p></div>
    <div class="ws19-news-hero-icon" aria-hidden="true">✦</div>
  </header>
  <div class="ws19-news-list-intro"><h2>Comunicados recentes</h2><span><?= count($noticias) ?> <?= count($noticias)===1?'publicação':'publicações' ?></span></div>
  <?php if (!$noticias): ?>
  <div class="ws-news-item ws19-news-empty" role="status"><span class="ws19-news-empty-icon" aria-hidden="true">◌</span><h2>Nenhum comunicado por enquanto</h2><p>Quando a equipe WebStream publicar uma novidade, ela aparecerá aqui.</p></div>
  <?php endif; ?>
  <div class="ws19-news-feed">
  <?php foreach ($noticias as $noticia): ?>
  <article class="ws-news-item ws19-news-entry" id="novidade-<?= (int)$noticia['id'] ?>">
    <div class="ws19-news-entry-side"><span class="ws19-news-marker" aria-hidden="true">✦</span><time datetime="<?=panelE(date(DATE_ATOM,(int)$noticia['published_at']))?>"><?=panelE(date('d/m/Y',(int)$noticia['published_at']))?></time></div>
    <div class="ws19-news-entry-main"><span class="ws19-news-entry-label">COMUNICADO OFICIAL</span><h2><?= panelE((string)$noticia['title']) ?></h2><p><?= nl2br(panelE((string)$noticia['body'])) ?></p>
    <?php $attachment=panelDb()->prepare('SELECT name FROM ws17_files WHERE news_id=?');$attachment->execute([$noticia['id']]);if($filename=$attachment->fetchColumn()): ?>
       <a class="ws19-news-download" href="/comunicado-arquivo.php?id=<?=(int)$noticia['id']?>" download>↓ Baixar anexo: <?=panelE((string)$filename)?></a>
    <?php endif; ?>
    </div>
  </article>
  <?php endforeach; ?>
  </div>
</section>
<?php require __DIR__.'/includes/footer.php'; ?>
