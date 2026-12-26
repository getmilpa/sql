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

use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Console\OperationSigner;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Sql\ConnectionInterface;
use Milpa\Sql\MigrationInterface;
use Milpa\Sql\MigrationProviderInterface;
use Milpa\Sql\Operations\DbOperations;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use Milpa\ToolRuntime\Identity\NonceLedger;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorizer;
use Milpa\ToolRuntime\Identity\SignatureVerifier;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * `coa db:migrate --dry-run --sign` migrated: with no input schema the flag reached the handler, which reads none, and
 * the rehearsal somebody asked for was the real thing.
 */
final class AFlagNoDatabaseCommandTakesRunsNothingTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function slips(): iterable
    {
        foreach (['--dry-run', '--dry-run=true', '--dryrun', '--pretend', '--steps=1', '--step=2'] as $flag) {
            yield $flag => [$flag];
        }
    }

    #[DataProvider('slips')]
    public function testMigrateRefusesItBeforeASignatureIsAskedFor(string $flag): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        [$exit, $said, $signatures] = $this->terminal($this->operation('db:migrate', $db), [$flag, '--sign']);

        self::assertSame([1, 0, 0], [$exit, $signatures, $this->tables($db)], $said);
        self::assertStringContainsString("unknown field '" . explode('=', ltrim($flag, '-'))[0] . "'", $said);
    }

    #[DataProvider('slips')]
    public function testStatusRefusesItToo(string $flag): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('has');
        $container->expects(self::never())->method('get');
        [$exit, $said] = $this->terminal((new DbOperations($container))->operations()[0], [$flag]);

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString('unknown field', $said);
    }

    /** The control: the same call without the flag does migrate, so what stopped the others was the flag. */
    public function testTheSameCallWithoutTheFlagMigrates(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        [$exit, $said, $signatures] = $this->terminal($this->operation('db:migrate', $db), ['--sign']);

        self::assertSame([0, 1, 1], [$exit, $signatures, $this->tables($db)], $said);
        self::assertSame(0, $this->terminal($this->operation('db:status', $db), [])[0]);
    }

    /** No operation of this package leaves its input undeclared: the next one is held to it as well. */
    public function testEveryOperationClosesItsInput(): void
    {
        foreach ((new DbOperations($this->createStub(ContainerInterface::class)))->operations() as $operation) {
            self::assertSame('object', $operation->inputSchema['type'] ?? null, $operation->name);
            self::assertFalse($operation->inputSchema['additionalProperties'] ?? null, $operation->name);
        }
    }

    /** How many tables the one migration of {@see self::operation()} left in the database: it creates `harvest`. */
    private function tables(ConnectionInterface $db): int
    {
        return (int) $db->fetchScalar("SELECT COUNT(*) FROM sqlite_master WHERE name = 'harvest'");
    }

    private function operation(string $name, ConnectionInterface $db): Operation
    {
        $migration = $this->createStub(MigrationInterface::class);
        $migration->method('version')->willReturn('001');
        $migration->method('up')->willReturnCallback(static function (ConnectionInterface $db): void {
            $db->execute('CREATE TABLE harvest (id INTEGER)');
        });
        $provider = $this->createStub(MigrationProviderInterface::class);
        $provider->method('migrations')->willReturn([$migration]);
        $services = [ConnectionInterface::class => $db, MigrationProviderInterface::class => $provider];
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);
        foreach ((new DbOperations($container))->operations() as $operation) {
            if ($operation->name === $name) {
                return $operation;
            }
        }

        self::fail('Unknown operation ' . $name);
    }

    /**
     * One terminal call through the family's CLI runner, signed when it asks to be: a lab key stands in for the
     * operator's, and everything around it is what ships.
     *
     * @param list<string> $argv
     *
     * @return array{0: int, 1: string, 2: int} the exit code, what was printed, and how many signatures were asked for
     */
    private function terminal(Operation $operation, array $argv): array
    {
        $key = new class () implements OperationSigner, SignatureVerifier {
            public int $asked = 0;

            public function sign(string $operation, array $arguments, string $host, int $now): array
            {
                ++$this->asked;
                $payload = (new OperationAuthorization($operation, $arguments, $host, gmdate('c', $now), bin2hex(random_bytes(16))))->canonical();

                return [$payload, hash('sha256', $payload)];
            }

            public function verify(string $payload, string $signature): ?VerifiedSigner
            {
                return hash_equals(hash('sha256', $payload), $signature) ? new VerifiedSigner(str_repeat('A', 40)) : null;
            }
        };
        $nonces = $this->createStub(NonceLedger::class);
        $nonces->method('spend')->willReturn(true);
        $said = '';
        $exit = (new CliRunner(signer: $key, authorizer: new OperationAuthorizer($key, $nonces)))->run(
            $operation,
            $argv,
            $this->createStub(DIContainerInterface::class),
            static function (string $line) use (&$said): void {
                $said .= $line . "\n";
            },
        );

        return [$exit, $said, $key->asked];
    }
}
