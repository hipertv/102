<?php
function gerarCobrancas(array $revendas): array{
 $hoje=new DateTime(); $out=[];
 foreach($revendas as $r){ if(($r['vencimento']??'') <= $hoje->format('Y-m-d')) $out[]=['revenda'=>$r['nome'],'status'=>'pendente']; }
 return $out;
}
