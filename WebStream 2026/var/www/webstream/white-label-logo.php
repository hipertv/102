<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/tenant_context.php';

panelStartSession();
panelRequireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Método não permitido.');
}

$tenantId = function_exists('currentTenantId')
    ? currentTenantId()
    : (function_exists('whiteLabelCurrentTenantId') ? whiteLabelCurrentTenantId() : 0);

if ($tenantId <= 0) {
    http_response_code(403);
    exit('Este upload é exclusivo para painéis White Label.');
}

if (!isset($_FILES['logo']) || !is_array($_FILES['logo'])) {
    http_response_code(400);
    exit('Nenhuma logo enviada.');
}

$file = $_FILES['logo'];

if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    http_response_code(400);
    exit('Falha no envio da logo.');
}

if ((int)($file['size'] ?? 0) > 20 * 1024 * 1024) {
    http_response_code(413);
    exit('A logo deve ter no máximo 20 MB.');
}

$tmp = (string)($file['tmp_name'] ?? '');

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($tmp);

$extensions = [
    'image/png'  => 'png',
    'image/jpeg' => 'jpg',
    'image/webp' => 'webp',
];

if (!isset($extensions[$mime])) {
    http_response_code(400);
    exit('Formato inválido. Use PNG, JPG ou WEBP.');
}

$ext = $extensions[$mime];

$dir = __DIR__ . '/assets/uploads/white-label/' . $tenantId;

if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
    throw new RuntimeException('Não foi possível criar a pasta da logo.');
}

/* Remove somente logos antigas DESTE tenant */
foreach (glob($dir . '/logo-*.*') ?: [] as $old) {
    @unlink($old);
}

$filename = 'logo-' . time() . '.' . $ext;
$absolute = $dir . '/' . $filename;

if (!move_uploaded_file($tmp, $absolute)) {
    throw new RuntimeException('Não foi possível salvar a logo.');
}

$relative = 'assets/uploads/white-label/' . $tenantId . '/' . $filename;

$st = panelDb()->prepare("
    UPDATE white_label_tenants
    SET logo = :logo
    WHERE id = :tenant_id
");

$st->execute([
    ':logo' => $relative,
    ':tenant_id' => $tenantId,
]);

header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '/dashboard.php'));
exit;
