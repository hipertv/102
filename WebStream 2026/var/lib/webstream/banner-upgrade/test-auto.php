<?php
declare(strict_types=1);

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('FALHOU: '.$message);
    echo 'OK: '.$message.PHP_EOL;
}

function panelDb(): PDO {
    static $db;
    if (!$db) {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    return $db;
}
function whiteLabelCurrentTenantId(): int { return 7; }
function wsR6Schema(): void {}
function wsR6Bind(array $actor): array {
    return [
        ':tenant'=>$actor['tenant_id'],
        ':type'=>$actor['actor_type'],
        ':actor'=>$actor['actor_id'],
    ];
}
function wsR6FilePath(array $actor, string $kind): ?string { return null; }
function wsR6Clip(string $value, int $limit): string {
    return function_exists('mb_substr')
        ? mb_substr($value, 0, $limit, 'UTF-8')
        : substr($value, 0, $limit);
}
function ws12Servers(): array {
    return [['id'=>21, 'name'=>'Servidor de teste']];
}
function wsR6Global(): array {
    return [
        'league_ids_json'=>'[71]',
        'season'=>2026,
        'timezone'=>'America/Sao_Paulo',
    ];
}
function ws12XuiCatalog(int $server, int $limit, string $media): array {
    return [[
        'id'=>$media,
        'title'=>'Conteúdo de teste '.$media,
        'detail'=>$media,
        'added'=>100,
    ]];
}
function ws12Football(
    string $kind, int $league, int $season, string $date
): array {
    return [[
        'id'=>'1',
        'title'=>'Time A × Time B',
        'detail'=>$date,
    ]];
}

foreach (['ws12_auto_sources.php','ws12_auto.php'] as $file) {
    $code = file_get_contents(__DIR__.'/includes/'.$file);
    if ($code === false) throw new RuntimeException('Arquivo ausente: '.$file);
    $code = preg_replace('/^<\?php\s*/', '', $code, 1);
    // O teste usa exclusivamente as funções simuladas acima.
    $code = preg_replace('/^require_once[^\r\n]*;\s*$/m', '', $code);
    eval($code);
}

$actor = ['tenant_id'=>7,'actor_type'=>'super_admin','actor_id'=>10];

ws12AutoSchema();
ws12AutoConfig($actor, 'jogos', ['league'=>71,'limit'=>10]);
$state = ws12AutoRead($actor, 'jogos');
check(
    (json_decode($state['config_json'], true)['league'] ?? 0) === 71,
    'Configuração da liga salva'
);

$other = $actor;
$other['actor_id'] = 11;
check(ws12AutoRead($other, 'jogos') === [], 'Separação entre contas');

$foreign = $actor;
$foreign['tenant_id'] = 8;
$blocked = false;
try {
    ws12AutoRead($foreign, 'jogos');
} catch (RuntimeException $error) {
    $blocked = true;
}
check($blocked, 'Outro painel bloqueado');

$blocked = false;
try {
    ws12AutoConfig($actor, 'filmes_series', ['server'=>999]);
} catch (RuntimeException $error) {
    $blocked = true;
}
check($blocked, 'Servidor não autorizado bloqueado');

$result = ws12AutoFetch($actor, 'jogos', ['league'=>71]);
check(count($result['items']) === 1, 'Consulta simulada de jogos');

$result = ws12AutoFetch($actor, 'tabela', ['league'=>71]);
check(count($result['items']) === 1, 'Consulta simulada de pontuação');

$result = ws12AutoFetch(
    $actor, 'filmes_series', ['server'=>21,'media'=>'ambos']
);
check(count($result['items']) === 2, 'Consulta simulada de filmes e séries');

$items = array_fill(0, 9, [
    'title'=>'Teste <script> & "texto"',
    'detail'=>'Dados de teste',
]);
$pages = ws12AutoSvg($actor, 'jogos', $items);
check(count($pages) === 2, 'Paginação das artes');
check(
    !str_contains($pages[0], '<script>')
    && str_contains($pages[0], '&lt;script&gt;'),
    'Texto da arte escapado'
);
check(!isset(ws12AutoKinds()['ufc']), 'UFC fora da automação');

echo "TESTES EM MEMÓRIA CONCLUÍDOS. Banco de produção não acessado.".PHP_EOL;
