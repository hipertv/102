<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/security.php';
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user)) {
    http_response_code(403);
    exit('Acesso negado.');
}

header('Location: novidades.php', true, 303);
exit;
