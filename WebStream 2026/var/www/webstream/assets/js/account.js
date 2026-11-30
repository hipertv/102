(() => {
  'use strict';
  function toast(message, error=false){
    if(!error){try{sessionStorage.setItem('ws12.confirmed',JSON.stringify({text:message,path:location.pathname,at:Date.now()}));}catch(_){}}
    const old=document.querySelector('.account-toast'); if(old) old.remove();
    const el=document.createElement('div'); el.className='account-toast'+(error?' error':''); el.textContent=message; document.body.appendChild(el); setTimeout(()=>el.remove(),5000);
  }
  async function post(url, body){
    if(window.PanelAPI) return window.PanelAPI.request(url,{method:'POST',body});
    const res=await fetch(url,{method:'POST',body,credentials:'same-origin',cache:'no-store'});
    const text=await res.text(); let data={}; try{data=JSON.parse(text)}catch(_){}
    if(!res.ok||!data.ok) throw new Error(data.error||text.replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,500)||`Erro HTTP ${res.status}`);
    return data;
  }
  const profile=document.getElementById('profileForm');
  profile?.addEventListener('submit', async e => {
    e.preventDefault();
    const btn=profile.querySelector('[type="submit"]'); if(btn?.disabled)return; if(btn)btn.disabled=true;
    try{
      const data=await post('perfil_api.php',new FormData(profile));
      toast(data.message||'Perfil atualizado.'); setTimeout(()=>window.location.reload(),700);
    }catch(err){toast(err.message||'Erro ao salvar perfil.',true);if(btn)btn.disabled=false;}
  });
  document.querySelectorAll('[data-terminate-session]').forEach(btn => {
    btn.addEventListener('click', async () => {
      if(!confirm('Encerrar esta sessão em outro dispositivo?')) return;
      btn.disabled=true;
      try{
        const body=new FormData(); body.set('action','terminate'); body.set('session_hash',btn.dataset.terminateSession||''); body.set('_csrf',document.querySelector('.sessions-page')?.dataset.csrf||'');
        const data=await post('sessoes_api.php',body);
        toast(data.message||'Sessão encerrada.'); btn.closest('.session-card')?.remove();
      }catch(err){toast(err.message||'Erro ao encerrar sessão.',true);btn.disabled=false;}
    });
  });
})();
