<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';

function whiteLabelTenantByHost(): ?array
{
    static $tenant = false;

    if ($tenant !== false) {
        return $tenant ?: null;
    }

    $host = panelRequestHostForTenant();
    if (in_array($host, panelMasterHosts(), true)) return null;
    if ($host === '') return null;

    try {

        $db = panelDb();

        $st = $db->prepare(
            "SELECT *
             FROM white_label_tenants
             WHERE (
                LOWER(TRIM(COALESCE(custom_domain,'')))=:host
                OR LOWER(TRIM(subdomain) || '.webstream.com.br')=:host
             )
             LIMIT 1"
        );


        $st->execute([
            ':host'=>$host
        ]);


        $row = $st->fetch(PDO::FETCH_ASSOC);

        if ($row && (int)$row['id'] !== panelTenantId()) return null;
        $tenant = $row ?: null;

        return $tenant;


    } catch(Throwable $e){

        return null;

    }
}
function whiteLabelWebhookDomain(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    return rtrim($scheme . ($_SERVER['HTTP_HOST'] ?? ''), '/');
}
function whiteLabelWebhookUrl(): string
{
    return whiteLabelWebhookDomain() . '/webhook/nupagamento.php';
}
function whiteLabelCurrentTenantId(): int
{
    $t = whiteLabelTenantByHost();
    if (is_array($t) && (int)($t['id'] ?? 0) > 0) {
        return (int)$t['id'];
    }

    /*
     * 0 é reservado aos hosts oficiais do Master.
     * Um subdomínio/domínio desconhecido recebe -1 para nunca cair
     * acidentalmente nos dados do tenant 0.
     */
    $host = panelRequestHostForTenant();

    $masters = function_exists('panelMasterHosts')
        ? panelMasterHosts()
        : ['', 'localhost', '127.0.0.1', 'webstream.com.br', 'www.webstream.com.br', 'painel.webstream.com.br', 'admin.webstream.com.br', 'criarpainel.webstream.com.br'];

    return in_array($host, $masters, true) ? 0 : -1;
}
