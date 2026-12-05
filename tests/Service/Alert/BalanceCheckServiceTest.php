<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Alert;

use Kelpie\OpenRouter\OpenRouterClient;
use Kelpie\Service\Alert\AlertService;
use Kelpie\Service\Alert\BalanceCheckService;
use Kelpie\Tests\Repository\Alert\InMemoryAlertStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\JsonService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Alert\BalanceCheckService
 *
 * What must hold:
 * - A balance below the line posts one low-balance alert; at or above the line it posts the recovery
 * - Alerts off, or a line of 0, reads nothing
 * - A balance that cannot be read posts nothing
 *
 * @coversDefaultClass \Kelpie\Service\Alert\BalanceCheckService
 */
final class BalanceCheckServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(BalanceCheckService::class);
    }

    /**
     * Below the line posts once; back above posts the recovery
     *
     * @return void
     */
    public function testBelowTheLinePostsAndAboveRecovers(): void
    {
        $sender = new RecordingAlertSender();
        $alerts = $this->alerts($sender, true);

        $this->check($alerts, '{"data":{"total_credits":75,"total_usage":74.87}}', 10.0);
        $this->check($alerts, '{"data":{"total_credits":75,"total_usage":74.9}}', 10.0);
        $this->assertCount(1, $sender->sent());
        $this->assertStringContainsString('USD 0.13 left', $sender->sent()[0]);

        $this->check($alerts, '{"data":{"total_credits":175,"total_usage":77}}', 10.0);
        $this->assertCount(2, $sender->sent());
        $this->assertStringContainsString('back above the warning line', $sender->sent()[1]);
    }

    /**
     * Off, or a line of 0, never reads the balance
     *
     * @return void
     */
    public function testOffReadsNothing(): void
    {
        foreach ([[false, 10.0], [true, 0.0]] as [$enabled, $line]) {
            $sender = new RecordingAlertSender();
            $http   = $this->createMock(HttpClient::class);
            $http->expects($this->never())->method('sendRequest');
            $logger = $this->createStub(Logger::class);
            $client = new OpenRouterClient($logger, $http, new Psr17Factory(), new Psr17Factory(), new JsonService($logger));

            (new BalanceCheckService($logger, $client, $this->alerts($sender, $enabled), $line))->check();

            $this->assertSame([], $sender->sent());
        }
    }

    /**
     * A balance that cannot be read posts nothing
     *
     * @return void
     */
    public function testUnreadableBalancePostsNothing(): void
    {
        $sender = new RecordingAlertSender();
        $http   = $this->createStub(HttpClient::class);
        $http->method('sendRequest')->willReturn(new Psr7Response(500));
        $logger = $this->createStub(Logger::class);
        $client = new OpenRouterClient($logger, $http, new Psr17Factory(), new Psr17Factory(), new JsonService($logger));

        (new BalanceCheckService($logger, $client, $this->alerts($sender, true)))->check();

        $this->assertSame([], $sender->sent());
    }

    /**
     * Set a dummy key and a local URL
     *
     * @return void
     */
    protected function setUp(): void
    {
        putenv('OPENROUTER_API_KEY=test-key-not-real');
        putenv('OPENROUTER_API_URL=https://openrouter.test/api/v1');
    }

    /**
     * Clean the environment
     *
     * @return void
     */
    protected function tearDown(): void
    {
        putenv('OPENROUTER_API_KEY');
        putenv('OPENROUTER_API_URL');
    }

    /**
     * Run one check against a client whose `/credits` answers with the body and whose key has no limit
     *
     * @param AlertService $alerts  The alerts
     * @param string       $credits The `/credits` body
     * @param float        $line    The warning line
     *
     * @return void
     */
    private function check(AlertService $alerts, string $credits, float $line): void
    {
        $http = $this->createStub(HttpClient::class);
        $http->method('sendRequest')->willReturnOnConsecutiveCalls(
            new Psr7Response(200, [], $credits),
            new Psr7Response(200, [], '{"data":{"limit":null,"limit_remaining":null}}'),
        );
        $logger = $this->createStub(Logger::class);
        $client = new OpenRouterClient($logger, $http, new Psr17Factory(), new Psr17Factory(), new JsonService($logger));

        (new BalanceCheckService($logger, $client, $alerts, $line))->check();
    }

    /**
     * @param RecordingAlertSender $sender  The channel
     * @param bool                 $enabled Whether alerts are on
     *
     * @return AlertService
     */
    private function alerts(RecordingAlertSender $sender, bool $enabled): AlertService
    {
        $store = new InMemoryAlertStore();

        return new AlertService($this->createStub(Logger::class), $store, $store, $sender, $enabled, 'prod', 3);
    }
}
