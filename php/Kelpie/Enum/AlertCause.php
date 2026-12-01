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
    case ProviderLowBalance  = 'provider_low_balance';

    /**
     * How many failures in a row before the alert is posted
     *
     * A refusal for credits, a rejected key or a low balance is certain at once; a provider that does not answer may be a
     * blip.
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
            self::ProviderLowBalance  => 'the model provider\'s balance is low',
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
            self::ProviderLowBalance  => 'the OpenRouter account\'s credits (openrouter.ai/settings/credits), and the key\'s own limit',
        };
    }

    /**
     * @return string What has stopped, or will stop
     */
    public function impact(): string
    {
        return match ($this) {
            self::ProviderLowBalance => 'Nothing has stopped yet. When the balance runs out, triage, fix proposals and issue fixes stop, and AI reviews that use the same key go **UNREVIEWED**.',
            default                  => 'Stopped: triage, fix proposals and issue fixes. AI reviews that use the same key fail too, so MRs are going **UNREVIEWED**.',
        };
    }

    /**
     * @return string What the recovery post says is true again
     */
    public function recovered(): string
    {
        return $this === self::ProviderLowBalance ? 'the model provider\'s balance is back above the warning line' : 'model calls work again';
    }

    /**
     * The causes a working model call ends (a low balance is ended only by a balance check)
     *
     * @return self[]
     */
    public static function provider(): array
    {
        return [self::ProviderCredits, self::ProviderKey, self::ProviderUnreachable];
    }
}
