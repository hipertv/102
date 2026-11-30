(function(){
    'use strict';

    const page = document.querySelector('.permissions-page');
    if (!page) return;

    const csrf = page.dataset.csrf || '';
    const apiUrl = 'permissoes_api.php';
    const toast = document.getElementById('permissionToast');
    const filter = document.getElementById('permissionsFilter');
    const modal = document.getElementById('createPermissionModal');
    const createForm = document.getElementById('createPermissionForm');
    const nameInput = document.getElementById('newPermissionName');
    const nameError = document.getElementById('permissionNameError');

    let toastTimer = null;

    function showToast(message, isError){
        if (!toast) return;
        clearTimeout(toastTimer);
        toast.textContent = message;
        toast.classList.toggle('error', !!isError);
        toast.classList.add('show');
        toastTimer = setTimeout(()=>toast.classList.remove('show'), 2600);
    }

    async function post(data){
        const body = new URLSearchParams();
        body.set('csrf', csrf);
        Object.keys(data).forEach(key=>body.set(key, String(data[key])));
        const res = await fetch(apiUrl, {
            method:'POST',
            headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},
            credentials:'same-origin',
            cache:'no-store',
            body:body.toString()
        });
        let json = null;
        try { json = await res.json(); } catch(e) {}
        if (!res.ok || !json || !json.ok) {
            throw new Error(json && json.error ? json.error : 'Não foi possível concluir a operação.');
        }
        return json;
    }

    function toggleRole(roleId, force){
        const row = document.querySelector('[data-role-toggle="'+roleId+'"]');
        const detail = document.querySelector('[data-role-detail="'+roleId+'"]');
        if (!row || !detail) return;
        const open = typeof force === 'boolean' ? force : !detail.classList.contains('open');
        row.classList.toggle('open', open);
        detail.classList.toggle('open', open);
        if (open) {
            const url = new URL(window.location.href);
            url.searchParams.set('role', roleId);
            history.replaceState(null, '', url.toString());
        }
    }

    document.querySelectorAll('[data-role-toggle]').forEach(row=>{
        row.addEventListener('click', e=>{
            if (e.target.closest('button')) return;
            toggleRole(row.dataset.roleToggle || '');
        });
    });

    function renderRiskSummary(){
        const summary = document.getElementById('riskSummary');
        const alert = document.getElementById('riskAlert');
        if (!summary || !alert) return;
        const grouped = new Map();
        document.querySelectorAll('.permission-option[data-risk="critical"], .permission-option[data-risk="global"]').forEach(option=>{
            const input = option.querySelector('input[data-permission-toggle]');
            if (!input || !input.checked) return;
            const roleName = option.dataset.roleName || 'Permissão';
            if (!grouped.has(roleName)) grouped.set(roleName, []);
            grouped.get(roleName).push({label:option.dataset.riskLabel || '', risk:option.dataset.risk || ''});
        });
        summary.innerHTML = '';
        if (!grouped.size) {
            alert.classList.add('hidden');
            return;
        }
        alert.classList.remove('hidden');
        grouped.forEach((items, roleName)=>{
            const block = document.createElement('div');
            block.className = 'risk-role';
            const title = document.createElement('strong');
            title.textContent = '• ' + roleName;
            const ul = document.createElement('ul');
            items.forEach(item=>{
                const li = document.createElement('li');
                li.textContent = item.label + (item.risk === 'critical' ? ' (Crítico)' : ' (Afeta todos os revendas)');
                ul.appendChild(li);
            });
            block.appendChild(title);
            block.appendChild(ul);
            summary.appendChild(block);
        });
    }

    renderRiskSummary();

    document.querySelectorAll('input[data-permission-toggle]').forEach(input=>{
        input.addEventListener('change', async ()=>{
            const option = input.closest('.permission-option');
            if (!option) return;
            const previous = !input.checked;
            option.classList.toggle('checked', input.checked);
            option.classList.add('saving');
            input.disabled = true;
            try {
                const result = await post({
                    action:'set_permission',
                    role_id:input.dataset.roleId || '',
                    permission_key:input.dataset.permissionKey || '',
                    enabled:input.checked ? 1 : 0
                });
                showToast(result.message || 'Permissão atualizada.');
                renderRiskSummary();
            } catch(err) {
                input.checked = previous;
                option.classList.toggle('checked', input.checked);
                showToast(err.message, true);
            } finally {
                input.disabled = false;
                option.classList.remove('saving');
            }
        });
    });

    function openModal(){
        if (!modal) return;
        modal.classList.add('open');
        modal.setAttribute('aria-hidden','false');
        document.body.style.overflow = 'hidden';
        if (nameInput) {
            nameInput.value = '';
            nameInput.classList.remove('invalid');
            setTimeout(()=>nameInput.focus(), 50);
        }
        if (nameError) { nameError.textContent=''; nameError.classList.remove('error'); }
    }
    function closeModal(){
        if (!modal) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden','true');
        document.body.style.overflow = '';
    }

    const addBtn = document.getElementById('permissionsAddBtn');
    if (addBtn) addBtn.addEventListener('click', openModal);
    document.querySelectorAll('[data-close-permissions-modal]').forEach(btn=>btn.addEventListener('click', closeModal));
    if (modal) modal.addEventListener('click', e=>{ if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', e=>{ if (e.key === 'Escape') closeModal(); });

    if (createForm) {
        createForm.addEventListener('submit', async e=>{
            e.preventDefault();
            const name = (nameInput ? nameInput.value : '').trim();
            const copyFrom = document.getElementById('copyPermissionFrom');
            if (!name) {
                if (nameInput) nameInput.classList.add('invalid');
                if (nameError) { nameError.textContent='Nome da permissão é obrigatório'; nameError.classList.add('error'); }
                return;
            }
            const submit = createForm.querySelector('.modal-submit');
            if (submit) submit.disabled = true;
            try {
                const result = await post({action:'create_role', name:name, copy_from:copyFrom ? copyFrom.value : 0});
                closeModal();
                showToast(result.message || 'Permissão criada.');
                const url = new URL(window.location.href);
                url.searchParams.set('role', result.role_id);
                setTimeout(()=>window.location.href=url.toString(), 260);
            } catch(err) {
                if (nameInput) nameInput.classList.add('invalid');
                if (nameError) { nameError.textContent=err.message; nameError.classList.add('error'); }
            } finally {
                if (submit) submit.disabled = false;
            }
        });
    }

    document.querySelectorAll('[data-rename-role]').forEach(btn=>{
        btn.addEventListener('click', async e=>{
            e.stopPropagation();
            const current = btn.dataset.roleName || '';
            const name = window.prompt('Novo nome da permissão:', current);
            if (name === null || !name.trim() || name.trim() === current) return;
            try {
                const result = await post({action:'rename_role', role_id:btn.dataset.renameRole || '', name:name.trim()});
                showToast(result.message || 'Permissão renomeada.');
                setTimeout(()=>window.location.reload(), 250);
            } catch(err) { showToast(err.message, true); }
        });
    });

    document.querySelectorAll('[data-delete-role]').forEach(btn=>{
        btn.addEventListener('click', async e=>{
            e.stopPropagation();
            const name = btn.dataset.roleName || 'esta permissão';
            if (!window.confirm('Excluir "'+name+'"? Esta ação não pode ser desfeita.')) return;
            try {
                const result = await post({action:'delete_role', role_id:btn.dataset.deleteRole || ''});
                showToast(result.message || 'Permissão excluída.');
                setTimeout(()=>window.location.href='permissoes.php', 250);
            } catch(err) { showToast(err.message, true); }
        });
    });

    document.querySelectorAll('[data-bulk-role]').forEach(btn=>{
        btn.addEventListener('click', async ()=>{
            const mode = btn.dataset.bulkMode || '';
            const roleId = btn.dataset.bulkRole || '';
            let question = 'Aplicar esta alteração a todas as permissões deste perfil?';
            if (mode === 'restore_admin') question = 'Copiar agora todas as marcações padrão do Admin para este perfil?';
            if (!window.confirm(question)) return;
            btn.disabled = true;
            try {
                const result = await post({action:'bulk_role', role_id:roleId, mode:mode});
                showToast(result.message || 'Permissões atualizadas.');
                const url = new URL(window.location.href);
                url.searchParams.set('role', roleId);
                setTimeout(()=>window.location.href=url.toString(), 250);
            } catch(err) { showToast(err.message, true); }
            finally { btn.disabled = false; }
        });
    });

    const migrateBtn = document.getElementById('permissionsMigrateBtn');
    if (migrateBtn) migrateBtn.addEventListener('click', async ()=>{
        migrateBtn.disabled = true;
        try {
            const result = await post({action:'sync_catalog'});
            showToast(result.message || 'Permissões sincronizadas.');
            setTimeout(()=>window.location.reload(), 350);
        } catch(err) { showToast(err.message, true); }
        finally { migrateBtn.disabled = false; }
    });

    if (filter) {
        filter.addEventListener('input', ()=>{
            const q = filter.value.trim().toLowerCase();
            document.querySelectorAll('.permission-role').forEach(role=>{
                const roleMatch = !q || (role.dataset.roleSearch || '').includes(q);
                role.hidden = !roleMatch;
                const detail = role.querySelector('.permission-role-detail');
                if (!detail) return;
                let visibleOptions = 0;
                detail.querySelectorAll('.permission-option').forEach(option=>{
                    const match = !q || (option.dataset.permissionSearch || '').includes(q) || (role.querySelector('.permission-role-title strong')?.textContent || '').toLowerCase().includes(q);
                    option.hidden = !match;
                    if (match) visibleOptions++;
                });
                detail.querySelectorAll('.permission-category').forEach(category=>{
                    category.hidden = !Array.from(category.querySelectorAll('.permission-option')).some(o=>!o.hidden);
                });
                if (q && roleMatch && visibleOptions > 0) {
                    const roleId = role.dataset.roleId || '';
                    toggleRole(roleId, true);
                }
            });
        });
    }
})();
