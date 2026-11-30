<?php
declare(strict_types=1);
$pageTitle = 'Configurações de Manutenção';
$activeMenu = 'manutencao';
$pageStyles = ['assets/css/settings.css?v=20260831-r30'];
$pageScripts = ['assets/js/settings.js?v=20260831-r31'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/settings.php';
panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) { http_response_code(403); exit('Somente o Super Admin pode alterar o modo de manutenção.'); }
$cfg = panelSettingsByPrefix('maintenance');
require __DIR__ . '/includes/header.php';
?>
<section class="settings-page" data-settings-page>
  <form class="settings-card" data-settings-form action="configuracoes_api.php" method="post">
    <input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>">
    <input type="hidden" name="action" value="save_maintenance">

    <div class="settings-row" data-settings-keywords="modo manutenção ligado desligado">
      <label>Modo Manutenção</label>
      <div class="settings-control"><select name="enabled"><option value="0" <?=$cfg['enabled']!=='1'?'selected':''?>>Desligado — todos podem fazer login</option><option value="1" <?=$cfg['enabled']==='1'?'selected':''?>>Ligado — somente o Super Admin entra</option></select><div class="settings-warning">Quando ligado, revendas de todos os níveis e árvores perdem o acesso imediatamente. O Super Admin continua entrando normalmente.</div></div>
    </div>

    <div class="settings-row" data-settings-keywords="mensagem login manutenção">
      <label>Mensagem a ser exibida quando tentarem fazer login</label>
      <div class="settings-control"><textarea name="message" rows="4" maxlength="1000" placeholder="Aguarde a atualização."><?=panelE((string)$cfg['message'])?></textarea></div>
    </div>

    <div class="settings-actions"><button type="reset" class="btn-secondary">Descartar</button><button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Salvar</button></div>
  </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
