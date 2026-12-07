<?php
declare(strict_types=1);
/*
 * Minimal test harness: no PHPUnit, no Composer. The plugin ships no
 * dependencies, so its tests must not need any either.
 */

final class TsTest
{
    public static int $checks = 0;
    public static int $failures = 0;

    /** @var list<string> */
    private static array $tempDirs = [];

    private static int $tempCounter = 0;

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    public static function section(string $title): void
    {
        echo "\n== " . $title . " ==\n";
    }

    public static function ok(string $label, bool $cond, string $detail = ''): void
    {
        self::$checks++;
        if ($cond) {
            printf("  PASS  %s\n", $label);
            return;
        }
        self::$failures++;
        printf("  FAIL  %s%s\n", $label, $detail !== '' ? "  ($detail)" : '');
    }

    public static function eq(string $label, mixed $expected, mixed $actual): void
    {
        self::ok(
            $label,
            $expected === $actual,
            'expected ' . self::describe($expected) . ', got ' . self::describe($actual)
        );
    }

    /** Asserts that $fn throws TemplateStudioException with the given code. */
    public static function throwsCode(string $label, string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (\TemplateStudio\Error\TemplateStudioException $e) {
            self::ok($label, $e->errorCode === $code, 'got code ' . $e->errorCode . ' — ' . $e->getMessage());
            return;
        } catch (\Throwable $e) {
            self::ok($label, false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage());
            return;
        }
        self::ok($label, false, 'no exception thrown');
    }

    public static function skip(string $label): void
    {
        echo "  SKIP  " . $label . "\n";
    }

    /*
     * Fixtures on disk carry a `.xml.fixture` suffix, not `.xml`.
     *
     * The Community Apps submission scan walks every *.xml file in the
     * repository and treats it as a Docker template, so a fixture stored as
     * `malformed-unclosed.xml` is reported to CA as a broken app and
     * `plex.xml` as a duplicate of binhex's Plex. The suffix keeps the corpus
     * byte-identical while making it invisible to that scan.
     *
     * Callers keep using the logical name (`path-only.xml`) so assertions and
     * failure messages read the same as before.
     */
    public const FIXTURE_SUFFIX = '.fixture';

    public static function fixture(string $name): string
    {
        return self::resolveFixture(self::root() . '/tests/fixtures/xml/' . $name);
    }

    public static function realWorld(string $name): string
    {
        // Accept both `plex.xml` and `real-world/plex.xml`.
        $path = str_contains($name, '/')
            ? self::root() . '/tests/fixtures/xml/' . $name
            : self::root() . '/tests/fixtures/xml/real-world/' . $name;

        return self::resolveFixture($path);
    }

    private static function resolveFixture(string $path): string
    {
        if (!is_file($path) && is_file($path . self::FIXTURE_SUFFIX)) {
            return $path . self::FIXTURE_SUFFIX;
        }

        return $path;
    }

    /**
     * Every fixture as logical filename => on-disk path.
     *
     * Iterates the corpus in sorted order so a failing run names the same file
     * on every machine, and keys by the logical name so tests can index into
     * the result with `$byName['plex.xml']`.
     *
     * @return array<string, string>
     */
    public static function corpus(): array
    {
        $suffix = '/*.xml' . self::FIXTURE_SUFFIX;
        $files  = array_merge(
            glob(self::root() . '/tests/fixtures/xml' . $suffix) ?: [],
            glob(self::root() . '/tests/fixtures/xml/real-world' . $suffix) ?: []
        );
        sort($files);

        $corpus = [];
        foreach ($files as $file) {
            $corpus[basename($file, self::FIXTURE_SUFFIX)] = $file;
        }

        return $corpus;
    }

    /** Isolated writable directory, removed by cleanup(). */
    public static function tempDir(string $label = 'tmp'): string
    {
        self::$tempCounter++;
        // Unique per run, not merely per process.
        //
        // This used to be "pid + counter", and it failed about one run in eight
        // on Windows: PIDs are reused, so a run could land on a directory left
        // behind by an earlier run that crashed before cleanup() — and then
        // "create my-alpha.xml" failed with "already exists" in a suite that is
        // supposed to start from an empty directory. 385 such directories had
        // accumulated in the temp folder. The random suffix removes the
        // collision; the sweep below removes the accumulation.
        $dir = sys_get_temp_dir() . '/ts-tests-' . getmypid() . '-' . self::$tempCounter . '-'
            . bin2hex(random_bytes(4)) . '-' . preg_replace('/[^a-z0-9-]/i', '', $label);
        // A directory of this name must never be reused. If it somehow exists,
        // clear it: inheriting another run's files is how the flake above
        // happened, and an empty start is the only thing a test may assume.
        if (is_dir($dir)) {
            self::removeTree($dir);
        }
        if (!@mkdir($dir, 0700, true)) {
            throw new RuntimeException('Could not create temp dir ' . $dir);
        }
        self::$tempDirs[] = $dir;
        return $dir;
    }

    public static function write(string $dir, string $name, string $bytes): string
    {
        $path = $dir . '/' . $name;
        $parent = dirname($path);
        if (!is_dir($parent)) {
            @mkdir($parent, 0700, true);
        }
        file_put_contents($path, $bytes);
        return $path;
    }

    public static function summary(): int
    {
        self::cleanup();
        // A run that crashed leaves its directories behind, and those are what
        // the next run collided with. Sweep them at the end of a run that did
        // not crash, so the accumulation cannot survive.
        self::sweepStaleTempDirs();
        echo "\n", self::$failures === 0
            ? 'ALL PASS (' . self::$checks . " assertions)\n"
            : self::$failures . ' of ' . self::$checks . " assertions FAILED\n";
        return self::$failures === 0 ? 0 : 1;
    }

    /**
     * Remove temp directories left by earlier runs of this suite.
     *
     * The age test is on the directory NAME, not on mtime: a directory's mtime
     * follows its children, so a suite that wrote into it just before crashing
     * leaves a "fresh" mtime and survives an mtime-based sweep — which is
     * exactly what happened (250 stale directories survived a sweep meant to
     * remove them). Names start with the pid, so the pid is checked instead:
     * a directory whose pid is still running belongs to a concurrent run and is
     * left alone.
     *
     * Only our own `ts-tests-<pid>-<n>-<rand>-<label>` prefix is ever touched.
     * This is maintenance, not an assertion: it must never fail a run.
     */
    private static function sweepStaleTempDirs(): void
    {
        foreach (@glob(sys_get_temp_dir() . '/ts-tests-*') ?: [] as $dir) {
            if (!preg_match('#/ts-tests-(\d+)-#', $dir, $m)) {
                continue;
            }
            $pid = (int)$m[1];
            if ($pid === getmypid() || self::pidIsRunning($pid)) {
                continue;
            }
            self::removeTree($dir);
        }
    }

    /** Is another process with this pid alive? Cheap, and errs towards "yes". */
    private static function pidIsRunning(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (is_dir('/proc')) {
            return is_dir('/proc/' . $pid);
        }
        // No /proc: ask the shell. A failure here means "assume alive", because
        // deleting another run's directory is worse than leaving a stale one.
        $out = @shell_exec('ps -p ' . $pid . ' 2>/dev/null');
        return is_string($out) && trim($out) !== '';
    }

    private static function cleanup(): void
    {
        foreach (self::$tempDirs as $dir) {
            self::removeTree($dir);
        }
        self::$tempDirs = [];
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            // Git writes loose objects and pack files read-only. On Windows
            // unlink() then fails, so a directory holding a real repository
            // could never be removed — measured: the phase4git directory
            // survived every run while everything else was cleaned. chmod
            // first, and only then try; on Unix this is a no-op the mode
            // already permits.
            if (!@unlink($path)) {
                @chmod($path, 0666);
                @unlink($path);
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (@scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path . '/' . $entry);
        }
        if (!@rmdir($path)) {
            @chmod($path, 0777);
            @rmdir($path);
        }
    }

    private static function describe(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_string($value)) {
            return strlen($value) > 80 ? "'" . substr($value, 0, 77) . "...'" : "'" . $value . "'";
        }
        return json_encode($value) ?: gettype($value);
    }
}
