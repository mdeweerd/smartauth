<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Module SQL files: a fresh install runs llx_*.sql then *.key.sql, an
 * installed module replays update_*.sql at each activation. So an update
 * file holds ALTER TABLE only, an index belongs to a .key.sql, and every
 * column an update adds must also be in the CREATE TABLE.
 *
 * @coversNothing
 */
class SqlFilesConventionTest extends TestCase
{
    /**
     * @return string[] Statements of a SQL file, comments stripped
     */
    private function statements(string $file): array
    {
        $sql = preg_replace('/--[^\n]*/', '', (string) file_get_contents($file));
        return array_values(array_filter(array_map('trim', explode(';', (string) $sql)), 'strlen'));
    }

    private function sqlDir(): string
    {
        return dirname(__DIR__, 3) . '/sql';
    }

    public function testUpdateFilesOnlyAlterTables(): void
    {
        $offenders = [];
        foreach (glob($this->sqlDir() . '/update_*.sql') as $file) {
            $statements = $this->statements($file);
            if ($statements === []) {
                $offenders[] = basename($file) . ': empty';
            }
            foreach ($statements as $statement) {
                if (!preg_match('/^ALTER\s+TABLE\b/i', $statement)) {
                    $offenders[] = basename($file) . ': ' . strtok($statement, "\n");
                } elseif (preg_match('/\bADD\s+(UNIQUE\s+)?(INDEX|KEY)\b/i', $statement)) {
                    $offenders[] = basename($file) . ': index belongs to a .key.sql';
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testColumnsAddedByUpdatesAreInTheCreateTable(): void
    {
        $creates = [];
        foreach (glob($this->sqlDir() . '/llx_*.sql') as $file) {
            if (substr($file, -8) === '.key.sql') {
                continue;
            }
            foreach ($this->statements($file) as $statement) {
                if (preg_match('/^CREATE\s+TABLE\s+(\w+)/i', $statement, $m)) {
                    $creates[strtolower($m[1])] = strtolower($statement);
                }
            }
        }

        // A column renamed by a later update lives on under its new name.
        $renamed = [];
        foreach (glob($this->sqlDir() . '/update_*.sql') as $file) {
            foreach ($this->statements($file) as $statement) {
                if (preg_match('/^ALTER\s+TABLE\s+`?(\w+)`?\s+CHANGE\s+(?:COLUMN\s+)?`?(\w+)`?/i', $statement, $m)) {
                    $renamed[strtolower($m[1] . '.' . $m[2])] = true;
                }
            }
        }

        $missing = [];
        foreach (glob($this->sqlDir() . '/update_*.sql') as $file) {
            foreach ($this->statements($file) as $statement) {
                if (!preg_match('/^ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+(?:COLUMN\s+)?`?(\w+)`?/i', $statement, $m)) {
                    continue;
                }
                $table = strtolower($m[1]);
                if (strpos($table, 'llx_smartauth_') !== 0 || in_array(strtoupper($m[2]), ['INDEX', 'UNIQUE', 'KEY', 'CONSTRAINT'], true) || isset($renamed[$table . '.' . strtolower($m[2])])) {
                    continue;
                }
                if (!isset($creates[$table]) || !preg_match('/\b' . preg_quote(strtolower($m[2]), '/') . '\b/', $creates[$table])) {
                    $missing[] = basename($file) . ': ' . $table . '.' . $m[2];
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function testDataScriptsOnlyInsertIgnore(): void
    {
        $offenders = [];
        $files = array_merge(glob($this->sqlDir() . '/data*.sql'), glob($this->sqlDir() . '/data/*.sql'));
        foreach ($files as $file) {
            foreach ($this->statements($file) as $statement) {
                if (!preg_match('/^INSERT\s+IGNORE\s+INTO\b/i', $statement)) {
                    $offenders[] = basename($file) . ': ' . strtok($statement, "\n");
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    /**
     * Columns read on every authenticated request, and by the log purge,
     * are indexed; the primary key is not indexed a second time.
     */
    public function testHotColumnsAreIndexed(): void
    {
        $expected = [
            'llx_smartauth_auth.key.sql' => ['fk_authid', 'family_id', 'fk_device_id', 'status', 'date_eol'],
            'llx_smartauth_logs.key.sql' => ['tms', 'entity'],
        ];
        foreach ($expected as $file => $columns) {
            $sql = implode(";\n", $this->statements($this->sqlDir() . '/' . $file));
            foreach ($columns as $column) {
                $this->assertMatchesRegularExpression('/(?:ADD INDEX \w+|CREATE INDEX \w+ ON \w+) \(' . $column . '\b/i', $sql, $file . ' misses an index on ' . $column);
            }
            $this->assertDoesNotMatchRegularExpression('/(?:ADD INDEX \w+|CREATE INDEX \w+ ON \w+) \(rowid\)/i', $sql, $file . ' indexes the primary key again');
        }
    }

    /**
     * An IPv6 address takes up to 45 characters.
     */
    public function testLoggedAddressesFitIpv6(): void
    {
        $sql = implode("\n", $this->statements($this->sqlDir() . '/llx_smartauth_logs.sql'));
        $this->assertMatchesRegularExpression('/\bip varchar\(45\)/i', $sql);
    }

    /**
     * A table without an entity column says how it stays within its tenant.
     */
    public function testTablesWithoutEntityExplainTheirIsolation(): void
    {
        $undocumented = [];
        foreach (glob($this->sqlDir() . '/llx_smartauth_*.sql') as $file) {
            if (substr($file, -8) === '.key.sql') {
                continue;
            }
            $raw = (string) file_get_contents($file);
            foreach ($this->statements($file) as $statement) {
                if (preg_match('/^CREATE\s+TABLE\s+(\w+)/i', $statement, $m) && !preg_match('/^\s*entity\b/im', $statement)
                    && strpos($raw, '-- No entity column:') === false) {
                    $undocumented[] = $m[1];
                }
            }
        }
        $this->assertSame([], $undocumented);
    }

    /**
     * A comment after SQL on the same line is "-- " with a space: MySQL
     * reads "--from" as code, and run_sql() strips only "-- " from Dolibarr
     * 23 on (up to 22 it stripped any "--"). "appuid integer, --from ..."
     * made the CREATE of llx_smartauth_auth fail there, while SQLite, which
     * accepts "--from", let the tests pass.
     */
    public function testInlineCommentsHaveASpaceAfterTheDashes(): void
    {
        $offenders = [];
        foreach (glob($this->sqlDir() . '/*.sql') as $file) {
            foreach (file($file) as $i => $line) {
                if (!preg_match('/^\s*--/', $line) && preg_match('/--(?![ \t\r\n]|$)/', $line)) {
                    $offenders[] = basename($file) . ':' . ($i + 1) . ': ' . trim($line);
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    /**
     * A CREATE TABLE ends like the core ones, ") ENGINE=innodb;": the
     * character set belongs to the database, and the SQLite and PostgreSQL
     * drivers only strip a bare engine clause. A trailing DEFAULT CHARSET
     * made the CREATE fail on an older SQLite test driver, silently, since
     * run_sql() tolerates the error and the module still activated. Column
     * COMMENT clauses failed the same way: document a column with a
     * trailing "-- " comment, as the core does.
     */
    public function testCreateTablesEndWithABareEngineClause(): void
    {
        $offenders = [];
        foreach (glob($this->sqlDir() . '/llx_*.sql') as $file) {
            if (substr($file, -8) === '.key.sql') {
                continue;
            }
            foreach ($this->statements($file) as $statement) {
                if (preg_match('/^CREATE\s+TABLE\s+(\w+)/i', $statement, $m) && !preg_match('/\)\s*ENGINE=innodb$/i', $statement)) {
                    $offenders[] = basename($file) . ': ' . $m[1];
                }
                if (preg_match('/^CREATE\s+TABLE\s+(\w+)/i', $statement, $m) && preg_match("/\\bCOMMENT\\s+'/i", $statement)) {
                    $offenders[] = basename($file) . ': ' . $m[1] . ' (column COMMENT)';
                }
            }
        }
        $this->assertSame([], $offenders);
    }
}
