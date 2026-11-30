<?php
declare(strict_types=1);

// CLI operations. All callers first take the per-server lock.
function wsR7Case(PDO $db,array $server,int $id): array
{
    $c=panelGetClient($id);
    $i=wsRenewLookup($db,$id);
    if (!$c || !$i || (int)$i['done']!==0 || (int)$c['server_id']!==(int)$server['id']
        || (int)$c['tenant_id']!==(int)$server['tenant_id'] || $c['remote_line_id']!==$i['remote']) {
        throw new RuntimeException('Caso individual fora do escopo.');
    }
    if (!$i['target']) throw new RuntimeException('Legado sem target. Acesso exclusivo à trilha histórica.');
    $t=json_decode($i['target'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($t) || isset($t['journal_version']) || ($t['tenant'] ?? null)!==(int)$c['tenant_id'] || ($t['server'] ?? null)!==(int)$server['id']
        || ($t['endpoint'] ?? '')!==hash('sha256',xuioneServerEndpoint($server)) || ($t['username'] ?? '')!==$c['username']
        || !isset($t['version'],$t['preserve']['member_id'],$t['preserve']['password'])) {
        throw new RuntimeException('Target sem vínculo e histórico suficientes.');
    }
    wsRenewCheckLocal($db,$c,$t['version']);
    wsRenewOrderCheck($db,$c,$t['order']);
    return [$c,$i,$t];
}

function wsR7LineById(array $server,string $id): array
{
    $json=wsRenewRead($server,'get_line',['id'=>$id]);
    $row=wsRenewItem($json,['id'=>$id,'line_id'=>$id]);
    $user=$row['username'] ?? $row['user'] ?? null;
    if (!is_string($user) || $user==='') throw new RuntimeException('Linha sem identidade.');
    return wsRenewParseLine($json,$id,$user);
}

// A complete administrative inventory is also required in the operator's receipt.
// Fail closed on unstable/ambiguous pagination or case-insensitive collisions.
function wsR7Conflicts(array $server,string $original,string $id): void
{
    $seen=[]; $total=null;
    for ($start=0;$start<100000;$start+=100) {
        $page=wsRenewRead($server,'get_lines',['start'=>$start,'limit'=>100,'show_columns'=>'id,username']);
        $rows=$page['data']['rows'] ?? $page['rows'] ?? $page['data'] ?? null;
        $n=$page['recordsTotal'] ?? $page['data']['recordsTotal'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || !ctype_digit((string)$n) || (int)$n<1
            || ($total!==null && $total!==(int)$n) || count($rows)!==min(100,(int)$n-$start)) break;
        $total=(int)$n;
        foreach ($rows as $row) {
            $key=(string)($row['id'] ?? '');
            if (!ctype_digit($key) || (int)$key<1 || isset($seen[$key]) || !is_string($row['username'] ?? null)) {
                throw new RuntimeException('Inventário remoto ambíguo.');
            }
            $seen[$key]=true;
            if ($key!==$id && strcasecmp($row['username'],$original)===0) throw new RuntimeException('Usuário original em outra linha.');
        }
        if (count($seen)===$total && isset($seen[$id])) return;
    }
    throw new RuntimeException('Inventário administrativo incompleto.');
}

function wsR7Repair(PDO $db,array $s,int $id,bool $apply): array
{
    [$c,$i,$t]=wsR7Case($db,$s,$id);
    if (isset($t['r7']) || $t['trial']!==0 || !ctype_digit($i['remote'])) throw new RuntimeException('Caso fora da recuperação histórica.');
    $line=wsR7LineById($s,$i['remote']);
    wsR7AccessProof($line,$t);
    $pass=panelDecryptSecret($c['password_enc']);
    $history=json_decode((string)$c['remote_json'],true,512,JSON_THROW_ON_ERROR);
    $old=wsRenewParseLine($history,$i['remote'],$c['username']);
    $owner=wsRenewOwner($old['row']);
    if ($pass==='' || !hash_equals($t['preserve']['password'],hash('sha256',$pass))
        || $owner!==wsRenewOwner($line['row']) || !hash_equals($t['preserve']['member_id'],hash('sha256',$owner))
        || $line['is_trial']!==1 || $line['password']==='' || wsRenewEpoch($s,$line['exp_date'])!==(int)$i['expiry']) {
        throw new RuntimeException('Histórico, proprietário, credencial, Trial ou vencimento sem prova.');
    }
    if ($old['password']!=='') wsRenewAssertCredential($c,$old); // Original password also matches pre-edit target digest.
    wsRenewAssertOwner($db,$c,$s,$line,$t['preserve']['member_id']);
    $same=hash_equals($line['username'],$c['username']) && hash_equals($line['password'],$pass);
    $kind=$same?'repair-same':'repair-changed';
    $differences=wsRenewDifferences($s,$line,$i,$t);
    if (array_diff($differences,['teste/pago','password','pacote','conexões','bouquets'])) {
        throw new RuntimeException('Há divergência adicional nos campos preservados.');
    }
    if ($t['bouquets']!==wsRenewBouquets($s,$line,$t['package'],0) || $t['outputs']!==wsRenewAccessIds($line['row'],'allowed_outputs')) {
        throw new RuntimeException('Acesso de destino incompatível.');
    }
    if (wsRenewQuery($db,'SELECT 1 FROM clients WHERE server_id=? AND id<>? AND (lower(username) IN (lower(?),lower(?)) OR remote_line_id=?) LIMIT 1',
        [$s['id'],$id,$c['username'],$line['username'],$i['remote']])->fetchColumn()) throw new RuntimeException('Conflito no cadastro local.');
    wsR7Conflicts($s,$c['username'],$i['remote']);
    $fingerprint=hash_hmac('sha256',json_encode([$s['id'],wsRenewTransportEndpoint($s),$i['token'],$c['username'],$pass,
        $i['remote'],$i['expiry'],$line['username'],$line['password'],$owner,$line['package_id'],$line['max_connections'],
        wsRenewPreserved($line['row']),wsRenewAccessIds($line['row'],'bouquet'),wsR7Policy($db,$s)['generation'] ?? 0,...wsR71CustomBinding($s)],JSON_THROW_ON_ERROR),PANEL_APP_SECRET);
    if ($apply) {
        $again=wsR7LineById($s,$i['remote']);
        foreach (['id','username','password','is_trial','exp_date','package_id','max_connections','disabled'] as $field) {
            if ($line[$field]!==$again[$field]) throw new RuntimeException('A linha mudou durante a conferência.');
        }
        if (wsRenewPreserved($line['row'])!==wsRenewPreserved($again['row'])
            || wsRenewAccessIds($line['row'],'bouquet')!==wsRenewAccessIds($again['row'],'bouquet')) {
            throw new RuntimeException('O acesso mudou durante a conferência.');
        }
    }
    if (!$apply) return ['cliente'=>$id,'linha'=>$i['remote'],'credenciais'=>$same?'preservadas':'divergentes','vencimento'=>'igual','tipo'=>$kind,'estado_revisado'=>$fingerprint];
    wsR7Active($db,$s);
    if (!wsR7HasProof($db,$s,$i['token'],'original') || !wsR7HasProof($db,$s,$i['token'],'ownership')) {
        throw new RuntimeException('Falta auditoria individual de crédito, titularidade ou exclusividade.');
    }
    $permit=wsRenewQuery($db,'SELECT fingerprint FROM ws_r7_permits WHERE token=? AND valid_until>=?',[$i['token'],time()])->fetchColumn();
    if (!is_string($permit) || !hash_equals($permit,$fingerprint)) throw new RuntimeException('Revalide a titularidade e a janela exclusiva para o estado atual.');
    $fields=wsRenewFields($s,$i,$t,$c['username'],$pass,wsR7Contract($db,$s,$kind,$line,$t)['controls']);
    $db->beginTransaction();
    try {
        wsR7Case($db,$s,$id);
        wsR7Reserve($db,$s,$i['token'],'repair',true);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack(); throw $e;
    }
    try {
        wsRenewPostFields($s,$fields);
        $after=wsRenewReadLine($s,$i['remote'],$c['username']);
        wsRenewAssertCredential($c,$after);
        wsR7AccessProof($after,$t);
        if (wsRenewDifferences($s,$after,$i,$t)) throw new RuntimeException('Resultado parcial.');
        wsR7Ack($db,$s,$i['token'],'repair',true);
    } catch (Throwable $e) {
        wsR7Hold($db,$s); throw new RuntimeException('Recuperação inconclusiva. Envio reservado. Consulte o XUI.');
    }
    return ['cliente'=>$id,'fase'=>'conferir extrato da correção antes da baixa'];
}
