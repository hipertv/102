<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/resellers.php';

function panelEnsureSupportSchema(): void
{
    static $done = false;
    if ($done) return;
    panelEnsureResellersSchema();
    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS support_threads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        reseller_id INTEGER NOT NULL UNIQUE,
        status TEXT NOT NULL DEFAULT 'waiting',
        admin_last_read_at TEXT,
        reseller_last_read_at TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        FOREIGN KEY(reseller_id) REFERENCES resellers(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS support_messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        thread_id INTEGER NOT NULL,
        sender_type TEXT NOT NULL,
        sender_account_id INTEGER NOT NULL DEFAULT 0,
        body TEXT NOT NULL,
        created_at TEXT NOT NULL,
        FOREIGN KEY(thread_id) REFERENCES support_threads(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_support_threads_status ON support_threads(status,updated_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_support_messages_thread ON support_messages(thread_id,id)');
    $done = true;
}

function panelSupportThreadForReseller(int $resellerId, bool $create = true): ?array
{
    if ($resellerId <= 0) return null;
    panelEnsureSupportSchema();
    $db = panelDb();
    $st = $db->prepare('SELECT * FROM support_threads WHERE reseller_id=:id LIMIT 1');
    $st->execute([':id'=>$resellerId]);
    $row = $st->fetch();
    if ($row || !$create) return $row ?: null;
    $now = date('Y-m-d H:i:s');
    $st = $db->prepare("INSERT INTO support_threads(reseller_id,status,created_at,updated_at) VALUES(:id,'waiting',:created,:updated)");
    $st->execute([':id'=>$resellerId, ':created'=>$now, ':updated'=>$now]);
    $st = $db->prepare('SELECT * FROM support_threads WHERE id=:id');
    $st->execute([':id'=>(int)$db->lastInsertId()]);
    return $st->fetch() ?: null;
}

function panelSupportCanAccessThread(array $thread, ?array $user = null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user) return false;
    if (panelIsSuperAdmin($user)) return true;
    return (string)$user['account_type'] === 'reseller' && (int)$thread['reseller_id'] === (int)$user['account_id'];
}

function panelSupportUnreadCount(?array $user = null): int
{
    $user ??= panelCurrentUser(false);
    if (!$user) return 0;
    panelEnsureSupportSchema();
    $db = panelDb();
    if (panelIsSuperAdmin($user)) {
        $sql = "SELECT COUNT(*) FROM support_messages m
                INNER JOIN support_threads t ON t.id=m.thread_id
                WHERE m.sender_type='reseller'
                  AND datetime(m.created_at)>datetime(COALESCE(t.admin_last_read_at,'1970-01-01 00:00:00'))";
        return (int)$db->query($sql)->fetchColumn();
    }
    if ((string)$user['account_type'] !== 'reseller') return 0;
    $st = $db->prepare("SELECT COUNT(*) FROM support_messages m
        INNER JOIN support_threads t ON t.id=m.thread_id
        WHERE t.reseller_id=:rid AND m.sender_type='super_admin'
          AND datetime(m.created_at)>datetime(COALESCE(t.reseller_last_read_at,'1970-01-01 00:00:00'))");
    $st->execute([':rid'=>(int)$user['account_id']]);
    return (int)$st->fetchColumn();
}

function panelSupportMarkRead(int $threadId, ?array $user = null): void
{
    $user ??= panelCurrentUser(false);
    if (!$user) return;
    panelEnsureSupportSchema();
    $db = panelDb();
    $st = $db->prepare('SELECT * FROM support_threads WHERE id=:id LIMIT 1');
    $st->execute([':id'=>$threadId]);
    $thread = $st->fetch();
    if (!$thread || !panelSupportCanAccessThread($thread, $user)) return;
    $column = panelIsSuperAdmin($user) ? 'admin_last_read_at' : 'reseller_last_read_at';
    $db->prepare("UPDATE support_threads SET {$column}=:now WHERE id=:id")->execute([':now'=>date('Y-m-d H:i:s'), ':id'=>$threadId]);
}

function panelSupportMessages(int $threadId, ?array $user = null): array
{
    $user ??= panelCurrentUser(false);
    if (!$user) return [];
    panelEnsureSupportSchema();
    $db = panelDb();
    $st = $db->prepare('SELECT * FROM support_threads WHERE id=:id LIMIT 1');
    $st->execute([':id'=>$threadId]);
    $thread = $st->fetch();
    if (!$thread || !panelSupportCanAccessThread($thread, $user)) throw new RuntimeException('Conversa não encontrada.');
    panelSupportMarkRead($threadId, $user);
    $st = $db->prepare('SELECT id,sender_type,sender_account_id,body,created_at FROM support_messages WHERE thread_id=:id ORDER BY id ASC');
    $st->execute([':id'=>$threadId]);
    return $st->fetchAll() ?: [];
}

function panelSupportSendMessage(int $threadId, string $body, ?array $user = null): int
{
    $user ??= panelCurrentUser(false);
    if (!$user) throw new RuntimeException('Sessão inválida.');
    panelEnsureSupportSchema();
    $body = trim($body);
    if ($body === '') throw new InvalidArgumentException('Digite uma mensagem.');
    $bodyLength = function_exists('mb_strlen') ? mb_strlen($body, 'UTF-8') : strlen($body);
    if ($bodyLength > 5000) throw new InvalidArgumentException('A mensagem pode ter no máximo 5.000 caracteres.');

    $db = panelDb();
    $st = $db->prepare('SELECT * FROM support_threads WHERE id=:id LIMIT 1');
    $st->execute([':id'=>$threadId]);
    $thread = $st->fetch();
    if (!$thread || !panelSupportCanAccessThread($thread, $user)) throw new RuntimeException('Conversa não encontrada.');
    if (!panelIsSuperAdmin($user) && (string)$thread['status'] === 'blocked') throw new RuntimeException('Este atendimento está bloqueado.');

    $sender = panelIsSuperAdmin($user) ? 'super_admin' : 'reseller';
    $now = date('Y-m-d H:i:s');
    $db->beginTransaction();
    try {
        $st = $db->prepare('INSERT INTO support_messages(thread_id,sender_type,sender_account_id,body,created_at) VALUES(:thread,:sender,:account,:body,:created)');
        $st->execute([':thread'=>$threadId, ':sender'=>$sender, ':account'=>(int)$user['account_id'], ':body'=>$body, ':created'=>$now]);
        $status = $sender === 'reseller' ? 'waiting' : 'answered';
        $readColumn = $sender === 'reseller' ? 'reseller_last_read_at' : 'admin_last_read_at';
        $db->prepare("UPDATE support_threads SET status=:status,{$readColumn}=:read,updated_at=:updated WHERE id=:id")
            ->execute([':status'=>$status, ':read'=>$now, ':updated'=>$now, ':id'=>$threadId]);
        $id = (int)$db->lastInsertId();
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function panelSupportAdminThreads(string $q = '', string $status = ''): array
{
    $user = panelCurrentUser(false);
    if (!$user || !panelIsSuperAdmin($user)) throw new RuntimeException('Acesso restrito.');
    panelEnsureSupportSchema();
    $where = [];
    $params = [];
    if ($q !== '') {
        $where[] = '(r.username LIKE :q OR r.customer_name LIKE :q OR r.email LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }
    if (in_array($status, ['waiting','answered','archived','blocked'], true)) {
        $where[] = 't.status=:status';
        $params[':status'] = $status;
    }
    $sql = "SELECT t.*,r.username,r.customer_name,r.email,
            (SELECT body FROM support_messages sm WHERE sm.thread_id=t.id ORDER BY sm.id DESC LIMIT 1) AS last_message,
            (SELECT created_at FROM support_messages sm WHERE sm.thread_id=t.id ORDER BY sm.id DESC LIMIT 1) AS last_message_at,
            (SELECT COUNT(*) FROM support_messages sm WHERE sm.thread_id=t.id AND sm.sender_type='reseller'
             AND datetime(sm.created_at)>datetime(COALESCE(t.admin_last_read_at,'1970-01-01 00:00:00'))) AS unread_count
            FROM support_threads t INNER JOIN resellers r ON r.id=t.reseller_id";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY CASE WHEN t.status=\'waiting\' THEN 0 ELSE 1 END, datetime(t.updated_at) DESC, t.id DESC';
    $st = panelDb()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll() ?: [];
}

function panelSupportAdminSetStatus(int $threadId, string $status): void
{
    $user = panelCurrentUser(false);
    if (!$user || !panelIsSuperAdmin($user)) throw new RuntimeException('Somente o Super Admin pode executar esta ação.');
    if (!in_array($status, ['waiting','answered','archived','blocked'], true)) throw new InvalidArgumentException('Situação inválida.');
    panelEnsureSupportSchema();
    $st = panelDb()->prepare('UPDATE support_threads SET status=:status,updated_at=:updated WHERE id=:id');
    $st->execute([':status'=>$status, ':updated'=>date('Y-m-d H:i:s'), ':id'=>$threadId]);
    if (!$st->rowCount()) throw new RuntimeException('Ticket não encontrado.');
}

function panelSupportDeleteAll(): void
{
    $user = panelCurrentUser(false);
    if (!$user || !panelIsSuperAdmin($user)) throw new RuntimeException('Somente o Super Admin pode excluir os tickets.');
    panelEnsureSupportSchema();
    $db = panelDb();
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM support_messages');
        $db->exec('DELETE FROM support_threads');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
