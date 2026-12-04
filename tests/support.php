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

    public static function fixture(string $name): string
    {
        return self::root() . '/tests/fixtures/xml/' . $name;
    }

    public static function realWorld(string $name): string
    {
        return self::root() . '/tests/fixtures/xml/real-world/' . $name;
    }

    /** Isolated writable directory, removed by cleanup(). */
    public static function tempDir(string $label = 'tmp'): string
    {
        self::$tempCounter++;
        $dir = sys_get_temp_dir() . '/ts-tests-' . getmypid() . '-' . self::$tempCounter . '-' . preg_replace('/[^a-z0-9-]/i', '', $label);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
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
        echo "\n", self::$failures === 0
            ? 'ALL PASS (' . self::$checks . " assertions)\n"
            : self::$failures . ' of ' . self::$checks . " assertions FAILED\n";
        return self::$failures === 0 ? 0 : 1;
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
            @unlink($path);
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
        @rmdir($path);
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
