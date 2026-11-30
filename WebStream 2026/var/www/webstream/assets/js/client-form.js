(function(){
    'use strict';

    const cfg = window.WEBSTREAM_CLIENT_FORM || {};

    const form = document.getElementById('clientForm');
    const serverSelect = document.getElementById('clientServerId');
    const planSelect = document.getElementById('clientPlanId');
    const details = document.getElementById('clientCreateDetails');
    const username = document.getElementById('clientUsername');
    const password = document.getElementById('clientPassword');
    const price = document.getElementById('clientPrice');
    const generateUsernameBtn = document.getElementById('generateClientUsername');
    const generatePasswordBtn = document.getElementById('generateClientPassword');
    const saveBtn = document.getElementById('saveClientBtn');

    const createdModal = document.getElementById('createdClientModal');
    const createdTemplate = document.getElementById('createdClientTemplateMessage');
    const closeCreatedTop = document.getElementById('closeCreatedClientTop');
    const closeCreated = document.getElementById('closeCreatedClient');
    const copyCloseCreated = document.getElementById('copyCloseCreatedClient');

    let createdSuccessfully = false;

    function randomText(length){
        const chars =
            'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

        let result = '';

        if (
            window.crypto
            && window.crypto.getRandomValues
        ){
            const values =
                new Uint32Array(length);

            window.crypto.getRandomValues(values);

            for (let i = 0; i < length; i++){
                result += chars[
                    values[i] % chars.length
                ];
            }

            return result;
        }

        for (let i = 0; i < length; i++){
            result += chars[
                Math.floor(
                    Math.random() * chars.length
                )
            ];
        }

        return result;
    }

    if (generateUsernameBtn){
        generateUsernameBtn.addEventListener(
            'click',
            function(){
                username.value = randomText(10);
            }
        );
    }

    if (generatePasswordBtn){
        generatePasswordBtn.addEventListener(
            'click',
            function(){
                password.value = randomText(10);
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

        cfg.csrf = String(json.csrf);

        const hidden =
            form.querySelector(
                'input[name="csrf"]'
            );

        if (hidden){
            hidden.value = cfg.csrf;
        }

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
                Number(timeoutMs || 8000)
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
            const clean =
                String(raw || '')
                    .replace(/<[^>]*>/g,' ')
                    .replace(/\s+/g,' ')
                    .trim();

            throw new Error(
                clean
                    ? 'PHP: ' + clean.slice(0,600)
                    : 'O PHP não retornou JSON.'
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

    async function loadPlans(){
        if (
            !serverSelect
            || !planSelect
            || cfg.isEdit
        ){
            return;
        }

        const serverId =
            serverSelect.value;

        planSelect.innerHTML =
            '<option value="">Carregando...</option>';

        planSelect.disabled = true;
        details.hidden = true;

        if (!serverId){
            planSelect.innerHTML =
                '<option value="">Selecione primeiro o servidor</option>';
            return;
        }

        try{
            const json = await api(
                {
                    csrf:cfg.csrf,
                    action:'plans_for_server',
                    server_id:serverId
                },
                4000
            );

            planSelect.innerHTML =
                '<option value="">Selecione</option>';

            (json.plans || [])
                .forEach(function(plan){
                    const option =
                        document.createElement('option');

                    option.value = String(plan.id);

                    option.textContent =
                        String(plan.name)
                        + ' • '
                        + String(plan.connections)
                        + ' conexão(ões)'
                        + ' • R$ '
                        + Number(plan.price || 0)
                            .toLocaleString(
                                'pt-BR',
                                {
                                    minimumFractionDigits:2,
                                    maximumFractionDigits:2
                                }
                            );

                    option.dataset.price =
                        String(plan.price || 0);

                    planSelect.appendChild(option);
                });

            planSelect.disabled = false;
        }catch(error){
            planSelect.innerHTML =
                '<option value="">Falha ao carregar planos</option>';

            alert(error.message);
        }
    }

    if (serverSelect && !cfg.isEdit){
        serverSelect.addEventListener(
            'change',
            loadPlans
        );
    }

    if (planSelect && !cfg.isEdit){
        planSelect.addEventListener(
            'change',
            function(){
                const selected =
                    planSelect.options[
                        planSelect.selectedIndex
                    ];

                if (!planSelect.value){
                    details.hidden = true;
                    return;
                }

                details.hidden = false;

                if (price && !price.value){
                    price.value =
                        String(
                            selected.dataset.price
                            || ''
                        );
                }

                if (!username.value){
                    username.value = randomText(10);
                }

                if (!password.value){
                    password.value = randomText(10);
                }
            }
        );
    }

    function formDataObject(){
        const data = {};

        new FormData(form)
            .forEach(function(value,key){
                data[key] = value;
            });

        data.csrf = cfg.csrf;
        data.action = cfg.isEdit
            ? 'save_client'
            : 'create_client';

        return data;
    }

    if (form){
        form.addEventListener(
            'submit',
            async function(event){
                event.preventDefault();

                if (!form.reportValidity()){
                    return;
                }

                saveBtn.disabled = true;

                const old =
                    saveBtn.innerHTML;

                saveBtn.innerHTML =
                    '<i class="fa-solid fa-circle-notch fa-spin"></i> Salvando';

                try{
                    const json = await api(
                        formDataObject(),
                        9000
                    );

                    if (cfg.isEdit){
                        window.location.href =
                            'clientes.php';
                        return;
                    }

                    createdSuccessfully = true;

                    createdTemplate.textContent =
                        String(json.template || '');

                    createdModal.classList.add('open');
                    createdModal.setAttribute(
                        'aria-hidden',
                        'false'
                    );

                    createdTemplate.focus();
                    document.body.classList.add(
                        'modal-open'
                    );
                }catch(error){
                    alert(error.message);

                    saveBtn.disabled = false;
                    saveBtn.innerHTML = old;
                }
            }
        );
    }

    function closeCreatedAndGo(){
        if (!createdSuccessfully){
            return;
        }

        window.location.href =
            'clientes.php';
    }

    if (closeCreatedTop){
        closeCreatedTop.addEventListener(
            'click',
            closeCreatedAndGo
        );
    }

    if (closeCreated){
        closeCreated.addEventListener(
            'click',
            closeCreatedAndGo
        );
    }

    if (copyCloseCreated){
        copyCloseCreated.addEventListener(
            'click',
            async function(){
                try{
                    await navigator.clipboard.writeText(
                        createdTemplate.textContent
                    );
                }catch(error){
                    const temp =
                        document.createElement('textarea');

                    temp.value =
                        createdTemplate.textContent;

                    document.body.appendChild(temp);
                    temp.select();
                    document.execCommand('copy');
                    temp.remove();
                }

                closeCreatedAndGo();
            }
        );
    }

})();
