(()=>{'use strict';
const root=document.getElementById('ws12Page'),form=document.getElementById('ws12Form'),out=document.getElementById('ws12Results'),status=document.getElementById('ws12Status');if(!root||!form||!out)return;
const xml=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&apos;'}[c]));
const title={jogos:'JOGOS DO DIA',placar:'PLACAR DO DIA',tabela:'TABELA DE PONTUAÇÃO',ufc:'UFC',filmes_series:'FILMES & SÉRIES'};
const lines=(s,max=29)=>{const words=String(s??'').split(/\s+/).filter(Boolean),r=[];let line='';for(const w of words){if((line+' '+w).trim().length>max&&line){r.push(line);line=w;}else line=(line+' '+w).trim();}if(line)r.push(line);return r.slice(0,2);};
let logo='';
async function loadLogo(path){if(!path)return;try{const r=await fetch(path,{credentials:'same-origin'});if(!r.ok)return;const blob=await r.blob();if(!['image/png','image/jpeg','image/webp'].includes(blob.type)||blob.size>2*1024*1024)return;logo=await new Promise((res,rej)=>{const fr=new FileReader();fr.onload=()=>res(fr.result);fr.onerror=rej;fr.readAsDataURL(blob);});}catch(e){}}
loadLogo(root.dataset.savedLogo||'');
document.getElementById('ws12SaveLogo')?.addEventListener('click',async()=>{const file=document.getElementById('ws12Logo')?.files?.[0];if(!file){status.textContent='Escolha uma logo primeiro.';return;}const fd=new FormData();fd.append('action','save_logo');fd.append('kind',root.dataset.kind);fd.append('_csrf',form.querySelector('[name=_csrf]').value);fd.append('logo',file);try{const r=await fetch('ws12-banners.php?kind='+encodeURIComponent(root.dataset.kind),{method:'POST',body:fd,credentials:'same-origin'});const data=await r.json();if(!r.ok||!data.ok)throw new Error(data.error||'Falha ao salvar logo.');root.dataset.savedLogo=data.logo;status.textContent=data.message;}catch(ex){status.textContent=ex.message;}});
document.getElementById('ws12Logo')?.addEventListener('change',async e=>{logo='';const f=e.target.files?.[0];if(!f)return;if(f.size>2*1024*1024||!['image/png','image/jpeg','image/webp'].includes(f.type)){status.textContent='Use logo PNG/JPEG/WebP até 2 MB.';e.target.value='';return;}logo=await new Promise((res,rej)=>{const fr=new FileReader();fr.onload=()=>res(fr.result);fr.onerror=rej;fr.readAsDataURL(f);});});
function makeSvg(kind,items,index,pages,theme){const themes={azul:['#071b48','#184fc8','#ffe575'],escuro:['#0b1423','#202b42','#70e6ff'],editorial:['#f5f8fc','#dbe7fa','#c39b1b']};const c=themes[theme]||themes.azul;const dark=theme==='editorial'?'#132b50':'#fff';const muted=theme==='editorial'?'#526783':'#aecdf8';const head=xml(title[kind]||'WEBSTREAM');let elements='';const count=items.length;const compact=count>7;const top=190;const step=compact?101:142;items.forEach((it,i)=>{let y=top+i*step;const row= i%2? (theme==='editorial'?'#fff':'#ffffff0b'):'transparent';elements+=`<rect x="40" y="${y-10}" width="1000" height="${step-8}" rx="14" fill="${row}"/>`;const t=lines(it.title,42);t.forEach((s,j)=>elements+=`<text x="68" y="${y+35+j*30}" fill="${dark}" font-size="${compact?25:32}" font-weight="700" font-family="Arial,sans-serif">${xml(s)}</text>`);const detail=String(it.detail||'').slice(0,72);elements+=`<text x="68" y="${y+(compact?76:97)}" font-size="${compact?20:23}" fill="${muted}" font-family="Arial,sans-serif">${xml(detail)}</text>`;});const bg=`<defs><linearGradient id="b" x1="0" x2="1" y1="0" y2="1"><stop stop-color="${c[0]}"/><stop offset="1" stop-color="${c[1]}"/></linearGradient></defs><rect width="1080" height="1350" fill="url(#b)"/>`;
return `<svg xmlns="http://www.w3.org/2000/svg" width="1080" height="1350" viewBox="0 0 1080 1350">${bg}<rect x="40" y="36" width="1000" height="6" fill="${c[2]}" rx="3"/><text x="55" y="115" font-size="52" fill="${dark}" font-family="Arial,sans-serif" font-weight="800">${head}</text><text x="55" y="151" font-size="24" fill="${muted}" font-family="Arial,sans-serif">WebStream · ${new Date().toLocaleDateString('pt-BR')} · Página ${index+1}/${pages}</text>${logo?`<image x="920" y="61" width="104" height="80" preserveAspectRatio="xMidYMid meet" href="${xml(logo)}"/>`:''}${elements}<rect x="40" y="1270" width="1000" height="2" fill="${c[2]}" opacity=".6"/><text x="55" y="1310" font-size="20" fill="${muted}" font-family="Arial,sans-serif">Informações consultadas na fonte selecionada · Confira antes de publicar</text></svg>`;}
form.addEventListener('submit',async e=>{e.preventDefault();const button=form.querySelector('[type=submit]');button.disabled=true;out.replaceChildren();status.textContent='Consultando dados...';try{const fd=new FormData(form);const r=await fetch('ws12-banners.php?kind='+encodeURIComponent(root.dataset.kind),{method:'POST',body:fd,credentials:'same-origin',headers:{Accept:'application/json'}});const payload=await r.json();if(!r.ok||!payload.ok)throw new Error(payload.error||'Consulta falhou.');const items=payload.items||[];if(!items.length){status.textContent='A fonte não retornou conteúdos nesta seleção. Nenhuma arte fictícia foi gerada.';return;}const theme=document.getElementById('ws12Theme').value;const pages=payload.svgs?.length||Math.ceil(items.length/10);let urls=[];for(let i=0;i<pages;i++){const svg=payload.svgs?.[i]||makeSvg(root.dataset.kind,items.slice(i*10,(i+1)*10),i,pages,theme);const blob=new Blob([svg],{type:'image/svg+xml;charset=utf-8'});const url=URL.createObjectURL(blob);urls.push(url);const article=document.createElement('article');article.className='ws12-result';const img=document.createElement('img');img.src=url;img.alt='Banner '+(i+1);const a=document.createElement('a');a.className='ws12-download';a.href=url;a.download=`webstream-${root.dataset.kind}-${i+1}.svg`;a.textContent='Baixar banner '+(i+1)+' (SVG)';article.append(img,a);out.append(article);}status.textContent=`${items.length} conteúdos reais consultados; ${pages} banner(s) gerados. ${payload.notice||''}`;}catch(ex){status.textContent=ex.message||'Não foi possível gerar os banners.';}finally{button.disabled=false;}});

if(root.dataset.kind!=='ufc'){
  const theme=document.getElementById('ws12Theme');
  if(theme){theme.value='azul';theme.disabled=true;}
  const date=form.querySelector('[name=date]');
  if(date){
    date.disabled=true;
    date.title='A atualização usa a data atual no fuso configurado.';
  }
  const note=document.createElement('p');
  note.textContent='Ative esta categoria no painel para consultar a fonte '
    +'automaticamente a cada 15 minutos. Gerar agora salva sua seleção e '
    +'atualiza imediatamente. Os banners ficam disponíveis aqui.';
  form.prepend(note);

  (async()=>{
    const fd=new FormData();
    fd.append('action','latest');
    fd.append('kind',root.dataset.kind);
    fd.append('_csrf',form.querySelector('[name=_csrf]').value);
    try{
      const response=await fetch(
        'ws12-banners.php?kind='+encodeURIComponent(root.dataset.kind),
        {method:'POST',body:fd,credentials:'same-origin'}
      );
      const data=await response.json();
      if(!response.ok||!data.ok)throw Error(data.error||'Falha na consulta.');
      for(const [key,value] of Object.entries(data.config||{})){
        const field=form.elements.namedItem(key);
        if(field&&'value' in field)field.value=String(value);
      }
      for(const [index,svg] of (data.svgs||[]).entries()){
        const url=URL.createObjectURL(
          new Blob([svg],{type:'image/svg+xml;charset=utf-8'})
        );
        const article=document.createElement('article');
        article.className='ws12-result';
        const img=document.createElement('img');
        img.src=url;img.alt='Banner '+(index+1);
        const link=document.createElement('a');
        link.className='ws12-download';
        link.href=url;
        link.download=`webstream-${root.dataset.kind}-${index+1}.svg`;
        link.textContent='Baixar banner '+(index+1);
        article.append(img,link);out.append(article);
      }
      status.textContent=data.notice||'Selecione a fonte e use Gerar agora.';
    }catch(error){status.textContent=error.message;}
  })();
}
})();
