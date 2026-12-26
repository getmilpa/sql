<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa SQL

> Opt-in **transactional SQL** and **versioned schema migrations** over standard PDO — lazy zero-cost when off, nested savepoints, atomic migrations, zero ORM magic, PHPStan Level 8 clean.

[![CI](https://github.com/getmilpa/sql/actions/workflows/ci.yml/badge.svg)](https://github.com/getmilpa/sql/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/milpa/sql.svg)](https://packagist.org/packages/milpa/sql)
[![PHP](https://img.shields.io/badge/php-%E2%89%A5%208.3-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![Docs](https://img.shields.io/badge/docs-API%20reference-blue.svg)](https://getmilpa.github.io/sql/)

## Install

```bash
composer require milpa/sql
```

Or via Milpa's governed capability path:

```bash
php bin/coa capabilities:enable milpa/sql --sign
```

## Quick Start

### 1. Lazy Transactional Connection

```php
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;

$db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());

$db->transaction(static function (ConnectionInterface $tx): void {
    $tx->execute('UPDATE accounts SET balance = balance - :amt WHERE id = :id', ['amt' => 50, 'id' => 1]);
    $tx->execute('INSERT INTO ledger (account_id, delta) VALUES (:id, :amt)', ['id' => 1, 'amt' => -50]);
});
```

### 2. Reserve the SQLite writer before reading

Use `PdoConnection::immediateTransaction()` for a read followed by a decision to write. SQLite obtains the writer reservation before the callback starts. If it cannot acquire that reservation within the connection's busy timeout, the call throws `Milpa\Sql\StorageBusyException` and the callback never runs.

```php
$reserved = $db->immediateTransaction(static function (PdoConnection $tx): bool {
    $stock = $tx->fetchScalar('SELECT quantity FROM inventory WHERE id = 1');
    if ($stock === null || $stock < 1) {
        return false;
    }

    $tx->execute('UPDATE inventory SET quantity = quantity - 1 WHERE id = 1');

    return true;
});
```

Start the outermost transaction with `immediateTransaction()`. Nested calls to either method then use savepoints. Other drivers and attempts to promote an existing deferred transaction throw `LogicException` before the callback runs.

Set `SqlConfig::sqliteFile($path, busyTimeoutMs: 0)` to fail immediately on a
lock. A non-negative millisecond value overrides PDO's timeout at each open.
The default `null` preserves PDO's settings.

A lock can also block a statement or the final commit. Catch
`StorageBusyException` outside the transaction and retry the entire operation
when it is safe to do so. Use `$error->retryAfterSeconds` (default `1`) for
an HTTP 503 response. The original PDO exception remains available through
`getPrevious()`. Other transaction control errors still throw `PDOException`.

`ConnectionInterface::transaction()` keeps its existing API. Both methods restore the entry depth after a failed commit or savepoint release, so you can start the next transaction on the same connection.

### 3. Share the SQLite writer across repositories

Use `Milpa\Sql\TransactionalRepository` for each `Milpa\Data\EntityInterface`
type in the operation. Give every repository the **same connection object**.
Each standalone write reserves its own writer. Use an outer
`immediateTransaction()` to keep the decision and all writes together.

```php
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\Sql\TransactionalRepository;

$path = $root . '/var/db/app.sqlite';
$db = PdoConnection::fromConfig(new SqlConfig('sqlite:' . $path, options: [PDO::ATTR_TIMEOUT => 5]));
$left = new TransactionalRepository($db, LeftEntity::class);
$right = new TransactionalRepository($db, RightEntity::class);

$db->immediateTransaction(static function () use ($left, $right, $id, $change): void {
    $before = $left->find($id) ?? throw new DomainException('Missing entity.');
    [$after, $related] = $change($before);
    $left->save($after);
    $right->save($related);
});
```

Here `$change` returns two entities of the respective types. Let exceptions
escape to roll back the entire operation. PDO accepts `ATTR_TIMEOUT` in seconds.
Never promote a deferred transaction or mix independent connections.
The database cannot roll back external side effects.

The default table uses the same name and layout as `Milpa\Data\SqliteRepository`.
An optional third argument selects a simple ASCII identifier outside SQLite's
reserved `sqlite_` prefix. Use one entity class per table. Preserve the typed id
when rehydrating. An update keeps its insertion position. Automatic ids are
allocated inside `save()`. A standalone `nextId()` reserves nothing.
Unfiltered `page([], $limit, $offset)` bounds the SQL read. Strict criteria
in `query()` and `page()` require scanning the documents in PHP.

### 4. Commit a receipt with the business change

Use a stable scope such as a tenant and operation. Supply the same digest for
equivalent requests. A key reused with another digest in that scope raises
`IdempotencyConflictException` before the callback runs.

```php
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqliteIdempotentLedger;

$ledger = new SqliteIdempotentLedger($db);
$result = $ledger->runOnce($scope, $key, $digest, static function (PdoConnection $tx) use ($sku): array {
    $tx->execute('INSERT INTO orders (sku) VALUES (:sku)', ['sku' => $sku]);

    return ['orderId' => $tx->lastInsertId()];
});
```

The first call returns `$result->replayed === false`. After a successful
commit, a matching retry returns the saved `$result->value` with
`replayed === true`, even on a new connection. Both paths decode JSON objects
as associative arrays. The default table is `milpa_idempotency_ledger`.

The ledger takes the SQLite writer reservation before looking up a key.
Callback, JSON and receipt failures roll back the writes together. When
nested in an immediate transaction, the outer commit determines durability.
Use the supplied connection for every write. External effects such as email
or remote API calls are outside this transaction.

### 5. Versioned Schema Migrations

```php
use Milpa\Sql\MigrationRunner;

$runner = new MigrationRunner($db);
$report = $runner->migrate([$createAccounts, $createLedger]);
$status = $runner->status([$createAccounts, $createLedger]);
$runner->rollback([$createAccounts, $createLedger], steps: 1);
```

## Database operations

`php bin/coa capabilities:enable milpa/sql --sign` declares
`Milpa\Sql\Operations\DbOperations` in `config/operations.php`. Add the same
provider there if you installed the package with Composer alone.

Register the connection and the application's migrations in plugin `boot()`.
Use a persistent database for separate CLI invocations.

```php
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationProviderInterface;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;

$path = $root . '/var/db/app.sqlite';
$db = PdoConnection::fromConfig(SqlConfig::sqliteFile($path));
$container->registerService(ConnectionInterface::class, $db);
$container->registerService(MigrationProviderInterface::class, new class implements MigrationProviderInterface {
    public function migrations(): array
    {
        return [new CreateReceipts(), new AddReceiptIndex()];
    }
});
```

The example uses two application classes that implement `MigrationInterface`.
Versions are strings even when they contain only digits. On a fresh database
`db:status` reports every supplied migration as pending. Schema and permission
errors still surface to the caller.

For a plain `sqlite:<path>` that does not yet exist, status leaves PDO closed
and creates neither the file nor its parents. The first real connection
creates missing directories with mode `0775` subject to the process umask.
Keep the database inside a dedicated subdirectory such as `var/db/app.sqlite`
(never directly inside shared `var/`) and declare `storage` (`driver: sqlite`,
`path: var/db/app.sqlite`) so confined house work can mount that directory for
`db:migrate` and `db:rollback` without exposing shared house records in `var/`.
Keep the directory under application control. The driver rejects symbolic
links in the path. Memory connections and SQLite `file:` URIs use PDO directly.

To use a custom tracking table, register `MigrationRunner::class` with
`new MigrationRunner($db, 'app_versions')`. Each operation resolves its
services when invoked. A missing binding produces `ok: false` and names
the contract to register. The CLI, TUI and MCP share these operations.

| CLI command | Behavior |
| --- | --- |
| `php bin/coa db:status --json` | List applied and pending versions without creating a tracking table. |
| `php bin/coa db:migrate --sign --json` | Apply pending migrations in version order. Requires `db:migrate`. |
| `php bin/coa db:rollback --steps=2 --sign --json` | Revert the latest two versions. Requires `db:rollback`. |

`db:status` and `db:migrate` take no input: any other flag, `--dry-run` included, is
refused and nothing runs. `db:status` is the rehearsal: it lists what `db:migrate`
would apply.

`steps` defaults to 1 and accepts positive integers. Check the migration's
`down()` implementation before rollback. Reverting a schema change can
require a separate data restore.

## Public API

| Class or Interface | Role |
| --- | --- |
| `Milpa\Sql\MigrationProviderInterface` | Application migration list for the runner |
| `Milpa\Sql\Operations\DbOperations` | Lazy provider for status, migration and rollback |
| `Milpa\Sql\SqlConfig` | Immutable PDO configuration with fail-closed DSN validation and password redaction |
| `Milpa\Sql\ConnectionInterface` | Transactional SQL port (`query`, `fetchOne`, `fetchScalar`, `execute`, `transaction`) |
| `Milpa\Sql\PdoConnection` | Lazy PDO implementation with ACID rollback, nested `SAVEPOINT` support and opt-in SQLite `immediateTransaction()` |
| `Milpa\Sql\TransactionalRepository` | SQLite implementation of `RepositoryInterface` and `PagesResults` on a shared connection |
| `Milpa\Sql\SqliteIdempotentLedger` | Stores a result in the transaction that produced it |
| `Milpa\Sql\IdempotentResult` | JSON value and replay flag |
| `Milpa\Sql\IdempotencyConflictException` | Same scope and key with a different request digest |
| `Milpa\Sql\MigrationInterface` | Versioned, reversible SQL schema migration contract |
| `Milpa\Sql\MigrationRunner` | Transactional migration executor (`status`, `migrate`, `rollback`) |
| `Milpa\Sql\MigrationStatus` | Immutable snapshot of applied and pending migration versions |
| `Milpa\Sql\MigrationReport` | Immutable summary of executed, skipped, and rolled-back migrations |
| `Milpa\Sql\SqlException` | Base runtime exception wrapping PDO statement or connection failures |
| `Milpa\Sql\StorageBusyException` | Retryable contention with a positive retry delay in seconds |
| `Milpa\Sql\SqlDisabledException` | Fail-closed refusal when querying a disabled `SqlConfig` |
| `Milpa\Sql\MigrationException` | Fail-closed refusal for invalid tables, duplicate versions, or failed migrations |

## License

Apache-2.0 — see [LICENSE](LICENSE).

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=sql)**.
