<?php
declare(strict_types=1);
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/tenant_context.php';
require_once __DIR__ . '/panel_db.php';
function wsDiagE(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wsDiagStart(array $permissions): array {
    panelStartSession();
    $user=panelRequireLogin();
    if (!panelIsSuperAdmin($user) && !panelUserHasAnyPermission($permissions,$user)) {
        http_response_code(403);
        exit('Acesso não autorizado.');
    }
    return $user;
}
function wsDiagTenant(): int { return (int)whiteLabelCurrentTenantId(); }
function wsDiagRows(string $query, array $bind=[]): array {
    $statement=panelDb()->prepare($query);
    $statement->execute($bind);
    return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
function wsDiagHeader(string $heading, string $description): void {
    global $pageTitle, $activeMenu;
    $pageTitle=$heading; $activeMenu='servidores';
    require __DIR__ . '/header.php';
    echo '<link rel="stylesheet" href="assets/css/ws-diagnostics-r8.css">';
    echo '<main class="wsdiag"><header class="wsdiag-intro"><h1>'.wsDiagE($heading).'</h1><p>'.wsDiagE($description).'</p></header><nav class="wsdiag-links">';
    foreach (['diagnosticos-xuione.php'=>'Visão geral','diagnostico_servidores.php'=>'Servidores XUI.ONE','diagnostico_planos_xuione.php'=>'Planos XUI.ONE','diagnostico_teste_rapido.php'=>'Teste Rápido'] as $u=>$t) {
        echo '<a href="'.wsDiagE($u).'">'.wsDiagE($t).'</a>';
    }
    echo '</nav>';
}
function wsDiagFooter(): void {
    echo '</main>';
    require __DIR__ . '/footer.php';
}
function wsDiagCard(string $name, string $status, string $detail): void {
    $color=$status==='OK'?'ok':($status==='AVISO'?'warn':'fail');
    echo '<div class="wsdiag-result"><strong>'.wsDiagE($name).'</strong><span class="wsdiag-status '.$color.'">'.wsDiagE($status).'</span><span>'.wsDiagE($detail).'</span></div>';
}
