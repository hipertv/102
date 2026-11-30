(() => {
  const root=document.querySelector('.mass-delete-page'); if(!root) return;
  const form=document.getElementById('massDeleteForm'); const csrf=root.dataset.csrf;
  const preview=document.getElementById('massPreview');
  const modal=document.getElementById('massProcessModal');
  let previewTimer=null;
  const post=async(action,data)=>{data.set('action',action);data.set('_csrf',csrf);const r=await fetch('excluir-em-massa-api.php',{method:'POST',body:data,credentials:'same-origin'});const j=await r.json();if(!j.ok) throw new Error(j.error||'Erro na operação.');return j;};
  const readData=()=>new FormData(form);
  const updatePreview=async()=>{clearTimeout(previewTimer);previewTimer=setTimeout(async()=>{try{const d=readData();if(!d.get('reseller_id'))return;const j=await post('preview',d);preview.classList.toggle('danger',j.count>0);preview.innerHTML=`<i class="fa-solid fa-users"></i><div><strong>${j.count.toLocaleString('pt-BR')} registro(s) selecionado(s)</strong><span>${j.count? 'Revise os filtros antes de continuar.':'Nenhum cliente corresponde aos filtros atuais.'}</span></div>`;}catch(e){preview.innerHTML=`<i class="fa-solid fa-triangle-exclamation"></i><div><strong>Não foi possível calcular</strong><span>${e.message}</span></div>`;}},250);};
  form.addEventListener('change',updatePreview);
  document.querySelectorAll('[data-preset]').forEach(btn=>btn.addEventListener('click',()=>{const p=btn.dataset.preset;
    if(p==='all_tests'){form.tests_mode.value='all';form.clients_mode.value='none';}
    if(p==='expired_tests'){form.tests_mode.value='expired';form.clients_mode.value='none';}
    if(p==='inactive_clients'){form.tests_mode.value='none';form.clients_mode.value='inactive';}
    updatePreview();
  }));
  const setProgress=(j)=>{const total=Math.max(0,Number(j.total||0)),processed=Math.max(0,Number(j.processed||0));document.getElementById('massTotal').textContent=total.toLocaleString('pt-BR');document.getElementById('massProcessed').textContent=processed.toLocaleString('pt-BR');document.getElementById('massSuccess').textContent=Number(j.success||0).toLocaleString('pt-BR');document.getElementById('massFailed').textContent=Number(j.failed||0).toLocaleString('pt-BR');document.getElementById('massProgressBar').style.width=(total?Math.min(100,(processed/total)*100):100)+'%';if(j.errors?.length){const box=document.getElementById('massErrors');j.errors.forEach(x=>{const p=document.createElement('p');p.textContent=x;box.appendChild(p);});}};
  const processJob=async(jobId,total)=>{let done=false;setProgress({total,processed:0,success:0,failed:0});while(!done){const d=new FormData();d.set('job_id',jobId);const j=await post('process',d);setProgress(j);done=!!j.done;if(!done) await new Promise(r=>setTimeout(r,180));}document.getElementById('massProcessTitle').textContent='Processo concluído';document.getElementById('massProcessText').textContent='A exclusão em massa terminou. Confira o resultado abaixo.';const close=document.getElementById('massProcessClose');close.hidden=false;close.onclick=()=>location.href='clientes.php';};
  form.addEventListener('submit',async e=>{e.preventDefault();const btn=document.getElementById('massDeleteStart');btn.disabled=true;try{const d=readData();const start=await post('start',d);modal.classList.add('open');modal.setAttribute('aria-hidden','false');document.body.classList.add('modal-open');document.getElementById('massErrors').innerHTML='';if(start.total===0){setProgress({total:0,processed:0,success:0,failed:0});document.getElementById('massProcessTitle').textContent='Nenhum registro encontrado';document.getElementById('massProcessText').textContent='Os filtros atuais não selecionaram nenhum cliente.';const close=document.getElementById('massProcessClose');close.hidden=false;close.onclick=()=>{modal.classList.remove('open');document.body.classList.remove('modal-open');};return;}await processJob(start.job_id,start.total);}catch(err){alert(err.message);btn.disabled=false;}});
})();
