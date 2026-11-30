<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/security.php';
panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar esta página.');
}
header('Location: pacote-creditos.php');
exit;
