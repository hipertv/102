<?php
declare(strict_types=1);
$pageTitle='Novos Conteúdos';
$activeMenu='novos_conteudos';
$pageStyles=['assets/css/new-content.css?v=20260831-r27'];
$pageScripts=['assets/js/new-content.js?v=20260831-r27'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/new_content.php';
panelStartSession();$authUser=panelRequireLogin();
if(!panelIsSuperAdmin($authUser)&&!panelUserCan('resellers.new_content',$authUser)){http_response_code(403);exit('Você não tem permissão para visualizar Novos Conteúdos.');}
panelNewContentEnsureSchema();
$servers=panelNewContentAccessibleServers($authUser);
$serverId=(int)($_GET['server_id']??0);if($serverId<=0&&$servers)$serverId=(int)$servers[0]['id'];
$period=(string)($_GET['period']??'3');if(!in_array($period,['3','7','today'],true))$period='3';
$display=(string)($_GET['display']??'text');if(!in_array($display,['cover','text','both'],true))$display='text';
$server=null;foreach($servers as $s){if((int)$s['id']===$serverId){$server=$s;break;}}
$fetch=['cached'=>true,'fetched_at'=>'','error'=>''];$rows=[];
if($server){try{$fetch=panelNewContentFetchServer($server,!empty($_GET['refresh']));$rows=panelNewContentRows($serverId,$period);}catch(Throwable $e){$fetch['error']=$e->getMessage();}}
$grouped=['channels'=>[],'movies'=>[],'series'=>[]];foreach($rows as $row){$type=(string)$row['content_type'];if(isset($grouped[$type]))$grouped[$type][]=$row;}
$labels=['channels'=>'CANAIS','movies'=>'FILMES','series'=>'SÉRIES'];
require __DIR__ . '/includes/header.php';
?>
<section class="new-content-page" data-display="<?=panelE($display)?>">
 <form class="new-content-top" method="get">
  <label>Servidor<select name="server_id" onchange="this.form.submit()"><?php foreach($servers as $s):?><option value="<?=(int)$s['id']?>" <?=(int)$s['id']===$serverId?'selected':''?>><?=panelE((string)$s['name'])?></option><?php endforeach;?></select></label>
  <input type="hidden" name="period" value="<?=panelE($period)?>"><input type="hidden" name="display" value="<?=panelE($display)?>">
  <?php if($server):?><button class="new-refresh" type="submit" name="refresh" value="1" title="Atualizar agora"><i class="fa-solid fa-rotate-right"></i></button><?php endif;?>
 </form>
 <?php if(!$servers):?><div class="new-warning">Nenhum servidor disponível para esta conta.</div><?php else:?>
 <div class="new-cache-note"><i class="fa-solid fa-clock"></i> O painel mantém a lista abaixo em cache por 10 minutos. Novos conteúdos podem levar até 10 minutos para aparecer aqui.</div>
 <?php if(!empty($fetch['error'])):?><div class="new-error">Algumas informações não puderam ser atualizadas: <?=panelE((string)$fetch['error'])?></div><?php endif;?>
 <div class="new-controls">
  <div class="new-period-tabs">
   <?php foreach(['3'=>'Últimos 3 Dias','7'=>'Últimos 7 Dias','today'=>'Dia a Dia'] as $k=>$label):?><a class="<?=$period===$k?'active':''?>" href="?server_id=<?=$serverId?>&period=<?=$k?>&display=<?=panelE($display)?>"><?=panelE($label)?></a><?php endforeach;?>
  </div>
  <div class="new-display-tabs">
   <?php foreach(['cover'=>'Mostrar Capa','text'=>'Mostrar Texto','both'=>'Mostrar Capa e Texto'] as $k=>$label):?><a class="<?=$display===$k?'active':''?>" href="?server_id=<?=$serverId?>&period=<?=panelE($period)?>&display=<?=$k?>"><?=panelE($label)?></a><?php endforeach;?>
  </div>
 </div>
 <article class="new-content-card">
  <button type="button" class="btn new-copy"><i class="fa-regular fa-copy"></i> Copiar</button>
  <div id="newContentCopyArea">
   <?php $hasAny=false;foreach($grouped as $type=>$items):if(!$items)continue;$hasAny=true;?>
    <section class="new-group"><h3>*<?=panelE($labels[$type])?>*</h3><div class="new-items">
     <?php foreach($items as $item):$date=(string)($item['remote_added_at']?:$item['first_seen_at']);?>
      <div class="new-item" data-content-name="<?=panelE((string)$item['name'])?>">
       <?php if($display!=='text'):?><div class="new-cover"><?php if(trim((string)$item['icon'])!==''):?><img src="<?=panelE((string)$item['icon'])?>" alt="" loading="lazy"><?php else:?><i class="fa-solid fa-photo-film"></i><?php endif;?></div><?php endif;?>
       <?php if($display!=='cover'):?><div class="new-item-text"><strong><?=panelE((string)$item['name'])?></strong><?php if(trim((string)$item['category'])!==''):?><span><?=panelE((string)$item['category'])?></span><?php endif;?><small><?=panelE(date('d/m/Y H:i',strtotime($date)))?></small></div><?php endif;?>
      </div>
     <?php endforeach;?>
    </div></section>
   <?php endforeach;?>
   <?php if(!$hasAny):?><div class="new-empty">Nenhum conteúdo novo encontrado para este período.</div><?php endif;?>
  </div>
 </article>
 <?php endif;?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
