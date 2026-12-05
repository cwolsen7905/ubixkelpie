<?php

declare(strict_types=1);

namespace Kelpie\OpenRouter;

use Kelpie\DataTransferObject\Completion;
use Kelpie\Enum\AlertCause;
use Kelpie\Service\Alert\AlertService;
use Psr\Http\Client\ClientExceptionInterface as ClientException;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestFactoryInterface as RequestFactory;
use Psr\Http\Message\StreamFactoryInterface as StreamFactory;
use Psr\Log\LoggerInterface as Logger;
use Throwable;
use Ubix\Service\JsonService;

/**
 * One chat-completion call to OpenRouter
 *
 * Generic on purpose (system + user message in, the model's text out); the triage nouns live in
 * Kelpie\Service\Triage. uBixCore has no LLM client yet (it ships a Gemini reviewer only), so this is the
 * piece to move upstream when a second consumer appears.
 *
 * Settings are read from the environment per call, where the uBixVault bootstrap puts them:
 * `OPENROUTER_API_KEY` (required), `OPENROUTER_API_URL` (optional).
 *
 * With `$alerts`, every call reports how the provider answered: a refusal for credits (402), a rejected or missing key
 * (401, 403) and a provider that does not answer (5xx, 408, a transport error) are problems for the operators' alerts
 * channel; any 200 means the provider works again. Other answers (an unknown model, a rate limit) are not problems,
 * but they show the provider can be reached, so a run of "can't reach" starts again.
 *
 * @see \Kelpie\Tests\OpenRouter\OpenRouterClientTest PHPUnit test case
 */
final class OpenRouterClient
{
    private const string DEFAULT_API_URL = 'https://openrouter.ai/api/v1';

    private const int MAX_ERROR_BODY = 300;

    /**
     * Why the last `chat()` failed, in a few words for a thread reply; empty after a call that worked
     */
    private string $lastFailure = '';

    /**
     * Constructor
     *
     * @param Logger         $logger         Logger
     * @param HttpClient     $httpClient     The HTTP client
     * @param RequestFactory $requestFactory PSR-17 request factory
     * @param StreamFactory  $streamFactory  PSR-17 stream factory
     * @param JsonService    $jsonService    JSON service
     * @param ?AlertService  $alerts         The operators' alerts; null reports nothing
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly HttpClient $httpClient,
        private readonly RequestFactory $requestFactory,
        private readonly StreamFactory $streamFactory,
        private readonly JsonService $jsonService,
        private readonly ?AlertService $alerts = null,
    ) {
    }

    /**
     * Ask a model for a JSON-object answer
     *
     * Never throws: a missing key, a transport error, a non-200 or an unreadable body is logged
     * (never with the key) and yields null, so a caller can fall back to `needs_human`.
     *
     * @param string $model     Model id (e.g. `anthropic/claude-haiku-5.5`)
     * @param string $system    System message
     * @param string $user      User message
     * @param int    $maxTokens Upper bound on the answer's tokens
     *
     * @return ?string The model's text, or null on any failure
     */
    public function complete(string $model, string $system, string $user, int $maxTokens = 400): ?string
    {
        return $this->chat($model, $system, $user, $maxTokens)?->text;
    }

    /**
     * Ask a model for a JSON-object answer and report what it cost
     *
     * Same failure rules as `complete()`. The token counts and the cost are what OpenRouter's usage block
     * says; a provider that leaves them out gives 0 tokens and a null cost.
     *
     * @param string $model     Model id (e.g. `anthropic/claude-haiku-5.5`)
     * @param string $system    System message
     * @param string $user      User message
     * @param int    $maxTokens Upper bound on the answer's tokens
     *
     * @return ?Completion The answer, or null on any failure
     */
    public function chat(string $model, string $system, string $user, int $maxTokens = 400): ?Completion
    {
        $this->lastFailure = '';
        $apiKey            = (string) getenv('OPENROUTER_API_KEY');
        if ($apiKey === '') {
            $this->lastFailure = 'Kelpie has no OpenRouter key';
            $this->logger->error('OpenRouter: OPENROUTER_API_KEY is not set');
            $this->alerts?->failure(AlertCause::ProviderKey, 'OPENROUTER_API_KEY is not set');

            return null;
        }

        $apiUrl = rtrim((string) getenv('OPENROUTER_API_URL') ?: self::DEFAULT_API_URL, '/');

        try {
            $payload = $this->jsonService->encode([
                'max_tokens'      => $maxTokens,
                'messages'        => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                'model'           => $model,
                'response_format' => ['type' => 'json_object'],
                'temperature'     => 0,
                'usage'           => ['include' => true],
            ]);

            $request  = $this->requestFactory->createRequest('POST', $apiUrl . '/chat/completions')
                ->withHeader('Authorization', 'Bearer ' . $apiKey)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream($payload));
            $response = $this->httpClient->sendRequest($request);

            $status = $response->getStatusCode();
            if ($status !== 200) {
                // OpenRouter's error body says why (an unknown id, "no endpoints matching your data policy"); it carries no prompt text
                $error = mb_substr(trim((string) $response->getBody()), 0, self::MAX_ERROR_BODY);
                $this->logger->error('OpenRouter: unexpected HTTP status', [
                    'error'  => $error,
                    'model'  => $model,
                    'status' => $status,
                ]);
                $this->report($status, $error);
                $this->lastFailure = $this->describe($status);

                return null;
            }

            $this->alerts?->providerWorks();
            $decoded = $this->jsonService->decode((string) $response->getBody());
        } catch (ClientException $e) {
            $this->lastFailure = 'Kelpie could not reach OpenRouter';
            $this->logger->error('OpenRouter: request failed', ['model' => $model, 'error' => $e->getMessage()]);
            $this->alerts?->failure(AlertCause::ProviderUnreachable, $e->getMessage());

            return null;
        } catch (Throwable $e) {
            $this->lastFailure = 'the OpenRouter call failed';
            $this->logger->error('OpenRouter: request failed', ['model' => $model, 'error' => $e->getMessage()]);

            return null;
        }

        $choices = $decoded['choices'] ?? null;
        $first   = is_array($choices) ? ($choices[0] ?? null) : null;
        $message = is_array($first) ? ($first['message'] ?? null) : null;
        $content = is_array($message) ? ($message['content'] ?? null) : null;

        if (!is_string($content) || trim($content) === '') {
            $this->lastFailure = 'the model\'s answer was empty';
            $this->logger->error('OpenRouter: response had no message content', ['model' => $model]);

            return null;
        }

        $usage = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [];
        $cost  = $usage['cost'] ?? null;

        return new Completion(
            $content,
            $model,
            is_int($usage['prompt_tokens'] ?? null) ? $usage['prompt_tokens'] : 0,
            is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : 0,
            is_int($cost) || is_float($cost) ? (float) $cost : null,
        );
    }

    /**
     * Why the last `chat()` (or `complete()`) failed, in a few words for a thread reply
     *
     * @return string Empty after a call that worked, or before any call
     */
    public function lastFailure(): string
    {
        return $this->lastFailure;
    }

    /**
     * USD left to spend: the account's credits less its usage, or the key's own remaining limit when that is lower
     *
     * Never throws. Each figure is read on its own (`/credits`, `/key`); one that cannot be read is left out.
     *
     * @return ?float USD left, or null when neither figure could be read
     */
    public function balance(): ?float
    {
        $apiKey = (string) getenv('OPENROUTER_API_KEY');
        if ($apiKey === '') {
            return null;
        }

        $apiUrl  = rtrim((string) getenv('OPENROUTER_API_URL') ?: self::DEFAULT_API_URL, '/');
        $figures = [];

        $credits = $this->data($apiUrl . '/credits', $apiKey);
        if ($credits !== null && is_numeric($credits['total_credits'] ?? null) && is_numeric($credits['total_usage'] ?? null)) {
            $figures[] = (float) $credits['total_credits'] - (float) $credits['total_usage'];
        }

        $key = $this->data($apiUrl . '/key', $apiKey);
        if ($key !== null && is_numeric($key['limit_remaining'] ?? null)) {
            $figures[] = (float) $key['limit_remaining'];
        }

        return $figures === [] ? null : min($figures);
    }

    /**
     * GET an OpenRouter endpoint and return its `data` object
     *
     * @param string $url    The endpoint
     * @param string $apiKey The key
     *
     * @return ?mixed[] The data, or null on any failure (logged, never with the key)
     */
    private function data(string $url, string $apiKey): ?array
    {
        try {
            $request  = $this->requestFactory->createRequest('GET', $url)->withHeader('Authorization', 'Bearer ' . $apiKey);
            $response = $this->httpClient->sendRequest($request);
            if ($response->getStatusCode() !== 200) {
                $this->logger->warning('OpenRouter: balance read failed', ['status' => $response->getStatusCode(), 'url' => $url]);

                return null;
            }
            $decoded = $this->jsonService->decode((string) $response->getBody());
        } catch (Throwable $e) {
            $this->logger->warning('OpenRouter: balance read failed', ['error' => $e->getMessage(), 'url' => $url]);

            return null;
        }

        $data = $decoded['data'] ?? null;

        return is_array($data) ? $data : null;
    }

    /**
     * @param int $status The HTTP status of a failed call
     *
     * @return string Why it failed, for a thread reply
     */
    private function describe(int $status): string
    {
        return match (true) {
            $status === 402                     => 'OpenRouter refused for credits (HTTP 402)',
            in_array($status, [401, 403], true) => 'OpenRouter rejected Kelpie\'s key (HTTP ' . $status . ')',
            $status >= 500 || $status === 408   => 'OpenRouter did not answer (HTTP ' . $status . ')',
            default                             => 'OpenRouter answered HTTP ' . $status,
        };
    }

    /**
     * Tell the alerts what a failed answer means
     *
     * @param int    $status The HTTP status
     * @param string $error  The error body, trimmed
     *
     * @return void
     */
    private function report(int $status, string $error): void
    {
        $cause = match (true) {
            $status === 402                    => AlertCause::ProviderCredits,
            in_array($status, [401, 403], true) => AlertCause::ProviderKey,
            $status >= 500 || $status === 408  => AlertCause::ProviderUnreachable,
            default                            => null,
        };
        if ($cause !== AlertCause::ProviderUnreachable) {
            // Any answer that is not a 5xx or 408 shows the provider can be reached: a run of "can't reach" starts again
            $this->alerts?->providerAnswered();
        }
        if ($cause !== null) {
            $this->alerts?->failure($cause, 'HTTP ' . $status . ($error === '' ? '' : ': ' . $error));
        }
    }
}
