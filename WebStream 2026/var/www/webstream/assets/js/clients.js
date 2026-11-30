(function(){
    'use strict';

    const cfg = window.WEBSTREAM_CLIENTS || {};
    const paidPlans = Array.isArray(cfg.paidPlans)
        ? cfg.paidPlans
        : [];

    const templateModal =
        document.getElementById('clientTemplateModal');

    const templateText =
        document.getElementById('clientTemplateTextMessage');

    const copyTemplateBtn =
        document.getElementById('copyClientTemplate');

    const renewModal =
        document.getElementById('clientRenewModal');

    const renewTitle =
        document.getElementById('renewModalTitle');

    const renewClientId =
        document.getElementById('renewClientId');

    const renewServerId =
        document.getElementById('renewServerId');

    const renewAction =
        document.getElementById('renewAction');

    const renewPlanSelect =
        document.getElementById('renewPlanSelect');

    const confirmRenewBtn =
        document.getElementById('confirmRenewClient');

    const officialToast =
        document.getElementById('officialClientToast');

    const officialToastText =
        document.getElementById('officialClientToastText');

    const officialToastClose =
        document.getElementById('officialClientToastClose');

    let officialToastTimer = null;

    function showOfficialToast(message){
        if (!officialToast){
            return;
        }

        if (officialToastTimer){
            clearTimeout(officialToastTimer);
        }

        officialToastText.textContent =
            String(message || 'Concluído');

        officialToast.classList.add('show');
        officialToast.setAttribute(
            'aria-hidden',
            'false'
        );

        officialToastTimer = setTimeout(
            function(){
                hideOfficialToast();
            },
            2600
        );
    }

    function hideOfficialToast(){
        if (!officialToast){
            return;
        }

        officialToast.classList.remove('show');
        officialToast.setAttribute(
            'aria-hidden',
            'true'
        );
    }

    if (officialToastClose){
        officialToastClose.addEventListener(
            'click',
            hideOfficialToast
        );
    }

    function openModal(modal){
        if (!modal) return;

        modal.classList.add('open');
        modal.setAttribute('aria-hidden','false');
        document.body.classList.add('modal-open');
    }

    function closeModal(modal){
        if (!modal) return;

        modal.classList.remove('open');
        modal.setAttribute('aria-hidden','true');

        if (!document.querySelector('.client-modal.open')){
            document.body.classList.remove('modal-open');
        }
    }

    document
        .querySelectorAll('[data-client-modal-close]')
        .forEach(function(button){
            button.addEventListener(
                'click',
                function(){
                    closeModal(
                        button.closest('.client-modal')
                    );
                }
            );
        });

    document
        .querySelectorAll('.client-modal')
        .forEach(function(modal){
            modal.addEventListener(
                'click',
                function(event){
                    if (event.target === modal){
                        closeModal(modal);
                    }
                }
            );
        });

    async function refreshCsrf(){
        const response = await fetch(
            'csrf_token.php',
            {
                method:'GET',
                credentials:'same-origin',
                cache:'no-store'
            }
        );

        const json = await response.json();

        if (
            !response.ok
            || !json.ok
            || !json.csrf
        ){
            throw new Error(
                json.error
                || 'Não foi possível renovar a sessão.'
            );
        }

        cfg.csrf = String(json.csrf);

        return cfg.csrf;
    }

    async function api(data, timeoutMs, retried){
        const body = new URLSearchParams();

        Object.entries(data)
            .forEach(function(entry){
                body.set(
                    entry[0],
                    entry[1] === undefined
                    || entry[1] === null
                        ? ''
                        : String(entry[1])
                );
            });

        const controller =
            typeof AbortController !== 'undefined'
                ? new AbortController()
                : null;

        const timer = controller
            ? setTimeout(
                function(){
                    controller.abort();
                },
                Number(timeoutMs || 7000)
            )
            : null;

        let response;

        try{
            response = await fetch(
                'clientes_api.php',
                {
                    method:'POST',
                    headers:{
                        'Content-Type':
                            'application/x-www-form-urlencoded;charset=UTF-8'
                    },
                    body:body.toString(),
                    credentials:'same-origin',
                    cache:'no-store',
                    signal:controller
                        ? controller.signal
                        : undefined
                }
            );
        }catch(error){
            if (
                error
                && error.name === 'AbortError'
            ){
                throw new Error(
                    'O servidor demorou demais para responder.'
                );
            }

            throw error;
        }finally{
            if (timer){
                clearTimeout(timer);
            }
        }

        const raw = await response.text();

        let json;

        try{
            json = JSON.parse(
                String(raw || '')
                    .replace(/^\uFEFF/,'')
                    .trim()
            );
        }catch(error){
            const clean = String(raw || '')
                .replace(/<[^>]*>/g,' ')
                .replace(/\s+/g,' ')
                .trim();

            throw new Error(
                clean
                    ? 'PHP: ' + clean.slice(0,600)
                    : 'O PHP não retornou uma resposta válida.'
            );
        }

        if (
            response.status === 419
            && !retried
        ){
            await refreshCsrf();

            data.csrf = cfg.csrf;

            return api(
                data,
                timeoutMs,
                true
            );
        }

        if (!response.ok || !json.ok){
            throw new Error(
                json.error || 'Falha na operação.'
            );
        }

        return json;
    }

    function reloadSilently(){
        window.location.reload();
    }

    document
        .querySelectorAll('.client-actions-btn')
        .forEach(function(button){
            button.addEventListener(
                'click',
                function(event){
                    event.stopPropagation();

                    const menu =
                        document.getElementById(
                            'clientActions'
                            + button.dataset.actionsId
                        );

                    document
                        .querySelectorAll('.client-actions-menu')
                        .forEach(function(other){
                            if (other !== menu){
                                other.classList.remove('open');
                            }
                        });

                    if (menu){
                        menu.classList.toggle('open');
                    }
                }
            );
        });

    document.addEventListener(
        'click',
        function(){
            document
                .querySelectorAll('.client-actions-menu')
                .forEach(function(menu){
                    menu.classList.remove('open');
                });
        }
    );

    document
        .querySelectorAll('.playlist-client-btn')
        .forEach(function(button){
            button.addEventListener(
                'click',
                async function(){
                    button.disabled = true;

                    try{
                        const json = await api(
                            {
                                csrf:cfg.csrf,
                                action:'template',
                                client_id:button.dataset.clientId
                            },
                            5000
                        );

                        templateText.textContent =
                            String(json.template || '');

                        openModal(templateModal);
                        templateText.focus();
                        templateText.scrollTop = 0;
                    }catch(error){
                        alert(error.message);
                    }finally{
                        button.disabled = false;
                    }
                }
            );
        });

    if (copyTemplateBtn){
        copyTemplateBtn.addEventListener(
            'click',
            async function(){
                try{
                    await navigator.clipboard.writeText(
                        templateText.textContent
                    );

                    const old =
                        copyTemplateBtn.innerHTML;

                    copyTemplateBtn.innerHTML =
                        '<i class="fa-solid fa-check"></i> Copiado';

                    setTimeout(function(){
                        copyTemplateBtn.innerHTML = old;
                    },1200);
                }catch(error){
                    alert('Não foi possível copiar.');
                }
            }
        );
    }

    function populateRenewPlans(serverId, allowTrials){
        renewPlanSelect.innerHTML =
            '<option value="">Selecione</option>';

        paidPlans
            .filter(function(plan){
                return Number(plan.server_id)
                    === Number(serverId) && (allowTrials || !Number(plan.is_test));
            })
            .forEach(function(plan){
                const option =
                    document.createElement('option');

                option.value =
                    String(plan.id);

                option.textContent =
                    String(plan.name)
                    + ' • R$ '
                    + Number(plan.price || 0)
                        .toLocaleString(
                            'pt-BR',
                            {
                                minimumFractionDigits:2,
                                maximumFractionDigits:2
                            }
                        );

                renewPlanSelect.appendChild(option);
            });
    }

    function openRenew(clientId, serverId, action, button){
        renewClientId.value = String(clientId);
        renewServerId.value = String(serverId);
        renewAction.value = action;
        const token = new Uint8Array(16);
        crypto.getRandomValues(token);
        renewAction.dataset.operation = Array.from(token, byte => byte.toString(16).padStart(2,'0')).join('');

        renewTitle.textContent =
            action === 'change_plan'
                ? 'Alterar Plano'
                : 'Renovar';

        confirmRenewBtn.innerHTML =
            action === 'change_plan'
                ? 'Alterar Plano <i class="fa-solid fa-arrow-right"></i>'
                : 'Renovar <i class="fa-solid fa-arrow-right"></i>';

        renewAction.dataset.version = button.dataset.version;
        populateRenewPlans(serverId, action === 'renew' && button.dataset.test === '1');
        openModal(renewModal);
    }

    document
        .querySelectorAll('.renew-client-btn')
        .forEach(function(button){
            button.addEventListener(
                'click',
                function(){
                    openRenew(
                        button.dataset.clientId,
                        button.dataset.serverId,
                        'renew', button
                    );
                }
            );
        });

    document
        .querySelectorAll('.change-plan-client-btn')
        .forEach(function(button){
            button.addEventListener(
                'click',
                function(){
                    openRenew(
                        button.dataset.clientId,
                        button.dataset.serverId,
                        'change_plan', button
                    );
                }
            );
        });

    if (confirmRenewBtn){
        confirmRenewBtn.addEventListener(
            'click',
            async function(){
                const planId =
                    renewPlanSelect.value;

                if (!planId){
                    alert('Selecione um plano.');
                    return;
                }

                confirmRenewBtn.disabled = true;

                try{
                    await api(
                        {
                            csrf:cfg.csrf,
                            action:renewAction.value,
                            operation:renewAction.dataset.operation,
                            version:renewAction.dataset.version,
                            client_id:renewClientId.value,
                            plan_id:planId
                        },
                        60000
                    );

                    reloadSilently();
                }catch(error){
                    alert(error.message);
                    confirmRenewBtn.disabled = false;
                }
            }
        );
    }

    document
        .querySelectorAll('.sync-client-btn')
        .forEach(function(button){
            button.addEventListener(
                'click',
                async function(){
                    button.disabled = true;

                    try{
                        await api(
                            {
                                csrf:cfg.csrf,
                                action:'sync',
                                client_id:button.dataset.clientId
                            },
                            60000
                        );

                        showOfficialToast('Concluído');

                        setTimeout(
                            function(){
                                reloadSilently();
                            },
                            850
                        );
                    }catch(error){
                        alert(error.message);
                        button.disabled = false;
                    }
                }
            );
        });

    document
        .querySelectorAll('.client-toggle-btn')
        .forEach(function(button){
            button.addEventListener(
                'click',
                async function(){
                    button.disabled = true;

                    try{
                        await api(
                            {
                                csrf:cfg.csrf,
                                action:button.dataset.action,
                                client_id:button.dataset.clientId
                            },
                            60000
                        );

                        reloadSilently();
                    }catch(error){
                        alert(error.message);
                        button.disabled = false;
                    }
                }
            );
        });

    document
        .querySelectorAll('.delete-client-btn')
        .forEach(function(button){
            button.addEventListener(
                'click',
                async function(){
                    const username =
                        button.dataset.username
                        || 'cliente';

                    if (
                        !confirm(
                            'Excluir "'
                            + username
                            + '" do XUIONE e do painel?'
                        )
                    ){
                        return;
                    }

                    button.disabled = true;

                    try{
                        await api(
                            {
                                csrf:cfg.csrf,
                                action:'delete',
                                client_id:button.dataset.clientId
                            },
                            60000
                        );

                        reloadSilently();
                    }catch(error){
                        alert(error.message);
                        button.disabled = false;
                    }
                }
            );
        });

    const cardsBtn = document.getElementById('clientsCardsBtn');
    const clientsTable = document.querySelector('.clients-table');
    if (cardsBtn && clientsTable) {
        cardsBtn.addEventListener('click', function () {
            const enabled = document.body.classList.toggle('clients-card-view');
            cardsBtn.innerHTML = enabled
                ? '<i class="fa-solid fa-table-list"></i> Mudar para Tabela'
                : '<i class="fa-solid fa-table-cells-large"></i> Mudar para Cards';
            cardsBtn.setAttribute('aria-pressed', enabled ? 'true' : 'false');
            try { localStorage.setItem('webstream.clientsView.r4', enabled ? 'cards' : 'table'); } catch(e) {}
        });
        // R4: inicia em Cards após troca da chave de preferência visual (referência enviada), com escolha de Tabela gravada separadamente.
        // Mantém botões, filtros, registros e os handlers originais intactos.
        try { if (localStorage.getItem('webstream.clientsView.r4') !== 'table') cardsBtn.click(); }
        catch(e) { cardsBtn.click(); }
    }

    // Exportação e importação agora usam ws-clients-csv.js, com filtros e confirmação.

})();
