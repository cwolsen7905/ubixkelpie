<?php

declare(strict_types=1);

use DI\Container;
use DI\ContainerBuilder;
use Kelpie\Controller\Gitlab\GitlabWebhookController;
use Kelpie\DataTransferObject\AutofixSettings;
use Kelpie\HttpClient\ApprovalRetryHttpClient;
use Kelpie\HttpClient\BotHttpClient;
use Kelpie\Policy\EventFilter;
use Kelpie\Repository\AutofixJob\AutofixJobReaderInterface as AutofixJobReader;
use Kelpie\Repository\AutofixJob\AutofixJobSqlRepository;
use Kelpie\Repository\AutofixJob\AutofixJobWriterInterface as AutofixJobWriter;
use Kelpie\Repository\IssueTriageJob\IssueTriageJobReaderInterface as IssueTriageJobReader;
use Kelpie\Repository\IssueTriageJob\IssueTriageJobSqlRepository;
use Kelpie\Repository\IssueTriageJob\IssueTriageJobWriterInterface as IssueTriageJobWriter;
use Kelpie\Repository\Project\ProjectReaderInterface as ProjectReader;
use Kelpie\Repository\Project\ProjectSqlRepository;
use Kelpie\Repository\Project\ProjectWriterInterface as ProjectWriter;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeReaderInterface as ThreadOutcomeReader;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeSqlRepository;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeWriterInterface as ThreadOutcomeWriter;
use Kelpie\Security\ApiTokenMiddleware;
use Kelpie\Service\Autofix\AutofixSettingsService;
use Kelpie\Service\Autofix\EnqueueService;
use Kelpie\Service\Autofix\TriageReplyService;
use Kelpie\Service\Gitlab\IssueAwardEmojiService;
use Kelpie\Service\Gitlab\IssueOpenWebhookService;
use Kelpie\Service\Gitlab\MemberAccessReaderService;
use Kelpie\Service\Gitlab\ProposalReactionWebhookService;
use Kelpie\Service\Project\ProjectModeService;
use Latte\Engine;
use Latte\Loaders\FileLoader;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use Monolog\Processor\UidProcessor;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestFactoryInterface as RequestFactory;
use Psr\Http\Message\ResponseFactoryInterface as ResponseFactory;
use Psr\Http\Message\StreamFactoryInterface as StreamFactory;
use Psr\Log\LoggerInterface as Logger;
use Slim\Psr7\Factory\ResponseFactory as SlimResponseFactory;
use Ubix\HttpClient\CurlHttpClient;
use Ubix\Middleware\CorsMiddleware;
use Ubix\Service\Ci\ApprovalWebhookService;
use Ubix\Service\Sql\MysqlPdoSqlService;
use Ubix\Service\Sql\SqlServiceInterface as SqlService;

use function DI\autowire;
use function DI\factory;
use function DI\get;

/**
 * Build the PHP-DI container for the KelpieApi app
 *
 * The KelpieApi container, HelloApi's plus CORS: a logger, the PSR-17
 * factories, an HTTP client and a Latte engine (the base controller renders
 * JSON and templates through it). Add your repositories and services here.
 */

return static function (): Container {
    $appName = getenv('APP_NAME') ?: 'KelpieApi';
    $root    = getenv('UBIX_PROJECT_ROOT') ?: dirname(__DIR__, 3); // The bootstrap exports the project root

    $relativeToRoot = static function (string $path) use ($root): string {
        return str_starts_with($path, '/') ? $path : $root . '/' . $path;
    };

    $cacheDir = $relativeToRoot(getenv('LATTE_CACHE_DIRECTORY') ?: 'var/cache/latte/');
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0777, true);
    }
    $templateDir = $relativeToRoot(getenv('LATTE_TEMPLATES_DIRECTORY') ?: 'templates/') . 'default';

    $allowedLevels = ['Alert', 'Critical', 'Debug', 'Emergency', 'Error', 'Info', 'Notice', 'Warning'];
    $logLevel      = ucfirst(getenv('LOG_LEVEL') ?: 'Info');
    $logLevel      = in_array($logLevel, $allowedLevels, true) ? $logLevel : 'Info';

    // Sign-off job names the approval retry may re-run (kitg's and the framework's default).
    $approvalJobNames = array_values(array_filter(array_map('trim', explode(',', getenv('APPROVAL_JOB_NAMES') ?: 'require-approval,require-approval-mr'))));

    // Comma-separated env list to a clean list; an unset variable yields the default.
    /**
     * @param list<string> $default
     *
     * @return list<string>
     */
    $envList = static function (string $name, array $default = []): array {
        $raw = getenv($name);

        return $raw === false ? $default : array_values(array_filter(array_map('trim', explode(',', $raw))));
    };

    // The projects Kelpie acts on are the rows of `projects` that are not off, read when the webhook services are built.
    // A project with no row is off; an unreadable table throws, so the webhook answers with an error and acts on nothing.
    // The list and each project's own MR target branches come from one read (the named entry is resolved once per
    // container), so they always agree. A project that sets no branches triages dev and staging.
    $triageBranches = get('kelpie.enrolledTriageBranches');
    $enrolled       = factory(static function (Container $container): array {
        $branches = $container->get('kelpie.enrolledTriageBranches');

        return is_array($branches) ? array_map('strval', array_keys($branches)) : [];
    });

    $container = new ContainerBuilder();
    $container->addDefinitions([
        'kelpie.enrolledTriageBranches'       => factory(static function (ProjectModeService $modes): array {
            return $modes->enrolledTriageBranches();
        }),
        Engine::class                         => autowire()->method('setAutoRefresh', true)->method('setTempDirectory', $cacheDir)->method('setLoader', new FileLoader($templateDir)),
        HttpClient::class                     => autowire(CurlHttpClient::class)->constructorParameter('timeout', 20), // A slow GitLab must not hold a webhook worker
        // Logs go to the container's stderr, not a file. PHP-FPM in this base
        // image sets catch_workers_output=yes and error_log=/dev/stderr, so a
        // worker's stderr becomes the container's, which is what fluent-bit
        // tails from /var/log/containers and ships to OpenSearch.
        //
        // A file inside the container was erased by every restart. On
        // 2026-09-25 the whole cluster's containers were replaced within six
        // minutes and every log with them, which turned "why did admin sign-in
        // fail?" into an unanswerable question.
        Logger::class                         => autowire(MonologLogger::class)->constructorParameter('name', $appName)->constructorParameter('handlers', [new StreamHandler('php://stderr', Level::fromName($logLevel))])->constructorParameter('processors', [new UidProcessor()]),
        // Browsers on the uBixSys domains and local dev; PATCH is listed because the framework default omits it.
        CorsMiddleware::class                 => autowire()->constructorParameter('allowedOrigins', ['127.0.0.1', 'localhost', '.ubixsys.com'])->constructorParameter('allowedMethods', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS']),
        Psr17Factory::class                   => autowire(Psr17Factory::class),
        RequestFactory::class                 => get(Psr17Factory::class),
        ResponseFactory::class                => autowire(SlimResponseFactory::class),
        StreamFactory::class                  => get(Psr17Factory::class),
        // The approval service gets only the guard client, so it can read an MR and retry a job and
        // nothing else: Kelpie cannot approve or thumbs-up, whatever the token's scope.
        ApprovalRetryHttpClient::class        => autowire()->constructorParameter('httpClient', get(HttpClient::class)),
        ApprovalWebhookService::class         => autowire()
            ->constructorParameter('httpClient', get(ApprovalRetryHttpClient::class))
            ->constructorParameter('apiUrl', getenv('GITLAB_API_URL') ?: '')
            ->constructorParameter('secret', getenv('GITLAB_WEBHOOK_SECRET') ?: '')
            ->constructorParameter('projectTokens', getenv('GITLAB_PROJECT_TOKENS') ?: '')
            ->constructorParameter('apiToken', getenv('GITLAB_API_TOKEN') ?: getenv('KELPIE_BOT_GITLAB_TOKEN') ?: '')
            ->constructorParameter('jobNames', $approvalJobNames),
        // Autofix event filter: loop guards and the allow-list. Defaults keep to ubixsys/ubixkelpie (design decision 1).
        EventFilter::class                    => autowire()
            ->constructorParameter('botUsername', getenv('KELPIE_BOT_USERNAME') ?: 'kelpie-bot')
            ->constructorParameter('skipAuthors', $envList('KELPIE_SKIP_AUTHORS'))
            ->constructorParameter('projects', $enrolled)
            ->constructorParameter('skipBranches', $envList('KELPIE_SKIP_BRANCH_PREFIXES'))
            ->constructorParameter('reviewJobs', $envList('KELPIE_REVIEW_JOBS', EventFilter::REVIEW_JOBS))
            ->constructorParameter('triageBranches', $triageBranches),
        // Issue intake (design sections 2 and 6): classify, and put a 👀 on an accepted issue. The gate label's actor is
        // verified through the API with the bot token, GET only; off unless KELPIE_AUTOFIX_ENABLED is set.
        BotHttpClient::class                  => autowire()
            ->constructorParameter('httpClient', get(HttpClient::class))
            ->constructorParameter('token', getenv('KELPIE_BOT_GITLAB_TOKEN') ?: ''),
        MemberAccessReaderService::class      => autowire()
            ->constructorParameter('httpClient', get(BotHttpClient::class))
            ->constructorParameter('apiUrl', rtrim(getenv('GITLAB_API_URL') ?: '', '/')),
        // The 👀 on an accepted issue: POST is the one write, and BotHttpClient allows no DELETE.
        IssueAwardEmojiService::class         => autowire()
            ->constructorParameter('httpClient', get(BotHttpClient::class))
            ->constructorParameter('apiUrl', rtrim(getenv('GITLAB_API_URL') ?: '', '/'))
            ->constructorParameter('botUsername', getenv('KELPIE_BOT_USERNAME') ?: 'kelpie-bot'),
        IssueOpenWebhookService::class        => autowire()
            ->constructorParameter('enabled', in_array(strtolower(getenv('KELPIE_AUTOFIX_ENABLED') ?: ''), ['1', 'true', 'yes', 'on'], true))
            ->constructorParameter('botUsername', getenv('KELPIE_BOT_USERNAME') ?: 'kelpie-bot')
            ->constructorParameter('skipAuthors', $envList('KELPIE_SKIP_AUTHORS'))
            ->constructorParameter('projects', $enrolled)
            ->constructorParameter('gateLabel', getenv('KELPIE_AUTOFIX_GATE_LABEL') ?: 'kelpie::fix'),
        // Job state (design section 6): MariaDB, credentials from uBixVault (VAULT_DB_KV_PATH). The
        // connection opens on first query, so an app that never touches a job needs no database.
        SqlService::class                     => autowire(MysqlPdoSqlService::class),
        AutofixJobReader::class               => autowire(AutofixJobSqlRepository::class),
        AutofixJobWriter::class               => autowire(AutofixJobSqlRepository::class),
        // The triage queue the webhook adds new issues to; the worker (`kelpie:work`) takes them off it.
        IssueTriageJobReader::class           => autowire(IssueTriageJobSqlRepository::class),
        IssueTriageJobWriter::class           => autowire(IssueTriageJobSqlRepository::class),
        // Per-project modes and settings (K-30): the one place that says which projects Kelpie acts on and how far.
        ProjectReader::class                  => autowire(ProjectSqlRepository::class),
        ProjectWriter::class                  => autowire(ProjectSqlRepository::class),
        // Settings API (docs/settings-api.md): its own bearer token, not the webhook secret; unset answers 503.
        ApiTokenMiddleware::class             => autowire()->constructorParameter('token', getenv('KELPIE_SETTINGS_API_TOKEN') ?: ''),
        // Thumbs on a proposal and "Triage:" replies (K-32): queued as jobs for `kelpie:work`, never run in the webhook.
        ThreadOutcomeReader::class            => autowire(ThreadOutcomeSqlRepository::class),
        ThreadOutcomeWriter::class            => autowire(ThreadOutcomeSqlRepository::class),
        // The 👀 on a proposal reacted to is the sign Kelpie got it; the worker's reply follows when the work is done.
        ProposalReactionWebhookService::class => autowire()
            ->constructorParameter('enabled', in_array(strtolower(getenv('KELPIE_AUTOFIX_ENABLED') ?: ''), ['1', 'true', 'yes', 'on'], true))
            ->constructorParameter('botUsername', getenv('KELPIE_BOT_USERNAME') ?: 'kelpie-bot')
            ->constructorParameter('ack', get(IssueAwardEmojiService::class)),
        TriageReplyService::class             => autowire()
            ->constructorParameter('enabled', in_array(strtolower(getenv('KELPIE_AUTOFIX_ENABLED') ?: ''), ['1', 'true', 'yes', 'on'], true))
            ->constructorParameter('botUsername', getenv('KELPIE_BOT_USERNAME') ?: 'kelpie-bot'),
        EnqueueService::class                 => autowire()
            ->constructorParameter('enabled', in_array(strtolower(getenv('KELPIE_AUTOFIX_ENABLED') ?: ''), ['1', 'true', 'yes', 'on'], true)),
        GitlabWebhookController::class        => autowire()->constructorParameter('secret', getenv('GITLAB_WEBHOOK_SECRET') ?: ''),
        // GitLab's URL and the bot token for GitlabClientFactory (resolving threads on owner approval), read from the
        // environment as in the CLI container. Without this binding the container autowires the DTO's defaults: no host, no token.
        AutofixSettings::class                => factory([AutofixSettingsService::class, 'fromEnvironment']),
    ]);

    return $container->build();
};
