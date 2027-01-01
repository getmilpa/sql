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

namespace Milpa\Sql;

/** Commit a JSON receipt and its business writes together on one SQLite connection. */
final readonly class SqliteIdempotentLedger
{
    private string $table;

    /** Select a durable table in the main database, even when a temporary table has the same name. */
    public function __construct(private PdoConnection $db, string $table = 'milpa_idempotency_ledger')
    {
        if ($db->driverName() !== 'sqlite') {
            throw new \InvalidArgumentException('SqliteIdempotentLedger requires SQLite.');
        }
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $table) !== 1 || str_starts_with(strtolower($table), 'sqlite_')) {
            throw new \InvalidArgumentException('Expected a valid, non-reserved SQLite table name.');
        }
        $this->table = 'main."' . $table . '"';
    }

    /**
     * Reserve the writer before looking up the key. Perform every domain write inside `$work` on
     * the supplied `PdoConnection` (never on a separate file or connection outside `$work`) so
     * writes commit or roll back atomically with the receipt, and return a JSON-serializable value.
     * Check `if ($result->replayed)` after `runOnce()` returns so concurrent callers or retries do
     * not double-count, re-apply side effects, or claim a fresh mutation on a replayed receipt.
     *
     * ```php
     * $result = $ledger->runOnce('orders:create', $key, $digest, static function (PdoConnection $tx) use ($order): array {
     *     $orders = new TransactionalRepository($tx, Order::class);
     *
     *     return ['orderId' => $orders->save($order)];
     * });
     *
     * if ($result->replayed) {
     *     return ['replayed' => true, 'receipt' => $result->value];
     * }
     * ```
     *
     * @param callable(PdoConnection): mixed $work
     *
     * @throws StorageBusyException         when SQLite cannot acquire a lock
     * @throws SqlException                 when the receipt cannot be stored or read
     * @throws \Throwable                   if the callback fails
     * @throws IdempotencyConflictException when a committed key has a different request digest
     * @throws \JsonException               when the value cannot be encoded or replayed
     */
    public function runOnce(string $scope, string $key, string $requestDigest, callable $work): IdempotentResult
    {
        return $this->db->immediateTransaction(function (PdoConnection $db) use ($scope, $key, $requestDigest, $work): IdempotentResult {
            $db->execute(
                "CREATE TABLE IF NOT EXISTS {$this->table} (
                    scope TEXT NOT NULL,
                    key TEXT NOT NULL,
                    request_digest TEXT NOT NULL,
                    value_json TEXT NOT NULL,
                    PRIMARY KEY (scope, key)
                ) WITHOUT ROWID",
            );

            $identity = ['scope' => $scope, 'key' => $key];
            $receipt = $db->fetchOne(
                "SELECT request_digest, value_json FROM {$this->table} WHERE scope = :scope AND key = :key",
                $identity,
            );
            if ($receipt !== null) {
                if ($receipt['request_digest'] !== $requestDigest) {
                    throw new IdempotencyConflictException('This idempotency key belongs to a different request.');
                }
                if (!\is_string($receipt['value_json'])) {
                    throw new SqlException('Expected a JSON receipt.');
                }

                return new IdempotentResult(json_decode($receipt['value_json'], true, flags: JSON_THROW_ON_ERROR), replayed: true);
            }

            $json = json_encode($work($db), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $inserted = $db->execute(
                "INSERT INTO {$this->table} (scope, key, request_digest, value_json) VALUES (:scope, :key, :digest, :value)",
                $identity + ['digest' => $requestDigest, 'value' => $json],
            );
            if ($inserted !== 1) {
                throw new SqlException('The idempotency receipt was not stored.');
            }

            return new IdempotentResult(json_decode($json, true, flags: JSON_THROW_ON_ERROR), replayed: false);
        });
    }
}
