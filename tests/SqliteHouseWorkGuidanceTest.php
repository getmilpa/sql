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

use PHPUnit\Framework\TestCase;

/**
 * Keeps the SQLite directory convention consistent across capability metadata, the agent skill,
 * and README so house-local databases live under a dedicated `var/db/` subdirectory rather than
 * shared `var/`.
 */
final class SqliteHouseWorkGuidanceTest extends TestCase
{
    private static function repoRoot(): string
    {
        return \dirname(__DIR__);
    }

    public function testBriefingSkillAndReadmeRecommendDedicatedSqliteSubdirectory(): void
    {
        $composer = json_decode((string) file_get_contents(self::repoRoot() . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        $briefing = $composer['extra']['milpa']['capability']['briefing'] ?? '';
        self::assertIsString($briefing);
        self::assertStringContainsString('var/db/app.sqlite', $briefing);
        self::assertStringContainsString('storage', $briefing);

        $skill = (string) file_get_contents(self::repoRoot() . '/skills/sql/SKILL.md');
        self::assertStringContainsString('var/db/app.sqlite', $skill);
        self::assertStringContainsString('driver: sqlite', $skill);

        $readme = (string) file_get_contents(self::repoRoot() . '/README.md');
        self::assertStringContainsString('var/db/app.sqlite', $readme);
        self::assertStringContainsString('driver: sqlite', $readme);
    }

    public function testIdempotentLedgerGuidanceShowsSameConnectionWritesAndReplayBranch(): void
    {
        $skill = (string) file_get_contents(self::repoRoot() . '/skills/sql/SKILL.md');
        self::assertStringContainsString('new TransactionalRepository($tx,', $skill);
        self::assertStringContainsString('if ($result->replayed)', $skill);

        $doc = (new \ReflectionMethod(\Milpa\Sql\SqliteIdempotentLedger::class, 'runOnce'))->getDocComment();
        self::assertIsString($doc);
        self::assertStringContainsString('new TransactionalRepository($tx,', $doc);
        self::assertStringContainsString('if ($result->replayed)', $doc);
    }
}
