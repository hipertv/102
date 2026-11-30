(()=>{'use strict';
 const sidebar=document.querySelector('.ws-admin-sidebar'),toggle=document.querySelector('.ws12-menu-toggle');
 toggle?.addEventListener('click',()=>{const open=document.body.classList.toggle('ws12-menu-open');toggle.setAttribute('aria-expanded',String(open));});
 const links=[...sidebar.querySelectorAll('a[href^="#ws-saas-"]')];
 const sections=[...document.querySelectorAll('.wrap>.panel[id^="ws-saas-"],.wrap>section.panel[id^="ws-saas-"]')];
 const wrap=document.querySelector('.wrap');const overview=[...wrap.children].filter(el=>!sections.includes(el)&&!el.classList.contains('header')&&!el.classList.contains('ws3-notice'));
 function navigate(){const key=links.some(a=>a.hash===location.hash)?location.hash:'#ws-saas-overview';const all=key==='#ws-saas-overview';sections.forEach(el=>{el.hidden=all||'#'+el.id!==key;});overview.forEach(el=>el.hidden=!all);links.forEach(a=>{a.classList.toggle('is-active',a.hash===key);if(a.hash===key)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');});document.body.classList.remove('ws12-menu-open');toggle?.setAttribute('aria-expanded','false');window.scrollTo(0,0);}
 links.forEach(a=>a.addEventListener('click',e=>{e.preventDefault();history.pushState(null,'',a.hash);navigate();}));window.addEventListener('popstate',navigate);window.addEventListener('hashchange',navigate);navigate();
 document.querySelectorAll('form[method="post"]').forEach(form=>{const section=form.closest('[id^="ws-saas-"]');if(section){const field=document.createElement('input');field.type='hidden';field.name='_section';field.value=section.id;form.append(field);}});
 const panel=document.querySelector('[data-saas-evolution]');if(!panel)return;const feedback=panel.querySelector('[data-saas-feedback]'),badge=panel.querySelector('[data-saas-state]'),qr=panel.querySelector('[data-saas-qr]');let previous=null,confirmedCloses=0,polling=false;
 async function request(body){body.set('_csrf',panel.dataset.csrf);const res=await fetch('/saas-whatsapp-api.php',{method:'POST',body,credentials:'same-origin'});const data=await res.json();if(!res.ok||!data.ok)throw new Error(data.error||'Não foi possível concluir.');return data;}
 function report(msg,error=false){feedback.textContent=msg;window.ws12Toast?.(msg,error);}
 panel.querySelectorAll('[data-saas-form]').forEach(form=>form.addEventListener('submit',async e=>{e.preventDefault();const btn=form.querySelector('button');btn.disabled=true;try{const data=await request(new FormData(form));report(data.message);form.querySelector('[name="api_key"]')&&(form.querySelector('[name="api_key"]').value='');}catch(err){report(err.message,true);}finally{btn.disabled=false;}}));
 panel.querySelector('[data-saas-connect]').addEventListener('click',async e=>{e.target.disabled=true;try{const body=new FormData();body.set('action','connect');const data=await request(body);if(data.qr){qr.src=data.qr;qr.hidden=false;report('Escaneie o QR Code em Aparelhos conectados no WhatsApp.');}else report('Aguarde e verifique a conexão; gere outro QR se necessário.');}catch(err){report(err.message,true);}finally{e.target.disabled=false;}});
 panel.querySelector('[data-saas-disconnect]').addEventListener('click',async e=>{if(!confirm('Desconectar o WhatsApp usado nas cobranças de aluguel?'))return;e.target.disabled=true;try{const b=new FormData();b.set('action','disconnect');const d=await request(b);qr.hidden=true;qr.removeAttribute('src');report(d.message);await poll();}catch(err){report(err.message,true);}finally{e.target.disabled=false;}});
 async function poll(){
  if(document.hidden||polling)return;polling=true;
  try{
   const r=await fetch('/saas-whatsapp-api.php?action=status',{credentials:'same-origin',cache:'no-store'});
   const d=await r.json();if(!r.ok||!d.ok)throw new Error('Status indisponível');
   const state=String(d.state||'unknown');
   if(state==='close'){
    confirmedCloses++;
    badge.dataset.state=confirmedCloses>=2?'close':'unknown';
    badge.textContent=confirmedCloses>=2?'WhatsApp SaaS desconectado':'Confirmando conexão SaaS…';
    if(confirmedCloses>=2&&previous==='open')report('O WhatsApp exclusivo do SaaS está desconectado. Confira a conexão antes de enviar cobranças.',true);
    if(confirmedCloses>=2)previous='close';
   }else{
    confirmedCloses=0;
    badge.dataset.state=state;
    badge.textContent=state==='open'?'WhatsApp SaaS conectado':state==='connecting'?'Conectando WhatsApp SaaS':state==='unconfigured'?'Conectar WhatsApp SaaS':'Verificação temporariamente indisponível';
    if(state==='open'){qr.hidden=true;qr.removeAttribute('src');previous='open';}
   }
  }catch(_){confirmedCloses=0;badge.dataset.state='unavailable';badge.textContent='Não foi possível verificar WhatsApp SaaS';}
  finally{polling=false;}
 }
 poll();setInterval(poll,20000);
})();
