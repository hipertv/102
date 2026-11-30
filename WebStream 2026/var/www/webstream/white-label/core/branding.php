<?php
declare(strict_types=1);
function wl_brand(array $tenant=[]): array {
 return ['name'=>$tenant['name'] ?? 'WebStream','logo'=>$tenant['logo'] ?? '','favicon'=>$tenant['favicon'] ?? ''];
}
