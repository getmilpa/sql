---
name: sql
description: Use a shared SQLite writer, document repositories, parameterized PDO queries, nested savepoints and versioned migrations with milpa/sql.
---

# Using `milpa/sql`

Composer autoloads `Milpa\Sql` and `Milpa\Data`. Leave both out of plugin `requires`.
Register a single `PdoConnection` in plugin `boot()` and share the instance across
the repositories participating in a write.

## SQLite documents

`TransactionalRepository` manages its own JSON document table (`seq`, `id`, `doc`).
Omit the third argument or choose a dedicated name. Never reuse a relational table created by a migration.

```php
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\Sql\TransactionalRepository;

$path = $root . '/var/db/app.sqlite'; // Dedicated directory under var/, never var/*.sqlite directly
$db = PdoConnection::fromConfig(new SqlConfig('sqlite:' . $path, options: [PDO::ATTR_TIMEOUT => 5]));
$first = new TransactionalRepository($db, FirstEntity::class);
$second = new TransactionalRepository($db, SecondEntity::class);

$db->immediateTransaction(static function () use ($first, $second, $id, $change): void {
    $current = $first->find($id) ?? throw new DomainException('Missing entity.');
    [$updated, $related] = $change($current);
    $first->save($updated);
    $second->save($related);
});
```

Both classes implement `Milpa\Data\EntityInterface`. Keep the stored `id` and its
type in `fromArray()`. The default table follows `Milpa\Data\SqliteRepository`.
The optional third argument is a trusted simple table name. Use distinct names
for independent collections of the same class.

- `find($id)` returns an entity or `null`. `save($entity)` returns its id and
  allocates one under the writer lock for a null id. `nextId()` only previews it.
- `delete($id)` tolerates absence. `all()` keeps insertion order across updates.
  `query($criteria)` uses strict equality. `page($criteria, $limit, $offset = 0)`
  bounds an unfiltered page in SQL. Filtered pages scan the documents first.
- Start `immediateTransaction()` **before reading**. It acquires the SQLite
  writer or raises `StorageBusyException` on contention before the callback.
  The timeout above is five seconds. Set `busyTimeoutMs: 0` on
  `SqlConfig::sqliteFile()` to fail immediately. Retry the entire operation
  if safe, including when contention occurs at commit. Throw to roll back.
  Nested transactions use savepoints. A deferred outer `transaction()` cannot
  be promoted. Separate connections cannot share a transaction.

## Commit a receipt with the business writes

Call `(new SqliteIdempotentLedger($db))->runOnce($scope, $key, $digest, $work)`.
Perform every domain write **inside** `$work` on the supplied `PdoConnection`
(for example via `new TransactionalRepository($tx, ...)` or `$tx->execute()` —
never write state to a separate file or connection outside `$work`), return a
JSON-serializable value, and check `if ($result->replayed)` after `runOnce()`
returns so concurrent callers or retries do not double-count, re-apply side
effects, or claim a fresh mutation when the receipt was replayed.

```php
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqliteIdempotentLedger;
use Milpa\Sql\TransactionalRepository;

$ledger = new SqliteIdempotentLedger($db);
$result = $ledger->runOnce(
    'orders:create',
    $idempotencyKey,
    $requestDigest,
    static function (PdoConnection $tx) use ($order): array {
        $orders = new TransactionalRepository($tx, Order::class);
        $id = $orders->save($order);

        return ['orderId' => $id];
    },
);

if ($result->replayed) {
    // Concurrent caller or retry matched a committed receipt:
    // return the saved receipt without repeating side effects or claiming a new write.
    return ['replayed' => true, 'receipt' => $result->value];
}

return ['replayed' => false, 'receipt' => $result->value];
```

A matching retry skips `$work` and returns the saved `$result->value` with
`$result->replayed === true`. A different digest for that key in the same
scope raises `IdempotencyConflictException`. External effects cannot roll back
with the database.

## SQL and migrations

Use `SqlConfig::sqliteMemory()` for tests, `SqlConfig::sqliteFile($path)` for a file
or `SqlConfig::fromArray($config)`. Construction opens nothing. With `enabled: false`
storage access throws `SqlDisabledException`. Bind values in `query()`, `fetchOne()`,
`fetchScalar()` and `execute()`. Other drivers use `transaction()` for raw SQL.

Keep house SQLite files in a dedicated subdirectory under `var/` (for example
`var/db/app.sqlite`, never directly in shared `var/`) and declare `storage`
(`driver: sqlite`, `path: var/db/app.sqlite`). SQLite writes journals alongside the
database file, so confined house work can mount that dedicated directory and run
`db:migrate` / `db:rollback` without opening shared `var/` or requesting manual approval.

Enable `milpa/sql` with `capabilities:enable` or declare `Milpa\Sql\Operations\DbOperations`
in `config/operations.php`. Bind `ConnectionInterface::class` and
`MigrationProviderInterface::class`. The provider's `migrations()` returns a list of
`MigrationInterface`. Bind a custom `MigrationRunner` for a different tracking table.
Inspect `db:status` before `db:migrate` or `db:rollback`. The latter accepts positive
integer `steps` and defaults to one version. Each migration has its own transaction.
