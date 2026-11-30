<?php
declare(strict_types=1);
@ini_set('display_errors','0');
require_once __DIR__.'/includes/ws_content_r6.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
function wsR6Out(array $data,int $status=200): never {
    http_response_code($status);
    echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
try {
    panelStartSession();
    $user=panelRequireLogin(true);
    // R6 somente para proprietários; preserva a segurança das hierarquias.
    if(!panelIsSuperAdmin($user))wsR6Out(['ok'=>false,'error'=>'Somente o proprietário do painel pode configurar estas automações.'],403);
    if($_SERVER['REQUEST_METHOD']!=='POST')wsR6Out(['ok'=>false,'error'=>'Método inválido.'],405);
    if(!panelCheckCsrf((string)($_POST['_csrf']??'')))wsR6Out(['ok'=>false,'error'=>'Sessão expirada.'],419);
    $actor=wsR6Actor($user);$action=(string)($_POST['action']??'');
    if($action==='groups'){
        $groups=wsR6WhatsappGroups($actor);
        $saved=wsR6Destinations($actor);
        $ids=[];
        foreach($saved as $d)if($d['channel']==='whatsapp' && (int)$d['enabled']===1)$ids[$d['remote_id']]=true;
        foreach($groups as &$g)$g['selected']=isset($ids[$g['id']]);unset($g);
        wsR6Out(['ok'=>true,'groups'=>$groups]);
    }
    if($action==='save_destinations'){
        $ids=json_decode((string)($_POST['ids']??'[]'),true);
        if(!is_array($ids)||count($ids)>300)throw new RuntimeException('Seleção de grupos inválida.');
        $valid=[];foreach(wsR6WhatsappGroups($actor) as $g)$valid[$g['id']]=$g['label'];
        foreach($ids as $id)if(!is_string($id)||!isset($valid[$id]))throw new RuntimeException('O grupo selecionado não pertence ao WhatsApp conectado.');
        $db=panelDb();$db->beginTransaction();
        try {
            $disable=$db->prepare("UPDATE ws_r6_destinations SET enabled=0 WHERE tenant_id=:tenant AND actor_type=:type AND actor_id=:actor AND channel='whatsapp'");
            $disable->execute(wsR6Bind($actor));
            $insert=$db->prepare("INSERT INTO ws_r6_destinations(tenant_id,actor_type,actor_id,channel,remote_id,label,enabled,verified,updated_at) VALUES(:tenant,:type,:actor,'whatsapp',:id,:label,1,1,:now) ON CONFLICT(tenant_id,actor_type,actor_id,channel,remote_id) DO UPDATE SET label=excluded.label,enabled=1,verified=1,updated_at=excluded.updated_at");
            foreach($ids as $id)$insert->execute(wsR6Bind($actor)+[':id'=>$id,':label'=>$valid[$id],':now'=>time()]);
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        wsR6Out(['ok'=>true,'message'=>'Grupos selecionados salvos. Os envios automáticos ainda não estão ativados.']);
    }
    if($action==='save_card'){
        $kind=(string)($_POST['kind']??'');
        if(!array_key_exists($kind,wsR6Kinds()))throw new RuntimeException('Conteúdo inválido.');
        $profile=wsR6Profile($actor);
        $old=$profile['settings'][$kind]??[];
        $profile['settings'][$kind]=[
            'enabled'=>!empty($_POST['enabled'])?1:0,
            'whatsapp'=>!empty($_POST['whatsapp'])?1:0,
            'telegram'=>!empty($_POST['telegram'])?1:0,
            'whatsapp_status'=>!empty($_POST['whatsapp_status'])?1:0,
            'wa_link'=>wsR6Clip(trim((string)($_POST['wa_link']??'')),300),
            'tg_channel'=>wsR6Clip(trim((string)($_POST['tg_channel']??'')),130),
            'tg_group'=>wsR6Clip(trim((string)($_POST['tg_group']??'')),130),
            'logo'=>$old['logo']??''
        ];
        foreach(['wa_link','tg_channel','tg_group'] as $field){
            $val=$profile['settings'][$kind][$field];
            if(preg_match('/[\r\n<>]/',$val))throw new RuntimeException('Campo de destino inválido.');
        }
        if(isset($_FILES['logo']) && (int)($_FILES['logo']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
            $f=$_FILES['logo'];
            if((int)$f['error']!==UPLOAD_ERR_OK||(int)$f['size']>5*1024*1024||(int)$f['size']<1)throw new RuntimeException('Imagem inválida ou acima de 5 MB.');
            if(!is_uploaded_file((string)$f['tmp_name']))throw new RuntimeException('Upload inválido.');
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$f['tmp_name']);
            $ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$mime]??null;
            $dimensions=@getimagesize((string)$f['tmp_name']);
            if(!$ext||!is_array($dimensions)||$dimensions[0]>6000||$dimensions[1]>6000||$dimensions[0]<200||$dimensions[1]<200)throw new RuntimeException('Use PNG, JPG ou WebP de 200 a 6000 pixels.');
            $relative='assets/uploads/ws-r6/t'.(int)$actor['tenant_id'].'/'.bin2hex(random_bytes(16)).'.'.$ext;
            $dir=dirname(__FILE__).'/assets/uploads/ws-r6/t'.(int)$actor['tenant_id'];
            if(!is_dir($dir)&&!mkdir($dir,0755,true)&&!is_dir($dir))throw new RuntimeException('Pasta de mídias indisponível.');
            if(!move_uploaded_file((string)$f['tmp_name'],dirname(__FILE__).'/'.$relative))throw new RuntimeException('Falha ao armazenar imagem.');
            chmod(dirname(__FILE__).'/'.$relative,0644);
            $profile['settings'][$kind]['logo']=$relative;
        }
        wsR6StoreProfile($actor,$profile);
        wsR6Out(['ok'=>true,'message'=>'Configuração salva. Ativar o card não dispara campanhas sem configuração de destinos e publicação dos envios.']);
    }
    if($action==='save_campaign'){
        $channel=(string)($_POST['channel']??'whatsapp');
        if(!in_array($channel,['whatsapp','telegram'],true))throw new RuntimeException('Canal inválido.');
        $message=trim((string)($_POST['message']??''));
        $link=trim((string)($_POST['link']??''));
        $hours=(int)($_POST['hours']??24);
        if(wsR6Len($message)>2500 || ($message!==''&&wsR6Len($message)<2))throw new RuntimeException('A mensagem deve ter entre 2 e 2500 caracteres.');
        if(strlen($link)>400 || ($link!=='' && (!filter_var($link,FILTER_VALIDATE_URL)||!str_starts_with(strtolower($link),'https://'))))throw new RuntimeException('Link deve usar HTTPS.');
        if(!in_array($hours,[1,2,3,24],true))throw new RuntimeException('Intervalo inválido.');
        $profile=wsR6Profile($actor);
        $profile['campaign'][$channel]=['message'=>$message,'link'=>$link,'hours'=>$hours,'enabled'=>!empty($_POST['enabled'])?1:0,'updated_at'=>time()];
        wsR6StoreProfile($actor,$profile);
        wsR6Out(['ok'=>true,'message'=>'Campanha salva como configuração. Disparos reais exigem a próxima etapa de habilitação e testes de entrega.']);
    }
    wsR6Out(['ok'=>false,'error'=>'Ação não reconhecida.'],400);
} catch(Throwable $e){
    // Não devolver respostas da Evolution, tokens ou caminhos privados.
    $known=$e instanceof RuntimeException || $e instanceof InvalidArgumentException;
    wsR6Out(['ok'=>false,'error'=>$known?$e->getMessage():'Não foi possível concluir a operação.'],400);
}
