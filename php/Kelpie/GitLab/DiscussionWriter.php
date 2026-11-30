<?php

declare(strict_types=1);

namespace Kelpie\GitLab;

use DateTimeImmutable;
use Kelpie\DataTransferObject\DiscussionNote;
use Kelpie\DataTransferObject\MergeRequestInfo;
use Kelpie\DataTransferObject\PipelineState;
use Psr\Http\Client\ClientExceptionInterface as ClientException;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestFactoryInterface as RequestFactory;
use Psr\Http\Message\StreamFactoryInterface as StreamFactory;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Exception\DtoException;
use Ubix\Service\JsonService;

/**
 * Writes to a GitLab MR's threads: open a discussion, reply, edit a note, resolve a thread, label the MR; and reads one thread's notes and a pushed commit's pipeline
 *
 * Give it the bot client (`BotHttpClient`). It never touches code.
 * A failed call is logged and reported as null/false, never thrown.
 *
 * @see \Kelpie\Tests\GitLab\DiscussionWriterTest PHPUnit test case
 */
final class DiscussionWriter
{
    private const int DIFF_PAGE_SIZE = 100;

    private const int MAX_DIFF_PAGES = 5;

    /**
     * Constructor
     *
     * @param Logger         $logger         Logger
     * @param HttpClient     $httpClient     The bot HTTP client
     * @param RequestFactory $requestFactory PSR-17 request factory
     * @param StreamFactory  $streamFactory  PSR-17 stream factory
     * @param string         $apiUrl         GitLab API base URL (e.g. `https://gitlab.example.com/api/v4`)
     * @param JsonService    $jsonService    JSON service
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly HttpClient $httpClient,
        private readonly RequestFactory $requestFactory,
        private readonly StreamFactory $streamFactory,
        private readonly string $apiUrl,
        private readonly JsonService $jsonService,
    ) {
    }

    /**
     * Read the notes of one discussion, oldest first, system notes left out
     *
     * @param string $project      The project ID or URL-encodable path
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The discussion ID
     *
     * @return ?list<DiscussionNote> Null when the thread could not be read
     */
    public function notes(string $project, int $mrIid, string $discussionId): ?array
    {
        $discussion = $this->send('GET', $this->discussionUrl($project, $mrIid, $discussionId), null);
        if ($discussion === null) {
            return null;
        }

        $notes = [];
        foreach (is_array($discussion['notes'] ?? null) ? $discussion['notes'] : [] as $raw) {
            $note = is_array($raw) && ($raw['system'] ?? false) !== true ? $this->toNote($raw) : null;
            if ($note !== null) {
                $notes[] = $note;
            }
        }

        return $notes;
    }

    /**
     * Read the newest plain and discussion notes of an MR, newest first, system notes left out
     *
     * One page only: enough to ask whether Kelpie posted something lately.
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     *
     * @return ?list<DiscussionNote> Null when the notes could not be read
     */
    public function recentNotes(string $project, int $mrIid): ?array
    {
        $raws = $this->send('GET', $this->mrUrl($project, $mrIid) . '/notes?sort=desc&order_by=created_at&per_page=' . self::DIFF_PAGE_SIZE, null);
        if ($raws === null) {
            return null;
        }

        $notes = [];
        foreach ($raws as $raw) {
            $note = is_array($raw) && ($raw['system'] ?? false) !== true ? $this->toNote($raw) : null;
            if ($note !== null) {
                $notes[] = $note;
            }
        }

        return $notes;
    }

    /**
     * Read the head commit sha of an MR's source branch
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     *
     * @return ?string Null when the MR could not be read
     */
    public function headSha(string $project, int $mrIid): ?string
    {
        $sha = $this->send('GET', $this->mrUrl($project, $mrIid), null)['sha'] ?? null;

        return is_string($sha) && $sha !== '' ? $sha : null;
    }

    /**
     * Read the shas of the commits the MR carries on its source branch
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     *
     * @return ?list<string> Full shas; null when they could not be read, or the MR has more commits than the page limit reads
     */
    public function commitShas(string $project, int $mrIid): ?array
    {
        $shas = [];
        for ($page = 1; $page <= self::MAX_DIFF_PAGES; ++$page) {
            $commits = $this->send('GET', sprintf('%s/commits?per_page=%d&page=%d', $this->mrUrl($project, $mrIid), self::DIFF_PAGE_SIZE, $page), null);
            if ($commits === null) {
                return null;
            }

            foreach ($commits as $raw) {
                if (is_array($raw) && is_string($raw['id'] ?? null) && $raw['id'] !== '') {
                    $shas[] = $raw['id'];
                }
            }

            if (count($commits) < self::DIFF_PAGE_SIZE) {
                return $shas;
            }
        }

        return null;
    }

    /**
     * Read what decides whether the fixer may push to an MR's source branch
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     *
     * @return ?MergeRequestInfo Null when the MR could not be read or lacks a field
     */
    public function mergeRequest(string $project, int $mrIid): ?MergeRequestInfo
    {
        $mr = $this->send('GET', $this->mrUrl($project, $mrIid), null);
        if ($mr === null) {
            return null;
        }

        $sha    = $mr['sha'] ?? null;
        $source = $mr['source_branch'] ?? null;
        $target = $mr['target_branch'] ?? null;
        $from   = $mr['source_project_id'] ?? null;
        $to     = $mr['target_project_id'] ?? null;

        if (!is_string($sha) || $sha === '' || !is_string($source) || $source === '' || !is_string($target) || $target === '' || !is_int($from) || !is_int($to)) {
            return null;
        }

        $webUrl = $mr['web_url'] ?? '';
        $author = is_array($mr['author'] ?? null) ? ($mr['author']['username'] ?? '') : '';

        return new MergeRequestInfo(
            $sha,
            $source,
            $target,
            ($mr['draft'] ?? false) === true,
            ($mr['state'] ?? '') === 'opened',
            $from,
            $to,
            is_string($webUrl) ? $webUrl : '',
            $this->strings($mr['labels'] ?? null),
            is_string($author) ? $author : '',
        );
    }

    /**
     * Read the paths a merge request changes, against its target branch
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     *
     * @return list<string>|false|null Null when the files could not be read (worth a retry); false when there are more than the page limit allows (a refusal, not a retry)
     */
    public function changedPaths(string $project, int $mrIid): array|false|null
    {
        $paths = [];
        for ($page = 1; $page <= self::MAX_DIFF_PAGES; ++$page) {
            $files = $this->send('GET', sprintf('%s/diffs?per_page=%d&page=%d', $this->mrUrl($project, $mrIid), self::DIFF_PAGE_SIZE, $page), null);
            if ($files === null) {
                return null;
            }

            foreach ($files as $raw) {
                if (is_array($raw) && is_string($raw['new_path'] ?? null)) {
                    $paths[] = $raw['new_path'];
                }
            }

            if (count($files) < self::DIFF_PAGE_SIZE) {
                return array_values(array_unique($paths));
            }
        }

        return false;
    }

    /**
     * Read the newest pipeline GitLab made for a commit, whatever its ref (a branch push or a merge request pipeline)
     *
     * The job count is read only for a failed pipeline, where it tells a configuration error (no job at all) from a
     * failed job.
     *
     * @param string $project The project ID or URL-encodable path
     * @param string $sha     The commit
     *
     * @return PipelineState|false|null False when there is no pipeline for it yet; null when GitLab could not be read
     */
    public function pipelineForCommit(string $project, string $sha): PipelineState|false|null
    {
        $list = $this->send('GET', sprintf('%s/projects/%s/pipelines?sha=%s&order_by=id&sort=desc&per_page=1', $this->apiUrl, rawurlencode($project), rawurlencode($sha)), null);
        if ($list === null) {
            return null;
        }
        $first = $list[0] ?? null;
        if (!is_array($first) || !is_int($first['id'] ?? null) || !is_string($first['status'] ?? null)) {
            return false;
        }

        $id     = $first['id'];
        $status = $first['status'];
        $webUrl = is_string($first['web_url'] ?? null) ? $first['web_url'] : '';
        if ($status !== 'failed') {
            return new PipelineState($id, $status, $webUrl);
        }

        $detail = $this->send('GET', sprintf('%s/projects/%s/pipelines/%d', $this->apiUrl, rawurlencode($project), $id), null) ?? [];
        $jobs   = $this->send('GET', sprintf('%s/projects/%s/pipelines/%d/jobs?per_page=1', $this->apiUrl, rawurlencode($project), $id), null);
        $errors = is_string($detail['yaml_errors'] ?? null) ? trim($detail['yaml_errors']) : '';

        return new PipelineState($id, $status, $webUrl, $jobs === null ? -1 : count($jobs), $errors, ($detail['started_at'] ?? null) !== null);
    }

    /**
     * Read the per-file diffs between two commits
     *
     * @param string $project The project ID or URL-encodable path
     * @param string $from    The older commit
     * @param string $to      The newer commit
     *
     * @return ?list<array{old_path: string, new_path: string, diff: string}> Null when the comparison could not be read
     */
    public function compare(string $project, string $from, string $to): ?array
    {
        $url  = sprintf('%s/projects/%s/repository/compare?from=%s&to=%s&straight=true', $this->apiUrl, rawurlencode($project), rawurlencode($from), rawurlencode($to));
        $data = $this->send('GET', $url, null);
        if ($data === null || !is_array($data['diffs'] ?? null)) {
            return null;
        }

        $files = [];
        foreach ($data['diffs'] as $raw) {
            if (is_array($raw) && is_string($raw['old_path'] ?? null) && is_string($raw['new_path'] ?? null) && is_string($raw['diff'] ?? null)) {
                $files[] = ['diff' => $raw['diff'], 'new_path' => $raw['new_path'], 'old_path' => $raw['old_path']];
            }
        }

        return $files;
    }

    /**
     * Reply in a thread
     *
     * @param string $project      The project ID or URL-encodable path
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The discussion ID
     * @param string $body         The reply
     *
     * @return ?int The new note ID, null on failure
     */
    public function reply(string $project, int $mrIid, string $discussionId, string $body): ?int
    {
        $created = $this->send('POST', $this->discussionUrl($project, $mrIid, $discussionId) . '/notes', ['body' => $body]);
        $id      = $created['id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * Open a new MR-level discussion
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     * @param string $body    The first note
     *
     * @return ?string The new discussion ID, null on failure
     */
    public function open(string $project, int $mrIid, string $body): ?string
    {
        $created = $this->send('POST', $this->mrUrl($project, $mrIid) . '/discussions', ['body' => $body]);
        $id      = $created['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Post a plain MR note: not a discussion, so nothing to resolve and nothing to block a merge
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     * @param string $body    The note
     *
     * @return ?int The new note ID, null on failure
     */
    public function openNote(string $project, int $mrIid, string $body): ?int
    {
        $created = $this->send('POST', $this->mrUrl($project, $mrIid) . '/notes', ['body' => $body]);
        $id      = $created['id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * Rewrite the body of a plain MR note the bot posted with `openNote()`
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     * @param int    $noteId  The note ID
     * @param string $body    The new body
     *
     * @return bool Whether GitLab accepted it
     */
    public function editPlainNote(string $project, int $mrIid, int $noteId, string $body): bool
    {
        return $this->send('PUT', $this->mrUrl($project, $mrIid) . '/notes/' . $noteId, ['body' => $body]) !== null;
    }

    /**
     * Rewrite the body of one of the bot's own notes
     *
     * @param string $project      The project ID or URL-encodable path
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The discussion ID
     * @param int    $noteId       The note ID
     * @param string $body         The new body
     *
     * @return bool Whether GitLab accepted it
     */
    public function editNote(string $project, int $mrIid, string $discussionId, int $noteId, string $body): bool
    {
        return $this->send('PUT', $this->discussionUrl($project, $mrIid, $discussionId) . '/notes/' . $noteId, ['body' => $body]) !== null;
    }

    /**
     * Resolve a thread
     *
     * @param string $project      The project ID or URL-encodable path
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The discussion ID
     *
     * @return bool Whether GitLab accepted it
     */
    public function resolve(string $project, int $mrIid, string $discussionId): bool
    {
        return $this->send('PUT', $this->discussionUrl($project, $mrIid, $discussionId), ['resolved' => 'true']) !== null;
    }

    /**
     * Add a label to the MR (other labels are kept)
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     * @param string $label   The label
     *
     * @return bool Whether GitLab accepted it
     */
    public function addLabel(string $project, int $mrIid, string $label): bool
    {
        return $this->send('PUT', $this->mrUrl($project, $mrIid), ['add_labels' => $label]) !== null;
    }

    /**
     * Remove a label from the MR (other labels are kept)
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     * @param string $label   The label
     *
     * @return bool Whether GitLab accepted it
     */
    public function removeLabel(string $project, int $mrIid, string $label): bool
    {
        return $this->send('PUT', $this->mrUrl($project, $mrIid), ['remove_labels' => $label]) !== null;
    }

    /**
     * Replace labels on the MR in one request: others are kept, the ones to add are added, the ones to remove are removed
     *
     * @param string   $project The project ID or URL-encodable path
     * @param int      $mrIid   The MR IID
     * @param string[] $add     Labels to add
     * @param string[] $remove  Labels to remove
     *
     * @return bool Whether GitLab accepted it
     */
    public function changeLabels(string $project, int $mrIid, array $add, array $remove): bool
    {
        $body = [];
        if ($add !== []) {
            $body['add_labels'] = implode(',', $add);
        }
        if ($remove !== []) {
            $body['remove_labels'] = implode(',', $remove);
        }

        return $body === [] || $this->send('PUT', $this->mrUrl($project, $mrIid), $body) !== null;
    }

    /**
     * Create the labels the project does not have yet
     *
     * @param string               $project The project ID or URL-encodable path
     * @param array<string,string> $labels  Label title => colour
     *
     * @return bool Whether every label exists now
     */
    public function ensureLabels(string $project, array $labels): bool
    {
        $url      = sprintf('%s/projects/%s/labels', $this->apiUrl, rawurlencode($project));
        $existing = $this->send('GET', $url . '?per_page=100', null);
        if ($existing === null) {
            return false;
        }

        $have = [];
        foreach ($existing as $label) {
            $title = is_array($label) ? ($label['name'] ?? null) : null;
            if (is_string($title)) {
                $have[] = $title;
            }
        }

        $ok = true;
        foreach ($labels as $title => $colour) {
            if (!in_array($title, $have, true) && $this->send('POST', $url, ['color' => $colour, 'name' => $title]) === null) {
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Put an emoji on a note of the MR
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     * @param int    $noteId  The note ID
     * @param string $emoji   The GitLab emoji name, e.g. `eyes`
     *
     * @return bool Whether GitLab accepted it (it refuses a second one of the same name by the same user)
     */
    public function awardEmoji(string $project, int $mrIid, int $noteId, string $emoji): bool
    {
        return $this->send('POST', $this->mrUrl($project, $mrIid) . '/notes/' . $noteId . '/award_emoji', ['name' => $emoji]) !== null;
    }

    /**
     * @param mixed $value A decoded list of strings
     *
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_string($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param string $project The project ID or path
     * @param int    $mrIid   The MR IID
     *
     * @return string
     */
    private function mrUrl(string $project, int $mrIid): string
    {
        return sprintf('%s/projects/%s/merge_requests/%d', $this->apiUrl, rawurlencode($project), $mrIid);
    }

    /**
     * @param string $project      The project ID or path
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The discussion ID
     *
     * @return string
     */
    private function discussionUrl(string $project, int $mrIid, string $discussionId): string
    {
        return $this->mrUrl($project, $mrIid) . '/discussions/' . rawurlencode($discussionId);
    }

    /**
     * Send one request
     *
     * @param string                 $method The HTTP method
     * @param string                 $url    The URL
     * @param ?array<string, string> $body   The JSON body, when there is one
     *
     * @return ?array<mixed> The decoded response, null on any failure
     */
    private function send(string $method, string $url, ?array $body): ?array
    {
        $request = $this->requestFactory->createRequest($method, $url);
        if ($body !== null) {
            try {
                $json = $this->jsonService->encode($body);
            } catch (DtoException $e) {
                $this->logger->error('GitLab write: body is not encodable', ['error' => $e->getMessage()]);

                return null;
            }
            $request = $request->withHeader('Content-Type', 'application/json')->withBody($this->streamFactory->createStream($json));
        }

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientException $e) {
            $this->logger->error('GitLab write: request failed', ['error' => $e->getMessage(), 'method' => $method, 'url' => $url]);

            return null;
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            $this->logger->error('GitLab write: unexpected HTTP status', ['method' => $method, 'status' => $response->getStatusCode(), 'url' => $url]);

            return null;
        }

        try {
            return $this->jsonService->decode((string) $response->getBody());
        } catch (DtoException $e) {
            $this->logger->error('GitLab write: JSON decode failed', ['error' => $e->getMessage(), 'url' => $url]);

            return null;
        }
    }

    /**
     * @param array<mixed> $raw One decoded note
     *
     * @return ?DiscussionNote
     */
    private function toNote(array $raw): ?DiscussionNote
    {
        $id     = $raw['id'] ?? null;
        $author = is_array($raw['author'] ?? null) ? ($raw['author']['username'] ?? null) : null;
        $when   = is_string($raw['created_at'] ?? null) ? DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vp', $raw['created_at']) : false;

        if (!is_int($id) || $when === false) {
            return null;
        }

        return new DiscussionNote($id, is_string($raw['body'] ?? null) ? $raw['body'] : '', is_string($author) ? $author : '', $when);
    }
}
