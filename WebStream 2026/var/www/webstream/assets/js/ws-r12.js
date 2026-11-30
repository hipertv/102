(()=>{'use strict';
 window.ws12Toast=(message,error=false)=>{if(!message)return;document.querySelectorAll('.ws12-toast').forEach(n=>n.remove());const el=document.createElement('div');el.className='ws12-toast'+(error?' is-error':'');el.setAttribute('role',error?'alert':'status');const text=document.createElement('span');text.textContent=message;const close=document.createElement('button');close.type='button';close.textContent='×';close.setAttribute('aria-label','Fechar aviso');close.onclick=()=>el.remove();el.append(text,close);document.body.append(el);setTimeout(()=>el.remove(),6500);};
 try{const saved=JSON.parse(sessionStorage.getItem('ws12.confirmed')||'null');sessionStorage.removeItem('ws12.confirmed');if(saved&&saved.path===location.pathname&&Date.now()-saved.at<10000)window.ws12Toast(saved.text);}catch(_){}
 const flash=document.querySelector('[data-ws12-flash],.ws3-notice[role="status"]');if(flash)window.ws12Toast(flash.textContent);
 // Existing features publish confirmed outcomes in their own feedback elements.
 // Observe these messages rather than assuming a submitted action succeeded.
 const selectors='.settings-toast,.account-toast,#toastWrap .toast,[data-ws-feedback],.official-client-toast';
 let last='',lastAt=0;
 const show=node=>{if(!(node instanceof Element))return;const items=[...(node.matches(selectors)?[node]:[]),...node.querySelectorAll(selectors)];for(const item of items){const msg=item.textContent.trim();if(!msg||msg==='×'||(last===msg&&Date.now()-lastAt<2000))continue;last=msg;lastAt=Date.now();window.ws12Toast(msg,item.classList.contains('error')||item.classList.contains('toast-error'));}};
 new MutationObserver(records=>{for(const r of records){if(r.target instanceof Element&&r.target.closest('.ws12-toast'))continue;for(const n of r.addedNodes)show(n.nodeType===3?n.parentElement:n);}}).observe(document.body,{childList:true,subtree:true});
})();
