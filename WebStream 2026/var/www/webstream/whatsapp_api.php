<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_automation.php';
require_once __DIR__.'/includes/ws_mp_config.php';
panelStartSession(); $user=panelRequireLogin(true); $actor=wsActor($user);
try {
    if ($_SERVER['REQUEST_METHOD']==='GET') {
        if (($_GET['action']??'')==='status') wsJson(['ok'=>true]+wsStatus($actor));
        wsJson(['ok'=>false,'error'=>'Ação inválida.'],400);
    }
    if ($_SERVER['REQUEST_METHOD']!=='POST') wsJson(['ok'=>false,'error'=>'Método inválido.'],405);
    if (!panelCheckCsrf((string)($_POST['_csrf']??''))) wsJson(['ok'=>false,'error'=>'Sessão expirada. Atualize a página.'],419);
    $action=(string)($_POST['action']??'');
    if ($action==='connect') wsJson(['ok'=>true]+wsConnect($actor));
    if ($action==='disconnect') {
        $account=wsAccount($actor);
        if ($account && $account['state']!=='unconfigured') wsEvolution('DELETE','/instance/logout/'.rawurlencode($account['instance_name']),null,$account);
        wsDb()->prepare("UPDATE ws_accounts SET state='close',checked_at=0 WHERE ".wsWhere())->execute(wsParams($actor));
        wsJson(['ok'=>true,'state'=>'close']);
    }
    if ($action==='save_automation') {
        wsAccount($actor,true);
        $provider=(string)($_POST['provider']??'');
        if (!in_array($provider,['','mercadopago','infinitepay','pix_manual'],true)) throw new InvalidArgumentException('Gateway inválido.');
        $plan=(int)($_POST['conversion_plan_id']??0);
        if ($plan>0) { $p=panelGetPlan($plan); if (!$p || (int)$p['is_test']) throw new InvalidArgumentException('Selecione um plano pago.'); }
        $mapping=[];
        foreach ((array)($_POST['conversion_plans']??[]) as $serverId=>$planId) {
            $serverId=(int)$serverId;$planId=(int)$planId;if($planId===0)continue;
            $p=panelGetPlan($planId);
            if(!$p || (int)$p['is_test'] || (int)$p['server_id']!==$serverId)throw new InvalidArgumentException('Plano de conversão incompatível com o servidor.');
            $mapping[(string)$serverId]=$planId;
        }
        $settings=['provider'=>$provider,'conversion_plan_id'=>$plan,'conversion_plans'=>$mapping];
        require_once __DIR__.'/includes/ws_r12.php';wsR12Schema();
        wsDb()->beginTransaction();
        try {
        $s=wsDb()->prepare('UPDATE ws_accounts SET notifications_enabled=:enabled,settings_json=:settings WHERE '.wsWhere());
        $s->execute(wsParams($actor)+[':enabled'=>isset($_POST['enabled'])?1:0,':settings'=>json_encode($settings)]);
            $s=wsDb()->prepare('INSERT INTO ws_rules(tenant_id,actor_type,actor_id,rule_key,enabled,template) VALUES(:tenant,:type,:actor,:key,:enabled,:template) ON CONFLICT(tenant_id,actor_type,actor_id,rule_key) DO UPDATE SET enabled=excluded.enabled,template=excluded.template');
            foreach (wsRuleDefaults() as $key=>$rule) {
                $template=trim((string)($_POST['templates'][$key]??$rule['template']));
                if ($template==='' || strlen($template)>8000) throw new InvalidArgumentException('Cada mensagem deve ter entre 1 e 8000 caracteres.');
                $s->execute(wsParams($actor)+[':key'=>$key,':enabled'=>isset($_POST['rules'][$key])?1:0,':template'=>$template]);
                $clock=trim((string)($_POST['send_time'][$key]??''));$minutes=null;
                if(!empty($rule['trial'])){
                    $value=(string)($_POST['trial_minutes'][$key]??(string)(-(int)$rule['offset']/60));
                    if(!ctype_digit($value)||(int)$value>10080)throw new InvalidArgumentException('Antecedência do teste: use de 0 a 10080 minutos.');
                    $minutes=-(int)$value;$clock='';
                }
                if(isset($rule['event']))$clock='';
                if($clock!==''&&!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$clock))throw new InvalidArgumentException('Horário inválido.');
                $schedule=wsDb()->prepare('INSERT INTO ws_r12_schedule(tenant_id,actor_type,actor_id,rule_key,send_time,offset_minutes) VALUES(:tenant,:type,:actor,:key,:clock,:minutes) ON CONFLICT(tenant_id,actor_type,actor_id,rule_key) DO UPDATE SET send_time=excluded.send_time,offset_minutes=excluded.offset_minutes');
                $schedule->execute(wsParams($actor)+[':key'=>$key,':clock'=>$clock,':minutes'=>$minutes]);
            }
            wsDb()->commit();
        } catch (Throwable $e) { if(wsDb()->inTransaction())wsDb()->rollBack(); throw $e; }
        wsJson(['ok'=>true,'message'=>'Regras salvas.']);
    }
    if ($action==='save_gateway') {
        $provider=(string)($_POST['provider']??'');
        $fields=match($provider) {'mercadopago'=>['access_token','webhook_secret'],'infinitepay'=>['handle','api_key'],
            'pix_manual'=>['pix_key','name','city'],default=>throw new InvalidArgumentException('Gateway inválido.')};
        $credentials=wsGateway($actor,$provider)??[];
        if($provider!=='mercadopago')foreach ($fields as $field) { $v=trim((string)($_POST[$field]??'')); if ($v!=='') $credentials[$field]=$v; }
        if($provider==='mercadopago')$credentials=wsMpCredentials($_POST,wsGateway($actor,$provider)??[]);
        $required=match($provider) {'mercadopago'=>['access_token','webhook_secret'],'infinitepay'=>['handle','api_key'],default=>['pix_key','name','city']};
        foreach($required as $field) if(empty($credentials[$field]))throw new InvalidArgumentException('Preencha todos os campos obrigatórios.');
        $s=wsDb()->prepare('INSERT INTO ws_gateways(tenant_id,actor_type,actor_id,provider,credentials_enc,enabled) VALUES(:tenant,:type,:actor,:provider,:credentials,1) ON CONFLICT(tenant_id,actor_type,actor_id,provider) DO UPDATE SET credentials_enc=excluded.credentials_enc,enabled=1');
        $s->execute(wsParams($actor)+[':provider'=>$provider,':credentials'=>panelEncryptSecret(json_encode($credentials,JSON_THROW_ON_ERROR))]);
        wsJson(['ok'=>true,'message'=>'Gateway salvo. As credenciais não são devolvidas ao navegador.']);
    }
    if ($action === 'test_gateway') {

        $provider = (string)($_POST['provider'] ?? '');
        if (!in_array($provider, ['mercadopago', 'infinitepay', 'pix_manual'], true)) throw new InvalidArgumentException('Gateway inválido.');
        $gateway = wsGateway($actor, $provider);
        if ($provider === 'mercadopago') wsJson(['ok'=>true,'message'=>wsMpTest(wsMpCredentials($_POST,$gateway??[],false))]);
        if (!$gateway) throw new InvalidArgumentException('Salve as credenciais deste gateway antes de testar.');
        if ($provider === 'mercadopago') {
            $token = (string)($gateway['access_token'] ?? '');
            if ($token === '') throw new InvalidArgumentException('Access Token não configurado.');
            try {
                $account = wsHttp('GET', 'https://api.mercadopago.com/users/me', ['Authorization: Bearer ' . $token]);
            } catch (RuntimeException $e) {
                if (in_array($e->getMessage(), ['EXTERNAL_HTTP_401', 'EXTERNAL_HTTP_403'], true))
                    throw new InvalidArgumentException('Mercado Pago recusou o token. Revise a credencial e suas permissões.');
                throw new RuntimeException('PAYMENT_GATEWAY_TEST_UNAVAILABLE');
            }
            if (empty($account['id'])) throw new RuntimeException('MERCADOPAGO_NO_ACCOUNT_ID');
            wsJson(['ok' => true, 'message' => 'Mercado Pago: token autorizado para consulta. O teste NÃO cria cobrança nem valida o webhook.']);
        }
        if ($provider === 'infinitepay') {
            if (empty($gateway['handle']) || empty($gateway['api_key'])) throw new InvalidArgumentException('InfinitePay: dados incompletos.');
            wsJson(['ok' => true, 'message' => 'InfinitePay: campos configurados. A conexão NÃO foi validada externamente; nenhuma cobrança foi criada.']);
        }
        if (empty($gateway['pix_key']) || empty($gateway['name']) || empty($gateway['city'])) throw new InvalidArgumentException('Pix manual: dados incompletos.');
        wsJson(['ok' => true, 'message' => 'Pix manual: campos configurados. Não é possível verificar recebimentos ou saldo automaticamente.']);
    }
    if ($action === 'test_whatsapp_message') {
        if (!panelIsSuperAdmin($user)) wsJson(['ok' => false, 'error' => 'Somente o administrador do painel pode enviar mensagens de teste.'], 403);
        if ((string)($_POST['confirm_own_number'] ?? '') !== '1') throw new InvalidArgumentException('Confirme que o número de teste é seu ou que tem autorização.');
        $number = wsPhone(trim((string)($_POST['test_phone'] ?? '')));
        if (wsStatus($actor, true)['state'] !== 'open') throw new InvalidArgumentException('Conecte seu WhatsApp antes de enviar uma mensagem de teste.');
        $template = trim((string)($_POST['test_message'] ?? ''));
        if ($template === '' || strlen($template) > 5000) throw new InvalidArgumentException('A mensagem deve ter entre 1 e 2500 caracteres.');
        // Test placeholders are NEVER taken from a real customer, bill or token.
        $rendered = wsRender($template, [
            'username' => '[usuário de teste]', 'password' => '[não incluída]',
            'package' => '[plano de teste]', 'customer_name' => '[destinatário do teste]',
            'pay_url' => '[nenhum link de pagamento foi criado]',
            'plan_price' => '[valor não informado]', 'expires_at' => '[vencimento de teste]',
            'pix_copy_paste' => '[nenhum Pix foi gerado]',
        ]);
        $body = "[TESTE WEBSTREAM - NÃO É UMA COBRANÇA REAL]\n\n" . $rendered;
        $db = wsDb();
        // Per-actor durable rate limit + audit without persisting the message or full phone.
        $db->exec("CREATE TABLE IF NOT EXISTS ws_manual_tests (
            id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
            actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL, created_at INTEGER NOT NULL,
            phone_last4 TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'sending'
        )");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_ws_manual_tests_actor ON ws_manual_tests(tenant_id,actor_type,actor_id,created_at)');
        $db->exec('BEGIN IMMEDIATE');
        try {
            $count = $db->prepare('SELECT COUNT(*) FROM ws_manual_tests WHERE tenant_id=:tenant AND actor_type=:type AND actor_id=:actor AND created_at>=:since');
            $count->execute(wsParams($actor) + [':since' => time()-3600]);
            if ((int)$count->fetchColumn() >= 3) {
                $db->rollBack();
                throw new InvalidArgumentException('Limite de três testes por hora atingido.');
            }
            $insert = $db->prepare("INSERT INTO ws_manual_tests(tenant_id,actor_type,actor_id,created_at,phone_last4,state) VALUES(:tenant,:type,:actor,:now,:last4,'sending')");
            $insert->execute(wsParams($actor) + [':now' => time(), ':last4' => substr($number,-4)]);
            $id = (int)$db->lastInsertId();
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        try {
            // This sends one WhatsApp text only. No order, invoice or customer is created.
            wsSend($actor, $number, $body);
            $db->prepare("UPDATE ws_manual_tests SET state='sent' WHERE id=?")->execute([$id]);
            wsJson(['ok' => true, 'message' => 'Mensagem de teste enviada. Nenhuma cobrança ou pedido foi criado.']);
        } catch (Throwable $e) {
            $db->prepare("UPDATE ws_manual_tests SET state='needs_review' WHERE id=?")->execute([$id]);
            // An ambiguous timeout could mean delivery. Never auto-retry.
            wsJson(['ok' => false, 'error' => 'Entrega não confirmada. Confira o WhatsApp do destinatário antes de tentar outro teste.'], 503);
        }
    }
    if ($action==='confirm_manual') {
        $s=wsDb()->prepare('SELECT * FROM ws_orders WHERE '.wsWhere()." AND id=:id AND provider='pix_manual' AND state='pending'");
        $s->execute(wsParams($actor)+[':id'=>(string)($_POST['order_id']??'')]); $order=$s->fetch();
        if(!$order) throw new InvalidArgumentException('Cobrança não encontrada.');
        wsMarkPaid($order); wsJson(['ok'=>true,'message'=>'Pagamento confirmado manualmente. A ativação será processada pela fila.']);
    }
    wsJson(['ok'=>false,'error'=>'Ação inválida.'],400);
} catch (InvalidArgumentException $e) { wsJson(['ok'=>false,'error'=>$e->getMessage()],422); }
catch (Throwable $e) {
    error_log('WEBSTREAM integration action failed ('.get_class($e).')');
    wsJson(['ok'=>false,'error'=>'Não foi possível concluir. Confira a conexão ou a configuração da integração.'],503);
}
