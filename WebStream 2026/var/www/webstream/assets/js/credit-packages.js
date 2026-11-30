(() => {
  const root = document.querySelector('[data-credit-packages-page]');
  if (!root) return;

  const pageMode = root.dataset.creditPackagesPage;
  const csrf = root.dataset.csrf || window.WEBSTREAM_CREDIT_PACKAGES?.csrf || '';
  const packages = Array.isArray(window.WEBSTREAM_CREDIT_PACKAGES?.packages) ? window.WEBSTREAM_CREDIT_PACKAGES.packages : [];
  const toastWrap = document.getElementById('creditToastWrap');
  const money = (value) => Number(value || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  const pkgById = (id) => packages.find(p => Number(p.id) === Number(id));

  function toast(message, type = 'success') {
    if (!toastWrap) { alert(message); return; }
    const el = document.createElement('div');
    el.className = `credit-toast ${type}`;
    el.textContent = message;
    toastWrap.appendChild(el);
    requestAnimationFrame(() => el.classList.add('show'));
    setTimeout(() => { el.classList.remove('show'); setTimeout(() => el.remove(), 220); }, 3800);
  }

  async function post(url, data) {
    data.set('_csrf', csrf);
    const response = await fetch(url, { method: 'POST', body: data, credentials: 'same-origin' });
    const json = await response.json();
    if (!json.ok) throw new Error(json.error || 'Não foi possível concluir a operação.');
    return json;
  }

  if (pageMode === 'admin') {
    const modal = document.getElementById('creditPackageModal');
    const form = document.getElementById('creditPackageForm');
    const idField = document.getElementById('creditPackageId');
    const creditsField = document.getElementById('creditPackageCredits');
    const priceField = document.getElementById('creditPackageUnitPrice');
    const statusField = document.getElementById('creditPackageStatus');
    const orderField = document.getElementById('creditPackageSortOrder');
    const preview = document.getElementById('creditPackageTotalPreview');
    const modalTitle = document.getElementById('creditPackageModalTitle');

    const updatePreview = () => { if (preview) preview.textContent = money(Number(creditsField?.value || 0) * Number(priceField?.value || 0)); };
    creditsField?.addEventListener('input', updatePreview);
    priceField?.addEventListener('input', updatePreview);

    const openModal = (item = null) => {
      form?.reset();
      if (item) {
        idField.value = item.id;
        creditsField.value = item.credits;
        priceField.value = item.unit_price;
        statusField.value = item.status || 'active';
        orderField.value = item.sort_order || 0;
        modalTitle.textContent = 'Editar Pacote';
      } else {
        idField.value = '0';
        statusField.value = 'active';
        orderField.value = String((packages.length + 1) * 10);
        modalTitle.textContent = 'Adicionar Pacote';
      }
      updatePreview();
      modal?.classList.add('open');
      modal?.setAttribute('aria-hidden', 'false');
      setTimeout(() => creditsField?.focus(), 80);
    };
    const closeModal = () => { modal?.classList.remove('open'); modal?.setAttribute('aria-hidden', 'true'); };

    document.getElementById('creditPackageAdd')?.addEventListener('click', () => openModal());
    document.querySelectorAll('[data-credit-modal-close]').forEach(btn => btn.addEventListener('click', closeModal));
    modal?.addEventListener('click', e => { if (e.target === modal) closeModal(); });

    document.querySelectorAll('[data-package-edit]').forEach(btn => btn.addEventListener('click', e => {
      e.preventDefault();
      openModal(pkgById(btn.dataset.packageEdit));
    }));

    document.querySelectorAll('[data-package-actions]').forEach(btn => btn.addEventListener('click', e => {
      e.stopPropagation();
      const menu = document.querySelector(`[data-package-menu="${btn.dataset.packageActions}"]`);
      document.querySelectorAll('.credit-actions-menu').forEach(x => { if (x !== menu) x.classList.remove('open'); });
      menu?.classList.toggle('open');
    }));
    document.addEventListener('click', () => document.querySelectorAll('.credit-actions-menu').forEach(x => x.classList.remove('open')));

    form?.addEventListener('submit', async e => {
      e.preventDefault();
      const submit = form.querySelector('[type="submit"]');
      if (submit?.disabled) return;
      submit.disabled = true;
      const old = submit.innerHTML;
      submit.textContent = 'Salvando...';
      const data = new FormData(form);
      data.set('action', Number(idField.value) > 0 ? 'update' : 'create');
      try {
        const json = await post('pacote-creditos_api.php', data);
        toast(json.message || 'Pacote salvo.');
        setTimeout(() => location.reload(), 500);
      } catch (err) {
        toast(err.message || 'Erro ao salvar pacote.', 'error');
        submit.disabled = false;
        submit.innerHTML = old;
      }
    });

    document.querySelectorAll('[data-package-toggle]').forEach(btn => btn.addEventListener('click', async () => {
      const data = new FormData(); data.set('action', 'toggle'); data.set('id', btn.dataset.packageToggle);
      try { const json = await post('pacote-creditos_api.php', data); toast(json.message); setTimeout(() => location.reload(), 450); }
      catch (err) { toast(err.message, 'error'); }
    }));

    document.querySelectorAll('[data-package-delete]').forEach(btn => btn.addEventListener('click', async () => {
      if (!confirm('Excluir este pacote de créditos?')) return;
      const data = new FormData(); data.set('action', 'delete'); data.set('id', btn.dataset.packageDelete);
      try { const json = await post('pacote-creditos_api.php', data); toast(json.message); setTimeout(() => location.reload(), 450); }
      catch (err) { toast(err.message, 'error'); }
    }));
  }

  if (pageMode === 'purchase') {
    const modal = document.getElementById('creditBuyModal');
    const title = document.getElementById('creditBuyTitle');
    const summary = document.getElementById('creditBuySummary');
    const confirmBtn = document.getElementById('creditBuyConfirm');
    let selected = null;
    const close = () => { modal?.classList.remove('open'); modal?.setAttribute('aria-hidden', 'true'); selected = null; };
    document.querySelectorAll('[data-credit-buy-close]').forEach(btn => btn.addEventListener('click', close));
    modal?.addEventListener('click', e => { if (e.target === modal) close(); });

    document.querySelectorAll('[data-buy-package]').forEach(btn => btn.addEventListener('click', () => {
      selected = pkgById(btn.dataset.buyPackage);
      if (!selected) return;
      title.textContent = `${Number(selected.credits).toLocaleString('pt-BR')} Créditos`;
      summary.textContent = `${money(selected.unit_price)} por crédito • Total ${money(selected.total_amount)}`;
      modal?.classList.add('open');
      modal?.setAttribute('aria-hidden', 'false');
    }));

    confirmBtn?.addEventListener('click', async () => {
      if (!selected || confirmBtn.disabled) return;
      confirmBtn.disabled = true;
      const old = confirmBtn.textContent;
      confirmBtn.textContent = 'Criando pedido...';
      const data = new FormData();
      data.set('action', 'create_order');
      data.set('package_id', selected.id);
      try {
        const json = await post('comprar-creditos_api.php', data);
        close();
        toast(json.message || 'Pedido criado.');
        setTimeout(() => location.reload(), 650);
      } catch (err) {
        toast(err.message || 'Erro ao criar pedido.', 'error');
      } finally {
        confirmBtn.disabled = false;
        confirmBtn.textContent = old;
      }
    });
  }
})();
