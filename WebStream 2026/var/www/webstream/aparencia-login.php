<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_core.php';
$user=panelRequireLogin();
if (!panelIsSuperAdmin($user) && !panelUserCan('settings.style',$user)) { http_response_code(403); exit('Acesso negado.'); }
$message=''; $error='';
$loginAppearance = panelLoginAppearance();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!panelCheckCsrf((string)($_POST['_csrf']??''))) throw new RuntimeException('Sessão expirada. Atualize a página.');
        $appearanceValues = panelLoginAppearanceInput($_POST);
        $type=(string)($_POST['media_type']??'none');
        if (!in_array($type,['none','image','video'],true)) throw new RuntimeException('Tipo de fundo inválido.');
        $url=panelSetting('style.login_media_url','');
        $upload=$_FILES['media']??null;
        if ($type==='none') $url='';
        elseif ($upload && (int)$upload['error']!==UPLOAD_ERR_NO_FILE) {
            if ((int)$upload['error']!==UPLOAD_ERR_OK || (int)$upload['size']>25*1024*1024) throw new RuntimeException('Envie um arquivo de até 25 MB.');
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
            $allowed=$type==='image'?['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif']:
                ['video/mp4'=>'mp4','video/webm'=>'webm'];
            if (!isset($allowed[$mime])) throw new RuntimeException('Formato inválido. Use JPG, PNG, WebP, GIF, MP4 ou WebM, conforme o tipo escolhido.');
            $dir=__DIR__.'/assets/uploads/login';
            if (!is_dir($dir) && !mkdir($dir,0750,true)) throw new RuntimeException('Pasta de mídia indisponível.');
            $filename='t'.whiteLabelCurrentTenantId().'-'.bin2hex(random_bytes(16)).'.'.$allowed[$mime];
            if (!move_uploaded_file($upload['tmp_name'],$dir.'/'.$filename)) throw new RuntimeException('Não foi possível salvar a mídia.');
            if (function_exists('posix_geteuid')) @chgrp($dir.'/'.$filename,'www-data');
            chmod($dir.'/'.$filename,0640); $url='/assets/uploads/login/'.$filename;
        } elseif ($url==='') throw new RuntimeException('Selecione um arquivo para o fundo.');
        elseif ($type!==panelSetting('style.login_media_type','none')) throw new RuntimeException('Envie um arquivo compatível ao mudar o tipo de fundo.');
        panelSaveSettings(array_merge($appearanceValues, ['style.login_media_type'=>$type,'style.login_media_url'=>$url]));
        $loginAppearance = panelLoginAppearance();
        $message='A aparência da tela de login foi atualizada para o seu painel.';
    } catch (Throwable $e) { $error=$e->getMessage(); }
}
$type=panelSetting('style.login_media_type','none'); $url=panelSetting('style.login_media_url','');
$pageTitle='Tela de login';
$activeMenu='ws_aparencia';
$pageStyles=['assets/css/settings.css?v=20260831-r30','assets/css/style-settings.css?v=20261114-r9'];
require __DIR__.'/includes/header.php';
?>
<section class="ws-page settings-page ws-login-appearance-page">
  <div class="ws-page-heading"><div><span class="ws-eyebrow">SUA IDENTIDADE</span><h2>Personalize a tela de login</h2><p>Os textos, a ilustração e o fundo pertencem somente ao seu painel.</p></div></div>
  <form class="ws-card settings-card ws-r9-appearance-form" method="post" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>">
    <?php if($message):?><p role="status"><?=panelE($message)?></p><?php endif;?>
    <?php if($error):?><p role="alert"><?=panelE($error)?></p><?php endif;?>
    <fieldset class="ws-r9-auth-section"><legend>Marca e ilustração</legend>
      <p>A mesma logo aparece no menu do painel e no login. <a href="estilo.php">Alterar logotipo</a> · <a href="geral.php">Alterar nome do painel</a></p>
      <label class="ws-r9-check"><input type="checkbox" name="login_rocket_enabled" value="1" <?=($loginAppearance['login_rocket_enabled']??'1')==='1'?'checked':''?>> Exibir foguete na lateral do login</label>
      <small>Desmarque para remover a ilustração. Os textos e o formulário de acesso continuam disponíveis.</small>
    </fieldset>
    <fieldset class="ws-r9-auth-section"><legend>Textos da apresentação</legend>
      <div class="ws-fields">
      <?php foreach ([
        'login_tagline'=>['Frase abaixo do nome',100],
        'login_title'=>['Título lateral (opcional)',160],
        'login_description'=>['Descrição lateral',600],
        'login_footer'=>['Rodapé da apresentação',160],
      ] as $field=>$definition): ?>
        <label><?=panelE($definition[0])?><?php if($field==='login_description'): ?><textarea name="<?=$field?>" maxlength="<?=$definition[1]?>" rows="3"><?=panelE((string)$loginAppearance[$field])?></textarea><?php else: ?><input type="text" name="<?=$field?>" maxlength="<?=$definition[1]?>" value="<?=panelE((string)$loginAppearance[$field])?>"><?php endif;?></label>
      <?php endforeach; ?>
      </div>
      <small>Deixe o título vazio para destacar apenas o foguete. Textos vazios não aparecem no login.</small>
    </fieldset>
    <fieldset class="ws-r9-auth-section"><legend>Mensagens de acesso</legend><div class="ws-fields">
      <?php foreach ([
        'login_access_title'=>['Descrição do acesso',120],
        'login_welcome_title'=>['Título de boas-vindas',120],
        'login_welcome_message'=>['Mensagem de boas-vindas',200],
        'login_protection_text'=>['Mensagem de proteção',160],
        'login_roles_text'=>['Mensagem sobre as contas',250],
      ] as $field=>$definition): ?>
      <label><?=panelE($definition[0])?><input type="text" name="<?=$field?>" maxlength="<?=$definition[1]?>" value="<?=panelE((string)$loginAppearance[$field])?>"></label>
      <?php endforeach; ?>
    </div></fieldset>
    <fieldset class="ws-r9-auth-section"><legend>Destaques da apresentação</legend><div class="ws-fields">
      <?php foreach (['clients'=>'Clientes','reports'=>'Relatórios','security'=>'Segurança','support'=>'Suporte'] as $feature=>$label): $field='login_feature_'.$feature; ?>
      <label><?=panelE($label)?><input type="text" name="<?=$field?>" maxlength="100" value="<?=panelE((string)$loginAppearance[$field])?>"></label>
      <?php endforeach; ?>
    </div><small>Deixe um destaque vazio para ocultá-lo.</small></fieldset>
    <fieldset class="ws-r9-auth-section"><legend>Fundo do login</legend>
      <div class="ws-fields">
        <label>Tipo de fundo<select name="media_type"><?php foreach(['none'=>'Visual padrão','image'=>'Imagem','video'=>'Vídeo'] as $key=>$label):?><option value="<?=$key?>" <?=$key===$type?'selected':''?>><?=$label?></option><?php endforeach;?></select></label>
        <label>Arquivo de fundo<input type="file" name="media" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm"><small>Até 25 MB. Prefira imagens WebP e vídeos curtos.</small></label>
      </div>
      <?php if($url && $type==='image'):?><img class="ws-media-preview" src="<?=panelE($url)?>" alt="Imagem de fundo atual"><?php elseif($url && $type==='video'):?><video class="ws-media-preview" src="<?=panelE($url)?>" muted controls preload="metadata"></video><?php endif;?>
    </fieldset>
    <div class="ws-actions"><button class="btn-primary" type="submit">Salvar aparência</button><a href="login.php" class="btn-secondary" target="_blank" rel="noopener">Ver tela de login ↗</a><a href="estilo.php" class="ws-text-link">Configurar cores e logotipo</a></div>
  </form>
</section>
<?php require __DIR__.'/includes/footer.php'; ?>
