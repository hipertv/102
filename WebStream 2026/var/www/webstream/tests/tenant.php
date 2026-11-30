<?php
declare(strict_types=1);
$_SERVER['HTTP_HOST']='tenant-fixture.webstream.com.br';
require_once dirname(__DIR__).'/includes/ws_core.php';
$db=panelDb();
if(!getenv('WEBSTREAM_DB_FILE') || !$db->query("SELECT name FROM sqlite_master WHERE name='ws_disposable_test_marker'")->fetchColumn())throw new RuntimeException('Use somente o banco descartável criado pelo teste platform.php.');
if(whiteLabelCurrentTenantId()<=0)throw new RuntimeException('Tenant resolution failed.');
if((int)$db->query('SELECT COUNT(*) FROM servers')->fetchColumn()!==0)throw new RuntimeException('Cross-tenant servers leaked.');
if((int)$db->query('SELECT COUNT(*) FROM clients')->fetchColumn()!==0)throw new RuntimeException('Cross-tenant clients leaked.');
$stmt=$db->prepare('SELECT credits FROM resellers WHERE id=:id AND tenant_id=:tenant_id');$stmt->execute([':id'=>1,':tenant_id'=>0]);
if($stmt->fetch()!==false)throw new RuntimeException('Tenant parameter bypass.');
if($db->exec("UPDATE clients SET customer_name='unauthorized' WHERE id=1")!==0)throw new RuntimeException('Cross-tenant update.');
echo "PASS tenant host resolution, SELECT filtering, parameter tampering and UPDATE isolation.\n";
