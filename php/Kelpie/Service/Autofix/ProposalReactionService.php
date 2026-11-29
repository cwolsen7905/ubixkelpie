<?php

declare(strict_types=1);

namespace Kelpie\Service\Autofix;

use Kelpie\Enum\ProjectMode;
use Kelpie\Enum\ThreadOutcome;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeReaderInterface as ThreadOutcomeReader;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeWriterInterface as ThreadOutcomeWriter;
use Kelpie\Service\Project\ProjectModeService;
use Psr\Log\LoggerInterface as Logger;

/**
 * Acts on a thumbs-up or thumbs-down that the webhook accepted for one of Kelpie's proposals
 *
 * The webhook has already checked who reacted. Here the proposal is read again: it must still be
 * `proposed`. A thumbs-up hands the stored edits to the push round as a round of one, which holds them to the
 * same rules as any push (files the MR changes, a moved head, the gate, one commit, never forced). A
 * thumbs-down only marks the proposal declined and leaves the thread open.
 *
 * @see \Kelpie\Tests\Service\Autofix\ProposalReactionServiceTest PHPUnit test case
 */
final class ProposalReactionService
{
    /**
     * Constructor
     *
     * @param Logger              $logger   Logger
     * @param ReplyService        $replies  Posts the replies
     * @param PushRoundService    $round    Pushes the fix
     * @param ThreadOutcomeReader $reader   The record of what Kelpie proposed
     * @param ThreadOutcomeWriter $outcomes Where the proposal's fate is written
     * @param StoredEditsService  $stored   Reads the edits a proposal stored
     * @param ProjectModeService  $modes    What Kelpie may do on the project: a push needs `push`
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly ReplyService $replies,
        private readonly PushRoundService $round,
        private readonly ThreadOutcomeReader $reader,
        private readonly ThreadOutcomeWriter $outcomes,
        private readonly StoredEditsService $stored,
        private readonly ProjectModeService $modes,
    ) {
    }

    /**
     * Act on one reaction
     *
     * @param string $project      The project ID
     * @param string $projectPath  The project path with namespace
     * @param int    $mrIid        The MR IID
     * @param string $discussionId The thread
     * @param bool   $apply        True for a thumbs-up, false for a thumbs-down
     * @param int    $jobId        The job this runs under
     *
     * @return ?string Null when handled (even if refused with a reply); why, when the worker should try again
     */
    public function run(string $project, string $projectPath, int $mrIid, string $discussionId, bool $apply, int $jobId): ?string
    {
        $row = $this->reader->getByThread($projectPath, $mrIid, $discussionId);
        if ($row === null) {
            $this->logger->info('Proposal reaction: nothing open to act on', ['discussion_id' => $discussionId, 'mr_iid' => $mrIid]);

            return null;
        }
        if ($row->outcome !== ThreadOutcome::Proposed) {
            $this->logger->info('Proposal reaction: the proposal is no longer open', ['discussion_id' => $discussionId, 'mr_iid' => $mrIid, 'outcome' => $row->outcome->value]);
            $this->replies->notice($project, $mrIid, $discussionId, $this->notOpen($row->outcome, $apply), 'stale');

            return null;
        }
        if ($apply && $row->editsJson === '') {
            $this->replies->notice($project, $mrIid, $discussionId, 'I saw your 👍, but this proposal has no edits to apply, so I changed nothing. Reply with `Triage: <what to do>` to have me look again.', 'stale');

            return null;
        }

        if (!$apply) {
            $this->outcomes->setOutcome($projectPath, $mrIid, $discussionId, ThreadOutcome::Declined);
            $this->replies->notice($project, $mrIid, $discussionId, 'Understood, I have dropped this proposal and changed nothing. The thread is still open; reply with `Triage: <what to do instead>` to have me look again.', 'declined');

            return null;
        }

        // A person's thumbs-up on this one proposal is their go-ahead for it, so propose mode pushes it too (push mode
        // also pushes rounds without asking). Only a project that is off, or has no row, refuses. Checked here, next
        // to the push, whatever the job says; the webhook has already checked the reactor is the author or a maintainer.
        if (!$this->modes->allows($projectPath, ProjectMode::Propose)) {
            $this->logger->info('Proposal reaction: project is off, nothing pushed', ['project' => $projectPath, 'mr_iid' => $mrIid]);
            $this->replies->notice($project, $mrIid, $discussionId, 'Kelpie is off for this project, so I did not apply the proposal. The diff above is still there to apply by hand.', 'not-pushed');

            return null;
        }

        // Unreadable edits go in as none: the round says so after its checks on the MR, as for any other fix.
        $edits = $this->stored->decode($row->editsJson);

        // A round of one: the same rules as any push (files the MR changes, the gate, one commit).
        return $this->round->run($project, $projectPath, $mrIid, $row->headSha, [['discussionId' => $discussionId, 'edits' => $edits, 'summary' => $row->reason, 'model' => $row->proposeModel]], $jobId);
    }

    /**
     * What Kelpie says when someone reacts to a proposal that is no longer open
     *
     * @param ThreadOutcome $outcome What became of the proposal
     * @param bool          $apply   True for a thumbs-up, false for a thumbs-down
     *
     * @return string
     */
    private function notOpen(ThreadOutcome $outcome, bool $apply): string
    {
        if (!$apply) {
            // A thumbs-down asks to drop the proposal: say what became of it, never offer to apply it.
            return match ($outcome) {
                ThreadOutcome::Failed   => 'I saw your 👎. This proposal already failed (its gate was red or the push was refused), so there was nothing to drop and I changed nothing. Reply with `Triage: <what to do instead>` to have me look again.',
                ThreadOutcome::Applied, ThreadOutcome::Pushed => 'I saw your 👎, but this proposal is already applied, so there is nothing to drop. To undo it, revert the commit named in my `Fixed:` reply.',
                ThreadOutcome::Declined => 'I saw your 👎. This proposal was already dropped, so I changed nothing.',
                default                 => 'I saw your 👎. This proposal is no longer open (' . $outcome->value . '), so there was nothing to drop and I changed nothing.',
            };
        }

        return match ($outcome) {
            ThreadOutcome::Failed   => 'I saw your 👍, but this proposal already failed (its gate was red or the push was refused), so I did not try it again. Reply with `Triage: retry` to have me look at this thread afresh, or apply the diff by hand.',
            ThreadOutcome::Applied, ThreadOutcome::Pushed => 'I saw your 👍, but this proposal is already applied. Nothing more to do here.',
            ThreadOutcome::Declined => 'I saw your 👍, but this proposal was dropped earlier, so I changed nothing. Reply with `Triage: retry` to have me look at this thread afresh.',
            default                 => 'I saw your 👍, but this proposal is no longer open (' . $outcome->value . '), so I changed nothing. Reply with `Triage: retry` to have me look at this thread afresh.',
        };
    }
}
