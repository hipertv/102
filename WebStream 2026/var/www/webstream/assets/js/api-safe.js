(() => {
  'use strict';

  function stripHtml(input) {
    const raw = String(input || '').trim();
    if (!raw) return '';
    try {
      const doc = new DOMParser().parseFromString(raw, 'text/html');
      doc.querySelectorAll('style,script,noscript,template').forEach(n => n.remove());
      const title = (doc.querySelector('title')?.textContent || '').trim();
      const body = (doc.body?.textContent || '').replace(/\s+/g, ' ').trim();
      return (body || title || raw).slice(0, 500);
    } catch (_) {
      return raw.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 500);
    }
  }

  function normalizeCsrf(body) {
    if (!(body instanceof FormData)) return body;
    const a = String(body.get('_csrf') || '').trim();
    const b = String(body.get('csrf') || '').trim();
    const token = a || b;
    if (token) {
      if (!a) body.set('_csrf', token);
      if (!b) body.set('csrf', token);
    }
    return body;
  }

  async function read(response) {
    const text = await response.text();
    let data = null;
    if (text.trim()) {
      try { data = JSON.parse(text); } catch (_) { data = null; }
    }
    if (data && typeof data === 'object') return data;

    const plain = stripHtml(text);
    const status = Number(response.status || 0);
    let message = plain;
    if (!message) {
      if (status === 401 || status === 419) message = 'Sua sessão expirou. Atualize a página e tente novamente.';
      else if (status === 403) message = 'Acesso negado para esta ação.';
      else if (status >= 500) message = `Erro interno do servidor (HTTP ${status}).`;
      else if (status >= 400) message = `A solicitação falhou (HTTP ${status}).`;
      else message = 'O servidor respondeu sem dados. Atualize a página e tente novamente.';
    }
    return { ok: false, error: message, http_status: status, invalid_json: true };
  }

  function formEndpoint(form) {
    if (!form || typeof form.getAttribute !== 'function') return '';
    const action = String(form.getAttribute('action') || '').trim();
    return action || '';
  }

  /**
   * R33: protege contra DOM clobbering.
   *
   * Campos HTML com name/id como "action", "url" ou "endpoint" podem virar
   * propriedades do formulário/window em alguns navegadores. Quando um desses
   * elementos era enviado por engano ao fetch, a URL virava literalmente
   * "[object HTMLInputElement]". Aqui recuperamos o action real do formulário
   * antes de montar a URL.
   */
  function coerceUrl(input, options = {}) {
    let value = input;

    if (typeof Element !== 'undefined' && value instanceof Element) {
      const own = String(
        value.getAttribute?.('data-endpoint') ||
        value.getAttribute?.('formaction') ||
        ''
      ).trim();
      const fromForm = formEndpoint(value.form || value.closest?.('form'));
      const fieldValue = typeof value.value === 'string' ? value.value.trim() : '';
      value = own || fromForm || (/\.php(?:[?#].*)?$/i.test(fieldValue) ? fieldValue : '');
    } else if (value && typeof value === 'object') {
      if (typeof value.href === 'string' && value.href.trim()) value = value.href;
      else if (typeof value.url === 'string' && value.url.trim()) value = value.url;
      else if (typeof value.endpoint === 'string' && value.endpoint.trim()) value = value.endpoint;
    }

    let raw = typeof value === 'string' ? value.trim() : '';

    // Segunda camada de recuperação: usa o formulário do botão que disparou a ação.
    if (!raw || /^\[object\s+HTML/i.test(raw)) {
      const explicitForm = options.form;
      const activeForm = document.activeElement?.form || document.activeElement?.closest?.('form');
      const settingsForm = document.querySelector('[data-settings-page] form[data-settings-form]');
      raw = formEndpoint(explicitForm) || formEndpoint(activeForm) || formEndpoint(settingsForm);
    }

    // Em páginas de Configurações, o endpoint padrão é único e conhecido.
    if (!raw && document.querySelector('[data-settings-page]')) {
      raw = 'configuracoes_api.php';
    }

    return raw;
  }

  function resolve(url, options = {}) {
    const raw = coerceUrl(url, options);
    if (!raw) return '';
    try {
      const baseValue = window.PANEL_BASE_PATH || document.querySelector('base')?.href || '/';
      const base = String(baseValue || '/');
      const absoluteBase = /^https?:\/\//i.test(base)
        ? base
        : new URL(base, location.origin + '/').toString();
      return new URL(raw, absoluteBase).toString();
    } catch (_) {
      return raw;
    }
  }

  async function request(url, options = {}) {
    const opts = { credentials: 'same-origin', cache: 'no-store', ...options };
    if (opts.body instanceof FormData) normalizeCsrf(opts.body);
    opts.headers = { 'X-Requested-With': 'XMLHttpRequest', ...(opts.headers || {}) };

    const rawUrl = coerceUrl(url, opts);
    if (!rawUrl) {
      throw new Error('Não foi possível identificar a API desta página. Atualize os arquivos do painel e tente novamente.');
    }

    const resolvedUrl = resolve(rawUrl, opts);
    const response = await fetch(resolvedUrl, opts);
    const data = await read(response);
    if (!response.ok || !data?.ok) {
      let message = data?.error || `Falha ao salvar (HTTP ${response.status || 0}).`;
      if (response.status === 404) {
        const endpoint = (() => {
          try { return decodeURIComponent(new URL(resolvedUrl).pathname.split('/').pop() || resolvedUrl); }
          catch (_) { return rawUrl; }
        })();
        message = `Arquivo do painel não encontrado (${endpoint}). Atualize os arquivos da correção completa.`;
      }
      const err = new Error(message);
      err.status = response.status || 0;
      err.data = data;
      err.endpoint = rawUrl;
      throw err;
    }
    return data;
  }

  window.PanelAPI = { read, request, resolve, normalizeCsrf, stripHtml, coerceUrl };
})();
