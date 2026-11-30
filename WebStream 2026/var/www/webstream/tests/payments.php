<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$source=file_get_contents(dirname(__DIR__).'/includes/ws_payments.php');
$wanted=['wsVerifyPayment','wsMoneyCents','wsOrderActor','wsMercadoSignature','wsMercadoMatches'];$tokens=token_get_all($source);
for($i=0;$i<count($tokens);$i++){
 if(!is_array($tokens[$i])||$tokens[$i][0]!==T_FUNCTION)continue;
 $j=$i+1;while(is_array($tokens[$j])&&$tokens[$j][0]===T_WHITESPACE)$j++;
 if(!is_array($tokens[$j])||!in_array($tokens[$j][1],$wanted,true))continue;
 $code='';$depth=0;$started=false;
 for(;$i<count($tokens);$i++){$t=$tokens[$i];$code.=is_array($t)?$t[1]:$t;if($t==='{'){$depth++;$started=true;}if($t==='}'&&--$depth===0&&$started)break;}
 eval($code);
}
function check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name.PHP_EOL;}
function wsGateway(array $a,string $p):array{return ['access_token'=>'dummy','webhook_secret'=>'secret','handle'=>'fixture','api_key'=>'dummy'];}
function wsHttp(string $method,string $url,array $headers=[],?array $data=null):array{
 check(in_array($url,['https://api.mercadopago.com/v1/payments/123','https://api.checkout.infinitepay.io/payment_check'],true),'provider endpoint allowlist');
 $GLOBALS['calls']++;return $GLOBALS['remote'];
}
$order=['id'=>'order-fixture','external_id'=>'123','provider'=>'mercadopago','amount_cents'=>2990,'tenant_id'=>0,'actor_type'=>'super_admin','actor_id'=>1];
$notification=['data'=>['id'=>'123'],'status'=>'approved'];$ts=(string)time();
$headers=['x-signature'=>'ts='.$ts.',v1='.hash_hmac('sha256','id:123;request-id:r;ts:'.$ts.';','secret'),'x-request-id'=>'r'];
$approved=['id'=>123,'status'=>'approved','currency_id'=>'BRL','external_reference'=>'order-fixture','transaction_amount'=>29.90];
$GLOBALS['remote']=$approved;$GLOBALS['calls']=0;
check(wsVerifyPayment($order,$notification,$headers),'verified matching Mercado Pago payment');
foreach(['status'=>'pending','currency_id'=>'USD','external_reference'=>'other-order','transaction_amount'=>0.01,'id'=>456] as $field=>$value){$GLOBALS['remote']=$approved;$GLOBALS['remote'][$field]=$value;check(!wsVerifyPayment($order,$notification,$headers),'reject mismatched '.$field);}
$GLOBALS['calls']=0;check(!wsVerifyPayment($order,$notification,[]),'reject unsigned Mercado Pago callback');check($GLOBALS['calls']===0,'no API request for invalid signature');
$order['provider']='infinitepay';$notification=['order_nsu'=>'order-fixture','transaction_nsu'=>'tx-fixture','invoice_slug'=>'slug-fixture'];
$GLOBALS['remote']=['success'=>true,'paid'=>true,'amount'=>2990,'paid_amount'=>3200];
check(wsVerifyPayment($order,$notification),'verified InfinitePay payment with fees');
$GLOBALS['remote']['paid']=false;check(!wsVerifyPayment($order,$notification),'reject unconfirmed InfinitePay callback');
$GLOBALS['remote']=['success'=>true,'paid'=>true,'amount'=>1];check(!wsVerifyPayment($order,$notification),'reject wrong InfinitePay order amount');
$order['provider']='pix_manual';check(!wsVerifyPayment($order,['status'=>'paid']),'manual Pix cannot be auto-confirmed by webhook');
echo "PAYMENT CONTRACT TESTS PASSED; all external calls mocked.\n";
