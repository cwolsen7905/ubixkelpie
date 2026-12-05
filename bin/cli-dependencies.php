<?php

declare(strict_types=1);

use DI\Container;
use GuzzleHttp\Client;
use Kelpie\Agent\ClaudeCliFixerAgent;
use Kelpie\Agent\FixerAgentInterface as FixerAgent;
use Kelpie\DataTransferObject\AutofixSettings;
use Kelpie\OpenRouter\OpenRouterClient;
use Kelpie\OpenRouter\Review\ReviewChatClient;
use Kelpie\Repository\Alert\AlertReaderInterface as AlertReader;
use Kelpie\Repository\Alert\AlertSqlRepository;
use Kelpie\Repository\Alert\AlertWriterInterface as AlertWriter;
use Kelpie\Repository\IssueTriageJob\IssueTriageJobReaderInterface as IssueTriageJobReader;
use Kelpie\Repository\IssueTriageJob\IssueTriageJobSqlRepository;
use Kelpie\Repository\IssueTriageJob\IssueTriageJobWriterInterface as IssueTriageJobWriter;
use Kelpie\Repository\Project\ProjectReaderInterface as ProjectReader;
use Kelpie\Repository\Project\ProjectSqlRepository;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeReaderInterface as ThreadOutcomeReader;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeSqlRepository;
use Kelpie\Repository\ThreadOutcome\ThreadOutcomeWriterInterface as ThreadOutcomeWriter;
use Kelpie\Sandbox\ContainerProcessReaper;
use Kelpie\Sandbox\GateExecutorInterface as GateExecutor;
use Kelpie\Sandbox\GateServer;
use Kelpie\Sandbox\GuardedProcessRunner;
use Kelpie\Sandbox\LocalGateExecutor;
use Kelpie\Sandbox\ProcessReaperInterface as ProcessReaper;
use Kelpie\Sandbox\ProcessRunnerInterface as ProcessRunner;
use Kelpie\Sandbox\ProcOpenProcessRunner;
use Kelpie\Sandbox\RemoteGateExecutor;
use Kelpie\Security\ActionGuard;
use Kelpie\Service\Alert\AlertSenderServiceInterface as AlertSenderService;
use Kelpie\Service\Alert\AlertService;
use Kelpie\Service\Alert\AlertWebhookSourceServiceInterface as AlertWebhookSourceService;
use Kelpie\Service\Alert\BalanceCheckService;
use Kelpie\Service\Alert\DiscordAlertSenderService;
use Kelpie\Service\Alert\VaultAlertWebhookSourceService;
use Kelpie\Service\Autofix\AutofixSettingsService;
use Kelpie\Service\Triage\WorkRunService;
use Psr\Log\LoggerInterface as Logger;
use Ubix\HttpClient\CurlHttpClient;
use Ubix\Service\Vault\VaultService;

use function DI\autowire;
use function DI\factory;
use function DI\get;

/**
 * Build the CLI container: the framework's own (logger, HTTP client, SQL, migrations) plus Kelpie's bindings
 *
 * The commands' services are autowired; what cannot be is bound here: the settings, read once from the
 * environment, and the interfaces with one implementation each.
 */

return static function (): Container {
    $buildFramework = require dirname(__DIR__) . '/vendor/ubixsys/ubixcore/php/Ubix/Bootstrap/cli-dependencies.php';
    assert(is_callable($buildFramework));
    $container = $buildFramework();
    assert($container instanceof Container);

    $container->set(AutofixSettings::class, factory([AutofixSettingsService::class, 'fromEnvironment']));
    $container->set(IssueTriageJobReader::class, autowire(IssueTriageJobSqlRepository::class));
    $container->set(IssueTriageJobWriter::class, autowire(IssueTriageJobSqlRepository::class));
    $container->set(ThreadOutcomeReader::class, autowire(ThreadOutcomeSqlRepository::class));
    $container->set(ThreadOutcomeWriter::class, autowire(ThreadOutcomeSqlRepository::class));
    $container->set(ProjectReader::class, autowire(ProjectSqlRepository::class));
    // The action list knows the configured formatters (KELPIE_FORMATTERS, default gofmt -w) only when autofix is enabled
    $container->set(ActionGuard::class, factory(static function (Logger $logger, AutofixSettings $settings): ActionGuard {
        return new ActionGuard($logger, null, $settings->enabled ? $settings->formatters : []);
    }));
    // Every command an unattended run starts goes through the action list; a refused one never starts (docs/security/context-scan.md)
    $container->set(ProcessRunner::class, autowire(GuardedProcessRunner::class)->constructorParameter('inner', get(ProcOpenProcessRunner::class)));
    // The gate's steps run the repository's code: in the gate pod when KELPIE_GATE_URL is set, otherwise here as before
    // (docs/security/gate-pod.md). The client's timeout covers a whole gate; KELPIE_GATE_HTTP_TIMEOUT seconds, default 3600.
    $gateUrl      = (string) getenv('KELPIE_GATE_URL');
    $gateTimeout  = (int) getenv('KELPIE_GATE_HTTP_TIMEOUT');
    $gateExecutor = autowire(LocalGateExecutor::class);
    if ($gateUrl !== '') {
        $gateExecutor = autowire(RemoteGateExecutor::class)
            ->constructorParameter('url', $gateUrl)
            ->constructorParameter('httpClient', autowire(CurlHttpClient::class)->constructorParameter('timeout', $gateTimeout > 0 ? $gateTimeout : 3600));
    }
    $container->set(GateExecutor::class, $gateExecutor);
    // The gate pod's server checks every step itself and wraps it, so it runs them with the plain runner. Between runs it
    // clears the container from PID 1 (it refuses, without killing anything, when it is not PID 1).
    $container->set(GateServer::class, autowire(GateServer::class)->constructorParameter('runner', get(ProcOpenProcessRunner::class)));
    // Its kill program (when posix is not loaded) is Kelpie's own, not a gate step, so it too runs with the plain runner.
    $container->set(ProcessReaper::class, autowire(ContainerProcessReaper::class)->constructorParameter('runner', get(ProcOpenProcessRunner::class)));
    $container->set(
        FixerAgent::class,
        autowire(ClaudeCliFixerAgent::class)
            ->constructorParameter('apiKey', (string) getenv('OPENROUTER_API_KEY')),
    );

    // A model call takes far longer than the shared client's 5 s default (which GitLab keeps), so
    // OpenRouter gets its own client; the total is OPENROUTER_HTTP_TIMEOUT seconds, inside the review job's 15 minutes.
    // The review's tool loop talks through ReviewChatClient, not OpenRouterClient, so both get it.
    // The operators' alerts (credits, key, provider unreachable): off unless KELPIE_ALERTS_ENABLED, so the CI review
    // job, which has no database, never touches the table. The webhook is read from uBixVault when the first alert is sent.
    $unreachableAfter = (int) getenv('KELPIE_ALERTS_UNREACHABLE_AFTER');
    // The uBixVault client, built as the framework's bootstrap builds it, with a short timeout: an alert never waits long.
    $container->set(VaultService::class, autowire(VaultService::class)->constructorParameter('httpClient', autowire(Client::class)->constructorParameter('config', ['timeout' => 10])));
    $container->set(AlertReader::class, autowire(AlertSqlRepository::class));
    $container->set(AlertWriter::class, autowire(AlertSqlRepository::class));
    $container->set(AlertSenderService::class, autowire(DiscordAlertSenderService::class));
    $container->set(
        AlertWebhookSourceService::class,
        autowire(VaultAlertWebhookSourceService::class)
            ->constructorParameter('override', (string) getenv('KELPIE_ALERTS_WEBHOOK_URL'))
            ->constructorParameter('vaultAddress', rtrim((string) getenv('VAULT_ADDR'), '/'))
            ->constructorParameter('vaultRole', (string) getenv('VAULT_K8S_ROLE')),
    );
    $container->set(
        AlertService::class,
        autowire(AlertService::class)
            ->constructorParameter('enabled', in_array(strtolower((string) getenv('KELPIE_ALERTS_ENABLED')), ['1', 'true', 'yes', 'on'], true))
            ->constructorParameter('tier', (string) getenv('KELPIE_ALERTS_TIER'))
            ->constructorParameter('unreachableAfter', $unreachableAfter > 0 ? $unreachableAfter : AlertService::DEFAULT_UNREACHABLE_AFTER),
    );

    // The low-balance warning: the worker reads the balance when it starts. KELPIE_ALERTS_LOW_BALANCE_USD sets the line
    // (default USD 10, ADR 0019); 0 turns the check off.
    $warnBelow = getenv('KELPIE_ALERTS_LOW_BALANCE_USD');
    $container->set(
        BalanceCheckService::class,
        autowire(BalanceCheckService::class)
            ->constructorParameter('warnBelow', is_numeric($warnBelow) ? (float) $warnBelow : BalanceCheckService::DEFAULT_WARN_BELOW_USD),
    );
    $container->set(WorkRunService::class, autowire(WorkRunService::class)->constructorParameter('balance', get(BalanceCheckService::class)));

    $timeout = (int) getenv('OPENROUTER_HTTP_TIMEOUT');
    foreach ([OpenRouterClient::class, ReviewChatClient::class] as $class) {
        $client = autowire($class)
            ->constructorParameter('httpClient', autowire(CurlHttpClient::class)->constructorParameter('timeout', $timeout > 0 ? $timeout : 150));
        if ($class === OpenRouterClient::class) {
            $client = $client->constructorParameter('alerts', get(AlertService::class));
        }
        $container->set($class, $client);
    }

    return $container;
};
