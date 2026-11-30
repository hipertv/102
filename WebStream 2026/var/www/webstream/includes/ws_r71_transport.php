<?php
declare(strict_types=1);

// R7.1: exceções de transporte administradas apenas na VPS WebStream.
// Não faz fallback, não aprende certificados e não aceita políticas vindas do browser.
function wsR71Policies(): array
{
    static $cached = null;
    if ($cached !== null) return $cached;
    $path = '/etc/webstream-r71-transport.json';
    clearstatcache(true,$path);
    if (is_link($path)) throw new RuntimeException('Arquivo de transporte R7.1 inválido.');
    if (!file_exists($path)) return $cached = [];
    $st = stat($path);
    if (!$st || !is_file($path) || $st['uid'] !== 0 || ($st['mode'] & 0022) || $st['size'] > 262144) {
        throw new RuntimeException('Política de transporte R7.1 deve ser protegida por root.');
    }
    $raw = file_get_contents($path);
    if ($raw === false) throw new RuntimeException('Política de transporte R7.1 indisponível.');
    $doc = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($doc) || ($doc['version'] ?? null) !== 1 || !is_array($doc['servers'] ?? null)) {
        throw new RuntimeException('Formato da política de transporte R7.1 inválido.');
    }
    return $cached = $doc['servers'];
}

function wsR71EndpointParts(string $endpoint): array
{
    $u=parse_url($endpoint);
    if (!$u || !in_array($u['scheme'] ?? '', ['http','https'],true) || empty($u['host'])
        || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment'])
        || preg_match('/[\x00-\x20\x7f\\\\]/',$endpoint)) {
        throw new RuntimeException('Endpoint de transporte R7.1 inválido.');
    }
    return $u;
}

function wsR71Identity(array $server,string $endpoint): array
{
    if (!isset($server['tenant_id'],$server['id'],$server['api_key_enc']) || (int)$server['tenant_id']<0
        || (int)$server['id']<1 || (string)$server['api_key_enc']==='') {
        throw new RuntimeException('Identidade do servidor R7.1 incompleta.');
    }
    return [
        'scope'=>(int)$server['tenant_id'].'/'.(int)$server['id'],
        'endpoint_sha256'=>hash('sha256',$endpoint),
        'canonical_sha256'=>hash('sha256',xuioneServerEndpoint($server)),
        'credential_sha256'=>hash_hmac('sha256',xuioneServerApiKey($server),PANEL_APP_SECRET),
        'proxy'=>(int)!empty($server['use_proxy']),
    ];
}

function wsR71PinValid(string $pin): bool
{
    if (!str_starts_with($pin,'sha256//')) return false;
    $b64=substr($pin,8);
    $raw=base64_decode($b64,true);
    return $raw!==false && strlen($raw)===32 && base64_encode($raw)===$b64;
}

// Browser consent is part of the tenant-scoped server row, not a global flag.
function wsR71HttpConsentDigest(array $s): string
{
    return hash_hmac('sha256',json_encode([
        (int)($s['tenant_id'] ?? -1),(string)($s['base_url'] ?? ''),
        (string)($s['api_endpoint'] ?? ''),xuioneServerApiKey($s),
        (int)!empty($s['use_proxy']),(int)($s['api_version'] ?? 0)
    ],JSON_THROW_ON_ERROR),PANEL_APP_SECRET);
}

function wsR71HttpConsentMatches(array $s): bool
{
    if (empty($s['renew_http_consent']) || !is_string($s['renew_http_consent']) || empty($s['api_key_enc']) || !empty($s['use_proxy'])) return false;
    try { return hash_equals(wsR71HttpConsentDigest($s),$s['renew_http_consent']); }
    catch (Throwable $e) { return false; }
}

// Pure resolver for tests. A custom entry must match all identity fields exactly.
function wsR71Resolve(array $server,string $endpoint,array $policies): array
{
    $u=wsR71EndpointParts($endpoint);
    $scope=(int)($server['tenant_id'] ?? -1).'/'.(int)($server['id'] ?? 0);
    if (!array_key_exists($scope,$policies)) {
        if ($u['scheme']==='https') return ['mode'=>'https-ca'];
        if (in_array($u['host'],['127.0.0.1','[::1]'],true) && empty($server['use_proxy'])) return ['mode'=>'loopback'];
        if ($u['scheme']==='http' && $endpoint===xuioneServerEndpoint($server) && wsR71HttpConsentMatches($server)) {
            return ['mode'=>'http-approved'];
        }
        throw new RuntimeException('HTTP sem criptografia: autorize este servidor no WebStream antes de homologar.');
    }
    $entry=$policies[$scope];
    $identity=wsR71Identity($server,$endpoint);
    if (!is_array($entry)) throw new RuntimeException('Política de transporte inválida.');
    foreach ($identity as $k=>$v) {
        if (($entry[$k] ?? null)!==$v) throw new RuntimeException('Identidade do transporte mudou; reautorize este servidor.');
    }
    $mode=$entry['mode'] ?? '';
    if ($mode==='https-pin' && $u['scheme']==='https' && empty($server['use_proxy'])
        && is_string($entry['pin'] ?? null) && wsR71PinValid($entry['pin'])) {
        return ['mode'=>$mode,'pin'=>$entry['pin']];
    }
    throw new RuntimeException('Política incompatível com protocolo, proxy ou identidade TLS.');
}

function wsR71Transport(array $server): array
{
    return wsR71Resolve($server,wsRenewTransportEndpoint($server),wsR71Policies());
}

function wsR71Binding(array $server): string
{
    return hash('sha256',json_encode([wsR71Identity($server,wsRenewTransportEndpoint($server)),wsR71Transport($server)],JSON_THROW_ON_ERROR));
}

// New modes change contract signatures; original HTTPS/loopback signatures remain stable.
function wsR71CustomBinding(array $server): array
{
    $p=wsR71Transport($server);
    return in_array($p['mode'],['http-approved','https-pin'],true) ? [wsR71Binding($server)] : [];
}

// Called only by explicit renewal GET/POST; all legacy callers retain their options.
function wsR71CurlOptions(string $endpoint,array $policy,bool $useProxy): array
{
    $u=wsR71EndpointParts($endpoint);
    $mode=$policy['mode'] ?? '';
    $options=[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
        CURLOPT_PROTOCOLS=>$u['scheme']==='https'?CURLPROTO_HTTPS:CURLPROTO_HTTP,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
    if (!$useProxy) $options[CURLOPT_PROXY]=''; // ignore ambient proxy variables
    if ($mode==='https-ca' && $u['scheme']==='https') return $options;
    if ($mode==='loopback' && $u['scheme']==='http' && !$useProxy
        && in_array($u['host'],['127.0.0.1','[::1]'],true)) return $options;
    if ($mode==='http-approved' && $u['scheme']==='http' && !$useProxy) return $options;
    if ($mode==='https-pin' && $u['scheme']==='https' && !$useProxy && is_string($policy['pin'] ?? null)
        && wsR71PinValid($policy['pin']) && defined('CURLOPT_PINNEDPUBLICKEY')) {
        // Alternative identity validation: exact, independently confirmed SPKI.
        // libcurl checks the pin during TLS before sending the HTTP request.
        // Never use these two options without a valid pin in the SAME handle.
        $options[CURLOPT_PINNEDPUBLICKEY]=$policy['pin'];
        $options[CURLOPT_SSL_VERIFYPEER]=false;
        $options[CURLOPT_SSL_VERIFYHOST]=0;
        $options[CURLOPT_SSLVERSION]=CURL_SSLVERSION_TLSv1_2;
        return $options;
    }
    throw new RuntimeException('Transporte R7.1 não autorizado ou cURL sem suporte à pinagem.');
}
