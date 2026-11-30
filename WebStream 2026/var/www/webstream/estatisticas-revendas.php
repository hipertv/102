<?php
declare(strict_types=1);
$pageTitle='Estatísticas de Revendas'; $activeMenu='estatisticas_revendas'; $pageStyles=['assets/css/analytics.css?v=20260831-r26'];
require_once __DIR__.'/includes/security.php'; require_once __DIR__.'/includes/reseller_analytics.php';
panelStartSession(); $user=panelRequireLogin();
if(!panelIsSuperAdmin($user) && !panelUserHasAnyPermission(['resellers.connection_counter','resellers.pages'],$user)){http_response_code(403);exit('Você não tem permissão para acessar as Estatísticas de Revendas.');}
panelEnsureResellerAnalyticsSchema(); $db=panelDb();
$period=trim((string)($_GET['period']??'30')); if(!in_array($period,['7','30','90','365','all'],true))$period='30';
$selected=(int)($_GET['reseller_id']??-1); $scope=panelResellerStatsScopeRows($user); $ids=array_map(fn($r)=>(int)$r['id'],$scope);
if(!panelIsSuperAdmin($user)&&$selected>=0&&!in_array($selected,$ids,true))$selected=-1;
$start=panelAnalyticsPeriodStart($period);
$creatorRows=[];
if(panelIsSuperAdmin($user)) $creatorRows[]=['id'=>0,'username'=>panelPrimaryUsername(),'depth'=>0];
foreach($scope as $r)$creatorRows[]=$r;
$map=[]; foreach($creatorRows as $r){$id=(int)$r['id'];$map[$id]=['id'=>$id,'name'=>(string)$r['username'],'level'=>(int)($r['depth']??0),'created'=>0,'deleted'=>0];}

foreach($map as $creatorId=>&$stat){
    if($selected>=0 && $creatorId!==$selected)continue;
    $where=[];$params=[];
    if($creatorId===0){$where[]='r.master_reseller_id IS NULL';}else{$where[]='r.master_reseller_id=:cid';$params[':cid']=$creatorId;}
    if($start!==null){$where[]='datetime(r.created_at)>=datetime(:s)';$params[':s']=$start;}
    $st=$db->prepare('SELECT COUNT(*) FROM resellers r WHERE '.implode(' AND ',$where));$st->execute($params);$stat['created']=(int)$st->fetchColumn();
    $dw=[];$dp=[];
    if($creatorId===0){$dw[]='d.master_reseller_id IS NULL';}else{$dw[]='d.master_reseller_id=:cid';$dp[':cid']=$creatorId;}
    if($start!==null){$dw[]='datetime(d.deleted_at)>=datetime(:s)';$dp[':s']=$start;}
    $ds=$db->prepare('SELECT COUNT(*) FROM reseller_delete_log d WHERE '.implode(' AND ',$dw));$ds->execute($dp);$stat['deleted']=(int)$ds->fetchColumn();
}
unset($stat);
$rows=array_values(array_filter($map,fn($r)=>$selected<0||(int)$r['id']===$selected)); foreach($rows as &$r)$r['performance']=$r['created']-$r['deleted'];unset($r);
$perf=$rows;$created=$rows;$deleted=$rows;
usort($perf,fn($a,$b)=>($b['performance']<=>$a['performance'])?:($b['created']<=>$a['created']));
usort($created,fn($a,$b)=>($b['created']<=>$a['created'])?:strcmp($a['name'],$b['name']));
usort($deleted,fn($a,$b)=>($b['deleted']<=>$a['deleted'])?:strcmp($a['name'],$b['name']));
$perf=array_slice($perf,0,10);$created=array_slice($created,0,10);$deleted=array_slice($deleted,0,10);
function rsLevel(array $r):string{return (int)$r['id']===0?'Nível 0':'Nível '.max(1,(int)$r['level']+1);} 
require __DIR__.'/includes/header.php';
?>
<section class="analytics-page reseller-stats-page">
 <div class="analytics-toolbar"><div><span class="eyebrow">Top 10</span><h1>Estatísticas de Revendas</h1><p>Somente revendas da sua árvore e dos níveis abaixo. Outros ramos permanecem isolados.</p></div>
 <form class="analytics-filters" method="get"><select name="reseller_id"><option value="-1">Todas as revendas</option><?php foreach($creatorRows as $r):?><option value="<?= (int)$r['id']?>" <?= $selected===(int)$r['id']?'selected':''?>><?= panelE((string)$r['username'])?></option><?php endforeach?></select>
 <select name="period"><option value="7" <?=$period==='7'?'selected':''?>>Últimos 7 dias</option><option value="30" <?=$period==='30'?'selected':''?>>Últimos 30 dias</option><option value="90" <?=$period==='90'?'selected':''?>>Últimos 90 dias</option><option value="365" <?=$period==='365'?'selected':''?>>Últimos 12 meses</option><option value="all" <?=$period==='all'?'selected':''?>>Todo o período</option></select><button class="filter-btn"><i class="fa-solid fa-filter"></i> Filtrar</button><a class="clear-btn" href="estatisticas-revendas.php"><i class="fa-solid fa-circle-xmark"></i> Limpar Filtro</a></form></div>
 <div class="stats-top-grid">
 <?php $groups=[['Desempenho',$perf,'performance','Saldo'],['Revendas Criadas',$created,'created','Criado'],['Revendas Excluídas',$deleted,'deleted','Excluído']]; foreach($groups as [$title,$items,$field,$label]):?>
 <article class="ranking-card"><header><h2><?=panelE($title)?></h2><span>Top 10</span></header><div class="ranking-head two"><span>Revenda</span><span><?=$label?></span></div>
 <?php foreach($items as $r):?><div class="ranking-row two"><div><strong><?=panelE($r['name'])?></strong><small><?=panelE(rsLevel($r))?></small></div><b class="metric <?=$field==='deleted'?'red':($field==='created'?'green':'blue')?>"><?=($field==='performance'&&$r[$field]>=0?'+':'')?><?=$r[$field]?></b></div><?php endforeach?>
 <?php if(!$items):?><div class="analytics-empty">Nenhum dado nesse período.</div><?php endif?></article><?php endforeach?>
 </div><p class="analytics-note"><i class="fa-solid fa-circle-info"></i> As exclusões de revendas passam a ser registradas a partir desta atualização.</p>
</section>
<?php require __DIR__.'/includes/footer.php';?>
