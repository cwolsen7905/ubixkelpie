<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Alert;

use Kelpie\Enum\AlertCause;
use Kelpie\Repository\Alert\AlertReaderInterface as AlertReader;
use Kelpie\Repository\Alert\AlertWriterInterface as AlertWriter;
use Kelpie\Service\Alert\AlertService;
use Kelpie\Tests\Repository\Alert\InMemoryAlertStore;
use Psr\Log\LoggerInterface as Logger;
use RuntimeException;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Alert\AlertService
 *
 * What must hold:
 * - A refusal for credits posts once at once, naming the problem, that MRs go UNREVIEWED, the tier and since when
 * - Ten failures of one problem give one post; a working call then gives exactly one "recovered" post
 * - "Can't reach" waits for the configured number of failures in a row; a success before that posts nothing
 * - A low balance posts once while it lasts, says nothing has stopped yet, is not ended by a working call, and posts
 *   once when the balance is back above the line
 * - Off, nothing is read or written; a failing store is logged and never thrown
 *
 * @coversDefaultClass \Kelpie\Service\Alert\AlertService
 */
final class AlertServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(AlertService::class);
    }

    /**
     * One credits problem through ten jobs: one post, then one recovery
     *
     * @return void
     */
    public function testOnePostPerProblemAndOneRecovery(): void
    {
        $sender  = new RecordingAlertSender();
        $service = $this->service($sender);

        for ($i = 0; $i < 10; $i++) {
            $service->failure(AlertCause::ProviderCredits, 'HTTP 402: {"error":"insufficient credits"}');
        }

        $this->assertCount(1, $sender->sent());
        $this->assertStringContainsString('Kelpie prod', $sender->sent()[0]);
        $this->assertStringContainsString('credits or billing (HTTP 402)', $sender->sent()[0]);
        $this->assertStringContainsString('UNREVIEWED', $sender->sent()[0]);
        $this->assertStringContainsString('since 2026-11-29 03:00:00 UTC', $sender->sent()[0]);
        $this->assertStringContainsString('kubectl -n kelpie-prod', $sender->sent()[0]);

        $service->providerWorks();
        $service->providerWorks();

        $this->assertCount(2, $sender->sent());
        $this->assertStringContainsString('model calls work again', $sender->sent()[1]);
    }

    /**
     * "Can't reach" needs the run of failures; fewer, then a success, posts nothing
     *
     * @return void
     */
    public function testUnreachableWaitsForTheRun(): void
    {
        $sender  = new RecordingAlertSender();
        $store   = new InMemoryAlertStore();
        $service = $this->service($sender, $store);

        $service->failure(AlertCause::ProviderUnreachable, 'timeout');
        $service->failure(AlertCause::ProviderUnreachable, 'timeout');
        $service->providerWorks();
        $quiet = count($sender->sent());
        $this->assertSame([], $store->open(AlertCause::provider()));

        $service->failure(AlertCause::ProviderUnreachable, 'HTTP 502');
        $service->failure(AlertCause::ProviderUnreachable, 'HTTP 502');
        $service->failure(AlertCause::ProviderUnreachable, 'HTTP 503');
        $sent = $sender->sent();
        $this->assertSame(0, $quiet);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('3 calls in a row', $sent[0] ?? '');
        $this->assertStringContainsString('Last error: `HTTP 503`', $sent[0] ?? '');
    }

    /**
     * A post that fails is tried again on the next failure, and only a post that was seen gets a recovery
     *
     * @return void
     */
    public function testAFailedPostIsRetried(): void
    {
        $sender  = new RecordingAlertSender(1);
        $service = $this->service($sender);

        $service->failure(AlertCause::ProviderKey, 'HTTP 401');
        $missed = count($sender->sent());
        $service->failure(AlertCause::ProviderKey, 'HTTP 401');
        $service->providerWorks();

        $sent = $sender->sent();
        $this->assertSame(0, $missed);
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('rejects Kelpie', $sent[0] ?? '');
        $this->assertStringContainsString('work again', $sent[1] ?? '');

        $flaky   = new RecordingAlertSender();
        $store   = new InMemoryAlertStore();
        $retried = $this->service($flaky, $store);
        $retried->failure(AlertCause::ProviderCredits, 'HTTP 402');
        $flaky->failNext(1);
        $retried->providerWorks();
        $kept = count($store->open(AlertCause::provider()));
        $retried->providerWorks();
        $this->assertSame(1, $kept);
        $this->assertCount(2, $flaky->sent());
        $this->assertSame([], $store->open(AlertCause::provider()));

        $quiet = new RecordingAlertSender(5);
        $off   = $this->service($quiet);
        $off->failure(AlertCause::ProviderKey, 'HTTP 401');
        $off->providerWorks();
        $this->assertSame([], $quiet->sent());
    }

    /**
     * Off: the store is never touched
     *
     * @return void
     */
    public function testOffDoesNothing(): void
    {
        $reader = $this->createMock(AlertReader::class);
        $reader->expects($this->never())->method($this->anything());
        $writer = $this->createMock(AlertWriter::class);
        $writer->expects($this->never())->method($this->anything());
        $sender  = new RecordingAlertSender();
        $service = new AlertService($this->createStub(Logger::class), $reader, $writer, $sender);

        $service->failure(AlertCause::ProviderCredits, 'HTTP 402');
        $service->providerWorks();

        $this->assertSame([], $sender->sent());
    }

    /**
     * A low balance: one post while it lasts, untouched by working calls, one recovery when it is back above the line
     *
     * @return void
     */
    public function testLowBalancePostsOnceAndRecovers(): void
    {
        $sender  = new RecordingAlertSender();
        $service = $this->service($sender);

        // Above the line first: nothing opens, so the one post below is the 7.50 one
        $service->balance(12.0, 10.0);
        $service->balance(7.5, 10.0);
        $service->balance(6.25, 10.0);
        $service->providerWorks();

        $posted = $sender->sent();
        $this->assertCount(1, $posted);
        $this->assertStringContainsString('balance is low', $posted[0] ?? '');
        $this->assertStringContainsString('Nothing has stopped yet', $posted[0] ?? '');
        $this->assertStringContainsString('Now: `USD 7.50 left, below the warning line of USD 10.00`', $posted[0] ?? '');
        $this->assertStringContainsString('/tmp/logs/KelpieApi.log', $posted[0] ?? '');

        $service->balance(10.0, 10.0);
        $service->balance(50.0, 10.0);

        $posted = $sender->sent();
        $this->assertCount(2, $posted);
        $this->assertStringContainsString('balance is back above the warning line', $posted[1] ?? '');
        $this->assertTrue($service->isEnabled());
    }

    /**
     * A store that throws is logged, not thrown
     *
     * @return void
     */
    public function testAFailingStoreIsLogged(): void
    {
        $reader = $this->createStub(AlertReader::class);
        $reader->method('open')->willThrowException(new RuntimeException('db down'));
        $writer = $this->createStub(AlertWriter::class);
        $writer->method('recordFailure')->willThrowException(new RuntimeException('db down'));
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->exactly(2))->method('warning');
        $service = new AlertService($logger, $reader, $writer, new RecordingAlertSender(), true, 'dev');

        $service->failure(AlertCause::ProviderCredits, 'HTTP 402');
        $service->providerWorks();
    }

    /**
     * @param RecordingAlertSender $sender The channel
     * @param ?InMemoryAlertStore  $store  The table, a new one when null
     *
     * @return AlertService
     */
    private function service(RecordingAlertSender $sender, ?InMemoryAlertStore $store = null): AlertService
    {
        $store ??= new InMemoryAlertStore();

        return new AlertService($this->createStub(Logger::class), $store, $store, $sender, true, 'prod', 3);
    }
}
