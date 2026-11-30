<?php
declare(strict_types=1);
$pageTitle='Bloqueio de Teste';
$activeMenu='bloqueio_teste';
$pageStyles=['assets/css/trial-blocker.css?v=20260831-r27'];
$pageScripts=['assets/js/trial-blocker.js?v=20260831-r31'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/trial_blocker.php';
panelStartSession();
$authUser=panelRequireLogin();
$canView=panelIsSuperAdmin($authUser)||panelUserCan('trial_blocker.view',$authUser)||panelUserCan('trial_blocker.create',$authUser);
$canManage=panelIsSuperAdmin($authUser)||panelUserCan('trial_blocker.create',$authUser);
if(!$canView){http_response_code(403);exit('Você não tem permissão para visualizar o Bloqueio de Teste.');}
panelTrialBlockerEnsureSchema();
$q=trim((string)($_GET['q']??''));
$rules=panelTrialBlockerRows($q);
$csrf=panelCsrfToken();
require __DIR__ . '/includes/header.php';
?>
<section class="trial-page" data-csrf="<?=panelE($csrf)?>" data-can-manage="<?=$canManage?'1':'0'?>">
  <div class="trial-toolbar">
    <form method="get" class="trial-search"><i class="fa-solid fa-magnifying-glass"></i><input name="q" value="<?=panelE($q)?>" placeholder="Pesquisar"></form>
    <?php if($canManage):?><button class="btn trial-add" type="button"><i class="fa-solid fa-circle-plus"></i> Adicionar</button><?php endif;?>
  </div>
  <div class="trial-table-wrap">
    <table class="trial-table">
      <thead><tr><th>Motivo</th><th>Bloquear de</th><th>Bloquear até</th><th>Situação</th><th>Ações</th></tr></thead>
      <tbody>
      <?php if(!$rules):?><tr><td colspan="5" class="trial-empty">Nenhum dado para mostrar</td></tr><?php endif;?>
      <?php foreach($rules as $rule):$status=panelTrialBlockerStatus($rule);$manage=panelTrialBlockerCanManageRule($authUser,$rule);?>
        <tr data-rule='<?=panelE(json_encode($rule,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}')?>'>
          <td><strong><?=panelE(trim((string)$rule['reason'])!==''?(string)$rule['reason']:'Sem motivo informado')?></strong><small>Criado por <?=panelE((string)$rule['created_by_username'])?></small></td>
          <td><?=panelE(date('d/m/Y H:i',strtotime((string)$rule['block_from'])))?></td>
          <td><?=panelE(date('d/m/Y H:i',strtotime((string)$rule['block_until'])))?></td>
          <td><span class="trial-status <?=$status?>"><?= $status==='active'?'Ativo':($status==='scheduled'?'Agendado':'Encerrado') ?></span></td>
          <td><?php if($manage):?><button class="trial-action edit" type="button">Editar</button><button class="trial-action delete" type="button">Excluir</button><?php else:?><span class="trial-muted">—</span><?php endif;?></td>
        </tr>
      <?php endforeach;?>
      </tbody>
    </table>
  </div>
</section>
<?php if($canManage):?>
<div class="trial-modal" id="trialModal" hidden>
 <div class="trial-modal-card">
  <div class="trial-modal-head"><h2 id="trialModalTitle">Adicionar</h2><button type="button" class="trial-close">×</button></div>
  <form id="trialForm">
    <input type="hidden" name="id" value="0"><input type="hidden" name="csrf" value="<?=panelE($csrf)?>"><input type="hidden" name="action" value="save">
    <label>Motivo<input type="text" name="reason" placeholder="Opcional"><span class="trial-note warning">O motivo ficará visível para os revendas.</span></label>
    <div class="trial-date-grid">
      <label>Bloquear de <em>*</em><input type="datetime-local" name="block_from" required></label>
      <label>Bloquear até <em>*</em><input type="datetime-local" name="block_until" required></label>
    </div>
    <div class="trial-global-warning"><i class="fa-solid fa-triangle-exclamation"></i><div><strong>Bloqueio global de testes</strong><span>Durante esse período nenhum nível do painel poderá gerar Teste Rápido nem Teste Automático.</span></div></div>
    <div class="trial-modal-actions"><button type="button" class="btn secondary trial-cancel">Cancelar</button><button type="submit" class="btn"><i class="fa-solid fa-floppy-disk"></i> Salvar</button></div>
  </form>
 </div>
</div>
<?php endif;?>
<?php require __DIR__ . '/includes/footer.php'; ?>
