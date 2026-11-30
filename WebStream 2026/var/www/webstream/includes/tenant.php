<?php
declare(strict_types=1);

/**
 * White Label R50 - resolução automática de tenant.
 * Identifica pelo domínio/subdomínio acessado e aplica identidade visual.
 */
require_once __DIR__ . '/panel_db.php';

function panelEnsureTenantSchema(): void {
    static $done=false; if($done) return;
    panelDb()->exec("CREATE TABLE IF NOT EXISTS white_label_tenants (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        subdomain TEXT NOT NULL UNIQUE,
        custom_domain TEXT DEFAULT NULL,
        logo TEXT DEFAULT NULL,
        favicon TEXT DEFAULT NULL,
        status TEXT NOT NULL DEFAULT 'active',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $done=true;
}

function panelCurrentTenant(): ?array {
    panelEnsureTenantSchema();
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('/:\d+$/','',$host);
    if ($host==='') return null;
    $db=panelDb();
    $st=$db->prepare("SELECT * FROM white_label_tenants
        WHERE status='active' AND (LOWER(custom_domain)=:h OR LOWER(subdomain)=:s)
        LIMIT 1");
    $st->execute([':h'=>$host, ':s'=>explode('.', $host)[0]]);
    $row=$st->fetch();
    return $row ?: null;
}

function panelTenantBrand(string $key, string $default=''): string {
    $t=panelCurrentTenant();
    if(!$t) return $default;
    return trim((string)($t[$key] ?? '')) ?: $default;
}
