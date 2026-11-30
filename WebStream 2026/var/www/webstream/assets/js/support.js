(() => {
  'use strict';
  const cfg = window.WEBSTREAM_SUPPORT || {};
  const input = document.getElementById('supportMessageInput');
  const send = document.getElementById('sendSupportMessage');
  const messages = document.getElementById('supportMessages');

  const post = async (action, extra = {}) => {
    const body = new FormData();
    body.set('action', action);
    body.set('_csrf', cfg.csrf || '');
    Object.entries(extra).forEach(([k,v]) => body.set(k, String(v)));
    const res = await fetch('tickets_api.php', {method:'POST',body,credentials:'same-origin',cache:'no-store'});
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Não foi possível concluir a ação.');
    return data;
  };

  const scrollBottom = () => { if (messages) messages.scrollTop = messages.scrollHeight; };
  scrollBottom();

  async function sendMessage(){
    if (!input || !send || send.disabled) return;
    const text = input.value.trim();
    if (!text) return;
    send.disabled = true;
    try {
      await post('send', {thread_id:cfg.threadId || 0, body:text});
      input.value = '';
      window.location.reload();
    } catch (e) {
      alert(e.message);
      send.disabled = false;
    }
  }
  send?.addEventListener('click', sendMessage);
  input?.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey){ e.preventDefault(); sendMessage(); }
  });

  document.querySelectorAll('[data-ticket-status]').forEach(btn => {
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      try { await post('status',{thread_id:cfg.threadId||0,status:btn.dataset.ticketStatus||''}); window.location.reload(); }
      catch(e){ alert(e.message); btn.disabled=false; }
    });
  });

  document.getElementById('deleteAllTickets')?.addEventListener('click', async () => {
    if (!confirm('Excluir permanentemente todos os tickets e mensagens?')) return;
    try { await post('delete_all'); window.location.href='tickets.php'; } catch(e){ alert(e.message); }
  });
})();
