<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Autofix;

use Kelpie\DataTransferObject\AutofixSettings;
use Kelpie\DataTransferObject\ProcessResult;
use Kelpie\Sandbox\GuardedProcessRunner;
use Kelpie\Sandbox\ProcessRunnerInterface as ProcessRunner;
use Kelpie\Security\ActionGuard;
use Kelpie\Service\Autofix\FormatService;
use Kelpie\Tests\Sandbox\ScriptedProcessRunner;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Service\Autofix\FormatService
 *
 * What must hold:
 * - gofmt -w runs on a fix's Go files by default, once for all of them, each as ./path; other files are left alone
 * - Deleted files and files of extensions with no formatter are not passed
 * - A formatter that fails or cannot be started gives the reason, naming the program and the files
 * - Through the unattended guard built with the same formatters, the formatter runs; a file whose real path leaves the
 *   checkout (through a linked directory) is not passed
 *
 * @coversDefaultClass \Kelpie\Service\Autofix\FormatService
 */
final class FormatServiceTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    private string $dir = '';

    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(FormatService::class);
    }

    /**
     * Go files go through gofmt -w in one call; the rest are not touched
     *
     * @return void
     */
    public function testGoFilesAreFormattedByDefault(): void
    {
        $runner = new ScriptedProcessRunner();

        $this->assertNull((new FormatService($this->createStub(Logger::class), $runner))->format($this->dir, ['cmd/main.go', 'README.md', 'gone.go', 'internal/A.GO']));

        $calls = $runner->calls();
        $this->assertCount(1, $calls);
        $this->assertSame(['gofmt', '-w', './cmd/main.go', './internal/A.GO'], $calls[0]['argv']);
        $this->assertSame($this->dir, $calls[0]['cwd']);
    }

    /**
     * No formatter for any changed file: nothing runs
     *
     * @return void
     */
    public function testNoFormatterRunsNothing(): void
    {
        $runner = new ScriptedProcessRunner();

        $this->assertNull((new FormatService($this->createStub(Logger::class), $runner, []))->format($this->dir, ['cmd/main.go']));
        $this->assertSame([], $runner->calls());
    }

    /**
     * A formatter that fails gives the reason with its output; one that cannot start says so
     *
     * @return void
     */
    public function testAFailureIsTheReason(): void
    {
        $runner = new ScriptedProcessRunner();
        $runner->fail('gofmt');

        $this->assertSame('`gofmt` could not format `cmd/main.go`: gofmt failed: line 1. I do not push code I could not format.', (new FormatService($this->createStub(Logger::class), $runner))->format($this->dir, ['cmd/main.go']));

        $missing = $this->createStub(ProcessRunner::class);
        $missing->method('run')->willReturn(new ProcessResult(-1, '', 'Could not start the process.'));
        $this->assertSame('`gofmt` could not be started where I run, so I could not format `cmd/main.go` and did not push unformatted code.', (new FormatService($this->createStub(Logger::class), $missing))->format($this->dir, ['cmd/main.go']));
    }

    /**
     * Through the guarded runner the worker uses, built with the same formatters, gofmt runs and formats
     *
     * @return void
     */
    public function testFormatsThroughTheGuardedRunner(): void
    {
        $inner  = new ScriptedProcessRunner();
        $logger = $this->createStub(Logger::class);
        $runner = new GuardedProcessRunner($logger, $inner, new ActionGuard($logger, null, AutofixSettings::DEFAULT_FORMATTERS));

        $this->assertNull((new FormatService($logger, $runner))->format($this->dir, ['cmd/main.go', './internal/A.GO']));
        $calls = $inner->calls();
        $this->assertCount(1, $calls);
        $this->assertSame(['gofmt', '-w', './cmd/main.go', './internal/A.GO'], $calls[0]['argv']);

        $unlisted = new GuardedProcessRunner($logger, new ScriptedProcessRunner(), new ActionGuard($logger));
        $this->assertSame('`gofmt` could not format `cmd/main.go`: Refused: not a known action: gofmt. I do not push code I could not format.', (new FormatService($logger, $unlisted))->format($this->dir, ['cmd/main.go']));
    }

    /**
     * A file reached through a linked directory that points out of the checkout is not passed to the formatter
     *
     * @return void
     */
    public function testFilesOutsideTheCheckoutAreNotPassed(): void
    {
        $outside = $this->dir . '-outside';
        mkdir($outside, 0700, true);
        file_put_contents($outside . '/x.go', "package x\n");
        symlink($outside, $this->dir . '/linked');
        $runner = new ScriptedProcessRunner();

        try {
            $this->assertNull((new FormatService($this->createStub(Logger::class), $runner))->format($this->dir, ['linked/x.go', 'cmd/main.go']));
        } finally {
            exec('rm -rf ' . escapeshellarg($outside));
        }
        $calls = $runner->calls();
        $this->assertCount(1, $calls);
        $this->assertSame(['gofmt', '-w', './cmd/main.go'], $calls[0]['argv']);
    }

    /**
     * A checkout with two Go files and a README
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kelpie-format-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/cmd', 0700, true);
        mkdir($this->dir . '/internal', 0700, true);
        file_put_contents($this->dir . '/cmd/main.go', "package main\n");
        file_put_contents($this->dir . '/internal/A.GO', "package internal\n");
        file_put_contents($this->dir . '/README.md', "# x\n");
    }

    /**
     * Remove the checkout
     *
     * @return void
     */
    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }
}
