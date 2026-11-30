<?php
declare(strict_types=1);

$pageTitle = 'Tickets de Suporte';
$activeMenu = 'tickets';
$pageStyles = ['assets/css/support.css?v=20260831-r22'];
$pageScripts = ['assets/js/support.js?v=20260831-r22'];

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/support.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelSettingBool('general.tickets_enabled', true)) { http_response_code(403); exit('Os Tickets de Suporte estão desativados nas Configurações Gerais.'); }
$csrf = panelCsrfToken();
$isAdmin = panelIsSuperAdmin($authUser);
$db = panelDb();

$q = trim((string)($_GET['q'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$selectedThread = (int)($_GET['thread'] ?? 0);
$threads = [];
$thread = null;
$messages = [];

function supportExcerpt(string $value, int $limit=90): string {
    if (function_exists('mb_strimwidth')) return mb_strimwidth($value,0,$limit,'…','UTF-8');
    return strlen($value)>$limit ? substr($value,0,$limit-3).'...' : $value;
}

if ($isAdmin) {
    $threads = panelSupportAdminThreads($q, $status);
    if ($selectedThread <= 0 && !empty($threads)) {
        $selectedThread = (int)$threads[0]['id'];
    }
    if ($selectedThread > 0) {
        $st = $db->prepare("SELECT t.*,r.username,r.customer_name,r.email FROM support_threads t
            INNER JOIN resellers r ON r.id=t.reseller_id WHERE t.id=:id LIMIT 1");
        $st->execute([':id'=>$selectedThread]);
        $thread = $st->fetch() ?: null;
        if ($thread) $messages = panelSupportMessages($selectedThread, $authUser);
    }
} else {
    $thread = panelSupportThreadForReseller((int)$authUser['account_id'], true);
    if ($thread) {
        $selectedThread = (int)$thread['id'];
        $messages = panelSupportMessages($selectedThread, $authUser);
        $st = $db->prepare('SELECT r.username,r.customer_name,r.email FROM resellers r WHERE r.id=:id');
        $st->execute([':id'=>(int)$authUser['account_id']]);
        $identity = $st->fetch() ?: [];
        $thread = array_merge($thread, $identity);
    }
}

require __DIR__ . '/includes/header.php';
?>
<section class="support-page <?= $isAdmin ? 'is-admin' : 'is-reseller' ?>" data-csrf="<?= panelE($csrf) ?>" data-thread-id="<?= $selectedThread ?>">
    <?php if ($isAdmin): ?>
    <aside class="support-sidebar">
        <form class="support-filters" method="get">
            <div class="support-search"><i class="fa-solid fa-magnifying-glass"></i><input name="q" value="<?= panelE($q) ?>" placeholder="Pesquisar por usuário ou nome"></div>
            <select name="status" onchange="this.form.submit()">
                <option value="" <?= $status===''?'selected':'' ?>>Todos os tickets</option>
                <option value="waiting" <?= $status==='waiting'?'selected':'' ?>>Aguardando Resposta</option>
                <option value="answered" <?= $status==='answered'?'selected':'' ?>>Respondidos</option>
                <option value="archived" <?= $status==='archived'?'selected':'' ?>>Arquivados</option>
                <option value="blocked" <?= $status==='blocked'?'selected':'' ?>>Bloqueados</option>
            </select>
            <button type="button" class="support-delete-all" id="deleteAllTickets"><i class="fa-solid fa-trash"></i> Excluir todos os tickets</button>
        </form>

        <div class="support-thread-list">
            <?php if (!$threads): ?>
                <div class="support-empty-list"><i class="fa-regular fa-comments"></i><span>Nenhum atendimento encontrado.</span></div>
            <?php endif; ?>
            <?php foreach ($threads as $item): ?>
                <a class="support-thread-item <?= (int)$item['id']===$selectedThread?'active':'' ?>" href="?<?= http_build_query(array_filter(['q'=>$q,'status'=>$status,'thread'=>(int)$item['id']], fn($v)=>$v!=='')) ?>">
                    <div class="thread-main">
                        <strong><?= panelE((string)($item['customer_name'] ?: $item['username'])) ?></strong>
                        <small><?= panelE((string)$item['username']) ?><?= $item['email'] ? ' • '.panelE((string)$item['email']) : '' ?></small>
                        <p><?= panelE(supportExcerpt((string)($item['last_message'] ?? ''), 90)) ?></p>
                    </div>
                    <div class="thread-meta">
                        <?php if ((int)$item['unread_count']>0): ?><span class="thread-unread"><?= min(99,(int)$item['unread_count']) ?></span><?php endif; ?>
                        <small><?= panelE((string)($item['last_message_at'] ?: '')) ?></small>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </aside>
    <?php endif; ?>

    <div class="support-chat">
        <?php if (!$thread): ?>
            <div class="support-select-empty">
                <i class="fa-regular fa-comments"></i>
                <h2>Selecione uma mensagem</h2>
                <p>Escolha um atendimento ao lado para visualizar a conversa.</p>
            </div>
        <?php else: ?>
            <header class="support-chat-head">
                <div>
                    <strong><?= $isAdmin ? panelE((string)($thread['customer_name'] ?: $thread['username'])) : 'Suporte do Painel' ?></strong>
                    <span><?= $isAdmin ? panelE((string)$thread['username']) : 'Fale diretamente com o suporte do Super Admin.' ?></span>
                </div>
                <span class="ticket-status status-<?= panelE((string)$thread['status']) ?>"><?= panelE(match((string)$thread['status']){'waiting'=>'Aguardando resposta','answered'=>'Respondido','archived'=>'Arquivado','blocked'=>'Bloqueado',default=>'Aberto'}) ?></span>
            </header>

            <div class="support-messages" id="supportMessages">
                <?php if (!$messages): ?>
                    <div class="support-first-message"><i class="fa-regular fa-message"></i><strong>Nenhuma mensagem ainda</strong><span>Envie a primeira mensagem para iniciar o atendimento.</span></div>
                <?php endif; ?>
                <?php foreach ($messages as $msg):
                    $mine = $isAdmin ? $msg['sender_type']==='super_admin' : $msg['sender_type']==='reseller';
                ?>
                    <div class="support-message <?= $mine?'mine':'theirs' ?>">
                        <div class="message-bubble"><?= nl2br(panelE((string)$msg['body'])) ?></div>
                        <small><?= panelE((string)$msg['created_at']) ?></small>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="support-compose <?= (string)$thread['status']==='blocked' && !$isAdmin ? 'disabled':'' ?>">
                <?php if ((string)$thread['status']==='blocked' && !$isAdmin): ?>
                    <div class="support-blocked-note"><i class="fa-solid fa-ban"></i> Este atendimento está bloqueado pelo suporte.</div>
                <?php else: ?>
                    <textarea id="supportMessageInput" maxlength="5000" placeholder="Digite sua mensagem... Enter para enviar"></textarea>
                    <div class="support-compose-actions">
                        <?php if ($isAdmin): ?>
                            <div class="admin-ticket-actions">
                                <button type="button" class="archive" data-ticket-status="<?= (string)$thread['status']==='archived'?'waiting':'archived' ?>"><i class="fa-solid fa-box-archive"></i> <?= (string)$thread['status']==='archived'?'Reabrir':'Arquivar' ?></button>
                                <button type="button" class="block" data-ticket-status="<?= (string)$thread['status']==='blocked'?'waiting':'blocked' ?>"><i class="fa-solid fa-ban"></i> <?= (string)$thread['status']==='blocked'?'Desbloquear':'Bloquear' ?></button>
                            </div>
                        <?php endif; ?>
                        <button type="button" class="send" id="sendSupportMessage"><i class="fa-solid fa-paper-plane"></i> Enviar</button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
<script>window.WEBSTREAM_SUPPORT={csrf:<?= json_encode($csrf) ?>,threadId:<?= $selectedThread ?>,isAdmin:<?= $isAdmin?'true':'false' ?>};</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
