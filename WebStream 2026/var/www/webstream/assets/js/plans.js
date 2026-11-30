(function(){
    'use strict';

    const cfg = window.WEBSTREAM_PLANS || {};

    const modal = document.getElementById('planModal');
    const addBtn = document.getElementById('addPlanBtn');
    const form = document.getElementById('planForm');
    const planId = document.getElementById('planId');
    const modalTitle = document.getElementById('planModalTitle');
    const quickTestField = document.getElementById('quickTestField');
    const priceInput = document.getElementById('planPrice');
    const priceRequired = document.getElementById('priceRequired');
    const priceHelp = document.getElementById('priceHelp');
    const durationLegend = document.getElementById('durationLegend');
    const durationValue = document.getElementById('durationValue');
    const durationMinus = document.getElementById('durationMinus');
    const durationPlus = document.getElementById('durationPlus');
    const saveBtn = document.getElementById('savePlanBtn');

    const remotePackageState = document.getElementById('remotePackageState');
    const remotePackageList = document.getElementById('remotePackageList');
    const remoteBouquetsBox = document.getElementById('remoteBouquetsBox');
    const remoteBouquetsList = document.getElementById('remoteBouquetsList');

    let packagesRequestSeq = 0;
    let detailsRequestSeq = 0;
    let packagesById = {};

    function openModal(){
        if (!modal) return;

        modal.classList.add('open');
        modal.setAttribute('aria-hidden','false');
        document.body.classList.add('plan-modal-open');
    }

    function closeModal(){
        if (!modal) return;

        modal.classList.remove('open');
        modal.setAttribute('aria-hidden','true');
        document.body.classList.remove('plan-modal-open');
    }

    function setRadio(name,value){
        const input = form.querySelector(
            'input[name="' + name + '"][value="' + String(value) + '"]'
        );

        if (input){
            input.checked = true;
        }
    }

    function currentIsTest(){
        const input = form.querySelector(
            'input[name="is_test"]:checked'
        );

        return !!input && input.value === '1';
    }

    function selectedServerId(){
        const input = form.querySelector(
            'input[name="server_id"]:checked'
        );

        return input ? String(input.value) : '';
    }

    function selectedRemotePackageId(){
        const input = form.querySelector(
            'input[name="remote_package_id"]:checked'
        );

        return input ? String(input.value) : '';
    }

    function updateTestFields(){
        const isTest = currentIsTest();

        quickTestField.hidden = !isTest;

        durationLegend.innerHTML =
            (isTest ? 'Duração Máxima' : 'Duração')
            + ' <em>*</em>';

        priceRequired.hidden = isTest;
        priceInput.required = !isTest;

        priceHelp.textContent =
            isTest
                ? 'Opcional para plano de teste.'
                : 'Obrigatório para plano mensal.';

        if (!isTest){
            setRadio('show_quick_test',0);
        }

        const packageId = selectedRemotePackageId();
        const serverId = selectedServerId();

        if (serverId && packageId){
            loadPackageDetails(serverId, packageId);
        }
    }

    function lockServerChoice(locked){
        form
            .querySelectorAll('input[name="server_id"]')
            .forEach(function(input){
                input.disabled = locked;

                const label = input.closest('.server-choice');

                if (label){
                    label.classList.toggle('locked',locked);
                }
            });
    }

    function clearRemotePackages(message){
        remotePackageList.innerHTML = '';
        remotePackageState.textContent = message || '';
        remotePackageState.className = 'remote-package-state';
        remotePackageState.hidden = false;
        remoteBouquetsBox.hidden = true;
        remoteBouquetsList.innerHTML = '';
    }

    function resetForm(){
        form.reset();

        planId.value = '0';
        modalTitle.textContent = 'Adicionar Plano';

        lockServerChoice(false);

        setRadio('status','active');
        setRadio('is_test',0);
        setRadio('show_quick_test',0);
        setRadio('adult_content',0);
        setRadio('duration_unit','months');

        durationValue.value = '1';
        document.getElementById('planCredits').value = '1';
        document.getElementById('planConnections').value = '1';
        document.getElementById('planSortOrder').value = '0';
        document.getElementById('planTemplate').value = '';

        clearRemotePackages(
            'Selecione um servidor para carregar os planos reais do XUIONE.'
        );

        updateTestFields();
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

        if (!response.ok || !json.ok || !json.csrf){
            throw new Error(
                json.error || 'Não foi possível renovar a sessão.'
            );
        }

        cfg.csrf = String(json.csrf);

        const hidden = form
            ? form.querySelector('input[name="csrf"]')
            : null;

        if (hidden){
            hidden.value = cfg.csrf;
        }

        return cfg.csrf;
    }

    async function apiRequest(data, timeoutMs, csrfRetried){
        const body = new URLSearchParams();

        Object.entries(data).forEach(function(entry){
            body.set(
                entry[0],
                entry[1] === undefined || entry[1] === null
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
                Number(timeoutMs || 20000)
            )
            : null;

        let response;

        try{
            response = await fetch(
                'planos_api.php',
                {
                    method:'POST',
                    headers:{
                        'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'
                    },
                    body:body.toString(),
                    credentials:'same-origin',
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
                    'A consulta ao XUIONE demorou demais. Clique novamente para tentar.'
                );
            }

            throw error;
        }finally{
            if (timer){
                clearTimeout(timer);
            }
        }

        const raw = await response.text();
        let json = null;

        try{
            json = JSON.parse(
                String(raw || '')
                    .replace(/^\uFEFF/, '')
                    .trim()
            );
        }catch(e){
            const clean = String(raw || '')
                .replace(/<[^>]*>/g,' ')
                .replace(/\s+/g,' ')
                .trim();

            throw new Error(
                clean
                    ? 'PHP: ' + clean.slice(0,700)
                    : 'A API de planos não retornou conteúdo. Verifique data/planos_api_errors.log.'
            );
        }

        if (
            response.status === 419
            && !csrfRetried
        ){
            await refreshCsrf();

            data.csrf = cfg.csrf;

            return apiRequest(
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

    function packageMetaText(pkg){
        const pieces = [];

        if (pkg.is_trial){
            pieces.push('Teste');
        }

        if (pkg.max_connections !== null && pkg.max_connections !== undefined){
            pieces.push(String(pkg.max_connections) + ' conexão(ões)');
        }

        const duration = pkg.is_trial
            ? pkg.trial_duration
            : pkg.official_duration;

        const durationIn = pkg.is_trial
            ? pkg.trial_duration_in
            : pkg.official_duration_in;

        if (duration !== null && duration !== undefined && durationIn){
            pieces.push(String(duration) + ' ' + String(durationIn));
        }

        return pieces.join(' • ');
    }

    function renderPackages(packages, selectedId){
        remotePackageList.innerHTML = '';

        if (!Array.isArray(packages) || !packages.length){
            clearRemotePackages(
                'Nenhum plano foi retornado pelo servidor XUIONE.'
            );
            return;
        }

        remotePackageState.hidden = false;
        remotePackageState.className =
            'remote-package-state success';

        packagesById = {};

        packages.forEach(function(pkg){
            packagesById[String(pkg.id)] = pkg;
            const label = document.createElement('label');
            label.className = 'remote-package-choice';

            const input = document.createElement('input');
            input.type = 'radio';
            input.name = 'remote_package_id';
            input.value = String(pkg.id);
            input.required = true;
            input.dataset.packageName = String(
                pkg.name || ('Plano ' + pkg.id)
            );

            if (
                selectedId !== undefined
                && selectedId !== null
                && String(selectedId) === String(pkg.id)
            ){
                input.checked = true;
            }

            const main = document.createElement('span');
            main.className = 'remote-package-main';

            const name = document.createElement('strong');
            name.textContent =
                String(pkg.name || ('Plano ' + pkg.id));

            const id = document.createElement('small');
            id.textContent =
                '(ID ' + String(pkg.id) + ')';

            main.appendChild(name);
            main.appendChild(id);

            label.appendChild(input);
            label.appendChild(main);

            input.addEventListener('change', function(){
                if (!input.checked){
                    return;
                }

                const cached =
                    packagesById[String(input.value)]
                    || null;

                if (
                    cached
                    && Array.isArray(cached.bouquets)
                    && Array.isArray(cached.bouquet_ids)
                    && cached.bouquet_ids.length
                ){
                    renderBouquets(cached);
                    return;
                }

                loadPackageDetails(
                    selectedServerId(),
                    input.value
                );
            });

            remotePackageList.appendChild(label);
        });

        const checked = remotePackageList.querySelector(
            'input[name="remote_package_id"]:checked'
        );

        if (checked){
            const cached =
                packagesById[String(checked.value)]
                || null;

            if (
                cached
                && Array.isArray(cached.bouquets)
                && Array.isArray(cached.bouquet_ids)
                && cached.bouquet_ids.length
            ){
                renderBouquets(cached);
            } else {
                loadPackageDetails(
                    selectedServerId(),
                    checked.value
                );
            }
        } else {
            remoteBouquetsBox.hidden = true;
            remoteBouquetsList.innerHTML = '';
        }
    }

    async function loadPackages(serverId, selectedId){
        const seq = ++packagesRequestSeq;

        if (!serverId){
            clearRemotePackages(
                'Selecione um servidor para carregar os planos reais do XUIONE.'
            );
            return;
        }

        remotePackageState.hidden = false;
        remotePackageState.className =
            'remote-package-state loading';
        remotePackageState.innerHTML =
            '<i class="fa-solid fa-circle-notch fa-spin"></i> '
            + 'Carregando IDs dos planos do servidor...';

        remotePackageList.innerHTML = '';
        remoteBouquetsBox.hidden = true;

        try{
            const json = await apiRequest({
                csrf:cfg.csrf,
                action:'get_server_packages',
                server_id:serverId
            });

            if (seq !== packagesRequestSeq){
                return;
            }

            renderPackages(
                json.packages || [],
                selectedId
            );

            if (
                Array.isArray(json.packages)
                && json.packages.length
            ){
                remotePackageState.hidden = false;
                remotePackageState.className =
                    'remote-package-state success';
                remotePackageState.innerHTML =
                    '<i class="fa-solid fa-circle-check"></i> '
                    + String(json.count || json.packages.length)
                    + ' plano(s) carregado(s) de '
                    + String(
                        (json.server && json.server.name)
                        || 'XUIONE'
                    )
                    + '.';
            }
        }catch(error){
            if (seq !== packagesRequestSeq){
                return;
            }

            clearRemotePackages(
                error.message
            );
        }
    }

    function renderBouquets(pkg){
        const bouquets = Array.isArray(pkg.bouquets)
            ? pkg.bouquets
            : [];

        remoteBouquetsList.innerHTML = '';
        remoteBouquetsBox.hidden = false;

        const packageTitle = document.createElement('div');
        packageTitle.className = 'remote-bouquet-package';
        packageTitle.textContent =
            String(pkg.name || ('Plano ' + pkg.id))
            + ' (ID '
            + String(pkg.id)
            + ')';

        remoteBouquetsList.appendChild(packageTitle);

        if (!bouquets.length){
            const empty = document.createElement('div');
            empty.className = 'remote-bouquet-empty';
            empty.textContent =
                'O servidor não retornou bouquets para este plano.';
            remoteBouquetsList.appendChild(empty);
            return;
        }

        bouquets.forEach(function(bouquet){
            const row = document.createElement('div');
            row.className = 'remote-bouquet-item';

            const icon = document.createElement('i');
            icon.className = 'fa-solid fa-layer-group';

            const text = document.createElement('span');
            text.textContent =
                String(bouquet.name || ('Bouquet ' + bouquet.id));

            const id = document.createElement('small');
            id.textContent = 'ID ' + String(bouquet.id);

            row.appendChild(icon);
            row.appendChild(text);
            row.appendChild(id);

            remoteBouquetsList.appendChild(row);
        });
    }

    async function loadPackageDetails(serverId, packageId){
        const seq = ++detailsRequestSeq;

        if (!serverId || !packageId){
            remoteBouquetsBox.hidden = true;
            return;
        }

        remoteBouquetsBox.hidden = false;
        remoteBouquetsList.innerHTML =
            '<div class="remote-bouquet-loading">'
            + '<i class="fa-solid fa-circle-notch fa-spin"></i> '
            + 'Carregando bouquets do servidor...'
            + '</div>';

        try{
            const json = await apiRequest({
                csrf:cfg.csrf,
                action:'get_remote_package',
                server_id:serverId,
                remote_package_id:packageId,
                is_test:currentIsTest() ? 1 : 0
            }, 5500);

            if (seq !== detailsRequestSeq){
                return;
            }

            renderBouquets(json.package || {});

            if (
                json.warning
                && !(
                    json.package
                    && Array.isArray(json.package.bouquets)
                    && json.package.bouquets.length
                )
            ){
                const warning = document.createElement('div');
                warning.className = 'remote-bouquet-warning';
                warning.textContent = String(json.warning);
                remoteBouquetsList.appendChild(warning);
            }
        }catch(error){
            if (seq !== detailsRequestSeq){
                return;
            }

            remoteBouquetsList.innerHTML =
                '<div class="remote-bouquet-error">'
                + '<strong>Não foi possível carregar os bouquets.</strong>'
                + '<span>'
                + String(error.message)
                + '</span>'
                + '<button type="button" class="remote-bouquet-retry">'
                + '<i class="fa-solid fa-arrows-rotate"></i> Tentar novamente'
                + '</button>'
                + '</div>';

            const retry = remoteBouquetsList.querySelector(
                '.remote-bouquet-retry'
            );

            if (retry){
                retry.addEventListener('click',function(){
                    loadPackageDetails(
                        serverId,
                        packageId
                    );
                });
            }
        }
    }

    if (addBtn){
        addBtn.addEventListener('click',function(){
            resetForm();
            openModal();

            /*
             * Evita o caso em que o navegador restaura um radio selecionado
             * sem disparar o evento change.
             */
            setTimeout(function(){
                const checked = form.querySelector(
                    'input[name="server_id"]:checked'
                );

                if (checked){
                    loadPackages(
                        checked.value,
                        null
                    );
                }
            },0);
        });
    }

    document
        .querySelectorAll('[data-close-plan]')
        .forEach(function(button){
            button.addEventListener('click',closeModal);
        });

    if (modal){
        modal.addEventListener('click',function(event){
            if (event.target === modal){
                closeModal();
            }
        });
    }

    form
        .querySelectorAll('input[name="server_id"]')
        .forEach(function(input){
            input.addEventListener('change',function(){
                if (input.checked){
                    clearRemotePackages(
                        'Carregando IDs dos planos do servidor...'
                    );

                    loadPackages(
                        input.value,
                        null
                    );
                }
            });
        });

    form
        .querySelectorAll('input[name="is_test"]')
        .forEach(function(input){
            input.addEventListener('change',updateTestFields);
        });

    if (durationMinus){
        durationMinus.addEventListener('click',function(){
            const current = Math.max(
                1,
                Number(durationValue.value || 1)
            );

            durationValue.value = String(
                Math.max(1,current - 1)
            );
        });
    }

    if (durationPlus){
        durationPlus.addEventListener('click',function(){
            const current = Math.max(
                1,
                Number(durationValue.value || 1)
            );

            durationValue.value = String(current + 1);
        });
    }

    async function openEdit(id){
        resetForm();

        modalTitle.textContent = 'Editar Plano';
        openModal();

        try{
            const json = await apiRequest({
                csrf:cfg.csrf,
                action:'get_plan',
                id:id
            });

            const p = json.plan;

            planId.value = String(p.id);
            document.getElementById('planName').value = p.name || '';
            document.getElementById('planSortOrder').value =
                String(p.sort_order || 0);

            setRadio('status',p.status || 'active');
            setRadio('is_test',Number(p.is_test || 0));
            setRadio(
                'show_quick_test',
                Number(p.show_quick_test || 0)
            );

            priceInput.value =
                Number(p.is_test || 0)
                    ? (
                        Number(p.price || 0) > 0
                            ? String(p.price)
                            : ''
                    )
                    : String(p.price ?? '');

            document.getElementById('planCredits').value =
                String(p.credits || 0);

            document.getElementById('planConnections').value =
                String(p.connections || 1);

            durationValue.value =
                String(p.duration_value || 1);

            setRadio(
                'duration_unit',
                p.duration_unit || 'months'
            );

            setRadio(
                'adult_content',
                Number(p.adult_content || 0)
            );

            document.getElementById('planTemplate').value =
                p.template_text || '';

            form
                .querySelectorAll('input[name="server_id"]')
                .forEach(function(input){
                    input.checked =
                        String(input.value)
                        === String(p.server_id);
                });

            lockServerChoice(true);
            updateTestFields();

            await loadPackages(
                String(p.server_id),
                String(p.remote_package_id || '')
            );

        }catch(error){
            alert(error.message);
            closeModal();
        }
    }

    document
        .querySelectorAll('.edit-plan-btn')
        .forEach(function(button){
            button.addEventListener('click',function(){
                openEdit(button.dataset.id);
            });
        });

    document
        .querySelectorAll('.plan-actions-btn')
        .forEach(function(button){
            button.addEventListener('click',function(event){
                event.stopPropagation();

                const menu = document.getElementById(
                    'planActions' + button.dataset.actionsId
                );

                document
                    .querySelectorAll('.plan-actions-menu')
                    .forEach(function(other){
                        if (other !== menu){
                            other.classList.remove('open');
                        }
                    });

                if (menu){
                    menu.classList.toggle('open');
                }
            });
        });

    document.addEventListener('click',function(){
        document
            .querySelectorAll('.plan-actions-menu')
            .forEach(function(menu){
                menu.classList.remove('open');
            });
    });

    document
        .querySelectorAll('.delete-plan-btn')
        .forEach(function(button){
            button.addEventListener('click',async function(){
                const name = button.dataset.name || 'plano';

                if (!confirm('Excluir o plano "' + name + '"?')){
                    return;
                }

                try{
                    await apiRequest({
                        csrf:cfg.csrf,
                        action:'delete_plan',
                        id:button.dataset.id
                    });

                    window.location.reload();
                }catch(error){
                    alert(error.message);
                }
            });
        });

    document
        .querySelectorAll('.plan-order-btn')
        .forEach(function(button){
            button.addEventListener('click',async function(){
                button.disabled = true;

                try{
                    await apiRequest({
                        csrf:cfg.csrf,
                        action:'move_order',
                        id:button.dataset.id,
                        direction:button.dataset.direction
                    });

                    window.location.reload();
                }catch(error){
                    alert(error.message);
                    button.disabled = false;
                }
            });
        });

    if (form){
        form.addEventListener('submit',async function(event){
            event.preventDefault();

            const isEdit =
                Number(planId.value || 0) > 0;

            if (!isEdit){
                const selectedServer = form.querySelector(
                    'input[name="server_id"]:checked'
                );

                if (!selectedServer){
                    alert('Selecione um servidor.');
                    return;
                }
            }

            const remotePackage = form.querySelector(
                'input[name="remote_package_id"]:checked'
            );

            if (!remotePackage){
                alert('Selecione o ID do Plano no Servidor.');
                return;
            }

            if (!currentIsTest() && priceInput.value.trim() === ''){
                alert('Informe o valor do plano mensal.');
                priceInput.focus();
                return;
            }

            saveBtn.disabled = true;
            saveBtn.innerHTML =
                '<i class="fa-solid fa-circle-notch fa-spin"></i> Salvando...';

            const fd = new FormData(form);
            const data = {};

            fd.forEach(function(value,key){
                data[key] = value;
            });

            data.csrf = cfg.csrf;
            data.action = 'save_plan';

            try{
                await apiRequest(data);
                window.location.reload();
            }catch(error){
                alert(error.message);

                saveBtn.disabled = false;
                saveBtn.innerHTML =
                    '<i class="fa-solid fa-floppy-disk"></i> Salvar';
            }
        });
    }

    updateTestFields();

})();
