<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/client_analytics.php';
require_once __DIR__ . '/includes/xuione_api.php';

panelStartSession();
$user=panelRequireLogin(true);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function massOut(array $data,int $status=200): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function massFail(string $msg,int $status=400): never { massOut(['ok'=>false,'error'=>$msg],$status); }
function massRequirePermission(array $user): void { if (!panelIsSuperAdmin($user) && !panelUserCan('clients.mass_delete',$user)) massFail('Você não tem permissão para esta operação.',403); }

function massConfig(array $src,array $user): array {
    $rid=(int)($src['reseller_id']??-1);
    $serverId=max(0,(int)($src['server_id']??0));
    $scope=(string)($src['tree_scope']??'self_desc');
    $tests=(string)($src['tests_mode']??'none');
    $clients=(string)($src['clients_mode']??'none');
    if (!in_array($scope,['self_desc','self','desc'],true)) $scope='self_desc';
    if (!in_array($tests,['none','all','active','expired'],true)) $tests='none';
    if (!in_array($clients,['none','all','active','inactive'],true)) $clients='none';
    if ($tests==='none' && $clients==='none') throw new InvalidArgumentException('Escolha pelo menos um tipo de cliente ou teste para excluir.');
    if (!panelAnalyticsCanTargetReseller($rid,$user)) throw new InvalidArgumentException('A revenda selecionada não pertence à sua árvore.');
    return ['reseller_id'=>$rid,'server_id'=>$serverId,'tree_scope'=>$scope,'tests_mode'=>$tests,'clients_mode'=>$clients];
}

function massCandidateSql(array $cfg,array $user,array &$params,bool $count=false): string {
    $where=[]; $params=[];
    $rid=(int)$cfg['reseller_id'];
    $scope=(string)$cfg['tree_scope'];

    if ($rid===0 && panelIsSuperAdmin($user)) {
        if ($scope==='self') $where[]='(c.reseller_id IS NULL OR c.reseller_id=0)';
        elseif ($scope==='desc') $where[]='c.reseller_id IS NOT NULL AND c.reseller_id<>0';
        // self_desc means entire panel, no tree restriction
    } else {
        $ids = $scope==='self' ? [$rid] : panelDescendantResellerIds($rid,$scope==='self_desc');
        if ($scope==='desc') $ids=panelDescendantResellerIds($rid,false);
        if (!$ids) $where[]='1=0';
        else {
            $ph=panelAnalyticsSqlPlaceholders($ids,'target_',$params);
            $where[]="c.reseller_id IN ($ph)";
        }
    }
    if ((int)$cfg['server_id']>0) { $where[]='c.server_id=:server_id'; $params[':server_id']=(int)$cfg['server_id']; }

    $expiry=panelAnalyticsExpirySql('c');
    $testClause='0';
    if ($cfg['tests_mode']==='all') $testClause='c.is_test=1';
    elseif ($cfg['tests_mode']==='active') $testClause="c.is_test=1 AND c.status='active' AND (($expiry) IS NULL OR ($expiry)>datetime('now'))";
    elseif ($cfg['tests_mode']==='expired') $testClause="c.is_test=1 AND ($expiry) IS NOT NULL AND ($expiry)<=datetime('now')";

    $clientClause='0';
    if ($cfg['clients_mode']==='all') $clientClause='c.is_test=0';
    elseif ($cfg['clients_mode']==='active') $clientClause="c.is_test=0 AND c.status='active'";
    elseif ($cfg['clients_mode']==='inactive') $clientClause="c.is_test=0 AND c.status<>'active'";
    $where[]="(($testClause) OR ($clientClause))";

    return ($count?'SELECT COUNT(*)':'SELECT c.id').' FROM clients c WHERE '.implode(' AND ',$where);
}

function massDeleteOne(array $client,array $user): void {
    if (!panelClientCanManageInTree($client,$user)) throw new RuntimeException('Cliente fora da sua árvore.');
    $server=panelGetServer((int)$client['server_id']);
    if (!$server) throw new RuntimeException('Servidor não encontrado.');

    $remoteId=trim((string)($client['remote_line_id']??''));
    require_once __DIR__.'/includes/ws_renew_intent.php';
    wsRenewSchema(panelDb());
    if (wsRenewLookup(panelDb(),(int)$client['id'])) throw new RuntimeException('Renovação pendente. Confira o cliente.');
    wsRenewReadLine($server,$remoteId,(string)$client['username']);
    xuioneClientLineAction($server,$remoteId,'delete_line');

    $db=panelDb();
    $db->beginTransaction();
    try {
        panelLogClientDeletion($client,$user,'mass');
        $gtid=(int)($client['generated_test_id']??0);
        if ($gtid>0) $db->prepare('DELETE FROM generated_tests WHERE id=:id AND tenant_id=:tenant_id')->execute([':id'=>$gtid]);
        $db->prepare('DELETE FROM clients WHERE id=:id AND tenant_id=:tenant_id')->execute([':id'=>(int)$client['id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

try {
    massRequirePermission($user);
    $action=(string)($_POST['action']??$_GET['action']??'');
    if ($_SERVER['REQUEST_METHOD']==='POST' && !panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) massFail('Sessão expirada. Atualize a página.',419);
    panelEnsureClientAnalyticsSchema();
    $db=panelDb();

    if ($action==='preview') {
        $cfg=massConfig($_POST,$user); $params=[]; $sql=massCandidateSql($cfg,$user,$params,true);
        $st=$db->prepare($sql); foreach($params as $k=>$v) $st->bindValue($k,$v,PDO::PARAM_INT); $st->execute();
        massOut(['ok'=>true,'count'=>(int)$st->fetchColumn()]);
    }

    if ($action==='start') {
        if (empty($_POST['agree'])) throw new InvalidArgumentException('Marque “Eu concordo” para continuar.');
        $cfg=massConfig($_POST,$user); $params=[]; $sql=massCandidateSql($cfg,$user,$params,false);
        $now=date('Y-m-d H:i:s');
        $db->beginTransaction();
        $job=$db->prepare("INSERT INTO client_mass_delete_jobs(actor_account_type,actor_account_id,actor_username,config_json,total,processed,success,failed,status,created_at,updated_at) VALUES(:type,:aid,:username,:config,0,0,0,0,'running',:created,:updated)");
        $job->execute([':type'=>$user['account_type'],':aid'=>(int)$user['account_id'],':username'=>$user['username'],':config'=>json_encode($cfg,JSON_UNESCAPED_UNICODE),':created'=>$now,':updated'=>$now]);
        $jobId=(int)$db->lastInsertId();
        $ids=$db->prepare($sql); foreach($params as $k=>$v) $ids->bindValue($k,$v,PDO::PARAM_INT); $ids->execute();
        $ins=$db->prepare("INSERT OR IGNORE INTO client_mass_delete_items(job_id,client_id,status,error,updated_at) VALUES(:job,:client,'pending','',:updated)");
        $total=0; foreach($ids->fetchAll(PDO::FETCH_COLUMN)?:[] as $cid){$ins->execute([':job'=>$jobId,':client'=>(int)$cid,':updated'=>$now]);$total++;}
        $db->prepare('UPDATE client_mass_delete_jobs SET total=:total,updated_at=:updated WHERE id=:id')->execute([':total'=>$total,':updated'=>$now,':id'=>$jobId]);
        $db->commit();
        massOut(['ok'=>true,'job_id'=>$jobId,'total'=>$total]);
    }

    if ($action==='process') {
        $jobId=(int)($_POST['job_id']??0);
        $j=$db->prepare('SELECT * FROM client_mass_delete_jobs WHERE id=:id AND actor_account_type=:type AND actor_account_id=:aid LIMIT 1');
        $j->execute([':id'=>$jobId,':type'=>$user['account_type'],':aid'=>(int)$user['account_id']]);
        $job=$j->fetch(); if(!$job) throw new RuntimeException('Processo não encontrado.');
        if ((string)$job['status']==='completed') massOut(['ok'=>true,'done'=>true,'processed'=>(int)$job['processed'],'total'=>(int)$job['total'],'success'=>(int)$job['success'],'failed'=>(int)$job['failed'],'errors'=>[]]);

        $it=$db->prepare("SELECT client_id FROM client_mass_delete_items WHERE job_id=:job AND status='pending' ORDER BY client_id LIMIT 4");
        $it->execute([':job'=>$jobId]); $clientIds=array_map('intval',$it->fetchAll(PDO::FETCH_COLUMN)?:[]);
        $errors=[];
        foreach($clientIds as $cid){
            try {
                $client=panelGetClient($cid);
                if ($client) massDeleteOne($client,$user);
                $db->prepare("UPDATE client_mass_delete_items SET status='success',error='',updated_at=:updated WHERE job_id=:job AND client_id=:client")->execute([':updated'=>date('Y-m-d H:i:s'),':job'=>$jobId,':client'=>$cid]);
            } catch(Throwable $e) {
                $msg=$e->getMessage(); $errors[]='Cliente #'.$cid.': '.$msg;
                $db->prepare("UPDATE client_mass_delete_items SET status='failed',error=:error,updated_at=:updated WHERE job_id=:job AND client_id=:client")->execute([':error'=>$msg,':updated'=>date('Y-m-d H:i:s'),':job'=>$jobId,':client'=>$cid]);
            }
        }
        $sum=$db->prepare("SELECT COUNT(*) processed,SUM(CASE WHEN status='success' THEN 1 ELSE 0 END) success,SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END) failed,SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) pending FROM client_mass_delete_items WHERE job_id=:job");
        $sum->execute([':job'=>$jobId]); $stats=$sum->fetch()?:[];
        $pending=(int)($stats['pending']??0); $done=$pending===0;
        $db->prepare("UPDATE client_mass_delete_jobs SET processed=:processed,success=:success,failed=:failed,status=:status,updated_at=:updated WHERE id=:id")->execute([
            ':processed'=>(int)($stats['processed']??0),':success'=>(int)($stats['success']??0),':failed'=>(int)($stats['failed']??0),':status'=>$done?'completed':'running',':updated'=>date('Y-m-d H:i:s'),':id'=>$jobId
        ]);
        massOut(['ok'=>true,'done'=>$done,'processed'=>(int)($stats['processed']??0),'total'=>(int)$job['total'],'success'=>(int)($stats['success']??0),'failed'=>(int)($stats['failed']??0),'errors'=>$errors]);
    }
    massFail('Ação inválida.');
} catch(Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) $db->rollBack();
    massFail($e->getMessage(),$e instanceof InvalidArgumentException?422:400);
}
