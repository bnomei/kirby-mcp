<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Project;

use Bnomei\KirbyMcp\Cli\KirbyCliRunner;

final class ProjectInfoInspector
{
    /**
     * @return array{
     *   projectRoot: string,
     *   phpVersion: string,
     *   kirbyVersion: string,
     *   environment: array{projectRoot:string, localRunner:string, signals: array<string, string>},
     *   composer: array{
     *     projectRoot: string,
     *     composerJson: array<mixed>,
     *     scripts: array<string, mixed>|\stdClass,
     *     tools: array<string, mixed>
     *   },
     *   blueprintSchema?: array{path: string, draft: string}
     * }
     */
    public function inspect(string $projectRoot): array
    {
        $composerAudit = (new ComposerInspector())->inspect($projectRoot);
        if (!isset($composerAudit->composerJson['require']['getkirby/cms'])) {
            throw new \RuntimeException('This MCP server supports composer-based Kirby installs only (missing getkirby/cms).');
        }

        $environment = (new EnvironmentDetector())->detect($projectRoot);

        $cliResult = (new KirbyCliRunner())->run(
            projectRoot: $projectRoot,
            args: ['version'],
            timeoutSeconds: 30,
        );

        $kirbyVersion = trim($cliResult->stdout);
        $info = [
            'projectRoot' => $projectRoot,
            'phpVersion' => PHP_VERSION,
            'kirbyVersion' => $kirbyVersion,
            'environment' => $environment->toArray(),
            'composer' => $composerAudit->toArray(),
        ];

        if ($cliResult->exitCode === 0 && RuntimeCompatibility::supports($kirbyVersion)) {
            $schema = $this->blueprintSchema($projectRoot, $composerAudit->composerJson);
            if ($schema !== null) {
                $info['blueprintSchema'] = $schema;
            }
        }

        return $info;
    }

    /**
     * @param array<mixed> $composerJson
     * @return array{path: string, draft: string}|null
     */
    private function blueprintSchema(string $projectRoot, array $composerJson): ?array
    {
        $vendorDir = getenv('COMPOSER_VENDOR_DIR');
        if ($vendorDir === false || $vendorDir === '') {
            $vendorDir = $composerJson['config']['vendor-dir'] ?? 'vendor';
        }
        if (!is_string($vendorDir) || $vendorDir === '' || str_contains($vendorDir, "\0")) {
            return null;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $vendorDir = str_replace('\\', '/', $vendorDir);
        }
        if (!str_starts_with($vendorDir, '/') && !(DIRECTORY_SEPARATOR === '\\' && preg_match('~^[A-Za-z]:/~', $vendorDir) === 1)) {
            $vendorDir = $projectRoot . '/' . $vendorDir;
        }

        // Installs and symlink changes need not touch composer.json.
        clearstatcache(true);
        $path = @realpath($vendorDir . '/bnomei/kirby-schema/kirby6-blueprints.schema.json');
        if ($path === false || !@is_file($path) || !@is_readable($path)) {
            return null;
        }

        $json = @file_get_contents($path);
        $schema = $json === false ? null : json_decode($json);
        $draft = 'https://json-schema.org/draft/2020-12/schema';
        if (!$schema instanceof \stdClass || ($schema->{'$schema'} ?? null) !== $draft) {
            return null;
        }

        return ['path' => $path, 'draft' => $draft];
    }
}
