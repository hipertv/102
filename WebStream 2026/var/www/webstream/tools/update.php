<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/ws_release.php';
try{
 if(!function_exists('posix_geteuid')||posix_geteuid()!==0)throw new RuntimeException('Execute como root.');
 $args=getopt('',['package:']);$file=(string)($args['package']??'');
 $root=dirname(__DIR__);if(realpath($root)!=='/var/www/webstream')throw new RuntimeException('Diretório inesperado.');
 $key=base64_decode(trim(file_get_contents('/etc/webstream/release-public.key')),true);
 $manifest=wsReleaseInspect($file,$key?:'');
 if(!version_compare($manifest['version'],WS_VERSION,'>'))throw new RuntimeException('A versão enviada não é mais recente.');
 $old=json_decode(file_get_contents('/etc/webstream/installed-release.json'),true,512,JSON_THROW_ON_ERROR);
 $zip=new ZipArchive();$zip->open($file);$stage=sys_get_temp_dir().'/webstream-release-'.bin2hex(random_bytes(8));mkdir($stage,0700);
 foreach($manifest['files'] as $rel=>$hash){
    if($rel==='config.php')continue;
    $target=$root.'/'.$rel;
    for($check=dirname($target);$check!==$root;$check=dirname($check))if(is_link($check))throw new RuntimeException('Link simbólico na pasta de destino.');
    if(is_link($target))throw new RuntimeException('Link simbólico no destino.');
    if(is_file($target)&&(!isset($old['files'][$rel])||!hash_equals($old['files'][$rel],hash_file('sha256',$target))))throw new RuntimeException('Arquivo alterado localmente: '.$rel);
    $candidate=$stage.'/'.$rel;if(!is_dir(dirname($candidate)))mkdir(dirname($candidate),0700,true);
    file_put_contents($candidate,$zip->getFromName('webstream/'.$rel));
    if(str_ends_with($rel,'.php')){
        $p=proc_open([PHP_BINARY,'-l',$candidate],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        if(proc_close($p)!==0)throw new RuntimeException('PHP inválido no pacote: '.$rel);
    }
 }
 $zip->close();
 foreach($manifest['files'] as $rel=>$hash){
    if($rel==='config.php')continue;
    $target=$root.'/'.$rel;$dir=dirname($target);
    if(!is_dir($dir)){
        $missing=[];for($parent=$dir;!is_dir($parent);$parent=dirname($parent))$missing[]=$parent;
        foreach(array_reverse($missing) as $parent){mkdir($parent,0750);chown($parent,0);chgrp($parent,'www-data');}
    }
    $temp=tempnam($dir,'.ws-update-');copy($stage.'/'.$rel,$temp);chown($temp,0);chgrp($temp,'www-data');chmod($temp,0640);
    if(!rename($temp,$target))throw new RuntimeException('Falha ao publicar arquivo: '.$rel);
 }
 file_put_contents('/etc/webstream/installed-release.json',json_encode($manifest,JSON_PRETTY_PRINT));chmod('/etc/webstream/installed-release.json',0640);
 echo "Atualização aplicada: ".$manifest['version'].". Banco e mídias preservados.\n";
}catch(Throwable $e){fwrite(STDERR,'Atualização interrompida: '.$e->getMessage().PHP_EOL);exit(1);}
