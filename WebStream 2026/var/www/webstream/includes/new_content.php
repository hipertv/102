<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/resellers.php';
require_once __DIR__ . '/xuione_api.php';

function panelNewContentEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS new_content_server_cache (
        server_id INTEGER PRIMARY KEY,
        fetched_at TEXT NOT NULL DEFAULT '',
        last_error TEXT NOT NULL DEFAULT ''
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS new_content_items (
        server_id INTEGER NOT NULL,
        content_type TEXT NOT NULL,
        remote_key TEXT NOT NULL,
        name TEXT NOT NULL DEFAULT '',
        icon TEXT NOT NULL DEFAULT '',
        category TEXT NOT NULL DEFAULT '',
        remote_added_at TEXT NOT NULL DEFAULT '',
        first_seen_at TEXT NOT NULL,
        last_seen_at TEXT NOT NULL,
        raw_json TEXT NOT NULL DEFAULT '{}',
        PRIMARY KEY(server_id, content_type, remote_key)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_new_content_seen ON new_content_items(server_id, first_seen_at DESC)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_new_content_remote_date ON new_content_items(server_id, remote_added_at DESC)");
    $done = true;
}

function panelNewContentAccessibleServers(array $user): array
{
    $db = panelDb();
    if (panelIsSuperAdmin($user)) {
        return $db->query("SELECT * FROM servers WHERE tenant_id=:tenant_id AND status='active' ORDER BY sort_order,id")->fetchAll() ?: [];
    }
    $rid = (int)($user['account_id'] ?? 0);
    if ($rid <= 0) return [];
    $ids = resellerAccessibleServerIds($rid);
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT * FROM servers WHERE tenant_id=:tenant_id AND status='active' AND id IN ($ph) ORDER BY sort_order,id");
    foreach ($ids as $i=>$id) $st->bindValue($i+1, $id, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll() ?: [];
}

function panelNewContentCanAccessServer(array $user, int $serverId): bool
{
    if ($serverId <= 0) return false;
    if (panelIsSuperAdmin($user)) {
        $st = panelDb()->prepare("SELECT 1 FROM servers WHERE id=:id AND status='active' LIMIT 1");
        $st->execute([':id'=>$serverId]);
        return (bool)$st->fetchColumn();
    }
    return resellerCanAccessServer((int)($user['account_id'] ?? 0), $serverId);
}

function panelNewContentExtractRows(array $json): array
{
    $candidates = [$json];
    foreach (['data','rows','items','result','results','streams','movies','series'] as $key) {
        if (isset($json[$key]) && is_array($json[$key])) $candidates[] = $json[$key];
    }
    foreach ($candidates as $candidate) {
        if (array_is_list($candidate)) return array_values(array_filter($candidate, 'is_array'));
        foreach (['data','rows','items','results'] as $inner) {
            if (isset($candidate[$inner]) && is_array($candidate[$inner]) && array_is_list($candidate[$inner])) {
                return array_values(array_filter($candidate[$inner], 'is_array'));
            }
        }
    }
    return [];
}

function panelNewContentTimestamp($value): int
{
    if (is_numeric($value)) {
        $n = (int)$value;
        if ($n > 20000000000) $n = (int)floor($n/1000);
        if ($n > 946684800 && $n < 4102444800) return $n;
        return 0;
    }
    $s = trim((string)$value);
    if ($s === '') return 0;
    $t = strtotime($s);
    return $t === false ? 0 : $t;
}

function panelNewContentAddedAt(array $row): string
{
    foreach (['date_added','added','added_at','created_at','created','create_date','created_date','created_timestamp','inserted_at'] as $key) {
        if (!array_key_exists($key, $row)) continue;
        $ts = panelNewContentTimestamp($row[$key]);
        if ($ts > 0) return date('Y-m-d H:i:s', $ts);
    }
    foreach (['updated_at','last_modified','modified_at'] as $key) {
        if (!array_key_exists($key, $row)) continue;
        $ts = panelNewContentTimestamp($row[$key]);
        if ($ts > 0) return date('Y-m-d H:i:s', $ts);
    }
    return '';
}

function panelNewContentTextValue(array $row, array $keys): string
{
    foreach ($keys as $key) {
        if (!array_key_exists($key, $row)) continue;
        $value = $row[$key];
        if (is_scalar($value)) {
            $s = trim((string)$value);
            if ($s !== '') return $s;
        }
    }
    return '';
}

function panelNewContentRemoteKey(array $row, string $type, int $index): string
{
    $id = panelNewContentTextValue($row, ['id','stream_id','series_id','movie_id','channel_id']);
    if ($id !== '') return $id;
    $name = panelNewContentTextValue($row, ['name','title','stream_display_name','series_name']);
    if ($name !== '') return substr(hash('sha256', $type . '|' . $name), 0, 32);
    return 'row-' . $index;
}

function panelNewContentNormalize(array $row, string $type, int $index): ?array
{
    $name = panelNewContentTextValue($row, ['name','title','stream_display_name','series_name','movie_name']);
    if ($name === '') return null;
    $icon = panelNewContentTextValue($row, ['stream_icon','icon','cover','cover_big','poster','image','logo']);
    $category = panelNewContentTextValue($row, ['category_name','category','group_name','genre','bouquet_name']);
    return [
        'remote_key'=>panelNewContentRemoteKey($row,$type,$index),
        'name'=>$name,
        'icon'=>$icon,
        'category'=>$category,
        'remote_added_at'=>panelNewContentAddedAt($row),
        'raw_json'=>json_encode($row, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}',
    ];
}

function panelNewContentFetchServer(array $server, bool $force=false): array
{
    panelNewContentEnsureSchema();
    $db = panelDb();
    $serverId = (int)$server['id'];
    $st = $db->prepare('SELECT fetched_at,last_error FROM new_content_server_cache WHERE server_id=:id LIMIT 1');
    $st->execute([':id'=>$serverId]);
    $cache = $st->fetch() ?: [];
    $lastTs = strtotime((string)($cache['fetched_at'] ?? '')) ?: 0;
    if (!$force && $lastTs > 0 && (time()-$lastTs) < 600) {
        return ['cached'=>true,'fetched_at'=>(string)$cache['fetched_at'],'error'=>(string)($cache['last_error']??'')];
    }

    $now = date('Y-m-d H:i:s');
    $endpoint = xuioneServerEndpoint($server);
    $apiKey = xuioneServerApiKey($server);
    $actions = [
        'channels'=>['action'=>'get_streams','label'=>'CANAIS'],
        'movies'=>['action'=>'get_movies','label'=>'FILMES'],
        'series'=>['action'=>'get_series_list','label'=>'SÉRIES'],
    ];
    $errors = [];
    $upsert = $db->prepare("INSERT INTO new_content_items(
        server_id,content_type,remote_key,name,icon,category,remote_added_at,first_seen_at,last_seen_at,raw_json
    ) VALUES(:server,:type,:key,:name,:icon,:category,:remote_added,:first_seen,:last_seen,:raw)
    ON CONFLICT(server_id,content_type,remote_key) DO UPDATE SET
        name=excluded.name,icon=excluded.icon,category=excluded.category,
        remote_added_at=CASE WHEN excluded.remote_added_at<>'' THEN excluded.remote_added_at ELSE new_content_items.remote_added_at END,
        last_seen_at=excluded.last_seen_at,raw_json=excluded.raw_json");

    foreach ($actions as $type=>$cfg) {
        try {
            $response = xuioneHttpGet($endpoint,$apiKey,(string)$cfg['action'],!empty($server['use_proxy']),12,['limit'=>500]);
            $json = xuioneDecodeJsonResponse($response,(string)$cfg['action']);
            $statusError = xuioneApiStatusError($json);
            if ($statusError !== '') throw new RuntimeException((string)$cfg['action'] . ' retornou ' . $statusError);
            $rows = panelNewContentExtractRows($json);
            foreach ($rows as $i=>$row) {
                $item = panelNewContentNormalize($row,$type,$i);
                if (!$item) continue;
                $upsert->execute([
                    ':server'=>$serverId, ':type'=>$type, ':key'=>$item['remote_key'], ':name'=>$item['name'],
                    ':icon'=>$item['icon'], ':category'=>$item['category'], ':remote_added'=>$item['remote_added_at'],
                    ':first_seen'=>$now, ':last_seen'=>$now, ':raw'=>$item['raw_json'],
                ]);
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }

    $errorText = implode(' | ', array_values(array_unique($errors)));
    $db->prepare("INSERT INTO new_content_server_cache(server_id,fetched_at,last_error) VALUES(:id,:at,:err)
        ON CONFLICT(server_id) DO UPDATE SET fetched_at=excluded.fetched_at,last_error=excluded.last_error")
        ->execute([':id'=>$serverId,':at'=>$now,':err'=>$errorText]);
    return ['cached'=>false,'fetched_at'=>$now,'error'=>$errorText];
}

function panelNewContentPeriodStart(string $period): string
{
    $today = new DateTimeImmutable('today');
    return match ($period) {
        'today' => $today->format('Y-m-d H:i:s'),
        '7' => $today->modify('-6 days')->format('Y-m-d H:i:s'),
        default => $today->modify('-2 days')->format('Y-m-d H:i:s'),
    };
}

function panelNewContentRows(int $serverId, string $period='3'): array
{
    panelNewContentEnsureSchema();
    $start = panelNewContentPeriodStart($period);
    $st = panelDb()->prepare("SELECT *,
        CASE WHEN remote_added_at<>'' THEN remote_added_at ELSE first_seen_at END AS effective_added_at
        FROM new_content_items
        WHERE server_id=:server
          AND (CASE WHEN remote_added_at<>'' THEN remote_added_at ELSE first_seen_at END) >= :start
        ORDER BY effective_added_at DESC, content_type ASC, name COLLATE NOCASE ASC
        LIMIT 1000");
    $st->execute([':server'=>$serverId,':start'=>$start]);
    return $st->fetchAll() ?: [];
}
