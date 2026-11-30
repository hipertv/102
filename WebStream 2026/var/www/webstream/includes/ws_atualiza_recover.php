<?php
declare(strict_types=1);
require_once __DIR__.'/ws_renew_intent.php';

function wsAtuRecoverLocalClient(array $client, array $server, bool $allowCreate = false): array
{
    if (!xuioneAtualizaServer($server) || whiteLabelCurrentTenantId() !== 3) {
        throw new RuntimeException('Conferência exclusiva do ATUALIZA.');
    }
    wsRenewSync($client,$server,[],false);
    return ['status'=>'linked','message'=>'Vínculo confirmado por leitura no XUI.'];
}
