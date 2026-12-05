<?php

declare(strict_types=1);

namespace Kelpie\Service\Autofix;

use Kelpie\DataTransferObject\AutofixSettings;
use Kelpie\Sandbox\ProcessRunnerInterface as ProcessRunner;
use Psr\Log\LoggerInterface as Logger;

/**
 * Runs the language formatter on the files a fix changed, before Kelpie commits it
 *
 * A fix whose code is not formatted fails a CI that checks formatting (`gofmt -l`, `make check`), so every file a fix
 * touches is formatted in the checkout first, by the formatter for its extension (`KELPIE_FORMATTERS`; by default
 * `gofmt -w` for `.go`). Only regular files whose real path is inside the checkout are passed, each as `./path`, which
 * is what the unattended action guard allows a configured formatter (`format_files`). A formatter that fails (a syntax
 * error) or cannot be started refuses the push: Kelpie does not push code it could not format. Files of other
 * extensions are left as they are.
 *
 * It runs in the worker, not the gate pod, because it must write the checkout. So a formatter must be one that runs no
 * code from the repository it formats: gofmt only parses. A formatter that loads a configuration file as code (a
 * JavaScript config, a PHP config) does not belong in the list.
 *
 * @see \Kelpie\Tests\Service\Autofix\FormatServiceTest PHPUnit test case
 */
final class FormatService
{
    private const int TIMEOUT = 120;

    /**
     * Constructor
     *
     * @param Logger                      $logger     Logger
     * @param ProcessRunner               $runner     Runs the formatter
     * @param array<string, list<string>> $formatters Extension (no dot, lower case) => program and arguments; the files are appended
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly ProcessRunner $runner,
        private readonly array $formatters = AutofixSettings::DEFAULT_FORMATTERS,
    ) {
    }

    /**
     * Format the files a fix changed that have a formatter
     *
     * @param string   $directory The checkout
     * @param string[] $paths     The changed paths, relative to the checkout; deleted ones are skipped
     *
     * @return ?string Null when every file with a formatter was formatted (or none has one); why not, a sentence, otherwise
     */
    public function format(string $directory, array $paths): ?string
    {
        $byExtension = [];
        $root        = realpath($directory);
        foreach ($paths as $path) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $real      = realpath($directory . '/' . $path);
            if (isset($this->formatters[$extension]) && is_file($directory . '/' . $path) && !is_link($directory . '/' . $path) && $root !== false && $real !== false && str_starts_with($real, $root . '/')) {
                $byExtension[$extension][] = './' . preg_replace('#^(\./)+#', '', $path);
            }
        }

        foreach ($byExtension as $extension => $files) {
            $argv   = [...$this->formatters[$extension], ...$files];
            $result = $this->runner->run($argv, $directory, ['HOME' => dirname($directory), 'PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin')], self::TIMEOUT);
            if ($result->exitCode === 0 && !$result->timedOut) {
                continue;
            }

            $program = $argv[0];
            $named   = '`' . implode('`, `', array_map(static function (string $file): string {
                return substr($file, 2);
            }, $files)) . '`';
            $this->logger->info('Autofix formatter refused the change', ['exit_code' => $result->exitCode, 'program' => $program]);
            if ($result->exitCode === -1 && !$result->timedOut) {
                return '`' . $program . '` could not be started where I run, so I could not format ' . $named . ' and did not push unformatted code.';
            }
            $said = trim((string) preg_replace('/\s+/', ' ', mb_substr(str_replace($directory . '/', '', trim($result->stderr . "\n" . $result->stdout)), 0, 400)));

            return '`' . $program . '` could not format ' . $named . ($result->timedOut ? ' in time' : '') . ($said === '' ? '' : ': ' . $said) . '. I do not push code I could not format.';
        }

        return null;
    }
}
