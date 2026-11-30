(() => {
  'use strict';
  const form=document.querySelector('.domain-settings-page form');
  if(!form)return;
  const csrf=form.querySelector('[name="_csrf"]')?.value||'';
  const hostInput=form.querySelector('[name="custom_host"]');
  const result=document.getElementById('domainTestResult');
  const last=document.getElementById('domainLastTest');
  const button=document.getElementById('testDomainBtn');
  const clear=document.getElementById('clearDomainBtn');
  function normalize(v){return String(v||'').trim().replace(/^https?:\/\//i,'').replace(/\/.*$/,'').replace(/:\d+$/,'').replace(/^\.+|\.+$/g,'').toLowerCase();}
  hostInput?.addEventListener('input',()=>{const n=document.getElementById('dnsName');if(n)n.textContent=normalize(hostInput.value)||'preencha o domínio acima';});
  document.querySelectorAll('[data-copy-target]').forEach(b=>b.addEventListener('click',async()=>{const el=document.getElementById(b.dataset.copyTarget||'');if(!el)return;try{await navigator.clipboard.writeText(el.textContent.trim());const old=b.innerHTML;b.innerHTML='<i class="fa-solid fa-check"></i> Copiado';setTimeout(()=>b.innerHTML=old,1200);}catch(e){}}));
  button?.addEventListener('click',async()=>{
    const host=normalize(hostInput?.value); if(!host){alert('Informe o domínio que deseja testar.');return;}
    button.disabled=true; button.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Testando...';
    try{
      const fd=new FormData();fd.append('_csrf',csrf);fd.append('action','test_domain');fd.append('custom_host',host);
      const r=await fetch('configuracoes_api.php',{method:'POST',body:fd,credentials:'same-origin',cache:'no-store'});const d=await r.json().catch(()=>({}));if(!r.ok||!d.ok)throw new Error(d.error||'Falha ao testar domínio.');
      result.style.display='block';result.className='domain-test-result '+(d.dns_ok?'ok':'error');result.textContent=d.detail||'';
      if(last)last.textContent='Última verificação: '+new Date(String(d.tested_at).replace(' ','T')).toLocaleString('pt-BR');
    }catch(e){result.style.display='block';result.className='domain-test-result error';result.textContent=e.message||'Falha ao testar domínio.';}
    finally{button.disabled=false;button.innerHTML='<i class="fa-solid fa-globe"></i> Testar Domínio';}
  });
  clear?.addEventListener('click',async()=>{
    if(!confirm('Remover o domínio personalizado desta instalação?'))return;
    clear.disabled=true;
    try{const fd=new FormData();fd.append('_csrf',csrf);fd.append('action','clear_domain');const r=await fetch('configuracoes_api.php',{method:'POST',body:fd,credentials:'same-origin'});const d=await r.json().catch(()=>({}));if(!r.ok||!d.ok)throw new Error(d.error||'Falha ao limpar domínio.');
      if(d.canonical_url){
        let target=null;try{target=new URL(d.canonical_url,window.location.href);}catch(_){}
        const canonical=target&&(target.hostname==='webstream.com.br'||/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.webstream\.com\.br$/i.test(target.hostname));
        if(canonical&&target.protocol==='https:'&&!target.username&&!target.password&&!target.port&&!target.search&&!target.hash&&target.pathname==='/dominio.php'&&target.hostname!==location.hostname){location.assign(target.href);return;}
      }
      location.reload();}catch(e){alert(e.message||'Falha ao limpar domínio.');clear.disabled=false;}
  });
})();
