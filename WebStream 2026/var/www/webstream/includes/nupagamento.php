<?php
declare(strict_types=1);
require_once __DIR__.'/panel_db.php';
require_once __DIR__.'/resellers.php';

function panelEnsureNuPagamentoSchema(): void {
 static $ok=false; if($ok)return; $db=panelDb();
 $db->exec("CREATE TABLE IF NOT EXISTS payment_integrations(id INTEGER PRIMARY KEY AUTOINCREMENT,reseller_id INTEGER UNIQUE,client_id_enc TEXT NOT NULL DEFAULT '',client_secret_enc TEXT NOT NULL DEFAULT '',status TEXT NOT NULL DEFAULT 'active',created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
 $db->exec("CREATE TABLE IF NOT EXISTS payment_orders(id INTEGER PRIMARY KEY AUTOINCREMENT,reseller_id INTEGER NOT NULL,buyer_id INTEGER NOT NULL DEFAULT 0,type TEXT NOT NULL DEFAULT '',amount REAL NOT NULL DEFAULT 0,status TEXT NOT NULL DEFAULT 'pending',external_id TEXT NOT NULL DEFAULT '',action TEXT NOT NULL DEFAULT '',created_at TEXT NOT NULL,paid_at TEXT NOT NULL DEFAULT '')");
 $db->exec("CREATE TABLE IF NOT EXISTS payment_webhook_logs(id INTEGER PRIMARY KEY AUTOINCREMENT,external_id TEXT NOT NULL DEFAULT '',event TEXT NOT NULL DEFAULT '',payload TEXT NOT NULL DEFAULT '',created_at TEXT NOT NULL)");
 $ok=true;
}
function panelNuCrypt(string $v): string { $key=hash('sha256',(string)(defined('PANEL_DB_FILE')?PANEL_DB_FILE:'cloud'),true); $iv=random_bytes(16); return base64_encode($iv.openssl_encrypt($v,'aes-256-cbc',$key,OPENSSL_RAW_DATA,$iv)); }
function panelNuDecrypt(string $v): string { if($v==='')return ''; $raw=base64_decode($v); $iv=substr($raw,0,16); $key=hash('sha256',(string)(defined('PANEL_DB_FILE')?PANEL_DB_FILE:'cloud'),true); return (string)openssl_decrypt(substr($raw,16),'aes-256-cbc',$key,OPENSSL_RAW_DATA,$iv); }
function panelNuIntegration(int $id): ?array { panelEnsureNuPagamentoSchema(); $s=panelDb()->prepare('SELECT * FROM payment_integrations WHERE reseller_id=?');$s->execute([$id]);$r=$s->fetch(); if(!$r)return null; $r['client_id']=panelNuDecrypt($r['client_id_enc']);$r['client_secret']=panelNuDecrypt($r['client_secret_enc']);return $r; }
function panelSaveNuIntegration(int $id,string $cid,string $secret):void{
 panelEnsureNuPagamentoSchema();$now=date('Y-m-d H:i:s');
 $old=panelNuIntegration($id);
 $encSecret=$secret!==''?panelNuCrypt($secret):($old['client_secret_enc']??'');
 $s=panelDb()->prepare("INSERT INTO payment_integrations(reseller_id,client_id_enc,client_secret_enc,created_at,updated_at) VALUES(?,?,?,?,?) ON CONFLICT(reseller_id) DO UPDATE SET client_id_enc=excluded.client_id_enc,client_secret_enc=excluded.client_secret_enc,updated_at=excluded.updated_at");
 $s->execute([$id,panelNuCrypt($cid),$encSecret,$now,$now]);
}


function panelNuOwnerIntegration(int $resellerId): ?array {
    panelEnsureNuPagamentoSchema();
    if ($resellerId <= 0) return null;
    $current = $resellerId;
    $db = panelDb();
    for ($i=0; $i<20 && $current>0; $i++) {
        $int = panelNuIntegration($current);
        if ($int && !empty($int['client_id']) && !empty($int['client_secret'])) return $int + ['owner_id'=>$current];
        $st=$db->prepare("SELECT master_reseller_id FROM resellers WHERE id=?");
        $st->execute([$current]);
        $next=(int)($st->fetchColumn() ?: 0);
        $current=$next;
    }
    return null;
}

function panelNuCreateCharge(array $order): array {
    // Ponto único para chamada real do gateway NuPagamento.
    // Mantém o pedido preparado para PIX/webhook.
    $id = 'NP'.time().'-'.$order['id'];
    $st=panelDb()->prepare("UPDATE payment_orders SET external_id=? WHERE id=?");
    $st->execute([$id,(int)$order['id']]);
    return ['external_id'=>$id,'status'=>'pending'];
}
