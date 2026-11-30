<?php

require_once "saas_db.php";

$db = saasDB();

$sql=file_get_contents("users_schema.sql");

$db->exec($sql);

echo "Usuarios SaaS criados";

?>
