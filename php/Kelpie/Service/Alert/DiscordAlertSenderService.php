<?php

declare(strict_types=1);

namespace Kelpie\Service\Alert;

use Kelpie\Service\Alert\AlertSenderServiceInterface as AlertSenderService;
use Kelpie\Service\Alert\AlertWebhookSourceServiceInterface as AlertWebhookSourceService;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestFactoryInterface as RequestFactory;
use Psr\Http\Message\StreamFactoryInterface as StreamFactory;
use Psr\Log\LoggerInterface as Logger;
use Throwable;
use Ubix\Service\JsonService;

/**
 * Posts an alert to the operators' Discord channel through its webhook
 *
 * Mentions are switched off, so an alert never pings anyone by accident. Never throws.
 *
 * @see \Kelpie\Tests\Service\Alert\DiscordAlertSenderServiceTest PHPUnit test case
 */
final class DiscordAlertSenderService implements AlertSenderService
{
    private const int MAX_CONTENT = 1900;

    /**
     * Constructor
     *
     * @param Logger                    $logger         Logger
     * @param AlertWebhookSourceService $webhook        Where the webhook URL comes from
     * @param HttpClient                $httpClient     The HTTP client
     * @param RequestFactory            $requestFactory PSR-17 request factory
     * @param StreamFactory             $streamFactory  PSR-17 stream factory
     * @param JsonService               $jsonService    JSON service
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly AlertWebhookSourceService $webhook,
        private readonly HttpClient $httpClient,
        private readonly RequestFactory $requestFactory,
        private readonly StreamFactory $streamFactory,
        private readonly JsonService $jsonService,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function send(string $message): bool
    {
        $url = $this->webhook->url();
        if ($url === null) {
            $this->logger->warning('Alert not sent: no alerts webhook', ['alert' => mb_substr($message, 0, 200)]);

            return false;
        }

        try {
            $body     = $this->jsonService->encode(['allowed_mentions' => ['parse' => []], 'content' => mb_substr($message, 0, self::MAX_CONTENT)]);
            $request  = $this->requestFactory->createRequest('POST', $url)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream($body));
            $response = $this->httpClient->sendRequest($request);
            $status   = $response->getStatusCode();
        } catch (Throwable $e) {
            $this->logger->warning('Alert not sent: the webhook request failed', ['error' => $e->getMessage()]);

            return false;
        }

        if ($status < 200 || $status >= 300) {
            $this->logger->warning('Alert not sent: the webhook answered HTTP ' . $status);

            return false;
        }

        $this->logger->info('Alert posted', ['alert' => mb_substr($message, 0, 200)]);

        return true;
    }
}
