<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Autofix;

use Kelpie\DataTransferObject\PipelineState;
use Kelpie\Service\Autofix\PipelineWatchService;
use Kelpie\Tests\GitLab\FakeGitlab;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Autofix\PipelineWatchService
 *
 * What must hold:
 * - It reads until the commit's pipeline settles, sleeping between reads
 * - When the wait runs out it returns the last pipeline seen, or null when none was
 * - An unreadable read is waited through, not taken for an answer
 * - Only success, failed, canceled, skipped and manual are settled
 * - A failed pipeline is a configuration error when GitLab gave errors, or when it never started and has no job
 *
 * @coversDefaultClass \Kelpie\Service\Autofix\PipelineWatchService
 */
final class PipelineWatchServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    private FakeGitlab $gitlab;

    private float $now = 0.0;

    /**
     * The sleeps asked for, in seconds
     *
     * @var list<int>
     */
    private array $slept = [];

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(PipelineWatchService::class);
    }

    /**
     * No pipeline, then running, then failed: the failed one comes back after two sleeps
     *
     * @return void
     */
    public function testWaitsUntilSettled(): void
    {
        $this->gitlab->commitPipelines([false, null, ['id' => 50, 'status' => 'running'], ['id' => 50, 'jobs' => 0, 'status' => 'failed']]);

        $state = $this->watcher(300)->watch('1', 'abc');

        $this->assertNotNull($state);
        $this->assertSame('failed', $state->status);
        $this->assertTrue($this->watcher(0)->configError($state));
        $this->assertSame([10, 10, 10], $this->slept);
    }

    /**
     * A pipeline still running when the wait runs out comes back as it was last seen
     *
     * @return void
     */
    public function testGivesUpWithTheLastSeen(): void
    {
        $this->gitlab->commitPipelines([['id' => 50, 'status' => 'running']]);

        $state = $this->watcher(30)->watch('1', 'abc');

        $this->assertNotNull($state);
        $this->assertSame('running', $state->status);
        $this->assertSame([10, 10, 10], $this->slept);
    }

    /**
     * No pipeline at all within the wait is null
     *
     * @return void
     */
    public function testNoPipelineIsNull(): void
    {
        $this->gitlab->commitPipelines([false]);

        $this->assertNull($this->watcher(0)->watch('1', 'abc'));
        $this->assertSame([], $this->slept);
    }

    /**
     * Settled and failed
     *
     * @return void
     */
    public function testSettledAndFailed(): void
    {
        $watcher = $this->watcher(0);

        $this->assertFalse($watcher->settled(new PipelineState(1, 'running')));
        $this->assertFalse($watcher->settled(new PipelineState(1, 'created')));
        $this->assertTrue($watcher->settled(new PipelineState(1, 'success')));
        $this->assertFalse($watcher->failed(new PipelineState(1, 'success')));
        $this->assertTrue($watcher->failed(new PipelineState(1, 'failed')));
        $this->assertTrue($watcher->failed(new PipelineState(1, 'canceled')));
    }

    /**
     * A configuration error: errors given, or no job and never started; a failed job is not one
     *
     * @return void
     */
    public function testConfigError(): void
    {
        $watcher = $this->watcher(0);

        $this->assertTrue($watcher->configError(new PipelineState(1, 'failed', jobs: 0, started: false)));
        $this->assertTrue($watcher->configError(new PipelineState(1, 'failed', yamlErrors: 'Project not found or access denied')));
        $this->assertFalse($watcher->configError(new PipelineState(1, 'failed', jobs: 6, started: true)));
        $this->assertFalse($watcher->configError(new PipelineState(1, 'failed', jobs: -1, started: false)));
        $this->assertFalse($watcher->configError(new PipelineState(1, 'canceled', jobs: 0, started: false)));
    }

    /**
     * Fresh fake and clock
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->gitlab = new FakeGitlab();
        $this->now    = 0.0;
        $this->slept  = [];
    }

    /**
     * A watcher on the fake, with a clock that moves only when it sleeps
     *
     * @param int $wait The wait in seconds
     *
     * @return PipelineWatchService
     */
    private function watcher(int $wait): PipelineWatchService
    {
        $logger = $this->createStub(Logger::class);

        return new PipelineWatchService(
            $logger,
            $this->gitlab->writer($logger),
            $wait,
            10,
            function (int $seconds): void {
                $this->slept[] = $seconds;
                $this->now    += $seconds;
            },
            function (): float {
                return $this->now;
            },
        );
    }
}
