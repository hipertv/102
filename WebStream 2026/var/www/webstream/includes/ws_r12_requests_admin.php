<?php
$ws12Page=max(1,(int)($_GET['requests_page']??1));
$ws12Count=(int)$db->query('SELECT COUNT(*) FROM ws_r12_requests')->fetchColumn();
$ws12Page=min($ws12Page,max(1,(int)ceil($ws12Count/25)));
$ws12Rows=$db->query('SELECT r.*,t.name AS tenant_name,t.subdomain FROM ws_r12_requests r LEFT JOIN white_label_tenants t ON t.id=r.tenant_id ORDER BY r.id DESC LIMIT 25 OFFSET '.(($ws12Page-1)*25))->fetchAll(PDO::FETCH_ASSOC);
$ws12E=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
?>
<section class="panel" id="ws-saas-requests"><div class="panel-head">Solicitações dos painéis</div><div class="ws12-panel-pad">
<p>Upgrades, melhorias e correções enviados pelos responsáveis dos painéis. A resposta fica disponível no histórico do solicitante.</p>
<?php if(!$ws12Rows):?><p>Nenhuma solicitação recebida.</p><?php endif;?>
<?php foreach($ws12Rows as $r):?><details class="ws12-request"><summary>#<?=(int)$r['id']?> · <?=$ws12E($r['title'])?> — <?=$ws12E($r['status'])?></summary>
<p><strong><?=$ws12E($r['tenant_name']??'Painel principal / removido')?></strong> · <?=$ws12E($r['subdomain']??'')?> · <?=$ws12E($r['kind'])?> · <?=$ws12E(date('d/m/Y H:i',(int)$r['created_at']))?></p><p class="ws12-pre"><?=$ws12E($r['body'])?></p>
<form method="post" class="ws12-form"><input type="hidden" name="_csrf" value="<?=$ws12E(panelCsrfToken())?>"><input type="hidden" name="action" value="request_update"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>">
<label>Situação<select name="status"><?php foreach(['recebido','em análise','em andamento','concluído','não previsto'] as $status):?><option <?=$r['status']===$status?'selected':''?>><?=$ws12E($status)?></option><?php endforeach;?></select></label>
<label>Resposta ao cliente<textarea name="response" rows="3" maxlength="6000"><?=$ws12E($r['response'])?></textarea></label><button class="btn renew" type="submit">Salvar resposta</button></form></details><?php endforeach;?>
<nav aria-label="Páginas de solicitações"><?php if($ws12Page>1):?><a href="?requests_page=<?=$ws12Page-1?>#ws-saas-requests">← Anteriores</a><?php endif;?> <span>Página <?=$ws12Page?> de <?=max(1,(int)ceil($ws12Count/25))?></span> <?php if($ws12Page*25<$ws12Count):?><a href="?requests_page=<?=$ws12Page+1?>#ws-saas-requests">Próximas →</a><?php endif;?></nav>
</div></section>
