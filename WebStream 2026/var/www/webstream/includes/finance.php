<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/client_ownership.php';
require_once __DIR__ . '/credit_packages.php';
require_once __DIR__ . '/monthly.php';
require_once __DIR__ . '/panel_db.php';

function panelEnsureFinanceSchema(): void
{
    static $done = false;
    if ($done) return;
    panelEnsureCreditPackagesSchema();
    panelEnsureMonthlySchema();
    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS client_renewal_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id INTEGER NOT NULL DEFAULT 0,
        reseller_id INTEGER,
        username TEXT NOT NULL DEFAULT '',
        server_id INTEGER NOT NULL DEFAULT 0,
        plan_id INTEGER NOT NULL DEFAULT 0,
        old_expires_at TEXT NOT NULL DEFAULT '',
        new_expires_at TEXT NOT NULL DEFAULT '',
        amount REAL NOT NULL DEFAULT 0,
        actor_account_type TEXT NOT NULL DEFAULT '',
        actor_account_id INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_client_renewal_log_reseller ON client_renewal_log(reseller_id,created_at DESC)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_client_renewal_log_client ON client_renewal_log(client_id,created_at DESC)");
    $done = true;
}

function panelFinanceDateRange(string $period): array
{
    $period = in_array($period, ['7','30','90','365','all'], true) ? $period : '30';
    if ($period === 'all') return ['', ''];
    $days = max(1, (int)$period);
    return [date('Y-m-d H:i:s', strtotime('-'.($days-1).' days 00:00:00')), date('Y-m-d H:i:s')];
}

function panelFinanceResolveRange(string $period='30', string $dateFrom='', string $dateTo=''): array
{
    $dateFrom = trim($dateFrom);
    $dateTo = trim($dateTo);

    if ($dateFrom !== '' || $dateTo !== '') {
        $start = '';
        $end = '';
        if ($dateFrom !== '' && strtotime($dateFrom) !== false) {
            $start = date('Y-m-d 00:00:00', strtotime($dateFrom));
        }
        if ($dateTo !== '' && strtotime($dateTo) !== false) {
            $end = date('Y-m-d 23:59:59', strtotime($dateTo));
        }
        if ($start !== '' && $end !== '' && strtotime($start) > strtotime($end)) {
            [$start, $end] = [$end, $start];
        }
        return [$start, $end];
    }

    return panelFinanceDateRange($period);
}

function panelFinanceAppendTreeScope(array &$where, array &$params, string $resellerExpr, ?array $user = null, string $prefix='fin', bool $includeSelf=true): void
{
    $user ??= panelCurrentUser(false);
    if (!$user) { $where[] = '1=0'; return; }
    // Credit order logs are not a protected core table: always scope orders
    // through the reseller's tenant, including for tenant super admins.
    $tenant = (int)whiteLabelCurrentTenantId();
    if ($tenant < 0) { $where[] = '1=0'; return; }
    $tenantKey = ':'.$prefix.'_tenant_scope';
    $where[] = "EXISTS (SELECT 1 FROM resellers AS ws_scope WHERE ws_scope.id=$resellerExpr AND ws_scope.tenant_id=$tenantKey)";
    $params[$tenantKey] = $tenant;
    if (panelIsSuperAdmin($user)) return;
    $root = (int)($user['account_id'] ?? 0);
    if ($root <= 0) { $where[]='1=0'; return; }
    $rk=':'.$prefix.'_root';
    $params[$rk]=$root;
    $scopeSql = "WITH RECURSIVE tree(id) AS (
        SELECT id FROM resellers WHERE id=$rk
        UNION ALL SELECT r.id FROM resellers r JOIN tree t ON r.master_reseller_id=t.id
    ) SELECT id FROM tree";
    if (!$includeSelf) {
        $where[] = "$resellerExpr IN (SELECT id FROM ($scopeSql) WHERE id <> $rk)";
        return;
    }
    $where[] = "$resellerExpr IN ($scopeSql)";
}

function panelFinanceScopeResellers(?array $user=null, bool $includeSelf=true): array
{
    panelEnsureFinanceSchema();
    $user ??= panelCurrentUser(false);
    if (!$user) return [];
    $db = panelDb();
    if (panelIsSuperAdmin($user)) {
        $sql = "WITH RECURSIVE tree(id,username,master_reseller_id,depth,path) AS (
            SELECT id,username,master_reseller_id,0,','||id||',' FROM resellers WHERE master_reseller_id IS NULL
            UNION ALL
            SELECT r.id,r.username,r.master_reseller_id,t.depth+1,t.path||r.id||','
            FROM resellers r JOIN tree t ON r.master_reseller_id=t.id
            WHERE instr(t.path,','||r.id||',')=0
        ) SELECT id,username,master_reseller_id,depth FROM tree ORDER BY depth,username";
        return $db->query($sql)->fetchAll() ?: [];
    }

    $root = (int)($user['account_id'] ?? 0);
    if ($root <= 0) return [];

    $sql = "WITH RECURSIVE tree(id,username,master_reseller_id,depth,path) AS (
        SELECT id,username,master_reseller_id,0,','||id||',' FROM resellers WHERE id=:root
        UNION ALL
        SELECT r.id,r.username,r.master_reseller_id,t.depth+1,t.path||r.id||','
        FROM resellers r JOIN tree t ON r.master_reseller_id=t.id
        WHERE instr(t.path,','||r.id||',')=0
    ) SELECT id,username,master_reseller_id,depth FROM tree";
    if (!$includeSelf) $sql .= ' WHERE id<>:root2';
    $sql .= ' ORDER BY depth,username';
    $st = $db->prepare($sql);
    $st->execute($includeSelf ? [':root'=>$root] : [':root'=>$root, ':root2'=>$root]);
    return $st->fetchAll() ?: [];
}

function panelFinanceAllowedResellerId(?array $user, int $resellerId, bool $includeSelf=true): int
{
    if ($resellerId <= 0) return 0;
    foreach (panelFinanceScopeResellers($user, $includeSelf) as $row) {
        if ((int)($row['id'] ?? 0) === $resellerId) return $resellerId;
    }
    return 0;
}

function panelFinanceCreditOrders(?array $user=null, string $period='30', string $status='', string $q=''): array
{
    panelEnsureFinanceSchema(); $user ??= panelCurrentUser(false); $db=panelDb();
    $where=[];$params=[]; panelFinanceAppendTreeScope($where,$params,'o.reseller_id',$user,'credit_sales');
    [$start,$end]=panelFinanceDateRange($period);
    if($start!==''){$where[]='datetime(o.created_at)>=datetime(:start)';$params[':start']=$start;}
    if($end!==''){$where[]='datetime(o.created_at)<=datetime(:end)';$params[':end']=$end;}
    if($status!=='' && in_array($status,['pending','paid','cancelled','failed'],true)){$where[]='o.status=:status';$params[':status']=$status;}
    if($q!==''){$where[]='(lower(r.username) LIKE :q OR CAST(o.id AS TEXT) LIKE :q)';$params[':q']='%'.mb_strtolower($q,'UTF-8').'%';}
    $sql="SELECT o.*,r.username reseller_username FROM credit_purchase_orders o LEFT JOIN resellers r ON r.id=o.reseller_id".($where?' WHERE '.implode(' AND ',$where):'')." ORDER BY datetime(o.created_at) DESC,o.id DESC LIMIT 500";
    $st=$db->prepare($sql);$st->execute($params);return $st->fetchAll()?:[];
}

function panelFinanceMonthlyRenewals(?array $user=null, string $period='30', string $q=''): array
{
    panelEnsureFinanceSchema(); $user ??= panelCurrentUser(false); $db=panelDb();
    $where=[];$params=[]; panelFinanceAppendTreeScope($where,$params,'l.reseller_id',$user,'monthly_sales');
    [$start,$end]=panelFinanceDateRange($period); if($start!==''){$where[]='datetime(l.created_at)>=datetime(:start)';$params[':start']=$start;}
    if($end!==''){$where[]='datetime(l.created_at)<=datetime(:end)';$params[':end']=$end;}
    if($q!==''){$where[]='lower(r.username) LIKE :q';$params[':q']='%'.mb_strtolower($q,'UTF-8').'%';}
    $sql="SELECT l.*,r.username reseller_username FROM monthly_renewal_log l LEFT JOIN resellers r ON r.id=l.reseller_id".($where?' WHERE '.implode(' AND ',$where):'')." ORDER BY datetime(l.created_at) DESC,l.id DESC LIMIT 500";
    $st=$db->prepare($sql);$st->execute($params);return $st->fetchAll()?:[];
}

function panelFinanceClientRenewals(?array $user=null, string $period='30', string $q=''): array
{
    panelEnsureFinanceSchema(); $user ??= panelCurrentUser(false); $db=panelDb();
    $where=[];$params=[]; panelFinanceAppendTreeScope($where,$params,'l.reseller_id',$user,'client_sales');
    [$start,$end]=panelFinanceDateRange($period); if($start!==''){$where[]='datetime(l.created_at)>=datetime(:start)';$params[':start']=$start;}
    if($end!==''){$where[]='datetime(l.created_at)<=datetime(:end)';$params[':end']=$end;}
    if($q!==''){$where[]='(lower(l.username) LIKE :q OR lower(r.username) LIKE :q OR lower(COALESCE(p.name,\'\')) LIKE :q)';$params[':q']='%'.mb_strtolower($q,'UTF-8').'%';}
    $sql="SELECT l.*,r.username reseller_username,p.name plan_name,s.name server_name FROM client_renewal_log l LEFT JOIN resellers r ON r.id=l.reseller_id LEFT JOIN plans p ON p.id=l.plan_id LEFT JOIN servers s ON s.id=l.server_id".($where?' WHERE '.implode(' AND ',$where):'')." ORDER BY datetime(l.created_at) DESC,l.id DESC LIMIT 500";
    $st=$db->prepare($sql);$st->execute($params);return $st->fetchAll()?:[];
}

function panelFinanceCreditOrdersAdvanced(?array $user=null, array $filters=[]): array
{
    panelEnsureFinanceSchema();
    $user ??= panelCurrentUser(false);
    $db = panelDb();

    $status = trim((string)($filters['status'] ?? ''));
    $q = trim((string)($filters['q'] ?? ''));
    $period = (string)($filters['period'] ?? '30');
    $resellerId = panelFinanceAllowedResellerId($user, (int)($filters['reseller_id'] ?? 0), true);
    [$start, $end] = panelFinanceResolveRange($period, (string)($filters['date_from'] ?? ''), (string)($filters['date_to'] ?? ''));

    $where = [];
    $params = [];
    panelFinanceAppendTreeScope($where, $params, 'o.reseller_id', $user, 'credit_sales_adv', true);
    if ($resellerId > 0) { $where[] = 'o.reseller_id=:reseller_id'; $params[':reseller_id'] = $resellerId; }
    if ($start !== '') { $where[] = 'datetime(o.created_at)>=datetime(:start)'; $params[':start'] = $start; }
    if ($end !== '') { $where[] = 'datetime(o.created_at)<=datetime(:end)'; $params[':end'] = $end; }
    if ($status !== '' && in_array($status, ['pending','paid','cancelled','failed'], true)) { $where[] = 'o.status=:status'; $params[':status'] = $status; }
    if ($q !== '') {
        $params[':q'] = '%'.mb_strtolower($q, 'UTF-8').'%';
        $where[] = '(lower(COALESCE(r.username,\'\')) LIKE :q OR lower(COALESCE(o.provider_reference,\'\')) LIKE :q OR CAST(o.id AS TEXT) LIKE :q)';
    }

    $sql = "SELECT o.*, r.username AS reseller_username
            FROM credit_purchase_orders o
            LEFT JOIN resellers r ON r.id=o.reseller_id";
    if ($where) $sql .= ' WHERE '.implode(' AND ', $where);
    $sql .= ' ORDER BY datetime(o.created_at) DESC, o.id DESC LIMIT 1000';

    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll() ?: [];
}

function panelFinanceMonthlyRenewalsAdvanced(?array $user=null, array $filters=[]): array
{
    panelEnsureFinanceSchema();
    $user ??= panelCurrentUser(false);
    $db = panelDb();

    $q = trim((string)($filters['q'] ?? ''));
    $period = (string)($filters['period'] ?? '30');
    $resellerId = panelFinanceAllowedResellerId($user, (int)($filters['reseller_id'] ?? 0), true);
    [$start, $end] = panelFinanceResolveRange($period, (string)($filters['date_from'] ?? ''), (string)($filters['date_to'] ?? ''));

    $where=[]; $params=[];
    panelFinanceAppendTreeScope($where,$params,'l.reseller_id',$user,'monthly_sales_adv',true);
    if ($resellerId > 0) { $where[]='l.reseller_id=:reseller_id'; $params[':reseller_id']=$resellerId; }
    if ($start !== '') { $where[]='datetime(l.created_at)>=datetime(:start)'; $params[':start']=$start; }
    if ($end !== '') { $where[]='datetime(l.created_at)<=datetime(:end)'; $params[':end']=$end; }
    if ($q !== '') { $where[]='lower(COALESCE(r.username,\'\')) LIKE :q'; $params[':q']='%'.mb_strtolower($q,'UTF-8').'%'; }

    $sql="SELECT l.*,r.username reseller_username
          FROM monthly_renewal_log l
          LEFT JOIN resellers r ON r.id=l.reseller_id";
    if ($where) $sql.=' WHERE '.implode(' AND ', $where);
    $sql.=' ORDER BY datetime(l.created_at) DESC,l.id DESC LIMIT 1000';
    $st=$db->prepare($sql); $st->execute($params);
    return $st->fetchAll() ?: [];
}

function panelFinanceClientRenewalsAdvanced(?array $user=null, array $filters=[]): array
{
    panelEnsureFinanceSchema();
    $user ??= panelCurrentUser(false);
    $db = panelDb();

    $q = trim((string)($filters['q'] ?? ''));
    $period = (string)($filters['period'] ?? '30');
    $resellerId = panelFinanceAllowedResellerId($user, (int)($filters['reseller_id'] ?? 0), true);
    $planId = max(0, (int)($filters['plan_id'] ?? 0));
    [$start, $end] = panelFinanceResolveRange($period, (string)($filters['date_from'] ?? ''), (string)($filters['date_to'] ?? ''));

    $where=[]; $params=[];
    panelFinanceAppendTreeScope($where,$params,'l.reseller_id',$user,'client_sales_adv',true);
    if ($resellerId > 0) { $where[]='l.reseller_id=:reseller_id'; $params[':reseller_id']=$resellerId; }
    if ($planId > 0) { $where[]='l.plan_id=:plan_id'; $params[':plan_id']=$planId; }
    if ($start !== '') { $where[]='datetime(l.created_at)>=datetime(:start)'; $params[':start']=$start; }
    if ($end !== '') { $where[]='datetime(l.created_at)<=datetime(:end)'; $params[':end']=$end; }
    if ($q !== '') {
        $where[]='(lower(l.username) LIKE :q OR lower(COALESCE(r.username,\'\')) LIKE :q OR lower(COALESCE(p.name,\'\')) LIKE :q OR lower(COALESCE(s.name,\'\')) LIKE :q)';
        $params[':q']='%'.mb_strtolower($q,'UTF-8').'%';
    }

    $sql="SELECT l.*,r.username reseller_username,p.name plan_name,s.name server_name
          FROM client_renewal_log l
          LEFT JOIN resellers r ON r.id=l.reseller_id
          LEFT JOIN plans p ON p.id=l.plan_id
          LEFT JOIN servers s ON s.id=l.server_id";
    if ($where) $sql.=' WHERE '.implode(' AND ', $where);
    $sql.=' ORDER BY datetime(l.created_at) DESC,l.id DESC LIMIT 1000';
    $st=$db->prepare($sql); $st->execute($params);
    return $st->fetchAll() ?: [];
}

function panelFinanceClientRenewalForecast(?array $user=null, array $filters=[]): array
{
    panelEnsureFinanceSchema();
    $user ??= panelCurrentUser(false);
    $db = panelDb();

    $resellerId = panelFinanceAllowedResellerId($user, (int)($filters['reseller_id'] ?? 0), true);
    $planId = max(0, (int)($filters['plan_id'] ?? 0));

    $where = ["c.status='active'", 'COALESCE(c.is_test,0)=0', "trim(COALESCE(c.expires_at,''))<>''"];
    $params = [];
    panelFinanceAppendTreeScope($where, $params, 'c.reseller_id', $user, 'client_forecast', true);
    if ($resellerId > 0) { $where[]='c.reseller_id=:reseller_id'; $params[':reseller_id']=$resellerId; }
    if ($planId > 0) { $where[]='c.plan_id=:plan_id'; $params[':plan_id']=$planId; }
    $where[] = 'datetime(c.expires_at) >= datetime(:start)';
    $where[] = 'datetime(c.expires_at) <= datetime(:end)';
    $params[':start'] = date('Y-m-d 00:00:00');
    $params[':end'] = date('Y-m-d 23:59:59', strtotime('+30 days'));

    $sql = "SELECT c.id,c.username,c.expires_at,c.price,c.plan_id,c.reseller_id,
                   r.username AS reseller_username,p.name AS plan_name
            FROM clients c
            LEFT JOIN resellers r ON r.id=c.reseller_id
            LEFT JOIN plans p ON p.id=c.plan_id";
    if ($where) $sql .= ' WHERE '.implode(' AND ', $where);
    $sql .= ' ORDER BY datetime(c.expires_at) ASC, c.id ASC';

    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll() ?: [];
}

function panelFinancePlansScope(?array $user=null): array
{
    panelEnsureFinanceSchema();
    $user ??= panelCurrentUser(false);
    $db = panelDb();

    $where = [];
    $params = [];
    if (!panelIsSuperAdmin($user)) {
        panelFinanceAppendTreeScope($where, $params, 'c.reseller_id', $user, 'plan_scope', true);
        $sql = "SELECT DISTINCT p.id,p.name
                FROM clients c
                INNER JOIN plans p ON p.id=c.plan_id";
        if ($where) $sql .= ' WHERE '.implode(' AND ', $where);
        $sql .= ' ORDER BY p.name';
        $st = $db->prepare($sql);
        $st->execute($params);
        return $st->fetchAll() ?: [];
    }

    $st = $db->query('SELECT id,name FROM plans WHERE tenant_id=:tenant_id ORDER BY name');
    return $st->fetchAll() ?: [];
}

function panelFinanceGroupByDay(array $rows, string $dateKey, string $valueKey, int $days=30): array
{
    $out = [];
    $start = strtotime('-'.($days-1).' days 00:00:00');
    for ($i=0; $i<$days; $i++) {
        $label = date('d/m', strtotime('+'.$i.' days', $start));
        $out[$label] = 0.0;
    }
    foreach ($rows as $row) {
        $ts = strtotime((string)($row[$dateKey] ?? ''));
        if ($ts === false) continue;
        $label = date('d/m', $ts);
        if (!array_key_exists($label, $out)) continue;
        $out[$label] += (float)($row[$valueKey] ?? 0);
    }
    return $out;
}

function panelFinanceGroupByMonth(array $rows, string $dateKey, string $valueKey): array
{
    $out = [];
    foreach ($rows as $row) {
        $ts = strtotime((string)($row[$dateKey] ?? ''));
        if ($ts === false) continue;
        $label = date('m/Y', $ts);
        if (!isset($out[$label])) $out[$label] = 0.0;
        $out[$label] += (float)($row[$valueKey] ?? 0);
    }
    return $out;
}

function panelFinanceLogClientRenewal(array $client, array $plan, int $newExpiry, ?array $actor=null): void
{
    panelEnsureFinanceSchema(); $actor ??= panelCurrentUser(false) ?: [];
    $price = function_exists('panelPlanEffectivePrice') ? (float)panelPlanEffectivePrice($plan) : (float)($plan['price'] ?? 0);
    $st=panelDb()->prepare("INSERT INTO client_renewal_log(client_id,reseller_id,username,server_id,plan_id,old_expires_at,new_expires_at,amount,actor_account_type,actor_account_id,created_at) VALUES(:cid,:rid,:u,:sid,:pid,:old,:new,:amount,:at,:ai,:created)");
    $st->execute([
        ':cid'=>(int)($client['id']??0), ':rid'=>((int)($client['reseller_id']??0)>0?(int)$client['reseller_id']:null), ':u'=>(string)($client['username']??''),
        ':sid'=>(int)($client['server_id']??0), ':pid'=>(int)($plan['id']??0), ':old'=>(string)($client['expires_at']??''), ':new'=>date('Y-m-d H:i:s',$newExpiry),
        ':amount'=>$price, ':at'=>(string)($actor['account_type']??''), ':ai'=>(int)($actor['account_id']??0), ':created'=>date('Y-m-d H:i:s')
    ]);
}
