(() => {
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];

  const root = $('.resellers-page');
  if (!root) return;

  const csrf = root.dataset.csrf;
  const modal = $('#resellerModal');
  const creditModal = $('#creditModal');
  const statsModal = $('#statsModal');
  const resellerForm = $('#resellerForm');
  const creditForm = $('#creditForm');
  const toastWrap = $('#toastWrap');
  const rows = window.WEBSTREAM_RESELLERS?.rows || [];
  const serverCheckboxes = () => $$('input[name="server_ids[]"]', resellerForm);

  let usernameRegex;
  try {
    usernameRegex = new RegExp('^[\\p{L}\\p{N}._-]{6,64}$', 'u');
  } catch (_) {
    usernameRegex = /^[A-Za-zÀ-ÖØ-öø-ÿ0-9._-]{6,64}$/;
  }

  const roleHasInfiniteCredits = () => {
    const select = $('#resellerRole');
    const option = select?.selectedOptions?.[0];
    return option?.dataset?.infiniteCredits === '1';
  };

  const updateCreditsMode = () => {
    const input = $('#resellerCredits');
    const unlimited = $('#resellerUnlimitedCredits');
    const field = $('#resellerCreditsField');
    const infinite = roleHasInfiniteCredits();
    if (!input || !field) return;

    field.classList.toggle('is-unlimited', infinite);
    input.required = !infinite;
    input.disabled = infinite;
    if (unlimited) unlimited.hidden = !infinite;

    const minimum = Math.max(0, Number(input.min || 0));
    if (!infinite && (!input.value || Number(input.value) < minimum)) {
      input.value = String(minimum);
    }
  };

  const updateServerPicker = () => {
    const boxes = serverCheckboxes();
    const selected = boxes.filter((box) => box.checked);
    const summary = $('#serverPickerSummary');
    const toggle = $('#selectAllServers');

    boxes.forEach((box) => {
      box.closest('.server-option')?.classList.toggle('selected', box.checked);
    });

    if (summary) {
      if (!boxes.length) summary.textContent = 'Nenhum servidor disponível.';
      else if (!selected.length) summary.textContent = 'Nenhum selecionado: serão usados todos os servidores liberados.';
      else if (selected.length === boxes.length) summary.textContent = `Todos os ${boxes.length} servidor(es) selecionados.`;
      else summary.textContent = `${selected.length} de ${boxes.length} servidor(es) selecionado(s).`;
    }

    if (toggle) {
      toggle.textContent = selected.length === boxes.length && boxes.length ? 'Limpar seleção' : 'Selecionar todos';
    }
  };

  const openModal = (m) => {
    if (!m) return;
    m.classList.add('open');
    m.setAttribute('aria-hidden', 'false');
    document.body.classList.add('modal-open');
  };

  const closeModal = (m) => {
    if (!m) return;
    m.classList.remove('open');
    m.setAttribute('aria-hidden', 'true');
    if (!document.querySelector('.reseller-modal.open')) {
      document.body.classList.remove('modal-open');
    }
  };

  const toast = (message, type = 'info') => {
    if(type === 'success'){try{sessionStorage.setItem('ws12.confirmed',JSON.stringify({text:message,path:location.pathname,at:Date.now()}));}catch(_){}}
    if (!toastWrap) {
      alert(message);
      return;
    }
    const item = document.createElement('div');
    item.className = `toast toast-${type}`;
    item.textContent = message;
    toastWrap.appendChild(item);
    requestAnimationFrame(() => item.classList.add('show'));
    setTimeout(() => {
      item.classList.remove('show');
      setTimeout(() => item.remove(), 260);
    }, 4200);
  };

  const setLoading = (form, loading) => {
    if (!form) return;
    form.dataset.submitting = loading ? '1' : '0';
    $$('button, input, select, textarea', form).forEach((el) => {
      if (el.type === 'hidden') return;
      if (el.dataset.keepEnabled === '1') return;
      if (el.classList.contains('allow-during-submit')) return;
      if (el.id === 'generatePassword') return;
      el.disabled = loading;
    });
    const saveBtn = $('[type="submit"]', form);
    if (saveBtn) {
      if (!saveBtn.dataset.defaultLabel) {
        saveBtn.dataset.defaultLabel = saveBtn.textContent.trim() || 'Salvar';
      }
      saveBtn.textContent = loading ? 'Salvando...' : saveBtn.dataset.defaultLabel;
    }
  };

  const randomPassword = () => {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%';
    const seed = new Uint32Array(16);
    crypto.getRandomValues(seed);
    return [...seed].map((n) => chars[n % chars.length]).join('');
  };

  const monthlyToggle = () => {
    const fields = $('#monthlyFields');
    const enabled = $('#monthlyEnabled')?.checked;
    if (fields) fields.style.display = enabled ? 'block' : 'none';
    const selectedType = resellerForm?.querySelector('input[name="monthly_type"]:checked')?.value || 'connection';
    const planSelect = $('#monthlyPlanSelect');
    if (planSelect) planSelect.style.display = enabled && selectedType === 'plan' ? 'flex' : 'none';
  };

  const getRow = (id) => rows.find((x) => Number(x.id) === Number(id)) || {};

  const resetResellerForm = () => {
    resellerForm.reset();
    $('#resellerId').value = '';
    $('#resellerCredits').value = String(Math.max(0, Number($('#resellerCredits').min || 0)));
    $('#resellerPassword').value = randomPassword();
    $('#passwordReq').style.display = 'inline';
    $('#resellerModalTitle').textContent = 'Adicionar Revenda';
    serverCheckboxes().forEach((box) => { box.checked = true; });
    updateServerPicker();
    $$('input[name^="dns["]', resellerForm).forEach((el) => { el.value = ''; });
    resellerForm.querySelectorAll('input[name="monthly_type"]').forEach((radio) => {
      radio.checked = radio.value === 'connection';
    });
    monthlyToggle();
    updateCreditsMode();
  };

  const fillResellerForm = (id) => {
    const r = getRow(id);
    resellerForm.reset();
    $('#resellerId').value = id;
    $('#resellerUsername').value = r.username || '';
    $('#resellerPassword').value = '';
    $('#passwordReq').style.display = 'none';
    $('#resellerRole').value = r.permission_role_id || '';
    $('#resellerCredits').value = (r.credits ?? Math.max(0, Number($('#resellerCredits').min || 0)));
    const fields = ['customer_name', 'email', 'telegram', 'whatsapp', 'monthly_plan_id', 'monthly_value', 'monthly_extra', 'monthly_due_date', 'monthly_due_time', 'recurrence_days', 'reload_credits', 'min_connections_charge', 'max_clients', 'deactivate_after_days'];
    fields.forEach((key) => {
      const el = resellerForm.elements[key];
      if (el) el.value = r[key] ?? '';
    });
    resellerForm.elements.monthly_enabled.checked = Number(r.monthly_enabled) === 1;
    resellerForm.querySelectorAll('input[name="monthly_type"]').forEach((radio) => {
      radio.checked = radio.value === (r.monthly_type || 'connection');
    });
    if (resellerForm.elements.master_reseller_id) {
      resellerForm.elements.master_reseller_id.value = r.master_reseller_id || 0;
    }
    const selectedServerIds = Array.isArray(r.server_ids) ? r.server_ids.map(Number) : [];
    serverCheckboxes().forEach((box) => {
      box.checked = !selectedServerIds.length || selectedServerIds.includes(Number(box.value));
    });
    updateServerPicker();
    try {
      const dns = JSON.parse(r.dns_json || '{}');
      Object.entries(dns || {}).forEach(([key, value]) => {
        const input = resellerForm.querySelector(`input[name="dns[${String(key)}]"]`);
        if (input) input.value = value ?? '';
      });
    } catch (_) {}
    $('#resellerModalTitle').textContent = 'Editar Revenda';
    monthlyToggle();
    updateCreditsMode();
  };

  const post = async (action, formData) => {
    formData.set('action', action);
    formData.set('_csrf', csrf);
    const response = await fetch('revendas_api.php', {
      method: 'POST',
      body: formData,
      credentials: 'same-origin'
    });
    const json = await response.json();
    if (!json.ok) throw new Error(json.error || 'Erro ao processar a solicitação.');
    return json;
  };

  $('#generatePassword')?.addEventListener('click', () => {
    $('#resellerPassword').value = randomPassword();
  });
  $('#monthlyEnabled')?.addEventListener('change', monthlyToggle);
  resellerForm.querySelectorAll('input[name="monthly_type"]').forEach((radio) => radio.addEventListener('change', monthlyToggle));
  $('#resellerRole')?.addEventListener('change', updateCreditsMode);
  serverCheckboxes().forEach((box) => box.addEventListener('change', updateServerPicker));
  $('#selectAllServers')?.addEventListener('click', () => {
    const boxes = serverCheckboxes();
    const allSelected = boxes.length > 0 && boxes.every((box) => box.checked);
    boxes.forEach((box) => { box.checked = !allSelected; });
    updateServerPicker();
  });
  monthlyToggle();
  updateCreditsMode();
  updateServerPicker();

  $('#addResellerBtn')?.addEventListener('click', () => {
    resetResellerForm();
    openModal(modal);
  });

  $$('[data-close-modal]').forEach((btn) => {
    btn.addEventListener('click', () => closeModal(btn.closest('.reseller-modal')));
  });

  $$('.reseller-modal').forEach((m) => {
    m.addEventListener('click', (event) => {
      if (event.target === m) closeModal(m);
    });
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      document.querySelectorAll('.reseller-modal.open').forEach(closeModal);
    }
  });

  $$('[data-edit]').forEach((btn) => {
    btn.addEventListener('click', (event) => {
      event.preventDefault();
      fillResellerForm(btn.dataset.edit);
      openModal(modal);
    });
  });

  $$('[data-credit]').forEach((btn) => {
    btn.addEventListener('click', (event) => {
      event.preventDefault();
      creditForm.reset();
      $('#creditResellerId').value = btn.dataset.credit;
      openModal(creditModal);
    });
  });

  $$('[data-actions]').forEach((btn) => {
    btn.addEventListener('click', (event) => {
      event.stopPropagation();
      const menu = $(`[data-menu="${btn.dataset.actions}"]`);
      $$('.action-menu').forEach((item) => {
        if (item !== menu) item.classList.remove('open');
      });
      menu?.classList.toggle('open');
    });
  });

  document.addEventListener('click', () => {
    $$('.action-menu').forEach((menu) => menu.classList.remove('open'));
  });

  resellerForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (resellerForm.dataset.submitting === '1') return;
    const username = $('#resellerUsername');
    if (username) {
      username.value = username.value.trim();
      if (!usernameRegex.test(username.value)) {
        toast('Usuário deve ter de 6 a 64 caracteres e usar somente letras, inclusive com acentos, números, ponto, traço ou sublinhado.', 'error');
        username.focus();
        return;
      }
    }
    const infiniteCredits = roleHasInfiniteCredits();
    const data = new FormData(resellerForm);
    if (infiniteCredits) data.set('credits', '0');
    const id = data.get('id');
    setLoading(resellerForm, true);
    try {
      const result = await post(id ? 'update' : 'create', data);
      let message = result.message || 'Salvo com sucesso.';
      if (result.sync?.errors?.length) {
        message += ' | Servidor: ' + result.sync.errors.join(' | ');
      }
      toast(message, result.sync?.errors?.length ? 'warning' : 'success');
      setTimeout(() => window.location.reload(), 700);
    } catch (error) {
      toast(error.message || 'Erro ao salvar a revenda.', 'error');
      setLoading(resellerForm, false);
      updateCreditsMode();
    }
  });

  creditForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (creditForm.dataset.submitting === '1') return;
    const data = new FormData(creditForm);
    setLoading(creditForm, true);
    try {
      const result = await post('add_credits', data);
      let message = result.message || 'Créditos adicionados.';
      if (result.warnings?.length) {
        message += ' | Aviso: ' + result.warnings.join(', ');
      }
      toast(message, result.warnings?.length ? 'warning' : 'success');
      setTimeout(() => window.location.reload(), 700);
    } catch (error) {
      toast(error.message || 'Erro ao adicionar créditos.', 'error');
      setLoading(creditForm, false);
    }
  });

  $$('[data-toggle]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const deactivating = (btn.textContent || '').trim().toLowerCase().includes('desativ');
      const question = deactivating
        ? 'Ao desativar esta revenda, todos os níveis e clientes abaixo dela também ficarão bloqueados até o painel superior ser liberado. Continuar?'
        : 'Ao liberar esta revenda, o sistema vai restaurar os níveis e clientes ativos da árvore. Bloqueios individuais serão mantidos. Continuar?';
      if (!confirm(question)) return;
      const data = new FormData();
      data.set('id', btn.dataset.toggle);
      try {
        const result = await post('toggle', data);
        toast(result.message || 'Situação alterada.', 'success');
        setTimeout(() => window.location.reload(), 600);
      } catch (error) {
        toast(error.message || 'Erro ao alterar situação.', 'error');
      }
    });
  });

  $$('[data-impersonate]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!confirm('Entrar no painel como esta revenda?')) return;
      const data = new FormData();
      data.set('id', btn.dataset.impersonate);
      try {
        await post('impersonate', data);
        window.location.href = 'dashboard.php';
      } catch (error) {
        toast(error.message || 'Não foi possível entrar como esta revenda.', 'error');
      }
    });
  });

  $$('[data-delete]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!confirm('Excluir esta revenda permanentemente?')) return;
      const data = new FormData();
      data.set('id', btn.dataset.delete);
      try {
        const result = await post('delete', data);
        toast(result.message || 'Revenda excluída.', 'success');
        setTimeout(() => window.location.reload(), 600);
      } catch (error) {
        toast(error.message || 'Erro ao excluir revenda.', 'error');
      }
    });
  });

  $$('[data-stats]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const content = $('#statsContent');
      content.innerHTML = '<div class="stats-loading">Carregando...</div>';
      openModal(statsModal);
      try {
        const response = await fetch(`revendas_api.php?action=stats&id=${encodeURIComponent(btn.dataset.stats)}`, {
          credentials: 'same-origin'
        });
        const json = await response.json();
        if (!json.ok) throw new Error(json.error || 'Erro ao buscar estatísticas.');
        if (!json.servers?.length) {
          content.innerHTML = '<div class="empty-state small"><strong>Nenhum servidor vinculado.</strong></div>';
          return;
        }
        content.innerHTML = json.servers.map((server) => `
          <div class="server-stat">
            <strong>${server.server}</strong>
            <div class="server-stat-grid">
              <span>Ativo: ${server.active}</span>
              <span>Ativos Subrevendas: ${server.sub_active}</span>
              <span>Total Ativo: ${server.total_active}</span>
              <span>Conexões: ${server.connections}</span>
              <span>Conexões Subrevendas: ${server.sub_connections}</span>
              <span>Total de Conexões: ${server.total_connections}</span>
              <span>Teste: ${server.tests}</span>
            </div>
          </div>
        `).join('');
      } catch (error) {
        content.innerHTML = `<div class="empty-state small"><strong>${error.message}</strong></div>`;
      }
    });
  });

  $('[data-reset-filters]')?.addEventListener('click', () => {
    window.location.href = 'revendas.php';
  });
})();
