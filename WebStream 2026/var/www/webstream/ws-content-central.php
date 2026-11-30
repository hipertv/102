<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_content_r6.php';
require_once __DIR__.'/includes/ws_r12.php';
wsR12Admin(); // Confirma sessão da central SaaS ativa no tenant principal.
$notice='';$error='';
if($_SERVER['REQUEST_METHOD']==='POST') {
    if(!panelCheckCsrf((string)($_POST['_csrf']??''))){http_response_code(419);exit('Sessão expirada.');}
    try {
        $leagues=preg_split('/[,\s]+/',trim((string)($_POST['leagues']??'')),-1,PREG_SPLIT_NO_EMPTY)?:[];
        if(count($leagues)>50)throw new InvalidArgumentException('Limite de 50 ligas.');
        $leagues=array_values(array_unique(array_map('intval',$leagues)));
        if(array_filter($leagues,static fn($id)=>$id<1 || $id>1000000))throw new InvalidArgumentException('ID de liga inválido.');
        $times=preg_split('/[,\s]+/',trim((string)($_POST['times']??'')),-1,PREG_SPLIT_NO_EMPTY)?:[];
        if(count($times)<1||count($times)>12)throw new InvalidArgumentException('Informe entre 1 e 12 horários.');
        foreach($times as $t)if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$t))throw new InvalidArgumentException('Horário inválido: '.htmlspecialchars($t));
        $times=array_values(array_unique($times));sort($times);
        $timezone=(string)($_POST['timezone']??'America/Sao_Paulo');
        if(!in_array($timezone,timezone_identifiers_list(),true))throw new InvalidArgumentException('Fuso inválido.');
        $season=(int)($_POST['season']??0);
        if($season<2020||$season>2100)throw new InvalidArgumentException('Temporada inválida.');
        $key=trim((string)($_POST['api_key']??''));
        if(strlen($key)>300 || strpbrk($key,"\r\n")!==false)throw new InvalidArgumentException('Chave da API inválida.');
        $old=wsR6Global();
        $keyEnc=$key!==''?panelEncryptSecret($key):(string)($old['api_key_enc']??'');
        $s=panelDb()->prepare('UPDATE ws_r6_global SET api_key_enc=?,season=?,league_ids_json=?,schedule_json=?,timezone=?,updated_at=? WHERE id=1');
        $s->execute([$keyEnc,$season,json_encode($leagues),json_encode($times),$timezone,time()]);
        $notice='Configuração global salva. Nenhum envio automático foi disparado.';
    } catch(Throwable $e){$error='Não foi possível salvar: '.$e->getMessage();}
}
$global=wsR6Global();
$leagues=json_decode((string)$global['league_ids_json'],true)?:[];
$times=json_decode((string)$global['schedule_json'],true)?:[];
function wsR6e(string $s): string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Central de Conteúdos — WebStream</title><link rel="stylesheet" href="/assets/css/ws-content-r6.css"><link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head>
<body class="ws6-central"><header class="ws6-top"><div><strong>WEBSTREAM</strong><span> Central de Conteúdos · Superadmin</span></div><a href="/superadmin.php">Voltar à Central SaaS</a></header>
<main class="ws6-central-container"><h1>Configuração global de conteúdos</h1><p>Controle as ligas disponíveis e os horários que valerão para todos os painéis. A API será consultada somente após configurar sua chave e finalizar a integração do gerador.</p>
<?php if($notice!==''):?><p class="ws6-success"><?=wsR6e($notice)?></p><?php endif;?><?php if($error!==''):?><p class="ws6-error"><?=wsR6e($error)?></p><?php endif;?>
<form method="post" class="ws6-global-form"><input type="hidden" name="_csrf" value="<?=wsR6e(panelCsrfToken())?>">
<label>API-Football — chave privada <input type="password" name="api_key" autocomplete="off" placeholder="<?=!empty($global['api_key_enc'])?'Chave já salva; deixe vazio para manter':'Cole sua chave da API-Football'?>"></label>
<label>IDs das ligas liberadas <textarea name="leagues" rows="3" placeholder="71, 72, 39"><?=wsR6e(implode(', ',array_map('strval',$leagues)))?></textarea><small>IDs reais da API-Football, separados por vírgula. Nenhuma liga é ativada por padrão.</small></label>
<label>Temporada <input type="number" min="2020" max="2100" name="season" value="<?=(int)$global['season']?>"></label>
<label>Horários globais de publicação <input name="times" value="<?=wsR6e(implode(', ',$times))?>" placeholder="09:00, 12:00, 18:00"><small>Até 12 horários por dia. Salvar não liga o cron automaticamente.</small></label>
<label>Fuso horário <select name="timezone"><option value="America/Sao_Paulo" <?=($global['timezone']==='America/Sao_Paulo'?'selected':'')?>>America/Sao_Paulo</option><option value="Europe/Lisbon" <?=($global['timezone']==='Europe/Lisbon'?'selected':'')?>>Europe/Lisbon</option><option value="UTC" <?=($global['timezone']==='UTC'?'selected':'')?>>UTC</option></select></label>
<button type="submit" class="ws6-primary">Salvar configurações globais</button></form>
<p class="ws6-note"><strong>UFC:</strong> fonte de dados separada ainda necessária; a API-Football não fornece UFC. <strong>Canva:</strong> para gerar artes a partir de layouts, mapearemos campos editáveis ou posições das imagens enviadas.</p></main></body></html>
