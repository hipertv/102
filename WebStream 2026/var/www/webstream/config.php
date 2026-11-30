<?php
declare(strict_types=1);
date_default_timezone_set('America/Sao_Paulo');
define('PANEL_DB_FILE', getenv('WEBSTREAM_DB_FILE') ?: __DIR__ . '/data/panel.sqlite');
const PANEL_MAX_SERVERS = 3;
const PANEL_SESSION_IDLE_TIMEOUT = 1800;
const PANEL_HTTP_PROXY = '';
$privateConfig = getenv('WEBSTREAM_PRIVATE_CONFIG') ?: '/etc/webstream/config.php';
if (is_file($privateConfig)) require $privateConfig;
if (!defined('PANEL_APP_SECRET')) {
    $secret = (string)getenv('WEBSTREAM_APP_SECRET');
    if (strlen($secret) < 64) throw new RuntimeException('Configure a chave privada WEBSTREAM antes de iniciar.');
    define('PANEL_APP_SECRET', $secret);
}
unset($privateConfig, $secret);
