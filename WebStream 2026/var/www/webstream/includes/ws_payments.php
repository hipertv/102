<?php
declare(strict_types=1);
require_once __DIR__.'/ws_core.php';

function wsGateway(array $actor,string $provider): ?array {
    $s=wsDb()->prepare('SELECT * FROM ws_gateways WHERE '.wsWhere().' AND provider=:provider AND enabled=1');
    $s->execute(wsParams($actor)+[':provider'=>$provider]); $row=$s->fetch();
    if (!$row) return null;
    return json_decode(panelDecryptSecret($row['credentials_enc']),true,512,JSON_THROW_ON_ERROR);
}
function wsMoneyCents(mixed $value): int {
    if (!is_numeric($value) || (float)$value<=0 || (float)$value>1000000) throw new InvalidArgumentException('Valor da cobrança inválido.');
    return (int)round((float)$value*100);
}
function wsOrderActor(array $order): array {
    return ['tenant_id'=>(int)$order['tenant_id'],'actor_type'=>$order['actor_type'],'actor_id'=>(int)$order['actor_id']];
}
function wsCreateOrder(array $actor,string $subjectType,array $subject,string $cycle,array $plan,array $settings): array {
    $s=wsDb()->prepare('SELECT * FROM ws_orders WHERE '.wsWhere().' AND subject_type=:subject AND subject_id=:id AND cycle=:cycle');
    $params=wsParams($actor)+[':subject'=>$subjectType,':id'=>$subject['id'],':cycle'=>$cycle];
    $s->execute($params); $existing=$s->fetch();
    if ($existing) {
        if (in_array($existing['state'],['creating','needs_review'],true)) throw new RuntimeException('PAYMENT_RECONCILIATION_REQUIRED');
        return $existing;
    }
    $provider=(string)($settings['provider']??'');
    if (!in_array($provider,['mercadopago','infinitepay','pix_manual'],true)) throw new RuntimeException('PAYMENT_NOT_CONFIGURED');
    $credentials=wsGateway($actor,$provider);
    if (!$credentials) throw new RuntimeException('PAYMENT_NOT_CONFIGURED');
    $amount=wsMoneyCents($plan['charge_amount']);
    if ($subjectType==='client' && (int)($subject['is_test']??0)===1 && (int)($plan['is_test']??0)!==0)
        throw new RuntimeException('Escolha um plano pago para a conversão dos testes.');
    $id=bin2hex(random_bytes(16)); $token=bin2hex(random_bytes(32));
    $creditTransaction=$subjectType==='saas';
    if($creditTransaction){require_once __DIR__.'/ws_v17.php';wsV17Schema();wsDb()->beginTransaction();}
    try {
    if($creditTransaction){$credit=wsV17ApplyCredit((int)$subject['id'],$amount,$id);$amount-=$credit;$settings['fulfillment']['amount_cents']=$amount;$settings['fulfillment']['credit_cents']=$credit;}
    $s=wsDb()->prepare('INSERT INTO ws_orders(id,public_token,tenant_id,actor_type,actor_id,subject_type,subject_id,cycle,plan_id,provider,amount_cents,created_at,fulfillment_json) VALUES(:order,:token,:tenant,:type,:actor,:subject,:id,:cycle,:plan,:provider,:amount,:created,:intent)');
    $s->execute($params+[':order'=>$id,':token'=>$token,':plan'=>(int)($plan['id']??0),':provider'=>$provider,':amount'=>$amount,':created'=>time(),':intent'=>json_encode($settings['fulfillment']??[],JSON_THROW_ON_ERROR)]);
    if($creditTransaction)wsDb()->commit();
    }catch(Throwable $e){if($creditTransaction&&wsDb()->inTransaction())wsDb()->rollBack();throw $e;}
    $origin='https://webstream.com.br';
    $payUrl=$origin.'/pagar/'.$token;
    $callback=$origin.'/webhook/webstream-payments.php?order='.$id;
    $external=''; $checkout=''; $pix=''; $qr='';
    try {
        if ($provider==='mercadopago') {
            if (!filter_var($subject['email']??'',FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Preencha o e-mail do cliente antes de gerar o Pix.');
            $response=wsHttp('POST','https://api.mercadopago.com/v1/payments',
                ['Authorization: Bearer '.$credentials['access_token'],'X-Idempotency-Key: '.$id],
                ['transaction_amount'=>$amount/100,'description'=>'WEBSTREAM — '.(string)$plan['name'],
                'payment_method_id'=>'pix','external_reference'=>$id,'notification_url'=>$callback,
                'date_of_expiration'=>(new DateTimeImmutable('+14 days'))->format('Y-m-d\TH:i:s.000P'),
                'payer'=>['email'=>$subject['email']]]);
            $external=(string)($response['id']??'');
            $tx=$response['point_of_interaction']['transaction_data']??[];
            $pix=(string)($tx['qr_code']??''); $qr=(string)($tx['qr_code_base64']??'');
            $checkout=(string)($tx['ticket_url']??'');
            if ($external==='' || $pix==='') throw new RuntimeException('PAYMENT_RESPONSE_INCOMPLETE');
        } elseif ($provider==='infinitepay') {
            $response=wsHttp('POST','https://api.checkout.infinitepay.io/links',
                empty($credentials['api_key'])?[]:['X-Api-Key: '.$credentials['api_key']],
                ['handle'=>$credentials['handle'],'items'=>[['quantity'=>1,'price'=>$amount,'description'=>'WEBSTREAM — '.$plan['name']]],
                'options'=>['single_payment'=>true,'valid_until'=>(new DateTimeImmutable('+14 days'))->format(DATE_ATOM)],
                'order_nsu'=>$id,'redirect_url'=>$payUrl,'webhook_url'=>$callback]);
            $checkout=(string)($response['url']??''); $external=$id;
            if (!preg_match('~^https://~',$checkout)) throw new RuntimeException('PAYMENT_RESPONSE_INCOMPLETE');
        } else {
            $pix=wsStaticPix($credentials,$amount,$id); $external=$id;
        }
        $s=wsDb()->prepare("UPDATE ws_orders SET state=CASE WHEN state='creating' THEN 'pending' ELSE state END,external_id=:external,payment_url=:url,pix_code=:pix,qr_base64=:qr WHERE id=:id AND state IN ('creating','paid')");
        $s->execute([':external'=>$external,':url'=>$checkout,':pix'=>$pix,':qr'=>$qr,':id'=>$id]);
    } catch (Throwable $e) {
        // Retain stable idempotency key. Do not issue a second charge on an uncertain response.
        wsDb()->prepare("UPDATE ws_orders SET state='needs_review' WHERE id=? AND state='creating'")->execute([$id]);
        throw $e;
    }
    $s=wsDb()->prepare('SELECT * FROM ws_orders WHERE id=?'); $s->execute([$id]); return $s->fetch();
}
function wsPixField(string $tag,string $value): string { return $tag.str_pad((string)strlen($value),2,'0',STR_PAD_LEFT).$value; }
function wsStaticPix(array $credentials,int $amount,string $id): string {
    $key=trim((string)($credentials['pix_key']??''));
    if ($key==='' || strlen($key)>77) throw new InvalidArgumentException('Chave Pix inválida.');
    $name=wsPixAscii((string)($credentials['name']??''),25);
    $city=wsPixAscii((string)($credentials['city']??''),15);
    if ($name==='' || $city==='') throw new InvalidArgumentException('Informe nome e cidade do recebedor Pix.');
    $merchant=wsPixField('00','br.gov.bcb.pix').wsPixField('01',$key);
    $payload='000201'.wsPixField('26',$merchant).'520400005303986'.wsPixField('54',number_format($amount/100,2,'.','')).'5802BR'.wsPixField('59',$name).wsPixField('60',$city).wsPixField('62',wsPixField('05',substr(strtoupper($id),0,25))).'6304';
    $crc=0xFFFF;
    for ($i=0;$i<strlen($payload);$i++) { $crc^=ord($payload[$i])<<8; for($j=0;$j<8;$j++) $crc=(($crc<<1)^(($crc&0x8000)?0x1021:0))&0xFFFF; }
    return $payload.str_pad(strtoupper(dechex($crc)),4,'0',STR_PAD_LEFT);
}
function wsPixAscii(string $value,int $length): string {
    $value=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value)?:'';
    return substr(preg_replace('/[^A-Z0-9 ]/','',strtoupper($value))??'',0,$length);
}
function wsVerifyPayment(array $order,array $notification,array $headers=[]): bool {
    $credentials=wsGateway(wsOrderActor($order),$order['provider']); if (!$credentials) return false;
    if ($order['provider']==='mercadopago') {
        // Always verify server-to-server. Callback and browser redirects never prove payment.
        $paymentId=(string)($notification['data']['id']??'');
        if ($paymentId==='' || !ctype_digit($paymentId)) return false;
        if (!wsMercadoSignature($paymentId,$credentials['webhook_secret']??'',
            (string)($headers['x-signature']??''),(string)($headers['x-request-id']??''))) return false;
        $r=wsHttp('GET','https://api.mercadopago.com/v1/payments/'.$paymentId,['Authorization: Bearer '.$credentials['access_token']]);
        return wsMercadoMatches($order,$r);
    }
    if ($order['provider']==='infinitepay') {
        if ((string)($notification['order_nsu']??'')!==$order['id']) return false;
        $transaction=(string)($notification['transaction_nsu']??''); $slug=(string)($notification['invoice_slug']??$notification['slug']??'');
        if ($transaction==='' || $slug==='') return false;
        $r=wsHttp('POST','https://api.checkout.infinitepay.io/payment_check',
            empty($credentials['api_key'])?[]:['X-Api-Key: '.$credentials['api_key']],
            ['handle'=>$credentials['handle'],'order_nsu'=>$order['id'],'transaction_nsu'=>$transaction,'slug'=>$slug]);
        return ($r['success']??false)===true && ($r['paid']??false)===true && (int)($r['amount']??0)===(int)$order['amount_cents'];
    }
    return false; // Static Pix/Nubank requires an explicitly authenticated manual confirmation.
}
function wsMercadoSignature(string $id,string $secret,string $signature,string $requestId): bool {
    if ($secret==='' || $requestId==='') return false;
    $parts=[];foreach(explode(',',$signature) as $part){$pair=explode('=',trim($part),2);if(count($pair)===2)$parts[$pair[0]]=$pair[1];}
    $ts=(string)($parts['ts']??'');$hash=(string)($parts['v1']??'');
    if (!ctype_digit($ts) || !preg_match('/^[a-f0-9]{64}$/Di',$hash)) return false;
    $seconds=strlen($ts)>10?(int)floor((int)$ts/1000):(int)$ts;
    if(abs(time()-$seconds)>600)return false;
    $manifest='id:'.strtolower($id).';request-id:'.$requestId.';ts:'.$ts.';';
    return hash_equals(hash_hmac('sha256',$manifest,$secret),strtolower($hash));
}
function wsMarkPaid(array $order): void {
    $s=wsDb()->prepare("UPDATE ws_orders SET state='paid',paid_at=:now WHERE id=:id AND state IN ('pending','creating','needs_review')");
    $s->execute([':id'=>$order['id'],':now'=>time()]);
}
function wsMercadoMatches(array $order,array $payment): bool {
    if (($order['external_id']!=='' && (string)($payment['id']??'')!==$order['external_id']) ||
        ($payment['status']??'')!=='approved' || ($payment['currency_id']??'')!=='BRL' ||
        (string)($payment['external_reference']??'')!==$order['id'])return false;
    return wsMoneyCents($payment['transaction_amount']??0)===(int)$order['amount_cents'];
}
function wsPollPayments(array $actor): int {
    $credentials=wsGateway($actor,'mercadopago');if(!$credentials)return 0;
    $s=wsDb()->prepare('SELECT * FROM ws_orders WHERE '.wsWhere()." AND provider='mercadopago' AND state='pending' AND external_id<>'' AND created_at>:from ORDER BY created_at LIMIT 5");
    $s->execute(wsParams($actor)+[':from'=>time()-15*86400]);$paid=0;
    foreach($s->fetchAll() as $order){
        try{$r=wsHttp('GET','https://api.mercadopago.com/v1/payments/'.rawurlencode($order['external_id']),['Authorization: Bearer '.$credentials['access_token']]);if(wsMercadoMatches($order,$r)){wsMarkPaid($order);$paid++;}}
        catch(Throwable $e){/* Next read-only poll may retry; no charge is created here. */}
    }
    return $paid;
}
