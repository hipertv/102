(()=>{
 const modal=document.getElementById('templateModal');if(!modal)return;
 const form=document.getElementById('templateForm'),sid=document.getElementById('templateServerId'),sname=document.getElementById('templateServerName'),lang=document.getElementById('templateLanguage'),text=document.getElementById('templateText');
 const def=modal.dataset.defaultTemplate||document.getElementById('defaultTemplatePreview')?.textContent||'';
 const close=()=>{modal.hidden=true;document.body.style.overflow=''};
 const toast=(msg,ok=true)=>{const t=document.createElement('div');t.className='template-toast';t.textContent=msg;if(!ok)t.style.background='#b42342';document.body.appendChild(t);setTimeout(()=>t.remove(),5000)};
 document.querySelectorAll('.edit-template-btn').forEach(btn=>btn.addEventListener('click',()=>{sid.value=btn.dataset.id||'';sname.value=btn.dataset.name||'';lang.value=btn.dataset.language||'pt-BR';text.value=(btn.dataset.template||'').trim()||def;modal.hidden=false;document.body.style.overflow='hidden';setTimeout(()=>text.focus(),40)}));
 modal.querySelectorAll('[data-close-template]').forEach(el=>el.addEventListener('click',close));
 document.getElementById('copyDefaultTemplate')?.addEventListener('click',async()=>{text.value=def;try{await navigator.clipboard.writeText(def);toast('Template padrão copiado para o editor.')}catch(_){toast('Template padrão colocado no editor.')}});
 form.addEventListener('submit',async e=>{e.preventDefault();const b=form.querySelector('[type=submit]');if(b?.disabled)return;b.disabled=true;try{const fd=new FormData(form);const token=String(fd.get('csrf')||fd.get('_csrf')||'');if(token){fd.set('csrf',token);fd.set('_csrf',token)}const j=window.PanelAPI?await PanelAPI.request('template-playlist-api.php',{method:'POST',body:fd}):await(async()=>{const r=await fetch('template-playlist-api.php',{method:'POST',body:fd,credentials:'same-origin',cache:'no-store'});const raw=await r.text();let d={};try{d=JSON.parse(raw)}catch(_){}if(!r.ok||!d.ok)throw new Error(d.error||raw.replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,500)||`Erro HTTP ${r.status}`);return d})();toast(j.message||'Template salvo.');close();setTimeout(()=>location.reload(),350)}catch(err){toast(err.message||String(err),false)}finally{b.disabled=false}});
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!modal.hidden)close()});
})();
