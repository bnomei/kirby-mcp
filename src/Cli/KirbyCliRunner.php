<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Cli;

use Bnomei\KirbyMcp\Project\RuntimeCompatibility;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class KirbyCliRunner
{
    public const ENV_KIRBY_BIN = 'KIRBY_MCP_KIRBY_BIN';
    public const ENV_PHP_BINARY = 'KIRBY_MCP_PHP_BINARY';

    public function __construct(
        private readonly PhpBinaryResolver $phpBinaryResolver = new PhpBinaryResolver(),
    ) {
    }

    /** @param non-empty-list<string> $args */
    public function runCompatible(string $root, array $args, ?string $host, int $timeout, ?\Closure $cancel = null): KirbyCliResult
    {
        $env = $host ? ['KIRBY_HOST' => $host] : [];
        if (!in_array($args[0], ['version', 'help', 'list'], true)) {
            $version = $this->run($root, ['version'], $env, $timeout, $cancel);
            if ($version->exitCode !== 0) {
                throw new \RuntimeException('Unable to detect Kirby runtime version: ' . trim($version->stderr));
            }
            preg_match('/\b(\d+\.\d+\.\d+(?:-[a-zA-Z0-9.-]+)?)\b/', $version->stdout, $matches);
            RuntimeCompatibility::requireSupported($matches[1] ?? null);
        }

        return $this->run($root, $args, $env, $timeout, $cancel, captureOutput: $cancel === null);
    }

    /**
     * @param array<int, string> $args Kirby CLI arguments (e.g. ["list"], ["make:blueprint", "post"])
     * @param array<string, string> $env Extra environment variables
     */
    public function run(
        string $projectRoot,
        array $args,
        array $env = [],
        int $timeoutSeconds = 60,
        ?\Closure $cancelRequested = null,
        bool $captureOutput = true,
    ): KirbyCliResult {
        if ($args !== []) {
            KirbyCliCommand::validate($args[0]);
        }

        $binary = $this->resolveBinary($projectRoot);
        if ($binary === null) {
            throw new \RuntimeException(
                'Kirby CLI binary not found. Install getkirby/cli in the project or set ' . self::ENV_KIRBY_BIN . '.'
            );
        }

        $prepend = __DIR__ . DIRECTORY_SEPARATOR . 'kirby-cli-prepend.php';
        $command = array_merge([$binary], $args);
        if (is_file($prepend)) {
            $command = array_merge([$this->phpBinary(), '-d', 'auto_prepend_file=' . $prepend, $binary], $args);
        }

        $process = new Process(
            command: $command,
            cwd: $projectRoot,
            env: $this->mergedEnv($env + [
                // Prevent wrapped output where possible.
                'COLUMNS' => '160',
                'LINES' => '60',
            ]),
        );

        $process->setTimeout($timeoutSeconds);

        try {
            if (!$captureOutput) {
                $process->disableOutput();
            }
            if ($cancelRequested === null) {
                $process->run();
            } else {
                do {
                    if ($cancelRequested()) {
                        $process->stop(1);
                        throw new \RuntimeException('Command cancelled.');
                    }
                    if (!$process->isStarted()) {
                        $process->start();
                    }
                    $process->checkTimeout();
                    usleep(100000);
                } while ($process->isRunning());
            }
            return new KirbyCliResult(
                exitCode: $process->getExitCode() ?? 1,
                stdout: $captureOutput ? $process->getOutput() : '',
                stderr: $captureOutput ? $process->getErrorOutput() : '',
                timedOut: false,
            );
        } catch (ProcessTimedOutException) {
            return new KirbyCliResult(
                exitCode: 124,
                stdout: $captureOutput ? $process->getOutput() : '',
                stderr: $captureOutput ? $process->getErrorOutput() : '',
                timedOut: true,
            );
        }
    }

    private function phpBinary(): string
    {
        return $this->phpBinaryResolver->resolve(getenv(self::ENV_PHP_BINARY));
    }

    private function resolveBinary(string $projectRoot): ?string
    {
        $envOverride = getenv(self::ENV_KIRBY_BIN);
        if (is_string($envOverride) && $envOverride !== '') {
            $resolved = $this->resolvePath($envOverride, $projectRoot);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        $startDir = is_dir($projectRoot) ? $projectRoot : dirname($projectRoot);
        $resolved = realpath($startDir);
        // realpath returns false on failure or a non-empty absolute path on success
        $current = is_string($resolved) ? $resolved : $startDir;
        $current = rtrim($current, DIRECTORY_SEPARATOR);

        if ($current === '') {
            return null;
        }

        while ($current !== '') {
            $candidate = $current . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'kirby';
            if (is_file($candidate)) {
                return $candidate;
            }

            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }

            $current = $parent;
        }

        return null;
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function mergedEnv(array $overrides): array
    {
        $base = getenv();
        if (!is_array($base)) {
            $base = [];
        }

        // Normalize to string-only env vars.
        $base = array_filter(
            $base,
            static fn (mixed $value): bool => is_string($value),
        );

        // Ensure explicit overrides win.
        foreach ($overrides as $key => $value) {
            if (!is_string($key) || $key === '' || !is_string($value)) {
                continue;
            }

            $base[$key] = $value;
        }

        return $base;
    }

    private function resolvePath(string $path, string $projectRoot): ?string
    {
        if (is_file($path)) {
            return $path;
        }

        if (str_starts_with($path, DIRECTORY_SEPARATOR) === false) {
            $projectCandidate = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
            if (is_file($projectCandidate)) {
                return $projectCandidate;
            }

            $cwd = getcwd();
            if (is_string($cwd) && $cwd !== '') {
                $cwdCandidate = rtrim($cwd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
                if (is_file($cwdCandidate)) {
                    return $cwdCandidate;
                }
            }
        }

        return null;
    }
}
