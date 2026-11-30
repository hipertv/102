<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
umask(0077);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
set_error_handler(static function(int $severity): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new RuntimeException('Falha de leitura, configuração ou arquivo.');
},E_WARNING|E_NOTICE);
try {
    [$script,$cmd,$host,$tenant,$server]=array_pad($argv,5,'');
    if (!preg_match('/^[a-z0-9.-]+$/D',$host) || !ctype_digit($tenant) || !ctype_digit($server) || (int)$server<1) {
        throw new RuntimeException('Uso: php ws-renew-r7.php COMANDO HOST TENANT SERVIDOR [argumentos]');
    }
    $_SERVER['HTTP_HOST']=$host;
    define('WS_R7_EXISTING_DATABASE',true);
    require_once dirname(__DIR__).'/includes/ws_renew_intent.php';
    require_once dirname(__DIR__).'/includes/ws_r7_lab.php';
    require_once dirname(__DIR__).'/includes/ws_r7_review.php';
    $db=panelDb(); $s=panelGetServer((int)$server);
    if (panelTenantId()!==(int)$tenant || !$s || (int)$s['tenant_id']!==(int)$tenant || $s['status']!=='active') {
        throw new RuntimeException('Host, tenant ou servidor incompatíveis.');
    }
    wsRenewSchema($db);
    $scope=wsR7Scope($s);
    $lock=wsR7Lock($s);
    $a=$argv[5] ?? ''; $b=$argv[6] ?? ''; $c=$argv[7] ?? '';
    $result=['resultado'=>'ok'];
    switch ($cmd) {
    case 'transporte-identidade':
        $endpoint=wsRenewTransportEndpoint($s);
        $result=wsR71Identity($s,$endpoint)+['scheme'=>wsR71EndpointParts($endpoint)['scheme'],
            'state'=>wsR7Policy($db,$s)['state'] ?? 'fora do piloto'];
        break;
    case 'transporte-status':
        $result=['modo'=>wsR71Transport($s)['mode']];
        break;
    case 'autorizar-http':
        if ($a!=='ACEITO_HTTP_SEM_CRIPTOGRAFIA' || (wsR7Policy($db,$s)['state'] ?? '')!=='hold'
            || wsR71EndpointParts(wsRenewTransportEndpoint($s))['scheme']!=='http' || !empty($s['use_proxy'])
            || wsRenewTransportEndpoint($s)!==xuioneServerEndpoint($s)) throw new RuntimeException('Autorização HTTP exige servidor isolado, direto e aceite explícito.');
        wsR71EnsureConsentColumn($db);
        $q=wsRenewQuery($db,"UPDATE servers SET renew_http_consent=? WHERE id=? AND tenant_id=? AND base_url=? AND api_endpoint=? AND api_key_enc=? AND use_proxy=? AND api_version=?",
            [wsR71HttpConsentDigest($s),$s['id'],$s['tenant_id'],$s['base_url'],$s['api_endpoint'],$s['api_key_enc'],$s['use_proxy'],$s['api_version']]);
        if ($q->rowCount()!==1) throw new RuntimeException('Cadastro mudou durante a autorização.');
        $result=['resultado'=>'ok','modo'=>'http-approved','estado'=>'hold'];
        break;
    case 'status':
        $policy=wsR7Policy($db,$s);
        $result=['estado'=>$policy['state'] ?? (wsR7Managed($db,$s)?'hold':'fora do piloto'),
            'geracao'=>(int)($policy['generation'] ?? 0),'aguardando'=>$policy['awaiting_token'] ?? '',
            'contratos'=>wsRenewQuery($db,'SELECT l.build,l.line_id,l.expected_cost,c.lab FROM ws_r7_contracts c JOIN ws_r7_lab l ON l.token=c.lab
            WHERE c.tenant=? AND c.server=? AND c.generation=?',[...$scope,$policy['generation'] ?? 0])->fetchAll(PDO::FETCH_ASSOC),
            'intencoes'=>wsRenewQuery($db,
            "SELECT i.client AS cliente,i.remote AS linha,i.token,i.expiry AS vencimento,
            CASE WHEN t.target IS NULL THEN 'historico sem target' ELSE 'com target' END AS trilha
            FROM ws_renew_intents i JOIN clients c ON c.id=i.client LEFT JOIN ws_renew_targets t ON t.token=i.token
            WHERE c.tenant_id=? AND c.server_id=? AND i.done=0 ORDER BY i.client",$scope)->fetchAll(PDO::FETCH_ASSOC)];
        break;
    case 'isolar':
        wsR7Hold($db,$s); break;
    case 'semente':
        wsR7Seed($s,$a); break;
    case 'ensaiar-omissao':
    case 'ensaiar':
        wsR7Transport($s);
        $result=wsR7Lab($db,$s,json_decode(wsR7Private($a),true,512,JSON_THROW_ON_ERROR),json_decode(wsR7Private($b),true,512,JSON_THROW_ON_ERROR),$cmd==='ensaiar-omissao');
        break;
    case 'certificar':
        wsR7Certify($db,$s,json_decode(wsR7Private($a),true,512,JSON_THROW_ON_ERROR),wsR7Private($b)); break;
    case 'ativar':
        if (wsRenewQuery($db,'SELECT 1 FROM ws_r7_sends x JOIN ws_renew_intents i ON i.token=x.token
            WHERE x.tenant=? AND x.server=? AND i.done=0 LIMIT 1',$scope)->fetchColumn()) {
            throw new RuntimeException('Envio R7 pendente. Confira a operação antes de retomar o servidor.');
        }
        $policy=wsR7Policy($db,$s);
        if (!$policy || $policy['state']!=='hold' || !wsRenewQuery($db,'SELECT 1 FROM ws_r7_contracts WHERE tenant=? AND server=? AND generation=?',
            [...$scope,$policy['generation']])->fetchColumn()) throw new RuntimeException('Sem contrato homologado nesta geração.');
        wsRenewQuery($db,"UPDATE ws_r7_servers SET state='active' WHERE tenant=? AND server=?",$scope); break;
    case 'examinar':
    case 'reparar':
        wsR7Transport($s);
        $result=wsR7Repair($db,$s,(int)$a,$cmd==='reparar'); break;
    case 'comprovar':
        [$client,$i,$t]=wsR7Case($db,$s,(int)$a);
        $v=json_decode(wsR7Private($b),true,512,JSON_THROW_ON_ERROR);
        $purpose=$v['purpose'] ?? '';
        if (!in_array($purpose,['original','ownership','repair'],true)) throw new RuntimeException('Tipo de comprovante inválido.');
        if ($purpose==='repair' && !wsRenewQuery($db,"SELECT 1 FROM ws_r7_sends WHERE token=? AND purpose='repair' AND tenant=? AND server=?",
            [$i['token'],...$scope])->fetchColumn()) {
            // A historical correction made in the XUI UI needs its own zero-cost receipt.
            if (isset($t['r7']) || ($v['manual_correction'] ?? null)!==true) throw new RuntimeException('Comprovação da correção manual ausente.');
            wsR7Transport($s);
            $observed=wsRenewReadLine($s,$i['remote'],$client['username']);
            wsRenewAssertCredential($client,$observed);
            wsRenewAssertOwner($db,$client,$s,$observed,$t['preserve']['member_id']);
            if (wsRenewDifferences($s,$observed,$i,$t)) throw new RuntimeException('Correção manual incompleta.');
        }
        $state=null;
        if ($purpose==='ownership') {
            wsR7Transport($s);
            $state=wsR7Repair($db,$s,(int)$a,false)['estado_revisado'];
        }
        $db->beginTransaction();
        try {
            if ($state!==null) {
                wsRenewQuery($db,"UPDATE ws_r7_evidence SET purpose='ownership-' || reference WHERE token=? AND purpose='ownership'
                    AND tenant=? AND server=?",[$i['token'],...$scope]);
                wsRenewQuery($db,'INSERT OR REPLACE INTO ws_r7_permits VALUES(?,?,?)',[$i['token'],$state,time()+900]);
            }
            wsR7Evidence($db,$s,$v,wsR7Private($c),$purpose,$i['token'],$i['remote'],(int)$i['expiry'],(int)$a,
                $purpose==='repair'?0:($t['r7']['cost'] ?? null));
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
        break;
    case 'finalizar':
        wsR7Transport($s);
        [$client,$i,$t]=wsR7Case($db,$s,(int)$a);
        wsRenewFinish($db,$client,$s,$i,[]); break;
    default: throw new RuntimeException('Comando desconhecido.');
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $e) {
    // No SQL, request bodies, remote messages or credentials in terminal output.
    $safe=get_class($e)===RuntimeException::class || get_class($e)===DomainException::class;
    fwrite(STDERR,($safe?$e->getMessage():'Operação interrompida. Verifique o escopo, a prova e o diário.').PHP_EOL);
    exit(1);
}
