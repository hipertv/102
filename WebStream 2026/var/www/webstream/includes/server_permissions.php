<?php
declare(strict_types=1);
require_once __DIR__.'/security.php';
function panelServerCan(string $action, ?array $user=null, int $id=0): bool {
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;
    $create = panelUserHasAnyPermission(['servers.create','servers.create_iptv'], $user);
    return match($action) {
        'create' => $create,
        'view' => $create || panelUserHasAnyPermission(['servers.view','servers.edit','servers.delete','servers.order','servers.resync','servers.check_status'], $user),
        'save_server', 'test_connection' => $id>0 ? panelUserCan('servers.edit',$user) : $create,
        'get_server','edit' => panelUserCan('servers.edit',$user),
        'delete_server','delete' => panelUserCan('servers.delete',$user),
        'move_order','order' => panelUserCan('servers.order',$user),
        'check_status' => panelUserCan('servers.check_status',$user),
        'sync_all' => panelUserCan('servers.resync',$user),
        default => false,
    };
}
