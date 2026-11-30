<?php
declare(strict_types=1);
require_once __DIR__.'/includes/ws_diagnostics_readonly.php';
wsDiagStart(['servers.view','servers.check_status','servers.view_statistics_counters','plans.create']);
wsDiagHeader('Central de Diagnósticos XUI.ONE', 'Ferramentas somente de leitura. Não geram testes, não alteram planos nem modificam servidores.');
echo '<section class="wsdiag-panel"><h2>O que você deseja verificar?</h2>';
foreach ([
 ['diagnostico_servidores.php','Servidores','Requisitos PHP e estado dos servidores conectados.'],
 ['diagnostico_planos_xuione.php','Planos','Planos cadastrados e consulta opcional de pacotes da API.'],
 ['diagnostico_teste_rapido.php','Teste Rápido','Planos habilitados e prontidão para geração de testes.']
] as [$url,$title,$description]) {
 echo '<a class="wsdiag-feature" href="'.wsDiagE($url).'"><b>'.wsDiagE($title).'</b><span>'.wsDiagE($description).'</span></a>';
}
echo '</section>';wsDiagFooter();
