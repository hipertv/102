<?php
declare(strict_types=1);

require_once __DIR__.'/ws12_banner_sources.php';

function ws12AutoKinds(): array {
    return [
        'jogos' => 'Jogos do Dia',
        'tabela' => 'Tabela de Pontuação',
        'placar' => 'Placar do Dia',
        'filmes_series' => 'Filmes e Séries',
    ];
}

function ws12AutoValidateActor(array $actor): void {
    if (
        (int)($actor['tenant_id'] ?? -1) !== whiteLabelCurrentTenantId()
        || ($actor['actor_type'] ?? '') !== 'super_admin'
        || (int)($actor['actor_id'] ?? 0) < 1
    ) {
        throw new RuntimeException('Conta não autorizada para gerar banners.');
    }
}

function ws12AutoSchema(): void {
    static $ready = false;
    if ($ready) return;

    wsR6Schema();
    panelDb()->exec(
        "CREATE TABLE IF NOT EXISTS ws12_auto (
            tenant_id INTEGER NOT NULL,
            actor_type TEXT NOT NULL,
            actor_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            config_json TEXT NOT NULL DEFAULT '{}',
            items_json TEXT NOT NULL DEFAULT '[]',
            svg_json TEXT NOT NULL DEFAULT '[]',
            notice TEXT NOT NULL DEFAULT '',
            checked_at INTEGER NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL DEFAULT 0,
            error TEXT NOT NULL DEFAULT '',
            PRIMARY KEY(tenant_id,actor_type,actor_id,kind)
        )"
    );
    $ready = true;
}

function ws12AutoRead(array $actor, string $kind): array {
    ws12AutoValidateActor($actor);
    if (!isset(ws12AutoKinds()[$kind])) {
        throw new RuntimeException('Categoria automática inválida.');
    }
    ws12AutoSchema();
    $statement = panelDb()->prepare(
        'SELECT * FROM ws12_auto
         WHERE tenant_id=:tenant AND actor_type=:type
         AND actor_id=:actor AND kind=:kind'
    );
    $statement->execute(wsR6Bind($actor) + [':kind' => $kind]);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
}

function ws12AutoConfig(array $actor, string $kind, array $input): void {
    ws12AutoValidateActor($actor);
    if (!isset(ws12AutoKinds()[$kind])) {
        throw new RuntimeException('Categoria automática inválida.');
    }

    $config = [
        'limit' => max(1, min(40, (int)($input['limit'] ?? 10))),
        'league' => (int)($input['league'] ?? 0),
        'server' => (int)($input['server'] ?? 0),
        'media' => (string)($input['media'] ?? 'ambos'),
    ];

    if ($kind === 'filmes_series') {
        if (!in_array($config['media'], ['filmes','series','ambos'], true)) {
            throw new RuntimeException('Tipo de catálogo inválido.');
        }
        $ids = array_map(
            static fn(array $server): int => (int)$server['id'],
            ws12Servers()
        );
        if (!in_array($config['server'], $ids, true)) {
            throw new RuntimeException('Selecione um servidor deste painel.');
        }
    } else {
        $global = wsR6Global();
        $allowed = json_decode(
            (string)($global['league_ids_json'] ?? '[]'), true
        ) ?: [];
        if (!in_array($config['league'], array_map('intval', $allowed), true)) {
            throw new RuntimeException('Selecione uma liga autorizada.');
        }
    }

    ws12AutoSchema();
    $statement = panelDb()->prepare(
        "INSERT INTO ws12_auto
         (tenant_id,actor_type,actor_id,kind,config_json)
         VALUES(:tenant,:type,:actor,:kind,:config)
         ON CONFLICT(tenant_id,actor_type,actor_id,kind)
         DO UPDATE SET config_json=excluded.config_json,checked_at=0"
    );
    $statement->execute(wsR6Bind($actor) + [
        ':kind' => $kind,
        ':config' => json_encode($config, JSON_THROW_ON_ERROR),
    ]);
}

function ws12AutoFetch(
    array $actor,
    string $kind,
    array $config
): array {
    ws12AutoValidateActor($actor);
    if (!isset(ws12AutoKinds()[$kind])) {
        throw new RuntimeException('Categoria automática inválida.');
    }

    $limit = max(1, min(40, (int)($config['limit'] ?? 10)));
    $notice = '';

    if ($kind === 'filmes_series') {
        $server = (int)($config['server'] ?? 0);
        if (!$server) {
            $servers = ws12Servers();
            if (count($servers) !== 1) {
                throw new RuntimeException(
                    'Selecione o servidor no gerador e clique em Gerar agora.'
                );
            }
            $server = (int)$servers[0]['id'];
        }

        $media = (string)($config['media'] ?? 'ambos');
        if (!in_array($media, ['filmes','series','ambos'], true)) {
            throw new RuntimeException('Tipo de catálogo inválido.');
        }

        $items = [];
        foreach ($media === 'ambos' ? ['filmes','series'] : [$media] as $type) {
            $items = array_merge(
                $items,
                ws12XuiCatalog($server, $limit, $type)
            );
        }
        usort($items, static function(array $a, array $b): int {
            return (($b['added'] ?? 0) <=> ($a['added'] ?? 0))
                ?: strcmp((string)$a['title'], (string)$b['title']);
        });
        $notice = 'Catálogo consultado no XUI.ONE.';
        if ($items && !array_filter(
            $items,
            static fn(array $item): bool => !empty($item['added'])
        )) {
            $notice .= ' O servidor não informou datas de inclusão; '
                .'a ordem não confirma quais títulos são novidades.';
        }
    } else {
        $global = wsR6Global();
        $allowed = json_decode(
            (string)($global['league_ids_json'] ?? '[]'), true
        ) ?: [];
        $league = (int)($config['league'] ?? 0);
        if (!$league) {
            if (count($allowed) !== 1) {
                throw new RuntimeException(
                    'Selecione a liga no gerador e clique em Gerar agora.'
                );
            }
            $league = (int)$allowed[0];
        }

        $zone = new DateTimeZone(
            (string)($global['timezone'] ?: 'America/Sao_Paulo')
        );
        $today = (new DateTimeImmutable('now', $zone))->format('Y-m-d');
        $items = ws12Football(
            $kind, $league, (int)$global['season'], $today
        );
        $notice = 'API-Football · Liga '.$league.' · '.$today;
    }

    return [
        'items' => array_slice($items, 0, $limit),
        'notice' => $notice,
    ];
}
