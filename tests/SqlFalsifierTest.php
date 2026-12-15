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
use Milpa\Sql\SqlDisabledException;
use Milpa\Sql\SqlException;
use PHPUnit\Framework\TestCase;

/**
 * F4.3 negative and positive falsifier for opt-in transactional SQL (`decisions/0649`, row `5b`).
 *
 * Proves:
 * 1. Disabled (`enabled: false`) or unqueried lazy `PdoConnection` opens zero PDO handles.
 * 2. Two independent SQL schemas migrate cleanly under isolated tracking tables.
 * 3. Negative control without `transaction()` leaks partial state on mid-operation failure;
 *    wrapping the identical write pair inside `$db->transaction()` performs a real ACID rollback.
 * 4. Nested savepoints roll back inner failures without losing outer work.
 * 5. A failing schema migration rolls back atomically and stays pending.
 */
final class SqlFalsifierTest extends TestCase
{
    public function testDisabledAndLazyConnectionsLoadZeroPdoHandles(): void
    {
        $disabled = PdoConnection::fromConfig(SqlConfig::sqliteMemory(enabled: false));
        self::assertFalse($disabled->isConnected());
        self::assertSame('sqlite', $disabled->driverName());
        self::assertFalse($disabled->inTransaction());

        try {
            $disabled->query('SELECT 1');
            self::fail('Disabled SQL config must fail closed.');
        } catch (SqlDisabledException $error) {
            self::assertStringContainsString('disabled', $error->getMessage());
        }
        self::assertFalse($disabled->isConnected());

        // Even when enabled, constructing PdoConnection is strictly lazy.
        $lazy = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        self::assertFalse($lazy->isConnected());
        self::assertSame(1, $lazy->fetchScalar('SELECT 1'));
        self::assertTrue($lazy->isConnected());
    }

    public function testTwoIndependentSchemasMigrateAndRealTransactionRollbackPreventsPartialState(): void
    {
        $schemaA = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $schemaB = PdoConnection::fromConfig(SqlConfig::sqliteMemory());

        $accountsMigration = $this->inlineMigration(
            '20261215_001_accounts',
            'Create accounts and ledger tables',
            static function (ConnectionInterface $db): void {
                $db->execute('CREATE TABLE accounts (id INTEGER PRIMARY KEY, balance INTEGER NOT NULL CHECK(balance >= 0))');
                $db->execute('CREATE TABLE ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, delta INTEGER NOT NULL, ref TEXT NOT NULL UNIQUE)');
            },
            static function (ConnectionInterface $db): void {
                $db->execute('DROP TABLE ledger');
                $db->execute('DROP TABLE accounts');
            },
        );

        $auditMigration = $this->inlineMigration(
            '20261215_001_audit_events',
            'Create audit_events table in second schema',
            static function (ConnectionInterface $db): void {
                $db->execute('CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, topic TEXT NOT NULL)');
            },
            static function (ConnectionInterface $db): void {
                $db->execute('DROP TABLE audit_events');
            },
        );

        $runnerA = new MigrationRunner($schemaA, 'schema_a_migrations');
        $runnerB = new MigrationRunner($schemaB, 'schema_b_migrations');

        self::assertSame(['20261215_001_accounts'], $runnerA->migrate([$accountsMigration])->executed);
        self::assertSame(['20261215_001_audit_events'], $runnerB->migrate([$auditMigration])->executed);

        // Seed schema A with account #1 balance = 100 and an existing unique ref "tx-dup".
        $schemaA->execute('INSERT INTO accounts (id, balance) VALUES (:id, :bal)', ['id' => 1, 'bal' => 100]);
        $schemaA->execute('INSERT INTO ledger (account_id, delta, ref) VALUES (:id, :delta, :ref)', ['id' => 1, 'delta' => 0, 'ref' => 'tx-dup']);

        // Schema B stays completely independent.
        $schemaB->execute('INSERT INTO audit_events (topic) VALUES (:t)', ['t' => 'boot']);
        self::assertSame(1, $schemaB->fetchScalar('SELECT COUNT(*) FROM audit_events'));

        // NEGATIVE CONTROL: without transaction(), first debit commits even though duplicate ref fails!
        try {
            $schemaA->execute('UPDATE accounts SET balance = balance - 30 WHERE id = 1');
            $schemaA->execute('INSERT INTO ledger (account_id, delta, ref) VALUES (1, -30, :ref)', ['ref' => 'tx-dup']);
            self::fail('Expected unique constraint violation.');
        } catch (SqlException) {
            // Unwrapped write leaked partial balance = 70!
        }
        self::assertSame(70, $schemaA->fetchScalar('SELECT balance FROM accounts WHERE id = 1'));

        // POSITIVE PROOF: inside transaction(), mid-operation failure performs real ACID rollback!
        try {
            $schemaA->transaction(static function (ConnectionInterface $tx): void {
                self::assertTrue($tx->inTransaction());
                $tx->execute('UPDATE accounts SET balance = balance - 40 WHERE id = 1');
                $tx->execute('INSERT INTO ledger (account_id, delta, ref) VALUES (1, -40, :ref)', ['ref' => 'tx-dup']);
            });
            self::fail('Expected unique constraint violation inside transaction.');
        } catch (SqlException) {
            // Rolled back!
        }

        self::assertFalse($schemaA->inTransaction());
        self::assertSame(70, $schemaA->fetchScalar('SELECT balance FROM accounts WHERE id = 1'));
        self::assertSame(1, $schemaA->fetchScalar('SELECT COUNT(*) FROM ledger'));
    }

    public function testNestedSavepointRollbackPreservesOuterTransactionAndFailingMigrationRollsBack(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)');

        $result = $db->transaction(static function (ConnectionInterface $tx): string {
            $tx->execute('INSERT INTO notes (body) VALUES (:body)', ['body' => 'outer-kept']);

            try {
                $tx->transaction(static function (ConnectionInterface $inner): void {
                    $inner->execute('INSERT INTO notes (body) VALUES (:body)', ['body' => 'inner-discarded']);

                    throw new \RuntimeException('abort inner savepoint');
                });
            } catch (\RuntimeException) {
                // Inner savepoint rolled back cleanly; outer continues.
            }

            $tx->transaction(static function (ConnectionInterface $inner): void {
                $inner->execute('INSERT INTO notes (body) VALUES (:body)', ['body' => 'inner-kept']);
            });

            return 'committed';
        });

        self::assertSame('committed', $result);
        self::assertFalse($db->inTransaction());
        $bodies = array_column($db->query('SELECT body FROM notes ORDER BY id ASC'), 'body');
        self::assertSame(['outer-kept', 'inner-kept'], $bodies);

        // Failing migration rolls back DDL/DML atomically and remains pending.
        $broken = $this->inlineMigration(
            '20261215_002_broken',
            'Fails mid-migration',
            static function (ConnectionInterface $tx): void {
                $tx->execute('INSERT INTO notes (body) VALUES (:body)', ['body' => 'should-rollback']);
                $tx->execute('INSERT INTO non_existent_table (x) VALUES (1)');
            },
            static function (ConnectionInterface $tx): void {
            },
        );

        $runner = new MigrationRunner($db);
        try {
            $runner->migrate([$broken]);
            self::fail('Expected MigrationException.');
        } catch (MigrationException $error) {
            self::assertStringContainsString('20261215_002_broken', $error->getMessage());
        }

        self::assertSame(['outer-kept', 'inner-kept'], array_column($db->query('SELECT body FROM notes ORDER BY id ASC'), 'body'));
        $status = $runner->status([$broken]);
        self::assertSame([], $status->applied);
        self::assertSame(['20261215_002_broken'], $status->pending);
    }

    /**
     * @param callable(ConnectionInterface): void $up
     * @param callable(ConnectionInterface): void $down
     */
    private function inlineMigration(string $version, string $description, callable $up, callable $down): MigrationInterface
    {
        return new class ($version, $description, $up, $down) implements MigrationInterface {
            /**
             * @param callable(ConnectionInterface): void $up
             * @param callable(ConnectionInterface): void $down
             */
            public function __construct(
                private readonly string $version,
                private readonly string $description,
                private readonly mixed $up,
                private readonly mixed $down,
            ) {
            }

            public function version(): string
            {
                return $this->version;
            }

            public function description(): string
            {
                return $this->description;
            }

            public function up(ConnectionInterface $db): void
            {
                ($this->up)($db);
            }

            public function down(ConnectionInterface $db): void
            {
                ($this->down)($db);
            }
        };
    }
}
