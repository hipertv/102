<?php
declare(strict_types=1);

require_once __DIR__ . '/live_connections.php';

/** Apenas o cadastro deste painel/ramo define quais clientes entram no resumo. */
function wsDashboardClientTime(mixed $value): int
{
    $value = trim((string)$value);
    if ($value === '' || str_contains($value, "\0")) return 0;
    if (ctype_digit($value)) {
        $limit = (string)PHP_INT_MAX;
        $digits = ltrim($value, '0');
        if ($digits === '') return 0;
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) return 0;
        $number = (int)$digits;
        return $number > 20000000000 ? (int)floor($number / 1000) : $number;
    }
    foreach (['!Y-m-d H:i:s', '!Y-m-d'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && ($errors === false || (!$errors['warning_count'] && !$errors['error_count']))) return $date->getTimestamp();
    }
    return 0;
}

/** Não transforma JSON sem uma lista reconhecida em zero conexões. */
function wsDashboardFetchLiveRows(array $server): array
{
    $response = xuioneHttpGet(xuioneServerEndpoint($server), xuioneServerApiKey($server),
        'live_connections', !empty($server['use_proxy']), 5);
    $json = xuioneDecodeJsonResponse($response, 'live_connections');
    if (xuioneApiStatusError($json) !== '') throw new RuntimeException('Consulta de conexões recusada pelo servidor.');
    // Preserve JSON's distinction between [] (confirmed empty) and {}.
    $shape = json_decode((string)$response['body']);
    $list = is_array($shape) ? $shape : null;
    if (is_object($shape)) {
        foreach (['data','rows','items','connections','live_connections','result'] as $key) {
            $candidate = $shape->$key ?? null;
            if (is_array($candidate)) { $list = $candidate; break; }
            if (!is_object($candidate)) continue;
            foreach (['data','rows','items'] as $inner) {
                if (isset($candidate->$inner) && is_array($candidate->$inner)) { $list = $candidate->$inner; break 2; }
            }
        }
    }
    if ($list === null) throw new RuntimeException('O servidor não informou a lista de conexões.');
    foreach ($list as $row) if (!is_object($row) && !is_array($row)) throw new RuntimeException('Lista de conexões inválida.');
    $rows = panelLiveExtractRows($json);
    $total = $json['recordsFiltered'] ?? $json['recordsTotal'] ?? null;
    if ($total !== null && (!is_numeric($total) || (int)$total > count($rows))) {
        throw new RuntimeException('O servidor informou apenas parte das conexões.');
    }
    return $rows;
}

function wsDashboardClientMetrics(array $user, ?callable $fetchLive = null, ?int $now = null): array
{
    if (!in_array((string)($user['account_type'] ?? ''), ['super_admin','reseller'], true) || (int)($user['account_id'] ?? 0) <= 0) throw new RuntimeException('Sessão inválida.');
    panelEnsureClientOwnershipSchema();
    $now ??= time();
    $fetchLive ??= 'wsDashboardFetchLiveRows';
    $db = panelDb();
    $empty = ['active'=>0,'inactive'=>0,'total'=>0,'connections'=>0];
    $stats = ['own'=>$empty,'sub'=>$empty,'total'=>$empty,'new_30_days'=>0,
        'expiring_window'=>0,'expiring_clients'=>[],
        'new_clients_chart'=>['labels'=>[],'current'=>array_fill(0,30,0),'previous'=>array_fill(0,30,0)]];
    $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0,0);
    $currentStart = $today->modify('-29 days');
    $previousStart = $today->modify('-59 days');
    for ($i=0;$i<30;$i++) $stats['new_clients_chart']['labels'][] = $currentStart->modify('+'.$i.' days')->format('d/m');
    $where = ["COALESCE(c.is_test,0)=0", "c.status<>'deleted'"];
    $params = [];
    panelClientAppendScope($where, $params, 'c', $user, 'dashboard_scope');
    $query = $db->prepare('SELECT c.id,c.server_id,c.remote_line_id,c.username,c.reseller_id,c.reseller_name,c.status,c.expires_at,c.created_at FROM clients c WHERE '.implode(' AND ', $where));
    $query->execute($params);
    $clients = $query->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $ownId = panelIsSuperAdmin($user) ? 0 : (int)$user['account_id'];
    $ownName = panelLiveLower(trim((string)($user['username'] ?? '')));
    $groups = [];
    foreach ($clients as $client) {
        $owner = (int)($client['reseller_id'] ?? 0);
        $name = panelLiveLower(trim((string)($client['reseller_name'] ?? '')));
        $key = $ownId === 0 ? ($owner > 0 ? 'sub' : 'own') :
            (($owner === $ownId || ($owner === 0 && $name === $ownName)) ? 'own' : 'sub');
        $expiryRaw = trim((string)($client['expires_at'] ?? ''));
        $expiry = wsDashboardClientTime($expiryRaw);
        $active = (string)$client['status'] === 'active' && ($expiryRaw === '' || ($expiry > $now));
        $stats[$key]['total']++;
        $stats[$key][$active ? 'active' : 'inactive']++;
        $serverId = (int)$client['server_id'];
        $groups[$serverId][(int)$client['id']] = $key;
        $created = wsDashboardClientTime($client['created_at']);
        if ($created >= $previousStart->getTimestamp() && $created <= $now) {
            $createdDay = (new DateTimeImmutable('@'.$created))->setTimezone($today->getTimezone())->setTime(0,0);
            $current = $createdDay >= $currentStart;
            $base = $current ? $currentStart : $previousStart;
            $index = (int)$base->diff($createdDay)->format('%a');
            if ($index < 30) {
                $stats['new_clients_chart'][$current ? 'current' : 'previous'][$index]++;
                if ($current) $stats['new_30_days']++;
            }
        }
        if ($expiry >= $now - 7*86400 && $expiry <= $now + 7*86400) {
            $stats['expiring_window']++;
            $stats['expiring_clients'][] = ['username'=>(string)$client['username'],
                'expires_at'=>date('d/m/Y H:i',$expiry),'expiry_ts'=>$expiry,'status'=>$expiry < $now ? 'Vencido' : 'A vencer'];
        }
    }
    $servers = [];
    foreach (panelLiveAccessibleServers($user) as $server) $servers[(int)$server['id']] = $server;
    $ok = 0;
    $errors = [];
    $started = microtime(true);
    foreach ($groups as $serverId=>$allowed) {
        try {
            if (!isset($servers[$serverId]) || microtime(true)-$started > 22) throw new RuntimeException('Conexões indisponíveis.');
            // Resolve a identidade contra todo o cadastro do tenant antes de
            // aplicar o ramo visível; nomes duplicados nunca cruzam revendas.
            $q = $db->prepare("SELECT id,remote_line_id,username FROM clients WHERE server_id=? AND status<>'deleted'");
            $q->execute([$serverId]);
            $byRemote = $byName = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $remote = trim((string)$row['remote_line_id']);
                $name = panelLiveLower(trim((string)$row['username']));
                if ($remote !== '') $byRemote[$remote][] = (int)$row['id'];
                if ($name !== '') $byName[$name][] = (int)$row['id'];
            }
            $seen = [];
            $rows = $fetchLive($servers[$serverId]);
            foreach ($rows as $row) {
                if (!is_array($row)) throw new RuntimeException('Conexão inválida.');
                $remote = trim((string)($row['line_id'] ?? $row['user_id'] ?? ''));
                $name = panelLiveLower(trim((string)($row['username'] ?? $row['user'] ?? '')));
                if ($remote === '' && $name === '') $remote = trim((string)($row['id'] ?? ''));
                if ($remote === '' && $name === '') throw new RuntimeException('Conexão sem identificação.');
                $matches = $remote !== '' ? ($byRemote[$remote] ?? []) : ($byName[$name] ?? []);
                if (count($matches) !== 1) {
                    if (count($matches) > 1 && array_intersect($matches,array_keys($allowed))) throw new RuntimeException('Cliente ambíguo nas conexões.');
                    continue;
                }
                $key = $allowed[$matches[0]] ?? null;
                if ($key === null) continue;
                $connectionId = trim((string)($row['activity_id'] ?? $row['connection_id'] ?? (isset($row['line_id']) || isset($row['user_id']) ? ($row['id'] ?? '') : '')));
                if ($connectionId !== '') {
                    if (isset($seen[$connectionId])) continue;
                    $seen[$connectionId] = true;
                }
                if ($stats[$key]['connections'] !== null) $stats[$key]['connections']++;
            }
            $ok++;
        } catch (Throwable $e) {
            foreach (array_unique(array_values($allowed)) as $key) $stats[$key]['connections'] = null;
            $errors[] = ['server_id'=>$serverId,'error'=>'Não foi possível confirmar as conexões deste servidor.'];
        }
    }
    foreach (['active','inactive','total'] as $field) $stats['total'][$field] = $stats['own'][$field]+$stats['sub'][$field];
    $stats['total']['connections'] = $stats['own']['connections'] === null || $stats['sub']['connections'] === null
        ? null : $stats['own']['connections']+$stats['sub']['connections'];
    usort($stats['expiring_clients'],static fn(array $a,array $b):int=>$a['expiry_ts']<=>$b['expiry_ts']);
    $stats['expiring_clients'] = array_slice($stats['expiring_clients'],0,20);
    foreach ($stats['expiring_clients'] as &$row) unset($row['expiry_ts']);
    unset($row);
    return ['ok'=>true,'stats'=>$stats,'source'=>'panel_registry','connections_source'=>'live_connections',
        'servers'=>['total'=>count($groups),'ok'=>$ok,'errors'=>count($errors),'details'=>$errors],
        'message'=>!$clients ? 'Nenhum cliente cadastrado neste painel.' :
            ($errors ? 'Cadastro do painel atualizado; conexões ao vivo indisponíveis em um ou mais servidores.' : 'Cadastro do painel e conexões ao vivo atualizados.'),
        'generated_at'=>date('Y-m-d H:i:s',$now)];
}
