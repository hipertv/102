(function(){
    'use strict';

    const cfg = window.WEBSTREAM_SERVERS || {};

    const typeModal = document.getElementById('typeModal');
    const serverModal = document.getElementById('serverModal');

    const addBtn = document.getElementById('addServerBtn');
    const chooseXuioneBtn = document.getElementById('chooseXuioneBtn');
    const syncAllBtn = document.getElementById('syncAllBtn');

    const form = document.getElementById('serverForm');
    const serverId = document.getElementById('serverId');
    const baseUrl = document.getElementById('baseUrl');
    const apiKey = document.getElementById('apiKey');
    const apiVersion = document.getElementById('apiVersion');
    const renewHttpConsent = document.getElementById('renewHttpConsent');
    const testBtn = document.getElementById('testConnectionBtn');
    const resultBox = document.getElementById('connectionResult');
    const advanced = document.getElementById('advancedFields');
    const saveBtn = document.getElementById('saveServerBtn');

    const groupSelect = document.getElementById('resellerGroupId');
    const groupHelp = document.getElementById('groupHelp');

    const timezoneSelect = document.getElementById('timezone');
    const timezoneHelp = document.getElementById('timezoneHelp');

    const templateText = document.getElementById('templateText');
    const applyTemplateBtn = document.getElementById('applyTemplateBtn');

    const editSecretNote = document.getElementById('editSecretNote');
    const modalTitle = document.getElementById('serverModalTitle');

    let lastConnection = null;
    let returnFocus = null;
    document.querySelectorAll('.server-modal .field').forEach((field,index)=>{
        const label=field.querySelector(':scope > label');const input=field.querySelector('input:not([type="radio"]):not([type="hidden"]),select,textarea');
        if(label&&input){if(!input.id)input.id='server-field-'+index;label.htmlFor=input.id;}
    });
    document.addEventListener('keydown',event=>{
        const modal=document.querySelector('.server-modal.open');if(!modal)return;
        if(event.key==='Escape'){event.preventDefault();closeModal(modal);}
        if(event.key==='Tab'){
            const items=[...modal.querySelectorAll('button:not(:disabled),input:not(:disabled):not([type="hidden"]),select:not(:disabled),textarea:not(:disabled),a[href]')].filter(el=>el.getClientRects().length);
            const first=items[0],last=items[items.length-1];
            if(event.shiftKey&&document.activeElement===first){event.preventDefault();last?.focus();}
            else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first?.focus();}
        }
    });

    function openModal(modal){
        if (!modal) return;
        returnFocus=document.activeElement;
        modal.classList.add('open');
        modal.setAttribute('aria-hidden','false');
        document.body.classList.add('modal-open');
        modal.querySelector('button:not(:disabled),input:not([type=hidden])')?.focus();
    }

    function closeModal(modal){
        if (!modal) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden','true');

        if (!document.querySelector('.server-modal.open')){
            document.body.classList.remove('modal-open');
            if(returnFocus?.getClientRects().length)returnFocus.focus();else addBtn?.focus();
        }
    }

    document.querySelectorAll('[data-close-modal]').forEach(function(btn){
        btn.addEventListener('click', function(){
            closeModal(btn.closest('.server-modal'));
        });
    });

    document.querySelectorAll('.server-modal').forEach(function(modal){
        modal.addEventListener('click', function(event){
            if (event.target === modal){
                closeModal(modal);
            }
        });
    });

    function setResult(message, ok){
        resultBox.className = 'connection-result show ' + (ok ? 'ok' : 'error');
        resultBox.textContent = message;
    }

    document.querySelectorAll('.check-server-btn').forEach(btn=>btn.addEventListener('click',async()=>{
        btn.disabled=true;
        try { const body=new FormData();body.set('action','check_status');body.set('id',btn.dataset.id);body.set('_csrf',cfg.csrf||'');
            const response=await fetch('servidores_api.php',{method:'POST',body,credentials:'same-origin'});const data=await response.json();
            alert(data.ok?data.message:(data.error||'Não foi possível verificar a conexão.'));
        }catch(e){alert('Não foi possível verificar a conexão.');}finally{btn.disabled=false;}
    }));
    function setRadio(name, value){
        const input = form.querySelector(
            'input[name="' + name + '"][value="' + String(value) + '"]'
        );

        if (input){
            input.checked = true;
        }
    }

    function resetForm(){
        form.reset();
        document.getElementById('serverName').value = cfg.defaultName || '';
        serverId.value = '0';
        apiVersion.value = '1';

        modalTitle.textContent = 'Configurar XUIONE';

        editSecretNote.hidden = true;

        advanced.hidden = true;
        saveBtn.disabled = true;

        resultBox.className = 'connection-result';
        resultBox.textContent = '';

        groupSelect.innerHTML =
            '<option value="">Teste a conexão primeiro</option>';

        groupHelp.textContent = '';
        timezoneHelp.textContent = '';

        templateText.value = cfg.defaultTemplate || '';

        lastConnection = null;
    }

    function populateGroups(groups, selected){
        groupSelect.innerHTML = '';

        if (!Array.isArray(groups) || !groups.length){
            groupSelect.innerHTML =
                '<option value="">Nenhum grupo retornado</option>';
            return;
        }

        groups.forEach(function(group){
            const option = document.createElement('option');
            option.value = String(group.id);

            option.textContent =
                String(group.name)
                + ' (ID '
                + String(group.id)
                + ')'
                + (
                    group.is_reseller === 1
                        ? ' • Revenda'
                        : ''
                );

            if (
                selected !== undefined
                && selected !== null
                && String(selected) === String(group.id)
            ){
                option.selected = true;
            }

            groupSelect.appendChild(option);
        });
    }

    function selectTimezone(value){
        if (!value) return;

        let found = false;

        Array.from(timezoneSelect.options).forEach(function(option){
            if (option.value === value){
                option.selected = true;
                found = true;
            }
        });

        if (!found){
            const option = document.createElement('option');
            option.value = value;
            option.textContent = value;
            option.selected = true;
            timezoneSelect.appendChild(option);
        }
    }

    function getUseProxy(){
        const checked = form.querySelector(
            'input[name="use_proxy"]:checked'
        );

        return checked ? checked.value : '0';
    }

    async function apiRequest(data){
        const body = new URLSearchParams();

        Object.entries(data).forEach(function(entry){
            const key = entry[0];
            const value = entry[1];

            body.set(
                key,
                value === undefined || value === null
                    ? ''
                    : String(value)
            );
        });

        const response = await fetch('servidores_api.php', {
            method: 'POST',
            headers: {
                'Content-Type':
                    'application/x-www-form-urlencoded;charset=UTF-8'
            },
            body: body.toString(),
            credentials: 'same-origin'
        });

        let json = null;

        try{
            json = await response.json();
        }catch(e){
            throw new Error(
                'O servidor PHP retornou uma resposta inválida.'
            );
        }

        if (!response.ok || !json.ok){
            throw new Error(
                json.error || 'Falha na operação.'
            );
        }

        return json;
    }

    async function testConnection(){
        const url = baseUrl.value.trim();

        if (!url){
            setResult('Informe a URL/IP do XUIONE.', false);
            return;
        }

        if (!apiKey.value.trim() && Number(serverId.value || 0) <= 0){
            setResult('Informe a Chave de API/Token.', false);
            return;
        }

        testBtn.disabled = true;
        testBtn.innerHTML =
            '<i class="fa-solid fa-circle-notch fa-spin"></i> Testando...';

        setResult(
            'Conectando ao XUIONE e consultando get_groups...',
            true
        );

        try{
            const json = await apiRequest({
                csrf: cfg.csrf,
                action: 'test_connection',
                server_id: serverId.value,
                base_url: url,
                api_key: apiKey.value,
                api_version: apiVersion.value,
                use_proxy: getUseProxy()
            });

            lastConnection = json.connection;

            populateGroups(
                json.connection.groups
            );

            groupHelp.textContent =
                'Grupos retornados: '
                + String(json.connection.groups_count);

            selectTimezone(
                json.connection.timezone
            );

            timezoneHelp.textContent =
                'Detectado: '
                + String(json.connection.timezone)
                + ' • Fonte: '
                + String(json.connection.timezone_source);

            advanced.hidden = false;
            saveBtn.disabled = false;

            setResult(
                json.connection.message
                + ' • Grupos retornados: '
                + String(json.connection.groups_count)
                + ' • Endpoint: '
                + String(json.connection.endpoint),
                true
            );
        }catch(error){
            lastConnection = null;
            saveBtn.disabled = true;
            advanced.hidden = true;

            setResult(
                error.message,
                false
            );
        }finally{
            testBtn.disabled = false;
            testBtn.innerHTML =
                '<i class="fa-solid fa-network-wired"></i> Testar Conexão';
        }
    }

    if (testBtn){
        testBtn.addEventListener(
            'click',
            testConnection
        );
    }

    if (addBtn){
        addBtn.addEventListener('click', function(){
            resetForm();
            openModal(typeModal);
        });
    }

    if (chooseXuioneBtn){
        chooseXuioneBtn.addEventListener('click', function(){
            closeModal(typeModal);
            resetForm();
            openModal(serverModal);
        });
    }

    if (applyTemplateBtn){
        applyTemplateBtn.addEventListener('click', function(){
            templateText.value = cfg.defaultTemplate || '';
        });
    }

    async function openEdit(id){
        resetForm();

        modalTitle.textContent =
            'Editar servidor XUIONE';

        editSecretNote.hidden = false;

        openModal(serverModal);

        setResult(
            'Carregando servidor...',
            true
        );

        try{
            const json = await apiRequest({
                csrf: cfg.csrf,
                action: 'get_server',
                id: id
            });

            const s = json.server;

            serverId.value = String(s.id || 0);
            baseUrl.value = s.base_url || '';
            apiKey.value = '';
            apiVersion.value = String(s.api_version || 1);
            if (renewHttpConsent) renewHttpConsent.checked = Number(s.renew_http_consent || 0) === 1;

            setRadio(
                'use_proxy',
                Number(s.use_proxy || 0)
            );

            document.getElementById('serverName').value = s.name || '';
            document.getElementById('sortOrder').value = String(s.sort_order || 0);

            setRadio(
                'status',
                s.status || 'active'
            );

            setRadio(
                'save_action',
                s.save_action || 'none'
            );

            document.getElementById('dnsMain').value = s.dns_main || '';
            document.getElementById('dnsRandom').value = s.dns_random || '';
            document.getElementById('defaultClientPassword').value =
                s.default_client_password || '';

            document.getElementById('templateLanguage').value =
                s.template_language || 'pt-BR';

            templateText.value =
                s.template_text || cfg.defaultTemplate || '';

            setRadio(
                'charge_monthly_clients',
                Number(s.charge_monthly_clients || 0)
            );

            document.getElementById('monthlyConnectionDeduction').value =
                String(s.monthly_connection_deduction || 0);

            setRadio(
                'save_clients_single_reseller',
                Number(s.save_clients_single_reseller || 0)
            );

            setRadio(
                'allow_restreamer',
                Number(s.allow_restreamer || 0)
            );

            setRadio(
                'allow_mass_migration',
                Number(s.allow_mass_migration || 0)
            );

            setRadio(
                'allow_multiserver',
                Number(s.allow_multiserver || 0)
            );

            document.getElementById('maxConnections').value =
                String(s.max_connections || 0);

            document.getElementById('maxClients').value =
                String(s.max_clients || 0);

            populateGroups(
                Array.isArray(s.groups) ? s.groups : [],
                s.reseller_group_id
            );

            selectTimezone(
                s.timezone || ''
            );

            advanced.hidden = false;
            saveBtn.disabled = false;

            resultBox.className =
                'connection-result show '
                + (
                    Number(s.connection_ok)
                        ? 'ok'
                        : 'error'
                );

            resultBox.textContent =
                Number(s.connection_ok)
                    ? 'Conexão salva anteriormente com sucesso. Clique em Testar Conexão para validar novamente.'
                    : (
                        'Último teste falhou: '
                        + String(s.last_error || '')
                    );
        }catch(error){
            setResult(error.message, false);
        }
    }

    document.querySelectorAll('.edit-server-btn,.edit-server-link').forEach(function(btn){
        btn.addEventListener('click', function(event){
            event.preventDefault();
            if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') return;
            openEdit(btn.dataset.id);
        });
    });

    document.querySelectorAll('.server-actions-btn').forEach(function(btn){
        btn.addEventListener('click', function(event){
            event.stopPropagation();

            const id = btn.dataset.actionsId;
            const menu = document.getElementById(
                'actionsMenu' + id
            );

            document.querySelectorAll('.server-actions-menu').forEach(function(other){
                if (other !== menu){
                    other.classList.remove('open');
                }
            });

            if (menu){
                menu.classList.toggle('open');
            }
        });
    });

    document.addEventListener('click', function(){
        document.querySelectorAll('.server-actions-menu').forEach(function(menu){
            menu.classList.remove('open');
        });
    });

    document.querySelectorAll('.delete-server-btn').forEach(function(btn){
        btn.addEventListener('click', async function(){
            const name = btn.dataset.name || 'servidor';

            if (!confirm('Excluir o servidor "' + name + '"?')){
                return;
            }

            try{
                await apiRequest({
                    csrf: cfg.csrf,
                    action: 'delete_server',
                    id: btn.dataset.id
                });

                window.location.reload();
            }catch(error){
                alert(error.message);
            }
        });
    });

    document.querySelectorAll('.order-btn').forEach(function(btn){
        btn.addEventListener('click', async function(){
            btn.disabled = true;

            try{
                await apiRequest({
                    csrf: cfg.csrf,
                    action: 'move_order',
                    id: btn.dataset.id,
                    direction: btn.dataset.move
                });

                window.location.reload();
            }catch(error){
                alert(error.message);
                btn.disabled = false;
            }
        });
    });

    if (syncAllBtn){
        syncAllBtn.addEventListener('click', async function(){
            syncAllBtn.disabled = true;
            syncAllBtn.innerHTML =
                '<i class="fa-solid fa-circle-notch fa-spin"></i> Sincronizando...';

            try{
                const json = await apiRequest({
                    csrf: cfg.csrf,
                    action: 'sync_all'
                });

                alert(
                    json.message
                    + '\nConectados: '
                    + String(json.success)
                    + '\nFalhas: '
                    + String(json.failed)
                );

                window.location.reload();
            }catch(error){
                alert(error.message);
            }finally{
                syncAllBtn.disabled = false;
                syncAllBtn.innerHTML =
                    '<i class="fa-solid fa-arrows-rotate"></i> Sincronizar';
            }
        });
    }

    if (form){
        form.addEventListener('submit', async function(event){
            event.preventDefault();

            if (saveBtn.disabled){
                return;
            }

            saveBtn.disabled = true;
            saveBtn.innerHTML =
                '<i class="fa-solid fa-circle-notch fa-spin"></i> Salvando...';

            const fd = new FormData(form);
            const data = {};

            fd.forEach(function(value, key){
                data[key] = value;
            });

            data.csrf = cfg.csrf;
            data.action = 'save_server';

            try{
                await apiRequest(data);

                window.location.reload();
            }catch(error){
                setResult(
                    error.message,
                    false
                );

                serverModal.scrollTo({
                    top: 0,
                    behavior: 'smooth'
                });

                saveBtn.disabled = false;
                saveBtn.innerHTML =
                    '<i class="fa-solid fa-floppy-disk"></i> Salvar';
            }
        });
    }

    /*
     * Se alterar credenciais/conexão depois de um teste,
     * exigimos novo teste.
     */
    [baseUrl, apiKey, apiVersion].forEach(function(input){
        if (!input) return;

        input.addEventListener('input', function(){
            if (renewHttpConsent) renewHttpConsent.checked = false;
            if (!advanced.hidden){
                saveBtn.disabled = true;
                setResult(
                    'Dados de conexão alterados. Teste a conexão novamente antes de salvar.',
                    false
                );
            }
        });
    });

    form.querySelectorAll('input[name="use_proxy"]').forEach(function(input){
        input.addEventListener('change', function(){
            if (renewHttpConsent) renewHttpConsent.checked = false;
            if (!advanced.hidden){
                saveBtn.disabled = true;
                setResult(
                    'Configuração de proxy alterada. Teste a conexão novamente.',
                    false
                );
            }
        });
    });

})();
