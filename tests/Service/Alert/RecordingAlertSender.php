<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Alert;

use Kelpie\Service\Alert\AlertSenderServiceInterface as AlertSenderService;

/**
 * An alerts channel for tests: keeps what it was sent
 */
final class RecordingAlertSender implements AlertSenderService
{
    /**
     * @var list<string>
     */
    private array $sent = [];

    /**
     * Constructor
     *
     * @param int $failFirst How many sends fail before they work
     */
    public function __construct(
        private int $failFirst = 0,
    ) {
    }

    /**
     * @return list<string> What was sent, in order
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * Make the next sends fail
     *
     * @param int $count How many
     *
     * @return void
     */
    public function failNext(int $count): void
    {
        $this->failFirst = $count;
    }

    /**
     * {@inheritDoc}
     */
    public function send(string $message): bool
    {
        if ($this->failFirst > 0) {
            $this->failFirst--;

            return false;
        }

        $this->sent[] = $message;

        return true;
    }
}
