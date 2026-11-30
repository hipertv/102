<?php
declare(strict_types=1);
$pageTitle = 'Configurações Gerais';
$activeMenu = 'geral';
$pageStyles = ['assets/css/settings.css?v=20260831-r29'];
$pageScripts = ['assets/js/settings.js?v=20260831-r31'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/settings.php';
panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) { http_response_code(403); exit('Somente o Super Admin pode alterar as configurações globais.'); }
$cfg = panelSettingsByPrefix('general');
$cfg['name'] = panelBrandName();
require __DIR__ . '/includes/header.php';
?>
<section class="settings-page" data-settings-page>
  <form class="settings-card" data-settings-form action="configuracoes_api.php" method="post">
    <input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>">
    <input type="hidden" name="action" value="save_general">
    <input type="hidden" name="login_popup_html" id="loginPopupHtml" value="<?=panelE((string)$cfg['login_popup_html'])?>">

    <div class="settings-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" placeholder="Pesquisar" data-settings-search></div>

    <div class="settings-row" data-settings-keywords="nome painel identidade">
      <label>Nome</label>
      <div class="settings-control"><input type="text" name="name" maxlength="80" value="<?=panelE((string)$cfg['name'])?>" placeholder="Nome do painel"></div>
    </div>

    <div class="settings-row" data-settings-keywords="telegram contato">
      <label>Telegram</label>
      <div class="settings-control"><input type="url" name="telegram_url" value="<?=panelE((string)$cfg['telegram_url'])?>" placeholder="Opcional"><div class="settings-info">Use uma URL completa, por exemplo https://t.me/seucanal. Quando preenchida, aparece como atalho na barra superior.</div></div>
    </div>

    <div class="settings-row" data-settings-keywords="whatsapp contato">
      <label>WhatsApp</label>
      <div class="settings-control"><input type="url" name="whatsapp_url" value="<?=panelE((string)$cfg['whatsapp_url'])?>" placeholder="Opcional"><div class="settings-info">Use uma URL completa como https://wa.me/5511999999999. Quando preenchida, aparece como atalho na barra superior.</div></div>
    </div>

    <div class="settings-row" data-settings-keywords="tickets suporte">
      <label>Ativar Tickets de Suporte</label>
      <div class="settings-control"><select name="tickets_enabled"><option value="1" <?=$cfg['tickets_enabled']==='1'?'selected':''?>>Sim</option><option value="0" <?=$cfg['tickets_enabled']!=='1'?'selected':''?>>Não</option></select></div>
    </div>

    <div class="settings-row" data-settings-keywords="moeda currency">
      <label>Moeda</label>
      <div class="settings-control"><select name="currency"><option value="BRL" <?=$cfg['currency']==='BRL'?'selected':''?>>BRL — Real Brasileiro</option><option value="USD" <?=$cfg['currency']==='USD'?'selected':''?>>USD — Dólar</option><option value="EUR" <?=$cfg['currency']==='EUR'?'selected':''?>>EUR — Euro</option></select></div>
    </div>

    <div class="settings-row" data-settings-keywords="idioma linguagem">
      <label>Idioma</label>
      <div class="settings-control"><select name="language"><option value="pt-BR" <?=$cfg['language']==='pt-BR'?'selected':''?>>pt-BR — Português</option><option value="en-US" <?=$cfg['language']==='en-US'?'selected':''?>>en-US — English</option><option value="es-ES" <?=$cfg['language']==='es-ES'?'selected':''?>>es-ES — Español</option></select></div>
    </div>

    <div class="settings-row" data-settings-keywords="fuso horario timezone">
      <label>Fuso Horário</label>
      <div class="settings-control"><select name="timezone">
        <?php foreach (['America/Sao_Paulo','America/Manaus','America/Fortaleza','America/Recife','America/Bahia','America/Cuiaba','America/Porto_Velho','UTC'] as $tz): ?>
        <option value="<?=panelE($tz)?>" <?=$cfg['timezone']===$tz?'selected':''?>><?=panelE($tz)?></option>
        <?php endforeach; ?>
      </select></div>
    </div>

    <div class="settings-row" data-settings-keywords="popup login aviso revenda">
      <label>Mostrar um pop-up quando o revenda logar</label>
      <div class="settings-control"><select name="login_popup_enabled"><option value="1" <?=$cfg['login_popup_enabled']==='1'?'selected':''?>>Sim</option><option value="0" <?=$cfg['login_popup_enabled']!=='1'?'selected':''?>>Não</option></select><div class="settings-info">Quando ativado, o texto abaixo aparece no Dashboard para revendas de todos os níveis e de todas as árvores, uma vez a cada novo login.</div></div>
    </div>

    <div class="settings-row rich-row" data-settings-keywords="texto popup mensagem login">
      <label>Texto para mostrar no pop-up quando o revenda logar</label>
      <div class="settings-control">
        <div class="rich-editor-shell">
          <div class="rich-toolbar">
            <button type="button" data-rich-command="bold" title="Negrito"><b>B</b></button>
            <button type="button" data-rich-command="italic" title="Itálico"><i>I</i></button>
            <button type="button" data-rich-command="underline" title="Sublinhado"><u>U</u></button>
            <button type="button" data-rich-command="strikeThrough" title="Riscado"><s>S</s></button>
            <button type="button" data-rich-command="insertUnorderedList" title="Lista"><i class="fa-solid fa-list-ul"></i></button>
            <button type="button" data-rich-command="insertOrderedList" title="Lista numerada"><i class="fa-solid fa-list-ol"></i></button>
            <button type="button" data-rich-link title="Link"><i class="fa-solid fa-link"></i></button>
          </div>
          <div class="rich-editor" contenteditable="true" data-rich-editor data-target="loginPopupHtml"><?= (string)$cfg['login_popup_html'] ?></div>
        </div>
        <div class="settings-info">O botão Fechar remove o aviso da tela. Ele volta somente quando a revenda fizer um novo login.</div>
      </div>
    </div>

    <div class="settings-actions"><button type="reset" class="btn-secondary">Descartar</button><button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Salvar</button></div>
  </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
