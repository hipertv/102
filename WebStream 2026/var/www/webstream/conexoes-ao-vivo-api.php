<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/live_connections.php';
panelStartSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $user=panelRequireLogin(true);
    if (!panelIsSuperAdmin($user) && !panelUserCan('resellers.live_connections',$user)) throw new RuntimeException('Sem permissão para visualizar conexões ao vivo.');
    $serverId=(int)($_GET['server_id']??0);
    $q=trim((string)($_GET['q']??''));
    $page=max(1,(int)($_GET['page']??1));
    $limit=max(1,min(100,(int)($_GET['limit']??20)));
    $rows=panelLiveBuildRows($user,$serverId,$q);
    $total=count($rows); $pages=max(1,(int)ceil(max(1,$total)/$limit)); $page=min($page,$pages); $offset=($page-1)*$limit;
    $slice=array_slice($rows,$offset,$limit);
    $server=panelGetServer($serverId);
    echo json_encode(['ok'=>true,'rows'=>$slice,'total'=>$total,'page'=>$page,'pages'=>$pages,'from'=>$total?($offset+1):0,'to'=>min($total,$offset+$limit),'server_name'=>(string)($server['name']??''),'updated_at'=>date('d/m/Y H:i:s')],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
} catch(Throwable $e){ http_response_code(400); echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); }
