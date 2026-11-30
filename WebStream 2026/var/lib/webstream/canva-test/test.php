<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$_SERVER['HTTP_HOST'] = 'webstream.com.br';
require_once '/var/www/webstream/includes/ws12_banner_sources.php';

function requestHttp(
    string $url,
    array $headers,
    ?array $payload = null,
    int $timeout = 30
): string {
    $handle = curl_init($url);
    $body = '';
    curl_setopt_array($handle, [
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_WRITEFUNCTION => static function($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 20 * 1024 * 1024) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($payload !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt(
            $handle,
            CURLOPT_POSTFIELDS,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );
    }
    $ok = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_errno($handle);
    curl_close($handle);
    if ($ok === false || $status !== 200) {
        throw new RuntimeException(
            'Consulta falhou: HTTP '.$status.', código de transporte '.$error
        );
    }
    return $body;
}

try {
    $global = wsR6Global();
    $allowed = json_decode(
        (string)($global['league_ids_json'] ?? '[]'), true
    ) ?: [];
    if (!in_array(71, array_map('intval', $allowed), true)) {
        throw new RuntimeException('Liga 71 não autorizada na configuração.');
    }

    $key = panelDecryptSecret((string)($global['api_key_enc'] ?? ''));
    if ($key === '') throw new RuntimeException('API-Football não configurada.');

    $zone = new DateTimeZone('America/Sao_Paulo');
    $today = new DateTimeImmutable('today', $zone);
    $query = http_build_query([
        'league' => 71,
        'season' => (int)$global['season'],
        'from' => $today->format('Y-m-d'),
        'to' => $today->modify('+7 days')->format('Y-m-d'),
        'timezone' => 'America/Sao_Paulo',
    ]);

    echo "Consultando jogos reais da Liga 71...\n";
    $raw = requestHttp(
        'https://v3.football.api-sports.io/fixtures?'.$query,
        ['x-apisports-key: '.$key, 'Accept: application/json']
    );
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!empty($data['errors'])) {
        throw new RuntimeException(
            'API-Football retornou erro. Verifique plano, cota e temporada.'
        );
    }

    $matches = array_values(array_filter(
        $data['response'] ?? [],
        static fn(array $match): bool =>
            ($match['fixture']['status']['short'] ?? '') === 'NS'
            && (int)($match['fixture']['timestamp'] ?? 0) > time()
    ));
    usort(
        $matches,
        static fn(array $a, array $b): int =>
            $a['fixture']['timestamp'] <=> $b['fixture']['timestamp']
    );
    if (!$matches) {
        echo "Nenhum jogo futuro encontrado nesse período. Nenhuma arte gerada.\n";
        exit(0);
    }

    $match = $matches[0];
    $home = (int)($match['teams']['home']['id'] ?? 0);
    $away = (int)($match['teams']['away']['id'] ?? 0);
    if ($home < 1 || $away < 1) {
        throw new RuntimeException('Jogo sem IDs válidos dos times.');
    }

    $date = (new DateTimeImmutable(
        '@'.(int)$match['fixture']['timestamp']
    ))->setTimezone($zone);

    $payload = [
        'model_id' => 1,
        'liga' => (string)($match['league']['name'] ?? 'Futebol'),
        'time_casa' => (string)$match['teams']['home']['name'],
        'time_visitante' => (string)$match['teams']['away']['name'],
        'horario' => $date->format('H:i'),
        'canais' => ' ',
        'escudo_casa_url' =>
            'https://media.api-sports.io/football/teams/'.$home.'.png',
        'escudo_visitante_url' =>
            'https://media.api-sports.io/football/teams/'.$away.'.png',
    ];

    $secret = trim((string)file_get_contents(
        '/etc/webstream-canva/internal.key'
    ));
    if ($secret === '' || preg_match('/[\r\n]/', $secret)) {
        throw new RuntimeException('Credencial interna inválida.');
    }

    echo 'Jogo: '.$payload['time_casa'].' × '.$payload['time_visitante']."\n";
    echo 'Data: '.$date->format('d/m/Y H:i')." — Brasília\n";
    echo "Gerando no Canva; esta etapa pode levar alguns minutos...\n";

    $png = requestHttp(
        'http://127.0.0.1:18775/api/internal/generate',
        [
            'X-Canva-Internal-Key: '.$secret,
            'Content-Type: application/json',
        ],
        $payload,
        300
    );

    if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        throw new RuntimeException('O Bridge não retornou um PNG.');
    }
    $dimensions = @getimagesizefromstring($png);
    if (!$dimensions || $dimensions[0] < 1 || $dimensions[1] < 1) {
        throw new RuntimeException('PNG retornado não pôde ser validado.');
    }

    $path = '/var/lib/webstream/canva-test/preview-'
        .date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.png';
    if (file_put_contents($path, $png, LOCK_EX) !== strlen($png)) {
        throw new RuntimeException('Não foi possível salvar a prévia.');
    }
    chmod($path, 0600);

    echo "ARTE CANVA GERADA E VALIDADA.\n";
    echo 'Dimensões: '.$dimensions[0].' × '.$dimensions[1]."\n";
    echo 'Arquivo: '.$path."\n";
    echo "Nenhuma mensagem foi enviada.\n";
} catch (Throwable $error) {
    fwrite(
        STDERR,
        "TESTE NÃO CONCLUÍDO: ".
        ($error instanceof RuntimeException
            ? $error->getMessage()
            : get_class($error))."\n"
    );
    exit(1);
}
