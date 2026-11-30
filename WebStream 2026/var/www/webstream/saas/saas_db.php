<?php

function saasDB(){

$db = new PDO(
"sqlite:/var/www/webstream/saas/saas.sqlite"
);

$db->setAttribute(
PDO::ATTR_ERRMODE,
PDO::ERRMODE_EXCEPTION
);

return $db;

}

?>
