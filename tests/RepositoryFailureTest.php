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

use Milpa\Data\EntityInterface;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\Sql\SqlDisabledException;
use Milpa\Sql\SqlException;
use Milpa\Sql\TransactionalRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Invalid input, damaged storage and disabled connections must never look like success. */
final class RepositoryFailureTest extends TestCase
{
    #[TestWith([''])]
    #[TestWith(['a.b'])]
    #[TestWith(['1name'])]
    #[TestWith(['a b'])]
    #[TestWith(['a"b'])]
    #[TestWith(['a;'])]
    #[TestWith(["a\n"])]
    #[TestWith(["a\0"])]
    #[TestWith(['sqlITE_master'])]
    public function testInvalidTableIsRefusedBeforeOpeningPdo(string $table): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('table name');

        try {
            new TransactionalRepository($db, Record::class, $table);
        } finally {
            self::assertFalse($db->isConnected());
        }
    }

    public function testAnotherDriverIsRefusedWithoutOpeningIt(): void
    {
        $db = PdoConnection::fromConfig(new SqlConfig('mysql:dbname=unused'));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SQLite');

        try {
            new TransactionalRepository($db, Record::class);
        } finally {
            self::assertFalse($db->isConnected());
        }
    }

    #[TestWith([\stdClass::class])]
    #[TestWith([EntityInterface::class])]
    #[TestWith([ChildEntityInterface::class])]
    public function testInvalidClassFromConfigurationIsRejected(string $class): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('entity class');
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());

        try {
            (new \ReflectionClass(TransactionalRepository::class))->newInstance($db, $class);
        } finally {
            self::assertFalse($db->isConnected());
        }
    }

    public function testWrongEntityIsRefusedBeforeOpeningPdo(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not belong');

        try {
            $repo->save(new readonly class () extends Record {
            });
        } finally {
            self::assertFalse($db->isConnected());
        }
    }

    public function testDisabledAccessCreatesNoHandleOrFile(): void
    {
        $dir = sys_get_temp_dir() . '/milpa-sql-' . bin2hex(random_bytes(8));
        $file = $dir . '/db.sqlite';
        $db = PdoConnection::fromConfig(SqlConfig::sqliteFile($file, enabled: false));
        $repo = new TransactionalRepository($db, Record::class);
        self::assertFalse($db->isConnected());
        self::assertDirectoryDoesNotExist($dir);

        try {
            foreach ([
                static fn () => $repo->find(1),
                static fn () => $repo->save(new Record()),
                static fn () => $repo->delete(1),
                $repo->all(...),
                $repo->nextId(...),
                static fn () => $repo->query([]),
                static fn () => $repo->page([], 1),
            ] as $access) {
                try {
                    $access();
                    self::fail('Disabled storage accepted an operation.');
                } catch (SqlDisabledException $error) {
                    self::assertStringContainsString('disabled', $error->getMessage());
                }
                self::assertFalse($db->isConnected());
                self::assertFileDoesNotExist($file);
                self::assertDirectoryDoesNotExist($dir);
            }
        } finally {
            $db->disconnect();
            if (is_file($file)) {
                unlink($file);
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    #[TestWith(['null'])]
    #[TestWith(['true'])]
    #[TestWith(['"value"'])]
    #[TestWith(['[]'])]
    #[TestWith(['{}'])]
    #[TestWith(['{"id":null}'])]
    #[TestWith(['{"id":true}'])]
    #[TestWith(['{"id":[]}'])]
    #[TestWith(['{"id":1.0}'])]
    #[TestWith(['{"id":2}'])]
    public function testInvalidShapeOrConflictingKeyIsRejectedBeforeFiltering(string $json): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class, 'docs');
        $repo->save(new Record(1));
        $db->execute('UPDATE docs SET doc = ?', [$json]);
        $this->expectException(SqlException::class);
        $this->expectExceptionMessage('identity');
        $repo->query(['absent' => 1]);
    }

    public function testANonTextDocumentIsRejected(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE docs (seq INTEGER PRIMARY KEY, id TEXT UNIQUE, doc)');
        $db->execute("INSERT INTO docs (id, doc) VALUES ('1', 42)");
        $this->expectException(SqlException::class);
        $this->expectExceptionMessage('Expected a JSON document.');
        (new TransactionalRepository($db, Record::class, 'docs'))->find(1);
    }

    public function testRelationalTableIsRejectedBeforeAnyDocumentOperation(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute('CREATE TABLE items (seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, name TEXT NOT NULL)');
        $db->execute("INSERT INTO items (id, name) VALUES ('1', 'original')");
        $repo = new TransactionalRepository($db, Record::class, 'items');

        foreach ([
            static fn () => $repo->save(new Record(1)),
            static fn () => $repo->find(1),
            $repo->all(...),
            $repo->nextId(...),
            static fn () => $repo->query([]),
            static fn () => $repo->page([], 1),
            static fn () => $repo->delete(1),
        ] as $operation) {
            try {
                $operation();
                self::fail('A document operation accepted a relational table.');
            } catch (SqlException $error) {
                $message = $error->getMessage();
                self::assertStringContainsString('"items" has columns (seq, id, name)', $message);
                self::assertStringContainsString('JSON document store', $message);
                self::assertStringContainsString('(seq, id, doc)', $message);
                self::assertStringContainsString('not an ORM', $message);
                self::assertStringContainsString('Omit the third argument to TransactionalRepository', $message);
                self::assertStringContainsString('dedicated document table', $message);
                self::assertStringContainsString('ConnectionInterface or PdoConnection', $message);
                self::assertStringNotContainsString('no column named', $message);
            }
        }

        self::assertSame('original', $db->fetchScalar("SELECT name FROM items WHERE id = '1'"));
        self::assertFalse($db->inTransaction());
    }

    #[TestWith(['id TEXT, doc TEXT', 'id, doc'])]
    #[TestWith(['seq INTEGER, doc TEXT', 'seq, doc'])]
    public function testMissingSequenceOrIdentityIsDiagnosedOnFirstRead(string $schema, string $columns): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $db->execute("CREATE TABLE items ($schema)");
        $repo = new TransactionalRepository($db, Record::class, 'items');

        $this->expectException(SqlException::class);
        $this->expectExceptionMessage('"items" has columns (' . $columns . ')');
        $repo->find(1);
    }

    public function testAPlainPageDoesNotDecodeRowsBeyondItsBounds(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, Record::class, 'docs');
        $repo->save(new Record(1));
        $db->execute("INSERT INTO docs (id, doc) VALUES ('2', '{')");
        self::assertSame(1, $repo->page([], 1)[0]->id());
        $this->expectException(\JsonException::class);
        $repo->find(2);
    }

    public function testHydrationCannotLoseTheStoredIdentity(): void
    {
        $entity = new readonly class (1) extends Record {
            public static function fromArray(array $row): static
            {
                return new static();
            }
        };
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $repo = new TransactionalRepository($db, $entity::class, 'docs');
        $repo->save($entity);
        $this->expectException(SqlException::class);
        $this->expectExceptionMessage('Hydration');
        $repo->all();
    }
}
