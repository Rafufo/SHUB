<?php
// Database functions used by the GAzie accounting routines on PostgreSQL.
defined('MYSQLI_ASSOC') || define('MYSQLI_ASSOC', 1);
defined('MYSQLI_NUM') || define('MYSQLI_NUM', 2);
defined('MYSQLI_TRANS_START_READ_ONLY') || define('MYSQLI_TRANS_START_READ_ONLY', 4);

final class LedgerResult {
    private int $index = 0;

    public function __construct(private array $rows) {}

    public function fetch_all(int $mode = MYSQLI_ASSOC): array {
        return $mode === MYSQLI_NUM ? array_map('array_values', $this->rows) : $this->rows;
    }

    public function next(): ?array {
        return $this->rows[$this->index++] ?? null;
    }

    public function count(): int {
        return count($this->rows);
    }
}

final class LedgerDatabase {
    private PDO $connection;
    private array $columns = [];
    public int $insert_id = 0;
    public int $affected_rows = 0;

    public function __construct(string $host, string $port, string $database, string $user, string $password, string $organization) {
        if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $organization)) {
            throw new RuntimeException('Contesto contabile non valido.');
        }
        $this->connection = new PDO("pgsql:host=$host;port=$port;dbname=$database;connect_timeout=5", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->connection->exec("SET search_path TO shub_ledger, pg_catalog; SET statement_timeout TO '25s'; SET lock_timeout TO '8s'");
        $scope = $this->connection->prepare("SELECT set_config('shub.organization', ?, false)");
        $scope->execute([$organization]);
    }

    public function begin_transaction(int $mode = 0): void {
        $this->connection->beginTransaction();
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'.($mode === MYSQLI_TRANS_START_READ_ONLY ? ' READ ONLY' : ''));
    }

    public function begin_write(): void {
        // READ COMMITTED gives a writer the latest state after acquiring the lock.
        $this->connection->beginTransaction();
        $this->connection->exec("SELECT pg_advisory_xact_lock(hashtextextended(current_setting('shub.organization'), 0))");
    }

    public function commit(): void {
        $this->connection->commit();
    }

    public function rollback(): void {
        if ($this->connection->inTransaction()) $this->connection->rollBack();
    }

    public function execute_query(string $sql, array $parameters = []): LedgerResult {
        $sql = ledger_sql($sql);
        $identity = null;
        if (preg_match('/\A\s*INSERT\s+INTO\s+("?[a-z0-9_]+"?)/i', $sql, $match)) {
            $table = trim($match[1], '"');
            foreach ($this->columns($table) as $column => $type) {
                if ($type['is_identity'] === 'YES') {
                    $identity = ledger_identifier($column);
                    $sql = rtrim($sql, "; \t\r\n") . " RETURNING $identity";
                    break;
                }
            }
        }
        $result = $this->connection->prepare($sql);
        foreach (array_values($parameters) as $index => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value), is_bool($value) => PDO::PARAM_INT,
                is_resource($value) => PDO::PARAM_LOB,
                default => PDO::PARAM_STR,
            };
            $result->bindValue($index + 1, is_bool($value) ? (int)$value : $value, $type);
        }
        $result->execute();
        $this->affected_rows = $result->rowCount();
        $rows = $result->columnCount() ? $result->fetchAll() : [];
        if ($identity !== null && $rows) $this->insert_id = (int)array_values($rows[0])[0];
        foreach ($rows as &$row) {
            foreach ($row as &$value) {
                if (is_resource($value)) $value = stream_get_contents($value);
            }
            unset($value);
        }
        unset($row);
        return new LedgerResult($rows);
    }

    private function columns(string $table): array {
        if (!isset($this->columns[$table])) {
            $query = $this->connection->prepare("SELECT column_name,data_type,is_identity FROM information_schema.columns WHERE table_schema='shub_ledger' AND table_name=? ORDER BY ordinal_position");
            $query->execute([$table]);
            $this->columns[$table] = array_column($query->fetchAll(), null, 'column_name');
        }
        return $this->columns[$table];
    }

    public function insert(string $table, array $values): int {
        $columns = [];
        $params = [];
        foreach ($this->columns($table) as $name => $info) {
            if ($info['is_identity'] === 'YES' || $name === 'organization_id' || !isset($values[$name])) continue;
            $value = $values[$name];
            if ($value === '' && !in_array($info['data_type'], ['character varying','text','bytea'], true)) continue;
            $columns[] = ledger_identifier($name);
            $params[] = $value;
        }
        $this->execute_query('INSERT INTO '.ledger_identifier($table).' ('.implode(',', $columns).') VALUES ('.implode(',', array_fill(0, count($columns), '?')).')', $params);
        return $this->insert_id;
    }
}

function ledger_identifier(string $name): string {
    if (!preg_match('/\A[a-z0-9_]+\z/i', $name)) throw new RuntimeException('Nome contabile non valido.');
    return '"'.strtolower($name).'"';
}

function ledger_sql(string $sql): string {
    // Keep SQL string literals intact while normalizing the legacy integer operator and identifiers.
    $parts = preg_split("/('(?:''|[^'])*')/s", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
    for ($i = 0; $i < count($parts); $i += 2) {
        $parts[$i] = preg_replace('/\bDIV\b/i', '/', str_replace('`', '"', $parts[$i]));
    }
    return implode('', $parts);
}

function connectToDB(): void {
    global $link, $Host, $User, $Password, $Database;
    $link = new LedgerDatabase($Host, getenv('SHUB_BOOK_PORT') ?: '5432', $Database, $User, $Password, getenv('SHUB_BOOK_ORGANIZATION') ?: '');
}

function gaz_dbi_query($query, $ar = false) {
    global $link;
    $result = $link->execute_query($query);
    return $ar ? $link->affected_rows : $result;
}

function gaz_dbi_fetch_array($result, $mode = '') {
    $row = $result->next();
    return $row && ($mode === 'NUM' || $mode === MYSQLI_NUM) ? array_values($row) : $row;
}

function gaz_dbi_fetch_assoc($result) { return $result->next(); }
function gaz_dbi_num_rows($result) { return $result->count(); }
function gaz_dbi_last_id() { global $link; return $link->insert_id; }
function gaz_dbi_fetch_object($result) { $row = $result->next(); return $row ? (object)$row : null; }

function gaz_dbi_dyn_query($select, $table, $where = 1, $orderby = 2, $offset = 0, $limit = 2000000, $groupby = '') {
    if ($table === 'gaz_001expdoc' && $select === '*') {
        // The purchase posting service consumes these names from the original GAzie schema.
        $select .= ', datascadenzapagamento AS "DataScadenzaPagamento", modalitapagamento AS "ModalitaPagamento", importopagamento AS "ImportoPagamento"';
    }
    $query = "SELECT $select FROM $table";
    if ($where !== '' && $where != '1') $query .= " WHERE $where";
    if ($groupby !== '') $query .= " GROUP BY $groupby";
    if ($orderby != 2) $query .= " ORDER BY $orderby";
    return gaz_dbi_query($query.' LIMIT '.(int)$limit.' OFFSET '.(int)$offset);
}

function gaz_dbi_get_row($table, $field, $value, $other = '', $cell = '*') {
    global $link;
    $field = preg_replace('/\bcodice(?=\s+LIKE\b)/i', 'codice::text', $field);
    $row = $link->execute_query("SELECT $cell FROM $table WHERE $field = ? $other LIMIT 1", [$value])->next();
    return $cell === '*' ? $row : ($row[$cell] ?? '');
}

function gaz_dbi_put_query($table, $where, $field, $value) {
    global $link;
    return $link->execute_query("UPDATE $table SET ".ledger_identifier($field)." = ? WHERE $where", [$value]);
}

function gaz_dbi_put_row($table, $whereField, $whereValue, $field, $value) {
    global $link;
    return $link->execute_query("UPDATE $table SET ".ledger_identifier($field).' = ? WHERE '.ledger_identifier($whereField).' = ?', [$value, $whereValue]);
}

function gaz_dbi_table_insert($table, $values): int {
    global $link, $gTables;
    return $link->insert($gTables[$table], $values + ['adminid' => $_SESSION['user_name']]);
}

function gaz_dbi_insert_anagra($values): int { return gaz_dbi_table_insert('anagra', $values); }
function rigmoiInsert($values): int { return gaz_dbi_table_insert('rigmoi', $values); }
function rigmocInsert($values): int { return gaz_dbi_table_insert('rigmoc', $values); }
function paymovInsert($values): int { return gaz_dbi_table_insert('paymov', $values); }
function rigbroInsert($values): int { return gaz_dbi_table_insert('rigbro', $values); }
function rigdocInsert($values): int { return gaz_dbi_table_insert('rigdoc', $values); }
function tesbroInsert($values): int { return gaz_dbi_table_insert('tesbro', $values); }
function tesdocInsert($values): int { return gaz_dbi_table_insert('tesdoc', $values); }
function tesmovInsert($values): int { return gaz_dbi_table_insert('tesmov', $values); }
