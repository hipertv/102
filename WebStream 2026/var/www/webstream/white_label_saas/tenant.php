<?php
function wlTenant(): array {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $sub = explode('.', $host)[0] ?? '';
    $file = __DIR__.'/tenants.json';
    $tenants = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
    foreach ($tenants as $tenant) {
        if (($tenant['subdomain'] ?? '') === $sub || ($tenant['domain'] ?? '') === $host) return $tenant;
    }
    return ['name'=>'WEBSTREAM','logo'=>''];
}
