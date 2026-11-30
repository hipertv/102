<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/permissions.php';

panelStartSession();
$authUser = panelRequireLogin(true);
if (!panelIsSuperAdmin($authUser)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok'=>false,'error'=>'Você não tem permissão para alterar permissões.'], JSON_UNESCAPED_UNICODE);
    exit;
}
header('Content-Type: application/json; charset=UTF-8');

function permissionsApiOut(array $data, int $status=200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    permissionsApiOut(['ok'=>false,'error'=>'Método inválido.'], 405);
}

if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    permissionsApiOut(['ok'=>false,'error'=>'Sessão inválida. Atualize a página.'], 419);
}

$action = trim((string)($_POST['action'] ?? ''));
$db = panelDb();

function permissionsTextLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}
panelEnsurePermissionsSchema();

try {
    if ($action === 'sync_catalog') {
        // A função de schema é idempotente e nunca apaga escolhas existentes.
        panelEnsurePermissionsSchema();
        permissionsApiOut(['ok'=>true,'message'=>'Permissões sincronizadas com sucesso.']);
    }

    if ($action === 'create_role') {
        $name = trim((string)($_POST['name'] ?? ''));
        $copyFrom = (int)($_POST['copy_from'] ?? 0);

        if ($name === '' || permissionsTextLength($name) < 2) {
            throw new InvalidArgumentException('Informe o nome da permissão.');
        }
        if (permissionsTextLength($name) > 80) {
            throw new InvalidArgumentException('O nome pode ter no máximo 80 caracteres.');
        }

        $slugBase = panelPermissionSlug($name);
        $slug = $slugBase;
        $n = 2;
        $check = $db->prepare('SELECT COUNT(*) FROM permission_roles WHERE slug=:slug OR name=:name COLLATE NOCASE');
        while (true) {
            $check->execute([':slug'=>$slug, ':name'=>$name]);
            if ((int)$check->fetchColumn() === 0) break;
            $slug = $slugBase . '-' . $n;
            $n++;
            if ($n > 1000) throw new RuntimeException('Não foi possível gerar um identificador para esta permissão.');
        }

        $sortOrder = (int)$db->query('SELECT COALESCE(MAX(sort_order),0)+10 FROM permission_roles')->fetchColumn();
        $now = date('Y-m-d H:i:s');

        $db->beginTransaction();
        $st = $db->prepare("INSERT INTO permission_roles(name,slug,is_system,can_delete,sort_order,created_at,updated_at)
            VALUES(:name,:slug,0,1,:sort_order,:created_at,:updated_at)");
        $st->execute([
            ':name'=>$name, ':slug'=>$slug, ':sort_order'=>$sortOrder,
            ':created_at'=>$now, ':updated_at'=>$now,
        ]);
        $roleId = (int)$db->lastInsertId();

        $defs = panelPermissionDefinitions();
        $sourceValues = $copyFrom > 0 ? panelPermissionRoleValues($copyFrom) : [];
        $insert = $db->prepare("INSERT INTO permission_role_values(role_id,permission_key,enabled,updated_at)
            VALUES(:role_id,:permission_key,:enabled,:updated_at)");
        foreach ($defs as $def) {
            $key = (string)$def['permission_key'];
            $insert->execute([
                ':role_id'=>$roleId,
                ':permission_key'=>$key,
                ':enabled'=>!empty($sourceValues[$key]) ? 1 : 0,
                ':updated_at'=>$now,
            ]);
        }
        $db->commit();

        permissionsApiOut(['ok'=>true,'message'=>'Permissão criada com sucesso.','role_id'=>$roleId]);
    }

    if ($action === 'rename_role') {
        $roleId = (int)($_POST['role_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $role = panelPermissionRole($roleId);
        if (!$role) throw new RuntimeException('Permissão não encontrada.');
        if ((int)$role['is_system'] === 1) throw new RuntimeException('Esta permissão do sistema não pode ser renomeada.');
        if ($name === '' || permissionsTextLength($name) < 2) throw new InvalidArgumentException('Informe um nome válido.');
        if (permissionsTextLength($name) > 80) throw new InvalidArgumentException('O nome pode ter no máximo 80 caracteres.');

        $st = $db->prepare('UPDATE permission_roles SET name=:name, updated_at=:updated_at WHERE id=:id');
        $st->execute([':name'=>$name, ':updated_at'=>date('Y-m-d H:i:s'), ':id'=>$roleId]);
        permissionsApiOut(['ok'=>true,'message'=>'Permissão renomeada com sucesso.']);
    }

    if ($action === 'delete_role') {
        $roleId = (int)($_POST['role_id'] ?? 0);
        $role = panelPermissionRole($roleId);
        if (!$role) throw new RuntimeException('Permissão não encontrada.');
        if ((int)$role['is_system'] === 1 || (int)$role['can_delete'] !== 1) {
            throw new RuntimeException('Esta permissão não pode ser excluída.');
        }
        $st = $db->prepare('SELECT COUNT(*) FROM permission_assignments WHERE role_id=:role_id');
        $st->execute([':role_id'=>$roleId]);
        if ((int)$st->fetchColumn() > 0) {
            throw new RuntimeException('Esta permissão está em uso por revendas e não pode ser excluída.');
        }
        $st = $db->prepare('DELETE FROM permission_roles WHERE id=:id');
        $st->execute([':id'=>$roleId]);
        permissionsApiOut(['ok'=>true,'message'=>'Permissão excluída com sucesso.']);
    }

    if ($action === 'set_permission') {
        $roleId = (int)($_POST['role_id'] ?? 0);
        $key = trim((string)($_POST['permission_key'] ?? ''));
        $enabled = !empty($_POST['enabled']) ? 1 : 0;

        if (!panelPermissionRole($roleId)) throw new RuntimeException('Perfil de permissão não encontrado.');
        $st = $db->prepare('SELECT COUNT(*) FROM permission_definitions WHERE permission_key=:permission_key');
        $st->execute([':permission_key'=>$key]);
        if ((int)$st->fetchColumn() !== 1) throw new RuntimeException('Permissão inválida.');

        $now = date('Y-m-d H:i:s');
        $st = $db->prepare('UPDATE permission_role_values SET enabled=:enabled, updated_at=:updated_at WHERE role_id=:role_id AND permission_key=:permission_key');
        $st->execute([
            ':role_id'=>$roleId, ':permission_key'=>$key,
            ':enabled'=>$enabled, ':updated_at'=>$now,
        ]);
        if ($st->rowCount() === 0) {
            $st = $db->prepare('INSERT OR REPLACE INTO permission_role_values(role_id,permission_key,enabled,updated_at) VALUES(:role_id,:permission_key,:enabled,:updated_at)');
            $st->execute([
                ':role_id'=>$roleId, ':permission_key'=>$key,
                ':enabled'=>$enabled, ':updated_at'=>$now,
            ]);
        }
        permissionsApiOut(['ok'=>true,'message'=>'Permissão atualizada.','enabled'=>(bool)$enabled]);
    }

    if ($action === 'bulk_role') {
        $roleId = (int)($_POST['role_id'] ?? 0);
        $mode = trim((string)($_POST['mode'] ?? ''));
        if (!panelPermissionRole($roleId)) throw new RuntimeException('Perfil de permissão não encontrado.');
        if (!in_array($mode, ['enable_all','disable_all','restore_admin'], true)) {
            throw new RuntimeException('Ação em massa inválida.');
        }
        $defs = panelPermissionDefinitions();
        $adminRole = panelPermissionRoleBySlug('admin');
        $adminMap = $adminRole ? panelPermissionRoleValues((int)$adminRole['id']) : [];
        $st = $db->prepare('UPDATE permission_role_values SET enabled=:enabled, updated_at=:updated_at WHERE role_id=:role_id AND permission_key=:permission_key');
        $now = date('Y-m-d H:i:s');
        foreach ($defs as $def) {
            $key = (string)$def['permission_key'];
            $enabled = $mode === 'enable_all' ? 1 : ($mode === 'restore_admin' && !empty($adminMap[$key]) ? 1 : 0);
            $st->execute([':enabled'=>$enabled, ':updated_at'=>$now, ':role_id'=>$roleId, ':permission_key'=>$key]);
        }
        permissionsApiOut(['ok'=>true,'message'=>'Permissões atualizadas em massa.']);
    }

    permissionsApiOut(['ok'=>false,'error'=>'Ação inválida.'], 400);

} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $status = $e instanceof InvalidArgumentException ? 422 : 400;
    permissionsApiOut(['ok'=>false,'error'=>$e->getMessage()], $status);
}
