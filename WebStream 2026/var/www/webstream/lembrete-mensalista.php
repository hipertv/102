<?php
declare(strict_types=1);
$pageTitle='BotBot Lembrete de Mensalista';$activeMenu='lembrete_mensalista';$pageStyles=['assets/css/monthly.css?v=20260831-r26'];$pageScripts=['assets/js/monthly.js?v=20260831-r26'];
require_once __DIR__.'/includes/security.php';require_once __DIR__.'/includes/monthly.php';
panelStartSession();$user=panelRequireLogin();if(!panelIsSuperAdmin($user)&&!panelUserCan('resellers.monthly',$user)){http_response_code(403);exit('Você não tem permissão para acessar lembretes de mensalista.');}
panelEnsureMonthlySchema();$direct=panelMonthlyDirectRows($user);
require __DIR__.'/includes/header.php';
?>
<section class="monthly-page reminder-page" data-csrf="<?=panelE(panelCsrfToken())?>">
 <div class="reminder-card"><h2>Lembrete de Mensalista</h2><p>Envie um aviso interno somente para seus <strong>revendas mensalistas diretos</strong>. Subrevendas desses revendas não recebem esta mensagem.</p>
 <form id="monthlyReminderForm">
  <label><span>Mensalistas com data de vencimento em</span><input type="date" name="due_date"><small>Deixe em branco para enviar um lembrete sem data específica.</small></label>
  <label><span>Você pode selecionar um ou mais mensalistas</span><select name="reseller_ids[]" multiple size="8"><?php foreach($direct as $r):?><option value="<?= (int)$r['id']?>"><?=panelE($r['username'])?><?= $r['monthly_due_date']?' — vence '.date('d/m/Y',strtotime($r['monthly_due_date'])):''?></option><?php endforeach?></select><small>Se não selecionar ninguém, o aviso será enviado para todos os seus mensalistas diretos.</small></label>
  <div class="reminder-summary"><i class="fa-solid fa-users"></i> Mensalistas diretos disponíveis: <strong><?=count($direct)?></strong></div>
  <div class="warning-box"><i class="fa-solid fa-triangle-exclamation"></i> Este envio não percorre toda a árvore. Ele alcança apenas revendas mensalistas cujo responsável direto é você.</div>
  <button type="submit" class="btn-primary big" <?=!$direct?'disabled':''?>>Continuar <i class="fa-solid fa-arrow-right"></i></button>
 </form></div>
</section>
<?php require __DIR__.'/includes/footer.php';?>
