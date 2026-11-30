<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

/*
 * ============================================================
 * ISOLAMENTO MULTI-TENANT CENTRAL
 * ============================================================
 * Todas as consultas SQL do painel passam por PanelTenantPDO.
 *
 * - SELECTs das tabelas críticas são automaticamente limitados
 *   ao tenant do host atual.
 * - :tenant_id é resolvido pelo próprio banco, evitando queries
 *   quebradas por parâmetros não vinculados.
 * - INSERTs recebem tenant_id automaticamente.
 * - UPDATE/DELETE de outro tenant são bloqueados por triggers.
 *
 * Isso funciona como uma segunda barreira além dos filtros que
 * já existirem nos arquivos individuais.
 */

function panelRequestHostForTenant(): string
{
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
    $host = preg_replace('/:\\d+$/', '', $host) ?? $host;
    return trim($host, " .\t\n\r\0\x0B");
}

function panelMasterHosts(): array
{
    return [
        '',
        'localhost',
        '127.0.0.1',
        'webstream.com.br',
        'www.webstream.com.br',
        'painel.webstream.com.br',
        'admin.webstream.com.br',
        'criarpainel.webstream.com.br',
    ];
}

function panelTenantCriticalTables(): array
{
    return ['clients','servers','plans','resellers','generated_tests'];
}

function panelTenantNormalizeLegacySql(string $sql): string
{
    $tables = '(?:clients|servers|plans|resellers|generated_tests)';

    /* Corrige resíduos de uma migração antiga que colocou WHERE antes do alias. */
    $sql = preg_replace(
        '~\\bFROM\\s+(' . $tables . ')\\s+WHERE\\s+(?:[A-Za-z_][A-Za-z0-9_]*\\.)?tenant_id\\s*=\\s*:tenant_id\\s+AS\\s+([A-Za-z_][A-Za-z0-9_]*)~i',
        'FROM $1 AS $2',
        $sql
    ) ?? $sql;

    $sql = preg_replace(
        '~\\bFROM\\s+(' . $tables . ')\\s+WHERE\\s+(?:[A-Za-z_][A-Za-z0-9_]*\\.)?tenant_id\\s*=\\s*:tenant_id\\s+([A-Za-z_][A-Za-z0-9_]*)(?=\\s+(?:INNER|LEFT|RIGHT|FULL|CROSS|JOIN|WHERE|ORDER|GROUP|HAVING|LIMIT|UNION|$))~i',
        'FROM $1 $2',
        $sql
    ) ?? $sql;

    $sql = preg_replace(
        '~\\bFROM\\s+(' . $tables . ')\\s+WHERE\\s+(?:[A-Za-z_][A-Za-z0-9_]*\\.)?tenant_id\\s*=\\s*:tenant_id\\s+AND\\s+~i',
        'FROM $1 WHERE ',
        $sql
    ) ?? $sql;

    $sql = preg_replace(
        '~\\bFROM\\s+(' . $tables . ')\\s+WHERE\\s+(?:[A-Za-z_][A-Za-z0-9_]*\\.)?tenant_id\\s*=\\s*:tenant_id(?=\\s*(?:ORDER\\s+BY|GROUP\\s+BY|HAVING|LIMIT|UNION|\\)|$))~i',
        'FROM $1',
        $sql
    ) ?? $sql;

    return $sql;
}

function panelTenantRewriteSelectSources(string $sql): string
{
    $tables = '(?:clients|servers|plans|resellers|generated_tests)';
    $protected = [];

    /* DELETE FROM não pode virar subconsulta. Os triggers fazem a proteção de escrita. */
    $sql = preg_replace_callback(
        '~\\bDELETE\\s+FROM\\s+(' . $tables . ')\\b~i',
        static function(array $m) use (&$protected): string {
            $token = '__PANEL_DELETE_TABLE_' . count($protected) . '__';
            $protected[$token] = 'DELETE FROM ' . $m[1];
            return $token;
        },
        $sql
    ) ?? $sql;

    $keywords = [
        'WHERE','INNER','LEFT','RIGHT','FULL','CROSS','JOIN','ON','ORDER','GROUP',
        'HAVING','LIMIT','OFFSET','UNION','EXCEPT','INTERSECT','RETURNING','SET',
        'VALUES','WINDOW','USING','INDEXED','NOT'
    ];

    $sql = preg_replace_callback(
        '~\\b(FROM|JOIN|INNER\\s+JOIN|LEFT(?:\\s+OUTER)?\\s+JOIN|RIGHT(?:\\s+OUTER)?\\s+JOIN|FULL(?:\\s+OUTER)?\\s+JOIN|CROSS\\s+JOIN)\\s+(' . $tables . ')\\b(?:\\s+AS\\s+([A-Za-z_][A-Za-z0-9_]*)|\\s+([A-Za-z_][A-Za-z0-9_]*))?~i',
        static function(array $m) use ($keywords): string {
            $op = preg_replace('/\\s+/', ' ', strtoupper(trim((string)$m[1]))) ?: trim((string)$m[1]);
            $table = strtolower((string)$m[2]);
            $alias = '';
            $tail = '';

            if (!empty($m[3])) {
                $alias = (string)$m[3];
            } elseif (!empty($m[4])) {
                $candidate = (string)$m[4];
                if (in_array(strtoupper($candidate), $keywords, true)) {
                    $tail = ' ' . $candidate;
                } else {
                    $alias = $candidate;
                }
            }

            if ($alias === '') {
                $alias = $table;
            }

            return $op
                . ' (SELECT * FROM ' . $table
                . ' WHERE tenant_id = panel_tenant_id()) AS ' . $alias
                . $tail;
        },
        $sql
    ) ?? $sql;

    foreach ($protected as $token => $original) {
        $sql = str_replace($token, $original, $sql);
    }

    return $sql;
}

function panelTenantRewriteInsert(string $sql): string
{
    $tables = '(?:clients|servers|plans|resellers|generated_tests)';

    /*
     * INSERT com lista de colunas. Quando tenant_id não estiver presente,
     * injeta a coluna e o valor retornado por panel_tenant_id().
     */
    $sql = preg_replace_callback(
        '~\\b(INSERT(?:\\s+OR\\s+(?:IGNORE|REPLACE|ABORT|FAIL|ROLLBACK))?\\s+INTO\\s+(' . $tables . ')\\s*\\()([^)]*)(\\))~is',
        static function(array $m): string {
            $cols = (string)$m[3];
            if (preg_match('/(?:^|,)\\s*tenant_id\\s*(?:,|$)/i', $cols)) {
                return (string)$m[0];
            }
            return (string)$m[1] . 'tenant_id/*__PANEL_TENANT_AUTO__*/,' . $cols . (string)$m[4];
        },
        $sql
    ) ?? $sql;

    /* Se a coluna foi injetada e o INSERT usa VALUES, injeta o valor na mesma posição. */
    if (preg_match('~\\bINSERT(?:\\s+OR\\s+(?:IGNORE|REPLACE|ABORT|FAIL|ROLLBACK))?\\s+INTO\\s+' . $tables . '\\s*\\(\\s*tenant_id/\\*__PANEL_TENANT_AUTO__\\*/\\s*,~i', $sql)) {
        $sql = preg_replace(
            '~\\bVALUES\\s*\\(~i',
            'VALUES(panel_tenant_id(),',
            $sql,
            1
        ) ?? $sql;
    }

    /* INSERT ... SELECT também recebe a coluna tenant no SELECT de topo. */
    if (
        preg_match('~\\bINSERT(?:\\s+OR\\s+(?:IGNORE|REPLACE|ABORT|FAIL|ROLLBACK))?\\s+INTO\\s+' . $tables . '\\s*\\(\\s*tenant_id/\\*__PANEL_TENANT_AUTO__\\*/\\s*,~i', $sql)
        && !preg_match('~\\bVALUES\\s*\\(~i', $sql)
    ) {
        $pos = stripos($sql, 'SELECT');
        if ($pos !== false) {
            $sql = substr($sql, 0, $pos + 6)
                . ' panel_tenant_id(), '
                . substr($sql, $pos + 6);
        }
    }

    $sql = str_replace('/*__PANEL_TENANT_AUTO__*/', '', $sql);
    return $sql;
}

function panelTenantSqlTopLevelKeywordPos(string $sql, string $keyword, int $start = 0): int|false
{
    $len = strlen($sql);
    $kwLen = strlen($keyword);
    $depth = 0;
    $quote = '';

    for ($i = max(0, $start); $i < $len; $i++) {
        $ch = $sql[$i];

        if ($quote !== '') {
            if ($quote === '[') {
                if ($ch === ']') $quote = '';
                continue;
            }
            if ($ch === $quote) {
                /* SQL escapa aspas duplicando-as. */
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $i++;
                    continue;
                }
                $quote = '';
            }
            continue;
        }

        if ($ch === "'" || $ch === '"' || $ch === '`' || $ch === '[') {
            $quote = $ch;
            continue;
        }

        if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
            $nl = strpos($sql, "\n", $i + 2);
            if ($nl === false) return false;
            $i = $nl;
            continue;
        }

        if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);
            if ($end === false) return false;
            $i = $end + 1;
            continue;
        }

        if ($ch === '(') {
            $depth++;
            continue;
        }
        if ($ch === ')') {
            if ($depth > 0) $depth--;
            continue;
        }

        if ($depth !== 0) continue;

        if (strncasecmp(substr($sql, $i, $kwLen), $keyword, $kwLen) !== 0) continue;

        $before = $i > 0 ? $sql[$i - 1] : ' ';
        $after = ($i + $kwLen) < $len ? $sql[$i + $kwLen] : ' ';
        if (preg_match('/[A-Za-z0-9_]/', $before) || preg_match('/[A-Za-z0-9_]/', $after)) {
            continue;
        }

        return $i;
    }

    return false;
}

function panelTenantScopeTopLevelWhere(string $sql, int $searchStart): string
{
    $wherePos = panelTenantSqlTopLevelKeywordPos($sql, 'WHERE', $searchStart);

    $tails = [];
    foreach (['RETURNING','ORDER','LIMIT'] as $kw) {
        $p = panelTenantSqlTopLevelKeywordPos($sql, $kw, $searchStart);
        if ($p !== false) $tails[] = $p;
    }
    $tailPos = $tails ? min($tails) : strlen($sql);

    if ($wherePos === false) {
        return substr($sql, 0, $tailPos)
            . ' WHERE tenant_id = panel_tenant_id() '
            . substr($sql, $tailPos);
    }

    $condStart = $wherePos + 5;
    $condEndCandidates = [];
    foreach (['RETURNING','ORDER','LIMIT'] as $kw) {
        $p = panelTenantSqlTopLevelKeywordPos($sql, $kw, $condStart);
        if ($p !== false) $condEndCandidates[] = $p;
    }
    $condEnd = $condEndCandidates ? min($condEndCandidates) : strlen($sql);
    $condition = trim(substr($sql, $condStart, $condEnd - $condStart));

    if ($condition === '') {
        $replacement = ' WHERE tenant_id = panel_tenant_id() ';
    } else {
        $replacement = ' WHERE tenant_id = panel_tenant_id() AND (' . $condition . ') ';
    }

    return substr($sql, 0, $wherePos)
        . $replacement
        . substr($sql, $condEnd);
}

function panelTenantRewriteWrites(string $sql): string
{
    $tables = '(?:clients|servers|plans|resellers|generated_tests)';

    if (preg_match('~^\\s*UPDATE(?:\\s+OR\\s+(?:ROLLBACK|ABORT|REPLACE|FAIL|IGNORE))?\\s+' . $tables . '\\b~i', $sql, $m, PREG_OFFSET_CAPTURE)) {
        $setPos = panelTenantSqlTopLevelKeywordPos($sql, 'SET', 0);
        if ($setPos !== false) {
            return panelTenantScopeTopLevelWhere($sql, $setPos + 3);
        }
    }

    if (preg_match('~^\\s*DELETE\\s+FROM\\s+' . $tables . '\\b~i', $sql)) {
        $fromPos = panelTenantSqlTopLevelKeywordPos($sql, 'FROM', 0);
        if ($fromPos !== false) {
            return panelTenantScopeTopLevelWhere($sql, $fromPos + 4);
        }
    }

    return $sql;
}

function panelTenantSqlTouchesCriticalTables(string $sql): bool
{
    return (bool)preg_match(
        '~\b(?:FROM|JOIN|UPDATE|INTO)\s+(?:clients|servers|plans|resellers|generated_tests)\b|\bDELETE\s+FROM\s+(?:clients|servers|plans|resellers|generated_tests)\b~i',
        $sql
    );
}

function panelTenantRewriteSql(string $sql): string
{
    $trim = ltrim($sql);

    /* DDL/PRAGMA precisam enxergar as tabelas físicas sem reescrita. */
    if (preg_match('/^(?:CREATE|ALTER|DROP|PRAGMA|VACUUM|ATTACH|DETACH|REINDEX|ANALYZE)\\b/i', $trim)) {
        return $sql;
    }

    if (!panelTenantSqlTouchesCriticalTables($sql)) {
        return $sql;
    }

    $sql = panelTenantNormalizeLegacySql($sql);

    /* O tenant vem da conexão, não de parâmetro controlável pelo request. */
    $sql = preg_replace('/(?<![A-Za-z0-9_]):tenant_id\\b/i', 'panel_tenant_id()', $sql) ?? $sql;

    $sql = panelTenantRewriteInsert($sql);
    $sql = panelTenantRewriteWrites($sql);
    $sql = panelTenantRewriteSelectSources($sql);

    return $sql;
}

final class PanelTenantPDOStatement extends PDOStatement
{
    protected function __construct()
    {
    }

    private function cleanTenantParams(?array $params): ?array
    {
        if ($params === null) return null;
        if (stripos((string)$this->queryString, ':tenant_id') === false) {
            unset($params['tenant_id'], $params[':tenant_id']);
        }
        return $params;
    }

    public function execute(?array $params = null): bool
    {
        return parent::execute($this->cleanTenantParams($params));
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        if (($param === 'tenant_id' || $param === ':tenant_id') && stripos((string)$this->queryString, ':tenant_id') === false) return true;
        return parent::bindValue($param, $value, $type);
    }

    public function bindParam(
        string|int $param,
        mixed &$var,
        int $type = PDO::PARAM_STR,
        int $maxLength = 0,
        mixed $driverOptions = null
    ): bool {
        if (($param === 'tenant_id' || $param === ':tenant_id') && stripos((string)$this->queryString, ':tenant_id') === false) return true;
        return parent::bindParam($param, $var, $type, $maxLength, $driverOptions);
    }
}

final class PanelTenantPDO extends PDO
{
    private int $panelTenantId = 0;
    private string $panelHost = '';

    public function __construct(string $dsn)
    {
        parent::__construct($dsn);

        parent::setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        parent::setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        parent::setAttribute(PDO::ATTR_STATEMENT_CLASS, [PanelTenantPDOStatement::class, []]);

        $this->panelHost = panelRequestHostForTenant();

        /* Necessária para resolver o host antes dos demais includes carregarem. */
        parent::exec("CREATE TABLE IF NOT EXISTS white_label_tenants (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            subdomain TEXT NOT NULL UNIQUE,
            custom_domain TEXT DEFAULT NULL,
            logo TEXT DEFAULT NULL,
            favicon TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        $this->panelTenantId = $this->resolveTenantId();

        if (method_exists($this, 'sqliteCreateFunction')) {
            $tenantId = $this->panelTenantId;
            $this->sqliteCreateFunction(
                'panel_tenant_id',
                static fn(): int => $tenantId,
                0
            );
        }
    }

    private function resolveTenantId(): int
    {
        $host = $this->panelHost;

        if (in_array($host, panelMasterHosts(), true)) {
            return 0;
        }

        try {
            $st = parent::prepare(
                "SELECT id
                 FROM white_label_tenants
                 WHERE LOWER(TRIM(COALESCE(custom_domain,'')))=:host
                    OR LOWER(TRIM(subdomain || '.webstream.com.br'))=:host
                 LIMIT 1"
            );
            $st->execute([':host' => $host]);
            $id = $st->fetchColumn();
            if ($id !== false && (int)$id > 0) {
                return (int)$id;
            }
        } catch (Throwable $e) {
        }

        /* Host desconhecido nunca recebe os dados do Master. */
        return -1;
    }

    public function panelTenantId(): int
    {
        return $this->panelTenantId;
    }

    public function panelHost(): string
    {
        return $this->panelHost;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(panelTenantRewriteSql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $query = panelTenantRewriteSql($query);
        if ($fetchMode === null) {
            return parent::query($query);
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec(panelTenantRewriteSql($statement));
    }
}

function panelTenantId(): int
{
    $db = panelDb();
    return $db instanceof PanelTenantPDO ? $db->panelTenantId() : 0;
}

function panelEnsureTenantIsolationSchema(PDO $pdo): void
{
    $tables = panelTenantCriticalTables();

    foreach ($tables as $table) {
        try {
            $cols = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll();
            $known = [];
            foreach ($cols as $col) {
                $known[(string)($col['name'] ?? '')] = true;
            }
            if (!isset($known['tenant_id'])) {
                $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN tenant_id INTEGER NOT NULL DEFAULT 0');
            }
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant ON ' . $table . '(tenant_id)');
        } catch (Throwable $e) {
            /* A tabela pode ainda não ter sido criada; será tentado no próximo request. */
        }
    }

    foreach ($tables as $table) {
        $safe = preg_replace('/[^a-z0-9_]/i', '', $table);
        if ($safe === '') continue;

        try {
            $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_{$safe}_tenant_insert_guard
                BEFORE INSERT ON {$safe}
                WHEN COALESCE(NEW.tenant_id,-999999) <> panel_tenant_id()
                BEGIN
                    SELECT RAISE(ABORT,'TENANT_INSERT_DENIED');
                END");

            $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_{$safe}_tenant_update_guard
                BEFORE UPDATE ON {$safe}
                WHEN OLD.tenant_id <> panel_tenant_id()
                  OR NEW.tenant_id <> OLD.tenant_id
                BEGIN
                    SELECT RAISE(ABORT,'TENANT_UPDATE_DENIED');
                END");

            $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_{$safe}_tenant_delete_guard
                BEFORE DELETE ON {$safe}
                WHEN OLD.tenant_id <> panel_tenant_id()
                BEGIN
                    SELECT RAISE(ABORT,'TENANT_DELETE_DENIED');
                END");
        } catch (Throwable $e) {
        }
    }

    /* Integridade entre tabelas: um tenant não pode referenciar IDs de outro. */
    try {
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_plans_tenant_refs_insert
            BEFORE INSERT ON plans
            WHEN NOT EXISTS(SELECT 1 FROM servers s WHERE s.id=NEW.server_id AND s.tenant_id=panel_tenant_id())
            BEGIN SELECT RAISE(ABORT,'TENANT_SERVER_REFERENCE_DENIED'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_plans_tenant_refs_update
            BEFORE UPDATE OF server_id ON plans
            WHEN NOT EXISTS(SELECT 1 FROM servers s WHERE s.id=NEW.server_id AND s.tenant_id=panel_tenant_id())
            BEGIN SELECT RAISE(ABORT,'TENANT_SERVER_REFERENCE_DENIED'); END");

        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_clients_tenant_refs_insert
            BEFORE INSERT ON clients
            WHEN NOT EXISTS(SELECT 1 FROM servers s WHERE s.id=NEW.server_id AND s.tenant_id=panel_tenant_id())
              OR (COALESCE(NEW.plan_id,0)>0 AND NOT EXISTS(SELECT 1 FROM plans p WHERE p.id=NEW.plan_id AND p.tenant_id=panel_tenant_id()))
              OR (COALESCE(NEW.reseller_id,0)>0 AND NOT EXISTS(SELECT 1 FROM resellers r WHERE r.id=NEW.reseller_id AND r.tenant_id=panel_tenant_id()))
            BEGIN SELECT RAISE(ABORT,'TENANT_CLIENT_REFERENCE_DENIED'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_clients_tenant_refs_update
            BEFORE UPDATE OF server_id,plan_id,reseller_id ON clients
            WHEN NOT EXISTS(SELECT 1 FROM servers s WHERE s.id=NEW.server_id AND s.tenant_id=panel_tenant_id())
              OR (COALESCE(NEW.plan_id,0)>0 AND NOT EXISTS(SELECT 1 FROM plans p WHERE p.id=NEW.plan_id AND p.tenant_id=panel_tenant_id()))
              OR (COALESCE(NEW.reseller_id,0)>0 AND NOT EXISTS(SELECT 1 FROM resellers r WHERE r.id=NEW.reseller_id AND r.tenant_id=panel_tenant_id()))
            BEGIN SELECT RAISE(ABORT,'TENANT_CLIENT_REFERENCE_DENIED'); END");

        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_generated_tests_tenant_refs_insert
            BEFORE INSERT ON generated_tests
            WHEN NOT EXISTS(SELECT 1 FROM servers s WHERE s.id=NEW.server_id AND s.tenant_id=panel_tenant_id())
              OR NOT EXISTS(SELECT 1 FROM plans p WHERE p.id=NEW.plan_id AND p.tenant_id=panel_tenant_id())
              OR (COALESCE(NEW.reseller_id,0)>0 AND NOT EXISTS(SELECT 1 FROM resellers r WHERE r.id=NEW.reseller_id AND r.tenant_id=panel_tenant_id()))
            BEGIN SELECT RAISE(ABORT,'TENANT_TEST_REFERENCE_DENIED'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_generated_tests_tenant_refs_update
            BEFORE UPDATE OF server_id,plan_id,reseller_id ON generated_tests
            WHEN NOT EXISTS(SELECT 1 FROM servers s WHERE s.id=NEW.server_id AND s.tenant_id=panel_tenant_id())
              OR NOT EXISTS(SELECT 1 FROM plans p WHERE p.id=NEW.plan_id AND p.tenant_id=panel_tenant_id())
              OR (COALESCE(NEW.reseller_id,0)>0 AND NOT EXISTS(SELECT 1 FROM resellers r WHERE r.id=NEW.reseller_id AND r.tenant_id=panel_tenant_id()))
            BEGIN SELECT RAISE(ABORT,'TENANT_TEST_REFERENCE_DENIED'); END");

        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_resellers_tenant_parent_insert
            BEFORE INSERT ON resellers
            WHEN COALESCE(NEW.master_reseller_id,0)>0
             AND NOT EXISTS(SELECT 1 FROM resellers r WHERE r.id=NEW.master_reseller_id AND r.tenant_id=panel_tenant_id())
            BEGIN SELECT RAISE(ABORT,'TENANT_RESELLER_PARENT_DENIED'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_resellers_tenant_parent_update
            BEFORE UPDATE OF master_reseller_id ON resellers
            WHEN COALESCE(NEW.master_reseller_id,0)>0
             AND NOT EXISTS(SELECT 1 FROM resellers r WHERE r.id=NEW.master_reseller_id AND r.tenant_id=panel_tenant_id())
            BEGIN SELECT RAISE(ABORT,'TENANT_RESELLER_PARENT_DENIED'); END");
    } catch (Throwable $e) {
    }
}

function wsR71EnsureConsentColumn(PDO $pdo): void
{
    $cols=$pdo->query('PRAGMA table_info(servers)')->fetchAll(PDO::FETCH_ASSOC);
    if (in_array('renew_http_consent',array_column($cols,'name'),true)) return;
    try {
        $pdo->exec("ALTER TABLE servers ADD COLUMN renew_http_consent TEXT NOT NULL DEFAULT ''");
    } catch (PDOException $e) {
        $cols=$pdo->query('PRAGMA table_info(servers)')->fetchAll(PDO::FETCH_ASSOC);
        if (!in_array('renew_http_consent',array_column($cols,'name'),true)) throw $e;
    }
}

function panelDb(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (
        !class_exists('PDO')
        || !in_array(
            'sqlite',
            PDO::getAvailableDrivers(),
            true
        )
    ) {
        throw new RuntimeException(
            'PDO SQLite não está habilitado nesta hospedagem.'
        );
    }

    // R7 CLI operates on an already deployed database. The normal bootstrap
    // imports generated tests into clients and must never run in a lab command.
    $existingOnly = PHP_SAPI === 'cli' && defined('WS_R7_EXISTING_DATABASE') && WS_R7_EXISTING_DATABASE;
    if ($existingOnly && !is_file(PANEL_DB_FILE)) {
        throw new RuntimeException('Banco WebStream efetivo ausente.');
    }
    $dir = dirname(PANEL_DB_FILE);

    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $pdo = new PanelTenantPDO('sqlite:' . PANEL_DB_FILE);

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    // Timeout is connection-local: configure it before any potentially locking PRAGMA.
    $pdo->exec('PRAGMA busy_timeout=5000');
    if ($existingOnly) {
        $pdo->exec('PRAGMA foreign_keys=ON');
        return $pdo;
    }
    // WAL is persistent. Do not request a journal-mode transition on every request.
    $currentJournalMode = strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn());
    if ($currentJournalMode !== 'wal') {
        $newJournalMode = strtolower((string)$pdo->query('PRAGMA journal_mode=WAL')->fetchColumn());
        if ($newJournalMode !== 'wal') {
            throw new RuntimeException('Nao foi possivel habilitar o modo WAL do SQLite.');
        }
    }
    $pdo->exec('PRAGMA foreign_keys=ON');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS servers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 0,

            type TEXT NOT NULL DEFAULT \'XUIONE\',
            connection_type TEXT NOT NULL DEFAULT \'IPTV\',

            name TEXT NOT NULL,
            base_url TEXT NOT NULL,
            api_endpoint TEXT NOT NULL DEFAULT \'\',
            api_key_enc TEXT NOT NULL,

            api_version INTEGER NOT NULL DEFAULT 1,
            use_proxy INTEGER NOT NULL DEFAULT 0,

            reseller_group_id TEXT NOT NULL DEFAULT \'\',
            reseller_group_name TEXT NOT NULL DEFAULT \'\',
            groups_json TEXT NOT NULL DEFAULT \'[]\',

            sort_order INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT \'active\',

            timezone TEXT NOT NULL DEFAULT \'\',
            timezone_source TEXT NOT NULL DEFAULT \'\',

            save_action TEXT NOT NULL DEFAULT \'none\',

            dns_main TEXT NOT NULL DEFAULT \'\',
            dns_random TEXT NOT NULL DEFAULT \'\',
            default_client_password TEXT NOT NULL DEFAULT \'\',

            template_language TEXT NOT NULL DEFAULT \'pt-BR\',
            template_text TEXT NOT NULL DEFAULT \'\',

            charge_monthly_clients INTEGER NOT NULL DEFAULT 0,
            monthly_connection_deduction INTEGER NOT NULL DEFAULT 0,
            save_clients_single_reseller INTEGER NOT NULL DEFAULT 0,

            allow_restreamer INTEGER NOT NULL DEFAULT 0,
            allow_mass_migration INTEGER NOT NULL DEFAULT 0,
            allow_multiserver INTEGER NOT NULL DEFAULT 0,

            max_connections INTEGER NOT NULL DEFAULT 0,
            max_clients INTEGER NOT NULL DEFAULT 0,

            connection_ok INTEGER NOT NULL DEFAULT 0,
            last_test_at TEXT,
            last_error TEXT NOT NULL DEFAULT \'\',

            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )'
    );

    wsR71EnsureConsentColumn($pdo);

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_servers_order
         ON servers(sort_order, id)'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS server_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            server_id INTEGER,
            action TEXT NOT NULL,
            details TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS plans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 0,

            server_id INTEGER NOT NULL,
            name TEXT NOT NULL,

            sort_order INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT \'active\',

            is_test INTEGER NOT NULL DEFAULT 0,
            show_quick_test INTEGER NOT NULL DEFAULT 0,

            price REAL NOT NULL DEFAULT 0,
            credits INTEGER NOT NULL DEFAULT 1,
            connections INTEGER NOT NULL DEFAULT 1,

            duration_value INTEGER NOT NULL DEFAULT 1,
            duration_unit TEXT NOT NULL DEFAULT \'months\',

            adult_content INTEGER NOT NULL DEFAULT 0,
            template_text TEXT NOT NULL DEFAULT \'\',

            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,

            FOREIGN KEY(server_id)
                REFERENCES servers(id)
                ON DELETE CASCADE
        )'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_plans_server
         ON plans(server_id, sort_order, id)'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_plans_quick_test
         ON plans(status, is_test, show_quick_test)'
    );

    /*
     * Migra instalações existentes sem apagar dados.
     */
    $planColumns = $pdo->query(
        'PRAGMA table_info(plans)'
    )->fetchAll();

    $knownPlanColumns = [];

    foreach ($planColumns as $column) {
        $knownPlanColumns[
            (string)($column['name'] ?? '')
        ] = true;
    }

    $planMigrations = [
        'remote_package_id'
            => "ALTER TABLE plans ADD COLUMN remote_package_id TEXT NOT NULL DEFAULT ''",
        'remote_package_name'
            => "ALTER TABLE plans ADD COLUMN remote_package_name TEXT NOT NULL DEFAULT ''",
        'remote_bouquets_json'
            => "ALTER TABLE plans ADD COLUMN remote_bouquets_json TEXT NOT NULL DEFAULT '[]'",
        'remote_package_json'
            => "ALTER TABLE plans ADD COLUMN remote_package_json TEXT NOT NULL DEFAULT '{}'",
        'my_price'
            => "ALTER TABLE plans ADD COLUMN my_price REAL",
    ];

    foreach ($planMigrations as $columnName => $sql) {
        if (!isset($knownPlanColumns[$columnName])) {
            $pdo->exec($sql);
        }
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS generated_tests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 0,
            plan_id INTEGER NOT NULL,
            server_id INTEGER NOT NULL,
            remote_line_id TEXT NOT NULL DEFAULT '',
            username TEXT NOT NULL,
            password_enc TEXT NOT NULL,
            expires_at TEXT NOT NULL DEFAULT '',
            response_json TEXT NOT NULL DEFAULT '{}',
            reseller_id INTEGER,
            reseller_name TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,

            FOREIGN KEY(plan_id)
                REFERENCES plans(id)
                ON DELETE CASCADE,

            FOREIGN KEY(server_id)
                REFERENCES servers(id)
                ON DELETE CASCADE
        )"
    );

    $generatedTestColumns = $pdo->query('PRAGMA table_info(generated_tests)')->fetchAll();
    $knownGeneratedTestColumns = [];
    foreach ($generatedTestColumns as $column) {
        $knownGeneratedTestColumns[(string)($column['name'] ?? '')] = true;
    }
    if (!isset($knownGeneratedTestColumns['reseller_id'])) {
        $pdo->exec('ALTER TABLE generated_tests ADD COLUMN reseller_id INTEGER');
    }
    if (!isset($knownGeneratedTestColumns['reseller_name'])) {
        $pdo->exec("ALTER TABLE generated_tests ADD COLUMN reseller_name TEXT NOT NULL DEFAULT ''");
    }

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_generated_tests_plan
         ON generated_tests(plan_id, created_at)'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_generated_tests_owner ON generated_tests(reseller_id,id)');


    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS clients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL DEFAULT 0,
            generated_test_id INTEGER UNIQUE,
            server_id INTEGER NOT NULL,
            plan_id INTEGER NOT NULL DEFAULT 0,
            remote_line_id TEXT NOT NULL DEFAULT '',
            username TEXT NOT NULL,
            password_enc TEXT NOT NULL,
            is_test INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'active',
            connections INTEGER NOT NULL DEFAULT 1,
            expires_at TEXT NOT NULL DEFAULT '',
            reseller_id INTEGER,
            reseller_name TEXT NOT NULL DEFAULT '',
            price REAL NOT NULL DEFAULT 0,
            customer_name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '',
            telegram TEXT NOT NULL DEFAULT '',
            whatsapp TEXT NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '',
            remote_json TEXT NOT NULL DEFAULT '{}',
            last_sync_at TEXT,
            last_error TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )"
    );

    $clientColumns = $pdo->query('PRAGMA table_info(clients)')->fetchAll();
    $knownClientColumns = [];
    foreach ($clientColumns as $column) {
        $knownClientColumns[(string)($column['name'] ?? '')] = true;
    }
    if (!isset($knownClientColumns['reseller_id'])) {
        $pdo->exec('ALTER TABLE clients ADD COLUMN reseller_id INTEGER');
    }

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_clients_server
         ON clients(server_id, status, id)'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_clients_owner ON clients(reseller_id,id)');

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_clients_plan
         ON clients(plan_id, is_test, status)'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_clients_username
         ON clients(username)'
    );

    panelEnsureTenantIsolationSchema($pdo);

    $pdo->exec(
        "INSERT OR IGNORE INTO clients(
            generated_test_id,
            server_id,
            plan_id,
            remote_line_id,
            username,
            password_enc,
            is_test,
            status,
            connections,
            expires_at,
            reseller_id,
            reseller_name,
            price,
            customer_name,
            email,
            telegram,
            whatsapp,
            notes,
            remote_json,
            last_sync_at,
            last_error,
            created_at,
            updated_at
        )
        SELECT
            gt.id,
            gt.server_id,
            gt.plan_id,
            gt.remote_line_id,
            gt.username,
            gt.password_enc,
            1,
            'active',
            COALESCE(p.connections, 1),
            gt.expires_at,
            gt.reseller_id,
            COALESCE(gt.reseller_name,''),
            0,
            '',
            '',
            '',
            '',
            '',
            gt.response_json,
            gt.created_at,
            '',
            gt.created_at,
            gt.created_at
        FROM generated_tests AS gt
        LEFT JOIN plans AS p
            ON p.id = gt.plan_id"
    );

    return $pdo;
}

function panelServerAudit(
    ?int $serverId,
    string $action,
    string $details = ''
): void {
    $db = panelDb();

    $st = $db->prepare(
        'INSERT INTO server_audit(
            server_id,
            action,
            details,
            created_at
        ) VALUES(
            :server_id,
            :action,
            :details,
            :created_at
        )'
    );

    $st->execute([
        ':server_id' => $serverId,
        ':action' => $action,
        ':details' => $details,
        ':created_at' => date('Y-m-d H:i:s'),
    ]);
}

function panelEncryptSecret(string $plain): string
{
    if ($plain === '') {
        return '';
    }

    $key = hash(
        'sha256',
        PANEL_APP_SECRET,
        true
    );

    if (
        function_exists('openssl_encrypt')
        && in_array(
            'aes-256-gcm',
            openssl_get_cipher_methods(),
            true
        )
    ) {
        $iv = random_bytes(12);
        $tag = '';

        $cipher = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($cipher !== false) {
            return 'gcm:'
                . base64_encode(
                    $iv
                    . $tag
                    . $cipher
                );
        }
    }

    /*
     * Fallback reversível para hospedagens sem OpenSSL.
     * O ideal é manter OpenSSL habilitado.
     */
    return 'b64:' . base64_encode($plain);
}

function panelDecryptSecret(string $stored): string
{
    if ($stored === '') {
        return '';
    }

    if (strpos($stored, 'gcm:') === 0) {
        $raw = base64_decode(
            substr($stored, 4),
            true
        );

        if (
            $raw === false
            || strlen($raw) < 29
        ) {
            return '';
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);

        $key = hash(
            'sha256',
            PANEL_APP_SECRET,
            true
        );

        $plain = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return $plain === false
            ? ''
            : $plain;
    }

    if (strpos($stored, 'b64:') === 0) {
        $plain = base64_decode(
            substr($stored, 4),
            true
        );

        return $plain === false
            ? ''
            : $plain;
    }

    /*
     * Compatibilidade caso exista dado antigo em texto puro.
     */
    return $stored;
}

function panelGetServer(int $id): ?array
{
    $st = panelDb()->prepare(
        'SELECT *
         FROM servers
         WHERE id = :id
         LIMIT 1'
    );

    $st->execute([
        ':id' => $id,
    ]);

    $row = $st->fetch();

    return is_array($row)
        ? $row
        : null;
}

function panelServerCount(): int
{
    return (int)panelDb()
        ->query('SELECT COUNT(*) FROM servers')
        ->fetchColumn();
}

function panelGetPlan(int $id): ?array
{
    $st = panelDb()->prepare(
        'SELECT
            p.*,
            s.name AS server_name,
            s.type AS server_type,
            s.connection_ok AS server_connection_ok,
            s.status AS server_status
         FROM plans AS p
         INNER JOIN servers AS s
            ON s.id = p.server_id
         WHERE p.id = :id
         LIMIT 1'
    );

    $st->execute([
        ':id' => $id,
    ]);

    $row = $st->fetch();

    return is_array($row)
        ? $row
        : null;
}

function panelPlanEffectivePrice(array $plan): float
{
    $myPrice = $plan['my_price'] ?? null;

    if ($myPrice !== null && $myPrice !== '' && is_numeric((string)$myPrice)) {
        return max(0.0, (float)$myPrice);
    }

    return max(0.0, (float)($plan['price'] ?? 0));
}

function panelPlanCount(): int
{
    return (int)panelDb()
        ->query('SELECT COUNT(*) FROM plans')
        ->fetchColumn();
}

function panelGetClient(int $id): ?array
{
    $st = panelDb()->prepare(
        'SELECT *
         FROM clients
         WHERE id = :id
         LIMIT 1'
    );
    $st->execute([':id' => $id]);
    $row = $st->fetch();

    return is_array($row) ? $row : null;
}

function panelClientCount(): int
{
    return (int)panelDb()
        ->query('SELECT COUNT(*) FROM clients')
        ->fetchColumn();
}

function panelDefaultTemplate(): string
{
    return <<<'TPL'
✅ *Usuário:* {username}
✅ *Senha:* {password}
📦 *Plano:* {package}
💳 *Assinar/Renovar Plano:* {pay_url}
💰 *Valor do Plano:* {plan_price}
📅 *Vencimento:* {expires_at}
🔄 *Conexões:* {connections}

🟠 *DNS XCIPTV:* {dns}
🟠 *DNS SMARTERS:* {dns}

🟢 *Link (M3U):* {dns}/get.php?username={username}&password={password}&type=m3u_plus&output=mpegts

🟢 *Link Curto (M3U):* http://e.{dns_host}/p/{username}/{password}/m3u

🟡 *Link (HLS):* {dns}/get.php?username={username}&password={password}&type=m3u_plus&output=hls

🟡 *Link Curto (HLS):* http://e.{dns_host}/p/{username}/{password}/hls

🔴 *Link (SSIPTV):* http://e.{dns_host}/p/{username}/{password}/ssiptv

📺 *WebPlayer:* http://xxxxxxxx/

✅ *PARA ANDROID:*
- PLAYSTORE
- EM BREVE
✅ *App EM APK (LINK DIRETO):*
*DOWNLOAD:* https://bit.ly/xxxxxx
TPL;
}


