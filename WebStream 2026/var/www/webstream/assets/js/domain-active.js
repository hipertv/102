document.addEventListener('DOMContentLoaded', function () {

    if (!window.location.pathname.includes('dominio.php')) {
        return;
    }

    const input = document.querySelector('[name="custom_host"]');

    if (!input) {
        return;
    }

    const domain = (input.value || '').trim();

    if (!domain) {
        return;
    }

    const form = input.closest('form');

    if (!form) {
        return;
    }

    const csrf =
        form.querySelector('[name="_csrf"]') ||
        document.querySelector('[name="_csrf"]');

    const card = document.createElement('div');

    card.className = 'domain-active-card';
    card.innerHTML = `
        <div class="domain-active-panel">
            <div class="domain-active-title">● DOMÍNIO PERSONALIZADO ATIVADO</div>
            <div class="domain-active-host">${escapeHtml(domain)}</div>
            <div class="domain-active-text">
                Este domínio está vinculado ao seu painel.
                Para cadastrar outro domínio, primeiro remova o atual.
                O endereço original <strong>*.webstream.com.br</strong>
                continuará funcionando normalmente.
            </div>
            <button type="button" id="webstreamRemoveCustomDomain">Remover domínio para trocar</button>
        </div>
    `;

    form.parentNode.insertBefore(card, form);

    /*
     * Enquanto existe domínio ativo,
     * não deixa cadastrar outro por cima.
     */
    form.style.display = 'none';

    const button =
        document.getElementById('webstreamRemoveCustomDomain');

    button.addEventListener('click', async function () {

        if (!confirm(
            `Deseja remover ${domain}?\n\n` +
            `Ele deixará de acessar este painel. ` +
            `O endereço original continuará funcionando.`
        )) {
            return;
        }

        button.disabled = true;
        button.textContent = 'Removendo...';

        try {

            const data = new FormData();

            data.append('action', 'clear_domain');

            if (csrf) {
                data.append('_csrf', csrf.value);
            }

            const response = await fetch(
                'configuracoes_api.php',
                {
                    method: 'POST',
                    body: data,
                    credentials: 'same-origin',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                }
            );

            const result = await response.json();

            if (!response.ok || !result.ok) {
                throw new Error(
                    result.error ||
                    result.message ||
                    'Não foi possível remover o domínio.'
                );
            }

            alert(
                'Domínio removido com sucesso! ' +
                'Agora você pode cadastrar outro.'
            );

            // O servidor conhece o endereço canônico deste dono. Não deduzir
            // o destino a partir de outros textos/domínios presentes na página.
            if (result.canonical_url) {
                let target = null;
                try { target = new URL(result.canonical_url, window.location.href); } catch (_) {}
                const canonical = target && (target.hostname === 'webstream.com.br' ||
                    /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.webstream\.com\.br$/i.test(target.hostname));
                if (canonical && target.protocol === 'https:' && !target.username && !target.password && !target.port &&
                    !target.search && !target.hash && target.pathname === '/dominio.php' &&
                    target.hostname !== window.location.hostname) {
                    window.location.assign(target.href);
                    return;
                }
            }
            window.location.reload();

        } catch (error) {

            alert(
                error.message ||
                'Erro ao remover domínio.'
            );

            button.disabled = false;
            button.textContent =
                'Remover domínio para trocar';
        }
    });

    function escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent = value;
        return div.innerHTML;
    }

});
