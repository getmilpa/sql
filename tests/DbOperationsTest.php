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
use Milpa\Sql\MigrationRunner;
use Milpa\Sql\Operations\DbOperations;
use Milpa\Sql\PdoConnection;
use Milpa\Sql\SqlConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

final class DbOperationsTest extends TestCase
{
    public function testCapabilityDeclaresOperationsWithoutResolvingServices(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('has');
        $container->expects(self::never())->method('get');
        $operations = (new DbOperations($container))->operations();
        $names = ['db:status', 'db:migrate', 'db:rollback'];

        self::assertSame($names, array_column($operations, 'name'));
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([DbOperations::class], $manifest['extra']['milpa']['capability']['operations']);
        foreach ($operations as $operation) {
            self::assertContains($operation->name, $manifest['extra']['milpa']['capability']['unlocks']);
            self::assertSame(['cli', 'tui', 'mcp'], $operation->surfaces);
            self::assertFalse($operation->supportsSurface('http'));
            self::assertTrue($operation->effectCeiling()->isFullyClassified());
        }
    }

    public function testEffectsAndInputsDescribeThePublishedContracts(): void
    {
        [$status, $migrate, $rollback] = (new DbOperations($this->createStub(ContainerInterface::class)))->operations();

        self::assertFalse($status->mutating);
        self::assertEquals(EffectProfile::readOnly(), $status->effects);
        $this->assertMutation($migrate, Reversibility::Compensatable);
        self::assertSame('db:rollback', $migrate->effects?->rollbackContract);
        $this->assertMutation($rollback, Reversibility::ManualRecovery);
        self::assertNotNull($rollback->inputSchema);
        self::assertSame('integer', $rollback->inputSchema['properties']['steps']['type']);
        self::assertSame(1, $rollback->inputSchema['properties']['steps']['minimum']);
        self::assertSame(1, $rollback->inputSchema['properties']['steps']['default']);
    }

    public function testMissingAndMisconfiguredServicesNameTheRequiredContract(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        foreach (['db:status', 'db:migrate', 'db:rollback'] as $name) {
            $this->assertMissing(ConnectionInterface::class, $this->runOperation($name));
            $this->assertMissing(MigrationProviderInterface::class, $this->runOperation($name, [ConnectionInterface::class => $connection]));
        }
        $this->assertMissing(ConnectionInterface::class, $this->runOperation('db:status', [ConnectionInterface::class => new \stdClass()]));
        $this->assertMissing(MigrationProviderInterface::class, $this->runOperation('db:status', [
            ConnectionInterface::class => $connection,
            MigrationProviderInterface::class => new \stdClass(),
        ]));
        $this->assertMissing(MigrationRunner::class, $this->runOperation('db:status', [
            ConnectionInterface::class => $connection,
            MigrationProviderInterface::class => $this->createStub(MigrationProviderInterface::class),
            MigrationRunner::class => new \stdClass(),
        ]));
    }

    public function testOperationsReportOrderedVersionsAndRollbackOneByDefault(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $services = $this->services($db);
        $versions = ['001', '002'];
        $db->execute('PRAGMA query_only = ON');
        self::assertSame(['ok' => true, 'applied' => [], 'pending' => $versions], $this->runOperation('db:status', $services));
        $db->execute('PRAGMA query_only = OFF');

        self::assertSame(
            ['ok' => true, 'executed' => $versions, 'skipped' => [], 'rolledBack' => []],
            $this->runOperation('db:migrate', $services),
        );
        self::assertSame(2, $db->fetchScalar('SELECT COUNT(*) FROM milpa_migrations'));
        self::assertSame(
            ['ok' => true, 'executed' => [], 'skipped' => $versions, 'rolledBack' => []],
            $this->runOperation('db:migrate', $services),
        );
        self::assertSame(
            ['ok' => true, 'executed' => [], 'skipped' => [], 'rolledBack' => ['002']],
            $this->runOperation('db:rollback', $services),
        );
        self::assertSame(['ok' => true, 'applied' => ['001'], 'pending' => ['002']], $this->runOperation('db:status', $services));
    }

    public function testACustomRunnerOwnsAllThreeCallsAndRespectsExplicitSteps(): void
    {
        $db = PdoConnection::fromConfig(SqlConfig::sqliteMemory());
        $services = $this->services($db);
        $services[MigrationRunner::class] = new MigrationRunner($db, 'app_versions');

        self::assertSame(['001', '002'], $this->runOperation('db:migrate', $services)['executed']);
        self::assertSame(['001', '002'], $this->runOperation('db:status', $services)['applied']);
        self::assertSame(['002', '001'], $this->runOperation('db:rollback', $services, ['steps' => 2])['rolledBack']);
        self::assertSame(0, $db->fetchScalar('SELECT COUNT(*) FROM app_versions'));
        self::assertSame(0, $db->fetchScalar("SELECT COUNT(*) FROM sqlite_master WHERE name = 'milpa_migrations'"));
    }

    public function testInvalidStepsCannotReachTheDatabase(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('has');
        $container->expects(self::never())->method('get');
        foreach ([0, -1, 1.5, '2', true, null, []] as $steps) {
            $result = $this->invoke($container, 'db:rollback', ['steps' => $steps]);
            self::assertFalse($result['ok']);
            self::assertStringContainsString('steps', $result['error']);
        }
    }

    public function testAContainerFailureNamesTheContractWithoutLeakingDetails(): void
    {
        $failure = new class ('private DSN') extends \RuntimeException implements ContainerExceptionInterface {};
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willThrowException($failure);
        $result = $this->invoke($container, 'db:migrate');

        $this->assertMissing(ConnectionInterface::class, $result);
        self::assertStringNotContainsString('private DSN', $result['error']);
    }

    /** @return array<string, object> */
    private function services(ConnectionInterface $db): array
    {
        $migrations = [];
        foreach (['002', '001'] as $version) {
            $migration = $this->createStub(MigrationInterface::class);
            $migration->method('version')->willReturn($version);
            $migrations[] = $migration;
        }
        $provider = $this->createStub(MigrationProviderInterface::class);
        $provider->method('migrations')->willReturn($migrations);

        return [ConnectionInterface::class => $db, MigrationProviderInterface::class => $provider];
    }

    /** @param array<string, mixed> $result */
    private function assertMissing(string $contract, array $result): void
    {
        self::assertFalse($result['ok']);
        self::assertStringContainsString($contract, $result['error']);
    }

    /**
     * @param array<string, object> $services
     * @param array<string, mixed>  $input
     *
     * @return array<string, mixed>
     */
    private function runOperation(string $name, array $services = [], array $input = []): array
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);

        return $this->invoke($container, $name, $input);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function invoke(ContainerInterface $container, string $name, array $input = []): array
    {
        foreach ((new DbOperations($container))->operations() as $operation) {
            if ($operation->name === $name) {
                self::assertIsCallable($operation->handler);

                return ($operation->handler)($input);
            }
        }

        self::fail('Unknown operation ' . $name);
    }

    private function assertMutation(Operation $operation, Reversibility $reversibility): void
    {
        self::assertTrue($operation->mutating);
        self::assertSame([$operation->name], $operation->scopes);
        self::assertNotNull($operation->effects);
        self::assertSame(Mutation::Persistent, $operation->effects->mutation);
        self::assertSame(Externality::None, $operation->effects->externality);
        self::assertSame($reversibility, $operation->effects->reversibility);
        self::assertSame(Authority::Privileged, $operation->effects->authority);
        self::assertSame(Subject::Data, $operation->effects->subject);
    }
}
