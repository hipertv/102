<?php
declare(strict_types=1);
/** Exportação CSV baseada no escopo hierárquico já usado na listagem. Somente leitura. */
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/client_ownership.php';
panelStartSession();
$user = panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserCanPrefix('clients.', $user)) {
    http_response_code(403); exit('Sem permissão para exportar clientes.');
}
panelEnsureClientOwnershipSchema();
$conditions = [];
$params = [];
panelClientAppendScope($conditions, $params, 'c', $user, 'list_scope');
$q = trim((string)($_GET['q']??''));
if ($q !== '') { $conditions[] = '(c.username LIKE :q OR c.customer_name LIKE :q OR c.email LIKE :q OR c.whatsapp LIKE :q)'; $params[':q'] = '%'.$q.'%'; }
foreach (['server_id','plan_id'] as $field) {
    $v = (int)($_GET[$field]??0);
    if ($v > 0) { $conditions[] = 'c.'.$field.' = :'.$field; $params[':'.$field] = $v; }
}
$status = (string)($_GET['status']??'');
if (in_array($status,['active','blocked'],true)) { $conditions[]='c.status=:status'; $params[':status']=$status; }
$test = (string)($_GET['test']??'');
if (in_array($test,['0','1'],true)) { $conditions[]='c.is_test=:test'; $params[':test']=(int)$test; }
$reseller = trim((string)($_GET['reseller_name']??''));
if ($reseller!=='') { $conditions[]='c.reseller_name=:reseller_name'; $params[':reseller_name']=$reseller; }
$connections = trim((string)($_GET['connections']??''));
if ($connections!=='' && ctype_digit($connections)) { $conditions[]='c.connections=:connections'; $params[':connections']=(int)$connections; }
foreach (['created_from'=>['created_at','>=',' 00:00:00'], 'created_to'=>['created_at','<=',' 23:59:59'], 'expires_from'=>['expires_at','>=',' 00:00:00'], 'expires_to'=>['expires_at','<=',' 23:59:59']] as $key => [$column,$operator,$suffix]) {
    $value=(string)($_GET[$key]??'');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) { $conditions[]='datetime(c.'.$column.') '.$operator.' datetime(:'.$key.')'; $params[':'.$key]=$value.$suffix; }
}
$sql='SELECT c.username,c.server_id,c.plan_id,c.customer_name,c.email,c.whatsapp,c.status,c.is_test,c.expires_at,c.connections FROM clients c '.($conditions?'WHERE '.implode(' AND ',$conditions):'').' ORDER BY c.id DESC LIMIT 5001';
$statement=panelDb()->prepare($sql);
$statement->execute($params);
$rows=$statement->fetchAll(PDO::FETCH_ASSOC);
if (count($rows)>5000) { http_response_code(413); header('Content-Type: text/plain; charset=utf-8'); exit('Sua consulta tem mais de 5.000 clientes. Use os filtros antes de exportar.'); }
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="webstream-clientes-'.date('Ymd-His').'.csv"');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$output=fopen('php://output','wb');
fwrite($output,"\xef\xbb\xbf");
fputcsv($output,['username','server_id','plan_id','customer_name','email','whatsapp','status','is_test','expires_at','connections'],';','"','');
foreach ($rows as $row) {
    foreach ($row as &$cell) {
        $cell=(string)($cell??'');
        // Previne interpretação de valores como fórmula por softwares de planilha.
        if (preg_match('/^[\x00-\x20]*[=+\-@]/u',$cell)) $cell="'".$cell;
    }
    unset($cell);
    fputcsv($output,array_values($row),';','"','');
}
fclose($output);
