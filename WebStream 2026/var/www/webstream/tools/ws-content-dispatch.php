<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__).'/config.php';

$lock = fopen(dirname(__DIR__).'/data/ws-content-dispatch.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$db = new PDO('sqlite:'.PANEL_DB_FILE);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA busy_timeout=5000');
$hosts = ['webstream.com.br'];
$query = $db->query(
    "SELECT subdomain,custom_domain FROM white_label_tenants WHERE status='active'"
);
foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $tenant) {
    $host = $tenant['custom_domain']
        ?: $tenant['subdomain'].'.webstream.com.br';
    if (preg_match('/^[a-z0-9.-]+$/D', $host)) $hosts[] = $host;
}
$query = null;
$db = null;

foreach (array_unique($hosts) as $host) {
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/ws-content-worker.php', '--host', $host],
        [
            0 => ['file', '/dev/null', 'r'],
            1 => STDOUT,
            2 => STDERR
        ],
        $pipes
    );
    if (is_resource($process)) proc_close($process);
}
flock($lock, LOCK_UN);
fclose($lock);
