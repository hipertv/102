<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!getenv('WEBSTREAM_DB_FILE'))exit(1);
$_SERVER['HTTP_HOST']='webstream.com.br';
require_once dirname(__DIR__).'/includes/server_permissions.php';
panelEnsureAuthSchema();$db=panelDb();
if(!$db->query("SELECT name FROM sqlite_master WHERE name='ws_disposable_test_marker'")->fetchColumn())throw new RuntimeException('Disposable database required');
function assert22(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAIL '.$name);echo "PASS $name\n";}
function role22(array $grants,string $name):array {
    $db=panelDb();$slug='r22-'.bin2hex(random_bytes(5));$now=date('Y-m-d H:i:s');
    $db->prepare('INSERT INTO permission_roles(name,slug,created_at,updated_at) VALUES(?,?,?,?)')->execute([$name.' '.$slug,$slug,$now,$now]);$role=(int)$db->lastInsertId();
    foreach($grants as $key)$db->prepare('INSERT INTO permission_role_values(role_id,permission_key,enabled,updated_at) VALUES(?,?,1,?)')->execute([$role,$key,$now]);
    return ['account_type'=>'reseller','role_id'=>$role,'role_name'=>$name,'account_id'=>999];
}
$attendant=role22(['servers.create'],'Atendente personalizado');
assert22(panelServerCan('view',$attendant)&&panelServerCan('create',$attendant),'custom attendant can access and create');
assert22(panelServerCan('save_server',$attendant,0)&&panelServerCan('test_connection',$attendant,0),'create includes testing and saving a new connection');
foreach(['get_server','delete_server','move_order','sync_all'] as $action)assert22(!panelServerCan($action,$attendant,1),'create does not imply '.$action);
assert22(!panelServerCan('save_server',$attendant,1)&&!panelServerCan('test_connection',$attendant,1),'create cannot edit or reuse existing secrets');
$reader=role22(['servers.view'],'Leitura');assert22(panelServerCan('view',$reader)&&!panelServerCan('create',$reader),'view-only cannot create');
$named=role22([],'Dono de Servidor');assert22(!panelServerCan('view',$named),'role name cannot bypass unchecked permissions');
$app=role22(['servers.create_app'],'App');assert22(!panelServerCan('create',$app),'app permission does not authorize IPTV');
$iptv=role22(['servers.create_iptv'],'IPTV');assert22(panelServerCan('create',$iptv),'IPTV permission authorizes supported server type');
$status=role22(['servers.check_status'],'Status');assert22(panelServerCan('check_status',$status)&&!panelServerCan('test_connection',$status,1),'status checker cannot substitute saved credentials');
$editor=role22(['servers.edit','servers.delete','servers.order','servers.resync'],'Operador');
foreach(['get_server','delete_server','move_order','sync_all'] as $action)assert22(panelServerCan($action,$editor,1),'explicit grant authorizes '.$action);
assert22(!panelServerCan('unknown',$editor),'unknown action denied');
echo "R22 PERMISSIONS PASSED\n";
