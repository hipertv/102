<?php
declare(strict_types=1);
require_once __DIR__ . '/security.php';

function wsDb(): PDO { wsSchema(); return panelDb(); }
function wsSchema(): void {
    static $done=false; if ($done) return;
    $db=panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS ws_accounts (
        tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL,
        instance_name TEXT NOT NULL UNIQUE, instance_token_enc TEXT NOT NULL,
        state TEXT NOT NULL DEFAULT 'unconfigured', checked_at INTEGER NOT NULL DEFAULT 0,
        notifications_enabled INTEGER NOT NULL DEFAULT 0, settings_json TEXT NOT NULL DEFAULT '{}',
        PRIMARY KEY(tenant_id,actor_type,actor_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_gateways (
        tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL,
        provider TEXT NOT NULL, credentials_enc TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY(tenant_id,actor_type,actor_id,provider))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_rules (
        tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL,
        rule_key TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 0, template TEXT NOT NULL,
        PRIMARY KEY(tenant_id,actor_type,actor_id,rule_key))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL,
        actor_id INTEGER NOT NULL, subject_type TEXT NOT NULL, subject_id INTEGER NOT NULL,
        rule_key TEXT NOT NULL, cycle TEXT NOT NULL, due_at INTEGER NOT NULL,
        state TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
        sent_at INTEGER, remote_message_id TEXT NOT NULL DEFAULT '', error_code TEXT NOT NULL DEFAULT '',
        UNIQUE(tenant_id,actor_type,actor_id,subject_type,subject_id,rule_key,cycle))");
    $db->exec('CREATE INDEX IF NOT EXISTS ws_jobs_due ON ws_jobs(state,due_at)');
    $db->exec("CREATE TABLE IF NOT EXISTS ws_orders (
        id TEXT PRIMARY KEY, public_token TEXT NOT NULL UNIQUE, tenant_id INTEGER NOT NULL,
        actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL, subject_type TEXT NOT NULL,
        subject_id INTEGER NOT NULL, cycle TEXT NOT NULL, plan_id INTEGER NOT NULL DEFAULT 0,
        provider TEXT NOT NULL, amount_cents INTEGER NOT NULL CHECK(amount_cents>0),
        state TEXT NOT NULL DEFAULT 'creating', external_id TEXT NOT NULL DEFAULT '',
        payment_url TEXT NOT NULL DEFAULT '', pix_code TEXT NOT NULL DEFAULT '',
        qr_base64 TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL,
        paid_at INTEGER, fulfilled_at INTEGER, fulfillment_state TEXT NOT NULL DEFAULT 'pending',
        fulfillment_json TEXT NOT NULL DEFAULT '{}',
        UNIQUE(tenant_id,actor_type,actor_id,subject_type,subject_id,cycle))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_preferences (
        tenant_id INTEGER NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER NOT NULL,
        login_media_type TEXT NOT NULL DEFAULT 'none', login_media_url TEXT NOT NULL DEFAULT '',
        PRIMARY KEY(tenant_id,actor_type,actor_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS ws_releases (
        version TEXT PRIMARY KEY, installed_at INTEGER NOT NULL, notes TEXT NOT NULL DEFAULT '')");
    $done=true;
}
function wsActor(?array $user=null): array {
    $user ??= panelRequireLogin(true);
    $tenant=whiteLabelCurrentTenantId();
    if ($tenant<0) throw new RuntimeException('Painel não encontrado.');
    return ['tenant_id'=>$tenant,'actor_type'=>panelIsSuperAdmin($user)?'super_admin':'reseller',
        'actor_id'=>(int)$user['account_id']];
}
function wsParams(array $actor): array {
    return [':tenant'=>$actor['tenant_id'],':type'=>$actor['actor_type'],':actor'=>$actor['actor_id']];
}
function wsWhere(): string { return 'tenant_id=:tenant AND actor_type=:type AND actor_id=:actor'; }
function wsAccount(array $actor, bool $create=false): ?array {
    $s=wsDb()->prepare('SELECT * FROM ws_accounts WHERE '.wsWhere()); $s->execute(wsParams($actor));
    $row=$s->fetch(); if ($row) return $row;
    if (!$create) return null;
    // Cryptographically random namespace cannot collide with existing services' instances.
    $instance='webstream-t'.$actor['tenant_id'].'-'.bin2hex(random_bytes(10));
    $s=wsDb()->prepare('INSERT OR IGNORE INTO ws_accounts(tenant_id,actor_type,actor_id,instance_name,instance_token_enc) VALUES(:tenant,:type,:actor,:name,:token)');
    $s->execute(wsParams($actor)+[':name'=>$instance,':token'=>panelEncryptSecret(bin2hex(random_bytes(32)))]);
    return wsAccount($actor);
}
function wsHttp(string $method,string $url,array $headers=[],?array $data=null): array {
    if (!function_exists('curl_init')) throw new RuntimeException('Extensão cURL não disponível.');
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json','Content-Type: application/json'],$headers),
        CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_MAXREDIRS=>0]);
    if ($data!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data,JSON_THROW_ON_ERROR));
    $body=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $errno=curl_errno($ch); curl_close($ch);
    if ($errno || $body===false) throw new RuntimeException('EXTERNAL_RESPONSE_UNCERTAIN');
    $json=json_decode($body,true);
    if ($status<200 || $status>=300) throw new RuntimeException('EXTERNAL_HTTP_'.$status);
    if (!is_array($json)) throw new RuntimeException('EXTERNAL_INVALID_JSON');
    return $json;
}
function wsEvolution(string $method,string $path,?array $data=null,?array $account=null): array {
    require_once __DIR__.'/ws_r12.php'; wsR12Schema();
    $cfg=panelDb()->query('SELECT * FROM ws_r12_config WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $base=defined('WS_EVOLUTION_URL')?(string)WS_EVOLUTION_URL:'http://127.0.0.1:9280';
    if($cfg['evolution_url']!=='')$base=$cfg['evolution_url'];
    if ($account===null) {
        $key=defined('WS_EVOLUTION_API_KEY')?(string)WS_EVOLUTION_API_KEY:'';
        if($cfg['evolution_key_enc']!=='')$key=panelDecryptSecret($cfg['evolution_key_enc']);
        if ($key==='') throw new RuntimeException('Configure a chave Evolution no arquivo privado do servidor.');
    } else $key=panelDecryptSecret($account['instance_token_enc']);
    return wsHttp($method,rtrim($base,'/').$path,['apikey: '.$key],$data);
}
function wsConnect(array $actor): array {
    $account=wsAccount($actor,true);
    // Never accept an instance name/token from the browser.
    if ($account['state']==='unconfigured') {
        try {
            wsEvolution('POST','/instance/create',['instanceName'=>$account['instance_name'],
                'token'=>panelDecryptSecret($account['instance_token_enc']),
                'qrcode'=>false,'integration'=>'WHATSAPP-BAILEYS']);
        } catch (RuntimeException $e) {
            // A timeout can mean creation succeeded. Verify OUR saved token; never recreate blindly.
            wsEvolution('GET','/instance/connectionState/'.rawurlencode($account['instance_name']),null,$account);
        }
        $s=wsDb()->prepare("UPDATE ws_accounts SET state='connecting' WHERE ".wsWhere()); $s->execute(wsParams($actor));
    }
    $result=wsEvolution('GET','/instance/connect/'.rawurlencode($account['instance_name']),null,$account);
    $qr=(string)($result['base64']??$result['qrcode']['base64']??'');
    if ($qr!=='' && !preg_match('~^data:image/png;base64,[A-Za-z0-9+/=\r\n]+$~D',$qr)) {
        if (preg_match('~^[A-Za-z0-9+/=\r\n]+$~D',$qr)) $qr='data:image/png;base64,'.$qr;
        else throw new RuntimeException('QR Code inválido recebido da Evolution.');
    }
    return ['qr'=>$qr,'state'=>'connecting'];
}
function wsStatus(array $actor,bool $force=false): array {
    $account=wsAccount($actor);
    if (!$account || $account['state']==='unconfigured') return ['state'=>'unconfigured'];
    if (!$force && (int)$account['checked_at']>time()-15) return ['state'=>$account['state']];
    try {
        $result=wsEvolution('GET','/instance/connectionState/'.rawurlencode($account['instance_name']),null,$account);
        $state=(string)($result['instance']['state']??'unknown');
        $state=in_array($state,['open','close','connecting'],true)?$state:'unknown';
    } catch (Throwable $e) { $state='unavailable'; }
    $s=wsDb()->prepare('UPDATE ws_accounts SET state=:state,checked_at=:now WHERE '.wsWhere());
    $s->execute(wsParams($actor)+[':state'=>$state,':now'=>time()]);
    return ['state'=>$state];
}
function wsPhone(string $raw): string {
    $number=preg_replace('/\D/','',$raw)??'';
    if (strlen($number)<10 || strlen($number)>15) throw new InvalidArgumentException('WhatsApp inválido. Inclua o código do país e DDD.');
    if (strlen($number)===10 || strlen($number)===11) $number='55'.$number;
    return $number;
}
function wsSend(array $actor,string $phone,string $text,?string $qr=null): string {
    $account=wsAccount($actor);
    if (!$account || wsStatus($actor,true)['state']!=='open') throw new RuntimeException('WHATSAPP_DISCONNECTED');
    $number=wsPhone($phone);
    $result=wsEvolution('POST','/message/sendText/'.rawurlencode($account['instance_name']),
        ['number'=>$number,'text'=>$text,'linkPreview'=>false],$account);
    $id=(string)($result['key']['id']??'');
    if ($id==='') throw new RuntimeException('EXTERNAL_RESPONSE_UNCERTAIN');
    if ($qr) {
        // Separate media caption avoids WhatsApp's caption length limit. An ambiguous second
        // response stays in review; the job is not retried and the text is not duplicated.
        $media=wsEvolution('POST','/message/sendMedia/'.rawurlencode($account['instance_name']),
            ['number'=>$number,'mediatype'=>'image','mimetype'=>'image/png','media'=>$qr,
                'caption'=>'QR Code Pix da sua cobrança WebStream','fileName'=>'pix-webstream.png'],$account);
        if (empty($media['key']['id'])) throw new RuntimeException('MEDIA_DELIVERY_UNCERTAIN');
    }
    return $id;
}
function wsRuleDefaults(): array {
    $base="✅ *Usuário:* {username}\n✅ *Senha:* {password}\n📦 *Plano:* {package}\n💳 *Assinar/Renovar Plano:* {pay_url}\n💰 *Valor do Plano:* {plan_price}\n📅 *Vencimento:* {expires_at}";
    $rules=[];
    foreach ([60,30,15,5,0] as $minutes) $rules['trial_'.$minutes]=[
        'label'=>$minutes?'Teste: '.$minutes.' minutos antes':'Teste encerrado',
        'subject'=>'client','trial'=>true,'offset'=>-$minutes*60,
        'template'=>($minutes?"Seu teste termina em $minutes minutos.":'Seu teste terminou. Assine para continuar.')."\n\n".$base];
    foreach ([-5,-3,0,3] as $days) {
        $key=$days<0?'before_'.abs($days):($days===0?'due':'after_'.$days);
        foreach (['client','reseller'] as $type) $rules[$type.'_'.$key]=[
            'label'=>($type==='client'?'Cliente':'Revenda mensalista').': '.($days<0?abs($days).' dias antes':($days===0?'no vencimento':$days.' dias após')),
            'subject'=>$type,'trial'=>false,'offset'=>$days*86400,
            'template'=>"Olá, {customer_name}! Confira sua cobrança.\n\n".$base];
    }
    foreach (['client','reseller'] as $type) foreach (['paid'=>'Pagamento confirmado','suspended'=>'Produto suspenso'] as $event=>$label)
        $rules[$type.'_'.$event]=['label'=>($type==='client'?'Cliente':'Revenda').': '.$label,
            'subject'=>$type,'event'=>$event,'template'=>$label.".\n\n".$base];
    return $rules;
}
function wsRules(array $actor): array {
    $rules=wsRuleDefaults();
    $s=wsDb()->prepare('SELECT rule_key,enabled,template FROM ws_rules WHERE '.wsWhere()); $s->execute(wsParams($actor));
    foreach ($s->fetchAll() as $row) if (isset($rules[$row['rule_key']]))
        $rules[$row['rule_key']]=array_merge($rules[$row['rule_key']],['enabled'=>(bool)$row['enabled'],'template'=>$row['template']]);
    require_once __DIR__.'/ws_r12.php';
    foreach(wsR12Schedule($actor) as $key=>$schedule)if(isset($rules[$key])){
        $rules[$key]=array_merge($rules[$key],$schedule);
        if(!empty($rules[$key]['trial']) && $schedule['offset_minutes']!==null){$minutes=abs((int)$schedule['offset_minutes']);$rules[$key]['label']=$minutes?'Teste: '.$minutes.' minutos antes':'Teste encerrado';}
    }
    return $rules;
}
function wsRender(string $template,array $values): string {
    $map=[]; foreach ($values as $key=>$value) $map['{'.$key.'}']=(string)$value;
    return strtr($template,$map);
}
function wsJson(array $data,int $status=200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
