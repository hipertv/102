<?php
declare(strict_types=1);
// Reject rewritten aliases and PATH_INFO; only this exact URL is an entry point.
$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/superadmin.php'), PHP_URL_PATH);
if ($path !== '/superadmin.php') { http_response_code(404); exit('Não encontrado.'); }
define('WS_SUPERADMIN_ENTRY',true);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__.'/includes/security.php';
if (whiteLabelCurrentTenantId() !== 0) { http_response_code(404); exit('Não encontrado.'); }
panelStartSession();
$user = panelCurrentUser();
if (!$user || !panelIsSuperAdmin($user) || empty($_SESSION['admin_saas']) || (int)($_SESSION['admin_saas_id']??0)!==(int)$user['account_id']) {
    unset($_SESSION['admin_saas'],$_SESSION['admin_saas_id']);
    require __DIR__.'/includes/superadmin_login.php';
    exit;
}
require __DIR__.'/admin-saas.php';
