(() => {
    'use strict';

    const page = document.querySelector('.referral-page');
    if (!page) return;

    const csrf = page.dataset.csrf || window.WEBSTREAM_REFERRAL?.csrf || '';
    const toast = document.getElementById('referralToast');

    function showToast(message, type = 'success') {
        if (!toast) return;
        toast.textContent = message;
        toast.className = `referral-toast ${type} show`;
        clearTimeout(showToast.timer);
        showToast.timer = setTimeout(() => {
            toast.classList.remove('show');
        }, 3500);
    }

    async function post(action, data) {
        data.set('action', action);
        data.set('_csrf', csrf);
        data.set('csrf', csrf);
        if (window.PanelAPI) return window.PanelAPI.request('indicacao_api.php', { method: 'POST', body: data });
        const response = await fetch('indicacao_api.php', { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: data });
        const text = await response.text();
        let json = {}; try { json = JSON.parse(text); } catch (_) {}
        if (!response.ok || !json.ok) throw new Error(json.error || text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 500) || `Erro HTTP ${response.status}`);
        return json;
    }

    function markSaved(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('show');
        clearTimeout(el._timer);
        el._timer = setTimeout(() => el.classList.remove('show'), 2300);
    }

    document.querySelectorAll('[data-copy-tag]').forEach((button) => {
        button.addEventListener('click', async () => {
            const value = button.dataset.copyTag || '';
            try {
                await navigator.clipboard.writeText(value);
                showToast(`Tag ${value} copiada.`, 'success');
            } catch (_) {
                const temp = document.createElement('textarea');
                temp.value = value;
                document.body.appendChild(temp);
                temp.select();
                document.execCommand('copy');
                temp.remove();
                showToast(`Tag ${value} copiada.`, 'success');
            }
        });
    });

    document.querySelectorAll('[data-step-target]').forEach((button) => {
        button.addEventListener('click', () => {
            const input = document.getElementById(button.dataset.stepTarget || '');
            if (!input) return;
            const step = Number(button.dataset.step || 1);
            const min = input.min !== '' ? Number(input.min) : -Infinity;
            const max = input.max !== '' ? Number(input.max) : Infinity;
            const current = Number(input.value || 0);
            input.value = String(Math.min(max, Math.max(min, current + step)));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });

    const monthlyValueWrap = document.getElementById('monthlyValueWrap');
    const recurringSettings = document.getElementById('recurringSettings');
    const monthlyValueLabel = document.getElementById('monthlyValueLabel');
    const canMonthly = !!window.WEBSTREAM_REFERRAL?.canMonthly;

    function syncMonthlyUI() {
        const selected = document.querySelector('input[name="monthly_type"]:checked')?.value || 'none';
        document.querySelectorAll('.radio-card').forEach((label) => {
            const radio = label.querySelector('input[name="monthly_type"]');
            label.classList.toggle('selected', !!radio?.checked);
        });

        const enabled = canMonthly && selected !== 'none';
        if (monthlyValueWrap) monthlyValueWrap.style.display = enabled ? 'grid' : 'none';
        if (recurringSettings) recurringSettings.style.display = enabled ? 'block' : 'none';

        if (monthlyValueLabel) {
            const labels = {
                connection: 'Valor por Conexão <em>*</em>',
                fixed: 'Valor Fixo <em>*</em>',
                plan: 'Valor do Plano Mensalista <em>*</em>'
            };
            monthlyValueLabel.innerHTML = labels[selected] || 'Valor <em>*</em>';
        }
    }

    document.querySelectorAll('input[name="monthly_type"]').forEach((radio) => {
        radio.addEventListener('change', syncMonthlyUI);
    });
    syncMonthlyUI();

    const messageForm = document.getElementById('referralMessageForm');
    if (messageForm) {
        messageForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = new FormData(messageForm);
            const button = messageForm.querySelector('[type="submit"]');
            const status = document.getElementById('messageFormStatus');
            if (button?.disabled) return;
            if (button) {
                button.disabled = true;
                button.dataset.label = button.innerHTML;
                button.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Salvando...';
            }
            if (status) {
                status.textContent = '';
                status.className = 'form-status';
            }
            try {
                const result = await post('save_message', data);
                if (status) {
                    status.textContent = result.message || 'Mensagem salva.';
                    status.className = 'form-status success';
                }
                markSaved('messageSavedPill');
                showToast(result.message || 'Mensagem salva.', 'success');
            } catch (error) {
                if (status) {
                    status.textContent = error.message;
                    status.className = 'form-status error';
                }
                showToast(error.message, 'error');
            } finally {
                if (button) {
                    button.disabled = false;
                    button.innerHTML = button.dataset.label || '<i class="fa-solid fa-floppy-disk"></i> Salvar mensagem';
                }
            }
        });
    }

    const settingsForm = document.getElementById('referralSettingsForm');
    if (settingsForm) {
        settingsForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = new FormData(settingsForm);
            const button = settingsForm.querySelector('[type="submit"]');
            const status = document.getElementById('settingsFormStatus');
            if (button?.disabled) return;
            if (button) {
                button.disabled = true;
                button.dataset.label = button.innerHTML;
                button.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Salvando...';
            }
            if (status) {
                status.textContent = '';
                status.className = 'form-status';
            }
            try {
                const result = await post('save_settings', data);
                if (status) {
                    status.textContent = result.message || 'Configuração salva.';
                    status.className = 'form-status success';
                }
                if (result.url) {
                    const url = document.getElementById('referralUrl');
                    if (url) url.value = result.url;
                }
                markSaved('settingsSavedPill');
                showToast(result.message || 'Configuração salva.', 'success');
            } catch (error) {
                if (status) {
                    status.textContent = error.message;
                    status.className = 'form-status error';
                }
                showToast(error.message, 'error');
            } finally {
                if (button) {
                    button.disabled = false;
                    button.innerHTML = button.dataset.label || '<i class="fa-solid fa-floppy-disk"></i> Salvar configuração';
                }
            }
        });
    }

    const copyUrlButton = document.getElementById('copyReferralUrl');
    if (copyUrlButton) {
        copyUrlButton.addEventListener('click', async () => {
            const input = document.getElementById('referralUrl');
            if (!input) return;
            try {
                await navigator.clipboard.writeText(input.value);
            } catch (_) {
                input.focus();
                input.select();
                document.execCommand('copy');
                input.setSelectionRange(0, 0);
            }
            const label = copyUrlButton.querySelector('span');
            const original = label?.textContent || 'Copiar URL';
            if (label) label.textContent = 'Copiado!';
            showToast('Link de indicação copiado.', 'success');
            setTimeout(() => { if (label) label.textContent = original; }, 1800);
        });
    }
})();
