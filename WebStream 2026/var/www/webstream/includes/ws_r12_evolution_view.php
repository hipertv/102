<?php
$ws12Cfg=$db->query('SELECT * FROM ws_r12_config WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$ws12E=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$ws12Url=$ws12Cfg['evolution_url']?: (defined('WS_EVOLUTION_URL')?(string)WS_EVOLUTION_URL:'http://127.0.0.1:9280');
?>
<div class="ws12-panel-pad" data-saas-evolution data-csrf="<?=$ws12E(panelCsrfToken())?>">
<h3>Conectar Evolution e WhatsApp</h3><p>Conecte o WhatsApp exclusivo do superadmin. Esta conexão é independente do WhatsApp do master e da conta recebedora.</p>
<details><summary>Configuração do servidor Evolution</summary>
<form class="ws12-form" data-saas-form><input type="hidden" name="action" value="save_evolution">
<label>URL da Evolution<input type="url" name="url" value="<?=$ws12E($ws12Url)?>" required></label>
<label>Chave de API<input type="password" name="api_key" autocomplete="new-password" placeholder="Em branco mantém a chave atual"></label>
<small>O servidor Evolution é compartilhado pelas instâncias do sistema. A chave é armazenada criptografada.</small><button type="submit" class="btn renew">Salvar configuração</button></form></details>
<div class="ws12-actions"><button class="btn renew" type="button" data-saas-connect>Conectar por QR Code</button><button class="btn block" type="button" data-saas-disconnect>Desconectar</button><span class="ws-connection-badge" data-saas-state data-state="unknown">Verificando conexão…</span></div>
<img data-saas-qr hidden alt="QR Code da Evolution para conectar WhatsApp" width="260" height="260">
<p data-saas-feedback role="status"></p>
<details><summary>Testar template de aluguel</summary><form class="ws12-form" data-saas-form><input type="hidden" name="action" value="test">
<label>Template salvo<select name="template_key"><?php foreach(['manual'=>'Cobrança manual','before_5'=>'5 dias antes','before_3'=>'3 dias antes','due'=>'Vencimento','after_3'=>'3 dias após','suspended'=>'Suspensão','trial_60'=>'Teste: 1 hora antes','trial_end'=>'Teste encerrado','paid'=>'Pagamento confirmado'] as $k=>$v):?><option value="<?=$ws12E($k)?>"><?=$ws12E($v)?></option><?php endforeach;?></select></label>
<label>WhatsApp de teste (DDI e DDD)<input name="phone" type="tel" required maxlength="22"></label>
<label><input type="checkbox" name="confirm" value="1" required> Este número é meu ou autorizado para receber o teste.</label>
<button type="submit" class="btn renew">Enviar teste sem gerar cobrança</button></form></details>
<p>Variáveis dos templates: <code>{name}</code>, <code>{plan}</code>, <code>{price}</code>, <code>{expires_at}</code>, <code>{pay_url}</code>, <code>{panel_url}</code>.</p>
</div>
