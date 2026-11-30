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

function outPrice(array $data, int $status=200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!panelIsSuperAdmin($user)) outPrice(['ok'=>false,'error'=>'Acesso negado.'],403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') outPrice(['ok'=>false,'error'=>'Método inválido.'],405);
if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) outPrice(['ok'=>false,'error'=>'Sessão inválida. Atualize a página.'],419);

try {
    if ((string)($_POST['action'] ?? '') !== 'save_price') throw new InvalidArgumentException('Ação inválida.');
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) throw new InvalidArgumentException('Plano inválido.');
    $plan = panelGetPlan($id);
    if (!$plan || !empty($plan['is_test'])) throw new RuntimeException('Plano comercial não encontrado.');

    $raw = trim((string)($_POST['my_price'] ?? ''));
    $normalized = str_replace(['R$',' ','\u{00A0}', '.'], ['', '', '', ''], $raw);
    // Se houver vírgula, ela é decimal; caso contrário preserva ponto decimal do POST técnico.
    if (str_contains($raw, ',')) {
        $normalized = str_replace(',', '.', $normalized);
    } else {
        $normalized = trim(str_replace('R$', '', $raw));
    }
    if ($normalized === '' || !is_numeric($normalized)) throw new InvalidArgumentException('Informe um preço válido.');
    $price = round((float)$normalized,2);
    if ($price < 0) throw new InvalidArgumentException('O preço não pode ser negativo.');

    $st = panelDb()->prepare('UPDATE plans SET my_price=:price,updated_at=:updated WHERE id=:id AND is_test=0');
    $st->execute([':price'=>$price,':updated'=>date('Y-m-d H:i:s'),':id'=>$id]);
    panelServerAudit((int)$plan['server_id'],'plan_price_update','Preço comercial atualizado: '.(string)$plan['name'].' => R$ '.number_format($price,2,',','.'));
    outPrice(['ok'=>true,'message'=>'Preço atualizado com sucesso.','price'=>$price,'formatted'=>'R$ '.number_format($price,2,',','.')]);
} catch (Throwable $e) {
    outPrice(['ok'=>false,'error'=>$e->getMessage()],422);
}
