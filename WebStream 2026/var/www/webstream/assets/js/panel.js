(function(){
    'use strict';

    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const toggle = document.getElementById('menuToggle');
    const search = document.getElementById('sidebarSearch');
    const fullscreenBtn = document.getElementById('fullscreenBtn');
    const mobileBottomMenu = document.getElementById('mobileBottomMenu');
    const mobileActionsBtn = document.getElementById('mobileActionsBtn');
    const sidebarScroll = document.getElementById('sidebarScroll');

    // Mantém o menu exatamente onde o usuário parou ao navegar entre páginas.
    // A posição é separada por conta para não misturar Super Admin e revendas.
    const menuAccountKey = String(document.body?.dataset?.panelAccount || 'default');
    const menuScrollKey = 'webstream.sidebar.scroll.' + menuAccountKey;
    if (sidebarScroll) {
        try {
            const saved = Number(sessionStorage.getItem(menuScrollKey) || 0);
            if (saved > 0) sidebarScroll.scrollTop = saved;
        } catch(e) {}

        let menuScrollTimer = 0;
        sidebarScroll.addEventListener('scroll', function(){
            window.clearTimeout(menuScrollTimer);
            menuScrollTimer = window.setTimeout(function(){
                try { sessionStorage.setItem(menuScrollKey, String(sidebarScroll.scrollTop)); } catch(e) {}
            }, 80);
        }, {passive:true});

        document.querySelectorAll('.menu-link').forEach(function(link){
            link.addEventListener('click', function(){
                try { sessionStorage.setItem(menuScrollKey, String(sidebarScroll.scrollTop)); } catch(e) {}
            });
        });
    }

    function openSidebar(){
        if (!sidebar || !overlay) return;
        sidebar.classList.add('open');
        overlay.classList.add('show');
        document.body.style.overflow = 'hidden';
    }

    function closeSidebar(){
        if (!sidebar || !overlay) return;
        sidebar.classList.remove('open');
        overlay.classList.remove('show');
        document.body.style.overflow = '';
    }

    if (toggle){
        toggle.addEventListener('click', function(){
            if (sidebar.classList.contains('open')){
                closeSidebar();
            } else {
                openSidebar();
            }
        });
    }

    if (mobileBottomMenu){
        mobileBottomMenu.addEventListener('click', openSidebar);
    }

    if (mobileActionsBtn){
        mobileActionsBtn.addEventListener('click', function(){
            openSidebar();
            setTimeout(function(){
                if (search){
                    search.focus();
                }
            }, 180);
        });
    }

    if (overlay){
        overlay.addEventListener('click', closeSidebar);
    }

    window.addEventListener('resize', function(){
        if (window.innerWidth > 920){
            closeSidebar();
        }
    });

    function focusSearch(){
        if (!search) return;
        search.focus();
        search.select();
    }

    document.addEventListener('keydown', function(event){
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k'){
            event.preventDefault();
            focusSearch();

            if (window.innerWidth <= 920 && sidebar && !sidebar.classList.contains('open')){
                openSidebar();
                setTimeout(focusSearch, 180);
            }
        }

        if (event.key === 'Escape'){
            closeSidebar();
        }
    });

    if (search){
        search.addEventListener('input', function(){
            const q = search.value.trim().toLowerCase();
            const links = document.querySelectorAll('.menu-link');
            const groups = document.querySelectorAll('.menu-group');

            links.forEach(function(link){
                const name = String(link.dataset.menuSearch || '').toLowerCase();
                link.style.display = q === '' || name.includes(q) ? '' : 'none';
            });

            groups.forEach(function(group){
                const visible = Array.from(group.querySelectorAll('.menu-link')).some(function(link){
                    return link.style.display !== 'none';
                });

                group.style.display = visible ? '' : 'none';
            });
        });
    }

    if (fullscreenBtn){
        fullscreenBtn.addEventListener('click', async function(){
            try{
                if (!document.fullscreenElement){
                    await document.documentElement.requestFullscreen();
                } else {
                    await document.exitFullscreen();
                }
            } catch(e){}
        });
    }



    // Favoritos personalizados: nenhum item é fixado automaticamente.
    // Cada conta escolhe os próprios atalhos, persistidos no banco.
    document.querySelectorAll('[data-menu-favorite]').forEach(function(button){
        button.addEventListener('click', async function(event){
            event.preventDefault();
            event.stopPropagation();
            if (button.disabled) return;

            const key = String(button.dataset.menuFavorite || '');
            const current = button.dataset.favoriteState === '1';
            const csrf = String(window.WEBSTREAM_MENU_FAVORITES?.csrf || '');
            if (!key || !csrf) return;

            button.disabled = true;
            try{
                const body = new FormData();
                body.set('_csrf', csrf);
                body.set('menu_key', key);
                body.set('favorite', current ? '0' : '1');
                const response = await fetch('menu_favorites_api.php', {
                    method:'POST', body:body, credentials:'same-origin', cache:'no-store'
                });
                const data = await response.json();
                if (!response.ok || !data.ok){
                    throw new Error(data.error || 'Não foi possível atualizar os favoritos.');
                }
                window.location.reload();
            }catch(e){
                button.disabled = false;
                if (window.console) console.warn(e);
            }
        });
    });

    // Sincronização de permissões em tempo real para TODOS os níveis.
    // O endpoint não toca no timer de inatividade; ele apenas confere o estado.
    const permissionState = window.WEBSTREAM_PERMISSION_STATE || null;
    if (permissionState && permissionState.hash && permissionState.pollUrl){
        let permissionPollBusy = false;
        let permissionReloading = false;
        const interval = Math.max(2000, Number(permissionState.interval || 3000));

        async function checkPermissionState(){
            if (permissionPollBusy || permissionReloading || document.visibilityState === 'hidden') return;
            permissionPollBusy = true;
            try{
                const separator = permissionState.pollUrl.includes('?') ? '&' : '?';
                const response = await fetch(permissionState.pollUrl + separator + '_=' + Date.now(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {'Accept':'application/json'}
                });

                if (response.status === 401){
                    permissionReloading = true;
                    let blocked = false;
                    let maintenance = false;
                    try {
                        const authData = await response.json();
                        blocked = !!authData?.hierarchy_blocked;
                        maintenance = !!authData?.maintenance;
                    } catch (e) {}
                    window.location.href = maintenance ? 'login.php?maintenance=1' : (blocked ? 'login.php?blocked=1' : 'login.php?expired=1');
                    return;
                }

                if (!response.ok) return;
                const data = await response.json();
                if (!data || !data.ok || !data.state_hash) return;

                function updateLiveBadge(name, value){
                    document.querySelectorAll('[data-live-badge="' + name + '"]').forEach(function(el){
                        const available = value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value));
                        const n = available ? Math.max(0, Math.trunc(Number(value))) : 0;
                        el.textContent = available ? (n > 99 ? '99+' : (name === 'sessions' ? String(n) : String(n || ''))) : '—';
                        el.style.display = n > 0 || name === 'sessions' ? '' : 'none';
                        el.title = available ? '' : 'Contagem indisponível no momento';
                    });
                }
                updateLiveBadge('tickets', data.ticket_unread || 0);
                updateLiveBadge('sessions', data.active_sessions);
                document.querySelectorAll('[data-user-online-count]').forEach(function(el){
                    const value = data.online_users;
                    const available = value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value));
                    el.textContent = available ? String(Math.max(0, Math.trunc(Number(value)))) : '—';
                });

                if (data.monthly_reminder && !document.getElementById('monthlyReminderOverlay')) {
                    const reminder = data.monthly_reminder;
                    const overlay = document.createElement('div');
                    overlay.className = 'monthly-reminder-overlay';
                    overlay.id = 'monthlyReminderOverlay';
                    const dialog = document.createElement('div');
                    dialog.className = 'monthly-reminder-dialog';
                    const icon = document.createElement('div'); icon.className='mr-icon'; icon.innerHTML='<i class="fa-solid fa-bell"></i>';
                    const title = document.createElement('h2'); title.textContent='Lembrete de Mensalidade';
                    const message = document.createElement('p'); message.textContent=reminder.message || 'Sua mensalidade está próxima do vencimento.';
                    const button = document.createElement('button'); button.type='button'; button.className='btn-primary'; button.textContent='Entendi';
                    button.addEventListener('click', async function(){
                        button.disabled=true;
                        const fd=new FormData(); fd.set('action','dismiss_reminder'); fd.set('reminder_id',String(reminder.id||0)); fd.set('csrf',data.csrf||'');
                        try { await fetch('mensalista_api.php',{method:'POST',body:fd,credentials:'same-origin'}); } catch(e) {}
                        overlay.remove();
                    });
                    dialog.append(icon,title,message,button); overlay.appendChild(dialog); document.body.appendChild(overlay);
                    if (!document.querySelector('link[href*="monthly.css"]')) { const l=document.createElement('link');l.rel='stylesheet';l.href='assets/css/monthly.css?v=20260831-r26';document.head.appendChild(l); }
                }

                if (data.state_hash !== permissionState.hash){
                    permissionReloading = true;
                    document.documentElement.classList.add('permissions-refreshing');
                    window.location.reload();
                }
            } catch(e){
                // Falha de rede não deve derrubar o painel; tenta novamente depois.
            } finally {
                permissionPollBusy = false;
            }
        }

        window.setInterval(checkPermissionState, interval);
        document.addEventListener('visibilitychange', function(){
            if (document.visibilityState === 'visible') checkPermissionState();
        });
        window.addEventListener('focus', checkPermissionState);
    }

})();

/* R15 - pop-up de boas-vindas do Link de Indicação */
(() => {
    'use strict';
    const data = window.WEBSTREAM_REFERRAL_WELCOME;
    const overlay = document.getElementById('referralWelcomeOverlay');
    if (!data || !overlay) return;

    let busy = false;

    async function dismiss(action) {
        if (busy) return;
        busy = true;
        try {
            const body = new FormData();
            body.set('action', 'dismiss_welcome');
            body.set('dismiss_action', action);
            body.set('_csrf', data.csrf || '');
            const response = await fetch('indicacao_api.php', {
                method: 'POST',
                credentials: 'same-origin',
                body
            });
            const json = await response.json();
            if (!json.ok) throw new Error(json.error || 'Não foi possível concluir esta ação.');
            overlay.classList.add('is-closing');
            setTimeout(() => overlay.remove(), 220);
        } catch (error) {
            busy = false;
            alert(error.message || 'Não foi possível concluir esta ação.');
        }
    }

    document.getElementById('copyReferralWelcome')?.addEventListener('click', async () => {
        if (busy) return;
        try {
            await navigator.clipboard.writeText(data.text || '');
        } catch (_) {
            const textarea = document.createElement('textarea');
            textarea.value = data.text || '';
            textarea.style.position = 'fixed';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            textarea.remove();
        }
        await dismiss('copy');
    });

    document.getElementById('deleteReferralWelcome')?.addEventListener('click', () => dismiss('delete'));
})();
