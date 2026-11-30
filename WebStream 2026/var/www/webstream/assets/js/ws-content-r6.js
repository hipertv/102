(() => {
'use strict';
const byId = id => document.getElementById(id);
const csrf = byId('ws6Root')?.dataset.csrf || byId('ws6CardForm')?.querySelector('[name="_csrf"]')?.value || '';
async function send(payload) {
  const fd = payload instanceof FormData ? payload : new FormData();
  if (!(payload instanceof FormData)) Object.entries(payload).forEach(([key,value]) => fd.append(key,value));
  if (!fd.has('_csrf')) fd.append('_csrf',csrf);
  const response = await fetch('ws-content-api.php',{method:'POST',body:fd,credentials:'same-origin',headers:{'Accept':'application/json'}});
  const json = await response.json().catch(() => ({ok:false,error:'Resposta inválida do servidor.'}));
  if (!response.ok || !json.ok) throw Error(json.error || 'Falha ao salvar.');
  return json;
}
function safeText(id, txt) { const elem = byId(id); if (elem) elem.textContent=txt; }
const modal = byId('ws6Modal');
let ws6PendingKind = null;
function restoreToggle() {
  if(!ws6PendingKind) return;
  const control = document.querySelector(`.ws6-card-toggle[data-kind="${ws6PendingKind}"]`);
  if(control) control.checked = !!window.WS6_CARDS?.[ws6PendingKind]?.enabled;
  ws6PendingKind = null;
}
function openCard(kind, title, enable) {
  if (!/^(jogos|tabela|placar|ufc|filmes_series)$/.test(kind)) return;
  if(!modal) return;
  const card = window.WS6_CARDS?.[kind] || {};
  byId('ws6Kind').value=kind;
  safeText('ws6ModalTitle',title);
  const help = {
    jogos: 'Jogos do Dia: selecione os destinos para os cards de partidas. Horários, ligas, fontes e disparos ainda requerem integração de geração.',
    tabela: 'Tabela de Pontuação: selecione os destinos. A atualização automática da classificação ainda requer fonte de dados e agendador.',
    placar: 'Placar do Dia: selecione os destinos. Resultados em tempo real e disparos ainda não estão ativos.',
    ufc: 'UFC: selecione os destinos. Eventos, resultados e geração automática dependem de integração validada.',
    filmes_series: 'Filmes e séries: configure os destinos e use Gerar banner para consultar os conteúdos recentes do seu XUI.ONE.'
  };
  safeText('ws6KindExplanation',help[kind]||'Configure as preferências deste conteúdo.');
  byId('ws6CardEnabled').checked=enable === undefined ? !!card.enabled : !!enable;
  byId('ws6CardWhatsapp').checked=!!card.whatsapp;
  byId('ws6CardTelegram').checked=!!card.telegram;
  byId('ws6CardWhatsappStatus').checked=!!card.whatsapp_status;
  byId('ws6WaLink').value=card.wa_link || '';
  byId('ws6TgChannel').value=card.tg_channel || '';
  byId('ws6TgGroup').value=card.tg_group || '';
  byId('ws6ModalArt').src=kind==='filmes_series'?'assets/img/ws12-banner-filmes-series.svg':`assets/img/ws6-banner-${kind}.webp`;
  safeText('ws6CardFeedback','Configurações ainda não disparam mensagens automaticamente.');
  modal.showModal();
}
document.querySelectorAll('.ws6-card-toggle').forEach(input => input.addEventListener('change',() => {
  ws6PendingKind = input.dataset.kind;
  openCard(input.dataset.kind,input.dataset.title,input.checked);
}));
byId('ws6Close')?.addEventListener('click',()=>modal.close());
byId('ws6Cancel')?.addEventListener('click',()=>modal.close());
modal?.addEventListener('close', restoreToggle);
modal?.addEventListener('click', e => { if(e.target===modal)modal.close(); });
byId('ws6CardForm')?.addEventListener('submit', async e => {
  e.preventDefault();const btn=e.target.querySelector('[type="submit"]');btn.disabled=true;
  try{ const data=await send(new FormData(e.target));safeText('ws6CardFeedback',data.message);setTimeout(()=>location.reload(),650); }
  catch(ex){safeText('ws6CardFeedback',ex.message);}finally{btn.disabled=false;}
});
// Editor de campanhas: uma prévia legível antes de qualquer envio.
const textInput=byId('ws6Message');
function preview(){safeText('ws6PreviewText',textInput?.value||'Sua mensagem aparecerá aqui.');const link=byId('ws6PreviewLink'),value=byId('ws6Link')?.value||'';if(link){link.textContent=value;link.style.display=value?'block':'none';}}
textInput?.addEventListener('input',preview);
byId('ws6Link')?.addEventListener('input',preview);preview();
byId('ws6CampaignEnabled')?.addEventListener('change', e=>{byId('ws6EnabledHidden').value=e.target.checked?'1':'0';});
byId('ws6CampaignForm')?.addEventListener('submit',async e=>{
  e.preventDefault();const btn=e.target.querySelector('[type=submit]');btn.disabled=true;
  try {const data=await send(new FormData(e.target));safeText('ws6Feedback',data.message);}catch(err){safeText('ws6Feedback',err.message);}finally{btn.disabled=false;}
});
let groups=[];const box=byId('ws6Groups');
function drawGroups(){if(!box)return;const filter=(byId('ws6GroupFilter')?.value||'').toLowerCase();box.replaceChildren();const visible=groups.filter(g=>g.label.toLowerCase().includes(filter));if(!visible.length){const div=document.createElement('div');div.className='ws6-empty';div.textContent=groups.length?'Nenhum grupo corresponde à busca.':'Nenhum grupo disponível nesta conexão.';box.append(div);}
  visible.forEach(g=>{const label=document.createElement('label');label.className='ws6-group';const checkbox=document.createElement('input');checkbox.type='checkbox';checkbox.checked=!!g.selected;checkbox.addEventListener('change',()=>{g.selected=checkbox.checked;ws11GroupsDirty=true;counter();});const body=document.createElement('div');body.className='ws6-group-label';body.textContent=g.label;const small=document.createElement('small');small.textContent=`${g.size||0} participantes`;body.append(small);const ico=document.createElement('i');ico.className='fa-brands fa-whatsapp';label.append(checkbox,body,ico);box.append(label);});counter();
}
function counter(){const n=groups.filter(g=>g.selected).length;safeText('ws6SelectedCount',`${n} selecionado${n===1?'':'s'}`);}
// R11: sincronização no modo de prévia. Atualizações não salvam novas escolhas.
let ws11GroupsDirty=false;
let ws11GroupsBusy=false;
const ws11AutoGroups=document.body?.dataset.ws11AutoGroups==='1';
async function ws11RefreshGroups(){
 if(!ws11AutoGroups||ws11GroupsBusy||document.hidden)return;
 ws11GroupsBusy=true;
 const manual=byId('ws6FetchGroups');if(manual)manual.disabled=true;
 try{
  const response=await send({action:'groups'});
  const incoming=Array.isArray(response.groups)?response.groups:[];
  const selection=new Map(groups.map(g=>[g.id,!!g.selected]));
  groups=incoming.map(g=>({...g,selected:ws11GroupsDirty&&selection.has(g.id)?selection.get(g.id):!!g.selected}));
  drawGroups();safeText('ws6Feedback',`${groups.length} grupos encontrados. Atualização automática ativa.`);
 }catch(err){safeText('ws6Feedback',err.message);}
 finally{ws11GroupsBusy=false;if(manual)manual.disabled=false;}
}
if(ws11AutoGroups){
 setTimeout(ws11RefreshGroups,0);
 setInterval(ws11RefreshGroups,120000);
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)ws11RefreshGroups();});
}
byId('ws6GroupFilter')?.addEventListener('input',drawGroups);
byId('ws6FetchGroups')?.addEventListener('click',async e=>{e.target.disabled=true;safeText('ws6Feedback','Consultando grupos da sua Evolution API...');try{const data=await send({action:'groups'});groups=data.groups||[];ws11GroupsDirty=false;drawGroups();safeText('ws6Feedback',`${groups.length} grupos encontrados.`);}catch(err){safeText('ws6Feedback',err.message);}finally{e.target.disabled=false;}});
byId('ws6SaveGroups')?.addEventListener('click',async e=>{e.target.disabled=true;try{const data=await send({action:'save_destinations',ids:JSON.stringify(groups.filter(g=>g.selected).map(g=>g.id))});ws11GroupsDirty=false;safeText('ws6Feedback',data.message);}catch(err){safeText('ws6Feedback',err.message);}finally{e.target.disabled=false;}});
})();
