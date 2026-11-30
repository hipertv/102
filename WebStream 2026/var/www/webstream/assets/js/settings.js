(() => {
  'use strict';
  const page = document.querySelector('[data-settings-page]');
  if (!page) return;

  const search = page.querySelector('[data-settings-search]');
  const rows = Array.from(page.querySelectorAll('.settings-row'));
  let empty = null;

  function applySearch(){
    const q = String(search?.value || '').trim().toLocaleLowerCase('pt-BR');
    let shown = 0;
    rows.forEach(row => {
      const text = ((row.dataset.settingsKeywords || '') + ' ' + row.textContent).toLocaleLowerCase('pt-BR');
      const visible = !q || text.includes(q);
      row.style.display = visible ? '' : 'none';
      if (visible) shown++;
    });
    if (!shown && q){
      if (!empty){
        empty=document.createElement('div');
        empty.className='settings-empty-search';
        empty.textContent='Nenhuma configuração encontrada.';
        page.querySelector('.settings-card')?.insertBefore(empty,page.querySelector('.settings-actions'));
      }
      empty.style.display='block';
    } else if (empty) empty.style.display='none';
  }
  search?.addEventListener('input', applySearch);

  document.querySelectorAll('[data-rich-command]').forEach(btn => {
    btn.addEventListener('click', () => {
      const editor = btn.closest('.settings-control')?.querySelector('[data-rich-editor]');
      editor?.focus();
      try { document.execCommand(btn.dataset.richCommand, false); } catch(e){}
    });
  });

  document.querySelectorAll('[data-rich-link]').forEach(btn => {
    btn.addEventListener('click', () => {
      const editor = btn.closest('.settings-control')?.querySelector('[data-rich-editor]');
      editor?.focus();
      const url = window.prompt('Cole a URL completa (https://...)');
      if (!url) return;
      if (!/^https?:\/\//i.test(url.trim())) {
        window.alert('Informe uma URL iniciando com http:// ou https://');
        return;
      }
      try { document.execCommand('createLink', false, url.trim()); } catch(e){}
    });
  });

  function syncRichEditors(form){
    form.querySelectorAll('[data-rich-editor]').forEach(editor => {
      const target = document.getElementById(editor.dataset.target || '');
      if (target) target.value = editor.innerHTML.trim();
    });
  }

  function toast(message, error=false){
    if(!error){try{sessionStorage.setItem('ws12.confirmed',JSON.stringify({text:message,path:location.pathname,at:Date.now()}));}catch(_){}}
    document.querySelectorAll('.settings-toast').forEach(n=>n.remove());
    const t=document.createElement('div');
    t.className='settings-toast'+(error?' error':'');
    t.textContent=message;
    document.body.appendChild(t);
    setTimeout(()=>t.remove(), 6000);
  }

  page.querySelectorAll('[data-settings-form]').forEach(form => {
    form.addEventListener('submit', async e => {
      e.preventDefault();
      syncRichEditors(form);
      const submit=form.querySelector('[type="submit"]');
      if (submit?.disabled) return;
      const original = submit?.innerHTML || '';
      if(submit){ submit.disabled=true; submit.innerHTML='<i class="fa-solid fa-circle-notch fa-spin"></i> Salvando...'; }

      try{
        const body = new FormData(form);
        const token = String(body.get('_csrf') || body.get('csrf') || '');
        if (token) { body.set('_csrf', token); body.set('csrf', token); }
        const endpointPath = String(form.getAttribute('action') || 'configuracoes_api.php').trim();
        const data = window.PanelAPI
          ? await window.PanelAPI.request(endpointPath,{method:'POST',body,form})
          : await (async()=>{
              const response=await fetch(endpointPath,{method:'POST',body,credentials:'same-origin',cache:'no-store'});
              const text=await response.text();
              let parsed={}; try{parsed=JSON.parse(text)}catch(_){}
              if(!response.ok || !parsed.ok) throw new Error(parsed.error || text.replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim().slice(0,500) || `Erro HTTP ${response.status}`);
              return parsed;
            })();

        toast(data.message || 'Configurações salvas.');
        if(data.reload){ setTimeout(()=>window.location.reload(),650); }
      }catch(err){
        toast(err?.message || 'Erro ao salvar.',true);
      } finally {
        if(submit){ submit.disabled=false; submit.innerHTML=original; }
      }
    });

    form.addEventListener('reset', () => setTimeout(() => {
      form.querySelectorAll('[data-rich-editor]').forEach(editor => {
        const target=document.getElementById(editor.dataset.target || '');
        if(target) editor.innerHTML=target.defaultValue || '';
      });
    },0));
  });
})();
