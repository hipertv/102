<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/monthly.php';
panelStartSession(); $user=panelRequireLogin(true); panelEnsureMonthlySchema();
header('Content-Type: application/json; charset=utf-8');
function mj(array $x,int $code=200):never{http_response_code($code);echo json_encode($x,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
try{
 if($_SERVER['REQUEST_METHOD']!=='POST') throw new RuntimeException('Método inválido.');
 panelValidateCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
 if(!panelIsSuperAdmin($user)&&!panelUserCan('resellers.monthly',$user)) throw new RuntimeException('Você não tem permissão para gerenciar mensalistas.');
 $action=trim((string)($_POST['action']??''));
 if($action==='renew'){
   $id=(int)($_POST['reseller_id']??0); $r=panelMonthlyRenew($id,$user); mj(['ok'=>true,'message'=>'Mensalista renovado com sucesso.','data'=>$r]);
 }
 if($action==='send_reminder'){
   $ids=$_POST['reseller_ids']??[]; if(!is_array($ids))$ids=[]; $due=trim((string)($_POST['due_date']??''));
   $n=panelMonthlySendReminder($ids,$due,$user); mj(['ok'=>true,'message'=>$n.' lembrete(s) enviado(s) para revendas mensalistas diretas.','count'=>$n]);
 }
 if($action==='dismiss_reminder'){
   panelMonthlyDismissReminder((int)($_POST['reminder_id']??0),$user); mj(['ok'=>true]);
 }
 if(in_array($action,['plan_save','plan_delete','plan_toggle'],true)){
   [$ot,$oi]=panelMonthlyOwnerKey($user); $db=panelDb(); $id=(int)($_POST['id']??0);
   if($id>0){$ck=$db->prepare('SELECT * FROM monthly_plans WHERE id=:id AND owner_account_type=:t AND owner_account_id=:i');$ck->execute([':id'=>$id,':t'=>$ot,':i'=>$oi]);$existing=$ck->fetch();if(!$existing)throw new RuntimeException('Plano não encontrado.');}
   if($action==='plan_delete'){$db->prepare('DELETE FROM monthly_plans WHERE id=:id AND owner_account_type=:t AND owner_account_id=:i')->execute([':id'=>$id,':t'=>$ot,':i'=>$oi]);mj(['ok'=>true,'message'=>'Plano excluído.']);}
   if($action==='plan_toggle'){$new=(string)$existing['status']==='active'?'inactive':'active';$db->prepare('UPDATE monthly_plans SET status=:s,updated_at=:u WHERE id=:id')->execute([':s'=>$new,':u'=>date('Y-m-d H:i:s'),':id'=>$id]);mj(['ok'=>true,'message'=>'Situação atualizada.','status'=>$new]);}
   $name=trim((string)($_POST['name']??'')); if($name==='')throw new RuntimeException('Informe o nome do plano.');
   $status=(string)($_POST['status']??'active'); if(!in_array($status,['active','inactive'],true))$status='active';
   $type=(string)($_POST['plan_type']??'connection'); if(!in_array($type,['connection','fixed'],true))$type='connection';
   $value=max(0,(float)($_POST['value']??0)); $min=max(0,(int)($_POST['min_connections']??0)); $max=max(0,(int)($_POST['max_connections']??0)); if($max>0&&$max<$min)throw new RuntimeException('A contagem máxima deve ser maior ou igual à mínima.');
   $sort=(int)($_POST['sort_order']??0); $now=date('Y-m-d H:i:s');
   if($id>0){$st=$db->prepare('UPDATE monthly_plans SET name=:n,status=:s,plan_type=:t,value=:v,min_connections=:mi,max_connections=:ma,sort_order=:o,updated_at=:u WHERE id=:id AND owner_account_type=:ot AND owner_account_id=:oi');$st->execute([':n'=>$name,':s'=>$status,':t'=>$type,':v'=>$value,':mi'=>$min,':ma'=>$max,':o'=>$sort,':u'=>$now,':id'=>$id,':ot'=>$ot,':oi'=>$oi]);}
   else{$st=$db->prepare('INSERT INTO monthly_plans(owner_account_type,owner_account_id,name,status,plan_type,value,min_connections,max_connections,sort_order,created_at,updated_at) VALUES(:ot,:oi,:n,:s,:t,:v,:mi,:ma,:o,:c,:u)');$st->execute([':ot'=>$ot,':oi'=>$oi,':n'=>$name,':s'=>$status,':t'=>$type,':v'=>$value,':mi'=>$min,':ma'=>$max,':o'=>$sort,':c'=>$now,':u'=>$now]);$id=(int)$db->lastInsertId();}
   mj(['ok'=>true,'message'=>'Plano mensalista salvo.','id'=>$id]);
 }
 throw new RuntimeException('Ação inválida.');
}catch(Throwable $e){mj(['ok'=>false,'error'=>$e->getMessage()],400);}
