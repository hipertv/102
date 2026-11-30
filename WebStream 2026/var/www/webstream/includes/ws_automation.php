<?php
declare(strict_types=1);
require_once __DIR__.'/ws_payments.php';
require_once __DIR__.'/monthly.php';
require_once __DIR__.'/ws_renew_intent.php';

function wsTimestamp(string $value): int {
    if ($value==='') return 0;
    if (ctype_digit($value)) return (int)$value;
    return strtotime($value)?:0;
}
function wsSubjects(array $actor): array {
    panelEnsureMonthlySchema();
    $params=[]; $clause='reseller_id IS NULL'; $rClause='master_reseller_id IS NULL';
    if ($actor['actor_type']==='reseller') {
        $clause='reseller_id=:owner'; $rClause='master_reseller_id=:owner'; $params=[':owner'=>$actor['actor_id']];
    }
    $s=wsDb()->prepare("SELECT * FROM clients WHERE $clause AND status<>'deleted' AND whatsapp<>''"); $s->execute($params);
    $subjects=[];
    foreach ($s->fetchAll() as $row) { $row['_type']='client'; $subjects[]=$row; }
    $s=wsDb()->prepare("SELECT * FROM resellers WHERE $rClause AND monthly_enabled=1 AND whatsapp<>''"); $s->execute($params);
    foreach ($s->fetchAll() as $row) { $row['_type']='reseller'; $subjects[]=$row; }
    return $subjects;
}
function wsCycle(array $subject): string {
    return $subject['_type']==='client'?(string)$subject['expires_at']:
        trim((string)$subject['monthly_due_date']).' '.(string)($subject['monthly_due_time']??'23:30').':00';
}
function wsSchedule(array $actor,int $now,bool $dryRun=true): array {
    if (!wsSaasOperationalAllowed()) return [];
    $account=wsAccount($actor); if (!$account || !(int)$account['notifications_enabled']) return [];
    $rules=wsRules($actor); $jobs=[];
    foreach (wsSubjects($actor) as $subject) {
        if (!wsSaasOperationalAllowed()) break;
        $cycle=wsCycle($subject); $expiry=wsTimestamp($cycle); if (!$expiry) continue;
        foreach ($rules as $key=>$rule) {
            if (empty($rule['enabled']) || $rule['subject']!==$subject['_type']) continue;
            $trial=(int)($subject['is_test']??0)===1;
            if (isset($rule['event'])) {
                if ($rule['event']!=='suspended' || !in_array($subject['status'],['blocked','disabled','inactive'],true)) continue;
                $due=$now;
            } else {
                if ($rule['trial']!==$trial) continue;
                $due=wsR12Due($expiry,$rule);
                // Do not flood old customers when an installation/worker is first enabled.
                // Trial notifications have a 2-min catch-up window; regular bills have 1 hour.
                if ($due>$now || $due<$now-($trial?120:3600)) continue;
                if ($trial && $rule['offset']<0 && $expiry<=$now) continue;
            }
            $job=['subject_type'=>$subject['_type'],'subject_id'=>(int)$subject['id'],'rule_key'=>$key,'cycle'=>$cycle,'due_at'=>$due];
            $jobs[]=$job;
            if (!$dryRun) {
                $s=wsDb()->prepare('INSERT OR IGNORE INTO ws_jobs(tenant_id,actor_type,actor_id,subject_type,subject_id,rule_key,cycle,due_at) VALUES(:tenant,:type,:actor,:subject,:id,:rule,:cycle,:due)');
                $s->execute(wsParams($actor)+[':subject'=>$job['subject_type'],':id'=>$job['subject_id'],':rule'=>$key,':cycle'=>$cycle,':due'=>$due]);
            }
        }
    }
    return $jobs;
}
function wsSubject(array $actor,string $type,int $id): ?array {
    if(!in_array($type,['client','reseller'],true))return null;
    $table=$type==='client'?'clients':'resellers';$owner=$type==='client'?'reseller_id':'master_reseller_id';
    $where=$actor['actor_type']==='reseller'?"$owner=:owner":"$owner IS NULL";
    $params=[':id'=>$id];if($actor['actor_type']==='reseller')$params[':owner']=(int)$actor['actor_id'];
    $q=wsDb()->prepare("SELECT * FROM $table WHERE id=:id AND $where");$q->execute($params);$subject=$q->fetch();
    if(!$subject)return null;$subject['_type']=$type;return $subject;
}
function wsBillingContext(array $actor,array $subject,array $settings): array {
    if ($subject['_type']==='reseller') {
        $billing=panelMonthlyBilling($subject);
        return ['id'=>0,'name'=>$billing['description'],'charge_amount'=>$billing['amount'],'billing'=>$billing];
    }
    $planId=(int)$subject['plan_id'];
    if ($actor['actor_type']==='reseller' && !resellerCanAccessServer((int)$actor['actor_id'],(int)$subject['server_id']))
        throw new RuntimeException('SERVER_ACCESS_NOT_ALLOWED');
    if ((int)$subject['is_test']===1) $planId=(int)($settings['conversion_plans'][(string)$subject['server_id']]??$settings['conversion_plan_id']??0);
    $plan=panelGetPlan($planId);
    if (!$plan || $plan['status']!=='active' || (int)$plan['is_test']!==0 || (int)$plan['server_id']!==(int)$subject['server_id'])
        throw new RuntimeException('PAID_PLAN_NOT_CONFIGURED_FOR_SERVER');
    $plan['charge_amount']=(int)$subject['is_test']===1?(float)($plan['my_price']??$plan['price']):
        ((float)$subject['price']>0?(float)$subject['price']:(float)($plan['my_price']??$plan['price']));
    return $plan;
}
function wsTemplateValues(array $subject,array $plan,array $order=[]): array {
    return ['username'=>$subject['username'],
        'password'=>panelDecryptSecret((string)($subject['password_enc']??'')),
        'package'=>$plan['name'],'customer_name'=>$subject['customer_name']?:$subject['username'],
        'pay_url'=>$order?'https://webstream.com.br/pagar/'.$order['public_token']:'',
        'plan_price'=>'R$ '.number_format((float)($plan['charge_amount']??0),2,',','.'),
        'expires_at'=>wsCycle($subject),'pix_copy_paste'=>$order['pix_code']??''];
}
function wsProcessJobs(array $actor,int $limit=20): array {
    if (!wsSaasOperationalAllowed()) return ['sent'=>0,'review'=>0,'state'=>'restricted'];
    $account=wsAccount($actor); if (!$account || !(int)$account['notifications_enabled']) return ['sent'=>0,'review'=>0];
    if (wsStatus($actor,true)['state']!=='open') return ['sent'=>0,'review'=>0,'state'=>'disconnected'];
    $settings=json_decode($account['settings_json'],true)?:[]; $rules=wsRules($actor); $counts=['sent'=>0,'review'=>0];
    $s=wsDb()->prepare("SELECT * FROM ws_jobs WHERE ".wsWhere()." AND state='pending' AND due_at<=:now ORDER BY due_at LIMIT ".max(1,min(100,$limit)));
    $s->execute(wsParams($actor)+[':now'=>time()]);
    foreach ($s->fetchAll() as $job) {
        if (!wsSaasOperationalAllowed()) break;
        $subject=wsSubject($actor,$job['subject_type'],(int)$job['subject_id']);
        $rule=$rules[$job['rule_key']]??null;
        if (!$subject || !$rule || empty($rule['enabled']) || (empty($rule['event']) && wsCycle($subject)!==$job['cycle'])) {
            wsDb()->prepare("UPDATE ws_jobs SET state='cancelled' WHERE id=? AND state='pending'")->execute([$job['id']]); continue;
        }
        if (($rule['event']??'')==='suspended' &&
            (!in_array($subject['status'],['blocked','disabled','inactive'],true) || wsCycle($subject)!==$job['cycle'])) {
            wsDb()->prepare("UPDATE ws_jobs SET state='cancelled' WHERE id=? AND state='pending'")->execute([$job['id']]);continue;
        }
        if (($rule['event']??'')==='paid' && (int)$job['due_at']<time()-86400) {
            wsDb()->prepare("UPDATE ws_jobs SET state='expired' WHERE id=? AND state='pending'")->execute([$job['id']]);continue;
        }
        if (empty($rule['event']) && $job['due_at']<time()-((int)($subject['is_test']??0)?120:3600)) {
            wsDb()->prepare("UPDATE ws_jobs SET state='expired' WHERE id=? AND state='pending'")->execute([$job['id']]); continue;
        }
        // Durable claim BEFORE external call: a timeout/crash is never blindly retried.
        $claim=wsDb()->prepare("UPDATE ws_jobs SET state='sending',attempts=attempts+1 WHERE id=? AND state='pending'");
        $claim->execute([$job['id']]); if (!$claim->rowCount()) continue;
        try {
            $plan=wsBillingContext($actor,$subject,$settings);
            $order=[];
            if (empty($rule['event']) || $rule['event']==='suspended') $order=wsCreateOrder($actor,$subject['_type'],$subject,$job['cycle'],$plan,$settings);
            elseif ($rule['event']==='paid' && str_starts_with($job['cycle'],'payment:')) {
                $q=wsDb()->prepare('SELECT * FROM ws_orders WHERE '.wsWhere()." AND id=:id AND state='paid'");
                $q->execute(wsParams($actor)+[':id'=>substr($job['cycle'],8)]);$order=$q->fetch()?:[];
                if(!$order)throw new RuntimeException('PAYMENT_CONFIRMATION_NOT_FOUND');
            }
            if (($order['state']??'')==='paid' && empty($rule['event'])) {
                wsDb()->prepare("UPDATE ws_jobs SET state='cancelled' WHERE id=?")->execute([$job['id']]); continue;
            }
            $message=wsRender($rule['template'],wsTemplateValues($subject,$plan,$order));
            if (($rule['event']??'')!=='paid' && !empty($order['pix_code']) && !str_contains($rule['template'],'{pix_copy_paste}'))
                $message.="\n\n*Pix copia e cola:*\n".$order['pix_code'];
            $remote=wsSend($actor,$subject['whatsapp'],$message,($rule['event']??'')==='paid'?null:($order['qr_base64']??null));
            wsDb()->prepare("UPDATE ws_jobs SET state='sent',sent_at=?,remote_message_id=?,error_code='' WHERE id=?")->execute([time(),$remote,$job['id']]);
            $counts['sent']++;
        } catch (Throwable $e) {
            // Do not store raw gateway/WhatsApp responses, credentials or message content in logs.
            $code=preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'CONFIGURATION_OR_SEND_FAILED';
            wsDb()->prepare("UPDATE ws_jobs SET state='needs_review',error_code=? WHERE id=?")->execute([$code,$job['id']]);
            $counts['review']++;
        }
    }
    return $counts;
}
function wsFulfillPaid(array $actor): array {
    if (!wsSaasOperationalAllowed()) return ['fulfilled'=>0,'review'=>0];
    wsR7Schema(wsDb());
    // Exclude held servers before LIMIT, so their paid orders stay queued and do not starve other servers.
    $s=wsDb()->prepare("SELECT * FROM ws_orders WHERE ".wsWhere()." AND subject_type IN ('client','reseller')
        AND state='paid' AND fulfillment_state='pending' AND (subject_type<>'client' OR NOT EXISTS (
        SELECT 1 FROM clients c LEFT JOIN ws_r7_servers p ON p.tenant=c.tenant_id AND p.server=c.server_id
        WHERE c.id=ws_orders.subject_id AND c.tenant_id=ws_orders.tenant_id
        AND (p.state IN ('hold','sending','awaiting_credit') OR (p.state IS NULL AND (c.is_test=1 OR (c.tenant_id=0 AND c.server_id=1)
        OR (c.tenant_id=3 AND c.server_id=2)))))) ORDER BY id LIMIT 20"); $s->execute(wsParams($actor));
    $counts=['fulfilled'=>0,'review'=>0];
    foreach ($s->fetchAll() as $order) {
        if (!wsSaasOperationalAllowed()) break;
        $subject=wsSubject($actor,$order['subject_type'],(int)$order['subject_id']);
        $claim=wsDb()->prepare("UPDATE ws_orders SET fulfillment_state='processing' WHERE id=? AND fulfillment_state='pending'");
        $claim->execute([$order['id']]); if (!$claim->rowCount()) continue;
        try {
            if (!$subject || wsCycle($subject)!==$order['cycle']) throw new RuntimeException('CYCLE_CHANGED_REVIEW_REQUIRED');
            if ($subject['_type']==='reseller') {
                $user=['account_type'=>$actor['actor_type'],'account_id'=>$actor['actor_id']];
                panelMonthlyRenew((int)$subject['id'],$user);
            } else {
                $plan=panelGetPlan((int)$order['plan_id']); $server=panelGetServer((int)$subject['server_id']);
                if (!$plan || !$server || (int)$plan['is_test'] || (int)$plan['server_id']!==(int)$server['id'] || empty($plan['remote_package_id']))
                    throw new RuntimeException('PAID_PLAN_NOT_CONFIGURED_FOR_SERVER');
                if ($actor['actor_type']==='reseller' && !resellerCanAccessServer((int)$actor['actor_id'],(int)$server['id'])) {
                    throw new RuntimeException('SERVER_ACCESS_NOT_ALLOWED');
                }
                $token = substr(hash('sha256','ws-order:'.$order['id']),0,32);
                wsRenewRun($subject,$server,$plan,'payment',$token,wsRenewVersion($subject),
                    ['account_type'=>$actor['actor_type'],'account_id'=>$actor['actor_id']],
                    $order['amount_cents']/100,$order['id']);
                $counts['fulfilled']++;
                continue;
            }
            wsDb()->prepare("UPDATE ws_orders SET fulfillment_state='complete',fulfilled_at=? WHERE id=?")->execute([time(),$order['id']]);
            $rules=wsRules($actor); $key=$subject['_type'].'_paid';
            if (!empty($rules[$key]['enabled'])) {
                $s=wsDb()->prepare('INSERT OR IGNORE INTO ws_jobs(tenant_id,actor_type,actor_id,subject_type,subject_id,rule_key,cycle,due_at) VALUES(:tenant,:type,:actor,:subject,:id,:rule,:cycle,:due)');
                $s->execute(wsParams($actor)+[':subject'=>$subject['_type'],':id'=>$subject['id'],':rule'=>$key,':cycle'=>'payment:'.$order['id'],':due'=>time()]);
            }
            $counts['fulfilled']++;
        } catch (Throwable $e) {
            wsDb()->prepare("UPDATE ws_orders SET fulfillment_state='needs_review' WHERE id=? AND fulfillment_state='processing'")->execute([$order['id']]);
            $counts['review']++;
        }
    }
    return $counts;
}
