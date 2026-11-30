<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_diagnostics_readonly.php';
wsDiagStart(['servers.view','servers.check_status','servers.view_statistics_counters']);
$checks=[
 ['PHP 8+',''.(PHP_VERSION_ID>=80000?'OK':'ERRO'),PHP_VERSION],
 ['cURL',function_exists('curl_init')?'OK':'ERRO',function_exists('curl_init')?'Extensão disponível':'Extensão não carregada'],
 ['PDO SQLite',in_array('sqlite',PDO::getAvailableDrivers(),true)?'OK':'ERRO','Driver SQLite'],
 ['OpenSSL',function_exists('openssl_encrypt')?'OK':'ERRO','Criptografia de credenciais'],
 ['Pasta de dados',is_dir(__DIR__.'/data') && is_writable(__DIR__.'/data')?'OK':'AVISO','Verificação somente de leitura (nenhuma pasta criada)'],
];
$servers=[];$problem='';
try {
 $servers=wsDiagRows('SELECT id,name,status,connection_ok,last_test_at FROM servers WHERE tenant_id=:t ORDER BY sort_order,id',[':t'=>wsDiagTenant()]);
} catch(Throwable $e) {$problem='Não foi possível consultar os servidores (verifique os logs internos).';}
wsDiagHeader('Diagnóstico de Servidores XUI.ONE','Verifica o ambiente e o status salvo, sem testar conexões externas ou expor credenciais.');
echo '<section class="wsdiag-panel"><h2>Ambiente do painel</h2>';
foreach($checks as [$n,$s,$v]) wsDiagCard($n,$s,$v);
echo '</section><section class="wsdiag-panel"><h2>Servidores deste painel</h2>';
if($problem!=='') wsDiagCard('Consulta','ERRO',$problem);
elseif(!$servers) wsDiagCard('Servidores','AVISO','Nenhum servidor cadastrado neste painel.');
else foreach($servers as $s) wsDiagCard((string)$s['name'],(int)$s['connection_ok']===1?'OK':'AVISO', 'Status: '.(string)$s['status'].' | Último teste: '.((string)($s['last_test_at']??'' )?:'não registrado'));
echo '</section>';wsDiagFooter();
