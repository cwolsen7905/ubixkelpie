<?php

declare(strict_types=1);

namespace Kelpie\Service\Autofix;

use Kelpie\DataTransferObject\AutofixSettings;
use Kelpie\GitLab\DiscussionWriter;
use Kelpie\GitLab\GitlabClientFactory;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeReaderInterface as ThreadOutcomeReader;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeWriterInterface as ThreadOutcomeWriter;
use Kelpie\Sandbox\Checkout;
use Kelpie\Sandbox\GateExecutorInterface as GateExecutor;
use Kelpie\Sandbox\GateRunner;
use Kelpie\Sandbox\ProcessRunnerInterface as ProcessRunner;
use Kelpie\Service\Project\ProjectModeService;
use Kelpie\Service\Triage\UsageStampService;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\JsonService;

/**
 * Builds the reaction service for one project (the settings and wiring that only the worker has)
 *
 * @see \Kelpie\Tests\Service\Autofix\ProposalReactionBuilderServiceTest PHPUnit test case
 */
final class ProposalReactionBuilderService
{
    /**
     * Constructor
     *
     * @param Logger              $logger        Logger
     * @param GitlabClientFactory $gitlab        Makes the bot's GitLab client
     * @param AutofixJobService   $jobs          The job queue
     * @param ProcessRunner       $processRunner Runs git and the gate's composer install
     * @param GateExecutor        $gateExecutor  Where the gate's steps run (here, or the gate pod)
     * @param ThreadOutcomeReader $reader        The record of what Kelpie proposed
     * @param ThreadOutcomeWriter $outcomes      Where the proposal's fate is written
     * @param JsonService         $json          JSON service
     * @param AutofixSettings     $settings      The settings
     * @param ProjectModeService  $modes         What Kelpie may do on a project
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly GitlabClientFactory $gitlab,
        private readonly AutofixJobService $jobs,
        private readonly ProcessRunner $processRunner,
        private readonly GateExecutor $gateExecutor,
        private readonly ThreadOutcomeReader $reader,
        private readonly ThreadOutcomeWriter $outcomes,
        private readonly JsonService $json,
        private readonly AutofixSettings $settings,
        private readonly ProjectModeService $modes,
    ) {
    }

    /**
     * The reaction service for a project
     *
     * @param string $projectPath The project path with namespace
     *
     * @return ProposalReactionService
     */
    public function make(string $projectPath): ProposalReactionService
    {
        $writer  = $this->gitlab->writer();
        $replies = new ReplyService($this->logger, $writer, $this->settings->botUsername, new UsageStampService($this->logger));

        return new ProposalReactionService($this->logger, $replies, $this->round($writer, $replies, $projectPath), $this->reader, $this->outcomes, $this->stored(), $this->modes);
    }

    /**
     * The automatic push round for a project
     *
     * @param string $projectPath The project path with namespace
     *
     * @return PushRoundBatchService
     */
    public function batch(string $projectPath): PushRoundBatchService
    {
        $writer  = $this->gitlab->writer();
        $replies = new ReplyService($this->logger, $writer, $this->settings->botUsername, new UsageStampService($this->logger));

        return new PushRoundBatchService(
            $this->logger,
            $writer,
            $this->round($writer, $replies, $projectPath),
            new PushRoundCapService($this->logger),
            $this->reader,
            $this->stored(),
            $this->modes,
            $this->jobs,
        );
    }

    /**
     * The push round of a project
     *
     * @param DiscussionWriter $writer      GitLab, as the bot
     * @param ReplyService     $replies     Posts the replies
     * @param string           $projectPath The project path with namespace
     *
     * @return PushRoundService
     */
    private function round(DiscussionWriter $writer, ReplyService $replies, string $projectPath): PushRoundService
    {
        return new PushRoundService(
            $this->logger,
            $writer,
            $replies,
            new EditApplyService($this->logger),
            new FormatService($this->logger, $this->processRunner, $this->settings->formatters),
            new Checkout($this->logger, $this->processRunner, $this->settings->pushToken !== '' ? $this->settings->pushToken : $this->settings->botToken),
            new IssueGateService($this->logger, new GateRunner($this->logger, $this->processRunner, $this->gateExecutor, $this->settings->composerAuth)),
            $this->outcomes,
            $this->jobs->writer(),
            $this->settings->gitBaseUrl . '/' . $projectPath . '.git',
            $this->modes->gateCommand($projectPath),
            $this->settings->pipelineWait > 0 ? new PipelineWatchService($this->logger, $writer, $this->settings->pipelineWait) : null,
        );
    }

    /**
     * Reads back stored edits
     *
     * @return StoredEditsService
     */
    private function stored(): StoredEditsService
    {
        return new StoredEditsService($this->logger, $this->json);
    }
}
