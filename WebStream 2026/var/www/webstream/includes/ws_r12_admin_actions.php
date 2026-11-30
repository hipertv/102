<?php
declare(strict_types=1);
// Included only by the authenticated SaaS controller.
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='request_update'){
 if(!panelCheckCsrf((string)($_POST['_csrf']??''))){http_response_code(419);exit('Sessão expirada.');}
 $status=(string)($_POST['status']??'');$response=trim((string)($_POST['response']??''));
 if(!in_array($status,['recebido','em análise','em andamento','concluído','não previsto'],true)||strlen($response)>6000){http_response_code(422);exit('Resposta ou situação inválida.');}
 $q=$db->prepare('UPDATE ws_r12_requests SET status=?,response=?,updated_at=? WHERE id=?');$q->execute([$status,$response,time(),(int)($_POST['request_id']??0)]);
 $_SESSION['ws_saas_message']=$q->rowCount()?'Solicitação atualizada com sucesso.':'Solicitação não encontrada.';
 header('Location: /superadmin.php#ws-saas-requests');exit;
}
