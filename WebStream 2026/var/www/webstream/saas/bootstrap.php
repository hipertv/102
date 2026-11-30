<?php

require_once __DIR__.'/tenant.php';

$tenant = getTenant();

if(!$tenant){

    die("Tenant não encontrado");

}

define(
"TENANT_ID",
$tenant['id']
);

define(
"TENANT_NAME",
$tenant['empresa']
);

define(
"TENANT_LOGO",
$tenant['logo']
);

?>
