<?php

declare(strict_types=1);

use Bnomei\KirbyMcp\Cli\KirbyCliRunner;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Bnomei\KirbyMcp\Mcp\Tools\RuntimeTools;
use Kirby\Filesystem\Dir;

it('honors the configured roots timeout without retrying discovery', function (): void {
    $root = sys_get_temp_dir() . '/kirby-mcp-roots-timeout-' . bin2hex(random_bytes(6));
    $previousRoot = getenv(ProjectContext::ENV_PROJECT_ROOT);
    $previousBinary = getenv(KirbyCliRunner::ENV_KIRBY_BIN);
    mkdir($root . '/.kirby-mcp', 0700, true);

    try {
        file_put_contents($root . '/.kirby-mcp/mcp.json', '{"cli":{"rootsTimeoutSeconds":1}}');
        file_put_contents($root . '/kirby.php', <<<'PHP'
<?php
if (($argv[1] ?? '') !== 'roots') {
    exit(1);
}
file_put_contents(__DIR__ . '/attempts', '1', FILE_APPEND);
sleep(3);
var_dump(['commands.local' => __DIR__ . '/custom-commands']);
PHP);
        putenv(ProjectContext::ENV_PROJECT_ROOT . '=' . $root);
        putenv(KirbyCliRunner::ENV_KIRBY_BIN . '=' . $root . '/kirby.php');

        $status = (new RuntimeTools())->runtimeStatus();

        expect($status['message'])->toContain('Kirby CLI roots discovery timed out. Checked the default paths only.');
        expect($status['commandsRoot'])->toBe($root . DIRECTORY_SEPARATOR . 'site' . DIRECTORY_SEPARATOR . 'commands');
        expect(file_get_contents($root . '/attempts'))->toBe('1');
    } finally {
        putenv(ProjectContext::ENV_PROJECT_ROOT . ($previousRoot === false ? '' : '=' . $previousRoot));
        putenv(KirbyCliRunner::ENV_KIRBY_BIN . ($previousBinary === false ? '' : '=' . $previousBinary));
        Dir::remove($root);
    }
});

it('skips existing files when force=false during runtime install', function (): void {
    $binary = realpath(__DIR__ . '/../../vendor/bin/kirby');
    expect($binary)->not()->toBeFalse();

    putenv(KirbyCliRunner::ENV_KIRBY_BIN . '=' . $binary);
    putenv('KIRBY_MCP_PROJECT_ROOT=' . cmsPath());

    $tools = new RuntimeTools();

    // First install with force=true to ensure files exist
    $firstInstall = $tools->runtimeInstall(force: true);
    $commandsRoot = $firstInstall['commandsRoot'];

    try {
        expect($firstInstall['installed'])->not()->toBeEmpty();
        expect($firstInstall['skipped'])->toBeEmpty();

        // Second install with force=false should skip all existing files
        $secondInstall = $tools->runtimeInstall(force: false);

        expect($secondInstall['installed'])->toBeEmpty();
        expect($secondInstall['skipped'])->not()->toBeEmpty();
        expect($secondInstall['skipped'])->toContain('mcp/render.php');
    } finally {
        foreach ($firstInstall['installed'] as $relativePath) {
            $path = rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relativePath;
            if (is_file($path)) {
                @unlink($path);
            }
        }

        foreach ([
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'cli',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'page',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'config',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'site',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'file',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'user',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'query',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR),
        ] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $entries = scandir($dir);
            if ($entries === false) {
                continue;
            }

            $remaining = array_diff($entries, ['.', '..']);
            if ($remaining === []) {
                rmdir($dir);
            }
        }
    }
});

it('reports runtime commands as in sync after installation', function (): void {
    $binary = realpath(__DIR__ . '/../../vendor/bin/kirby');
    expect($binary)->not()->toBeFalse();

    putenv(KirbyCliRunner::ENV_KIRBY_BIN . '=' . $binary);
    putenv('KIRBY_MCP_PROJECT_ROOT=' . cmsPath());

    $tools = new RuntimeTools();

    $install = $tools->runtimeInstall(force: true);
    $commandsRoot = $install['commandsRoot'];

    try {
        $status = $tools->runtimeStatus();

        expect($status['installed'])->toBeTrue();
        expect($status['inSync'])->toBeTrue();
        expect($status['missingFiles'])->toBe([]);
        expect($status['expectedFiles'])->toContain('mcp/render.php');
        expect($status['installedFiles'])->toContain('mcp/render.php', 'mcp/core-security.php');
        expect($status['plugin']['root'])->toBe($install['plugin']['root'])
            ->and($status['plugin']['installed'])->toBeTrue();

        $manifest = $install['plugin']['root'] . '/composer.json';
        $contents = file_get_contents($manifest);
        expect($contents)->toBeString();
        unlink($manifest);
        try {
            $missingAdapter = $tools->runtimeStatus();
            expect($missingAdapter['installed'])->toBeTrue()
                ->and($missingAdapter['inSync'])->toBeFalse()
                ->and($missingAdapter['plugin']['missingFiles'])->toBe(['composer.json']);
        } finally {
            file_put_contents($manifest, $contents);
        }
    } finally {
        $installed = $install['installed'];
        foreach ($installed as $relativePath) {
            $path = rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relativePath;
            if (is_file($path)) {
                @unlink($path);
            }
        }

        foreach ([
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'cli',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'page',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'config',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'site',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'file',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'user',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'query',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp',
            rtrim($commandsRoot, DIRECTORY_SEPARATOR),
        ] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $entries = scandir($dir);
            if ($entries === false) {
                continue;
            }

            $remaining = array_diff($entries, ['.', '..']);
            if ($remaining === []) {
                rmdir($dir);
            }
        }
    }
});
