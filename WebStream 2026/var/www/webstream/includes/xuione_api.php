<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/ws_r71_transport.php';

function xuioneNormalizeUrl(string $url): string
{
    $url = trim($url);

    if ($url === '') {
        throw new InvalidArgumentException(
            'Informe a URL/IP do servidor.'
        );
    }

    if (!preg_match('~^https?://~i', $url)) {
        $url = 'http://' . $url;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException(
            'URL/IP inválida.'
        );
    }

    $parts = parse_url($url);

    if (!is_array($parts)) {
        throw new InvalidArgumentException(
            'Não foi possível interpretar a URL/IP.'
        );
    }

    $scheme = strtolower(
        (string)($parts['scheme'] ?? '')
    );

    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new InvalidArgumentException(
            'Use somente URL HTTP ou HTTPS.'
        );
    }

    return rtrim($url, '/');
}

function xuioneJoinUrl(
    string $base,
    string $path
): string {
    return rtrim($base, '/')
        . '/'
        . ltrim($path, '/');
}

function xuioneCandidateEndpoints(
    string $inputUrl
): array {
    $url = xuioneNormalizeUrl($inputUrl);

    $parts = parse_url($url);
    $scheme = (string)($parts['scheme'] ?? 'http');
    $host = (string)($parts['host'] ?? '');
    $port = isset($parts['port'])
        ? ':' . (int)$parts['port']
        : '';

    $origin = $scheme
        . '://'
        . $host
        . $port;

    $path = (string)($parts['path'] ?? '');

    $candidates = [];

    if (preg_match('~\.php$~i', $path)) {
        $candidates[] = $url;
    } else {
        /*
         * Se o usuário já informou /xui-server/,
         * primeiro testamos exatamente essa base.
         */
        if (
            stripos($path, '/xui-server') !== false
        ) {
            $candidates[] = $url;
            $candidates[] = xuioneJoinUrl(
                $url,
                'index.php'
            );
            $candidates[] = xuioneJoinUrl(
                $url,
                'api.php'
            );
        }

        /*
         * Compatibilidade com a API que configuramos anteriormente.
         */
        $candidates[] = xuioneJoinUrl(
            $origin,
            'xui-server/'
        );

        $candidates[] = xuioneJoinUrl(
            $origin,
            'xui-server/index.php'
        );

        $candidates[] = xuioneJoinUrl(
            $origin,
            'xui-server/api.php'
        );

        $candidates[] = xuioneJoinUrl(
            $origin,
            'xui_api.php'
        );

        /*
         * Também testa a URL digitada como endpoint.
         */
        $candidates[] = $url;
    }

    $clean = [];

    foreach ($candidates as $candidate) {
        $candidate = rtrim($candidate, '/');

        if (
            $candidate !== ''
            && !in_array($candidate, $clean, true)
        ) {
            $clean[] = $candidate;
        }
    }

    return $clean;
}

function xuioneHttpGet(
    string $endpoint,
    string $apiKey,
    string $action,
    bool $useProxy = false,
    int $timeout = 15,
    array $params = [],
    bool $followRedirects = true,
    ?array $renewTransport = null
): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'A extensão PHP cURL precisa estar habilitada.'
        );
    }

    $separator = strpos($endpoint, '?') === false
        ? '?'
        : '&';

    $query = [
        'api_key' => $apiKey,
        'action' => $action,
    ];

    foreach ($params as $key => $value) {
        $query[$key] = $value;
    }

    $url = $endpoint
        . $separator
        . http_build_query($query);

    $responseHeaders = [];

    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException(
            'Não foi possível iniciar o cURL.'
        );
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $followRedirects,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => max(
            1,
            min(2, $timeout)
        ),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Cache-Control: no-cache',
        ],
        CURLOPT_USERAGENT => 'WebStream-XUIONE/1.0',
        CURLOPT_HEADERFUNCTION =>
            static function ($curl, string $line) use (&$responseHeaders): int {
                $len = strlen($line);
                $pos = strpos($line, ':');

                if ($pos !== false) {
                    $name = strtolower(
                        trim(substr($line, 0, $pos))
                    );

                    $value = trim(
                        substr($line, $pos + 1)
                    );

                    $responseHeaders[$name][] = $value;
                }

                return $len;
            },
    ];

    if ($useProxy) {
        if (
            !defined('PANEL_HTTP_PROXY')
            || trim((string)PANEL_HTTP_PROXY) === ''
        ) {
            curl_close($ch);

            throw new RuntimeException(
                'Você marcou "Usar Proxy", mas PANEL_HTTP_PROXY não foi configurado no config.php.'
            );
        }

        $options[CURLOPT_PROXY] = PANEL_HTTP_PROXY;
    }

    if ($renewTransport !== null) {
        $options = array_replace($options, wsR71CurlOptions($endpoint,$renewTransport,$useProxy));
    }
    if (!curl_setopt_array($ch,$options)) {
        curl_close($ch);
        throw new RuntimeException('Não foi possível configurar o transporte XUI.');
    }

    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );
    $effectiveUrl = (string)curl_getinfo(
        $ch,
        CURLINFO_EFFECTIVE_URL
    );

    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException($renewTransport !== null
            ? 'Falha de transporte XUI; confira protocolo ou identidade TLS.'
            : 'Falha de rede ao conectar: ' . $error);
    }

    return [
        'status' => $status,
        'body' => (string)$body,
        'headers' => $responseHeaders,
        'effective_url' => $effectiveUrl,
    ];
}

function xuioneDecodeJsonResponse(
    array $response,
    string $action
): array {
    $status = (int)($response['status'] ?? 0);
    $body = trim(
        (string)($response['body'] ?? '')
    );

    if ($status < 200 || $status >= 400) {
        throw new RuntimeException(
            'Servidor respondeu HTTP '
            . $status
            . ' ao executar '
            . $action
            . '.'
        );
    }

    if ($body === '') {
        throw new RuntimeException(
            'O servidor respondeu vazio para '
            . $action
            . '.'
        );
    }

    $json = json_decode(
        $body,
        true
    );

    if (!is_array($json)) {
        $snippet = strip_tags($body);
        $snippet = preg_replace(
            '/\s+/',
            ' ',
            $snippet
        ) ?? $snippet;
        $snippet = trim(
            substr($snippet, 0, 180)
        );

        throw new RuntimeException(
            'A resposta do servidor não é JSON válido.'
            . (
                $snippet !== ''
                    ? ' Resposta: ' . $snippet
                    : ''
            )
        );
    }

    $statusText = strtolower(
        (string)(
            $json['status']
            ?? $json['error']
            ?? $json['message']
            ?? ''
        )
    );

    if (
        strpos($statusText, 'status_no_key') !== false
        || strpos($statusText, 'no_key') !== false
        || strpos($statusText, 'invalid key') !== false
        || strpos($statusText, 'invalid api') !== false
    ) {
        throw new RuntimeException(
            'A chave de API foi recusada pelo servidor (STATUS_NO_KEY).'
        );
    }

    return $json;
}

function xuioneExtractGroups(array $json): array
{
    $source = $json;

    if (
        isset($json['data'])
        && is_array($json['data'])
    ) {
        $source = $json['data'];
    } elseif (
        isset($json['groups'])
        && is_array($json['groups'])
    ) {
        $source = $json['groups'];
    } elseif (
        isset($json['results'])
        && is_array($json['results'])
    ) {
        $source = $json['results'];
    }

    /*
     * Caso o endpoint retorne um único grupo.
     */
    if (
        isset($source['group_id'])
        || isset($source['id'])
    ) {
        $source = [$source];
    }

    $groups = [];

    foreach ($source as $row) {
        if (!is_array($row)) {
            continue;
        }

        $id = $row['group_id']
            ?? $row['id']
            ?? $row['groupId']
            ?? null;

        $name = $row['group_name']
            ?? $row['name']
            ?? $row['groupName']
            ?? '';

        if ($id === null || trim((string)$name) === '') {
            continue;
        }

        $isReseller = $row['is_reseller']
            ?? $row['reseller']
            ?? $row['isReseller']
            ?? null;

        $groups[] = [
            'id' => (string)$id,
            'name' => trim((string)$name),
            'is_reseller' => $isReseller === null
                ? null
                : (int)(bool)$isReseller,
        ];
    }

    return $groups;
}

function xuioneFindTimezoneRecursive($value): string
{
    if (!is_array($value)) {
        return '';
    }

    $valid = array_flip(
        timezone_identifiers_list()
    );

    foreach ($value as $key => $item) {
        $keyText = strtolower(
            (string)$key
        );

        if (
            is_string($item)
            && (
                strpos($keyText, 'timezone') !== false
                || $keyText === 'tz'
                || strpos($keyText, 'time_zone') !== false
            )
        ) {
            $candidate = trim($item);

            if (isset($valid[$candidate])) {
                return $candidate;
            }
        }
    }

    foreach ($value as $item) {
        if (is_array($item)) {
            $found = xuioneFindTimezoneRecursive(
                $item
            );

            if ($found !== '') {
                return $found;
            }
        }
    }

    return '';
}

function xuioneDiscoverTimezone(
    string $endpoint,
    string $apiKey,
    bool $useProxy
): array {
    $actions = [
        'user_info',
        'get_server_info',
        'get_settings',
    ];

    foreach ($actions as $action) {
        try {
            $response = xuioneHttpGet(
                $endpoint,
                $apiKey,
                $action,
                $useProxy,
                8
            );

            $json = xuioneDecodeJsonResponse(
                $response,
                $action
            );

            $timezone = xuioneFindTimezoneRecursive(
                $json
            );

            if ($timezone !== '') {
                return [
                    'timezone' => $timezone,
                    'source' => $action,
                ];
            }
        } catch (Throwable $e) {
            /*
             * O timezone é complementar.
             * Uma ação não suportada não derruba a conexão.
             */
        }
    }

    return [
        'timezone' => date_default_timezone_get(),
        'source' => 'painel',
    ];
}

function xuioneTestConnection(
    string $inputUrl,
    string $apiKey,
    int $apiVersion = 1,
    bool $useProxy = false
): array {
    $apiKey = trim($apiKey);

    if ($apiKey === '') {
        throw new InvalidArgumentException(
            'Informe a Chave de API/Token.'
        );
    }

    $candidates = xuioneCandidateEndpoints(
        $inputUrl
    );

    $errors = [];

    foreach ($candidates as $endpoint) {
        try {
            $response = xuioneHttpGet(
                $endpoint,
                $apiKey,
                'get_groups',
                $useProxy
            );

            $json = xuioneDecodeJsonResponse(
                $response,
                'get_groups'
            );

            $groups = xuioneExtractGroups(
                $json
            );

            if (!$groups) {
                $errors[] = basename($endpoint)
                    . ': get_groups respondeu, mas não retornou grupos.';

                continue;
            }

            $timezoneInfo = xuioneDiscoverTimezone(
                $endpoint,
                $apiKey,
                $useProxy
            );

            return [
                'ok' => true,
                'message' => 'HANDSHAKE XUIONE OK',
                'endpoint' => $endpoint,
                'base_url' => xuioneNormalizeUrl(
                    $inputUrl
                ),
                'api_version' => $apiVersion,
                'groups' => $groups,
                'groups_count' => count($groups),
                'timezone' => $timezoneInfo['timezone'],
                'timezone_source' => $timezoneInfo['source'],
            ];
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }

    $errors = array_values(
        array_unique($errors)
    );

    throw new RuntimeException(
        'Não foi possível conectar ao XUIONE. '
        . implode(
            ' | ',
            array_slice($errors, 0, 4)
        )
    );
}

/* =========================================================================
   PACOTES / BOUQUETS / CRIAÇÃO REAL DE LINHAS
   ========================================================================= */

function xuioneServerApiKey(array $server): string
{
    $key = panelDecryptSecret(
        (string)($server['api_key_enc'] ?? '')
    );

    if ($key === '') {
        throw new RuntimeException(
            'A chave de API salva para este servidor está vazia.'
        );
    }

    return $key;
}

function xuioneServerEndpoint(array $server): string
{
    $endpoint = trim(
        (string)($server['api_endpoint'] ?? '')
    );

    if ($endpoint !== '') {
        // CAT89: respeitar / final configurada em NOVOS servidores XUI.
        // Evita retirar a barra e provocar redirect 301 na criacao.
        if (substr($endpoint, -1) === '/') {
            return $endpoint;
        }
        // XUI ATUALIZA exige /ATUALIZA/ sem redirecionamento 301.
        // Outros endpoints permanecem com o comportamento anterior.
        $parts = parse_url($endpoint);
        if (
            is_array($parts)
            && strtolower((string)($parts['host'] ?? '')) === '190.102.43.227'
            && strcasecmp(rtrim((string)($parts['path'] ?? ''), '/'), '/ATUALIZA') === 0
            && !isset($parts['query'])
            && !isset($parts['fragment'])
        ) {
            return rtrim($endpoint, '/') . '/';
        }

        // Master XUI: evitar HTTP 301 em /webstream.
        if (
            is_array($parts)
            && strtolower((string)($parts['host'] ?? '')) === '173.249.55.144'
            && strcasecmp(
                rtrim((string)($parts['path'] ?? ''), '/'),
                '/webstream'
            ) === 0
            && !isset($parts['query'])
            && !isset($parts['fragment'])
        ) {
            return rtrim($endpoint, '/') . '/';
        }

        return rtrim($endpoint, '/');
    }

    $candidates = xuioneCandidateEndpoints(
        (string)($server['base_url'] ?? '')
    );

    if (!$candidates) {
        throw new RuntimeException(
            'Não foi possível determinar o endpoint da API XUIONE.'
        );
    }

    return (string)$candidates[0];
}

function xuioneServerEndpoints(array $server): array
{
    $endpoints = [];

    $saved = trim(
        (string)($server['api_endpoint'] ?? '')
    );

    if ($saved !== '') {
        $endpoints[] = rtrim($saved, '/');
    }

    try {
        $candidates = xuioneCandidateEndpoints(
            (string)($server['base_url'] ?? '')
        );

        foreach ($candidates as $candidate) {
            $candidate = rtrim(
                (string)$candidate,
                '/'
            );

            if (
                $candidate !== ''
                && !in_array(
                    $candidate,
                    $endpoints,
                    true
                )
            ) {
                $endpoints[] = $candidate;
            }
        }
    } catch (Throwable $e) {
        /*
         * O endpoint salvo ainda pode funcionar.
         */
    }

    if (!$endpoints) {
        throw new RuntimeException(
            'Não foi possível determinar o endpoint da API XUIONE.'
        );
    }

    return $endpoints;
}

/**
 * XUI.ONE ATUALIZA: manter bouquets_selected[] sem indices na form-encoding.
 * Afeta apenas create_line e edit_line neste endpoint; nao muda outros parametros.
 */
function xuioneEncodePostFields(string $endpoint, string $action, array $params): string
{
    // CAT 107: codificar outputs como lista de formulario
    // exclusivamente durante create_line.
    if (
        $action === 'create_line'
        && array_key_exists('allowed_outputs', $params)
    ) {
        $outputs = $params['allowed_outputs'];

        if (is_string($outputs)) {
            $outputs = json_decode($outputs, true);
        }

        if (!is_array($outputs) || !$outputs || count($outputs) > 16) {
            throw new RuntimeException(
                'allowed_outputs invalido. Criacao bloqueada.'
            );
        }

        $validated = [];

        foreach ($outputs as $id) {
            if (
                !is_scalar($id)
                || !ctype_digit((string)$id)
                || (int)$id < 1
            ) {
                throw new RuntimeException(
                    'Formato de saida invalido. Criacao bloqueada.'
                );
            }

            $validated[(int)$id] = (int)$id;
        }

        $params['allowed_outputs'] = array_values($validated);
    }

    $body = http_build_query($params);
    if ($action === 'edit_line' && isset($params['access_output'])) {
        $body = preg_replace('/access_output%5B[0-9]+%5D=/', 'access_output%5B%5D=', $body) ?? $body;
    }

    if (
        $action === 'create_line'
        && isset($params['allowed_outputs'])
        && is_array($params['allowed_outputs'])
    ) {
        $body = preg_replace(
            '/allowed_outputs%5B[0-9]+%5D=/',
            'allowed_outputs%5B%5D=',
            $body
        ) ?? $body;
    }
    if (!in_array($action, ['create_line', 'edit_line'], true)
        || !isset($params['bouquets_selected'])
        || !is_array($params['bouquets_selected'])) {
        return $body;
    }
    $parts = parse_url($endpoint);
    if (!is_array($parts)) {
        return $body;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    $path = rtrim((string)($parts['path'] ?? ''), '/');
    $allowed = (
        ($host === '190.102.43.227' && strcasecmp($path, '/ATUALIZA') === 0)
        || ($host === '173.249.55.144' && strcasecmp($path, '/webstream') === 0)
    );
    // CAT89: o formato JSON e aplicado SOMENTE a create_line, para
    // QUALQUER servidor XUI configurado. Os IDs sao lidos do pacote remoto.
    // edit_line continua intacto: edicoes parciais podem modificar outros campos.
    if ($action === 'create_line') {
        $params['bouquets_selected'] = json_encode(
            array_values($params['bouquets_selected']),
            JSON_THROW_ON_ERROR
        );
        // CAT126: preservar allowed_outputs[] na codificacao FINAL.
        // A codificacao de bouquets_selected continua em JSON.
        $body = http_build_query($params);

        if (
            isset($params['allowed_outputs'])
            && is_array($params['allowed_outputs'])
        ) {
            $body = preg_replace(
                '/allowed_outputs%5B[0-9]+%5D=/',
                'allowed_outputs%5B%5D=',
                $body
            ) ?? $body;
        }

        return $body;
    }

    if (!$allowed) {
        return $body;
    }

    return preg_replace(
        '/(bouquets_selected)%5B[0-9]+%5D=/',
        '$1%5B%5D=',
        $body
    ) ?? $body;
}

function xuioneHttpPost(
    string $endpoint,
    string $apiKey,
    string $action,
    array $params = [],
    bool $useProxy = false,
    int $timeout = 20,
    bool $followRedirects = true,
    ?array $renewTransport = null
): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'A extensão PHP cURL precisa estar habilitada.'
        );
    }

    $separator = strpos($endpoint, '?') === false
        ? '?'
        : '&';

    $url = $endpoint
        . $separator
        . http_build_query([
            'api_key' => $apiKey,
            'action' => $action,
        ]);

    $responseHeaders = [];

    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException(
            'Não foi possível iniciar o cURL.'
        );
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $followRedirects,
        CURLOPT_POSTREDIR => defined('CURL_REDIR_POST_ALL') ? CURL_REDIR_POST_ALL : 7,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => 7,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => xuioneEncodePostFields($endpoint, $action, $params),
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'Cache-Control: no-cache',
        ],
        CURLOPT_USERAGENT => 'WebStream-XUIONE/1.1',
        CURLOPT_HEADERFUNCTION =>
            static function ($curl, string $line) use (&$responseHeaders): int {
                $len = strlen($line);
                $pos = strpos($line, ':');

                if ($pos !== false) {
                    $name = strtolower(
                        trim(substr($line, 0, $pos))
                    );

                    $value = trim(
                        substr($line, $pos + 1)
                    );

                    $responseHeaders[$name][] = $value;
                }

                return $len;
            },
    ];

    if ($useProxy) {
        if (
            !defined('PANEL_HTTP_PROXY')
            || trim((string)PANEL_HTTP_PROXY) === ''
        ) {
            curl_close($ch);

            throw new RuntimeException(
                'Você marcou "Usar Proxy", mas PANEL_HTTP_PROXY não foi configurado no config.php.'
            );
        }

        $options[CURLOPT_PROXY] = PANEL_HTTP_PROXY;
    }

    if ($renewTransport !== null) {
        $options = array_replace($options, wsR71CurlOptions($endpoint,$renewTransport,$useProxy));
    }
    if (!curl_setopt_array($ch,$options)) {
        curl_close($ch);
        throw new RuntimeException('Não foi possível configurar o transporte XUI.');
    }

    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );
    $effectiveUrl = (string)curl_getinfo(
        $ch,
        CURLINFO_EFFECTIVE_URL
    );

    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException($renewTransport !== null
            ? 'Falha de transporte XUI; confira protocolo ou identidade TLS.'
            : 'Falha de rede ao conectar: ' . $error);
    }

    return [
        'status' => $status,
        'body' => (string)$body,
        'headers' => $responseHeaders,
        'effective_url' => $effectiveUrl,
    ];
}

function xuioneResponseData(array $json)
{
    if (
        array_key_exists('data', $json)
        && is_array($json['data'])
    ) {
        return $json['data'];
    }

    return $json;
}

function xuioneApiStatusError(array $json): string
{
    if (
        array_key_exists('result', $json)
        && $json['result'] === false
    ) {
        return 'STATUS_FAILURE';
    }

    $status = strtoupper(
        trim(
            (string)(
                $json['status']
                ?? $json['error']
                ?? ''
            )
        )
    );

    if (
        $status !== ''
        && strpos($status, 'STATUS_SUCCESS') !== 0
        && $status !== 'SUCCESS'
        && $status !== 'OK'
    ) {
        return $status;
    }

    return '';
}

function xuioneLooksLikePackageRow(array $row): bool
{
    $hasId =
        array_key_exists('id', $row)
        || array_key_exists('package_id', $row)
        || array_key_exists('packageId', $row);

    $hasPackageField =
        array_key_exists('package_name', $row)
        || array_key_exists('name', $row)
        || array_key_exists('title', $row)
        || array_key_exists('official_credits', $row)
        || array_key_exists('trial_credits', $row)
        || array_key_exists('official_duration', $row)
        || array_key_exists('trial_duration', $row)
        || array_key_exists('is_trial', $row)
        || array_key_exists('is_official', $row)
        || array_key_exists('max_connections', $row);

    return $hasId && $hasPackageField;
}

function xuioneCollectPackageRows(
    array $value,
    array &$rows,
    int $depth = 0
): void {
    if ($depth > 7) {
        return;
    }

    if (xuioneLooksLikePackageRow($value)) {
        $rows[] = $value;
        return;
    }

    /*
     * Algumas APIs devolvem um mapa:
     * {
     *   "1": {"package_name":"Completo"},
     *   "2": {"package_name":"Teste"}
     * }
     *
     * Se o ID vier na chave, injeta no registro.
     */
    foreach ($value as $key => $child) {
        if (!is_array($child)) {
            continue;
        }

        if (
            !array_key_exists('id', $child)
            && !array_key_exists('package_id', $child)
            && (
                is_int($key)
                || ctype_digit((string)$key)
            )
            && (
                array_key_exists('package_name', $child)
                || array_key_exists('name', $child)
                || array_key_exists('title', $child)
            )
        ) {
            $child['id'] = (string)$key;
        }

        xuioneCollectPackageRows(
            $child,
            $rows,
            $depth + 1
        );
    }
}

function xuioneExtractPackages(array $json): array
{
    $rows = [];

    xuioneCollectPackageRows(
        $json,
        $rows
    );

    $packages = [];

    foreach ($rows as $row) {
        $id = $row['id']
            ?? $row['package_id']
            ?? $row['packageId']
            ?? null;

        if (
            $id === null
            || trim((string)$id) === ''
        ) {
            continue;
        }

        $id = trim(
            (string)$id
        );

        $name = trim(
            (string)(
                $row['package_name']
                ?? $row['name']
                ?? $row['title']
                ?? ('Plano ' . $id)
            )
        );

        $isTrial = (int)(
            $row['is_trial']
            ?? $row['trial']
            ?? 0
        );

        $packages[$id] = [
            'id' => $id,
            'name' => $name !== ''
                ? $name
                : ('Plano ' . $id),
            'is_trial' => $isTrial ? 1 : 0,
            'official_credits' => $row['official_credits']
                ?? $row['credits']
                ?? $row['cost_credits']
                ?? null,
            'official_duration' => $row['official_duration']
                ?? $row['duration']
                ?? null,
            'official_duration_in' => $row['official_duration_in']
                ?? $row['duration_in']
                ?? null,
            'trial_credits' => $row['trial_credits']
                ?? null,
            'trial_duration' => $row['trial_duration']
                ?? null,
            'trial_duration_in' => $row['trial_duration_in']
                ?? null,
            'max_connections' => $row['max_connections']
                ?? null,
            'bouquets' => $row['bouquets']
                ?? $row['bouquet']
                ?? $row['bouquets_selected']
                ?? [],
            'raw' => $row,
        ];
    }

    $packages = array_values(
        $packages
    );

    usort(
        $packages,
        static function (array $a, array $b): int {
            $aId = ctype_digit((string)$a['id'])
                ? (int)$a['id']
                : PHP_INT_MAX;

            $bId = ctype_digit((string)$b['id'])
                ? (int)$b['id']
                : PHP_INT_MAX;

            if ($aId === $bId) {
                return strnatcasecmp(
                    (string)$a['name'],
                    (string)$b['name']
                );
            }

            return $aId <=> $bId;
        }
    );

    return $packages;
}


function xuioneBuildActionUrl(
    string $endpoint,
    string $apiKey,
    string $action,
    array $params = []
): string {
    $query = [
        'api_key' => $apiKey,
        'action' => $action,
    ];

    foreach ($params as $key => $value) {
        $query[$key] = $value;
    }

    return $endpoint
        . (
            strpos($endpoint, '?') === false
                ? '?'
                : '&'
        )
        . http_build_query($query);
}

function xuioneFastCurlHandle(
    string $url,
    bool $useProxy,
    int $timeoutSeconds = 3
) {
    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException(
            'Não foi possível iniciar cURL.'
        );
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 1,
        CURLOPT_TIMEOUT => max(
            1,
            $timeoutSeconds
        ),
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Cache-Control: no-cache',
        ],
        CURLOPT_USERAGENT => 'WebStream-XUIONE/1.4',
    ];

    if ($useProxy) {
        if (
            !defined('PANEL_HTTP_PROXY')
            || trim((string)PANEL_HTTP_PROXY) === ''
        ) {
            curl_close($ch);

            throw new RuntimeException(
                'Proxy marcado, mas PANEL_HTTP_PROXY está vazio.'
            );
        }

        $options[CURLOPT_PROXY] = PANEL_HTTP_PROXY;
    }

    curl_setopt_array(
        $ch,
        $options
    );

    return $ch;
}

function xuioneGetCatalogFast(array $server): array
{
    if (!function_exists('curl_multi_init')) {
        $packages = xuioneGetPackages(
            $server
        );

        $bouquetMap = [];

        try {
            foreach (
                xuioneGetAllBouquets($server)
                as $bouquet
            ) {
                $bouquetMap[
                    (string)$bouquet['id']
                ] = $bouquet;
            }
        } catch (Throwable $e) {
            // Pacotes continuam utilizáveis.
        }

        return [
            'packages' => $packages,
            'bouquet_map' => $bouquetMap,
        ];
    }

    $endpoint = xuioneServerEndpoint(
        $server
    );

    $apiKey = xuioneServerApiKey(
        $server
    );

    $useProxy = !empty(
        $server['use_proxy']
    );

    $urls = [
        'packages' => xuioneBuildActionUrl(
            $endpoint,
            $apiKey,
            'get_packages',
            [
                'start' => 0,
                'limit' => 500,
            ]
        ),
        'bouquets' => xuioneBuildActionUrl(
            $endpoint,
            $apiKey,
            'get_bouquets',
            [
                'start' => 0,
                'limit' => 1000,
            ]
        ),
    ];

    $mh = curl_multi_init();

    if ($mh === false) {
        throw new RuntimeException(
            'Não foi possível iniciar curl_multi.'
        );
    }

    $handles = [];

    foreach ($urls as $key => $url) {
        $ch = xuioneFastCurlHandle(
            $url,
            $useProxy,
            3
        );

        $handles[$key] = $ch;

        curl_multi_add_handle(
            $mh,
            $ch
        );
    }

    $running = null;
    $deadline = microtime(true) + 3.3;

    do {
        do {
            $status = curl_multi_exec(
                $mh,
                $running
            );
        } while (
            $status === CURLM_CALL_MULTI_PERFORM
        );

        if (
            $running
            && microtime(true) < $deadline
        ) {
            $selected = curl_multi_select(
                $mh,
                0.20
            );

            if ($selected === -1) {
                usleep(30000);
            }
        }
    } while (
        $running
        && microtime(true) < $deadline
    );

    $results = [];

    foreach ($handles as $key => $ch) {
        $results[$key] = [
            'status' => (int)curl_getinfo(
                $ch,
                CURLINFO_HTTP_CODE
            ),
            'body' => (string)curl_multi_getcontent(
                $ch
            ),
        ];

        curl_multi_remove_handle(
            $mh,
            $ch
        );

        curl_close($ch);
    }

    curl_multi_close($mh);

    $packages = [];

    if (
        isset($results['packages'])
        && $results['packages']['status'] >= 200
        && $results['packages']['status'] < 400
    ) {
        $json = json_decode(
            trim(
                (string)$results['packages']['body']
            ),
            true
        );

        if (
            is_array($json)
            && xuioneApiStatusError($json) === ''
        ) {
            $packages = xuioneExtractPackages(
                $json
            );
        }
    }

    /*
     * Se o caminho rápido não funcionar, usa o parser/rotas
     * de compatibilidade que já existiam.
     */
    if (!$packages) {
        $packages = xuioneGetPackages(
            $server
        );
    }

    $bouquetMap = [];

    if (
        isset($results['bouquets'])
        && $results['bouquets']['status'] >= 200
        && $results['bouquets']['status'] < 400
    ) {
        $json = json_decode(
            trim(
                (string)$results['bouquets']['body']
            ),
            true
        );

        if (
            is_array($json)
            && xuioneApiStatusError($json) === ''
        ) {
            foreach (
                xuioneExtractBouquets($json)
                as $bouquet
            ) {
                $bouquetMap[
                    (string)$bouquet['id']
                ] = $bouquet;
            }
        }
    }

    /*
     * Enriquece os pacotes com bouquets já prontos para o front-end.
     * Assim clicar no ID geralmente fica instantâneo.
     */
    foreach ($packages as &$package) {
        $raw = is_array(
            $package['raw']
            ?? null
        )
            ? $package['raw']
            : $package;

        $ids = xuionePackageBouquetIds(
            $raw
        );

        $package['bouquet_ids'] = $ids;
        $package['bouquets'] = [];

        foreach ($ids as $id) {
            $package['bouquets'][] =
                $bouquetMap[$id]
                ?? [
                    'id' => $id,
                    'name' => 'Bouquet ' . $id,
                ];
        }
    }
    unset($package);

    return [
        'packages' => $packages,
        'bouquet_map' => $bouquetMap,
    ];
}

function xuioneGetPackages(array $server): array
{
    $apiKey = xuioneServerApiKey($server);
    $useProxy = !empty($server['use_proxy']);
    $endpoints = xuioneServerEndpoints($server);

    /*
     * XUI.ONE usa get_packages.
     * Algumas instalações/reseller APIs antigas usam packages.
     * user_info entra apenas como último fallback porque há painéis que
     * retornam os pacotes permitidos dentro do perfil do revendedor.
     */
    $actions = [
        'get_packages',
        'packages',
        'user_info',
    ];

    $errors = [];

    foreach ($endpoints as $endpoint) {
        foreach ($actions as $action) {
            try {
                $params = [];

                if ($action !== 'user_info') {
                    $params = [
                        'start' => 0,
                        'limit' => 500,
                    ];
                }

                $response = xuioneHttpGet(
                    $endpoint,
                    $apiKey,
                    $action,
                    $useProxy,
                    18,
                    $params
                );

                $json = xuioneDecodeJsonResponse(
                    $response,
                    $action
                );

                $statusError = xuioneApiStatusError(
                    $json
                );

                if ($statusError !== '') {
                    throw new RuntimeException(
                        $action
                        . ' retornou '
                        . $statusError
                        . '.'
                    );
                }

                $packages = xuioneExtractPackages(
                    $json
                );

                if ($packages) {
                    return $packages;
                }

                $errors[] =
                    basename($endpoint)
                    . ' / '
                    . $action
                    . ': respondeu sem IDs de planos.';
            } catch (Throwable $e) {
                $errors[] =
                    basename($endpoint)
                    . ' / '
                    . $action
                    . ': '
                    . $e->getMessage();
            }
        }
    }

    throw new RuntimeException(
        'O XUIONE conectou, mas não foi possível listar os IDs dos planos. '
        . implode(
            ' | ',
            array_slice(
                array_values(
                    array_unique($errors)
                ),
                0,
                5
            )
        )
    );
}

function xuioneLooksLikeBouquetRow(array $row): bool
{
    $hasId =
        array_key_exists('id', $row)
        || array_key_exists('bouquet_id', $row);

    $hasName =
        array_key_exists('bouquet_name', $row)
        || array_key_exists('name', $row)
        || array_key_exists('title', $row);

    return $hasId && $hasName;
}

function xuioneCollectBouquetRows(
    array $value,
    array &$rows,
    int $depth = 0
): void {
    if ($depth > 7) {
        return;
    }

    if (xuioneLooksLikeBouquetRow($value)) {
        $rows[] = $value;
        return;
    }

    foreach ($value as $key => $child) {
        if (!is_array($child)) {
            continue;
        }

        if (
            !array_key_exists('id', $child)
            && !array_key_exists('bouquet_id', $child)
            && (
                is_int($key)
                || ctype_digit((string)$key)
            )
            && (
                array_key_exists('bouquet_name', $child)
                || array_key_exists('name', $child)
                || array_key_exists('title', $child)
            )
        ) {
            $child['id'] = (string)$key;
        }

        xuioneCollectBouquetRows(
            $child,
            $rows,
            $depth + 1
        );
    }
}

function xuioneExtractBouquets(array $json): array
{
    $rows = [];

    xuioneCollectBouquetRows(
        $json,
        $rows
    );

    $bouquets = [];

    foreach ($rows as $row) {
        $id = $row['id']
            ?? $row['bouquet_id']
            ?? null;

        if (
            $id === null
            || trim((string)$id) === ''
        ) {
            continue;
        }

        $id = trim(
            (string)$id
        );

        $name = trim(
            (string)(
                $row['bouquet_name']
                ?? $row['name']
                ?? $row['title']
                ?? ('Bouquet ' . $id)
            )
        );

        $bouquets[$id] = [
            'id' => $id,
            'name' => $name !== ''
                ? $name
                : ('Bouquet ' . $id),
        ];
    }

    return array_values(
        $bouquets
    );
}

function xuioneGetAllBouquets(array $server): array
{
    $apiKey = xuioneServerApiKey($server);
    $useProxy = !empty($server['use_proxy']);
    $errors = [];

    foreach (xuioneServerEndpoints($server) as $endpoint) {
        try {
            $response = xuioneHttpGet(
                $endpoint,
                $apiKey,
                'get_bouquets',
                $useProxy,
                18,
                [
                    'start' => 0,
                    'limit' => 1000,
                ]
            );

            $json = xuioneDecodeJsonResponse(
                $response,
                'get_bouquets'
            );

            $statusError = xuioneApiStatusError(
                $json
            );

            if ($statusError !== '') {
                throw new RuntimeException(
                    'get_bouquets retornou '
                    . $statusError
                    . '.'
                );
            }

            $bouquets = xuioneExtractBouquets(
                $json
            );

            if ($bouquets) {
                return $bouquets;
            }

            $errors[] =
                basename($endpoint)
                . ': sem bouquets.';
        } catch (Throwable $e) {
            $errors[] =
                basename($endpoint)
                . ': '
                . $e->getMessage();
        }
    }

    if ($errors) {
        throw new RuntimeException(
            implode(
                ' | ',
                array_slice(
                    array_values(
                        array_unique($errors)
                    ),
                    0,
                    4
                )
            )
        );
    }

    return [];
}

function xuioneDecodeListValue($value)
{
    if (!is_string($value)) {
        return $value;
    }

    $value = trim($value);

    if ($value === '') {
        return [];
    }

    $decoded = json_decode(
        $value,
        true
    );

    if (is_array($decoded)) {
        return $decoded;
    }

    return preg_split(
        '/\s*,\s*/',
        trim(
            $value,
            "[](){} \t\n\r\0\x0B"
        )
    ) ?: [];
}

function xuioneCollectPackageBouquetIds(
    $value,
    array &$ids,
    string $keyContext = '',
    int $depth = 0
): void {
    if ($depth > 8) {
        return;
    }

    $bouquetKey = preg_match(
        '/bouquet/i',
        $keyContext
    ) === 1;

    if ($bouquetKey) {
        $value = xuioneDecodeListValue(
            $value
        );

        if (is_scalar($value)) {
            $candidate = trim(
                (string)$value
            );

            if (
                $candidate !== ''
                && preg_match('/^\d+$/', $candidate)
            ) {
                $ids[] = $candidate;
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $childKey => $child) {
                if (is_array($child)) {
                    $candidate = $child['id']
                        ?? $child['bouquet_id']
                        ?? $child['bouquetId']
                        ?? null;

                    if (
                        $candidate !== null
                        && preg_match(
                            '/^\d+$/',
                            trim((string)$candidate)
                        )
                    ) {
                        $ids[] = trim(
                            (string)$candidate
                        );
                    }

                    continue;
                }

                $candidate = trim(
                    (string)$child
                );

                if (
                    $candidate !== ''
                    && preg_match('/^\d+$/', $candidate)
                ) {
                    $ids[] = $candidate;
                }
            }
        }
    }

    if (!is_array($value)) {
        return;
    }

    foreach ($value as $key => $child) {
        xuioneCollectPackageBouquetIds(
            $child,
            $ids,
            (string)$key,
            $depth + 1
        );
    }
}

function xuionePackageBouquetIds(array $json): array
{
    $ids = [];

    xuioneCollectPackageBouquetIds(
        $json,
        $ids
    );

    $ids = array_values(
        array_unique(
            array_filter(
                array_map(
                    static function ($value): string {
                        return trim((string)$value);
                    },
                    $ids
                ),
                static function (string $value): bool {
                    return $value !== '';
                }
            )
        )
    );

    usort(
        $ids,
        static function (string $a, string $b): int {
            return (int)$a <=> (int)$b;
        }
    );

    return $ids;
}

function xuioneResolveBouquetNamesFast(
    array $server,
    array $bouquetIds,
    ?array $cachedMap = null
): array {
    $bouquetIds = array_values(
        array_unique(
            array_map('strval', $bouquetIds)
        )
    );

    if (!$bouquetIds) {
        return [];
    }

    $map = is_array($cachedMap)
        ? $cachedMap
        : [];

    /*
     * Se o mapa já foi buscado junto com get_packages,
     * não faz nova chamada de rede.
     */
    if (!$map) {
        $apiKey = xuioneServerApiKey($server);
        $useProxy = !empty($server['use_proxy']);

        $endpoint = xuioneServerEndpoint(
            $server
        );

        try {
        $response = xuioneHttpGet(
            $endpoint,
            $apiKey,
            'get_bouquets',
            $useProxy,
            2,
            [
                'start' => 0,
                'limit' => 1000,
            ]
        );

        $json = xuioneDecodeJsonResponse(
            $response,
            'get_bouquets'
        );

        $statusError = xuioneApiStatusError(
            $json
        );

        if ($statusError === '') {
            foreach (
                xuioneExtractBouquets($json)
                as $bouquet
            ) {
                $map[
                    (string)$bouquet['id']
                ] = $bouquet;
            }
        }
        } catch (Throwable $e) {
            /*
             * Mesmo que get_bouquets falhe, exibimos os IDs associados ao
             * pacote. Assim a interface nunca fica presa no carregamento.
             */
        }
    }

    $result = [];

    foreach ($bouquetIds as $id) {
        $result[] = $map[$id]
            ?? [
                'id' => $id,
                'name' => 'Bouquet ' . $id,
            ];
    }

    return $result;
}

function xuioneFindPackageSnapshot(
    array $packages,
    string $packageId
): ?array {
    foreach ($packages as $package) {
        if (
            is_array($package)
            && (string)($package['id'] ?? '')
                === $packageId
        ) {
            return $package;
        }
    }

    return null;
}

function xuionePackageDetailsFromSnapshot(
    array $server,
    array $package,
    ?array $bouquetMap = null
): array {
    $packageId = trim(
        (string)($package['id'] ?? '')
    );

    $name = trim(
        (string)(
            $package['name']
            ?? ('Plano ' . $packageId)
        )
    );

    $raw = is_array($package['raw'] ?? null)
        ? $package['raw']
        : $package;

    $bouquetIds = xuionePackageBouquetIds(
        $raw
    );

    $bouquets = xuioneResolveBouquetNamesFast(
        $server,
        $bouquetIds,
        $bouquetMap
    );

    return [
        'id' => $packageId,
        'name' => $name,
        'bouquets' => $bouquets,
        'bouquet_ids' => $bouquetIds,
        'data' => $raw,
        'raw' => $raw,
        'source_action' => 'get_packages',
        'endpoint' => '',
        'warning' => $bouquetIds
            ? ''
            : 'O pacote foi encontrado, mas a lista get_packages não informou os IDs dos bouquets.',
    ];
}

function xuioneGetPackageDetails(
    array $server,
    string $packageId,
    bool $trial = false,
    ?array $packageSnapshot = null,
    ?array $bouquetMap = null
): array {
    $packageId = trim(
        $packageId
    );

    if ($packageId === '') {
        throw new InvalidArgumentException(
            'Informe o ID do plano no servidor.'
        );
    }

    /*
     * PASSO 1:
     * Se o próprio get_packages já trouxe bouquets, resolve imediatamente.
     */
    if (
        is_array($packageSnapshot)
        && (string)($packageSnapshot['id'] ?? '') === $packageId
    ) {
        $snapshotDetails = xuionePackageDetailsFromSnapshot(
            $server,
            $packageSnapshot,
            $bouquetMap
        );

        if (!empty($snapshotDetails['bouquet_ids'])) {
            return $snapshotDetails;
        }
    }

    $apiKey = xuioneServerApiKey(
        $server
    );

    $useProxy = !empty(
        $server['use_proxy']
    );

    $endpoint = xuioneServerEndpoint(
        $server
    );

    /*
     * A API oficial usa get_package/get_package_trial para detalhes.
     * Limitamos a no máximo DUAS chamadas curtas usando "id".
     * Não fazemos mais a combinação de vários endpoints/parâmetros que
     * podia levar minutos.
     */
    $actions = $trial
        ? ['get_package_trial', 'get_package']
        : ['get_package', 'get_package_trial'];

    $errors = [];

    foreach ($actions as $action) {
        try {
            $response = xuioneHttpGet(
                $endpoint,
                $apiKey,
                $action,
                $useProxy,
                2,
                [
                    'id' => $packageId,
                ]
            );

            $json = xuioneDecodeJsonResponse(
                $response,
                $action
            );

            $statusError = xuioneApiStatusError(
                $json
            );

            if ($statusError !== '') {
                throw new RuntimeException(
                    $action
                    . ' retornou '
                    . $statusError
                    . '.'
                );
            }

            $data = isset($json['data'])
                && is_array($json['data'])
                ? $json['data']
                : $json;

            if (
                isset($data['item'])
                && is_array($data['item'])
            ) {
                $data = $data['item'];
            }

            if (
                isset($data[0])
                && is_array($data[0])
            ) {
                $data = $data[0];
            }

            $name = trim(
                (string)(
                    $data['package_name']
                    ?? $data['name']
                    ?? $data['title']
                    ?? (
                        is_array($packageSnapshot)
                            ? ($packageSnapshot['name'] ?? '')
                            : ''
                    )
                    ?? ('Plano ' . $packageId)
                )
            );

            if ($name === '') {
                $name = 'Plano ' . $packageId;
            }

            $bouquetIds = xuionePackageBouquetIds(
                $json
            );

            if (
                !$bouquetIds
                && is_array($packageSnapshot)
            ) {
                $snapshotRaw = is_array(
                    $packageSnapshot['raw'] ?? null
                )
                    ? $packageSnapshot['raw']
                    : $packageSnapshot;

                $bouquetIds = xuionePackageBouquetIds(
                    $snapshotRaw
                );
            }

            $bouquets = xuioneResolveBouquetNamesFast(
                $server,
                $bouquetIds,
                $bouquetMap
            );

            return [
                'id' => $packageId,
                'name' => $name,
                'bouquets' => $bouquets,
                'bouquet_ids' => $bouquetIds,
                'data' => $data,
                'raw' => $json,
                'source_action' => $action,
                'endpoint' => $endpoint,
                'warning' => $bouquetIds
                    ? ''
                    : 'O servidor respondeu o plano, mas não informou os IDs dos bouquets para ele.',
            ];
        } catch (Throwable $e) {
            $errors[] =
                $action
                . ': '
                . $e->getMessage();
        }
    }

    /*
     * PASSO 3:
     * Fallback pelo get_packages. Ele já funciona no servidor do usuário
     * porque é justamente de onde os IDs dos planos estão aparecendo.
     */
    try {
        $packages = xuioneGetPackages(
            $server
        );

        $snapshot = xuioneFindPackageSnapshot(
            $packages,
            $packageId
        );

        if ($snapshot !== null) {
            $details = xuionePackageDetailsFromSnapshot(
                $server,
                $snapshot,
                $bouquetMap
            );

            $details['warning'] = !empty($details['bouquet_ids'])
                ? ''
                : (
                    'O plano ID '
                    . $packageId
                    . ' existe, mas o XUIONE não enviou a associação de bouquets. '
                    . implode(
                        ' | ',
                        array_slice($errors, 0, 2)
                    )
                );

            return $details;
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }

    throw new RuntimeException(
        'Não foi possível carregar os bouquets do plano ID '
        . $packageId
        . '. '
        . implode(
            ' | ',
            array_slice(
                array_values(
                    array_unique($errors)
                ),
                0,
                3
            )
        )
    );
}

function xuioneRandomCredential(int $length = 10): string
{
    $minLength = max(4, panelSettingInt('clients.min_credential_length', 9));
    $maxLength = max($minLength, panelSettingInt('clients.max_random_length', 20));
    $length = max($minLength, min($maxLength, $length));

    $format = panelSetting('clients.credential_format', 'numeric');
    $alphabet = match ($format) {
        'letters' => 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz',
        'alphanumeric' => 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789',
        default => '0123456789',
    };

    $blocked = array_values(array_filter(array_map(
        static fn(string $v): string => trim($v),
        explode(',', panelSetting('clients.disallowed_sequences', ''))
    ), static fn(string $v): bool => $v !== ''));

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $out = '';
        $max = strlen($alphabet) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        $bad = false;
        foreach ($blocked as $sequence) {
            if ($sequence !== '' && stripos($out, $sequence) !== false) { $bad = true; break; }
        }
        if (!$bad) return $out;
    }

    return $out ?? '';
}

function xuioneLocalExpiry(
    int $value,
    string $unit,
    string $timezone
): DateTimeImmutable {
    if (
        !in_array(
            $timezone,
            timezone_identifiers_list(),
            true
        )
    ) {
        $timezone = date_default_timezone_get();
    }

    $tz = new DateTimeZone($timezone);
    $now = new DateTimeImmutable('now', $tz);

    $value = max(1, $value);

    $modifyMap = [
        'minutes' => '+' . $value . ' minutes',
        'hours' => '+' . $value . ' hours',
        'days' => '+' . $value . ' days',
        'months' => '+' . $value . ' months',
        'years' => '+' . $value . ' years',
    ];

    $modify = $modifyMap[$unit]
        ?? '+' . $value . ' days';

    $expires = $now->modify($modify);

    return $expires instanceof DateTimeImmutable
        ? $expires
        : $now;
}

function xuioneTrialFlag(mixed $value): ?int
{
    // Missing/unknown is not evidence of a paid line. Never cast string "false" to bool.
    if ($value === null) return null;
    if ($value === true || $value === 1) return 1;
    if ($value === false || $value === 0) return 0;
    if (is_string($value)) {
        return match (strtolower(trim($value))) {
            '1', 'true' => 1,
            '0', 'false' => 0,
            default => null,
        };
    }
    return null;
}

function xuioneCreatedLineData(array $json): array
{
    $rawData = $json['data']
        ?? $json['line']
        ?? $json;

    $scalarId = '';
    if ((is_int($rawData) || is_string($rawData)) && ctype_digit((string)$rawData) && (int)$rawData>0) {
        $scalarId = (string)$rawData;
    }
    $data = is_array($rawData) ? $rawData : [];
    for ($depth=0; $depth<4; $depth++) {
        if (isset($data['id']) || isset($data['line_id'])) break;
        $child = $data['item'] ?? $data['line'] ?? $data['data']
            ?? (array_is_list($data) && count($data)===1 ? $data[0] : null);
        if (!is_array($child)) break;
        $data = $child;
    }

    return [
        'id' => (string)(
            $data['id']
            ?? $data['line_id']
            ?? $scalarId
        ),
        'username' => (string)(
            $data['username']
            ?? $data['user']
            ?? ''
        ),
        'password' => (string)(
            $data['password']
            ?? $data['pass']
            ?? ''
        ),
        'exp_date' => (string)(
            $data['exp_date']
            ?? $data['expires_at']
            ?? $data['expiry']
            ?? ''
        ),
        'max_connections' => (int)(
            $data['max_connections']
            ?? $data['connections']
            ?? 0
        ),
        'is_trial' => xuioneTrialFlag($data['is_trial'] ?? $data['trial'] ?? null),
        'raw' => $json,
    ];
}

function xuioneCollectLineRows(
    array $value,
    array &$rows,
    int $depth = 0
): void {
    if ($depth > 6) {
        return;
    }

    if (
        isset($value['username'])
        || isset($value['user'])
    ) {
        $rows[] = $value;
        return;
    }

    foreach ($value as $child) {
        if (is_array($child)) {
            xuioneCollectLineRows(
                $child,
                $rows,
                $depth + 1
            );
        }
    }
}

function xuioneExtractLineRows(array $json): array
{
    $rows = [];

    xuioneCollectLineRows(
        $json,
        $rows
    );

    return $rows;
}

function xuioneVerifyCreatedLine(
    array $server,
    string $username,
    string $lineId = ''
): ?array {
    $endpoint = xuioneServerEndpoint(
        $server
    );

    $apiKey = xuioneServerApiKey(
        $server
    );

    $useProxy = !empty(
        $server['use_proxy']
    );

    /*
     * Se create_line retornou ID, uma confirmação curta por get_line.
     */
    if ($lineId !== '') {
        try {
            $response = xuioneHttpGet(
                $endpoint,
                $apiKey,
                'get_line',
                $useProxy,
                1,
                [
                    'id' => $lineId,
                ]
            );

            $json = xuioneDecodeJsonResponse(
                $response,
                'get_line'
            );

            if (xuioneApiStatusError($json) === '') {
                $line = xuioneCreatedLineData(
                    $json
                );

                if (
                    (string)$line['id'] === $lineId
                    && ($username === '' || (string)$line['username'] === '' || (string)$line['username'] === $username)
                    && $line['is_trial'] !== null
                ) {
                    return $line;
                }
            }
        } catch (Throwable $e) {
            /*
             * O próprio ID retornado por STATUS_SUCCESS já é evidência
             * forte de criação. A verificação é complementar.
             */
        }
    }

    /*
     * Quando a API responde STATUS_SUCCESS sem objeto/ID, NÃO tratamos
     * isso como sucesso automaticamente. Procuramos o usuário remoto.
     */
    try {
        $response = xuioneHttpGet(
            $endpoint,
            $apiKey,
            'get_lines',
            $useProxy,
            1,
            [
                'start' => 0,
                'limit' => 50,
                'search' => $username,
                'search[value]' => $username,
                'show_columns' =>
                    'id,username,password,exp_date,max_connections,is_trial',
            ]
        );

        $json = xuioneDecodeJsonResponse(
            $response,
            'get_lines'
        );

        foreach (
            xuioneExtractLineRows($json)
            as $row
        ) {
            $remoteUsername = trim(
                (string)(
                    $row['username']
                    ?? $row['user']
                    ?? ''
                )
            );

            if (
                $remoteUsername === ''
                || $remoteUsername !== $username
                || ($lineId !== '' && (string)($row['id'] ?? $row['line_id'] ?? $row['user_id'] ?? '') !== $lineId)
            ) {
                continue;
            }

            return [
                'id' => (string)(
                    $row['id']
                    ?? $row['line_id']
                    ?? $row['user_id']
                    ?? ''
                ),
                'username' => $remoteUsername,
                'password' => (string)(
                    $row['password']
                    ?? $row['pass']
                    ?? ''
                ),
                'exp_date' => (string)(
                    $row['exp_date']
                    ?? $row['expires_at']
                    ?? ''
                ),
                'max_connections' => (int)(
                    $row['max_connections']
                    ?? $row['connections']
                    ?? 0
                ),
                'is_trial' => xuioneTrialFlag($row['is_trial'] ?? $row['trial'] ?? null),
                'raw' => $json,
            ];
        }
    } catch (Throwable $e) {
        return null;
    }

    return null;
}

function xuioneFastPackageIdByName(
    array $server,
    string $name
): string {
    $name = trim($name);

    if ($name === '') {
        return '';
    }

    $endpoint = xuioneServerEndpoint(
        $server
    );

    $apiKey = xuioneServerApiKey(
        $server
    );

    $useProxy = !empty(
        $server['use_proxy']
    );

    try {
        $response = xuioneHttpGet(
            $endpoint,
            $apiKey,
            'get_packages',
            $useProxy,
            2,
            [
                'start' => 0,
                'limit' => 500,
            ]
        );

        $json = xuioneDecodeJsonResponse(
            $response,
            'get_packages'
        );

        $packages = xuioneExtractPackages(
            $json
        );

        $normalize = static function (string $value): string {
            $value = function_exists('mb_strtolower')
                ? mb_strtolower($value, 'UTF-8')
                : strtolower($value);

            $value = strtr(
                $value,
                [
                    'á'=>'a','à'=>'a','ã'=>'a','â'=>'a',
                    'é'=>'e','è'=>'e','ê'=>'e',
                    'í'=>'i','ì'=>'i','î'=>'i',
                    'ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o',
                    'ú'=>'u','ù'=>'u','û'=>'u',
                    'ç'=>'c',
                ]
            );

            $value = preg_replace(
                '/[^a-z0-9]+/',
                ' ',
                $value
            ) ?? $value;

            return trim(
                preg_replace(
                    '/\s+/',
                    ' ',
                    $value
                ) ?? $value
            );
        };

        $needle = $normalize($name);
        $matches = [];

        foreach ($packages as $package) {
            $remoteName = $normalize(
                (string)(
                    $package['name']
                    ?? ''
                )
            );

            if (
                $remoteName !== ''
                && $remoteName === $needle
            ) {
                return trim(
                    (string)(
                        $package['id']
                        ?? ''
                    )
                );
            }

            if (
                $needle !== ''
                && $remoteName !== ''
                && (
                    strpos($remoteName, $needle) !== false
                    || strpos($needle, $remoteName) !== false
                )
            ) {
                $matches[] = $package;
            }
        }

        if (count($matches) === 1) {
            return trim(
                (string)(
                    $matches[0]['id']
                    ?? ''
                )
            );
        }
    } catch (Throwable $e) {
        return '';
    }

    return '';
}

/**
 * Recupera somente os bouquets autorizados pelo pacote deste endpoint.
 * O endpoint deve corresponder exatamente ao servidor ATUALIZA.
 * Falha antes de create_line quando o pacote nao informa bouquets.
 */
function xuioneIsAtualizaEndpoint(array $server): bool
{
    $parts = parse_url(xuioneServerEndpoint($server));
    return is_array($parts)
        && (string)($parts['host'] ?? '') === '190.102.43.227'
        && strcasecmp(rtrim((string)($parts['path'] ?? ''), '/'), '/ATUALIZA') === 0;
}

/**
 * CAT89: cada servidor XUI usa seu PROPRIO endpoint e pacote remoto.
 * Nunca deduz bouquet a partir do ID local do servidor ou de IP fixo.
 */
function xuioneNeedsExplicitPackageBouquets(array $server): bool
{
    $parts = parse_url(xuioneServerEndpoint($server));
    $scheme = is_array($parts)
        ? strtolower((string)($parts['scheme'] ?? ''))
        : '';
    if (!is_array($parts)
        || !in_array($scheme, ['http', 'https'], true)
        || trim((string)($parts['host'] ?? '')) === ''
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        throw new RuntimeException('Endpoint XUI invalido para selecao de bouquets.');
    }
    return true;
}

/**
 * CAT104: formato de saída dinâmico do pacote neste servidor.
 * Busca SOMENTE get_package, nunca copia valores de outra conta/servidor.
 * Falha ANTES de criar se o servidor nao informar formatos validos.
 */
function xuioneLinePackageOutputs(array $server, string $packageId): array
{
    $response = xuioneHttpGet(
        xuioneServerEndpoint($server), xuioneServerApiKey($server),
        'get_package', !empty($server['use_proxy']), 10,
        ['id' => $packageId]
    );
    if ((int)($response['status'] ?? 0) !== 200) {
        throw new RuntimeException('Nao foi possivel consultar formatos do pacote XUI. Nenhuma linha criada.');
    }
    $json = xuioneDecodeJsonResponse($response, 'get_package');
    if (xuioneApiStatusError($json) !== '') {
        throw new RuntimeException('Consulta dos formatos de saida rejeitada. Nenhuma linha criada.');
    }
    $data = $json['data'] ?? $json;
    if (is_array($data) && isset($data['item']) && is_array($data['item'])) {
        $data = $data['item'];
    }
    if (is_array($data) && isset($data[0]) && is_array($data[0])) {
        $data = $data[0];
    }
    if (!is_array($data) || (string)($data['id'] ?? '') !== $packageId) {
        throw new RuntimeException('ID do pacote XUI divergente. Nenhuma linha criada.');
    }
    $raw = $data['output_formats'] ?? null;
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw) || count($raw) === 0 || count($raw) > 16) {
        throw new RuntimeException('Pacote XUI nao informou output_formats validos. Nenhuma linha criada.');
    }
    $result = [];
    foreach ($raw as $id) {
        if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id < 1) {
            throw new RuntimeException('output_formats invalido no pacote XUI. Nenhuma linha criada.');
        }
        $result[(int)$id] = (int)$id;
    }
    $result = array_values($result);
    sort($result, SORT_NUMERIC);
    return $result;
}

function xuioneLinePackageBouquets(array $server, string $packageId, bool $trial): array
{
    $details = xuioneGetPackageDetails($server, $packageId, $trial, null, []);
    if ((string)($details['id'] ?? '') !== $packageId) {
        throw new RuntimeException('O XUI devolveu um pacote diferente do solicitado.');
    }
    $ids = [];
    foreach (($details['bouquet_ids'] ?? []) as $value) {
        if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value <= 0) {
            throw new RuntimeException('O XUI retornou um ID de bouquet invalido.');
        }
        $ids[(int)$value] = (int)$value;
    }
    $ids = array_values($ids);
    if (!$ids) {
        throw new RuntimeException(
            'O pacote XUI ' . $packageId . ' nao retornou bouquets. Nenhuma linha criada.'
        );
    }
    return $ids;
}

function xuioneAtualizaServer(array $server): bool
{
    return (int)($server['tenant_id'] ?? -1) === 3 && (int)($server['id'] ?? 0) === 2;
}

function xuioneAtualizaConfig(): array
{
    $path = '/etc/webstream/atualiza-xui.ini';
    if (!is_file($path)) return [];
    $config = parse_ini_file($path, false, INI_SCANNER_RAW);
    if (!is_array($config)) throw new RuntimeException('Configuração XUI inválida.');
    return $config;
}

function xuioneWireExpiry(array $server, int $timestamp): string
{
    if (!xuioneAtualizaServer($server)) return (string)$timestamp;
    $format = xuioneAtualizaConfig()['expiry_format'] ?? 'Y-m-d H:i:s';
    if (!in_array($format, ['U','Y-m-d H:i:s','Y-m-d H:i','d/m/Y H:i:s','d/m/Y H:i','m/d/Y H:i'], true))
        throw new RuntimeException('Formato de vencimento XUI não reconhecido.');
    $zone = new DateTimeZone($server['timezone'] ?: date_default_timezone_get());
    return (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone)->format($format);
}

function xuioneRemoteEpoch(array $server, string $raw): int
{
    if (ctype_digit($raw)) return (int)$raw;
    if ($raw === '') return 0;
    $tz = new DateTimeZone($server['timezone'] ?: date_default_timezone_get());
    $format = xuioneAtualizaConfig()['expiry_format'] ?? 'Y-m-d H:i:s';
    $date = DateTimeImmutable::createFromFormat('!'.$format, $raw, $tz);
    if ($date && $date->format($format) === $raw) return $date->getTimestamp();
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]/', $raw)) return 0;
    return (new DateTimeImmutable($raw, $tz))->getTimestamp();
}

/**
 * CAT89: confirma bouquet e identidade apos create_line em cada XUI.
 * SOMENTE GET. Nunca chama edit_line, nao repete create_line.
 * Se falhar, a linha pode existir remotamente: conferir antes de repetir.
 */
function xuioneConfirmCreatedPackageBouquets(
    array $server,
    string $lineId,
    string $username,
    string $packageId,
    array $expectedBouquets,
    array $expectedOutputs = []
): void {
    if (!xuioneNeedsExplicitPackageBouquets($server)) {
        return;
    }
    $alert = 'A linha pode ter sido criada no XUI, mas a identidade, pacote ou bouquets '
        . 'nao foram confirmados. Confira no XUI deste servidor o usuario ' . $username
        . ' antes de tentar novamente. Nenhuma edicao ou exclusao automatica foi feita.';
    if ($lineId === '' || $username === '' || !$expectedBouquets) {
        throw new RuntimeException($alert);
    }

    try {
        $response = xuioneHttpGet(
            xuioneServerEndpoint($server),
            xuioneServerApiKey($server),
            'get_line',
            !empty($server['use_proxy']),
            8,
            ['id' => $lineId]
        );
        if ((int)($response['status'] ?? 0) !== 200) {
            throw new RuntimeException('HTTP get_line diferente de 200');
        }
        $json = xuioneDecodeJsonResponse($response, 'get_line');
        if (xuioneApiStatusError($json) !== '') {
            throw new RuntimeException('get_line rejeitado');
        }
        $data = $json['data'] ?? null;
        if (is_array($data) && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }
        if (!is_array($data)
            || (string)($data['id'] ?? '') !== $lineId
            || (string)($data['username'] ?? '') !== $username
            || (string)($data['package_id'] ?? '') !== $packageId) {
            throw new RuntimeException('identidade/pacote diferente');
        }
        $raw = $data['bouquet'] ?? null;
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            throw new RuntimeException('bouquet ausente ou invalido');
        }
        $actual = [];
        foreach ($raw as $value) {
            if (!is_scalar($value) || !ctype_digit((string)$value)) {
                throw new RuntimeException('bouquet com formato inesperado');
            }
            $actual[] = (int)$value;
        }
        $expected = array_map('intval', $expectedBouquets);
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new RuntimeException('bouquets diferentes do pacote');
        }
        // CAT 114:
        // A API de revendedor pode devolver allowed_outputs=[]
        // mesmo quando os formatos existem no pacote.
        // Nessa situacao nao usar esse campo para bloquear
        // a confirmacao da identidade/pacote/bouquets.
        // Se retornar formatos nao vazios, verificar normalmente.
        $remoteOutputField = $data['allowed_outputs'] ?? null;
        $remoteOutputsEmpty = (
            $remoteOutputField === '[]'
            || $remoteOutputField === []
        );

        if ($expectedOutputs && !$remoteOutputsEmpty) {
            $wireOutputs = $data['allowed_outputs'] ?? null;
            if (is_string($wireOutputs)) {
                $wireOutputs = json_decode($wireOutputs, true);
            }
            if (!is_array($wireOutputs)) {
                throw new RuntimeException('allowed_outputs ausente apos create_line');
            }
            $actualOutputs = [];
            foreach ($wireOutputs as $id) {
                if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id < 1) {
                    throw new RuntimeException('allowed_outputs invalido apos create_line');
                }
                $actualOutputs[] = (int)$id;
            }
            $wantedOutputs = array_map('intval', $expectedOutputs);
            sort($wantedOutputs, SORT_NUMERIC);
            sort($actualOutputs, SORT_NUMERIC);
            if ($wantedOutputs !== $actualOutputs) {
                throw new RuntimeException('XUI nao gravou os formatos autorizados');
            }
        }
    } catch (Throwable $e) {
        throw new RuntimeException($alert, 0, $e);
    }
}

/** CAT146: validacao rigorosa das listas de IDs devolvidas pelo XUI. */
function xuioneCat146Ids($raw): array
{
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw)) {
        throw new RuntimeException('CAT146: lista de IDs ausente ou invalida.');
    }
    $ids = [];
    foreach ($raw as $id) {
        if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id < 1) {
            throw new RuntimeException('CAT146: ID remoto invalido.');
        }
        $ids[(int)$id] = (int)$id;
    }
    $result = array_values($ids);
    sort($result, SORT_NUMERIC);
    return $result;
}

/** CAT146: identifica dinamicamente o dono da propria chave API, sem assumir id=1. */
function xuioneCat146OwnerId(array $server): string
{
    $response = xuioneHttpGet(
        xuioneServerEndpoint($server), xuioneServerApiKey($server),
        'user_info', !empty($server['use_proxy']), 10, []
    );
    if ((int)($response['status'] ?? 0) !== 200) {
        throw new RuntimeException('CAT146: nao foi possivel consultar o proprietario da API.');
    }
    $json = xuioneDecodeJsonResponse($response, 'user_info');
    if (xuioneApiStatusError($json) !== '') {
        throw new RuntimeException('CAT146: user_info foi rejeitado.');
    }
    $data = $json['data'] ?? $json;
    if (is_array($data) && isset($data['item']) && is_array($data['item'])) {
        $data = $data['item'];
    }
    if (is_array($data) && isset($data[0]) && is_array($data[0])) {
        $data = $data[0];
    }
    $owner = is_array($data) ? ($data['id'] ?? null) : null;
    if (!is_scalar($owner) || !ctype_digit((string)$owner) || (int)$owner < 1) {
        throw new RuntimeException('CAT146: user_info sem ID de proprietario confiavel. Nenhuma linha criada.');
    }
    return (string)$owner;
}

/**
 * CAT146: implementa a mesma combinacao aprovada no CAT145.
 * Todas as leituras e validacoes acontecem ANTES de enviar o unico POST.
 */
function xuioneCat146PreparePayload(
    array $server, array $plan, string $packageId, array $payload, bool $trial
): array {
    if (!ctype_digit($packageId) || (int)$packageId < 1) {
        throw new RuntimeException('CAT146: ID do pacote invalido.');
    }
    $bouquets = xuioneCat146Ids(xuioneLinePackageBouquets($server, $packageId, $trial));
    $formats = xuioneCat146Ids(xuioneLinePackageOutputs($server, $packageId));
    if (!$bouquets || count($bouquets) > 256) {
        throw new RuntimeException('CAT146: pacote remoto sem bouquets validos. Nenhuma linha criada.');
    }
    foreach ([1, 2, 3] as $required) {
        if (!in_array($required, $formats, true)) {
            throw new RuntimeException('CAT146: pacote nao autoriza HLS, MPEGTS e RTMP. Nenhuma linha criada.');
        }
    }
    $timezone = trim((string)($server['timezone'] ?? ''));
    if (!in_array($timezone, timezone_identifiers_list(), true)) {
        throw new RuntimeException('CAT146: fuso horario do servidor invalido.');
    }
    $duration = (int)($plan['duration_value'] ?? 0);
    $unit = (string)($plan['duration_unit'] ?? '');
    if ($duration < 1 || $unit === '') {
        throw new RuntimeException('CAT146: duracao do plano invalida.');
    }
    $expires = xuioneLocalExpiry($duration, $unit, $timezone)->format('Y-m-d H:i:s');
    $ownerId = xuioneCat146OwnerId($server);

    unset($payload['trial'], $payload['allowed_outputs']);
    $payload['package_id'] = $packageId;
    $payload['member_id'] = $ownerId;
    $payload['max_connections'] = (string)max(1, (int)($plan['connections'] ?? 1));
    $payload['exp_date'] = $expires;
    $payload['is_trial'] = $trial ? '1' : '0';
    $payload['enabled'] = '1';
    $payload['admin_enabled'] = '1';
    $payload['bouquets_selected'] = json_encode($bouquets, JSON_THROW_ON_ERROR);
    $payload['access_output'] = [1, 2, 3];
    return $payload;
}

/** CAT146: form-encoding ja testado no CAT145; nao toca em edit_line. */
function xuioneCat146Body(array $params): string
{
    $body = http_build_query($params, '', '&', PHP_QUERY_RFC1738);
    $body = preg_replace('/access_output%5B[0-9]+%5D=/', 'access_output%5B%5D=', $body);
    if (!is_string($body)) {
        throw new RuntimeException('CAT146: falha ao codificar Access Output.');
    }
    parse_str($body, $check);
    if (
        xuioneCat146Ids($check['access_output'] ?? null) !== [1, 2, 3]
        || xuioneCat146Ids($check['bouquets_selected'] ?? null) === []
        || substr_count($body, 'access_output%5B%5D=') !== 3
        || (string)($check['package_id'] ?? '') !== (string)($params['package_id'] ?? '')
        || (string)($check['member_id'] ?? '') !== (string)($params['member_id'] ?? '')
        || (string)($check['exp_date'] ?? '') !== (string)($params['exp_date'] ?? '')
    ) {
        throw new RuntimeException('CAT146: requisicao inconsistente. Nenhuma linha criada.');
    }
    return $body;
}

/** CAT146: POST unico, sem seguir redirects, sem logar chave ou senha. */
function xuioneCat146PostCreate(array $server, array $params): array
{
    $endpoint = xuioneServerEndpoint($server);
    $parts = parse_url($endpoint);
    if (
        !is_array($parts)
        || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
    ) {
        throw new RuntimeException('CAT146: endpoint XUI invalido. Nenhuma linha criada.');
    }
    // Evita uma nova linha quando um POST anterior chegou mas a resposta se perdeu.
    $username = trim((string)($params['username'] ?? ''));
    if ($username === '') {
        throw new RuntimeException('CAT146: usuario vazio. Nenhuma linha criada.');
    }
    $existing = xuioneFindLineByUsername($server, $username, 8);
    if ($existing !== null) {
        throw new RuntimeException('CAT146: usuario ja existe no XUI. Confira a linha remota antes de repetir.');
    }
    $body = xuioneCat146Body($params);
    $apiUrl = $endpoint . '?' . http_build_query([
        'api_key' => xuioneServerApiKey($server), 'action' => 'create_line'
    ]);
    $ch = curl_init($apiUrl);
    if ($ch === false) {
        throw new RuntimeException('CAT146: cURL indisponivel. Nenhuma linha criada.');
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 7, CURLOPT_TIMEOUT => 18,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'Cache-Control: no-cache'
        ],
        CURLOPT_USERAGENT => 'WebStream-XUIONE/CAT146'
    ];
    if (!empty($server['use_proxy'])) {
        if (!defined('PANEL_HTTP_PROXY') || trim((string)PANEL_HTTP_PROXY) === '') {
            curl_close($ch);
            throw new RuntimeException('CAT146: proxy ativado, mas nao configurado.');
        }
        $options[CURLOPT_PROXY] = PANEL_HTTP_PROXY;
    }
    curl_setopt_array($ch, $options);
    $result = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($result === false) {
        // O POST pode ter chegado ao XUI. O chamador nunca deve tentar criar de novo automaticamente.
        throw new RuntimeException('CAT146: resposta de rede inconclusiva. Verifique a linha remota antes de tentar novamente.');
    }
    if ($status !== 200) {
        throw new RuntimeException('CAT146: create_line retornou HTTP ' . $status . '. Verifique o XUI antes de repetir.');
    }
    return ['status' => $status, 'body' => (string)$result, 'headers' => [], 'effective_url' => $endpoint];
}

/** CAT146: sucesso so depois de verificar TODOS os campos persistidos remotamente. */
function xuioneCat146ConfirmCreate(
    array $server, string $lineId, string $username, string $packageId,
    array $payload, bool $trial
): array {
    if ($lineId === '' || !ctype_digit($lineId)) {
        throw new RuntimeException('CAT146: ID remoto ausente. Nao crie novamente sem reconciliar.');
    }
    $response = xuioneHttpGet(
        xuioneServerEndpoint($server), xuioneServerApiKey($server), 'get_line',
        !empty($server['use_proxy']), 10, ['id' => $lineId]
    );
    if ((int)($response['status'] ?? 0) !== 200) {
        throw new RuntimeException('CAT146: get_line falhou. Linha pode existir; nao repetir criacao.');
    }
    $json = xuioneDecodeJsonResponse($response, 'get_line');
    if (xuioneApiStatusError($json) !== '') {
        throw new RuntimeException('CAT146: get_line rejeitado. Nao repetir criacao.');
    }
    $data = $json['data'] ?? null;
    if (is_array($data) && isset($data['item']) && is_array($data['item'])) {
        $data = $data['item'];
    }
    if (is_array($data) && isset($data[0]) && is_array($data[0])) {
        $data = $data[0];
    }
    if (
        !is_array($data)
        || (string)($data['id'] ?? '') !== $lineId
        || (string)($data['username'] ?? '') !== $username
        || (string)($data['package_id'] ?? '') !== $packageId
        || (string)($data['member_id'] ?? '') !== (string)$payload['member_id']
        || (int)($data['is_trial'] ?? -1) !== ($trial ? 1 : 0)
        || (int)($data['enabled'] ?? -1) !== 1
        || (int)($data['max_connections'] ?? 0) !== (int)$payload['max_connections']
        || xuioneCat146Ids($data['allowed_outputs'] ?? null) !== [1, 2, 3]
        || xuioneCat146Ids($data['bouquet'] ?? null) !== xuioneCat146Ids($payload['bouquets_selected'])
    ) {
        throw new RuntimeException('CAT146: XUI criou linha, mas nao confirmou pacote/bouquets/outputs. Verifique no XUI antes de tentar novamente.');
    }
    $expiry = $data['exp_date'] ?? null;
    if (!is_scalar($expiry) || $expiry === '' || $expiry === null) {
        throw new RuntimeException('CAT146: XUI nao confirmou vencimento. Nao repetir criacao.');
    }
    $zone = new DateTimeZone((string)$server['timezone']);
    $expiresAt = ctype_digit((string)$expiry)
        ? (int)$expiry
        : (new DateTimeImmutable((string)$expiry, $zone))->getTimestamp();
    if ($expiresAt <= time()) {
        throw new RuntimeException('CAT146: vencimento remoto expirado ou invalido.');
    }
    return $data;
}

function xuioneCreateTestLine(
    array $server,
    array $plan
): array {
    $packageId = trim(
        (string)(
            $plan['remote_package_id']
            ?? ''
        )
    );

    if ($packageId === '') {
        $packageId = xuioneFastPackageIdByName(
            $server,
            (string)(
                $plan['remote_package_name']
                ?? $plan['name']
                ?? ''
            )
        );
    }

    if ($packageId === '') {
        throw new RuntimeException(
            'O plano não possui um ID XUIONE válido. '
            . 'Abra Planos, selecione novamente o ID do plano no servidor e salve.'
        );
    }

    $endpoint = xuioneServerEndpoint(
        $server
    );

    $apiKey = xuioneServerApiKey(
        $server
    );

    $useProxy = !empty(
        $server['use_proxy']
    );

    $username = xuioneRandomCredential(10);
    $password = xuioneRandomCredential(10);

    /*
     * Reseller API oficial:
     * username + password + package_id.
     *
     * O pacote remoto é quem define créditos/duração/bouquets.
     */
    $payload = [
        'username' => $username,
        'password' => $password,
        'package_id' => $packageId,

        /*
         * O plano local marcado como TESTE precisa entrar no XUIONE
         * como trial, não como cliente comum.
         * Enviamos os dois nomes usados pelas interfaces compatíveis.
         */
        'trial' => 'true',
        'is_trial' => '1',
    ];

    // CAT146: mesma combinacao aprovada no CAT145; valida pacote ANTES do POST.
    $payload = xuioneCat146PreparePayload($server, $plan, $packageId, $payload, true);

    try {
        $response = xuioneCat146PostCreate($server, $payload);
    } catch (Throwable $createError) {
        // A timed-out POST may still have created the line. Search the exact random
        // username instead of creating it again or deleting anything.
        $recovered = xuioneVerifyCreatedLine($server, $username, '');
        if (!$recovered || $recovered['is_trial'] !== 1 || (string)$recovered['id'] === '') {
            throw new RuntimeException(
                'Não foi possível confirmar a criação do teste. Confira no XUI o usuário '
                . $username . ' antes de tentar novamente. Nenhum novo create_line foi enviado.'
            );
        }
        $response = ['status'=>200,'body'=>json_encode(['data'=>$recovered], JSON_THROW_ON_ERROR)];
    }

    $httpStatus = (int)(
        $response['status']
        ?? 0
    );

    if (
        $httpStatus < 200
        || $httpStatus >= 400
    ) {
        throw new RuntimeException(
            'O XUIONE recusou a criação (HTTP '
            . $httpStatus
            . ').'
        );
    }

    $body = trim(
        (string)(
            $response['body']
            ?? ''
        )
    );

    if ($body === '') {
        throw new RuntimeException(
            'O XUIONE respondeu vazio ao create_line.'
        );
    }

    $json = json_decode(
        $body,
        true
    );

    $line = [
        'id' => '',
        'username' => $username,
        'password' => $password,
        'exp_date' => '',
        'max_connections' => 0,
        'is_trial' => null,
        'raw' => [
            'body' => $body,
        ],
    ];

    if (is_array($json)) {
        $statusError = xuioneApiStatusError(
            $json
        );

        if ($statusError !== '') {
            throw new RuntimeException(
                'create_line retornou '
                . $statusError
                . '.'
            );
        }

        $parsed = xuioneCreatedLineData(
            $json
        );

        if ((string)$parsed['id'] !== '') {
            $line['id'] = (string)$parsed['id'];
        }

        if ((string)$parsed['username'] !== '') {
            $line['username'] =
                (string)$parsed['username'];
        }

        if ((string)$parsed['password'] !== '') {
            $line['password'] =
                (string)$parsed['password'];
        }

        if ((string)$parsed['exp_date'] !== '') {
            $line['exp_date'] =
                (string)$parsed['exp_date'];
        }

        if ((int)$parsed['max_connections'] > 0) {
            $line['max_connections'] =
                (int)$parsed['max_connections'];
        }

        if ($parsed['is_trial'] !== null) {
            $line['is_trial'] =
                (int)$parsed['is_trial'];
        }

        $line['raw'] = $json;
    } else {
        /*
         * Texto puro STATUS_SUCCESS não prova criação.
         * Precisamos confirmar a linha no servidor.
         */
        $upper = strtoupper($body);

        if (
            strpos($upper, 'STATUS_SUCCESS') === false
            && $upper !== 'SUCCESS'
            && $upper !== 'OK'
        ) {
            throw new RuntimeException(
                'Resposta inesperada do XUIONE: '
                . substr(
                    preg_replace('/\s+/', ' ', strip_tags($body)) ?? $body,
                    0,
                    220
                )
            );
        }
    }

    /*
     * Se veio ID remoto, aceitamos o STATUS_SUCCESS.
     * Se NÃO veio ID, só há sucesso se o usuário existir em get_lines.
     */
    if ((string)$line['id'] === '') {
        $verified = xuioneVerifyCreatedLine(
            $server,
            (string)$line['username'],
            ''
        );

        if ($verified === null) {
            throw new RuntimeException(
                'O XUIONE respondeu sucesso, mas a linha não apareceu no servidor. '
                . 'Nenhum teste local foi registrado.'
            );
        }

        $line = array_merge(
            $line,
            array_filter(
                $verified,
                static function ($value): bool {
                    return $value !== ''
                        && $value !== null;
                }
            )
        );
    }

    /*
     * Confirma rapidamente o ID quando possível e aproveita expiração real.
     */
    if ((string)$line['id'] !== '') {
        $verified = xuioneVerifyCreatedLine(
            $server,
            (string)$line['username'],
            (string)$line['id']
        );

        if ($verified !== null) {
            if ((string)$verified['username'] !== '') {
                $line['username'] =
                    (string)$verified['username'];
            }

            if ((string)$verified['password'] !== '') {
                $line['password'] =
                    (string)$verified['password'];
            }

            if ((string)$verified['exp_date'] !== '') {
                $line['exp_date'] =
                    (string)$verified['exp_date'];
            }

            if ((int)$verified['max_connections'] > 0) {
                $line['max_connections'] =
                    (int)$verified['max_connections'];
            }

            if (
                array_key_exists('is_trial', $verified)
                && $verified['is_trial'] !== null
            ) {
                $line['is_trial'] =
                    (int)$verified['is_trial'];
            }
        }
    }

    // Unknown is not a confirmed non-trial. Do not delete a potentially valid trial.
    // Do not issue another create_line automatically: the first request may have succeeded.
    if ($line['is_trial'] === null) {
        throw new RuntimeException(
            'O XUIONE não informou is_trial para confirmar o teste. '
            . 'Confira a última linha criada no XUI antes de tentar novamente. '
            . 'Nenhuma exclusão automática foi executada.'
        );
    }

    if ($line['is_trial'] !== 1) {
        // Even for an explicit 0, leave reconciliation to the operator rather than
        // deleting a remote customer on the basis of an ambiguous API response.
        throw new RuntimeException(
            'O XUIONE confirmou is_trial=0 (cliente normal). '
            . 'Confira o pacote de teste e a permissão de trial da revenda/grupo. '
            . 'Confira a última linha criada no XUI antes de tentar novamente. '
            . 'Nenhuma exclusão automática foi executada.'
        );
    }

    if ((string)$line['exp_date'] === '') {
        $timezone = trim(
            (string)(
                $server['timezone']
                ?? ''
            )
        );

        $line['exp_date'] = xuioneLocalExpiry(
            (int)(
                $plan['duration_value']
                ?? 1
            ),
            (string)(
                $plan['duration_unit']
                ?? 'hours'
            ),
            $timezone
        )->format('Y-m-d H:i:s');
    }

    $cat146Remote = xuioneCat146ConfirmCreate(
        $server, (string)$line['id'], $username, $packageId, $payload,
        true
    );
    $line['id'] = (string)$cat146Remote['id'];
    $line['username'] = (string)$cat146Remote['username'];
    $line['password'] = (string)($cat146Remote['password'] ?? $password);
    $line['exp_date'] = (string)$cat146Remote['exp_date'];
    $line['max_connections'] = (int)$cat146Remote['max_connections'];
    $line['is_trial'] = (int)$cat146Remote['is_trial'];

    $line['remote_confirmed'] = true;
    $line['package_id'] = $packageId;

    return $line;
}


/* =========================================================
   CLIENTES / LINES
========================================================= */

function xuioneLineRecord(array $json): array
{
    $data = $json['data'] ?? $json['line'] ?? $json;

    if (is_array($data) && isset($data['item']) && is_array($data['item'])) {
        $data = $data['item'];
    }

    if (is_array($data) && isset($data[0]) && is_array($data[0])) {
        $data = $data[0];
    }

    if (!is_array($data)) {
        $data = [];
    }

    $disabled = null;

    if (array_key_exists('disabled', $data)) {
        $disabled = (int)(bool)$data['disabled'];
    } elseif (array_key_exists('enabled', $data)) {
        $disabled = (int)!((bool)$data['enabled']);
    } elseif (array_key_exists('status', $data)) {
        $status = strtolower(trim((string)$data['status']));

        if (in_array($status, ['disabled','inactive','blocked','off'], true)) {
            $disabled = 1;
        } elseif (in_array($status, ['enabled','active','on'], true)) {
            $disabled = 0;
        }
    }

    return [
        'id' => (string)($data['id'] ?? $data['line_id'] ?? $data['user_id'] ?? ''),
        'username' => (string)($data['username'] ?? $data['user'] ?? ''),
        'password' => (string)($data['password'] ?? $data['pass'] ?? ''),
        'exp_date' => (string)($data['exp_date'] ?? $data['expires_at'] ?? $data['expiry'] ?? ''),
        'max_connections' => (int)($data['max_connections'] ?? $data['connections'] ?? 0),
        'is_trial' => xuioneTrialFlag($data['is_trial'] ?? $data['trial'] ?? null),
        'package_id' => (string)($data['package_id'] ?? $data['package'] ?? ''),
        'disabled' => $disabled,
        'raw' => $json,
    ];
}

function xuioneFindLineByUsername(
    array $server,
    string $username,
    int $timeout = 2
): ?array {
    $username = trim($username);

    if ($username === '') {
        return null;
    }

    $response = xuioneHttpGet(
        xuioneServerEndpoint($server),
        xuioneServerApiKey($server),
        'get_lines',
        !empty($server['use_proxy']),
        max(1, $timeout),
        [
            'start' => 0,
            'limit' => 50,
            'search' => $username,
            'search[value]' => $username,
            'show_columns' =>
                'id,username,password,exp_date,max_connections,is_trial,trial,disabled,enabled,package_id',
        ]
    );

    $json = xuioneDecodeJsonResponse($response, 'get_lines');
    if (xuioneApiStatusError($json) !== '')
        throw new RuntimeException('Busca de linhas recusada pelo XUI. Nenhuma ausência confirmada.');
    $rows = [];
    xuioneCollectLineRows($json, $rows);

    $found = null;
    foreach ($rows as $row) {
        $candidate = trim((string)($row['username'] ?? $row['user'] ?? ''));

        if ($candidate === $username) {
            $match = xuioneLineRecord(['data' => $row]);
            if ($found !== null && $found['id'] !== $match['id'])
                throw new RuntimeException('Mais de uma linha com este usuário. Confira os IDs no XUI.');
            $found = $match;
        }
    }

    if ($found !== null) return $found;
    if (!xuioneAtualizaServer($server)) return null;
    $listing = $json['data'] ?? $json['rows'] ?? $json;
    if (isset($listing['rows'])) $listing = $listing['rows'];
    if (!is_array($listing) || !array_is_list($listing) || count($listing) !== count($rows) || count($listing) >= 50
        || (int)($json['recordsFiltered'] ?? count($listing)) > count($listing))
        throw new RuntimeException('Busca de linhas incompleta. Confira o XUI antes de sincronizar.');
    return null;
}

function xuioneGetClientLine(
    array $server,
    string $lineId,
    string $fallbackUsername = ''
): array {
    $lineId = trim($lineId);

    if ($lineId !== '') {
        try {
            $response = xuioneHttpGet(
                xuioneServerEndpoint($server),
                xuioneServerApiKey($server),
                'get_line',
                !empty($server['use_proxy']),
                3,
                ['id' => $lineId]
            );

            $json = xuioneDecodeJsonResponse($response, 'get_line');

            if (xuioneApiStatusError($json) === '') {
                $line = xuioneLineRecord($json);

                if ($line['id'] === $lineId && ($fallbackUsername === '' || $line['username'] === $fallbackUsername)) {
                    return $line;
                }
            }
        } catch (Throwable $e) {
        }
    }

    $found = xuioneFindLineByUsername($server, $fallbackUsername, 2);

    if ($found !== null) {
        return $found;
    }

    throw new RuntimeException(
        'O cliente não foi encontrado no servidor XUIONE.'
    );
}

function xuioneCreatePaidLine(
    array $server,
    array $plan,
    string $username,
    string $password
): array {
    $packageId = trim((string)($plan['remote_package_id'] ?? ''));

    if ($packageId === '') {
        throw new RuntimeException(
            'O plano selecionado não possui ID real do XUIONE.'
        );
    }

    $username = trim($username) ?: xuioneRandomCredential(10);
    $password = trim($password) ?: xuioneRandomCredential(10);

    $payload = [
        'username' => $username,
        'password' => $password,
        'package_id' => $packageId,
    ];

    // CAT146: novos clientes pagos seguem o mesmo protocolo confirmado no CAT145.
    $payload = xuioneCat146PreparePayload($server, $plan, $packageId, $payload, false);

    $response = xuioneCat146PostCreate($server, $payload);

    $json = xuioneDecodeJsonResponse($response, 'create_line');
    $statusError = xuioneApiStatusError($json);

    if ($statusError !== '') {
        throw new RuntimeException(
            'create_line retornou ' . $statusError . '.'
        );
    }

    $line = xuioneCreatedLineData($json);

    if ($line['username'] === '') {
        $line['username'] = $username;
    }

    if ($line['password'] === '') {
        $line['password'] = $password;
    }

    if ($line['id'] === '') {
        $found = xuioneFindLineByUsername($server, $line['username'], 2);

        if ($found === null) {
            throw new RuntimeException(
                'O XUIONE respondeu sucesso, mas o cliente não apareceu no servidor.'
            );
        }

        $line = array_merge(
            $line,
            array_filter(
                $found,
                static function ($value): bool {
                    return $value !== '' && $value !== null && $value !== 0;
                }
            )
        );
    }

    $cat146Remote = xuioneCat146ConfirmCreate(
        $server, (string)$line['id'], $username, $packageId, $payload,
        false
    );
    $line['id'] = (string)$cat146Remote['id'];
    $line['username'] = (string)$cat146Remote['username'];
    $line['password'] = (string)($cat146Remote['password'] ?? $password);
    $line['exp_date'] = (string)$cat146Remote['exp_date'];
    $line['max_connections'] = (int)$cat146Remote['max_connections'];
    $line['is_trial'] = (int)$cat146Remote['is_trial'];

    $line['package_id'] = $packageId;
    $line['remote_confirmed'] = true;

    return $line;
}

function xuioneEditClientLine(
    array $server,
    string $lineId,
    array $fields
): array {
    $lineId = trim($lineId);

    if ($lineId === '') {
        throw new InvalidArgumentException(
            'ID remoto do cliente não informado.'
        );
    }

    $payload = ['id' => $lineId];

    foreach (
        ['username','password','package_id','exp_date','max_connections','is_trial','trial']
        as $key
    ) {
        if (!array_key_exists($key, $fields)) {
            continue;
        }

        $value = $fields[$key];

        if ($value !== null && $value !== '') {
            $payload[$key] = $value;
        }
    }

    if (isset($payload['exp_date']) && ctype_digit((string)$payload['exp_date']))
        $payload['exp_date'] = xuioneWireExpiry($server, (int)$payload['exp_date']);

    $response = xuioneHttpPost(
        xuioneServerEndpoint($server),
        xuioneServerApiKey($server),
        'edit_line',
        $payload,
        !empty($server['use_proxy']),
        4,
        !xuioneAtualizaServer($server)
    );

    $json = xuioneDecodeJsonResponse($response, 'edit_line');
    $statusError = xuioneApiStatusError($json);

    if ($statusError === 'STATUS_INVALID_DATE' || strtoupper((string)($json['status'] ?? '')) === 'STATUS_INVALID_DATE')
        throw new DomainException('STATUS_INVALID_DATE: o XUI recusou a data. Confira o formato de edit_line e o fuso do servidor.');
    if ($statusError !== '') {
        throw new RuntimeException(
            'edit_line retornou ' . $statusError . '.'
        );
    }

    return xuioneGetClientLine(
        $server,
        $lineId,
        (string)($fields['username'] ?? '')
    );
}

function xuioneClientLineAction(
    array $server,
    string $lineId,
    string $action
): void {
    $allowed = [
        'disable_line',
        'enable_line',
        'delete_line',
        'kill_line',
        'reset_line_isp',
    ];

    if (!in_array($action, $allowed, true)) {
        throw new InvalidArgumentException(
            'Ação XUIONE não permitida.'
        );
    }

    $response = xuioneHttpGet(
        xuioneServerEndpoint($server),
        xuioneServerApiKey($server),
        $action,
        !empty($server['use_proxy']),
        3,
        ['id' => $lineId]
    );

    $json = xuioneDecodeJsonResponse($response, $action);
    $statusError = xuioneApiStatusError($json);

    if ($statusError !== '') {
        throw new RuntimeException(
            $action . ' retornou ' . $statusError . '.'
        );
    }
}

