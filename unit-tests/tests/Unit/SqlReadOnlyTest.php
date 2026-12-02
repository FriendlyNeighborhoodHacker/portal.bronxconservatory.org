<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../www/lib/SqlReadOnly.php';

/** The read-only SQL endpoint (docs/api-spec.md §4.18): it reads, the database itself stops it writing, and secrets stay out. */
final class SqlReadOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        test_reset_all();
        SqlReadOnly::setConnectionForTesting(null);
        fx_user('Sam', 'Secret', ['email' => 'sam@example.org', 'password_hash' => 'HASH-THAT-MUST-NOT-LEAK']);
    }

    protected function tearDown(): void
    {
        SqlReadOnly::setConnectionForTesting(null);
    }

    public function testItReads(): void
    {
        $result = SqlReadOnly::run("SELECT first_name, last_name FROM users WHERE email = 'sam@example.org'");
        $this->assertSame(['first_name', 'last_name'], $result['columns']);
        $this->assertSame([['Sam', 'Secret']], $result['rows']);
        $this->assertSame(1, $result['row_count']);
        $this->assertFalse($result['truncated']);
    }

    /** The guarantee: on this connection the server refuses writes, even ones that get past the text check. */
    public function testTheDatabaseItselfRefusesEveryKindOfWriteOnThisConnection(): void
    {
        $pdo = SqlReadOnly::connection();
        foreach ([
            "INSERT INTO locations (name) VALUES ('x')",
            "UPDATE users SET first_name = 'x'",
            'DELETE FROM users',
            'TRUNCATE TABLE users',
            'CREATE TABLE zz_should_not_exist (id INT)',
            'ALTER TABLE users ADD COLUMN zz INT',
            'DROP TABLE announcements',
            "REPLACE INTO locations (name) VALUES ('y')",
            "INSERT INTO ledger_entries (for_student_user_id, entry_date, accounting_type, entry_type, amount_cents) VALUES (1, CURDATE(), 'credit', 'payment', 100)",
        ] as $sql) {
            try {
                $pdo->exec($sql);
                $this->fail("the read-only connection ran: {$sql}");
            } catch (PDOException $e) {
                $this->assertStringContainsString('READ ONLY', $e->getMessage(), $sql);
            }
        }
        $this->assertSame('Sam', pdo()->query("SELECT first_name FROM users WHERE email = 'sam@example.org'")->fetchColumn(), 'nothing changed');
    }

    public function testOnlyOneReadingStatementIsAccepted(): void
    {
        foreach ([
            "UPDATE users SET first_name = 'x'" => 'Only SELECT',
            'DELETE FROM users' => 'Only SELECT',
            'SET SESSION TRANSACTION READ WRITE' => 'Only SELECT',
            'SELECT 1; DELETE FROM users' => 'one statement',
            "SELECT * FROM users INTO OUTFILE '/tmp/x'" => 'INTO OUTFILE',
            'SELECT * FROM users FOR UPDATE' => 'locking reads',
            'SELECT SLEEP(10)' => 'function is not allowed',
            '   ' => 'empty',
        ] as $sql => $why) {
            $this->assertStringContainsString($why, (string)SqlReadOnly::refusalReason($sql), $sql);
        }
        foreach (['SELECT 1', 'select 1;', 'WITH t AS (SELECT 1 AS n) SELECT n FROM t', 'SHOW TABLES', 'DESCRIBE users', 'EXPLAIN SELECT * FROM lessons'] as $sql) {
            $this->assertNull(SqlReadOnly::refusalReason($sql), $sql);
        }
        $this->expectException(InvalidArgumentException::class);
        SqlReadOnly::run('DELETE FROM users');
    }

    public function testSecretColumnsCannotBeNamedAndAreDroppedFromSelectStar(): void
    {
        foreach (['SELECT password_hash FROM users', 'SELECT u.password_hash AS x FROM users u', 'SELECT email_verify_token FROM users',
                  'SELECT password_reset_token_hash FROM users', 'SELECT token_hash FROM api_tokens', 'SELECT data FROM public_files',
                  'SELECT HEX(DATA) FROM private_files', 'SELECT payload_json FROM stripe_webhook_events'] as $sql) {
            $this->assertStringContainsString('not available', (string)SqlReadOnly::refusalReason($sql), $sql);
        }
        $result = SqlReadOnly::run('SELECT * FROM users');
        $this->assertContains('email', $result['columns']);
        foreach (SqlReadOnly::SECRET_COLUMNS['users'] as $secret) {
            $this->assertNotContains($secret, $result['columns']);
        }
        $this->assertStringNotContainsString('HASH-THAT-MUST-NOT-LEAK', json_encode($result));

        // "data" is only secret on the file tables; elsewhere it is an ordinary word.
        $this->assertNull(SqlReadOnly::refusalReason("SELECT 'data' AS data FROM lessons"));
        foreach (['public_files', 'private_files'] as $table) {
            $files = SqlReadOnly::run('SELECT * FROM ' . $table)['columns'];
            $this->assertContains('content_type', $files);
            $this->assertNotContains('data', $files, 'the file bytes are dropped from SELECT *');
        }
    }

    /**
     * A column that looks like a credential must be on the secret list, or
     * be named here as one that is not. A new column fails this test until
     * somebody has decided which it is.
     */
    public function testEveryColumnThatLooksLikeASecretIsAccountedFor(): void
    {
        $notSecrets = [
            'users.password_reset_expires_at',   // when a reset link stops working; a time, not a credential
            'api_requests.params_hash',          // a fingerprint of a request's parameters, used to spot a reused request_id
        ];
        $rows = pdo()->query(
            "SELECT table_name AS t, column_name AS c FROM information_schema.columns
             WHERE table_schema = DATABASE() AND column_name REGEXP 'token|hash|secret|password'"
        )->fetchAll();
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $name = $row['t'] . '.' . $row['c'];
            // A column that points at a token row (api_token_id) names a token; it is not one.
            if (str_ends_with((string)$row['c'], '_id')) {
                continue;
            }
            $this->assertTrue(
                in_array($row['c'], SqlReadOnly::SECRET_COLUMNS[$row['t']] ?? [], true) || in_array($name, $notSecrets, true),
                "{$name} looks like a secret: add it to SqlReadOnly::SECRET_COLUMNS, or to this test's list of columns that are not"
            );
        }
        // And every blob of file contents is withheld.
        foreach (pdo()->query("SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND data_type LIKE '%blob'")->fetchAll() as $row) {
            $this->assertContains($row['c'], SqlReadOnly::SECRET_COLUMNS[$row['t']] ?? [], $row['t'] . '.' . $row['c']);
        }
    }

    public function testRowsAreLimitedAndSaySo(): void
    {
        foreach (['A', 'B', 'C'] as $n) fx_user($n, 'Person');
        $result = SqlReadOnly::run('SELECT id FROM users ORDER BY id', 2);
        $this->assertSame(2, $result['row_count']);
        $this->assertTrue($result['truncated']);
    }

    public function testDescribeExplainsTablesColumnsAndKeys(): void
    {
        $tables = array_column(SqlReadOnly::describeTables(), null, 'name');
        $this->assertArrayHasKey('ledger_entries', $tables);
        $this->assertStringContainsString('SUM(debits)', $tables['ledger_entries']['comment'], 'the explanation written above the table in schema.sql');

        $users = SqlReadOnly::describeTable('users');
        $columns = array_column($users['columns'], null, 'name');
        $this->assertSame('primary', $columns['id']['key']);
        $this->assertTrue($columns['password_hash']['hidden']);
        $this->assertFalse($columns['email']['hidden']);

        $parenthood = SqlReadOnly::describeTable('parenthood');
        $this->assertContains(['column' => 'child_user_id', 'references' => 'users.id', 'on_delete' => 'CASCADE'], $parenthood['foreign_keys']);
        $this->assertNull(SqlReadOnly::describeTable('no_such_table'));
        $this->assertNull(SqlReadOnly::describeTable("users'; DROP TABLE users; --"));
    }
}
