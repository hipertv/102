<?php
declare(strict_types=1);
function wl_detect_host(): string { return strtolower($_SERVER['HTTP_HOST'] ?? ''); }
function wl_slug_from_host(string $host): string { return preg_replace('/[^a-z0-9-]/','', explode('.', $host)[0] ?? ''); }
function wl_load_tenant(PDO $pdo): ?array {
 $slug=wl_slug_from_host(wl_detect_host());
 if(!$slug) return null;
 $q=$pdo->prepare('SELECT * FROM white_label_tenants WHERE subdomain=? AND status="active" LIMIT 1');
 $q->execute([$slug]);
 return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
