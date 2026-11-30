<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/panel_db.php';

panelStartSession();
$user = panelRequireLogin(true);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function tplOut(array $data, int $status=200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (!panelIsSuperAdmin($user)) tplOut(['ok'=>false,'error'=>'Acesso negado.'],403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') tplOut(['ok'=>false,'error'=>'Método inválido.'],405);
if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) tplOut(['ok'=>false,'error'=>'Sessão inválida. Atualize a página.'],419);
try {
    if ((string)($_POST['action'] ?? '') !== 'save_template') throw new InvalidArgumentException('Ação inválida.');
    $serverId = (int)($_POST['server_id'] ?? 0);
    $server = panelGetServer($serverId);
    if (!$server) throw new RuntimeException('Servidor não encontrado.');
    $template = trim((string)($_POST['template_text'] ?? ''));
    if ($template === '') throw new InvalidArgumentException('O template não pode ficar vazio.');
    if (mb_strlen($template,'UTF-8') > 30000) throw new InvalidArgumentException('O template é muito grande.');
    $language = trim((string)($_POST['template_language'] ?? 'pt-BR')) ?: 'pt-BR';
    $st = panelDb()->prepare('UPDATE servers SET template_language=:lang,template_text=:tpl,updated_at=:updated WHERE id=:id');
    $st->execute([':lang'=>$language,':tpl'=>$template,':updated'=>date('Y-m-d H:i:s'),':id'=>$serverId]);
    panelServerAudit($serverId,'playlist_template_update','Template padrão atualizado para o servidor '.(string)$server['name']);
    tplOut(['ok'=>true,'message'=>'Template salvo com sucesso.']);
} catch (Throwable $e) {
    tplOut(['ok'=>false,'error'=>$e->getMessage()],422);
}
