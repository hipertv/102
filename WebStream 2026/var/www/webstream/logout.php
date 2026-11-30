<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/security.php';
panelStartSession();
panelLogout();
header('Location: login.php');
exit;
