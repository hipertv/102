<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';

function panelEnsureNoticesSchema(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS panel_notices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        body_html TEXT NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        placement TEXT NOT NULL DEFAULT 'list',
        color TEXT NOT NULL DEFAULT 'blue',
        visible_from TEXT NOT NULL,
        visible_until TEXT NOT NULL,
        created_by_type TEXT NOT NULL DEFAULT 'super_admin',
        created_by_id INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_panel_notices_visibility ON panel_notices(visible_from, visible_until)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_panel_notices_placement_order ON panel_notices(placement, sort_order, id)");

    $done = true;
}

function panelNoticePlacementLabel(string $placement): string
{
    return match ($placement) {
        'panel' => 'Painel',
        'both' => 'Lista de Avisos e Painel',
        default => 'Lista de Avisos',
    };
}

function panelNoticeColorLabel(string $color): string
{
    return match ($color) {
        'red' => 'Vermelho',
        'green' => 'Verde',
        'yellow' => 'Amarelo',
        'purple' => 'Roxo',
        'gray' => 'Cinza',
        default => 'Azul',
    };
}

function panelNoticeNormalizeDateTime(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        throw new InvalidArgumentException('Informe a data e hora de visibilidade.');
    }

    $value = str_replace('T', ' ', $value);
    try {
        $date = new DateTimeImmutable($value);
    } catch (Throwable $e) {
        throw new InvalidArgumentException('Data de visibilidade inválida.');
    }

    return $date->format('Y-m-d H:i:s');
}

function panelNoticeDateInput(string $value): string
{
    if (trim($value) === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($value))->format('Y-m-d\TH:i');
    } catch (Throwable $e) {
        return '';
    }
}

function panelNoticeDateDisplay(string $value): string
{
    try {
        return (new DateTimeImmutable($value))->format('d/m/Y, H:i:s');
    } catch (Throwable $e) {
        return $value;
    }
}

/**
 * O editor é exclusivo do Super Admin, mas ainda removemos tags e atributos
 * perigosos antes de salvar o conteúdo no banco.
 */
function panelNoticeSanitizeHtml(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $allowed = '<p><br><b><strong><i><em><u><s><ul><ol><li><a><span><h1><h2><h3><h4><blockquote><code>';
    $html = strip_tags($html, $allowed);
    $html = preg_replace('/\s(on[a-z]+|style|class|id)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
    $html = preg_replace_callback('/<a\b([^>]*)>/i', static function (array $m): string {
        $attrs = $m[1] ?? '';
        $href = '';
        if (preg_match('/href\s*=\s*["\']([^"\']+)["\']/i', $attrs, $hm)) {
            $candidate = trim((string)$hm[1]);
            if (preg_match('#^(https?://|mailto:|tel:)#i', $candidate)) {
                $href = htmlspecialchars($candidate, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        return $href !== ''
            ? '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">'
            : '<a>';
    }, $html) ?? $html;

    return trim($html);
}

function panelNoticeActiveRows(string $location = 'list', int $limit = 100): array
{
    panelEnsureNoticesSchema();
    $db = panelDb();
    $limit = max(1, min(200, $limit));
    $now = date('Y-m-d H:i:s');

    $placements = $location === 'panel'
        ? ['panel', 'both']
        : ['list', 'both'];

    $sql = "SELECT * FROM panel_notices
            WHERE datetime(visible_from) <= datetime(:now1)
              AND datetime(visible_until) >= datetime(:now2)
              AND placement IN (:p1, :p2)
            ORDER BY sort_order ASC, id DESC
            LIMIT :limit";
    $st = $db->prepare($sql);
    $st->bindValue(':now1', $now);
    $st->bindValue(':now2', $now);
    $st->bindValue(':p1', $placements[0]);
    $st->bindValue(':p2', $placements[1]);
    $st->bindValue(':limit', $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll() ?: [];
}

function panelNoticeActiveCount(string $location = 'list'): int
{
    panelEnsureNoticesSchema();
    $db = panelDb();
    $now = date('Y-m-d H:i:s');
    $placements = $location === 'panel'
        ? ['panel', 'both']
        : ['list', 'both'];
    $st = $db->prepare("SELECT COUNT(*) FROM panel_notices
        WHERE datetime(visible_from) <= datetime(:now1)
          AND datetime(visible_until) >= datetime(:now2)
          AND placement IN (:p1,:p2)");
    $st->execute([
        ':now1' => $now,
        ':now2' => $now,
        ':p1' => $placements[0],
        ':p2' => $placements[1],
    ]);
    return (int)$st->fetchColumn();
}
