<?php
declare(strict_types=1);
const WS_VERSION='1.7.22';
function wsAssetVersion(string $path): string {
    if(preg_match('~^(?:https?:)?//~i',$path))return $path;
    return $path.(str_contains($path,'?')?'&':'?').'_ws='.rawurlencode(WS_VERSION);
}
function wsReleaseInspect(string $file,string $publicKey): array {
    if (!class_exists('ZipArchive') || !function_exists('sodium_crypto_sign_verify_detached')) throw new RuntimeException('Ative as extensões ZIP e Sodium para validar atualizações.');
    if(strlen($publicKey)!==32)throw new RuntimeException('Chave pública de atualizações não configurada.');
    $zip=new ZipArchive();if($zip->open($file)!==true)throw new RuntimeException('Pacote ZIP inválido.');
    try {
        if($zip->numFiles>5000)throw new RuntimeException('Pacote com arquivos demais.');
        $bytes=0;$paths=[];
        for($i=0;$i<$zip->numFiles;$i++){
            $stat=$zip->statIndex($i);$name=$stat['name'];
            if(isset($paths[$name]) || str_contains($name,'\\') || str_contains($name,'..') || str_starts_with($name,'/') || str_contains($name,':'))throw new RuntimeException('Caminho inválido ou duplicado no pacote.');
            $paths[$name]=true;$bytes+=(int)$stat['size'];
            if((int)$stat['size']>32*1024*1024)throw new RuntimeException('Arquivo individual maior que 32 MB.');
            if($bytes>256*1024*1024)throw new RuntimeException('Pacote descompactado maior que 256 MB.');
            $zip->getExternalAttributesIndex($i,$opsys,$attributes);
            if((($attributes>>16)&0170000)===0120000)throw new RuntimeException('Links simbólicos não são permitidos.');
        }
        $raw=$zip->getFromName('release.json');$sig=$zip->getFromName('release.sig');
        if(!is_string($raw)||!is_string($sig)||strlen($raw)>2*1024*1024)throw new RuntimeException('Manifesto de atualização ausente.');
        $signature=base64_decode(trim($sig),true);
        if(!$signature||strlen($signature)!==64||!sodium_crypto_sign_verify_detached($signature,$raw,$publicKey))throw new RuntimeException('Assinatura do pacote não reconhecida.');
        $manifest=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(($manifest['product']??'')!=='WebStream' || !preg_match('/^\d+\.\d+\.\d+$/D',$manifest['version']??'') || !is_array($manifest['files']??null))throw new RuntimeException('Manifesto incompatível.');
        foreach($manifest['files'] as $rel=>$hash){
            if(!preg_match('~^[A-Za-z0-9_./-]+$~D',$rel) || preg_match('~^(data/|assets/uploads/|\.env)~',$rel)||!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new RuntimeException('Arquivo não permitido no manifesto.');
            $content=$zip->getFromName('webstream/'.$rel);
            if(!is_string($content)||!hash_equals($hash,hash('sha256',$content)))throw new RuntimeException('Arquivo divergente do manifesto: '.$rel);
        }
        foreach($paths as $name=>$_){
            if(str_ends_with($name,'/')||in_array($name,['release.json','release.sig'],true))continue;
            if(!str_starts_with($name,'webstream/')||!isset($manifest['files'][substr($name,10)]))throw new RuntimeException('Arquivo extra no pacote.');
        }
        return $manifest;
    }finally{$zip->close();}
}
