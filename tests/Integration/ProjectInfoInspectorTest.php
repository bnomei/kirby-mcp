<?php

declare(strict_types=1);

use Bnomei\KirbyMcp\Cli\KirbyCliRunner;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Bnomei\KirbyMcp\Mcp\Resources\ProjectResources;
use Bnomei\KirbyMcp\Mcp\Tools\ProjectTools;
use Bnomei\KirbyMcp\Project\ProjectInfoInspector;
use Kirby\Filesystem\Dir;

it('inspects project info for the cms fixture', function (): void {
    $info = (new ProjectInfoInspector())->inspect(cmsPath());

    expect($info['projectRoot'])->toBe(cmsPath());
    expect($info['phpVersion'])->toBe(PHP_VERSION);
    expect($info['kirbyVersion'])->toBeString()->not()->toBe('');

    $environment = $info['environment'] ?? null;
    expect($environment)->toBeArray();
    expect($environment['projectRoot'])->toBe(cmsPath());
    expect($environment['localRunner'])->toBeString();
    expect($environment['signals'])->toBeArray();

    $composer = $info['composer'] ?? null;
    expect($composer)->toBeArray();
    expect($composer['projectRoot'])->toBe(cmsPath());
    expect($composer['composerJson']['require']['getkirby/cms'])->toBeString();
    expect($composer)->not()->toHaveKey('composerLock');
});

it('reports a usable local schema without caching availability', function (?string $configDir, ?string $override, string $expectedDir): void {
    $root = sys_get_temp_dir() . '/kirby-mcp-schema-' . bin2hex(random_bytes(6));
    expect(mkdir($root))->toBeTrue();
    $binary = $root . '/kirby.php';
    $packageFile = '/bnomei/kirby-schema/kirby6-blueprints.schema.json';
    $file = $root . '/' . $expectedDir . $packageFile;
    $draft = 'https://json-schema.org/draft/2020-12/schema';
    $validSchema = json_encode(['$schema' => $draft, 'type' => 'object'], JSON_THROW_ON_ERROR);
    $previous = [];
    foreach ([
        ProjectContext::ENV_PROJECT_ROOT => $root,
        KirbyCliRunner::ENV_KIRBY_BIN => $binary,
        'COMPOSER_VENDOR_DIR' => $override === 'absolute' ? $root . '/' . $expectedDir : $override,
    ] as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($value === null ? $name : "$name=$value");
    }

    try {
        $composer = ['require' => ['getkirby/cms' => '^6.0'], 'require-dev' => ['bnomei/kirby-schema' => '^6.0']];
        if ($configDir !== null) {
            $composer['config']['vendor-dir'] = $configDir;
        }
        file_put_contents($root . '/composer.json', json_encode($composer, JSON_THROW_ON_ERROR));
        file_put_contents($binary, '<?php echo "6.0.0";');

        foreach (array_diff(array_unique(['vendor', $configDir ?? 'vendor']), [$expectedDir]) as $ignoredDir) {
            $decoy = $root . '/' . $ignoredDir . $packageFile;
            mkdir(dirname($decoy), 0777, true);
            file_put_contents($decoy, $validSchema);
        }

        $inspector = new ProjectInfoInspector();
        expect($inspector->inspect($root))->not()->toHaveKey('blueprintSchema');

        mkdir(dirname($file), 0777, true);
        file_put_contents($file, $validSchema);
        $expected = ['path' => realpath($file), 'draft' => $draft];
        expect($inspector->inspect($root))->toHaveKey('blueprintSchema', $expected)
            ->and((new ProjectTools())->projectInfo())->toHaveKey('blueprintSchema', $expected)
            ->and((new ProjectResources())->projectInfo())->toHaveKey('blueprintSchema', $expected);

        foreach (['{broken', '{}', '{"$schema":"http://json-schema.org/draft-07/schema#"}'] as $invalid) {
            file_put_contents($file, $invalid);
            expect($inspector->inspect($root))->not()->toHaveKey('blueprintSchema');
        }

        file_put_contents($file, $validSchema);
        chmod($file, 0000);
        if (!is_readable($file)) {
            expect($inspector->inspect($root))->not()->toHaveKey('blueprintSchema');
        }
        chmod($file, 0600);

        foreach (['echo "5.4.0";', 'echo "7.0.0";', 'echo "unknown";', 'echo "6.0.0"; exit(1);'] as $code) {
            file_put_contents($binary, '<?php ' . $code);
            expect($inspector->inspect($root))->not()->toHaveKey('blueprintSchema');
        }

        file_put_contents($binary, '<?php echo "6.0.0";');
        expect($inspector->inspect($root))->toHaveKey('blueprintSchema', $expected);
        unlink($file);
        expect($inspector->inspect($root))->not()->toHaveKey('blueprintSchema');
        mkdir($file);
        expect($inspector->inspect($root))->not()->toHaveKey('blueprintSchema');
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        Dir::remove($root);
    }
})->with([
    'default vendor directory' => [null, null, 'vendor'],
    'project-configured relative vendor directory' => ['custom/vendor dir', null, 'custom/vendor dir'],
    'relative environment override wins' => ['custom/vendor', 'another/vendor', 'another/vendor'],
    'absolute environment override wins' => ['custom/vendor', 'absolute', 'another/vendor'],
]);
