<?php

declare(strict_types=1);

namespace Kelpie\Service\Autofix;

use DateTimeImmutable;
use Kelpie\Autofix\Attribution;
use Kelpie\DataTransferObject\Completion;
use Kelpie\DataTransferObject\DiscussionNote;
use Kelpie\DataTransferObject\SpendCheck;
use Kelpie\DataTransferObject\Thread;
use Kelpie\DataTransferObject\TriageVerdict;
use Kelpie\Enum\ResponseOutcome;
use Kelpie\Enum\TriageClass;
use Kelpie\Enum\TriageStatus;
use Kelpie\GitLab\DiscussionWriter;
use Kelpie\Service\Triage\UsageStampService;
use Psr\Log\LoggerInterface as Logger;

/**
 * Answers a triaged thread: the not-safe path (design section 5) and the resolution comment (section 4)
 *
 * `needs_context` gets a short reply asking for what is missing (a reply on the thread makes it unanswered, so it is triaged again). `needs_human` gets a reply and the `kelpie::needs-you` label on the MR (the other outcome labels and the old `needs-human` come off; `working` stays until the run ends); `not_an_issue` gets a
 * reply; `already_fixed` gets a reply and the thread is resolved only when the code near the finding changed
 * since the review raised it (otherwise the thread stays open). A `fix` verdict is left silent here:
 * once the commit is pushed and the gate passed, `fixed()` replies, and resolves the thread only when
 * asked to, which the caller does only for a thread Kelpie opened (`openedByKelpie()`). `propose()` posts a proposal and leaves the thread open: a diff for a fix, a reason for a
 * dismissal or a deferral. Never pushes.
 *
 * @see \Kelpie\Tests\Service\Autofix\ReplyServiceTest PHPUnit test case
 */
final class ReplyService
{
    private const string MARKER = '<!-- kelpie:';

    private const string CAP_MARKER = '<!-- kelpie:cap-held ';

    /**
     * The end of a fix proposal that waits for a person: propose mode, or push mode when the automatic round will not take it
     */
    private const string BY_REACTION = 'I have not pushed anything. The MR author or a maintainer can react 👍 to have me push it (the gate runs first) or 👎 to drop it.';

    /**
     * The end of a fix proposal the push mode's automatic round will push without asking
     */
    private const string AUTOMATIC = 'I have not pushed this yet, but this project is in push mode: I will push it on my own in the next automatic round, with any other fixes proposed at this commit, once the gate passes. The round can start within seconds, as soon as the MR\'s other threads are answered, and I will reply here with the commit. The MR author or a maintainer can react 👎 before then to drop it. If the round is over its cap, I push nothing, say so here and wait for a 👍.';

    /**
     * Constructor
     *
     * @param Logger             $logger            Logger
     * @param DiscussionWriter   $writer            The GitLab writer
     * @param string             $botUsername       The account that writes Kelpie's replies; only its notes prove a thread is Kelpie's
     * @param ?UsageStampService $usageStampService The usage footer writer; replies carry no footer when none is given
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly DiscussionWriter $writer,
        private readonly string $botUsername,
        private readonly ?UsageStampService $usageStampService = null,
    ) {
    }

    /**
     * Whether Kelpie already answered the thread and nobody has written since
     *
     * @param DiscussionNote[] $notes        The thread's notes, oldest first
     * @param string           $discussionId The discussion ID
     *
     * @return bool
     */
    public function isAnswered(array $notes, string $discussionId): bool
    {
        $marker   = self::MARKER . 'reply thread=' . $discussionId . ' ';
        $answered = false;

        foreach ($notes as $note) {
            if (str_contains($note->body, $marker)) {
                $answered = true;
            } elseif ($answered && !$this->isKelpieBookkeeping($note)) {
                $answered = false; // A new note arrived: the thread is triaged again
            }
        }

        return $answered;
    }

    /**
     * Say once per day that the spend cap is holding this thread's job
     *
     * The notice carries its own marker, never the `reply` one, so it does not make the thread answered: the job stays pending and
     * runs when the cap resets. It is not posted again while the bot's own note for the same day is on the thread (the day is the application's, so near midnight a second notice is possible if the database's day differs; it names no reset time for that reason). Two sweeps of one thread that overlap can both post, since the claim is only taken after the cap check; that duplicate is tolerated, as one job per thread runs at a time.
     *
     * @param string            $project      The project ID or URL-encodable path
     * @param int               $mrIid        The MR IID
     * @param string            $discussionId The discussion ID
     * @param DiscussionNote[]  $notes        The thread's notes, oldest first
     * @param SpendCheck        $spend        The cap that was reached
     * @param DateTimeImmutable $now          Now
     *
     * @return bool Whether a notice was posted now
     */
    public function capNotice(string $project, int $mrIid, string $discussionId, array $notes, SpendCheck $spend, DateTimeImmutable $now): bool
    {
        $marker = self::CAP_MARKER . 'thread=' . $discussionId . ' day=' . $now->format('Y-m-d') . ' -->';
        foreach ($notes as $note) {
            if ($note->author === $this->botUsername && str_contains($note->body, $marker)) {
                return false;
            }
        }

        $body = sprintf(
            "Kelpie spend cap reached: the %s daily cap (\$%.2f of \$%.2f spent today). I have not worked on this thread yet; it stays queued and I will pick it up again when the daily cap resets, which follows the database's day, not a time I can promise here. No action needed.\n\n%s",
            $spend->cap === 'global' ? 'Kelpie-wide' : 'project',
            $spend->spent,
            $spend->limit,
            $marker,
        );

        if ($this->writer->reply($project, $mrIid, $discussionId, $body) === null) {
            return false;
        }

        $this->logger->info('Autofix cap notice posted', ['cap' => $spend->cap, 'discussion_id' => $discussionId, 'mr_iid' => $mrIid]);

        return true;
    }

    /**
     * Whether Kelpie opened the thread: an AI-review finding or a pipeline-log thread whose first note was written by the
     * bot account, and which the bot account has answered
     *
     * Markers are text anyone can type, so both the first note and the marker-bearing reply must be the bot's own. A
     * person's thread, or one that copies the markers under another account, is not Kelpie's.
     *
     * @param DiscussionNote[] $notes        The thread's notes, oldest first
     * @param string           $discussionId The discussion ID
     *
     * @return bool
     */
    public function openedByKelpie(array $notes, string $discussionId): bool
    {
        $first = $notes[0] ?? null;
        if ($first === null || $first->author === '' || $first->author !== $this->botUsername) {
            return false;
        }
        if (!str_contains($first->body, '<!-- ai-review:fp=') && !str_contains($first->body, '<!-- kelpie:pipeline job=')) {
            return false;
        }

        foreach ($notes as $note) {
            if ($note->author === $this->botUsername && str_contains($note->body, self::MARKER . 'reply thread=' . $discussionId . ' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Act on a verdict
     *
     * @param string        $project      The project ID or URL-encodable path
     * @param int           $mrIid        The MR IID
     * @param string        $discussionId The discussion ID
     * @param TriageVerdict $verdict      The verdict
     * @param ?Thread       $thread       The thread, needed to resolve an already-fixed one (without it the thread stays open)
     *
     * @return ResponseOutcome Replied, Silent or Failed
     */
    public function respond(string $project, int $mrIid, string $discussionId, TriageVerdict $verdict, ?Thread $thread = null): ResponseOutcome
    {
        $resolve = $verdict->class === TriageClass::AlreadyFixed && $thread !== null && $this->codeChangedNear($project, $mrIid, $thread);
        $text    = match ($verdict->class) {
            TriageClass::NeedsHuman   => 'needs human** — %s' . "\n\nI did not change any code.",
            TriageClass::NotAnIssue   => 'not an issue** — %s' . "\n\nLeaving this open for the reviewer.",
            TriageClass::AlreadyFixed => 'already fixed** — %s' . ($resolve ? "\n\nResolving this thread; reopen it if I got it wrong." : "\n\nLeaving this open: I could not see the code near it change since the review raised it."),
            TriageClass::Defer        => 'defer** — %s' . "\n\nLeaving this open for the reviewer.",
            TriageClass::NeedsContext => 'needs more context** — %s' . "\n\nReply here with what is missing and I will look at this thread again. I did not change any code.",
            TriageClass::Fix          => null,
        };

        if ($text === null) {
            return ResponseOutcome::Silent;
        }

        // Label first: a failed label leaves the thread unanswered, so the next run tries again.
        if ($verdict->class === TriageClass::NeedsHuman && !$this->writer->changeLabels($project, $mrIid, [TriageStatus::NeedsYou->value], array_values(array_diff(TriageStatus::othersThan(TriageStatus::NeedsYou), [TriageStatus::Working->value])))) {
            return ResponseOutcome::Failed;
        }

        $body = sprintf(
            "Kelpie triage: **%s\n\n<!-- kelpie:reply thread=%s class=%s -->",
            $this->stamped(sprintf($text, $this->clean($verdict->reason)), $verdict->completion, Attribution::Triage),
            $discussionId,
            $verdict->class->value,
        );

        if ($this->writer->reply($project, $mrIid, $discussionId, $body) === null) {
            return ResponseOutcome::Failed;
        }

        $this->logger->info('Autofix reply posted', ['class' => $verdict->class->value, 'discussion_id' => $discussionId, 'mr_iid' => $mrIid]);

        // The reply stays if the resolve fails; its marker stops a second reply on the next run.
        if ($resolve && !$this->writer->resolve($project, $mrIid, $discussionId)) {
            $this->logger->warning('Autofix thread could not be resolved', ['discussion_id' => $discussionId, 'mr_iid' => $mrIid]);
        }

        return ResponseOutcome::Replied;
    }

    /**
     * Say a pushed fix is in the thread, with the commit's full sha linked to it; resolve the thread when told to
     *
     * The caller passes `$resolve` only for a thread Kelpie opened, after the push and the green gate. The reply comes
     * first, and a failed resolve leaves the reply in place.
     *
     * @param string $project      The project ID or URL-encodable path
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The discussion ID
     * @param string $commit       The pushed commit sha
     * @param string $commitUrl    The commit's web URL, empty when unknown
     * @param string $summary      One line on what changed
     * @param bool   $resolve      Whether to resolve the thread after the reply
     * @param string $gate         What the gate did, as a sentence
     *
     * @return ResponseOutcome Replied or Failed
     */
    public function fixed(string $project, int $mrIid, string $discussionId, string $commit, string $commitUrl, string $summary, bool $resolve = false, string $gate = 'phpcs, phpstan and phpunit passed.'): ResponseOutcome
    {
        // The whole sha, so the reply can be matched to the MR's commit list, git log or a pipeline by any part of it
        $sha     = '`' . (preg_replace('/[^0-9a-f]/i', '', $commit) ?? '') . '`';
        $where   = $commitUrl === '' ? $sha : '[' . $sha . '](' . $this->clean($commitUrl) . ')';
        $summary = $this->oneLine($summary);

        $body = sprintf(
            "Fixed: %s — %s\n\nGate: %s %s\n\n<!-- kelpie:reply thread=%s class=%s -->",
            $where,
            $summary === '' ? 'see the commit.' : $summary,
            $this->oneLine($gate),
            $resolve ? 'Resolving this thread; reopen it if I got it wrong.' : 'Leaving this thread open for you to confirm.',
            $discussionId,
            TriageClass::Fix->value,
        );

        if ($this->writer->reply($project, $mrIid, $discussionId, $body) === null) {
            return ResponseOutcome::Failed;
        }

        $this->logger->info('Autofix fix reply posted', ['commit' => $commit, 'discussion_id' => $discussionId, 'mr_iid' => $mrIid]);

        if ($resolve && !$this->writer->resolve($project, $mrIid, $discussionId)) {
            $this->logger->warning('Autofix thread could not be resolved', ['discussion_id' => $discussionId, 'mr_iid' => $mrIid]);
        }

        return ResponseOutcome::Replied;
    }

    /**
     * Post a proposal on the thread: a fix as the diff Kelpie made, a dismissal or a deferral as its reason
     *
     * Nothing is pushed or resolved; the thread stays open for the person.
     *
     * @param string      $project      The project ID or URL-encodable path
     * @param int         $mrIid        The MR IID
     * @param string      $discussionId The discussion ID
     * @param TriageClass $kind         Fix, NotAnIssue (a dismissal) or Defer
     * @param string      $headSha      The head the proposal was made at
     * @param string      $text         The summary of the fix, or the reason
     * @param string      $diff         The diff git wrote, for a fix
     * @param ?Completion $completion   The model call behind the proposal, for the usage footer
     * @param ?Completion $earlier      A call made before it for the same reply (triage), added to the footer
     * @param Attribution $agent        The agent the footer names, the one that made `$completion`
     * @param bool        $automatic    Whether the push mode's automatic round will push this fix without a 👍
     *
     * @return ?int The new note's ID, null when the reply failed or the kind is not a proposal
     */
    public function propose(string $project, int $mrIid, string $discussionId, TriageClass $kind, string $headSha, string $text, string $diff = '', ?Completion $completion = null, ?Completion $earlier = null, Attribution $agent = Attribution::Propose, bool $automatic = false): ?int
    {
        $text = $this->oneLine($text);
        $text = $text === '' ? 'no reason given.' : $text;
        $head = '`' . mb_substr($headSha, 0, 12) . '`';

        $lead = match ($kind) {
            TriageClass::Fix   => 'Kelpie proposes this change, which applies cleanly to ' . $head . ': ' . $text . "\n\n" . $this->fenced($diff, 'diff') . "\n\n" . ($automatic ? self::AUTOMATIC : self::BY_REACTION),
            TriageClass::NotAnIssue => 'Kelpie proposes dismissing this: ' . $text . "\n\nI have not resolved the thread; that is yours to do.",
            TriageClass::Defer => 'Kelpie proposes deferring this: ' . $text . "\n\nI have not resolved the thread; that is yours to do.",
            default            => null,
        };

        if ($lead === null) {
            return null;
        }

        $body = sprintf("%s\n\n<!-- kelpie:reply thread=%s class=%s head=%s -->", $this->stamped($lead, $this->usageStampService?->sum($earlier, $completion) ?? $completion, $agent), $discussionId, $kind->value, $headSha);
        $note = $this->writer->reply($project, $mrIid, $discussionId, $body);
        if ($note !== null) {
            $this->logger->info('Autofix proposal posted', ['class' => $kind->value, 'discussion_id' => $discussionId, 'mr_iid' => $mrIid]);
        }

        return $note;
    }

    /**
     * Say something about a proposal in its thread: it was declined, went stale, or could not be applied
     *
     * @param string $project      The project ID or URL-encodable path
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The discussion ID
     * @param string $text         What to say, one paragraph
     * @param string $kind         A word for the marker: declined, stale or failed
     *
     * @return bool Whether the reply was posted
     */
    public function notice(string $project, int $mrIid, string $discussionId, string $text, string $kind): bool
    {
        $body = sprintf("%s\n\n<!-- kelpie:reply thread=%s class=%s -->", $this->clean($text), $discussionId, $kind);

        return $this->writer->reply($project, $mrIid, $discussionId, $body) !== null;
    }

    /**
     * A text with the usage footer under it, when there is a writer and a model call
     *
     * @param string      $text       The text
     * @param ?Completion $completion The model call behind it
     * @param Attribution $agent      The agent that made the call, named in the footer
     *
     * @return string
     */
    private function stamped(string $text, ?Completion $completion, Attribution $agent): string
    {
        if ($this->usageStampService === null || $completion === null) {
            return $text;
        }

        return $text . "\n\n" . $agent->footer($this->usageStampService->line($completion));
    }

    /**
     * Whether a note is Kelpie's own bookkeeping (claims, releases, replies, cap notices) rather than someone writing to it
     *
     * A cap notice only counts when the bot account wrote it; anyone else typing its marker has written a note.
     *
     * @param DiscussionNote $note The note
     *
     * @return bool
     */
    private function isKelpieBookkeeping(DiscussionNote $note): bool
    {
        if (str_contains($note->body, self::CAP_MARKER)) {
            return $note->author === $this->botUsername;
        }

        return str_contains($note->body, self::MARKER);
    }

    /**
     * Whether the code near the finding changed between the review that raised it and the MR's head
     *
     * False when that cannot be shown: the thread was not opened by the bot account (a person's thread is never
     * resolved), no file, line or review sha on it, an unreadable MR or comparison.
     *
     * @param string $project The project ID or URL-encodable path
     * @param int    $mrIid   The MR IID
     * @param Thread $thread  The thread
     *
     * @return bool
     */
    private function codeChangedNear(string $project, int $mrIid, Thread $thread): bool
    {
        if ($thread->author !== $this->botUsername || $thread->filePath === null || $thread->line === null || preg_match('~ai-review:fp=[0-9a-f]+ sha=([0-9a-f]+)~', $thread->body, $m) !== 1) {
            return false;
        }

        $head = $this->writer->headSha($project, $mrIid);
        if ($head === null) {
            return false;
        }
        if ($head === $m[1]) {
            return false;
        }

        $files = $this->writer->compare($project, $m[1], $head);
        if ($files === null) {
            return false;
        }

        $lines = new DiffLineService($this->logger);
        foreach ($files as $file) {
            if (($file['old_path'] === $thread->filePath || $file['new_path'] === $thread->filePath) && $lines->touches($file['diff'], $thread->line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Code in a fence long enough that the text cannot close it, byte for byte (a diff must still apply)
     *
     * @param string $code     The text
     * @param string $language The fence language
     *
     * @return string
     */
    private function fenced(string $code, string $language): string
    {
        $longest = 0;
        if (preg_match_all('/`+/', $code, $runs) > 0) {
            foreach ($runs[0] as $run) {
                $longest = max($longest, strlen($run));
            }
        }
        $fence = str_repeat('`', max(3, $longest + 1));

        return $fence . $language . "\n" . rtrim($code) . "\n" . $fence;
    }

    /**
     * One cleaned line, at most 200 characters, ending in a full stop
     *
     * @param string $text Model text
     *
     * @return string
     */
    private function oneLine(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/', ' ', $this->clean($text)));
        if (mb_strlen($line) > 200) {
            $line = rtrim(mb_substr($line, 0, 199)) . '…';
        }

        return $line === '' || str_ends_with($line, '.') || str_ends_with($line, '…') ? $line : $line . '.';
    }

    /**
     * Make model text safe to echo into a note: no hidden markers, no mentions
     *
     * @param string $reason The model's reason
     *
     * @return string
     */
    private function clean(string $reason): string
    {
        return str_replace(['<!--', '-->', '@'], ['', '', "@\u{200B}"], $reason);
    }
}
