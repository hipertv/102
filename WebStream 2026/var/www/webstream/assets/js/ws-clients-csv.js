/* WEBSTREAM - importação guiada: validação e confirmação antes de chamar a API já existente. */
(()=>{
 'use strict';
 const fileInput=document.getElementById('clientsImportFile');
 const exportBtn=document.getElementById('clientsExportBtn');
 const modal=document.getElementById('wsCsvModal');
 if (!fileInput || !modal) return;
 const info=modal.querySelector('[data-csv-info]');
 const preview=modal.querySelector('[data-csv-preview]');
 const startBtn=modal.querySelector('[data-csv-start]');
 const closeBtn=modal.querySelector('[data-csv-close]');
 const allowed=['username','server_id','plan_id','password','customer_name','email','whatsapp','notes'];
 let rows=[]; let running=false;
 if(exportBtn) exportBtn.addEventListener('click',()=>{
   const url=new URL('clientes_exportar.php',document.baseURI);
   const params=new URLSearchParams(location.search);
   for (const [k,v] of params) if(k!=='page' && v!=='') url.searchParams.set(k,v);
   location.assign(url.href);
 });
 function csvParse(source){
  const sep=(source.split(/\r?\n/,1)[0].match(/;/g)||[]).length >= (source.split(/\r?\n/,1)[0].match(/,/g)||[]).length?';':',';
  const records=[]; let record=[]; let field=''; let quoted=false;
  for(let i=0;i<source.length;i++){
   const c=source[i];
   if(quoted){if(c==='"' && source[i+1]==='"'){field+='"';i++;}else if(c==='"'){quoted=false;}else{field+=c;}}
   else if(c==='"' && field===''){quoted=true;}
   else if(c===sep){record.push(field);field='';}
   else if(c==='\n'){record.push(field.replace(/\r$/,''));records.push(record);record=[];field='';}
   else field+=c;
  }
  if(quoted)throw Error('CSV incompleto: aspas não fechadas.');
  if(field || record.length){record.push(field);records.push(record);}
  return records.filter(r=>r.some(v=>v.trim()!==''));
 }
 function open(){modal.hidden=false;modal.setAttribute('aria-hidden','false');}
 function close(){if(running)return;modal.hidden=true;modal.setAttribute('aria-hidden','true');fileInput.value='';rows=[];}
 closeBtn?.addEventListener('click',close);
 modal.addEventListener('click',e=>{if(e.target===modal)close();});
 fileInput.addEventListener('change',async()=>{
  const file=fileInput.files?.[0];if(!file)return;
  rows=[];startBtn.disabled=true;preview.textContent='';
  if(file.size>100*1024){alert('Máximo 100 KB por arquivo.');fileInput.value='';return;}
  try{
   const raw=(await file.text()).replace(/^\ufeff/,'');
   const data=csvParse(raw);const columns=data.shift()?.map(x=>x.trim().toLowerCase())||[];
   if(columns.length===0 || !['username','server_id','plan_id'].every(x=>columns.includes(x)))throw Error('O CSV precisa ter username, server_id e plan_id no cabeçalho.');
   if(data.length<1||data.length>20)throw Error('Envie entre 1 e 20 clientes por vez.');
   if(new Set(columns).size!==columns.length)throw Error('O CSV contém colunas repetidas.');
   const errors=[];
   for(let i=0;i<data.length;i++){
    const item={};columns.forEach((key,ix)=>{if(allowed.includes(key))item[key]=(data[i][ix]||'').trim();});
    if(!item.username || !/^\d+$/.test(item.server_id||'') || !/^\d+$/.test(item.plan_id||'') || Number(item.server_id)<=0 || Number(item.plan_id)<=0)errors.push('Linha '+(i+2)+': usuário, servidor ou plano inválido.');
    if(item.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(item.email))errors.push('Linha '+(i+2)+': e-mail inválido.');
    rows.push(item);
   }
   if(new Set(rows.map(r=>r.server_id+'|'+r.username.toLowerCase())).size!==rows.length) errors.push('O arquivo contém usuários repetidos para o mesmo servidor.');
   info.textContent=errors.length?errors.join(' '):`${rows.length} cliente(s) preparado(s). A criação real será feita no XUI.one e pode consumir créditos. Nenhuma alteração foi realizada ainda.`;
   preview.textContent=rows.slice(0,5).map((r,i)=>`${i+1}. ${r.username} | servidor ${r.server_id} | plano ${r.plan_id}`).join('\n')+(rows.length>5?'\n...':'');
   startBtn.disabled=errors.length>0;open();
  }catch(e){alert(e.message||'Não foi possível interpretar o arquivo.');fileInput.value='';}
 });
 startBtn.addEventListener('click',async()=>{
  if(running||!rows.length)return;
  if(prompt(`Você vai criar ${rows.length} clientes REAIS no servidor XUI.one. Pode haver consumo de créditos. Digite IMPORTAR para confirmar:`)!=='IMPORTAR')return;
  running=true;startBtn.disabled=true;closeBtn.disabled=true;
  let success=0;const errors=[];
  for(let i=0;i<rows.length;i++){
   const data=new FormData();data.set('action','create_client');data.set('_csrf',window.WEBSTREAM_CLIENTS?.csrf||'');
   for(const [key,val] of Object.entries(rows[i]))if(val)data.set(key,val);
   try{
    const response=await fetch('clientes_api.php',{method:'POST',body:data,credentials:'same-origin'});
    const json=await response.json();
    if(!response.ok||json.ok!==true)throw Error(json.message||json.error||`HTTP ${response.status}`);
    success++;
   }catch(e){errors.push(`Linha ${i+2} (${rows[i].username}): ${e.message}`);}
   info.textContent=`Importação ${i+1}/${rows.length}: ${success} criado(s), ${errors.length} erro(s). Não feche esta janela.`;
  }
  running=false;closeBtn.disabled=false;
  info.textContent=`Concluído: ${success} criado(s), ${errors.length} falha(s). `+(errors.length?errors.join(' | '):'');
  preview.textContent='Os registros confirmados já foram enviados ao XUI.one. Confira a lista antes de repetir qualquer importação.';
  rows=[];fileInput.value='';
  if(success) document.getElementById('wsCsvRefresh')?.removeAttribute('hidden');
 });
})();
