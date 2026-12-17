---
name: sql
description: Execute parameterized transactional SQL queries, ACID rollbacks with nested savepoints, and versioned schema migrations using milpa/sql.
---

# Using `milpa/sql`

`milpa/sql` is an opt-in transactional SQL capability (`Milpa\Sql\*`) decoupled from document repositories (`milpa/data`).

## Core Pattern

1. Build configuration via `Milpa\Sql\SqlConfig::sqliteMemory()`, `SqlConfig::sqliteFile($path)`, or `SqlConfig::fromArray($config)`.
2. Construct `Milpa\Sql\PdoConnection::fromConfig($config)` — PDO is never instantiated until the first query runs.
3. Wrap multi-statement mutations inside `$db->transaction(fn (ConnectionInterface $tx) => ...)`; nested `transaction()` calls automatically use SQL `SAVEPOINT` frames.
4. Define schema evolution with `Milpa\Sql\MigrationInterface` and apply or revert via `Milpa\Sql\MigrationRunner($db, $table)`.

## Database operations

Enable `milpa/sql` with `capabilities:enable` or declare `Milpa\Sql\Operations\DbOperations` in `config/operations.php`. In plugin `boot()`, bind `ConnectionInterface::class` and `MigrationProviderInterface::class`. The provider's `migrations()` returns a list of `MigrationInterface`. Bind a custom `MigrationRunner` if the application uses its own tracking table. Check `db:status` before `db:migrate` or `db:rollback`. The latter accepts positive integer `steps` and defaults to one version.

## Invariants

- Never concatenate user input into SQL strings; always pass bound parameters to `query()`, `fetchOne()`, `fetchScalar()`, or `execute()`.
- Setting `enabled: false` on `SqlConfig` keeps PDO unloaded and fails closed with `SqlDisabledException` on any query attempt.
- Each migration runs inside its own transaction and rolls back cleanly on error without recording a partial version.
