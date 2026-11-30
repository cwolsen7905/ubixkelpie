<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Triage;

use ArrayObject;
use DateTimeImmutable;
use Kelpie\DataTransferObject\CodeExcerpt;
use Kelpie\DataTransferObject\Thread;
use Kelpie\GitLab\CodeSearch;
use Kelpie\GitLab\FileReader;
use Kelpie\Service\Triage\CodeContextService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface as Request;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\JsonService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Triage\CodeContextService
 *
 * What must hold:
 * - The file is the thread's position, else the first `path:line` its finding names, read at the MR's head
 * - The excerpt is numbered lines around the line, clamped to the file, and capped
 * - A thread naming no file, a path outside the repository, a binary or unreadable file gives no excerpt
 * - Related code: the other files the finding and replies name, then where the functions and types they name are
 *   defined (found by code search at the head, test files passed over); what is already shown is left out
 * - A lookup reads what the model asks for, paths and names alike; nothing outside the repository is read
 *
 * @coversDefaultClass \Kelpie\Service\Triage\CodeContextService
 */
final class CodeContextServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * @var ArrayObject<int, string>
     */
    private ArrayObject $requested;

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(CodeContextService::class);
    }

    /**
     * A diff thread's file is read at the head, and the lines around its line are numbered
     *
     * @return void
     */
    public function testAThreadOnALineGetsTheLinesAroundIt(): void
    {
        $code = $this->service($this->file(200))->excerpt('7', 'head1', $this->thread('Check this.', 'src/a.go', 100));

        $this->assertSame('src/a.go', $code->path);
        $this->assertSame([60, 140], [$code->from, $code->to]);
        $this->assertSame('head1', $code->sha);
        $this->assertStringStartsWith("   60  line 60\n", $code->text);
        $this->assertStringContainsString("  100  line 100\n", $code->text);
        $this->assertStringEndsWith("  140  line 140\n", $code->text);
        $this->assertSame(['/api/v4/projects/7/repository/files/src%2Fa.go/raw?ref=head1'], $this->requested->getArrayCopy());
    }

    /**
     * A general note that names `path:line` in its text gets that file; the excerpt is clamped to the file
     *
     * @return void
     */
    public function testAGeneralNoteNamingALineGetsIt(): void
    {
        $code = $this->service($this->file(10))->excerpt('7', 'h', $this->thread("**major**: ids are unchecked\n\n`internal/store/sqlite/sqlite.go:1526`", null, null));

        $this->assertSame('internal/store/sqlite/sqlite.go', $code->path);
        $this->assertSame([1, 10], [$code->from, $code->to]);
    }

    /**
     * No file named, a path out of the repository, a binary file, a failed read or a file-level thread (no line): no
     * excerpt, no error
     *
     * @return void
     */
    public function testNoExcerptWithoutAReadableFile(): void
    {
        $this->assertSame('', $this->service($this->file(5))->excerpt('7', 'h', $this->thread('Rename this please.', null, null))->text);
        $this->assertSame('', $this->service($this->file(5))->excerpt('7', 'h', $this->thread('See ../../etc/passwd:1', null, null))->text);
        $this->assertSame([], $this->requested->getArrayCopy(), 'nothing was read for them');
        $this->assertSame('', $this->service(new Psr7Response(200, [], "a\0b"))->excerpt('7', 'h', $this->thread('x', 'bin/a.png', 1))->text);
        $this->assertSame('', $this->service(new Psr7Response(404, [], ''))->excerpt('7', 'h', $this->thread('x', 'gone.go', 1))->text);
        $this->assertSame('', $this->service($this->file(5))->excerpt('7', '', $this->thread('x', 'a.go', 1))->text);
        $this->assertSame('', $this->service($this->file(5))->excerpt('7', 'h', $this->thread('This whole file needs a header.', 'src/a.go', null))->text, 'a file-level thread gets no misleading line-1 excerpt');
    }

    /**
     * A finding naming a common file with no extension gets it; a bare host:port is not a file and does not shadow the
     * real path:line after it
     *
     * @return void
     */
    public function testPathsInTheFindingsText(): void
    {
        $this->assertSame('deploy/docker/Dockerfile', $this->service($this->file(30))->excerpt('7', 'h', $this->thread('`deploy/docker/Dockerfile:12` runs as root', null, null))->path);
        $this->assertSame('Makefile', $this->service($this->file(30))->excerpt('7', 'h', $this->thread('`Makefile:3` has no check target', null, null))->path);
        $this->assertSame('', $this->service($this->file(30))->excerpt('7', 'h', $this->thread('It listens on localhost:8420.', null, null))->text);
        $this->assertSame('src/a.go', $this->service($this->file(30))->excerpt('7', 'h', $this->thread('After localhost:8420 starts, `src/a.go:7` panics', null, null))->path);
    }

    /**
     * Several threads on one file at one head read it once
     *
     * @return void
     */
    public function testOneReadPerFileAndHead(): void
    {
        $service = $this->service($this->file(30));
        $service->excerpt('7', 'h', $this->thread('x', 'src/a.go', 3));
        $service->excerpt('7', 'h', $this->thread('y', 'src/a.go', 20));
        $service->excerpt('7', 'h2', $this->thread('z', 'src/a.go', 3));

        $this->assertCount(2, $this->requested, 'one read for head h, one for head h2');
    }

    /**
     * Long lines shrink the window around the line named, which is always shown, to the size cap
     *
     * @return void
     */
    public function testTheExcerptIsCapped(): void
    {
        $long = implode("\n", array_fill(0, 100, str_repeat('y', 1000)));
        $code = $this->service(new Psr7Response(200, [], $long))->excerpt('7', 'h', $this->thread('x', 'a.go', 50));

        $this->assertLessThanOrEqual(CodeContextService::MAX_CHARS, strlen($code->text));
        $this->assertNotSame('', $code->text);
        $this->assertLessThanOrEqual(50, $code->from);
        $this->assertGreaterThanOrEqual(50, $code->to);
        $this->assertStringContainsString('   50  yyy', $code->text, 'the line the thread names is shown');

        $one = $this->service(new Psr7Response(200, [], str_repeat('z', 50000)))->excerpt('7', 'h', $this->thread('x', 'a.go', 1));
        $this->assertSame(CodeContextService::MAX_CHARS, strlen($one->text), 'one line over the cap is cut');
        $this->assertStringEndsWith("[code excerpt truncated at 12000 characters]\n", $one->text, 'and says so');
    }

    /**
     * A finding on a handler that names the middleware's file and function gets both: the file named, then the definition
     *
     * @return void
     */
    public function testRelatedCodeIsWhatTheThreadNames(): void
    {
        $service = $this->routed(
            ['internal/api/handler.go' => 120, 'internal/daemon/auth.go' => 200],
            ['RequireRole' => [
                ['data' => "x := RequireRole(r)\n", 'path' => 'internal/daemon/auth_test.go', 'startline' => 5],
                ['data' => "}\n\n// RequireRole checks the role.\nfunc RequireRole(next http.Handler) http.Handler {\n", 'path' => 'internal/daemon/auth.go', 'startline' => 140],
            ],
            ],
        );
        $thread  = $this->thread("The handler trusts the role, but `RequireRole` in `internal/daemon/auth.go:30` lets an empty role through.\n\nSee also localhost:8420.", 'internal/api/handler.go', 100);
        $shown   = $service->excerpt('7', 'h', $thread);

        $related = $service->related('7', 'h', $thread, $shown);

        $this->assertCount(2, $related);
        $this->assertSame(['internal/daemon/auth.go', 5, 55], [$related[0]->path, $related[0]->from, $related[0]->to]);
        $this->assertSame(['internal/daemon/auth.go', 140, 188], [$related[1]->path, $related[1]->from, $related[1]->to], 'the definition at line 143, not the test');
        $this->assertStringContainsString('  143  line 143', $related[1]->text);
        $this->assertContains('/api/v4/projects/7/search?scope=blobs&search=RequireRole&ref=h&per_page=20', $this->requested->getArrayCopy());
    }

    /**
     * Names worth a search: the last part of a qualified name and a type in front of it; common words and short ones are
     * not searched; a file with no directory is read only with a code extension
     *
     * @return void
     */
    public function testWhichNamesAreSearched(): void
    {
        $service = $this->routed(['main.go' => 10], []);
        $service->related('7', 'h', $this->thread('Use `Server::handle()` and `api.MaxFrame`, not `nil`, `err` or `make check`; also see `main.go` and Flush().', null, null));

        $searched = array_values(array_filter($this->requested->getArrayCopy(), static function (string $target): bool {
            return str_contains($target, '/search?');
        }));
        $terms    = array_map(static function (string $target): string {
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

            return is_string($query['search'] ?? null) ? $query['search'] : '';
        }, $searched);

        $this->assertSame(['handle', 'Server', 'MaxFrame', 'Flush'], $terms);
        $this->assertContains('/api/v4/projects/7/repository/files/main.go/raw?ref=h', $this->requested->getArrayCopy());
    }

    /**
     * What the thread is on is not shown twice, and with no search only named files are read
     *
     * @return void
     */
    public function testShownCodeAndNoSearch(): void
    {
        $service = $this->routed(['src/a.go' => 300], [], false);
        $thread  = $this->thread('`src/a.go:100` calls `Helper`', 'src/a.go', 100);

        $this->assertSame([], $service->related('7', 'h', $thread, $service->excerpt('7', 'h', $thread)));
        $this->assertSame([], $service->related('7', '', $thread));
    }

    /**
     * A lookup reads the paths and names the model asked for, leaves out what is shown, and refuses paths out of the repository
     *
     * @return void
     */
    public function testLookupReadsWhatWasAskedFor(): void
    {
        $service = $this->routed(['internal/mw.go' => 50], ['Limit' => [['data' => "const Limit = 5\n", 'path' => 'internal/mw.go', 'startline' => 40]]]);

        $found = $service->wanted('7', 'h', ['`internal/mw.go:10`', 'Limit', '../../etc/passwd', '/etc/passwd:1']);

        $this->assertCount(2, $found);
        $this->assertSame([1, 35], [$found[0]->from, $found[0]->to]);
        $this->assertSame([37, 50], [$found[1]->from, $found[1]->to]);
        $this->assertSame([], $service->wanted('7', 'h', ['internal/mw.go:10'], [new CodeExcerpt('internal/mw.go', 1, 50, 'h', 'x')]), 'already shown');
        $this->assertCount(1, $service->wantedAt('7', 'h')(['internal/mw.go'], []));
    }

    /**
     * Create the request log
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->requested = new ArrayObject();
    }

    /**
     * A file of numbered lines
     *
     * @param int $lines How many
     *
     * @return Psr7Response
     */
    private function file(int $lines): Psr7Response
    {
        $out = [];
        for ($n = 1; $n <= $lines; $n++) {
            $out[] = 'line ' . $n;
        }

        return new Psr7Response(200, [], implode("\n", $out));
    }

    /**
     * @param Psr7Response $response What GitLab answers
     *
     * @return CodeContextService
     */
    private function service(Psr7Response $response): CodeContextService
    {
        $requested = $this->requested;
        $http      = $this->createStub(HttpClient::class);
        $http->method('sendRequest')->willReturnCallback(static function (Request $request) use ($requested, $response): Psr7Response {
            $requested->append($request->getRequestTarget());

            return $response;
        });
        $logger = $this->createStub(Logger::class);

        return new CodeContextService($logger, new FileReader($logger, $http, new Psr17Factory(), 'https://gitlab.example.com/api/v4'));
    }

    /**
     * A service over a GitLab that has some files of numbered lines and answers some searches
     *
     * @param array<string, int>                                                     $files      Lines per path
     * @param array<string, list<array{data: string, path: string, startline: int}>> $search     Hits per term
     * @param bool                                                                   $withSearch Whether the service gets a code search
     *
     * @return CodeContextService
     */
    private function routed(array $files, array $search, bool $withSearch = true): CodeContextService
    {
        $requested = $this->requested;
        $logger    = $this->createStub(Logger::class);
        $json      = new JsonService($logger);
        $http      = $this->createStub(HttpClient::class);
        $http->method('sendRequest')->willReturnCallback(function (Request $request) use ($requested, $files, $search, $json): Psr7Response {
            $target = $request->getRequestTarget();
            $requested->append($target);
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            if (preg_match('#/repository/files/([^/]+)/raw#', $target, $m) === 1) {
                $path = rawurldecode($m[1]);

                return isset($files[$path]) ? $this->file($files[$path]) : new Psr7Response(404);
            }
            $term = is_string($query['search'] ?? null) ? $query['search'] : '';

            return new Psr7Response(200, [], $json->encode($search[$term] ?? []));
        });

        return new CodeContextService($logger, new FileReader($logger, $http, new Psr17Factory(), 'https://gitlab.example.com/api/v4'), $withSearch ? new CodeSearch($logger, $http, new Psr17Factory(), 'https://gitlab.example.com/api/v4', $json) : null);
    }

    /**
     * @param string  $body The finding
     * @param ?string $path The file, for a diff note
     * @param ?int    $line The line, for a diff note
     *
     * @return Thread
     */
    private function thread(string $body, ?string $path, ?int $line): Thread
    {
        $now = new DateTimeImmutable('2026-11-27T00:00:00Z');

        return new Thread('d1', 1, 'reviewer', $body, false, 1, $now, $now, $path, $line);
    }
}
