<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_saas_billing.php';
$user=panelRequireLogin();if(!panelIsSuperAdmin($user)){http_response_code(403);exit('Acesso restrito ao responsavel pelo painel.');}$tenant=whiteLabelCurrentTenantId();if($tenant<0){http_response_code(403);exit('Painel invalido.');}$wallet=wsV17Wallet($tenant);$db=panelDb();$message='';
if($_SERVER['REQUEST_METHOD']==='POST')try{
 if(!panelCheckCsrf((string)($_POST['_csrf']??'')))throw new RuntimeException('Sessão expirada.');
 if(($_POST['action']??'')==='credit'){$db->prepare('UPDATE ws17_wallet SET use_credit=? WHERE tenant_id=?')->execute([isset($_POST['use_credit'])?1:0,$tenant]);$message='Preferência salva para a próxima fatura nova.';}
 elseif(($_POST['action']??'')==='withdraw'){
  $pix=trim((string)($_POST['pix']??''));if($pix===''||strlen($pix)>180)throw new RuntimeException('Informe a chave Pix (até 180 caracteres).');
  $db->beginTransaction();
  // A primeira escrita obtém a trava antes da leitura do saldo.
  $db->prepare('UPDATE ws17_wallet SET use_credit=use_credit WHERE tenant_id=?')->execute([$tenant]);
  $w=wsV17Wallet($tenant);$amount=(int)$w['balance'];if($amount<=0)throw new RuntimeException('Não há saldo disponível para saque.');
  $db->prepare('UPDATE ws17_wallet SET balance=0 WHERE tenant_id=?')->execute([$tenant]);
  $db->prepare('INSERT INTO ws17_withdrawals(tenant_id,amount,pix,created_at) VALUES(?,?,?,?)')->execute([$tenant,$amount,$pix,time()]);$id=(int)$db->lastInsertId();
  $db->prepare("INSERT INTO ws17_ledger(tenant_id,amount,kind,reference,created_at) VALUES(?,?,'withdrawal',?,?)")->execute([$tenant,-$amount,'withdrawal:'.$id,time()]);$db->commit();$message='Saque solicitado. O saldo foi reservado e aguarda pagamento pela administração.';
 }
 $_SESSION['ws17_message']=$message;header('Location: /indicacoes-painel.php');exit;
}catch(Throwable $ex){if($db->inTransaction())$db->rollBack();$message=$ex->getMessage();}
$message=$message?:($_SESSION['ws17_message']??'');unset($_SESSION['ws17_message']);$wallet=wsV17Wallet($tenant);
$pageTitle='Indique e ganhe';$activeMenu='saas_referrals';require __DIR__.'/includes/header.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
?>
<?php
$link='https://webstream.com.br/cadastro?ref='.$wallet['code'];
$share='Conheça a WebStream! Organize clientes, revendas e cobranças em um só painel. Crie seu painel e experimente pelo meu convite:';
$reward=(int)$db->query('SELECT reward_cents FROM ws17_config WHERE id=1')->fetchColumn();
$q=$db->prepare('SELECT COUNT(*) total,COUNT(order_id) paid FROM ws17_referrals WHERE referrer=?');$q->execute([$tenant]);$stats=$q->fetch(PDO::FETCH_ASSOC);
?>
<style><?php readfile(__DIR__.'/assets/css/ws-referrals-v21.css'); ?></style>
<section class="ws21-ref">
<?php if($message):?><p class="ws21-feedback" role="status"><?=$e($message)?></p><?php endif;?>
<div class="ws21-invite"><div><span class="ws21-eyebrow">PROGRAMA DE INDICAÇÃO</span><h1>Uma boa indicação.<br>Mais possibilidades para você.</h1><p>Compartilhe a WebStream com quem precisa organizar a operação. Seu convite vira recompensa após o primeiro pagamento confirmado do novo painel.</p><a href="#ws21-share" class="ws21-button">Compartilhar meu convite ↗</a></div><div class="ws21-reward"><span>RECOMPENSA ATUAL POR INDICAÇÃO</span><strong>R$ <?=number_format($reward/100,2,',','.')?></strong><p>O valor é registrado no cadastro do indicado e liberado após o primeiro pagamento confirmado.</p></div></div>
<div class="ws21-stats"><article><span>Seu saldo disponível</span><strong>R$ <?=number_format($wallet['balance']/100,2,',','.')?></strong><small>Use na assinatura ou solicite um saque</small></article><article><span>Painéis indicados</span><strong><?=(int)$stats['total']?></strong><small>Cadastros realizados com seu convite</small></article><article><span>Indicações confirmadas</span><strong><?=(int)$stats['paid']?></strong><small>Primeiro pagamento confirmado</small></article></div>
<div class="ws21-columns"><article class="ws21-card" id="ws21-share"><span class="ws21-eyebrow">01 · CONVIDE</span><h2>Seu link, pronto para compartilhar.</h2><label for="ws21-link">Link exclusivo de indicação</label><div class="ws21-copy"><input id="ws21-link" readonly value="<?=$e($link)?>"><button type="button" id="ws21-copy">Copiar link</button></div><p id="ws21-copy-status" role="status" aria-live="polite"></p><label for="ws21-text">Mensagem do convite</label><textarea id="ws21-text" rows="3" maxlength="1000"><?=$e($share)?></textarea><p class="ws21-muted">Seu link será incluído automaticamente. Você pode editar a mensagem antes de compartilhar.</p><div class="ws21-actions"><a id="ws21-wa" class="ws21-button ws21-wa" target="_blank" rel="noopener noreferrer" href="<?=$e('https://wa.me/?text='.rawurlencode($share.' '.$link))?>">Compartilhar no WhatsApp ↗</a><a id="ws21-tg" class="ws21-button ws21-tg" target="_blank" rel="noopener noreferrer" href="<?=$e('https://t.me/share/url?url='.rawurlencode($link).'&text='.rawurlencode($share))?>">Compartilhar no Telegram ↗</a></div></article>
<article class="ws21-card"><span class="ws21-eyebrow">02 · APROVEITE</span><h2>Escolha como usar seu saldo.</h2><form method="post"><input type="hidden" name="_csrf" value="<?=$e(panelCsrfToken())?>"><input type="hidden" name="action" value="credit"><label class="ws21-check"><input type="checkbox" name="use_credit" value="1" <?=$wallet['use_credit']?'checked':''?>> Usar meu saldo na próxima fatura</label><p class="ws21-muted">Vale para faturas novas. O Pix mantém o mínimo de R$ 1,00; o restante permanece na carteira. Faturas já emitidas mantêm seus valores.</p><button class="ws21-button">Salvar preferência</button></form><hr><h3>Solicitar saque</h3><p class="ws21-muted">O saldo disponível será reservado até a análise e o pagamento pela administração.</p><form method="post"><input type="hidden" name="_csrf" value="<?=$e(panelCsrfToken())?>"><input type="hidden" name="action" value="withdraw"><label for="ws21-pix">Chave Pix</label><input id="ws21-pix" name="pix" maxlength="180" required placeholder="Informe a chave para receber"><button class="ws21-button" <?=$wallet['balance']<=0?'disabled':''?>>Solicitar saque do saldo</button></form></article></div>
<article class="ws21-card"><h2>Extrato da carteira</h2><div class="ws21-table"><table><thead><tr><th>Data</th><th>Movimentação</th><th>Valor</th></tr></thead><tbody><?php $q=$db->prepare('SELECT * FROM ws17_ledger WHERE tenant_id=? ORDER BY id DESC LIMIT 100');$q->execute([$tenant]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);if(!$rows):?><tr><td colspan="3" class="ws21-empty">Seu extrato aparecerá aqui quando houver uma movimentação.</td></tr><?php endif;foreach($rows as $r):?><tr><td><?=$e(date('d/m/Y H:i',$r['created_at']))?></td><td><?=$e(['reward'=>'Indicação confirmada','invoice'=>'Desconto na fatura','withdrawal'=>'Saque reservado','refund'=>'Saque devolvido'][$r['kind']]??$r['kind'])?></td><td>R$ <?=number_format($r['amount']/100,2,',','.')?></td></tr><?php endforeach;?></tbody></table></div></article>
<article class="ws21-card"><h2>Meus saques</h2><?php $q=$db->prepare('SELECT * FROM ws17_withdrawals WHERE tenant_id=? ORDER BY id DESC LIMIT 50');$q->execute([$tenant]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);if(!$rows):?><p class="ws21-empty">Você ainda não solicitou saques.</p><?php endif;foreach($rows as $r):?><p class="ws21-withdraw">R$ <?=number_format($r['amount']/100,2,',','.')?> · <?=$e(['pending'=>'Aguardando pagamento','paid'=>'Pago','rejected'=>'Recusado'][$r['status']]??$r['status'])?> · <?=$e($r['receipt'])?></p><?php endforeach;?></article></section>
<script>
(()=>{const link=document.getElementById('ws21-link'),text=document.getElementById('ws21-text');
text.addEventListener('input',()=>{document.getElementById('ws21-wa').href='https://wa.me/?text='+encodeURIComponent(text.value+' '+link.value);document.getElementById('ws21-tg').href='https://t.me/share/url?url='+encodeURIComponent(link.value)+'&text='+encodeURIComponent(text.value);});
document.getElementById('ws21-copy').addEventListener('click',async()=>{let ok=false;try{await navigator.clipboard.writeText(link.value);ok=true;}catch(e){link.focus();link.select();try{ok=document.execCommand('copy');}catch(e){}}document.getElementById('ws21-copy-status').textContent=ok?'Link copiado. Pronto para compartilhar!':'Selecione e copie o link acima.';});})();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
