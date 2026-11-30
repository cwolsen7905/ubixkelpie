<?php

declare(strict_types=1);

namespace Kelpie\Tests\GitLab;

use Kelpie\GitLab\DiscussionWriter;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\GitLab\DiscussionWriter
 *
 * What must hold:
 * - Notes come back oldest first, system notes left out
 * - A reply, a note edit and label changes reach the right GitLab endpoint
 * - The paths an MR changes are read across pages
 * - A commit's newest pipeline is read; a failed one with its job count and errors, so a configuration error shows
 * - A failure is reported as null/false and logged, never thrown
 *
 * @coversDefaultClass \Kelpie\GitLab\DiscussionWriter
 */
final class DiscussionWriterTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * The fake GitLab
     */
    private FakeGitlab $gitlab;

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(DiscussionWriter::class);
    }

    /**
     * A commit's pipeline: none yet, running, a failed job, a configuration error, an unreadable list
     *
     * @return void
     */
    public function testPipelineForCommit(): void
    {
        $writer = $this->gitlab->writer($this->createStub(Logger::class));
        $this->gitlab->commitPipelines([
            false,
            ['id' => 50, 'status' => 'running', 'web_url' => 'https://gitlab.test/g/p/-/pipelines/50'],
            ['id' => 51, 'jobs' => 6, 'started_at' => '2026-11-29T03:24:36.727Z', 'status' => 'failed'],
            ['id' => 52, 'jobs' => 0, 'started_at' => null, 'status' => 'failed'],
            null,
        ]);

        $this->assertFalse($writer->pipelineForCommit('g/p', 'abc1'));

        $running = $writer->pipelineForCommit('g/p', 'abc2');
        $this->assertNotFalse($running);
        $this->assertNotNull($running);
        $this->assertSame('running', $running->status);
        $this->assertSame('https://gitlab.test/g/p/-/pipelines/50', $running->webUrl);
        $this->assertContains('GET /projects/g%2Fp/pipelines', $this->gitlab->requests());

        $failed = $writer->pipelineForCommit('g/p', 'abc3');
        $this->assertNotFalse($failed);
        $this->assertNotNull($failed);
        $this->assertSame('failed', $failed->status);
        $this->assertSame(1, $failed->jobs);
        $this->assertTrue($failed->started);

        $broken = $writer->pipelineForCommit('g/p', 'abc4');
        $this->assertNotFalse($broken);
        $this->assertNotNull($broken);
        $this->assertSame(0, $broken->jobs);
        $this->assertFalse($broken->started);

        $this->assertNull($writer->pipelineForCommit('g/p', 'abc5'));
    }

    /**
     * Notes are read as DTOs
     *
     * @return void
     */
    public function testNotesAreRead(): void
    {
        $this->gitlab->note('d1', 'first', '-2 minutes', 1);
        $this->gitlab->note('d1', 'second', '-1 minutes', 2, 'bob');

        $notes = $this->gitlab->writer($this->createStub(Logger::class))->notes('ubixsys/ubixkelpie', 3, 'd1');

        $this->assertNotNull($notes);
        $this->assertSame([1, 2], array_column($notes, 'id'));
        $this->assertSame('bob', $notes[1]->author);
        $this->assertContains('GET /projects/ubixsys%2Fubixkelpie/merge_requests/3/discussions/d1', $this->gitlab->requests());
    }

    /**
     * The MR's recent notes come newest first across threads and plain notes
     *
     * @return void
     */
    public function testRecentNotesNewestFirst(): void
    {
        $this->gitlab->note('d1', 'old', '-2 hours', 1);
        $this->gitlab->note('d2', 'new', '-1 minutes', 2, 'kelpie-bot');

        $notes = $this->gitlab->writer($this->createStub(Logger::class))->recentNotes('ubixsys/ubixkelpie', 3);

        $this->assertNotNull($notes);
        $this->assertSame([2, 1], array_column($notes, 'id'));
        $this->assertSame('kelpie-bot', $notes[0]->author);
    }

    /**
     * Reply, edit and labels
     *
     * @return void
     */
    public function testWrites(): void
    {
        $this->gitlab->note('d1', 'first', 'now', 1);
        $writer = $this->gitlab->writer($this->createStub(Logger::class));

        $id = $writer->reply('1', 3, 'd1', 'hello');
        $this->assertNotNull($id);
        $this->assertTrue($writer->editNote('1', 3, 'd1', $id, 'edited'));
        $this->assertSame('edited', $this->gitlab->notes()['d1'][1]['body']);

        $this->assertTrue($writer->addLabel('1', 3, 'kelpie::working'));
        $this->assertSame(['kelpie::working'], $this->gitlab->labels());
        $this->assertTrue($writer->removeLabel('1', 3, 'kelpie::working'));
        $this->assertSame([], $this->gitlab->labels());
        $this->assertSame(str_repeat('a', 40), $writer->headSha('1', 3));

        $this->assertTrue($writer->resolve('1', 3, 'd1'));
        $this->assertSame(['d1'], $this->gitlab->resolved());
        $this->assertFalse($writer->resolve('1', 3, 'nope'));
    }

    /**
     * Labels are changed in one request, project labels are created once, 👀 lands on a note, a summary note is opened
     *
     * @return void
     */
    public function testStatusCalls(): void
    {
        $writer = $this->gitlab->writer($this->createStub(Logger::class));

        $this->gitlab->withLabels(['old', 'gone']);
        $this->assertTrue($writer->changeLabels('1', 3, ['new', 'newer'], ['gone']));
        $this->assertSame(['old', 'new', 'newer'], $this->gitlab->labels());
        $this->assertSame(['old', 'new', 'newer'], $writer->mergeRequest('1', 3)?->labels);
        $this->assertTrue($writer->changeLabels('1', 3, [], []));

        $this->assertTrue($writer->ensureLabels('1', ['a' => '#000000', 'b' => '#ffffff']));
        $this->assertTrue($writer->ensureLabels('1', ['a' => '#000000', 'c' => '#ffffff']));
        $this->assertSame(['a', 'b', 'c'], $this->gitlab->projectLabels());

        $this->assertTrue($writer->awardEmoji('1', 3, 7, 'eyes'));
        $this->assertFalse($writer->awardEmoji('1', 3, 7, 'eyes'));

        $opened = $writer->openNote('1', 3, 'summary');
        $this->assertNotNull($opened);
        $this->assertContains('POST /projects/1/merge_requests/3/notes', $this->gitlab->requests());
        $this->assertNotContains('POST /projects/1/merge_requests/3/discussions', $this->gitlab->requests());
        $this->assertTrue($writer->editPlainNote('1', 3, $opened, 'edited summary'));
        $this->assertContains('edited summary', array_column(array_merge(...array_values($this->gitlab->notes())), 'body'));
        $this->assertFalse($writer->editPlainNote('1', 3, 99999, 'x'));
    }

    /**
     * The MR facts the fixer needs are read, and a fork is told apart
     *
     * @return void
     */
    public function testMergeRequest(): void
    {
        $writer = $this->gitlab->writer($this->createStub(Logger::class));

        $mr = $writer->mergeRequest('1', 3);

        $this->assertNotNull($mr);
        $this->assertSame(str_repeat('a', 40), $mr->sha);
        $this->assertSame('feat/x', $mr->sourceBranch);
        $this->assertSame('dev', $mr->targetBranch);
        $this->assertTrue($mr->open);
        $this->assertFalse($mr->draft);
        $this->assertSame($mr->sourceProjectId, $mr->targetProjectId);
        $this->assertSame('https://gitlab.test/g/p/-/merge_requests/3', $mr->webUrl);
        $this->assertSame('', $mr->author);

        $this->gitlab->mergeRequestFields(['author' => ['username' => 'carol'], 'draft' => true, 'source_project_id' => 7, 'state' => 'merged']);
        $mr = $writer->mergeRequest('1', 3);
        $this->assertNotNull($mr);
        $this->assertSame('carol', $mr->author);
        $this->assertTrue($mr->draft);
        $this->assertFalse($mr->open);
        $this->assertNotSame($mr->sourceProjectId, $mr->targetProjectId);

        $this->assertNull($writer->mergeRequest('1', 4));
    }

    /**
     * The paths an MR changes are read across pages, and a listing that fails is null and one that is too long is false
     *
     * @return void
     */
    public function testChangedPaths(): void
    {
        $writer = $this->gitlab->writer($this->createStub(Logger::class));

        $this->gitlab->changedFiles(['a.txt', 'src/b.php']);
        $this->assertSame(['a.txt', 'src/b.php'], $writer->changedPaths('1', 3));

        $many = array_map(static function (int $n): string {
            return 'f' . $n . '.php';
        }, range(1, 130));
        $this->gitlab->changedFiles($many);
        $this->assertSame($many, $writer->changedPaths('1', 3));

        $this->gitlab->changedFiles(array_map(static function (int $n): string {
            return 'f' . $n . '.php';
        }, range(1, 500)));
        $this->assertFalse($writer->changedPaths('1', 3));

        $this->gitlab->changedFiles(null);
        $this->assertNull($writer->changedPaths('1', 3));
    }

    /**
     * The MR's commit shas are read, across pages; a listing that fails is null
     *
     * @return void
     */
    public function testCommitShas(): void
    {
        $writer = $this->gitlab->writer($this->createStub(Logger::class));

        $this->gitlab->commitShas([str_repeat('a', 40), str_repeat('b', 40)]);
        $this->assertSame([str_repeat('a', 40), str_repeat('b', 40)], $writer->commitShas('1', 3));

        $many = [];
        foreach (range(1, 130) as $n) {
            $many[] = sprintf('%040d', $n);
        }
        $this->gitlab->commitShas($many);
        $this->assertSame($many, $writer->commitShas('1', 3));

        $this->gitlab->commitShas(null);
        $this->assertNull($writer->commitShas('1', 3));
    }

    /**
     * A new MR-level discussion is opened and its ID returned
     *
     * @return void
     */
    public function testOpen(): void
    {
        $id = $this->gitlab->writer($this->createStub(Logger::class))->open('1', 3, 'The log.');

        $this->assertNotNull($id);
        $this->assertSame('The log.', $this->gitlab->notes()[$id][0]['body']);
        $this->assertNull($this->gitlab->writer($this->createStub(Logger::class))->open('1', 4, 'x'));
    }

    /**
     * A 404 is null/false and logged
     *
     * @return void
     */
    public function testFailureIsLoggedNotThrown(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->atLeastOnce())->method('error');
        $writer = $this->gitlab->writer($logger);

        $this->assertNull($writer->notes('1', 3, 'missing'));
        $this->assertNull($writer->reply('1', 3, 'missing', 'x'));
        $this->assertFalse($writer->editNote('1', 3, 'missing', 9, 'x'));
        $this->assertFalse($writer->addLabel('1', 4, 'x'));
    }

    /**
     * Start every test with an empty GitLab
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->gitlab = new FakeGitlab();
    }
}
