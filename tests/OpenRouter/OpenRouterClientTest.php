<?php

declare(strict_types=1);

namespace Kelpie\Tests\OpenRouter;

use Kelpie\Enum\AlertCause;
use Kelpie\OpenRouter\OpenRouterClient;
use Kelpie\Service\Alert\AlertService;
use Kelpie\Tests\Repository\Alert\InMemoryAlertStore;
use Kelpie\Tests\Service\Alert\RecordingAlertSender;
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
 * PHPUnit test case for \Kelpie\OpenRouter\OpenRouterClient
 *
 * What must hold:
 * - The request goes to chat/completions with a bearer key, the model and both messages
 * - The assistant's text is returned from a recorded response
 * - Every failure (no key, HTTP error, bad body, no content) is null, never an exception
 * - With alerts: 402 is credits, 401/403 and no key are the key, 5xx/408/transport are unreachable, other errors are
 *   nothing; any answer but 5xx/408 starts a run of unreachable again, and a 200 ends every problem
 *
 * @coversDefaultClass \Kelpie\OpenRouter\OpenRouterClient
 */
final class OpenRouterClientTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * The request the stubbed client saw
     */
    private ?Request $sent = null;

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(OpenRouterClient::class);
    }

    /**
     * The recorded response yields the assistant's text, and the request is shaped right
     *
     * @return void
     */
    public function testCompleteReturnsContentAndSendsExpectedRequest(): void
    {
        $body   = (string) file_get_contents(__DIR__ . '/fixtures/chat_completion_fix.json');
        $result = $this->client(new Psr7Response(200, [], $body))->complete('anthropic/claude-haiku-5.5', 'SYS', 'USR');

        $this->assertSame('{"class": "fix", "reason": "Rename the variable as asked."}', $result);
        $this->assertNotNull($this->sent);
        $this->assertSame('https://openrouter.test/api/v1/chat/completions', (string) $this->sent->getUri());
        $this->assertSame('Bearer test-key-not-real', $this->sent->getHeaderLine('Authorization'));

        $payload = (new JsonService($this->createStub(Logger::class)))->decode((string) $this->sent->getBody());
        $this->assertIsArray($payload['messages']);
        $this->assertSame('anthropic/claude-haiku-5.5', $payload['model']);
        $this->assertSame(['role' => 'system', 'content' => 'SYS'], $payload['messages'][0]);
        $this->assertSame(['role' => 'user', 'content' => 'USR'], $payload['messages'][1]);
    }

    /**
     * `chat()` reports the model, the token counts and the cost, and asks OpenRouter for usage
     *
     * @return void
     */
    public function testChatReportsUsageAndCost(): void
    {
        $body = '{"choices":[{"message":{"content":"{}"}}],"usage":{"prompt_tokens":210,"completion_tokens":18,"cost":0.0042}}';

        $completion = $this->client(new Psr7Response(200, [], $body))->chat('google/gemini-3.8-flash', 'S', 'U');

        $this->assertNotNull($completion);
        $this->assertSame('{}', $completion->text);
        $this->assertSame('google/gemini-3.8-flash', $completion->model);
        $this->assertSame(210, $completion->promptTokens);
        $this->assertSame(18, $completion->completionTokens);
        $this->assertSame(0.0042, $completion->costUsd);
        $this->assertNotNull($this->sent);
        $payload = (new JsonService($this->createStub(Logger::class)))->decode((string) $this->sent->getBody());
        $this->assertSame(['include' => true], $payload['usage']);
    }

    /**
     * A provider that leaves usage out gives zero tokens and no cost
     *
     * @return void
     */
    public function testChatWithoutUsageHasNoCost(): void
    {
        $completion = $this->client(new Psr7Response(200, [], '{"choices":[{"message":{"content":"{}"}}]}'))->chat('m', 'S', 'U');

        $this->assertNotNull($completion);
        $this->assertSame(0, $completion->promptTokens);
        $this->assertNull($completion->costUsd);
    }

    /**
     * No key: null, and nothing is sent
     *
     * @return void
     */
    public function testMissingKeyReturnsNullWithoutSending(): void
    {
        putenv('OPENROUTER_API_KEY');

        $this->assertNull($this->client(new Psr7Response(200))->complete('m', 's', 'u'));
        $this->assertNull($this->sent);
    }

    /**
     * An HTTP error, a malformed body and an empty answer are all null
     *
     * @return void
     */
    public function testFailuresReturnNull(): void
    {
        $this->assertNull($this->client(new Psr7Response(429, [], '{"error":"rate"}'))->complete('m', 's', 'u'));
        $this->assertNull($this->client(new Psr7Response(200, [], '{not json'))->complete('m', 's', 'u'));
        $this->assertNull($this->client(new Psr7Response(200, [], '{"choices":[]}'))->complete('m', 's', 'u'));
    }

    /**
     * An HTTP error logs OpenRouter's reason, so a 404 says whether the id is unknown or the data policy excludes it
     *
     * @return void
     */
    public function testHttpErrorLogsTheReason(): void
    {
        $body       = '{"error":{"message":"No endpoints found matching your data policy","code":404}}';
        $logger     = $this->createMock(Logger::class);
        $httpClient = $this->createStub(HttpClient::class);
        $httpClient->method('sendRequest')->willReturn(new Psr7Response(404, [], $body));
        $logger->expects($this->once())->method('error')->with('OpenRouter: unexpected HTTP status', ['error' => $body, 'model' => 'm', 'status' => 404]);

        $client = new OpenRouterClient($logger, $httpClient, new Psr17Factory(), new Psr17Factory(), new JsonService($this->createStub(Logger::class)));

        $this->assertNull($client->complete('m', 's', 'u'));
    }

    /**
     * A transport exception is null, not thrown
     *
     * @return void
     */
    public function testTransportExceptionReturnsNull(): void
    {
        $httpClient = $this->createStub(HttpClient::class);
        $httpClient->method('sendRequest')->willThrowException(new HttpClientException('down'));

        $client = new OpenRouterClient($this->createStub(Logger::class), $httpClient, new Psr17Factory(), new Psr17Factory(), new JsonService($this->createStub(Logger::class)));

        $this->assertNull($client->complete('m', 's', 'u'));
    }

    /**
     * How each answer is reported to the alerts
     *
     * @return void
     */
    public function testAnswersAreReportedToAlerts(): void
    {
        $store  = new InMemoryAlertStore();
        $alerts = new AlertService($this->createStub(Logger::class), $store, $store, new RecordingAlertSender(), true, 'dev', 3);
        $call   = function (Psr7Response|HttpClientException $answer) use ($alerts): void {
            $httpClient = $this->createStub(HttpClient::class);
            if ($answer instanceof HttpClientException) {
                $httpClient->method('sendRequest')->willThrowException($answer);
            } else {
                $httpClient->method('sendRequest')->willReturn($answer);
            }
            (new OpenRouterClient($this->createStub(Logger::class), $httpClient, new Psr17Factory(), new Psr17Factory(), new JsonService($this->createStub(Logger::class)), $alerts))->chat('m', 's', 'u');
        };
        $causes = static function (InMemoryAlertStore $store): array {
            $found = [];
            foreach ($store->open(AlertCause::provider()) as $state) {
                $found[$state->cause->value] = $state->failures;
            }

            return $found;
        };

        $call(new Psr7Response(402, [], '{"error":"credits"}'));
        $call(new Psr7Response(401));
        $call(new Psr7Response(429));
        $call(new Psr7Response(404));
        $call(new Psr7Response(503));
        $call(new HttpClientException('timeout'));
        $call(new Psr7Response(408));
        $this->assertSame(['provider_credits' => 1, 'provider_key' => 1, 'provider_unreachable' => 3], $causes($store));

        $call(new Psr7Response(200, [], '{"choices":[{"message":{"content":"{}"}}]}'));
        $this->assertSame([], $causes($store));

        $call(new Psr7Response(503));
        $call(new Psr7Response(503));
        $call(new Psr7Response(429));
        $call(new Psr7Response(503));
        $this->assertSame(['provider_unreachable' => 1], $causes($store));

        putenv('OPENROUTER_API_KEY');
        $call(new Psr7Response(200));
        $this->assertSame(['provider_key' => 1, 'provider_unreachable' => 1], $causes($store));
    }

    /**
     * The balance is the lower of the account's credits less usage and the key's remaining limit; each figure that cannot
     * be read is left out
     *
     * @return void
     */
    public function testBalance(): void
    {
        $credits = new Psr7Response(200, [], '{"data":{"total_credits":175,"total_usage":77.5}}');
        $limited = new Psr7Response(200, [], '{"data":{"limit":100,"limit_remaining":50.25}}');
        $open    = new Psr7Response(200, [], '{"data":{"limit":null,"limit_remaining":null}}');

        $this->assertSame(50.25, $this->routed($credits, $limited)->balance());
        $this->assertSame(97.5, $this->routed($credits, $open)->balance());
        $this->assertSame(50.25, $this->routed(new Psr7Response(403), $limited)->balance());
        $this->assertNull($this->routed(new Psr7Response(500), new Psr7Response(500))->balance());
        $sent = $this->sent;
        $this->assertInstanceOf(Request::class, $sent);
        $this->assertSame('GET', $sent->getMethod());
        $this->assertSame('Bearer test-key-not-real', $sent->getHeaderLine('Authorization'));

        putenv('OPENROUTER_API_KEY');
        $this->assertNull($this->routed($credits, $limited)->balance());
    }

    /**
     * Each failed call says why, and a call that works clears it
     *
     * @return void
     */
    public function testLastFailure(): void
    {
        $client = $this->client(new Psr7Response(402, [], '{"error":"credits"}'));
        $this->assertSame('', $client->lastFailure());
        $client->chat('m', 's', 'u');
        $this->assertSame('OpenRouter refused for credits (HTTP 402)', $client->lastFailure());

        $client = $this->client(new Psr7Response(401));
        $client->chat('m', 's', 'u');
        $this->assertSame('OpenRouter rejected Kelpie\'s key (HTTP 401)', $client->lastFailure());

        $client = $this->client(new Psr7Response(503));
        $client->chat('m', 's', 'u');
        $this->assertSame('OpenRouter did not answer (HTTP 503)', $client->lastFailure());

        $client = $this->client(new Psr7Response(429));
        $client->chat('m', 's', 'u');
        $this->assertSame('OpenRouter answered HTTP 429', $client->lastFailure());

        $client = $this->client(new Psr7Response(200, [], '{"choices":[{"message":{"content":""}}]}'));
        $client->chat('m', 's', 'u');
        $this->assertSame('the model\'s answer was empty', $client->lastFailure());

        $client = $this->client(new Psr7Response(200, [], '{"choices":[{"message":{"content":"{}"}}]}'));
        $client->chat('m', 's', 'u');
        $this->assertSame('', $client->lastFailure());

        putenv('OPENROUTER_API_KEY');
        $client->chat('m', 's', 'u');
        $this->assertSame('Kelpie has no OpenRouter key', $client->lastFailure());
    }

    /**
     * Set a dummy key and a local URL
     *
     * @return void
     */
    protected function setUp(): void
    {
        putenv('OPENROUTER_API_KEY=test-key-not-real');
        putenv('OPENROUTER_API_URL=https://openrouter.test/api/v1/');
        $this->sent = null;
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
     * Build a client that answers every request with the given response
     *
     * @param Psr7Response $response The canned response
     *
     * @return OpenRouterClient
     */
    private function client(Psr7Response $response): OpenRouterClient
    {
        $logger     = $this->createStub(Logger::class);
        $httpClient = $this->createStub(HttpClient::class);
        $httpClient->method('sendRequest')->willReturnCallback(function (Request $request) use ($response): Psr7Response {
            $this->sent = $request;

            return $response;
        });

        return new OpenRouterClient($logger, $httpClient, new Psr17Factory(), new Psr17Factory(), new JsonService($logger));
    }

    /**
     * Build a client that answers `/credits` and `/key` with the given responses
     *
     * @param Psr7Response $credits The `/credits` answer
     * @param Psr7Response $key     The `/key` answer
     *
     * @return OpenRouterClient
     */
    private function routed(Psr7Response $credits, Psr7Response $key): OpenRouterClient
    {
        $logger     = $this->createStub(Logger::class);
        $httpClient = $this->createStub(HttpClient::class);
        $httpClient->method('sendRequest')->willReturnCallback(function (Request $request) use ($credits, $key): Psr7Response {
            $this->sent = $request;

            return str_ends_with($request->getUri()->getPath(), '/credits') ? $credits : $key;
        });

        return new OpenRouterClient($logger, $httpClient, new Psr17Factory(), new Psr17Factory(), new JsonService($logger));
    }
}
