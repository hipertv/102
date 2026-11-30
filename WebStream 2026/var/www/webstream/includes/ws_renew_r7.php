<?php
declare(strict_types=1);

// Tables live in the WebStream SQLite only. No external mutation in this module.
function wsR7Schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r7_servers (
        tenant INTEGER, server INTEGER, state TEXT NOT NULL, awaiting_token TEXT NOT NULL DEFAULT '', generation INTEGER NOT NULL DEFAULT 1,
        PRIMARY KEY(tenant,server))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r7_sends (
        token TEXT, purpose TEXT, tenant INTEGER, server INTEGER, ack INTEGER NOT NULL DEFAULT 0,
        sent_at INTEGER NOT NULL, PRIMARY KEY(token,purpose))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r7_contracts (
        tenant INTEGER, server INTEGER, generation INTEGER, signature TEXT, controls TEXT, lab TEXT,
        PRIMARY KEY(tenant,server,generation,signature))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r7_evidence (
        token TEXT, purpose TEXT, tenant INTEGER, server INTEGER, reference TEXT, digest TEXT, at INTEGER,
        PRIMARY KEY(token,purpose), UNIQUE(tenant,server,reference), UNIQUE(tenant,server,digest))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r7_permits (
        token TEXT PRIMARY KEY, fingerprint TEXT NOT NULL, valid_until INTEGER NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r7_lab (
        token TEXT PRIMARY KEY, tenant INTEGER, server INTEGER, generation INTEGER, signature TEXT,
        controls TEXT, line_id TEXT, expiry INTEGER, expected_cost INTEGER, stage TEXT, build TEXT)");
}

function wsR7Scope(array $server): array
{
    return [(int)$server['tenant_id'],(int)$server['id']];
}

function wsR7Lock(array $server)
{
    // A CLI operator and PHP-FPM use the same WebStream service user.
    [$tenant,$id] = wsR7Scope($server);
    $fd = fopen(dirname(PANEL_DB_FILE)."/ws-renew-r7-$tenant-$id.lock",'c');
    if (!$fd || !flock($fd,LOCK_EX|LOCK_NB)) {
        throw new RuntimeException('Há uma operação de renovação neste servidor. Aguarde a conferência.');
    }
    return $fd;
}

function wsR7Policy(PDO $db,array $server): ?array
{
    return wsRenewQuery($db,'SELECT * FROM ws_r7_servers WHERE tenant=? AND server=?',wsR7Scope($server))->fetch(PDO::FETCH_ASSOC) ?: null;
}

function wsR7Managed(PDO $db,array $server): bool
{
    return in_array(wsR7Scope($server),[[0,1],[3,2]],true) || wsR7Policy($db,$server) !== null;
}

function wsR7Active(PDO $db,array $server): void
{
    if ((wsR7Policy($db,$server)['state'] ?? '') !== 'active') {
        throw new RuntimeException('Renovação isolada neste servidor. Verifique a homologação R7.');
    }
}

function wsR7Hold(PDO $db,array $server): void
{
    wsRenewQuery($db,"INSERT INTO ws_r7_servers(tenant,server,state) VALUES(?,?,'hold')
        ON CONFLICT(tenant,server) DO UPDATE SET state='hold', awaiting_token='', generation=generation+1",wsR7Scope($server));
}

function wsR7Reserve(PDO $db,array $server,string $token,string $purpose,bool $managed): void
{
    wsRenewQuery($db,'INSERT INTO ws_r7_sends(token,purpose,tenant,server,sent_at) VALUES(?,?,?,?,?)',
        [$token,$purpose,...wsR7Scope($server),time()]);
    // A crash after commit leaves the server isolated before bytes can go on the wire.
    if ($managed) {
        $q = wsRenewQuery($db,"UPDATE ws_r7_servers SET state='sending' WHERE tenant=? AND server=? AND state='active'",wsR7Scope($server));
        if ($q->rowCount() !== 1) throw new RuntimeException('Escopo suspenso durante a preparação.');
    }
}

function wsR7Ack(PDO $db,array $server,string $token,string $purpose,bool $managed): void
{
    $db->beginTransaction();
    try {
        $q = wsRenewQuery($db,'UPDATE ws_r7_sends SET ack=1 WHERE token=? AND purpose=? AND tenant=? AND server=? AND ack=0',
            [$token,$purpose,...wsR7Scope($server)]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Registro do envio divergente.');
        if ($managed) {
            $q = wsRenewQuery($db,"UPDATE ws_r7_servers SET state='awaiting_credit',awaiting_token=? WHERE tenant=? AND server=? AND state='sending'",[$token,...wsR7Scope($server)]);
            if ($q->rowCount() !== 1) throw new RuntimeException('Servidor isolado durante a edição.');
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function wsR7HasProof(PDO $db,array $server,string $token,string $purpose): bool
{
    return (bool)wsRenewQuery($db,'SELECT 1 FROM ws_r7_evidence WHERE token=? AND purpose=? AND tenant=? AND server=?',
        [$token,$purpose,...wsR7Scope($server)])->fetchColumn();
}

function wsR7CanFinish(PDO $db,array $server,array $intent,array $target): void
{
    $args=[$intent['token'],...wsR7Scope($server)];
    $ack=wsRenewQuery($db,"SELECT ack FROM ws_r7_sends WHERE purpose='new' AND token=? AND tenant=? AND server=?",$args)->fetchColumn();
    $repair=wsRenewQuery($db,"SELECT 1 FROM ws_r7_sends WHERE purpose='repair' AND token=? AND tenant=? AND server=?",$args)->fetchColumn();
    $auditCorrection = $repair || (!isset($target['r7']) && wsR7Managed($db,$server) && (int)$target['trial']===0);
    if (($auditCorrection && !wsR7HasProof($db,$server,$intent['token'],'repair'))
        || (!(isset($target['r7']) && !$target['r7']['managed'] && (string)$ack==='1')
        && !wsR7HasProof($db,$server,$intent['token'],'original'))) {
        throw new RuntimeException('Validação financeira pendente. Confira o comprovante individual da operação e os créditos.');
    }
}

function wsR7AccessProof(array $line,?array $target=null): void
{
    $row=$line['row'];
    if ($line['disabled']===null || $line['is_trial']===null || $line['password']===''
        || $line['package_id']==='' || $line['max_connections']<1) {
        throw new RuntimeException('Resposta get_line sem estado completo de acesso.');
    }
    foreach (['allowed_ips','allowed_ua'] as $field) {
        if (!isset($row[$field]) || ($target!==null && !isset($target['preserve'][$field]))) {
            throw new RuntimeException('Restrições da linha sem prova anterior e atual.');
        }
    }
    if ($target!==null && !array_intersect(['enabled','disabled','admin_enabled'],array_keys($target['preserve']))) {
        throw new RuntimeException('Estado de habilitação anterior sem comprovação.');
    }
}

function wsR7Controls(mixed $controls): array
{
    // These are the only trial switches present in the supplied WebStream source.
    // Absence, presence, and literal value are distinct wire contracts.
    if (!is_array($controls) || array_diff(array_keys($controls),['trial','is_trial'])) {
        throw new RuntimeException('Formulário fora do adaptador edit_line revisado.');
    }
    foreach ($controls as $v) {
        if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{0,16}$/D',$v)) {
            throw new RuntimeException('Representação de formulário inválida.');
        }
    }
    ksort($controls);
    return $controls;
}

function wsR7Signature(array $server,string $kind,array $line,array $target): string
{
    return hash('sha256',json_encode([wsR7Scope($server),xuioneServerEndpoint($server),wsRenewTransportEndpoint($server),
        hash('sha256',xuioneServerApiKey($server)),wsRenewProfile($server),$server['timezone'] ?? '',
        (int)($server['use_proxy'] ?? 0),$server['api_version'] ?? '',$kind,$line['is_trial'],
        $line['package_id'],$line['max_connections'],$target['trial'],$target['package'],$target['connections'],
        $target['bouquets'],$target['outputs'],wsRenewOwner($line['row']),...wsR71CustomBinding($server)],JSON_THROW_ON_ERROR));
}

function wsR7Contract(PDO $db,array $server,string $kind,array $line,array $target): array
{
    $policy=wsR7Policy($db,$server);
    $contract=wsRenewQuery($db,'SELECT c.controls,l.expected_cost FROM ws_r7_contracts c JOIN ws_r7_lab l ON l.token=c.lab
        WHERE c.tenant=? AND c.server=? AND c.generation=? AND c.signature=?',
        [...wsR7Scope($server),$policy['generation'] ?? 0,wsR7Signature($server,$kind,$line,$target)])->fetch(PDO::FETCH_ASSOC);
    if (!$contract) throw new RuntimeException('Fluxo e pacote ainda sem homologação neste servidor.');
    return ['controls'=>wsR7Controls(json_decode($contract['controls'],true,512,JSON_THROW_ON_ERROR)),
        'cost'=>(int)$contract['expected_cost']];
}

function wsR7Transport(array $s): void
{
    wsR71Transport($s);
}
