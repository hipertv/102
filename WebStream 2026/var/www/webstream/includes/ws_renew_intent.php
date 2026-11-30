<?php
declare(strict_types=1);

require_once __DIR__.'/ws_renew_xui.php';
require_once __DIR__.'/finance.php';
require_once __DIR__.'/ws_renew_r7.php';

function wsRenewSchema(PDO $db): void
{
    wsR7Schema($db);
    $db->exec('CREATE TABLE IF NOT EXISTS ws_renew_intents (
        token TEXT PRIMARY KEY, client INTEGER NOT NULL, plan INTEGER NOT NULL, action TEXT NOT NULL,
        remote TEXT NOT NULL, expiry INTEGER NOT NULL, done INTEGER NOT NULL DEFAULT 0)');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS ws_renew_open ON ws_renew_intents(client) WHERE done=0');
    $db->exec('CREATE TABLE IF NOT EXISTS ws_renew_targets (
        token TEXT PRIMARY KEY REFERENCES ws_renew_intents(token), target TEXT NOT NULL)');
}

function wsRenewQuery(PDO $db, string $sql, array $params): PDOStatement
{
    $q = $db->prepare($sql);
    $q->execute($params);
    return $q;
}

function wsRenewLookup(PDO $db, int $client, string $token = ''): ?array
{
    $q = wsRenewQuery($db,'SELECT i.*, t.target FROM ws_renew_intents i LEFT JOIN ws_renew_targets t ON t.token=i.token
        WHERE i.client=? AND (i.done=0 OR i.token=?) ORDER BY (i.token=?) DESC LIMIT 1',[$client,$token,$token]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function wsRenewVersion(array $client): string
{
    $state = [];
    foreach (['id','tenant_id','server_id','remote_line_id','username','plan_id','is_test','expires_at','connections','price','reseller_id'] as $k) {
        $state[] = (string)$client[$k];
    }
    return hash('sha256',json_encode($state,JSON_THROW_ON_ERROR));
}

function wsRenewOrderCheck(PDO $db, array $client, string $order): void
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE name='ws_orders' AND type='table'")->fetchColumn()) return;
    $other = wsRenewQuery($db,"SELECT 1 FROM ws_orders WHERE tenant_id=? AND subject_type='client'
        AND subject_id=? AND state='paid' AND fulfillment_state IN ('pending','processing','needs_review')
        AND id<>? AND (cycle=? OR fulfillment_json NOT IN ('','{}','[]')) LIMIT 1",
        [$client['tenant_id'],$client['id'],$order,$client['expires_at']])->fetchColumn();
    if ($other) throw new RuntimeException('Existe um pagamento recebido aguardando entrega ou conferência para este cliente.');
}

function wsRenewCheckLocal(PDO $db, array $client, string $version, ?string $provenId = null): void
{
    $fresh = panelGetClient((int)$client['id']);
    if (!$fresh || !hash_equals(wsRenewVersion($fresh),$version)
        || !hash_equals(panelDecryptSecret($fresh['password_enc']),panelDecryptSecret($client['password_enc']))) {
        throw new RuntimeException('O cadastro ou ciclo mudou. Atualize a página e confira o histórico.');
    }
    $other = wsRenewQuery($db,'SELECT id FROM clients WHERE server_id=? AND id<>?
        AND (remote_line_id=? OR username=?) LIMIT 1',
        [$client['server_id'],$client['id'],$provenId ?? $client['remote_line_id'],$client['username']])->fetchColumn();
    if ($other) throw new RuntimeException('Mais de um cadastro local aponta para esta identidade XUI.');
}

function wsRenewAssertCredential(array $client, array $line): void
{
    if ($line['password'] === '' || !hash_equals(panelDecryptSecret($client['password_enc']),$line['password'])) {
        throw new RuntimeException('Credencial da linha divergente. Confira a titularidade.');
    }
}

function wsRenewOwner(array $row): string
{
    $owner = $row['member_id'] ?? null;
    if ((!is_string($owner) && !is_int($owner)) || !ctype_digit((string)$owner) || (int)$owner < 1) {
        throw new RuntimeException('Proprietário da linha sem confirmação.');
    }
    return (string)$owner;
}

function wsRenewAssertOwner(PDO $db, array $client, array $server, array $line, ?string $priorOwnerHash = null): void
{
    $actual = wsRenewOwner($line['row']);
    $history = [$client['remote_json'] ?? ''];
    if (!empty($client['generated_test_id'])) {
        $history[] = wsRenewQuery($db, 'SELECT response_json FROM generated_tests
            WHERE id=? AND tenant_id=? AND server_id=? AND remote_line_id=? AND username=?',
            [$client['generated_test_id'],$client['tenant_id'],$server['id'],$client['remote_line_id'],$client['username']])->fetchColumn();
    }
    $confirmed = false;
    foreach ($history as $raw) {
        $record = json_decode((string)$raw,true);
        if (!is_array($record) || !$record) continue;
        // Old receipts may contain only a numeric ID and no owner.
        $data = $record['data'] ?? $record;
        if (!is_array($data)) continue;
        $expected = ['id'=>(string)$client['remote_line_id'],'line_id'=>(string)$client['remote_line_id'],
            'username'=>$client['username'],'user'=>$client['username']];
        $row = wsRenewItem($record, $expected, true);
        if (!isset($row['member_id']) || !isset($row['username']) && !isset($row['user'])) continue;
        if (wsRenewOwner($row) !== $actual) throw new RuntimeException('O proprietário difere do histórico local.');
        $confirmed = true;
    }
    if ($priorOwnerHash !== null && hash_equals($priorOwnerHash, hash('sha256',$actual))) $confirmed = true;
    if (!$confirmed) {
        $account = wsRenewItem(wsRenewRead($server,'user_info',[]), ['id'=>$actual]);
        if ((string)($account['id'] ?? '') !== $actual) {
            throw new RuntimeException('Sem histórico de proprietário compatível com a linha e a conta da API.');
        }
    }
}

function wsRenewCache(array $line): string
{
    $keep=['id','line_id','username','user','member_id','is_trial','trial','exp_date','package_id','max_connections',
        'bouquet','allowed_outputs','enabled','admin_enabled','disabled'];
    return json_encode(['data'=>array_intersect_key($line['row'],array_flip($keep))],JSON_THROW_ON_ERROR);
}

function wsRenewTarget(array $client, array $server, array $plan, array $line, array $actor, float $price,
    string $order): array
{
    $package = (string)$plan['remote_package_id'];
    $trial = (int)$plan['is_test'];
    if (!ctype_digit($package) || (int)$package < 1 || (int)$plan['connections'] < 1
        || !in_array($trial,[0,1],true)) throw new RuntimeException('Destino do plano inválido.');
    return [
        'tenant'=>(int)$client['tenant_id'], 'server'=>(int)$server['id'],
        'endpoint'=>hash('sha256',xuioneServerEndpoint($server)), 'username'=>$client['username'],
        'version'=>wsRenewVersion($client), 'package'=>$package, 'trial'=>$trial,
        'connections'=>(int)$plan['connections'], 'price'=>$price, 'actor'=>[
            'account_type'=>$actor['account_type'] ?? '', 'account_id'=>(int)($actor['account_id'] ?? 0)],
        'order'=>$order, 'bouquets'=>wsRenewBouquets($server,$line,$package,$trial),
        'outputs'=>wsRenewAccessIds($line['row'], 'allowed_outputs'),
        'preserve'=>wsRenewPreserved($line['row']),
    ];
}

function wsRenewFinish(PDO $db, array $client, array $server, array $intent, array $actor): void
{
    if ((string)$client['remote_line_id'] !== $intent['remote']) {
        throw new RuntimeException('O ID da pendência diverge do cadastro. Confira o histórico do XUI.');
    }
    $target = $intent['target'] === null ? null : json_decode($intent['target'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($target) || isset($target['journal_version'])) {
        throw new RuntimeException('Pendência antiga sem registro anterior à edição. Consulte a auditoria do XUI. A operação continua aberta.');
    }
    if ($target['tenant'] !== (int)$client['tenant_id'] || $target['server'] !== (int)$server['id']
        || $target['endpoint'] !== hash('sha256',xuioneServerEndpoint($server)) || $target['username'] !== $client['username']) {
        throw new RuntimeException('O vínculo da pendência mudou de identidade ou de servidor.');
    }
    if (wsR7Managed($db,$server)) wsR7Transport($server);
    if (isset($target['r7']['transport']) && !hash_equals($target['r7']['transport'],wsR71Binding($server))) {
        throw new RuntimeException('Transporte da intenção mudou. Concilie antes de finalizar.');
    }
    $line = wsRenewReadLine($server,$intent['remote'],$client['username']);
    wsRenewAssertCredential($client, $line);
    wsRenewAssertOwner($db, $client, $server, $line, $target['preserve']['member_id'] ?? null);
    if ($line['disabled']===null) throw new RuntimeException('Estado de acesso sem confirmação.');
    if (wsR7Managed($db,$server)) wsR7AccessProof($line,$target);
    $failed = wsRenewDifferences($server,$line,$intent,$target);
    if ($failed) throw new RuntimeException('Renovação pendente no XUI. Confira '.implode(', ',$failed).'. Use Sincronizar após a conferência.');
    wsR7CanFinish($db,$server,$intent,$target);
    $now = date('Y-m-d H:i:s');
    $expires = date('Y-m-d H:i:s',(int)$intent['expiry']);
    if ($intent['action']==='renew' && !$target['trial']) panelEnsureFinanceSchema();
    $db->beginTransaction();
    try {
        $claim = wsRenewQuery($db,'UPDATE ws_renew_intents SET done=1 WHERE token=? AND client=? AND done=0',
            [$intent['token'],$client['id']]);
        if (!$claim->rowCount()) {
            $db->rollBack();
            $state = wsRenewQuery($db,'SELECT done FROM ws_renew_intents WHERE token=? AND client=?',
                [$intent['token'],$client['id']])->fetchColumn();
            if ((string)$state !== '1') throw new RuntimeException('A operação mudou de estado. Confira a intenção.');
            return;
        }
        wsRenewCheckLocal($db,$client,$target['version']);
        wsRenewOrderCheck($db,$client,$target['order']);
        $status = $line['disabled'] === null ? $client['status'] : ($line['disabled'] ? 'blocked' : 'active');
        wsRenewQuery($db,"UPDATE clients SET plan_id=?, is_test=?, price=?, connections=?, expires_at=?,
            status=?, remote_json=?, last_sync_at=?, updated_at=?, last_error='' WHERE id=?",
            [$intent['plan'],$target['trial'],$target['price'],$target['connections'],$expires,$status,
            wsRenewCache($line),$now,$now,$client['id']]);
        if ($intent['action']==='renew' && !$target['trial']) {
            if (wsRenewQuery($db,'SELECT 1 FROM client_renewal_log WHERE client_id=? AND server_id=?
                AND new_expires_at=? LIMIT 1',[$client['id'],$server['id'],$expires])->fetchColumn()) {
                throw new RuntimeException('Já existe lançamento para este vencimento. Revisão financeira necessária.');
            }
            panelFinanceLogClientRenewal($client,['id'=>$intent['plan'],'price'=>$target['price']],(int)$intent['expiry'],$target['actor']);
        }
        if ($target['order'] !== '') {
            $receipt=json_encode(['remote_line_id'=>$intent['remote'],'expires_at'=>(int)$intent['expiry'],
                'plan_id'=>(int)$intent['plan'],'token'=>$intent['token']],JSON_THROW_ON_ERROR);
            $q = wsRenewQuery($db,"UPDATE ws_orders SET fulfillment_state='complete',fulfilled_at=?
                WHERE id=? AND tenant_id=? AND subject_type='client' AND subject_id=? AND plan_id=?
                AND state='paid' AND fulfillment_state IN ('processing','needs_review')
                AND actor_type=? AND actor_id=? AND cycle=? AND amount_cents=? AND fulfillment_json=?",
                [time(),$target['order'],$client['tenant_id'],$client['id'],$intent['plan'],$target['actor']['account_type'],
                    $target['actor']['account_id'],$client['expires_at'],(int)round($target['price']*100),$receipt]);
            if (!$q->rowCount()) throw new RuntimeException('Pedido de pagamento mudou de estado. Confira a entrega.');
            require_once __DIR__.'/ws_core.php';
            $owner = ['tenant_id'=>$client['tenant_id'],'actor_type'=>$target['actor']['account_type'],
                'actor_id'=>$target['actor']['account_id']];
            if (!empty(wsRules($owner)['client_paid']['enabled'])) {
                wsRenewQuery($db,"INSERT OR IGNORE INTO ws_jobs(tenant_id,actor_type,actor_id,subject_type,subject_id,rule_key,cycle,due_at)
                    VALUES(?,?,?,'client',?,'client_paid',?,?)",[$owner['tenant_id'],$owner['actor_type'],$owner['actor_id'],
                    $client['id'],'payment:'.$target['order'],time()]);
            }
        }
        wsRenewQuery($db,"UPDATE ws_r7_servers SET state='active',awaiting_token=''
            WHERE tenant=? AND server=? AND state='awaiting_credit' AND awaiting_token=?",
            [...wsR7Scope($server),$intent['token']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function wsRenewRun(array $client, array $server, array $plan, string $action, string $token, string $version,
    array $actor, float $price, string $order = ''): void
{
    if (!preg_match('/^[0-9a-f]{32}$/D',$token)) throw new RuntimeException('Atualize a página antes de renovar.');
    if ((int)$client['tenant_id'] !== (int)$server['tenant_id'] || (int)$client['tenant_id'] !== (int)$plan['tenant_id']
        || (int)$client['server_id'] !== (int)$server['id'] || (int)$plan['server_id'] !== (int)$server['id']
        || $server['status'] !== 'active' || $plan['status'] !== 'active'
        || !in_array($action,['renew','change_plan','payment'],true)
        || ((int)$plan['is_test'] && (!(int)$client['is_test'] || $action !== 'renew'))) {
        throw new RuntimeException('Cliente, plano ou servidor incompatíveis com a operação.');
    }
    $db = panelDb();
    wsRenewSchema($db);
    $lock = wsR7Lock($server);
    $previous = wsRenewLookup($db,(int)$client['id'],$token);
    if ($previous) {
        if ($previous['token'] !== $token || (int)$previous['plan'] !== (int)$plan['id'] || $previous['action'] !== $action) {
            throw new RuntimeException('Já existe operação pendente. Use Sincronizar neste cliente.');
        }
        if ((int)$previous['done'] === 1) return;
        if ((int)$previous['done'] !== 0) throw new RuntimeException('Operação recusada. Confira o histórico antes de iniciar outra.');
        wsRenewFinish($db,$client,$server,$previous,$actor);
        return;
    }
    $kind = (int)$client['is_test'] === 1 && !(int)$plan['is_test'] ? 'convert' : ((int)$plan['is_test'] ? 'trial' : 'paid');
    $managed = wsR7Managed($db,$server) || $kind==='convert';
    if ($managed) wsR7Active($db,$server);
    wsR7Transport($server);
    wsRenewCheckLocal($db,$client,$version);
    wsRenewOrderCheck($db,$client,$order);
    $line = wsRenewReadLine($server,(string)$client['remote_line_id'],$client['username']);
    wsRenewAssertCredential($client, $line);
    wsRenewAssertOwner($db, $client, $server, $line);
    $source = panelGetPlan((int)$client['plan_id']);
    $base = wsRenewEpoch($server,$line['exp_date']);
    if ($base<=0 || $line['is_trial'] !== (int)$client['is_test'] || $line['max_connections'] < 1
        || $line['max_connections'] !== (int)$client['connections']
        || !$source || (int)$source['is_test'] !== (int)$client['is_test'] || (int)$source['tenant_id'] !== (int)$client['tenant_id']
        || (int)$source['server_id'] !== (int)$server['id'] || $line['package_id'] === ''
        || $line['package_id'] !== (string)$source['remote_package_id']) {
        throw new RuntimeException('Vencimento, tipo, conexões ou pacote de origem sem confirmação no XUI.');
    }
    if ($line['disabled']===null || empty($line['row']['member_id'])) throw new RuntimeException('Estado ou titular da linha incompleto.');
    if ($managed) wsR7AccessProof($line);
    $target = wsRenewTarget($client,$server,$plan,$line,$actor,$price,$order);
    $fromNow = $action === 'change_plan' || ($line['is_trial'] && !$target['trial']);
    $expiry = wsRenewExpiry($server,$plan,$fromNow ? 0 : $base,panelSettingBool('clients.expiry_at_2359',true));
    if (!wsRenewDifferences($server,$line,['expiry'=>$expiry],$target)) {
        throw new RuntimeException('O XUI já apresenta o destino solicitado. Confira o histórico e sincronize o cadastro.');
    }
    $target['wire'] = wsRenewWire($server, $expiry);
    $target['r7'] = ['managed'=>$managed, 'kind'=>$kind, 'transport'=>wsR71Binding($server)];
    $contract = $managed ? wsR7Contract($db,$server,$kind,$line,$target) : ['controls'=>['is_trial'=>(string)$target['trial']], 'cost'=>null];
    $target['r7']['cost'] = $contract['cost'];
    $fields = wsRenewFields($server,['remote'=>$line['id'],'expiry'=>$expiry],$target,
        $client['username'],panelDecryptSecret($client['password_enc']),$contract['controls']);
    $json = json_encode($target,JSON_THROW_ON_ERROR);
    $db->beginTransaction();
    try {
        wsRenewQuery($db,'INSERT INTO ws_renew_intents(token,client,plan,action,remote,expiry) VALUES(?,?,?,?,?,?)',
            [$token,$client['id'],$plan['id'],$action,$line['id'],$expiry]);
        wsRenewCheckLocal($db,$client,$version);
        wsRenewOrderCheck($db,$client,$order);
        if ($order !== '') {
            $receipt = json_encode(['remote_line_id'=>$line['id'],'expires_at'=>$expiry,'plan_id'=>$plan['id'],'token'=>$token],JSON_THROW_ON_ERROR);
            $paid = wsRenewQuery($db,"UPDATE ws_orders SET fulfillment_json=? WHERE id=? AND tenant_id=? AND
                subject_type='client' AND subject_id=? AND plan_id=? AND actor_type=? AND actor_id=?
                AND cycle=? AND amount_cents=? AND state='paid' AND fulfillment_state='processing'
                AND fulfillment_json IN ('','{}','[]')",
                [$receipt,$order,$client['tenant_id'],$client['id'],$plan['id'],$actor['account_type'],$actor['account_id'],
                $client['expires_at'],(int)round($price*100)]);
            if (!$paid->rowCount()) throw new RuntimeException('Pedido incompatível com o cliente, ciclo ou valor, ou com comprovante de entrega anterior.');
        }
        wsRenewQuery($db,'INSERT INTO ws_renew_targets VALUES(?,?)',[$token,$json]);
        wsR7Reserve($db,$server,$token,'new',$managed);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($e instanceof PDOException && $e->getCode()==='23000') {
            throw new RuntimeException('Operação concorrente registrada. Use Sincronizar.');
        }
        throw $e;
    }
    $intent = wsRenewLookup($db,(int)$client['id'],$token);
    try {
        wsRenewPostFields($server,$fields);
        $after = wsRenewReadLine($server,$intent['remote'],$client['username']);
        wsRenewAssertCredential($client,$after);
        if ($managed) wsR7AccessProof($after,$target);
        wsRenewAssertOwner($db,$client,$server,$after,$target['preserve']['member_id']);
        if (wsRenewDifferences($server,$after,$intent,$target)) {
            throw new RuntimeException('Destino parcial.');
        }
        wsR7Ack($db,$server,$token,'new',$managed);
    } catch (Throwable $e) {
        wsR7Hold($db,$server);
        throw new RuntimeException('Edição sem comprovação completa. Servidor isolado. Consulte a intenção sem reenviar.');
    }
    wsRenewFinish($db,$client,$server,$intent,$actor);
}

function wsRenewCheckLegacyPayment(PDO $db, array $client): void
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE name='ws_orders' AND type='table'")->fetchColumn()) return;
    $pending = wsRenewQuery($db, "SELECT 1 FROM ws_orders WHERE tenant_id=? AND subject_type='client' AND subject_id=?
        AND state='paid' AND fulfillment_state IN ('processing','needs_review') AND fulfillment_json NOT IN ('','{}','[]') LIMIT 1",
        [$client['tenant_id'],$client['id']])->fetchColumn();
    if ($pending) throw new RuntimeException('Entrega antiga sem intenção verificável. Confira a auditoria antes de dar baixa.');
}

function wsRenewSync(array $client, array $server, array $actor, bool $finish = true): void
{
    if ((int)$client['server_id'] !== (int)$server['id'] || (int)$client['tenant_id'] !== (int)$server['tenant_id']) {
        throw new RuntimeException('Escopo do servidor divergente.');
    }
    $db = panelDb();
    wsRenewSchema($db);
    $lock = wsR7Lock($server);
    $intent = wsRenewLookup($db,(int)$client['id']);
    if ($intent) {
        if (!$finish) throw new RuntimeException('Use Sincronizar neste cliente para conferir a renovação.');
        wsRenewFinish($db,$client,$server,$intent,$actor);
        return;
    }
    if ($finish) wsRenewCheckLegacyPayment($db,$client);
    wsRenewOrderCheck($db,$client,'');
    $id = (string)$client['remote_line_id'];
    $user = (string)$client['username'];
    try {
        $line = wsRenewReadLine($server,$id,$user);
    } catch (RuntimeException $original) {
        try {
            $found = wsRenewLocate($server,$user);
            $line = wsRenewReadLine($server,$found,$user);
        } catch (RuntimeException $lookup) {
            throw new RuntimeException($original->getMessage().' '.$lookup->getMessage());
        }
        if ($line['id'] !== $id && ($line['password'] === '' || !hash_equals(panelDecryptSecret($client['password_enc']),$line['password']))) {
            throw new RuntimeException('Novo ID sem confirmação da credencial original. Confira a titularidade.');
        }
    }
    wsRenewAssertCredential($client, $line);
    wsRenewAssertOwner($db, $client, $server, $line);
    wsRenewAccessIds($line['row'], 'bouquet');
    wsRenewAccessIds($line['row'], 'allowed_outputs');
    $expires = wsRenewEpoch($server,$line['exp_date']);
    $plan = panelGetPlan((int)$client['plan_id']);
    if ($expires<=0 || $line['max_connections']<1 || !$plan || (int)$plan['server_id']!==(int)$server['id']
        || $line['is_trial'] !== (int)$client['is_test'] || $line['package_id'] !== (string)$plan['remote_package_id']) {
        throw new RuntimeException('Dados do XUI incompletos ou plano divergente. Confira o histórico do cliente.');
    }
    $db->beginTransaction();
    try {
        wsRenewCheckLocal($db,$client,wsRenewVersion($client),$line['id']);
        wsRenewOrderCheck($db,$client,'');
        if (wsRenewLookup($db,(int)$client['id'])) throw new RuntimeException('Uma renovação foi iniciada. Sincronize novamente.');
        if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='ws_recovery_attempts'")->fetchColumn()
            && wsRenewQuery($db,"SELECT 1 FROM ws_recovery_attempts WHERE tenant=? AND server=? AND username=? AND result<>'verified'",
            [$client['tenant_id'],$server['id'],$user])->fetchColumn()) throw new RuntimeException('Recuperação anterior pendente de auditoria.');
        $now = date('Y-m-d H:i:s');
        $status = $line['disabled'] === null ? $client['status'] : ($line['disabled'] ? 'blocked' : 'active');
        wsRenewQuery($db,"UPDATE clients SET remote_line_id=?, expires_at=?, connections=?, status=?, remote_json=?,
            updated_at=?,last_sync_at=?,last_error='' WHERE id=?",[$line['id'],date('Y-m-d H:i:s',$expires),
            $line['max_connections'],$status,wsRenewCache($line),$now,$now,$client['id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
