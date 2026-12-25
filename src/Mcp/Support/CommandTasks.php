<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Support;

use Bnomei\KirbyMcp\Cli\KirbyCliCommand;
use Bnomei\KirbyMcp\Cli\KirbyCliRunner;
use Bnomei\KirbyMcp\Cli\PhpBinaryResolver;
use Bnomei\KirbyMcp\Mcp\Policies\KirbyCliAllowlistPolicy;
use Bnomei\KirbyMcp\Project\KirbyMcpConfig;
use Composer\Autoload\ClassLoader;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

/** Single-host command lifecycle, independent of MCP transport and session lifetime. */
final readonly class CommandTasks
{
    private string $directory;

    public function __construct(private string $root, private string $owner)
    {
        $this->directory = $root . '/.kirby-mcp/tasks';
    }

    public static function supports(string $command): bool
    {
        // Kirby's generators can prompt even with a name, e.g. to replace an existing file.
        $name = strtolower($command);
        return strlen($command) <= 128 && KirbyCliCommand::isCanonical($command)
            && !str_starts_with($name, 'mcp:') && !str_starts_with($name, 'make:')
            && !in_array($name, ['upgrade', 'install:kit', 'install:repo', 'plugin:install', 'remove:command', 'migrate:to:public-folder'], true);
    }

    /** @param list<string> $arguments */
    public function start(string $command, array $arguments, bool $allowWrite, int $timeout, ?string $host): string
    {
        if (!self::supports($command)) {
            throw new \InvalidArgumentException('Enter one non-interactive Kirby command. Tasks cannot run MCP wrappers or answer prompts.');
        }
        if (!array_is_list($arguments) || count($arguments) > 64 || strlen(json_encode($arguments, JSON_THROW_ON_ERROR)) > 16384) {
            throw new \InvalidArgumentException('Use at most 64 arguments and 16 KiB of input.');
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument) || preg_match('/[\x00\r\n]/', $argument)) {
                throw new \InvalidArgumentException('Arguments must be single-line strings.');
            }
            if (strcasecmp($command, 'uuid:duplicates') === 0 && preg_match('/^--?fix(?:=|$)/i', $argument)) {
                throw new \InvalidArgumentException('uuid:duplicates --fix needs interactive confirmation. Run the check without --fix.');
            }
        }
        $policy = new KirbyCliAllowlistPolicy(KirbyMcpConfig::load($this->root));
        if (in_array(strtolower($command), ['clean:content', 'migrate:to:symfony-yaml'], true) && !in_array('--dry-run', $arguments, true)) {
            throw new \InvalidArgumentException('This command needs interactive confirmation. Only --dry-run is supported as a task.');
        }
        $decision = $policy->evaluate($command, $allowWrite);
        if (!$decision->allowed) {
            throw new \InvalidArgumentException($decision->requiresAllowWrite() ? 'Command requires allowWrite=true.' : 'Command not allowed by the Kirby CLI policy.');
        }

        $id = Uuid::v4()->toRfc4122();
        $timeout = max(5, min(300, $timeout));
        $this->locked(function (array &$rows) use ($command, $timeout, $id): void {
            if (count($rows) >= 256 || count(array_filter($rows, static fn ($row) => $row['status'] === 'working')) >= 4) {
                throw new \RuntimeException('Project task limit reached. Try again later.');
            }
            $now = (new \DateTimeImmutable())->format(DATE_RFC3339_EXTENDED);
            $rows[$id] = [
                'owner' => $this->owner, 'deadline' => time() + 2 * $timeout + 15,
                'taskId' => $id, 'command' => $command, 'status' => 'working', 'statusMessage' => 'Running',
                'createdAt' => $now, 'lastUpdatedAt' => $now, 'ttlMs' => 3600000, 'pollIntervalMs' => 1500,
            ];
        });

        try {
            // Fork only a fresh CLI interpreter, never the MCP server or a PHP-FPM request.
            $php = (new PhpBinaryResolver())->resolve(getenv(KirbyCliRunner::ENV_PHP_BINARY));
            $autoload = dirname((string)(new \ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';
            $launcher = new Process([$php, '-r', <<<'PHP'
                require $argv[1];
                $job = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
                if (!function_exists('pcntl_fork') || !function_exists('posix_setsid')) exit(1);
                $pid = pcntl_fork();
                if ($pid !== 0) exit($pid < 0 ? 1 : 0);
                (new Bnomei\KirbyMcp\Mcp\Support\CommandTasks(getcwd(), $job['owner']))->execute(...$job['input']);
                PHP, $autoload], $this->root);
            $launcher->disableOutput()->setTimeout(5)->setInput(json_encode([
                'owner' => $this->owner, 'input' => [$id, [$command, ...$arguments], $host, $timeout],
            ], JSON_THROW_ON_ERROR))->mustRun();
        } catch (\Throwable) {
            $this->finish($id, 'failed', 'Worker unavailable. Check PHP CLI, pcntl and posix.');
        }
        return $id;
    }

    /** @param non-empty-list<string> $args */
    public function execute(string $id, array $args, ?string $host, int $timeout): void
    {
        if (posix_setsid() < 0) {
            $this->finish($id, 'failed', 'Could not detach the command worker.');
            return;
        }
        // Writers atomically replace state.json. An open descriptor stays linked until
        // the next change, so idle ticks need one fstat and no lock or JSON decoding.
        $state = null;
        $cancel = function () use ($id, &$state): bool {
            if (is_resource($state) && (fstat($state)['nlink'] ?? 0) > 0) {
                return false;
            }
            $state = fopen($this->directory . '/state.json', 'rb');
            if (!$state) {
                throw new \RuntimeException('Cannot read command tasks.');
            }
            $row = json_decode((string)stream_get_contents($state), true, flags: JSON_THROW_ON_ERROR)[$id] ?? null;
            return ($row['owner'] ?? null) !== $this->owner || $row['status'] !== 'working' || isset($row['cancelRequested']);
        };
        try {
            $result = (new KirbyCliRunner())->runCompatible($this->root, $args, $host, $timeout, $cancel);
            $ok = !$result->timedOut && $result->exitCode === 0;
            $this->finish($id, 'completed', $ok ? 'Completed' : ($result->timedOut ? 'Timed out' : 'Command failed'), [
                'isError' => !$ok, 'exitCode' => $result->exitCode, 'timedOut' => $result->timedOut,
            ]);
        } catch (\Throwable) {
            $this->finish($id, 'failed', 'Could not run the command. Check Kirby CLI and runtime compatibility.');
        }
    }

    public function snapshot(?string $id = null, bool $cancel = false, bool $single = false): array
    {
        return $this->locked(function (array &$rows) use ($id, $cancel, $single): array {
            if ($id !== null && ($rows[$id]['owner'] ?? null) !== $this->owner) {
                throw new \InvalidArgumentException('Task not found or expired.');
            }
            if ($cancel && $id !== null && $rows[$id]['status'] === 'working') {
                $rows[$id]['cancelRequested'] = true;
                $rows[$id]['statusMessage'] = 'Cancelling';
                $rows[$id]['lastUpdatedAt'] = (new \DateTimeImmutable())->format(DATE_RFC3339_EXTENDED);
            }
            $tasks = [];
            foreach ($single && $id !== null ? [$id => $rows[$id]] : array_reverse($rows, true) as $key => $row) {
                if ($row['owner'] === $this->owner) {
                    unset($row['owner'], $row['deadline']);
                    $tasks[$key] = $row;
                }
            }
            return ['task' => $id === null ? null : $tasks[$id], 'tasks' => array_values($tasks), 'sampledAtMs' => (int)(microtime(true) * 1000)];
        });
    }

    private function finish(string $id, string $status, string $message, ?array $result = null): void
    {
        $this->locked(function (array &$rows) use ($id, $status, $message, $result): void {
            if (($rows[$id]['owner'] ?? null) !== $this->owner || $rows[$id]['status'] !== 'working') {
                return;
            }
            $row = &$rows[$id];
            $cancelled = isset($row['cancelRequested']) && $result === null;
            unset($row['cancelRequested']);
            $row['status'] = $cancelled ? 'cancelled' : $status;
            $row['statusMessage'] = $cancelled ? 'Cancelled' : $message;
            $row['lastUpdatedAt'] = (new \DateTimeImmutable())->format(DATE_RFC3339_EXTENDED);
            if ($result !== null) {
                $row['result'] = $result;
            }
        });
    }

    private function locked(\Closure $operation): mixed
    {
        $dir = $this->directory;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create task storage.');
        }
        $lock = fopen($dir . '/lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock task storage.');
        }
        try {
            $file = $dir . '/state.json';
            clearstatcache(true, $file);
            $rows = is_file($file) ? json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
            $before = $rows;
            foreach ($rows as $key => $row) {
                if (strtotime($row['createdAt']) + $row['ttlMs'] / 1000 <= time()) {
                    unset($rows[$key]);
                } elseif ($row['status'] === 'working' && $row['deadline'] < time()) {
                    unset($rows[$key]['cancelRequested']);
                    $rows[$key]['status'] = 'failed';
                    $rows[$key]['statusMessage'] = 'Worker stopped responding';
                    $rows[$key]['lastUpdatedAt'] = (new \DateTimeImmutable())->format(DATE_RFC3339_EXTENDED);
                }
            }
            $value = $operation($rows);
            if ($rows !== $before) {
                $json = json_encode($rows, JSON_THROW_ON_ERROR);
                if (file_put_contents($file . '.new', $json) !== strlen($json) || !rename($file . '.new', $file)) {
                    throw new \RuntimeException('Cannot save command tasks.');
                }
            }
            return $value;
        } finally {
            fclose($lock);
        }
    }
}
