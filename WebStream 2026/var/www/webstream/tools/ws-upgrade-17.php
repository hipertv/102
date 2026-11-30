<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$_SERVER['HTTP_HOST']='webstream.com.br';
require_once dirname(__DIR__).'/includes/ws_saas_billing.php';
panelEnsureAuthSchema();wsSchema();wsSaasSchema();wsUpgradeSchema();wsV17Schema();
echo "WebStream 1.7.0: tabelas verificadas. Conecte o WhatsApp do superadmin antes de abrir novos cadastros.\n";
