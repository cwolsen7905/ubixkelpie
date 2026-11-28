<?php

declare(strict_types=1);

namespace Kelpie\Tests\Repository\Project;

use Generator;
use InvalidArgumentException;
use Kelpie\DataTransferObject\ProjectSettingsPatch;
use Kelpie\Enum\ProjectMode;
use Kelpie\Repository\Project\ProjectSqlRepository;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\JsonService;
use Ubix\Service\Sql\SqlServiceInterface as SqlService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Repository\Project\ProjectSqlRepository
 *
 * What must hold:
 * - One project is read by path, and none is null
 * - The enrolled projects exclude off and come in path order
 * - Empty settings are null or empty, the protected paths are read from JSON, and unreadable JSON gives none
 * - A mode Kelpie does not know reads as off
 * - Every project is listed, off ones too, and a settings patch writes only the columns it holds, bound as parameters
 *
 * @coversDefaultClass \Kelpie\Repository\Project\ProjectSqlRepository
 */
final class ProjectSqlRepositoryTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(ProjectSqlRepository::class);
    }

    /**
     * A project by path, with every setting
     *
     * @return void
     */
    public function testGetByPath(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->once())->method('getRows')
            ->with($this->stringContains('WHERE path = :path'), ['path' => 'g/p'])
            ->willReturn($this->rows([$this->row(['gate_command' => 'make gate', 'protected_paths' => '["sql/**","a/b"]', 'triage_model' => 'x/y'])]));

        $project = $this->repository($this->createStub(Logger::class), $sql)->getByPath('g/p');

        $this->assertNotNull($project);
        $this->assertSame(ProjectMode::Push, $project->mode);
        $this->assertSame('make gate', $project->gateCommand);
        $this->assertSame(['sql/**', 'a/b'], $project->protectedPaths);
        $this->assertSame('x/y', $project->triageModel);
        $this->assertNull($project->reviewModel);
        $this->assertSame([30, 10, '2.00', 3], [$project->maxIssuesPerDay, $project->maxIssuesPerAuthorDay, $project->maxCostUsdDay, $project->maxFixCommitsPerMr]);
    }

    /**
     * The hard caps are unlimited (null) unless the row sets them
     *
     * @return void
     */
    public function testHardCaps(): void
    {
        $sql = $this->createStub(SqlService::class);
        $sql->method('getRows')->willReturnOnConsecutiveCalls(
            $this->rows([$this->row()]),
            $this->rows([$this->row(['max_cost_usd_day_hard' => '5.00', 'max_issues_per_day_hard' => '60', 'max_issues_per_author_day_hard' => '20'])]),
        );
        $repository = $this->repository($this->createStub(Logger::class), $sql);

        $unlimited = $repository->getByPath('g/p');
        $limited   = $repository->getByPath('g/p');

        $this->assertNotNull($unlimited);
        $this->assertSame([null, null, null], [$unlimited->maxCostUsdDayHard, $unlimited->maxIssuesPerDayHard, $unlimited->maxIssuesPerAuthorDayHard]);
        $this->assertNotNull($limited);
        $this->assertSame(['5.00', 60, 20], [$limited->maxCostUsdDayHard, $limited->maxIssuesPerDayHard, $limited->maxIssuesPerAuthorDayHard]);
    }

    /**
     * Triage branches: NULL is dev and staging; a list is read as given; empty or unreadable is the default, with a warning
     *
     * @return void
     */
    public function testTriageBranches(): void
    {
        $sql = $this->createStub(SqlService::class);
        $sql->method('getRows')->willReturnOnConsecutiveCalls(
            $this->rows([$this->row()]),
            $this->rows([$this->row(['triage_branches' => '["main"]'])]),
            $this->rows([$this->row(['triage_branches' => '[]'])]),
            $this->rows([$this->row(['triage_branches' => '{"main"'])]),
        );
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->exactly(3))->method('warning');
        $repository = $this->repository($logger, $sql);

        $read = [];
        for ($i = 0; $i < 4; $i++) {
            $project = $repository->getByPath('g/p');
            $this->assertNotNull($project);
            $read[] = $project->triageBranches;
        }

        $this->assertSame([['dev', 'staging'], ['main'], ['dev', 'staging'], ['dev', 'staging']], $read);
    }

    /**
     * No row
     *
     * @return void
     */
    public function testGetByPathMissing(): void
    {
        $sql = $this->createStub(SqlService::class);
        $sql->method('getRows')->willReturn($this->rows([]));

        $this->assertNull($this->repository($this->createStub(Logger::class), $sql)->getByPath('g/none'));
    }

    /**
     * The enrolled projects leave off out
     *
     * @return void
     */
    public function testGetEnrolled(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->once())->method('getRows')
            ->with($this->logicalAnd($this->stringContains("mode <> 'off'"), $this->stringContains('ORDER BY path')), [])
            ->willReturn($this->rows([$this->row(['path' => 'g/a']), $this->row(['path' => 'g/b', 'mode' => 'propose'])]));

        $projects = $this->repository($this->createStub(Logger::class), $sql)->getEnrolled();

        $this->assertSame(['g/a', 'g/b'], array_column($projects, 'path'));
        $this->assertSame(ProjectMode::Propose, $projects[1]->mode);
    }

    /**
     * A row with a mode Kelpie does not know reads as off, so it is not enrolled
     *
     * @return void
     */
    public function testGetEnrolledLeavesOutAnUnknownMode(): void
    {
        $sql = $this->createStub(SqlService::class);
        $sql->method('getRows')->willReturn($this->rows([$this->row(['path' => 'g/a', 'mode' => 'yolo']), $this->row(['path' => 'g/b', 'mode' => 'push'])]));

        $projects = $this->repository($this->createStub(Logger::class), $sql)->getEnrolled();

        $this->assertSame(['g/b'], array_column($projects, 'path'));
    }

    /**
     * Unknown mode and unreadable globs are safe
     *
     * @return void
     */
    public function testUnreadableValuesAreSafe(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->exactly(2))->method('warning');
        $sql = $this->createStub(SqlService::class);
        $sql->method('getRows')->willReturn($this->rows([$this->row(['mode' => 'yolo', 'protected_paths' => '{not json', 'gate_command' => ''])]));

        $project = $this->repository($logger, $sql)->getByPath('g/p');

        $this->assertNotNull($project);
        $this->assertSame(ProjectMode::Off, $project->mode);
        $this->assertSame([], $project->protectedPaths);
        $this->assertNull($project->gateCommand);
    }

    /**
     * Every project, the off ones included
     *
     * @return void
     */
    public function testGetAllIncludesOff(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->once())->method('getRows')
            ->with($this->logicalAnd($this->stringContains('ORDER BY path'), $this->logicalNot($this->stringContains('WHERE'))))
            ->willReturn($this->rows([$this->row(['mode' => 'off', 'path' => 'a/a']), $this->row(['path' => 'b/b'])]));

        $projects = $this->repository($this->createStub(Logger::class), $sql)->getAll();

        $this->assertSame(['a/a', 'b/b'], [$projects[0]->path, $projects[1]->path]);
        $this->assertSame(ProjectMode::Off, $projects[0]->mode);
    }

    /**
     * A patch becomes one UPDATE of the named columns, with values bound and a null hard cap written as NULL
     *
     * @return void
     */
    public function testUpdateSettings(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->once())->method('query')
            ->with(
                'UPDATE ubixkelpie.projects SET max_cost_usd_day_hard = :max_cost_usd_day_hard, max_issues_per_day = :max_issues_per_day, mode = :mode WHERE path = :path',
                ['path' => 'g/p', 'mode' => 'push', 'max_cost_usd_day_hard' => null, 'max_issues_per_day' => 40],
            )
            ->willReturn(1);

        $this->repository($this->createStub(Logger::class), $sql)->updateSettings('g/p', new ProjectSettingsPatch([
            'max_cost_usd_day_hard' => null,
            'max_issues_per_day'    => 40,
            'mode'                  => ProjectMode::Push,
        ]));
    }

    /**
     * A column that is not a setting is refused before any SQL runs, so a name can never be injected
     *
     * @return void
     */
    public function testUpdateSettingsRefusesAnotherColumn(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->never())->method('query');

        $this->expectException(InvalidArgumentException::class);
        $this->repository($this->createStub(Logger::class), $sql)->updateSettings('g/p', new ProjectSettingsPatch(['gate_command' => 'rm -rf']));
    }

    /**
     * An empty patch runs no SQL
     *
     * @return void
     */
    public function testUpdateSettingsEmptyPatchWritesNothing(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->never())->method('query');

        $this->repository($this->createStub(Logger::class), $sql)->updateSettings('g/p', new ProjectSettingsPatch());
    }

    /**
     * @param Logger     $logger The logger
     * @param SqlService $sql    The SQL service
     *
     * @return ProjectSqlRepository
     */
    private function repository(Logger $logger, SqlService $sql): ProjectSqlRepository
    {
        return new ProjectSqlRepository($logger, $sql, new JsonService($this->createStub(Logger::class)));
    }

    /**
     * @param array<string, mixed> $overrides Columns to change
     *
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return $overrides + [
            'gate_command'                   => null,
            'max_cost_usd_day'               => '2.00',
            'max_cost_usd_day_hard'          => null,
            'max_fix_commits_per_mr'         => '3',
            'max_issues_per_author_day'      => '10',
            'max_issues_per_author_day_hard' => null,
            'max_issues_per_day'             => '30',
            'max_issues_per_day_hard'        => null,
            'mode'                           => 'push',
            'path'                           => 'g/p',
            'protected_paths'                => null,
            'review_model'                   => null,
            'triage_branches'                => null,
            'triage_model'                   => null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows The rows
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(array $rows): Generator
    {
        yield from $rows;
    }
}
