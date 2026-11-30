<?php
// Estrutura base para gerenciamento Master de tenants.
// Criar, editar, bloquear e personalizar clientes deve chamar esta camada.
require_once __DIR__.'/../core/tenant.php';
function createTenant(PDO $pdo,array $data): bool {
 $s=$pdo->prepare('INSERT INTO white_label_tenants(name,subdomain,custom_domain,logo) VALUES(?,?,?,?)');
 return $s->execute([$data['name'],$data['subdomain'],$data['custom_domain']??null,$data['logo']??null]);
}
