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
use Milpa\Sql\TransactionalRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Observe durable state as well as the exception at each transaction boundary. */
final class RepositoryTransactionTest extends TestCase
{
    public function testAThrownErrorRollsBackBothRepositoriesAndTheSqlWrite(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $left = new TransactionalRepository($db, Record::class, 'first_table');
        $right = new TransactionalRepository($db, Record::class, 'second_table');
        $left->save(new Record(10));
        $right->save(new Record(20));
        $failure = new \DomainException('Abort this unit.');

        try {
            $db->immediateTransaction(static function () use ($db, $left, $right, $failure): void {
                $left->delete(10);
                $right->save(new Record());
                $db->execute("DELETE FROM second_table WHERE id = '20'");
                throw $failure;
            });
        } catch (\DomainException $error) {
            self::assertSame($failure, $error);
        }

        self::assertFalse($db->inTransaction());
        self::assertSame(10, $left->find(10)?->id());
        self::assertSame(20, $right->find(20)?->id());
        self::assertSame(21, $right->nextId());
        self::assertSame(21, $right->save(new Record()));
    }

    public function testAnInnerFailureRollsBackToTheSavepointAndTheOuterWorkCommits(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $left = new TransactionalRepository($db, Record::class, 'first_table');
        $right = new TransactionalRepository($db, Record::class, 'second_table');

        $db->immediateTransaction(static function () use ($db, $left, $right): void {
            $left->save(new Record(1));
            try {
                $db->transaction(static function () use ($left, $right): void {
                    $left->delete(1);
                    $right->save(new Record(2));
                    throw new \DomainException('Cancel the inner operation.');
                });
            } catch (\DomainException $error) {
                self::assertSame('Cancel the inner operation.', $error->getMessage());
            }
            self::assertTrue($db->inTransaction());
            $right->save(new Record(3));
        });

        self::assertSame(1, $left->find(1)?->id());
        self::assertNull($right->find(2));
        self::assertSame(3, $right->find(3)?->id());
        self::assertFalse($db->inTransaction());
    }

    public function testSqlErrorPropagatesAndAnotherConnectionSeesNoPartialCommit(): void
    {
        $dir = sys_get_temp_dir() . '/milpa-sql-' . bin2hex(random_bytes(8));
        $file = $dir . '/db.sqlite';
        $config = SqlConfig::sqliteFile($file);
        $db = PdoConnection::fromConfig($config);
        $left = new TransactionalRepository($db, Record::class, 'first_table');
        $right = new TransactionalRepository($db, Record::class, 'second_table');
        self::assertFalse($db->isConnected());
        self::assertDirectoryDoesNotExist($dir);
        $reader = PdoConnection::fromConfig($config);

        try {
            $left->save(new Record(1));
            $right->save(new Record(2));
            $db->execute("CREATE TRIGGER refuse BEFORE INSERT ON second_table BEGIN SELECT RAISE(ABORT, 'write refused'); END");
            try {
                $db->immediateTransaction(static function () use ($left, $right): void {
                    $left->delete(1);
                    $right->save(new Record(3));
                });
                self::fail('The trigger must reject the second write.');
            } catch (SqlException $error) {
                self::assertStringContainsString('write refused', $error->getMessage());
                self::assertInstanceOf(\PDOException::class, $error->getPrevious());
            }

            self::assertFalse($db->inTransaction());
            self::assertSame('1', $reader->fetchScalar('SELECT id FROM first_table'));
            self::assertSame('2', $reader->fetchScalar('SELECT id FROM second_table'));
            self::assertSame(2, $left->save(new Record()));
        } finally {
            $reader->disconnect();
            $db->disconnect();
            unlink($file);
            rmdir($dir);
        }
    }

    /** SQLite can roll back every frame before our savepoint handler runs. */
    public function testEngineRollbackPreservesTheCauseAndBlocksAccidentalAutocommit(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class, 'docs');
        $repo->save(new Record(1));
        $db->execute("CREATE TRIGGER refuse BEFORE INSERT ON docs BEGIN SELECT RAISE(ROLLBACK, 'unit aborted'); END");

        try {
            $db->immediateTransaction(static function () use ($db, $repo): void {
                $repo->delete(1);
                try {
                    $repo->save(new Record(2));
                    self::fail('Expected an engine rollback.');
                } catch (SqlException $error) {
                    self::assertStringContainsString('unit aborted', $error->getMessage());
                }
                try {
                    $db->execute('DELETE FROM docs');
                    self::fail('A statement escaped the aborted transaction.');
                } catch (SqlException $blocked) {
                    self::assertSame($error, $blocked);
                }
            });
            self::fail('The aborted unit cannot commit even if the error is caught.');
        } catch (SqlException $outer) {
            self::assertStringContainsString('unit aborted', $outer->getMessage());
        }

        self::assertFalse($db->inTransaction());
        self::assertSame(1, $repo->find(1)?->id());
        $db->execute('DROP TRIGGER refuse');
        self::assertSame(2, $repo->save(new Record()));
    }

    public function testUnexpectedSavepointFailuresSurfaceAndAbortTheOuterUnit(): void
    {
        $pdo = new class ('sqlite::memory:') extends \PDO {
            public function exec(string $statement): int|false
            {
                if (str_starts_with($statement, 'ROLLBACK TO SAVEPOINT')) {
                    throw new \PDOException('Unexpected savepoint error.');
                }

                return parent::exec($statement);
            }
        };
        $db = PdoConnection::fromPdo($pdo);
        $repo = new TransactionalRepository($db, Record::class);

        try {
            $db->immediateTransaction(static function () use ($repo): void {
                $repo->save(new Record(1));
                $repo->save(new Record(2, ['value' => NAN]));
            });
            self::fail('Expected a savepoint failure.');
        } catch (\PDOException $error) {
            self::assertSame('Unexpected savepoint error.', $error->getMessage());
        }

        self::assertFalse($db->inTransaction());
        self::assertSame([], $repo->all());
    }

    public function testRolledBackSchemaCreationAndReconnectLeaveNoStaleTableFlag(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class, 'docs');

        try {
            $db->immediateTransaction(static function () use ($repo): void {
                $repo->save(new Record());
                $repo->save(new Record(null, ['value' => NAN]));
            });
            self::fail('An invalid JSON number must abort the transaction.');
        } catch (\JsonException $error) {
            self::assertSame(JSON_ERROR_INF_OR_NAN, $error->getCode());
        }

        self::assertSame(0, $db->fetchScalar("SELECT COUNT(*) FROM sqlite_master WHERE name = 'docs'"));
        self::assertSame(1, $repo->save(new Record()));
        $db->disconnect();
        self::assertSame([], $repo->all());
    }

    public function testDeferredOuterTransactionCannotBeSilentlyPromoted(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class);

        try {
            $db->transaction(static fn () => $repo->save(new Record()));
            self::fail('The outer writer must reserve before it reads.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('immediateTransaction', $error->getMessage());
        }

        self::assertSame([], $repo->all());
        self::assertFalse($db->inTransaction());
    }

    #[TestWith([0])]
    #[TestWith([2])]
    public function testWriterHonorsTheConfiguredBusyTimeout(int $seconds): void
    {
        $config = new SqlConfig('sqlite::memory:', options: [\PDO::ATTR_TIMEOUT => $seconds]);
        $db = PdoConnection::fromConfig($config);
        $repo = new TransactionalRepository($db, Record::class);
        $repo->save(new Record());

        self::assertSame($seconds * 1000, $db->fetchScalar('PRAGMA busy_timeout'));
    }
}
