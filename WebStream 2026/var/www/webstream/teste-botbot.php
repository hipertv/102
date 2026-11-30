<?php
declare(strict_types=1);

$pageTitle = 'BotBot Teste Automático';
$activeMenu = 'teste_automatico_botbot';
$pageStyles = ['assets/css/automatic-tests.css?v=20260831-r18'];
$pageScripts = ['assets/js/automatic-tests.js?v=20260831-r18'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/automatic_tests.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser) && !panelUserCan('chatbot.auto_test', $authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Teste Automático.');
}

automaticTestEnsureSchema();
$csrf = panelCsrfToken();
$ownerId = automaticTestOwnerId($authUser);
$plans = automaticTestEligiblePlans($authUser);
$groups = [];
$globalTrialBlock = panelTrialBlockerActiveRule();
$globalTrialBlocked = is_array($globalTrialBlock);
$globalTrialMessage = $globalTrialBlocked ? panelTrialBlockerMessage($globalTrialBlock) : '';

foreach ($plans as $plan) {
    $link = automaticTestEnsureLink($ownerId, (int)$plan['id']);
    $plan['auto_link'] = $link;
    $groups[(string)$plan['server_name']][] = $plan;
}

$balance = null;
$requiredTestCredits = panelSettingBool('clients.chatbot_unlimited_tests', false) ? 0.0 : panelResellerRequiredTestCredits();
$infinite = panelIsSuperAdmin($authUser) || panelUserCan('credits.infinite', $authUser);
if (!$infinite && $ownerId > 0) {
    $st = panelDb()->prepare('SELECT credits FROM resellers WHERE id=:id AND tenant_id=:tenant_id LIMIT 1');
    $st->execute([':id'=>$ownerId]);
    $balance = (float)($st->fetchColumn() ?: 0);
}

require __DIR__ . '/includes/header.php';
?>
<section class="automatic-tests-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="auto-page-head">
        <div>
            <h1>BotBot Teste Automático</h1>
            <p>Cada URL recebe um POST JSON no padrão BotBot, cria um teste real no servidor e devolve login e senha no formato esperado pelo aplicativo.</p>
        </div>
        <div class="auto-status <?= ($infinite || ($balance !== null && $balance >= $requiredTestCredits)) ? 'ok' : 'warning' ?>">
            <i class="fa-solid <?= $infinite ? 'fa-infinity' : 'fa-coins' ?>"></i>
            <span><?= $infinite ? 'Créditos ilimitados' : number_format((float)$balance, 0, ',', '.') . ' crédito(s)' ?></span>
        </div>
    </div>

    <?php if ($globalTrialBlocked): ?>
        <div class="auto-warning">
            <i class="fa-solid fa-ban"></i>
            <div><strong>Geração de testes bloqueada no painel</strong><span><?= panelE($globalTrialMessage) ?></span></div>
        </div>
    <?php endif; ?>

    <?php if (!$infinite && (float)$balance < $requiredTestCredits): ?>
        <div class="auto-warning">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <div><strong>Links temporariamente bloqueados</strong><span>Esta conta precisa ter pelo menos <?= panelE(number_format($requiredTestCredits, 0, ',', '.')) ?> crédito(s) para gerar um Teste Automático.</span></div>
        </div>
    <?php endif; ?>

    <div class="auto-info">
        <i class="fa-solid fa-shield-halved"></i>
        <div>
            <strong>Cada link pertence somente a esta conta</strong>
            <span>Os testes gerados ficam vinculados à revenda dona do link e aparecem para ela e para os níveis acima da mesma árvore. Revendas de outros ramos não veem esses clientes.</span>
        </div>
    </div>

    <?php if (!$groups): ?>
        <div class="auto-empty">
            <i class="fa-solid fa-flask"></i>
            <strong>Nenhum plano de teste disponível</strong>
            <span>Cadastre um servidor ativo e marque pelo menos um plano como Teste.</span>
        </div>
    <?php endif; ?>

    <div class="auto-groups">
        <?php foreach ($groups as $serverName => $serverPlans): ?>
            <section class="auto-server-card">
                <div class="auto-server-title">
                    <span class="server-icon"><i class="fa-solid fa-server"></i></span>
                    <div><strong><?= panelE($serverName) ?></strong><small><?= count($serverPlans) ?> plano(s) de teste</small></div>
                    <span class="server-online"><i class="fa-solid fa-circle"></i> Ativo</span>
                </div>

                <div class="auto-plan-list">
                    <?php foreach ($serverPlans as $plan): ?>
                        <article class="auto-plan" data-plan-id="<?= (int)$plan['id'] ?>">
                            <div class="auto-plan-name">
                                <strong><?= panelE((string)$plan['name']) ?><?php if (!empty($plan['adult_content'])): ?> 🔞<?php endif; ?></strong>
                                <span><?= max(1,(int)$plan['connections']) ?> conexão(ões)</span>
                            </div>
                            <div class="auto-url-row">
                                <input type="text" readonly value="<?= panelE((string)$plan['auto_link']['url']) ?>" data-auto-url>
                                <button type="button" class="copy-auto-url" data-copy-url><i class="fa-regular fa-copy"></i><span>Clique para Copiar a URL</span></button>
                                <button type="button" class="regen-auto-url" data-regenerate-plan="<?= (int)$plan['id'] ?>" title="Gerar uma nova URL"><i class="fa-solid fa-rotate"></i></button>
                            </div>
                            <div class="auto-plan-meta">
                                <span><i class="fa-solid fa-code"></i> POST JSON BotBot</span>
                                <span><i class="fa-solid fa-link"></i> URL individual</span>
                                <span><i class="fa-solid fa-user-shield"></i> Vinculado à sua revenda</span>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
</section>
<div class="automatic-toast" id="automaticToast" aria-live="polite"></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
