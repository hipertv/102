(() => {
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const state = window.WEBSTREAM_NOTICES_ADMIN || { rows: [], csrf: '' };
  const modal = $('#noticeModal');
  const form = $('#noticeForm');
  const editor = $('#noticeEditor');
  const bodyField = $('#noticeBodyHtml');
  const toastWrap = $('#noticeToastWrap');

  if (!modal || !form || !editor || !bodyField) return;

  const rowById = (id) => state.rows.find((row) => Number(row.id) === Number(id)) || null;

  const toast = (message, type = 'success') => {
    const item = document.createElement('div');
    item.className = `notice-toast ${type}`;
    item.textContent = message;
    toastWrap?.appendChild(item);
    requestAnimationFrame(() => item.classList.add('show'));
    setTimeout(() => {
      item.classList.remove('show');
      setTimeout(() => item.remove(), 240);
    }, 3800);
  };

  const openModal = () => {
    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('modal-open');
  };

  const closeModal = () => {
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('modal-open');
  };

  const localDate = (date) => {
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth()+1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
  };

  const resetForm = () => {
    form.reset();
    $('#noticeId').value = '0';
    $('#noticeModalTitle').textContent = 'Adicionar';
    $('#noticeSortOrder').value = '0';
    $('#noticeColor').value = 'blue';
    editor.innerHTML = '';
    bodyField.value = '';
    const now = new Date();
    const until = new Date(now.getTime() + 30 * 86400000);
    $('#noticeVisibleFrom').value = localDate(now);
    $('#noticeVisibleUntil').value = localDate(until);
    const listRadio = form.querySelector('input[name="placement"][value="list"]');
    if (listRadio) listRadio.checked = true;
  };

  const fillForm = (id) => {
    const row = rowById(id);
    if (!row) return;
    form.reset();
    $('#noticeId').value = row.id;
    $('#noticeModalTitle').textContent = 'Editar';
    $('#noticeTitle').value = row.title || '';
    editor.innerHTML = row.body_html || '';
    bodyField.value = row.body_html || '';
    $('#noticeSortOrder').value = row.sort_order ?? 0;
    $('#noticeColor').value = row.color || 'blue';
    $('#noticeVisibleFrom').value = row.visible_from_input || '';
    $('#noticeVisibleUntil').value = row.visible_until_input || '';
    const placement = form.querySelector(`input[name="placement"][value="${CSS.escape(row.placement || 'list')}"]`);
    if (placement) placement.checked = true;
  };

  const post = async (data) => {
    data.set('_csrf', state.csrf || '');
    const response = await fetch('avisos_api.php', { method: 'POST', body: data, credentials: 'same-origin' });
    const json = await response.json().catch(() => ({ ok: false, error: 'Resposta inválida do servidor.' }));
    if (!json.ok) throw new Error(json.error || 'Não foi possível concluir a operação.');
    return json;
  };

  $('#addNoticeBtn')?.addEventListener('click', () => {
    resetForm();
    openModal();
    setTimeout(() => $('#noticeTitle')?.focus(), 60);
  });

  $$('[data-edit-notice]').forEach((button) => {
    button.addEventListener('click', (event) => {
      event.preventDefault();
      fillForm(button.dataset.editNotice);
      openModal();
    });
  });

  $$('[data-notice-close]').forEach((button) => button.addEventListener('click', closeModal));
  modal.addEventListener('click', (event) => { if (event.target === modal) closeModal(); });
  document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && modal.classList.contains('open')) closeModal(); });

  $$('[data-editor-command]').forEach((button) => {
    button.addEventListener('click', () => {
      editor.focus();
      document.execCommand(button.dataset.editorCommand, false);
    });
  });

  $('#noticeBlockFormat')?.addEventListener('change', (event) => {
    editor.focus();
    document.execCommand('formatBlock', false, event.target.value);
  });

  $('[data-editor-link]')?.addEventListener('click', () => {
    const url = window.prompt('Cole o link (https://...)');
    if (!url) return;
    if (!/^(https?:\/\/|mailto:|tel:)/i.test(url.trim())) {
      toast('Use um endereço iniciado por http://, https://, mailto: ou tel:.', 'error');
      return;
    }
    editor.focus();
    document.execCommand('createLink', false, url.trim());
  });

  $$('[data-notice-actions]').forEach((button) => {
    button.addEventListener('click', (event) => {
      event.stopPropagation();
      const menu = document.querySelector(`[data-notice-menu="${button.dataset.noticeActions}"]`);
      $$('.notice-actions-menu').forEach((item) => { if (item !== menu) item.classList.remove('open'); });
      menu?.classList.toggle('open');
    });
  });
  document.addEventListener('click', () => $$('.notice-actions-menu').forEach((menu) => menu.classList.remove('open')));

  $$('[data-delete-notice]').forEach((button) => {
    button.addEventListener('click', async () => {
      if (!window.confirm('Excluir este aviso permanentemente?')) return;
      const data = new FormData();
      data.set('action', 'delete');
      data.set('id', button.dataset.deleteNotice || '0');
      try {
        const result = await post(data);
        toast(result.message || 'Aviso excluído.');
        setTimeout(() => window.location.reload(), 500);
      } catch (error) {
        toast(error.message || 'Erro ao excluir aviso.', 'error');
      }
    });
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    bodyField.value = editor.innerHTML.trim();
    if (!editor.textContent.trim()) {
      toast('Informe a descrição do aviso.', 'error');
      editor.focus();
      return;
    }
    const submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    const oldHtml = submit.innerHTML;
    submit.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Salvando';
    const data = new FormData(form);
    data.set('action', 'save');
    try {
      const result = await post(data);
      toast(result.message || 'Aviso salvo.');
      closeModal();
      setTimeout(() => window.location.reload(), 500);
    } catch (error) {
      toast(error.message || 'Erro ao salvar aviso.', 'error');
      submit.disabled = false;
      submit.innerHTML = oldHtml;
    }
  });
})();
