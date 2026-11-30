<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_diagnostics_readonly.php';
wsDiagStart(['servers.view','servers.check_status','plans.create']);
$error='';$serverCount=0;$planCount=0;$quickCount=0;
try {
 $t=wsDiagTenant();
 $serverCount=(int)wsDiagRows('SELECT COUNT(*) as total FROM servers WHERE tenant_id=:t AND status=:status',[':t'=>$t,':status'=>'active'])[0]['total'];
 $planCount=(int)wsDiagRows('SELECT COUNT(*) as total FROM plans WHERE tenant_id=:t AND status=:status AND is_test=1',[':t'=>$t,':status'=>'active'])[0]['total'];
 $quickCount=(int)wsDiagRows('SELECT COUNT(*) as total FROM plans WHERE tenant_id=:t AND status=:status AND is_test=1 AND show_quick_test=1',[':t'=>$t,':status'=>'active'])[0]['total'];
} catch(Throwable $e) {$error='Não foi possível verificar a configuração dos testes.';}
wsDiagHeader('Diagnóstico do Teste Rápido','Verificações de configuração; não cria credenciais nem gera testes de clientes.');
echo '<section class="wsdiag-panel"><h2>Prontidão</h2>';
if($error!=='')wsDiagCard('Banco','ERRO',$error);
else {
 wsDiagCard('Servidores ativos',$serverCount>0?'OK':'AVISO',(string)$serverCount);
 wsDiagCard('Planos ativos de teste',$planCount>0?'OK':'AVISO',(string)$planCount);
 wsDiagCard('Planos exibidos no Teste Rápido',$quickCount>0?'OK':'AVISO',(string)$quickCount);
}
echo '<p class="wsdiag-note">Este diagnóstico não consulta arquivos de log, para não exibir dados pessoais de usuários ou informações sensíveis.</p></section>';wsDiagFooter();
