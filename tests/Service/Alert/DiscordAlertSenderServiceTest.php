<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Alert;

use Kelpie\Service\Alert\AlertWebhookSourceServiceInterface as AlertWebhookSourceService;
use Kelpie\Service\Alert\DiscordAlertSenderService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface as Request;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Exception\HttpClientException;
use Ubix\Service\JsonService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Alert\DiscordAlertSenderService
 *
 * What must hold:
 * - The alert is POSTed as JSON to the webhook with mentions switched off
 * - No webhook, an error answer or a transport failure is false and logged, never thrown
 *
 * @coversDefaultClass \Kelpie\Service\Alert\DiscordAlertSenderService
 */
final class DiscordAlertSenderServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    private const string URL = 'https://discord.com/api/webhooks/1/abc';

    /**
     * @var list<Request>
     */
    private array $sent = [];

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(DiscordAlertSenderService::class);
    }

    /**
     * A post goes to the webhook with mentions off
     *
     * @return void
     */
    public function testPosts(): void
    {
        $http = $this->createStub(HttpClient::class);
        $http->method('sendRequest')->willReturnCallback(function (Request $request): Psr7Response {
            $this->sent[] = $request;

            return new Psr7Response(204);
        });

        $this->assertTrue($this->sender($http, self::URL)->send('hello @everyone'));
        $this->assertCount(1, $this->sent);
        $this->assertSame('POST', $this->sent[0]->getMethod());
        $this->assertSame(self::URL, (string) $this->sent[0]->getUri());
        $this->assertSame('{"allowed_mentions":{"parse":[]},"content":"hello @everyone"}', (string) $this->sent[0]->getBody());
    }

    /**
     * No webhook, an error answer, a transport failure: false
     *
     * @return void
     */
    public function testFailuresAreFalse(): void
    {
        $never = $this->createMock(HttpClient::class);
        $never->expects($this->never())->method('sendRequest');
        $this->assertFalse($this->sender($never, null)->send('x'));

        $error = $this->createStub(HttpClient::class);
        $error->method('sendRequest')->willReturn(new Psr7Response(404));
        $this->assertFalse($this->sender($error, self::URL)->send('x'));

        $down = $this->createStub(HttpClient::class);
        $down->method('sendRequest')->willThrowException(new HttpClientException('down'));
        $this->assertFalse($this->sender($down, self::URL)->send('x'));
    }

    /**
     * @param HttpClient $http The HTTP client
     * @param ?string    $url  The webhook, null for none
     *
     * @return DiscordAlertSenderService
     */
    private function sender(HttpClient $http, ?string $url): DiscordAlertSenderService
    {
        $logger  = $this->createStub(Logger::class);
        $webhook = $this->createStub(AlertWebhookSourceService::class);
        $webhook->method('url')->willReturn($url);

        return new DiscordAlertSenderService($logger, $webhook, $http, new Psr17Factory(), new Psr17Factory(), new JsonService($logger));
    }
}
