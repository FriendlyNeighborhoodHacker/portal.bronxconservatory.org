<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

/**
 * The read-only SQL API (docs/api-spec.md §4.18): a stopgap that lets the
 * an admin's agent answer any question about the data. It reads; it cannot
 * write. Four layers, the first of which is the guarantee:
 *
 *  1. Its own database connection, put in MySQL's read-only mode before
 *     anything runs, so the server itself refuses every statement that
 *     would change a table, whatever its text.
 *  2. One statement, and it must begin SELECT, WITH, SHOW, DESCRIBE or
 *     EXPLAIN (which is also what stops it switching the mode back).
 *  3. Secret columns stay out: naming one is refused, and a result column
 *     with a secret column's name is dropped (which covers SELECT *).
 *  4. A row limit and a time limit.
 */
class SqlReadOnly {
    public const DEFAULT_LIMIT = 200;
    public const MAX_LIMIT = 2000;
    public const TIME_LIMIT_MS = 5000;

    /** Columns that never leave the database through this API, by table. */
    public const SECRET_COLUMNS = [
        'users' => ['password_hash', 'email_verify_token', 'password_reset_token_hash'],
        'api_tokens' => ['token_hash'],
        'public_files' => ['data'],
        'private_files' => ['data'],
        'stripe_webhook_events' => ['payload_json'],
    ];

    /** "data" is an ordinary word; it is secret only alongside one of these tables. */
    private const DATA_TABLES = '/\\b(public_files|private_files)\\b/i';

    private static ?PDO $connection = null;

    /** Tests point this at their own read-only connection; null opens one. */
    public static function setConnectionForTesting(?PDO $pdo): void {
        self::$connection = $pdo;
    }

    /**
     * A connection of its own to the database the site is using, held
     * read-only by the server: SET SESSION TRANSACTION READ ONLY makes every
     * later transaction on it read-only, autocommit statements included.
     */
    public static function connection(): PDO {
        if (self::$connection === null) {
            $database = (string)pdo()->query('SELECT DATABASE()')->fetchColumn();
            $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $database . ';charset=utf8mb4', DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            if ((int)$pdo->query('SELECT @@session.transaction_read_only')->fetchColumn() !== 1) {
                throw new RuntimeException('The database did not accept read-only mode; the SQL API is refusing to run.');
            }
            try {
                $pdo->exec('SET SESSION MAX_EXECUTION_TIME = ' . self::TIME_LIMIT_MS);
            } catch (\Throwable $e) {
                // Servers without the variable just have no time limit; the row limit still applies.
            }
            self::$connection = $pdo;
        }
        return self::$connection;
    }

    /** Every secret column name, whatever its table. */
    public static function secretColumnNames(): array {
        return array_values(array_unique(array_merge(...array_values(self::SECRET_COLUMNS))));
    }

    /**
     * Why a statement is refused, or null when it may run. The check is on
     * the text and errs toward refusing; the read-only connection is what
     * actually prevents a write.
     */
    public static function refusalReason(string $sql): ?string {
        $text = trim($sql);
        $text = rtrim($text, "; \t\n\r");
        if ($text === '') {
            return 'The statement is empty.';
        }
        if (str_contains($text, ';')) {
            return 'Send one statement, without semicolons.';
        }
        if (!preg_match('/^\s*(select|with|show|describe|desc|explain)\b/i', $text)) {
            return 'Only SELECT, WITH, SHOW, DESCRIBE and EXPLAIN statements are allowed.';
        }
        if (preg_match('/\binto\s+(outfile|dumpfile|@)/i', $text) || preg_match('/\bfor\s+(update|share)\b|\block\s+in\s+share\s+mode\b/i', $text)) {
            return 'INTO OUTFILE, INTO a variable and locking reads are not allowed.';
        }
        if (preg_match('/\b(sleep|benchmark|get_lock|release_lock|load_file)\s*\(/i', $text)) {
            return 'That function is not allowed here.';
        }
        foreach (self::SECRET_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $names = $column === 'data'
                    ? preg_match(self::DATA_TABLES, $text) && preg_match('/\bdata\b/i', $text)
                    : preg_match('/\b' . preg_quote($column, '/') . '\b/i', $text);
                if ($names) {
                    return "The column {$table}.{$column} is not available through the SQL API.";
                }
            }
        }
        return null;
    }

    /**
     * Run one read-only statement. Returns ['columns' => [...], 'rows' =>
     * [[...], ...] (each a list in column order), 'row_count', 'truncated'].
     * Throws InvalidArgumentException with the reason when it is refused.
     */
    public static function run(string $sql, int $limit = self::DEFAULT_LIMIT): array {
        $reason = self::refusalReason($sql);
        if ($reason !== null) {
            throw new InvalidArgumentException($reason);
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $st = self::connection()->query(rtrim(trim($sql), "; \t\n\r"));
        $secret = self::secretColumnNames();
        $dataIsSecret = (bool)preg_match(self::DATA_TABLES, $sql);
        $columns = [];
        $keep = [];
        for ($i = 0; $i < $st->columnCount(); $i++) {
            $name = (string)($st->getColumnMeta($i)['name'] ?? "column_{$i}");
            $lower = strtolower($name);
            if (in_array($lower, $secret, true) && ($lower !== 'data' || $dataIsSecret)) {
                continue;   // reached by SELECT *: dropped, not returned
            }
            $columns[] = $name;
            $keep[] = $i;
        }
        $rows = [];
        $truncated = false;
        while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
            if (count($rows) >= $limit) {
                $truncated = true;
                break;
            }
            $rows[] = array_map(fn($i) => $row[$i], $keep);
        }
        $st->closeCursor();
        return ['columns' => $columns, 'rows' => $rows, 'row_count' => count($rows), 'truncated' => $truncated];
    }

    /**
     * What schema.sql says about each table: the comment lines written
     * directly above its CREATE TABLE, which is where this project explains
     * its tables (the database itself only carries column comments).
     * [table => text]; empty when schema.sql is not on this server.
     */
    public static function tableNotesFromSchemaFile(?string $path = null): array {
        $path ??= (defined('MIGRATIONS_DIR') && trim((string)MIGRATIONS_DIR) !== '' ? dirname(rtrim((string)MIGRATIONS_DIR, '/')) : dirname(__DIR__, 2)) . '/schema.sql';
        if (!is_file($path)) {
            return [];
        }
        $notes = [];
        $pending = [];
        foreach (preg_split('/\R/', (string)file_get_contents($path)) ?: [] as $line) {
            if (preg_match('/^--\s?(.*)$/', $line, $m)) {
                if (!preg_match('/^=+ .* =+$/', trim($m[1]))) {   // "===== Section =====" headings are not about one table
                    $pending[] = trim($m[1]);
                }
            } elseif (preg_match('/^CREATE TABLE\s+`?(\w+)`?/i', $line, $m)) {
                $notes[$m[1]] = trim(implode(' ', $pending));
                $pending = [];
            } elseif (trim($line) !== '') {
                $pending = [];
            }
        }
        return array_filter($notes, fn($n) => $n !== '');
    }

    /** Every table with its schema.sql comment and an approximate row count. */
    public static function describeTables(): array {
        $rows = self::connection()->query(
            "SELECT table_name AS name, table_comment AS comment, table_rows AS approximate_rows
             FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name"
        )->fetchAll();
        $notes = self::tableNotesFromSchemaFile();
        return array_map(fn($r) => ['name' => (string)$r['name'], 'comment' => (string)$r['comment'] !== '' ? (string)$r['comment'] : ($notes[(string)$r['name']] ?? ''),
                                    'approximate_rows' => (int)$r['approximate_rows']], $rows);
    }

    /**
     * One table: its columns (name, type, nullable, default, key, comment;
     * `hidden` for the ones this API will not return) and what each foreign
     * key points at. Null when there is no such table.
     */
    public static function describeTable(string $table): ?array {
        $pdo = self::connection();
        $st = $pdo->prepare("SELECT table_name AS name, table_comment AS comment FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? AND table_type = 'BASE TABLE'");
        $st->execute([$table]);
        $info = $st->fetch();
        if (!$info) {
            return null;
        }
        $name = (string)$info['name'];
        $st = $pdo->prepare(
            'SELECT column_name AS name, column_type AS type, is_nullable AS nullable, column_default AS default_value, column_key AS column_key, extra AS extra, column_comment AS comment
             FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position'
        );
        $st->execute([$name]);
        $hidden = self::SECRET_COLUMNS[$name] ?? [];
        $columns = array_map(fn($c) => [
            'name' => (string)$c['name'], 'type' => (string)$c['type'], 'nullable' => $c['nullable'] === 'YES', 'default' => $c['default_value'],
            'key' => ['PRI' => 'primary', 'UNI' => 'unique', 'MUL' => 'indexed'][(string)$c['column_key']] ?? null,
            'auto_increment' => str_contains((string)$c['extra'], 'auto_increment'), 'comment' => (string)$c['comment'],
            'hidden' => in_array((string)$c['name'], $hidden, true),
        ], $st->fetchAll());
        $st = $pdo->prepare(
            'SELECT k.column_name AS column_name, k.referenced_table_name AS references_table, k.referenced_column_name AS references_column, r.delete_rule AS on_delete
             FROM information_schema.key_column_usage k
             INNER JOIN information_schema.referential_constraints r ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name
             WHERE k.table_schema = DATABASE() AND k.table_name = ? AND k.referenced_table_name IS NOT NULL ORDER BY k.column_name'
        );
        $st->execute([$name]);
        $keys = array_map(fn($k) => ['column' => (string)$k['column_name'], 'references' => $k['references_table'] . '.' . $k['references_column'], 'on_delete' => (string)$k['on_delete']], $st->fetchAll());
        $comment = (string)$info['comment'] !== '' ? (string)$info['comment'] : (self::tableNotesFromSchemaFile()[$name] ?? '');
        return ['name' => $name, 'comment' => $comment, 'columns' => $columns, 'foreign_keys' => $keys];
    }
}
