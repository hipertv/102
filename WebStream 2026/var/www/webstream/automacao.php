<?php
declare(strict_types=1);
$pageTitle='Automação de Campanhas';$activeMenu='ws_automacao';
$pageStyles=['assets/css/ws-content-r6.css'];$pageScripts=['assets/js/ws-content-r6.js'];
require_once __DIR__.'/includes/ws_content_r6.php';
panelStartSession();$authUser=panelRequireLogin();
if(!panelIsSuperAdmin($authUser)){http_response_code(403);exit('Acesso disponível ao proprietário do painel.');}
$actor=wsR6Actor($authUser);$profile=wsR6Profile($actor);$dest=wsR6Destinations($actor);
$channel=(string)($_GET['canal']??'whatsapp');if(!in_array($channel,['whatsapp','telegram'],true))$channel='whatsapp';
// R11: embed somente do painel principal até publicação da funcionalidade.
$ws11Embed=(string)($_GET['embed']??'')==='1';
if($ws11Embed){
    require_once __DIR__.'/includes/ws7_rollout.php';
    require_once __DIR__.'/includes/ws_release.php';
    ws7RequireRelease('ws11-automation-ui',$authUser);
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
}

$camp=$profile['campaign'][$channel]??[];$csrf=panelCsrfToken();
if ($ws11Embed && !function_exists('panelE')) {
    function panelE(string $value): string {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}
if($ws11Embed): ?>
<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Campanhas WhatsApp — WebStream</title>
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-content-r6.css'))?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>html,body{margin:0;padding:0;background:#f6f9fe;color:#122948;font-family:Inter,system-ui,sans-serif;min-height:100%}body{padding:16px;box-sizing:border-box}.ws6-root{max-width:none!important;width:100%!important;margin:0!important} .ws6-hero{margin-top:0!important} @media(max-width:600px){body{padding:8px}}</style>
<link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head><body data-ws11-embed="1" data-ws11-auto-groups="<?= $channel==='whatsapp'?'1':'0' ?>">
<?php else: require __DIR__.'/includes/header.php'; endif; ?>
<section class="ws6-root" id="ws6Root" data-csrf="<?=panelE($csrf)?>">
  <header class="ws6-hero"><div class="ws6-hero-title"><span class="ws6-hero-mark"><i class="fa-brands fa-<?= $channel==='whatsapp'?'whatsapp':'telegram' ?>"></i></span><div><h1>Campanhas <?= $channel==='whatsapp'?'WhatsApp':'Telegram' ?></h1><p>Crie e organize campanhas para seus grupos e canais autorizados.</p></div></div><div class="ws6-hero-actions"><span class="ws6-pill"><span class="ws6-dot"></span> Configuração individual</span><a class="ws6-outline" href="whatsapp.php"><i class="fa-solid fa-gear"></i> Conexão</a></div></header>
  <nav class="ws6-channel-nav"><a href="automacao.php?canal=whatsapp" class="<?= $channel==='whatsapp'?'active':'' ?>"><i class="fa-brands fa-whatsapp"></i> Automação WhatsApp</a><a href="automacao.php?canal=telegram" class="<?= $channel==='telegram'?'active':'' ?>"><i class="fa-brands fa-telegram"></i> Automação Telegram</a><a href="dashboard.php#ws6Gerador"><i class="fa-solid fa-photo-film"></i> Gerador de Conteúdos</a></nav>
  <div class="ws6-layout"><section class="ws6-panel ws6-targets"><div class="ws6-panel-title"><span class="ws6-round"><i class="fa-solid fa-users"></i></span><div><h2>Selecionar Destinos</h2><p>Escolha os grupos e canais que receberão a campanha.</p></div></div>
  <div class="ws6-tabs"><button class="active" type="button">Grupos</button><button type="button" disabled title="Em preparação: canais vinculados">Canais</button><span id="ws6SelectedCount" class="ws6-count">0 selecionados</span></div>
  <input id="ws6GroupFilter" class="ws6-search" placeholder="Buscar grupo ou canal..." autocomplete="off" aria-label="Buscar grupo">
  <div id="ws6Groups" class="ws6-group-list">
    <?php if($channel==='telegram'):?><div class="ws6-empty">Vincule um bot aos grupos do Telegram e valide a autorização de envio antes de ativar campanhas. Apenas informar @usuário ou telefone não autoriza mensagens.</div>
    <?php else:?><div class="ws6-empty">Os grupos da sua conexão serão carregados automaticamente. Você pode atualizar manualmente quando quiser.</div><?php endif;?>
  </div>
  <footer class="ws6-target-footer"><button type="button" id="ws6FetchGroups" class="ws6-outline" <?= $channel!=='whatsapp'?'disabled':'' ?>><i class="fa-solid fa-rotate"></i> Buscar grupos</button><button type="button" id="ws6SaveGroups" class="ws6-outline" <?= $channel!=='whatsapp'?'disabled':'' ?>>Salvar seleção</button></footer>
  </section>
  <section class="ws6-panel ws6-composer"><div class="ws6-panel-title"><span class="ws6-round"><i class="fa-solid fa-pen-to-square"></i></span><div><h2>Criar Campanha</h2><p>Prepare seu conteúdo e visualize antes de enviar.</p></div><label class="ws6-switch" title="Marca a campanha como habilitada nas configurações; não ativa disparos sem publicação do agendador"><input id="ws6CampaignEnabled" type="checkbox" <?= !empty($camp['enabled'])?'checked':'' ?>><span></span> Campanha habilitada</label></div>
  <div class="ws6-compose-grid"><form id="ws6CampaignForm" class="ws6-compose-form"><input type="hidden" name="_csrf" value="<?=panelE($csrf)?>"><input type="hidden" name="action" value="save_campaign"><input type="hidden" name="channel" value="<?=panelE($channel)?>">
   <label><strong>Mensagem (texto)</strong><textarea name="message" id="ws6Message" rows="5" maxlength="2500" placeholder="Escreva sua campanha..."><?=panelE((string)($camp['message']??''))?></textarea></label>
   <label><strong><i class="fa-solid fa-link"></i> Link (opcional)</strong><input id="ws6Link" name="link" type="url" placeholder="https://seu-painel.com.br" value="<?=panelE((string)($camp['link']??''))?>"></label>
   <div class="ws6-media-options"><strong>Mídia e banners</strong><div class="ws6-media-duo"><a href="dashboard.php#ws6Gerador"><i class="fa-solid fa-image"></i> Configurar imagem</a><a href="dashboard.php#ws6Gerador"><i class="fa-solid fa-video"></i> Configurar conteúdo</a></div><small>Envie seus banners PNG/JPG pelo Gerador de Conteúdos. Vídeos e mapeamento Canva exigem a próxima integração.</small></div>
   <div class="ws6-frequency"><strong><i class="fa-regular fa-clock"></i> Frequência de envio</strong><div class="ws6-frequency-row">
   <?php foreach([1=>'1 hora',2=>'2 horas',3=>'3 horas',24=>'24 horas'] as $n=>$label):?><label><input type="radio" name="hours" value="<?=$n?>" <?= (int)($camp['hours']??24)===$n?'checked':'' ?>><span><?=$label?></span></label><?php endforeach;?></div></div>
   <input type="hidden" name="enabled" id="ws6EnabledHidden" value="<?=!empty($camp['enabled'])?'1':'0'?>">
   <div class="ws6-compose-actions"><button class="ws6-primary" type="submit"><i class="fa-regular fa-floppy-disk"></i> Salvar Campanha</button><button type="button" class="ws6-send" disabled title="Disparos externos não ativados nesta etapa"><i class="fa-solid fa-paper-plane"></i> Enviar Agora (após configuração)</button></div>
   <p class="ws6-inline-note" id="ws6Feedback" role="status">Nenhum envio será iniciado automaticamente ao salvar.</p>
  </form><div class="ws6-preview"><h3><i class="fa-brands fa-<?= $channel==='whatsapp'?'whatsapp':'telegram' ?>"></i> Pré-visualização</h3><div class="ws6-preview-bg"><div class="ws6-chat-card"><div class="ws6-chat-image"><i class="fa-solid fa-photo-film"></i><strong>SEU BANNER AQUI</strong><span>Imagem configurada no Gerador</span></div><p id="ws6PreviewText"></p><a id="ws6PreviewLink" href="#" aria-disabled="true"></a><small>Prévia • Não enviada</small></div></div></div></div>
  <div class="ws6-notice"><i class="fa-solid fa-circle-info"></i> Os envios automáticos e por Telegram não serão disparados até a validação do bot, consentimento dos destinatários, templates e agendador. Seus rascunhos ficarão salvos sem afetar as automações existentes do WebStream.</div></section></div>
</section>
<?php if($ws11Embed): ?>
<script src="<?=panelE(wsAssetVersion('assets/js/ws-content-r6.js'))?>"></script>
<script>
// Mantém as abas no pop-up, sem carregar o menu completo do painel.
if(document.body.dataset.ws11Embed === '1') {
  document.querySelectorAll('.ws6-channel-nav a, .ws6-media-duo a').forEach(link => {
    link.addEventListener('click',event=>{
      const url=new URL(link.getAttribute('href'), location.href);
      let target;
      if(url.pathname.endsWith('/automacao.php')) {
        target=url.searchParams.get('canal')==='telegram'?'telegram':'whatsapp';
      }else if(url.hash==='#ws6Gerador'){
        target='generator';
      }else {return;}
      event.preventDefault();
      window.parent.postMessage({ws11EmbedNavigation:true,target},location.origin);
    });
  });
}
</script>
</body></html>
<?php else: require __DIR__.'/includes/footer.php'; endif; ?>
