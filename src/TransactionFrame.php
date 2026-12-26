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
final class TransactionFrame
{
    private ?\Throwable $aborted = null;

    private readonly bool $immediate;

    private readonly int $level;

    /** Reject unsupported reservations before the connection opens its lazy handle. */
    public function __construct(PdoConnection $connection, public readonly ?self $parent, bool $immediate)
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
        try {
            if ($this->parent !== null) {
                $pdo->exec('SAVEPOINT milpa_sp_' . $this->level);
            } elseif ($this->immediate) {
                $pdo->exec('BEGIN IMMEDIATE');
            } else {
                $pdo->beginTransaction();
            }
        } catch (\PDOException $error) {
            throw PdoFailure::translate($error);
        }
    }

    /** Block accidental autocommit if a caller catches an error that ended the entire unit. */
    public function assertActive(): void
    {
        if ($this->aborted !== null) {
            throw $this->aborted;
        }
    }

    /** Complete this frame, propagating a database-wide abort even if the callback returned. */
    public function finish(\PDO $pdo, ?\Throwable $failure = null): void
    {
        if ($failure === null) {
            $this->assertActive();
        }

        try {
            if ($this->parent !== null) {
                $this->finishSavepoint($pdo, $this->parent, $failure);
            } elseif ($this->immediate) {
                $this->finishImmediate($pdo, $failure !== null);
            } elseif ($pdo->inTransaction()) {
                if ($failure !== null) {
                    $pdo->rollBack();
                } else {
                    $pdo->commit();
                }
            }
        } catch (\PDOException $error) {
            throw PdoFailure::translate($error);
        }
    }

    /** SQLite keeps a savepoint after ROLLBACK TO, but RAISE(ROLLBACK) removes every frame. */
    private function finishSavepoint(\PDO $pdo, self $parent, ?\Throwable $failure): void
    {
        $name = 'milpa_sp_' . $this->level;
        if ($failure !== null) {
            try {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $name);
            } catch (\PDOException $error) {
                if (!$this->immediate || ($error->errorInfo[2] ?? null) !== 'no such savepoint: ' . $name) {
                    throw $error;
                }

                $parent->aborted = $failure;

                return;
            }
        }
        $pdo->exec('RELEASE SAVEPOINT ' . $name);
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
