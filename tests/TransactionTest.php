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

/** Exercise the same PDO handle after failures at transaction boundaries. */
final class TransactionTest extends TestCase
{
    #[TestWith([false], 'deferred')]
    #[TestWith([true], 'immediate')]
    public function testADeferredConstraintFailureAtCommitLeavesTheHandleReusable(bool $immediate): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $db = PdoConnection::fromPdo($pdo);
        $db->execute('PRAGMA foreign_keys = ON');
        $db->execute('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $db->execute('CREATE TABLE child (parent_id INTEGER REFERENCES parent(id) DEFERRABLE INITIALLY DEFERRED)');
        $begin = $immediate ? $db->immediateTransaction(...) : $db->transaction(...);

        try {
            $begin(static function () use ($db): void {
                $db->execute('INSERT INTO child VALUES (42)');
                self::assertSame(1, $db->fetchScalar('SELECT COUNT(*) FROM child'));
            });
            self::fail('Expected the deferred constraint to reject COMMIT.');
        } catch (\PDOException $error) {
            self::assertStringContainsString('FOREIGN KEY constraint failed', $error->getMessage());
        }
        self::assertFalse($pdo->inTransaction());
        self::assertFalse($db->inTransaction());
        self::assertSame(0, $db->fetchScalar('SELECT COUNT(*) FROM child'));

        $db->transaction(static function () use ($db): void {
            $db->execute('INSERT INTO parent VALUES (42)');
            $db->execute('INSERT INTO child VALUES (42)');
        });
        self::assertSame(42, $db->fetchScalar('SELECT parent_id FROM child'));
        self::assertFalse($db->inTransaction());
    }

    public function testImmediateTransactionReservesTheWriterBeforeTheFirstRead(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'milpa-sql-');
        self::assertIsString($file);
        $first = PdoConnection::fromConfig(SqlConfig::sqliteFile($file));
        $second = PdoConnection::fromConfig(SqlConfig::sqliteFile($file, busyTimeoutMs: 0));

        try {
            $first->execute('CREATE TABLE inventory (quantity INTEGER)');
            $first->execute('INSERT INTO inventory VALUES (1)');
            self::assertSame(0, $second->fetchScalar('PRAGMA busy_timeout'));

            $result = $first->immediateTransaction(static function (PdoConnection $writer) use ($second): int {
                self::assertTrue($writer->inTransaction());
                $entered = false;
                try {
                    $second->immediateTransaction(static function () use (&$entered): void {
                        $entered = true;
                    });
                    self::fail('The competing writer must encounter contention before entering its callback.');
                } catch (StorageBusyException $error) {
                    self::assertStringContainsString('database is locked', $error->getMessage());
                    self::assertSame(1, $error->retryAfterSeconds);
                    self::assertInstanceOf(\PDOException::class, $error->getPrevious());
                }
                self::assertFalse($entered);
                try {
                    $second->execute('UPDATE inventory SET quantity = 2');
                    self::fail('A competing statement must report the same contention.');
                } catch (StorageBusyException $error) {
                    self::assertSame(1, $error->retryAfterSeconds);
                    self::assertInstanceOf(\PDOException::class, $error->getPrevious());
                    self::assertSame(5, $error->getPrevious()->errorInfo[1] ?? null);
                }
                self::assertFalse($second->inTransaction());
                self::assertSame(1, $writer->execute('UPDATE inventory SET quantity = 0'));
                self::assertSame(1, $second->fetchScalar('SELECT quantity FROM inventory'));

                return 42;
            });
            self::assertSame(42, $result);
            self::assertFalse($first->inTransaction());
            self::assertSame(0, $second->immediateTransaction(
                static fn (PdoConnection $writer): mixed => $writer->fetchScalar('SELECT quantity FROM inventory'),
            ));
        } finally {
            $first->disconnect();
            $second->disconnect();
            unlink($file);
        }
    }

    public function testImmediateTransactionRollsBackNestedWritesAndCanRetry(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
        $failure = new \RuntimeException('Abort the outer transaction.');
        try {
            $db->immediateTransaction(static function (PdoConnection $writer) use ($failure): void {
                $writer->execute('INSERT INTO entries VALUES (1)');
                $writer->transaction(static fn (): int => $writer->execute('INSERT INTO entries VALUES (2)'));
                throw $failure;
            });
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }

        self::assertFalse($db->inTransaction());
        self::assertSame(0, $db->fetchScalar('SELECT COUNT(*) FROM entries'));
        self::assertSame(1, $db->immediateTransaction(static fn (): int => $db->execute('INSERT INTO entries VALUES (1)')));
    }

    public function testImmediateTransactionsUseSavepointsInsideAnImmediateWriter(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
        $db->immediateTransaction(static function () use ($db): void {
            $db->execute('INSERT INTO entries VALUES (1)');
            try {
                $db->immediateTransaction(static function () use ($db): void {
                    $db->execute('INSERT INTO entries VALUES (2)');
                    throw new \DomainException('Undo this savepoint.');
                });
            } catch (\DomainException $error) {
                self::assertSame('Undo this savepoint.', $error->getMessage());
            }
            self::assertTrue($db->inTransaction());
            $db->transaction(static function () use ($db): void {
                $db->immediateTransaction(static fn (): int => $db->execute('INSERT INTO entries VALUES (3)'));
            });
        });
        self::assertSame([['id' => 1], ['id' => 3]], $db->query('SELECT id FROM entries ORDER BY id'));
        self::assertFalse($db->inTransaction());
    }

    public function testDeferredTransactionsCannotBePromotedAfterTheCallbackStarts(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->immediateTransaction(static fn (): int => 1);
        $db->transaction(static function () use ($db): void {
            $called = false;
            try {
                $db->immediateTransaction(static function () use (&$called): void {
                    $called = true;
                });
                self::fail('Expected promotion to be refused.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('deferred', $error->getMessage());
            }
            self::assertFalse($called);
            self::assertTrue($db->inTransaction());
            self::assertSame(1, $db->transaction(static fn (): mixed => $db->fetchScalar('SELECT 1')));
        });
        self::assertFalse($db->inTransaction());
    }

    /** A borrowed handle may have an owner outside this wrapper. */
    public function testAnExistingPdoTransactionCannotBePromotedOrEndedByTheWrapper(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->beginTransaction();
        $db = PdoConnection::fromPdo($pdo);

        try {
            $db->immediateTransaction(static fn (): int => 0);
            self::fail('Expected promotion of the borrowed transaction to fail.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('deferred', $error->getMessage());
        }

        self::assertTrue($db->inTransaction());
        $pdo->rollBack();
        self::assertFalse($db->inTransaction());
        self::assertSame(7, $db->immediateTransaction(static fn (): int => 7));
    }

    public function testOtherDriversAreRejectedWithoutOpeningAConnection(): void
    {
        $db = PdoConnection::fromConfig(new SqlConfig('pgsql:dbname=unused'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('SQLite');
        try {
            $db->immediateTransaction(static fn () => self::fail('Unexpected callback.'));
        } finally {
            self::assertFalse($db->isConnected());
        }
    }

    public function testAutomaticSqliteRollbackPreservesTheOriginalConstraintFailure(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
        try {
            $db->immediateTransaction(static function () use ($db): void {
                $db->execute('INSERT INTO entries VALUES (1)');
                $db->execute('INSERT OR ROLLBACK INTO entries VALUES (1)');
            });
            self::fail('Expected a duplicate primary key.');
        } catch (SqlException $error) {
            self::assertStringContainsString('UNIQUE constraint failed', $error->getMessage());
        }
        self::assertFalse($db->inTransaction());
        self::assertSame(0, $db->immediateTransaction(static fn (): mixed => $db->fetchScalar('SELECT COUNT(*) FROM entries')));
    }

    public function testUnexpectedRollbackErrorsStillSurfaceAndRestoreTheEntryDepth(): void
    {
        $pdo = new class ('sqlite::memory:') extends \PDO {
            public function exec(string $statement): int|false
            {
                $result = parent::exec($statement);
                if ($statement === 'ROLLBACK') {
                    throw new \PDOException('Injected rollback failure');
                }

                return $result;
            }
        };
        $db = PdoConnection::fromPdo($pdo);
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('Injected rollback failure');
        try {
            $db->immediateTransaction(static fn () => throw new \DomainException('Cancel the write.'));
        } finally {
            self::assertFalse($db->inTransaction());
            self::assertSame(1, $db->immediateTransaction(static fn (): int => 1));
        }
    }

    public function testFailedSavepointReleaseRestoresTheOuterDepth(): void
    {
        // Fail only the first release. The savepoint remains available for rollback.
        $pdo = new class ('sqlite::memory:') extends \PDO {
            private bool $fail = true;

            public function exec(string $statement): int|false
            {
                if ($this->fail && str_starts_with($statement, 'RELEASE SAVEPOINT')) {
                    $this->fail = false;
                    throw new \PDOException('Injected release failure');
                }

                return parent::exec($statement);
            }
        };
        $db = PdoConnection::fromPdo($pdo);
        $db->execute('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
        $db->transaction(static function () use ($db): void {
            $db->execute('INSERT INTO entries VALUES (1)');
            try {
                $db->transaction(static fn (): int => $db->execute('INSERT INTO entries VALUES (2)'));
                self::fail('Expected a savepoint release failure.');
            } catch (\PDOException $error) {
                self::assertSame('Injected release failure', $error->getMessage());
            }
            self::assertTrue($db->inTransaction());
            $db->transaction(static fn (): int => $db->execute('INSERT INTO entries VALUES (3)'));
        });
        self::assertFalse($db->inTransaction());
        self::assertSame([['id' => 1], ['id' => 3]], $db->query('SELECT id FROM entries ORDER BY id'));
    }
}
