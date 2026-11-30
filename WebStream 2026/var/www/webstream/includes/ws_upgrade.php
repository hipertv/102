<?php
declare(strict_types=1);
/** WEBSTREAM upgrade complement: additive configuration and global announcements. */
require_once __DIR__ . '/panel_db.php';

function wsUpgradeSchema(): void {
    static $done = false;
    if ($done) return;
    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS ws_upgrade_config (id INTEGER PRIMARY KEY CHECK (id=1), trial_hours INTEGER NOT NULL DEFAULT 24 CHECK (trial_hours BETWEEN 1 AND 720), require_whatsapp_otp INTEGER NOT NULL DEFAULT 0 CHECK (require_whatsapp_otp IN (0,1)))");
    $db->exec('INSERT OR IGNORE INTO ws_upgrade_config(id,trial_hours) VALUES(1,24)');
    $db->exec("CREATE TABLE IF NOT EXISTS ws_upgrade_news (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, body TEXT NOT NULL, published_at INTEGER NOT NULL, active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_upgrade_discounts (plan_id INTEGER PRIMARY KEY, discount_percent INTEGER NOT NULL DEFAULT 0 CHECK (discount_percent BETWEEN 0 AND 50), active INTEGER NOT NULL DEFAULT 0 CHECK (active IN (0,1)))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_upgrade_otp_requests(id INTEGER PRIMARY KEY AUTOINCREMENT,ip_hash TEXT NOT NULL,phone_hash TEXT NOT NULL,created_at INTEGER NOT NULL)");
    $db->exec('CREATE INDEX IF NOT EXISTS ws_upgrade_otp_ip ON ws_upgrade_otp_requests(ip_hash,created_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS ws_upgrade_otp_phone ON ws_upgrade_otp_requests(phone_hash,created_at)');
    $done = true;
}

function wsUpgradeTrialHours(): int {
    wsUpgradeSchema();
    $hours = (int)panelDb()->query('SELECT trial_hours FROM ws_upgrade_config WHERE id=1')->fetchColumn();
    return max(1, min(720, $hours ?: 24));
}

function wsUpgradeNews(int $limit=20): array {
    wsUpgradeSchema();
    $statement = panelDb()->prepare('SELECT id,title,body,published_at FROM ws_upgrade_news WHERE active=1 ORDER BY id DESC LIMIT :n');
    $statement->bindValue(':n', max(1, min(50, $limit)), PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function wsUpgradeDiscountForPlan(int $planId): int {
    wsUpgradeSchema();
    $stmt = panelDb()->prepare('SELECT discount_percent FROM ws_upgrade_discounts WHERE plan_id=? AND active=1');
    $stmt->execute([$planId]);
    return max(0, min(50, (int)$stmt->fetchColumn()));
}
function wsUpgradePlanPrice(array $plan): int {
    $base=(int)$plan['amount_cents'];
    $discount=wsUpgradeDiscountForPlan((int)$plan['id']);
    return (int)round($base * (100 - $discount)/100);
}

/** Apenas suspensões automáticas são desbloqueadas após quitação. */
function wsUpgradeAutoSuspended(int $tenantId): bool {
    $s=panelDb()->prepare("SELECT action FROM saas_logs WHERE tenant_id=? AND action IN ('billing_suspended','blocked','activated','renew_30','billing_reactivated') ORDER BY id DESC LIMIT 1");
    $s->execute([$tenantId]);
    return (string)$s->fetchColumn()==='billing_suspended';
}

function wsUpgradeRequiresOtp(): bool {
    wsUpgradeSchema();
    return true;
}
