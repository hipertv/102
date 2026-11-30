(function(){
    'use strict';

    const cfg = window.WEBSTREAM_DASHBOARD_REAL || {};

    const refreshServersBtn =
        document.getElementById('refreshServersBtn');

    const modal =
        document.getElementById('dashboardTestModal');

    const closeTopBtn =
        document.getElementById('closeGeneratedTestTop');

    const closeBtn =
        document.getElementById('closeGeneratedTest');

    const copyAndCloseBtn =
        document.getElementById('copyAndCloseGeneratedTest');

    const templateEl =
        document.getElementById('generatedTemplateMessage');

    let generatedData = null;
    let reloading = false;

    function openModal(){
        if (!modal) return;

        modal.classList.add('open');
        modal.setAttribute(
            'aria-hidden',
            'false'
        );

        document.body.style.overflow =
            'hidden';
    }

    function closeAndRefresh(){
        if (reloading){
            return;
        }

        reloading = true;

        if (modal){
            modal.classList.remove('open');
            modal.setAttribute(
                'aria-hidden',
                'true'
            );
        }

        document.body.style.overflow = '';

        /*
         * Sem toast, sem alerta e sem texto "atualizando".
         * Apenas recarrega silenciosamente para renovar os dados
         * exibidos pelo Dashboard.
         */
        window.location.reload();
    }

    if (closeTopBtn){
        closeTopBtn.addEventListener(
            'click',
            closeAndRefresh
        );
    }

    if (closeBtn){
        closeBtn.addEventListener(
            'click',
            closeAndRefresh
        );
    }

    if (modal){
        modal.addEventListener(
            'click',
            function(event){
                if (event.target === modal){
                    closeAndRefresh();
                }
            }
        );
    }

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

        cfg.csrf = String(
            json.csrf
        );

        return cfg.csrf;
    }

    async function post(
        url,
        data,
        timeoutMs,
        csrfRetried
    ){
        const body =
            new URLSearchParams();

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
            typeof AbortController
                !== 'undefined'
                    ? new AbortController()
                    : null;

        const timer = controller
            ? setTimeout(
                function(){
                    controller.abort();
                },
                Number(
                    timeoutMs || 5500
                )
            )
            : null;

        let response;

        try{
            response = await fetch(
                url,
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
                && error.name
                    === 'AbortError'
            ){
                const seconds = Math.max(
                    1,
                    Math.round(
                        Number(timeoutMs || 5500) / 1000
                    )
                );

                throw new Error(
                    'O servidor demorou mais de '
                    + seconds
                    + ' segundos para responder. Confira a última linha no XUI antes de tentar novamente; a operação pode ter sido concluída.'
                );
            }

            throw error;
        }finally{
            if (timer){
                clearTimeout(timer);
            }
        }

        const raw =
            await response.text();

        let json = null;

        try{
            json = JSON.parse(
                String(raw || '')
                    .replace(
                        /^\uFEFF/,
                        ''
                    )
                    .trim()
            );
        }catch(error){
            const clean =
                String(raw || '')
                    .replace(
                        /<[^>]*>/g,
                        ' '
                    )
                    .replace(
                        /\s+/g,
                        ' '
                    )
                    .trim();

            throw new Error(
                clean
                    ? 'PHP: '
                        + clean.slice(
                            0,
                            600
                        )
                    : 'O PHP não retornou uma resposta válida.'
            );
        }

        if (
            response.status === 419
            && !csrfRetried
        ){
            await refreshCsrf();

            data.csrf =
                cfg.csrf;

            return post(
                url,
                data,
                timeoutMs,
                true
            );
        }

        if (
            !response.ok
            || !json.ok
        ){
            throw new Error(
                json.error
                || 'Falha na operação.'
            );
        }

        return json;
    }

    async function syncServers(){
        if (!refreshServersBtn){
            return;
        }

        refreshServersBtn.disabled =
            true;

        const original =
            refreshServersBtn.innerHTML;

        refreshServersBtn.innerHTML =
            '<i class="fa-solid fa-circle-notch fa-spin"></i>';

        try{
            await post(
                'servidores_api.php',
                {
                    csrf:cfg.csrf,
                    action:'sync_all'
                },
                12000
            );

            /*
             * Atualização silenciosa.
             */
            window.location.reload();
        }catch(error){
            alert(
                error.message
            );

            refreshServersBtn.disabled =
                false;

            refreshServersBtn.innerHTML =
                original;
        }
    }

    if (refreshServersBtn){
        refreshServersBtn.addEventListener(
            'click',
            syncServers
        );
    }

    function showGenerated(test){
        generatedData =
            test || {};

        templateEl.textContent =
            String(
                generatedData.template
                || ''
            );

        /*
         * O modal só é aberto AGORA:
         * depois do XUIONE confirmar que o teste foi criado.
         */
        openModal();
        templateEl.focus();
        templateEl.scrollTop = 0;
    }

    document
        .querySelectorAll(
            '.quick-test-generate'
        )
        .forEach(function(button){
            button.addEventListener(
                'click',
                async function(){
                    if (button.dataset.creditBlocked === '1' || cfg.canGenerateTest === false) {
                        alert('Você precisa ter pelo menos 1 crédito para realizar um Teste Rápido.');
                        return;
                    }

                    if (
                        button.classList
                            .contains('loading')
                    ){
                        return;
                    }

                    button.classList.add(
                        'loading'
                    );

                    button.disabled =
                        true;

                    /*
                     * Não altera o texto para "Gerando..."
                     * e não abre modal de carregamento.
                     */
                    try{
                        const json =
                            await post(
                                'dashboard_api.php',
                                {
                                    csrf:
                                        cfg.csrf,
                                    action:
                                        'generate_test',
                                    plan_id:
                                        button.dataset.planId
                                },
                                20000
                            );

                        showGenerated(
                            json.test
                            || {}
                        );
                    }catch(error){
                        /*
                         * Falha não abre o modal de template.
                         * Apenas informa o motivo.
                         */
                        alert(
                            error.message
                        );

                        button.disabled = button.dataset.creditBlocked === '1';

                        button.classList.remove(
                            'loading'
                        );
                    }
                }
            );
        });

    async function copyText(
        value
    ){
        const text =
            String(value || '');

        if (!text){
            return false;
        }

        try{
            await navigator.clipboard
                .writeText(text);

            return true;
        }catch(error){
            const temp =
                document.createElement(
                    'textarea'
                );

            temp.value = text;

            temp.style.position =
                'fixed';

            temp.style.opacity =
                '0';

            document.body
                .appendChild(temp);

            temp.select();

            const copied =
                document.execCommand(
                    'copy'
                );

            temp.remove();

            return Boolean(
                copied
            );
        }
    }

    if (copyAndCloseBtn){
        copyAndCloseBtn.addEventListener(
            'click',
            async function(){
                if (
                    copyAndCloseBtn.disabled
                ){
                    return;
                }

                copyAndCloseBtn.disabled =
                    true;

                const original =
                    copyAndCloseBtn.innerHTML;

                const copied =
                    await copyText(
                        templateEl.textContent
                    );

                if (!copied){
                    copyAndCloseBtn.disabled =
                        false;

                    copyAndCloseBtn.innerHTML =
                        original;

                    alert(
                        'Não foi possível copiar os dados.'
                    );

                    return;
                }

                /*
                 * Não mostra "Copiado" nem "Atualizando".
                 * Copia e já fecha/recarrega.
                 */
                closeAndRefresh();
            }
        );
    }


    /* =========================================================
       CLIENTES REAIS DO(S) SERVIDOR(ES)
    ========================================================= */
    const clientStatsSource =
        document.getElementById('clientRealSource');

    const clientStatIds = {
        sub: {
            active:'clientsSubActive',
            inactive:'clientsSubInactive',
            total:'clientsSubTotal',
            connections:'clientsSubConnections'
        },
        own: {
            active:'clientsOwnActive',
            inactive:'clientsOwnInactive',
            total:'clientsOwnTotal',
            connections:'clientsOwnConnections'
        },
        total: {
            active:'clientsTotalActive',
            inactive:'clientsTotalInactive',
            total:'clientsTotalTotal',
            connections:'clientsTotalConnections'
        }
    };

    let loadingClientStats = false;

    function dashboardNumber(value){
        if (value === null || value === undefined || typeof value === 'boolean' || String(value).trim() === '') return '—';
        const number = Number(value);
        if (!Number.isFinite(number) || number < 0) return '—';

        try{
            return number.toLocaleString('pt-BR');
        }catch(error){
            return String(number);
        }
    }

    function setDashboardText(id, value){
        const element = document.getElementById(id);

        if (element){
            element.textContent = dashboardNumber(value);
        }
    }

    function renderClientBucket(key, data){
        const ids = clientStatIds[key];

        if (!ids){
            return;
        }

        data = data || {};

        setDashboardText(ids.active, data.active);
        setDashboardText(ids.inactive, data.inactive);
        setDashboardText(ids.total, data.total);
        setDashboardText(ids.connections, data.connections);
    }

    function renderExpiringClients(items){
        const container =
            document.getElementById('dashboardExpiringRows');

        if (!container){
            return;
        }

        container.innerHTML = '';

        if (!Array.isArray(items) || items.length === 0){
            const empty = document.createElement('div');
            empty.className = 'expiring-empty';
            empty.textContent =
                'Nenhum cliente nesse período.';
            container.appendChild(empty);
            return;
        }

        items.forEach(function(item){
            const row = document.createElement('div');
            row.className = 'expiring-row';

            const user = document.createElement('span');
            user.className = 'expiring-user';
            user.textContent = String(
                item.username || '-'
            );

            const expiry = document.createElement('span');
            expiry.className = 'expiring-date';
            expiry.textContent = String(
                item.expires_at || '-'
            );

            const action = document.createElement('a');
            action.className = 'expiring-action';
            action.href = 'clientes.php';
            action.textContent = String(
                item.status || 'Abrir'
            );

            if (String(item.status || '') === 'Vencido'){
                action.classList.add('expired');
            }

            row.appendChild(user);
            row.appendChild(expiry);
            row.appendChild(action);
            container.appendChild(row);
        });
    }

    function updateNewClientsChart(chartData){
        if (typeof Chart === 'undefined' || typeof Chart.getChart !== 'function') return;
        const chart = Chart.getChart('newClientsChart');
        if (!chart) return;
        const data = chartData || {};
        chart.data.labels = Array.isArray(data.labels) ? data.labels : [];
        if (chart.data.datasets && chart.data.datasets[0]) chart.data.datasets[0].data = Array.isArray(data.current) ? data.current : [];
        if (chart.data.datasets && chart.data.datasets[1]) chart.data.datasets[1].data = Array.isArray(data.previous) ? data.previous : [];
        chart.update('none');
    }

    function setStatsRefreshState(loading){
        document
            .querySelectorAll('.client-stats-refresh')
            .forEach(function(icon){
                icon.classList.toggle('loading', Boolean(loading));
            });
    }

    function clearClientStats(){
        ['own','sub','total'].forEach(function(key){ renderClientBucket(key, null); });
        setDashboardText('dashboardNewClients30', null);
        setDashboardText('dashboardExpiringClients', null);
        updateNewClientsChart(null);
    }

    async function loadRealClientStats(){
        if (loadingClientStats){
            return;
        }

        loadingClientStats = true;
        clearClientStats();
        setStatsRefreshState(true);

        if (clientStatsSource){
            clientStatsSource.classList.remove('error');
            clientStatsSource.textContent =
                'Atualizando cadastro do painel e conexões ao vivo...';
        }

        try{
            const json = await post(
                'dashboard_api.php',
                {
                    csrf:cfg.csrf,
                    action:'stats'
                },
                35000
            );

            if (!json.stats || typeof json.stats !== 'object') throw new Error('Resumo indisponível.');
            const stats = json.stats;

            renderClientBucket('sub', stats.sub);
            renderClientBucket('own', stats.own);
            renderClientBucket('total', stats.total);

            setDashboardText(
                'dashboardNewClients30',
                stats.new_30_days
            );

            setDashboardText(
                'dashboardExpiringClients',
                stats.expiring_window
            );

            renderExpiringClients(
                stats.expiring_clients
            );

            updateNewClientsChart(
                stats.new_clients_chart
            );

            if (clientStatsSource){
                const servers = json.servers || {};
                const ok = Number(servers.ok || 0);
                const total = Number(servers.total || 0);
                const errors = Number(servers.errors || 0);

                clientStatsSource.classList.toggle('error', errors > 0);
                clientStatsSource.textContent = json.message ||
                    ('Cadastro deste painel; conexões ao vivo de ' + ok + ' de ' + total + ' servidor(es).');
            }
        }catch(error){
            clearClientStats();
            const expiringRows =
                document.getElementById('dashboardExpiringRows');

            if (expiringRows){
                expiringRows.innerHTML = '';
                const empty = document.createElement('div');
                empty.className = 'expiring-empty error';
                empty.textContent = 'Não foi possível carregar a lista.';
                expiringRows.appendChild(empty);
            }

            if (clientStatsSource){
                clientStatsSource.classList.add('error');
                clientStatsSource.textContent =
                    'Não foi possível carregar os clientes reais: '
                    + (error && error.message
                        ? error.message
                        : 'erro desconhecido');
            }
        }finally{
            loadingClientStats = false;
            setStatsRefreshState(false);
        }
    }

    document
        .querySelectorAll('.client-stats-refresh')
        .forEach(function(icon){
            icon.setAttribute('role', 'button');
            icon.setAttribute('tabindex', '0');

            const run = function(){
                loadRealClientStats();
            };

            icon.addEventListener('click', run);
            icon.addEventListener(
                'keydown',
                function(event){
                    if (
                        event.key === 'Enter'
                        || event.key === ' '
                    ){
                        event.preventDefault();
                        run();
                    }
                }
            );
        });

    const resellerStatIds = {
        sub: {
            active:'resellersSubActive',
            inactive:'resellersSubInactive',
            total:'resellersSubTotal'
        },
        own: {
            active:'resellersOwnActive',
            inactive:'resellersOwnInactive',
            total:'resellersOwnTotal'
        },
        total: {
            active:'resellersTotalActive',
            inactive:'resellersTotalInactive',
            total:'resellersTotalTotal'
        }
    };

    let loadingResellerStats = false;
    const resellerStatsSource = document.getElementById('resellerRealSource');

    function renderResellerBucket(key, data){
        const ids = resellerStatIds[key];
        if (!ids) return;
        data = data || {};
        setDashboardText(ids.active, data.active);
        setDashboardText(ids.inactive, data.inactive);
        setDashboardText(ids.total, data.total);
    }

    function updateNewResellersChart(chartData){
        if (typeof Chart === 'undefined' || typeof Chart.getChart !== 'function') return;
        const chart = Chart.getChart('newResellersChart');
        if (!chart) return;
        const data = chartData || {};
        chart.data.labels = Array.isArray(data.labels) ? data.labels : [];
        if (chart.data.datasets && chart.data.datasets[0]) chart.data.datasets[0].data = Array.isArray(data.current) ? data.current : [];
        if (chart.data.datasets && chart.data.datasets[1]) chart.data.datasets[1].data = Array.isArray(data.previous) ? data.previous : [];
        chart.update('none');
    }

    function setResellerRefreshState(loading){
        document.querySelectorAll('.reseller-stats-refresh').forEach(function(icon){
            icon.classList.toggle('loading', Boolean(loading));
        });
    }

    function clearResellerStats(){
        ['own','sub','total'].forEach(function(key){ renderResellerBucket(key, null); });
        setDashboardText('dashboardNewResellers30', null);
        updateNewResellersChart(null);
    }

    async function loadRealResellerStats(){
        if (loadingResellerStats) return;
        loadingResellerStats = true;
        clearResellerStats();
        setResellerRefreshState(true);
        if (resellerStatsSource){ resellerStatsSource.classList.remove('error'); resellerStatsSource.textContent = 'Atualizando revendas deste painel...'; }

        try{
            const json = await post(
                'dashboard_api.php',
                {
                    csrf:cfg.csrf,
                    action:'reseller_stats'
                },
                15000
            );

            if (!json.stats || typeof json.stats !== 'object') throw new Error('Resumo indisponível.');
            const stats = json.stats;
            renderResellerBucket('sub', stats.sub);
            renderResellerBucket('own', stats.own);
            renderResellerBucket('total', stats.total);
            setDashboardText('dashboardNewResellers30', stats.new_30_days);
            updateNewResellersChart(stats.new_resellers_chart);
            if (resellerStatsSource) resellerStatsSource.textContent = 'Revendas cadastradas neste painel.';
        }catch(error){
            clearResellerStats();
            if (resellerStatsSource){ resellerStatsSource.classList.add('error'); resellerStatsSource.textContent = 'Não foi possível atualizar as revendas.'; }
            console.error('Falha ao carregar revendas reais do dashboard:', error);
        }finally{
            loadingResellerStats = false;
            setResellerRefreshState(false);
        }
    }

    document.querySelectorAll('.reseller-stats-refresh').forEach(function(icon){
        icon.setAttribute('role','button');
        icon.setAttribute('tabindex','0');
        const run = function(){ loadRealResellerStats(); };
        icon.addEventListener('click', run);
        icon.addEventListener('keydown', function(event){
            if (event.key === 'Enter' || event.key === ' '){
                event.preventDefault();
                run();
            }
        });
    });

    loadRealClientStats();
    loadRealResellerStats();

})();


/* R45 - automatic server sync every 5 minutes */
(function(){
    const cfg = window.WEBSTREAM_DASHBOARD_REAL || {};
    const btn = document.getElementById('refreshServersBtn');
    if (!btn || !cfg.csrf) return;
    async function autoSyncServers(){
        if (document.hidden || document.querySelector('.quick-test-generate.loading, #dashboardTestModal.open')) return;
        try{
            const body = new URLSearchParams();
            body.append('csrf', cfg.csrf);
            body.append('action','sync_all');
            const response = await fetch('servidores_api.php',{
                method:'POST',
                headers:{'Content-Type':'application/x-www-form-urlencoded'},
                body:body.toString(),
                credentials:'same-origin'
            });
            const json = await response.json().catch(()=>null);
            if(json && json.ok){
                window.location.reload();
            }
        }catch(e){}
    }
    setInterval(autoSyncServers,300000);
})();
