<?php
declare(strict_types=1);
if (!defined('WS_SUPERADMIN_ENTRY')) { http_response_code(404); exit('Não encontrado.'); }

require_once dirname(__DIR__) . '/includes/security.php';
require_once dirname(__DIR__) . '/includes/ws_saas_schema.php';
panelEnsureAuthSchema();
wsEnsureSaasSchema();
if (whiteLabelCurrentTenantId() !== 0) { http_response_code(403); exit; }

panelStartSession();

$db = panelDb();

$error='';

if($_SERVER['REQUEST_METHOD']==='POST'){

    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? ''))) { http_response_code(419); exit('Sessão expirada.'); }
    $user = trim($_POST['usuario'] ?? '');
    $pass = $_POST['senha'] ?? '';
    try {
        panelLoginRateLimitCheck($user);
    } catch (Throwable $e) {
        http_response_code(429);
        exit('Muitas tentativas de login. Aguarde alguns minutos e tente novamente.');
    }

    $st=$db->prepare("
        SELECT *
        FROM panel_accounts
        WHERE username=:u
        AND account_type='super_admin'
        AND tenant_id=0 AND status='active'
        LIMIT 1
    ");

    $st->execute([
        ':u'=>$user
    ]);

    $account=$st->fetch(PDO::FETCH_ASSOC);


    if($account && password_verify($pass,$account['password_hash'])){

        $panelAuthenticated = panelAuthenticate($user, $pass);
        panelCreateLoginSession($panelAuthenticated);
        $_SESSION['admin_saas']=true;
        $_SESSION['admin_saas_id']=$account['id'];

        header("Location: /superadmin.php");
        exit;

    }else{

        panelLoginLog($user, false, 'Credenciais administrativas inválidas', 'super_admin', 0);
        $error="Usuário ou senha inválidos.";

    }

}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<link rel="icon" type="image/png" href="/assets/img/ws-favicon-v18.png">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Admin SaaS WebStream</title>

<style>

body{
margin:0;
height:100vh;
display:flex;
align-items:center;
justify-content:center;
background:linear-gradient(135deg,#05080d,#101827);
font-family:Arial;
color:white;
}


.card{

width:380px;
background:#101827;
padding:35px;
border-radius:25px;
border:1px solid #168cff55;
box-shadow:0 20px 60px #000;

}


.logo{

text-align:center;
font-size:42px;
font-weight:900;

}


.logo span{
color:#168cff;
}


input{

width:100%;
height:50px;
margin-top:15px;
border-radius:12px;
border:0;
padding:0 15px;
background:#1c2a40;
color:white;

}


button{

margin-top:20px;
width:100%;
height:50px;
border:0;
border-radius:12px;
background:#168cff;
color:white;
font-weight:bold;

}


.error{

background:#722;
padding:12px;
border-radius:10px;

}

</style>

<link rel="stylesheet" href="/assets/css/webstream-admin.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-mega-admin.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-reference-login-v4.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-auth-saas-r5.css?r22=1">
<link rel="stylesheet" href="/assets/css/ws-auth-stability-r6.css?r22=1">
<link rel="icon" type="image/png" href="/assets/img/webstream-favicon-oficial.png?v=138" data-cat="CAT138-FAVICON-WEBSTREAM">
</head>

<body class="ws-admin-login-r5">

<div class="card">

<div class="logo"><img src="/assets/img/webstream-mark.svg" alt="" width="50" height="50"> WEB<span>STREAM</span></div>


<h3 style="text-align:center">Acesso à Central SaaS</h3><p class="ws-r5-admin-login-help">Entre com a conta de administrador MASTER.</p>


<?php if($error): ?>

<div class="error">
<?=htmlspecialchars($error)?>
</div>

<?php endif; ?>


<form method="post" action="/superadmin.php"><input type="hidden" name="_csrf" value="<?=htmlspecialchars(panelCsrfToken(), ENT_QUOTES, 'UTF-8')?>">

<input name="usuario" placeholder="Usuário administrador" autocomplete="username" required>


<input type="password" name="senha" placeholder="Senha" autocomplete="current-password" required>


<button>
ENTRAR NO ADMIN
</button>


</form>


</div>


</body>
</html>
