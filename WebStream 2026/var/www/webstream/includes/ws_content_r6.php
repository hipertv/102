<?php
declare(strict_types=1);
/** WebStream R6 - módulo incremental de conteúdo. NÃO dispara campanhas automaticamente. */
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/ws_core.php';

function wsR6Clip(string $value,int $max): string {
    return function_exists('mb_substr') ? mb_substr($value,0,$max,'UTF-8') : substr($value,0,$max);
}
function wsR6Len(string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value,'UTF-8') : strlen($value);
}
function wsR6Upper(string $value): string {
    return function_exists('mb_strtoupper') ? mb_strtoupper($value,'UTF-8') : strtoupper($value);
}
function wsR6Kinds(): array {
    return ['jogos'=>'Jogos do Dia','tabela'=>'Tabela de Pontuação','placar'=>'Placar do Dia','ufc'=>'UFC','filmes_series'=>'Indicações de Filmes e Séries'];
}
function wsR6Schema(): void {
    static $done = false;
    if ($done) return;
    $db=panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r6_global (
        id INTEGER PRIMARY KEY CHECK(id=1), api_key_enc TEXT NOT NULL DEFAULT '',
        season INTEGER NOT NULL DEFAULT 2026, league_ids_json TEXT NOT NULL DEFAULT '[]',
        schedule_json TEXT NOT NULL DEFAULT '[\"09:00\",\"18:00\"]',
        timezone TEXT NOT NULL DEFAULT 'America/Sao_Paulo', updated_at INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec('INSERT OR IGNORE INTO ws_r6_global(id) VALUES(1)');
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r6_profiles (
        tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL,
        settings_json TEXT NOT NULL DEFAULT '{}', campaign_json TEXT NOT NULL DEFAULT '{}',
        updated_at INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY(tenant_id,actor_type,actor_id)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r6_destinations (
        tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL,
        channel TEXT NOT NULL CHECK(channel IN ('whatsapp','telegram')),
        remote_id TEXT NOT NULL, label TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 0,
        verified INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY(tenant_id,actor_type,actor_id,channel,remote_id)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_r6_media (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL,
        kind TEXT NOT NULL, relative_path TEXT NOT NULL, mime TEXT NOT NULL,
        created_at INTEGER NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS ws_r6_media_actor ON ws_r6_media(tenant_id,actor_type,actor_id,kind)');
    $done=true;
}
function wsR6Actor(?array $user=null): array {
    $user??=panelRequireLogin(true);
    $tenant=whiteLabelCurrentTenantId();
    if($tenant<0) throw new RuntimeException('Painel inválido.');
    return ['tenant_id'=>(int)$tenant,'actor_type'=>panelIsSuperAdmin($user)?'super_admin':'reseller','actor_id'=>(int)$user['account_id']];
}
function wsR6Bind(array $actor): array {
    return [':tenant'=>(int)$actor['tenant_id'],':type'=>(string)$actor['actor_type'],':actor'=>(int)$actor['actor_id']];
}
function wsR6Global(): array {
    wsR6Schema();
    $row=panelDb()->query('SELECT * FROM ws_r6_global WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    return is_array($row)?$row:[];
}
function wsR6Profile(array $actor): array {
    wsR6Schema();
    $s=panelDb()->prepare('SELECT settings_json,campaign_json FROM ws_r6_profiles WHERE tenant_id=:tenant AND actor_type=:type AND actor_id=:actor');
    $s->execute(wsR6Bind($actor));
    $row=$s->fetch(PDO::FETCH_ASSOC)?:[];
    $settings=json_decode((string)($row['settings_json']??'{}'),true);
    $campaign=json_decode((string)($row['campaign_json']??'{}'),true);
    return ['settings'=>is_array($settings)?$settings:[], 'campaign'=>is_array($campaign)?$campaign:[]];
}
function wsR6StoreProfile(array $actor,array $profile): void {
    wsR6Schema();
    $s=panelDb()->prepare('INSERT INTO ws_r6_profiles(tenant_id,actor_type,actor_id,settings_json,campaign_json,updated_at) VALUES(:tenant,:type,:actor,:settings,:campaign,:time) ON CONFLICT(tenant_id,actor_type,actor_id) DO UPDATE SET settings_json=excluded.settings_json,campaign_json=excluded.campaign_json,updated_at=excluded.updated_at');
    $s->execute(wsR6Bind($actor)+[':settings'=>json_encode($profile['settings'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),':campaign'=>json_encode($profile['campaign'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),':time'=>time()]);
}
function wsR6Destinations(array $actor): array {
    wsR6Schema();
    $s=panelDb()->prepare('SELECT channel,remote_id,label,enabled,verified FROM ws_r6_destinations WHERE tenant_id=:tenant AND actor_type=:type AND actor_id=:actor ORDER BY label');
    $s->execute(wsR6Bind($actor));
    return $s->fetchAll(PDO::FETCH_ASSOC)?:[];
}
/** Busca só grupos da instância conectada à própria conta, nunca instâncias de outro cliente. */
function wsR6WhatsappGroups(array $actor): array {
    $account=wsAccount($actor);
    if(!$account || wsStatus($actor,true)['state']!=='open')throw new RuntimeException('Conecte o WhatsApp em WhatsApp e avisos.');
    $response=wsEvolution('GET','/group/fetchAllGroups/'.rawurlencode((string)$account['instance_name']).'?getParticipants=false',null,$account);
    $rows=array_is_list($response)?$response:($response['groups']??$response['data']??[]);
    if(!is_array($rows))throw new RuntimeException('Formato de grupos não suportado pela Evolution configurada.');
    $groups=[];
    foreach($rows as $item){
        if(!is_array($item))continue;
        $id=(string)($item['id']??'');
        if(!preg_match('/^[0-9]{5,30}(?:-[0-9]{5,30})?@g\.us$/D',$id))continue;
        $groups[]=['id'=>$id,'label'=>wsR6Clip(trim((string)($item['subject']??'Grupo WhatsApp')),120),'size'=>max(0,(int)($item['size']??0))];
        if(count($groups)>=300)break;
    }
    return $groups;
}
function wsR6FilePath(array $actor,string $kind): ?string {
    $profile=wsR6Profile($actor);
    $path=(string)($profile['settings'][$kind]['logo']??'');
    if(!preg_match('~^assets/uploads/ws-r6/t[0-9]+/[a-f0-9]{32}\.(png|jpg|webp)$~D',$path))return null;
    $root=realpath(dirname(__DIR__));
    $full=realpath(dirname(__DIR__).'/'.$path);
    if(!$full || !$root || !str_starts_with($full,$root.DIRECTORY_SEPARATOR) || !is_file($full))return null;
    return $path;
}
function wsR6ApiFootballPreview(int $league,int $season,string $date): array {
    $global=wsR6Global();
    $allowed=json_decode((string)$global['league_ids_json'],true);
    if(!is_array($allowed) || !in_array($league,array_map('intval',$allowed),true))throw new RuntimeException('Liga não habilitada pelo Superadmin.');
    if(!preg_match('/^20[0-9]{2}$/D',(string)$season)||$season!==(int)$global['season'])throw new RuntimeException('Temporada não autorizada.');
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$dt || $dt->format('Y-m-d')!==$date)throw new RuntimeException('Data inválida.');
    $key=panelDecryptSecret((string)($global['api_key_enc']??''));
    if($key==='')throw new RuntimeException('API-Football não configurada pelo Superadmin.');
    if(!function_exists('curl_init'))throw new RuntimeException('Extensão cURL não disponível.');
    $query=http_build_query(['league'=>$league,'season'=>$season,'date'=>$date,'timezone'=>(string)$global['timezone']]);
    $curl=curl_init('https://v3.football.api-sports.io/fixtures?'.$query);
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>4,
        CURLOPT_HTTPHEADER=>['x-apisports-key: '.$key,'Accept: application/json'],CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
    $body=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
    if($status!==200||!is_string($body))throw new RuntimeException('Não foi possível consultar a API-Football.');
    $data=json_decode($body,true);
    if(!is_array($data)||!is_array($data['response']??null))throw new RuntimeException('Resposta inesperada da API-Football.');
    $matches=[];
    foreach(array_slice($data['response'],0,25) as $m){
        $matches[]=['id'=>(int)($m['fixture']['id']??0),'data'=>(string)($m['fixture']['date']??''),
            'mandante'=>(string)($m['teams']['home']['name']??''),'visitante'=>(string)($m['teams']['away']['name']??''),
            'placar'=>(string)($m['goals']['home']??'-').' x '.(string)($m['goals']['away']??'-'),
            'status'=>(string)($m['fixture']['status']['short']??'')];
    }
    return $matches;
}
