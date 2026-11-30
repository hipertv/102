<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/credit_packages.php';

panelStartSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function creditPackageJson(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $user = panelRequireLogin();
    if (!panelIsSuperAdmin($user)) {
        creditPackageJson(['ok' => false, 'error' => 'Acesso negado.'], 403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        creditPackageJson(['ok' => false, 'error' => 'Método inválido.'], 405);
    }
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        creditPackageJson(['ok' => false, 'error' => 'Sessão expirada. Atualize a página.'], 419);
    }

    panelEnsureCreditPackagesSchema();
    $db = panelDb();
    $action = trim((string)($_POST['action'] ?? ''));
    $catalog = panelCreditCatalogTable();
    $tenant = panelCreditTenant();
    $scoped = $tenant > 0;

    if (in_array($action, ['create', 'update'], true)) {
        $id = (int)($_POST['id'] ?? 0);
        $credits = (int)($_POST['credits'] ?? 0);
        $unitPrice = round((float)($_POST['unit_price'] ?? 0), 2);
        $status = (string)($_POST['status'] ?? 'active');
        $sortOrder = (int)($_POST['sort_order'] ?? 0);

        if ($credits < 1 || $credits > 10000000) {
            throw new InvalidArgumentException('Informe uma quantidade válida de créditos.');
        }
        if ($unitPrice <= 0 || $unitPrice > 1000000) {
            throw new InvalidArgumentException('Informe um valor por unidade maior que zero.');
        }
        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }

        $dupSql = "SELECT id FROM $catalog WHERE credits=:credits AND id<>:id" . ($scoped ? ' AND tenant_id=:tenant' : '') . ' LIMIT 1';
        $dup = $db->prepare($dupSql);
        $dup->execute([':credits' => $credits, ':id' => $id] + ($scoped ? [':tenant' => $tenant] : []));
        if ($dup->fetchColumn()) {
            throw new InvalidArgumentException('Já existe um pacote com essa quantidade de créditos.');
        }

        $now = date('Y-m-d H:i:s');
        if ($action === 'create') {
            $sql = $scoped
                ? "INSERT INTO tenant_credit_packages(tenant_id,credits,unit_price,status,sort_order,created_at,updated_at) VALUES(:tenant,:credits,:unit_price,:status,:sort_order,:created_at,:updated_at)"
                : "INSERT INTO credit_packages(credits,unit_price,status,sort_order,created_at,updated_at) VALUES(:credits,:unit_price,:status,:sort_order,:created_at,:updated_at)";
            $st = $db->prepare($sql);
            $st->execute([
                ':credits' => $credits, ':unit_price' => $unitPrice, ':status' => $status,
                ':sort_order' => $sortOrder, ':created_at' => $now, ':updated_at' => $now,
            ] + ($scoped ? [':tenant' => $tenant] : []));
            $id = (int)$db->lastInsertId();
            creditPackageJson(['ok' => true, 'message' => 'Pacote criado com sucesso.', 'id' => $id]);
        }

        if ($id <= 0 || !panelCreditPackage($id)) {
            throw new RuntimeException('Pacote não encontrado.');
        }
        $st = $db->prepare("UPDATE $catalog SET credits=:credits,unit_price=:unit_price,status=:status,
            sort_order=:sort_order,updated_at=:updated_at WHERE id=:id" . ($scoped ? " AND tenant_id=:tenant" : ""));
        $st->execute([
            ':credits' => $credits,
            ':unit_price' => $unitPrice,
            ':status' => $status,
            ':sort_order' => $sortOrder,
            ':updated_at' => $now,
            ':id' => $id,
        ] + ($scoped ? [':tenant' => $tenant] : []));
        creditPackageJson(['ok' => true, 'message' => 'Pacote atualizado com sucesso.']);
    }

    if ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $package = panelCreditPackage($id);
        if (!$package) {
            throw new RuntimeException('Pacote não encontrado.');
        }
        $newStatus = (string)$package['status'] === 'active' ? 'inactive' : 'active';
        $st = $db->prepare("UPDATE $catalog SET status=:status,updated_at=:updated_at WHERE id=:id" . ($scoped ? ' AND tenant_id=:tenant' : ''));
        $st->execute([':status' => $newStatus, ':updated_at' => date('Y-m-d H:i:s'), ':id' => $id] + ($scoped ? [':tenant' => $tenant] : []));
        creditPackageJson(['ok' => true, 'message' => $newStatus === 'active' ? 'Pacote ativado.' : 'Pacote desativado.']);
    }

    // R4: apenas SUPER ADMIN, com CSRF já verificado acima.
    // Desativação explícita, nunca apaga pacotes, pedidos ou dados financeiros.
    if ($action === 'disable_all') {
        if ((string)($_POST['confirmation'] ?? '') !== 'DESATIVAR') {
            creditPackageJson(['ok' => false, 'error' => 'Confirmação inválida.'], 422);
        }
        $now = date('Y-m-d H:i:s');
        $sql = "UPDATE $catalog SET status='inactive',updated_at=:updated_at WHERE status='active'"
            . ($scoped ? ' AND tenant_id=:tenant' : '');
        $st = $db->prepare($sql);
        $st->execute([':updated_at' => $now] + ($scoped ? [':tenant' => $tenant] : []));
        creditPackageJson(['ok' => true,
            'message' => 'Pacotes ativos desativados. Pedidos e histórico preservados.',
            'affected' => $st->rowCount()]);
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $package = panelCreditPackage($id);
        if (!$package) {
            throw new RuntimeException('Pacote não encontrado.');
        }
        $st = $db->prepare("DELETE FROM $catalog WHERE id=:id" . ($scoped ? ' AND tenant_id=:tenant' : ''));
        $st->execute([':id' => $id] + ($scoped ? [':tenant' => $tenant] : []));
        creditPackageJson(['ok' => true, 'message' => 'Pacote excluído com sucesso.']);
    }

    creditPackageJson(['ok' => false, 'error' => 'Ação inválida.'], 400);
} catch (Throwable $e) {
    creditPackageJson(['ok' => false, 'error' => $e->getMessage()], $e instanceof InvalidArgumentException ? 422 : 400);
}
