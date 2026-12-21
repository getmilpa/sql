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
 * A transaction or one of its savepoints. Each frame inherits the outer writer
 * reservation so a deferred child of an immediate writer may nest either way.
 *
 * @internal
 */
final readonly class TransactionFrame
{
    private bool $immediate;

    private int $level;

    /** Reject unsupported reservations before the connection opens its lazy handle. */
    public function __construct(PdoConnection $connection, public ?self $parent, bool $immediate)
    {
        if ($immediate && $connection->driverName() !== 'sqlite') {
            throw new \LogicException('Immediate transactions require SQLite.');
        }
        if ($immediate && $connection->inTransaction() && !$parent?->immediate) {
            throw new \LogicException('Cannot promote a deferred transaction. Start the outermost transaction with immediateTransaction().');
        }

        $this->immediate = $parent->immediate ?? $immediate;
        $this->level = ($parent->level ?? -1) + 1;
    }

    /** Reserve the SQLite writer before the first read when the caller requests it. */
    public function begin(\PDO $pdo): void
    {
        if ($this->parent !== null) {
            $pdo->exec('SAVEPOINT milpa_sp_' . $this->level);
        } elseif ($this->immediate) {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $pdo->beginTransaction();
        }
    }

    /** SQLite keeps a savepoint after rolling back to it. Release it on either path. */
    public function finish(\PDO $pdo, bool $rollback): void
    {
        if ($this->parent !== null) {
            if ($rollback) {
                $pdo->exec('ROLLBACK TO SAVEPOINT milpa_sp_' . $this->level);
            }
            $pdo->exec('RELEASE SAVEPOINT milpa_sp_' . $this->level);
        } elseif ($this->immediate) {
            $this->finishImmediate($pdo, $rollback);
        } elseif ($pdo->inTransaction()) {
            if ($rollback) {
                $pdo->rollBack();
            } else {
                $pdo->commit();
            }
        }
    }

    /** PHP 8.3 PDO SQLite only tracks transactions opened through beginTransaction(). */
    private function finishImmediate(\PDO $pdo, bool $rollback): void
    {
        try {
            $pdo->exec($rollback ? 'ROLLBACK' : 'COMMIT');
        } catch (\PDOException $error) {
            // INSERT OR ROLLBACK can already have ended the transaction.
            if (!$rollback || ($error->errorInfo[2] ?? null) !== 'cannot rollback - no transaction is active') {
                throw $error;
            }
        }
    }
}
