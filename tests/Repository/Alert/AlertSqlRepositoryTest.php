<?php

declare(strict_types=1);

namespace Kelpie\Tests\Repository\Alert;

use Generator;
use Kelpie\DataTransferObject\AlertState;
use Kelpie\Enum\AlertCause;
use Kelpie\Repository\Alert\AlertSqlRepository;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\Sql\SqlServiceInterface as SqlService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Repository\Alert\AlertSqlRepository
 *
 * What must hold:
 * - A failure upserts the row (counting up, keeping the first time) and reads it back
 * - Only the caller whose update changes one row may post; resolve deletes only the problem as it was read
 * - Open problems are read for the causes asked, and an unknown cause in the table is skipped
 *
 * @coversDefaultClass \Kelpie\Repository\Alert\AlertSqlRepository
 */
final class AlertSqlRepositoryTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * @var list<array{0: string, 1: array<int|string, mixed>}>
     */
    private array $queries = [];

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(AlertSqlRepository::class);
    }

    /**
     * A failure is upserted, a closing row starting again
     *
     * @return void
     */
    public function testRecordFailure(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->once())->method('query')
            ->with($this->logicalAnd($this->stringContains('failures = IF(resolved_by IS NULL, failures + 1, 1)'), $this->stringContains('resolved_by = NULL')), ['cause' => 'provider_credits', 'detail' => 'HTTP 402'])
            ->willReturn(1);

        (new AlertSqlRepository($this->createStub(Logger::class), $sql))->recordFailure(AlertCause::ProviderCredits, 'HTTP 402');
    }

    /**
     * Claims are set only where none is, and delete takes only the caller's claim
     *
     * @return void
     */
    public function testClaims(): void
    {
        $sql = $this->createMock(SqlService::class);
        $sql->expects($this->exactly(6))->method('query')->willReturnCallback(function (string $query, array $parameters): int {
            $this->assertArrayHasKey('claim', $parameters);
            $this->assertMatchesRegularExpression('/(posted_by IS NULL|resolved_by IS NULL|resolved_by = :claim|posted_by = :claim)/', $query);

            return 1;
        });
        $repository = new AlertSqlRepository($this->createStub(Logger::class), $sql);

        $repository->claimPost(AlertCause::ProviderKey, 1, 'a');
        $repository->markPosted(AlertCause::ProviderKey, 'a');
        $repository->releasePost(AlertCause::ProviderKey, 'a');
        $repository->claimResolve(new AlertState(AlertCause::ProviderKey, 1, '2026-11-29 03:00:00'), 'b');
        $repository->releaseResolve(AlertCause::ProviderKey, 'b');
        $repository->delete(AlertCause::ProviderKey, 'b');
    }

    /**
     * Open problems leave out closing ones, get includes them; unknown causes are skipped; none asked is no query
     *
     * @return void
     */
    public function testOpenAndGet(): void
    {
        $this->queries = [];
        $sql           = $this->createStub(SqlService::class);
        $sql->method('getRows')->willReturnCallback(function (string $query, array $parameters): Generator {
            $this->queries[] = [$query, $parameters];

            return $this->rows([
                ['cause' => 'gone', 'failures' => '1', 'first_failure_at' => '2026-11-29 01:00:00', 'detail' => null, 'posted_at' => null, 'posted_by' => null, 'resolved_by' => null],
                ['cause' => 'provider_unreachable', 'failures' => '3', 'first_failure_at' => '2026-11-29 02:00:00', 'detail' => null, 'posted_at' => '2026-11-29 02:01:00', 'posted_by' => 'a', 'resolved_by' => null],
            ]);
        });
        $repository = new AlertSqlRepository($this->createStub(Logger::class), $sql);

        $open = $repository->open([AlertCause::ProviderCredits, AlertCause::ProviderUnreachable]);
        $one  = $repository->get(AlertCause::ProviderUnreachable);

        $this->assertCount(1, $open);
        $this->assertSame([true, 'a'], [$open[0]->posted, $open[0]->postedBy]);
        $this->assertNotNull($one);
        $this->assertStringContainsString('WHERE cause IN (:c0, :c1) AND (resolved_by IS NULL OR resolve_claimed_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE)', $this->queries[0][0]);
        $this->assertSame(['c0' => 'provider_credits', 'c1' => 'provider_unreachable'], $this->queries[0][1]);
        $this->assertStringNotContainsString('resolved_by IS NULL', $this->queries[1][0]);
        $this->assertSame([], $repository->open([]));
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
