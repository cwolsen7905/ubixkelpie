<?php

declare(strict_types=1);

namespace Kelpie\Enum;

/**
 * A problem that stops Kelpie's work until a person fixes it, and that gets one alert in the operators' channel
 *
 * @see \Kelpie\Tests\Enum\AlertCauseTest PHPUnit test case
 */
enum AlertCause: string
{
    case ProviderCredits     = 'provider_credits';
    case ProviderKey         = 'provider_key';
    case ProviderUnreachable = 'provider_unreachable';

    /**
     * How many failures in a row before the alert is posted
     *
     * A refusal for credits or a rejected key is certain at once; a provider that does not answer may be a blip.
     *
     * @param int $unreachableAfter Consecutive failures before "can't reach" is posted
     *
     * @return int
     */
    public function threshold(int $unreachableAfter): int
    {
        return $this === self::ProviderUnreachable ? max(1, $unreachableAfter) : 1;
    }

    /**
     * @return string The problem, as a headline
     */
    public function problem(): string
    {
        return match ($this) {
            self::ProviderCredits     => 'the model provider refuses for credits or billing (HTTP 402)',
            self::ProviderKey         => 'the model provider rejects Kelpie\'s key, or no key is set',
            self::ProviderUnreachable => 'Kelpie can\'t reach the model provider',
        };
    }

    /**
     * @return string Where a person looks first
     */
    public function lookAt(): string
    {
        return match ($this) {
            self::ProviderCredits     => 'the OpenRouter account\'s credits and billing',
            self::ProviderKey         => '`OPENROUTER_API_KEY` in uBixVault (`kelpie/<tier>/app`) and the key on OpenRouter',
            self::ProviderUnreachable => 'OpenRouter\'s status page, then the worker\'s network',
        };
    }

    /**
     * The causes a working model call ends
     *
     * @return self[]
     */
    public static function provider(): array
    {
        return [self::ProviderCredits, self::ProviderKey, self::ProviderUnreachable];
    }
}
