<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$_SERVER['HTTP_HOST']='webstream.com.br';
require_once dirname(__DIR__).'/includes/ws_core.php';
require_once dirname(__DIR__).'/includes/ws_saas_schema.php';
panelEnsureAuthSchema();wsEnsureSaasSchema();wsSchema();
if(panelHasSuperAdmin()){fwrite(STDERR,"O administrador já existe. Nenhuma conta foi alterada.\n");exit(1);}
$username=(string)getenv('WS_BOOTSTRAP_USER');$password=(string)getenv('WS_BOOTSTRAP_PASSWORD');
if($username==='' || strlen($password)<12){fwrite(STDERR,"Informe WS_BOOTSTRAP_USER e WS_BOOTSTRAP_PASSWORD com pelo menos 12 caracteres.\n");exit(2);}
panelBootstrapSuperAdmin($username,$password);
panelSaveSettings(['general.name'=>'WebStream','domain.origin_host'=>'webstream.com.br']);
echo "Administrador WebStream criado. Nenhuma credencial foi impressa.\n";
