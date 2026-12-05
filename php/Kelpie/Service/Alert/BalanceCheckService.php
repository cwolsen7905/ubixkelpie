<?php

declare(strict_types=1);

namespace Kelpie\Service\Alert;

use Kelpie\OpenRouter\OpenRouterClient;
use Psr\Log\LoggerInterface as Logger;

/**
 * Warns the operators' alerts channel before the model provider's balance runs out
 *
 * The worker runs this when it starts. It exits after a bounded run (an hour by default) and is restarted, so the
 * balance is read about once an hour; the reads are free. A balance below the line opens one alert, posted once while it
 * lasts; a balance back at or above the line posts that it recovered. Does nothing when alerts are off or the line is
 * 0, and never throws.
 *
 * @see \Kelpie\Tests\Service\Alert\BalanceCheckServiceTest PHPUnit test case
 */
final class BalanceCheckService
{
    public const float DEFAULT_WARN_BELOW_USD = 10.0;

    /**
     * Constructor
     *
     * @param Logger           $logger    Logger
     * @param OpenRouterClient $client    Reads the balance
     * @param AlertService     $alerts    The operators' alerts
     * @param float            $warnBelow The warning line in USD, `KELPIE_ALERTS_LOW_BALANCE_USD`; 0 turns the check off
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly OpenRouterClient $client,
        private readonly AlertService $alerts,
        private readonly float $warnBelow = self::DEFAULT_WARN_BELOW_USD,
    ) {
    }

    /**
     * Read the balance and tell the alerts
     *
     * @return void
     */
    public function check(): void
    {
        if (!$this->alerts->isEnabled() || $this->warnBelow <= 0) {
            return;
        }

        $remaining = $this->client->balance();
        if ($remaining === null) {
            $this->logger->info('Balance check: the balance could not be read');

            return;
        }

        $this->logger->info('Balance check', ['remaining_usd' => round($remaining, 2), 'warn_below_usd' => $this->warnBelow]);
        $this->alerts->balance($remaining, $this->warnBelow);
    }
}
