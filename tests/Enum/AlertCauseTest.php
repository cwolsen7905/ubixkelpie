<?php

declare(strict_types=1);

namespace Kelpie\Tests\Enum;

use Kelpie\Enum\AlertCause;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Enum\AlertCause
 *
 * What must hold:
 * - Credits and a rejected key alert on the first failure; "can't reach" waits for the configured run, never fewer than 1
 * - Every cause has a headline and a place to look
 *
 * @coversDefaultClass \Kelpie\Enum\AlertCause
 */
final class AlertCauseTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * Test that the enum is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(AlertCause::class);
    }

    /**
     * Thresholds
     *
     * @return void
     */
    public function testThreshold(): void
    {
        $this->assertSame(1, AlertCause::ProviderCredits->threshold(3));
        $this->assertSame(1, AlertCause::ProviderKey->threshold(3));
        $this->assertSame(3, AlertCause::ProviderUnreachable->threshold(3));
        $this->assertSame(1, AlertCause::ProviderUnreachable->threshold(0));
        $this->assertSame(1, AlertCause::ProviderLowBalance->threshold(3));
    }

    /**
     * Headlines, places to look, impact and recovery text, and the provider causes (a low balance is not one)
     *
     * @return void
     */
    public function testText(): void
    {
        $this->assertSame([AlertCause::ProviderCredits, AlertCause::ProviderKey, AlertCause::ProviderUnreachable], AlertCause::provider());
        foreach (AlertCause::cases() as $cause) {
            $this->assertNotSame('', $cause->problem());
            $this->assertNotSame('', $cause->lookAt());
            $this->assertNotSame('', $cause->impact());
            $this->assertNotSame('', $cause->recovered());
        }
        $this->assertStringContainsString('402', AlertCause::ProviderCredits->problem());
        $this->assertStringContainsString('Nothing has stopped yet', AlertCause::ProviderLowBalance->impact());
        $this->assertStringContainsString('Stopped:', AlertCause::ProviderCredits->impact());
        $this->assertSame('model calls work again', AlertCause::ProviderKey->recovered());
    }
}
