<?php
declare(strict_types=1);
$pageTitle = 'Perfil';
$activeMenu = 'perfil';
$pageStyles = ['assets/css/account.css?v=20260831-r22'];
$pageScripts = ['assets/js/account.js?v=20260831-r31'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/account.php';
panelStartSession();
$user = panelRequireLogin();
$profile = panelAccountProfile($user);
$csrf = panelCsrfToken();
require __DIR__ . '/includes/header.php';
?>
<section class="account-page profile-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="account-card">
        <div class="account-card-head"><div><h2>Perfil</h2><p>Atualize seus dados e preferências do painel.</p></div><span class="profile-role"><?= panelE((string)$user['role_name']) ?></span></div>
        <form id="profileForm" class="profile-form">
            <input type="hidden" name="_csrf" value="<?= panelE($csrf) ?>">
            <div class="profile-row"><label>Nome</label><input name="display_name" value="<?= panelE((string)$profile['display_name']) ?>" placeholder="Seu nome"></div>
            <div class="profile-row"><label>E-mail <em>*</em></label><input type="email" name="email" required value="<?= panelE((string)$profile['email']) ?>" placeholder="Obrigatório"></div>
            <div class="profile-row"><label>Telegram</label><input name="telegram" value="<?= panelE((string)$profile['telegram']) ?>" placeholder="Opcional"></div>
            <div class="profile-row"><label>Mostre meu Telegram para os meus revendas</label><select name="show_telegram_resellers"><option value="0" <?= empty($profile['show_telegram_resellers'])?'selected':'' ?>>Não</option><option value="1" <?= !empty($profile['show_telegram_resellers'])?'selected':'' ?>>Sim</option></select><div class="profile-help">Apenas seus revendas diretos verão seu Telegram.</div></div>
            <div class="profile-row"><label>Mostrar meu Telegram na área do cliente</label><select name="show_telegram_clients"><option value="0" <?= empty($profile['show_telegram_clients'])?'selected':'' ?>>Não</option><option value="1" <?= !empty($profile['show_telegram_clients'])?'selected':'' ?>>Sim</option></select><div class="profile-help">Se ativado, seus clientes poderão visualizar seu Telegram nas áreas liberadas.</div></div>
            <div class="profile-row"><label>WhatsApp</label><input name="whatsapp" value="<?= panelE((string)$profile['whatsapp']) ?>" placeholder="Opcional"><small>Incluindo o código do país — ex.: 55 11 99999 3333</small></div>
            <div class="profile-row"><label>Mostre meu WhatsApp para os meus revendas</label><select name="show_whatsapp_resellers"><option value="0" <?= empty($profile['show_whatsapp_resellers'])?'selected':'' ?>>Não</option><option value="1" <?= !empty($profile['show_whatsapp_resellers'])?'selected':'' ?>>Sim</option></select><div class="profile-help">Apenas seus revendas diretos verão seu WhatsApp.</div></div>
            <div class="profile-row"><label>Mostrar meu WhatsApp na área do cliente</label><select name="show_whatsapp_clients"><option value="0" <?= empty($profile['show_whatsapp_clients'])?'selected':'' ?>>Não</option><option value="1" <?= !empty($profile['show_whatsapp_clients'])?'selected':'' ?>>Sim</option></select><div class="profile-help">Se ativado, seus clientes poderão visualizar seu WhatsApp nas áreas liberadas.</div></div>
            <div class="profile-row"><label>Idioma</label><select name="language"><option value="pt-BR" selected>🇧🇷 Português</option></select></div>
            <div class="profile-row"><label>Permitir que meu master renove meus mensalistas</label><select name="master_can_renew_memberships"><option value="0" <?= empty($profile['master_can_renew_memberships'])?'selected':'' ?>>Não</option><option value="1" <?= !empty($profile['master_can_renew_memberships'])?'selected':'' ?>>Sim</option></select></div>
            <div class="profile-row"><label>Permitir que meu master veja os dados pessoais dos meus clientes e revendas</label><select name="master_can_view_personal"><option value="0" <?= empty($profile['master_can_view_personal'])?'selected':'' ?>>Não</option><option value="1" <?= !empty($profile['master_can_view_personal'])?'selected':'' ?>>Sim</option></select></div>
            <div class="profile-row"><label>Mostrar ganhos no Dashboard</label><select name="show_earnings_dashboard"><option value="1" <?= !empty($profile['show_earnings_dashboard'])?'selected':'' ?>>Sim</option><option value="0" <?= empty($profile['show_earnings_dashboard'])?'selected':'' ?>>Não</option></select></div>
            <div class="profile-row"><label>Lembrar filtro das páginas</label><select name="remember_filters"><option value="1" <?= !empty($profile['remember_filters'])?'selected':'' ?>>Sim</option><option value="0" <?= empty($profile['remember_filters'])?'selected':'' ?>>Não</option></select></div>
            <div class="profile-save"><button type="submit"><i class="fa-solid fa-floppy-disk"></i> Salvar alterações</button></div>
        </form>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
