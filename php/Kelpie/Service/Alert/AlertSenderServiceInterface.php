<?php

declare(strict_types=1);

namespace Kelpie\Service\Alert;

/**
 * Posts one message to the operators' alerts channel
 */
interface AlertSenderServiceInterface
{
    /**
     * Post a message
     *
     * Never throws: a missing or failing channel is logged and gives false.
     *
     * @param string $message The message, Discord Markdown
     *
     * @return bool Whether it was posted
     */
    public function send(string $message): bool;
}
