<?php

declare(strict_types=1);

namespace Kelpie\Tests\Service\Autofix;

use Kelpie\DataTransferObject\ProcessResult;
use Kelpie\Sandbox\ProcessRunnerInterface as ProcessRunner;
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
