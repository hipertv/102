<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_diagnostics_readonly.php';
wsDiagStart(['servers.view','servers.check_status','plans.create']);
$tenant=wsDiagTenant();$err='';$servers=[];$plans=[];$remote=null;
try {
 $servers=wsDiagRows('SELECT id,name,status,connection_ok,api_key_enc,base_url,api_endpoint,api_version,use_proxy FROM servers WHERE tenant_id=:t ORDER BY sort_order,id',[':t'=>$tenant]);
 $plans=wsDiagRows('SELECT id,server_id,name,status,is_test,show_quick_test FROM plans WHERE tenant_id=:t ORDER BY sort_order,id',[':t'=>$tenant]);
} catch(Throwable $e) {$err='Não foi possível consultar os registros. Consulte os logs do servidor.';}
if($_SERVER['REQUEST_METHOD']==='POST' && $err==='') {
 if (!panelCheckCsrf((string)($_POST['_csrf']??''))) {http_response_code(419);$err='Sessão inválida; atualize a página.';}
 else {
  $id=(int)($_POST['server_id']??0);
  $selected=null;foreach($servers as $s)if((int)$s['id']===$id)$selected=$s;
  if(!$selected){http_response_code(404);$err='Servidor indisponível para este painel.';}
  else {
   try {
    require_once __DIR__.'/includes/xuione_api.php';
    // Consulta remota explícita: não modifica servidores nem pacotes.
    $items=xuioneGetPackages($selected);
    $names=[];foreach(array_slice($items,0,12) as $item){$names[]=(string)($item['name']??'Plano'). ' (#'.(int)($item['id']??0).')';}
    $remote=['server'=>(string)$selected['name'],'count'=>count($items),'names'=>$names];
   } catch(Throwable $e) {$err='A consulta de pacotes falhou. Confira conexão e credenciais do servidor nos controles existentes.';}
  }
 }
}
wsDiagHeader('Diagnóstico dos Planos XUI.ONE','Mostra os planos locais e permite consultar os pacotes de um servidor de sua conta, somente quando você solicitar.');
echo '<section class="wsdiag-panel"><h2>Planos locais</h2>';
if($err!=='')wsDiagCard('Consulta','AVISO',$err);
if(!$plans)wsDiagCard('Planos','AVISO','Nenhum plano cadastrado.');
else foreach($plans as $p)wsDiagCard((string)$p['name'],(string)$p['status']==='active'?'OK':'AVISO','Servidor #'.(int)$p['server_id'].' | Teste: '.((int)$p['is_test']===1?'sim':'não').' | Teste Rápido: '.((int)$p['show_quick_test']===1?'sim':'não'));
echo '</section><section class="wsdiag-panel"><h2>Consultar pacotes no XUI.ONE</h2><p>A consulta pode demorar até que a API responda. Não faz nenhuma mudança remota.</p>';
if($servers){echo '<form method="post"><input type="hidden" name="_csrf" value="'.wsDiagE(panelCsrfToken()).'"><label>Servidor <select name="server_id" required>';foreach($servers as $s){echo '<option value="'.(int)$s['id'].'">'.wsDiagE((string)$s['name']).'</option>'; }echo '</select></label> <button type="submit">Consultar pacotes</button></form>';}
if($remote){wsDiagCard((string)$remote['server'],'OK',$remote['count'].' pacote(s) encontrados. '.implode(', ',$remote['names']));}
echo '</section>';wsDiagFooter();
