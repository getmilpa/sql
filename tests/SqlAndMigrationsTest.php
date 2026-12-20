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

use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationException;
use Milpa\Sql\MigrationInterface;
use Milpa\Sql\MigrationRunner;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\Sql\SqlException;
use PHPUnit\Framework\TestCase;

/**
 * Comprehensive unit and contract tests for {@see SqlConfig}, {@see PdoConnection}, and {@see MigrationRunner}.
 */
final class SqlAndMigrationsTest extends TestCase
{
    public function testSqlConfigValidationFileFactoryAndPasswordRedaction(): void
    {
        $cfg = SqlConfig::fromArray([
            'dsn' => 'pgsql:host=127.0.0.1;dbname=app',
            'username' => 'milpa',
            'password' => 'super-secret',
            'options' => [\PDO::ATTR_TIMEOUT => 5, 'ignored' => true],
            'enabled' => true,
        ]);

        self::assertSame('pgsql', $cfg->driverPrefix());
        self::assertSame([\PDO::ATTR_TIMEOUT => 5], $cfg->options);
        $debug = $cfg->__debugInfo();
        self::assertSame('[REDACTED]', $debug['password']);
        self::assertSame('milpa', $debug['username']);

        $fileCfg = SqlConfig::sqliteFile('/tmp/example.sqlite');
        self::assertSame('sqlite:/tmp/example.sqlite', $fileCfg->dsn);
        self::assertNull($fileCfg->__debugInfo()['password']);

        try {
            new SqlConfig('invalid-dsn');
            self::fail('Expected InvalidArgumentException for invalid DSN.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('DSN', $error->getMessage());
        }

        try {
            SqlConfig::sqliteFile('   ');
            self::fail('Expected InvalidArgumentException for empty sqlite path.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('empty', $error->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        SqlConfig::fromArray(['username' => 'x']);
    }

    public function testPdoConnectionQueryHelpersFromPdoDisconnectAndBadDsnError(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $db = PdoConnection::fromPdo($pdo);
        self::assertTrue($db->isConnected());
        self::assertSame('sqlite', $db->driverName());

        $db->execute('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        self::assertSame(1, $db->execute('INSERT INTO items (name) VALUES (:n)', ['n' => 'first']));
        self::assertSame('1', $db->lastInsertId());

        $row = $db->fetchOne('SELECT id, name FROM items WHERE id = :id', ['id' => 1]);
        self::assertSame(['id' => 1, 'name' => 'first'], $row);
        self::assertNull($db->fetchOne('SELECT id, name FROM items WHERE id = :id', ['id' => 999]));
        self::assertNull($db->fetchScalar('SELECT name FROM items WHERE id = :id', ['id' => 999]));

        $db->disconnect();
        self::assertFalse($db->isConnected());
        self::assertSame('', $db->driverName());

        $bad = PdoConnection::fromConfig(new SqlConfig('nonexistent_driver_xyz:foo=bar'));
        $this->expectException(SqlException::class);
        $bad->query('SELECT 1');
    }

    public function testStatusIsReadOnlyEvenBeforeTheTrackingTableExists(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $runner = new MigrationRunner($db, 'App_Tracking');
        $migration = $this->makeMigration('v1', 'Create items', 'CREATE TABLE items (id INT)', 'DROP TABLE items');
        $db->execute('PRAGMA query_only = ON');
        $status = $runner->status([$migration]);

        self::assertSame([], $status->applied);
        self::assertSame(['v1'], $status->pending);
        self::assertSame(0, $db->fetchScalar("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'"));

        $db->execute('PRAGMA query_only = OFF');
        $runner->migrate([$migration]);
        $db->execute('PRAGMA query_only = ON');
        self::assertSame(['v1'], (new MigrationRunner($db, 'app_tracking'))->status([$migration])->applied);
        self::assertSame([], $runner->status([$migration])->pending);
    }

    public function testStatusPropagatesARealQueryFailure(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE milpa_migrations (wrong_column TEXT)');
        $this->expectException(SqlException::class);
        (new MigrationRunner($db))->status([]);
    }

    public function testPostgreSqlChecksTheSearchPathBeforeQueryingAMissingRelation(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('driverName')->willReturn('pgsql');
        $db->expects(self::once())->method('fetchScalar')->with('SELECT to_regclass(:name)', ['name' => 'app_versions'])->willReturn(null);
        $db->expects(self::never())->method('execute');
        $db->expects(self::never())->method('query');

        self::assertSame([], (new MigrationRunner($db, 'app_versions'))->status([])->applied);
    }

    public function testMySqlDistinguishesAMissingTableFromAPermissionError(): void
    {
        $missing = new \PDOException();
        $missing->errorInfo = ['42S02', 1146, 'Table does not exist'];
        $denied = new \PDOException();
        $denied->errorInfo = ['42000', 1142, 'SELECT denied'];
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('driverName')->willReturn('mysql');
        $db->expects(self::never())->method('execute');
        $db->expects(self::exactly(2))->method('query')->willReturnOnConsecutiveCalls(
            self::throwException(new SqlException('Missing', previous: $missing)),
            self::throwException(new SqlException('Denied', previous: $denied)),
        );
        $runner = new MigrationRunner($db);

        self::assertSame([], $runner->status([])->applied);
        $this->expectException(SqlException::class);
        $this->expectExceptionMessage('Denied');
        $runner->status([]);
    }

    public function testStatusPreservesTextKeysAndFiltersMalformedAppliedRows(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('driverName')->willReturn('sqlite');
        $db->method('fetchOne')->willReturn(['present' => 1]);
        $db->method('fetchScalar')->willReturn(1);
        $db->method('query')->willReturn([['version' => '01'], ['version' => 1], [], ['version' => '2']]);
        $a = $this->makeMigration('01', 'Padded', '', '');
        $b = $this->makeMigration('1', 'Unpadded', '', '');

        $status = (new MigrationRunner($db))->status([$b, $a]);
        self::assertSame(['01', '2'], $status->applied);
        self::assertSame(['1'], $status->pending);
        self::assertSame([], SqlConfig::fromArray(['dsn' => 'sqlite::memory:', 'options' => 'bad'])->options);
    }

    public function testNumericVersionsRemainStringsThroughMigrationRetryAndRollback(): void
    {
        $runner = new MigrationRunner(PdoConnection::fromConfig(SqlConfig::sqliteMemory()));
        $migration = $this->makeMigration('20261217', 'Create items', 'CREATE TABLE items (id INT)', 'DROP TABLE items');
        $versions = ['20261217'];

        self::assertSame($versions, $runner->status([$migration])->pending);
        self::assertSame($versions, $runner->migrate([$migration])->executed);
        self::assertSame($versions, $runner->status([$migration])->applied);
        self::assertSame([], $runner->status([$migration])->pending);
        self::assertSame($versions, $runner->migrate([$migration])->skipped);
        self::assertSame($versions, $runner->rollback([$migration])->rolledBack);
        self::assertSame($versions, $runner->status([$migration])->pending);
    }

    public function testMigrationRunnerMigrateSkipRollbackAndFailClosedGuards(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $runner = new MigrationRunner($db);

        $m2 = $this->makeMigration('002_add_col', 'Add tag column', 'ALTER TABLE docs ADD COLUMN tag TEXT', 'SELECT 1');
        $m1 = $this->makeMigration('001_create_docs', 'Create docs table', 'CREATE TABLE docs (id INTEGER PRIMARY KEY)', 'DROP TABLE docs');

        // Passes out of order -> runner sorts lexicographically.
        $firstRun = $runner->migrate([$m2, $m1]);
        self::assertSame(['001_create_docs', '002_add_col'], $firstRun->executed);
        self::assertSame([], $firstRun->skipped);

        // Idempotent second run skips both.
        $secondRun = $runner->migrate([$m1, $m2]);
        self::assertSame([], $secondRun->executed);
        self::assertSame(['001_create_docs', '002_add_col'], $secondRun->skipped);

        // Rollback 1 step reverts 002 only.
        $rb1 = $runner->rollback([$m1, $m2], steps: 1);
        self::assertSame(['002_add_col'], $rb1->rolledBack);
        self::assertSame(['001_create_docs'], $runner->status([$m1, $m2])->applied);
        self::assertSame(['002_add_col'], $runner->status([$m1, $m2])->pending);

        // Unknown migration during rollback fails closed.
        try {
            $runner->rollback([$m2], steps: 1);
            self::fail('Expected MigrationException for unknown applied migration.');
        } catch (MigrationException $error) {
            self::assertStringContainsString('001_create_docs', $error->getMessage());
        }

        // Failing down() rolls back cleanly.
        $failingDown = $this->makeMigration('001_create_docs', 'Bad down', 'SELECT 1', 'DROP TABLE missing_table_xyz');
        try {
            $runner->rollback([$failingDown], steps: 1);
            self::fail('Expected MigrationException on failing rollback.');
        } catch (MigrationException $error) {
            self::assertStringContainsString('Rollback', $error->getMessage());
        }

        // Invalid steps fails closed.
        try {
            $runner->rollback([$m1], steps: 0);
            self::fail('Expected InvalidArgumentException for steps < 1.');
        } catch (\InvalidArgumentException) {
            // Expected.
        }

        // Invalid tracking table name fails closed.
        try {
            new MigrationRunner($db, 'bad; DROP TABLE docs');
            self::fail('Expected MigrationException for invalid table name.');
        } catch (MigrationException) {
            // Expected.
        }

        // Empty version fails closed.
        try {
            $runner->status([$this->makeMigration('  ', 'Empty', 'SELECT 1', 'SELECT 1')]);
            self::fail('Expected MigrationException for empty version.');
        } catch (MigrationException) {
            // Expected.
        }

        // Duplicate version fails closed.
        $this->expectException(MigrationException::class);
        $runner->status([$m1, $m1]);
    }

    private function makeMigration(string $version, string $desc, string $upSql, string $downSql): MigrationInterface
    {
        return new class ($version, $desc, $upSql, $downSql) implements MigrationInterface {
            public function __construct(
                private readonly string $version,
                private readonly string $desc,
                private readonly string $upSql,
                private readonly string $downSql,
            ) {
            }

            public function version(): string
            {
                return $this->version;
            }

            public function description(): string
            {
                return $this->desc;
            }

            public function up(ConnectionInterface $db): void
            {
                $db->execute($this->upSql);
            }

            public function down(ConnectionInterface $db): void
            {
                $db->execute($this->downSql);
            }
        };
    }
}
