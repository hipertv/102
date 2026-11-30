<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws12_banner_sources.php';
require_once __DIR__.'/includes/ws12_auto.php';
require_once __DIR__.'/includes/ws7_rollout.php';
panelStartSession();$user=panelRequireLogin();$authUser=$user;
ws7RequireRelease('ws12-banners',$user);
if(!panelIsSuperAdmin($user)){http_response_code(403);exit('Somente o proprietário deste painel pode gerar banners.');}
$types=ws12Types();$kind=(string)($_GET['kind']??'jogos');if(!isset($types[$kind])){$kind='jogos';}
if($_SERVER['REQUEST_METHOD']==='POST'){
 header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
 try{
  if(!panelCheckCsrf((string)($_POST['_csrf']??'')))throw new RuntimeException('Sessão expirada. Atualize a página.');
  $action=(string)($_POST['action']??'');
  if(!in_array($action,['load','save_logo','latest'],true))throw new RuntimeException('Ação inválida.');
  $kind=(string)($_POST['kind']??'');if(!isset($types[$kind]))throw new RuntimeException('Categoria inválida.');
  if($action==='save_logo'){
    $f=$_FILES['logo']??null;
    if(!is_array($f)||(int)($f['error']??4)!==UPLOAD_ERR_OK||(int)($f['size']??0)<1||(int)$f['size']>2*1024*1024)throw new RuntimeException('Envie uma logo de até 2 MB.');
    if(!is_uploaded_file((string)$f['tmp_name']))throw new RuntimeException('Upload não autorizado.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$f['tmp_name']);
    $ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$mime]??null;
    $dim=@getimagesize((string)$f['tmp_name']);
    if(!$ext||!$dim||$dim[0]<100||$dim[1]<100||$dim[0]>5000||$dim[1]>5000)throw new RuntimeException('Logo deve ser PNG, JPG ou WebP, com dimensões válidas.');
    $actor=wsR6Actor($user);$profile=wsR6Profile($actor);
    $folder='assets/uploads/ws-r6/t'.(int)$actor['tenant_id'];
    $dir=__DIR__.'/'.$folder;
    if(!is_dir($dir)&&!mkdir($dir,0755,true)&&!is_dir($dir))throw new RuntimeException('Pasta de mídias indisponível.');
    $relative=$folder.'/'.bin2hex(random_bytes(16)).'.'.$ext;
    if(!move_uploaded_file((string)$f['tmp_name'],__DIR__.'/'.$relative))throw new RuntimeException('Falha ao salvar logo.');
    chmod(__DIR__.'/'.$relative,0644);
    $profile['settings'][$kind]['logo']=$relative;wsR6StoreProfile($actor,$profile);
    echo json_encode(['ok'=>true,'logo'=>$relative,'message'=>'Logomarca salva somente neste painel e nesta categoria.'],JSON_UNESCAPED_UNICODE);exit;
  }

  if ($kind !== 'ufc' && in_array($action, ['load','latest'], true)) {
    $actor = wsR6Actor($user);
    if ($action === 'latest') {
      $state = ws12AutoRead($actor, $kind);
      $result = [
        'items' => json_decode($state['items_json'] ?? '[]', true) ?: [],
        'svgs' => json_decode($state['svg_json'] ?? '[]', true) ?: [],
        'notice' => trim(($state['notice'] ?? '').' '.($state['error'] ?? '')),
        'kind' => $kind,
        'updated_at' => (int)($state['updated_at'] ?? 0),
        'config' => json_decode($state['config_json'] ?? '{}', true) ?: [],
      ];
    } else {
      ws12AutoConfig($actor, $kind, $_POST);
      $result = ws12AutoRefresh($actor, $kind);
    }
    echo json_encode(['ok'=>true]+$result,
      JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
  }
  $limit=max(1,min(40,(int)($_POST['limit']??10)));
  if($kind==='ufc'){
    $input=trim((string)($_POST['ufc_events']??''));
    if(strlen($input)>5000)throw new RuntimeException('Lista UFC acima do limite de 5 KB.');
    $events=array_filter(array_map('trim',preg_split('/\r?\n/',$input)?:[]));
    $rows=[];
    foreach(array_slice($events,0,$limit) as $row){
      $pieces=array_map('trim',explode('|',$row,2));
      if(strlen($pieces[0])<3)continue;
      $rows[]=['id'=>'','title'=>ws12SafeLabel($pieces[0]),'detail'=>ws12SafeLabel($pieces[1]??'Confronto informado pelo usuário')];
    }
    if(!$rows)throw new RuntimeException('Informe os confrontos reais, um por linha.');
    echo json_encode(['ok'=>true,'items'=>$rows,'notice'=>'Eventos UFC informados manualmente; sem validação de agenda externa.','kind'=>$kind],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;
  }
  if($kind==='filmes_series'){
    $media=(string)($_POST['media']??'ambos');if(!in_array($media,['filmes','series','ambos'],true))throw new RuntimeException('Tipo de catálogo inválido.');
    $serverId=(int)($_POST['server']??0);$rows=[];$errors=[];
    foreach(($media==='ambos'?['filmes','series']:[$media]) as $m){
      try{$rows=array_merge($rows,ws12XuiCatalog($serverId,$limit,$m==='series'?'series':'filmes'));}
      catch(Throwable $e){$errors[]=$m.': '.$e->getMessage();}
    }
    if(!$rows)throw new RuntimeException(implode(' | ',$errors)?:'O servidor não retornou filmes ou séries.');
    usort($rows,static fn($a,$b)=>($b['added']??0)<=>($a['added']??0));$rows=array_slice($rows,0,$limit);
    $notice=($errors?'Consulta parcial: '.implode(' | ',$errors).' ':'').(!array_filter($rows,static fn($x)=>!empty($x['added']))?'O XUI não informou data de adição; a ordenação não confirma quais são novidades.':'');
  }else{
    $rows=ws12Football($kind,(int)($_POST['league']??0),(int)($_POST['season']??0),(string)($_POST['date']??''));$rows=array_slice($rows,0,$limit);$notice='';
  }
  echo json_encode(['ok'=>true,'items'=>$rows,'notice'=>$notice,'kind'=>$kind],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
 }catch(Throwable $e){http_response_code(422);echo json_encode(['ok'=>false,'error'=>$e instanceof RuntimeException?$e->getMessage():'Não foi possível consultar esta fonte.'],JSON_UNESCAPED_UNICODE);}
 exit;
}
// Registra a versão como prévia (ready=0). Nunca publica automaticamente.
if(whiteLabelCurrentTenantId()===0){try{ws7ReleaseRegister('ws12-banners','Gerador de banners R12','Prévia de geração de banners; publicação e fontes UFC pendentes.');}catch(Throwable $e){}}
$servers=[];try{$servers=ws12Servers();}catch(Throwable $e){}
$global=[];try{$global=wsR6Global();}catch(Throwable $e){}
$leagues=json_decode((string)($global['league_ids_json']??'[]'),true);if(!is_array($leagues))$leagues=[];
$savedLogo='';try{$savedLogo=wsR6FilePath(wsR6Actor($user),$kind)??'';}catch(Throwable $e){}
$title='Gerador de banners';$pageTitle=$title;$activeMenu='dashboard';require_once __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="assets/css/ws12-banners.css?v=1">
<div class="ws12-container" id="ws12Page" data-kind="<?=htmlspecialchars($kind,ENT_QUOTES)?>" data-saved-logo="<?=htmlspecialchars($savedLogo,ENT_QUOTES)?>">
 <header class="ws12-top"><a href="dashboard.php">← Voltar ao painel</a><h1>Gerador de banners WebStream</h1><p>Selecione os dados reais, confira a prévia e baixe as artes. Esta página <strong>não envia mensagens automaticamente</strong>.</p></header>
 <nav class="ws12-tabs" aria-label="Categorias de banners">
 <?php foreach($types as $k=>$t): ?><a class="<?=$k===$kind?'selected':''?>" href="?kind=<?=urlencode($k)?>"><?=htmlspecialchars($t,ENT_QUOTES)?></a><?php endforeach; ?>
 </nav>
 <section class="ws12-card"><h2><?=htmlspecialchars($types[$kind],ENT_QUOTES)?></h2>
 <form id="ws12Form">
 <input type="hidden" name="kind" value="<?=htmlspecialchars($kind,ENT_QUOTES)?>"><input type="hidden" name="action" value="load"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES)?>">
 <div class="ws12-fields">
 <?php if($kind==='filmes_series'): ?>
  <label>Servidor XUI.ONE<select name="server" required><option value="">Selecione o servidor</option><?php foreach($servers as $srv): ?><option value="<?=(int)$srv['id']?>"><?=htmlspecialchars((string)$srv['name'],ENT_QUOTES)?></option><?php endforeach; ?></select></label>
  <label>Conteúdo<select name="media"><option value="ambos">Filmes e séries</option><option value="filmes">Somente filmes</option><option value="series">Somente séries</option></select></label>
 <?php elseif($kind==='ufc'): ?><div class="ws12-notice">Ainda não há fonte UFC em tempo real validada no WebStream. Informe confrontos confirmados manualmente para gerar as artes sem inventar resultados.</div><label style="grid-column:1/-1">Confrontos UFC (um por linha: Lutador A x Lutador B | horário ou card)<textarea name="ufc_events" rows="6" maxlength="5000" placeholder="Lutador A x Lutador B | Evento / horário confirmado"></textarea></label>
 <?php else: ?>
  <label>Liga autorizada<select name="league" required><option value="">Selecione a liga</option><?php foreach(array_slice($leagues,0,150) as $id):if(!is_numeric($id))continue; ?><option value="<?=(int)$id?>">Liga ID <?=(int)$id?></option><?php endforeach;?></select></label>
  <input type="hidden" name="season" value="<?=(int)($global['season']??2026)?>">
  <label>Data<input name="date" type="date" value="<?=date('Y-m-d')?>" required></label>
 <?php endif; ?>
  <label>Quantidade por geração (1 a 40)<input type="number" name="limit" min="1" max="40" value="10" required></label>
  <label>Modelo de arte<select id="ws12Theme"><option value="azul">Azul WebStream</option><option value="escuro">Escuro</option><option value="editorial">Editorial</option></select></label>
  <label>Logo personalizada desta categoria<input id="ws12Logo" type="file" accept="image/png,image/jpeg,image/webp"><button type="button" id="ws12SaveLogo" style="border:1px solid #1666ac;border-radius:9px;background:white;padding:9px;color:#164d9b;font-weight:700">Salvar logo para os próximos banners</button></label>
 </div>
 <div class="ws12-actions"><button type="submit">Gerar agora</button><span id="ws12Status" role="status"></span></div>
 </form></section>
 <section class="ws12-card"><h2>Artes geradas</h2><p>Até 10 conteúdos por página, para manter textos legíveis. Use os downloads para revisar as artes antes de qualquer publicação.</p><div id="ws12Results" class="ws12-results"></div></section>
 <section class="ws12-card ws12-note"><h2>Sobre os modelos Canva</h2><p>As pastas que você criou no Canva foram identificadas. Os modelos disponíveis aqui são layouts locais independentes; ainda <strong>não são os arquivos editáveis do Canva</strong>. Para utilizar exatamente seus designs, será necessário exportá-los como modelos aprovados ou mapear os campos de preenchimento automático.</p></section>
</div>
<script src="assets/js/ws12-banners.js?v=auto1" defer></script>
<?php require_once __DIR__.'/includes/footer.php'; ?>
