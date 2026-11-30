<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_v17.php';
panelRequireLogin();wsV17Schema();
$q=panelDb()->prepare('SELECT f.* FROM ws17_files f JOIN ws_upgrade_news n ON n.id=f.news_id WHERE f.news_id=? AND n.active=1');$q->execute([(int)($_GET['id']??0)]);$file=$q->fetch(PDO::FETCH_ASSOC);
if(!$file){http_response_code(404);exit('Arquivo não encontrado.');}
header('Content-Type: application/octet-stream');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($file['name']));echo $file['body'];
