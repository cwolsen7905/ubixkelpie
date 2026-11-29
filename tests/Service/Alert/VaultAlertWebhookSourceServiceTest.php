<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Alert;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kelpie\Service\Alert\VaultAlertWebhookSourceService;
use Psr\Http\Message\RequestInterface as Request;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\JsonService;
use Ubix\Service\Vault\VaultService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Alert\VaultAlertWebhookSourceService
 *
 * What must hold:
 * - An override is used without uBixVault; a URL that is not a Discord webhook is refused
 * - Otherwise it logs in with the pod's service account, reads secret/ubixcore/discord alerts_webhook_url, revokes the
 *   token, and keeps the URL for the process
 * - A refused read or a missing key is null; the token is still revoked
 *
 * @coversDefaultClass \Kelpie\Service\Alert\VaultAlertWebhookSourceService
 */
final class VaultAlertWebhookSourceServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    private const string URL = 'https://discord.com/api/webhooks/123/abc-DEF_9';

    /**
     * @var list<Request>
     */
    private array $requests = [];

    private string $jwt = '';

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(VaultAlertWebhookSourceService::class);
    }

    /**
     * The override, and a URL that is not Discord's
     *
     * @return void
     */
    public function testOverride(): void
    {
        $this->assertSame(self::URL, $this->source([], self::URL)->url());
        $this->assertSame([], $this->requests);
        $this->assertNull($this->source([], 'https://evil.test/hook')->url());
    }

    /**
     * Read from uBixVault once, token revoked
     *
     * @return void
     */
    public function testReadsVaultOnce(): void
    {
        $source = $this->source([
            new Response(200, [], '{"auth":{"client_token":"t-1"}}'),
            new Response(200, [], '{"data":{"data":{"alerts_webhook_url":"' . self::URL . '","ops_webhook_url":"x"}}}'),
            new Response(204),
        ]);

        $first  = $source->url();
        $second = $source->url();
        $this->assertSame([self::URL, self::URL], [$first, $second]);
        $this->assertCount(3, $this->requests);
        $this->assertSame('/v1/auth/kubernetes/login', $this->requests[0]->getUri()->getPath());
        $this->assertSame('/v1/secret/data/ubixcore/discord', $this->requests[1]->getUri()->getPath());
        $this->assertStringContainsString('revoke-self', $this->requests[2]->getUri()->getPath());
    }

    /**
     * A refused read is null, and the token is revoked
     *
     * @return void
     */
    public function testRefusedReadIsNull(): void
    {
        $source = $this->source([
            new Response(200, [], '{"auth":{"client_token":"t-1"}}'),
            new Response(403, [], '{"errors":["permission denied"]}'),
            new Response(204),
        ]);

        $this->assertNull($source->url());
        $this->assertCount(3, $this->requests);
    }

    /**
     * A secret without the key is null; no service account is null without a request
     *
     * @return void
     */
    public function testMissingKeyOrNoAuth(): void
    {
        $source = $this->source([
            new Response(200, [], '{"auth":{"client_token":"t-1"}}'),
            new Response(200, [], '{"data":{"data":{"ops_webhook_url":"x"}}}'),
            new Response(204),
        ]);
        $this->assertNull($source->url());

        $this->requests = [];
        $logger         = $this->createStub(Logger::class);
        $none           = new VaultAlertWebhookSourceService($logger, new VaultService($logger, new Client(), new JsonService($logger)), '', 'https://vault.test', 'kelpie-dev', '/nonexistent/token');
        $this->assertNull($none->url());
    }

    /**
     * A service-account token on disk
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->jwt = (string) tempnam(sys_get_temp_dir(), 'kelpie-jwt-');
        file_put_contents($this->jwt, 'jwt-not-real');
        $this->requests = [];
    }

    /**
     * Remove it
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->jwt !== '' && is_file($this->jwt)) {
            unlink($this->jwt);
        }
    }

    /**
     * @param array<int, Response> $queue    What uBixVault answers, in order
     * @param string               $override KELPIE_ALERTS_WEBHOOK_URL
     *
     * @return VaultAlertWebhookSourceService
     */
    private function source(array $queue, string $override = ''): VaultAlertWebhookSourceService
    {
        $logger = $this->createStub(Logger::class);
        $stack  = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::mapRequest(function (Request $request): Request {
            $this->requests[] = $request;

            return $request;
        }));

        return new VaultAlertWebhookSourceService($logger, new VaultService($logger, new Client(['handler' => $stack]), new JsonService($logger)), $override, 'https://vault.test', 'kelpie-dev', $this->jwt);
    }
}
