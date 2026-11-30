<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/support.php';
require_once __DIR__ . '/includes/account.php';
require_once __DIR__ . '/includes/monthly.php';

panelStartSession();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$sessionAuth = $_SESSION['panel_auth'] ?? null;
$hierarchyBlocked = is_array($sessionAuth)
    && (string)($sessionAuth['account_type'] ?? '') === 'reseller'
    && panelResellerHierarchyBlocked((int)($sessionAuth['account_id'] ?? 0), true);
$maintenanceBlocked = is_array($sessionAuth)
    && (string)($sessionAuth['account_type'] ?? '') === 'reseller'
    && function_exists('panelMaintenanceEnabled')
    && panelMaintenanceEnabled();

$user = panelCurrentUser(false);
if (!$user) {
    http_response_code(401);
    echo json_encode([
        'ok' => false,
        'login_required' => true,
        'hierarchy_blocked' => $hierarchyBlocked,
        'maintenance' => $maintenanceBlocked,
        'error' => $maintenanceBlocked
            ? panelMaintenanceMessage()
            : ($hierarchyBlocked
                ? 'Este painel está bloqueado pelo nível superior.'
                : 'Sessão encerrada ou expirada.'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$monthlyReminder = null;
try { $monthlyReminder = panelMonthlyUnreadReminder($user); } catch (Throwable $e) { $monthlyReminder = null; }

echo json_encode([
    'ok' => true,
    'state_hash' => panelPermissionStateHash($user),
    'role_id' => (int)($user['role_id'] ?? 0),
    'role_name' => (string)($user['role_name'] ?? ''),
    'account_type' => (string)($user['account_type'] ?? ''),
    'ticket_unread' => panelSupportUnreadCount($user),
    'active_sessions' => panelAccountActiveSessionCount($user),
    'online_users' => panelOnlineUsersCount($user),
    'monthly_reminder' => $monthlyReminder ? [
        'id' => (int)$monthlyReminder['reminder_id'],
        'message' => (string)$monthlyReminder['message'],
        'created_at' => (string)$monthlyReminder['created_at'],
    ] : null,
    'csrf' => panelCsrfToken(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
