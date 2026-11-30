<?php
declare(strict_types=1);
$pageTitle = 'Configurações de Estilo';
$activeMenu = 'estilo';
$pageStyles = ['assets/css/settings.css?v=20260831-r30','assets/css/style-settings.css?v=20261114-r9'];
$pageScripts = ['assets/js/settings.js?v=20260831-r31','assets/js/style-settings.js?v=20260831-r30'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/settings.php';
panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) { http_response_code(403); exit('Somente o Super Admin pode alterar a identidade visual do painel.'); }
$cfg = panelSettingsByPrefix('style');
$darkLogo = panelBrandLogoUrl('dark');
$lightLogo = panelBrandLogoUrl('light');
require __DIR__ . '/includes/header.php';
?>
<section class="settings-page style-settings-page" data-settings-page>
  <div class="settings-card" style="margin-bottom:18px;background:#112e52;color:#fff;border:1px solid #416187;border-radius:14px;padding:19px;display:flex;gap:16px;flex-wrap:wrap;justify-content:space-between;align-items:center">
    <div><strong style="display:block;font-size:18px;margin-bottom:6px">Personalização da tela de login</strong><span>Altere os textos, o foguete e o fundo do login deste painel.</span></div>
    <a href="aparencia-login.php" style="display:inline-block;background:#efbd32;color:#142b4e;border-radius:9px;padding:11px 17px;font-weight:800;text-decoration:none">Configurar tela de login</a>
  </div>
  <form class="settings-card" data-settings-form action="configuracoes_api.php" method="post" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>">
    <input type="hidden" name="action" value="save_style">

    <div class="settings-row">
      <label>Exibir logo e nome do painel</label>
      <div class="settings-control toggle-line">
        <select name="show_branding"><option value="1" <?=$cfg['show_branding']==='1'?'selected':''?>>Sim</option><option value="0" <?=$cfg['show_branding']!=='1'?'selected':''?>>Não</option></select>
        <small>A mesma identidade é aplicada no login e no menu deste painel.</small>
      </div>
    </div>

    <div class="style-upload-note"><i class="fa-solid fa-circle-info"></i><div><strong>Arquivos permitidos:</strong> PNG, JPG, JPEG, WEBP, GIF e SVG. Para melhor resultado, use PNG/SVG transparente em formato horizontal ou quadrado.</div></div>

    <div class="settings-row style-logo-row">
      <label>Logo — Dark</label>
      <div class="settings-control">
        <div class="logo-preview dark" data-logo-preview="dark"><img src="<?=panelE($darkLogo)?>" alt="Logo Dark"></div>
        <input type="file" name="logo_dark" accept=".png,.jpg,.jpeg,.webp,.gif,.svg,image/*" data-logo-input="dark">
        <label class="inline-check"><input type="checkbox" name="reset_logo_dark" value="1"> Restaurar logo padrão</label>
      </div>
    </div>

    <div class="settings-row">
      <label>Fundo do Layout de Autenticação — Dark</label>
      <div class="settings-control color-control"><input type="color" name="auth_bg_dark_picker" value="<?=panelE(strtolower((string)$cfg['auth_bg_dark']))?>" data-color-picker="auth_bg_dark"><input type="text" name="auth_bg_dark" value="<?=panelE((string)$cfg['auth_bg_dark'])?>" data-color-text="auth_bg_dark" maxlength="7"></div>
    </div>

    <div class="settings-row style-logo-row">
      <label>Logo — Light</label>
      <div class="settings-control">
        <div class="logo-preview light" data-logo-preview="light"><img src="<?=panelE($lightLogo)?>" alt="Logo Light"></div>
        <input type="file" name="logo_light" accept=".png,.jpg,.jpeg,.webp,.gif,.svg,image/*" data-logo-input="light">
        <label class="inline-check"><input type="checkbox" name="reset_logo_light" value="1"> Restaurar logo padrão</label>
      </div>
    </div>

    <div class="settings-row">
      <label>Fundo do Layout de Autenticação — Light</label>
      <div class="settings-control color-control"><input type="color" name="auth_bg_light_picker" value="<?=panelE(strtolower((string)$cfg['auth_bg_light']))?>" data-color-picker="auth_bg_light"><input type="text" name="auth_bg_light" value="<?=panelE((string)$cfg['auth_bg_light'])?>" data-color-text="auth_bg_light" maxlength="7"></div>
    </div>

    <div class="settings-row">
      <label>Estilo da Barra Lateral no Tema Claro</label>
      <div class="settings-control"><select name="light_sidebar"><option value="light" <?=$cfg['light_sidebar']==='light'?'selected':''?>>Barra Lateral Clara</option><option value="dark" <?=$cfg['light_sidebar']!=='light'?'selected':''?>>Barra Lateral Escura</option></select></div>
    </div>

    <div class="settings-actions"><button type="reset" class="btn-secondary">Descartar</button><button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Salvar</button></div>
  </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
