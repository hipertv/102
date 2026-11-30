<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';

function panelTrialBlockerEnsureSchema(): void
{
    static $done = false;
    if ($done) return;

    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS trial_block_rules (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        reason TEXT NOT NULL DEFAULT '',
        block_from TEXT NOT NULL,
        block_until TEXT NOT NULL,
        created_by_type TEXT NOT NULL DEFAULT '',
        created_by_id INTEGER NOT NULL DEFAULT 0,
        created_by_username TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_trial_block_window ON trial_block_rules(block_from, block_until, id)");
    $done = true;
}

function panelTrialBlockerNow(): string
{
    return date('Y-m-d H:i:s');
}

function panelTrialBlockerActiveRule(): ?array
{
    panelTrialBlockerEnsureSchema();
    $now = panelTrialBlockerNow();
    $st = panelDb()->prepare("SELECT * FROM trial_block_rules
        WHERE block_from <= :now AND block_until >= :now
        ORDER BY block_until ASC, id ASC
        LIMIT 1");
    $st->execute([':now'=>$now]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

function panelTrialBlockerIsActive(): bool
{
    return panelTrialBlockerActiveRule() !== null;
}

function panelTrialBlockerStatus(array $rule): string
{
    $now = panelTrialBlockerNow();
    $from = (string)($rule['block_from'] ?? '');
    $until = (string)($rule['block_until'] ?? '');
    if ($from !== '' && $from > $now) return 'scheduled';
    if ($until !== '' && $until < $now) return 'expired';
    return 'active';
}

function panelTrialBlockerMessage(?array $rule = null): string
{
    $rule ??= panelTrialBlockerActiveRule();
    if (!$rule) return '';

    $untilRaw = trim((string)($rule['block_until'] ?? ''));
    $until = $untilRaw;
    if ($untilRaw !== '') {
        $ts = strtotime($untilRaw);
        if ($ts !== false) $until = date('d/m/Y H:i', $ts);
    }
    $reason = trim((string)($rule['reason'] ?? ''));

    $message = 'A geração de testes está temporariamente bloqueada em todo o painel';
    if ($until !== '') $message .= ' até ' . $until;
    $message .= '.';
    if ($reason !== '') $message .= ' Motivo: ' . $reason;
    return $message;
}

function panelTrialBlockerAssertGenerationAllowed(): void
{
    $rule = panelTrialBlockerActiveRule();
    if ($rule) {
        throw new RuntimeException(panelTrialBlockerMessage($rule));
    }
}

function panelTrialBlockerRows(string $search = ''): array
{
    panelTrialBlockerEnsureSchema();
    $search = trim($search);
    if ($search === '') {
        return panelDb()->query("SELECT * FROM trial_block_rules ORDER BY block_from DESC, id DESC")->fetchAll() ?: [];
    }
    $st = panelDb()->prepare("SELECT * FROM trial_block_rules
        WHERE reason LIKE :q OR created_by_username LIKE :q
        ORDER BY block_from DESC, id DESC");
    $st->execute([':q'=>'%' . $search . '%']);
    return $st->fetchAll() ?: [];
}

function panelTrialBlockerCanManageRule(array $user, array $rule): bool
{
    if (panelIsSuperAdmin($user)) return true;
    if (!panelUserCan('trial_blocker.create', $user)) return false;
    return (string)($rule['created_by_type'] ?? '') === 'reseller'
        && (int)($rule['created_by_id'] ?? 0) === (int)($user['account_id'] ?? 0);
}
