<?php

declare(strict_types=1);

namespace Kelpie\Service\Alert;

use Kelpie\DataTransferObject\AlertState;
use Kelpie\Enum\AlertCause;
use Kelpie\Repository\Alert\AlertReaderInterface as AlertReader;
use Kelpie\Repository\Alert\AlertWriterInterface as AlertWriter;
use Kelpie\Service\Alert\AlertSenderServiceInterface as AlertSenderService;
use Psr\Log\LoggerInterface as Logger;
use Throwable;

/**
 * Tells the operators' alerts channel when Kelpie cannot work for a reason a person must fix, once per problem
 *
 * A failure opens the problem (or counts one more); when the failures reach the cause's threshold the alert is posted,
 * once, whichever process gets there first. The first model call that works closes every provider problem, and posts
 * "recovered" for the ones that were posted. A post that fails gives its claim back, so the next failure (or, for a recovery, the next working call) tries again. Off unless `$enabled` (`KELPIE_ALERTS_ENABLED`), so a process with no
 * database (the CI review job) never touches the table. Never throws: alerting must not stop the work it reports on.
 *
 * @see \Kelpie\Tests\Service\Alert\AlertServiceTest PHPUnit test case
 */
final class AlertService
{
    public const int DEFAULT_UNREACHABLE_AFTER = 3;

    private const int MAX_DETAIL = 200;

    /**
     * Constructor
     *
     * @param Logger             $logger           Logger
     * @param AlertReader        $reader           The open problems
     * @param AlertWriter        $writer           Opens, posts and closes problems
     * @param AlertSenderService $sender           The alerts channel
     * @param bool               $enabled          Whether alerts are on, `KELPIE_ALERTS_ENABLED`
     * @param string             $tier             Which Kelpie this is (`dev`, `prod`), named in every alert
     * @param int                $unreachableAfter Failed calls in a row before "can't reach", `KELPIE_ALERTS_UNREACHABLE_AFTER`
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly AlertReader $reader,
        private readonly AlertWriter $writer,
        private readonly AlertSenderService $sender,
        private readonly bool $enabled = false,
        private readonly string $tier = '',
        private readonly int $unreachableAfter = self::DEFAULT_UNREACHABLE_AFTER,
    ) {
    }

    /**
     * A model call failed for a reason a person must fix
     *
     * @param AlertCause $cause  The problem
     * @param string     $detail What the failure said (no prompt text)
     *
     * @return void
     */
    public function failure(AlertCause $cause, string $detail): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            $claim = $this->claim();
            $this->writer->recordFailure($cause, $detail);
            $this->writer->claimPost($cause, $cause->threshold($this->unreachableAfter), $claim);
            $state = $this->reader->get($cause);
            if ($state === null || $state->postedBy !== $claim || $state->posted) {
                return;
            }

            if ($this->sender->send($this->problemMessage($state))) {
                $this->writer->markPosted($cause, $claim);
            } else {
                // Not seen by anyone: give the claim back so the next failure posts it (and no "recovered" follows)
                $this->writer->releasePost($cause, $claim);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Alert not recorded', ['cause' => $cause->value, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A model call worked: every open provider problem is over
     *
     * One indexed read of a table that is almost always empty, next to a model call that takes seconds.
     *
     * @return void
     */
    public function providerWorks(): void
    {
        $this->close(AlertCause::provider());
    }

    /**
     * The provider answered (with an error that is not "unreachable"): it can be reached, so "can't reach" is over and its
     * count starts again
     *
     * @return void
     */
    public function providerAnswered(): void
    {
        $this->close([AlertCause::ProviderUnreachable]);
    }

    /**
     * Close the open problems among these causes, posting "recovered" for the ones that were posted
     *
     * @param AlertCause[] $causes The causes
     *
     * @return void
     */
    private function close(array $causes): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            foreach ($this->reader->open(array_values($causes)) as $open) {
                $claim = $this->claim();
                $this->writer->claimResolve($open, $claim);
                $state = $this->reader->get($open->cause);
                if ($state === null || $state->resolvedBy !== $claim) {
                    continue;
                }

                if ($state->posted && !$this->sender->send($this->recoveredMessage($state))) {
                    // The alert was seen but its recovery was not: keep the row so the next working call posts it
                    $this->writer->releaseResolve($state->cause, $claim);
                    continue;
                }
                $this->writer->delete($state->cause, $claim);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Alert recovery not recorded', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param AlertState $state The problem
     *
     * @return string
     */
    private function problemMessage(AlertState $state): string
    {
        $count = $state->cause === AlertCause::ProviderUnreachable ? ' (' . $state->failures . ' calls in a row: timeout, connection error, HTTP 408 or 5xx)' : '';
        $lines = [
            '🔴 **' . $this->name() . ': ' . $state->cause->problem() . '**' . $count . ', since ' . $state->firstFailureAt . ' UTC.',
            'Stopped: triage, fix proposals and issue fixes. AI reviews that use the same key fail too, so MRs are going **UNREVIEWED**.',
            'Look at: ' . $state->cause->lookAt() . '; the worker log (`kubectl -n kelpie-' . ($this->tier === '' ? '<tier>' : $this->tier) . ' logs deploy/kelpie-worker`).',
        ];
        if ($state->detail !== '') {
            $lines[] = 'Last error: `' . str_replace('`', "'", mb_substr($state->detail, 0, self::MAX_DETAIL)) . '`';
        }
        $lines[] = 'One post per problem: Kelpie posts again when a call works.';

        return implode("\n", $lines);
    }

    /**
     * @param AlertState $state The problem that is over
     *
     * @return string
     */
    private function recoveredMessage(AlertState $state): string
    {
        return '🟢 **' . $this->name() . ': model calls work again.** Over: ' . $state->cause->problem() . ', since ' . $state->firstFailureAt . ' UTC.';
    }

    /**
     * @return string A random token naming this caller's claim
     */
    private function claim(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @return string
     */
    private function name(): string
    {
        return $this->tier === '' ? 'Kelpie' : 'Kelpie ' . $this->tier;
    }
}
