/* WEBSTREAM R4: operação opcional, consciente e reversível de ocultar catálogo. */
(()=>{
  'use strict';
  const btn=document.getElementById('wsR4DisablePackages');
  if(!btn) return;
  btn.addEventListener('click',async ()=>{
    const count=Number(btn.dataset.count||0);
    if(!count) return;
    const ok=window.confirm(`Esta ação vai DESATIVAR ${count} pacote(s) ativo(s) deste painel.\n\nEles deixarão de aparecer na página Comprar Créditos.\nNão serão apagados: você poderá reativá-los depois.\nPedidos e histórico permanecem intactos.\n\nDeseja continuar?`);
    if(!ok) return;
    const word=window.prompt('Confirme digitando DESATIVAR (maiúsculas):');
    if(word!=='DESATIVAR') return;
    const cfg=window.WEBSTREAM_CREDIT_PACKAGES||{};
    if(!cfg.csrf){window.alert('Sessão não encontrada. Atualize a página.');return;}
    btn.disabled=true;
    try{
      const body=new URLSearchParams({action:'disable_all',_csrf:String(cfg.csrf),confirmation:word});
      const response=await fetch('pacote-creditos_api.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body,credentials:'same-origin',cache:'no-store'});
      const payload=await response.json();
      if(!response.ok||!payload.ok)throw new Error(payload.error||'Não foi possível desativar os pacotes.');
      window.alert(`${payload.affected||0} pacote(s) desativado(s). Nenhum pacote foi excluído.`);
      window.location.reload();
    }catch(error){window.alert(error.message||'Falha de comunicação.');btn.disabled=false;}
  });
})();
