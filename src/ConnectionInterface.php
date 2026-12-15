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

/**
 * Transactional SQL port decoupled from document repositories (`milpa/data`).
 *
 * Supports parameterized queries, statement execution, and ACID transactions with nested savepoints.
 */
interface ConnectionInterface
{
    /**
     * Executes a parameterized SELECT query and returns all rows as associative arrays.
     *
     * @param array<int|string, mixed> $params
     *
     * @return list<array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array;

    /**
     * Executes a parameterized SELECT query and returns the first row, or `null` when none matched.
     *
     * @param array<int|string, mixed> $params
     *
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array;

    /**
     * Executes a parameterized SELECT query and returns the first column of the first row, or `null`.
     *
     * @param array<int|string, mixed> $params
     */
    public function fetchScalar(string $sql, array $params = []): mixed;

    /**
     * Executes a parameterized DML or DDL statement and returns the affected row count.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * Returns the last inserted row identifier from the underlying driver.
     */
    public function lastInsertId(?string $name = null): string;

    /**
     * Executes `$callback` inside an ACID transaction (or nested SAVEPOINT) and rolls back on any Throwable.
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     */
    public function transaction(callable $callback): mixed;

    /**
     * True while at least one transaction frame is open on this connection.
     */
    public function inTransaction(): bool;

    /**
     * Returns the lowercase PDO driver name (e.g. `sqlite`, `pgsql`, `mysql`).
     */
    public function driverName(): string;

    /**
     * True when the underlying driver handle has been lazily opened and not disconnected.
     */
    public function isConnected(): bool;

    /**
     * Closes the underlying driver handle when open.
     */
    public function disconnect(): void;
}
