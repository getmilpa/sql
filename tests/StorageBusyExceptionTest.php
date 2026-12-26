<?php

/**
 * This file is part of milpa/sql — opt-in transactional SQL and schema migrations for Milpa apps.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/sql
 */

declare(strict_types=1);

namespace Milpa\Sql\Tests;

use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\Sql\SqlException;
use Milpa\Sql\StorageBusyException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Test PDO error classification separately from real SQLite transaction boundaries. */
final class StorageBusyExceptionTest extends TestCase
{
    #[TestWith(['HY000', 5, '', true], 'SQLite busy')]
    #[TestWith(['HY000', 6, '', true], 'SQLite locked')]
    #[TestWith(['HY000', null, 'Database is locked', true], 'SQLite message')]
    #[TestWith(['HY000', 262, 'database table is locked: entries', true], 'SQLite shared cache')]
    #[TestWith(['55P03', 7, '', true], 'PostgreSQL lock unavailable')]
    #[TestWith(['40P01', null, '', true], 'PostgreSQL deadlock')]
    #[TestWith(['HY000', 1205, '', true], 'MySQL lock wait timeout')]
    #[TestWith(['40001', '1213', '', true], 'MySQL deadlock')]
    #[TestWith(['HY000', 1, 'no such table', false], 'bad statement')]
    #[TestWith(['HY000', '5x', 'unrelated', false], 'invalid code')]
    #[TestWith(['23000', 19, 'database is locked', false], 'unrelated SQLSTATE')]
    #[TestWith(['40001', 7, '', false], 'unrelated serialization failure')]
    public function testMatches(string $state, int|string|null $code, string $message, bool $matches): void
    {
        $error = new \PDOException($message);
        $error->errorInfo = [$state, $code, $message];

        self::assertSame($matches, StorageBusyException::matches($error));
    }

    public function testMatchesAlsoReadsTheDriverMessageAndSqlStateOnTheException(): void
    {
        $error = new class () extends \PDOException {
            public function __construct()
            {
                parent::__construct();
                $this->code = '55P03';
            }
        };
        self::assertTrue(StorageBusyException::matches($error));

        $error->errorInfo = ['HY000', null, 'database is locked'];
        self::assertTrue(StorageBusyException::matches($error));
        self::assertFalse(StorageBusyException::matches(new \PDOException('database is locked')));
    }

    public function testRetryDelayMustBePositive(): void
    {
        self::assertSame(1, (new StorageBusyException())->retryAfterSeconds);
        self::assertSame(7, (new StorageBusyException(retryAfterSeconds: 7))->retryAfterSeconds);
        $this->expectException(\InvalidArgumentException::class);
        new StorageBusyException(retryAfterSeconds: 0);
    }

    public function testExplicitMillisecondsOverridePdoSecondsOnEveryOpen(): void
    {
        $config = SqlConfig::fromArray([
            'dsn' => 'sqlite::memory:',
            'options' => [\PDO::ATTR_TIMEOUT => 3],
            'busyTimeoutMs' => 17,
        ]);
        $db = PdoConnection::fromConfig($config);
        self::assertFalse($db->isConnected());
        self::assertSame(17, $db->fetchScalar('PRAGMA busy_timeout'));
        $db->disconnect();
        self::assertSame(17, $db->fetchScalar('PRAGMA busy_timeout'));

        $default = new SqlConfig('sqlite::memory:', options: [\PDO::ATTR_TIMEOUT => 3]);
        self::assertNull($default->busyTimeoutMs);
        self::assertSame(3000, PdoConnection::fromConfig($default)->fetchScalar('PRAGMA busy_timeout'));

        $this->expectException(\InvalidArgumentException::class);
        SqlConfig::sqliteFile('storage.sqlite', busyTimeoutMs: -1);
    }

    public function testOrdinaryStatementFailuresKeepTheOriginalWrapper(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory(busyTimeoutMs: 0));
        try {
            $db->execute('INSERT INTO missing VALUES (1)');
            self::fail('A missing table must reject the statement.');
        } catch (SqlException $error) {
            self::assertSame(SqlException::class, $error::class);
            self::assertInstanceOf(\PDOException::class, $error->getPrevious());
        }
    }

    #[TestWith([false], 'deferred')]
    #[TestWith([true], 'immediate')]
    public function testABusyCommitRollsBackTheWriteAndAllowsRetry(bool $immediate): void
    {
        $file = tempnam(sys_get_temp_dir(), 'milpa-sql-');
        self::assertIsString($file);
        $db = PdoConnection::fromConfig(SqlConfig::sqliteFile($file, busyTimeoutMs: 0));
        $reader = new \PDO('sqlite:' . $file);

        try {
            $db->execute('PRAGMA journal_mode = DELETE');
            $db->execute('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
            $reader->beginTransaction();
            $count = $reader->query('SELECT COUNT(*) FROM entries');
            self::assertInstanceOf(\PDOStatement::class, $count);
            self::assertSame(0, $count->fetchColumn());
            $count->closeCursor();
            unset($count);

            $begin = $immediate ? $db->immediateTransaction(...) : $db->transaction(...);
            $write = static fn (PdoConnection $tx): int => $tx->execute('INSERT INTO entries VALUES (1)');
            try {
                $begin($write);
                self::fail('The reader should block the writer at commit.');
            } catch (StorageBusyException $error) {
                // SQLite counts successful statements even if the transaction rolls back.
                self::assertSame(1, $db->fetchScalar('SELECT total_changes()'));
                self::assertSame(1, $error->retryAfterSeconds);
                self::assertInstanceOf(\PDOException::class, $error->getPrevious());
            }
            self::assertFalse($db->inTransaction());
            $reader->rollBack();
            self::assertSame(0, $db->fetchScalar('SELECT COUNT(*) FROM entries'));
            self::assertSame(1, $begin($write));
        } finally {
            unset($reader);
            $db->disconnect();
            unlink($file);
        }
    }
}
