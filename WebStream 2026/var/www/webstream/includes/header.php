<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/ws_release.php';
require_once __DIR__ . '/notices.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/account.php';
require_once __DIR__ . '/settings.php';
$authUser = panelRequireLogin();
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

if (!isset($pageTitle)) {
    $pageTitle = 'Dashboard';
}

if (!isset($activeMenu)) {
    $activeMenu = 'dashboard';
}

$panelLiveCredits = (float)($authUser['credits'] ?? 0);
if (!panelIsSuperAdmin($authUser) && (string)($authUser['account_type'] ?? '') === 'reseller') {
    try {
        $creditSt = panelDb()->prepare('SELECT credits FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
        $creditSt->execute([':id' => (int)$authUser['account_id'], ':tenant_id' => (int)whiteLabelCurrentTenantId()]);
        $creditValue = $creditSt->fetchColumn();
        if ($creditValue !== false) {
            $panelLiveCredits = (float)$creditValue;
            $authUser['credits'] = $panelLiveCredits;
        }
    } catch (Throwable $e) {
        // Mantém o valor já carregado pela autenticação se a consulta falhar.
    }
}

$panelTicketUnreadCount = 0;
$panelActiveSessionCount = null;
try { $panelTicketUnreadCount = panelSupportUnreadCount($authUser); } catch (Throwable $e) { $panelTicketUnreadCount = 0; }
try { $panelActiveSessionCount = panelAccountActiveSessionCount($authUser); } catch (Throwable $e) { $panelActiveSessionCount = null; }

$panelActiveNoticeCount = 0;
try {
    $panelActiveNoticeCount = (panelIsSuperAdmin($authUser) || panelUserCan('notice.view', $authUser))
        ? panelNoticeActiveCount('list')
        : 0;
} catch (Throwable $e) {
    $panelActiveNoticeCount = 0;
}

$panelUser = [
    'name' => (string)($authUser['username'] ?? panelPrimaryUsername()),
    'credits' => (panelIsSuperAdmin($authUser) || panelUserCan('credits.infinite', $authUser))
        ? '∞ créditos ilimitados'
        : number_format($panelLiveCredits, 0, ',', '.') . ' créditos',
    'online' => panelOnlineUsersCount($authUser),
    'two_factor' => false,
    'role' => (string)($authUser['role_name'] ?? 'Revenda'),
];

$menuSections = [
    'CLOUD' => [
        ['key'=>'dashboard','label'=>'Dashboard','icon'=>'fa-solid fa-gauge-high','url'=>'dashboard.php'],
        ['key'=>'avisos_cloud','label'=>'Avisos','icon'=>'fa-regular fa-flag','url'=>'avisos.php','badge'=>$panelActiveNoticeCount > 0 ? (string)$panelActiveNoticeCount : '','badge_class'=>'danger'],
        ['key'=>'comprar_creditos','label'=>'Comprar Créditos','icon'=>'fa-solid fa-wallet','url'=>'comprar-creditos.php'],
        ['key'=>'tickets','label'=>'Tickets de Suporte','icon'=>'fa-solid fa-comments','url'=>'tickets.php','badge'=>$panelTicketUnreadCount>0?(string)min(99,$panelTicketUnreadCount):'','badge_class'=>'danger','badge_live'=>'tickets'],
        ['key'=>'perfil','label'=>'Perfil','icon'=>'fa-regular fa-user','url'=>'perfil.php'],
        ['key'=>'sessoes_ativas','label'=>'Sessões Ativas','icon'=>'fa-solid fa-circle-nodes','url'=>'sessoes-ativas.php','badge'=>$panelActiveSessionCount === null ? '—' : (string)$panelActiveSessionCount,'badge_class'=>'success','badge_live'=>'sessions'],
        ['key'=>'sair','label'=>'Sair','icon'=>'fa-solid fa-right-from-bracket','url'=>'logout.php'],
    ],

    'CLIENTES' => [
        ['key'=>'clientes','label'=>'Clientes','icon'=>'fa-solid fa-users','url'=>'clientes.php'],
        ['key'=>'revendas','label'=>'Revendas','icon'=>'fa-solid fa-user-group','url'=>'revendas.php'],
        ['key'=>'link_indicacao','label'=>'Link de Indicação','icon'=>'fa-solid fa-link','url'=>'link-indicacao.php'],
        ['key'=>'conexoes_ao_vivo','label'=>'Conexões Ao Vivo','icon'=>'fa-solid fa-tv','url'=>'conexoes-ao-vivo.php'],
        ['key'=>'estatisticas_clientes','label'=>'Estatísticas de Clientes','icon'=>'fa-solid fa-chart-column','url'=>'estatisticas-clientes.php'],
        ['key'=>'migracao_cliente','label'=>'Migração de Cliente','icon'=>'fa-solid fa-list-check','url'=>'migracao-cliente.php'],
        ['key'=>'excluir_massa','label'=>'Excluir em Massa','icon'=>'fa-solid fa-trash','url'=>'excluir-em-massa.php'],
        ['key'=>'estatisticas_revendas','label'=>'Estatísticas de Revendas','icon'=>'fa-solid fa-chart-line','url'=>'estatisticas-revendas.php'],
    ],

    'MENSALISTA' => [
        ['key'=>'renovar_mensalistas','label'=>'Renovar Mensalistas','icon'=>'fa-solid fa-people-group','url'=>'renovar-mensalistas.php'],
        ['key'=>'atualizacao_mensalistas','label'=>'Atualização de Mensalistas','icon'=>'fa-solid fa-gears','url'=>'atualizacao-mensalistas.php'],
        ['key'=>'lembrete_mensalista','label'=>'Lembrete de Mensalista','icon'=>'fa-solid fa-bell','url'=>'lembrete-mensalista.php'],
        ['key'=>'planos_mensalista','label'=>'Planos Mensalista','icon'=>'fa-solid fa-envelope-open-text','url'=>'planos-mensalista.php'],
    ],

    'FINANCEIRO' => [
        ['key'=>'vendas_creditos','label'=>'Vendas de Créditos','icon'=>'fa-solid fa-money-bill','url'=>'vendas-creditos.php'],
        ['key'=>'renovacoes_clientes','label'=>'Renovações de Clientes','icon'=>'fa-solid fa-money-bill','url'=>'renovacoes-clientes.php'],
        ['key'=>'renovacoes_mensalistas','label'=>'Renovações de Mensalistas','icon'=>'fa-solid fa-money-bill','url'=>'renovacoes-mensalistas.php'],
    ],

    'RELATÓRIOS' => [
        ['key'=>'novos_conteudos','label'=>'Novos Conteúdos','icon'=>'fa-solid fa-wand-magic-sparkles','url'=>'novos-conteudos.php'],
        ['key'=>'estatisticas_servidores','label'=>'Estatísticas dos Servidores','icon'=>'fa-solid fa-server','url'=>'estatisticas-servidores.php'],
    ],

    /* WS_CONTENT_R6_PATCH: menu incremental do proprietário */
    'AUTOMAÇÃO' => [
        ['key'=>'ws_automacao','label'=>'Automação WhatsApp e Telegram','icon'=>'fa-solid fa-robot','url'=>'automacao.php'],
    ],

    'BOTBOT' => [
        ['key'=>'teste_automatico_botbot','label'=>'Teste Automático','icon'=>'fa-solid fa-robot','url'=>'teste-botbot.php'],
    ],


    'SISTEMA' => [
        ['key'=>'avisos_sistema','label'=>'Avisos','icon'=>'fa-regular fa-flag','url'=>'avisos-sistema.php'],
        ['key'=>'bloqueio_teste','label'=>'Bloqueio de Teste','icon'=>'fa-regular fa-circle','url'=>'bloqueio-teste.php'],
        ['key'=>'servidores','label'=>'Servidores','icon'=>'fa-solid fa-server','url'=>'servidores.php'],
        ['key'=>'planos','label'=>'Planos','icon'=>'fa-solid fa-cube','url'=>'planos.php'],
        ['key'=>'planos_preco','label'=>'Planos (Preço)','icon'=>'fa-solid fa-cube','url'=>'planos-preco.php'],
        ['key'=>'pacote_creditos','label'=>'Pacote de Créditos','icon'=>'fa-solid fa-box-open','url'=>'pacote-creditos.php'],
        ['key'=>'permissoes','label'=>'Permissões','icon'=>'fa-solid fa-user-lock','url'=>'permissoes.php'],
        ['key'=>'template_playlist','label'=>'Template de Playlist Padrão','icon'=>'fa-solid fa-layer-group','url'=>'template-playlist.php'],
    ],

    'CONFIGURAÇÕES' => [
        ['key'=>'ws_whatsapp','label'=>'WhatsApp e avisos','icon'=>'fa-brands fa-whatsapp','url'=>'whatsapp.php'],
        ['key'=>'ws_pagamentos','label'=>'Formas de pagamento','icon'=>'fa-solid fa-credit-card','url'=>'pagamentos.php'],
        ['key'=>'ws_upgrade','label'=>'Atualizações','icon'=>'fa-solid fa-arrow-up-right-dots','url'=>'atualizacoes.php'],
        ['key'=>'geral','label'=>'Geral','icon'=>'fa-solid fa-gears','url'=>'geral.php'],
        ['key'=>'config_clientes','label'=>'Clientes','icon'=>'fa-solid fa-users','url'=>'config-clientes.php'],
        ['key'=>'config_revendas','label'=>'Revendas','icon'=>'fa-solid fa-user','url'=>'config-revendas.php'],
        ['key'=>'manutencao','label'=>'Manutenção','icon'=>'fa-solid fa-flask','url'=>'manutencao.php'],
        ['key'=>'estilo','label'=>'Estilo','icon'=>'fa-solid fa-palette','url'=>'estilo.php','tag'=>'Atualizado','tag_class'=>'updated'],
        ['key'=>'dominio_unico','label'=>'Domínio','icon'=>'fa-regular fa-window-maximize','url'=>'dominio.php'],
    ],
];

// Administrador SaaS e Master de testes possuem menus diferentes.
// Somente a pagina administrativa explicitamente autorizada mostra este atalho.
if (panelIsSuperAdmin($authUser)) {
    $wsMenuTenant = (int) whiteLabelCurrentTenantId();
    if ($wsMenuTenant >= 0) {
        // Master (tenant 0) preserva os recursos normais de um painel.
        // A Central SaaS continua exclusiva da sessao administrativa.
        $menuSections['MINHAS FERRAMENTAS'] = [
            ['key'=>'saas_referrals','label'=>'Indique e ganhe','icon'=>'fa-solid fa-gift','url'=>'/indicacoes-painel.php'],
            ['key'=>'ws_requests','label'=>'Solicitações e melhorias','icon'=>'fa-regular fa-comment-dots','url'=>'solicitacoes.php'],
        ];
        if ($wsMenuTenant > 0) {
            array_unshift($menuSections['MINHAS FERRAMENTAS'],
                ['key'=>'ws_subscription','label'=>'Minha Assinatura','icon'=>'fa-solid fa-calendar-check','url'=>'renovar-assinatura.php']);
        }
    }
    if ($wsMenuTenant === 0 && !empty($wsSaasAdminPage)
        && !empty($_SESSION['admin_saas'])
        && (int) ($_SESSION['admin_saas_id'] ?? 0) === (int) ($authUser['account_id'] ?? 0)) {
        $menuSections['ADMINISTRAÇÃO SAAS'] = [
            ['key'=>'ws_saas','label'=>'Central SaaS','icon'=>'fa-solid fa-building-columns','url'=>'/superadmin.php'],
            ['key'=>'ws_publicacoes','label'=>'Publicações','icon'=>'fa-solid fa-bullhorn','url'=>'/ws7-publicacoes.php'],
        ];
    }
}

function panelE(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}


/**
 * URL base real do painel.
 *
 * Evita 404 quando o painel está instalado em subpasta ou quando a
 * hospedagem usa uma rota amigável antes do arquivo PHP. Todos os links,
 * assets e endpoints relativos passam a resolver a partir da pasta real
 * do painel, e não da URL exibida no navegador.
 */
function panelLocalUrl(string $path = ''): string
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    $base = rtrim(str_replace('\\', '/', dirname($script)), '/.');
    if ($base === '/' || $base === '.') $base = '';

    $path = ltrim($path, '/');
    if ($path === '') return ($base !== '' ? $base : '') . '/';
    return ($base !== '' ? $base : '') . '/' . $path;
}

/**
 * Não exibe no menu um arquivo PHP que não existe no pacote instalado.
 * Isso impede links mortos de abrirem a página 404 da hospedagem.
 */
function panelMenuTargetExists(array $item): bool
{
    $url = trim((string)($item['url'] ?? ''));
    if ($url === '' || str_starts_with($url, '#')) return true;
    if (preg_match('~^https?://~i', $url)) return true;

    $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
    if ($path === '' || !str_ends_with(strtolower($path), '.php')) return true;

    $local = dirname(__DIR__) . '/' . ltrim($path, '/');
    return is_file($local);
}

function panelMenuItemAllowed(string $key): bool
{
    $user = panelCurrentUser(false);
    if (!$user) return false;

    // Tickets podem ser desligados globalmente em Configurações > Geral.
    if ($key === 'tickets' && !panelSettingBool('general.tickets_enabled', true)) {
        return false;
    }

    if (panelIsSuperAdmin($user)) return true;

    // Sempre disponíveis para qualquer conta autenticada.
    if (in_array($key, ['dashboard','perfil','integracoes','sessoes_ativas','sair'], true)) {
        return true;
    }
    /* WS_CONTENT_R6_PATCH: automações reservadas ao proprietário de cada painel */
    if ($key === 'ws_automacao') return false;
    if ($key === 'tickets') return true;

    // Configurações globais pertencem ao dono do painel. Revendas não podem
    // alterar políticas que afetem todas as árvores.
    if (in_array($key, ['geral','config_clientes','config_revendas','manutencao','estilo','dominio_unico'], true)) {
        return false;
    }

    /*
     * SISTEMA é uma área administrativa reservada.
     * Regra fixa:
     * - Super Admin: já retornou true acima e enxerga tudo.
     * - Dono de Servidor: enxerga SOMENTE "Servidores".
     * - Admin, Revenda Ultra, Revenda Master, Revenda, Atendimento,
     *   perfis personalizados e demais níveis: não enxergam nenhum item
     *   da seção SISTEMA, mesmo que permissões antigas estejam marcadas.
     */
    // Bloqueio de Teste é a única exceção da área SISTEMA: qualquer nível
    // que recebeu a permissão pode visualizar/gerenciar essa página.
    if ($key === 'servidores') {
        require_once __DIR__.'/server_permissions.php';
        return panelServerCan('view',$user);
    }
    if ($key === 'bloqueio_teste') {
        return panelUserHasAnyPermission(['trial_blocker.view','trial_blocker.create'], $user);
    }

    $systemMenuKeys = [
        'avisos_sistema', 'bloqueio_teste', 'servidores', 'planos',
        'planos_preco', 'pacote_creditos', 'pacote_creditos_preco',
        'permissoes', 'template_playlist'
    ];
    if (in_array($key, $systemMenuKeys, true)) {
        // Super Admin já retornou true no início desta função.
        // Fora dele, somente o perfil Dono de Servidor enxerga Servidores.
        // A verificação fica autocontida para não quebrar o header se arquivos
        // forem atualizados em ordem diferente durante o upload.
        return $key === 'servidores' && panelUserHasAnyPermission([
            'servers.view','servers.create','servers.create_iptv',
            'servers.edit','servers.delete','servers.order','servers.resync','servers.check_status'
        ], $user);
    }

    /*
     * Áreas principais: usam o MESMO critério das páginas.
     * Assim qualquer permissão de Clientes/Servidores realmente faz o item
     * aparecer no header para Admin, Ultra, Master, Revenda etc.
     */
    if ($key === 'clientes') {
        return panelUserCanPrefix('clients.', $user);
    }
    if ($key === 'revendas') {
        return panelUserHasAnyPermission([
            'resellers.pages','resellers.create','resellers.edit','resellers.edit_master',
            'resellers.delete','resellers.block','resellers.unblock',
            'resellers.impersonate'
        ], $user);
    }

    if (in_array($key, ['ws_whatsapp','ws_pagamentos'], true)) return true;
    if ($key === 'ws_aparencia') return panelIsSuperAdmin($user) || panelUserCan('settings.style', $user);
    if ($key === 'ws_upgrade') return panelIsSuperAdmin($user);

    $exact = [
        'avisos_cloud' => 'notice.view',
        'comprar_creditos' => 'credits.buy',
        'tickets' => 'resellers.support_tickets',
        'link_indicacao' => 'resellers.referral_link',
        'conexoes_ao_vivo' => 'resellers.live_connections',
        'migracao_cliente' => 'clients.use_migration',
        'excluir_massa' => 'clients.mass_delete',
        'avisos_sistema' => 'notice.view',
        'bloqueio_teste' => 'trial_blocker.view',
        'planos' => 'plans.create',
        'planos_preco' => 'resellers.plan_prices',
        'pacote_creditos' => 'credit_packages.view',
        'pacote_creditos_preco' => 'credit_packages.prices',
        'geral' => 'settings.general',
        'config_clientes' => 'settings.clients',
        'config_revendas' => 'settings.resellers',
        'manutencao' => 'settings.maintenance',
        'estilo' => 'settings.style',
        'dominio_unico' => 'settings.domain',
        'novos_conteudos' => 'resellers.new_content',
        'estatisticas_servidores' => 'servers.view_statistics_counters',
        'teste_automatico_botbot' => 'chatbot.auto_test',
        'template_playlist' => 'playlist_template.view',
        'vendas_creditos' => 'credits.view_transactions',
    ];

    if (isset($exact[$key])) {
        return panelUserCan($exact[$key], $user);
    }

    $any = [
        'estatisticas_clientes' => ['resellers.connection_counter','resellers.live_connections'],
        'estatisticas_revendas' => ['resellers.connection_counter','resellers.pages'],
        'renovar_mensalistas' => ['resellers.monthly'],
        'atualizacao_mensalistas' => ['resellers.monthly'],
        'lembrete_mensalista' => ['resellers.monthly'],
        'planos_mensalista' => ['system.monthly_plans','resellers.monthly'],
        'renovacoes_clientes' => ['clients.edit_expiry','clients.edit_any','clients.edit_all_clients_resellers'],
        'renovacoes_mensalistas' => ['resellers.monthly'],
    ];

    if (isset($any[$key])) {
        return panelUserHasAnyPermission($any[$key], $user);
    }


    return false;
}

/**
 * Nunca deixa um erro de permissão interromper o HTML do header.
 * Se houver arquivo antigo em cache/upload parcial, o item é ocultado,
 * mas o restante da página continua sendo renderizado.
 */
function panelMenuItemAllowedSafe(string $key): bool
{
    try {
        return panelMenuItemAllowed($key);
    } catch (Throwable $e) {
        return false;
    }
}

function panelBuildFavoriteMenu(array $menuSections, array $favoriteKeys): array
{
    if (!$favoriteKeys) return [];

    $byKey = [];
    foreach ($menuSections as $section => $items) {
        if ($section === 'FAVORITOS') continue;
        foreach ($items as $item) {
            $key = (string)($item['key'] ?? '');
            if ($key !== '') $byKey[$key] = $item;
        }
    }

    $favorites = [];
    foreach ($favoriteKeys as $key) {
        if (!isset($byKey[$key])) continue;
        if (!panelMenuItemAllowedSafe($key)) continue;
        if (!panelMenuTargetExists($byKey[$key])) continue;
        $favorites[] = $byKey[$key];
    }
    return $favorites;
}

function renderSidebarMenu(array $menuSections, string $activeMenu, array $favoriteKeys = []): void
{
    $favoriteLookup = array_fill_keys($favoriteKeys, true);

    foreach ($menuSections as $section => $items) {
        $allowedItems = [];
        foreach ($items as $item) {
            if (panelMenuItemAllowedSafe((string)$item['key']) && panelMenuTargetExists($item)) {
                $allowedItems[] = $item;
            }
        }
        if (!$allowedItems) continue;

        echo '<div class="menu-group" data-menu-section="' . panelE($section) . '">';
        echo '<div class="menu-group-title">' . panelE($section) . '</div>';

        foreach ($allowedItems as $item) {
            $key = (string)$item['key'];
            $active = $activeMenu === $key ? ' active' : '';
            $isFavorite = isset($favoriteLookup[$key]);
            $canFavorite = !in_array($key, ['sair'], true);

            echo '<div class="menu-link-row">';
            echo '<a class="menu-link' . $active . '" href="' . panelE(panelLocalUrl((string)$item['url'])) . '" data-menu-search="' . panelE(function_exists('mb_strtolower') ? mb_strtolower((string)$item['label'], 'UTF-8') : strtolower((string)$item['label'])) . '">';
            echo '<span class="menu-icon"><i class="' . panelE((string)$item['icon']) . '"></i></span>';
            echo '<span class="menu-text">' . panelE((string)$item['label']) . '</span>';

            if (!empty($item['badge']) || !empty($item['badge_live'])) {
                $badgeClass = !empty($item['badge_class']) ? ' ' . $item['badge_class'] : '';
                $live = !empty($item['badge_live']) ? ' data-live-badge="' . panelE((string)$item['badge_live']) . '"' : '';
                $hidden = empty($item['badge']) ? ' style="display:none"' : '';
                echo '<span class="menu-badge' . $badgeClass . '"' . $live . $hidden . '>' . panelE((string)$item['badge']) . '</span>';
            }
            if (!empty($item['tag'])) {
                $tagClass = !empty($item['tag_class']) ? ' ' . $item['tag_class'] : '';
                echo '<span class="menu-tag' . $tagClass . '">' . panelE((string)$item['tag']) . '</span>';
            }
            echo '</a>';

            if ($canFavorite) {
                $title = $isFavorite ? 'Remover dos favoritos' : 'Adicionar aos favoritos';
                $icon = $isFavorite ? 'fa-solid fa-star' : 'fa-regular fa-star';
                echo '<button type="button" class="menu-favorite-btn' . ($isFavorite ? ' is-favorite' : '') . '" data-menu-favorite="' . panelE($key) . '" data-favorite-state="' . ($isFavorite ? '1' : '0') . '" title="' . panelE($title) . '" aria-label="' . panelE($title) . '"><i class="' . $icon . '"></i></button>';
            }
            echo '</div>';
        }

        echo '</div>';
    }
}

/*
 * R34 - restaura o comportamento visual original do menu.
 * Algumas versões antigas deixaram Teste Automático e Planos (Preço)
 * gravados como favoritos de forma automática. Fazemos uma limpeza ÚNICA
 * desses dois favoritos legados. Depois disso, cada usuário continua livre
 * para favoritar qualquer item manualmente pela estrela.
 */
try {
    if (panelSetting('ui.menu_r34_legacy_favorites_reset', '0') !== '1') {
        if (function_exists('panelEnsureMenuFavoritesSchema')) {
            panelEnsureMenuFavoritesSchema();
            panelDb()->exec("DELETE FROM panel_menu_favorites WHERE menu_key IN ('teste_automatico_botbot','planos_preco')");
        }
        panelSaveSettings(['ui.menu_r34_legacy_favorites_reset' => '1']);
    }
} catch (Throwable $e) {
    // Nunca deixa uma limpeza visual impedir o painel de abrir.
}

/*
 * R35 - nova limpeza única dos dois favoritos que ficaram gravados em
 * instalações onde o CSS da R34 não chegou a ser aplicado corretamente.
 * Depois desta limpeza, o usuário continua podendo favoritar manualmente.
 */
try {
    if (panelSetting('ui.menu_r35_legacy_favorites_reset', '0') !== '1') {
        if (function_exists('panelEnsureMenuFavoritesSchema')) {
            panelEnsureMenuFavoritesSchema();
            panelDb()->exec("DELETE FROM panel_menu_favorites WHERE menu_key IN ('teste_automatico_botbot','planos_preco')");
        }
        panelSaveSettings(['ui.menu_r35_legacy_favorites_reset' => '1']);
    }
} catch (Throwable $e) {
    // Correção apenas visual; nunca pode impedir o carregamento do painel.
}

$panelFavoriteKeys = function_exists('panelMenuFavoriteKeys') ? panelMenuFavoriteKeys($authUser) : [];
$panelFavoriteItems = panelBuildFavoriteMenu($menuSections, $panelFavoriteKeys);
if ($panelFavoriteItems) {
    $menuSections = ['FAVORITOS' => $panelFavoriteItems] + $menuSections;
}

$panelPermissionStateHash = function_exists('panelPermissionStateHash') ? panelPermissionStateHash($authUser) : '';
$panelCanTickets = panelSettingBool('general.tickets_enabled', true);
$panelTelegramUrl = panelSetting('general.telegram_url', '');
$panelWhatsappUrl = panelSetting('general.whatsapp_url', '');
$panelBrandLogo = panelBrandLogoUrl('dark');
$panelBrandName = panelBrandName();
$panelShowBranding = function_exists('panelBrandShowBranding') ? panelBrandShowBranding() : true;
$panelHasBrandLogo = function_exists('panelBrandLogoExists') ? panelBrandLogoExists('dark') : false;
$panelDefaultBrandLogo = function_exists('panelBrandLogoPath')
    && in_array(panelBrandLogoPath('dark'), ['assets/img/webstream-mark.svg', 'assets/img/login-logo.png'], true);
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<base href="<?= panelE(panelLocalUrl()) ?>">
<meta name="theme-color" content="#0b213f">
<title><?= panelE((string)$pageTitle) ?></title>
<script>window.PANEL_BASE_PATH = <?= json_encode(panelLocalUrl(), JSON_UNESCAPED_SLASHES) ?>;</script>
<script>try{document.documentElement.dataset.wsTheme=localStorage.getItem('webstream.theme')==='dark'?'dark':'light'}catch(e){document.documentElement.dataset.wsTheme='light'}</script>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/panel.css'))?>">
<?php if (!empty($pageStyles) && is_array($pageStyles)): ?>
    <?php foreach ($pageStyles as $style): ?>
        <link rel="stylesheet" href="<?= panelE(wsAssetVersion((string)$style)) ?>">
    <?php endforeach; ?>
<?php endif; ?>
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/webstream.css'))?>">
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-functional-v3.css'))?>">
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-mega-2026.css'))?>">
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-reference-v4.css'))?>">
<?php if ($activeMenu === 'dashboard'): ?>
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-reference-dashboard-v4.css'))?>">
<?php endif; ?>
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-reference-r3.css'))?>">
<link rel="stylesheet" href="<?=panelE(wsAssetVersion('assets/css/ws-reference-r4.css'))?>">
<?php if (whiteLabelCurrentTenantId() === 0): ?>
<link rel="icon" type="image/png" sizes="256x256" href="<?= panelE(wsAssetVersion('assets/img/ws-favicon-v18.png?v=r10')) ?>">
<link rel="shortcut icon" href="<?= panelE(wsAssetVersion('assets/img/ws-favicon-webstream.ico?v=r10')) ?>">
<link rel="apple-touch-icon" href="<?= panelE(wsAssetVersion('assets/img/ws-favicon-apple.png?v=r10')) ?>">
<?php else: ?>
<link rel="icon" href="<?= panelE($panelBrandLogo) ?>">
<?php endif; ?>

<style id="WS-PALETA-071A33-SEM-FLASH">
/* Cor uniforme desde a primeira renderizacao. */
html body[data-ws-page] { --sidebar: #071a33 !important; }
html body[data-ws-page] aside#sidebar.sidebar,
html body.ws-admin-r5 aside#ws12AdminMenu.ws-admin-sidebar {
  background: #071a33 !important;
  background-color: #071a33 !important;
  background-image: none !important;
  transition-property: transform, width, opacity !important;
}
html body[data-ws-page] aside#sidebar.sidebar .sidebar-head,
html body[data-ws-page] aside#sidebar.sidebar .sidebar-scroll {
  background: transparent !important;
  background-image: none !important;
}
</style>
<style><?php readfile(dirname(__DIR__).'/assets/css/ws-r22-ui.css'); ?></style>
<link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head>
<body data-ws-page="<?= panelE((string)$activeMenu) ?>" data-permission-state="<?= panelE($panelPermissionStateHash) ?>" data-panel-account="<?= panelE((string)($authUser['account_type'] ?? '') . ':' . (string)($authUser['account_id'] ?? 0)) ?>">

<div class="app-shell">

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<aside class="sidebar" id="sidebar">

    <div class="sidebar-head">
        <div class="brand-row ws-brand-row">
            <?php if ($panelShowBranding): ?>
                <div class="brand-logo ws-brand-identity<?= $panelDefaultBrandLogo ? ' is-default-brand' : '' ?>" title="<?= panelE($panelBrandName) ?>">
                    <?php if ($panelHasBrandLogo): ?>
                        <img src="<?= panelE($panelBrandLogo) ?>" alt="<?= $panelDefaultBrandLogo ? '' : panelE($panelBrandName) ?>" decoding="async">
                    <?php endif; ?>
                    <?php if ($panelDefaultBrandLogo || !$panelHasBrandLogo): ?>
                        <span class="ws-brand-name"><?= panelE($panelBrandName) ?></span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="brand-copy">
                <strong><?= panelE((string)$panelUser['name']) ?></strong>
                <span><?= panelE((string)$panelUser['credits']) ?></span>
                <small class="sidebar-role"><?= panelE((string)$panelUser['role']) ?></small>
            </div>
        </div>

        <div class="status-list">
            <div class="status-item">
                <span class="status-dot online"></span>
                <span title="Contas com atividade nos últimos 5 minutos neste painel"><span data-user-online-count><?= $panelUser['online'] === null ? '—' : (int)$panelUser['online'] ?></span> Usuários Online</span>
            </div>

            <div class="status-item two-factor <?= !empty($panelUser['two_factor']) ? 'enabled' : 'disabled' ?>">
                <i class="fa-solid fa-shield-halved"></i>
                <span>2FA <?= !empty($panelUser['two_factor']) ? 'Ativada' : 'Desativada' ?></span>
            </div>
        </div>

        <div class="menu-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input id="sidebarSearch" type="search" placeholder="Pesquisa rápida..." autocomplete="off">
            <kbd>Ctrl K</kbd>
        </div>
    </div>

    <div class="sidebar-scroll" id="sidebarScroll">
        <?php renderSidebarMenu($menuSections, $activeMenu, $panelFavoriteKeys); ?>
    </div>
</aside>

<header class="topbar">

    <div class="topbar-left">
        <button class="mobile-menu-btn" id="menuToggle" type="button" aria-label="Abrir menu">
            <i class="fa-solid fa-bars"></i>
        </button>

        <h1><?= panelE((string)$pageTitle) ?></h1>
    </div>

    <div class="topbar-actions">
        <a href="whatsapp.php" class="ws-connection-badge" data-ws-connection data-state="unknown"><i aria-hidden="true"></i><span>Verificando WhatsApp</span></a>
        <a class="top-action active" href="<?= panelE(panelLocalUrl('dashboard.php')) ?>" title="Dashboard">
            <i class="fa-regular fa-folder"></i>
        </a>

        <?php if ($panelTelegramUrl !== ''): ?>
        <a class="top-action" href="<?= panelE($panelTelegramUrl) ?>" target="_blank" rel="noopener noreferrer" title="Telegram">
            <i class="fa-brands fa-telegram"></i>
        </a>
        <?php endif; ?>
        <?php if ($panelWhatsappUrl !== ''): ?>
        <a class="top-action" href="<?= panelE($panelWhatsappUrl) ?>" target="_blank" rel="noopener noreferrer" title="WhatsApp">
            <i class="fa-brands fa-whatsapp"></i>
        </a>
        <?php endif; ?>

        <?php if ($panelCanTickets): ?>
        <a class="top-action top-action-with-badge" href="<?= panelE(panelLocalUrl('tickets.php')) ?>" title="Mensagens">
            <i class="fa-solid fa-comments"></i>
            <span class="top-live-badge" data-live-badge="tickets" <?= $panelTicketUnreadCount>0?'':'style="display:none"' ?>><?= $panelTicketUnreadCount>0?min(99,$panelTicketUnreadCount):'' ?></span>
        </a>
        <?php endif; ?>

        <button class="top-action" type="button" title="Tema">
            <i class="fa-solid fa-sun"></i>
        </button>

        <button class="top-action" type="button" title="Tela cheia" id="fullscreenBtn">
            <i class="fa-solid fa-expand"></i>
        </button>
    </div>

</header>

<nav class="mobile-bottom-nav" aria-label="Navegação rápida">
    <a class="mobile-bottom-item <?= $activeMenu === 'dashboard' ? 'active' : '' ?>" href="<?= panelE(panelLocalUrl('dashboard.php#teste-rapido')) ?>">
        <span class="mobile-bottom-icon"><i class="fa-solid fa-bolt"></i></span>
        <span>Teste Rápido</span>
    </a>
    <?php if (panelMenuItemAllowedSafe('clientes')): ?>
    <a class="mobile-bottom-item <?= $activeMenu === 'clientes' ? 'active' : '' ?>" href="<?= panelE(panelLocalUrl('clientes.php')) ?>">
        <span class="mobile-bottom-icon"><i class="fa-solid fa-users"></i></span>
        <span>Clientes</span>
    </a>
    <?php else: ?>
    <span class="mobile-bottom-item disabled"><span class="mobile-bottom-icon"><i class="fa-solid fa-users"></i></span><span>Clientes</span></span>
    <?php endif; ?>
    <?php if (panelMenuItemAllowedSafe('revendas')): ?>
    <a class="mobile-bottom-item <?= $activeMenu === 'revendas' ? 'active' : '' ?>" href="<?= panelE(panelLocalUrl('revendas.php')) ?>">
        <span class="mobile-bottom-icon"><i class="fa-solid fa-user"></i></span>
        <span>Revendas</span>
    </a>
    <?php else: ?>
    <span class="mobile-bottom-item disabled"><span class="mobile-bottom-icon"><i class="fa-solid fa-user"></i></span><span>Revendas</span></span>
    <?php endif; ?>
    <button class="mobile-bottom-item" type="button" id="mobileActionsBtn">
        <span class="mobile-bottom-icon"><i class="fa-solid fa-terminal"></i></span>
        <span>Ações</span>
    </button>
    <button class="mobile-bottom-item" type="button" id="mobileBottomMenu">
        <span class="mobile-bottom-icon"><i class="fa-solid fa-bars"></i></span>
        <span>Menu</span>
    </button>
</nav>

<script>
window.WEBSTREAM_MENU_FAVORITES = {csrf: <?= json_encode(panelCsrfToken()) ?>};
window.WEBSTREAM_PERMISSION_STATE = {
    hash: <?= json_encode($panelPermissionStateHash, JSON_UNESCAPED_SLASHES) ?>,
    pollUrl: 'auth_state.php',
    interval: 3000
};
</script>

<main class="app-content">
<?php if(whiteLabelCurrentTenantId()>0 && panelIsSuperAdmin($authUser)):
$ws12Access=wsSaasAccessState();$ws12Expiry=(int)($ws12Access['expires_at']??0);
if($ws12Expiry>time() && $ws12Expiry-time()<=3*86400):?>
<div class="ws12-expiry" role="status">Seu painel vence em <?=panelE((new DateTimeImmutable('@'.$ws12Expiry))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i'))?>. <a href="renovar-assinatura.php">Minha assinatura</a></div>
<?php endif;endif;?>
<?php
$wsMegaDescriptions = [
 'clientes'=>'Visualize seus clientes, filtre, importe e exporte com segurança.',
 'revendas'=>'Acompanhe sua rede de revendas e as permissões disponíveis.',
 'servidores'=>'Gerencie as conexões dos servidores configurados.',
 'planos'=>'Organize os planos reais cadastrados no painel.',
 'planos_preco'=>'Defina os preços praticados na sua operação.',
 'comprar_creditos'=>'Consulte os pacotes publicados pelo responsável pelo painel.',
 'pacote_creditos'=>'Cadastre suas quantidades e valores de créditos, sem pacotes automáticos.',
 'vendas_creditos'=>'Consulte as vendas e os pedidos registrados.',
 'renovacoes_clientes'=>'Filtre e acompanhe as renovações dos clientes.',
 'renovacoes_mensalistas'=>'Acompanhe o histórico de renovações dos mensalistas.',
 'renovar_mensalistas'=>'Consulte e renove suas revendas mensalistas.',
 'atualizacao_mensalistas'=>'Gerencie as atualizações de mensalistas.',
 'lembrete_mensalista'=>'Configure e acompanhe lembretes de mensalidade.',
 'planos_mensalista'=>'Gerencie os planos de mensalistas.',
 'conexoes_ao_vivo'=>'Visualize sessões e conexões realmente identificadas.',
 'estatisticas_clientes'=>'Indicadores baseados nos registros disponíveis do sistema.',
 'estatisticas_revendas'=>'Indicadores baseados nos registros disponíveis das revendas.',
 'estatisticas_servidores'=>'Verifique situação e estatísticas dos servidores cadastrados.',
 'tickets'=>'Acompanhe suas solicitações de suporte.',
 'avisos_cloud'=>'Consulte os avisos e comunicados disponíveis.',
 'avisos_sistema'=>'Crie e gerencie avisos para seus usuários.',
 'ws_whatsapp'=>'Personalize mensagens, valide a conexão e faça envios de teste controlados.',
 'ws_pagamentos'=>'Configure suas credenciais e teste a conexão sem emitir cobrança.',
 'sessoes_ativas'=>'Revise os acessos e sessões da sua conta.',
 'perfil'=>'Atualize as informações do seu perfil.',
 'novos_conteudos'=>'Gerencie os conteúdos encontrados nos servidores.',
 'migracao_cliente'=>'Acompanhe a migração dos clientes.',
 'excluir_massa'=>'Selecione registros com cuidado antes de excluir.',
 'link_indicacao'=>'Personalize seu link e acompanhe indicações.',
 'teste_automatico_botbot'=>'Configure as regras e acompanhe os testes automáticos.',
 'estilo'=>'Personalize o visual do seu painel.',
 'geral'=>'Ajuste as preferências gerais do seu painel.',
 'config_clientes'=>'Defina as configurações dos clientes.',
 'config_revendas'=>'Gerencie as configurações das revendas.',
 'manutencao'=>'Ajuste o modo de manutenção com segurança.',
 'dominio_unico'=>'Consulte e configure os domínios do seu painel.',
 'permissoes'=>'Organize o acesso a cada recurso do sistema.',
 'bloqueio_teste'=>'Configure regras de bloqueio de testes.',
 'template_playlist'=>'Personalize o modelo das informações de playlist.',
 'white_label'=>'Personalize os elementos de marca.',
 'ws_aparencia'=>'Personalize a tela de entrada do seu painel.',
 'ws_upgrade'=>'Consulte as informações de atualização do sistema.',
 'ws_news'=>'Leia os comunicados oficiais do WEBSTREAM.'
];
$wsMegaDescription = $wsMegaDescriptions[(string)$activeMenu] ?? 'Área de gerenciamento do WEBSTREAM.';
?>
<?php if ($activeMenu !== 'dashboard'): ?>
<div class="ws-reference-section-note" aria-label="Descrição da página">
 <i class="fa-solid fa-circle-info" aria-hidden="true"></i><span><?=panelE($wsMegaDescription)?></span>
</div>
<?php endif; ?>
