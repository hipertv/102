<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/resellers.php';
require_once __DIR__ . '/client_ownership.php';

function panelEnsureMonthlySchema(): void
{
    static $done=false;
    if ($done) return;
    panelEnsureResellersSchema();
    $db=panelDb();

    $cols=[];
    foreach ($db->query('PRAGMA table_info(resellers)')->fetchAll() ?: [] as $c) $cols[(string)$c['name']]=true;
    if (!isset($cols['monthly_plan_id'])) $db->exec("ALTER TABLE resellers ADD COLUMN monthly_plan_id INTEGER NOT NULL DEFAULT 0");
    if (!isset($cols['monthly_renewal_day'])) $db->exec("ALTER TABLE resellers ADD COLUMN monthly_renewal_day INTEGER NOT NULL DEFAULT 0");
    if (!isset($cols['reload_mode'])) $db->exec("ALTER TABLE resellers ADD COLUMN reload_mode TEXT NOT NULL DEFAULT 'difference'");

    $db->exec("CREATE TABLE IF NOT EXISTS monthly_plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_account_type TEXT NOT NULL,
        owner_account_id INTEGER NOT NULL DEFAULT 0,
        name TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'active',
        plan_type TEXT NOT NULL DEFAULT 'connection',
        value REAL NOT NULL DEFAULT 0,
        min_connections INTEGER NOT NULL DEFAULT 0,
        max_connections INTEGER NOT NULL DEFAULT 0,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_monthly_plans_owner ON monthly_plans(owner_account_type,owner_account_id,status,sort_order,id)");

    $db->exec("CREATE TABLE IF NOT EXISTS monthly_renewal_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        reseller_id INTEGER NOT NULL,
        actor_account_type TEXT NOT NULL,
        actor_account_id INTEGER NOT NULL DEFAULT 0,
        old_due_date TEXT NOT NULL DEFAULT '',
        new_due_date TEXT NOT NULL DEFAULT '',
        old_credits REAL NOT NULL DEFAULT 0,
        new_credits REAL NOT NULL DEFAULT 0,
        amount REAL NOT NULL DEFAULT 0,
        connections INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_monthly_renewal_reseller ON monthly_renewal_log(reseller_id,created_at)");

    $db->exec("CREATE TABLE IF NOT EXISTS monthly_reminders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        sender_account_type TEXT NOT NULL,
        sender_account_id INTEGER NOT NULL DEFAULT 0,
        message TEXT NOT NULL,
        due_date TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS monthly_reminder_recipients (
        reminder_id INTEGER NOT NULL,
        reseller_id INTEGER NOT NULL,
        read_at TEXT,
        created_at TEXT NOT NULL,
        PRIMARY KEY(reminder_id,reseller_id),
        FOREIGN KEY(reminder_id) REFERENCES monthly_reminders(id) ON DELETE CASCADE,
        FOREIGN KEY(reseller_id) REFERENCES resellers(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_monthly_reminder_unread ON monthly_reminder_recipients(reseller_id,read_at,reminder_id)");
    $done=true;
}

function panelMonthlyOwnerKey(?array $user=null): array
{
    $user ??= panelCurrentUser(false) ?: [];
    return [
        panelIsSuperAdmin($user) ? 'super_admin' : 'reseller',
        panelIsSuperAdmin($user) ? 0 : (int)($user['account_id'] ?? 0),
    ];
}

function panelMonthlyScopeRows(?array $user=null, bool $includeSelf=false): array
{
    panelEnsureMonthlySchema();
    $user ??= panelCurrentUser(false);
    if (!$user) return [];
    $db=panelDb();
    if (panelIsSuperAdmin($user)) {
        return $db->query("WITH RECURSIVE tree(id,username,master_reseller_id,depth,path) AS (
            SELECT id,username,master_reseller_id,1,','||id||',' FROM resellers WHERE master_reseller_id IS NULL
            UNION ALL
            SELECT r.id,r.username,r.master_reseller_id,t.depth+1,t.path||r.id||','
            FROM resellers r JOIN tree t ON r.master_reseller_id=t.id
            WHERE instr(t.path,','||r.id||',')=0
        ) SELECT id,username,master_reseller_id,depth FROM tree ORDER BY depth,username")->fetchAll() ?: [];
    }
    $root=(int)($user['account_id'] ?? 0);
    if ($root<=0) return [];
    $sql="WITH RECURSIVE tree(id,username,master_reseller_id,depth,path) AS (
        SELECT id,username,master_reseller_id,0,','||id||',' FROM resellers WHERE id=:root
        UNION ALL
        SELECT r.id,r.username,r.master_reseller_id,t.depth+1,t.path||r.id||','
        FROM resellers r JOIN tree t ON r.master_reseller_id=t.id
        WHERE instr(t.path,','||r.id||',')=0
    ) SELECT id,username,master_reseller_id,depth FROM tree";
    if (!$includeSelf) $sql.=' WHERE id<>:root2';
    $sql.=' ORDER BY depth,username';
    $st=$db->prepare($sql); $st->bindValue(':root',$root,PDO::PARAM_INT); if(!$includeSelf)$st->bindValue(':root2',$root,PDO::PARAM_INT); $st->execute();
    return $st->fetchAll() ?: [];
}

function panelMonthlyScopeIds(?array $user=null, bool $includeSelf=false): array
{
    return array_values(array_map(static fn(array $r):int=>(int)$r['id'], panelMonthlyScopeRows($user,$includeSelf)));
}

function panelMonthlyCanManage(int $resellerId, ?array $user=null): bool
{
    $user ??= panelCurrentUser(false);
    if (!$user || $resellerId<=0) return false;
    if (panelIsSuperAdmin($user)) return true;
    return in_array($resellerId,panelMonthlyScopeIds($user,false),true);
}

function panelMonthlyDirectRows(?array $user=null): array
{
    panelEnsureMonthlySchema();
    $user ??= panelCurrentUser(false);
    if (!$user) return [];
    $db=panelDb();
    if (panelIsSuperAdmin($user)) {
        return $db->query("SELECT r.*,pr.name role_name FROM resellers r LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id WHERE r.master_reseller_id IS NULL AND r.monthly_enabled=1 ORDER BY r.username")->fetchAll() ?: [];
    }
    $root=(int)$user['account_id'];
    $st=$db->prepare("SELECT r.*,pr.name role_name FROM resellers r LEFT JOIN permission_roles pr ON pr.id=r.permission_role_id WHERE r.master_reseller_id=:root AND r.monthly_enabled=1 ORDER BY r.username");
    $st->execute([':root'=>$root]); return $st->fetchAll() ?: [];
}

function panelMonthlyTreeConnectionCount(int $resellerId): int
{
    panelEnsureMonthlySchema();
    if ($resellerId<=0) return 0;
    $sql = "WITH RECURSIVE tree(id) AS (
        SELECT id FROM resellers WHERE id=:root AND tenant_id=:tenant_id
        UNION SELECT r.id FROM resellers r JOIN tree t ON r.master_reseller_id=t.id
        WHERE r.tenant_id=:tenant_id
    ) SELECT COALESCE(SUM(c.connections),0) FROM clients c
      WHERE c.tenant_id=:tenant_id AND COALESCE(c.is_test,0)=0
      AND c.reseller_id IN (SELECT id FROM tree)
      AND ((:tenant_id <> 3 AND c.status='active') OR (:tenant_id = 3 AND (CASE WHEN trim(c.expires_at) NOT GLOB '*[^0-9]*'
           THEN CAST(c.expires_at AS INTEGER) > :epoch
           WHEN c.expires_at GLOB '[0-3][0-9]/[0-1][0-9]/[0-9][0-9][0-9][0-9]*'
           THEN julianday(substr(c.expires_at,7,4)||'-'||substr(c.expires_at,4,2)||'-'||substr(c.expires_at,1,2)
                || CASE WHEN length(trim(c.expires_at))=10 THEN ' 23:59:59' ELSE substr(c.expires_at,11) END) > julianday(:now)
           WHEN length(trim(c.expires_at))=10 THEN julianday(trim(c.expires_at)||' 23:59:59') > julianday(:now)
           ELSE julianday(c.expires_at) > julianday(:now) END)))";
    $st=panelDb()->prepare($sql);
    $st->bindValue(':root',$resellerId,PDO::PARAM_INT);
    $st->bindValue(':epoch',time(),PDO::PARAM_INT);
    $st->bindValue(':now',date('Y-m-d H:i:s'));
    $st->execute();
    return max(0,(int)$st->fetchColumn());
}

function panelMonthlyActiveClientCount(int $resellerId): int
{
    try {
        $st=panelDb()->prepare("WITH RECURSIVE tree(id) AS (
            SELECT id FROM resellers WHERE id=:root
            UNION SELECT r.id FROM resellers r JOIN tree t ON r.master_reseller_id=t.id
        ) SELECT COUNT(*) FROM clients c WHERE c.status='active' AND COALESCE(c.is_test,0)=0 AND c.reseller_id IN (SELECT id FROM tree)");
        $st->execute([':root'=>$resellerId]); return (int)$st->fetchColumn();
    } catch(Throwable $e){return 0;}
}

function panelMonthlyPlan(int $planId): ?array
{
    panelEnsureMonthlySchema(); if($planId<=0)return null;
    $st=panelDb()->prepare('SELECT * FROM monthly_plans WHERE id=:id LIMIT 1'); $st->execute([':id'=>$planId]); $r=$st->fetch(); return $r?:null;
}

function panelMonthlyPlansForOwner(?array $user=null, bool $activeOnly=false): array
{
    panelEnsureMonthlySchema(); [$type,$id]=panelMonthlyOwnerKey($user);
    $sql='SELECT * FROM monthly_plans WHERE owner_account_type=:t AND owner_account_id=:i';
    if($activeOnly)$sql.=" AND status='active'"; $sql.=' ORDER BY sort_order,id';
    $st=panelDb()->prepare($sql); $st->execute([':t'=>$type,':i'=>$id]); return $st->fetchAll() ?: [];
}

function panelMonthlyBilling(array $r): array
{
    $connections=panelMonthlyTreeConnectionCount((int)$r['id']);
    $activeClients=panelMonthlyActiveClientCount((int)$r['id']);
    $type=(string)($r['monthly_type'] ?? 'connection');
    $unit=max(0,(float)($r['monthly_value'] ?? 0));
    $extra=max(0,(float)($r['monthly_extra'] ?? 0));
    $qty=1; $description='Valor Fixo'; $amount=$unit;
    if($type==='connection'){
        $qty=max((int)($r['min_connections_charge'] ?? 0),$connections);
        $description='Valor por Conexão'; $amount=$unit*$qty;
    } elseif($type==='plan'){
        $plan=panelMonthlyPlan((int)($r['monthly_plan_id'] ?? 0));
        if($plan && (string)$plan['status']==='active'){
            $description=(string)$plan['name']; $ptype=(string)$plan['plan_type']; $unit=(float)$plan['value'];
            if($ptype==='connection'){
                $min=max(0,(int)$plan['min_connections']); $max=max(0,(int)$plan['max_connections']);
                $qty=max($min,$connections); if($max>0)$qty=min($qty,$max); $amount=$unit*$qty;
            } else { $qty=1; $amount=$unit; }
        } else { $description='Plano Mensalista'; $amount=$unit; }
    }
    $amount=max(0,$amount+$extra);
    return ['type'=>$type,'description'=>$description,'connections'=>$connections,'active_clients'=>$activeClients,'quantity'=>$qty,'unit'=>$unit,'extra'=>$extra,'amount'=>$amount];
}

function panelMonthlyNextDueDate(array $r): string
{
    $days=max(1,(int)($r['recurrence_days'] ?? 30));
    $due=trim((string)($r['monthly_due_date'] ?? ''));
    $base=time();
    if($due!=='' && strtotime($due)!==false && strtotime($due)>$base) $base=strtotime($due);
    return date('Y-m-d',strtotime('+'.$days.' days',$base));
}

function panelMonthlyRenew(int $resellerId, ?array $actor=null): array
{
    panelEnsureMonthlySchema(); $actor ??= panelCurrentUser(false);
    if(!$actor || !panelMonthlyCanManage($resellerId,$actor)) throw new RuntimeException('Revenda fora da sua árvore.');
    $db=panelDb(); $st=$db->prepare('SELECT * FROM resellers WHERE id=:id AND tenant_id=:tenant_id AND monthly_enabled=1 LIMIT 1'); $st->execute([':id'=>$resellerId]); $r=$st->fetch();
    if(!$r) throw new RuntimeException('Revenda mensalista não encontrada.');
    $billing=panelMonthlyBilling($r); $oldCredits=(float)$r['credits']; $newCredits=$oldCredits; $reload=max(0,(int)($r['reload_credits'] ?? 0));
    $mode=(string)($r['reload_mode'] ?? 'difference');
    if($reload>0){ $newCredits=$mode==='add' ? $oldCredits+$reload : max($oldCredits,$reload); }
    $newDue=panelMonthlyNextDueDate($r); $now=date('Y-m-d H:i:s');
    $db->beginTransaction();
    try{
        $up=$db->prepare('UPDATE resellers SET credits=:c,monthly_due_date=:d,last_reload_at=:n,updated_at=:n WHERE id=:id');
        $up->execute([':c'=>$newCredits,':d'=>$newDue,':n'=>$now,':id'=>$resellerId]);
        $lg=$db->prepare('INSERT INTO monthly_renewal_log(reseller_id,actor_account_type,actor_account_id,old_due_date,new_due_date,old_credits,new_credits,amount,connections,created_at) VALUES(:rid,:at,:ai,:od,:nd,:oc,:nc,:am,:co,:ca)');
        $lg->execute([':rid'=>$resellerId,':at'=>(string)$actor['account_type'],':ai'=>(int)$actor['account_id'],':od'=>(string)$r['monthly_due_date'],':nd'=>$newDue,':oc'=>$oldCredits,':nc'=>$newCredits,':am'=>$billing['amount'],':co'=>$billing['connections'],':ca'=>$now]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    return ['due_date'=>$newDue,'credits'=>$newCredits,'billing'=>$billing];
}

function panelMonthlySendReminder(array $recipientIds, string $dueDate='', ?array $sender=null): int
{
    panelEnsureMonthlySchema(); $sender ??= panelCurrentUser(false); if(!$sender)throw new RuntimeException('Sessão inválida.');
    $direct=panelMonthlyDirectRows($sender); $allowed=array_fill_keys(array_map(static fn($r)=>(int)$r['id'],$direct),true);
    $ids=[]; foreach($recipientIds as $id){$id=(int)$id;if(isset($allowed[$id]))$ids[]=$id;}
    if(!$ids && $dueDate!=='') {
        foreach($direct as $row){
            $rowDue=trim((string)($row['monthly_due_date']??''));
            if($rowDue!=='' && date('Y-m-d',strtotime($rowDue))===$dueDate) $ids[]=(int)$row['id'];
        }
    }
    if(!$ids && $dueDate==='') $ids=array_keys($allowed);
    if(!$ids) throw new RuntimeException($dueDate!=='' ? 'Nenhum mensalista direto vence na data selecionada.' : 'Nenhum revenda mensalista direto encontrado.');
    $message='Sua mensalidade do painel está próxima do vencimento. Entre em contato com o responsável pela sua conta para renovar.';
    if($dueDate!=='')$message='Lembrete de mensalidade: vencimento em '.date('d/m/Y',strtotime($dueDate)).'. Entre em contato com o responsável pela sua conta para renovar.';
    $db=panelDb(); $now=date('Y-m-d H:i:s');
    $db->beginTransaction();
    try{
        $st=$db->prepare('INSERT INTO monthly_reminders(sender_account_type,sender_account_id,message,due_date,created_at) VALUES(:t,:i,:m,:d,:c)');
        $st->execute([':t'=>(string)$sender['account_type'],':i'=>(int)$sender['account_id'],':m'=>$message,':d'=>$dueDate,':c'=>$now]); $rid=(int)$db->lastInsertId();
        $ins=$db->prepare('INSERT OR IGNORE INTO monthly_reminder_recipients(reminder_id,reseller_id,read_at,created_at) VALUES(:r,:i,NULL,:c)');
        foreach($ids as $id)$ins->execute([':r'=>$rid,':i'=>$id,':c'=>$now]);
        $db->commit(); return count($ids);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function panelMonthlyUnreadReminder(?array $user=null): ?array
{
    panelEnsureMonthlySchema(); $user ??= panelCurrentUser(false);
    if(!$user || panelIsSuperAdmin($user) || (string)($user['account_type']??'')!=='reseller') return null;
    $st=panelDb()->prepare("SELECT rr.reminder_id,m.message,m.due_date,m.created_at,s.username sender_username
        FROM monthly_reminder_recipients rr JOIN monthly_reminders m ON m.id=rr.reminder_id
        LEFT JOIN resellers s ON m.sender_account_type='reseller' AND s.id=m.sender_account_id
        WHERE rr.reseller_id=:id AND rr.read_at IS NULL ORDER BY rr.reminder_id DESC LIMIT 1");
    $st->execute([':id'=>(int)$user['account_id']]); $r=$st->fetch(); return $r?:null;
}

function panelMonthlyDismissReminder(int $reminderId, ?array $user=null): void
{
    $user ??= panelCurrentUser(false); if(!$user || panelIsSuperAdmin($user)) return;
    $st=panelDb()->prepare('UPDATE monthly_reminder_recipients SET read_at=:d WHERE reminder_id=:r AND reseller_id=:i');
    $st->execute([':d'=>date('Y-m-d H:i:s'),':r'=>$reminderId,':i'=>(int)$user['account_id']]);
}
