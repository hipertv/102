<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/trial_blocker.php';
panelStartSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function trialApiOut(array $data,int $status=200):never{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
try{
 $user=panelRequireLogin(true);
 if(!panelIsSuperAdmin($user)&&!panelUserCan('trial_blocker.create',$user)) trialApiOut(['ok'=>false,'error'=>'Sem permissão para gerenciar o bloqueio de teste.'],403);
 if($_SERVER['REQUEST_METHOD']!=='POST') trialApiOut(['ok'=>false,'error'=>'Método inválido.'],405);
 if(!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) trialApiOut(['ok'=>false,'error'=>'Sessão expirada.'],419);
 panelTrialBlockerEnsureSchema();$db=panelDb();$action=(string)($_POST['action']??'');
 if($action==='save'){
   $id=(int)($_POST['id']??0);$reason=trim((string)($_POST['reason']??''));$fromRaw=trim((string)($_POST['block_from']??''));$untilRaw=trim((string)($_POST['block_until']??''));
   if($fromRaw===''||$untilRaw==='') throw new InvalidArgumentException('Informe o início e o fim do bloqueio.');
   $fromTs=strtotime($fromRaw);$untilTs=strtotime($untilRaw);if($fromTs===false||$untilTs===false) throw new InvalidArgumentException('Data ou hora inválida.');
   if($untilTs<=$fromTs) throw new InvalidArgumentException('A data final precisa ser posterior à data inicial.');
   $from=date('Y-m-d H:i:s',$fromTs);$until=date('Y-m-d H:i:s',$untilTs);$now=date('Y-m-d H:i:s');
   if($id>0){
     $st=$db->prepare('SELECT * FROM trial_block_rules WHERE id=:id LIMIT 1');$st->execute([':id'=>$id]);$rule=$st->fetch();if(!$rule)throw new RuntimeException('Regra não encontrada.');
     if(!panelTrialBlockerCanManageRule($user,$rule))trialApiOut(['ok'=>false,'error'=>'Você não pode editar esta regra.'],403);
     $up=$db->prepare('UPDATE trial_block_rules SET reason=:reason,block_from=:bf,block_until=:bu,updated_at=:u WHERE id=:id');$up->execute([':reason'=>$reason,':bf'=>$from,':bu'=>$until,':u'=>$now,':id'=>$id]);
   }else{
     $ins=$db->prepare('INSERT INTO trial_block_rules(reason,block_from,block_until,created_by_type,created_by_id,created_by_username,created_at,updated_at) VALUES(:reason,:bf,:bu,:type,:uid,:username,:c,:u)');
     $ins->execute([':reason'=>$reason,':bf'=>$from,':bu'=>$until,':type'=>panelIsSuperAdmin($user)?'super_admin':'reseller',':uid'=>(int)($user['account_id']??0),':username'=>(string)($user['username']??''),':c'=>$now,':u'=>$now]);
   }
   trialApiOut(['ok'=>true,'message'=>'Bloqueio salvo. A regra será aplicada automaticamente no horário configurado.']);
 }
 if($action==='delete'){
   $id=(int)($_POST['id']??0);$st=$db->prepare('SELECT * FROM trial_block_rules WHERE id=:id LIMIT 1');$st->execute([':id'=>$id]);$rule=$st->fetch();if(!$rule)throw new RuntimeException('Regra não encontrada.');
   if(!panelTrialBlockerCanManageRule($user,$rule))trialApiOut(['ok'=>false,'error'=>'Você não pode excluir esta regra.'],403);
   $db->prepare('DELETE FROM trial_block_rules WHERE id=:id')->execute([':id'=>$id]);trialApiOut(['ok'=>true,'message'=>'Regra excluída.']);
 }
 throw new InvalidArgumentException('Ação inválida.');
}catch(Throwable $e){trialApiOut(['ok'=>false,'error'=>$e->getMessage()],400);}
