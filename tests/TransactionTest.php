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
use PHPUnit\Framework\TestCase;

/** Exercise the same PDO handle after failures at transaction boundaries. */
final class TransactionTest extends TestCase
{
    public function testADeferredConstraintFailureAtCommitLeavesTheHandleReusable(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $db = PdoConnection::fromPdo($pdo);
        $db->execute('PRAGMA foreign_keys = ON');
        $db->execute('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $db->execute('CREATE TABLE child (parent_id INTEGER REFERENCES parent(id) DEFERRABLE INITIALLY DEFERRED)');

        try {
            $db->transaction(static function () use ($db): void {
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
