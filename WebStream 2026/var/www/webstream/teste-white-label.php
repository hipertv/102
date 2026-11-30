<?php
declare(strict_types=1);
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/white_label.php';
$msg='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!panelCheckCsrf((string)($_POST['_csrf']??''))) die('Sessão expirada');
 $name=trim($_POST['name']??''); $sub=strtolower(preg_replace('/[^a-z0-9-]/','',$_POST['subdomain']??''));
 if($name && $sub){
  try{
   $st=panelDb()->prepare('INSERT INTO white_label_tenants(name,subdomain,status) VALUES(:n,:s,"active")');
   $st->execute([':n'=>$name,':s'=>$sub]);
   $msg='Painel criado: '.$sub.'.'.($_SERVER['HTTP_HOST']??'');
  }catch(Throwable $e){$msg='Subdomínio indisponível.';}
 }
}
?>
<!doctype html><html lang="pt-BR"><body><h1>Teste Grátis White Label</h1><form method="post"><input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>"><input name="name" placeholder="Nome da empresa"><input name="subdomain" placeholder="seunome"><button>Criar Painel</button></form><p><?=panelE($msg)?></p></body></html>
