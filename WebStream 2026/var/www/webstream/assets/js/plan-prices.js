(()=>{
 const modal=document.getElementById('planPriceModal'); if(!modal)return;
 const form=document.getElementById('planPriceForm');
 const id=document.getElementById('planPriceId'),server=document.getElementById('planPriceServer'),name=document.getElementById('planPriceName'),base=document.getElementById('planBasePrice'),price=document.getElementById('planMyPrice');
 const money=v=>Number(v||0).toLocaleString('pt-BR',{style:'currency',currency:'BRL'});
 const close=()=>{modal.hidden=true;document.body.style.overflow='';};
 const toast=(msg,ok=true)=>{const t=document.createElement('div');t.className='plan-price-toast';t.textContent=msg;if(!ok)t.style.background='#b42342';document.body.appendChild(t);setTimeout(()=>t.remove(),5000)};
 document.querySelectorAll('.edit-plan-price').forEach(btn=>btn.addEventListener('click',()=>{id.value=btn.dataset.id||'';server.textContent=btn.dataset.server||'';name.textContent=btn.dataset.plan||'';base.textContent=money(btn.dataset.base);price.value=(btn.dataset.price||btn.dataset.base||'').replace('.',',');modal.hidden=false;document.body.style.overflow='hidden';setTimeout(()=>price.focus(),30)}));
 modal.querySelectorAll('[data-close-price]').forEach(el=>el.addEventListener('click',close));
 form.addEventListener('submit',async e=>{e.preventDefault();const submit=form.querySelector('[type=submit]');if(submit?.disabled)return;submit.disabled=true;try{const fd=new FormData(form);const token=String(fd.get('csrf')||fd.get('_csrf')||'');if(token){fd.set('csrf',token);fd.set('_csrf',token)}const j=window.PanelAPI?await PanelAPI.request('planos-preco-api.php',{method:'POST',body:fd}):await(async()=>{const r=await fetch('planos-preco-api.php',{method:'POST',body:fd,credentials:'same-origin',cache:'no-store'});const text=await r.text();let d={};try{d=JSON.parse(text)}catch(_){}if(!r.ok||!d.ok)throw new Error(d.error||text.replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,500)||`Erro HTTP ${r.status}`);return d})();toast(j.message||'Preço salvo.');close();setTimeout(()=>location.reload(),350)}catch(err){toast(err.message||String(err),false)}finally{submit.disabled=false}});
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!modal.hidden)close()});
})();
