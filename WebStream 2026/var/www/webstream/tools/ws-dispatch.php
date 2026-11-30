<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/config.php';

// WEBSTREAM_BANNERS_AUTO_V1
if (in_array('--send', $argv, true)) {
    try {
        if (!is_callable('exec')) {
            throw new RuntimeException('EXEC_UNAVAILABLE');
        }
        $script = __DIR__.'/ws-content-dispatch.php';
        $log = dirname(__DIR__).'/data/ws-content-worker.log';
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($script)
            .' >> '.escapeshellarg($log).' 2>&1 < /dev/null 9>&- &';
        exec($command);
    } catch (Throwable $error) {
        error_log('WebStream: não foi possível iniciar banners ('
            .get_class($error).')');
    }
}

$db=new PDO('sqlite:'.PANEL_DB_FILE);$hosts=['webstream.com.br'];
$s=$db->query("SELECT subdomain,custom_domain FROM white_label_tenants WHERE status='active'");
foreach($s->fetchAll(PDO::FETCH_ASSOC) as $t){$host=$t['custom_domain']?:$t['subdomain'].'.webstream.com.br';if(preg_match('/^[a-z0-9.-]+$/D',$host))$hosts[]=$host;}
foreach(array_unique($hosts) as $host){
    // Fresh process/tenant-scoped PDO per host; no cross-tenant connection reuse.
    $p=proc_open([PHP_BINARY,__DIR__.'/ws-worker.php','--host',$host,in_array('--send',$argv,true)?'--send':'--dry-run'],[0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes);
    if(is_resource($p))proc_close($p);
}
