<?php
declare(strict_types=1);

if (!defined('WS_SUPERADMIN_ENTRY')) { http_response_code(404); header('Cache-Control: no-store'); exit('Não encontrado.'); }
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/ws_saas_schema.php';
require_once __DIR__ . '/includes/ws_saas_billing.php';
require_once __DIR__ . '/includes/ws_upgrade.php';
wsEnsureSaasSchema();
if (whiteLabelCurrentTenantId() !== 0) { http_response_code(403); exit; }

panelStartSession();

if (empty($_SESSION['admin_saas'])) {
    header('Location: /superadmin.php');
    exit;
}

$db = panelDb();


/*
 * Garante que somente o Super Admin principal (tenant 0)
 * consiga acessar esta central SaaS.
 */
$adminId = (int)($_SESSION['admin_saas_id'] ?? 0);

if ($adminId <= 0) {
    session_destroy();
    header('Location: /superadmin.php');
    exit;
}

$stAdmin = $db->prepare("
    SELECT id, username, account_type, tenant_id, status
    FROM panel_accounts
    WHERE id = :id
      AND tenant_id = 0
      AND account_type = 'super_admin'
      AND status = 'active'
    LIMIT 1
");

$stAdmin->execute([
    ':id' => $adminId
]);

$adminAccount = $stAdmin->fetch(PDO::FETCH_ASSOC);

if (!$adminAccount) {
    session_destroy();
    header('Location: /superadmin.php');
    exit;
}

// Sessao SaaS deve pertencer a MESMA conta atualmente autenticada.
// Protege contra heranca de marcadores administrativos apos alternar de login.
$currentPanelAdmin = panelCurrentUser(false);
if (!is_array($currentPanelAdmin)
    || (int) ($currentPanelAdmin['account_id'] ?? 0) !== $adminId
    || (string) ($currentPanelAdmin['account_type'] ?? '') !== 'super_admin') {
    http_response_code(403);
    header('Cache-Control: no-store');
    exit('Sessao administrativa invalida. Entre novamente pela Central SaaS.');
}

require_once __DIR__.'/includes/ws_r12.php';
wsR12Schema();
require __DIR__.'/includes/ws_r12_admin_actions.php';
wsV17Schema();
require __DIR__.'/includes/ws_v17_actions.php';

function saasRedirect(): void
{
    if(empty($_SESSION['ws_saas_message']) && $_SERVER['REQUEST_METHOD']==='POST')$_SESSION['ws_saas_message']='Alteração salva com sucesso.';
    $section=(string)($_POST['_section']??'ws-saas-overview');
    if(!preg_match('/^ws-saas-[a-z]+$/D',$section))$section='ws-saas-overview';
    header('Location: /superadmin.php#'.$section);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? ''))) { http_response_code(419); exit('Sessão expirada.'); }
    $action = trim((string)($_POST['action'] ?? ''));
    // Configurações complementares exclusivas do administrador master.
    if ($action === 'save_trial_hours') {
        wsUpgradeSchema();
        $hours = (int)($_POST['trial_hours'] ?? 24);
        if ($hours < 1 || $hours > 720) { http_response_code(422); exit('O período deve ser de 1 a 720 horas.'); }
        $db->prepare('UPDATE ws_upgrade_config SET trial_hours=? WHERE id=1')->execute([$hours]);
        saasRedirect();
    }
    if ($action === 'save_signup_otp') {
        wsUpgradeSchema();
        $enabled=1;
        if($enabled) {
            try {$actor=wsSaasMessagingActor();$state=wsStatus($actor,true);if(($state['state']??'')!=='open')throw new RuntimeException('WhatsApp desconectado');}
            catch(Throwable $e){ $_SESSION['ws_saas_message']='Confirmação por WhatsApp não ativada: conecte e verifique o WhatsApp exclusivo do superadmin em Evolution e cobranças.'; saasRedirect(); }
        }
        $db->prepare('UPDATE ws_upgrade_config SET require_whatsapp_otp=? WHERE id=1')->execute([$enabled]);
        saasRedirect();
    }
    if ($action === 'save_discount') {
        wsUpgradeSchema();
        $id=(int)($_POST['plan_id']??0);
        $percent=(int)($_POST['discount_percent']??0);
        $active=(int)($_POST['discount_active']??0);
        $check=$db->prepare('SELECT COUNT(*) FROM ws_saas_plans WHERE id=?');$check->execute([$id]);
        if (!$check->fetchColumn() || $percent<0 || $percent>50) { http_response_code(422); exit('Plano ou desconto inválido.'); }
        try {
            $db->prepare('INSERT INTO ws_upgrade_discounts(plan_id,discount_percent,active) VALUES(?,?,?) ON CONFLICT(plan_id) DO UPDATE SET discount_percent=excluded.discount_percent,active=excluded.active')->execute([$id,$percent,$active?1:0]);
            $_SESSION['ws_saas_message']='Promoção salva com sucesso. Confira o preço no painel antes de divulgar.';
        } catch (Throwable $e) {
            error_log('WEBSTREAM discount save failed: '.get_class($e));
            $_SESSION['ws_saas_message']='Não foi possível salvar o desconto. Confira a configuração dos planos e tente novamente.';
        }
        $_POST['_section']='ws-saas-discounts';
        saasRedirect();
    }
    if ($action === 'publish_news') {
        wsUpgradeSchema();
        $title=trim((string)($_POST['news_title']??''));
        $body=trim((string)($_POST['news_body']??''));
        if (strlen($title)>240 || strlen($body)>6000 || $title==='' || $body==='') { http_response_code(422); exit('Título ou conteúdo inválido.'); }
        $attachment=null;
        if(isset($_FILES['news_file']) && $_FILES['news_file']['error']!==UPLOAD_ERR_NO_FILE){
            $f=$_FILES['news_file'];$name=basename(str_replace('\\','/',(string)$f['name']));$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
            if($f['error']!==UPLOAD_ERR_OK || $f['size']>2097152 || !is_uploaded_file($f['tmp_name']) || !in_array($ext,['txt','md','pdf'],true)){http_response_code(422);exit('Envie TXT, MD ou PDF de até 2 MB.');}
            $bodyFile=file_get_contents($f['tmp_name']);if($bodyFile===false || ($ext==='pdf'&&!str_starts_with($bodyFile,'%PDF-')) || ($ext!=='pdf'&&(str_contains($bodyFile,"\0")||!preg_match('//u',$bodyFile)))){http_response_code(422);exit('Conteúdo do arquivo inválido. Textos devem estar em UTF-8.');}
            $attachment=[$name,$bodyFile];
        }
        // Both tables are additive and already part of the 1.7 schema.
        wsV17Schema();
        try {
            $db->beginTransaction();
            $db->prepare('INSERT INTO ws_upgrade_news(title,body,published_at,active) VALUES(?,?,?,1)')->execute([$title,$body,time()]);
            if($attachment){
                $db->prepare('INSERT INTO ws17_files(news_id,name,body) VALUES(?,?,?)')->execute([(int)$db->lastInsertId(),...$attachment]);
            }
            $db->commit();
            $_SESSION['ws_saas_message']='Comunicado publicado para os painéis com sucesso.';
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('WEBSTREAM news publish failed: '.get_class($e));
            $_SESSION['ws_saas_message']='Não foi possível publicar o comunicado. Confira a migração 1.7.0 e as permissões do banco SQLite.';
        }
        $_POST['_section']='ws-saas-news';
        saasRedirect();
    }
    if (in_array($action, ['hide_news','restore_news','delete_news'], true)) {
        wsV17Schema();
        $newsId=(int)($_POST['news_id']??0);
        if($newsId<1){http_response_code(422);exit('Comunicado inválido.');}
        try {
            $check=$db->prepare('SELECT id FROM ws_upgrade_news WHERE id=?');
            $check->execute([$newsId]);
            if(!$check->fetchColumn()) {
                $_SESSION['ws_saas_message']='Comunicado não encontrado ou já excluído.';
            } elseif($action==='delete_news') {
                $db->beginTransaction();
                $db->prepare('DELETE FROM ws17_files WHERE news_id=?')->execute([$newsId]);
                $db->prepare('DELETE FROM ws_upgrade_news WHERE id=?')->execute([$newsId]);
                $db->commit();
                $_SESSION['ws_saas_message']='Comunicado e anexo excluídos definitivamente.';
            } else {
                $db->prepare('UPDATE ws_upgrade_news SET active=? WHERE id=?')->execute([$action==='restore_news'?1:0,$newsId]);
                $_SESSION['ws_saas_message']=$action==='restore_news'?'Comunicado republicado.':'Comunicado ocultado dos painéis.';
            }
        } catch(Throwable $e) {
            if($db->inTransaction())$db->rollBack();
            error_log('WEBSTREAM news action failed: '.get_class($e));
            $_SESSION['ws_saas_message']='Não foi possível modificar o comunicado. Consulte os logs do PHP.';
        }
        $_POST['_section']='ws-saas-news';
        saasRedirect();
    }
    if ($action === 'save_merchant') {
        wsSaasSchema();
        $merchant=(int)($_POST['merchant_id']??0);
        $valid=$db->prepare("SELECT COUNT(*) FROM panel_accounts WHERE id=? AND tenant_id=0 AND account_type='super_admin' AND status='active'");
        $valid->execute([$merchant]);
        if (!$valid->fetchColumn()) { http_response_code(422); exit('Administrador de cobrança inválido.'); }
        $db->prepare('UPDATE ws_saas_settings SET merchant_id=? WHERE id=1')->execute([$merchant]);
        saasRedirect();
    }
    if ($action === 'test_mp_token') {
        require_once __DIR__.'/includes/ws_mp_config.php';
        try { $message=wsMpTest(wsMpCredentials($_POST,wsGateway(wsSaasMerchant(),'mercadopago')??[],false)); }
        catch(Throwable $e){$message=$e instanceof InvalidArgumentException?$e->getMessage():'Não foi possível verificar a conexão. Nenhuma cobrança foi criada.';}
        $_SESSION['ws_saas_message']=$message;
        saasRedirect();
    }

    if ($action === 'save_saas_notifications') {
        wsSaasSchema();
        wsV17SaveRules($_POST);
        $templates=[];
        foreach(array_keys(wsSaasTemplates()) as $key){$templates[$key]=trim((string)($_POST['template_'.$key]??''));if($templates[$key]===''||strlen($templates[$key])>8000){http_response_code(422);exit('Cada template deve conter entre 1 e 8000 caracteres.');}}
        $db->prepare('UPDATE ws_saas_settings SET notifications_enabled=?,templates_json=? WHERE id=1')->execute([(int)($_POST['notifications_enabled']??0),json_encode($templates,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        saasRedirect();
    }
    if (in_array($action, ['save_plan','toggle_plan'], true)) {
        wsSaasSchema();
        if ($action === 'save_plan') {
            $id=(int)($_POST['plan_id']??0); $name=trim((string)($_POST['name']??''));
            $amount=(int)round((float)str_replace(',','.',(string)($_POST['amount']??0))*100);
            $days=(int)($_POST['duration_days']??0); $active=(int)($_POST['active']??0);
            if($name===''||$amount<100||$days<1||$days>3660) throw new RuntimeException('Plano inválido.');
            if($id>0)$db->prepare('UPDATE ws_saas_plans SET name=?,amount_cents=?,duration_days=?,description=?,active=? WHERE id=?')->execute([$name,$amount,$days,trim((string)($_POST['description']??'')),$active,$id]);
            else $db->prepare('INSERT INTO ws_saas_plans(name,amount_cents,duration_days,description,active) VALUES(?,?,?,?,?)')->execute([$name,$amount,$days,trim((string)($_POST['description']??'')),$active]);
        } else { $db->prepare('UPDATE ws_saas_plans SET active=1-active WHERE id=?')->execute([(int)($_POST['plan_id']??0)]); }
        $_SESSION['ws_saas_message']='Plano atualizado. Confira o valor e a situação antes de publicar.';
        $_POST['_section']='ws-saas-plans';
        saasRedirect();
    }
    $tenantId = (int)($_POST['tenant_id'] ?? 0);

    if ($tenantId > 0) {
        if (in_array($action, ['renew_30','block','activate'], true)) {
            try {
                wsSaasAdminTenantAction($tenantId, $action);
                $_SESSION['ws_saas_message'] = $action === 'renew_30' ? 'Painel renovado por 30 dias e liberado.' : ($action === 'block' ? 'Painel suspenso; sessões anteriores revogadas.' : 'Painel reativado com o prazo existente.');
            } catch (InvalidArgumentException $e) {
                $_SESSION['ws_saas_message'] = $e->getMessage();
            }
            saasRedirect();
        }

        if ($action === 'delete') {
            $db->beginTransaction();

            $db->prepare("DELETE FROM saas_trials WHERE tenant_id=:id")->execute([':id' => $tenantId]);
            $db->prepare("DELETE FROM saas_orders WHERE tenant_id=:id")->execute([':id' => $tenantId]);
            $db->prepare("DELETE FROM saas_logs WHERE tenant_id=:id")->execute([':id' => $tenantId]);
            $db->prepare("DELETE FROM panel_accounts WHERE tenant_id=:id")->execute([':id' => $tenantId]);
            $db->prepare("DELETE FROM white_label_tenants WHERE id=:id")->execute([':id' => $tenantId]);

            $db->commit();
            saasRedirect();
        }
    }
}

$sql = "
SELECT
    t.id,
    t.name,
    t.subdomain,
    t.custom_domain,
    t.logo,
    t.status,
    t.created_at,
    tr.ip_address,
    tr.email AS trial_email,
    tr.expires_at,
    tr.status AS trial_status,
    pa.username,
    pa.email AS admin_email
FROM white_label_tenants t
LEFT JOIN saas_trials tr ON tr.id=(SELECT id FROM saas_trials WHERE tenant_id=t.id ORDER BY id DESC LIMIT 1)
LEFT JOIN panel_accounts pa
    ON pa.tenant_id = t.id
   AND pa.account_type = 'super_admin'
   AND pa.id=(SELECT id FROM panel_accounts WHERE tenant_id=t.id AND account_type='super_admin' ORDER BY id LIMIT 1)
ORDER BY t.id DESC
";
$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as &$row) {
    $row['access'] = wsSaasAccessState($row);
    $row['expires_at'] = $row['access']['expires_at'] !== null
        ? (new DateTimeImmutable('@'.$row['access']['expires_at']))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:s') : '';
}
unset($row);


$total = count($rows);
$ativos = 0;
$bloqueados = 0;
$emTeste = 0;
$expirados = 0;
$agora = time();

foreach ($rows as $r) {
    if ($r['access']['allowed']) $ativos++;
    if (in_array($r['access']['reason'], ['blocked','unconfigured'], true)) $bloqueados++;
    if ($r['access']['allowed'] && $r['access']['is_trial']) $emTeste++;
    if ($r['access']['reason'] === 'expired') $expirados++;
}

wsUpgradeSchema();
$trialHours=wsUpgradeTrialHours();
$wsNewsAdmin=$db->query('SELECT id,title,body,published_at,active FROM ws_upgrade_news ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
$adminSaasMessage=(string)($_SESSION['ws_saas_message']??'');
unset($_SESSION['ws_saas_message']);
$masterMerchants=$db->query("SELECT id,username FROM panel_accounts WHERE tenant_id=0 AND account_type='super_admin' AND status='active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$plans = wsSaasPlans(true);
$saasSettings = wsSaasSettings();
$saasTemplates = array_replace(wsSaasTemplates(), json_decode((string)($saasSettings['templates_json'] ?? '{}'), true) ?: []);
// Indicadores auxiliares da R5: somente registros existentes, nenhuma consulta fictícia.
$wsR5Days = [];
for ($n = 6; $n >= 0; $n--) {
    $dayKey = date('Y-m-d', strtotime("-$n days"));
    $wsR5Days[$dayKey] = 0;
}
$wsR5Segments = ['Ativos' => 0, 'Em teste' => 0, 'Expirados' => 0, 'Bloqueados' => 0];
foreach ($rows as $wsRow) {
    $made = strtotime((string)($wsRow['created_at'] ?? ''));
    if ($made !== false) {
        $k = date('Y-m-d', $made);
        if (array_key_exists($k, $wsR5Days)) $wsR5Days[$k]++;
    }
    if (in_array($wsRow['access']['reason'], ['blocked','unconfigured'], true)) $wsR5Segments['Bloqueados']++;
    elseif ($wsRow['access']['reason'] === 'expired') $wsR5Segments['Expirados']++;
    elseif ($wsRow['access']['is_trial']) $wsR5Segments['Em teste']++;
    else $wsR5Segments['Ativos']++;
}
$wsR5Max = max(1, ...array_values($wsR5Days));
$wsR5Recent = [];
try {
    $wsR5Recent = $db->query('SELECT tenant_id, action, created_at FROM saas_logs ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ignored) { /* Painel continuará funcionando se o histórico estiver indisponível. */ }
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<link rel="icon" type="image/png" href="/assets/img/ws-favicon-v18.png">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin SaaS - WebStream</title>
<style>
*{box-sizing:border-box;font-family:Arial,Helvetica,sans-serif}
body{
    margin:0;
    background:linear-gradient(135deg,#05080d,#0d1422 50%,#121d31);
    color:#fff;
}
.wrap{
    width:100%;
    max-width:1400px;
    margin:0 auto;
    padding:26px 18px 40px;
}
.header{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:16px;
    flex-wrap:wrap;
    margin-bottom:24px;
}
.brand{
    font-size:34px;
    font-weight:900;
    letter-spacing:1px;
}
.brand span{color:#168cff}
.sub{
    color:#9bb0cc;
    font-size:14px;
    margin-top:6px;
}
.top-actions{
    display:flex;
    gap:10px;
    flex-wrap:wrap;
}
.btn-top{
    padding:12px 16px;
    border-radius:12px;
    text-decoration:none;
    font-weight:700;
    border:1px solid rgba(255,255,255,.08);
    background:#172235;
    color:#dce8f8;
}
.btn-top:hover{background:#1d2a40}
.stats{
    display:grid;
    grid-template-columns:repeat(4,1fr);
    gap:16px;
    margin-bottom:24px;
}
.stat{
    background:rgba(11,18,31,.96);
    border:1px solid rgba(22,140,255,.18);
    border-radius:20px;
    padding:18px;
    box-shadow:0 12px 30px rgba(0,0,0,.25);
}
.stat .label{
    color:#8ca0bc;
    font-size:13px;
    text-transform:uppercase;
    letter-spacing:.7px;
    margin-bottom:10px;
}
.stat .number{
    font-size:30px;
    font-weight:900;
}
.panel{
    background:rgba(11,18,31,.96);
    border:1px solid rgba(22,140,255,.18);
    border-radius:24px;
    overflow:hidden;
    box-shadow:0 18px 50px rgba(0,0,0,.3);
}
.panel-head{
    padding:18px 20px;
    border-bottom:1px solid rgba(255,255,255,.06);
    font-size:20px;
    font-weight:800;
}
.table-wrap{
    overflow:auto;
}
table{
    width:100%;
    border-collapse:collapse;
    min-width:1200px;
}
th,td{
    padding:14px 12px;
    border-bottom:1px solid rgba(255,255,255,.06);
    text-align:left;
    vertical-align:top;
}
th{
    background:#10192a;
    color:#9db2cf;
    font-size:13px;
    text-transform:uppercase;
    letter-spacing:.6px;
}
td{
    color:#edf4ff;
    font-size:14px;
}
.badge{
    display:inline-block;
    padding:7px 10px;
    border-radius:999px;
    font-size:12px;
    font-weight:800;
}
.badge.active{background:rgba(0,194,110,.16);color:#8ff0bf;border:1px solid rgba(0,194,110,.25)}
.badge.blocked{background:rgba(214,55,55,.16);color:#ffb3b3;border:1px solid rgba(214,55,55,.25)}
.badge.expired{background:rgba(255,174,0,.12);color:#ffd889;border:1px solid rgba(255,174,0,.25)}
.url{
    color:#89c8ff;
    text-decoration:none;
}
.url:hover{text-decoration:underline}
.actions{
    display:flex;
    gap:8px;
    flex-wrap:wrap;
}
form{margin:0}
.btn{
    border:none;
    border-radius:10px;
    padding:10px 12px;
    font-weight:800;
    cursor:pointer;
    font-size:12px;
}
.btn.renew{background:#168cff;color:#fff}
.btn.block{background:#b73131;color:#fff}
.btn.activate{background:#0e9f63;color:#fff}
.btn.delete{background:#2a3244;color:#fff}
.small{
    color:#93a5bf;
    font-size:12px;
    line-height:1.5;
}
@media (max-width: 980px){
    .stats{grid-template-columns:repeat(2,1fr)}
}
@media (max-width: 560px){
    .stats{grid-template-columns:1fr}
}
</style>
<link rel="stylesheet" href="/assets/css/webstream-admin.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-admin-v3.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-mega-admin.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-reference-admin-v4.css?r22=1">
<script>try{document.documentElement.dataset.wsTheme=localStorage.getItem('webstream.theme')==='dark'?'dark':'light'}catch(e){document.documentElement.dataset.wsTheme='light'}</script>
<link rel="stylesheet" href="/assets/css/ws-reference-admin-r3.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-auth-saas-admin-r5.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-admin-stability-r6.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-r9-standalone.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-r12.css?r22=1"><link rel="stylesheet" href="/assets/css/ws-v18-news.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-admin-v19.css?r22=1">
<style id="ws20-admin-estilos-de-resgate">
<?php
foreach (['ws-v18-news.css', 'ws-admin-v19.css'] as $ws20StyleName) {
    $ws20StyleFile = __DIR__ . '/assets/css/' . $ws20StyleName;
    if (is_readable($ws20StyleFile)) {
        readfile($ws20StyleFile);
    }
}
?>
/* R20: limites autossuficientes para o tamanho das logos, não dependentes do CSS externo */
body.ws-admin-r5 .ws-admin-sidebar .ws18-admin-brand{
    display:flex!important;align-items:center!important;justify-content:center!important;
    width:100%!important;max-width:100%!important;min-height:65px!important;
    margin:0 0 16px!important;padding:9px 12px!important;border-radius:15px!important;
    background:#081a34!important;box-sizing:border-box!important;overflow:hidden!important;
}
body.ws-admin-r5 .ws-admin-sidebar .ws18-admin-brand img{
    display:block!important;width:100%!important;max-width:215px!important;
    height:52px!important;max-height:52px!important;object-fit:contain!important;
}
body.ws-admin-r5 .wrap .header .brand.ws18-admin-heading{
    display:inline-flex!important;align-items:center!important;justify-content:center!important;
    width:auto!important;max-width:100%!important;height:auto!important;min-height:63px!important;
    padding:8px 15px!important;border-radius:14px!important;background:#081a34!important;
    box-sizing:border-box!important;overflow:hidden!important;
}
body.ws-admin-r5 .wrap .header .brand.ws18-admin-heading img{
    display:block!important;width:225px!important;max-width:100%!important;
    height:49px!important;max-height:49px!important;object-fit:contain!important;
}
body.ws-admin-r5 .wrap .header .top-actions{max-width:100%;display:flex;gap:9px;flex-wrap:wrap}
@media(max-width:720px){body.ws-admin-r5 .wrap .header .brand.ws18-admin-heading img{width:175px!important;height:42px!important}}
</style>
<style id="WS-FUNDO-MENU-FINAL-071A33">
html body.ws-admin-r5 aside#ws12AdminMenu.ws-admin-sidebar {
    background: #071a33 !important;
    background-color: #071a33 !important;
    background-image: none !important;
}
</style>

<style id="WS-PALETA-071A33-SEM-FLASH">
/* Cor uniforme desde a primeira renderizacao. */
html body[data-ws-page] { --sidebar: #071a33 !important; }
html body[data-ws-page] aside#sidebar.sidebar,
html body.ws-admin-r5 aside#ws12AdminMenu.ws-admin-sidebar {
  background: #071a33 !important;
  background-color: #071a33 !important;
  background-image: none !important;
  transition-property: transform, width, opacity !important;
}
html body[data-ws-page] aside#sidebar.sidebar .sidebar-head,
html body[data-ws-page] aside#sidebar.sidebar .sidebar-scroll {
  background: transparent !important;
  background-image: none !important;
}
</style>
<style><?php readfile(__DIR__.'/assets/css/ws-r22-ui.css'); ?></style>
<link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head>
<body class="ws-admin-r5">
<button type="button" class="ws12-menu-toggle" aria-expanded="false" aria-controls="ws12AdminMenu">☰ Menu SaaS</button>
<aside id="ws12AdminMenu" class="ws-admin-sidebar" aria-label="Menu da central SaaS">
 <strong class="ws18-admin-brand"><img src="/assets/img/ws-wordmark-v18.png" alt="WEBSTREAM"></strong>
 <a href="#ws-saas-overview">Visão geral</a><a href="#ws-saas-rentals">Aluguéis e envios</a><a href="#ws-saas-referrals">Indicações e saques</a>
 <a href="#ws-saas-tenants">Painéis / Locatários</a>
 <a href="#ws-saas-trial">Teste grátis</a>
 <a href="#ws-saas-plans">Planos / Descontos</a>
 <a href="#ws-saas-payments">Mercado Pago</a>
 <a href="#ws-saas-news">Novidades</a>
 <!-- WS7_RELEASE_CONSOLE_NAV -->
 <a href="/ws7-publicacoes.php">Publicar atualizações</a>
 <a href="#ws-saas-notices">WhatsApp e avisos</a>
 <a href="#ws-saas-requests">Solicitações e melhorias</a>
 <!-- WS_CONTENT_R6_PATCH -->
 <a href="/ws-content-central.php">Gerador de Conteúdos</a>
 <a href="/dashboard.php">Voltar ao painel</a>
</aside>
<div class="wrap" id="ws-saas-overview">
<?php if($adminSaasMessage):?><div class="ws3-notice" role="status"><?=htmlspecialchars($adminSaasMessage,ENT_QUOTES,'UTF-8')?></div><?php endif;?>
    <div class="header">
        <div>
            <div class="brand ws18-admin-heading"><img src="/assets/img/ws-wordmark-v18.png" alt="WEBSTREAM"></div>
            <div class="sub">Central administrativa dos painéis SaaS criados</div>
        </div>
        <div class="top-actions">
            <a class="btn-top" href="/dashboard.php">Voltar ao painel principal</a>
            <a class="btn-top" href="/cadastro" target="_blank" rel="noopener">Abrir página de cadastro</a>
            <button class="btn-top ws-r5-toggle-theme" type="button" id="wsR5ThemeToggle" aria-label="Alternar aparência">◐ Tema claro/escuro</button>
        </div>
    </div>

    <div class="stats">
        <div class="stat ws-r5-stat-panels"><span class="ws-r5-stat-icon" aria-hidden="true">▣</span>
            <div class="label">Painéis criados</div>
            <div class="number"><?= $total ?></div>
        </div>
        <div class="stat">
            <span class="ws-r5-stat-icon" aria-hidden="true">✓</span><div class="label">Ativos</div>
            <div class="number"><?= $ativos ?></div>
        </div>
        <div class="stat">
            <span class="ws-r5-stat-icon" aria-hidden="true">◷</span><div class="label">Em teste</div>
            <div class="number"><?= $emTeste ?></div>
        </div>
        <div class="stat">
            <span class="ws-r5-stat-icon" aria-hidden="true">⊗</span><div class="label">Expirados / Bloqueados</div>
            <div class="number"><?= $expirados + $bloqueados ?></div>
        </div>
    </div>

    <div class="panel" id="ws-saas-tenants">
        <div class="panel-head">Clientes SaaS</div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Empresa</th>
                        <th>Subdomínio</th>
                        <th>Usuário Admin</th>
                        <th>E-mail</th>
                        <th>IP do teste</th>
                        <th>Status</th>
                        <th>Validade</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$rows): ?>
                        <tr>
                            <td colspan="9">Nenhum painel criado até o momento.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($rows as $r): ?>
                        <?php
                        $tenantId = (int)$r['id'];
                        $tenantStatus = (string)($r['status'] ?? 'active');
                        $url = 'https://' . ($r['subdomain'] ?? '') . '.webstream.com.br';
                        $expTs = !empty($r['expires_at']) ? strtotime((string)$r['expires_at']) : false;
                        $trialExpired = $r['access']['reason'] === 'expired';
                        ?>
                        <tr>
                            <td>#<?= $tenantId ?></td>
                            <td>
                                <strong><?= htmlspecialchars((string)$r['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <div class="small">Criado em: <?= htmlspecialchars((string)$r['created_at'], ENT_QUOTES, 'UTF-8') ?></div>
                            </td>
                            <td>
                                <a class="url" href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" target="_blank">
                                    <?= htmlspecialchars((string)$r['subdomain'], ENT_QUOTES, 'UTF-8') ?>.webstream.com.br
                                </a>
                            </td>
                            <td><?= htmlspecialchars((string)($r['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($r['trial_email'] ?: $r['admin_email'] ?: ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($r['ip_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <?php if ($r['access']['reason'] === 'blocked'): ?>
                                    <span class="badge blocked">Bloqueado</span>
                                <?php elseif ($trialExpired): ?>
                                    <span class="badge expired">Expirado</span>
                                <?php elseif ($r['access']['reason'] === 'unconfigured'): ?>
                                    <span class="badge expired">Sem prazo cadastrado</span>
                                <?php else: ?>
                                    <span class="badge active"><?= $r['access']['is_trial'] ? 'Em teste' : 'Ativo' ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars((string)($r['expires_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <div class="actions">
                                    <form method="post">
                                        <input type="hidden" name="tenant_id" value="<?= $tenantId ?>">
                                        <input type="hidden" name="action" value="renew_30">
                                        <button class="btn renew" type="submit">Renovar 30 dias</button>
                                    <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8')?>"></form>

                                    <?php if ($tenantStatus === 'blocked'): ?>
                                        <form method="post">
                                            <input type="hidden" name="tenant_id" value="<?= $tenantId ?>">
                                            <input type="hidden" name="action" value="activate">
                                            <button class="btn activate" type="submit">Ativar</button>
                                        <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8')?>"></form>
                                    <?php else: ?>
                                        <form method="post">
                                            <input type="hidden" name="tenant_id" value="<?= $tenantId ?>">
                                            <input type="hidden" name="action" value="block">
                                            <button class="btn block" type="submit">Bloquear</button>
                                        <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8')?>"></form>
                                    <?php endif; ?>

                                    <form method="post" onsubmit="return confirm('Deseja realmente excluir este painel?');">
                                        <input type="hidden" name="tenant_id" value="<?= $tenantId ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <button class="btn delete" type="submit">Excluir</button>
                                    <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8')?>"></form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="ws-r5-admin-grid" aria-label="Análise e atividades SaaS">
      <section class="panel ws-r5-analytics">
        <div class="panel-head">Cadastros dos últimos 7 dias <span class="small">Dados reais dos painéis criados</span></div>
        <div class="ws-r5-bars" role="img" aria-label="Número de painéis cadastrados por dia nos últimos sete dias">
          <?php foreach ($wsR5Days as $day => $qty): ?>
            <div class="ws-r5-bar-col"><strong><?= (int)$qty ?></strong><div class="ws-r5-bar-track"><div style="height:<?= (int)round((int)$qty / $wsR5Max * 100) ?>%"></div></div><small><?= htmlspecialchars(date('d/m', strtotime($day)), ENT_QUOTES, 'UTF-8') ?></small></div>
          <?php endforeach; ?>
        </div>
        <?php if(array_sum($wsR5Days) === 0):?><p class="ws-r5-empty">Nenhum painel cadastrado nesse período.</p><?php endif;?>
      </section>
      <section class="panel ws-r5-distribution">
        <div class="panel-head">Situação dos painéis</div>
        <?php
        $segments = $wsR5Segments;
        $safeTotal = max(1, array_sum($segments));
        $pos = 0; $parts = [];
        $colors = ['#05c99c','#2679ff','#f9aa35','#ef5368'];
        foreach (array_values($segments) as $index => $qty) {
            $next = $pos + ((int)$qty / $safeTotal * 100);
            $parts[] = $colors[$index] . ' ' . round($pos, 3) . '% ' . round($next, 3) . '%';
            $pos = $next;
        }
        $donut = array_sum($segments) > 0 ? 'conic-gradient(' . implode(',', $parts) . ')' : 'conic-gradient(#d8e4f8 0% 100%)';
        ?>
        <div class="ws-r5-distribution-grid"><div class="ws-r5-donut" style="background:<?= htmlspecialchars($donut, ENT_QUOTES, 'UTF-8') ?>"><span><strong><?= (int)$total ?></strong><small>Painéis</small></span></div>
          <ul><?php foreach ($segments as $label => $qty): ?><li><span class="ws-r5-dot ws-r5-dot-<?= htmlspecialchars(strtolower(str_replace(' ', '-', $label)), ENT_QUOTES, 'UTF-8') ?>"></span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?><strong><?= (int)$qty ?></strong></li><?php endforeach; ?></ul>
        </div>
      </section>
      <section class="panel ws-r5-latest">
        <div class="panel-head">Últimos painéis <span class="small"><?= count($rows) ?> no total</span></div>
        <div class="ws-r5-latest-list">
        <?php foreach(array_slice($rows, 0, 4) as $r): ?>
        <div><span>#<?= (int)$r['id'] ?></span><strong><?= htmlspecialchars((string)$r['name'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars((string)$r['created_at'], ENT_QUOTES, 'UTF-8') ?></small></div>
        <?php endforeach; ?>
        <?php if(!$rows):?><p class="ws-r5-empty">Nenhum painel cadastrado.</p><?php endif; ?>
        </div>
      </section>
      <section class="panel ws-r5-activity">
        <div class="panel-head">Atividade recente</div>
        <div class="ws-r5-activity-list">
        <?php foreach ($wsR5Recent as $log): ?>
          <div><i aria-hidden="true">●</i><span><?= htmlspecialchars((string)$log['action'], ENT_QUOTES, 'UTF-8') ?> <small>· Painel #<?= (int)$log['tenant_id'] ?></small></span><time><?= htmlspecialchars((string)$log['created_at'], ENT_QUOTES, 'UTF-8') ?></time></div>
        <?php endforeach; ?>
        <?php if(!$wsR5Recent):?><p class="ws-r5-empty">Nenhuma atividade registrada.</p><?php endif; ?>
        </div>
      </section>
    </div>
    <div class="panel" id="ws-saas-trial" style="margin-top:24px">
        <div class="panel-head">Duração do teste grátis</div>
        <form method="post" class="ws3-config-row">
         <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>">
         <input type="hidden" name="action" value="save_trial_hours">
         <label>Período de teste dos NOVOS cadastros (horas)
           <input type="number" name="trial_hours" min="1" max="720" value="<?= (int)$trialHours ?>" required>
         </label>
         <div style="align-self:end"><button type="submit" class="btn renew">Salvar período</button><p class="small">24 horas é o padrão. Alterar não muda a validade dos clientes já cadastrados.</p></div>
        </form>
    </div>
    <div class="panel" style="margin-top:24px">
      <div class="panel-head">Confirmação do WhatsApp no cadastro</div>
      <form method="post" class="ws3-config-row"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="save_signup_otp">
      <label>Exigir código de 6 dígitos no WhatsApp de novos assinantes
      <select name="require_whatsapp_otp"><option value="1" <?=wsUpgradeRequiresOtp()?'selected':''?>>Ativado</option></select></label>
      <div style="align-self:end"><button type="submit" class="btn renew">Salvar confirmação</button><p class="small">Só ative após conectar o WhatsApp do administrador. O sistema testa a conexão antes de ativar. Se desconectar depois, novos cadastros não conseguirão receber o código.</p></div></form>
    </div>
    <div class="panel" id="ws-saas-plans" style="margin-top:24px">
        <div class="panel-head">Planos de assinatura dos painéis</div>
        <p class="small">O site e o botão Renovar assinatura usam estes mesmos planos. Uma cobrança já criada mantém o preço original.</p>
        <?php foreach ($plans as $plan): ?><form method="post" class="plan-editor" style="display:grid;grid-template-columns:1.3fr .7fr .5fr 2fr auto;gap:8px;align-items:center;margin:10px 0">
            <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="save_plan"><input type="hidden" name="plan_id" value="<?= (int)$plan['id'] ?>"><input type="hidden" name="active" value="<?= (int)$plan['active'] ?>">
            <input name="name" value="<?=htmlspecialchars($plan['name'],ENT_QUOTES,'UTF-8')?>" placeholder="Nome"><input name="amount" value="<?=number_format((int)$plan['amount_cents']/100,2,',','.')?>" placeholder="Valor"><input type="number" name="duration_days" value="<?= (int)$plan['duration_days'] ?>" min="1" max="3660"><input name="description" value="<?=htmlspecialchars($plan['description'],ENT_QUOTES,'UTF-8')?>" placeholder="Descrição"><button class="btn renew" type="submit">Salvar</button>
        </form><form method="post" style="display:inline"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="toggle_plan"><input type="hidden" name="plan_id" value="<?= (int)$plan['id'] ?>"><button class="btn <?=((int)$plan['active']?'block':'activate')?>" type="submit"><?=((int)$plan['active']?'Desativar':'Ativar')?> <?=htmlspecialchars($plan['name'],ENT_QUOTES,'UTF-8')?></button></form><?php endforeach; ?>
        <form method="post" class="plan-editor" style="display:grid;grid-template-columns:1.3fr .7fr .5fr 2fr auto;gap:8px;align-items:center;margin-top:18px"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="save_plan"><input type="hidden" name="plan_id" value="0"><input name="name" placeholder="Novo plano"><input name="amount" placeholder="100,00"><input type="number" name="duration_days" value="30" min="1" max="3660"><input name="description" placeholder="Descrição"><button class="btn renew" type="submit">Adicionar</button></form>
        <div id="ws-saas-discounts" style="padding:18px 0;border-top:1px solid #294369;margin-top:20px"><strong style="font-size:18px">Promoções por plano</strong><p class="small">Descontos de 0% a 50%. Só alteram cobranças novas, preservando valores já emitidos.</p>
        <?php foreach ($plans as $plan): $dSt=$db->prepare('SELECT discount_percent,active FROM ws_upgrade_discounts WHERE plan_id=?');$dSt->execute([(int)$plan['id']]);$dPromo=$dSt->fetch(PDO::FETCH_ASSOC) ?: []; $discount=(int)($dPromo['discount_percent']??0); $dActive=(int)($dPromo['active']??0); ?>
        <form class="plan-editor" method="post" style="display:grid;grid-template-columns:1fr 100px 110px auto;gap:8px;align-items:center;margin:10px 0">
        <input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="save_discount"><input type="hidden" name="_section" value="ws-saas-discounts"><input type="hidden" name="plan_id" value="<?=(int)$plan['id']?>">
        <span><?=htmlspecialchars((string)$plan['name'],ENT_QUOTES,'UTF-8')?></span><input type="number" name="discount_percent" min="0" max="50" value="<?=$discount?>" aria-label="Desconto percentual"><label style="display:flex;gap:6px"><input type="checkbox" name="discount_active" value="1" <?=$dActive?'checked':''?>> Ativo</label><button class="btn renew" type="submit">Salvar desconto</button>
        </form><?php endforeach;?></div>
    </div>
    <div class="panel" id="ws-saas-payments" style="margin-top:24px">
      <div class="panel-head">Mercado Pago — cobrança dos painéis</div>
      <p class="small" style="padding:0 20px">Selecione a conta recebedora e configure as credenciais diretamente nesta central. O teste abaixo apenas consulta a conta; não gera Pix nem cobrança.</p>
      <form class="ws3-config-row" method="post"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="save_merchant">
      <label>Administrador recebedor<select name="merchant_id" required>
      <?php foreach($masterMerchants as $merchant):?><option value="<?=(int)$merchant['id']?>" <?=(int)$saasSettings['merchant_id']===(int)$merchant['id']?'selected':''?>><?=htmlspecialchars((string)$merchant['username'],ENT_QUOTES,'UTF-8')?> (ID <?=(int)$merchant['id']?>)</option><?php endforeach;?></select></label>
      <div style="align-self:end"><button class="btn renew" type="submit">Salvar recebedor</button></div></form>
      <div style="padding:0 20px 22px;display:flex;gap:12px;flex-wrap:wrap;align-items:center">
       <form method="post"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="_section" value="ws-saas-payments"><?php require __DIR__.'/includes/ws_mp_guide.php'; ?><label>Access Token privado do Mercado Pago<input type="password" name="access_token" autocomplete="new-password" placeholder="Em branco mantém atual"></label><label>Assinatura secreta — obtida em Webhooks<input type="password" name="webhook_secret" autocomplete="new-password" placeholder="Em branco mantém atual"></label><button class="btn renew" name="action" value="save_saas_gateway">Salvar integração no admin</button><button class="btn renew" name="action" value="test_mp_token">Testar dados preenchidos</button></form>
       <span class="small">Configure também a assinatura Webhook do Mercado Pago antes de receber pagamentos reais.</span>
      </div>
    </div>
    <div class="panel" id="ws-saas-news" style="margin-top:24px">
      <div class="panel-head">Publicar Novidades para todos os painéis</div>
      <form method="post" action="/superadmin.php" enctype="multipart/form-data" class="ws3-news-editor"><input type="hidden" name="_section" value="ws-saas-news"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="publish_news">
        <label>Título do comunicado<input type="text" name="news_title" maxlength="120" required></label>
        <label>Mensagem<textarea name="news_body" maxlength="3000" required></textarea></label>
        <label>Anexo (TXT, MD ou PDF, até 2 MB)<input type="file" name="news_file" accept=".txt,.md,.pdf"></label><button class="btn renew" type="submit">Publicar para todos os painéis</button>
      </form>
      <p class="ws19-news-help">Gerencie os comunicados enviados aos painéis. <strong>Ocultar</strong> preserva o histórico; <strong>Excluir</strong> apaga definitivamente o comunicado e o anexo.</p>
      <?php if(!$wsNewsAdmin):?><p class="ws19-news-help">Nenhum comunicado cadastrado.</p><?php endif;?>
      <div class="ws19-news-admin-list">
      <?php foreach($wsNewsAdmin as $news): $isActive=(int)$news['active']===1; ?>
      <article class="ws19-admin-news-row">
        <div class="ws19-admin-news-data"><div class="ws19-admin-news-meta"><time datetime="<?=htmlspecialchars(date(DATE_ATOM,(int)$news['published_at']),ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars(date('d/m/Y H:i',(int)$news['published_at']))?></time><span class="ws19-admin-news-state <?= $isActive?'ws19-live':'ws19-hidden' ?>"><?= $isActive?'Publicado':'Oculto' ?></span></div><h3><?=htmlspecialchars((string)$news['title'],ENT_QUOTES,'UTF-8')?></h3><p><?=nl2br(htmlspecialchars((string)$news['body'],ENT_QUOTES,'UTF-8'))?></p></div>
        <div class="ws19-admin-news-actions">
          <form method="post" action="/superadmin.php" onsubmit="return confirm('<?= $isActive?'Ocultar este comunicado dos painéis?':'Republicar este comunicado para todos os painéis?' ?>')"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="_section" value="ws-saas-news"><input type="hidden" name="action" value="<?= $isActive?'hide_news':'restore_news' ?>"><input type="hidden" name="news_id" value="<?=(int)$news['id']?>"><button type="submit" class="btn <?= $isActive?'block':'activate' ?>"><?= $isActive?'Ocultar':'Republicar' ?></button></form>
          <form method="post" action="/superadmin.php" onsubmit="return confirm('ATENÇÃO: excluir DEFINITIVAMENTE este comunicado e seu anexo? A ação não poderá ser desfeita.')"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="_section" value="ws-saas-news"><input type="hidden" name="action" value="delete_news"><input type="hidden" name="news_id" value="<?=(int)$news['id']?>"><button type="submit" class="btn delete">Excluir definitivamente</button></form>
        </div>
      </article>
      <?php endforeach; ?>
      </div>
    </div>
    <?php require __DIR__.'/includes/ws_r12_requests_admin.php'; require __DIR__.'/includes/ws_v17_admin.php'; ?>
    <div class="panel" id="ws-saas-notices" style="margin-top:24px">
        <div class="panel-head">WhatsApp exclusivo do Superadmin · Evolution e cobranças</div>
        <?php require __DIR__.'/includes/ws_r12_evolution_view.php'; ?>
        <form method="post" class="saas-notification-form"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="save_saas_notifications">
        <label style="display:flex;gap:10px;align-items:center;margin:14px 0"><input type="checkbox" name="notifications_enabled" value="1" <?=((int)($saasSettings['notifications_enabled']??0)?'checked':'')?>> Ativar cobranças automáticas pelo WhatsApp</label>
        <?php foreach (['manual'=>'Cobrança manual','before_5'=>'5 dias antes','before_3'=>'3 dias antes','due'=>'No vencimento','after_3'=>'3 dias após o vencimento','suspended'=>'Serviço suspenso','trial_60'=>'Teste grátis: 1 hora antes','trial_end'=>'Teste grátis encerrado','paid'=>'Confirmação de pagamento'] as $key=>$label): ?><div style="display:block;margin:12px 0"><strong><?=htmlspecialchars($label)?></strong><?php $rule=wsV17Rule($key); if($key!=="manual"): ?><label><input type="checkbox" name="rule_enabled[<?=$key?>]" value="1" <?=$rule["enabled"]?"checked":""?>> Usar este envio</label><?php if(in_array($key,['before_5','before_3','due','after_3'],true)): ?><label>Horário (Brasília) <input type="time" name="rule_time[<?=$key?>]" value="<?=htmlspecialchars($rule['send_time']?:'09:00')?>"></label><?php else: ?><p><?=htmlspecialchars(['suspended'=>'Automático após o fim do dia do vencimento (23:59, Brasília), se não houver pagamento.','trial_60'=>'Automático na última hora do teste, antes do vencimento.','trial_end'=>'Automático ao encerrar o prazo exato do teste.','paid'=>'Automático após o pagamento confirmado e a renovação. Não depende de horário.'][$key]??'')?></p><?php endif; ?><?php else: ?><p>Envio solicitado em Aluguéis e envios, processado na próxima execução do worker.</p><?php endif; ?><textarea name="template_<?=$key?>" rows="3" style="width:100%;margin-top:5px"><?=htmlspecialchars(str_replace('\\n',"\n",(string)$saasTemplates[$key]))?></textarea></div><?php endforeach; ?>
        <button class="btn renew" type="submit">Salvar avisos da Evolution</button></form>
    </div>
</div>
<footer class="ws12-admin-credit">Desenvolvido por WebStream</footer>
<script>
(function(){var btn=document.getElementById('wsR5ThemeToggle');if(!btn)return;btn.addEventListener('click',function(){var cur=document.documentElement.dataset.wsTheme==='dark'?'dark':'light';var next=cur==='dark'?'light':'dark';document.documentElement.dataset.wsTheme=next;try{localStorage.setItem('webstream.theme',next)}catch(e){};});})();
</script>
<script src="/assets/js/ws-r12.js?r22=1"></script><script src="/assets/js/ws-r12-admin.js?r22=1"></script>
</body>
</html>
