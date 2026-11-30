<?php

declare(strict_types=1);

namespace Kelpie\Service\Triage;

use Closure;
use Kelpie\DataTransferObject\CodeExcerpt;
use Kelpie\DataTransferObject\Thread;
use Kelpie\GitLab\CodeSearch;
use Kelpie\GitLab\FileReader;
use Psr\Log\LoggerInterface as Logger;

/**
 * The code a review thread is about, at the MR's head, for triage to judge the finding against
 *
 * The location is the thread's position, or else the first `path:line` its finding names (a
 * finding posted as a general note still names its line). The excerpt is the lines around it,
 * numbered, and capped, so a finding that later commits overtook, or one that needs the code to
 * judge, is not judged from its text alone.
 *
 * Beyond that one file, `related()` reads the other code the thread names: files by path (`internal/daemon/auth.go`,
 * with or without a line) and the definitions of the functions and types it names (`` `RequireRole` ``,
 * `Server.Handle()`), found with GitLab's code search at the same head. A finding about a request's path through
 * middleware is then judged with the middleware in view, not from the handler alone. `wanted()` reads what the
 * triage model asks for when the code shown is not enough, so it can look before it asks a person.
 *
 * @see \Kelpie\Tests\Service\Triage\CodeContextServiceTest PHPUnit test case
 */
final class CodeContextService
{
    /**
     * Lines shown on each side of the line the thread names
     */
    public const int AROUND = 40;

    /**
     * The most characters of code shown
     */
    public const int MAX_CHARS = 12000;

    /**
     * The most excerpts `related()` adds, and the most `wanted()` adds
     */
    public const int MAX_RELATED = 6;

    /**
     * The most characters of code all related excerpts of one thread hold together, and one of them alone
     */
    public const int RELATED_CHARS = 24000;

    public const int RELATED_EXCERPT_CHARS = 6000;

    /**
     * The most names (identifiers) of one thread searched for; GitLab rate-limits search
     */
    private const int MAX_NAMES = 4;

    /**
     * The most paths of one thread read beyond the one it is on
     */
    private const int MAX_PATHS = 4;

    /**
     * Lines shown before a definition, and from it on; and around a line a thread names in another file
     */
    private const int DEFINITION_BEFORE = 3;

    private const int DEFINITION_AFTER = 45;

    private const int RELATED_AROUND = 25;

    /**
     * Lines shown of a file named without a line
     */
    private const int FILE_HEAD = 80;

    /**
     * Extensions that make a word with no directory a file name (`auth.go`), not a qualified name (`api.Max`)
     */
    private const string CODE_EXTENSIONS = 'go|php|py|js|mjs|cjs|ts|tsx|jsx|rb|rs|java|kt|kts|c|h|cc|cpp|hpp|cs|swift|scala|sh|bash|sql|vue|svelte|ya?ml|json|toml|tf|proto';

    /**
     * Test files by the usual conventions; a definition found only in tests is not the one a finding means
     */
    private const string TEST_FILE = '#(^|/)(tests?|__tests__|spec|testdata)/|_test\.go$|Test\.php$|\.(test|spec)\.[cm]?[jt]sx?$|(^|/)test_[^/]*\.py$|_test\.py$#';

    /**
     * Words that are never worth a search
     */
    private const array COMMON_WORDS = [
        'and', 'any', 'args', 'array', 'bool', 'boolean', 'byte', 'bytes', 'class', 'const', 'context', 'ctx', 'data', 'def', 'default', 'else',
        'err', 'error', 'false', 'float', 'for', 'func', 'function', 'get', 'int', 'interface', 'let', 'map', 'new', 'nil', 'none', 'not',
        'null', 'object', 'parent', 'private', 'protected', 'public', 'return', 'run', 'self', 'set', 'static', 'str', 'string', 'struct',
        'the', 'this', 'true', 'type', 'undefined', 'var', 'void', 'with',
    ];

    /**
     * Files commonly named without an extension, taken as a path in a finding's `path:line`
     */
    private const string BARE_FILES = 'Dockerfile|Containerfile|Makefile|Jenkinsfile|Procfile|Gemfile|Vagrantfile|CHANGELOG|LICENSE|README';

    /**
     * Raw file text read during this service's run, by project, sha and path; null is cached too
     *
     * @var array<string, array<string, array<string, ?string>>>
     */
    private array $fileText = [];

    /**
     * Definitions found during this service's run, by project, sha and name; null is cached too
     *
     * @var array<string, ?CodeExcerpt>
     */
    private array $definitions = [];

    /**
     * Constructor
     *
     * @param Logger      $logger Logger
     * @param FileReader  $files  Reads a file at a commit
     * @param ?CodeSearch $search Finds where a name is defined; null reads named files only
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly FileReader $files,
        private readonly ?CodeSearch $search = null,
    ) {
    }

    /**
     * The other code the thread names: files by path, and the definitions of functions and types it names
     *
     * Read from the finding and the replies, at the MR's head; what `$shown` already covers is left out.
     *
     * @param string       $project The project ID or path
     * @param string       $sha     The MR's head
     * @param Thread       $thread  The thread
     * @param ?CodeExcerpt $shown   The excerpt of the file the thread is on, when there is one
     *
     * @return list<CodeExcerpt>
     */
    public function related(string $project, string $sha, Thread $thread, ?CodeExcerpt $shown = null): array
    {
        $text = $thread->body;
        foreach ($thread->replies as $reply) {
            $text .= "\n" . $reply['body'];
        }

        return $this->excerptsOf($project, $sha, $this->namedIn($text), $shown === null || $shown->text === '' ? [] : [$shown]);
    }

    /**
     * The code the triage model asked for: each want a path (`path` or `path:line`) or a function or type name
     *
     * @param string        $project The project ID or path
     * @param string        $sha     The MR's head
     * @param string[]      $wants   What was asked for, untrusted
     * @param CodeExcerpt[] $shown   What was already shown, left out
     *
     * @return list<CodeExcerpt>
     */
    public function wanted(string $project, string $sha, array $wants, array $shown = []): array
    {
        $clean = [];
        foreach (array_slice($wants, 0, self::MAX_RELATED) as $want) {
            $want = trim($want, " \t\n\r`'\"");
            if ($want !== '' && strlen($want) <= 200) {
                $clean[] = $want;
            }
        }

        return $this->excerptsOf($project, $sha, $clean, $shown);
    }

    /**
     * `wanted()` at one project and head, in the shape `TriageService::triage()` takes
     *
     * @param string $project The project ID or path
     * @param string $sha     The MR's head
     *
     * @return Closure(list<string>, list<CodeExcerpt>): list<CodeExcerpt>
     */
    public function wantedAt(string $project, string $sha): Closure
    {
        return function (array $wants, array $shown) use ($project, $sha): array {
            return $this->wanted($project, $sha, $wants, $shown);
        };
    }

    /**
     * The excerpt for the thread, empty when it names no readable file and line
     *
     * @param string $project The project ID or path
     * @param string $sha     The MR's head
     * @param Thread $thread  The thread
     *
     * @return CodeExcerpt
     */
    public function excerpt(string $project, string $sha, Thread $thread): CodeExcerpt
    {
        [$path, $line] = $this->location($thread);
        if ($path === '' || $sha === '') {
            return new CodeExcerpt();
        }
        $text = $this->readFile($project, $path, $sha);
        if ($text === null || str_contains($text, "\0")) {
            return new CodeExcerpt();
        }
        $lines = explode("\n", $text);
        $line  = max(1, min($line, count($lines)));
        // The window shrinks around the line until it fits, so the line itself is always shown
        $around = self::AROUND;
        while (true) {
            $from = max(1, $line - $around);
            $to   = min(count($lines), $line + $around);
            $out  = '';
            for ($n = $from; $n <= $to; $n++) {
                $out .= sprintf("%5d  %s\n", $n, $lines[$n - 1]);
            }
            if (strlen($out) <= self::MAX_CHARS || $around === 0) {
                break;
            }
            $around = intdiv($around, 2);
        }
        if (strlen($out) > self::MAX_CHARS) {
            $marker = "\n[code excerpt truncated at " . self::MAX_CHARS . " characters]\n";
            $out    = substr($out, 0, self::MAX_CHARS - strlen($marker)) . $marker;
        }
        $this->logger->debug('Triage code context', ['path' => $path, 'from' => $from, 'to' => $to]);

        return new CodeExcerpt($path, $from, $to, $sha, $out);
    }

    /**
     * Read each want, in order, within the count and size budgets, leaving out what is already shown
     *
     * @param string        $project The project ID or path
     * @param string        $sha     The MR's head
     * @param string[]      $wants   Paths and names
     * @param CodeExcerpt[] $shown   What is already shown
     *
     * @return list<CodeExcerpt>
     */
    private function excerptsOf(string $project, string $sha, array $wants, array $shown): array
    {
        if ($sha === '') {
            return [];
        }

        $out    = [];
        $budget = self::RELATED_CHARS;
        foreach ($wants as $want) {
            if (count($out) >= self::MAX_RELATED) {
                break;
            }
            $excerpt = $this->pathOf($want) !== null ? $this->fileExcerpt($project, $sha, $want) : $this->definition($project, $sha, $want);
            if ($excerpt === null || $excerpt->text === '' || strlen($excerpt->text) > $budget || $this->covered($excerpt, [...$shown, ...$out])) {
                continue;
            }
            $budget -= strlen($excerpt->text);
            $out[]   = $excerpt;
        }
        $this->logger->debug('Triage related code', ['excerpts' => count($out), 'wants' => count($wants)]);

        return $out;
    }

    /**
     * The paths a text names, then the names in it worth a search for their definition
     *
     * @param string $text The finding and the replies
     *
     * @return list<string> Paths (`path` or `path:line`) first, then names
     */
    private function namedIn(string $text): array
    {
        $paths = [];
        $names = [];

        preg_match_all('/`([^`\n]{1,160})`/', $text, $spans);
        foreach ($spans[1] as $span) {
            if ($this->pathOf($span) !== null) {
                $paths[] = $span;

                continue;
            }
            foreach ($this->namesIn($span) as $name) {
                $names[] = $name;
            }
        }

        // A path:line or a path with a directory in the prose, outside backticks
        preg_match_all('#(?<![\w./-])((?:[\w.-]+/)+[\w.-]+\.\w+(?::\d+)?)#', $text, $found);
        foreach ($found[1] as $path) {
            $paths[] = $path;
        }
        // A call written in the prose: Name()
        preg_match_all('/(?<![\w.$>:])([A-Za-z_]\w{2,})\(\)/', $text, $calls);
        foreach ($calls[1] as $name) {
            $names[] = $name;
        }

        $paths = array_slice(array_values(array_unique($paths)), 0, self::MAX_PATHS);
        $names = array_slice(array_values(array_unique($names)), 0, self::MAX_NAMES);

        return [...$paths, ...$names];
    }

    /**
     * The names in a code span worth a search: the last part of a qualified name, and its first part when that is a type
     *
     * @param string $span The code span's text
     *
     * @return list<string>
     */
    private function namesIn(string $span): array
    {
        $span  = (string) preg_replace('/\(.*$/s', '', trim($span));
        $parts = preg_split('/::|->|\.|#/', $span) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), static function (string $part): bool {
            return preg_match('/^\$?[A-Za-z_]\w*$/', $part) === 1;
        }));
        if ($parts === [] || count($parts) !== count(preg_split('/::|->|\.|#/', $span) ?: [])) {
            return [];
        }

        $names = [ltrim($parts[count($parts) - 1], '$')];
        if (count($parts) > 1 && ctype_upper($parts[0][0])) {
            $names[] = $parts[0];
        }

        return array_values(array_filter($names, static function (string $name): bool {
            return strlen($name) >= 3 && !str_starts_with($name, '$') && !in_array(strtolower($name), self::COMMON_WORDS, true);
        }));
    }

    /**
     * A want's path and line when it names a file: with a directory, a code extension, or a common bare file name
     *
     * @param string $want The want
     *
     * @return ?array{0: string, 1: ?int}
     */
    private function pathOf(string $want): ?array
    {
        if (preg_match('#^((?:[\w.-]+/)*[\w.-]+)(?::(\d+))?$#', trim($want), $m) !== 1) {
            return null;
        }
        $path = $m[1];
        $name = basename($path);
        $file = str_contains($path, '/') ? preg_match('/^[\w-][\w.-]*\.\w+$/', $name) === 1 : preg_match('/^[\w-][\w.-]*\.(?:' . self::CODE_EXTENSIONS . ')$/', $name) === 1;
        if (!$file && preg_match('/^(?:' . self::BARE_FILES . ')$/', $name) !== 1) {
            return null;
        }
        if (!$this->safePath($path)) {
            return null;
        }

        return [$path, isset($m[2]) ? (int) $m[2] : null];
    }

    /**
     * Lines of a file a want names: around its line, or the top of the file
     *
     * @param string $project The project ID or path
     * @param string $sha     The MR's head
     * @param string $want    The path, with or without `:line`
     *
     * @return ?CodeExcerpt
     */
    private function fileExcerpt(string $project, string $sha, string $want): ?CodeExcerpt
    {
        $where = $this->pathOf($want);
        if ($where === null) {
            return null;
        }
        [$path, $line] = $where;

        return $line === null ? $this->lines($project, $sha, $path, 1, self::FILE_HEAD) : $this->lines($project, $sha, $path, $line - self::RELATED_AROUND, $line + self::RELATED_AROUND);
    }

    /**
     * Where a name is defined, found with the code search at the head, as the lines from its definition on
     *
     * A definition in a test file is passed over: the finding means the code under test.
     *
     * @param string $project The project ID or path
     * @param string $sha     The MR's head
     * @param string $name    The name
     *
     * @return ?CodeExcerpt
     */
    private function definition(string $project, string $sha, string $name): ?CodeExcerpt
    {
        if ($this->search === null || preg_match('/^[A-Za-z_]\w{2,}$/', $name) !== 1) {
            return null;
        }
        $key = $project . "\0" . $sha . "\0" . $name;
        if (array_key_exists($key, $this->definitions)) {
            return $this->definitions[$key];
        }

        $found   = null;
        $hits    = $this->search->blobs($project, $name, $sha) ?? [];
        $quote   = preg_quote($name, '/');
        $keyword = '(?:^|[^\w$])(?:func\s+(?:\([^)]*\)\s*)?|type\s+|(?:class|interface|trait|enum|struct|function|def|fn|module|record|protocol|object)\s+|(?:const|var|let|val)\s+)' . $quote . '\b';
        $assign  = '(?:^|[^\w$.])' . $quote . '\s*(?::=|=)\s*(?:func\b|function\b|async\b|\([^)]*\)\s*=>)';
        $regex   = '/' . $keyword . '|' . $assign . '/';
        foreach ($hits as $hit) {
            if (preg_match(self::TEST_FILE, $hit['path']) === 1 || !$this->safePath($hit['path'])) {
                continue;
            }
            foreach (explode("\n", $hit['data']) as $offset => $text) {
                if (preg_match($regex, $text) === 1) {
                    $line  = $hit['startline'] + $offset;
                    $found = $this->lines($project, $sha, $hit['path'], $line - self::DEFINITION_BEFORE, $line + self::DEFINITION_AFTER);

                    break 2;
                }
            }
        }

        $this->definitions[$key] = $found;

        return $found;
    }

    /**
     * Numbered lines of a file at the head, clamped to it and cut to one related excerpt's size
     *
     * @param string $project The project ID or path
     * @param string $sha     The head
     * @param string $path    The file
     * @param int    $from    The first line wanted
     * @param int    $to      The last line wanted
     *
     * @return ?CodeExcerpt Null when the file cannot be read or is binary
     */
    private function lines(string $project, string $sha, string $path, int $from, int $to): ?CodeExcerpt
    {
        $text = $this->readFile($project, $path, $sha);
        if ($text === null || str_contains($text, "\0")) {
            return null;
        }
        $lines = explode("\n", $text);
        $from  = max(1, min($from, count($lines)));
        $to    = max($from, min($to, count($lines)));
        $out   = '';
        for ($n = $from; $n <= $to; $n++) {
            $row = sprintf("%5d  %s\n", $n, $lines[$n - 1]);
            if (strlen($out) + strlen($row) > self::RELATED_EXCERPT_CHARS) {
                $to   = $n - 1;
                $out .= '[cut at ' . self::RELATED_EXCERPT_CHARS . " characters]\n";

                break;
            }
            $out .= $row;
        }

        return $to < $from ? null : new CodeExcerpt($path, $from, $to, $sha, $out);
    }

    /**
     * Whether an excerpt's lines are already shown by another of the same file
     *
     * @param CodeExcerpt   $excerpt The new excerpt
     * @param CodeExcerpt[] $shown   What is shown
     *
     * @return bool
     */
    private function covered(CodeExcerpt $excerpt, array $shown): bool
    {
        foreach ($shown as $other) {
            if ($other->path === $excerpt->path && $other->from <= $excerpt->from && $other->to >= $excerpt->to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The raw file text, fetched at most once per project, sha and path for this service instance
     *
     * @param string $project The project ID or path
     * @param string $path    The file's path in the repository
     * @param string $sha     The commit
     *
     * @return ?string
     */
    private function readFile(string $project, string $path, string $sha): ?string
    {
        if (!array_key_exists($project, $this->fileText)) {
            $this->fileText[$project] = [];
        }
        if (!array_key_exists($sha, $this->fileText[$project])) {
            $this->fileText[$project][$sha] = [];
        }
        if (!array_key_exists($path, $this->fileText[$project][$sha])) {
            $this->fileText[$project][$sha][$path] = $this->files->read($project, $path, $sha);
        }

        return $this->fileText[$project][$sha][$path];
    }

    /**
     * The file and line the thread is about: its position, or the first `path:line` in its text
     *
     * @param Thread $thread The thread
     *
     * @return array{0: string, 1: int} An empty path when there is none
     */
    private function location(Thread $thread): array
    {
        if ($thread->filePath !== null && $this->safePath($thread->filePath)) {
            if ($thread->line === null) {
                return ['', 0];
            }

            return [$thread->filePath, $thread->line];
        }
        // A path names a directory or an extension, or is a common file with none (Dockerfile): a bare word:number such as
        // localhost:8420 is not taken for a file, and cannot shadow the real path:line after it
        $pattern = '#(?<![\w./-])((?:[\w.-]+/)*(?:[\w.-]+\.\w+|' . self::BARE_FILES . ')|(?:[\w.-]+/)+[\w.-]+):(\d+)#';
        if (preg_match($pattern, $thread->body, $m) === 1 && $this->safePath($m[1])) {
            return [$m[1], (int) $m[2]];
        }

        return ['', 0];
    }

    /**
     * Whether a path from a thread is a plain path inside the repository
     *
     * @param string $path The path
     *
     * @return bool
     */
    private function safePath(string $path): bool
    {
        return $path !== '' && !str_starts_with($path, '/') && !in_array('..', explode('/', $path), true) && strlen($path) <= 300;
    }
}
