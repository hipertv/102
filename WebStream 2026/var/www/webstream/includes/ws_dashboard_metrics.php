<?php
declare(strict_types=1);
require_once __DIR__.'/monthly.php';
function wsDashboardMetrics(array $user): array {
    panelEnsureMonthlySchema();
    $result=['expiring'=>0,'new'=>0,'inactive'=>0,'credits'=>0,'expiry_chart'=>array_fill(0,30,0),
        'new_chart'=>array_fill(0,30,0),'inactive_chart'=>array_fill(0,30,0),'credits_chart'=>array_fill(0,30,0)];
    $today=strtotime('today');
    $result['past_labels']=$result['future_labels']=[];
    for($i=0;$i<30;$i++){
        $result['past_labels'][]=date('d/m',$today-((29-$i)*86400));
        $result['future_labels'][]=date('d/m',$today+($i*86400));
    }
    $ids=panelMonthlyScopeIds($user,false); if(!$ids)return $result;
    $set=implode(',',array_map('intval',$ids));
    foreach(panelDb()->query("SELECT * FROM resellers WHERE id IN ($set) AND monthly_enabled=1")->fetchAll() as $r){
        $due=strtotime((string)$r['monthly_due_date']);
        if($due && $due>=$today && $due<=$today+7*86400)$result['expiring']++;
        $idx=$due?(int)floor(($due-$today)/86400):-1;
        if($idx>=0 && $idx<30)$result['expiry_chart'][$idx]++;
        $created=strtotime($r['created_at']);$idx=$created?(int)floor(($created-($today-29*86400))/86400):-1;
        if($idx>=0 && $idx<30){$result['new']++;$result['new_chart'][$idx]++;}
        if($r['status']!=='active'){
            $updated=strtotime($r['updated_at']);$idx=$updated?(int)floor(($updated-($today-29*86400))/86400):-1;
            if($idx>=0&&$idx<30){$result['inactive']++;$result['inactive_chart'][$idx]++;}
        }
    }
    $from=date('Y-m-d H:i:s',$today-29*86400);
    $s=panelDb()->prepare("SELECT amount,created_at FROM reseller_credit_logs WHERE reseller_id IN ($set) AND amount<0 AND created_at>=:from");$s->execute([':from'=>$from]);
    foreach($s->fetchAll() as $log){$amount=abs((float)$log['amount']);$result['credits']+=$amount;$idx=(int)floor((strtotime($log['created_at'])-($today-29*86400))/86400);if($idx>=0&&$idx<30)$result['credits_chart'][$idx]+=$amount;}
    return $result;
}
