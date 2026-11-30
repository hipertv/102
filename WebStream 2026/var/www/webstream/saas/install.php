<?php

require_once "saas_db.php";

$db = saasDB();

$sql=file_get_contents("schema.sql");

$db->exec($sql);

echo "SaaS instalado";

?>
