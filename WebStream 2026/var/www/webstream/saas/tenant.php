<?php

require_once __DIR__.'/saas_db.php';


function getTenant(){

$host=$_SERVER['HTTP_HOST'];


$db=saasDB();


$stmt=$db->prepare(
"SELECT * FROM tenants WHERE dominio=?"
);


$stmt->execute([$host]);


return $stmt->fetch(PDO::FETCH_ASSOC);

}

?>
