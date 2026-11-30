<?php
declare(strict_types=1);
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/white_label.php';
panelStartSession();
panelRequireLogin();
$pageTitle='White Label';
$activeMenu='white_label';
require __DIR__.'/includes/header.php';
?>
<section class="settings-page">
<div class="settings-card" style="padding:24px">
<h1>White Label Master</h1>
<p>Gerencie todos os painéis criados sem duplicar o código principal.</p>
<div class="settings-info">Arquitetura preparada: um único núcleo, identidades visuais separadas e dados isolados por tenant.</div>
<a class="btn-primary" href="white-label-criar.php">Criar novo painel</a>
</div>
</section>
<?php require __DIR__.'/includes/footer.php';?>
