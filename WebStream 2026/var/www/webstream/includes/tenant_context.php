<?php
declare(strict_types=1);

require_once __DIR__ . '/white_label.php';


function currentTenantId(): int
{
    return whiteLabelCurrentTenantId();
}


function currentTenant(): ?array
{
    return whiteLabelTenantByHost();
}
