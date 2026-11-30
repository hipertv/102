<?php
declare(strict_types=1);
$pageTitle = 'Configurações de Revendas';
$activeMenu = 'config_revendas';
$pageStyles = ['assets/css/settings.css?v=20260831-r29'];
$pageScripts = ['assets/js/settings.js?v=20260831-r31'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/settings.php';
panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) { http_response_code(403); exit('Somente o Super Admin pode alterar as configurações globais.'); }
$cfg = panelSettingsByPrefix('resellers');
$yn = static fn(string $name,string $current): string => '<select name="'.$name.'"><option value="1" '.($current==='1'?'selected':'').'>Sim</option><option value="0" '.($current!=='1'?'selected':'').'>Não</option></select>';
$roleIds = json_decode((string)$cfg['no_recharge_role_ids'], true); if(!is_array($roleIds))$roleIds=[]; $roleIds=array_map('intval',$roleIds);
$roles=[]; try{$roles=panelDb()->query("SELECT id,name FROM permission_roles ORDER BY name COLLATE NOCASE")->fetchAll();}catch(Throwable $e){}
require __DIR__ . '/includes/header.php';
?>
<section class="settings-page" data-settings-page><form class="settings-card" data-settings-form action="configuracoes_api.php" method="post">
<input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>"><input type="hidden" name="action" value="save_resellers">
<div class="settings-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" placeholder="Pesquisar" data-settings-search></div>
<div class="settings-row" data-settings-keywords="mensagem bloqueado inativo login pagamento"><label>Mensagem para mostrar para o revenda quando o login dele estiver inativo</label><div class="settings-control"><input type="text" name="inactive_message" maxlength="500" value="<?=panelE($cfg['inactive_message'])?>"></div></div>
<div class="settings-row" data-settings-keywords="mínimo créditos criar revenda"><label>Número Mínimo de Créditos para Criar Revenda</label><div class="settings-control"><input type="number" min="0" name="min_create_credits" value="<?=panelE($cfg['min_create_credits'])?>"></div></div>
<div class="settings-row" data-settings-keywords="créditos mínimos transferência"><label>Créditos Mínimos para Transferência</label><div class="settings-control"><input type="number" min="0" name="min_transfer_credits" value="<?=panelE($cfg['min_transfer_credits'])?>"></div></div>
<div class="settings-row" data-settings-keywords="mínimo créditos gerar teste"><label>Número Mínimo de Créditos para Gerar Teste</label><div class="settings-control"><input type="number" min="0" name="min_test_credits" value="<?=panelE($cfg['min_test_credits'])?>"><div class="settings-info">Essa regra também é usada no Teste Rápido. A opção de permitir teste com saldo zero abaixo tem prioridade.</div></div></div>
<div class="settings-row" data-settings-keywords="configurar conexões clientes"><label>Permitir configurar o número de conexões dos clientes</label><div class="settings-control"><?=$yn('allow_configure_connections',$cfg['allow_configure_connections'])?></div></div>
<div class="settings-row" data-settings-keywords="reduzir conexões clientes"><label>Permitir reduzir conexões de clientes</label><div class="settings-control"><?=$yn('allow_reduce_connections',$cfg['allow_reduce_connections'])?></div></div>
<div class="settings-row" data-settings-keywords="máximo conexões clientes"><label>Número máximo de conexões dos clientes que o revenda pode configurar</label><div class="settings-control"><input type="number" min="1" max="1000" name="max_client_connections" value="<?=panelE($cfg['max_client_connections'])?>"><div class="settings-info">O Super Admin continua podendo configurar qualquer quantidade.</div></div></div>
<div class="settings-row" data-settings-keywords="migração cliente cobrança"><label>Bloquear/Migração de Cliente</label><div class="settings-control"><select name="migration_charge_mode"><option value="none" <?=$cfg['migration_charge_mode']==='none'?'selected':''?>>Sem cobrança adicional</option><option value="daily_0033" <?=$cfg['migration_charge_mode']==='daily_0033'?'selected':''?>>Cobrar 0,033 créditos por dia até a data de vencimento</option></select></div></div>
<div class="settings-row" data-settings-keywords="senha revenda símbolo"><label>A senha das revendas precisa ter pelo menos 1 símbolo</label><div class="settings-control"><?=$yn('require_password_symbol',$cfg['require_password_symbol'])?></div></div>
<div class="settings-row" data-settings-keywords="login zero créditos"><label>Permitir revenda logar se tiver zero créditos</label><div class="settings-control"><?=$yn('allow_login_zero_credits',$cfg['allow_login_zero_credits'])?></div></div>
<div class="settings-row" data-settings-keywords="teste zero créditos"><label>Permitir revenda criar teste se tiver zero créditos</label><div class="settings-control"><?=$yn('allow_test_zero_credits',$cfg['allow_test_zero_credits'])?></div></div>
<div class="settings-row" data-settings-keywords="inatividade deslogado minutos sessão"><label>Com quantos minutos de inatividade o revenda será deslogado do painel</label><div class="settings-control"><input type="number" min="5" max="1440" name="idle_minutes" value="<?=panelE($cfg['idle_minutes'])?>"><small>minutos</small></div></div>
<div class="settings-row" data-settings-keywords="grupos dias sem recarga"><label>Grupos afetados pela configuração de dias sem recarga</label><div class="settings-control role-checks"><?php foreach($roles as $role):?><label class="role-check"><input type="checkbox" name="no_recharge_role_ids[]" value="<?= (int)$role['id']?>" <?=in_array((int)$role['id'],$roleIds,true)?'checked':''?>> <span><?=panelE((string)$role['name'])?></span></label><?php endforeach;?><small>Selecione os grupos para aplicar a configuração de recarga.</small></div></div>
<div class="settings-row" data-settings-keywords="vencimento cliente mensalista"><label>Exigir que a data de vencimento do cliente seja posterior à data de vencimento do mensalista</label><div class="settings-control"><?=$yn('require_client_expiry_after_monthly',$cfg['require_client_expiry_after_monthly'])?><div class="settings-info">Quando ativado, um cliente não pode vencer antes da mensalidade da revenda responsável.</div></div></div>
<div class="settings-row" data-settings-keywords="dias renovação mensalista bloquear excluir"><label>Dias antes da renovação do mensalista para bloquear os revendas e clientes de serem excluídos</label><div class="settings-control"><input type="number" min="0" name="block_delete_days_before_monthly" value="<?=panelE($cfg['block_delete_days_before_monthly'])?>"><div class="settings-info">0 desativa essa regra.</div></div></div>
<div class="settings-row" data-settings-keywords="máximo clientes excluídos 24 horas"><label>Número máximo de clientes que podem ser excluídos em 24 horas</label><div class="settings-control"><input type="number" min="0" name="max_deletes_24h" value="<?=panelE($cfg['max_deletes_24h'])?>"><div class="settings-info">0 permite exclusões ilimitadas. Não afeta o Super Admin.</div></div></div>
<div class="settings-row" data-settings-keywords="revendas inativas login mensalista"><label>Permitir revendas inativas a fazer login se o vencimento de mensalista estiver ativo mesmo que a conta esteja inativa</label><div class="settings-control"><?=$yn('allow_inactive_login_with_monthly',$cfg['allow_inactive_login_with_monthly'])?></div></div>
<div class="settings-row" data-settings-keywords="link indicação ativar"><label>Ativar Link de Indicação</label><div class="settings-control"><?=$yn('referral_enabled',$cfg['referral_enabled'])?><div class="settings-info">Quando desativado, nenhum revenda poderá cadastrar novos revendas pelo Link de Indicação.</div></div></div>
<div class="settings-actions"><button type="reset" class="btn-secondary">Descartar</button><button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Salvar</button></div>
</form></section>
<?php require __DIR__ . '/includes/footer.php'; ?>
