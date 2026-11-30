(() => {
  const page = document.querySelector('.automatic-tests-page');
  if (!page) return;

  const toast = document.getElementById('automaticToast');
  const showToast = (message, type='success') => {
    if (!toast) return;
    toast.className = `automatic-toast show ${type}`;
    toast.textContent = message;
    clearTimeout(showToast.timer);
    showToast.timer = setTimeout(() => { toast.className = 'automatic-toast'; }, 3200);
  };

  const copy = async (value) => {
    try {
      await navigator.clipboard.writeText(value);
    } catch (_) {
      const el = document.createElement('textarea');
      el.value = value;
      el.style.position = 'fixed';
      el.style.opacity = '0';
      document.body.appendChild(el);
      el.select();
      document.execCommand('copy');
      el.remove();
    }
  };


  document.querySelectorAll('[data-copy-url]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const input = btn.closest('.auto-url-row')?.querySelector('[data-auto-url]');
      if (!input) return;
      await copy(input.value);
      const span = btn.querySelector('span');
      const old = span?.textContent || '';
      if (span) span.textContent = 'URL Copiada!';
      showToast('URL copiada para a área de transferência.');
      setTimeout(() => { if (span) span.textContent = old; }, 1400);
    });
  });

  document.querySelectorAll('[data-regenerate-plan]').forEach(btn => {
    btn.addEventListener('click', async () => {
      if (!confirm('Gerar uma nova URL? A URL atual deixará de funcionar.')) return;
      const planId = btn.dataset.regeneratePlan;
      btn.disabled = true;
      btn.classList.add('loading');
      try {
        const body = new URLSearchParams();
        body.set('action','regenerate');
        body.set('plan_id',planId);
        body.set('_csrf',page.dataset.csrf || '');
        const res = await fetch('teste-botbot_api.php',{method:'POST',body,credentials:'same-origin'});
        const json = await res.json();
        if (!json.ok) throw new Error(json.error || 'Não foi possível gerar uma nova URL.');
        const input = btn.closest('.auto-plan')?.querySelector('[data-auto-url]');
        if (input) input.value = json.url;
        showToast(json.message || 'Nova URL gerada.');
      } catch (e) {
        showToast(e.message || 'Erro ao gerar nova URL.','error');
      } finally {
        btn.disabled = false;
        btn.classList.remove('loading');
      }
    });
  });
})();
