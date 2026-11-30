<?php
declare(strict_types=1);
// Resolve the account/tenant from the stored order, never from a request-supplied actor id.
require_once dirname(__DIR__).'/config.php';
if ($_SERVER['REQUEST_METHOD']!=='POST') { http_response_code(405); exit; }
$id=(string)($_GET['order']??'');
if ($id!=='' && !preg_match('/^[a-f0-9]{32}$/D',$id)) { http_response_code(404); exit; }
$raw=file_get_contents('php://input',false,null,0,65537);
if (!is_string($raw) || strlen($raw)>65536) { http_response_code(413); exit; }
$notification=json_decode($raw,true);
if (!is_array($notification)) { http_response_code(400); exit; }
$lookup=new PDO('sqlite:'.PANEL_DB_FILE);
if ($id==='') {
    $paymentId=(string)($notification['data']['id']??'');
    $queryId=(string)($_GET['data_id']??$_GET['data.id']??$paymentId);
    if(!preg_match('/^[0-9]{1,30}$/D',$paymentId)||$queryId!==$paymentId){http_response_code(400);exit;}
    $s=$lookup->prepare("SELECT * FROM ws_orders WHERE provider='mercadopago' AND external_id=? LIMIT 2");
    $s->execute([$paymentId]);$matches=$s->fetchAll(PDO::FETCH_ASSOC);
    if(count($matches)!==1){http_response_code(404);exit;}
    $order=$matches[0];$id=$order['id'];
} else {
    $s=$lookup->prepare('SELECT * FROM ws_orders WHERE id=?'); $s->execute([$id]);
    $order=$s->fetch(PDO::FETCH_ASSOC);
}
if (!$order) { http_response_code(404); exit; }
if ((int)$order['tenant_id']===0) $_SERVER['HTTP_HOST']='webstream.com.br';
else {
    $s=$lookup->prepare('SELECT subdomain,custom_domain FROM white_label_tenants WHERE id=? AND status=\'active\''); $s->execute([(int)$order['tenant_id']]);
    $tenant=$s->fetch(PDO::FETCH_ASSOC); if (!$tenant) { http_response_code(404); exit; }
    $_SERVER['HTTP_HOST']=$tenant['custom_domain']?:$tenant['subdomain'].'.webstream.com.br';
}
require_once dirname(__DIR__).'/includes/ws_payments.php';
try {
    if ($order['state']==='paid') wsJson(['ok'=>true]);
    if (wsVerifyPayment($order,$notification,['x-signature'=>$_SERVER['HTTP_X_SIGNATURE']??'',
        'x-request-id'=>$_SERVER['HTTP_X_REQUEST_ID']??''])) { wsMarkPaid($order); wsJson(['ok'=>true]); }
    wsJson(['ok'=>false,'error'=>'Pagamento ainda não confirmado.'],202);
} catch (Throwable $e) {
    error_log('WEBSTREAM payment verification failed for order '.$id.' ('.get_class($e).')');
    wsJson(['ok'=>false,'error'=>'Não foi possível consultar o pagamento.'],503);
}
