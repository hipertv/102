<?php
declare(strict_types=1);

function wsR7Private(string $path): string
{
    if ($path==='' || is_link($path) || !is_file($path) || (fileperms($path)&0077) || filesize($path)>1048576
        || str_starts_with((string)realpath($path),dirname(__DIR__).'/')) throw new RuntimeException('Arquivo deve ser privado, pequeno e externo ao site.');
    $v=file_get_contents($path);
    if ($v===false || $v==='') throw new RuntimeException('Arquivo privado vazio.');
    return $v;
}

function wsR7Seed(array $s,string $path): void
{
    if (str_starts_with(realpath(dirname($path)).'/',dirname(__DIR__).'/') || (fileperms(dirname($path)) & 0077)) {
        throw new RuntimeException('Use um diretório dedicado 0700 fora do site.');
    }
    $v=['scope'=>wsR7Scope($s),'token'=>bin2hex(random_bytes(16)),'at'=>time()];
    foreach (['start','end'] as $phase) {
        $v[$phase]=['user'=>'wsr7_'.bin2hex(random_bytes(9)),'pass'=>bin2hex(random_bytes(16))];
    }
    $v['seal']=hash_hmac('sha256',json_encode($v,JSON_THROW_ON_ERROR),PANEL_APP_SECRET);
    $f=fopen($path,'xb');
    if (!$f) throw new RuntimeException('Use um caminho novo.');
    try { fwrite($f,json_encode($v,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)); } finally { fclose($f); }
}

function wsR7Lab(PDO $db,array $s,array $cfg,array $seed,bool $omission=false): array
{
    $seal=$seed['seal'] ?? ''; unset($seed['seal']);
    if (!hash_equals(hash_hmac('sha256',json_encode($seed,JSON_THROW_ON_ERROR),PANEL_APP_SECRET),$seal)
        || $seed['scope']!==wsR7Scope($s) || $seed['at']<time()-86400 || $seed['at']>time()) throw new RuntimeException('Desafio sintético inválido.');
    if (array_diff(array_keys($cfg),['disposable','line','owner','plan','kind','build_role','expected_credit_minor','controls'])) {
        throw new RuntimeException('O candidato contém campos fora do adaptador revisado.');
    }
    if (($cfg['disposable'] ?? null)!==true || !is_string($cfg['build_role'] ?? null)
        || !preg_match('/^[\w. -]{3,80}$/D',$cfg['build_role']) || !is_int($cfg['expected_credit_minor'] ?? null)
        || $cfg['expected_credit_minor']<0 || !isset($cfg['controls']) || !is_string($cfg['line'] ?? null)
        || !ctype_digit($cfg['line']) || (int)$cfg['line']<=0) throw new RuntimeException('Candidato incompleto.');
    $scope=wsR7Scope($s); $id=$cfg['line']; $kind=$cfg['kind'] ?? '';
    $repair=in_array($kind,['repair-same','repair-changed'],true);
    if (!in_array($kind,['convert','paid','trial','repair-same','repair-changed'],true)
        || ($repair && $cfg['expected_credit_minor']!==0)) throw new RuntimeException('Modalidade ou custo incompatível.');
    $start=$seed['start']; $end=$kind==='repair-changed'?$seed['end']:$start;
    foreach (['clients','generated_tests'] as $table) {
        if (wsRenewQuery($db,"SELECT 1 FROM $table WHERE server_id=? AND (remote_line_id=? OR username IN (?,?)) LIMIT 1",
            [$s['id'],$id,$start['user'],$end['user']])->fetchColumn()) throw new RuntimeException('Linha vinculada ao WebStream. Homologação recusada.');
    }
    if (wsRenewQuery($db,'SELECT 1 FROM ws_renew_intents i JOIN clients c ON i.client=c.id WHERE c.server_id=? AND i.remote=? LIMIT 1',
        [$s['id'],$id])->fetchColumn()) throw new RuntimeException('Linha com histórico de renovação.');
    $line=wsRenewReadLine($s,$id,$start['user']);
    if (!hash_equals($start['pass'],$line['password']) || $line['is_trial']!==($kind==='paid'?0:1)
        || wsRenewOwner($line['row'])!==(string)($cfg['owner'] ?? '') || $line['max_connections']<1
        || $line['package_id']==='' || $line['disabled']!==0) throw new RuntimeException('Origem sintética não comprovada.');
    wsR7AccessProof($line);
    $plan=panelGetPlan((int)($cfg['plan'] ?? 0));
    if (!$plan || (int)$plan['tenant_id']!==$scope[0] || (int)$plan['server_id']!==$scope[1]
        || $plan['status']!=='active' || (int)$plan['connections']<1 || !ctype_digit((string)$plan['remote_package_id'])
        || (int)$plan['is_test']!==($kind==='trial'?1:0)) throw new RuntimeException('Plano sintético incompatível.');
    $base=wsRenewEpoch($s,$line['exp_date']);
    if ($base<1) throw new RuntimeException('Data de origem incompleta.');
    $expiry=$repair?$base:wsRenewExpiry($s,$plan,$kind==='convert'?0:$base,panelSettingBool('clients.expiry_at_2359',true));
    if (!$repair && $expiry===$base) throw new RuntimeException('Cenário não demonstra alteração de data.');
    $target=['package'=>(string)$plan['remote_package_id'],'trial'=>(int)$plan['is_test'],'connections'=>(int)$plan['connections'],
        'username'=>$end['user'],'outputs'=>wsRenewAccessIds($line['row'],'allowed_outputs'),'preserve'=>wsRenewPreserved($line['row'])];
    $target['bouquets']=wsRenewBouquets($s,$line,$target['package'],$target['trial']);
    $target['preserve']['password']=hash('sha256',$end['pass']);
    if ($repair) wsR7Conflicts($s,$end['user'],$id);
    $controls=wsR7Controls($cfg['controls']);
    $fields=wsRenewFields($s,['remote'=>$id,'expiry'=>$expiry],$target,$end['user'],$end['pass'],$controls);
    $policy=wsR7Policy($db,$s);
    if (!$policy || $policy['state']!=='hold') throw new RuntimeException('Isole este servidor antes do ensaio.');
    $previousBuild=wsRenewQuery($db,'SELECT build FROM ws_r7_lab WHERE tenant=? AND server=? AND generation=? LIMIT 1',
        [...$scope,$policy['generation']])->fetchColumn();
    if ($previousBuild!==false && $previousBuild!==$cfg['build_role']) throw new RuntimeException('Build ou papel mudou. Inicie outra geração.');
    $sig=wsR7Signature($s,$kind,$line,$target);
    wsRenewQuery($db,"INSERT INTO ws_r7_lab VALUES(?,?,?,?,?,?,?,?,?,'reserved',?)",
        [$seed['token'],...$scope,$policy['generation'],$sig,json_encode($controls,JSON_THROW_ON_ERROR),$id,$expiry,$cfg['expected_credit_minor'],$cfg['build_role']]);
    try {
        if ($omission) {
            if (PHP_SAPI!=='cli') throw new RuntimeException('Ensaio exclusivo da CLI.');
            unset($fields['username'],$fields['password']);
            wsRenewSendEdit($s,$fields,[]);
            $after=wsR7LineById($s,$id);
            wsRenewQuery($db,"UPDATE ws_r7_lab SET stage='diagnostic' WHERE token=?",[$seed['token']]);
            return ['token'=>$seed['token'],'linha'=>$id,'usuario_preservado'=>hash_equals($start['user'],$after['username']),
                'senha_preservada'=>$after['password']===''?null:hash_equals($start['pass'],$after['password']),
                'titular_preservado'=>wsRenewOwner($after['row'])===wsRenewOwner($line['row']),
                'trial_depois'=>$after['is_trial'],'vencimento_igual_ao_alvo'=>wsRenewEpoch($s,$after['exp_date'])===$expiry,
                'campos'=>array_keys($fields),'fase'=>'diagnóstico somente, conferir extrato da descartável'];
        }
        wsRenewPostFields($s,$fields);
        $after=wsRenewReadLine($s,$id,$end['user']);
        wsR7AccessProof($after,$target);
        if (wsRenewDifferences($s,$after,['expiry'=>$expiry],$target)) throw new RuntimeException('Destino do ensaio divergente.');
        wsRenewQuery($db,"UPDATE ws_r7_lab SET stage='verified' WHERE token=?",[$seed['token']]);
    } catch (Throwable $e) {
        wsR7Hold($db,$s);
        throw new RuntimeException('Ensaio inconclusivo. Consulte o extrato e get_line. O mesmo desafio não permite outro envio.');
    }
    return ['token'=>$seed['token'],'linha'=>$id,'vencimento'=>$expiry,'campos'=>array_keys($fields),'fase'=>'validar extrato do ensaio'];
}

// Human-reviewed, redacted independent records. A digest authenticates file identity,
// not the publisher. Keep the original in the operator's restricted audit archive.
function wsR7Evidence(PDO $db,array $s,array $v,string $source,string $purpose,string $token,string $line,int $expiry,int $client,?int $expected): void
{
    foreach (['tenant'=>(int)$s['tenant_id'],'server'=>(int)$s['id'],'client'=>$client,'line'=>$line,
        'expiry'=>$expiry,'purpose'=>$purpose,'token'=>$token,'source_sha256'=>hash('sha256',$source)] as $k=>$want) {
        if (($v[$k] ?? null)!==$want) throw new RuntimeException('Comprovante sem correspondência com o caso.');
    }
    if (!preg_match('/^[A-Za-z0-9_.-]{3,120}$/D',$v['reference'] ?? '') || ($v['reviewed_independent_record'] ?? null)!==true) {
        throw new RuntimeException('Referência independente ausente.');
    }
    if ($purpose==='ownership') {
        foreach (['original_registration','historical_owner','complete_admin_namespace','exclusive_edit_window','zero_cost_correction_guaranteed'] as $k) {
            if (($v[$k] ?? null)!==true) throw new RuntimeException('Falta prova de titularidade, exclusividade ou custo zero.');
        }
    } else {
        foreach (['before_minor','after_minor','expected_minor','debits','other_movements'] as $k) {
            if (!is_int($v[$k] ?? null) || $v[$k]<0) throw new RuntimeException('Extrato de créditos incompleto.');
        }
        if ($v['other_movements']!==0 || $v['before_minor']-$v['after_minor']!==$v['expected_minor']
            || ($expected!==null && $expected!==$v['expected_minor']) || $v['debits']!==($v['expected_minor']>0?1:0)
            || ($v['linked_operation'] ?? null)!==true) throw new RuntimeException('Débito ou vínculo com a operação não comprovado.');
    }
    wsRenewQuery($db,'INSERT INTO ws_r7_evidence VALUES(?,?,?,?,?,?,?)',
        [$token,$purpose,...wsR7Scope($s),$v['reference'],$v['source_sha256'],time()]);
}

function wsR7Certify(PDO $db,array $s,array $v,string $source): void
{
    $policy=wsR7Policy($db,$s);
    $lab=wsRenewQuery($db,"SELECT * FROM ws_r7_lab WHERE tenant=? AND server=? AND generation=? AND stage='verified' AND token=?",
        [...wsR7Scope($s),$policy['generation'] ?? 0,$v['token'] ?? ''])->fetch(PDO::FETCH_ASSOC);
    if (!$lab || $policy['state']!=='hold' || ($v['build_role'] ?? '')!==$lab['build']) throw new RuntimeException('Ensaio expirado ou de outro perfil.');
    $db->beginTransaction();
    try {
        wsR7Evidence($db,$s,$v,$source,'lab',$lab['token'],$lab['line_id'],(int)$lab['expiry'],0,(int)$lab['expected_cost']);
        wsRenewQuery($db,'INSERT INTO ws_r7_contracts VALUES(?,?,?,?,?,?)',
            [...wsR7Scope($s),$policy['generation'],$lab['signature'],$lab['controls'],$lab['token']]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack(); throw $e;
    }
}
