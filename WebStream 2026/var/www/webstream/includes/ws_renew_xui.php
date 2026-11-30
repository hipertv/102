<?php
declare(strict_types=1);

require_once __DIR__.'/xuione_api.php';

function wsRenewProfile(array $server): array
{
    $profiles = defined('WS_RENEW_PROFILES') ? WS_RENEW_PROFILES : [];
    $profile = $profiles[$server['tenant_id'].'/'.$server['id']] ?? [];
    // WebStream: formato confirmado no edit_line do servidor 0/1.
    if ((int)($server['tenant_id'] ?? -1) === 0
        && (int)($server['id'] ?? -1) === 1
        && !array_key_exists('expiry_format', $profile)) {
        $profile['expiry_format'] = 'Y-m-d H:i:s';
    }
    $profile += [
        'expiry_format' => xuioneAtualizaServer($server)
            ? (xuioneAtualizaConfig()['expiry_format'] ?? 'Y-m-d H:i:s') : 'U',
        'package_field' => 'package_id',
    ];
    if (!in_array($profile['expiry_format'], ['U','Y-m-d H:i:s','Y-m-d H:i','d/m/Y H:i:s','d/m/Y H:i','m/d/Y H:i'], true)
        || !in_array($profile['package_field'], ['package_id','package'], true)) {
        throw new RuntimeException('Perfil de edição XUI inválido para este servidor.');
    }
    return $profile;
}

function wsRenewEpoch(array $server, string $raw): int
{
    if (ctype_digit($raw)) return (int)$raw;
    $tz = new DateTimeZone($server['timezone'] ?: date_default_timezone_get());
    foreach (array_unique([wsRenewProfile($server)['expiry_format'],'Y-m-d H:i:s','Y-m-d H:i', DATE_ATOM]) as $format) {
        $d = DateTimeImmutable::createFromFormat('!'.$format, $raw, $tz);
        if ($d && $d->format($format) === $raw) return $d->getTimestamp();
    }
    return 0;
}

function wsRenewTransportEndpoint(array $s): string
{
    $canonical=xuioneServerEndpoint($s);
    $routes=defined('WS_R7_TLS_ENDPOINTS') ? WS_R7_TLS_ENDPOINTS : [];
    $mapped=$routes[$s['tenant_id'].'/'.$s['id']][hash('sha256',$canonical)] ?? null;
    if ($mapped===null) return $canonical;
    $u=is_string($mapped)?parse_url($mapped):false;
    if (!$u || ($u['scheme'] ?? '')!=='https' || empty($u['host']) || isset($u['user']) || isset($u['pass'])
        || isset($u['query']) || isset($u['fragment'])) throw new RuntimeException('Rota TLS inválida.');
    return $mapped;
}

function wsRenewRead(array $server, string $action, array $params): array
{
    try {
        $response = xuioneHttpGet(wsRenewTransportEndpoint($server), xuioneServerApiKey($server), $action,
            !empty($server['use_proxy']), 6, $params, false, wsR71Transport($server));
    } catch (Throwable $e) {
        throw new RuntimeException("Consulta $action indisponível. Confira a conexão e a configuração do servidor.");
    }
    $json = json_decode($response['body'], true);
    if ($response['status'] !== 200 || !is_array($json)) {
        throw new RuntimeException("Consulta $action inconclusiva (HTTP ".$response['status'].').');
    }
    $status = xuioneApiStatusError($json);
    if ($status !== '') {
        $code = preg_match('/^STATUS_[A-Z0-9_]+$/D', $status) ? $status : 'RESPOSTA_RECUSADA';
        throw new RuntimeException("Consulta $action recusada ($code). Confira o acesso da chave.");
    }
    return $json;
}

// Check every envelope that declares an identity, including data.id + data.item.
function wsRenewItem(array $json, array $expected = [], bool $allowIncomplete = false): array
{
    $row = $json;
    for ($depth = 0; $depth < 8; $depth++) {
        foreach ($expected as $key => $value) {
            if (array_key_exists($key, $row) && ((!is_int($row[$key]) && !is_string($row[$key]))
                || (string)$row[$key] !== $value)) {
                throw new RuntimeException("Identidade divergente no XUI (campo $key).");
            }
        }
        if (array_is_list($row)) {
            if (count($row) !== 1 || !is_array($row[0])) break;
            $row = $row[0];
            continue;
        }
        if (array_key_exists('item', $row)) {
            if (!is_array($row['item'])) break;
            $row = $row['item'];
            continue;
        }
        foreach (['data', 'line', 'package'] as $wrapper) {
            if (isset($row[$wrapper]) && is_array($row[$wrapper])) {
                $row = $row[$wrapper];
                continue 2;
            }
        }
        if (isset($row['id']) || isset($row['line_id'])) return $row;
        break;
    }
    if ($allowIncomplete) return [];
    throw new RuntimeException('O XUI devolveu um registro incompleto ou ambíguo.');
}

function wsRenewReadLine(array $server, string $id, string $username): array
{
    if (!ctype_digit($id) || (int)$id <= 0 || $username === '') {
        throw new RuntimeException('Vínculo local incompleto. Confira a linha antes de sincronizar.');
    }
    $json = wsRenewRead($server, 'get_line', ['id'=>$id]);
    return wsRenewParseLine($json, $id, $username);
}

function wsRenewParseLine(array $json, string $id, string $username): array
{
    $expected = ['id'=>$id, 'line_id'=>$id, 'username'=>$username, 'user'=>$username];
    $row = wsRenewItem($json, $expected);
    if (!isset($row['username']) && !isset($row['user'])) {
        throw new RuntimeException('O XUI não identificou o usuário da linha.');
    }
    $line = xuioneLineRecord(['data'=>$row]);
    if (array_key_exists('disabled',$row)) {
        $line['disabled'] = xuioneTrialFlag($row['disabled']);
    } elseif (array_key_exists('enabled',$row)) {
        $enabled = xuioneTrialFlag($row['enabled']);
        $line['disabled'] = $enabled === null ? null : 1-$enabled;
    }
    if ($line['id'] !== $id || $line['username'] !== $username
        || (isset($row['password'],$row['pass']) && $row['password'] !== $row['pass'])
        || (isset($row['exp_date'],$row['expires_at']) && (string)$row['exp_date'] !== (string)$row['expires_at'])
        || (isset($row['max_connections'],$row['connections']) && (string)$row['max_connections'] !== (string)$row['connections'])
        || (isset($row['package_id'],$row['package']) && (string)$row['package_id'] !== (string)$row['package'])
        || (isset($row['disabled'],$row['enabled']) && (xuioneTrialFlag($row['disabled'])===null
            || xuioneTrialFlag($row['enabled'])===null || xuioneTrialFlag($row['disabled'])===xuioneTrialFlag($row['enabled'])))
        || (isset($row['is_trial'],$row['trial']) && xuioneTrialFlag($row['trial']) !== $line['is_trial'])) {
        throw new RuntimeException('Identidade ou indicadores contraditórios em get_line.');
    }
    if (isset($row['pass']) && !isset($row['password'])) $row['password'] = $line['password'];
    $line['row'] = $row;
    return $line;
}

function wsRenewLocate(array $server, string $username): string
{
    if ($username === '') throw new RuntimeException('Usuário local ausente.');
    $ids = [];
    $pages = [];
    for ($start=0; $start<10000; $start+=50) {
        $json = wsRenewRead($server, 'get_lines', [
            'start'=>$start,'limit'=>50,'search'=>$username,'search[value]'=>$username,
            'show_columns'=>'id,username',
        ]);
        $rows = $json['data']['rows'] ?? $json['rows'] ?? $json['data'] ?? $json;
        if (!is_array($rows) || !array_is_list($rows)) break;
        $signature = hash('sha256', serialize($rows));
        if (isset($pages[$signature])) break;
        $pages[$signature] = true;
        foreach ($rows as $r) {
            if (!is_array($r) || !isset($r['username'], $r['id']) || !ctype_digit((string)$r['id'])) {
                throw new RuntimeException('Busca por usuário incompleta.');
            }
            if ((string)$r['username'] === $username) $ids[(string)$r['id']] = true;
        }
        $total = $json['recordsFiltered'] ?? $json['data']['recordsFiltered'] ?? null;
        if ($total !== null && !ctype_digit((string)$total)) break;
        // Some panels report the current page size in recordsFiltered.
        if (count($rows)<50 && ($total === null || $start+count($rows)>=(int)$total)) {
            if (count($ids) !== 1) throw new RuntimeException(count($ids)
                ? 'Usuário duplicado no XUI. Confira os IDs no servidor.'
                : 'Usuário não localizado entre as linhas visíveis desta chave no XUI.');
            return (string)array_key_first($ids);
        }
        if (count($rows)!==50) break;
    }
    throw new RuntimeException('Busca por usuário inconclusiva. Confira paginação e permissões no XUI.');
}

function wsRenewExpiry(array $server, array $plan, int $base, bool $endOfDay): int
{
    $tz = new DateTimeZone($server['timezone'] ?: date_default_timezone_get());
    $date = (new DateTimeImmutable('@'.max(time(),$base)))->setTimezone($tz);
    $unit = $plan['duration_unit'];
    $n = (int)$plan['duration_value'];
    if ($n<1 || !in_array($unit,['minutes','hours','days','months','years'],true)) {
        throw new RuntimeException('Duração do plano inválida.');
    }
    if (in_array($unit,['months','years'],true)) {
        $day = (int)$date->format('j');
        $date = $date->modify('first day of this month')->modify("+$n $unit");
        $date = $date->setDate((int)$date->format('Y'), (int)$date->format('n'), min($day,(int)$date->format('t')));
    } else {
        $date = $date->modify("+$n $unit");
    }
    if ($endOfDay && in_array($unit,['days','months','years'],true)) $date = $date->setTime(23,59);
    $format = wsRenewProfile($server)['expiry_format'];
    $wire = $date->format($format);
    $expiry = wsRenewEpoch($server,$wire);
    if ($expiry <= $base || $expiry <= time()) {
        throw new RuntimeException('O prazo não avança na precisão de data configurada.');
    }
    return $expiry;
}

// Compare fields not purchased by the renewal, without storing the API password in the journal.
function wsRenewPreserved(array $row): array
{
    $result = [];
    foreach (['password','member_id','disabled','enabled','admin_enabled','allowed_outputs','allowed_ips','allowed_ua',
        'is_restreamer','is_isplock','bypass_ua','admin_notes','reseller_notes'] as $key) {
        if (!array_key_exists($key,$row)) continue;
        $v = $row[$key];
        if ($key === 'allowed_outputs') $v = xuioneCat146Ids($v);
        $result[$key] = hash('sha256', is_array($v) ? json_encode($v,JSON_THROW_ON_ERROR) : (string)$v);
    }
    return $result;
}

function wsRenewAccessIds(array $row, string $key): array
{
    $ids = xuioneCat146Ids($row[$key] ?? null);
    if (!$ids) throw new RuntimeException("A linha não tem uma lista confirmada para $key.");
    return $ids;
}

function wsRenewBouquets(array $server, array $line, string $package, int $trial): array
{
    $current = wsRenewAccessIds($line['row'], 'bouquet');
    if ($line['package_id'] === $package && $line['is_trial'] === $trial) return $current;

    $action = $trial ? 'get_package_trial' : 'get_package';
    $row = wsRenewItem(wsRenewRead($server,$action,['id'=>$package]), ['id'=>$package]);
    if ((string)($row['id'] ?? '') !== $package) throw new RuntimeException('Identidade do pacote divergente.');
    $outputs = wsRenewAccessIds($line['row'], 'allowed_outputs');
    $formats = $row['output_formats'] ?? null;
    if ($formats === null && $trial) {
        $details = wsRenewItem(wsRenewRead($server,'get_package',['id'=>$package]), ['id'=>$package]);
        if ((string)($details['id'] ?? '') !== $package) throw new RuntimeException('Identidade do pacote divergente.');
        $formats = $details['output_formats'] ?? null;
    }
    if ($formats === null || array_diff($outputs, xuioneCat146Ids($formats))) {
        throw new RuntimeException('O novo pacote não autoriza todos os formatos de saída atuais.');
    }
    $ids = xuioneCat146Ids($row['bouquets'] ?? $row['bouquet'] ?? $row['bouquets_selected'] ?? $row['bouquet_ids'] ?? null);
    if (!$ids) throw new RuntimeException('O pacote de destino não informou bouquets.');
    $conversion = $line['is_trial'] === 1 && $trial === 0;
    if ($line['package_id'] !== $package && !$conversion) return $ids;
    if (array_diff($current, $ids)) throw new RuntimeException('O pacote de destino não preserva os bouquets da linha.');
    return $current;
}

function wsRenewWire(array $server, int $expiry): array
{
    $profile = wsRenewProfile($server);
    $zone = new DateTimeZone($server['timezone'] ?: date_default_timezone_get());
    $date = (new DateTimeImmutable('@'.$expiry))->setTimezone($zone);
    $wire = $date->format($profile['expiry_format']);
    if (wsRenewEpoch($server,$wire) !== $expiry) throw new RuntimeException('Vencimento incompatível com o perfil de edição.');
    return ['exp_date'=>$wire, 'timezone'=>$zone->getName(), 'expiry_format'=>$profile['expiry_format'],
        'package_field'=>$profile['package_field']];
}

// The operator supplies only the trial controls observed for this build.
// Credentials always come from the validated local binding, also on 3/2.
function wsRenewFields(array $server, array $intent, array $target, string $user, string $password, array $controls): array
{
    $wire = wsRenewWire($server,(int)$intent['expiry']);
    if (isset($target['wire']) && $wire !== $target['wire']) {
        throw new RuntimeException('Perfil de data ou pacote mudou desde a intenção.');
    }
    if ($user === '' || $password === '' || $target['username'] !== $user) {
        throw new RuntimeException('Credenciais originais indisponíveis.');
    }
    return [
        'id'=>$intent['remote'], $wire['package_field']=>$target['package'],
        'exp_date'=>$wire['exp_date'], 'max_connections'=>$target['connections'],
        'bouquets_selected'=>json_encode($target['bouquets'],JSON_THROW_ON_ERROR),
        'access_output'=>$target['outputs'], 'username'=>$user, 'password'=>$password,
    ] + $controls;
}

function wsRenewPostFields(array $server, array $fields): void
{
    if (($fields['username'] ?? '')==='' || ($fields['password'] ?? '')==='') throw new RuntimeException('Edição exige ambas as credenciais.');
    wsRenewSendEdit($server,$fields,['username'=>$fields['username'],'user'=>$fields['username']]);
}

function wsRenewSendEdit(array $server,array $fields,array $expectedUser): void
{
    $response = xuioneHttpPost(wsRenewTransportEndpoint($server),xuioneServerApiKey($server),'edit_line',
        $fields,!empty($server['use_proxy']),10,false,wsR71Transport($server));
    $json = json_decode($response['body'],true);
    $status = is_array($json) ? ($json['status'] ?? '') : '';
    if ($response['status'] === 200 && in_array($status,['STATUS_INVALID_DATE','STATUS_NO_PERMISSIONS','STATUS_INSUFFICIENT_CREDITS'],true)) {
        throw new DomainException("edit_line recusado ($status).");
    }
    if (is_array($json)) {
        wsRenewItem($json,['id'=>(string)$fields['id'], 'line_id'=>(string)$fields['id']] + $expectedUser,true);
    }
    if ($response['status'] !== 200 || !is_array($json) || xuioneApiStatusError($json) !== ''
        || !(in_array($status,['STATUS_SUCCESS','SUCCESS','OK'],true) || ($json['result'] ?? null) === true)) {
        throw new RuntimeException('Resposta de edit_line inconclusiva. Use Sincronizar para conferir.');
    }
}

function wsRenewDifferences(array $server, array $line, array $intent, array $target): array
{
    $checks = [
        'pacote'=>$line['package_id'] === $target['package'],
        'conexões'=>$line['max_connections'] === $target['connections'],
        'teste/pago'=>$line['is_trial'] === $target['trial'],
        'vencimento'=>wsRenewEpoch($server,$line['exp_date']) === (int)$intent['expiry'],
        'bouquets'=>!empty($target['bouquets']) && isset($line['row']['bouquet'])
            && xuioneCat146Ids($line['row']['bouquet']) === $target['bouquets'],
        'saídas'=>!empty($target['outputs']) && isset($line['row']['allowed_outputs'])
            && xuioneCat146Ids($line['row']['allowed_outputs']) === $target['outputs'],
        'proprietário'=>isset($target['preserve']['member_id']) && (int)($line['row']['member_id'] ?? 0) > 0,
    ];
    $after = wsRenewPreserved($line['row']);
    foreach ($target['preserve'] as $k=>$hash) $checks[$k] = ($after[$k] ?? null) === $hash;
    return array_keys($checks,false,true);
}
