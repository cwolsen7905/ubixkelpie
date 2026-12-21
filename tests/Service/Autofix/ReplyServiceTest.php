<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Autofix;

use DateTimeImmutable;
use Kelpie\DataTransferObject\Completion;
use Kelpie\DataTransferObject\DiscussionNote;
use Kelpie\DataTransferObject\SpendCheck;
use Kelpie\DataTransferObject\Thread;
use Kelpie\DataTransferObject\TriageVerdict;
use Kelpie\Enum\ResponseOutcome;
use Kelpie\Enum\TriageClass;
use Kelpie\Service\Autofix\ReplyService;
use Kelpie\Service\Triage\UsageStampService;
use Kelpie\Tests\GitLab\FakeGitlab;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Autofix\ReplyService
 *
 * What must hold:
 * - needs_human replies and labels the MR; not_an_issue replies without a label
 * - already_fixed replies and then resolves the thread only when the code near the finding changed since the review; otherwise the thread stays open; if the resolve fails the reply stays
 * - fix is silent here; fixed() replies with the commit link, leaves the thread open, and resolves it only when told to
 * - Only a thread an AI-review finding or a pipeline log opened, written and answered by the bot account itself, counts as Kelpie's; a person typing both markers does not
 * - Model text cannot plant a Kelpie marker or a mention
 * - A thread is answered once, until someone writes in it again
 *
 * @coversDefaultClass \Kelpie\Service\Autofix\ReplyService
 */
final class ReplyServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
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
        $this->testClassFollowingUbixStandards(ReplyService::class);
    }

    /**
     * A needs_human verdict gets a reply and the label
     *
     * @return void
     */
    public function testNeedsHumanRepliesAndLabels(): void
    {
        $this->gitlab->note('d1', 'Redesign this?');

        $outcome = $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::NeedsHuman, 'Design call.'));

        $this->assertSame(ResponseOutcome::Replied, $outcome);
        $this->assertSame(['kelpie::needs-you'], $this->gitlab->labels());
        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString('**needs human** — Design call.', $body);
        $this->assertStringContainsString('I did not change any code.', $body);
        $this->assertStringContainsString('<!-- kelpie:reply thread=d1 class=needs_human -->', $body);
    }

    /**
     * The needs-you label replaces the old needs-human one and any other outcome, keeps the working claim and other labels
     *
     * @return void
     */
    public function testNeedsYouReplacesOtherOutcomeLabels(): void
    {
        $this->gitlab->note('d1', 'Redesign this?');
        $this->gitlab->withLabels(['bug', 'kelpie::working', 'kelpie::pushed', 'kelpie::proposed', 'kelpie::needs-human', 'triage: needs you']);

        $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::NeedsHuman, 'Design call.'));

        $this->assertSame(['bug', 'kelpie::working', 'kelpie::needs-you'], $this->gitlab->labels());
    }

    /**
     * A not_an_issue verdict gets a reply and no label
     *
     * @return void
     */
    public function testNotAnIssueRepliesWithoutLabel(): void
    {
        $this->gitlab->note('d1', 'Nit.');

        $outcome = $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::NotAnIssue, 'It is a preference.'));

        $this->assertSame(ResponseOutcome::Replied, $outcome);
        $this->assertSame([], $this->gitlab->labels());
        $this->assertStringContainsString('Leaving this open for the reviewer.', $this->gitlab->notes()['d1'][1]['body']);
    }

    /**
     * Needs-context asks what is missing, changes no label, and a person's reply makes the thread unanswered again
     *
     * @return void
     */
    public function testNeedsContextAsksAndIsAnsweredUntilAReply(): void
    {
        $this->gitlab->note('d1', 'Fix this.');

        $outcome = $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::NeedsContext, 'Which file do you mean?'));

        $this->assertSame(ResponseOutcome::Replied, $outcome);
        $this->assertSame([], $this->gitlab->labels());
        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString('needs more context', $body);
        $this->assertStringContainsString('Which file do you mean?', $body);
        $this->assertStringContainsString('<!-- kelpie:reply thread=d1 class=needs_context -->', $body);

        $now   = new DateTimeImmutable();
        $reply = new DiscussionNote(2, $body, 'kelpie-bot', $now);
        $this->assertTrue($this->service()->isAnswered([new DiscussionNote(1, 'Fix this.', 'alice', $now), $reply], 'd1'));
        $this->assertFalse($this->service()->isAnswered([new DiscussionNote(1, 'Fix this.', 'alice', $now), $reply, new DiscussionNote(3, 'The login form.', 'alice', $now)], 'd1'));
    }

    /**
     * A fix verdict stays silent in respond()
     *
     * @return void
     */
    public function testFixVerdictIsSilent(): void
    {
        $this->gitlab->note('d1', 'Typo.');

        $this->assertSame(ResponseOutcome::Silent, $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::Fix, 'ok')));

        $this->assertCount(1, $this->gitlab->notes()['d1']);
        $this->assertSame([], $this->gitlab->labels());
        $this->assertSame([], $this->gitlab->resolved());
    }

    /**
     * An already_fixed verdict whose finding's code changed since the review replies, then resolves
     *
     * @return void
     */
    public function testAlreadyFixedRepliesAndResolves(): void
    {
        $this->gitlab->note('d1', 'Typo.');
        $this->gitlab->compareDiffs([['diff' => "@@ -1,2 +1,2 @@\n-old\n+new\n keep\n", 'new_path' => 'a.txt', 'old_path' => 'a.txt']]);

        $outcome = $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::AlreadyFixed, 'Fixed in a1b2c3d already.'), $this->finding());

        $this->assertSame(ResponseOutcome::Replied, $outcome);
        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString('**already fixed** — Fixed in a1b2c3d already.', $body);
        $this->assertStringContainsString('<!-- kelpie:reply thread=d1 class=already_fixed -->', $body);
        $this->assertSame(['d1'], $this->gitlab->resolved());
        $this->assertSame([], $this->gitlab->labels());
        $requests = $this->gitlab->requests();
        $this->assertLessThan(array_search('PUT /projects/1/merge_requests/3/discussions/d1', $requests, true), array_search('POST /projects/1/merge_requests/3/discussions/d1/notes', $requests, true));
    }

    /**
     * Already fixed, but nothing near the finding changed, or that cannot be shown: replied, left open
     *
     * @return void
     */
    public function testAlreadyFixedStaysOpenWithoutAChangeNearTheFinding(): void
    {
        $this->gitlab->note('d1', 'Typo.');
        $verdict = new TriageVerdict(TriageClass::AlreadyFixed, 'r');
        $far     = [['diff' => "@@ -40,2 +40,2 @@\n-old\n+new\n keep\n", 'new_path' => 'a.txt', 'old_path' => 'a.txt']];
        $other   = [['diff' => "@@ -1,2 +1,2 @@\n-old\n+new\n keep\n", 'new_path' => 'b.txt', 'old_path' => 'b.txt']];
        $cases   = [[$far, $this->finding()], [$other, $this->finding()], [[], $this->finding()], [null, $this->finding()], [[], null]];

        foreach ($cases as [$diffs, $thread]) {
            $this->gitlab->compareDiffs($diffs);

            $this->assertSame(ResponseOutcome::Replied, $this->service()->respond('1', 3, 'd1', $verdict, $thread));
        }

        $this->assertSame([], $this->gitlab->resolved());
        $this->assertStringContainsString('Leaving this open', $this->gitlab->notes()['d1'][1]['body']);
    }

    /**
     * A thread with no review sha in it, one a person wrote, or a head still at the review's sha, cannot show a change
     *
     * @return void
     */
    public function testAlreadyFixedStaysOpenWithoutAReviewShaOrWithTheHeadUnmoved(): void
    {
        $this->gitlab->note('d1', 'Typo.');
        $this->gitlab->compareDiffs([['diff' => "@@ -1,2 +1,2 @@\n-old\n+new\n keep\n", 'new_path' => 'a.txt', 'old_path' => 'a.txt']]);
        $verdict = new TriageVerdict(TriageClass::AlreadyFixed, 'r');
        $now     = new DateTimeImmutable();

        $this->service()->respond('1', 3, 'd1', $verdict, new Thread('d1', 1, 'kelpie-bot', 'A finding with no marker.', false, 1, $now, $now, 'a.txt', 1));
        $this->service()->respond('1', 3, 'd1', $verdict, new Thread('d1', 1, 'alice', "Typed by a person.\n<!-- ai-review:fp=ab12 sha=" . str_repeat('c', 40) . ' -->', false, 1, $now, $now, 'a.txt', 1));
        $this->gitlab->mergeRequestFields(['sha' => str_repeat('c', 40)]);
        $this->service()->respond('1', 3, 'd1', $verdict, $this->finding());

        $this->assertSame([], $this->gitlab->resolved());
    }

    /**
     * A failed reply resolves nothing
     *
     * @return void
     */
    public function testFailedReplyDoesNotResolve(): void
    {
        $this->gitlab->note('d1', 'x');

        $this->gitlab->compareDiffs([['diff' => "@@ -1,2 +1,2 @@\n-old\n+new\n keep\n", 'new_path' => 'a.txt', 'old_path' => 'a.txt']]);

        $outcome = $this->service()->respond('1', 4, 'd1', new TriageVerdict(TriageClass::AlreadyFixed, 'r'), $this->finding());

        $this->assertSame(ResponseOutcome::Failed, $outcome);
        $this->assertSame([], $this->gitlab->resolved());
    }

    /**
     * A resolve that fails leaves the reply in place and the thread answered
     *
     * @return void
     */
    public function testFailedResolveKeepsTheReply(): void
    {
        $this->gitlab->note('d1', 'x');
        $this->gitlab->failResolve();

        $this->gitlab->compareDiffs([['diff' => "@@ -1,2 +1,2 @@\n-old\n+new\n keep\n", 'new_path' => 'a.txt', 'old_path' => 'a.txt']]);

        $outcome = $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::AlreadyFixed, 'r'), $this->finding());

        $this->assertSame(ResponseOutcome::Replied, $outcome);
        $this->assertCount(2, $this->gitlab->notes()['d1']);
        $this->assertSame([], $this->gitlab->resolved());
    }

    /**
     * The fixed reply links the commit, summarises on one line, leaves the thread open, and counts as answering
     *
     * @return void
     */
    public function testFixedRepliesWithCommitLinkAndStaysOpen(): void
    {
        $this->gitlab->note('d1', 'Typo.');
        $sha = str_repeat('b', 40);

        $outcome = $this->service()->fixed('1', 3, 'd1', $sha, 'https://gitlab.test/g/p/-/commit/' . $sha, "Rename\nthe var <!-- kelpie:claim --> @bob");

        $this->assertSame(ResponseOutcome::Replied, $outcome);
        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringStartsWith('Fixed: [`' . $sha . '`](https://gitlab.test/g/p/-/commit/' . $sha . ') — Rename the var', $body);
        $this->assertStringContainsString('Leaving this thread open for you to confirm.', $body);
        $this->assertStringNotContainsString('@bob', $body);
        $this->assertSame(1, substr_count($body, '<!--'));
        $this->assertStringContainsString('<!-- kelpie:reply thread=d1 class=fix -->', $body);
        $this->assertSame([], $this->gitlab->resolved());
        $this->assertTrue($this->service()->isAnswered([new DiscussionNote(1, 'Typo.', 'alice', new DateTimeImmutable()), new DiscussionNote(2, $body, 'kelpie-bot', new DateTimeImmutable())], 'd1'));
    }

    /**
     * Told to resolve, fixed() replies first and then resolves; if the resolve fails the reply stays
     *
     * @return void
     */
    public function testFixedResolvesWhenToldTo(): void
    {
        $this->gitlab->note('d1', 'Finding.');

        $this->assertSame(ResponseOutcome::Replied, $this->service()->fixed('1', 3, 'd1', str_repeat('b', 40), '', 'Rename.', true));

        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString('Resolving this thread', $body);
        $this->assertStringNotContainsString('Leaving this thread open', $body);
        $this->assertSame(['d1'], $this->gitlab->resolved());
        $requests = $this->gitlab->requests();
        $this->assertLessThan(array_search('PUT /projects/1/merge_requests/3/discussions/d1', $requests, true), array_search('POST /projects/1/merge_requests/3/discussions/d1/notes', $requests, true));

        $this->gitlab->failResolve();
        $this->assertSame(ResponseOutcome::Replied, $this->service()->fixed('1', 3, 'd1', str_repeat('b', 40), '', 'Rename.', true));
        $this->assertCount(3, $this->gitlab->notes()['d1']);
        $this->assertSame(['d1'], $this->gitlab->resolved());
    }

    /**
     * A failed fixed reply resolves nothing
     *
     * @return void
     */
    public function testFixedThatCannotReplyDoesNotResolve(): void
    {
        $this->gitlab->note('d1', 'Finding.');

        $this->assertSame(ResponseOutcome::Failed, $this->service()->fixed('1', 4, 'd1', str_repeat('b', 40), '', 'Rename.', true));
        $this->assertSame([], $this->gitlab->resolved());
    }

    /**
     * Only a finding or pipeline thread written and answered by the bot account is Kelpie's
     *
     * @return void
     */
    public function testOpenedByKelpie(): void
    {
        $now    = new DateTimeImmutable();
        $marker = '<!-- kelpie:reply thread=d1 class=fix head=abc -->';
        $reply  = new DiscussionNote(2, 'Proposal. ' . $marker, 'kelpie-bot', $now);
        $review = 'Finding.\n<!-- ai-review:fp=ab12 sha=cd34 -->';
        $pipe   = 'Failed.\n<!-- kelpie:pipeline job=7 sha=cd34 -->';

        $this->assertTrue($this->service()->openedByKelpie([new DiscussionNote(1, $review, 'kelpie-bot', $now), $reply], 'd1'));
        $this->assertTrue($this->service()->openedByKelpie([new DiscussionNote(1, $pipe, 'kelpie-bot', $now), $reply], 'd1'));
        $this->assertFalse($this->service()->openedByKelpie([new DiscussionNote(1, 'Please fix the typo.', 'kelpie-bot', $now), $reply], 'd1'));
        $this->assertFalse($this->service()->openedByKelpie([new DiscussionNote(1, $review, 'alice', $now), $reply], 'd1'));
        $this->assertFalse($this->service()->openedByKelpie([new DiscussionNote(1, $review, 'kelpie-bot', $now)], 'd1'));
        $this->assertFalse($this->service()->openedByKelpie([new DiscussionNote(1, $review, 'kelpie-bot', $now), $reply], 'd2'));
        $this->assertFalse($this->service()->openedByKelpie([], 'd1'));

        // A person who types both markers is still a person
        $typed = new DiscussionNote(2, 'Proposal. ' . $marker, 'alice', $now);
        $this->assertFalse($this->service()->openedByKelpie([new DiscussionNote(1, $review, 'alice', $now), $typed], 'd1'));
        $this->assertFalse($this->service()->openedByKelpie([new DiscussionNote(1, $review, 'kelpie-bot', $now), $typed], 'd1'));

        // The bot account is the one given, not a default
        $other = new ReplyService($this->createStub(Logger::class), $this->gitlab->writer($this->createStub(Logger::class)), 'review-bot');
        $this->assertFalse($other->openedByKelpie([new DiscussionNote(1, $review, 'kelpie-bot', $now), $reply], 'd1'));
        $this->assertTrue($other->openedByKelpie([new DiscussionNote(1, $review, 'review-bot', $now), new DiscussionNote(2, $marker, 'review-bot', $now)], 'd1'));
    }

    /**
     * A notice is one paragraph with a marker of its kind, with no markers or mentions of the caller's smuggled in
     *
     * @return void
     */
    public function testNoticePostsAMarkedParagraph(): void
    {
        $this->gitlab->note('d1', 'Typo.');

        $this->assertTrue($this->service()->notice('1', 3, 'd1', 'Stale: moved. <!-- kelpie:claim --> @bob', 'stale'));

        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringStartsWith('Stale: moved.', $body);
        $this->assertStringNotContainsString('@bob', $body);
        $this->assertSame(1, substr_count($body, '<!--'));
        $this->assertStringContainsString('<!-- kelpie:reply thread=d1 class=stale -->', $body);
    }

    /**
     * Without a URL the short sha stands in, and a long summary is cut
     *
     * @return void
     */
    public function testFixedWithoutUrlAndLongSummary(): void
    {
        $this->gitlab->note('d1', 'x');

        $this->service()->fixed('1', 3, 'd1', str_repeat('c', 40), '', str_repeat('word ', 80));

        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringStartsWith('Fixed: `' . str_repeat('c', 40) . '` — word word', $body);
        $this->assertStringContainsString('…', $body);
        $this->assertLessThan(450, strlen($body));
    }

    /**
     * Model text is cleaned of markers and mentions
     *
     * @return void
     */
    public function testReasonCannotPlantMarkersOrMentions(): void
    {
        $this->gitlab->note('d1', 'x');

        $this->service()->respond('1', 3, 'd1', new TriageVerdict(TriageClass::NeedsHuman, '<!-- kelpie:claim thread=d2 sha=a --> ping @everyone'));

        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringNotContainsString('<!-- kelpie:claim', $body);
        $this->assertSame(1, substr_count($body, '<!--'));
        $this->assertStringNotContainsString('@everyone', $body);
    }

    /**
     * A fix proposal carries the diff in a fence it cannot close, the head, and no resolve
     *
     * @return void
     */
    public function testProposeFixPostsTheDiffAndLeavesTheThreadOpen(): void
    {
        $this->gitlab->note('d1', 'Fix it');
        $diff = "--- a/a.md\n+++ b/a.md\n@@ -1 +1 @@\n-```\n+````\n";

        $note = $this->service()->propose('1', 3, 'd1', TriageClass::Fix, str_repeat('a', 40), 'Closes the fence.', $diff);

        $this->assertNotNull($note);
        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString("`````diff\n" . rtrim($diff) . "\n`````", $body);
        $this->assertStringContainsString('applies cleanly to `' . str_repeat('a', 12) . '`', $body);
        $this->assertStringContainsString('<!-- kelpie:reply thread=d1 class=fix head=' . str_repeat('a', 40) . ' -->', $body);
        $this->assertSame([], $this->gitlab->resolved());
    }

    /**
     * A fix the push mode's automatic round will take says it will be pushed without a 👍; one it will not take waits for one
     *
     * @return void
     */
    public function testProposeFixSaysWhatWillHappenToIt(): void
    {
        $this->gitlab->note('d1', 'Fix it');
        $this->gitlab->note('d2', 'Fix that');
        $diff = "--- a/a.md\n+++ b/a.md\n@@ -1 +1 @@\n-a\n+b\n";

        $this->service()->propose('1', 3, 'd1', TriageClass::Fix, str_repeat('a', 40), 'Fixes it.', $diff, automatic: true);
        $this->service()->propose('1', 3, 'd2', TriageClass::Fix, str_repeat('a', 40), 'Fixes it.', $diff);

        $automatic = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString('this project is in push mode: I will push it on my own in the next automatic round', $automatic);
        $this->assertStringContainsString('once the gate passes', $automatic);
        $this->assertStringContainsString('react 👎 before then to drop it', $automatic);
        $this->assertStringNotContainsString('I have not pushed anything.', $automatic);
        $this->assertStringNotContainsString('react 👍 to have me push it', $automatic);

        $waiting = $this->gitlab->notes()['d2'][1]['body'];
        $this->assertStringContainsString('I have not pushed anything. The MR author or a maintainer can react 👍 to have me push it (the gate runs first) or 👎 to drop it.', $waiting);
        $this->assertStringNotContainsString('automatic round', $waiting);
    }

    /**
     * A proposal's usage footer names the build that wrote it, from `APP_VERSION`, like every other note
     *
     * @return void
     */
    public function testProposalFooterNamesTheBuild(): void
    {
        $this->gitlab->note('d1', 'Fix it');
        $logger  = $this->createStub(Logger::class);
        $service = new ReplyService($logger, $this->gitlab->writer($logger), 'kelpie-bot', new UsageStampService($logger));
        $before  = getenv('APP_VERSION');
        putenv('APP_VERSION=1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b');

        try {
            $service->propose('1', 3, 'd1', TriageClass::Fix, str_repeat('a', 40), 'Fixes it.', "-a\n+b\n", new Completion('{}', 'openai/gpt-5.5', 100, 20, 0.01));
        } finally {
            putenv($before === false ? 'APP_VERSION' : 'APP_VERSION=' . $before);
        }

        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString('_Kelpie 1a2b3c4 · agent `propose-model` · model `openai/gpt-5.5`', $body);
        $this->assertStringNotContainsString('unknown build', $body);
    }

    /**
     * A dismissal and a deferral give the reason and say the thread is the person's to resolve
     *
     * @return void
     */
    public function testProposeDismissalAndDeferralGiveTheReason(): void
    {
        $this->gitlab->note('d1', 'x');
        $service = $this->service();

        $service->propose('1', 3, 'd1', TriageClass::NotAnIssue, str_repeat('b', 40), 'The code is right @bob.');
        $service->propose('1', 3, 'd1', TriageClass::Defer, str_repeat('b', 40), 'Later.');

        $bodies = array_column($this->gitlab->notes()['d1'], 'body');
        $this->assertStringContainsString('Kelpie proposes dismissing this: The code is right @', $bodies[1]);
        $this->assertStringNotContainsString('@bob', $bodies[1]);
        $this->assertStringContainsString('Kelpie proposes deferring this: Later.', $bodies[2]);
        $this->assertStringContainsString('that is yours to do', $bodies[2]);
        $this->assertSame([], $this->gitlab->resolved());
    }

    /**
     * Only a fix, a dismissal or a deferral is a proposal
     *
     * @return void
     */
    public function testProposeRefusesOtherClasses(): void
    {
        $this->gitlab->note('d1', 'x');

        $this->assertNull($this->service()->propose('1', 3, 'd1', TriageClass::NeedsHuman, str_repeat('a', 40), 'r'));
        $this->assertCount(1, $this->gitlab->notes()['d1']);
    }

    /**
     * A reply that GitLab refuses is no proposal
     *
     * @return void
     */
    public function testProposeFailureIsNull(): void
    {
        $this->assertNull($this->service()->propose('1', 4, 'nope', TriageClass::Defer, str_repeat('a', 40), 'r'));
    }

    /**
     * A failed label leaves the thread unanswered
     *
     * @return void
     */
    public function testFailedLabelPostsNoReply(): void
    {
        // The fake only knows MR 3; MR 4 has no label endpoint, so the label fails.
        $this->gitlab->note('d1', 'x');

        $outcome = $this->service()->respond('1', 4, 'd1', new TriageVerdict(TriageClass::NeedsHuman, 'r'));

        $this->assertSame(ResponseOutcome::Failed, $outcome);
        $this->assertCount(1, $this->gitlab->notes()['d1']);
    }

    /**
     * Answered until a new note arrives
     *
     * @return void
     */
    public function testAnsweredUntilNewNote(): void
    {
        $now     = new DateTimeImmutable();
        $reply   = new DiscussionNote(2, "r\n<!-- kelpie:reply thread=d1 class=needs_human -->", 'kelpie-bot', $now);
        $claim   = new DiscussionNote(3, '<!-- kelpie:release thread=d1 sha=a -->', 'kelpie-bot', $now);
        $human   = new DiscussionNote(4, 'But why?', 'alice', $now);
        $first   = new DiscussionNote(1, 'Redesign?', 'alice', $now);
        $service = $this->service();

        $this->assertFalse($service->isAnswered([$first], 'd1'));
        $this->assertTrue($service->isAnswered([$first, $reply, $claim], 'd1'));
        $this->assertFalse($service->isAnswered([$first, $reply, $claim, $human], 'd1'));
        $this->assertFalse($service->isAnswered([$first, $reply], 'd2'));
    }

    /**
     * A cap notice is posted once a day, carries no reply marker, and never answers the thread
     *
     * @return void
     */
    public function testCapNoticeIsPostedOncePerDayAndDoesNotAnswerTheThread(): void
    {
        $this->gitlab->note('d1', 'Please fix.');
        $service = $this->service();
        $now     = new DateTimeImmutable('2026-11-05 10:00:00 UTC');
        $spend   = new SpendCheck('project', 2.5, 2.0);

        $this->assertTrue($service->capNotice('1', 3, 'd1', $this->notes('d1'), $spend, $now));
        $this->assertFalse($service->capNotice('1', 3, 'd1', $this->notes('d1'), $spend, $now->modify('+3 hours')));
        $this->assertCount(2, $this->gitlab->notes()['d1']);

        $body = $this->gitlab->notes()['d1'][1]['body'];
        $this->assertStringContainsString('spend cap reached', $body);
        $this->assertStringContainsString('project daily cap', $body);
        $this->assertStringContainsString('when the daily cap resets', $body);
        $this->assertStringNotContainsString('kelpie:reply', $body);
        $this->assertFalse($service->isAnswered($this->notes('d1'), 'd1'));

        $this->assertTrue($service->capNotice('1', 3, 'd1', $this->notes('d1'), $spend, $now->modify('+1 day')), 'a new day is a new window');
    }

    /**
     * The cap notice does not reopen an answered thread, but a human note after it, even one copying its marker, does
     *
     * @return void
     */
    public function testCapNoticeIsNotAHumanReplyButAHumanNoteIs(): void
    {
        $now     = new DateTimeImmutable();
        $reply   = new DiscussionNote(2, "r\n<!-- kelpie:reply thread=d1 class=needs_human -->", 'kelpie-bot', $now);
        $cap     = new DiscussionNote(3, "cap\n<!-- kelpie:cap-held thread=d1 day=2026-11-05 -->", 'kelpie-bot', $now);
        $human   = new DiscussionNote(4, 'But why?', 'alice', $now);
        $copy    = new DiscussionNote(5, '<!-- kelpie:cap-held thread=d1 day=2026-11-05 -->', 'alice', $now);
        $service = $this->service();

        $this->assertTrue($service->isAnswered([$reply, $cap], 'd1'));
        $this->assertFalse($service->isAnswered([$reply, $cap, $human], 'd1'));
        $this->assertFalse($service->isAnswered([$reply, $copy], 'd1'));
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

    /**
     * An AI-review finding on a.txt line 1, raised at a commit that is not the MR's head
     *
     * @return Thread
     */
    private function finding(): Thread
    {
        $now = new DateTimeImmutable();

        return new Thread('d1', 1, 'kelpie-bot', "Finding.\n<!-- ai-review:fp=ab12 sha=" . str_repeat('c', 40) . ' -->', false, 1, $now, $now, 'a.txt', 1);
    }

    /**
     * The fake's notes on a thread, as DTOs
     *
     * @param string $discussionId The discussion
     *
     * @return DiscussionNote[]
     */
    private function notes(string $discussionId): array
    {
        $notes = [];
        foreach ($this->gitlab->notes()[$discussionId] ?? [] as $note) {
            $notes[] = new DiscussionNote($note['id'], $note['body'], $note['author'], new DateTimeImmutable());
        }

        return $notes;
    }

    /**
     * @return ReplyService
     */
    private function service(): ReplyService
    {
        $logger = $this->createStub(Logger::class);

        return new ReplyService($logger, $this->gitlab->writer($logger), 'kelpie-bot');
    }
}
