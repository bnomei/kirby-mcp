<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Composer\InstalledVersions;

function allStdioTools(array $page, array $meta): array
{
    $tools = array_column($page['result']['tools'], null, 'name');
    while (($cursor = $page['result']['nextCursor'] ?? null) !== null) {
        $page = runKirbyMcpStdioRequests([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $meta, 'cursor' => $cursor]]])[0];
        $tools += array_column($page['result']['tools'], null, 'name');
    }
    return $tools;
}

it('exposes opt-in command tools with validated inputs and the existing execution policy', function (): void {
    $configPath = cmsPath() . '/.kirby-mcp/mcp.json';
    $original = is_file($configPath) ? file_get_contents($configPath) : null;
    $commandPath = cmsPath() . '/site/commands/custom-probe.php';
    $createdDirectory = !is_dir(dirname($commandPath));
    if ($createdDirectory) {
        mkdir(dirname($commandPath), 0777, true);
    }
    file_put_contents($commandPath, <<<'PHP'
<?php
return [
    'description' => 'Custom tool fixture',
    'args' => [
        'text' => ['longPrefix' => 'text', 'required' => true],
        'count' => ['longPrefix' => 'count'],
        'loud' => ['longPrefix' => 'loud', 'noValue' => true],
        'off' => ['longPrefix' => 'off', 'noValue' => true],
        'fixed' => ['longPrefix' => 'fixed'],
        'data' => ['longPrefix' => 'data'],
    ],
    'command' => static function (\Kirby\CLI\CLI $cli): void {
        if ($cli->arg('text') === 'fail') {
            fwrite(STDERR, 'Expected command failure');
            exit(3);
        }
        $cli->out('__KIRBY_MCP_JSON__');
        $cli->out(json_encode([
            'text' => $cli->arg('text'), 'count' => $cli->arg('count'),
            'loud' => (bool) $cli->arg('loud'), 'off' => (bool) $cli->arg('off'),
            'fixed' => $cli->arg('fixed'),
            'data' => $cli->arg('data'),
        ], JSON_THROW_ON_ERROR));
        $cli->out('__KIRBY_MCP_JSON_END__');
    },
];
PHP);
    $definition = [
        'command' => 'custom-probe', 'description' => 'Probe wombat reports.', 'readOnly' => true,
        'arguments' => ['--fixed=locked'],
        'inputSchema' => ['type' => 'object', 'properties' => [
            'text' => ['type' => 'string', 'default' => 'not-injected'], 'count' => ['type' => 'integer'],
            'loud' => ['type' => 'boolean'], 'off' => ['type' => 'boolean'],
            'data' => ['type' => 'string'],
        ], 'required' => ['text']],
    ];
    file_put_contents($configPath, json_encode([
        'cli' => ['allow' => ['custom-probe', 'custom-blocked'], 'deny' => ['custom-blocked']],
        'customTools' => [
            'custom_probe' => $definition,
            'custom_report_2026' => array_replace($definition, ['description' => 'Kirby 6 reports']),
            'custom_write' => array_replace($definition, ['readOnly' => false]),
            'custom_blocked' => array_replace($definition, ['command' => 'custom-blocked']),
        ],
    ], JSON_THROW_ON_ERROR));
    $meta = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        'io.modelcontextprotocol/clientInfo' => ['name' => 'tests', 'version' => 'dev'],
    ];
    $text = '  two words --fixed=unlocked; $(echo injected)  ';
    try {
        $requests = [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $meta]]];
        foreach ([
            ['custom_probe', ['text' => $text, 'count' => 7, 'loud' => true, 'off' => false, 'data' => '{"empty":{},"list":[],"null":null}']],
            ['custom_probe', ['text' => 'hello', 'fixed' => 'override']],
            ['custom_probe', ['text' => 'hello', 'count' => 'seven']],
            ['custom_write', ['text' => 'hello']],
            ['custom_write', ['text' => 'hello', 'allowWrite' => false]],
            ['custom_write', ['text' => 'written', 'allowWrite' => true]],
            ['custom_blocked', ['text' => 'hello']],
            ['custom_probe', ['text' => 'fail']],
            ['kirby_tool_suggest', ['query' => 'wombat']],
            ['custom_probe', []],
            ['kirby_tool_suggest', ['query' => 'zzzz']],
        ] as [$name, $arguments]) {
            $requests[] = ['jsonrpc' => '2.0', 'id' => count($requests) + 1, 'method' => 'tools/call',
                'params' => ['_meta' => $meta, 'name' => $name, 'arguments' => (object) $arguments]];
        }
        $responses = runKirbyMcpStdioRequests($requests);
        $tools = allStdioTools($responses[0], $meta);
        expect($tools)->toHaveKeys(['custom_probe', 'custom_write'])
            ->and($tools['custom_write']['inputSchema']['required'])->toContain('allowWrite');
        expect($responses[1]['result']['structuredContent']['mcpJson'])->toBe([
            'text' => $text, 'count' => '7', 'loud' => true, 'off' => false, 'fixed' => 'locked',
            'data' => '{"empty":{},"list":[],"null":null}',
        ]);
        foreach ([2, 3, 4, 5] as $index) {
            expect($responses[$index]['error']['code'] ?? null)->toBe(-32602);
        }
        expect($responses[6]['result']['structuredContent']['ok'])->toBeTrue()
            ->and($responses[7]['result']['structuredContent']['ok'])->toBeFalse()
            ->and($responses[7]['result']['structuredContent']['message'])->toContain('denied')
            ->and($responses[7]['result']['isError'])->toBeTrue()
            ->and($responses[8]['result']['structuredContent']['ok'])->toBeFalse()
            ->and($responses[8]['result']['structuredContent']['exitCode'])->toBe(3)
            ->and($responses[8]['result']['isError'])->toBeTrue()
            ->and(array_column($responses[9]['result']['structuredContent']['suggestions'], 'name'))->toContain('custom_probe');
        expect($responses[10]['result']['isError'] ?? false)->toBeTrue()
            ->and($responses[10]['result']['content'][0]['text'] ?? '')->toContain('Required CLI input: text')
            ->and($responses[11]['result']['isError'] ?? false)->toBeFalse()
            ->and($responses[11]['result']['structuredContent'])->toHaveKey('suggestions');
    } finally {
        $original === null ? unlink($configPath) : file_put_contents($configPath, $original);
        unlink($commandPath);
        if ($createdDirectory) {
            rmdir(dirname($commandPath));
        }
    }
});

it('links render calls to one fixed MCP App with only configured asset origins', function (): void {
    $path = cmsPath() . '/.kirby-mcp/mcp.json';
    $original = is_file($path) ? file_get_contents($path) : null;
    $uri = 'ui://kirby/page-preview';
    $environment = cmsPath() . '/site/config/config.preview.example.test.php';
    $meta = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        'io.modelcontextprotocol/clientInfo' => ['name' => 'tests', 'version' => 'dev'],
    ];
    try {
        file_put_contents($environment, <<<'PHP'
<?php
throw new RuntimeException('Inactive configuration must not run');
return [
    'url' => ['https://site.test/en', 'https://de.example.test/de', 'http://localhost:8081/site', '*', 'https://user@example.test'],
    'plugin' => ['url' => 'https://not-the-site.test'],
];
PHP);
        file_put_contents($path, json_encode(['cli' => ['deny' => ['clear:cache']], 'preview' => ['assetOrigins' => [
            'https://site.test', 'http://localhost:8000', '*', 'https://site.test/path', 'data:',
        ]]], JSON_THROW_ON_ERROR));
        $guide = 'kirby://kb/scenarios%2F86-inline-page-preview';
        [$list, $read, $dynamic, $index, $recipe, $tasks, $file] = runKirbyMcpStdioRequests([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $meta]],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['_meta' => $meta, 'uri' => $uri]],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/read', 'params' => ['_meta' => $meta, 'uri' => $uri . '/about']],
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/read', 'params' => ['_meta' => $meta, 'uri' => 'kirby://kb']],
            ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/read', 'params' => ['_meta' => $meta, 'uri' => $guide]],
            ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'resources/read', 'params' => ['_meta' => $meta, 'uri' => 'ui://kirby/command-tasks']],
            ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/read', 'params' => ['_meta' => $meta, 'uri' => 'ui://kirby/file-preview']],
        ]);
        expect($index['result']['contents'][0]['text'])->toContain($guide)
            ->and($recipe['result']['contents'][0]['text'])->toContain('kirby_render_page', 'savedPagePreview.arguments');
        $tools = allStdioTools($list, $meta);
        $app = $read['result']['contents'][0];
        expect($tools['kirby_preview_file']['_meta']['ui']['resourceUri'])->toBe('ui://kirby/file-preview')
            ->and($file['result']['contents'][0]['mimeType'])->toBe('text/html;profile=mcp-app')
            ->and($file['result']['contents'][0]['text'])->toContain('ui/initialize', 'kirby_preview_file', 'kirby_list_files');
        expect($tools['kirby_list_children']['inputSchema']['properties']['parent']['properties']['id']['type'])->toBe('string');
        expect($tools['kirby_command_tasks']['_meta']['ui']['resourceUri'])->toBe('ui://kirby/command-tasks')
            ->and($tasks['result']['contents'][0]['mimeType'])->toBe('text/html;profile=mcp-app')
            ->and($tasks['result']['contents'][0]['text'])->toContain('ui/initialize', 'kirby_command_tasks', 'uuid:duplicates')
            ->not->toContain('clear:cache', 'mcp:render');
        expect($tools['kirby_render_page']['_meta']['ui']['resourceUri'])->toBe($uri)
            ->and($app['uri'])->toBe($uri)
            ->and($app['mimeType'])->toBe('text/html;profile=mcp-app')
            ->and($app['_meta']['ui']['csp']['resourceDomains'])->toBe([
                'https://site.test', 'http://localhost:8000', 'https://de.example.test', 'http://localhost:8081', 'https://preview.example.test',
            ])
            ->and($app['text'])->toContain('ui/initialize', 'kirby_render_page')
            ->and($dynamic)->toHaveKey('error');
    } finally {
        unlink($environment);
        $original === null ? unlink($path) : file_put_contents($path, $original);
    }
});

it('dispatches modern stdio tools without initialization and validates structured results', function (): void {
    $meta = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        'io.modelcontextprotocol/clientInfo' => ['name' => 'tests', 'version' => 'dev'],
    ];
    $responses = runKirbyMcpStdioRequests([
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $meta]],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            '_meta' => $meta, 'name' => 'kirby_info', 'arguments' => new stdClass(),
        ]],
    ]);

    expect($responses)->toHaveCount(2);
    $tools = array_column($responses[0]['result']['tools'], null, 'name');
    $result = $responses[1]['result'] ?? [];
    expect($responses[1]['id'])->toBe(2)
        ->and($result['isError'] ?? false)->toBeFalse()
        ->and($result)->toHaveKey('structuredContent');
    $schema = $tools['kirby_info']['outputSchema'];
    $sent = json_decode(json_encode($result['structuredContent'], JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
    $errors = (new Mcp\Server\Capability\Discovery\SchemaValidator())->validateAgainstJsonSchema($sent, $schema);
    expect($errors)->toBeEmpty()
        ->and(json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR))->toBe($result['structuredContent']);
});

it('negotiates only supported handshake protocol revisions', function (string $offered, string $expected): void {
    $responses = runKirbyMcpStdioRequests([[
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => $offered,
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'tests', 'version' => 'dev'],
        ],
    ]]);

    expect($responses[0]['result']['protocolVersion'] ?? null)->toBe($expected);
})->with([
    'supported older revision is echoed' => ['2024-11-05', '2024-11-05'],
    'unknown date counter-offers latest handshake revision' => ['1900-01-01', '2025-11-25'],
    'malformed date counter-offers latest handshake revision' => ['not-a-date', '2025-11-25'],
    'modern revision offered through initialize counter-offers the handshake revision' => ['2026-07-28', '2025-11-25'],
]);

it('keeps the init prerequisite for default stdio handshake sessions', function (): void {
    $responses = runKirbyMcpStdioRequests([
        [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => new stdClass(),
                'clientInfo' => ['name' => 'tests', 'version' => 'dev'],
            ],
        ],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'kirby_search',
                'arguments' => ['query' => 'config options'],
            ],
        ],
    ]);

    $toolResponse = $responses[1] ?? [];
    expect($toolResponse['id'] ?? null)->toBe(2)
        ->and($toolResponse['result']['isError'] ?? false)->toBeTrue()
        ->and($toolResponse['result']['content'][0]['text'] ?? '')->toContain('kirby_init');
});

it('returns invalid params for unknown references on known MCP methods', function (): void {
    $responses = runKirbyMcpStdioRequests([
        [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => new stdClass(),
                'clientInfo' => ['name' => 'tests', 'version' => 'dev'],
            ],
        ],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'kirby_init', 'arguments' => new stdClass()]],
        ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'missing_tool', 'arguments' => new stdClass()]],
        ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'completion/complete', 'params' => [
            'ref' => ['type' => 'ref/resource', 'uri' => 'kirby://missing'],
            'argument' => ['name' => 'value', 'value' => ''],
        ]],
    ]);

    $byId = [];
    foreach ($responses as $response) {
        if (isset($response['id'])) {
            $byId[$response['id']] = $response;
        }
    }
    foreach ([3, 4] as $id) {
        expect($byId[$id]['error']['code'] ?? null)->toBe(-32602);
    }
});

it('boots the MCP stdio server and answers initialize', function (): void {
    $bin = realpath(__DIR__ . '/../../bin/kirby-mcp');
    expect($bin)->not()->toBeFalse();

    $input = implode("\n", [
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2024-11-05',
                'capabilities' => new stdClass(),
                'clientInfo' => [
                    'name' => 'tests',
                    'version' => 'dev',
                ],
            ],
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => new stdClass(),
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'resources/list',
            'params' => new stdClass(),
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'resources/read',
            'params' => [
                'uri' => 'kirby://glossary',
            ],
        ], JSON_UNESCAPED_SLASHES),
        '',
    ]);

    $process = new Process(
        command: [
            PHP_BINARY,
            '-d',
            'display_errors=0',
            '-d',
            'display_startup_errors=0',
            $bin,
        ],
        cwd: cmsPath(),
        timeout: 15,
    );

    $process->setInput($input);
    $process->run();

    expect($process->getExitCode())->toBe(0);

    $lines = array_values(array_filter(array_map('trim', explode("\n", trim($process->getOutput())))));
    expect($lines)->not()->toBeEmpty();

    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        expect($decoded)->toBeArray();
    }

    $responses = array_map(
        static fn (string $line): array => json_decode($line, true),
        $lines
    );

    $byId = [];
    foreach ($responses as $response) {
        if (!array_key_exists('id', $response)) {
            continue;
        }
        $byId[(string) $response['id']] = $response;
    }

    expect($byId)->toHaveKey('1');
    expect($byId['1'])->toHaveKey('result');
    expect($byId['1']['result'])->toHaveKey('serverInfo');

    $serverInfo = $byId['1']['result']['serverInfo'];
    $composerJson = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'composer.json';
    $composerVersion = null;
    $expectedVersion = null;
    if (is_file($composerJson)) {
        $contents = file_get_contents($composerJson);
        if (is_string($contents) && trim($contents) !== '') {
            $decoded = json_decode($contents, true);
            if (is_array($decoded)) {
                $version = $decoded['version'] ?? null;
                if (is_string($version) && trim($version) !== '') {
                    $composerVersion = trim($version);
                }
            }
        }
    }

    if (class_exists(InstalledVersions::class)) {
        try {
            if (InstalledVersions::isInstalled('bnomei/kirby-mcp')) {
                $pretty = InstalledVersions::getPrettyVersion('bnomei/kirby-mcp');
                $reference = InstalledVersions::getReference('bnomei/kirby-mcp');

                if (is_string($pretty) && $pretty !== '') {
                    $isDev = str_starts_with($pretty, 'dev-') || $pretty === 'dev-main' || $pretty === 'dev-master';
                    if ($isDev && is_string($composerVersion) && $composerVersion !== '') {
                        $expectedVersion = $composerVersion;
                    } else {
                        $expectedVersion = $pretty;
                    }

                    if (is_string($reference) && $reference !== '') {
                        $expectedVersion .= '+' . substr($reference, 0, 7);
                    }
                }
            }
        } catch (Throwable) {
            // Fall through to the same file-based fallback used by the server factory.
        }
    }

    $expectedVersion ??= $composerVersion ?? '0.0.0';

    expect($serverInfo)->toHaveKey('version');
    expect($serverInfo['version'])->toBeString();
    expect($serverInfo['version'])->toBe($expectedVersion);

    $capabilities = $byId['1']['result']['capabilities'] ?? null;
    expect($capabilities)->toBeArray();
    expect($capabilities)->toHaveKey('resources');
    expect($capabilities)->not()->toHaveKey('logging');
    expect($capabilities['resources'])->toBeArray();
    expect($capabilities['resources']['subscribe'] ?? null)->toBeTrue();

    expect($byId)->toHaveKey('2');
    expect($byId['2'])->toHaveKey('result');
    expect($byId['2']['result'])->toHaveKey('tools');

    $tools = $byId['2']['result']['tools'];
    expect($tools)->toBeArray();

    $byName = [];
    foreach ($tools as $tool) {
        if (!is_array($tool)) {
            continue;
        }
        $name = $tool['name'] ?? null;
        if (is_string($name) && $name !== '') {
            $byName[$name] = $tool;
        }
    }

    foreach (['kirby_info', 'kirby_read_page_content'] as $toolName) {
        expect($byName)->toHaveKey($toolName);
        $tool = $byName[$toolName];
        $outputSchema = $tool['outputSchema'] ?? null;
        expect($outputSchema)->toBeArray();
        expect($outputSchema)->toHaveKey('type');
        expect($outputSchema['type'])->toBe('object');
    }

    foreach ([
        'kirby_read_page_content',
        'kirby_read_site_content',
        'kirby_read_file_content',
        'kirby_read_user_content',
    ] as $toolName) {
        $fieldSchemas = $byName[$toolName]['outputSchema']['oneOf'][0]['properties']['fieldSchemas'] ?? null;
        expect($fieldSchemas)->toBeArray();
        expect($fieldSchemas['type'] ?? null)->toBe('object');
        expect($fieldSchemas['additionalProperties']['type'] ?? null)->toBe('object');
    }

    $userEmailType = $byName['kirby_read_user_content']['outputSchema']['oneOf'][0]['properties']['user']['properties']['email']['type'] ?? null;
    expect($userEmailType)->toBeArray();
    expect($userEmailType)->toContain('string');
    expect($userEmailType)->toContain('null');

    foreach ([
        'kirby_update_page_content',
        'kirby_update_site_content',
        'kirby_update_file_content',
        'kirby_update_user_content',
    ] as $toolName) {
        expect($byName)->toHaveKey($toolName);
        $tool = $byName[$toolName];
        $inputSchema = $tool['inputSchema'] ?? null;
        expect($inputSchema)->toBeArray();
        $dataType = $inputSchema['properties']['data']['type'] ?? null;
        expect($dataType)->toBeArray();
        expect($dataType)->toContain('object');
        expect($dataType)->toContain('string');
        expect($inputSchema['properties']['data']['additionalProperties'] ?? null)->toBeTrue();
    }

    $arraySchemaViolations = [];
    foreach ($byName as $toolName => $tool) {
        $inputSchema = $tool['inputSchema'] ?? null;
        if (!is_array($inputSchema)) {
            continue;
        }

        collectArraySchemasWithoutItems($inputSchema, '#', $toolName, $arraySchemaViolations);
    }

    expect($arraySchemaViolations)->toBe([]);

    expect($byId)->toHaveKey('3');
    expect($byId['3'])->toHaveKey('result');
    expect($byId['3']['result'])->toHaveKey('resources');

    $resources = $byId['3']['result']['resources'];
    expect($resources)->toBeArray();

    $byUri = [];
    foreach ($resources as $resource) {
        if (!is_array($resource)) {
            continue;
        }

        expectCodexSafeResourceDescriptor($resource);

        $uri = $resource['uri'] ?? null;
        if (is_string($uri) && $uri !== '') {
            $byUri[$uri] = $resource;
        }
    }

    expect($byUri)->toHaveKey('kirby://glossary');
    $glossary = $byUri['kirby://glossary'];
    expect($glossary['title'] ?? null)->toBe('Kirby Glossary');
    expect($glossary['mimeType'] ?? null)->toBe('text/markdown');

    expect($byId)->toHaveKey('4');
    expect($byId['4'])->toHaveKey('result');
    $meta = $byId['4']['result']['contents'][0]['_meta'] ?? null;
    expect($meta)->toBeArray();
    expect($meta)->toHaveKey('lastModified');
});

it('boots the global reference MCP stdio server without project tools', function (): void {
    $bin = realpath(__DIR__ . '/../../bin/kirby-mcp');
    expect($bin)->not()->toBeFalse();

    $cwd = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kirby-mcp-global-reference-' . bin2hex(random_bytes(6));
    mkdir($cwd, 0777, true);

    $input = implode("\n", [
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2024-11-05',
                'capabilities' => new stdClass(),
                'clientInfo' => [
                    'name' => 'tests',
                    'version' => 'dev',
                ],
            ],
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => new stdClass(),
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'resources/list',
            'params' => new stdClass(),
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'resources/templates/list',
            'params' => new stdClass(),
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => [
                'name' => 'kirby_init',
                'arguments' => new stdClass(),
            ],
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'resources/read',
            'params' => [
                'uri' => 'kirby://tools',
            ],
        ], JSON_UNESCAPED_SLASHES),
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => [
                'name' => 'kirby_tool_suggest',
                'arguments' => [
                    'query' => 'render update roots page content',
                    'limit' => 20,
                ],
            ],
        ], JSON_UNESCAPED_SLASHES),
        '',
    ]);

    try {
        $process = new Process(
            command: [
                PHP_BINARY,
                '-d',
                'display_errors=0',
                '-d',
                'display_startup_errors=0',
                $bin,
                '--global',
            ],
            cwd: $cwd,
            env: [
                'KIRBY_MCP_PROJECT_ROOT' => false,
            ],
            timeout: 15,
        );

        $process->setInput($input);
        $process->run();
    } finally {
        @rmdir($cwd);
    }

    expect($process->getExitCode())->toBe(0);

    $lines = array_values(array_filter(array_map('trim', explode("\n", trim($process->getOutput())))));
    expect($lines)->not()->toBeEmpty();

    $byId = [];
    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        expect($decoded)->toBeArray();
        if (array_key_exists('id', $decoded)) {
            $byId[(string) $decoded['id']] = $decoded;
        }
    }

    expect($byId['1']['result']['serverInfo']['name'] ?? null)->toBe('Kirby MCP Reference');
    expect($byId['1']['result']['instructions'] ?? '')->toContain('global Kirby reference MCP');

    $tools = $byId['2']['result']['tools'] ?? [];
    $toolNames = array_values(array_filter(array_map(
        static fn (array $tool): ?string => is_string($tool['name'] ?? null) ? $tool['name'] : null,
        $tools,
    )));
    sort($toolNames);
    expect($toolNames)->toBe([
        'kirby_init',
        'kirby_online',
        'kirby_online_plugins',
        'kirby_search',
        'kirby_tool_suggest',
    ]);
    expect($toolNames)->not()->toContain('kirby_info');
    expect($toolNames)->not()->toContain('kirby_read_page_content');
    expect($toolNames)->not()->toContain('kirby_runtime_install');
    expect($toolNames)->not()->toContain('kirby_update_page_content');

    $resources = $byId['3']['result']['resources'] ?? [];
    $resourceUris = array_values(array_filter(array_map(
        static function (array $resource): ?string {
            expectCodexSafeResourceDescriptor($resource);

            return is_string($resource['uri'] ?? null) ? $resource['uri'] : null;
        },
        $resources,
    )));
    sort($resourceUris);
    expect($resourceUris)->toBe([
        'kirby://blueprints/update-schema',
        'kirby://extensions',
        'kirby://fields',
        'kirby://fields/update-schema',
        'kirby://glossary',
        'kirby://hooks',
        'kirby://kb',
        'kirby://sections',
        'kirby://tools',
    ]);
    expect($resourceUris)->not()->toContain('kirby://commands');
    expect($resourceUris)->not()->toContain('kirby://info');
    expect($resourceUris)->not()->toContain('kirby://roots');

    $templates = $byId['4']['result']['resourceTemplates'] ?? [];
    $templateUris = array_values(array_filter(array_map(
        static fn (array $template): ?string => is_string($template['uriTemplate'] ?? null) ? $template['uriTemplate'] : null,
        $templates,
    )));
    sort($templateUris);
    expect($templateUris)->toBe([
        'kirby://blueprint/{type}/update-schema',
        'kirby://extension/{name}',
        'kirby://field/{type}',
        'kirby://field/{type}/update-schema',
        'kirby://glossary/{term}',
        'kirby://hook/{name}',
        'kirby://kb/{path}',
        'kirby://section/{type}',
    ]);
    expect($templateUris)->not()->toContain('kirby://page/content/{encodedIdOrUuid}');

    $initText = $byId['5']['result']['content'][0]['text'] ?? '';
    expect($initText)->toBeString();
    expect($initText)->toContain('global reference mode');
    expect($initText)->toContain('not connected to any Kirby project');
    expect($initText)->toContain('"projectRoot": null');
    expect($initText)->not()->toContain('Composer Audit');
    expect($initText)->not()->toContain('missing getkirby/cms');
    expect($byId['5']['result']['isError'] ?? false)->not()->toBeTrue();

    $toolIndexText = $byId['6']['result']['contents'][0]['text'] ?? '';
    expect($toolIndexText)->toBeString();
    $toolIndex = json_decode($toolIndexText, true);
    expect($toolIndex)->toBeArray();
    $toolIndexItems = is_array($toolIndex) ? $toolIndex : [];
    $toolIndexNames = array_values(array_filter(array_map(
        static fn (mixed $item): ?string => is_array($item) && is_string($item['name'] ?? null)
            ? $item['name']
            : null,
        $toolIndexItems,
    )));
    expect($toolIndexNames)->toContain('kirby_search');
    expect($toolIndexNames)->toContain('kirby://field/{type}');
    expect($toolIndexNames)->not()->toContain('kirby_render_page');
    expect($toolIndexNames)->not()->toContain('kirby_roots');
    expect($toolIndexNames)->not()->toContain('kirby_update_page_content');

    $suggestions = $byId['7']['result']['structuredContent']['suggestions'] ?? [];
    expect($suggestions)->toBeArray();
    $suggestedNames = array_values(array_filter(array_map(
        static fn (array $suggestion): ?string => is_string($suggestion['name'] ?? null) ? $suggestion['name'] : null,
        $suggestions,
    )));
    expect($suggestedNames)->not()->toContain('kirby_render_page');
    expect($suggestedNames)->not()->toContain('kirby_roots');
    expect($suggestedNames)->not()->toContain('kirby_update_page_content');
});

/**
 * @param array<string, mixed> $schema
 * @param array<int, string> $violations
 */
function collectArraySchemasWithoutItems(array $schema, string $path, string $toolName, array &$violations): void
{
    $type = $schema['type'] ?? null;
    $isArraySchema = $type === 'array' || (is_array($type) && in_array('array', $type, true));

    if ($isArraySchema && !array_key_exists('items', $schema)) {
        $violations[] = $toolName . ' ' . $path;
    }

    foreach ($schema as $key => $value) {
        if (!is_array($value)) {
            continue;
        }

        collectArraySchemasWithoutItems(
            $value,
            $path . '/' . (is_int($key) ? (string) $key : $key),
            $toolName,
            $violations,
        );
    }
}

/**
 * @param array<int, array<string, mixed>> $requests
 * @return array<int, array<string, mixed>>
 */
function runKirbyMcpStdioRequests(array $requests): array
{
    $bin = realpath(__DIR__ . '/../../bin/kirby-mcp');
    expect($bin)->not()->toBeFalse();
    $input = implode("\n", array_map(
        static fn (array $request): string => json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        $requests,
    )) . "\n";
    $process = new Process([PHP_BINARY, '-d', 'display_errors=0', '-d', 'display_startup_errors=0', $bin], cmsPath(), timeout: 15);
    $process->setInput($input);
    $process->run();
    expect($process->getExitCode())->toBe(0);

    return array_map(
        static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        array_values(array_filter(array_map('trim', explode("\n", trim($process->getOutput()))))),
    );
}
