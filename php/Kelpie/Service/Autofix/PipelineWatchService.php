<?php

declare(strict_types=1);

namespace Kelpie\Service\Autofix;

use Closure;
use Kelpie\DataTransferObject\PipelineState;
use Kelpie\GitLab\DiscussionWriter;
use Psr\Log\LoggerInterface as Logger;

/**
 * Watches the pipeline of a commit Kelpie just pushed, so a thread is not told "Fixed" over a red or broken pipeline
 *
 * It polls GitLab until the newest pipeline of the commit settles, or the wait is over. A CI configuration error
 * (GitLab could not build the pipeline, so no job ran) settles in seconds; a whole pipeline may take longer than the
 * wait, and then the last state seen is returned. The worker is busy while it waits, so the wait is bounded
 * (`KELPIE_PUSH_PIPELINE_WAIT`).
 *
 * @see \Kelpie\Tests\Service\Autofix\PipelineWatchServiceTest PHPUnit test case
 */
final class PipelineWatchService
{
    public const int DEFAULT_WAIT_SECONDS = 300;

    public const int DEFAULT_POLL_SECONDS = 10;

    /**
     * Statuses after which a pipeline does nothing more by itself
     */
    private const array SETTLED = ['success', 'failed', 'canceled', 'skipped', 'manual'];

    /**
     * Sleeps for a number of seconds
     *
     * @var Closure(int): void
     */
    private Closure $sleeper;

    /**
     * Reads the clock in seconds
     *
     * @var Closure(): float
     */
    private Closure $seconds;

    /**
     * Constructor
     *
     * @param Logger           $logger      Logger
     * @param DiscussionWriter $writer      GitLab, as the bot
     * @param int              $waitSeconds The longest wait for the pipeline to settle
     * @param int              $pollSeconds The pause between two reads
     * @param ?Closure         $sleep       Sleeps (`Closure(int): void`); null uses `sleep()`
     * @param ?Closure         $clock       Seconds as a float (`Closure(): float`); null uses `microtime(true)`
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly DiscussionWriter $writer,
        private readonly int $waitSeconds = self::DEFAULT_WAIT_SECONDS,
        private readonly int $pollSeconds = self::DEFAULT_POLL_SECONDS,
        ?Closure $sleep = null,
        ?Closure $clock = null,
    ) {
        $this->sleeper = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->seconds = $clock ?? static function (): float {
            return microtime(true);
        };
    }

    /**
     * Wait for the commit's pipeline to settle
     *
     * @param string $project The project ID or path
     * @param string $sha     The pushed commit
     *
     * @return ?PipelineState The settled pipeline, or the last one seen when the wait ran out; null when none was seen
     */
    public function watch(string $project, string $sha): ?PipelineState
    {
        $deadline = ($this->seconds)() + max(0, $this->waitSeconds);
        $last     = null;
        while (true) {
            $state = $this->writer->pipelineForCommit($project, $sha);
            if ($state instanceof PipelineState) {
                $last = $state;
                if ($this->settled($state)) {
                    $this->logger->info('Pushed commit pipeline settled', ['pipeline_id' => $state->id, 'sha' => $sha, 'status' => $state->status]);

                    return $state;
                }
            }
            if (($this->seconds)() + $this->pollSeconds > $deadline) {
                $this->logger->info('Stopped watching the pushed commit pipeline', ['sha' => $sha, 'status' => $last->status ?? 'none']);

                return $last;
            }
            ($this->sleeper)(max(1, $this->pollSeconds));
        }
    }

    /**
     * Whether a pipeline has settled: nothing more happens to it by itself
     *
     * @param PipelineState $pipeline The pipeline
     *
     * @return bool
     */
    public function settled(PipelineState $pipeline): bool
    {
        return in_array($pipeline->status, self::SETTLED, true);
    }

    /**
     * Whether a pipeline failed or was canceled
     *
     * @param PipelineState $pipeline The pipeline
     *
     * @return bool
     */
    public function failed(PipelineState $pipeline): bool
    {
        return $pipeline->status === 'failed' || $pipeline->status === 'canceled';
    }

    /**
     * Whether a pipeline failed because GitLab could not build it from the CI configuration: errors given, or failed
     * with no job and never started
     *
     * @param PipelineState $pipeline The pipeline
     *
     * @return bool
     */
    public function configError(PipelineState $pipeline): bool
    {
        return $pipeline->status === 'failed' && ($pipeline->yamlErrors !== '' || ($pipeline->jobs === 0 && !$pipeline->started));
    }
}
