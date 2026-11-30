<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/notices.php';

panelStartSession();
$authUser = panelRequireLogin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function noticeJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    if (!panelIsSuperAdmin($authUser)) {
        noticeJson(['ok'=>false,'error'=>'Somente o Super Admin pode gerenciar avisos.'], 403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        noticeJson(['ok'=>false,'error'=>'Método inválido.'], 405);
    }
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        noticeJson(['ok'=>false,'error'=>'Sessão expirada. Atualize a página.'], 419);
    }

    panelEnsureNoticesSchema();
    $db = panelDb();
    $action = trim((string)($_POST['action'] ?? 'save'));

    if ($action === 'save') {
        $id = max(0, (int)($_POST['id'] ?? 0));
        $title = trim((string)($_POST['title'] ?? ''));
        $body = panelNoticeSanitizeHtml((string)($_POST['body_html'] ?? ''));
        $plainBody = trim(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $order = (int)($_POST['sort_order'] ?? 0);
        $placement = trim((string)($_POST['placement'] ?? 'list'));
        $color = trim((string)($_POST['color'] ?? 'blue'));
        $from = panelNoticeNormalizeDateTime((string)($_POST['visible_from'] ?? ''));
        $until = panelNoticeNormalizeDateTime((string)($_POST['visible_until'] ?? ''));

        if ($title === '') {
            throw new InvalidArgumentException('Informe o título do aviso.');
        }
        if (function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') > 180 : strlen($title) > 180) {
            throw new InvalidArgumentException('O título pode ter no máximo 180 caracteres.');
        }
        if ($plainBody === '') {
            throw new InvalidArgumentException('Informe a descrição do aviso.');
        }
        if (!in_array($placement, ['list','panel','both'], true)) {
            throw new InvalidArgumentException('Local de exibição inválido.');
        }
        if (!in_array($color, ['blue','red','green','yellow','purple','gray'], true)) {
            $color = 'blue';
        }
        if (strtotime($from) > strtotime($until)) {
            throw new InvalidArgumentException('A data final deve ser posterior à data inicial.');
        }

        $now = date('Y-m-d H:i:s');
        if ($id > 0) {
            $exists = $db->prepare('SELECT id FROM panel_notices WHERE id=:id LIMIT 1');
            $exists->execute([':id'=>$id]);
            if (!$exists->fetchColumn()) {
                throw new RuntimeException('Aviso não encontrado.');
            }
            $st = $db->prepare("UPDATE panel_notices SET
                title=:title, body_html=:body, sort_order=:sort_order,
                placement=:placement, color=:color, visible_from=:visible_from,
                visible_until=:visible_until, updated_at=:updated_at
                WHERE id=:id");
            $st->execute([
                ':title'=>$title, ':body'=>$body, ':sort_order'=>$order,
                ':placement'=>$placement, ':color'=>$color, ':visible_from'=>$from,
                ':visible_until'=>$until, ':updated_at'=>$now, ':id'=>$id,
            ]);
            noticeJson(['ok'=>true,'message'=>'Aviso atualizado com sucesso.','id'=>$id]);
        }

        $st = $db->prepare("INSERT INTO panel_notices(
            title,body_html,sort_order,placement,color,visible_from,visible_until,
            created_by_type,created_by_id,created_at,updated_at
        ) VALUES(
            :title,:body,:sort_order,:placement,:color,:visible_from,:visible_until,
            :creator_type,:creator_id,:created_at,:updated_at
        )");
        $st->execute([
            ':title'=>$title,
            ':body'=>$body,
            ':sort_order'=>$order,
            ':placement'=>$placement,
            ':color'=>$color,
            ':visible_from'=>$from,
            ':visible_until'=>$until,
            ':creator_type'=>(string)($authUser['account_type'] ?? 'super_admin'),
            ':creator_id'=>(int)($authUser['account_id'] ?? 0),
            ':created_at'=>$now,
            ':updated_at'=>$now,
        ]);
        noticeJson(['ok'=>true,'message'=>'Aviso criado com sucesso.','id'=>(int)$db->lastInsertId()]);
    }

    if ($action === 'delete') {
        $id = max(0, (int)($_POST['id'] ?? 0));
        if ($id <= 0) {
            throw new InvalidArgumentException('Aviso inválido.');
        }
        $st = $db->prepare('DELETE FROM panel_notices WHERE id=:id');
        $st->execute([':id'=>$id]);
        if (!$st->rowCount()) {
            throw new RuntimeException('Aviso não encontrado.');
        }
        noticeJson(['ok'=>true,'message'=>'Aviso excluído com sucesso.']);
    }

    noticeJson(['ok'=>false,'error'=>'Ação inválida.'], 400);
} catch (Throwable $e) {
    noticeJson([
        'ok'=>false,
        'error'=>$e->getMessage(),
    ], $e instanceof InvalidArgumentException ? 422 : 400);
}
