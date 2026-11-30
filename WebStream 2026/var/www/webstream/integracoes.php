<?php
require __DIR__.'/includes/security.php';
panelRequireLogin();
header('Location: /pagamentos.php');
exit;
