(()=>{
  const body=document.getElementById('liveBody'); if(!body)return;
  const server=document.getElementById('liveServer'), search=document.getElementById('liveSearch');
  const count=document.getElementById('liveCount'), updated=document.getElementById('liveUpdated'), range=document.getElementById('liveRange'), serverLabel=document.getElementById('liveServerLabel');
  let timer=null,controller=null,page=1;
  const esc=s=>String(s??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));
  const duration=n=>{n=Math.max(0,Number(n)||0);const h=Math.floor(n/3600),m=Math.floor((n%3600)/60),s=Math.floor(n%60);return `${h}h ${String(m).padStart(2,'0')}m ${String(s).padStart(2,'0')}s`;};
  async function load(reset=false){ if(reset)page=1; if(!server.value){body.innerHTML='<tr><td colspan="6" class="tool-empty">Nenhum servidor disponível.</td></tr>';return;} if(controller)controller.abort();controller=new AbortController();
    body.classList.add('loading');
    try{const u=new URL('conexoes-ao-vivo-api.php',location.href);u.searchParams.set('server_id',server.value);u.searchParams.set('q',search.value.trim());u.searchParams.set('page',page);u.searchParams.set('limit','20');const r=await fetch(u,{credentials:'same-origin',signal:controller.signal});const j=await r.json();if(!j.ok)throw new Error(j.error||'Falha ao consultar conexões.');
      count.textContent=`${j.total} ${j.total===1?'conexão':'conexões'}`;updated.textContent=`Atualizado em ${j.updated_at}`;range.textContent=`${j.from} até ${j.to} de ${j.total}`;serverLabel.textContent=j.server_name||'';
      if(!j.rows.length){body.innerHTML='<tr><td colspan="6" class="tool-empty"><i class="fa-regular fa-circle-pause"></i><strong>Nenhuma conexão ao vivo</strong><span>Não há clientes da sua árvore conectados neste servidor agora.</span></td></tr>';return;}
      body.innerHTML=j.rows.map(x=>`<tr><td data-label="Usuário"><div class="live-user"><span class="live-flag">${esc(x.flag||'●')}</span><strong>${esc(x.username)}</strong></div></td><td data-label="Conexões / Máx"><b>${esc(x.active_connections)} / ${esc(x.max_connections)}</b></td><td data-label="Revenda">${esc(x.reseller||'Conta principal')}</td><td data-label="Assistindo"><strong>${esc(x.watching||'Não informado')}</strong></td><td data-label="Tempo"><span class="live-time" data-seconds="${Number(x.elapsed_seconds)||0}">${duration(x.elapsed_seconds)}</span></td><td data-label="Dispositivo"><div class="live-device">${esc(x.device||'Não informado')}</div>${x.ip?`<small>${esc(x.ip)}</small>`:''}</td></tr>`).join('');
    }catch(e){if(e.name==='AbortError')return;body.innerHTML=`<tr><td colspan="6" class="tool-empty error"><i class="fa-solid fa-triangle-exclamation"></i><strong>Não foi possível consultar</strong><span>${esc(e.message)}</span></td></tr>`;}finally{body.classList.remove('loading');}}
  function schedule(){clearInterval(timer);timer=setInterval(()=>load(false),30000)}
  server.addEventListener('change',()=>{load(true);schedule()});let debounce;search.addEventListener('input',()=>{clearTimeout(debounce);debounce=setTimeout(()=>load(true),300)});document.getElementById('liveClear').addEventListener('click',()=>{search.value='';load(true)});
  setInterval(()=>document.querySelectorAll('.live-time').forEach(el=>{let n=(Number(el.dataset.seconds)||0)+1;el.dataset.seconds=n;el.textContent=duration(n)}),1000);
  load(true);schedule();
})();
