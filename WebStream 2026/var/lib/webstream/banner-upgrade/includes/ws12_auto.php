<?php
declare(strict_types=1);
require_once __DIR__.'/ws12_auto_sources.php';

function ws12AutoSvg(array $actor, string $kind, array $items): array {
    $escape = static fn($value): string =>
        htmlspecialchars((string)$value, ENT_QUOTES | ENT_XML1, 'UTF-8');

    $logo = wsR6FilePath($actor, $kind);
    $image = '';
    if ($logo) {
        $path = dirname(__DIR__).'/'.$logo;
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (
            in_array($mime, ['image/png','image/jpeg','image/webp'], true)
            && filesize($path) <= 5242880
        ) {
            $image = '<image x="920" y="45" width="100" height="90" '
                .'preserveAspectRatio="xMidYMid meet" href="data:'
                .$mime.';base64,'.base64_encode(
                    (string)file_get_contents($path)
                ).'"/>';
        }
    }

    $groups = array_chunk($items, 8);
    $pages = [];
    foreach ($groups as $page => $group) {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" '
            .'width="1080" height="1350" viewBox="0 0 1080 1350">'
            .'<rect width="1080" height="1350" fill="#102c63"/>'
            .'<text x="55" y="110" fill="white" font-size="40" '
            .'font-family="Arial" font-weight="bold">'
            .$escape(ws12AutoKinds()[$kind]).'</text>'.$image;

        foreach ($group as $index => $item) {
            $y = 195 + $index * 130;
            $title = wordwrap(
                wsR6Clip((string)($item['title'] ?? ''), 100),
                43, "\n", false
            );
            foreach (array_slice(explode("\n", $title), 0, 2) as $line => $text) {
                $svg .= '<text x="55" y="'.($y + $line * 34).'" '
                    .'fill="white" font-size="29" font-family="Arial">'
                    .$escape($text).'</text>';
            }
            $svg .= '<text x="55" y="'.($y + 77).'" fill="#bcd5ff" '
                .'font-size="21" font-family="Arial">'
                .$escape(wsR6Clip((string)($item['detail'] ?? ''), 76))
                .'</text>';
        }

        $pages[] = $svg
            .'<text x="55" y="1310" fill="#bcd5ff" font-size="20" '
            .'font-family="Arial">WebStream · Página '
            .($page + 1).'/'.count($groups).'</text></svg>';
    }
    return $pages;
}

function ws12AutoRefresh(array $actor, string $kind): array {
    ws12AutoValidateActor($actor);
    if (!isset(ws12AutoKinds()[$kind])) {
        throw new RuntimeException('Categoria automática inválida.');
    }

    $key = hash('sha256', json_encode([$actor, $kind]));
    $lock = fopen(dirname(__DIR__).'/data/ws-banner-'.$key.'.lock', 'c');
    if (!$lock) throw new RuntimeException('Não foi possível abrir a trava.');
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        throw new RuntimeException('Esta categoria já está sendo atualizada.');
    }

    try {
        $state = ws12AutoRead($actor, $kind);
        $config = json_decode($state['config_json'] ?? '{}', true) ?: [];

        // As consultas externas acontecem sem transação de escrita aberta.
        $result = ws12AutoFetch($actor, $kind, $config);
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE;
        $items = json_encode($result['items'], $flags);
        $svg = json_encode(
            ws12AutoSvg($actor, $kind, $result['items']), $flags
        );
        $changed = $items !== ($state['items_json'] ?? '')
            || $svg !== ($state['svg_json'] ?? '')
            || $result['notice'] !== ($state['notice'] ?? '');
        $now = time();
        $updated = $changed ? $now : (int)($state['updated_at'] ?? $now);

        $statement = panelDb()->prepare(
            "INSERT INTO ws12_auto
             (tenant_id,actor_type,actor_id,kind,items_json,svg_json,
              notice,checked_at,updated_at,error)
             VALUES(:tenant,:type,:actor,:kind,:items,:svg,
                    :notice,:checked,:updated,'')
             ON CONFLICT(tenant_id,actor_type,actor_id,kind)
             DO UPDATE SET
                items_json=excluded.items_json,
                svg_json=excluded.svg_json,
                notice=excluded.notice,
                checked_at=excluded.checked_at,
                updated_at=excluded.updated_at,
                error=''"
        );
        $statement->execute(wsR6Bind($actor) + [
            ':kind' => $kind,
            ':items' => $items,
            ':svg' => $svg,
            ':notice' => $result['notice'],
            ':checked' => $now,
            ':updated' => $updated,
        ]);

        return $result + [
            'kind' => $kind,
            'svgs' => json_decode($svg, true),
            'updated_at' => $updated,
            'checked_at' => $now,
        ];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function ws12AutoRun(): void {
    ws12AutoSchema();
    $statement = panelDb()->prepare(
        "SELECT tenant_id,actor_type,actor_id
         FROM ws_r6_profiles
         WHERE tenant_id=? AND actor_type='super_admin'"
    );
    $statement->execute([whiteLabelCurrentTenantId()]);
    $actors = $statement->fetchAll(PDO::FETCH_ASSOC);
    $statement->closeCursor();

    foreach ($actors as $actor) {
        if (!wsSaasOperationalAllowed()) return;

        foreach (ws12AutoKinds() as $kind => $label) {
            // Releitura para respeitar desativações feitas pelo cliente.
            $profile = wsR6Profile($actor);
            if (empty($profile['settings'][$kind]['enabled'])) continue;

            $state = ws12AutoRead($actor, $kind);
            if ((int)($state['checked_at'] ?? 0) > time() - 900) continue;

            try {
                ws12AutoRefresh($actor, $kind);
            } catch (Throwable $error) {
                // Preserva banners anteriores; não registra respostas privadas.
                $statement = panelDb()->prepare(
                    "INSERT INTO ws12_auto
                     (tenant_id,actor_type,actor_id,kind,checked_at,error)
                     VALUES(:tenant,:type,:actor,:kind,:now,:error)
                     ON CONFLICT(tenant_id,actor_type,actor_id,kind)
                     DO UPDATE SET
                        checked_at=excluded.checked_at,
                        error=excluded.error"
                );
                $statement->execute(wsR6Bind($actor) + [
                    ':kind' => $kind,
                    ':now' => time(),
                    ':error' => 'Atualização não concluída. Confira a fonte '
                        .'selecionada em Gerar agora. Nova tentativa em 15 minutos.',
                ]);
                fwrite(STDERR, 'Banners: categoria '.$kind
                    .' não atualizada ('.get_class($error).')'.PHP_EOL);
            }
        }
    }
}
