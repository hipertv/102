<?php
declare(strict_types=1);
$pageTitle='Renovar Mensalistas'; $activeMenu='renovar_mensalistas'; $pageStyles=['assets/css/monthly.css?v=20260831-r26']; $pageScripts=['assets/js/monthly.js?v=20260831-r26'];
require_once __DIR__.'/includes/security.php'; require_once __DIR__.'/includes/monthly.php';
panelStartSession(); $user=panelRequireLogin(); if(!panelIsSuperAdmin($user)&&!panelUserCan('resellers.monthly',$user)){http_response_code(403);exit('Você não tem permissão para acessar mensalistas.');}
panelEnsureMonthlySchema(); $db=panelDb();
$q=trim((string)($_GET['q']??'')); $status=trim((string)($_GET['status']??'active')); $type=trim((string)($_GET['type']??'')); $role=(int)($_GET['role_id']??0); $dueFrom=trim((string)($_GET['due_from']??''));$dueTo=trim((string)($_GET['due_to']??''));$createdFrom=trim((string)($_GET['created_from']??''));$createdTo=trim((string)($_GET['created_to']??''));
$scope=panelMonthlyScopeRows($user,false); $ids=array_map(fn($r)=>(int)$r['id'],$scope); $where=['r.monthly_enabled=1'];$params=[];
if(!panelIsSuperAdmin($user)){if(!$ids)$where[]='1=0';else{$ph=[];foreach($ids as $i=>$id){$k=':i'.$i;$ph[]=$k;$params[$k]=$id;}$where[]='r.id IN('.implode(',',$ph).')';}}
if($q!==''){$where[]='(r.username LIKE :q OR r.customer_name LIKE :q OR r.email LIKE :q OR r.whatsapp LIKE :q)';$params[':q']='%'.$q.'%';}
if(in_array($status,['active','blocked'],true)){$where[]='r.status=:st';$params[':st']=$status;}
if(in_array($type,['connection','fixed','plan'],true)){$where[]='r.monthly_type=:mt';$params[':mt']=$type;}
if($role>0){$where[]='r.permission_role_id=:role';$params[':role']=$role;}
if($dueFrom!==''){$where[]='date(r.monthly_due_date)>=date(:df)';$params[':df']=$dueFrom;}if($dueTo!==''){$where[]='date(r.monthly_due_date)<=date(:dt)';$params[':dt']=$dueTo;}if($createdFrom!==''){$where[]='date(r.created_at)>=date(:cf)';$params[':cf']=$createdFrom;}if($createdTo!==''){$where[]='date(r.created_at)<=date(:ct)';$params[':ct']=$createdTo;}
$sql="SELECT r.*,pr.name role_name,m.username master_username FROM resellers r LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id LEFT JOIN resellers m ON m.id=r.master_reseller_id WHERE ".implode(' AND ',$where)." ORDER BY CASE WHEN trim(r.monthly_due_date)='' THEN 1 ELSE 0 END,date(r.monthly_due_date),r.username LIMIT 250";
$st=$db->prepare($sql);foreach($params as $k=>$v)$st->bindValue($k,$v);$st->execute();$rows=$st->fetchAll()?:[];
$roles=$db->query('SELECT id,name FROM permission_roles ORDER BY name')->fetchAll()?:[];
function money(float $v):string{return 'R$ '.number_format($v,2,',','.');}
require __DIR__.'/includes/header.php';
?>
<section class="monthly-page" data-csrf="<?=panelE(panelCsrfToken())?>">
<form class="monthly-filter-bar" method="get">
 <label><span>Pesquisar</span><input type="search" name="q" value="<?=panelE($q)?>" placeholder="Usuário, nome, e-mail ou WhatsApp"></label>
 <label><span>Situação</span><select name="status"><option value="">Todas</option><option value="active" <?=$status==='active'?'selected':''?>>Ativo</option><option value="blocked" <?=$status==='blocked'?'selected':''?>>Desativado</option></select></label>
 <label><span>Tipo de Mensalista</span><select name="type"><option value="">Todos</option><option value="connection" <?=$type==='connection'?'selected':''?>>Valor por Conexão</option><option value="fixed" <?=$type==='fixed'?'selected':''?>>Valor Fixo</option><option value="plan" <?=$type==='plan'?'selected':''?>>Plano Mensalista</option></select></label>
 <label><span>Permissão</span><select name="role_id"><option value="0">Todas</option><?php foreach($roles as $r):?><option value="<?=$r['id']?>" <?=$role===(int)$r['id']?'selected':''?>><?=panelE($r['name'])?></option><?php endforeach?></select></label>
 <label class="range"><span>Vencimento</span><div><input type="date" name="due_from" value="<?=panelE($dueFrom)?>"><b>-</b><input type="date" name="due_to" value="<?=panelE($dueTo)?>"></div></label>
 <label class="range"><span>Criado</span><div><input type="date" name="created_from" value="<?=panelE($createdFrom)?>"><b>-</b><input type="date" name="created_to" value="<?=panelE($createdTo)?>"></div></label>
 <div class="filter-actions"><button class="btn-primary"><i class="fa-solid fa-filter"></i> Filtrar</button><a href="renovar-mensalistas.php" class="btn-muted"><i class="fa-solid fa-circle-xmark"></i> Limpar Filtro</a></div>
</form>
<div class="monthly-count"><?=count($rows)?> mensalista(s) encontrado(s)</div>
<div class="monthly-list">
<?php foreach($rows as $r):$bill=panelMonthlyBilling($r);$due=(string)$r['monthly_due_date'];$over=$due!==''&&strtotime($due)<strtotime(date('Y-m-d'));?>
<article class="monthly-row <?=$over?'overdue':''?>">
 <div class="monthly-user"><a href="revendas.php?q=<?=urlencode((string)$r['username'])?>"><?=panelE($r['username'])?></a><span><?=panelE($r['role_name']?:'Revenda')?></span><small><?=panelE($r['customer_name']?:'Sem nome cadastrado')?></small></div>
 <div class="monthly-credits"><strong><?=panelUserCan('credits.infinite',['account_type'=>'reseller','role_id'=>(int)$r['permission_role_id']])?'∞':number_format((float)$r['credits'],0,',','.')?></strong><span>Créditos</span></div>
 <div class="monthly-status"><span class="status-pill <?=panelE($r['status'])?>"><?= $r['status']==='active'?'Ativo':'Desativado'?></span><small>Master: <?=panelE($r['master_username']?:panelPrimaryUsername())?></small></div>
 <div class="monthly-contact"><strong><?=panelE($r['customer_name']?:$r['username'])?></strong><?php if($r['email']):?><span><i class="fa-regular fa-envelope"></i> <?=panelE($r['email'])?></span><?php endif?><?php if($r['whatsapp']):?><span><i class="fa-brands fa-whatsapp"></i> <?=panelE($r['whatsapp'])?></span><?php endif?></div>
 <div class="monthly-plan-box"><div class="plan-table"><span>Descrição</span><span>Quantidade</span><span>Preço</span><span>Valor</span><b><?=panelE($bill['description'])?></b><b><?=$bill['quantity']?></b><b><?=money((float)$bill['unit'])?></b><b><?=money((float)$bill['amount'])?></b></div><div class="pay-total"><span>Total à Pagar Agora</span><strong><?=money((float)$bill['amount'])?></strong></div><p>Tipo: <?=panelE($r['monthly_type'])?> · Conexões reais: <?=$bill['connections']?> · Clientes ativos: <?=$bill['active_clients']?></p><p>Vencimento: <strong class="<?=$over?'danger-text':''?>"><?=$due?date('d/m/Y',strtotime($due)):'Não definido'?></strong> às <?=panelE((string)$r['monthly_due_time'])?></p><p>Créditos para recarregar: <?=number_format((float)$r['reload_credits'],0,',','.')?> · Recorrência: <?=max(1,(int)$r['recurrence_days'])?> dias</p></div>
 <div class="monthly-actions"><button type="button" class="btn-renew" data-monthly-renew="<?= (int)$r['id']?>"><i class="fa-solid fa-calendar-plus"></i> Renovar</button><a class="btn-edit" href="revendas.php?q=<?=urlencode((string)$r['username'])?>"><i class="fa-solid fa-pen"></i> Editar</a></div>
</article>
<?php endforeach?><?php if(!$rows):?><div class="monthly-empty">Nenhum revenda mensalista encontrado com esses filtros.</div><?php endif?>
</div></section>
<?php require __DIR__.'/includes/footer.php';?>
