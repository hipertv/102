<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

$options = getopt('', ['host:']);
$host = (string)($options['host'] ?? '');
if (!preg_match('/^[a-z0-9.-]+$/D', $host)) exit(2);

$_SERVER['HTTP_HOST'] = $host;
require_once dirname(__DIR__).'/includes/ws_automation.php';
require_once dirname(__DIR__).'/includes/ws12_auto.php';

$tenant = whiteLabelCurrentTenantId();
if ($tenant < 0) exit(2);
if ($tenant > 0 && !wsSaasAccessState()['allowed']) exit(0);

try {
    ws12AutoRun();
} catch (Throwable $error) {
    fwrite(STDERR, 'Falha no agendador de banners: '.get_class($error).PHP_EOL);
    exit(1);
}
