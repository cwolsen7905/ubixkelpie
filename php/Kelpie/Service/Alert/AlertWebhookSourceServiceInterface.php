<?php

declare(strict_types=1);

namespace Kelpie\Service\Alert;

/**
 * Where the alerts channel's webhook URL comes from
 */
interface AlertWebhookSourceServiceInterface
{
    /**
     * @return ?string The webhook URL, null when there is none or it cannot be read (logged)
     */
    public function url(): ?string;
}
