<?php
declare(strict_types=1);
/** WebStream R12 - apenas leitura: fontes de banners. Nunca executa ações mutáveis no XUI. */
require_once __DIR__.'/ws_content_r6.php';
require_once __DIR__.'/xuione_api.php';
function ws12Types(): array {return ['jogos'=>'Jogos do Dia','tabela'=>'Tabela de Pontuação','placar'=>'Placar do Dia','ufc'=>'UFC','filmes_series'=>'Indicações de Filmes e Séries'];}
function ws12SafeLabel($s, int $len=94): string {
    if(!is_scalar($s))return '';
    $s=trim(preg_replace('/[\x00-\x1F\x7F<>]/u',' ',(string)$s)??'');
    return wsR6Clip($s,$len);
}
function ws12Football(string $kind,int $league,int $season,string $day): array {
    if(!in_array($kind,['jogos','tabela','placar'],true))throw new RuntimeException('Categoria inválida.');
    $global=wsR6Global();
    $allow=json_decode((string)($global['league_ids_json']??'[]'),true);
    if(!is_array($allow)||!in_array($league,array_map('intval',$allow),true))throw new RuntimeException('Liga não autorizada nas configurações do WebStream.');
    if($season!==(int)$global['season'])throw new RuntimeException('Temporada não autorizada.');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$day);
    if(!$date||$date->format('Y-m-d')!==$day)throw new RuntimeException('Data inválida.');
    if($kind!=='tabela'){
        $matches=wsR6ApiFootballPreview($league,$season,$day);
        $items=[];
        foreach($matches as $m){
            if($kind==='placar' && in_array((string)$m['status'],['NS','TBD','PST','CANC','SUSP'],true))continue;
            $items[]=['title'=>ws12SafeLabel($m['mandante']).' × '.ws12SafeLabel($m['visitante']),
              'detail'=>$kind==='placar'?'Placar: '.ws12SafeLabel($m['placar']).' • '.ws12SafeLabel($m['status']):ws12SafeLabel($m['status']).' • '.ws12SafeLabel($m['data']),
              'id'=>(string)$m['id']];
        }
        return $items;
    }
    $key=panelDecryptSecret((string)($global['api_key_enc']??''));
    if(!$key)throw new RuntimeException('API-Football ainda não está configurada.');
    if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL indisponível.');
    $url='https://v3.football.api-sports.io/standings?'.http_build_query(['league'=>$league,'season'=>$season]);
    $h=curl_init($url);curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['x-apisports-key: '.$key,'Accept: application/json']]);
    $raw=curl_exec($h);$status=(int)curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);
    if($status!==200||!is_string($raw))throw new RuntimeException('Falha ao consultar classificação na API-Football.');
    $json=json_decode($raw,true);$groups=$json['response'][0]['league']['standings']??null;
    if(!is_array($groups))throw new RuntimeException('API-Football não retornou classificação para esta liga.');
    $items=[];foreach($groups as $group){if(!is_array($group))continue;foreach($group as $t){if(!is_array($t))continue;$items[]=['id'=>(string)($t['team']['id']??''),'title'=>ws12SafeLabel($t['rank']??'').'. '.ws12SafeLabel($t['team']['name']??''),'detail'=>'Pontos '.(int)($t['points']??0).' • Jogos '.(int)($t['all']['played']??0).' • Saldo '.(int)($t['goalsDiff']??0)];}}return array_slice($items,0,40);
}
function ws12Rows($value): array {
    if(!is_array($value))return [];
    foreach(['data','items','rows','results','streams','movies','series','records'] as $key){if(isset($value[$key])&&is_array($value[$key]))return ws12Rows($value[$key]);}
    if(array_is_list($value))return array_values(array_filter($value,'is_array'));
    // Algumas versões retornam objetos indexados por ID.
    if(isset($value['id'])||isset($value['name']))return [$value];
    $rows=[];foreach($value as $v){if(is_array($v)&&(isset($v['id'])||isset($v['name'])))$rows[]=$v;}
    return $rows;
}
function ws12XuiCatalog(int $serverId,int $limit,string $media): array {
    if($serverId<1)throw new RuntimeException('Selecione seu servidor XUI.ONE.');
    // O tenant é obtido da sessão, nunca de POST ou GET.
    $tenant=whiteLabelCurrentTenantId();
    $st=panelDb()->prepare('SELECT * FROM servers WHERE id=:id AND tenant_id=:tenant LIMIT 1');
    $st->execute([':id'=>$serverId,':tenant'=>$tenant]);$server=$st->fetch(PDO::FETCH_ASSOC);
    if(!$server)throw new RuntimeException('Servidor não encontrado neste painel.');
    $action=$media==='series'?'get_series_list':'get_movies';
    $response=xuioneHttpGet(xuioneServerEndpoint($server),xuioneServerApiKey($server),$action,!empty($server['use_proxy']),12,['start'=>0,'limit'=>max(10,min(80,$limit*2))]);
    $data=xuioneDecodeJsonResponse($response,$action);
    if(xuioneApiStatusError($data)!=='')throw new RuntimeException('A consulta de conteúdos foi recusada pela API XUI.ONE.');
    $rows=ws12Rows($data);$items=[];$dedup=[];
    foreach($rows as $r){
        $title=ws12SafeLabel($r['name']??$r['title']??$r['stream_display_name']??'',70);
        if($title==='')continue;
        $id=ws12SafeLabel($r['id']??$r['stream_id']??$r['series_id']??'',40);
        $key=$id!==''?$id:(function_exists('mb_strtolower')?mb_strtolower($title,'UTF-8'):strtolower($title));if(isset($dedup[$key]))continue;$dedup[$key]=true;
        $created=(int)($r['added']??$r['added_at']??$r['created_at']??$r['date_added']??0);
        $items[]=['id'=>$id,'title'=>$title,'detail'=>$media==='series'?'Série':'Filme','added'=>$created];
    }
    usort($items,static function($a,$b){return ($b['added']<=>$a['added'])?:strcmp($b['id'],$a['id']);});
    return array_slice($items,0,$limit);
}
function ws12Servers(): array {
    $q=panelDb()->prepare('SELECT id,name FROM servers WHERE tenant_id=? ORDER BY name ASC LIMIT 100');
    $q->execute([whiteLabelCurrentTenantId()]);return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
}
