<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_r12.php';
$user=panelRequireLogin();if(!panelIsSuperAdmin($user)){http_response_code(403);exit('Acesso exclusivo do responsável pelo painel.');}
$actor=wsActor($user);$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!panelCheckCsrf((string)($_POST['_csrf']??'')))throw new InvalidArgumentException('Sessão expirada. Atualize a página.');
  wsR12RequestCreate($actor,(string)($_POST['kind']??''),(string)($_POST['title']??''),(string)($_POST['body']??''));
  $_SESSION['ws_r12_flash']='Solicitação enviada à administração SaaS com sucesso.';
  header('Location: solicitacoes.php');exit;
 }catch(InvalidArgumentException $e){$error=$e->getMessage();}
}
$requests=wsR12Requests($actor);$pageTitle='Solicitações e melhorias';$activeMenu='ws_requests';require __DIR__.'/includes/header.php';
?>
<section class="ws-page"><article class="ws-card"><h2>Como podemos melhorar seu painel?</h2><p>Peça um upgrade, sugira uma melhoria ou informe um problema. A administração WebStream receberá sua solicitação.</p>
<?php if($error):?><p role="alert"><?=panelE($error)?></p><?php endif;?>
<form method="post" class="ws12-form"><input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>">
<label>Tipo<select name="kind"><option value="upgrade">Upgrade</option><option value="melhoria">Melhoria</option><option value="correcao">Correção</option></select></label>
<label>Título<input name="title" maxlength="180" required value="<?=panelE((string)($_POST['title']??''))?>"></label>
<label>Descreva sua solicitação<textarea name="body" rows="5" maxlength="6000" required><?=panelE((string)($_POST['body']??''))?></textarea></label>
<button class="btn-primary" type="submit">Enviar solicitação</button></form></article>
<article class="ws-card"><h2>Minhas solicitações</h2><?php if(!$requests):?><p>Nenhuma solicitação enviada.</p><?php endif;?>
<?php foreach($requests as $r):?><details class="ws12-request"><summary>#<?=(int)$r['id']?> · <?=panelE($r['title'])?> — <?=panelE($r['status'])?></summary><p class="ws12-pre"><?=panelE($r['body'])?></p><small><?=panelE(date('d/m/Y H:i',(int)$r['created_at']))?></small><?php if($r['response']!==''):?><h4>Resposta da administração</h4><p class="ws12-pre"><?=panelE($r['response'])?></p><?php endif;?></details><?php endforeach;?></article></section>
<?php require __DIR__.'/includes/footer.php';?>
