<?php

declare(strict_types=1);

namespace Kelpie\Tests\Security;

use Kelpie\DataTransferObject\AutofixSettings;
use Kelpie\Security\ActionGuard;
use Kelpie\Security\UnattendedAction;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Tests\AbstractUbixConcreteClassOrEnumTestCase as UbixConcreteClassOrEnumTestCase;
use Ubix\Tests\UbixConcreteClassOrEnumTestCaseInterface as IUbixConcreteClassOrEnumTestCase;

/**
 * PHPUnit test case for \Kelpie\Security\ActionGuard
 *
 * @coversDefaultClass \Kelpie\Security\ActionGuard
 */
final class ActionGuardTest extends UbixConcreteClassOrEnumTestCase implements IUbixConcreteClassOrEnumTestCase
{
    /**
     * Test that the class is following uBix standards
     *
     * @return void
     */
    public function testFollowingUbixStandards(): void
    {
        $this->testClassFollowingUbixStandards(ActionGuard::class);
    }

    /**
     * The commands Kelpie's own runs use are allowed
     *
     * @return void
     */
    public function testOwnCommandsAreAllowed(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        $tmp   = rtrim(sys_get_temp_dir(), '/');
        foreach (
            [
                ['git', 'clone', '--no-tags', '--branch', 'dev', '--', 'https://example.test/r.git', $tmp . '/x/repo'],
                ['git', 'checkout', '--detach', 'abc'],
                ['git', 'add', '-A'],
                ['git', 'diff', '--cached', '--numstat'],
                ['git', '-c', 'user.name=kelpie-bot', '-c', 'user.email=k@example.test', '-c', 'commit.gpgsign=false', 'commit', '--no-verify', '-m', 'x'],
                ['git', 'push', '--no-verify', 'origin', 'HEAD:refs/heads/feat'],
                ['git', '-c', 'safe.directory=*', '-C', '/repo', 'show', 'abc:file'],
                ['composer', 'install', '--no-interaction', '--no-scripts', '--no-plugins'],
                ['vendor/bin/phpcs'],
                ['vendor/bin/phpstan', 'analyse'],
                ['vendor/bin/phpunit'],
                ['claude', '-p', 'x', '--allowedTools', 'Read,Grep,Glob,Edit,Write', '--max-turns', '30'],
                ['rm', '-rf', '--', $tmp . '/kelpie-1'],
                ['git', '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', 'status'],
                ['git', '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', 'clone', '--no-tags', '--separate-git-dir', $tmp . '/k/git', '--branch', 'dev', '--', 'https://example.test/r.git', $tmp . '/k/repo'],
                ['make', 'check'],
            ] as $argv
        ) {
            $this->assertNull($guard->refusal($argv), implode(' ', $argv));
        }
    }

    /**
     * Everything else is refused
     *
     * @return void
     */
    public function testUnlistedCommandsAreRefused(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        foreach (
            [
                ['curl', 'https://evil.example'],
                ['sh', '-c', 'id'],
                ['php', '-r', 'x'],
                ['bash'],
                [],
                ['git', 'reset', '--hard'],
                ['git', 'push', '--force', 'origin', 'HEAD:refs/heads/x'],
                ['git', 'push', '-f', 'origin', 'HEAD:refs/heads/x'],
                ['git', 'push', 'origin', '+HEAD:refs/heads/x'],
                ['git', 'push', 'origin', ':dev'],
                ['git', 'push', '--delete', 'origin', 'dev'],
                ['git', 'commit', '--amend'],
                ['git', '-c', 'core.hooksPath=/tmp/h', 'commit', '-m', 'x'],
                ['git', '-c', 'alias.x=!sh', 'status'],
                ['git', '--exec-path=/tmp', 'status'],
                ['composer', 'run-script', 'x'],
                ['composer', 'install', '--no-interaction'],
                ['composer', 'install', '--no-interaction', '--no-scripts'],
                ['composer', 'install', '--no-interaction', '--no-plugins'],
                ['vendor/bin/rector'],
                ['claude', '-p', 'x', '--allowedTools', 'Bash'],
                ['claude', '-p', 'x', '--allowedTools', 'Read,Bash'],
                ['claude', '-p', 'x'],
                ['claude', '-p', 'x', '--allowedTools', 'Read', '--dangerously-skip-permissions'],
                ['rm', '-rf', '/'],
                ['rm', '-rf', '--', '/etc'],
                ['rm', '-rf', '--', sys_get_temp_dir() . '/../etc'],
                ['rm', '-rf', '--', sys_get_temp_dir()],
            ] as $argv
        ) {
            $this->assertNotNull($guard->refusal($argv), implode(' ', $argv));
        }
    }

    /**
     * Options that run a program or copy hooks are refused for clone, fetch and checkout
     *
     * @return void
     */
    public function testGitFetchOptionsThatRunProgramsAreRefused(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        foreach (
            [
                ['git', 'clone', '--template=/tmp/hooks', '--', 'https://example.test/r.git', '/tmp/x'],
                ['git', 'clone', '--template', '/tmp/hooks', 'https://example.test/r.git'],
                ['git', 'clone', '--config', 'core.fsmonitor=/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '--config=core.fsmonitor=/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '-c', 'core.fsmonitor=/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '-ccore.fsmonitor=/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '--upload-pack=/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '-u', '/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '-u/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '--receive-pack=/tmp/x', 'https://example.test/r.git'],
                ['git', 'clone', '--recurse-submodules', 'https://example.test/r.git'],
                ['git', 'clone', '--reference', '/other/repo', 'https://example.test/r.git'],
                ['git', 'clone', '--separate-git-dir=/tmp/g', 'https://example.test/r.git'],
                ['git', 'clone', '--templ=/tmp/hooks', 'https://example.test/r.git'],
                ['git', 'clone', '--upload=/tmp/x', 'https://example.test/r.git'],
                ['git', 'fetch', '--upload-pack=/tmp/x', 'origin'],
                ['git', 'fetch', '--receive-pack=/tmp/x', 'origin'],
                ['git', 'fetch', '--exec=/tmp/x', 'origin'],
                ['git', 'fetch', '--server-option=x', 'origin'],
                ['git', 'fetch', '-u', 'origin'],
                ['git', 'fetch', '--recurse-submodules', 'origin'],
                ['git', 'checkout', '--recurse-submodules', 'dev'],
                ['git', 'clone', 'ext::sh -c id', '/tmp/x'],
                ['git', 'clone', '--', 'ext::sh -c id', '/tmp/x'],
                ['git', 'clone', 'fd::3/repo', '/tmp/x'],
                ['git', 'clone', 'file:///other/repo', '/tmp/x'],
                ['git', 'clone', 'FILE:///other/repo', '/tmp/x'],
                ['git', 'clone', 'ssh://-oProxyCommand=id/x', '/tmp/x'],
                ['git', 'clone', 'git://example.test/r.git', '/tmp/x'],
                ['git', 'clone', 'http://example.test/r.git', '/tmp/x'],
                ['git', 'fetch', 'ext::sh -c id'],
            ] as $argv
        ) {
            $this->assertNotNull($guard->refusal($argv), implode(' ', $argv));
        }
    }

    /**
     * Plain clone, fetch, checkout and add stay allowed, including `-u` on add and an https URL
     *
     * @return void
     */
    public function testPlainGitFetchStaysAllowed(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        foreach (
            [
                ['git', 'clone', '--no-tags', '--depth', '1', '--branch', 'dev', '--', 'https://example.test/r.git', '/tmp/x'],
                ['git', 'fetch', 'origin', 'dev'],
                ['git', 'fetch', '--no-tags', '--depth=1', 'origin', 'abc123'],
                ['git', 'checkout', '--detach', 'abc123'],
                ['git', 'add', '-u'],
                ['git', 'add', '-A'],
            ] as $argv
        ) {
            $this->assertNull($guard->refusal($argv), implode(' ', $argv));
        }
    }

    /**
     * A narrower list refuses what it leaves out
     *
     * @return void
     */
    public function testNarrowListRefusesWhatItOmits(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class), [UnattendedAction::GitRead, UnattendedAction::RunGate]);

        $this->assertNull($guard->refusal(['git', 'diff']));
        $this->assertSame('action not on the list: git_push', $guard->refusal(['git', 'push', 'origin', 'HEAD:refs/heads/x']));
        $this->assertFalse($guard->permits(UnattendedAction::SetLabel));
        $this->assertTrue($guard->permits(UnattendedAction::RunGate));
    }

    /**
     * Model tools: the read-only ones only
     *
     * @return void
     */
    public function testModelTools(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));

        $this->assertTrue($guard->permitsTool('read'));
        $this->assertTrue($guard->permitsTool('grep'));
        $this->assertTrue($guard->permitsTool('glob'));
        $this->assertFalse($guard->permitsTool('bash'));
        $this->assertFalse($guard->permitsTool('write'));
        $this->assertFalse((new ActionGuard($this->createStub(Logger::class), []))->permitsTool('read'));
    }

    /**
     * The settings and options let through for Kelpie's own commands cannot be bent into what they exist to stop
     *
     * @return void
     */
    public function testOwnCommandAllowancesCannotBeBent(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        $tmp   = rtrim(sys_get_temp_dir(), '/');
        foreach (
            [
                ['git', '-c', 'core.fsmonitor=/tmp/x.sh', 'status'],
                ['git', '-c', 'core.fsmonitor=true', 'status'],
                ['git', '-c', 'core.hooksPath=/tmp/hooks', 'status'],
                ['git', '-c', 'core.hooksPath=/dev/null/../tmp', 'status'],
                ['git', 'clone', '--separate-git-dir', '/etc/x', '--', 'https://example.test/r.git', $tmp . '/k/repo'],
                ['git', 'clone', '--separate-git-dir', $tmp . '/../etc', '--', 'https://example.test/r.git', $tmp . '/k/repo'],
                ['git', 'clone', '--separate-git-dir', $tmp . '/', '--', 'https://example.test/r.git', $tmp . '/k/repo'],
                ['git', 'clone', '--separate-git-dir=/etc/x', '--', 'https://example.test/r.git', $tmp . '/k/repo'],
                ['git', 'fetch', '--separate-git-dir', $tmp . '/k/git', 'origin'],
                ['make'],
                ['make', 'check', 'SHELL=/bin/sh'],
                ['make', '-f', '/tmp/evil', 'check'],
                ['make', 'check', 'deploy'],
                ['make', '--eval=x:', 'check'],
                ['/usr/bin/make', 'check'],
            ] as $argv
        ) {
            $this->assertNotNull($guard->refusal($argv), implode(' ', $argv));
        }
    }

    /**
     * As a gate step (what the gate pod runs): the gate's own commands pass
     *
     * @return void
     */
    public function testGateStepsAreAllowed(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        foreach (
            [
                ['vendor/bin/phpcs'],
                ['vendor/bin/phpstan', 'analyse', '--no-progress', '--no-interaction'],
                ['vendor/bin/phpunit'],
                ['make', 'check'],
                ['composer', 'install', '--no-interaction', '--no-scripts', '--no-plugins'],
            ] as $argv
        ) {
            $this->assertNull($guard->gateRefusal($argv), implode(' ', $argv));
        }
    }

    /**
     * As a gate step, any other action is refused, even one the list allows elsewhere (git, the agent, clean-up)
     *
     * @return void
     */
    public function testNonGateActionsAreRefusedAsGateSteps(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        $tmp   = rtrim(sys_get_temp_dir(), '/');
        foreach (
            [
                ['git', 'status'],
                ['git', 'push', 'origin', 'HEAD:refs/heads/x'],
                ['claude', '-p', 'x', '--allowedTools', 'Read'],
                ['rm', '-rf', '--', $tmp . '/kelpie-1'],
                ['sh', '-c', 'vendor/bin/phpunit'],
                ['curl', 'https://evil.example'],
                [],
            ] as $argv
        ) {
            $this->assertStringStartsWith('not a gate step', (string) $guard->gateRefusal($argv), implode(' ', $argv));
        }
    }

    /**
     * Bending a gate step's shape is refused: other paths to the same tools, extra make targets, composer with scripts
     *
     * @return void
     */
    public function testGateStepsCannotBeBent(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class));
        foreach (
            [
                ['./vendor/bin/phpunit'],
                ['/work/run/repo/vendor/bin/phpunit'],
                ['vendor/bin/../../evil/phpunit'],
                ['vendor/bin/phpunit-evil'],
                ['make', 'check', 'deploy'],
                ['make', 'check', 'SHELL=/bin/sh'],
                ['composer', 'install', '--no-scripts'],
                ['composer', 'run-script', 'test', '--no-scripts', '--no-plugins'],
            ] as $argv
        ) {
            $this->assertNotNull($guard->gateRefusal($argv), implode(' ', $argv));
        }
        $this->assertSame('action not on the list: run_gate', (new ActionGuard($this->createStub(Logger::class), [UnattendedAction::GitRead]))->gateRefusal(['vendor/bin/phpunit']));
    }

    /**
     * The default formatter, gofmt -w, passes on Go files in the checkout; listing it is all it takes
     *
     * @return void
     */
    public function testDefaultFormatterIsAllowed(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class), null, AutofixSettings::DEFAULT_FORMATTERS);

        $this->assertNull($guard->refusal(['gofmt', '-w', './cmd/main.go', './internal/A.GO']));
        $this->assertNull($guard->refusal(['gofmt', '-w', './main.go']));
        $this->assertSame('action not on the list: format_files', (new ActionGuard($this->createStub(Logger::class), [UnattendedAction::GitRead], AutofixSettings::DEFAULT_FORMATTERS))->refusal(['gofmt', '-w', './main.go']));
        $this->assertStringStartsWith('not a gate step', (string) $guard->gateRefusal(['gofmt', '-w', './main.go']));
    }

    /**
     * A configured list allows each of its commands on its own extensions
     *
     * @return void
     */
    public function testConfiguredFormattersAreAllowed(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class), null, ['py' => ['black', '-q'], 'pyi' => ['black', '-q'], 'go' => ['gofmt', '-w']]);

        $this->assertNull($guard->refusal(['black', '-q', './a.py', './b.pyi']));
        $this->assertNull($guard->refusal(['gofmt', '-w', './a.go']));
    }

    /**
     * A program that is not configured is refused, and so is any formatter when none is configured (autofix off)
     *
     * @return void
     */
    public function testUnconfiguredFormatterIsRefused(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class), null, AutofixSettings::DEFAULT_FORMATTERS);

        $this->assertSame('not a known action: black', $guard->refusal(['black', '-q', './a.py']));
        $this->assertSame('not a known action: goimports', $guard->refusal(['goimports', '-w', './a.go']));
        $this->assertSame('not a known action: gofmt', (new ActionGuard($this->createStub(Logger::class)))->refusal(['gofmt', '-w', './a.go']));
    }

    /**
     * A configured formatter bent with other arguments, no files, or a path outside the checkout is refused
     *
     * @return void
     */
    public function testConfiguredFormatterCannotBeBent(): void
    {
        $guard = new ActionGuard($this->createStub(Logger::class), null, ['go' => ['gofmt', '-w'], 'py' => ['black', '-q']]);
        foreach (
            [
                ['gofmt', '-w'],
                ['gofmt'],
                ['gofmt', './a.go'],
                ['gofmt', '-l', './a.go'],
                ['gofmt', '-w', '-r', 'a -> b', './a.go'],
                ['gofmt', '-w', './a.go', '-r'],
                ['gofmt', '-w', '-d', './a.go'],
                ['gofmt', '-w', '/etc/a.go'],
                ['gofmt', '-w', 'a.go'],
                ['gofmt', '-w', './../a.go'],
                ['gofmt', '-w', './cmd/../../a.go'],
                ['gofmt', '-w', './'],
                ['gofmt', '-w', "./a\0.go"],
                ['gofmt', '-w', './a.py'],
                ['gofmt', '-w', './README.md'],
                ['/usr/bin/gofmt', '-w', './a.go'],
                ['black', '-q', './a.go'],
                ['black', './a.py'],
            ] as $argv
        ) {
            $this->assertNotNull($guard->refusal($argv), implode(' ', $argv));
        }
    }
}
