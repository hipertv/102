<?php
declare(strict_types=1);
/**
 * WebStream: staged release control. Only additive tables; tenant 0 previews,
 * all tenant owners see an approved release after publication.
 * Call ws7ReleaseEnabled('key', $user) at BOTH UI and API/server entry points.
 */
require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/ws_upgrade.php';

const WS7_RELEASE_KEY = 'ws7-unificado';

function ws7RolloutSchema(?PDO $connection = null): void
{
    $db = $connection ?? panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS ws7_release_control (
        release_key TEXT PRIMARY KEY,
        title TEXT NOT NULL,
        description TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'preview' CHECK(status IN ('preview','published')),
        ready INTEGER NOT NULL DEFAULT 0 CHECK(ready IN (0,1)),
        published_at INTEGER,
        published_by INTEGER,
        news_id INTEGER,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS ws7_release_audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        release_key TEXT NOT NULL,
        action TEXT NOT NULL CHECK(action IN ('mark_ready','publish','unpublish')),
        actor_id INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    )");
    $ins = $db->prepare("INSERT OR IGNORE INTO ws7_release_control
        (release_key,title,description,status,ready,created_at,updated_at)
        VALUES (:key,:title,:body,'preview',0,:created,:updated)");
    $ins->execute([
        ':key' => WS7_RELEASE_KEY,
        ':title' => 'Nova atualização do WebStream',
        ':body' => 'Novidades preparadas primeiro no painel principal, com publicação após aprovação.',
        ':created' => time(),
        ':updated' => time(),
    ]);
}

function ws7ReleaseRow(string $key = WS7_RELEASE_KEY, ?PDO $connection = null): ?array
{
    $db = $connection ?? panelDb();
    $q = $db->prepare('SELECT * FROM ws7_release_control WHERE release_key = :key LIMIT 1');
    $q->execute([':key'=>$key]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    return is_array($row)?$row:null;
}

/** Always fail closed if feature control is not yet installed. */
function ws7ReleaseEnabled(string $key = WS7_RELEASE_KEY, ?array $user = null): bool
{
    $user ??= function_exists('panelCurrentUser') ? panelCurrentUser(false) : null;
    if (!$user || (string)($user['account_type']??'') !== 'super_admin') return false;
    $tenant = function_exists('whiteLabelCurrentTenantId') ? (int)whiteLabelCurrentTenantId() : -1;
    if ($tenant < 0) return false;
    if ($tenant === 0) return true;
    try {
        $row=ws7ReleaseRow($key);
        return $row!==null && (string)$row['status']==='published';
    } catch (Throwable $e) {
        return false;
    }
}

function ws7RequireRelease(string $key = WS7_RELEASE_KEY, ?array $user = null): void
{
    if (!ws7ReleaseEnabled($key, $user)) {
        http_response_code(403);
        header('Cache-Control: no-store');
        exit('Este recurso ainda não foi publicado para seu painel.');
    }
}

/** Register each next upgrade as a PRIVATE preview; its installer owns the key. */
function ws7ReleaseRegister(string $key, string $title, string $description, ?PDO $connection = null): void
{
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,70}$/D', $key)) {
        throw new InvalidArgumentException('Chave de versão inválida.');
    }
    $db=$connection??panelDb();
    ws7RolloutSchema($db);
    $q=$db->prepare("INSERT OR IGNORE INTO ws7_release_control(release_key,title,description,status,ready,created_at,updated_at)
        VALUES(?,?,?,'preview',0,?,?)");
    $now=time();
    $q->execute([$key,$title,$description,$now,$now]);
}

function ws7ReleaseList(?PDO $connection = null): array
{
    $db=$connection??panelDb();
    return $db->query('SELECT * FROM ws7_release_control ORDER BY created_at DESC, release_key DESC')
        ->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Mark ready only after the complete release is installed & tested in tenant 0.
 * A future package installer must explicitly mark it ready; never auto-enable.
 */
function ws7ReleaseMarkReady(int $actorId, string $key = WS7_RELEASE_KEY, ?PDO $connection = null): void
{
    $db=$connection??panelDb();
    ws7RolloutSchema($db);
    $db->beginTransaction();
    try {
        $q=$db->prepare("UPDATE ws7_release_control SET ready=1,updated_at=:now WHERE release_key=:key AND status='preview'");
        $q->execute([':now'=>time(), ':key'=>$key]);
        if($q->rowCount()!==1) throw new RuntimeException('Atualização indisponível para validação.');
        $db->prepare('INSERT INTO ws7_release_audit(release_key,action,actor_id,created_at) VALUES(?,?,?,?)')
           ->execute([$key,'mark_ready',$actorId,time()]);
        $db->commit();
    } catch (Throwable $e) { if($db->inTransaction())$db->rollBack();throw $e; }
}

/** Atomic publish and notice, using existing WebStream announcement system. */
function ws7ReleasePublish(int $actorId, string $title, string $description, string $key = WS7_RELEASE_KEY, ?PDO $connection = null): void
{
    $title=trim($title);
    $description=trim($description);
    if ($actorId<1 || !preg_match('/^[a-z0-9][a-z0-9._-]{1,70}$/D', $key) || $title==='' || $description==='' || (function_exists('mb_strlen')?mb_strlen($title):strlen($title))>180 || (function_exists('mb_strlen')?mb_strlen($description):strlen($description))>2500) {
        throw new InvalidArgumentException('Informe um título e uma descrição válidos.');
    }
    $db=$connection??panelDb();
    ws7RolloutSchema($db);
    if ($connection===null) wsUpgradeSchema();
    $now=time();
    $db->beginTransaction();
    try {
        $row=ws7ReleaseRow($key,$db);
        if(!$row || (int)$row['ready']!==1 || $row['status']!=='preview') {
            throw new RuntimeException('O upgrade não está pronto ou já foi publicado.');
        }
        $upd=$db->prepare("UPDATE ws7_release_control SET status='published',title=:title,description=:body,
          published_at=:published,published_by=:by,updated_at=:updated WHERE release_key=:key AND status='preview' AND ready=1");
        $upd->execute([':title'=>$title,':body'=>$description,':published'=>$now,':updated'=>$now,':by'=>$actorId,':key'=>$key]);
        if($upd->rowCount()!==1) throw new RuntimeException('Publicação já realizada.');
        $news=$db->prepare('INSERT INTO ws_upgrade_news(title,body,published_at,active) VALUES(?,?,?,1)');
        $news->execute([$title,$description,$now]);
        $newsId=(int)$db->lastInsertId();
        $db->prepare('UPDATE ws7_release_control SET news_id=:id WHERE release_key=:key')
            ->execute([':id'=>$newsId, ':key'=>$key]);
        $db->prepare('INSERT INTO ws7_release_audit(release_key,action,actor_id,created_at) VALUES(?,?,?,?)')
           ->execute([$key,'publish',$actorId,$now]);
        $db->commit();
    } catch (Throwable $e) { if($db->inTransaction())$db->rollBack();throw $e; }
}

/** Reverts visibility only; it does not erase settings or restore binaries. */
function ws7ReleaseUnpublish(int $actorId, string $key = WS7_RELEASE_KEY, ?PDO $connection = null): void
{
    $db=$connection??panelDb();
    ws7RolloutSchema($db);
    $db->beginTransaction();
    try {
        $row=ws7ReleaseRow($key,$db);
        if(!$row || $row['status']!=='published')throw new RuntimeException('O recurso não está publicado.');
        $db->prepare("UPDATE ws7_release_control SET status='preview',ready=0,updated_at=:now WHERE release_key=:key")
            ->execute([':now'=>time(),':key'=>$key]);
        if((int)$row['news_id']>0){
            $db->prepare('UPDATE ws_upgrade_news SET active=0 WHERE id=:id')->execute([':id'=>(int)$row['news_id']]);
        }
        $db->prepare('INSERT INTO ws7_release_audit(release_key,action,actor_id,created_at) VALUES(?,?,?,?)')
           ->execute([$key,'unpublish',$actorId,time()]);
        $db->commit();
    } catch (Throwable $e) { if($db->inTransaction())$db->rollBack();throw $e; }
}
