<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';

/**
 * Catálogo único de permissões.
 * Todos os perfis enxergam exatamente o mesmo catálogo;
 * o que muda é apenas o estado ligado/desligado de cada permissão.
 */
function panelPermissionCatalog(): array
{
    static $catalog = null;

    if (is_array($catalog)) {
        return $catalog;
    }

    $catalog = [
        // Aviso
        ['key'=>'notice.create','category'=>'Aviso','label'=>'criar aviso','description'=>'Criar avisos exibidos no painel.','risk'=>'global','admin'=>0],
        ['key'=>'notice.view','category'=>'Aviso','label'=>'ver aviso','description'=>'Ver avisos publicados no painel.','risk'=>'none','admin'=>1],

        // Bloqueador de Teste
        ['key'=>'trial_blocker.create','category'=>'Bloqueador de Teste','label'=>'criar bloqueador de testes','description'=>'Criar bloqueios globais por período que impedem a geração de testes em todo o painel.','risk'=>'global','admin'=>0],
        ['key'=>'trial_blocker.view','category'=>'Bloqueador de Teste','label'=>'ver bloqueio de testes','description'=>'Visualizar os períodos de bloqueio global de testes do painel.','risk'=>'none','admin'=>1],

        // Campanha de Bônus de Crédito
        ['key'=>'bonus_campaign.create','category'=>'Campanha de Bônus de Crédito','label'=>'criar campanhas de bônus de crédito','description'=>'Criar campanhas promocionais de bônus de crédito.','risk'=>'global','admin'=>0],
        ['key'=>'bonus_campaign.optout','category'=>'Campanha de Bônus de Crédito','label'=>'permitir que revendas desativem a participação nas campanhas de bônus de crédito','description'=>'Permitir que a revenda habilite ou desabilite bônus de crédito para suas próprias vendas.','risk'=>'none','admin'=>0],

        // Chatbot
        ['key'=>'chatbot.use','category'=>'Chatbot','label'=>'usar chatbot','description'=>'Abrir e usar o chatbot do painel.','risk'=>'none','admin'=>1],
        ['key'=>'chatbot.auto_test','category'=>'Chatbot','label'=>'usar teste automático do chatbot','description'=>'Executar as ferramentas automáticas de teste do chatbot.','risk'=>'none','admin'=>1],

        // Clientes
        ['key'=>'clients.block','category'=>'Clientes','label'=>'bloquear clientes','description'=>'Bloquear clientes gerenciados dentro da hierarquia da revenda.','risk'=>'none','admin'=>1],
        ['key'=>'clients.charge_expiry_change','category'=>'Clientes','label'=>'cobrar créditos quando mudar a data de vencimento do cliente','description'=>'Cobrar créditos ao estender a data de vencimento de um cliente.','risk'=>'none','admin'=>1],
        ['key'=>'clients.create','category'=>'Clientes','label'=>'criar cliente','description'=>'Criar clientes dentro da hierarquia da revenda.','risk'=>'none','admin'=>1],
        ['key'=>'clients.same_credentials','category'=>'Clientes','label'=>'criar cliente com o usuário e senha iguais','description'=>'Criar um cliente cujo usuário e senha são idênticos.','risk'=>'none','admin'=>0],
        ['key'=>'clients.unblock','category'=>'Clientes','label'=>'desbloquear clientes','description'=>'Desbloquear clientes gerenciados na hierarquia da revenda.','risk'=>'none','admin'=>1],
        ['key'=>'clients.edit_expiry','category'=>'Clientes','label'=>'editar data de vencimento do cliente','description'=>'Alterar a data de validade de um cliente.','risk'=>'none','admin'=>1],
        ['key'=>'clients.edit_any','category'=>'Clientes','label'=>'editar qualquer cliente','description'=>'Atualizar qualquer cliente da própria árvore de revendas. Somente o Super Admin tem alcance global.','risk'=>'none','admin'=>0],
        ['key'=>'clients.edit_reseller','category'=>'Clientes','label'=>'editar revenda de qualquer cliente','description'=>'Atribuir um cliente a outra revenda dentro da própria árvore.','risk'=>'none','admin'=>0],
        ['key'=>'clients.edit_password','category'=>'Clientes','label'=>'editar senha do cliente','description'=>'Alterar a senha de um cliente.','risk'=>'none','admin'=>1],
        ['key'=>'clients.edit_all_clients_resellers','category'=>'Clientes','label'=>'editar todos os clientes e todos os revendas','description'=>'Editar clientes e revendas dentro da própria árvore. Somente o Super Admin tem alcance global.','risk'=>'critical','admin'=>0],
        ['key'=>'clients.edit_username','category'=>'Clientes','label'=>'editar usuário do cliente','description'=>'Alterar o usuário de um cliente.','risk'=>'none','admin'=>1],
        ['key'=>'clients.delete','category'=>'Clientes','label'=>'excluir cliente','description'=>'Excluir clientes gerenciados dentro da hierarquia da revenda.','risk'=>'none','admin'=>1],
        ['key'=>'clients.mass_delete','category'=>'Clientes','label'=>'excluir clientes em massa','description'=>'Excluir vários clientes em uma única ação.','risk'=>'critical','admin'=>0],
        ['key'=>'clients.delete_any','category'=>'Clientes','label'=>'excluir qualquer cliente','description'=>'Excluir clientes dentro da própria árvore. Somente o Super Admin tem alcance global.','risk'=>'critical','admin'=>0],
        ['key'=>'clients.export','category'=>'Clientes','label'=>'exportar clientes','description'=>'Exportar registros de clientes do painel.','risk'=>'none','admin'=>0],
        ['key'=>'clients.enforce_password_rules','category'=>'Clientes','label'=>'forçar regras de senha','description'=>'Aplicar as regras de senha configuradas ao gerenciar clientes.','risk'=>'none','admin'=>1],
        ['key'=>'clients.enforce_username_rules','category'=>'Clientes','label'=>'forçar regras de usuário','description'=>'Aplicar as regras de usuário configuradas ao gerenciar clientes.','risk'=>'none','admin'=>1],
        ['key'=>'clients.import','category'=>'Clientes','label'=>'importar clientes','description'=>'Importar registros de clientes para o painel.','risk'=>'none','admin'=>0],
        ['key'=>'clients.mass_migrate_servers','category'=>'Clientes','label'=>'migrar clientes em massa entre servidores','description'=>'Mover vários clientes entre servidores em uma única ação.','risk'=>'critical','admin'=>0],
        ['key'=>'clients.migrate_m3u','category'=>'Clientes','label'=>'migrar clientes usando m3u','description'=>'Importar e migrar clientes de uma origem M3U.','risk'=>'none','admin'=>1],
        ['key'=>'clients.migrate_server','category'=>'Clientes','label'=>'migrar servidor','description'=>'Transferir dados suportados de um servidor para outro.','risk'=>'none','admin'=>1],
        ['key'=>'clients.edit_plan_value','category'=>'Clientes','label'=>'pode editar valor do plano do cliente','description'=>'Alterar o preço do plano atribuído a um cliente.','risk'=>'none','admin'=>0],
        ['key'=>'clients.restore_deleted','category'=>'Clientes','label'=>'restaurar clientes excluídos','description'=>'Restaurar clientes que foram excluídos anteriormente.','risk'=>'none','admin'=>0],
        ['key'=>'clients.use_migration','category'=>'Clientes','label'=>'usar migração de cliente','description'=>'Usar as ferramentas de migração de clientes.','risk'=>'none','admin'=>1],
        ['key'=>'clients.view_m3u_buttons','category'=>'Clientes','label'=>'ver botões m3u na página de clientes','description'=>'Ver ações M3U na página de gerenciamento de clientes.','risk'=>'none','admin'=>1],

        // Configurações
        ['key'=>'settings.clients','category'=>'Configurações','label'=>'acessar configurações de clientes','description'=>'Alterar configurações de cliente em todo o painel.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.developers','category'=>'Configurações','label'=>'acessar configurações de desenvolvedores','description'=>'Alterar configurações de desenvolvedor e API.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.domain','category'=>'Configurações','label'=>'acessar configurações de domínio','description'=>'Alterar as configurações do domínio principal do painel.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.style','category'=>'Configurações','label'=>'acessar configurações de estilo','description'=>'Alterar configurações de identidade visual e aparência do painel.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.maintenance','category'=>'Configurações','label'=>'acessar configurações de manutenção','description'=>'Alterar configurações do modo de manutenção.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.resellers','category'=>'Configurações','label'=>'acessar configurações de revendas','description'=>'Alterar configurações gerais de revendas.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.general','category'=>'Configurações','label'=>'acessar configurações gerais','description'=>'Alterar configurações gerais do painel.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.domain_whois','category'=>'Configurações','label'=>'atualizar configurações de atualização de domínio WHOIS','description'=>'Alterar configurações da atualização automática de WHOIS de domínio.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.backup','category'=>'Configurações','label'=>'atualizar configurações de backup','description'=>'Alterar configuração e agendamento de backup.','risk'=>'critical','admin'=>0],
        ['key'=>'settings.logs','category'=>'Configurações','label'=>'atualizar configurações de logs','description'=>'Alterar configurações de retenção e coleta de logs.','risk'=>'critical','admin'=>0],

        // Créditos
        ['key'=>'credits.charge_extra_connections','category'=>'Créditos','label'=>'cobrar créditos por conexões/telas extras','description'=>'Cobrar créditos ao adicionar conexões extras para clientes.','risk'=>'none','admin'=>1],
        ['key'=>'credits.buy','category'=>'Créditos','label'=>'comprar créditos','description'=>'Comprar créditos pelo painel.','risk'=>'none','admin'=>1],
        ['key'=>'credits.price_below_master','category'=>'Créditos','label'=>'configurar preço de crédito abaixo do master','description'=>'Definir um preço de crédito abaixo do preço da revenda master.','risk'=>'none','admin'=>0],
        ['key'=>'credits.infinite','category'=>'Créditos','label'=>'crédito infinito','description'=>'Concluir ações suportadas sem verificar o saldo de créditos disponível.','risk'=>'critical','admin'=>1],
        ['key'=>'credits.view_transactions','category'=>'Créditos','label'=>'pode ver transações de créditos','description'=>'Visualizar o histórico de transações de crédito.','risk'=>'none','admin'=>1],
        ['key'=>'credits.remove','category'=>'Créditos','label'=>'remover créditos','description'=>'Deduzir créditos do saldo de uma revenda.','risk'=>'none','admin'=>1],
        ['key'=>'credits.remove_bonus','category'=>'Créditos','label'=>'remover créditos bônus','description'=>'Remover créditos bônus do saldo de uma revenda.','risk'=>'critical','admin'=>0],
        ['key'=>'credits.transfer','category'=>'Créditos','label'=>'transferir créditos','description'=>'Transferir créditos entre contas de revenda permitidas.','risk'=>'none','admin'=>1],
        ['key'=>'credits.sell','category'=>'Créditos','label'=>'vender créditos','description'=>'Vender créditos para revendas dentro da hierarquia permitida.','risk'=>'none','admin'=>1],
        ['key'=>'credits.view_own','category'=>'Créditos','label'=>'ver a própria quantidade de créditos','description'=>'Ver o seu saldo de créditos.','risk'=>'none','admin'=>1],
        ['key'=>'credits.view_any','category'=>'Créditos','label'=>'ver quantidade de créditos','description'=>'Ver saldos de créditos mostrados no painel.','risk'=>'none','admin'=>1],

        // Outro
        ['key'=>'other.manage_addons','category'=>'Outro','label'=>'manage panel addons','description'=>'Gerenciar e controlar os addons e recursos complementares pagos do painel.','risk'=>'critical','admin'=>0],

        // Pacotes de Créditos
        ['key'=>'credit_packages.view','category'=>'Pacotes de Créditos','label'=>'ver pacote de créditos','description'=>'Exibir a página Pacote de Créditos no menu Sistema.','risk'=>'none','admin'=>1],
        ['key'=>'credit_packages.prices','category'=>'Pacotes de Créditos','label'=>'configurar os preços dos pacotes de créditos','description'=>'Exibir e configurar Pacote de Créditos (Preço).','risk'=>'none','admin'=>1],
        ['key'=>'credit_packages.create','category'=>'Pacotes de Créditos','label'=>'criar pacote de créditos','description'=>'Criar pacotes de crédito para revendas comprarem.','risk'=>'global','admin'=>0],

        // Permissões
        ['key'=>'permissions.manage','category'=>'Permissões','label'=>'gerenciar permissões (reservado ao Superadmin)','description'=>'O gerenciamento global de permissões permanece exclusivo do Superadmin. Marcar esta opção não libera a página Permissões.','risk'=>'critical','admin'=>0],
        ['key'=>'permissions.create_admin','category'=>'Permissões','label'=>'criar admin','description'=>'Criar revendas com a permissão de administrador.','risk'=>'none','admin'=>0],
        ['key'=>'permissions.create_support','category'=>'Permissões','label'=>'criar atendimento à cliente','description'=>'Criar revendas com permissão de serviços ao cliente.','risk'=>'none','admin'=>0],
        ['key'=>'permissions.create_server_owner','category'=>'Permissões','label'=>'criar dono de servidor','description'=>'Criar revendas com permissão de proprietário de servidor.','risk'=>'none','admin'=>0],
        ['key'=>'permissions.create_reseller','category'=>'Permissões','label'=>'criar revenda','description'=>'Criar revendas com permissão de revenda.','risk'=>'none','admin'=>1],
        ['key'=>'permissions.create_master','category'=>'Permissões','label'=>'criar revenda master','description'=>'Criar revendas com permissão de revenda master.','risk'=>'none','admin'=>0],
        ['key'=>'permissions.create_ultra','category'=>'Permissões','label'=>'criar revenda ultra','description'=>'Criar revendas com permissão de revenda ultra.','risk'=>'none','admin'=>1],

        // Plano
        ['key'=>'plans.create','category'=>'Plano','label'=>'criar plano','description'=>'Criar planos de serviço para clientes.','risk'=>'global','admin'=>0],

        // Relatórios

        // Revendas
        ['key'=>'resellers.edit','category'=>'Revendas','label'=>'editar revendas','description'=>'Editar os dados das revendas gerenciadas na sua hierarquia. Alterar a hierarquia, mensalidade ou DNS requer ainda as permissões específicas.','risk'=>'global','admin'=>1],
        ['key'=>'resellers.pages','category'=>'Revendas','label'=>'acessar páginas de revendas','description'=>'Abrir e usar as páginas de gestão de revendas disponíveis para esta permissão.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.support_tickets','category'=>'Revendas','label'=>'acessar tickets de suporte','description'=>'Visualizar e usar os tickets de suporte disponíveis para a revenda.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.activate_app','category'=>'Revendas','label'=>'ativar aplicativo','description'=>'Ativar o aplicativo móvel para clientes e revendas.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.block','category'=>'Revendas','label'=>'bloquear revendas','description'=>'Bloquear revendas gerenciadas dentro da hierarquia da revenda.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.plan_prices','category'=>'Revendas','label'=>'configurar os preços dos planos','description'=>'Definir preços específicos de revenda para planos de serviço.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.2fa_app','category'=>'Revendas','label'=>'configurar verificação em 2 etapas usando aplicativo para a conta','description'=>'Configurar verificação em duas etapas baseada em aplicativo para a conta conectada.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.2fa_email','category'=>'Revendas','label'=>'configurar verificação em 2 etapas usando email para a conta','description'=>'Configurar verificação em duas etapas baseada em e-mail para a conta conectada.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.2fa_telegram','category'=>'Revendas','label'=>'configurar verificação em 2 etapas usando telegram para a conta','description'=>'Configurar verificação em duas etapas baseada no Telegram para a conta conectada.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.create','category'=>'Revendas','label'=>'criar novos revendas','description'=>'Criar novos revendas dentro da hierarquia permitida.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.unblock','category'=>'Revendas','label'=>'desbloquear revendas','description'=>'Desbloquear revendas gerenciadas na hierarquia da revenda.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.edit_master','category'=>'Revendas','label'=>'editar revenda master do revenda','description'=>'Atribuir uma revenda a uma revenda master diferente.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.message_own_subresellers','category'=>'Revendas','label'=>'enviar mensagem para os próprios subrevendas','description'=>'Enviar mensagens para subrevendas diretas e aninhadas na hierarquia da revenda.','risk'=>'none','admin'=>0],
        ['key'=>'resellers.message_all_subresellers','category'=>'Revendas','label'=>'enviar mensagem para subrevendas','description'=>'Enviar mensagens para subrevendas em todo o painel.','risk'=>'none','admin'=>0],
        ['key'=>'resellers.delete_any','category'=>'Revendas','label'=>'excluir qualquer revenda','description'=>'Excluir permanentemente qualquer revenda em todo o painel.','risk'=>'critical','admin'=>0],
        ['key'=>'resellers.delete','category'=>'Revendas','label'=>'excluir revenda','description'=>'Excluir revendas gerenciadas dentro da hierarquia da revenda.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.impersonate','category'=>'Revendas','label'=>'fazer login como qualquer revenda (impersonar)','description'=>'Entrar como qualquer revenda em todo o painel.','risk'=>'critical','admin'=>0],
        ['key'=>'resellers.migrate_panel','category'=>'Revendas','label'=>'migrar revenda para outro painel','description'=>'Transferir uma revenda e seus registros suportados para outro painel.','risk'=>'critical','admin'=>0],
        ['key'=>'resellers.move_between_resellers','category'=>'Revendas','label'=>'mover revendas de um revenda para outro','description'=>'Transferir revendas para outro revenda acima.','risk'=>'critical','admin'=>0],
        ['key'=>'resellers.master_show_contact','category'=>'Revendas','label'=>'permitir ao master mostrar detalhes de contato aos revendas','description'=>'Permitir que subrevendas escolham se seus dados de contato serão visíveis.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.price_below_table','category'=>'Revendas','label'=>'pode configurar preço abaixo da tabela','description'=>'Definir preços de plano com valor abaixo do valor configurado pela revenda master.','risk'=>'none','admin'=>0],
        ['key'=>'resellers.edit_dns','category'=>'Revendas','label'=>'pode editar o dns do revenda','description'=>'Alterar o endereço DNS atribuído a uma revenda.','risk'=>'none','admin'=>0],
        ['key'=>'resellers.monthly','category'=>'Revendas','label'=>'pode ter revenda mensalista','description'=>'Configurar cobrança por assinatura para revendas.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.restore_deleted','category'=>'Revendas','label'=>'restaurar revendas excluídas','description'=>'Restaurar revendas que foram excluídas anteriormente.','risk'=>'none','admin'=>0],
        ['key'=>'resellers.referral_link','category'=>'Revendas','label'=>'usar link de indicação de revenda','description'=>'Criar e usar links de indicação para revendas.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.live_connections','category'=>'Revendas','label'=>'ver conexões ao vivo','description'=>'Visualizar as conexões ativas de clientes.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.connection_counter','category'=>'Revendas','label'=>'ver contador de conexões','description'=>'Visualizar o número de contas com vencimento próximo.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.new_content','category'=>'Revendas','label'=>'ver novos conteúdos','description'=>'Visualizar conteúdo adicionado recentemente no servidor.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.own_name_sidebar','category'=>'Revendas','label'=>'ver o próprio nome na barra lateral do painel','description'=>'Ver o usuário da conta logada.','risk'=>'none','admin'=>1],
        ['key'=>'resellers.view_deleted','category'=>'Revendas','label'=>'ver revendas excluídos','description'=>'Ver revendas que foram excluídos.','risk'=>'none','admin'=>0],
        ['key'=>'resellers.view_online_users','category'=>'Revendas','label'=>'visualizar usuários online','description'=>'Ver revendas que estão atualmente online.','risk'=>'none','admin'=>0],

        // Servidores
        ['key'=>'servers.edit','category'=>'Servidores','label'=>'editar servidor','description'=>'Modificar as configurações dos servidores do painel.','risk'=>'global','admin'=>0],
        ['key'=>'servers.delete','category'=>'Servidores','label'=>'excluir servidor','description'=>'Excluir servidores do painel.','risk'=>'critical','admin'=>0],
        ['key'=>'servers.order','category'=>'Servidores','label'=>'ordenar servidor','description'=>'Alterar a ordem de exibição de servidores.','risk'=>'none','admin'=>0],
        ['key'=>'servers.create','category'=>'Servidores','label'=>'criar servidor','description'=>'Adicionar servidores ao painel.','risk'=>'none','admin'=>0],
        ['key'=>'servers.create_app','category'=>'Servidores','label'=>'criar servidor app','description'=>'Adicionar servidores de aplicativo ao painel.','risk'=>'none','admin'=>0],
        ['key'=>'servers.create_iptv','category'=>'Servidores','label'=>'criar servidor iptv','description'=>'Adicionar servidores IPTV ao painel.','risk'=>'none','admin'=>0],
        ['key'=>'servers.view_statistics_counters','category'=>'Servidores','label'=>'pode ver contadores dos servidores nas estatísticas dos servidores','description'=>'Visualizar os contadores e números gerais nas estatísticas dos servidores.','risk'=>'global','admin'=>1],
        ['key'=>'servers.resync','category'=>'Servidores','label'=>'ressincronizar servidor','description'=>'Ressincronizar dados do servidor com o painel.','risk'=>'none','admin'=>0],
        ['key'=>'servers.view','category'=>'Servidores','label'=>'ver servidor','description'=>'Ver servidores disponíveis para a função.','risk'=>'none','admin'=>1],
        ['key'=>'servers.check_status','category'=>'Servidores','label'=>'verificar status do servidor','description'=>'Verificar o status de disponibilidade atual dos servidores.','risk'=>'none','admin'=>0],

        // Sistema
        ['key'=>'playlist_template.view','category'=>'Sistema','label'=>'ver template de playlist padrão','description'=>'Exibir a página Template de Playlist Padrão no menu Sistema.','risk'=>'none','admin'=>1],
        ['key'=>'system.monthly_plans','category'=>'Sistema','label'=>'criar planos mensalistas','description'=>'Criar planos de assinatura para cobrança dos mensalistas.','risk'=>'global','admin'=>0],
        ['key'=>'system.reply_support','category'=>'Sistema','label'=>'responder tickets de suporte','description'=>'Gerenciar e responder tickets de suporte em todo o painel.','risk'=>'global','admin'=>0],

        // Solicitações de conteúdo
        ['key'=>'content_requests.settings','category'=>'Solicitações de conteúdo','label'=>'Atualizar configurações de solicitações de conteúdo','description'=>'Alterar as configurações da solicitação de conteúdo, incluindo perguntas da solicitação e webhooks de entrega.','risk'=>'critical','admin'=>0],
        ['key'=>'content_requests.create','category'=>'Solicitações de conteúdo','label'=>'Criar solicitação de conteúdo','description'=>'Enviar solicitações de conteúdo para servidores disponíveis à revenda.','risk'=>'none','admin'=>0],
        ['key'=>'content_requests.manage','category'=>'Solicitações de conteúdo','label'=>'Gerenciar solicitações de conteúdo','description'=>'Visualizar, comentar e alterar o status de todas as solicitações de conteúdo.','risk'=>'global','admin'=>0],
        ['key'=>'content_requests.view_own','category'=>'Solicitações de conteúdo','label'=>'Visualizar suas solicitações de conteúdo','description'=>'Visualizar solicitações de conteúdo criadas pela revenda conectada.','risk'=>'none','admin'=>0],
        ['key'=>'content_requests.view_all','category'=>'Solicitações de conteúdo','label'=>'Visualizar todas as solicitações de conteúdo','description'=>'Visualizar todas as solicitações de conteúdo no painel.','risk'=>'none','admin'=>0],
        ['key'=>'content_requests.vote','category'=>'Solicitações de conteúdo','label'=>'Votar em solicitações de conteúdo','description'=>'Votar em solicitações de conteúdo elegíveis.','risk'=>'none','admin'=>0],

        // Utilitários
        ['key'=>'utilities.unban_ip','category'=>'Utilitários','label'=>'desbloquear endereço ip','description'=>'Remover um endereço IP da lista de banidos.','risk'=>'none','admin'=>0],
    ];

    $order = 10;
    foreach ($catalog as &$item) {
        $item['sort_order'] = $order;
        $order += 10;
    }
    unset($item);

    return $catalog;
}

function panelPermissionDefaultRoles(): array
{
    return [
        ['name'=>'Admin','slug'=>'admin','is_system'=>1,'can_delete'=>0,'sort_order'=>10],
        ['name'=>'Atendimento à Cliente','slug'=>'atendimento-cliente','is_system'=>0,'can_delete'=>1,'sort_order'=>20],
        ['name'=>'Dono de Servidor','slug'=>'dono-servidor','is_system'=>1,'can_delete'=>0,'sort_order'=>30],
        ['name'=>'Revenda','slug'=>'revenda','is_system'=>0,'can_delete'=>1,'sort_order'=>40],
        ['name'=>'Revenda Master','slug'=>'revenda-master','is_system'=>0,'can_delete'=>0,'sort_order'=>50],
        ['name'=>'Revenda Ultra','slug'=>'revenda-ultra','is_system'=>0,'can_delete'=>1,'sort_order'=>60],
    ];
}

function panelPermissionSlug(string $value): string
{
    $value = trim($value);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($converted) && $converted !== '') {
            $value = $converted;
        }
    }
    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    $value = trim($value, '-');
    return $value !== '' ? $value : 'permissao';
}

function panelEnsurePermissionsSchema(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $db = panelDb();

    $db->exec("CREATE TABLE IF NOT EXISTS permission_roles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE COLLATE NOCASE,
        slug TEXT NOT NULL UNIQUE,
        is_system INTEGER NOT NULL DEFAULT 0,
        can_delete INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS permission_definitions (
        permission_key TEXT PRIMARY KEY,
        category TEXT NOT NULL,
        label TEXT NOT NULL,
        description TEXT NOT NULL DEFAULT '',
        risk_level TEXT NOT NULL DEFAULT 'none',
        sort_order INTEGER NOT NULL DEFAULT 0
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS permission_role_values (
        role_id INTEGER NOT NULL,
        permission_key TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 0,
        updated_at TEXT NOT NULL,
        PRIMARY KEY(role_id, permission_key),
        FOREIGN KEY(role_id) REFERENCES permission_roles(id) ON DELETE CASCADE,
        FOREIGN KEY(permission_key) REFERENCES permission_definitions(permission_key) ON DELETE CASCADE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS permission_assignments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        subject_type TEXT NOT NULL DEFAULT 'reseller',
        subject_id TEXT NOT NULL,
        role_id INTEGER NOT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        UNIQUE(subject_type, subject_id),
        FOREIGN KEY(role_id) REFERENCES permission_roles(id) ON DELETE RESTRICT
    )");

    $db->exec('CREATE INDEX IF NOT EXISTS idx_permission_roles_order ON permission_roles(sort_order, id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_permission_assignments_role ON permission_assignments(role_id)');

    // R27: funcionalidades removidas definitivamente do painel.
    foreach (['reports.login_history','reports.audit','resellers.buy_domain','settings.domains'] as $obsoletePermission) {
        $delValue = $db->prepare('DELETE FROM permission_role_values WHERE permission_key=:key');
        $delValue->execute([':key'=>$obsoletePermission]);
        $delDef = $db->prepare('DELETE FROM permission_definitions WHERE permission_key=:key');
        $delDef->execute([':key'=>$obsoletePermission]);
    }

    $now = date('Y-m-d H:i:s');

    $insertDef = $db->prepare("INSERT OR IGNORE INTO permission_definitions(
        permission_key, category, label, description, risk_level, sort_order
    ) VALUES(:permission_key,:category,:label,:description,:risk_level,:sort_order)");
    $updateDef = $db->prepare("UPDATE permission_definitions
        SET category=:category, label=:label, description=:description,
            risk_level=:risk_level, sort_order=:sort_order
        WHERE permission_key=:permission_key");

    foreach (panelPermissionCatalog() as $item) {
        $params = [
            ':permission_key'=>$item['key'],
            ':category'=>$item['category'],
            ':label'=>$item['label'],
            ':description'=>$item['description'],
            ':risk_level'=>$item['risk'],
            ':sort_order'=>$item['sort_order'],
        ];
        $insertDef->execute($params);
        $updateDef->execute($params);
    }

    $insertRole = $db->prepare("INSERT OR IGNORE INTO permission_roles(
        name, slug, is_system, can_delete, sort_order, created_at, updated_at
    ) VALUES(:name,:slug,:is_system,:can_delete,:sort_order,:created_at,:updated_at)");

    foreach (panelPermissionDefaultRoles() as $role) {
        $insertRole->execute([
            ':name'=>$role['name'],
            ':slug'=>$role['slug'],
            ':is_system'=>$role['is_system'],
            ':can_delete'=>$role['can_delete'],
            ':sort_order'=>$role['sort_order'],
            ':created_at'=>$now,
            ':updated_at'=>$now,
        ]);
    }

    $roles = $db->query('SELECT id, slug FROM permission_roles')->fetchAll();
    $catalog = panelPermissionCatalog();
    $insertValue = $db->prepare("INSERT OR IGNORE INTO permission_role_values(
        role_id, permission_key, enabled, updated_at
    ) VALUES(:role_id,:permission_key,:enabled,:updated_at)");

    // Compatibilidade: manter a capacidade antiga de editar revendas dos perfis
    // que ja tinham acesso operacional a Revendas. Depois o Superadmin pode
    // ativar/desativar resellers.edit independentemente das demais opcoes.
    $legacyEditPermission = $db->prepare("SELECT EXISTS(
        SELECT 1 FROM permission_role_values
        WHERE role_id=:role_id AND enabled=1
        AND permission_key IN (
            'resellers.pages','resellers.create','resellers.edit_master',
            'resellers.delete','resellers.block','resellers.unblock'
        )
    )");
    foreach ($roles as $role) {
        $roleId = (int)$role['id'];
        $slug = (string)$role['slug'];
        $legacyEditPermission->execute([':role_id'=>$roleId]);
        $legacyEditEnabled = (int)$legacyEditPermission->fetchColumn() === 1;
        $legacyEditPermission->closeCursor();

        foreach ($catalog as $item) {
            $enabled = 0;

            if ($item['key'] === 'resellers.edit') {
                $enabled = $slug === 'admin' || $legacyEditEnabled ? 1 : 0;
            } elseif ($slug === 'admin') {
                $enabled = !empty($item['admin']) ? 1 : 0;
            } elseif ($slug === 'atendimento-cliente' && $item['key'] === 'system.reply_support') {
                $enabled = 1;
            } elseif ($slug === 'dono-servidor' && in_array($item['key'], ['servers.view_statistics_counters', 'plans.create'], true)) {
                $enabled = 1;
            } elseif ($slug === 'revenda-ultra' && $item['key'] === 'credits.infinite') {
                $enabled = 1;
            }

            $insertValue->execute([
                ':role_id'=>$roleId,
                ':permission_key'=>$item['key'],
                ':enabled'=>$enabled,
                ':updated_at'=>$now,
            ]);
        }
    }

    $done = true;
}

function panelPermissionRoles(): array
{
    panelEnsurePermissionsSchema();
    $sql = "SELECT r.*, COUNT(a.id) AS assigned_count
            FROM permission_roles r
            LEFT JOIN permission_assignments a ON a.role_id = r.id
            GROUP BY r.id
            ORDER BY r.sort_order ASC, r.id ASC";
    return panelDb()->query($sql)->fetchAll() ?: [];
}

function panelPermissionRole(int $id): ?array
{
    panelEnsurePermissionsSchema();
    $st = panelDb()->prepare('SELECT * FROM permission_roles WHERE id=:id LIMIT 1');
    $st->execute([':id'=>$id]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

function panelPermissionRoleBySlug(string $slug): ?array
{
    panelEnsurePermissionsSchema();
    $st = panelDb()->prepare('SELECT * FROM permission_roles WHERE slug=:slug LIMIT 1');
    $st->execute([':slug'=>$slug]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

function panelPermissionDefinitions(): array
{
    panelEnsurePermissionsSchema();
    return panelDb()->query('SELECT * FROM permission_definitions ORDER BY sort_order ASC, permission_key ASC')->fetchAll() ?: [];
}

function panelPermissionRoleValues(int $roleId): array
{
    panelEnsurePermissionsSchema();
    $st = panelDb()->prepare('SELECT permission_key, enabled FROM permission_role_values WHERE role_id=:role_id');
    $st->execute([':role_id'=>$roleId]);
    $map = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $map[(string)$row['permission_key']] = (int)$row['enabled'] === 1;
    }
    return $map;
}

function panelPermissionRiskSummary(): array
{
    panelEnsurePermissionsSchema();
    $sql = "SELECT r.id AS role_id, r.name AS role_name, d.permission_key, d.label,
                   d.risk_level
            FROM permission_role_values v
            INNER JOIN permission_roles r ON r.id=v.role_id
            INNER JOIN permission_definitions d ON d.permission_key=v.permission_key
            WHERE v.enabled=1 AND d.risk_level IN ('critical','global')
            ORDER BY r.sort_order ASC, d.sort_order ASC";
    return panelDb()->query($sql)->fetchAll() ?: [];
}

function panelPermissionAllowedForRole(int $roleId, string $permissionKey): bool
{
    panelEnsurePermissionsSchema();
    $st = panelDb()->prepare('SELECT enabled FROM permission_role_values WHERE role_id=:role_id AND permission_key=:permission_key LIMIT 1');
    $st->execute([':role_id'=>$roleId, ':permission_key'=>$permissionKey]);
    return (int)$st->fetchColumn() === 1;
}

function panelPermissionRoleForSubject(string $subjectType, string $subjectId): ?array
{
    panelEnsurePermissionsSchema();
    $st = panelDb()->prepare("SELECT r.* FROM permission_assignments a
        INNER JOIN permission_roles r ON r.id=a.role_id
        WHERE a.subject_type=:subject_type AND a.subject_id=:subject_id LIMIT 1");
    $st->execute([':subject_type'=>$subjectType, ':subject_id'=>$subjectId]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}
