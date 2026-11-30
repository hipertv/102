<?php
declare(strict_types=1);
$pageTitle='Conexões Ao Vivo';
$activeMenu='conexoes_ao_vivo';
$pageStyles=['assets/css/client-tools.css?v=20260831-r25'];
$pageScripts=['assets/js/live-connections.js?v=20260831-r25'];
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/live_connections.php';
panelStartSession();
$authUser=panelRequireLogin();
if (!panelIsSuperAdmin($authUser) && !panelUserCan('resellers.live_connections',$authUser)) { http_response_code(403); exit('Você não tem permissão para acessar Conexões Ao Vivo.'); }
$servers=panelLiveAccessibleServers($authUser);
$selected=(int)($_GET['server_id'] ?? ($servers[0]['id'] ?? 0));
if ($selected>0 && !panelLiveCanAccessServer($authUser,$selected)) $selected=(int)($servers[0]['id'] ?? 0);
require __DIR__.'/includes/header.php';
?>
<section class="tool-page live-page" data-server="<?=$selected?>">
  <div class="live-info"><i class="fa-solid fa-circle-info"></i> As informações abaixo são consultadas diretamente no servidor. A lista é recarregada automaticamente a cada 30 segundos.</div>
  <div class="tool-card live-filter-card">
    <div class="live-filters">
      <label class="tool-search"><i class="fa-solid fa-magnifying-glass"></i><input id="liveSearch" placeholder="Pesquisar cliente, revenda ou conteúdo"></label>
      <label class="tool-select-wrap"><span>Servidor</span><select id="liveServer">
        <?php foreach($servers as $server): ?><option value="<?=(int)$server['id']?>" <?=$selected===(int)$server['id']?'selected':''?>><?=panelE((string)$server['name'])?></option><?php endforeach; ?>
      </select></label>
      <button type="button" class="tool-btn secondary" id="liveClear"><i class="fa-solid fa-circle-xmark"></i> Limpar Filtro</button>
    </div>
    <div class="live-summary"><span id="liveServerLabel"><?=panelE((string)($servers ? ($servers[array_search($selected,array_column($servers,'id'),true)]['name'] ?? '') : ''))?></span><strong id="liveCount">0 conexões</strong></div>
    <div class="live-table-wrap">
      <table class="live-table">
        <thead><tr><th>USUÁRIO</th><th>CONEXÕES / MÁX</th><th>REVENDA</th><th>ASSISTINDO</th><th>TEMPO</th><th>DISPOSITIVO</th></tr></thead>
        <tbody id="liveBody"><tr><td colspan="6" class="tool-empty">Carregando conexões...</td></tr></tbody>
      </table>
    </div>
    <div class="live-foot"><span id="liveUpdated">Aguardando atualização</span><span id="liveRange">0 até 0 de 0</span></div>
  </div>
</section>
<?php require __DIR__.'/includes/footer.php'; ?>
