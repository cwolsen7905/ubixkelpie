<?php

declare(strict_types=1);

namespace Kelpie\Tests\GitLab;

use ArrayObject;
use Kelpie\GitLab\CodeSearch;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface as Request;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\JsonService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\GitLab\CodeSearch
 *
 * What must hold:
 * - One GET of the project's blob search at the commit, everything URL-encoded; hits keep path, first line and text
 * - An error status is null, never an exception; after a 429 nothing more is asked
 *
 * @coversDefaultClass \Kelpie\GitLab\CodeSearch
 */
final class CodeSearchTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * @var ArrayObject<int, string>
     */
    private ArrayObject $seen;

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(CodeSearch::class);
    }

    /**
     * The hits come back from one search at the commit; malformed hits are left out
     *
     * @return void
     */
    public function testSearchesAtTheCommit(): void
    {
        $hits = $this->search(new Psr7Response(200, [], '[{"path":"internal/a.go","startline":94,"data":"func Route() {}\n"},{"path":"x"}]'))->blobs('ubixsys/shepherd', 'Route Action', 'abc123');

        $this->assertSame([['data' => "func Route() {}\n", 'path' => 'internal/a.go', 'startline' => 94]], $hits);
        $this->assertSame(['GET /api/v4/projects/ubixsys%2Fshepherd/search?scope=blobs&search=Route%20Action&ref=abc123&per_page=20'], $this->seen->getArrayCopy());
    }

    /**
     * A failed search is null; a rate-limited one stops every later search
     *
     * @return void
     */
    public function testFailuresAreNull(): void
    {
        $this->assertNull($this->search(new Psr7Response(403))->blobs('1', 'x', 'h'));
        $this->assertNull($this->search(new Psr7Response(200, [], 'not json'))->blobs('1', 'x', 'h'));
        $this->assertNull($this->search(new Psr7Response(200, [], '[]'))->blobs('1', ' ', 'h'));

        $this->seen = new ArrayObject();
        $limited    = $this->search(new Psr7Response(429));
        $this->assertNull($limited->blobs('1', 'x', 'h'));
        $this->assertNull($limited->blobs('1', 'y', 'h'));
        $this->assertCount(1, $this->seen);
    }

    /**
     * Fresh request log
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->seen = new ArrayObject();
    }

    /**
     * @param Psr7Response $response What GitLab answers
     *
     * @return CodeSearch
     */
    private function search(Psr7Response $response): CodeSearch
    {
        $seen = $this->seen;
        $http = $this->createStub(HttpClient::class);
        $http->method('sendRequest')->willReturnCallback(static function (Request $request) use ($seen, $response): Psr7Response {
            $seen->append($request->getMethod() . ' ' . $request->getRequestTarget());

            return $response;
        });
        $logger = $this->createStub(Logger::class);

        return new CodeSearch($logger, $http, new Psr17Factory(), 'https://gitlab.example.com/api/v4', new JsonService($logger));
    }
}
