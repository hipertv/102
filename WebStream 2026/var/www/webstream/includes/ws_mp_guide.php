<?php if(!defined('PANEL_DB_FILE')){http_response_code(404);exit;} ?>
<div class="ws-mp-guide">
<h4>Conecte sua conta em 3 passos</h4>
<ol><li><strong>Access Token privado:</strong> em Mercado Pago Developers → Suas integrações → sua aplicação → Credenciais de produção. Copie o <b>Access Token</b>. Para receber de clientes, use produção; para simular, use as credenciais e contas de teste do mesmo ambiente.</li>
<li><strong>Webhook:</strong> na mesma aplicação, abra Webhooks, escolha o ambiente correspondente e marque <b>Pagamentos</b>. URL de notificações:<br><code>https://webstream.com.br/webhook/webstream-payments.php</code></li>
<li>Salve a configuração no Mercado Pago e copie a <b>Assinatura secreta</b> exibida em Webhooks para o segundo campo abaixo. Depois teste os dados e salve aqui.</li></ol>
<p>Esta integração gera Pix no servidor. <strong>Não solicita Public Key, Client ID ou Client Secret.</strong> A assinatura secreta do webhook é diferente do Client Secret. Nunca envie essas credenciais aos seus clientes.</p>
<p>Campos vazios preservam os dados já salvos. O teste consulta o token preenchido, ou o salvo quando estiver vazio. Para concluir a validação, acompanhe uma cobrança paga e sua confirmação no histórico; a simulação de webhook sem uma cobrança cadastrada não libera pagamentos.</p>
<a href="https://www.mercadopago.com.br/developers/pt/docs/checkout-api-payments/additional-content/your-integrations/credentials?scope=prod" target="_blank" rel="noopener noreferrer">Onde encontrar as credenciais ↗</a> · <a href="https://www.mercadopago.com.br/developers/pt/docs/checkout-api-payments/additional-content/your-integrations/notifications/webhooks" target="_blank" rel="noopener noreferrer">Configurar Webhooks ↗</a>
</div>
