<?php

declare(strict_types=1);

namespace Kelpie\GitLab;

use Psr\Http\Client\ClientExceptionInterface as ClientException;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestFactoryInterface as RequestFactory;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Exception\DtoException;
use Ubix\Service\JsonService;

/**
 * Searches a repository's files at a commit through GitLab's project search (`scope=blobs`), with the bot token
 *
 * Each hit is a few lines of one file and the number of its first line. GitLab rate-limits search per user, so once a
 * search is refused (429) this reader stops asking until it is built again.
 *
 * @see \Kelpie\Tests\GitLab\CodeSearchTest PHPUnit test case
 */
final class CodeSearch
{
    /**
     * Hits asked for per search
     */
    public const int PER_PAGE = 20;

    private bool $limited = false;

    /**
     * Constructor
     *
     * @param Logger         $logger         Logger
     * @param HttpClient     $httpClient     The bot's HTTP client
     * @param RequestFactory $requestFactory PSR-17 request factory
     * @param string         $apiUrl         The GitLab API URL, no trailing slash
     * @param JsonService    $jsonService    JSON service
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly HttpClient $httpClient,
        private readonly RequestFactory $requestFactory,
        private readonly string $apiUrl,
        private readonly JsonService $jsonService,
    ) {
    }

    /**
     * Search the files of a project at a commit for a term
     *
     * @param string $project The project ID or path
     * @param string $term    What to look for
     * @param string $sha     The commit (or branch) to search at
     *
     * @return ?list<array{path: string, startline: int, data: string}> Null when the search could not be made
     */
    public function blobs(string $project, string $term, string $sha): ?array
    {
        if ($this->limited || trim($term) === '' || $sha === '') {
            return null;
        }

        $url = sprintf('%s/projects/%s/search?scope=blobs&search=%s&ref=%s&per_page=%d', $this->apiUrl, rawurlencode($project), rawurlencode($term), rawurlencode($sha), self::PER_PAGE);
        try {
            $response = $this->httpClient->sendRequest($this->requestFactory->createRequest('GET', $url));
        } catch (ClientException $e) {
            $this->logger->warning('GitLab search: request failed', ['error' => $e->getMessage()]);

            return null;
        }
        if ($response->getStatusCode() === 429) {
            $this->limited = true;
            $this->logger->info('GitLab search: rate-limited, no more searches in this run');

            return null;
        }
        if ($response->getStatusCode() !== 200) {
            $this->logger->info('GitLab search: not made', ['status' => $response->getStatusCode()]);

            return null;
        }

        try {
            $raws = $this->jsonService->decode((string) $response->getBody());
        } catch (DtoException $e) {
            $this->logger->warning('GitLab search: answer is not JSON', ['error' => $e->getMessage()]);

            return null;
        }

        $hits = [];
        foreach ($raws as $raw) {
            if (is_array($raw) && is_string($raw['path'] ?? null) && is_int($raw['startline'] ?? null) && is_string($raw['data'] ?? null)) {
                $hits[] = ['data' => $raw['data'], 'path' => $raw['path'], 'startline' => $raw['startline']];
            }
        }

        return $hits;
    }
}
