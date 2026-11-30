<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$options=getopt('',['host:','send','dry-run']);
$host=(string)($options['host']??'');
if (!preg_match('/^[a-z0-9.-]+$/D',$host)) { fwrite(STDERR,"Use --host dominio [--dry-run | --send]\n"); exit(2); }
$_SERVER['HTTP_HOST']=$host;
require_once dirname(__DIR__).'/includes/ws_automation.php';
$lock=fopen(dirname(__DIR__).'/data/ws-worker-'.hash('sha256',$host).'.lock','c');
if(!$lock || !flock($lock,LOCK_EX|LOCK_NB))exit(0);
$send=isset($options['send']); $tenant=whiteLabelCurrentTenantId();
if($tenant<0){fwrite(STDERR,"Host não reconhecido.\n");exit(2);}
if($tenant>0){
    $access=wsSaasAccessState();
    if(!$access['allowed']){
        echo json_encode(['tenant'=>$tenant,'mode'=>$send?'send':'dry-run','restricted'=>true,'reason'=>$access['reason']],JSON_UNESCAPED_UNICODE).PHP_EOL;
        flock($lock,LOCK_UN);fclose($lock);exit(0);
    }
}
// Quarantine crashed/uncertain sends; never duplicate them automatically.
if($send){
 wsDb()->prepare("UPDATE ws_jobs SET state='needs_review',error_code='INTERRUPTED_SEND' WHERE tenant_id=? AND state='sending' AND due_at<?")->execute([$tenant,time()-300]);
 wsDb()->prepare("UPDATE ws_orders SET fulfillment_state='needs_review' WHERE tenant_id=? AND fulfillment_state='processing' AND paid_at<?")->execute([$tenant,time()-300]);
}
$s=wsDb()->prepare('SELECT tenant_id,actor_type,actor_id FROM ws_accounts WHERE tenant_id=?');$s->execute([$tenant]);
foreach($s->fetchAll() as $actor){
    if($actor['actor_type']==='saas_admin')continue; // Instância exclusiva dos aluguéis; processada abaixo.
    try {
        if(!wsSaasOperationalAllowed()) break;
        $planned=wsSchedule($actor,time(),!$send);
        if(!wsSaasOperationalAllowed()) break;
        if($send){
            $result=['verified'=>wsPollPayments($actor)];
            if(!wsSaasOperationalAllowed()) break;
            $result['payments']=wsFulfillPaid($actor);
            if(!wsSaasOperationalAllowed()) break;
            $result['messages']=wsProcessJobs($actor);
        } else $result=['planned'=>count($planned)];
        echo json_encode(['tenant'=>$tenant,'actor'=>$actor['actor_type'].':'.$actor['actor_id'],'mode'=>$send?'send':'dry-run','result'=>$result],JSON_UNESCAPED_UNICODE).PHP_EOL;
    }catch(Throwable $e){fwrite(STDERR,'Worker failed for account '.$actor['actor_id'].' ('.get_class($e).')'.PHP_EOL);}
}
if($tenant===0) {
    require_once dirname(__DIR__).'/includes/ws_saas_billing.php';
    try {
        $saas=wsSaasWorker($send);
        echo json_encode(['tenant'=>0,'module'=>'saas_billing','mode'=>$send?'send':'dry-run','result'=>$saas],JSON_UNESCAPED_UNICODE).PHP_EOL;
    } catch(Throwable $e) {
        fwrite(STDERR,'SaaS worker failed ('.get_class($e).')'.PHP_EOL);
    }
}
flock($lock,LOCK_UN);fclose($lock);
