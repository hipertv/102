<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';
require_once __DIR__ . '/tenant_context.php';

/**
 * WEBSTREAM MEGA: tenant 0 keeps the legacy package catalog and historical orders.
 * New SaaS tenants use an isolated, empty catalog. No example prices/credits are seeded.
 * Existing legacy records are never erased by this migration.
 */
function panelCreditTenant(): int
{
    $tenant = (int)whiteLabelCurrentTenantId();
    if ($tenant < 0) throw new RuntimeException('Painel desconhecido.');
    return $tenant;
}

function panelCreditCatalogTable(): string
{
    return panelCreditTenant() > 0 ? 'tenant_credit_packages' : 'credit_packages';
}

function panelEnsureCreditPackagesSchema(): void
{
    static $done = false;
    if ($done) return;
    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS credit_packages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        credits INTEGER NOT NULL,
        unit_price REAL NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'active',
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        UNIQUE(credits)
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_credit_packages_status_order ON credit_packages(status,sort_order,id)');
    $db->exec("CREATE TABLE IF NOT EXISTS tenant_credit_packages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tenant_id INTEGER NOT NULL,
        credits INTEGER NOT NULL CHECK(credits>0),
        unit_price REAL NOT NULL CHECK(unit_price>0),
        status TEXT NOT NULL DEFAULT 'active',
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        UNIQUE(tenant_id,credits)
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_tenant_credit_packages_scope ON tenant_credit_packages(tenant_id,status,sort_order)');
    $db->exec("CREATE TABLE IF NOT EXISTS credit_purchase_orders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        reseller_id INTEGER NOT NULL,
        package_id INTEGER,
        credits INTEGER NOT NULL,
        unit_price REAL NOT NULL,
        total_amount REAL NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',
        provider TEXT NOT NULL DEFAULT '',
        provider_reference TEXT NOT NULL DEFAULT '',
        payment_url TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        tenant_id INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(package_id) REFERENCES credit_packages(id) ON DELETE SET NULL,
        FOREIGN KEY(reseller_id) REFERENCES resellers(id) ON DELETE CASCADE
    )");
    // Additive migration for pre-existing databases (no data deletion or reseeding).
    $cols = $db->query('PRAGMA table_info(credit_purchase_orders)')->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($cols, 'name');
    if (!in_array('tenant_id', $names, true)) {
        $db->exec('ALTER TABLE credit_purchase_orders ADD COLUMN tenant_id INTEGER NOT NULL DEFAULT 0');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_credit_purchase_orders_reseller ON credit_purchase_orders(reseller_id,created_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_credit_purchase_orders_status ON credit_purchase_orders(status,created_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_credit_purchase_orders_tenant ON credit_purchase_orders(tenant_id,reseller_id,created_at DESC)');
    $done = true;
}

function panelCreditPackages(bool $activeOnly = false): array
{
    panelEnsureCreditPackagesSchema();
    $db = panelDb();
    $tenant = panelCreditTenant();
    $table = panelCreditCatalogTable();
    $where = $activeOnly ? "status='active'" : '1=1';
    if ($tenant > 0) {
        $st = $db->prepare("SELECT *, (credits * unit_price) AS total_amount FROM $table WHERE tenant_id=:tenant AND $where ORDER BY sort_order,credits,id");
        $st->execute([':tenant' => $tenant]);
        return $st->fetchAll() ?: [];
    }
    return $db->query("SELECT *, (credits * unit_price) AS total_amount FROM $table WHERE $where ORDER BY sort_order,credits,id")->fetchAll() ?: [];
}

function panelCreditPackage(int $id): ?array
{
    panelEnsureCreditPackagesSchema();
    if ($id <= 0) return null;
    $table = panelCreditCatalogTable();
    $sql = "SELECT *, (credits * unit_price) AS total_amount FROM $table WHERE id=:id";
    $params = [':id' => $id];
    if (panelCreditTenant() > 0) {
        $sql .= ' AND tenant_id=:tenant';
        $params[':tenant'] = panelCreditTenant();
    }
    $st = panelDb()->prepare($sql . ' LIMIT 1');
    $st->execute($params);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

function panelCreditMoney(float $value): string
{
    return 'R$ ' . number_format($value, 2, ',', '.');
}

function panelCreateCreditPurchaseOrder(int $resellerId, int $packageId): array
{
    panelEnsureCreditPackagesSchema();
    if ($resellerId <= 0) throw new InvalidArgumentException('Conta de revenda inválida.');
    $tenant = panelCreditTenant();
    // Never allow placing an order on behalf of a reseller from another SaaS tenant.
    $verify = panelDb()->prepare('SELECT id FROM resellers WHERE id=:rid AND tenant_id=:tenant LIMIT 1');
    $verify->execute([':rid' => $resellerId, ':tenant' => $tenant]);
    if (!$verify->fetchColumn()) throw new RuntimeException('Conta de revenda não encontrada neste painel.');
    $package = panelCreditPackage($packageId);
    if (!$package || (string)$package['status'] !== 'active') throw new RuntimeException('Pacote não disponível para compra.');
    $credits = (int)$package['credits'];
    $unitPrice = (float)$package['unit_price'];
    if ($credits < 1 || $unitPrice <= 0) throw new RuntimeException('Pacote inválido.');
    $total = round($credits * $unitPrice, 2);
    if ($total <= 0) throw new RuntimeException('Valor do pacote inválido.');
    $now = date('Y-m-d H:i:s');
    // Tenant packages live in another table. Store NULL rather than a misleading
    // foreign key to an unrelated legacy package; the order keeps the real quantities.
    $legacyPackageId = $tenant === 0 ? $packageId : null;
    $st = panelDb()->prepare("INSERT INTO credit_purchase_orders(
        reseller_id,package_id,credits,unit_price,total_amount,status,provider,
        provider_reference,payment_url,created_at,updated_at,tenant_id
    ) VALUES (:rid,:package,:credits,:unit_price,:total,'pending','','','',:created,:updated,:tenant)");
    $st->execute([
        ':rid' => $resellerId, ':package' => $legacyPackageId,
        ':credits' => $credits, ':unit_price' => $unitPrice, ':total' => $total,
        ':created' => $now, ':updated' => $now, ':tenant' => $tenant,
    ]);
    return ['id' => (int)panelDb()->lastInsertId(), 'credits' => $credits,
        'unit_price' => $unitPrice, 'total_amount' => $total, 'status' => 'pending'];
}
