<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_core.php';
$user=panelRequireLogin(); $actor=wsActor($user); $account=wsAccount($actor);
$rules=wsRules($actor); $cfg=json_decode($account['settings_json']??'{}',true)?:[];
$plans=panelDb()->query("SELECT id,name,server_id FROM plans WHERE is_test=0 AND status='active' ORDER BY name")->fetchAll();
$recent=wsDb()->prepare('SELECT subject_type,subject_id,rule_key,state,sent_at,due_at FROM ws_jobs WHERE '.wsWhere().' ORDER BY id DESC LIMIT 20');$recent->execute(wsParams($actor));$recentJobs=$recent->fetchAll();
$pageTitle='WhatsApp e automações'; $activeMenu='ws_whatsapp';
$pageScripts=['assets/js/webstream-whatsapp.js'];
require __DIR__.'/includes/header.php';
?>
<section class="ws-page" data-ws-settings data-csrf="<?=panelE(panelCsrfToken())?>">
 <div class="ws-page-heading"><div><span class="ws-eyebrow">RELACIONAMENTO</span><h2>Seu WhatsApp. Seu atendimento.</h2><p>Conecte sua conta e configure os avisos para seus clientes e revendas.</p></div><span class="ws-pill">Conexão individual por conta</span></div>
 <div class="ws-two-col">
  <article class="ws-card"><div class="ws-card-heading"><span class="ws-icon wa"><i class="fa-brands fa-whatsapp"></i></span><div><h3>Conectar WhatsApp</h3><p>Escaneie com o telefone que você usa no atendimento.</p></div></div>
   <div class="ws-qr-stage" id="wsQrStage"><i class="fa-solid fa-qrcode"></i><p>Seu QR Code aparecerá aqui</p><img id="wsQrImage" hidden alt="QR Code para conectar seu WhatsApp"></div>
   <p id="wsConnectionLabel" role="status">Conexão ainda não verificada.</p>
   <div class="ws-actions"><button class="btn-primary" type="button" id="wsConnect">Gerar QR Code</button><button class="btn-secondary" type="button" id="wsDisconnect">Desconectar</button></div>
   <p class="ws-help">No WhatsApp, abra <strong>Aparelhos conectados → Conectar aparelho</strong>. O QR Code expira; gere outro se necessário.</p>
  </article>
  <article class="ws-card"><span class="ws-eyebrow">COMO FUNCIONA</span><h3>Do aviso ao pagamento</h3><ol class="ws-flow"><li><b>01</b><div><strong>Escolha quando avisar</strong><p>Configure os horários e personalize suas mensagens.</p></div></li><li><b>02</b><div><strong>Seu cliente recebe no WhatsApp</strong><p>Dados do plano, vencimento e link de pagamento na mesma conversa.</p></div></li><li><b>03</b><div><strong>Acompanhe a cobrança</strong><p>Confira os envios e pagamentos na sua central.</p></div></li></ol><a class="ws-text-link" href="pagamentos.php">Configurar meios de pagamento <span>↗</span></a></article>
 </div>
 <form class="ws-card" data-ws-form><input type="hidden" name="action" value="save_automation">
  <div class="ws-card-heading"><div><h3>Regras de envio</h3><p>Somente regras habilitadas enviam mensagens. Os horários usam o fuso do painel.</p></div><label class="ws-toggle"><input type="checkbox" name="enabled" <?=!empty($account['notifications_enabled'])?'checked':''?>> Ativar cobranças e avisos automáticos</label></div>
  <div class="ws-fields"><label>Receber pagamentos por<select name="provider"><option value="">Selecione um gateway</option><?php foreach(['mercadopago'=>'Mercado Pago','infinitepay'=>'InfinitePay','pix_manual'=>'Pix manual / Nubank'] as $key=>$label):?><option value="<?=$key?>" <?=($cfg['provider']??'')===$key?'selected':''?>><?=$label?></option><?php endforeach;?></select></label>
  </div><div class="ws-fields">
  <?php $byServer=[];foreach($plans as $plan)$byServer[(int)$plan['server_id']][]=$plan;foreach($byServer as $serverId=>$serverPlans): ?>
  <label>Converter testes · servidor <?=(int)$serverId?><select name="conversion_plans[<?=(int)$serverId?>]"><option value="0">Selecione um plano pago</option><?php foreach($serverPlans as $plan):?><option value="<?=(int)$plan['id']?>" <?=(int)($cfg['conversion_plans'][(string)$serverId]??$cfg['conversion_plan_id']??0)===(int)$plan['id']?'selected':''?>><?=panelE($plan['name'])?></option><?php endforeach;?></select><small>Plano de assinatura oferecido para os testes deste servidor.</small></label>
  <?php endforeach; ?>
  </div>
  <p class="ws-help">Variáveis: <code>{username}</code> <code>{password}</code> <code>{package}</code> <code>{pay_url}</code> <code>{plan_price}</code> <code>{expires_at}</code> <code>{customer_name}</code> <code>{pix_copy_paste}</code></p>
  <div class="ws-rules"><?php foreach($rules as $key=>$rule):?><details class="ws-rule"><summary><label><input type="checkbox" name="rules[<?=panelE($key)?>]" <?=!empty($rule['enabled'])?'checked':''?>> <?=panelE($rule['label'])?></label><span>Personalizar mensagem +</span></summary>
<?php if(!empty($rule['trial'])):?><label>Enviar quantos minutos antes do fim do teste? (0 = no encerramento)<input type="number" min="0" max="10080" name="trial_minutes[<?=panelE($key)?>]" value="<?=-(int)($rule['offset_minutes']??($rule['offset']/60))?>"></label>
<?php elseif(!isset($rule['event'])):?><label>Horário do envio no dia da regra<input type="time" name="send_time[<?=panelE($key)?>]" value="<?=panelE($rule['send_time']??'')?>"><small>Em branco: mantém o horário do vencimento. Fuso: <?=panelE(date_default_timezone_get())?>.</small></label><?php else:?><p>Enviado após a confirmação do evento.</p><?php endif;?>
<textarea name="templates[<?=panelE($key)?>]" rows="7" maxlength="8000" aria-label="Mensagem: <?=panelE($rule['label'])?>"><?=panelE($rule['template'])?></textarea></details><?php endforeach;?></div>
  <div class="ws-actions"><button class="btn-primary" type="submit">Salvar automações</button><span data-ws-feedback role="status"></span></div>
 </form>
 <article class="ws-card ws-mega-test-zone" id="teste-mensagens">
  <div class="ws-card-heading"><div><span class="ws-eyebrow">VALIDAÇÃO SEGURA</span><h3>Testar uma mensagem de cobrança</h3><p>Envie apenas para seu próprio WhatsApp ou número autorizado. O teste não cria pedidos, Pix ou cobrança real.</p></div><span class="ws-pill">Máximo de 3 testes/hora</span></div>
  <form data-ws-form data-confirm="Enviar esta mensagem de teste ao número informado? Nenhum pagamento será criado." class="ws-mega-test-form">
   <input type="hidden" name="action" value="test_whatsapp_message">
   <div class="ws-fields"><label>Seu WhatsApp de teste, com DDI e DDD<input type="tel" name="test_phone" autocomplete="tel" placeholder="55 11 99999-9999" maxlength="22" required></label>
   <label>Modelo de mensagem<select id="wsMegaTemplateChoice"><option value="">Mensagem livre</option><?php foreach ($rules as $key=>$rule): ?><option value="<?=panelE($key)?>"><?=panelE($rule['label'])?></option><?php endforeach; ?></select></label></div>
   <label>Mensagem que será enviada<textarea name="test_message" id="wsMegaTestMessage" rows="5" maxlength="2500" required placeholder="Escreva sua mensagem de teste aqui. Nenhum cliente real será selecionado automaticamente."></textarea></label>
   <label class="ws-mega-consent"><input type="checkbox" name="confirm_own_number" value="1" required> Confirmo que o número é meu ou tenho autorização para receber o teste.</label>
   <div class="ws-actions"><button class="btn-primary" type="submit"><i class="fa-brands fa-whatsapp"></i> Enviar mensagem de teste</button><span data-ws-feedback role="status"></span></div>
  </form>
  <p class="ws-help">As variáveis do template são substituídas por marcadores identificados como TESTE. Senhas reais, clientes reais e dados de pagamentos não são utilizados.</p>
 </article>
 <script>
 window.WS_MEGA_TEST_TEMPLATES=<?=json_encode(array_map(static fn($r)=>(string)$r['template'],$rules), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
 </script>
 <article class="ws-card"><div class="ws-card-heading"><div><h3>Seus últimos envios</h3><p>Acompanhe as últimas 20 mensagens. Entregas com resultado incerto aguardam conferência para evitar duplicação.</p></div></div><div class="ws-table-wrap"><table class="ws-table"><thead><tr><th>Destinatário</th><th>Aviso</th><th>Situação</th><th>Horário</th></tr></thead><tbody><?php if(!$recentJobs):?><tr><td class="ws-empty" colspan="4">Seus avisos aparecerão aqui depois que as regras forem ativadas.</td></tr><?php endif;?><?php $jobLabels=['pending'=>'Na fila','sending'=>'Enviando','sent'=>'Enviado','needs_review'=>'Conferir entrega','cancelled'=>'Cancelado','expired'=>'Horário encerrado'];foreach($recentJobs as $job):?><tr><td><?=$job['subject_type']==='client'?'Cliente':'Revenda'?> #<?=(int)$job['subject_id']?></td><td><?=panelE($rules[$job['rule_key']]['label']??'Aviso')?></td><td><?=panelE($jobLabels[$job['state']]??'Verificar')?></td><td><?=panelE(date('d/m/Y H:i',(int)($job['sent_at']?:$job['due_at'])))?></td></tr><?php endforeach;?></tbody></table></div></article>
</section>
<?php require __DIR__.'/includes/footer.php'; ?>
