<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/resellers.php';
require_once __DIR__ . '/client_ownership.php';
require_once __DIR__ . '/xuione_api.php';

function panelLiveAccessibleServers(array $user): array
{
    $db = panelDb();

    if (panelIsSuperAdmin($user)) {
        return $db->query("SELECT * FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")->fetchAll() ?: [];
    }

    $rid = (int)($user['account_id'] ?? 0);
    $ids = resellerAccessibleServerIds($rid);
    if (!$ids) return [];

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT * FROM servers WHERE id IN ($ph) AND status='active' ORDER BY sort_order,id");
    foreach ($ids as $i => $id) $st->bindValue($i + 1, $id, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll() ?: [];
}

function panelLiveCanAccessServer(array $user, int $serverId): bool
{
    if ($serverId <= 0) return false;
    if (panelIsSuperAdmin($user)) {
        $st = panelDb()->prepare("SELECT 1 FROM servers WHERE id=:id AND status='active' LIMIT 1");
        $st->execute([':id'=>$serverId]);
        return (bool)$st->fetchColumn();
    }
    return resellerCanAccessServer((int)($user['account_id'] ?? 0), $serverId);
}

function panelLiveExtractRows(array $json): array
{
    foreach (['data','rows','items','connections','live_connections','result'] as $key) {
        if (isset($json[$key]) && is_array($json[$key])) {
            $candidate = $json[$key];
            if (array_is_list($candidate)) return array_values(array_filter($candidate, 'is_array'));
            foreach (['data','rows','items'] as $inner) {
                if (isset($candidate[$inner]) && is_array($candidate[$inner]) && array_is_list($candidate[$inner])) {
                    return array_values(array_filter($candidate[$inner], 'is_array'));
                }
            }
        }
    }
    if (array_is_list($json)) return array_values(array_filter($json, 'is_array'));
    return [];
}

function panelLiveFetchRemote(array $server): array
{
    $response = xuioneHttpGet(
        xuioneServerEndpoint($server),
        xuioneServerApiKey($server),
        'live_connections',
        !empty($server['use_proxy']),
        8
    );
    $json = xuioneDecodeJsonResponse($response, 'live_connections');
    $statusError = xuioneApiStatusError($json);
    if ($statusError !== '') {
        throw new RuntimeException('live_connections retornou ' . $statusError . '.');
    }
    return panelLiveExtractRows($json);
}

function panelLiveTimestamp($value): int
{
    if (is_numeric($value)) {
        $n = (int)$value;
        if ($n > 20000000000) $n = (int)floor($n / 1000);
        return $n > 0 ? $n : 0;
    }
    $s = trim((string)$value);
    if ($s === '') return 0;
    $t = strtotime($s);
    return $t !== false ? $t : 0;
}

function panelLiveLower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function panelLiveCountryFlag(string $code): string
{
    $code = strtoupper(trim($code));
    if (!preg_match('/^[A-Z]{2}$/', $code) || !function_exists('mb_chr')) return $code !== '' ? $code : '●';
    $out = '';
    foreach (str_split($code) as $char) {
        $out .= mb_chr(127397 + ord($char), 'UTF-8');
    }
    return $out;
}

function panelLiveBuildRows(array $user, int $serverId, string $search = ''): array
{
    panelEnsureClientOwnershipSchema();
    if (!panelLiveCanAccessServer($user, $serverId)) {
        throw new RuntimeException('Você não tem acesso a este servidor.');
    }
    $server = panelGetServer($serverId);
    if (!$server) throw new RuntimeException('Servidor não encontrado.');

    $where = ['c.server_id=:server'];
    $params = [':server'=>$serverId];
    panelClientAppendScope($where, $params, 'c', $user, 'live_scope');
    $st = panelDb()->prepare('SELECT c.id,c.remote_line_id,c.username,c.connections,c.reseller_id,c.reseller_name FROM clients c WHERE ' . implode(' AND ', $where));
    $st->execute($params);
    $clients = $st->fetchAll() ?: [];

    $byRemote = [];
    $byUser = [];
    foreach ($clients as $client) {
        $rid = trim((string)($client['remote_line_id'] ?? ''));
        if ($rid !== '') $byRemote[$rid][] = $client;
        $key = panelLiveLower(trim((string)$client['username']));
        if ($key !== '') $byUser[$key][] = $client;
    }

    $remoteRows = panelLiveFetchRemote($server);
    $grouped = [];
    foreach ($remoteRows as $row) {
        $lineId = trim((string)($row['line_id'] ?? $row['id'] ?? $row['user_id'] ?? ''));
        $username = trim((string)($row['username'] ?? $row['user'] ?? ''));
        $matches = $lineId !== '' ? ($byRemote[$lineId] ?? []) : [];
        if (!$matches && $username !== '') {
            $matches = $byUser[panelLiveLower($username)] ?? [];
        }
        if (count($matches) !== 1) continue; // evita cruzar ramos em usuários ambíguos
        $client = $matches[0];
        $cid = (int)$client['id'];

        $started = panelLiveTimestamp($row['date_start'] ?? $row['started_at'] ?? $row['start_time'] ?? $row['created_at'] ?? 0);
        $content = trim((string)($row['stream_name'] ?? $row['channel_name'] ?? $row['content'] ?? $row['watching'] ?? ''));
        if ($content === '') {
            $streamId = trim((string)($row['stream_id'] ?? ''));
            $content = $streamId !== '' && $streamId !== '0' ? 'Stream #' . $streamId : 'Não informado';
        }
        $device = trim((string)($row['user_agent'] ?? $row['device'] ?? $row['device_name'] ?? $row['container'] ?? ''));
        if ($device === '') $device = 'Não informado';
        $country = trim((string)($row['geoip_country_code'] ?? $row['country_code'] ?? $row['country'] ?? ''));

        if (!isset($grouped[$cid])) {
            $grouped[$cid] = [
                'client_id'=>$cid,
                'username'=>(string)$client['username'],
                'reseller'=>(string)$client['reseller_name'],
                'active_connections'=>0,
                'max_connections'=>max(1,(int)$client['connections']),
                'watching'=>$content,
                'started_at'=>$started,
                'device'=>$device,
                'ip'=>(string)($row['user_ip'] ?? $row['ip'] ?? ''),
                'country'=>$country,
                'flag'=>panelLiveCountryFlag($country),
            ];
        }
        $grouped[$cid]['active_connections']++;
        if ($started > ($grouped[$cid]['started_at'] ?? 0)) {
            $grouped[$cid]['started_at'] = $started;
            $grouped[$cid]['watching'] = $content;
            $grouped[$cid]['device'] = $device;
            $grouped[$cid]['ip'] = (string)($row['user_ip'] ?? $row['ip'] ?? '');
            $grouped[$cid]['country'] = $country;
            $grouped[$cid]['flag'] = panelLiveCountryFlag($country);
        }
    }

    $rows = array_values($grouped);
    $search = panelLiveLower(trim($search));
    if ($search !== '') {
        $rows = array_values(array_filter($rows, static function(array $row) use ($search): bool {
            $hay = panelLiveLower(implode(' ', [
                (string)$row['username'], (string)$row['reseller'], (string)$row['watching'],
                (string)$row['device'], (string)$row['ip']
            ]));
            return str_contains($hay, $search);
        }));
    }

    usort($rows, static fn(array $a, array $b): int => (($b['started_at'] ?? 0) <=> ($a['started_at'] ?? 0)));
    foreach ($rows as &$row) {
        $start = (int)($row['started_at'] ?? 0);
        $row['elapsed_seconds'] = $start > 0 ? max(0, time() - $start) : 0;
        $row['started_at_text'] = $start > 0 ? date('d/m/Y H:i:s', $start) : '-';
    }
    unset($row);
    return $rows;
}
