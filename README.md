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
php bin/coa capabilities:enable sql --sign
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

Use `PdoConnection::immediateTransaction()` for a read followed by a decision to write. SQLite obtains the writer reservation before the callback starts. If it cannot acquire that reservation within the connection's busy timeout, the call throws `PDOException` and the callback never runs.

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

`ConnectionInterface::transaction()` keeps its existing API. Both methods restore the entry depth after a failed commit or savepoint release, so you can start the next transaction on the same connection.

### 3. Versioned Schema Migrations

```php
use Milpa\Sql\MigrationRunner;

$runner = new MigrationRunner($db);
$report = $runner->migrate([$createAccounts, $createLedger]);
$status = $runner->status([$createAccounts, $createLedger]);
$runner->rollback([$createAccounts, $createLedger], steps: 1);
```

## Public API

| Class or Interface | Role |
| --- | --- |
| `Milpa\Sql\SqlConfig` | Immutable PDO configuration with fail-closed DSN validation and password redaction |
| `Milpa\Sql\ConnectionInterface` | Transactional SQL port (`query`, `fetchOne`, `fetchScalar`, `execute`, `transaction`) |
| `Milpa\Sql\PdoConnection` | Lazy PDO implementation with ACID rollback, nested `SAVEPOINT` support and opt-in SQLite `immediateTransaction()` |
| `Milpa\Sql\MigrationInterface` | Versioned, reversible SQL schema migration contract |
| `Milpa\Sql\MigrationRunner` | Transactional migration executor (`status`, `migrate`, `rollback`) |
| `Milpa\Sql\MigrationStatus` | Immutable snapshot of applied and pending migration versions |
| `Milpa\Sql\MigrationReport` | Immutable summary of executed, skipped, and rolled-back migrations |
| `Milpa\Sql\SqlException` | Base runtime exception wrapping PDO statement or connection failures |
| `Milpa\Sql\SqlDisabledException` | Fail-closed refusal when querying a disabled `SqlConfig` |
| `Milpa\Sql\MigrationException` | Fail-closed refusal for invalid tables, duplicate versions, or failed migrations |

## License

Apache-2.0 — see [LICENSE](LICENSE).

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=sql)**.
