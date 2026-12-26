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

namespace Milpa\Sql\Operations;

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationInterface;
use Milpa\Sql\MigrationProviderInterface;
use Milpa\Sql\MigrationReport;
use Milpa\Sql\MigrationRunner;
use Milpa\Sql\MigrationStatus;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/** Exposes the application's migrations to local operators without opening a connection at boot. */
final readonly class DbOperations implements CommandProvider
{
    private const SURFACES = ['cli', 'tui', 'mcp'];

    /**
     * The input of a command that takes none, closed. Left undeclared, a flag it does not have reached a handler that
     * reads no input, and `db:migrate --dry-run` migrated.
     */
    private const NO_INPUT = ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];

    /** Keep discovery independent of the application's database configuration. */
    public function __construct(private ContainerInterface $container)
    {
    }

    /**
     * Declare database inspection and migration commands without resolving the database.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'db:status',
                description: 'List applied and pending migration versions.',
                handler: $this->status(...),
                inputSchema: self::NO_INPUT,
                surfaces: self::SURFACES,
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'db:migrate',
                description: 'Apply all pending migrations in version order.',
                handler: $this->migrate(...),
                inputSchema: self::NO_INPUT,
                mutating: true,
                scopes: ['db:migrate'],
                surfaces: self::SURFACES,
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Compensatable,
                    Authority::Privileged,
                    subject: Subject::Data,
                    rollbackContract: 'db:rollback',
                ),
            ),
            new Operation(
                name: 'db:rollback',
                description: 'Roll back the most recently applied migration versions.',
                handler: $this->rollback(...),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'steps' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                    ],
                    'additionalProperties' => false,
                ],
                mutating: true,
                scopes: ['db:rollback'],
                surfaces: self::SURFACES,
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::ManualRecovery,
                    Authority::Privileged,
                    subject: Subject::Data,
                ),
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function status(): array
    {
        return $this->withMigrations(
            static fn (MigrationRunner $runner, array $migrations): MigrationStatus => $runner->status($migrations),
        );
    }

    /** @return array<string, mixed> */
    private function migrate(): array
    {
        return $this->withMigrations(
            static fn (MigrationRunner $runner, array $migrations): MigrationReport => $runner->migrate($migrations),
        );
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function rollback(array $input = []): array
    {
        $steps = \array_key_exists('steps', $input) ? $input['steps'] : 1;
        if (!\is_int($steps) || $steps < 1) {
            return ['ok' => false, 'error' => 'steps must be an integer of at least 1.'];
        }

        return $this->withMigrations(
            static fn (MigrationRunner $runner, array $migrations): MigrationReport => $runner->rollback($migrations, $steps),
        );
    }

    /**
     * Resolve only on invocation. A configured runner can use a custom tracking table.
     *
     * @param callable(MigrationRunner, list<MigrationInterface>): (MigrationStatus|MigrationReport) $run
     *
     * @return array<string, mixed>
     */
    private function withMigrations(callable $run): array
    {
        $connection = $this->service(ConnectionInterface::class);
        if ($connection === null) {
            return self::missing(ConnectionInterface::class);
        }
        $provider = $this->service(MigrationProviderInterface::class);
        if ($provider === null) {
            return self::missing(MigrationProviderInterface::class);
        }
        $runner = $this->service(MigrationRunner::class, new MigrationRunner($connection));
        if ($runner === null) {
            return self::missing(MigrationRunner::class);
        }

        $result = $run($runner, $provider->migrations());

        if ($result instanceof MigrationStatus) {
            return ['ok' => true, 'applied' => $result->applied, 'pending' => $result->pending];
        }

        return ['ok' => true, 'executed' => $result->executed, 'skipped' => $result->skipped, 'rolledBack' => $result->rolledBack];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     * @param T|null          $fallback
     *
     * @return T|null
     */
    private function service(string $id, ?object $fallback = null): ?object
    {
        try {
            if (!$this->container->has($id)) {
                return $fallback;
            }
            $service = $this->container->get($id);
        } catch (ContainerExceptionInterface) {
            return null;
        }

        return $service instanceof $id ? $service : null;
    }

    /** @return array{ok: false, error: string} */
    private static function missing(string $id): array
    {
        return ['ok' => false, 'error' => 'Register ' . $id . ' in the application container.'];
    }
}
