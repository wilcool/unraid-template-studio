<?php
declare(strict_types=1);
/*
 * The only code that runs `git`.
 *
 * Git is used purely as a *transport*: clone a repository read-only into an
 * isolated temporary directory and hand the working tree to the importer. There
 * is no repository management, no cache, no fetch, no push and no remote write
 * of any kind — Phase 4 only needs the XML files, and everything else that a
 * repository integration usually implies was deliberately removed.
 *
 * Security shape (docs/SECURITY.md §6b). Each rule below is a specific failure
 * that "just run git clone" would otherwise allow:
 *
 *   - The URL is validated by GitUrlPolicy before it reaches argv, so only
 *     https URLs to a public host are cloneable.
 *   - argv is an ARRAY, never a string: no shell is involved, so a URL
 *     containing `;`, `$(...)` or a quote is inert data rather than code.
 *   - `--` terminates options, so a URL that begins with `-` cannot become a
 *     flag (`--upload-pack=...` is the classic one).
 *   - The token is passed through a one-shot credential helper in the child's
 *     ENVIRONMENT, never in the URL and never in argv. argv is visible in
 *     `ps` to every user on the box; the environment of a process is not.
 *   - The child environment is built from an allowlist, not inherited, and
 *     every GIT_* variable that could redirect config, objects or hooks is
 *     removed. A hostile `GIT_CONFIG_GLOBAL` in the WebGUI environment would
 *     otherwise apply the administrator's own git config to our clone.
 *   - `core.hooksPath` is pointed at an empty directory and
 *     `--no-recurse-submodules` is set: a repository must not be able to run a
 *     script because we cloned it.
 *   - `-c protocol.allow=never` + `-c protocol.https.allow=always` refuses an
 *     `insteadOf` rewrite into `ext::sh -c ...`, which is remote code
 *     execution by config.
 *   - Timeout and output caps are enforced by proc_open + stream_select, not by
 *     `exec()`, which cannot be interrupted.
 *
 * Nothing here reads a credential from disk, writes one to disk, or logs one.
 */

namespace TemplateStudio\Import;

use TemplateStudio\Error\TemplateStudioException;

final class GitCli
{
    /** Wall-clock ceiling for one clone. A LAN clone of a template repo is seconds. */
    public const CLONE_TIMEOUT = 120;

    /** Largest stdout/stderr we will buffer from a git invocation. */
    private const MAX_OUTPUT_BYTES = 262144; // 256 KiB

    /**
     * Environment variables the child may inherit.
     *
     * Deliberately short. git only needs PATH (to find its own helpers), HOME
     * and a locale; everything else it reads from config we pass explicitly.
     */
    private const ENV_ALLOWLIST = ['PATH', 'HOME', 'LANG', 'LC_ALL', 'TMPDIR', 'TEMP', 'TMP', 'SYSTEMROOT', 'COMSPEC', 'PATHEXT'];

    /**
     * Variables removed even if allowlisted, because they change what git
     * executes rather than where it looks. A value set in the WebGUI
     * environment would otherwise be inherited by our clone.
     */
    private const ENV_REFUSE_PREFIX = 'GIT_';

    public function __construct(
        private readonly string $binary = 'git',
        private readonly int $timeout = self::CLONE_TIMEOUT,
    ) {}

    /** Whether a usable git binary is on PATH. Reported, not assumed. */
    public function available(): bool
    {
        try {
            $result = $this->run([$this->binary, '--version'], null);
            return $result['code'] === 0 && str_contains($result['stdout'], 'git version');
        } catch (\Throwable) {
            return false;
        }
    }

    public function version(): string
    {
        try {
            $result = $this->run([$this->binary, '--version'], null);
            $line = trim(strtok($result['stdout'], "\n") ?: '');
            return $line !== '' ? $line : 'unknown';
        } catch (\Throwable) {
            return 'unavailable';
        }
    }

    /**
     * Shallow-clone `$url` into `$destination`.
     *
     * The destination must be an empty, already-created directory inside the
     * caller's private workspace — this class does not create or choose it, so
     * no path is ever derived from a browser value here.
     *
     * @param string      $url       already validated by GitUrlPolicy
     * @param string      $branch    empty string means the repository default
     * @param string|null $token     read-only credential, or null for anonymous
     * @param string      $emptyHook a guaranteed-empty directory for core.hooksPath
     */
    public function clone(string $url, string $destination, string $branch = '', ?string $token = null, string $emptyHook = ''): void
    {
        if (!is_dir($destination)) {
            throw new TemplateStudioException('WRITE_FAILED', 'The workspace directory is missing.');
        }
        if (!GitUrlPolicy::isCloneUrl($url)) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Only https Git URLs can be cloned.', ['reason' => 'git-url']);
        }

        // -c before the subcommand: these are per-invocation config, so nothing
        // is written to any config file and no global setting can override them.
        $command = [
            $this->binary,
            '-c', 'protocol.allow=never',
            '-c', 'protocol.https.allow=always',
            '-c', 'core.hooksPath=' . ($emptyHook !== '' ? $emptyHook : $destination),
            '-c', 'core.symlinks=false',
            '-c', 'credential.helper=',
            '-c', 'submodule.recurse=false',
            'clone',
            '--depth', '1',
            '--single-branch',
            '--no-tags',
            '--no-recurse-submodules',
            '--quiet',
        ];

        if ($branch !== '') {
            $command[] = '--branch';
            $command[] = $branch;
        }

        // When a token is supplied, ask git for the credential through a helper
        // that reads it from the child environment. The helper string contains
        // no secret; the secret exists only in the process environment, which
        // is not readable through `ps` and is discarded when the child exits.
        $extraEnv = [];
        if ($token !== null && $token !== '') {
            $command[] = '-c';
            $command[] = 'credential.helper=!f() { echo "username=x-access-token"; echo "password=$TS_GIT_TOKEN"; }; f';
            $extraEnv['TS_GIT_TOKEN'] = $token;
        }

        $command[] = '--';
        $command[] = $url;
        $command[] = $destination;

        $result = $this->run($command, $extraEnv);

        if ($result['code'] !== 0) {
            throw new TemplateStudioException(
                'REPOSITORY_UNAVAILABLE',
                $this->describeFailure($result['stderr'], $token),
                ['reason' => 'clone', 'code' => $result['code']]
            );
        }
    }

    /**
     * Turn git's stderr into something safe and useful.
     *
     * Git echoes the URL it was given, which may contain a token when a user
     * pasted one into the address by mistake. The token is stripped before the
     * message can reach the UI, the audit log or an error response.
     */
    private function describeFailure(string $stderr, ?string $token): string
    {
        $text = trim($stderr);
        if ($token !== null && $token !== '') {
            $text = str_replace($token, '[redacted]', $text);
        }
        // A URL with embedded credentials (`https://user:pass@host/...`) is
        // refused by the policy, but git may still echo one from a redirect.
        $text = (string)preg_replace('#(https?://)[^/\s@]+@#i', '$1[redacted]@', $text);

        $first = '';
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, 'Cloning into')) {
                $first = $line;
                break;
            }
        }
        if ($first === '') {
            return 'The repository could not be cloned.';
        }

        // Name the two failures a user can actually fix, rather than passing
        // git's vocabulary through.
        $lower = strtolower($first);
        if (str_contains($lower, 'authentication failed') || str_contains($lower, 'could not read username')
            || str_contains($lower, 'invalid username or password') || str_contains($lower, '403')) {
            return 'The repository refused the credentials. Check the token, or import from a public repository.';
        }
        if (str_contains($lower, 'not found') || str_contains($lower, '404') || str_contains($lower, 'does not exist')) {
            return 'The repository was not found. Check the address and the branch.';
        }
        if (str_contains($lower, 'timed out') || str_contains($lower, 'timeout')) {
            return 'The clone timed out after ' . $this->timeout . ' seconds.';
        }
        if (str_contains($lower, 'could not resolve host') || str_contains($lower, 'network is unreachable')
            || str_contains($lower, 'connection refused')) {
            return 'The host could not be reached. Check the server\'s network connection.';
        }

        // Anything else is git's own wording, already token-free. Bounded so a
        // hostile repository cannot push an unbounded string into the UI.
        return substr($first, 0, 300);
    }

    /**
     * Run one git command with a working directory, for callers that must run
     * git but are not a clone.
     *
     * The only caller outside this class is the test suite, which builds a real
     * repository to clone. It goes through the same pipeline — allowlisted
     * environment, argv array, timeout, capped output — so a test cannot
     * accidentally exercise a different execution path than production.
     *
     * @param list<string> $args   arguments after `git`
     * @return array{code:int,stdout:string,stderr:string}
     */
    public function runIn(string $cwd, array $args): array
    {
        return $this->run(array_merge([$this->binary], $args), null, $cwd);
    }

    /**
     * Run one command with a timeout, no shell and a capped output.
     *
     * @param list<string>          $command argv, already split
     * @param array<string,string>|null $extraEnv additions to the allowlisted env
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function run(array $command, ?array $extraEnv, ?string $cwd = null): array
    {
        $env = $this->childEnvironment($extraEnv ?? []);

        $descriptors = [
            0 => ['pipe', 'r'],  // stdin: closed immediately, git must never prompt
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            throw new TemplateStudioException('INTERNAL_ERROR', 'The git command could not be started.');
        }

        // No interactive prompt can be answered, so do not leave one waiting.
        @fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $this->timeout;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($process);
            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }

            if ($read !== []) {
                $write = null;
                $except = null;
                $remaining = $deadline - microtime(true);
                $wait = $remaining > 0 ? min(0.25, $remaining) : 0;
                $seconds = (int)$wait;
                $micros = (int)(($wait - $seconds) * 1e6);
                @stream_select($read, $write, $except, $seconds, $micros);
                foreach ($read as $stream) {
                    $chunk = (string)fread($stream, 65536);
                    if ($chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1] && strlen($stdout) < self::MAX_OUTPUT_BYTES) {
                        $stdout .= $chunk;
                    } elseif ($stream === $pipes[2] && strlen($stderr) < self::MAX_OUTPUT_BYTES) {
                        $stderr .= $chunk;
                    }
                }
            }

            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($process, 9);
                break;
            }
        }

        foreach ([1, 2] as $fd) {
            if (isset($pipes[$fd]) && is_resource($pipes[$fd])) {
                // Drain whatever is buffered before closing.
                $rest = (string)stream_get_contents($pipes[$fd]);
                if ($fd === 1) {
                    $stdout .= $rest;
                } else {
                    $stderr .= $rest;
                }
                @fclose($pipes[$fd]);
            }
        }

        $exit = proc_close($process);

        if ($timedOut) {
            throw new TemplateStudioException(
                'REPOSITORY_UNAVAILABLE',
                'The clone timed out after ' . $this->timeout . ' seconds and was stopped.',
                ['reason' => 'timeout']
            );
        }

        return ['code' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Build the child environment from the allowlist.
     *
     * A hostile or merely unusual WebGUI environment must not change what our
     * clone does, so nothing is inherited wholesale. Every caller passes an
     * extra map (only the token today), which is merged last.
     *
     * @param array<string,string> $extra
     * @return array<string,string>
     */
    private function childEnvironment(array $extra): array
    {
        $env = [];
        foreach (self::ENV_ALLOWLIST as $name) {
            $value = getenv($name);
            if ($value === false || $value === '') {
                continue;
            }
            if (str_starts_with($name, self::ENV_REFUSE_PREFIX)) {
                continue;
            }
            $env[$name] = $value;
        }
        // Never let git find the administrator's identity for a read-only clone.
        $env['GIT_TERMINAL_PROMPT'] = '0';
        $env['GIT_ASKPASS'] = '';
        $env['SSH_ASKPASS'] = '';
        $env['GIT_CONFIG_NOSYSTEM'] = '1';

        foreach ($extra as $name => $value) {
            $env[$name] = $value;
        }
        return $env;
    }
}
