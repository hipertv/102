<?php
declare(strict_types=1);
require_once __DIR__.'/security.php';
require_once __DIR__.'/resellers.php';
require_once __DIR__.'/client_analytics.php';

function panelEnsureResellerAnalyticsSchema(): void
{
    static $done=false; if($done)return; panelEnsureResellersSchema();
    $db=panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS reseller_delete_log(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        reseller_id INTEGER NOT NULL DEFAULT 0,
        username TEXT NOT NULL DEFAULT '',
        master_reseller_id INTEGER,
        permission_role_id INTEGER NOT NULL DEFAULT 0,
        role_name TEXT NOT NULL DEFAULT '',
        created_at_original TEXT NOT NULL DEFAULT '',
        actor_account_type TEXT NOT NULL DEFAULT '',
        actor_account_id INTEGER NOT NULL DEFAULT 0,
        actor_username TEXT NOT NULL DEFAULT '',
        deleted_at TEXT NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_reseller_delete_master ON reseller_delete_log(master_reseller_id,deleted_at)');
    $done=true;
}

function panelLogResellerDeletion(array $reseller, ?array $actor=null): void
{
    panelEnsureResellerAnalyticsSchema(); $actor ??= panelCurrentUser(false) ?: [];
    $st=panelDb()->prepare("INSERT INTO reseller_delete_log(reseller_id,username,master_reseller_id,permission_role_id,role_name,created_at_original,actor_account_type,actor_account_id,actor_username,deleted_at)
        VALUES(:rid,:u,:m,:p,:r,:c,:at,:ai,:au,:d)");
    $st->execute([
        ':rid'=>(int)($reseller['id']??0), ':u'=>(string)($reseller['username']??''),
        ':m'=>isset($reseller['master_reseller_id'])?(int)$reseller['master_reseller_id']:null,
        ':p'=>(int)($reseller['permission_role_id']??0), ':r'=>(string)($reseller['role_name']??''),
        ':c'=>(string)($reseller['created_at']??''), ':at'=>(string)($actor['account_type']??''),
        ':ai'=>(int)($actor['account_id']??0), ':au'=>(string)($actor['username']??''), ':d'=>date('Y-m-d H:i:s')
    ]);
}

function panelResellerStatsScopeRows(?array $user=null): array
{
    return panelAnalyticsAllowedResellers($user);
}
