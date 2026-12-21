<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Autofix;

use ArrayObject;
use DateTimeImmutable;
use Kelpie\DataTransferObject\Thread;
use Kelpie\DataTransferObject\ThreadOutcomeRecord;
use Kelpie\Enum\FixOutcome;
use Kelpie\Enum\ProjectMode;
use Kelpie\Enum\ThreadOutcome;
use Kelpie\OpenRouter\OpenRouterClient;
use Kelpie\Policy\SafetyPolicy;
use Kelpie\Prompt\ProposePrompt;
use Kelpie\Prompt\TriagePrompt;
use Kelpie\Sandbox\Checkout;
use Kelpie\Sandbox\ProcOpenProcessRunner;
use Kelpie\Security\ContextScanner;
use Kelpie\Service\Autofix\AgentEditsService;
use Kelpie\Service\Autofix\ClaimService;
use Kelpie\Service\Autofix\EditApplyService;
use Kelpie\Service\Autofix\FixerRunnerService;
use Kelpie\Service\Autofix\ProposeEditsService;
use Kelpie\Service\Autofix\PushRoundCapService;
use Kelpie\Service\Autofix\ReplyService;
use Kelpie\Service\Autofix\TriageStatusService;
use Kelpie\Service\Spend\SpendCapService;
use Kelpie\Service\Triage\LlmFamilyService;
use Kelpie\Service\Triage\TriageService;
use Kelpie\Tests\Agent\ScriptedFixerAgent;
use Kelpie\Tests\GitLab\FakeGitlab;
use Kelpie\Tests\Repository\Project\InMemoryProjects;
use Kelpie\Tests\Service\Triage\TriageLlms;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface as Request;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\JsonService;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Autofix\FixerRunnerService
 *
 * What must hold:
 * - Disabled does nothing at all
 * - A fix is proposed, never pushed: the reply carries the diff git wrote, it applies to the triaged sha, the branch is untouched
 * - A dismissal and a deferral are replies with the reason, and the thread stays open
 * - Edits that do not apply exactly, touch a protected path or break a limit become a needs-human reply, not a proposal
 * - When the propose model has no usable edit, the fixing agent's change in any file is proposed, checked the same way
 * - Triage and propose models from the review's family are refused
 * - A run that stops on the MR (closed, head moved, answered) supersedes only its own job, running or pending
 * - Every thread it answers has one outcome row with the models and the cost
 *
 * @coversDefaultClass \Kelpie\Service\Autofix\FixerRunnerService
 */
final class FixerRunnerServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    private string $base = '';

    private string $remote = '';

    private string $sha = '';

    private FakeGitlab $gitlab;

    private InMemoryJobStore $jobs;

    private InMemoryOutcomeStore $outcomes;

    private string $triageClass = 'fix';

    /**
     * What the propose model answers
     *
     * @var array<string, mixed>
     */
    private array $proposal = [];

    /**
     * The model of each OpenRouter call
     *
     * @var ArrayObject<int, string>
     */
    private ArrayObject $modelCalls;

    /**
     * The user message of each OpenRouter call
     *
     * @var ArrayObject<int, string>
     */
    private ArrayObject $userMessages;

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(FixerRunnerService::class);
    }

    /**
     * Disabled: no GitLab request, no model call, job untouched
     *
     * @return void
     */
    public function testDisabledDoesNothing(): void
    {
        $outcome = $this->service(false)->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(FixOutcome::Disabled, $outcome);
        $this->assertSame([], $this->gitlab->requests());
        $this->assertSame([], $this->calls());
        $this->assertSame('pending', $this->jobs->status());
    }

    /**
     * At the daily hard cap: no GitLab write, no model call, the job left pending
     *
     * @return void
     */
    public function testOverTheDailyCapHoldsTheRunWithoutCallingAModel(): void
    {
        $this->outcomes->record(new ThreadOutcomeRecord('g/p', 9, 'old', $this->sha, 'fix', 'propose', ThreadOutcome::Proposed, '', '', '', '', 0, 0, 2.5));

        $outcome = $this->service(true, '2.00')->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(FixOutcome::OverCap, $outcome);
        $this->assertSame([], $this->calls());
        $this->assertSame('pending', $this->jobs->status());
        $this->assertNull($this->outcomes->getByThread('g/p', 3, 'd1'));
    }

    /**
     * The hard cap holds the job and says so on the thread once, without answering it; after the reset the job runs
     *
     * @return void
     */
    public function testCapNoticeIsPostedOnceAndTheJobRunsAfterTheReset(): void
    {
        $this->outcomes->record(new ThreadOutcomeRecord('g/p', 9, 'old', $this->sha, 'fix', 'propose', ThreadOutcome::Proposed, '', '', '', '', 0, 0, 2.5));
        $service = $this->service(true, '2.00');

        $held = [];
        foreach ([1, 2] as $sweep) {
            $held[$sweep] = $service->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);
        }
        $this->assertSame([1 => FixOutcome::OverCap, 2 => FixOutcome::OverCap], $held);

        $notes = $this->gitlab->notes()['d1'];
        $this->assertCount(2, $notes, 'one notice, not one per sweep');
        $this->assertSame('kelpie-bot', $notes[1]['author']);
        $this->assertStringContainsString('spend cap reached', $notes[1]['body']);
        $this->assertStringContainsString('project daily cap', $notes[1]['body']);
        $this->assertStringContainsString('<!-- kelpie:cap-held thread=d1 day=' . (new DateTimeImmutable())->format('Y-m-d') . ' -->', $notes[1]['body']);
        $this->assertSame('pending', $this->jobs->status());
        $this->assertSame([], $this->calls());

        $this->outcomes->backdate('g/p', 9, 'old', new DateTimeImmutable('yesterday'));

        $this->assertNotSame(FixOutcome::OverCap, $service->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertNotSame([], $this->calls(), 'the model ran once the cap reset');
    }

    /**
     * A person's note after the cap notice leaves the job pending and does not bring a second notice the same day
     *
     * That a person's note is not Kelpie's bookkeeping is covered in ReplyServiceTest; this thread was never answered.
     *
     * @return void
     */
    public function testHumanNoteAfterTheCapNoticeKeepsTheJobPendingWithoutASecondNotice(): void
    {
        $this->outcomes->record(new ThreadOutcomeRecord('g/p', 9, 'old', $this->sha, 'fix', 'propose', ThreadOutcome::Proposed, '', '', '', '', 0, 0, 2.5));
        $service = $this->service(true, '2.00');
        $service->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);
        $this->gitlab->note('d1', 'Actually, leave it.');

        $this->assertSame(FixOutcome::OverCap, $service->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame('pending', $this->jobs->status());
        $this->assertCount(3, $this->gitlab->notes()['d1'], 'the notice is not repeated for the same day');
    }

    /**
     * A run that crashes after its model calls still records what they cost, so the cap counts it
     *
     * @return void
     */
    public function testCrashAfterPaidCallsRecordsTheirCost(): void
    {
        $this->outcomes->failNextRecord();

        $outcome = $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(FixOutcome::Failed, $outcome);
        $row = $this->row();
        $this->assertSame(ThreadOutcome::Failed, $row->outcome);
        $this->assertEqualsWithDelta(0.002, (float) $row->costUsd, 0.0000001);
        $this->assertEqualsWithDelta(0.002, $this->outcomes->costToday('g/p'), 0.0000001);
    }

    /**
     * A project with no row is not enrolled: the job is superseded and no model is asked, nothing is called a cap
     *
     * @return void
     */
    public function testUnenrolledProjectIsSkippedNotCapped(): void
    {
        $outcome = $this->service()->run('1', 'g/none', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(FixOutcome::Skipped, $outcome);
        $this->assertSame([], $this->calls());
        $this->assertSame('superseded', $this->jobs->status());
    }

    /**
     * A fix is a reply with the diff: nothing pushed, the thread open, the job done
     *
     * @return void
     */
    public function testFixIsProposedAsADiffAndNothingIsPushed(): void
    {
        $outcome = $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(FixOutcome::Proposed, $outcome);
        $this->assertSame($this->sha, trim($this->git($this->remote, ['rev-parse', 'refs/heads/feat/x'])));
        $this->assertSame($this->sha, trim($this->git($this->remote, ['rev-parse', 'refs/heads/dev'])));
        $this->assertSame([], $this->gitlab->resolved());
        $this->assertSame(['kelpie::proposed'], $this->gitlab->labels());
        $this->assertSame('done', $this->jobs->status());

        $body = $this->lastNote();
        $this->assertStringContainsString('Kelpie proposes this change', $body);
        $this->assertStringContainsString('+two', $body);
        $this->assertStringContainsString('I have not pushed anything.', $body);
        $this->assertStringContainsString('class=fix head=' . $this->sha . ' -->', $body);
    }

    /**
     * In push mode a fix the automatic round will take says so: it will be pushed without a 👍, and a 👎 drops it
     *
     * The note must not say "I have not pushed anything ... react 👍 to have me push it" when the round pushes it anyway,
     * and the MR's summary must not say nothing is pushed without a 👍.
     *
     * @return void
     */
    public function testPushModeProposalSaysTheAutomaticRoundWillPushIt(): void
    {
        $outcome = $this->service(mode: ProjectMode::Push, cap: new PushRoundCapService($this->createStub(Logger::class)))->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(FixOutcome::Proposed, $outcome);
        $this->assertSame($this->sha, trim($this->git($this->remote, ['rev-parse', 'refs/heads/feat/x'])), 'the proposal itself pushes nothing');

        $body = $this->lastNote();
        $this->assertStringContainsString('Kelpie proposes this change', $body);
        $this->assertStringContainsString('this project is in push mode: I will push it on my own in the next automatic round', $body);
        $this->assertStringContainsString('react 👎 before then to drop it', $body);
        $this->assertStringNotContainsString('I have not pushed anything.', $body);
        $this->assertStringNotContainsString('react 👍 to have me push it', $body);

        $summary = $this->summaryBody();
        $this->assertStringContainsString('to be pushed in the automatic round', $summary);
        $this->assertStringNotContainsString('Nothing is pushed without one.', $summary);
    }

    /**
     * In push mode a fix too big for a round on its own keeps the 👍 wording: the round would refuse it
     *
     * @return void
     */
    public function testPushModeProposalOverTheCapWaitsForAThumbsUp(): void
    {
        $this->service(mode: ProjectMode::Push, cap: new PushRoundCapService($this->createStub(Logger::class), 5, 0))->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $body = $this->lastNote();
        $this->assertStringContainsString('I have not pushed anything. The MR author or a maintainer can react 👍 to have me push it', $body);
        $this->assertStringNotContainsString('automatic round', $body);
        $this->assertStringContainsString('Nothing is pushed without one.', $this->summaryBody());
    }

    /**
     * In propose mode there is no automatic round, whatever the cap: the note waits for a 👍
     *
     * @return void
     */
    public function testProposeModeProposalWaitsForAThumbsUp(): void
    {
        $this->service(cap: new PushRoundCapService($this->createStub(Logger::class)))->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $body = $this->lastNote();
        $this->assertStringContainsString('I have not pushed anything. The MR author or a maintainer can react 👍 to have me push it', $body);
        $this->assertStringNotContainsString('automatic round', $body);
    }

    /**
     * Steering reaches both model calls as its own block, and is absent from a run without it
     *
     * @return void
     */
    public function testSteeringReachesTheTriageAndProposeCalls(): void
    {
        $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1, 'Mind the null case');

        $this->assertCount(2, $this->userMessages);
        foreach ($this->userMessages as $message) {
            $this->assertStringContainsString("<steering>\nMind the null case\n</steering>", $message);
        }
    }

    /**
     * A run with no steering sends none
     *
     * @return void
     */
    public function testNoSteeringIsSentWhenThereIsNone(): void
    {
        $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertCount(2, $this->userMessages);
        foreach ($this->userMessages as $message) {
            $this->assertStringNotContainsString('<steering>', $message);
        }
    }

    /**
     * The diff in the reply applies cleanly with `git apply` to the head it was made at
     *
     * @return void
     */
    public function testPostedDiffAppliesToTheTriagedHead(): void
    {
        $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(1, preg_match('/```diff\n(.*)\n```/s', $this->lastNote(), $found));
        $this->assertArrayHasKey(1, $found);
        $patch = $this->base . '/proposal.patch';
        file_put_contents($patch, ($found[1] ?? '') . "\n");
        $this->git($this->base . '/work', ['checkout', '--detach', $this->sha]);

        $this->assertSame('', $this->git($this->base . '/work', ['apply', '--check', $patch]));
        $this->git($this->base . '/work', ['apply', $patch]);
        $this->assertSame("one\ntwo\n", file_get_contents($this->base . '/work/a.txt'));
    }

    /**
     * The row records the proposal, its note, the diff, both models and the summed cost
     *
     * @return void
     */
    public function testOutcomeRowRecordsTheProposal(): void
    {
        $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $row = $this->row();
        $this->assertSame(ThreadOutcome::Proposed, $row->outcome);
        $this->assertSame('fix', $row->verdict);
        $this->assertSame('propose', $row->mode);
        $this->assertSame($this->sha, $row->headSha);
        $this->assertSame('deepseek/deepseek-v4.1-flash', $row->triageModel);
        $this->assertSame('openai/gpt-5.5', $row->proposeModel);
        $this->assertSame('anthropic', $row->reviewFamily);
        $this->assertSame(200, $row->promptTokens);
        $this->assertSame(40, $row->completionTokens);
        $this->assertEqualsWithDelta(0.002, (float) $row->costUsd, 0.0000001);
        $this->assertNotNull($row->proposalNoteId);
        $this->assertStringContainsString('"old":"one"', $row->editsJson);
        $this->assertStringContainsString('+two', $row->diff);
        $this->assertSame(['deepseek/deepseek-v4.1-flash', 'openai/gpt-5.5'], $this->calls());
    }

    /**
     * A dismissal is a reply with the reason; the thread is not resolved and no checkout is made
     *
     * @return void
     */
    public function testDismissalIsProposedWithItsReason(): void
    {
        $this->triageClass = 'not_an_issue';

        $this->assertSame(FixOutcome::Proposed, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));

        $this->assertStringContainsString('Kelpie proposes dismissing this: It is a typo.', $this->lastNote());
        $this->assertSame([], $this->gitlab->resolved());
        $this->assertSame(['deepseek/deepseek-v4.1-flash'], $this->calls());
        $this->assertSame('not_an_issue', $this->row()->verdict);
        $this->assertSame(ThreadOutcome::Proposed, $this->row()->outcome);
    }

    /**
     * A deferral is a reply with the reason; the thread stays open
     *
     * @return void
     */
    public function testDeferralIsProposedWithItsReason(): void
    {
        $this->triageClass = 'defer';

        $this->assertSame(FixOutcome::Proposed, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));

        $this->assertStringContainsString('Kelpie proposes deferring this: It is a typo.', $this->lastNote());
        $this->assertSame([], $this->gitlab->resolved());
        $this->assertSame('defer', $this->row()->verdict);
    }

    /**
     * An already_fixed verdict on a thread with no changed code to show is answered and left open, with no checkout and no propose call
     *
     * @return void
     */
    public function testAlreadyFixedWithoutAChangeIsAnsweredAndLeftOpen(): void
    {
        $this->triageClass = 'already_fixed';

        $this->assertSame(FixOutcome::NotAFix, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame([], $this->gitlab->resolved());
        $this->assertSame(['deepseek/deepseek-v4.1-flash'], $this->calls());
        $this->assertSame(ThreadOutcome::Answered, $this->row()->outcome);
        $this->assertSame('done', $this->jobs->status());
    }

    /**
     * A thread that needs a person is answered with the label, no propose call
     *
     * @return void
     */
    public function testNeedsHumanIsAnsweredWithTheLabel(): void
    {
        $this->triageClass = 'needs_human';

        $this->assertSame(FixOutcome::NotAFix, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame(['kelpie::needs-you'], $this->gitlab->labels());
        $this->assertSame(['deepseek/deepseek-v4.1-flash'], $this->calls());
        $this->assertSame('done', $this->jobs->status());
    }

    /**
     * Old text that is not in the file: nothing applies, nothing is proposed, the thread is told
     *
     * @return void
     */
    public function testOldTextNotFoundIsRefused(): void
    {
        $this->proposal = ['edits' => [['file' => 'a.txt', 'new' => 'x', 'old' => 'absent']], 'summary' => 's'];

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));

        $this->assertStringContainsString('occurs 0 times', $this->lastNote());
        $this->assertStringNotContainsString('Kelpie proposes', $this->lastNote());
        $this->assertSame(['kelpie::needs-you'], $this->gitlab->labels());
        $this->assertSame('failed', $this->jobs->status());
        $this->assertSame(ThreadOutcome::Answered, $this->row()->outcome);
    }

    /**
     * Old text that occurs twice is refused: an edit must be unambiguous
     *
     * @return void
     */
    public function testOldTextOccurringTwiceIsRefused(): void
    {
        $this->proposal = ['edits' => [['file' => 'b.txt', 'new' => 'x', 'old' => 'dup']], 'summary' => 's'];

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $this->thread('The dup lines in b.txt.'), $this->sha, 1));
        $this->assertStringContainsString('occurs 2 times', $this->lastNote());
    }

    /**
     * A path out of the repository is refused
     *
     * @return void
     */
    public function testPathOutsideTheRepositoryIsRefused(): void
    {
        $this->proposal = ['edits' => [['file' => '../outside.txt', 'new' => 'x', 'old' => 'one']], 'summary' => 's'];

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertStringContainsString('which is not a file the thread names, the merge request changed, or a test of those', $this->lastNote());
    }

    /**
     * A file the thread does not name and the MR did not change is refused, even though it exists
     *
     * @return void
     */
    public function testFileOutsideTheScopeIsRefused(): void
    {
        $this->proposal = ['edits' => [['file' => 'b.txt', 'new' => 'x', 'old' => "dup\ndup"]], 'summary' => 's'];

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertStringContainsString('Edit 1 is on `b.txt`', $this->lastNote());
        $this->assertSame("dup\ndup\n", file_get_contents($this->base . '/work/b.txt'));
    }

    /**
     * An edit to a protected path is not proposed, and the safety policy says why
     *
     * @return void
     */
    public function testProtectedPathIsUnsafe(): void
    {
        $this->proposal = ['edits' => [['file' => '.gitlab-ci.yml', 'new' => 'stages: [x]', 'old' => 'stages: []']], 'summary' => 's'];

        $this->assertSame(FixOutcome::Unsafe, $this->service()->run('1', 'g/p', 3, $this->thread('Fix .gitlab-ci.yml.'), $this->sha, 1));
        $this->assertStringContainsString('protected path', $this->lastNote());
        $this->assertSame(['kelpie::needs-you'], $this->gitlab->labels());
    }

    /**
     * A thread that already used up its attempts: the safety policy stops the proposal
     *
     * @return void
     */
    public function testSafetyPolicyCountsComeFromTheJobStore(): void
    {
        $this->jobs = new InMemoryJobStore(attemptsOnThread: 2);

        $this->assertSame(FixOutcome::Unsafe, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
    }

    /**
     * An empty edit list is the model's "no safe edit": the thread is told, nothing is proposed
     *
     * @return void
     */
    public function testNoEditsIsAnAnswerForAPerson(): void
    {
        $this->proposal = ['edits' => [], 'summary' => 'It needs a design call.'];

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertStringContainsString('found no safe edit: It needs a design call.', $this->lastNote());
    }

    /**
     * The propose model sees one file and finds no edit; the agent adds a test in another file, and that is the proposal
     *
     * @return void
     */
    public function testAgentFixesWhatTheProposeModelCannot(): void
    {
        $this->proposal = ['edits' => [], 'summary' => 'The fix is a test, and only a.txt is shown.'];
        $agent          = new ScriptedFixerAgent(static function (string $dir): string {
            file_put_contents($dir . '/aTest.txt', "checks one\n");

            return 'Added a test for one.';
        });

        $outcome = $this->service(true, null, $agent)->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame(FixOutcome::Proposed, $outcome);
        $this->assertSame(['d1'], $agent->threads());
        $this->assertCount(1, $agent->contexts());
        $this->assertStringStartsWith('Triage: It is a typo.', $agent->contexts()[0]);
        $this->assertStringContainsString('Change only these files', $agent->contexts()[0]);
        $this->assertStringContainsString('aTest.txt (new)', $agent->contexts()[0]);
        $body = $this->lastNote();
        $this->assertStringContainsString('Kelpie proposes this change', $body);
        $this->assertStringContainsString('+checks one', $body);
        $this->assertSame($this->sha, trim($this->git($this->remote, ['rev-parse', 'refs/heads/feat/x'])));
        $row = $this->row();
        $this->assertSame(ThreadOutcome::Proposed, $row->outcome);
        $this->assertStringContainsString('aTest.txt', $row->editsJson);
        $this->assertSame('openai/gpt-5.5', $row->proposeModel);
        $this->assertEqualsWithDelta(0.022, $row->costUsd, 0.0001);
    }

    /**
     * An agent that changes nothing, or touches a protected path, is refused like the propose model, both reasons told
     *
     * @return void
     */
    public function testAgentChangeIsCheckedLikeAProposal(): void
    {
        $this->proposal = ['edits' => [], 'summary' => 'Not in this file.'];
        $nothing        = new ScriptedFixerAgent(static function (): string {
            return 'It needs a design call.';
        });

        $this->assertSame(FixOutcome::EditsRejected, $this->service(true, null, $nothing)->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertStringContainsString('found no safe edit: Not in this file. The fixing agent made no change: It needs a design call.', $this->lastNote());

        $this->tearDown();
        $this->setUp();
        $this->proposal = ['edits' => [], 'summary' => 'Not in this file.'];
        $ci             = new ScriptedFixerAgent(static function (string $dir): string {
            file_put_contents($dir . '/.gitlab-ci.yml', "stages: [x]\n");

            return 'Changed CI.';
        });

        $this->assertSame(FixOutcome::Unsafe, $this->service(true, null, $ci)->run('1', 'g/p', 3, $this->thread('Fix .gitlab-ci.yml.'), $this->sha, 1));
        $this->assertStringContainsString('protected path', $this->lastNote());
    }

    /**
     * An agent run that did not finish is still paid for: its cost is in the outcome row with the other calls
     *
     * @return void
     */
    public function testUnfinishedAgentRunIsStillCharged(): void
    {
        $this->proposal = ['edits' => [], 'summary' => 'Not in this file.'];
        $agent          = new ScriptedFixerAgent(static function (): ?string {
            return null;
        });

        $this->assertSame(FixOutcome::EditsRejected, $this->service(true, null, $agent)->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertStringContainsString('The fixing agent did not finish.', $this->lastNote());
        $this->assertEqualsWithDelta(0.012, $this->row()->costUsd, 0.0001);
    }

    /**
     * The agent is not tried when the propose model may not be used: same family as the review
     *
     * @return void
     */
    public function testAgentIsNotTriedWithARefusedModel(): void
    {
        putenv('KELPIE_PROPOSE_MODEL=anthropic/claude-sonnet-5.5');
        $agent = new ScriptedFixerAgent(static function (): string {
            return 'x';
        });

        $this->assertSame(FixOutcome::EditsRejected, $this->service(true, null, $agent)->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame([], $agent->threads());
    }

    /**
     * A general comment has no file to edit
     *
     * @return void
     */
    public function testThreadWithoutAFileCannotBeEdited(): void
    {
        $now    = new DateTimeImmutable();
        $thread = new Thread('d1', 100, 'alice', 'Please fix it.', false, 1, $now, $now);

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $thread, $this->sha, 1));
        $this->assertStringContainsString('not on a file', $this->lastNote());
    }

    /**
     * A propose model from the review's family is never asked
     *
     * @return void
     */
    public function testProposeModelInTheReviewsFamilyIsRefused(): void
    {
        putenv('KELPIE_PROPOSE_MODEL=anthropic/claude-sonnet-5.5');

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame(['deepseek/deepseek-v4.1-flash'], $this->calls());
        $this->assertStringContainsString('same family as the review', $this->lastNote());
    }

    /**
     * A triage model from the review's family is never asked, and the thread goes to a person
     *
     * @return void
     */
    public function testTriageModelInTheReviewsFamilyIsRefused(): void
    {
        putenv('KELPIE_TRIAGE_MODEL=openrouter/anthropic/claude-haiku-5.5');

        $this->assertSame(FixOutcome::NotAFix, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame([], $this->calls());
        $this->assertStringContainsString('same family as the review', $this->lastNote());
        $this->assertSame(['kelpie::needs-you'], $this->gitlab->labels());
    }

    /**
     * The review's family comes from AI_REVIEW_MODEL: with a review written by the propose model's family, that model is refused
     *
     * @return void
     */
    public function testReviewFamilyFollowsTheReviewModel(): void
    {
        putenv('AI_REVIEW_MODEL=openai/gpt-5.5');

        $this->assertSame(FixOutcome::EditsRejected, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame('openai', $this->row()->reviewFamily);
    }

    /**
     * The head moved before the reply: no proposal is posted against a head that has gone
     *
     * @return void
     */
    public function testHeadMovedBeforeTheReplyPostsNothing(): void
    {
        $gitlab = $this->gitlab;
        $gitlab->onPost(static function () use ($gitlab): void {
            $gitlab->mergeRequestFields(['sha' => str_repeat('c', 40)]);
        });

        $this->assertSame(FixOutcome::HeadMoved, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertStringNotContainsString('Kelpie proposes', implode("\n", array_column($this->gitlab->notes()['d1'], 'body')));
        $this->assertSame('failed', $this->jobs->status());
    }

    /**
     * The head already differs from the triaged sha at the start: the job is superseded, no model is asked
     *
     * @return void
     */
    public function testHeadMovedAtStartSupersedes(): void
    {
        $this->gitlab->mergeRequestFields(['sha' => str_repeat('c', 40)]);

        $this->assertSame(FixOutcome::HeadMoved, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame('superseded', $this->jobs->status());
        $this->assertSame([], $this->calls());
    }

    /**
     * The worker holds the job as `running` under its lease: the runner supersedes that job when the MR closed, the head moved or the thread was answered
     *
     * @return void
     */
    public function testRunnerSupersedesItsOwnRunningJob(): void
    {
        $cases = [
            'head moved'      => static function (FakeGitlab $gitlab): void {
                $gitlab->mergeRequestFields(['sha' => str_repeat('c', 40)]);
            },
            'mr closed'       => function (FakeGitlab $gitlab): void {
                $gitlab->mergeRequestFields(['sha' => $this->sha, 'state' => 'closed']);
            },
            'thread answered' => static function (FakeGitlab $gitlab): void {
                $gitlab->note('d1', 'Kelpie triage: **needs human** <!-- kelpie:reply thread=d1 class=needs_human -->', id: 205, author: 'kelpie-bot');
            },
        ];

        foreach ($cases as $name => $change) {
            $this->setUp();
            $this->jobs = new InMemoryJobStore(status: 'running');
            $this->gitlab->mergeRequestFields(['sha' => $this->sha]);
            $change($this->gitlab);

            $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

            $this->assertSame('superseded', $this->jobs->status(), $name);
            $this->assertSame([], $this->calls(), $name);
        }
    }

    /**
     * A job that is not this runner's to end stays as it is: a finished job is never superseded
     *
     * @return void
     */
    public function testSupersedeLeavesAFinishedJobAlone(): void
    {
        $this->jobs = new InMemoryJobStore(status: 'done');
        $this->gitlab->mergeRequestFields(['sha' => str_repeat('c', 40)]);

        $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertSame('done', $this->jobs->status());
    }

    /**
     * A fork MR never reaches a model
     *
     * @return void
     */
    public function testForkIsSkipped(): void
    {
        $this->gitlab->mergeRequestFields(['sha' => $this->sha, 'source_project_id' => 9]);

        $this->assertSame(FixOutcome::Skipped, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame([], $this->calls());
    }

    /**
     * `triage:off` and a draft supersede the job; a run in progress, new label or old, leaves it pending
     *
     * @return void
     */
    public function testOffDraftAndClaimedMergeRequestsAreSkipped(): void
    {
        $outcomes = [];
        foreach ([['labels' => ['triage:off']], ['draft' => true], ['labels' => ['triage: working']], ['labels' => ['kelpie::working']]] as $fields) {
            $this->gitlab->mergeRequestFields(['sha' => $this->sha, ...$fields]);
            $outcomes[] = $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);
        }

        $this->assertSame(array_fill(0, 4, FixOutcome::Skipped), $outcomes);
        $this->assertSame([], $this->calls());
        $this->assertCount(1, $this->gitlab->notes()); // The seeded thread only: no summary, no claim
    }

    /**
     * An MR whose source branch is a protected branch never reaches a model
     *
     * @return void
     */
    public function testProtectedSourceBranchIsSkipped(): void
    {
        $this->gitlab->mergeRequestFields(['sha' => $this->sha, 'source_branch' => 'dev']);

        $this->assertSame(FixOutcome::Skipped, $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1));
        $this->assertSame([], $this->calls());
    }

    /**
     * The claim and the working label are released after a run, and nothing is ever deleted on GitLab
     *
     * @return void
     */
    public function testClaimReleasedAndNoDelete(): void
    {
        $this->service()->run('1', 'g/p', 3, $this->thread(), $this->sha, 1);

        $this->assertContains('PUT /projects/1/merge_requests/3', $this->gitlab->requests());
        $bodies = implode("\n", array_column($this->gitlab->notes()['d1'], 'body'));
        $this->assertStringContainsString('kelpie:release thread=d1', $bodies);
        $this->assertStringNotContainsString('kelpie:claim', $bodies);
        foreach ($this->gitlab->requests() as $request) {
            $this->assertStringStartsNotWith('DELETE', $request);
        }
    }

    /**
     * A remote with `feat/x` and `dev` at one commit, a fake GitLab for MR 3, and models that answer a typo fix
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->base   = sys_get_temp_dir() . '/kelpie-runner-test-' . bin2hex(random_bytes(6));
        $this->remote = $this->base . '/remote.git';
        mkdir($this->base . '/work', 0700, true);
        $this->git($this->base, ['init', '--bare', '-b', 'dev', $this->remote]);
        $this->git($this->base . '/work', ['init', '-b', 'dev']);
        $this->git($this->base . '/work', ['config', 'user.name', 't']);
        $this->git($this->base . '/work', ['config', 'user.email', 't@example.com']);
        file_put_contents($this->base . '/work/a.txt', "one\n");
        file_put_contents($this->base . '/work/b.txt', "dup\ndup\n");
        file_put_contents($this->base . '/work/.gitlab-ci.yml', "stages: []\n");
        $this->git($this->base . '/work', ['add', '.']);
        $this->git($this->base . '/work', ['commit', '-m', 'init']);
        $this->git($this->base . '/work', ['remote', 'add', 'origin', $this->remote]);
        $this->git($this->base . '/work', ['push', 'origin', 'HEAD:refs/heads/dev', 'HEAD:refs/heads/feat/x']);
        $this->sha = trim($this->git($this->base . '/work', ['rev-parse', 'HEAD']));

        $this->gitlab = new FakeGitlab();
        $this->gitlab->note('d1', 'Please fix the typo.');
        $this->gitlab->mergeRequestFields(['sha' => $this->sha]);
        $this->jobs         = new InMemoryJobStore();
        $this->outcomes     = new InMemoryOutcomeStore();
        $this->triageClass  = 'fix';
        $this->modelCalls   = new ArrayObject();
        $this->userMessages = new ArrayObject();
        $this->proposal     = ['edits' => [['file' => 'a.txt', 'new' => "one\ntwo", 'old' => 'one']], 'summary' => 'Adds the missing line.'];
        putenv('OPENROUTER_API_KEY=test-key-not-real');
        putenv('OPENROUTER_API_URL=https://openrouter.test/api/v1');
        putenv('AI_REVIEW_MODEL');
        putenv('KELPIE_TRIAGE_MODEL');
        putenv('KELPIE_PROPOSE_MODEL');
    }

    /**
     * Remove the scratch repos and the model settings
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if (str_contains($this->base, 'kelpie-runner-test-')) {
            exec('rm -rf ' . escapeshellarg($this->base));
        }
        putenv('AI_REVIEW_MODEL');
        putenv('KELPIE_TRIAGE_MODEL');
        putenv('KELPIE_PROPOSE_MODEL');
    }

    /**
     * Build the service: real git against the local remote, the fake GitLab and a scripted model
     *
     * @param bool                 $enabled        KELPIE_AUTOFIX_ENABLED
     * @param ?string              $projectHardCap The project's daily spend hard cap; null for unlimited
     * @param ?ScriptedFixerAgent  $agent          The fixing agent, null for none
     * @param ProjectMode          $mode           The mode of project g/p
     * @param ?PushRoundCapService $cap            The automatic round's cap, null for none
     *
     * @return FixerRunnerService
     */
    private function service(bool $enabled = true, ?string $projectHardCap = null, ?ScriptedFixerAgent $agent = null, ProjectMode $mode = ProjectMode::Propose, ?PushRoundCapService $cap = null): FixerRunnerService
    {
        $logger   = $this->createStub(Logger::class);
        $json     = new JsonService($logger);
        $class    = $this->triageClass;
        $proposal = $this->proposal;
        $calls    = $this->modelCalls;
        $users    = $this->userMessages;
        $http     = $this->createStub(HttpClient::class);
        $http->method('sendRequest')->willReturnCallback(static function (Request $request) use ($class, $proposal, $json, $calls, $users): Psr7Response {
            $sent      = $json->decode((string) $request->getBody());
            $messages  = is_array($sent['messages'] ?? null) ? $sent['messages'] : [];
            $first     = is_array($messages[0] ?? null) ? $messages[0] : [];
            $calls[]   = is_string($sent['model'] ?? null) ? $sent['model'] : '';
            $second    = is_array($messages[1] ?? null) ? $messages[1] : [];
            $users[]   = is_string($second['content'] ?? null) ? $second['content'] : '';
            $isPropose = str_contains(is_string($first['content'] ?? null) ? $first['content'] : '', 'You propose a small code change');
            $content   = $isPropose ? $json->encode($proposal) : $json->encode(['class' => $class, 'confidence' => 'high', 'reason' => 'It is a typo.']);
            $usage     = ['completion_tokens' => 20, 'cost' => 0.001, 'prompt_tokens' => 100];

            return new Psr7Response(200, [], $json->encode(['choices' => [['message' => ['content' => $content]]], 'usage' => $usage]));
        });

        $open     = new OpenRouterClient($logger, $http, new Psr17Factory(), new Psr17Factory(), $json);
        $families = new LlmFamilyService($logger);
        $writer   = $this->gitlab->writer($logger);

        return new FixerRunnerService(
            $logger,
            $enabled,
            $writer,
            new ClaimService($logger, $writer, 1800),
            new ReplyService($logger, $writer, 'kelpie-bot'),
            new TriageService($logger, $open, new TriagePrompt($logger, new ContextScanner($logger)), new SafetyPolicy($logger), $json, $families, TriageLlms::make($logger)),
            new ProposeEditsService($logger, $open, new ProposePrompt($logger, new ContextScanner($logger)), $families, $json, TriageLlms::make($logger)),
            new EditApplyService($logger),
            new TriageStatusService($logger, $writer),
            new SafetyPolicy($logger),
            $families,
            new Checkout($logger, new ProcOpenProcessRunner($logger), 'tok-not-real'),
            $this->jobs,
            $this->jobs,
            $this->outcomes,
            new SpendCapService($logger, new InMemoryProjects(['g/p' => $mode], $projectHardCap === null ? [] : ['g/p' => $projectHardCap]), $this->outcomes),
            $this->remote,
            $agent === null ? null : new AgentEditsService($logger, $agent, $json),
            null,
            InMemoryProjects::service(['g/p' => $mode], $logger),
            $cap,
        );
    }

    /**
     * @param string $body The thread's text
     *
     * @return Thread
     */
    private function thread(string $body = 'Please fix the typo.'): Thread
    {
        $now = new DateTimeImmutable();

        return new Thread('d1', 100, 'alice', $body, false, 1, $now, $now, 'a.txt', 1);
    }

    /**
     * The model of each OpenRouter call so far
     *
     * @return list<string>
     */
    private function calls(): array
    {
        return array_values($this->modelCalls->getArrayCopy());
    }

    /**
     * The outcome row of thread d1, which the test expects to exist
     *
     * @return ThreadOutcomeRecord
     */
    private function row(): ThreadOutcomeRecord
    {
        $row = $this->outcomes->getByThread('g/p', 3, 'd1');
        $this->assertNotNull($row);

        return $row;
    }

    /**
     * The newest note on thread d1
     *
     * @return string
     */
    private function lastNote(): string
    {
        $notes = $this->gitlab->notes()['d1'];
        $last  = array_pop($notes);

        return $last['body'] ?? '';
    }

    /**
     * The body of the MR's triage summary note, empty when there is none
     *
     * @return string
     */
    private function summaryBody(): string
    {
        foreach ($this->gitlab->notes() as $notes) {
            foreach ($notes as $note) {
                if (str_contains($note['body'], 'Kelpie triage looked at')) {
                    return $note['body'];
                }
            }
        }

        return '';
    }

    /**
     * Run git for the fixture
     *
     * @param string   $cwd  Where
     * @param string[] $args The arguments
     *
     * @return string stdout
     */
    private function git(string $cwd, array $args): string
    {
        $out = [];
        exec('cd ' . escapeshellarg($cwd) . ' && git ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);

        return implode("\n", $out);
    }
}
