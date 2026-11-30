<?php
declare(strict_types=1);
// R73 experimental adapter, separate from production renewal and certification.
// Only CLI; no code is loaded from the webroot outside existing dependencies.
function wsR73Unassigned(array $line): bool
{
    if (!in_array($line['package_id'] ?? null,['','0'],true) || !is_array($line['row'] ?? null)) return false;
    foreach (['package_id','package'] as $k) {
        if (array_key_exists($k,$line['row']) && !in_array($line['row'][$k],[null,'',0,'0'],true)) return false;
    }
    return true;
}

function wsR73SeedCheck(array $seed,array $s): array
{
    $seal=$seed['seal']??null; unset($seed['seal']);
    if (!is_string($seal) || !hash_equals(hash_hmac('sha256',json_encode($seed,JSON_THROW_ON_ERROR),PANEL_APP_SECRET),$seal)
        || ($seed['scope']??null)!==wsR7Scope($s) || !is_int($seed['at']??null)
        || $seed['at']<time()-86400 || $seed['at']>time()
        || !is_string($seed['token']??null) || !preg_match('/^[a-f0-9]{32}$/D',$seed['token'])) {
        throw new RuntimeException('Desafio sintético inválido ou expirado.');
    }
    foreach (['start','end'] as $k) {
        if (!is_array($seed[$k]??null) || !is_string($seed[$k]['user']??null) || !is_string($seed[$k]['pass']??null)
            || !preg_match('/^wsr7_[a-f0-9]{18}$/D',$seed[$k]['user']) || !preg_match('/^[a-f0-9]{32}$/D',$seed[$k]['pass'])) {
            throw new RuntimeException('Credenciais sintéticas fora do formato R7.');
        }
    }
    return $seed;
}

function wsR73Access(array $line,string $owner,string $user,string $pass,int $trial): void
{
    if (!wsR73Unassigned($line) || ($line['is_trial']??null)!==$trial || ($line['disabled']??null)!==0
        || ($line['max_connections']??0)<1 || ($line['username']??null)!==$user
        || !is_string($line['password']??null) || $line['password']==='' || !hash_equals($pass,$line['password'])
        || wsRenewOwner($line['row'])!==$owner) throw new RuntimeException('Identidade, Trial, pacote ou estado de acesso não comprovado.');
    foreach (['allowed_ips','allowed_ua'] as $k) {
        if (!isset($line['row'][$k])) throw new RuntimeException('Restrições não informadas pelo XUI.');
    }
    $preserve=wsRenewPreserved($line['row']);
    foreach (['password','member_id','allowed_outputs','allowed_ips','allowed_ua'] as $k) {
        if (!isset($preserve[$k])) throw new RuntimeException('Prova de preservação incompleta.');
    }
    if (!array_intersect(['enabled','disabled','admin_enabled'],array_keys($preserve))) throw new RuntimeException('Estado de habilitação não comprovado.');
    wsRenewAccessIds($line['row'],'bouquet'); wsRenewAccessIds($line['row'],'allowed_outputs');
}

function wsR73Balance(array $s,string $owner): ?string
{
    // Optional read of the account's aggregate balance, not a per-operation receipt.
    try {
        $row=wsRenewItem(wsRenewRead($s,'user_info',[]),['id'=>$owner]);
        if ((string)($row['id']??'')!==$owner) return null;
        $c=$row['credits']??null;
        if ((!is_int($c) && !is_string($c) && !is_float($c)) || !preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D',(string)$c)) return null;
        return (string)$c;
    } catch(Throwable $e) { return null; }
}

function wsR73Prepare(PDO $db,array $s,array $seed,array $cfg): array
{
    $scope=wsR7Scope($s);
    if (($s['status']??null)!=='active' || !is_string($cfg['line']??null) || !preg_match('/^[1-9][0-9]{0,17}$/D',$cfg['line'])
        || !is_string($cfg['owner']??null) || !preg_match('/^[1-9][0-9]{0,17}$/D',$cfg['owner'])
        || !is_int($cfg['plan']??null) || $cfg['plan']<1) throw new RuntimeException('Escopo, linha, proprietário ou plano inválido.');
    $seed=wsR73SeedCheck($seed,$s); $id=$cfg['line']; $owner=$cfg['owner']; $start=$seed['start'];
    $policy=wsR7Policy($db,$s);
    if (!$policy || ($policy['state']??'')!=='hold') throw new RuntimeException('Servidor deve permanecer isolado.');
    wsR7Transport($s);
    foreach (['clients','generated_tests'] as $table) {
        if (wsRenewQuery($db,"SELECT 1 FROM $table WHERE server_id=? AND (remote_line_id=? OR username IN (?,?)) LIMIT 1",
            [$scope[1],$id,$start['user'],$seed['end']['user']])->fetchColumn()) throw new RuntimeException('Linha vinculada ao WebStream.');
    }
    if (wsRenewQuery($db,'SELECT 1 FROM ws_renew_intents i JOIN clients c ON i.client=c.id WHERE c.server_id=? AND i.remote=? LIMIT 1',[$scope[1],$id])->fetchColumn()) throw new RuntimeException('Linha com histórico de renovação.');
    // No retry even with a fresh seed, a previous failed or uncertain experimental attempt, or a prior lab on this line.
    if (wsRenewQuery($db,'SELECT 1 FROM ws_r7_lab WHERE token=? OR (tenant=? AND server=? AND line_id=?) LIMIT 1',[$seed['token'],...$scope,$id])->fetchColumn()) throw new RuntimeException('Linha ou desafio já utilizado. Não reenviar.');
    $line=wsRenewReadLine($s,$id,$start['user']);
    wsR73Access($line,$owner,$start['user'],$start['pass'],1);
    $plan=panelGetPlan($cfg['plan']);
    if (!$plan || (int)$plan['tenant_id']!==$scope[0] || (int)$plan['server_id']!==$scope[1] || $plan['status']!=='active'
        || (int)$plan['is_test']!==0 || (int)$plan['connections']<1) throw new RuntimeException('Plano pago incompatível com o escopo.');
    $base=wsRenewEpoch($s,$line['exp_date']); if ($base<=0) throw new RuntimeException('Vencimento de origem não identificado.');
    $expiry=wsRenewExpiry($s,$plan,0,panelSettingBool('clients.expiry_at_2359',true));
    if ($expiry<=$base) throw new RuntimeException('O teste reduziria ou manteria a data original.');
    $target=['package'=>$line['package_id'],'trial'=>0,'connections'=>(int)$plan['connections'],'username'=>$start['user'],
        'bouquets'=>wsRenewAccessIds($line['row'],'bouquet'),'outputs'=>wsRenewAccessIds($line['row'],'allowed_outputs'),
        'preserve'=>wsRenewPreserved($line['row'])];
    // Use the existing, tested WebStream encoding. Only change the candidate package omission and trial switch.
    $fields=wsRenewFields($s,['remote'=>$id,'expiry'=>$expiry],$target,$start['user'],$start['pass'],['is_trial'=>'0']);
    unset($fields['package_id'],$fields['package']);
    if (array_keys($fields)!==['id','exp_date','max_connections','bouquets_selected','access_output','username','password','is_trial']) throw new RuntimeException('Formato do adaptador incompatível.');
    $generation=(int)$policy['generation'];
    $balance=wsR73Balance($s,$owner);
    $public=['modo'=>'experimental-sem-pacote-destino','tenant'=>$scope[0],'servidor'=>$scope[1],'linha'=>$id,'proprietario'=>$owner,
        'plano'=>$cfg['plan'],'duracao'=>(int)$plan['duration_value'],'unidade'=>$plan['duration_unit'],'pacote_local_nao_enviado'=>(string)$plan['remote_package_id'],
        'trial_origem'=>1,'trial_destino'=>0,'conexoes_origem'=>$line['max_connections'],'conexoes_destino'=>$target['connections'],
        'bouquets_preservar'=>$target['bouquets'],'saidas_preservar'=>$target['outputs'],'vencimento_origem'=>$base,'vencimento_destino'=>$expiry,
        'vencimento_destino_local'=>(new DateTimeImmutable('@'.$expiry))->setTimezone(new DateTimeZone($s['timezone']?:date_default_timezone_get()))->format('d/m/Y H:i:s'),
        'campos'=>array_keys($fields),'controle_candidato'=>['is_trial'=>'0'],'saldo_api_proprietario'=>$balance,
        'custo'=>'desconhecido; requer extrato individual','geracao'=>$generation,'post'=>false];
    // Bind approval to observed line, plan, exact fields and transport, without exporting secrets or their raw values.
    $fingerprint=hash_hmac('sha256',json_encode([$scope,$generation,wsR71Binding($s),$seed['token'],$base,$target,$fields,$cfg['plan'],
        (int)$plan['duration_value'],$plan['duration_unit'],$balance],JSON_THROW_ON_ERROR),PANEL_APP_SECRET);
    $public['prova_previa']=$fingerprint;
    return compact('public','fields','target','seed','scope','generation','id','owner','expiry','fingerprint','balance');
}

function wsR73Compare(array $s,array $after,array $prepared): array
{
    $target=$prepared['target']; $start=$prepared['seed']['start'];
    wsR73Access($after,$prepared['owner'],$start['user'],$start['pass'],0);
    // Blank and explicit zero are equivalent only after validating every raw alias.
    $after['package_id']=$target['package'];
    return wsRenewDifferences($s,$after,['expiry'=>$prepared['expiry']],$target);
}

function wsR73Execute(PDO $db,array $s,array $p,string $approved,string $ack): array
{
    if ($ack!=='ACEITO-UM-POST-CUSTO-DESCONHECIDO' || !hash_equals($p['fingerprint'],$approved)) throw new RuntimeException('Prévia mudou ou autorização do ensaio ausente.');
    $token=$p['seed']['token']; $args=[$token,...$p['scope']];
    // The per-server R7 lock is held by the CLI through prepare, reservation, send and readback.
    // This stage can never be selected by the existing R7 certifier (which requires stage=verified).
    wsRenewQuery($db,"INSERT INTO ws_r7_lab VALUES(?,?,?,?,?,?,?,?,?,'r73-reserved',?)",
        [$token,...$p['scope'],$p['generation'],$p['fingerprint'],json_encode(['is_trial'=>'0'],JSON_THROW_ON_ERROR),$p['id'],$p['expiry'],-1,'r73-experimental-unverified-build']);
    try {
        wsRenewPostFields($s,$p['fields']);
        $after=wsRenewReadLine($s,$p['id'],$p['seed']['start']['user']);
        $diff=wsR73Compare($s,$after,$p);
        if ($diff) throw new RuntimeException('Destino divergente.');
        if (wsRenewQuery($db,"UPDATE ws_r7_lab SET stage='r73-observed' WHERE token=? AND tenant=? AND server=? AND stage='r73-reserved'",$args)->rowCount()!==1) throw new RuntimeException('Diário divergente.');
    } catch(Throwable $e) {
        // Do not expose raw errors, retry, reopen server or run financial logic.
        try { wsRenewQuery($db,"UPDATE ws_r7_lab SET stage='r73-inconclusive' WHERE token=? AND tenant=? AND server=? AND stage='r73-reserved'",$args); } catch(Throwable $ignored) {}
        return ['resultado'=>'inconclusivo','linha'=>$p['id'],'post_tentado'=>true,'reenvio_permitido'=>false,
            'saldo_antes'=>$p['balance'],'saldo_depois'=>wsR73Balance($s,$p['owner']),'certificado'=>false,'baixa_financeira'=>false];
    }
    return ['resultado'=>'estado_remoto_confirmado','linha'=>$p['id'],'trial_depois'=>0,'usuario_senha_preservados'=>true,
        'proprietario_preservado'=>true,'bouquets_preservados'=>$p['target']['bouquets'],'saidas_preservadas'=>$p['target']['outputs'],
        'pacote_continua_nao_informado'=>true,'vencimento'=>$p['expiry'],'post_tentado'=>true,'reenvio_permitido'=>false,
        'saldo_antes'=>$p['balance'],'saldo_depois'=>wsR73Balance($s,$p['owner']),'certificado'=>false,'baixa_financeira'=>false,
        'proxima_etapa'=>'extrato individual e contrato de produção'];
}

function wsR73Main(): int
{
    if (PHP_SAPI!=='cli' || getcwd()!=='/var/www/webstream') return 1;
    ini_set('display_errors','0'); ini_set('zend.exception_ignore_args','1'); umask(0077);
    set_error_handler(static function(int $severity): bool { if (!(error_reporting() & $severity)) return false; throw new RuntimeException('Falha de leitura ou resposta.'); }, E_WARNING|E_NOTICE);
    $stage='escopo';
    try {
        $mode=getenv('WS_R73_MODE'); $host=getenv('WS_R73_HOST'); $tenant=getenv('WS_R73_TENANT'); $server=getenv('WS_R73_SERVER');
        $id=getenv('WS_R73_LINE'); $owner=getenv('WS_R73_OWNER'); $plan=getenv('WS_R73_PLAN'); $file=getenv('WS_R73_SEED');
        if (!in_array($mode,['preview','send'],true) || !is_string($host) || !preg_match('/^[a-z0-9.-]+$/D',$host)
            || !is_string($tenant) || !ctype_digit($tenant) || !is_string($server) || !ctype_digit($server) || (int)$server<1
            || !is_string($plan) || !ctype_digit($plan) || (int)$plan<1 || !is_string($file)) throw new RuntimeException('Argumentos inválidos.');
        $_SERVER['HTTP_HOST']=$host; define('WS_R7_EXISTING_DATABASE',true);
        require_once 'includes/ws_renew_intent.php'; require_once 'includes/ws_r7_lab.php';
        $db=panelDb(); $s=panelGetServer((int)$server);
        if (!$s || panelTenantId()!==(int)$tenant || wsR7Scope($s)!==[(int)$tenant,(int)$server]) throw new RuntimeException('Escopo não corresponde ao cadastro.');
        $lock=wsR7Lock($s); // retained for whole call
        // All R7 tables already exist on the deployed pilot. Preview makes no schema change.
        if ($mode==='preview') $db->exec('PRAGMA query_only=ON');
        $stage='semente'; $seed=json_decode(wsR7Private($file),true,512,JSON_THROW_ON_ERROR);
        $stage='preparacao'; $p=wsR73Prepare($db,$s,$seed,['line'=>$id,'owner'=>$owner,'plan'=>(int)$plan]);
        $stage='ensaio';
        $result=$mode==='preview'?$p['public']:wsR73Execute($db,$s,$p,(string)getenv('WS_R73_PROOF'),(string)getenv('WS_R73_ACK'));
        echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
        return ($result['resultado']??'')==='inconclusivo'?2:0;
    } catch(Throwable $e) {
        // Errors may originate in network / SQL; never print exception text or secrets.
        fwrite(STDERR,'BLOQUEADO: '.$stage.' | '.basename($e->getFile()).':'.$e->getLine().PHP_EOL);
        return 1;
    }
}
if (!defined('WS_R73_TEST_FIXTURE')) exit(wsR73Main());
