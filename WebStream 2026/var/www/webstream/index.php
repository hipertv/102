<?php
declare(strict_types=1);
require_once __DIR__.'/includes/security.php';
$host=panelRequestHostForTenant();
if (in_array($host,panelMasterHosts(),true)) {
    require __DIR__.'/public/index.php';
    exit;
}
// A customer's own domain opens their panel, while the main domain is the sales site.
panelRequireLogin();
header('Location: /dashboard.php');
exit;
