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

use Milpa\Data\PagesResults;
use Milpa\Data\RepositoryInterface;
use Milpa\Data\SqliteRepository;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\Sql\SqlException;
use Milpa\Sql\TransactionalRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Exercise the public data contracts against the same on-disk collection. */
final class TransactionalRepositoryTest extends TestCase
{
    public function testExistingDocumentColumnsKeepTheirDeclaredCaseInSQLite(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE items (Seq INTEGER PRIMARY KEY, Id TEXT NOT NULL UNIQUE, DOC TEXT NOT NULL)');
        self::assertSame(['Seq', 'Id', 'DOC'], array_column($db->query('PRAGMA table_info(items)'), 'name'));

        $repo = new TransactionalRepository($db, Record::class, 'items');
        self::assertSame(1, $repo->save(new Record()));
        self::assertSame(1, $repo->find(1)?->id());
        self::assertSame(1, $repo->all()[0]->id());
        $repo->delete(1);
        self::assertSame([], $repo->all());
    }

    public function testSchemaIsCheckedInsideAnImmediateTransactionAndAfterRollback(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class, 'items');
        $repo->save(new Record(7));

        try {
            $db->immediateTransaction(static function () use ($db, $repo): void {
                $db->execute('DROP TABLE items');
                $db->execute('CREATE TABLE items (id TEXT, doc TEXT)');
                $repo->nextId();
                self::fail('The replacement table has no sequence column.');
            });
        } catch (SqlException $error) {
            self::assertStringContainsString('"items" has columns (id, doc)', $error->getMessage());
        }

        self::assertFalse($db->inTransaction());
        self::assertSame(7, $repo->find(7)?->id());
        self::assertSame(8, $repo->save(new Record()));
    }

    public function testBothBackendsReadAndUpdateTheSameCollectionInInsertionOrder(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'milpa-data-');
        self::assertIsString($path);
        $db = PdoConnection::fromConfig(SqlConfig::sqliteFile($path));
        $direct = new SqliteRepository($path, Record::class);
        $repo = new TransactionalRepository($db, Record::class);

        try {
            self::assertInstanceOf(RepositoryInterface::class, $repo);
            self::assertInstanceOf(PagesResults::class, $repo);
            self::assertNull($repo->find('unknown'));
            $direct->save(new Record('z'));
            $repo->save(new Record(8));
            $repo->save(new Record('03'));
            $direct->save(new Record('a'));
            self::assertSame(9, $repo->nextId());
            self::assertSame(9, $repo->save(new Record()));
            self::assertSame(10, $direct->nextId());
            self::assertSame(8, $repo->save(new Record(8, ['label' => 'ñ'])));
            self::assertSame(['id' => 8, 'label' => 'ñ'], $direct->find('8')?->toArray());

            $ids = static fn (Record $row): int|string|null => $row->id();
            self::assertSame(['z', 8, '03', 'a', 9], array_map($ids, $repo->all()));
            self::assertEquals($direct->all(), $repo->query([]));
            $repo->delete('8');
            $repo->delete('missing');
            self::assertNull($direct->find(8));
            $direct->save(new Record('8'));
            self::assertSame(['z', '03', 'a', 9, '8'], array_map($ids, $repo->all()));
            self::assertSame('8', $repo->find(8)?->id());
            self::assertEquals($direct->page([], 2, 1), $repo->page([], 2, 1));
        } finally {
            unset($direct);
            $db->disconnect();
            unlink($path);
        }
    }

    public function testAutomaticIdsFollowCanonicalIntegersEvenWhenAllAreNegative(): void
    {
        $repo = new TransactionalRepository(PdoConnection::fromConfig(SqlConfig::sqliteMemory()), Record::class, 'select');
        foreach (['', '004', '+5', '6.0', '-0', '9 ', '1e4', '9223372036854775808', "text'"] as $key) {
            self::assertSame($key, $repo->save(new Record($key)));
            self::assertSame($key, $repo->find($key)?->id());
        }
        self::assertSame(1, $repo->nextId());
        $repo->save(new Record(-4));
        self::assertSame(-3, $repo->save(new Record()));
        $repo->save(new Record('17'));
        self::assertSame(18, $repo->nextId());
        $repo->delete(17);
        self::assertSame(-2, $repo->nextId());
        $repo->save(new Record(PHP_INT_MAX));
        $this->expectException(\OverflowException::class);
        $repo->save(new Record());
    }

    public function testFilteringIsStrictAndPrecedesPageBounds(): void
    {
        $repo = new TransactionalRepository(PdoConnection::fromConfig(SqlConfig::sqliteMemory()), Record::class);
        foreach ([true, 1, '1', null, 1.0, false, 1, ['a' => 2]] as $value) {
            $repo->save(new Record(null, ['value' => $value, 'group' => 'a']));
        }
        $repo->save(new Record());
        $ids = static fn (Record $row): int|string|null => $row->id();

        self::assertSame([2, 7], array_map($ids, $repo->query(['value' => 1])));
        self::assertSame([4], array_map($ids, $repo->query(['value' => null])));
        self::assertSame([5], array_map($ids, $repo->query(['value' => 1.0])));
        self::assertSame([8], array_map($ids, $repo->query(['value' => ['a' => 2]])));
        self::assertSame([], $repo->query(['group' => 'b', 'value' => 1]));
        self::assertSame([7], array_map($ids, $repo->page(['group' => 'a', 'value' => 1], 1, 1)));
        self::assertSame([3, 4], array_map($ids, $repo->page([], 2, 2)));
        self::assertSame([], $repo->page([], 0));
        self::assertSame([], $repo->page(['value' => true], 0));
        self::assertSame([], $repo->page([], 2, 30));
    }

    #[TestWith([-1, 0])]
    #[TestWith([1, -1])]
    public function testNegativeBoundsFailBeforeOpeningPdo(int $limit, int $offset): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class);
        $this->expectException(\InvalidArgumentException::class);

        try {
            $repo->page([], $limit, $offset);
        } finally {
            self::assertFalse($db->isConnected());
        }
    }
}
