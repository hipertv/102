(()=>{'use strict';const page=document.querySelector('[data-ws-settings]');if(!page)return;const csrf=page.dataset.csrf;
 async function post(body){body.set('_csrf',csrf);const response=await fetch('whatsapp_api.php',{method:'POST',body,credentials:'same-origin',cache:'no-store'});let data;try{data=await response.json();}catch(_){throw new Error('Resposta inválida. Confira a conexão e tente novamente.');}if(!response.ok||!data.ok)throw new Error(data.error||'Não foi possível concluir.');return data;}
 page.querySelectorAll('[data-ws-form]').forEach(form=>form.addEventListener('submit',async event=>{event.preventDefault();if(form.dataset.confirm&&!confirm(form.dataset.confirm))return;const button=form.querySelector('[type=submit],button:not([type])');const output=form.querySelector('[data-ws-feedback]');if(button?.disabled)return;if(button)button.disabled=true;try{const data=await post(new FormData(form));if(output)output.textContent=data.message||'Salvo.';if(form.querySelector('[name=action]')?.value==='confirm_manual')location.reload();}catch(error){if(output)output.textContent=error.message;}finally{if(button)button.disabled=false;}}));
 const templateChoice=document.getElementById('wsMegaTemplateChoice');
 const testMessage=document.getElementById('wsMegaTestMessage');
 if(templateChoice&&testMessage){templateChoice.addEventListener('change',()=>{
   const templates=window.WS_MEGA_TEST_TEMPLATES||{};
   if(templateChoice.value&&Object.prototype.hasOwnProperty.call(templates,templateChoice.value))
     testMessage.value=templates[templateChoice.value];
 });}
 page.querySelectorAll('[data-ws-gateway-test]').forEach(button=>button.addEventListener('click',async()=>{
   const form=button.closest('form'); const output=form?.querySelector('[data-ws-feedback]');
   button.disabled=true;
   if(output)output.textContent='Verificando sem criar cobrança…';
   const data=new FormData(form); data.set('action','test_gateway');data.set('provider',button.dataset.wsGatewayTest);
   try{const res=await post(data);if(output)output.textContent=res.message||'Verificação concluída.';}
   catch(error){if(output)output.textContent=error.message;}
   finally{button.disabled=false;}
 }));
 const connect=document.getElementById('wsConnect'),disconnect=document.getElementById('wsDisconnect'),label=document.getElementById('wsConnectionLabel'),image=document.getElementById('wsQrImage');
 if(connect)connect.addEventListener('click',async()=>{connect.disabled=true;label.textContent='Preparando sua conexão…';try{const body=new FormData();body.set('action','connect');const data=await post(body);if(data.qr){image.src=data.qr;image.hidden=false;label.textContent='Escaneie o QR Code no seu WhatsApp.';}else label.textContent='QR ainda não disponível. Aguarde alguns segundos e gere novamente.';}catch(error){label.textContent=error.message;}finally{connect.disabled=false;}});
 if(disconnect)disconnect.addEventListener('click',async()=>{if(!confirm('Desconectar o WhatsApp desta conta? Os avisos ficarão pausados até reconectar.'))return;disconnect.disabled=true;try{const body=new FormData();body.set('action','disconnect');await post(body);image.hidden=true;image.removeAttribute('src');label.textContent='WhatsApp desconectado.';}catch(error){label.textContent=error.message;}finally{disconnect.disabled=false;}});
 document.addEventListener('webstream:whatsapp',event=>{if(label&&event.detail.state==='open'){label.textContent='WhatsApp conectado. Pronto para enviar seus avisos.';if(image){image.hidden=true;image.removeAttribute('src');}}});
})();
