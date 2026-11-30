<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$_SERVER['HTTP_HOST']='webstream.com.br';
require_once dirname(__DIR__).'/includes/security.php';
panelEnsureAuthSchema();
require_once dirname(__DIR__).'/includes/permissions.php';
panelEnsurePermissionsSchema();
// Migration uses explicitly bound tenant IDs. No network access or external server rename.
$db=new PDO('sqlite:'.PANEL_DB_FILE,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$migrationTenantId=0;
$db->sqliteCreateFunction('panel_tenant_id',static function()use(&$migrationTenantId){return $migrationTenantId;},0);
$db->exec('PRAGMA busy_timeout=10000');
$db->beginTransaction();
try {
    $accounts=$db->query("SELECT a.tenant_id,a.username FROM panel_accounts a WHERE a.account_type='super_admin' AND a.id=(SELECT MIN(b.id) FROM panel_accounts b WHERE b.tenant_id=a.tenant_id AND b.account_type='super_admin')")->fetchAll(PDO::FETCH_ASSOC);
    $changed=0;
    foreach($accounts as $account){
        $migrationTenantId=(int)$account['tenant_id'];
        $name=trim((string)$account['username']);if($name==='')continue;
        foreach(['clients'=>['reseller_name','reseller_id'],'generated_tests'=>['reseller_name','reseller_id'],'client_delete_log'=>['reseller_name','reseller_id'],'client_migrations'=>['target_reseller_name','target_reseller_id']] as $table=>[$column,$owner]){
            $cols=array_column($db->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name');
            if(!in_array('tenant_id',$cols,true)||!in_array($owner,$cols,true)||!in_array($column,$cols,true))continue;
            $q=$db->prepare("UPDATE $table SET $column=:name WHERE tenant_id=:tenant AND ($owner IS NULL OR $owner=0) AND (lower($column)='prime' OR trim($column)='')");
            $q->execute([':name'=>$name,':tenant'=>(int)$account['tenant_id']]);$changed+=$q->rowCount();
        }
        $q=$db->prepare("UPDATE servers SET name=:name WHERE tenant_id=:tenant AND lower(trim(name))='prime'");
        $q->execute([':name'=>$name,':tenant'=>(int)$account['tenant_id']]);$changed+=$q->rowCount();
    }
    $db->commit();
    echo "WebStream R22: permissões verificadas; $changed rótulos legados atualizados. Nenhuma cobrança ou mensagem enviada.\n";
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
