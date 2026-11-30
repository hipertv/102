<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';

$host = strtolower(trim((string)(
    $_SERVER['HTTP_HOST']
    ?? $_SERVER['SERVER_NAME']
    ?? ''
)));

$host = preg_replace('/:\d+$/', '', $host) ?? $host;
$host = trim($host, " .\t\n\r\0\x0B");

if ($host === '') {
    http_response_code(404);
    exit('Domínio inválido.');
}

/*
 * =========================================================
 * WEBSTREAM OFFICIAL HOSTS BYPASS V1
 *
 * Estes domínios pertencem à infraestrutura SaaS.
 * Eles NÃO representam tenants/white-labels de clientes.
 * =========================================================
 */
$officialHosts = [
    'webstream.com.br',
    'www.webstream.com.br',
    'criarpainel.webstream.com.br',
    'painel.webstream.com.br',
    'admin.webstream.com.br',
];

if (in_array($host, $officialHosts, true)) {
    return;
}

try {

    $db = new PDO('sqlite:' . PANEL_DB_FILE);

    $db->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    /*
     * ACEITA AS DUAS FORMAS:
     *
     * 1) juca10.webstream.com.br
     * 2) imperialplay.site
     */
    $st = $db->prepare("
        SELECT id
        FROM white_label_tenants
        WHERE
            LOWER(TRIM(COALESCE(custom_domain,''))) = :host
            OR
            LOWER(TRIM(subdomain) || '.webstream.com.br') = :host
        LIMIT 1
    ");

    $st->execute([
        ':host' => $host
    ]);

    $tenantId = (int)($st->fetchColumn() ?: 0);

    /*
     * Compatibilidade com configurações antigas.
     */
    if ($tenantId <= 0) {

        $st = $db->prepare("
            SELECT t.id
            FROM white_label_tenants t
            INNER JOIN panel_settings ps
                ON ps.setting_key =
                   '__tenant.' || t.id || '.domain.custom_host'
            WHERE LOWER(TRIM(ps.setting_value)) = :host
            LIMIT 1
        ");

        $st->execute([
            ':host' => $host
        ]);

        $tenantId = (int)($st->fetchColumn() ?: 0);
    }

    if ($tenantId <= 0) {
        http_response_code(404);
        exit('Domínio não vinculado a nenhum painel.');
    }

} catch (Throwable $e) {

    error_log(
        'WEBSTREAM CUSTOM DOMAIN GUARD: ' .
        $e->getMessage()
    );

    http_response_code(500);
    exit('Falha ao validar domínio.');
}
