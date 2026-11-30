<?php
declare(strict_types=1);
$pageTitle = 'Configurações dos Clientes';
$activeMenu = 'config_clientes';
$pageStyles = ['assets/css/settings.css?v=20260831-r29'];
$pageScripts = ['assets/js/settings.js?v=20260831-r31'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/settings.php';
panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) { http_response_code(403); exit('Somente o Super Admin pode alterar as configurações globais.'); }
$cfg = panelSettingsByPrefix('clients');
$yn = static fn(string $name,string $value,string $current): string => '<select name="'.$name.'"><option value="1" '.($current==='1'?'selected':'').'>Sim</option><option value="0" '.($current!=='1'?'selected':'').'>Não</option></select>';
require __DIR__ . '/includes/header.php';
?>
<section class="settings-page" data-settings-page>
<form class="settings-card" data-settings-form action="configuracoes_api.php" method="post">
<input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>"><input type="hidden" name="action" value="save_clients">
<div class="settings-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" placeholder="Pesquisar" data-settings-search></div>

<div class="settings-row" data-settings-keywords="formato usuário senha credencial"><label>Formato de usuário/senha para clientes</label><div class="settings-control"><select name="credential_format"><option value="numeric" <?=$cfg['credential_format']==='numeric'?'selected':''?>>Numérico - 0-9</option><option value="letters" <?=$cfg['credential_format']==='letters'?'selected':''?>>Letras - A-Z</option><option value="alphanumeric" <?=$cfg['credential_format']==='alphanumeric'?'selected':''?>>Letras e números</option></select></div></div>
<div class="settings-row" data-settings-keywords="mínimo caracteres usuário senha"><label>Número Mínimo de Caracteres para o Usuário e Senha</label><div class="settings-control"><input type="number" name="min_credential_length" min="4" max="64" value="<?=panelE($cfg['min_credential_length'])?>"><div class="settings-info">Também controla o tamanho mínimo usado quando o painel gera credenciais aleatórias.</div></div></div>
<div class="settings-row" data-settings-keywords="máximo aleatório caracteres usuário senha"><label>Número Máximo Aleatório de Caracteres para o Usuário e Senha</label><div class="settings-control"><input type="number" name="max_random_length" min="4" max="128" value="<?=panelE($cfg['max_random_length'])?>"><div class="settings-warning">Precisa ser maior ou igual ao número mínimo de caracteres.</div></div></div>
<div class="settings-row" data-settings-keywords="excluir clientes vencidos dias"><label>Excluir clientes que venceram a mais de</label><div class="settings-control"><input type="number" name="delete_expired_clients_days" min="0" max="3650" value="<?=panelE($cfg['delete_expired_clients_days'])?>"><small>dias atrás · 0 desativa a regra automática</small></div></div>
<div class="settings-row" data-settings-keywords="excluir testes vencidos dias"><label>Excluir testes que venceram a mais de</label><div class="settings-control"><input type="number" name="delete_expired_tests_days" min="0" max="3650" value="<?=panelE($cfg['delete_expired_tests_days'])?>"><small>dias atrás · 0 desativa a regra automática</small></div></div>
<div class="settings-row" data-settings-keywords="dias confiança comportamento"><label>Comportamento dos dias de confiança</label><div class="settings-control"><select name="trust_days_behavior"><option value="add_original" <?=$cfg['trust_days_behavior']==='add_original'?'selected':''?>>Adicionar dias à data original</option><option value="add_today" <?=$cfg['trust_days_behavior']==='add_today'?'selected':''?>>Adicionar dias a partir de hoje</option></select></div></div>
<div class="settings-row" data-settings-keywords="migração servidor permitir"><label>Permitir Migração de Servidor</label><div class="settings-control"><?=$yn('allow_server_migration','1',$cfg['allow_server_migration'])?></div></div>
<div class="settings-row" data-settings-keywords="migração plano conexões maior"><label>Permitir migração para um plano com um número maior de conexões</label><div class="settings-control"><?=$yn('allow_higher_connections_migration','1',$cfg['allow_higher_connections_migration'])?><div class="settings-info">A regra é aplicada somente em migrações compatíveis entre servidores/tipos.</div></div></div>
<div class="settings-row" data-settings-keywords="vencimento 23 59 hora"><label>Configurar hora de vencimento para 23:59</label><div class="settings-control"><?=$yn('expiry_at_2359','1',$cfg['expiry_at_2359'])?></div></div>
<div class="settings-row" data-settings-keywords="vencimento ultrapassar mês"><label>Data de vencimento deve ultrapassar o mês</label><div class="settings-control"><?=$yn('expiry_may_cross_month','1',$cfg['expiry_may_cross_month'])?><div class="settings-info">Controla como datas no fim do mês são ajustadas em renovações.</div></div></div>
<div class="settings-row" data-settings-keywords="ignorar valor plano renovado"><label>Ignorar valor do plano do cadastro do cliente quando o plano for renovado</label><div class="settings-control"><?=$yn('ignore_plan_value_on_renew','1',$cfg['ignore_plan_value_on_renew'])?></div></div>
<div class="settings-row" data-settings-keywords="senha aleatória migrar"><label>Atualize a senha do cliente para uma senha aleatória ao migrar</label><div class="settings-control"><?=$yn('randomize_password_on_migrate','1',$cfg['randomize_password_on_migrate'])?></div></div>
<div class="settings-row" data-settings-keywords="caracteres não permitidos nome usuário senha"><label>Caracteres não permitidos no nome de usuário e senha</label><div class="settings-control"><input type="text" name="disallowed_sequences" value="<?=panelE($cfg['disallowed_sequences'])?>" placeholder="Ex.: 12345, abcdef"><div class="settings-info">Separe sequências com vírgula. Deixe em branco para desativar.</div></div></div>
<div class="settings-row" data-settings-keywords="chatbot testes ilimitados"><label>Permitir criação de testes ilimitados pelo chatbot</label><div class="settings-control"><?=$yn('chatbot_unlimited_tests','1',$cfg['chatbot_unlimited_tests'])?></div></div>
<div class="settings-actions"><button type="reset" class="btn-secondary">Descartar</button><button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Salvar</button></div>
</form></section>
<?php require __DIR__ . '/includes/footer.php'; ?>
