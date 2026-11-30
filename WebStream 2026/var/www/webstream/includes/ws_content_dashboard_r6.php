<?php
/** WebStream R6.1 — cartão compacto no espaço livre da coluna direita. */
require_once __DIR__.'/ws_content_r6.php';
require_once __DIR__.'/ws7_rollout.php';
ws7RequireRelease('ws11-automation-ui',$authUser);
$ws6Owner=panelIsSuperAdmin($authUser);
$ws6Actor=$ws6Owner?wsR6Actor($authUser):null;
$ws6Profile=$ws6Actor?wsR6Profile($ws6Actor):['settings'=>[]];
$ws6Logo= function_exists('panelBrandLogoUrl') ? panelBrandLogoUrl('dark') : 'assets/img/ws-brand-default-r6.png';
$ws6Arts=[
 'jogos'=>'assets/img/ws6-banner-jogos.webp',
 'tabela'=>'assets/img/ws6-banner-tabela.webp',
 'placar'=>'assets/img/ws6-banner-placar.webp',
 'ufc'=>'assets/img/ws6-banner-ufc.webp',
 'filmes_series'=>'assets/img/ws12-banner-filmes-series.svg'
];
?>
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-content-r6.css'))?>">

<style id="ws6-r9-layout">
/* R9: scoped layout. Never resize or overlap sibling dashboard widgets. */
#ws6Gerador.ws6-generator-compact {
  display:block!important; inline-size:100%!important; max-inline-size:100%!important;
  min-inline-size:0!important; padding:14px!important; margin:14px 0 0!important;
  box-sizing:border-box!important; overflow:visible!important;
}
#ws6Gerador.ws6-generator-compact .ws6-generator-title{margin:0 0 14px!important;}
#ws6Gerador.ws6-generator-compact .ws6-generator-title h2{
  font-size:clamp(17px,1.6vw,21px)!important;line-height:1.3!important;
}
#ws6Gerador.ws6-generator-compact .ws6-card-grid {
  display:flex!important;flex-direction:column!important;gap:12px!important;
  grid-template-columns:none!important;min-width:0!important;width:100%!important;
}
#ws6Gerador.ws6-generator-compact .ws6-sport-card {
  display:grid!important;grid-template-columns:minmax(0,47%) minmax(0,1fr)!important;
  align-items:center!important;gap:13px!important;padding:10px!important;
  width:100%!important;max-width:100%!important;min-width:0!important;
  min-height:116px!important;margin:0!important;overflow:hidden!important;
  border-radius:16px!important;box-sizing:border-box!important;
}
#ws6Gerador.ws6-generator-compact img.ws6-sport-art {
  display:block!important;position:static!important;width:100%!important;max-width:100%!important;
  height:auto!important;max-height:none!important;aspect-ratio:16/9!important;
  object-fit:contain!important;object-position:center!important;
  background:#071a33!important;border-radius:10px!important;margin:0!important;
}
#ws6Gerador.ws6-generator-compact .ws6-sport-info {
  display:flex!important;position:static!important;flex-direction:column!important;
  justify-content:center!important;align-items:flex-start!important;
  min-width:0!important;max-width:100%!important;gap:13px!important;
  padding:0!important;margin:0!important;transform:none!important;
}
#ws6Gerador.ws6-generator-compact .ws6-sport-info h3{
  font-size:clamp(13px,1.15vw,16px)!important;line-height:1.3!important;
  font-weight:800!important;white-space:normal!important;overflow-wrap:break-word!important;
  margin:0!important;padding:0!important;color:#071a33!important;
}
#ws6Gerador.ws6-generator-compact .ws6-primary-toggle {
  display:inline-flex!important;position:static!important;align-items:center!important;
  gap:7px!important;width:auto!important;max-width:100%!important;
  margin:0!important;padding:0!important;font-size:13px!important;white-space:normal!important;
}
#ws6Gerador.ws6-generator-compact .ws6-primary-toggle span{flex-shrink:0!important;}
#ws6Gerador.ws6-generator-compact .ws6-primary-toggle b{font-size:13px!important;}
#ws6Gerador.ws6-generator-compact .ws6-note-r9{
  margin:13px 0 0;font-size:11px;color:#486485;line-height:1.4;
}
@media(max-width:480px){
 #ws6Gerador.ws6-generator-compact{padding:10px!important;}
 #ws6Gerador.ws6-generator-compact .ws6-sport-card{gap:9px!important;padding:8px!important;min-height:91px!important;}
 #ws6Gerador.ws6-generator-compact .ws6-primary-toggle b{font-size:12px!important;}
}

/* R10: fixed aspect ratio for all four previews; fits without cropping text. */
#ws6Gerador.ws6-generator-compact{padding:18px!important}
#ws6Gerador.ws6-generator-compact .ws6-card-grid{gap:13px!important}
#ws6Gerador.ws6-generator-compact .ws6-sport-card{grid-template-columns:minmax(0,48%) minmax(0,1fr)!important;min-height:123px!important;padding:11px!important;gap:13px!important}
#ws6Gerador.ws6-generator-compact img.ws6-sport-art{display:block!important;width:100%!important;aspect-ratio:16/9!important;height:auto!important;object-fit:contain!important;object-position:center center!important;border-radius:9px!important;background:#071a33!important}
#ws6Gerador.ws6-generator-compact .ws6-sport-info{gap:12px!important}
#ws6Gerador.ws6-generator-compact .ws6-sport-info h3{margin:0!important}
#ws6Gerador.ws6-generator-compact .ws6-primary-toggle{cursor:pointer!important}
#ws6WaModal{border:0;border-radius:18px;padding:0;max-width:min(1180px,96vw);width:96vw;height:92vh;max-height:92vh;box-shadow:0 20px 65px #06172b75;background:#f7faff;color:#102b50;overflow:hidden}
#ws6WaModal::backdrop{background:rgba(6,20,39,.70)}
#ws6WaModal .ws10-wa-shell{display:flex;flex-direction:column;height:100%;min-height:0}
#ws6WaModal .ws10-wa-head{padding:13px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;background:#071a33;color:#fff;flex-wrap:wrap}
#ws6WaModal .ws10-wa-head strong{font-size:17px}
#ws6WaModal .ws10-wa-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
#ws6WaModal .ws10-wa-actions a,#ws6WaModal .ws10-wa-actions button{border:1px solid #aec8e8;border-radius:9px;padding:8px 11px;background:#fff;color:#071a33;font-weight:700;font-size:12px;text-decoration:none;cursor:pointer}
#ws6WaModal iframe{display:block;min-height:0;flex:1;width:100%;border:0;background:#fff}
#ws6Gerador.ws6-generator-compact .ws10-wa-art{display:flex!important;align-items:center;justify-content:center;background:linear-gradient(145deg,#053a3a,#0d8054)!important;aspect-ratio:16/9!important;border-radius:9px!important;color:#fff!important;font-size:clamp(36px,4.2vw,60px)!important;min-width:0!important}
@media(max-width:520px){#ws6Gerador.ws6-generator-compact{padding:11px!important}#ws6Gerador.ws6-generator-compact .ws6-sport-card{gap:9px!important;padding:8px!important;min-height:92px!important}#ws6WaModal{width:100vw;max-width:100vw;height:100dvh;max-height:100dvh;border-radius:0}}

/* R11.2: banner fill, restricted to the four sports cards (not WA or other panels).
   Original artwork is ~606x222; contain + forced 16:9 leaves vertical bands.
   fill keeps all words/content visible, while stretching art to the available slot. */
#ws6Gerador.ws6-generator-compact .ws6-sport-card{
  min-height:120px!important;
  align-items:stretch!important;
}
#ws6Gerador.ws6-generator-compact img.ws6-sport-art{
  display:block!important;
  width:100%!important;
  min-width:0!important;
  height:100px!important;
  min-height:100px!important;
  max-height:100px!important;
  aspect-ratio:auto!important;
  object-fit:fill!important;
  border-radius:9px!important;
  margin:0!important;
  align-self:center!important;
}
@media(max-width:480px){
 #ws6Gerador.ws6-generator-compact .ws6-sport-card{
   min-height:100px!important;
   padding:8px!important;
 }
 #ws6Gerador.ws6-generator-compact img.ws6-sport-art{
   height:84px!important;min-height:84px!important;max-height:84px!important;
 }
}
</style>


<style id="ws11-separated-whatsapp">
#ws11Automacoes.ws6-generator-compact{width:100%;max-width:100%;min-width:0;box-sizing:border-box;padding:16px;margin:14px 0 0;overflow:hidden}
#ws11Automacoes .ws6-generator-title{margin:0 0 12px}
#ws11Automacoes .ws6-generator-title h2{font-size:clamp(17px,1.6vw,21px);line-height:1.3;color:#071a33}
#ws11Automacoes .ws6-card-grid{display:flex!important;flex-direction:column!important;gap:0!important;width:100%;min-width:0}
#ws11Automacoes .ws6-sport-card{display:grid!important;grid-template-columns:minmax(0,48%) minmax(0,1fr)!important;align-items:center!important;gap:13px!important;min-height:123px!important;width:100%;max-width:100%;min-width:0;margin:0!important;padding:11px!important;overflow:hidden!important;border-radius:16px;box-sizing:border-box}
#ws11Automacoes .ws10-wa-art{display:flex;align-items:center;justify-content:center;background:linear-gradient(145deg,#053a3a,#0d8054);aspect-ratio:16/9;border-radius:9px;color:white;font-size:clamp(36px,4.2vw,60px);min-width:0}
#ws11Automacoes .ws6-sport-info{display:flex!important;flex-direction:column!important;align-items:flex-start!important;justify-content:center!important;gap:12px!important;min-width:0!important}
#ws11Automacoes .ws6-sport-info h3{font-size:clamp(13px,1.15vw,16px)!important;line-height:1.3!important;color:#071a33!important;margin:0!important;overflow-wrap:anywhere}
#ws11Automacoes .ws6-primary-toggle{display:inline-flex!important;align-items:center!important;gap:7px!important;margin:0!important;max-width:100%!important;cursor:pointer!important}
#ws11Automacoes .ws6-primary-toggle span{flex-shrink:0!important}
@media(max-width:480px){#ws11Automacoes.ws6-generator-compact{padding:11px}#ws11Automacoes .ws6-sport-card{gap:9px!important;min-height:92px!important;padding:8px!important}}
#ws6WaModal iframe[hidden]{display:none!important}
#ws6WaModal .ws11-frame-status{padding:15px;color:#284a70;background:#f0f6ff;font-size:13px}
#ws6WaModal .ws11-frame-status[hidden]{display:none}
</style>
<section class="ws6-generator ws6-generator-compact ws11-automation-section" id="ws11Automacoes" aria-label="Automação WhatsApp">
  <div class="ws6-generator-title"><h2><i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Automação WhatsApp</h2></div>
  <div class="ws6-card-grid">
    <article class="ws6-sport-card" aria-label="Automação WhatsApp">
      <div class="ws10-wa-art" aria-hidden="true"><i class="fa-brands fa-whatsapp"></i></div>
      <div class="ws6-sport-info">
        <h3>Automação WhatsApp</h3>
        <label class="ws6-switch ws6-primary-toggle" title="Abrir as configurações da campanha WhatsApp">
          <input type="checkbox" id="ws10WhatsappToggle" <?=!empty($ws6Profile['campaign']['whatsapp']['enabled'])?'checked':''?> <?=!$ws6Owner?'disabled':''?> aria-label="Configurar campanha WhatsApp">
          <span aria-hidden="true"></span><b>Configurar</b>
        </label>
        <a href="ws12-banners.php?kind=<?=rawurlencode($key)?>" style="display:inline-flex;padding:6px 12px;border-radius:9px;background:#083d79;color:white;text-decoration:none;font-weight:700;font-size:12px">Gerar banner</a>
      </div>
    </article>
  </div>
</section>
<section class="ws6-generator ws6-generator-compact" id="ws6Gerador" aria-label="Gerador de Conteúdos">
  <div class="ws6-generator-title"><h2><i class="fa-solid fa-share-nodes" aria-hidden="true"></i> Gerador de Conteúdos</h2></div>
  <div class="ws6-card-grid">
    <?php foreach(wsR6Kinds() as $key=>$title):
      $card=$ws6Profile['settings'][$key]??[];
    ?>
    <article class="ws6-sport-card">
      <img class="ws6-sport-art" src="<?=panelE(wsAssetVersion($ws6Arts[$key]))?>" alt="<?=panelE($title)?>" loading="lazy" decoding="async">
      <div class="ws6-sport-info">
        <h3><?=panelE($title)?></h3>
        <label class="ws6-switch ws6-primary-toggle">
          <input type="checkbox" class="ws6-card-toggle" data-kind="<?=panelE($key)?>" data-title="<?=panelE($title)?>" <?=!empty($card['enabled'])?'checked':''?> <?=!$ws6Owner?'disabled':''?> aria-label="Habilitar <?=panelE($title)?>">
          <span aria-hidden="true"></span><b>Habilitar</b>
        </label>
      </div>
    </article>
    <?php endforeach; ?>

  </div>
  <p class="ws6-note-r9">Ativar abre as configurações de cada conteúdo. O envio automático depende de integração e agendamento validados; ativar não publica mensagens.</p>
</section>
<dialog id="ws6WaModal" aria-label="Configurar automação WhatsApp">
  <div class="ws10-wa-shell">
    <div class="ws10-wa-head"><strong><i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Automação e campanhas WhatsApp</strong>
      <div class="ws10-wa-actions"><a href="whatsapp.php" target="_blank" rel="noopener">Conectar WhatsApp</a><a href="automacao.php?canal=whatsapp" target="_blank" rel="noopener">Abrir página completa</a><button type="button" id="ws10WaClose">Fechar</button></div>
    </div>
    <p id="ws11WaStatus" class="ws11-frame-status" role="status">Aguardando abertura das configurações.</p>
    <iframe id="ws10WaFrame" title="Configurações existentes da automação WhatsApp" referrerpolicy="same-origin" hidden></iframe>
  </div>
</dialog>
<script>
(()=>{'use strict';
 const trigger=document.getElementById('ws10WhatsappToggle');
 const dialog=document.getElementById('ws6WaModal');
 const frame=document.getElementById('ws10WaFrame');
 if(!trigger||!dialog||!frame)return;
 let movingToGenerator=false;
 const status=document.getElementById('ws11WaStatus');
 const loadChannel=async(channel)=>{
   if(!dialog.open)return;
   frame.hidden=true;status.hidden=false;
   status.textContent='Carregando '+(channel==='telegram'?'Telegram':'WhatsApp')+'...';
   try{
     if(!['whatsapp','telegram'].includes(channel))throw Error('Canal não reconhecido.');
     const resp=await fetch('automacao.php?canal='+encodeURIComponent(channel)+'&embed=1',{
       credentials:'same-origin',headers:{'Accept':'text/html'},cache:'no-store'
     });
     if(!resp.ok)throw Error('A página respondeu HTTP '+resp.status+'.');
     if(new URL(resp.url,location.href).pathname.endsWith('/login.php'))throw Error('Sessão expirada. Faça login novamente.');
     const html=await resp.text();
     if(!html.includes('id="ws6Root"')||!html.includes('data-ws11-embed="1"'))throw Error('O servidor não retornou o formulário compacto esperado.');
     if(!dialog.open)return;
     frame.addEventListener('load',()=>{if(dialog.open){status.hidden=true;frame.hidden=false;}},{once:true});
     frame.srcdoc=html;
   }catch(error){
     status.hidden=false;
     status.textContent='Não foi possível abrir a automação: '+error.message+' Use “Abrir página completa” se necessário.';
   }
 };
 window.addEventListener('message',event=>{
   if(event.origin!==location.origin || event.source!==frame.contentWindow || !dialog.open)return;
   const detail=event.data;
   if(!detail || detail.ws11EmbedNavigation!==true)return;
   if(detail.target==='generator'){
     movingToGenerator=true;
     dialog.close();
     document.getElementById('ws6Gerador')?.scrollIntoView({behavior:'smooth',block:'start'});
   }else if(detail.target==='whatsapp'||detail.target==='telegram'){
     loadChannel(detail.target);
   }
 });
 const open=async()=>{
   if(dialog.open)return;
   dialog.showModal();
   await loadChannel('whatsapp');
 };
 trigger.addEventListener('click',e=>{e.preventDefault();open();});
 trigger.closest('label')?.addEventListener('click',e=>{if(e.target!==trigger){e.preventDefault();open();}});
 document.getElementById('ws10WaClose')?.addEventListener('click',()=>dialog.close());
 dialog.addEventListener('click',e=>{if(e.target===dialog)dialog.close();});
 dialog.addEventListener('close',()=>{frame.srcdoc='';frame.hidden=true;trigger.checked=trigger.defaultChecked;if(movingToGenerator){movingToGenerator=false;return;}location.reload();});
})();
</script>
<dialog class="ws6-dialog ws6-dialog-ref" id="ws6Modal" aria-labelledby="ws6ModalHeading">
  <form id="ws6CardForm" method="post" enctype="multipart/form-data">
    <header><h2 id="ws6ModalHeading"><i class="fa-solid fa-gear" aria-hidden="true"></i> Configurar — <span id="ws6ModalTitle"></span></h2><button type="button" id="ws6Close" aria-label="Fechar">✕</button></header>
    <div class="ws6-modal-body">
      <input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>">
      <input type="hidden" name="action" value="save_card">
      <input type="hidden" name="kind" id="ws6Kind">
      <div class="ws6-modal-main">
        <p id="ws6KindExplanation" class="ws6-inline-note" role="note">Configure as preferências deste conteúdo.</p>
        <div class="ws6-modal-media">
          <img id="ws6ModalArt" class="ws6-modal-sport-art" src="<?=panelE(wsAssetVersion($ws6Arts['jogos']))?>" alt="Imagem fixa da categoria">
          <div class="ws6-brand-display">
            <strong><i class="fa-regular fa-image" aria-hidden="true"></i> Logomarca cadastrada</strong>
            <div class="ws6-brand-preview"><img src="<?=panelE($ws6Logo)?>" alt="Logomarca cadastrada neste painel" loading="lazy"></div>
            <small>A imagem do cartão é fixa. Sua logomarca é usada apenas nas configurações e futuras artes.</small>
            <a href="estilo.php">Alterar logomarca no painel</a>
          </div>
        </div>
        <label class="ws6-switch ws6-modal-toggle"><input name="enabled" type="checkbox" id="ws6CardEnabled"><span></span><b>Habilitar conteúdo</b></label>
        <label class="ws6-switch ws6-modal-toggle"><input name="whatsapp" type="checkbox" id="ws6CardWhatsapp"><span></span><b>Enviar para grupos e canais do WhatsApp</b></label>
        <label class="ws6-switch ws6-modal-toggle"><input name="telegram" type="checkbox" id="ws6CardTelegram"><span></span><b>Enviar para canais e grupos do Telegram</b></label>
        <label class="ws6-switch ws6-modal-toggle"><input name="whatsapp_status" type="checkbox" id="ws6CardWhatsappStatus"><span></span><b>Publicar no Status do WhatsApp*</b></label>
        <div class="ws6-field-grid"><label>Canal do Telegram<input type="text" name="tg_channel" id="ws6TgChannel" placeholder="@seu_canal"></label><label>Grupo do Telegram<input type="text" name="tg_group" id="ws6TgGroup" placeholder="Link ou ID do grupo"></label></div>
        <label>Canal / grupo WhatsApp<input type="text" name="wa_link" id="ws6WaLink" placeholder="Link do canal ou grupo"></label>
        <label class="ws6-upload">Arte personalizada para futuros envios (opcional; não altera as quatro imagens fixas)<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
        <p class="ws6-inline-note">* O Status do WhatsApp é suportado por versões da Evolution API, mas aqui é apenas uma preferência salva: o R6 ainda não executa publicações automáticas. Telegram Stories exige autorização de conta Business e não está ativo.</p>
        <div class="ws6-dialog-actions"><button type="button" class="ws6-outline" id="ws6Cancel">Cancelar</button><button class="ws6-primary" type="submit">Salvar Configurações</button></div>
        <p id="ws6CardFeedback" role="status" aria-live="polite" class="ws6-inline-note"></p>
      </div>
    </div>
  </form>
</dialog>
<script>window.WS6_CARDS=<?=json_encode($ws6Profile['settings'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_INVALID_UTF8_SUBSTITUTE)?>;</script>
<script src="<?=panelE(wsAssetVersion('assets/js/ws-content-r6.js'))?>" defer></script>
