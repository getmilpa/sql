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

use Milpa\Sql\IdempotencyConflictException;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\Sql\SqlException;
use Milpa\Sql\SqliteIdempotentLedger;
use Milpa\Sql\StorageBusyException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Verify that a receipt and the business effect live or die in the same SQLite transaction. */
final class SqliteIdempotentLedgerTest extends TestCase
{
    private PdoConnection $db;

    private SqliteIdempotentLedger $ledger;

    protected function setUp(): void
    {
        $this->db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $this->db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $this->ledger = new SqliteIdempotentLedger($this->db);
    }

    private static function unexpectedWork(): never
    {
        self::fail('An existing or locked key must not run the callback.');
    }

    public function testFirstWriteAndReplayUseTheSameValueAndOnlyOneRow(): void
    {
        $value = ['id' => 1, 'amount' => 3.0, 'flags' => [true, false, null], 'name' => 'maíz'];
        $first = $this->ledger->runOnce('team', 'key', 'digest', function (PdoConnection $tx) use ($value): array {
            self::assertSame($this->db, $tx);
            self::assertTrue($tx->inTransaction());
            self::assertSame(1, $tx->execute('INSERT INTO orders DEFAULT VALUES'));

            return $value;
        });
        self::assertFalse($first->replayed);
        self::assertSame($value, $first->value);
        self::assertFalse($this->db->inTransaction());

        $again = $this->ledger->runOnce('team', 'key', 'digest', self::unexpectedWork(...));
        self::assertTrue($again->replayed);
        self::assertSame($first->value, $again->value);
        self::assertSame(1, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
        self::assertSame(1, $this->db->fetchScalar('SELECT COUNT(*) FROM milpa_idempotency_ledger'));
    }

    public function testConflictPreservesOriginalReceiptAndOtherKeysAreIndependent(): void
    {
        $this->ledger->runOnce('a', '1', '01', static fn () => null);
        try {
            $this->ledger->runOnce('a', '1', '1', self::unexpectedWork(...));
            self::fail('Different request digests must conflict even if numerically equal.');
        } catch (IdempotencyConflictException) {
            self::assertFalse($this->db->inTransaction());
        }

        $original = $this->ledger->runOnce('a', '1', '01', self::unexpectedWork(...));
        self::assertNull($original->value);
        self::assertTrue($original->replayed);
        self::assertFalse($this->ledger->runOnce('b', '1', '1', static fn () => false)->replayed);
        self::assertFalse($this->ledger->runOnce('a', '2', '1', static fn () => 0)->replayed);
        self::assertSame(3, $this->db->fetchScalar('SELECT COUNT(*) FROM milpa_idempotency_ledger'));
    }

    public function testCallbackFailureRollsBackBothWritesAndAllowsRetry(): void
    {
        $this->ledger->runOnce('a', 'other', 'first', static fn () => 'existing');
        $failure = new \RuntimeException('Business operation failed.');
        try {
            $this->ledger->runOnce('a', '1', 'digest', static function (PdoConnection $db) use ($failure): never {
                $db->execute('INSERT INTO orders DEFAULT VALUES');
                throw $failure;
            });
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }

        self::assertSame(0, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
        self::assertSame(['other'], array_column($this->db->query('SELECT key FROM milpa_idempotency_ledger'), 'key'));
        $retry = $this->ledger->runOnce('a', '1', 'digest', static fn (PdoConnection $tx): int => $tx->execute('INSERT INTO orders DEFAULT VALUES'));
        self::assertFalse($retry->replayed);
        self::assertSame(1, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
        self::assertSame(2, $this->db->fetchScalar('SELECT COUNT(*) FROM milpa_idempotency_ledger'));
    }

    public function testEncodingFailureAlsoRollsBackInitialTableCreation(): void
    {
        try {
            $this->ledger->runOnce('a', '1', 'digest', static function (PdoConnection $db): float {
                $db->execute('INSERT INTO orders DEFAULT VALUES');

                return INF;
            });
            self::fail('An unencodable value must not commit.');
        } catch (\JsonException) {
            self::assertSame(0, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
            self::assertNull($this->db->fetchScalar("SELECT name FROM sqlite_master WHERE name = 'milpa_idempotency_ledger'"));
        }
        self::assertFalse($this->ledger->runOnce('a', '1', 'digest', static fn () => true)->replayed);
    }

    #[TestWith(["ABORT, 'receipt refused'"], 'failed insert')]
    #[TestWith(['IGNORE'], 'silently skipped insert')]
    public function testReceiptInsertFailureCannotCommitTheBusinessChange(string $action): void
    {
        $this->ledger->runOnce('a', 'other', 'first', static fn () => 'existing');
        $this->db->execute("CREATE TRIGGER refuse BEFORE INSERT ON milpa_idempotency_ledger BEGIN SELECT RAISE({$action}); END");
        $write = static fn (PdoConnection $db): int => $db->execute('INSERT INTO orders DEFAULT VALUES');

        try {
            $this->ledger->runOnce('a', '1', 'digest', $write);
            self::fail('A missing receipt must roll back the operation.');
        } catch (SqlException) {
            self::assertSame(0, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
            self::assertSame(1, $this->db->fetchScalar('SELECT COUNT(*) FROM milpa_idempotency_ledger'));
        }

        $this->db->execute('DROP TRIGGER refuse');
        self::assertFalse($this->ledger->runOnce('a', '1', 'digest', $write)->replayed);
        self::assertSame(1, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
    }

    public function testOuterRollbackRemovesNestedReceiptAndBusinessEffect(): void
    {
        $write = static fn (PdoConnection $db): int => $db->execute('INSERT INTO orders DEFAULT VALUES');
        try {
            $this->db->immediateTransaction(function () use ($write): never {
                self::assertFalse($this->ledger->runOnce('a', '1', 'digest', $write)->replayed);
                self::assertTrue($this->ledger->runOnce('a', '1', 'digest', self::unexpectedWork(...))->replayed);
                throw new \DomainException('Abort the parent.');
            });
        } catch (\DomainException) {
            self::assertSame(0, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
        }
        self::assertFalse($this->ledger->runOnce('a', '1', 'digest', $write)->replayed);
        self::assertSame(1, $this->db->fetchScalar('SELECT COUNT(*) FROM orders'));
    }

    public function testCompetingWriterCanReplayAfterCommitAndReconnect(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'milpa-sql-');
        self::assertIsString($file);
        $config = SqlConfig::sqliteFile($file, busyTimeoutMs: 0);
        $db = PdoConnection::fromConfig($config);
        $other = PdoConnection::fromConfig($config);
        $ledger = new SqliteIdempotentLedger($db, 'order');
        $second = new SqliteIdempotentLedger($other, 'order');
        self::assertFalse($db->isConnected());
        try {
            $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
            $db->execute('CREATE TEMP TABLE "order" (unrelated INTEGER)');
            $first = $ledger->runOnce('a', '1', 'digest', static function (PdoConnection $tx) use ($second): object {
                $tx->execute('INSERT INTO orders DEFAULT VALUES');
                try {
                    $second->runOnce('a', '1', 'digest', self::unexpectedWork(...));
                    self::fail('The first writer must hold the lock until the receipt commits.');
                } catch (StorageBusyException $error) {
                    self::assertSame(1, $error->retryAfterSeconds);
                }

                return (object) ['id' => $tx->lastInsertId()];
            });
            self::assertSame(['id' => '1'], $first->value);
            self::assertFalse($first->replayed);
            $db->disconnect();
            foreach ([$ledger, $second] as $retry) {
                $replay = $retry->runOnce('a', '1', 'digest', self::unexpectedWork(...));
                self::assertTrue($replay->replayed);
                self::assertSame($first->value, $replay->value);
            }
            self::assertSame(1, $other->fetchScalar('SELECT COUNT(*) FROM orders'));
            self::assertSame(1, $other->fetchScalar('SELECT COUNT(*) FROM "order"'));
        } finally {
            $db->disconnect();
            $other->disconnect();
            unlink($file);
        }
    }

    #[TestWith(['{'], 'invalid JSON')]
    #[TestWith([null], 'invalid storage type')]
    public function testUnreadableReceiptsNeverRunTheWorkAgain(?string $value): void
    {
        $this->db->execute('CREATE TABLE milpa_idempotency_ledger (scope, key, request_digest, value_json)');
        $this->db->execute("INSERT INTO milpa_idempotency_ledger VALUES ('a', '1', 'digest', ?)", [$value]);
        $this->expectException($value === null ? SqlException::class : \JsonException::class);
        $this->ledger->runOnce('a', '1', 'digest', self::unexpectedWork(...));
    }

    public function testOtherDriversAreRejectedWithoutOpeningTheConnection(): void
    {
        $db = PdoConnection::fromConfig(new SqlConfig('pgsql:dbname=test'));
        try {
            new SqliteIdempotentLedger($db);
            self::fail('Expected a SQLite connection.');
        } catch (\InvalidArgumentException) {
            self::assertFalse($db->isConnected());
        }
    }

    #[TestWith([''])]
    #[TestWith(['01bad'])]
    #[TestWith(['other.table'])]
    #[TestWith(["ledger\n"])]
    #[TestWith(['SQLite_master'])]
    #[TestWith(['bad"table'])]
    public function testRequiresASimpleNonReservedTable(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SqliteIdempotentLedger($this->db, $name);
    }
}
