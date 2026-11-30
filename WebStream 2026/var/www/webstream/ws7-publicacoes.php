<?php
declare(strict_types=1);
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/ws7_rollout.php';
require_once __DIR__.'/includes/ws_saas_schema.php';

panelStartSession();
$authUser=panelRequireLogin();
$tenantId=(int)whiteLabelCurrentTenantId();
$actorId=(int)($authUser['account_id']??0);
if($tenantId!==0 || !panelIsSuperAdmin($authUser) || $actorId<1
   || empty($_SESSION['admin_saas']) || (int)($_SESSION['admin_saas_id']??0)!==$actorId) {
    http_response_code(403);
    exit('Acesso restrito à administração principal.');
}
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
ws7RolloutSchema();
// R11: registra uma atualização em prévia (ready=0). Nunca publica automaticamente.
ws7ReleaseRegister('ws11-automation-ui','R11 — Interface de automações','Correção do pop-up WhatsApp, sincronização de grupos e organização dos cartões. Os envios Telegram não fazem parte desta etapa.');
$message='';
$error='';
$known=ws7ReleaseList();
$keys=array_column($known, 'release_key');
$releaseKey=trim((string)($_POST['release_key'] ?? $_GET['release'] ?? WS7_RELEASE_KEY));
if (!in_array($releaseKey,$keys,true)) { http_response_code(404);exit('Atualização não encontrada.'); }


if($_SERVER['REQUEST_METHOD']==='POST') {
    if(!panelCheckCsrf((string)($_POST['_csrf']??''))){http_response_code(419);exit('Sessão expirada.');}
    $action=(string)($_POST['action']??'');
    try {
        if($action==='publish') {
            ws7ReleasePublish($actorId,(string)($_POST['title']??''),(string)($_POST['description']??''),$releaseKey);
            $_SESSION['ws7_release_feedback']='Publicação feita! A novidade foi liberada para os painéis autorizados.';
            $_SESSION['ws10_publish_success']=1;
        } elseif($action==='unpublish') {
            if((string)($_POST['confirm']??'')!=='REVERTER') throw new RuntimeException('Digite REVERTER para confirmar.');
            ws7ReleaseUnpublish($actorId,$releaseKey);
            $_SESSION['ws7_release_feedback']='Novidade recolhida. Configurações e dados dos clientes foram preservados.';
        } else throw new RuntimeException('Ação não reconhecida.');
        header('Location: /ws7-publicacoes.php?release='.rawurlencode($releaseKey),true,303);
        exit;
    } catch(Throwable $e){$error=$e->getMessage();}
}
$row=ws7ReleaseRow($releaseKey);
$message=(string)($_SESSION['ws7_release_feedback']??'');unset($_SESSION['ws7_release_feedback']);
$ws10PublishSuccess=!empty($_SESSION['ws10_publish_success']);unset($_SESSION['ws10_publish_success']);
$published=($row['status']??'')==='published';
$ready=(int)($row['ready']??0)===1;
function ws7Esc(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<?php
$wsSaasAdminPage = true; // habilita navegação SaaS apenas nesta página autorizada
$pageTitle = 'Central de Publicações — WebStream';
$activeMenu = 'ws_saas';
require __DIR__.'/includes/header.php';
?>
<style>
.ws-pub{width:100%;max-width:none;min-width:0;margin:0;padding:clamp(12px,1.6vw,26px);color:#162940;font-family:Inter,system-ui,-apple-system,Segoe UI,sans-serif}
.ws-pub *{box-sizing:border-box}
.ws-pub .ws-pub-hero{display:flex;justify-content:space-between;gap:14px;align-items:center;flex-wrap:wrap;background:#071a33;color:#fff;padding:22px 26px;border-radius:18px}
.ws-pub .ws-pub-hero h1{font-size:clamp(20px,2.1vw,28px);margin:4px 0 0;color:#fff}
.ws-pub .ws-pub-hero a{color:#d5e9ff}
.ws-pub .card{margin:18px 0;background:#fff;border:1px solid #dbe6f4;border-radius:18px;padding:clamp(16px,1.8vw,28px);box-shadow:0 10px 28px rgba(11,42,77,.07)}
.ws-pub h2{font-size:19px;margin:0 0 14px;color:#142943}
.ws-pub .badge{display:inline-block;padding:6px 12px;border-radius:24px;background:#e9f1ff;color:#24487d;font-weight:700;font-size:13px}
.ws-pub p{line-height:1.55;color:#4a6179}
.ws-pub label{display:block;margin:15px 0;font-weight:650}
.ws-pub input:not([type=hidden]),.ws-pub textarea{display:block;width:100%;max-width:100%;margin-top:6px;padding:12px 14px;border:1px solid #bdcde1;border-radius:10px;font:inherit;color:#142943;background:#fff}
.ws-pub textarea{min-height:130px;resize:vertical}
.ws-pub button{background:#0e5ec7;color:#fff;border:none;border-radius:10px;padding:13px 20px;font-weight:700;cursor:pointer}
.ws-pub button:disabled{background:#adbac8;cursor:not-allowed}
.ws-pub .release-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.ws-pub .release-heading h2{margin:0}
.ws-pub .release-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,290px),1fr));gap:14px}
.ws-pub .release-choice{display:block;text-decoration:none;color:inherit;border:1px solid #dbe6f4;border-radius:15px;padding:18px;background:#f9fbff;transition:border-color .15s,background .15s;min-width:0}
.ws-pub .release-choice:hover,.ws-pub .release-choice:focus-visible{border-color:#2673d8;background:#eef5ff;outline-offset:3px}
.ws-pub .release-choice.is-selected{border:2px solid #1765c9;padding:17px;background:#eff6ff}
.ws-pub .release-choice h3{margin:12px 0 5px;font-size:16px;line-height:1.35;overflow-wrap:anywhere}
.ws-pub .release-choice p{font-size:13px;line-height:1.45;margin:0}
.ws-pub .release-top{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}
.ws-pub .release-code{font-family:ui-monospace,monospace;font-size:12px;color:#61748d;overflow-wrap:anywhere}
.ws-pub .release-state{display:inline-block;border-radius:20px;background:#e9f1ff;color:#24487d;font-size:12px;padding:5px 9px;font-weight:750}
.ws-pub .release-state.is-live{background:#e6faef;color:#14673d}
.ws-pub .release-state.is-ready{background:#eaf4ff;color:#0757a0}
.ws-pub .release-feedback{margin-top:16px;border:1px solid #dbe6f4;background:#f7faff;border-radius:12px;padding:14px 16px}
.ws-pub .release-feedback strong{color:#132f50}
.ws-pub .release-feedback p{margin:5px 0 0}
.ws-pub .release-button-note{font-size:13px;margin:10px 0 0;color:#6a5060}
.ws-pub .secondary{background:#263c5b}
.ws-pub .note{padding:12px 15px;border-radius:10px;background:#eef5ff;color:#254b77}
.ws-pub .error{padding:12px 15px;background:#ffe8e8;border-radius:10px;color:#8c2222}
.ws-pub .success{padding:12px 15px;background:#e6faef;border-radius:10px;color:#12643c}
.ws-pub code{white-space:normal}
@media(max-width:700px){.ws-pub{padding:10px}.ws-pub .ws-pub-hero{align-items:flex-start;flex-direction:column;padding:18px}.ws-pub .card{margin:12px 0}}
</style>
<div class="ws-pub">
<div class="ws-pub-hero"><div><small>CENTRAL WEBSTREAM • ACESSO EXCLUSIVO DO PRINCIPAL</small><h1>Publicação de atualizações</h1></div><a href="/superadmin.php">Voltar ao Superadmin</a></div>
<?php if($message!=='' && $ws10PublishSuccess):?><dialog id="ws10PublicationDone" aria-label="Resultado da publicação" style="border:0;border-radius:16px;padding:25px;max-width:min(92vw,440px);box-shadow:0 20px 65px #071a3355"><h2>Publicação feita!</h2><p><?=ws7Esc($message)?></p><form method="dialog"><button type="submit">Fechar</button></form></dialog><script>document.addEventListener('DOMContentLoaded',()=>document.getElementById('ws10PublicationDone')?.showModal());</script><?php endif;?>
<?php if($message!=='' && !$ws10PublishSuccess):?><p class="success" role="status"><?=ws7Esc($message)?></p><?php endif;?>
<?php if($error!==''):?><p class="error" role="alert"><?=ws7Esc($error)?></p><?php endif;?>
<section class="card" aria-labelledby="ws-release-list-title">
<div class="release-heading"><h2 id="ws-release-list-title">Atualizações do WebStream</h2><span class="badge"><?=count($known)?> registrada(s)</span></div>
<p>Escolha a versão para consultar seu estado, revisar o comunicado e publicar quando os testes estiverem concluídos.</p>
<div class="release-grid">
<?php foreach($known as $candidate):
$candidateKey=(string)$candidate['release_key'];
$candidateSelected=$candidateKey===$releaseKey;
$candidatePublished=(string)($candidate['status']??'')==='published';
$candidateReady=(int)($candidate['ready']??0)===1;
$candidateState=$candidatePublished?'Publicada':($candidateReady?'Pronta para publicar':'Em preparação');
$candidateClass=$candidatePublished?'is-live':($candidateReady?'is-ready':'');
?>
<a class="release-choice <?=$candidateSelected?'is-selected':''?>" <?=$candidateSelected?'aria-current="page"':''?> href="/ws7-publicacoes.php?release=<?=rawurlencode($candidateKey)?>">
<div class="release-top"><span class="release-code"><?=ws7Esc($candidateKey)?></span><span class="release-state <?=$candidateClass?>"><?=ws7Esc($candidateState)?></span></div>
<h3><?=ws7Esc((string)$candidate['title'])?></h3>
<p><?=ws7Esc((string)($candidate['description']??''))?></p>
<?php if($candidateSelected):?><p style="margin-top:12px;color:#1459a7;font-weight:700">Versão selecionada</p><?php endif;?>
</a>
<?php endforeach; ?>
</div>
<div class="release-feedback" role="status"><strong>Versão selecionada: <?=ws7Esc((string)($row['title']??''))?></strong>
<?php if($published):?><p>Esta atualização já está publicada. Você pode consultar o comunicado ou reverter a visibilidade.</p>
<?php elseif($ready):?><p>Testes marcados como concluídos. Confira o texto e clique em <b>Publicar em todos os painéis</b>.</p>
<?php else:?><p>Publicação indisponível: esta versão ainda não foi aprovada para distribuição. O botão só será habilitado quando a implementação e os testes forem validados.</p><?php endif;?></div>
</section>
<section class="card"><h2>Situação do upgrade <span class="badge"><?= $published?'Publicado para todos':'Prévia privada' ?></span></h2>
<p>O painel principal pode testar novidades antes da liberação. Os demais painéis só podem acessá-las após uma publicação aprovada.</p>
<?php if(!$ready&&!$published):?><p class="note">O upgrade unificado ainda está em preparação. A publicação permanece bloqueada até que os testes e a entrega das funções sejam concluídos.</p><?php endif;?>
<?php if($published):?><p>Publicado em: <?=ws7Esc(date('d/m/Y H:i',(int)$row['published_at']))?>. Comunicado interno nº <?=(int)$row['news_id']?>.</p>
<form method="post" onsubmit="return confirm('Ocultar o recurso para todos os clientes? Os dados continuarão salvos.');">
<input type="hidden" name="_csrf" value="<?=ws7Esc(panelCsrfToken())?>"><input type="hidden" name="action" value="unpublish"><input type="hidden" name="release_key" value="<?=ws7Esc($releaseKey)?>">
<label>Digite REVERTER para retirar a publicação<input name="confirm" required autocomplete="off" placeholder="REVERTER"></label><button type="submit" class="secondary">Reverter publicação</button></form>
<?php else:?>
<form method="post">
<input type="hidden" name="_csrf" value="<?=ws7Esc(panelCsrfToken())?>"><input type="hidden" name="action" value="publish"><input type="hidden" name="release_key" value="<?=ws7Esc($releaseKey)?>">
<label>Título do comunicado<input name="title" required maxlength="180" value="<?=ws7Esc((string)($row['title']??''))?>"></label>
<label>O que mudou para os clientes<textarea name="description" required maxlength="2500"><?=ws7Esc((string)($row['description']??''))?></textarea></label>

<button type="submit" <?=!$ready?'disabled aria-disabled="true"':''?>>Publicar em todos os painéis</button>
<?php if(!$ready):?><p class="release-button-note" role="note">Bloqueado nesta versão porque ainda existem funcionalidades em teste. Não é necessário digitar nenhuma palavra para publicar quando estiver pronta.</p><?php endif;?></form>
<?php endif;?></section>
<section class="card"><h2>Como funciona a publicação</h2><p>O comando libera os recursos R7 que verificam o controle de versão no servidor e cria um comunicado oficial exibido na central de novidades e no aviso interno dos clientes. Não envia campanhas, não reinicia serviços, não altera permissões existentes e não copia uma instalação diferente para cada painel.</p></section>
</div>
<?php require __DIR__.'/includes/footer.php'; ?>
