<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Tools;

use Bnomei\KirbyMcp\Install\RuntimeCommandsInstaller;
use Bnomei\KirbyMcp\Dumps\McpDumpContext;
use Bnomei\KirbyMcp\Mcp\Attributes\McpToolIndex;
use Bnomei\KirbyMcp\Mcp\DumpState;
use Bnomei\KirbyMcp\Mcp\McpLog;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Bnomei\KirbyMcp\Mcp\Resources\PageResources;
use Bnomei\KirbyMcp\Mcp\Support\FieldSchemaHelper;
use Bnomei\KirbyMcp\Mcp\Support\KirbyRuntimeContext;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommands;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommandResult;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommandRunner;
use Bnomei\KirbyMcp\Mcp\Tools\Concerns\StructuredToolResult;
use Bnomei\KirbyMcp\Project\KirbyMcpConfig;
use Bnomei\KirbyMcp\Support\StaticCache;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Schema\Elicitation\TitledEnumSchemaDefinition;
use Mcp\Schema\Notification\ResourceUpdatedNotification;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\RequestContext;
use Mcp\Server\Subscription\NotificationBusInterface;

final class RuntimeTools
{
    use StructuredToolResult;
    public const ENV_ENABLE_EVAL = 'KIRBY_MCP_ENABLE_EVAL';
    public const ENV_ENABLE_QUERY = 'KIRBY_MCP_ENABLE_QUERY';

    private const CLI_RESULT_SCHEMA = [
        'type' => ['object', 'null'],
        'properties' => [
            'exitCode' => ['type' => 'integer'],
            'stdout' => ['type' => 'string'],
            'stderr' => ['type' => 'string'],
            'timedOut' => ['type' => 'boolean'],
        ],
        'additionalProperties' => true,
    ];

    private const UPDATE_DATA_PROPERTY_SCHEMA = [
        'type' => ['object', 'string'],
        'description' => 'JSON object mapping field keys to values (pass the object directly or as a JSON string).',
        'additionalProperties' => true,
    ];

    private const READ_PAGE_CONTENT_OUTPUT_SCHEMA = [
        'type' => 'object',
        'oneOf' => [
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [true]],
                    'page' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'uuid' => ['type' => 'string'],
                            'template' => ['type' => 'string'],
                            'url' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'uuid', 'template', 'url'],
                        'additionalProperties' => true,
                    ],
                    'language' => ['type' => ['string', 'null']],
                    'keys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'truncatedKeys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'content' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                    'fieldSchemas' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'warningBlock' => ['type' => ['object', 'null']],
                    'savedPagePreview' => [
                        'type' => 'object',
                        'description' => 'Optional tool call for reviewing the saved page inline. Append a verified HTML fragment to arguments.id to focus a section.',
                        'properties' => [
                            'name' => ['const' => 'kirby_render_page'],
                            'arguments' => ['type' => 'object'],
                        ],
                        'required' => ['name', 'arguments'],
                    ],
                    'BEFORE_UPDATE_READ' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'warning' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok', 'page', 'keys', 'truncatedKeys', 'content', 'fieldSchemas', 'warning'],
                'additionalProperties' => true,
            ],
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [false]],
                    'needsRuntimeInstall' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'expectedCommandFile' => ['type' => 'string'],
                    'parseError' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok'],
                'additionalProperties' => true,
            ],
        ],
    ];

    private const READ_SITE_CONTENT_OUTPUT_SCHEMA = [
        'type' => 'object',
        'oneOf' => [
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [true]],
                    'site' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'url' => ['type' => 'string'],
                        ],
                        'required' => ['title', 'url'],
                        'additionalProperties' => true,
                    ],
                    'language' => ['type' => ['string', 'null']],
                    'languageCodes' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'defaultLanguage' => ['type' => ['string', 'null']],
                    'hasTranslation' => ['type' => ['boolean', 'null']],
                    'hasUnsavedChanges' => ['type' => 'boolean'],
                    'pendingChanges' => ['type' => 'array', 'items' => ['type' => 'object']],
                    'keys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'truncatedKeys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'content' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                    'fieldSchemas' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'warningBlock' => ['type' => ['object', 'null']],
                    'BEFORE_UPDATE_READ' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'warning' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok', 'site', 'keys', 'truncatedKeys', 'content', 'fieldSchemas', 'warning'],
                'additionalProperties' => true,
            ],
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [false]],
                    'needsRuntimeInstall' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'expectedCommandFile' => ['type' => 'string'],
                    'parseError' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok'],
                'additionalProperties' => true,
            ],
        ],
    ];

    private const READ_FILE_CONTENT_OUTPUT_SCHEMA = [
        'type' => 'object',
        'oneOf' => [
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [true]],
                    'file' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'uuid' => ['type' => 'string'],
                            'filename' => ['type' => 'string'],
                            'template' => ['type' => ['string', 'null']],
                            'url' => ['type' => 'string'],
                            'parent' => ['type' => ['object', 'null']],
                        ],
                        'required' => ['id', 'uuid', 'filename', 'url'],
                        'additionalProperties' => true,
                    ],
                    'language' => ['type' => ['string', 'null']],
                    'keys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'truncatedKeys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'content' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                    'fieldSchemas' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'warningBlock' => ['type' => ['object', 'null']],
                    'BEFORE_UPDATE_READ' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'warning' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok', 'file', 'keys', 'truncatedKeys', 'content', 'fieldSchemas', 'warning'],
                'additionalProperties' => true,
            ],
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [false]],
                    'needsRuntimeInstall' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'expectedCommandFile' => ['type' => 'string'],
                    'parseError' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok'],
                'additionalProperties' => true,
            ],
        ],
    ];

    private const READ_USER_CONTENT_OUTPUT_SCHEMA = [
        'type' => 'object',
        'oneOf' => [
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [true]],
                    'user' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'email' => ['type' => ['string', 'null']],
                            'name' => ['type' => ['string', 'null']],
                            'role' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'email', 'role'],
                        'additionalProperties' => true,
                    ],
                    'language' => ['type' => ['string', 'null']],
                    'keys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'truncatedKeys' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'content' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                    'fieldSchemas' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'warningBlock' => ['type' => ['object', 'null']],
                    'BEFORE_UPDATE_READ' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'warning' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok', 'user', 'keys', 'truncatedKeys', 'content', 'fieldSchemas', 'warning'],
                'additionalProperties' => true,
            ],
            [
                'type' => 'object',
                'properties' => [
                    'ok' => ['enum' => [false]],
                    'needsRuntimeInstall' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'expectedCommandFile' => ['type' => 'string'],
                    'parseError' => ['type' => 'string'],
                    'cli' => self::CLI_RESULT_SCHEMA,
                ],
                'required' => ['ok'],
                'additionalProperties' => true,
            ],
        ],
    ];

    public function __construct(
        private readonly ProjectContext $context = new ProjectContext(),
        private readonly ?NotificationBusInterface $notificationBus = null,
        private readonly bool $canRender = true,
    ) {
    }

    /**
     * Installs Kirby MCP runtime CLI commands into the project (e.g. `mcp:render`).
     *
     * @return array{
     *   projectRoot: string,
     *   commandsRoot: string,
     *   installed: array<int, string>,
     *   skipped: array<int, string>,
     *   errors: array<int, array{path: string, error: string}>
     * }
     */
    #[McpToolIndex(
        whenToUse: 'Run once per project to install/update the Kirby MCP runtime CLI commands into the project (site/commands or commands.local). Required for runtime-backed tools like render/content for pages, site, files, and users.',
        keywords: [
            'runtime' => 70,
            'install' => 90,
            'update' => 40,
            'commands' => 60,
            'mcp' => 30,
            'mcp:install' => 40,
            'mcp:update' => 40,
            'mcp:render' => 40,
            'mcp:blueprint' => 30,
            'mcp:blueprints' => 30,
            'mcp:cli:commands' => 30,
            'mcp:config:get' => 30,
            'mcp:collections' => 30,
            'mcp:controllers' => 30,
            'mcp:eval' => 30,
            'mcp:query:dot' => 30,
            'mcp:models' => 30,
            'mcp:plugins' => 30,
            'mcp:routes' => 30,
            'mcp:snippets' => 30,
            'mcp:templates' => 30,
            'mcp:page:update' => 30,
            'mcp:page:content' => 30,
            'mcp:site:update' => 30,
            'mcp:site:content' => 30,
            'mcp:file:update' => 30,
            'mcp:file:content' => 30,
            'mcp:user:update' => 30,
            'mcp:user:content' => 30,
        ],
    )]
    #[McpTool(
        name: 'kirby_runtime_install',
        title: 'Install Runtime Commands',
        description: 'Install project-local Kirby CLI commands used by Kirby MCP (e.g. `mcp:render`) into the Kirby project. Run this once per project (writes to site/commands or commands.local).',
        annotations: new ToolAnnotations(
            title: 'Install Runtime Commands',
            readOnlyHint: false,
            destructiveHint: true,
            idempotentHint: true,
            openWorldHint: false,
        ),
    )]
    public function runtimeInstall(bool $force = false, ?RequestContext $context = null): array|CallToolResult
    {
        try {
            $projectRoot = $this->context->projectRoot();

            $result = (new RuntimeCommandsInstaller())->install($projectRoot, $force);
            StaticCache::clearPrefix('cli:');
            StaticCache::clearPrefix('completion:');

            return $this->maybeStructuredResult($context, $result->toArray());
        } catch (\Throwable $exception) {
            McpLog::error($context, [
                'tool' => 'kirby_runtime_install',
                'error' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
            throw new ToolCallException($exception->getMessage());
        }
    }

    /**
     * Check whether the installed Kirby MCP runtime commands are present (expected command wrappers exist).
     *
     * @return array{
     *   projectRoot: string,
     *   host: string|null,
     *   commandsRoot: string,
     *   mcpCommandsDir: string,
     *   installed: bool,
     *   inSync: bool,
     *   expectedFiles: array<int, string>,
     *   installedFiles: array<int, string>,
     *   missingFiles: array<int, string>,
     *   message: string
     * }
     */
    #[McpToolIndex(
        whenToUse: 'Use to check whether the project-local Kirby MCP runtime commands are installed (expected command wrapper files exist).',
        keywords: [
            'runtime' => 50,
            'status' => 100,
            'sync' => 60,
            'drift' => 40,
            'install' => 30,
            'update' => 30,
        ],
    )]
    #[McpTool(
        name: 'kirby_runtime_status',
        title: 'Runtime Status',
        description: 'Check whether project-local Kirby MCP runtime CLI command wrappers are installed (presence check against the package’s expected command files).',
        annotations: new ToolAnnotations(
            title: 'Runtime Status',
            readOnlyHint: true,
            openWorldHint: false,
        ),
    )]
    public function runtimeStatus(?RequestContext $context = null): array|CallToolResult
    {
        $runtime = new KirbyRuntimeContext($this->context);
        $projectRoot = $runtime->projectRoot();
        $host = $runtime->host();
        $inspection = $runtime->rootsInspection();
        $defaultSiteRoot = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'site';
        $commandsRoot = $inspection->roots->commandsRoot() ?? $defaultSiteRoot . DIRECTORY_SEPARATOR . 'commands';

        $mcpCommandsDir = rtrim($commandsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mcp';
        $pluginsRoot = $inspection->roots->get('plugins') ?: $defaultSiteRoot . DIRECTORY_SEPARATOR . 'plugins';
        $pluginRoot = rtrim($pluginsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'kirby-mcp';
        $pluginMissing = array_values(array_filter(
            ['index.php', 'composer.json'],
            static fn (string $file): bool => !is_file($pluginRoot . DIRECTORY_SEPARATOR . $file)
        ));
        $plugin = ['root' => $pluginRoot, 'installed' => $pluginMissing === [], 'missingFiles' => $pluginMissing];

        $packageRoot = dirname(__DIR__, 3);
        $sourceRoot = rtrim($packageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'commands';
        $expectedFiles = $this->expectedCommandFiles($sourceRoot);

        if ($expectedFiles === []) {
            return $this->maybeStructuredResult($context, [
                'projectRoot' => $projectRoot,
                'host' => $host,
                'commandsRoot' => $commandsRoot,
                'mcpCommandsDir' => $mcpCommandsDir,
                'plugin' => $plugin,
                'installed' => false,
                'inSync' => false,
                'expectedFiles' => [],
                'installedFiles' => [],
                'missingFiles' => [],
                'message' => 'Package runtime commands directory missing or contains no PHP command files.',
            ]);
        }

        $installedFiles = [];
        $missingFiles = [];

        $commandsRoot = rtrim($commandsRoot, DIRECTORY_SEPARATOR);
        foreach ($expectedFiles as $relativePath) {
            $absolutePath = $commandsRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            if (is_file($absolutePath)) {
                $installedFiles[] = $relativePath;
                continue;
            }

            $missingFiles[] = $relativePath;
        }

        sort($installedFiles);
        sort($missingFiles);

        $installed = $installedFiles !== [];
        $inSync = $installed === true && $missingFiles === [] && $pluginMissing === [];

        $message = $inSync === true
            ? 'Runtime commands and plugin adapter are installed.'
            : ($installed === false
                ? 'Runtime commands are not installed. Run kirby_runtime_install (or `kirby mcp:install` once installed).'
                : 'Runtime commands or plugin adapter are partially installed. Run kirby_runtime_install (or `kirby mcp:update`) to install missing files.');
        if ($inspection->cliResult->timedOut) {
            $message = 'Kirby CLI roots discovery timed out. Checked the default paths only. ' . $message;
        }

        return $this->maybeStructuredResult($context, [
            'projectRoot' => $projectRoot,
            'host' => $host,
            'commandsRoot' => $commandsRoot,
            'mcpCommandsDir' => $mcpCommandsDir,
            'plugin' => $plugin,
            'installed' => $installed,
            'inSync' => $inSync,
            'expectedFiles' => $expectedFiles,
            'installedFiles' => $installedFiles,
            'missingFiles' => $missingFiles,
            'message' => $message,
        ]);
    }

    /**
     * Renders a Kirby page via the CLI runtime command `mcp:render`.
     *
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Show a local page or section inline in MCP Apps hosts, or inspect rendered HTML and errors. Example: {"id":"about#contact","language":"de"}. The layout depends on the host frame width.',
        keywords: [
            'render' => 100,
            'page' => 70,
            'html' => 50,
            'preview' => 100,
            'inline' => 70,
            'anchor' => 60,
            'scroll' => 60,
            'responsive' => 40,
            'output' => 40,
            'error' => 40,
            'debug' => 30,
            'uuid' => 20,
            'representation' => 20,
        ],
    )]
    #[McpTool(
        name: 'kirby_render_page',
        title: 'Render and Preview Page',
        meta: ['ui' => ['resourceUri' => PageResources::PREVIEW_URI]],
        description: 'Render a local Kirby page with the installed `kirby mcp:render` command. In MCP Apps hosts, complete HTML opens as a static inline preview. To show a specific section and language, call with {"id":"about#contact","language":"de"}. Where supported, users can change the path or language, render again or open the live page. Scripts and forms are disabled. Responsive layouts follow the preview frame width: a phone or narrow sidebar may show the mobile layout. You receive markup, effective language and an optional Panel link, not a screenshot or viewport dimensions. Do not claim a particular layout or section is visible from the HTML alone.',
        annotations: new ToolAnnotations(
            title: 'Render and Preview Page',
            readOnlyHint: true,
            openWorldHint: false,
        ),
    )]
    public function renderPage(
        #[Schema(description: 'Local page path, page:// UUID or site URL. Omit for home. Append #anchor to scroll to a matching element ID or named anchor. URLs identify local pages only.')]
        ?string $id = null,
        #[Schema(description: 'Use html for the inline preview. Other representations such as json return data only.')]
        string $contentType = 'html',
        #[Schema(description: 'Output limit in bytes. If truncated is true, the preview cannot display the page. Retry with a larger limit, e.g. 524288.')]
        int $maxChars = 20000,
        #[Schema(description: 'Bypass the page cache when checking recent changes.')]
        bool $noCache = false,
        bool $debug = false,
        #[Schema(description: 'Configured Kirby language code, e.g. de. Match the language of a translated URL. Omit for the current language or a single-language site.')]
        ?string $language = null,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $traceId = McpDumpContext::generateTraceId();
        DumpState::setLastTraceId($traceId, $context?->getSession());

        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context, [
            'KIRBY_MCP_TRACE_ID' => $traceId,
        ]));

        $args = [RuntimeCommands::RENDER];
        if (is_string($id) && $id !== '') {
            $args[] = $id;
        }

        $args[] = '--type=' . $contentType;
        $args[] = '--max=' . max(0, $maxChars);

        if ($language !== null) {
            $args[] = '--language=' . $language;
        }

        if ($noCache === true) {
            $args[] = '--no-cache';
        }

        if ($debug === true) {
            $args[] = '--debug';
        }

        $result = $runner->runMarkedJson(RuntimeCommands::RENDER_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, array_merge($result->needsRuntimeInstallResponse(), [
                'traceId' => $traceId,
            ]));
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
                'traceId' => $traceId,
            ]));
        }

        if (($context?->getRequest()->getMeta()['kirby-mcp/app'] ?? false) === true && !$debug) {
            return new CallToolResult([], structuredContent: $result->payload);
        }
        $payload = array_merge($result->payload, [
            'cli' => $debug || !($result->payload['ok'] ?? false) ? $result->cli() : $result->cliMeta(),
            'traceId' => $traceId,
        ]);

        return $this->maybeStructuredResult($context, $payload);
    }

    /**
     * Read a page's current content (drafts/changes-aware) via the runtime CLI command `mcp:page:content`.
     *
     * @return array<string, mixed>|CallToolResult
     */
    #[McpToolIndex(
        whenToUse: 'Use to read a page’s current content (drafts/changes-aware) via the installed runtime CLI command (safer than reading content files directly).',
        keywords: [
            'content' => 100,
            'read' => 80,
            'page' => 50,
            'fields' => 40,
            'draft' => 30,
            'uuid' => 20,
        ],
    )]
    #[McpTool(
        name: 'kirby_read_page_content',
        title: 'Read Page Content',
        description: 'Read page fields by ID or UUID via the installed `kirby mcp:page:content` command. Resource: `kirby://page/content/{encodedIdOrUuid}`. To show the saved page, use the optional savedPagePreview arguments with kirby_render_page. Append #anchor to the ID for a known HTML target.',
        annotations: new ToolAnnotations(
            title: 'Read Page Content',
            readOnlyHint: true,
            openWorldHint: false,
        ),
        outputSchema: self::READ_PAGE_CONTENT_OUTPUT_SCHEMA,
    )]
    public function readPageContent(
        ?string $id = null,
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $args = [RuntimeCommands::PAGE_CONTENT];
        if (is_string($id) && $id !== '') {
            $args[] = $id;
        }

        $maxCharsPerField = max(0, $maxCharsPerField);
        $args[] = '--max=' . $maxCharsPerField;

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::PAGE_CONTENT_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = self::contentAsObject(array_merge($result->payload, [
            'cli' => $result->cli(),
        ]));

        return $this->maybeStructuredResult($context, PageResources::withSavedPagePreview($payload, $this->canRender));
    }

    /**
     * Update a page's content via the runtime CLI command `mcp:page:update`.
     *
     * @param array<string, mixed>|string $data
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Update page content by ID or UUID with confirmation. After a successful save, use savedPagePreview for optional visual review.',
        keywords: [
            'update' => 100,
            'content' => 80,
            'write' => 70,
            'save' => 60,
            'page' => 50,
            'panel' => 30,
            'confirm' => 30,
            'uuid' => 20,
        ],
    )]
    #[McpTool(
        name: 'kirby_update_page_content',
        title: 'Update Page Content',
        description: 'Update a page’s content by id or uuid via the installed `kirby mcp:page:update` CLI command. PREREQUISITE: Read `kirby://blueprint/page/update-schema` plus `kirby://field/{type}/update-schema` for each field type before constructing payloads and set `payloadValidatedWithFieldSchemas=true`. `data` must be a JSON object mapping field keys to values (NOT an array), e.g. `{"title":"Hello","text":"..."}`. Pass the object directly (a JSON-encoded string is accepted for compatibility). It uses Kirby’s `$page->update($data, $language, $validate)` semantics. Recommended flow: call once with `confirm=false` to get a preview (`needsConfirm=true`, `updatedKeys`), then call again with `confirm=true` to actually write. Clients that support MCP elicitation may show an inline confirmation step; explicit `confirm=true` still works. Optional: `validate=true` to enforce blueprint rules; `language` to target a language. For field storage/payload guidance, see `kirby://fields/update-schema` and `kirby://field/{type}/update-schema`. See `kirby://tool-examples` for copy-ready inputs. Requires kirby_runtime_install first.',
        annotations: new ToolAnnotations(
            title: 'Update Page Content',
            readOnlyHint: false,
            destructiveHint: true,
            openWorldHint: false,
        ),
    )]
    #[Schema(properties: ['data' => self::UPDATE_DATA_PROPERTY_SCHEMA])]
    public function updatePageContent(
        string $id,
        array|string $data,
        bool $payloadValidatedWithFieldSchemas = false,
        bool $confirm = false,
        bool $validate = false,
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $id = trim($id);
        if ($id === '') {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'id must not be empty.',
            ]);
        }

        if ($payloadValidatedWithFieldSchemas !== true) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'needsSchemaValidation' => true,
                'message' => 'Before updating, read kirby://blueprint/page/update-schema and kirby://field/{type}/update-schema for each field type involved, then retry with payloadValidatedWithFieldSchemas=true.',
                'schemaRefs' => [
                    'kirby://blueprints/update-schema',
                    'kirby://blueprint/page/update-schema',
                    'kirby://fields/update-schema',
                    'kirby://field/{type}/update-schema',
                ],
            ]);
        }

        if (is_string($data)) {
            $raw = trim($data);
            if ($raw === '') {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'data must be a non-empty JSON object (pass an object or a JSON string containing an object).',
                ]);
            }

            try {
                $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'Invalid JSON for data: ' . $exception->getMessage(),
                ]);
            }
        }

        if (!is_array($data)) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'data must be a JSON object mapping field keys to values.',
            ]);
        }

        $maxCharsPerField = max(0, $maxCharsPerField);

        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'Unable to encode data to JSON: ' . $exception->getMessage(),
            ]);
        }

        $args = [
            RuntimeCommands::PAGE_UPDATE,
            $id,
            '--data=' . $json,
            '--max=' . $maxCharsPerField,
        ];

        if ($validate === true) {
            $args[] = '--validate';
        }

        if ($confirm === true) {
            $args[] = '--confirm';
        }

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::PAGE_UPDATE_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = array_merge($result->payload, [
            'cli' => $result->cli(),
        ]);

        if (
            $confirm !== true &&
            $this->shouldRunWithElicitedConfirm(
                $context,
                $payload,
                'Run kirby_update_page_content for page "' . $id . '" and apply keys: ' . $this->previewList(array_keys($data)) . '?',
                ['tool' => 'kirby_update_page_content', 'target' => $id, 'data' => $data, 'language' => $language, 'validate' => $validate, 'schemaValidated' => $payloadValidatedWithFieldSchemas, 'maxCharsPerField' => $maxCharsPerField],
            )
        ) {
            $confirmedArgs = $args;
            $confirmedArgs[] = '--confirm';

            $confirmed = $runner->runMarkedJson(RuntimeCommands::PAGE_UPDATE_FILE, $confirmedArgs, timeoutSeconds: 60);

            if ($confirmed->installed !== true) {
                return $this->maybeStructuredResult($context, $confirmed->needsRuntimeInstallResponse());
            }

            if (!is_array($confirmed->payload)) {
                return $this->maybeStructuredResult($context, $confirmed->parseErrorResponse([
                    'cli' => $confirmed->cli(),
                ]));
            }

            $payload = array_merge($confirmed->payload, [
                'cli' => $confirmed->cli(),
                'confirmedVia' => 'elicitation',
            ]);
        }

        $this->notifyUpdatedResourceUris(
            $context,
            $payload,
            $this->templateResourceUris('page/content', [
                $id,
                is_array($payload['page'] ?? null) ? ($payload['page']['id'] ?? null) : null,
                is_array($payload['page'] ?? null) ? ($payload['page']['uuid'] ?? null) : null,
            ]),
        );

        return $this->maybeStructuredResult($context, PageResources::withSavedPagePreview($payload, $this->canRender));
    }

    /**
     * Read the site content via the runtime CLI command `mcp:site:content`.
     *
     * @return array<string, mixed>|CallToolResult
     */
    #[McpToolIndex(
        whenToUse: 'Use to read the site’s current content via the installed runtime CLI command (safer than reading content files directly).',
        keywords: [
            'content' => 100,
            'read' => 80,
            'site' => 60,
            'fields' => 40,
        ],
    )]
    #[McpTool(
        name: 'kirby_read_site_content',
        title: 'Read Site Content',
        description: 'Read saved site fields, configured languages and saved translation presence. pendingChanges describes the site itself in the requested language, or across all languages if omitted. Use kirby_find_pages and kirby_find_files for other models. Resource: `kirby://site/content`.',
        annotations: new ToolAnnotations(
            title: 'Read Site Content',
            readOnlyHint: true,
            openWorldHint: false,
        ),
        outputSchema: self::READ_SITE_CONTENT_OUTPUT_SCHEMA,
    )]
    public function readSiteContent(
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $maxCharsPerField = max(0, $maxCharsPerField);

        $args = [
            RuntimeCommands::SITE_CONTENT,
            '--max=' . $maxCharsPerField,
        ];

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::SITE_CONTENT_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = self::contentAsObject(array_merge($result->payload, [
            'cli' => $result->cli(),
        ]));

        return $this->maybeStructuredResult($context, $payload);
    }

    /**
     * Read a file's content/metadata via the runtime CLI command `mcp:file:content`.
     *
     * @return array<string, mixed>|CallToolResult
     */
    #[McpToolIndex(
        whenToUse: 'Use to read a file’s current content/metadata by id or uuid via the installed runtime CLI command.',
        keywords: [
            'content' => 90,
            'read' => 80,
            'file' => 70,
            'uuid' => 40,
            'metadata' => 40,
        ],
    )]
    #[McpTool(
        name: 'kirby_read_file_content',
        title: 'Read File Content',
        description: 'Read a file’s content/metadata by id or uuid via the installed `kirby mcp:file:content` CLI command. Requires kirby_runtime_install first. Resource template: `kirby://file/content/{encodedIdOrUuid}`.',
        annotations: new ToolAnnotations(
            title: 'Read File Content',
            readOnlyHint: true,
            openWorldHint: false,
        ),
        outputSchema: self::READ_FILE_CONTENT_OUTPUT_SCHEMA,
    )]
    public function readFileContent(
        string $id,
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $id = trim($id);
        if ($id === '') {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'id must not be empty.',
            ]);
        }

        $maxCharsPerField = max(0, $maxCharsPerField);

        $args = [
            RuntimeCommands::FILE_CONTENT,
            $id,
            '--max=' . $maxCharsPerField,
        ];

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::FILE_CONTENT_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = self::contentAsObject(array_merge($result->payload, [
            'cli' => $result->cli(),
        ]));

        return $this->maybeStructuredResult($context, $payload);
    }

    /**
     * Read a user's content via the runtime CLI command `mcp:user:content`.
     *
     * @return array<string, mixed>|CallToolResult
     */
    #[McpToolIndex(
        whenToUse: 'Use to read a user’s current content by id or email via the installed runtime CLI command.',
        keywords: [
            'content' => 90,
            'read' => 80,
            'user' => 70,
            'email' => 40,
        ],
    )]
    #[McpTool(
        name: 'kirby_read_user_content',
        title: 'Read User Content',
        description: 'Read a user’s content by id or email via the installed `kirby mcp:user:content` CLI command. Requires kirby_runtime_install first. Resource template: `kirby://user/content/{encodedIdOrEmail}`.',
        annotations: new ToolAnnotations(
            title: 'Read User Content',
            readOnlyHint: true,
            openWorldHint: false,
        ),
        outputSchema: self::READ_USER_CONTENT_OUTPUT_SCHEMA,
    )]
    public function readUserContent(
        string $id,
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $id = trim($id);
        if ($id === '') {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'id must not be empty.',
            ]);
        }

        $maxCharsPerField = max(0, $maxCharsPerField);

        $args = [
            RuntimeCommands::USER_CONTENT,
            $id,
            '--max=' . $maxCharsPerField,
        ];

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::USER_CONTENT_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = self::contentAsObject(array_merge($result->payload, [
            'cli' => $result->cli(),
        ]));

        return $this->maybeStructuredResult($context, $payload);
    }

    /**
     * Update the site content via the runtime CLI command `mcp:site:update`.
     *
     * @param array<string, mixed>|string $data
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Use to update site content via Kirby runtime, with explicit confirm=true guard.',
        keywords: [
            'update' => 100,
            'content' => 80,
            'write' => 70,
            'save' => 60,
            'site' => 60,
            'confirm' => 30,
        ],
    )]
    #[McpTool(
        name: 'kirby_update_site_content',
        title: 'Update Site Content',
        description: 'Update the site’s content via the installed `kirby mcp:site:update` CLI command. PREREQUISITE: Read `kirby://blueprint/site/update-schema` plus `kirby://field/{type}/update-schema` for each field type before constructing payloads and set `payloadValidatedWithFieldSchemas=true`. `data` must be a JSON object mapping field keys to values (NOT an array), e.g. `{"title":"Hello"}`. Pass the object directly (a JSON-encoded string is accepted for compatibility). It uses Kirby’s `$site->update($data, $language, $validate)` semantics. Recommended flow: call once with `confirm=false` to get a preview (`needsConfirm=true`, `updatedKeys`), then call again with `confirm=true` to actually write. Clients that support MCP elicitation may show an inline confirmation step; explicit `confirm=true` still works. Optional: `validate=true` to enforce blueprint rules; `language` to target a language. For field storage/payload guidance, see `kirby://fields/update-schema` and `kirby://field/{type}/update-schema`. See `kirby://tool-examples` for copy-ready inputs. Requires kirby_runtime_install first.',
        annotations: new ToolAnnotations(
            title: 'Update Site Content',
            readOnlyHint: false,
            destructiveHint: true,
            openWorldHint: false,
        ),
    )]
    #[Schema(properties: ['data' => self::UPDATE_DATA_PROPERTY_SCHEMA])]
    public function updateSiteContent(
        array|string $data,
        bool $payloadValidatedWithFieldSchemas = false,
        bool $confirm = false,
        bool $validate = false,
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        if ($payloadValidatedWithFieldSchemas !== true) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'needsSchemaValidation' => true,
                'message' => 'Before updating, read kirby://blueprint/site/update-schema and kirby://field/{type}/update-schema for each field type involved, then retry with payloadValidatedWithFieldSchemas=true.',
                'schemaRefs' => [
                    'kirby://blueprints/update-schema',
                    'kirby://blueprint/site/update-schema',
                    'kirby://fields/update-schema',
                    'kirby://field/{type}/update-schema',
                ],
            ]);
        }

        if (is_string($data)) {
            $raw = trim($data);
            if ($raw === '') {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'data must be a non-empty JSON object (pass an object or a JSON string containing an object).',
                ]);
            }

            try {
                $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'Invalid JSON for data: ' . $exception->getMessage(),
                ]);
            }
        }

        if (!is_array($data)) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'data must be a JSON object mapping field keys to values.',
            ]);
        }

        $maxCharsPerField = max(0, $maxCharsPerField);

        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'Unable to encode data to JSON: ' . $exception->getMessage(),
            ]);
        }

        $args = [
            RuntimeCommands::SITE_UPDATE,
            '--data=' . $json,
            '--max=' . $maxCharsPerField,
        ];

        if ($validate === true) {
            $args[] = '--validate';
        }

        if ($confirm === true) {
            $args[] = '--confirm';
        }

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::SITE_UPDATE_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = array_merge($result->payload, [
            'cli' => $result->cli(),
        ]);

        if (
            $confirm !== true &&
            $this->shouldRunWithElicitedConfirm(
                $context,
                $payload,
                'Run kirby_update_site_content and apply keys: ' . $this->previewList(array_keys($data)) . '?',
                ['tool' => 'kirby_update_site_content', 'target' => 'site', 'data' => $data, 'language' => $language, 'validate' => $validate, 'schemaValidated' => $payloadValidatedWithFieldSchemas, 'maxCharsPerField' => $maxCharsPerField],
            )
        ) {
            $confirmedArgs = $args;
            $confirmedArgs[] = '--confirm';

            $confirmed = $runner->runMarkedJson(RuntimeCommands::SITE_UPDATE_FILE, $confirmedArgs, timeoutSeconds: 60);

            if ($confirmed->installed !== true) {
                return $this->maybeStructuredResult($context, $confirmed->needsRuntimeInstallResponse());
            }

            if (!is_array($confirmed->payload)) {
                return $this->maybeStructuredResult($context, $confirmed->parseErrorResponse([
                    'cli' => $confirmed->cli(),
                ]));
            }

            $payload = array_merge($confirmed->payload, [
                'cli' => $confirmed->cli(),
                'confirmedVia' => 'elicitation',
            ]);
        }

        $this->notifyUpdatedResourceUris(
            $context,
            $payload,
            ['kirby://site/content'],
        );

        return $this->maybeStructuredResult($context, $payload);
    }

    /**
     * Update a file's content/metadata via the runtime CLI command `mcp:file:update`.
     *
     * @param array<string, mixed>|string $data
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Use to update file metadata (by id or uuid) via Kirby runtime, with explicit confirm=true guard.',
        keywords: [
            'update' => 100,
            'content' => 70,
            'metadata' => 80,
            'file' => 70,
            'write' => 60,
            'confirm' => 30,
            'uuid' => 20,
        ],
    )]
    #[McpTool(
        name: 'kirby_update_file_content',
        title: 'Update File Content',
        description: 'Update a file’s content/metadata by id or uuid via the installed `kirby mcp:file:update` CLI command. PREREQUISITE: Read `kirby://blueprint/file/update-schema` plus `kirby://field/{type}/update-schema` for each field type before constructing payloads and set `payloadValidatedWithFieldSchemas=true`. `data` must be a JSON object mapping field keys to values (NOT an array), e.g. `{"alt":"Hello"}`. Pass the object directly (a JSON-encoded string is accepted for compatibility). It uses Kirby’s `$file->update($data, $language, $validate)` semantics. Recommended flow: call once with `confirm=false` to get a preview (`needsConfirm=true`, `updatedKeys`), then call again with `confirm=true` to actually write. Clients that support MCP elicitation may show an inline confirmation step; explicit `confirm=true` still works. Optional: `validate=true` to enforce blueprint rules; `language` to target a language. For field storage/payload guidance, see `kirby://fields/update-schema` and `kirby://field/{type}/update-schema`. See `kirby://tool-examples` for copy-ready inputs. Requires kirby_runtime_install first.',
        annotations: new ToolAnnotations(
            title: 'Update File Content',
            readOnlyHint: false,
            destructiveHint: true,
            openWorldHint: false,
        ),
    )]
    #[Schema(properties: ['data' => self::UPDATE_DATA_PROPERTY_SCHEMA])]
    public function updateFileContent(
        string $id,
        array|string $data,
        bool $payloadValidatedWithFieldSchemas = false,
        bool $confirm = false,
        bool $validate = false,
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $id = trim($id);
        if ($id === '') {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'id must not be empty.',
            ]);
        }

        if ($payloadValidatedWithFieldSchemas !== true) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'needsSchemaValidation' => true,
                'message' => 'Before updating, read kirby://blueprint/file/update-schema and kirby://field/{type}/update-schema for each field type involved, then retry with payloadValidatedWithFieldSchemas=true.',
                'schemaRefs' => [
                    'kirby://blueprints/update-schema',
                    'kirby://blueprint/file/update-schema',
                    'kirby://fields/update-schema',
                    'kirby://field/{type}/update-schema',
                ],
            ]);
        }

        if (is_string($data)) {
            $raw = trim($data);
            if ($raw === '') {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'data must be a non-empty JSON object (pass an object or a JSON string containing an object).',
                ]);
            }

            try {
                $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'Invalid JSON for data: ' . $exception->getMessage(),
                ]);
            }
        }

        if (!is_array($data)) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'data must be a JSON object mapping field keys to values.',
            ]);
        }

        $maxCharsPerField = max(0, $maxCharsPerField);

        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'Unable to encode data to JSON: ' . $exception->getMessage(),
            ]);
        }

        $args = [
            RuntimeCommands::FILE_UPDATE,
            $id,
            '--data=' . $json,
            '--max=' . $maxCharsPerField,
        ];

        if ($validate === true) {
            $args[] = '--validate';
        }

        if ($confirm === true) {
            $args[] = '--confirm';
        }

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::FILE_UPDATE_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = array_merge($result->payload, [
            'cli' => $result->cli(),
        ]);

        if (
            $confirm !== true &&
            $this->shouldRunWithElicitedConfirm(
                $context,
                $payload,
                'Run kirby_update_file_content for file "' . $id . '" and apply keys: ' . $this->previewList(array_keys($data)) . '?',
                ['tool' => 'kirby_update_file_content', 'target' => $id, 'data' => $data, 'language' => $language, 'validate' => $validate, 'schemaValidated' => $payloadValidatedWithFieldSchemas, 'maxCharsPerField' => $maxCharsPerField],
            )
        ) {
            $confirmedArgs = $args;
            $confirmedArgs[] = '--confirm';

            $confirmed = $runner->runMarkedJson(RuntimeCommands::FILE_UPDATE_FILE, $confirmedArgs, timeoutSeconds: 60);

            if ($confirmed->installed !== true) {
                return $this->maybeStructuredResult($context, $confirmed->needsRuntimeInstallResponse());
            }

            if (!is_array($confirmed->payload)) {
                return $this->maybeStructuredResult($context, $confirmed->parseErrorResponse([
                    'cli' => $confirmed->cli(),
                ]));
            }

            $payload = array_merge($confirmed->payload, [
                'cli' => $confirmed->cli(),
                'confirmedVia' => 'elicitation',
            ]);
        }

        $this->notifyUpdatedResourceUris(
            $context,
            $payload,
            $this->templateResourceUris('file/content', [
                $id,
                is_array($payload['file'] ?? null) ? ($payload['file']['id'] ?? null) : null,
                is_array($payload['file'] ?? null) ? ($payload['file']['uuid'] ?? null) : null,
            ]),
        );

        return $this->maybeStructuredResult($context, $payload);
    }

    /**
     * Update a user's content via the runtime CLI command `mcp:user:update`.
     *
     * @param array<string, mixed>|string $data
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Use to update user content (by id or email) via Kirby runtime, with explicit confirm=true guard.',
        keywords: [
            'update' => 100,
            'content' => 80,
            'write' => 70,
            'user' => 70,
            'email' => 40,
            'confirm' => 30,
        ],
    )]
    #[McpTool(
        name: 'kirby_update_user_content',
        title: 'Update User Content',
        description: 'Update a user’s content by id or email via the installed `kirby mcp:user:update` CLI command. PREREQUISITE: Read `kirby://blueprint/user/update-schema` plus `kirby://field/{type}/update-schema` for each field type before constructing payloads and set `payloadValidatedWithFieldSchemas=true`. `data` must be a JSON object mapping field keys to values (NOT an array), e.g. `{"city":"Berlin"}`. Pass the object directly (a JSON-encoded string is accepted for compatibility). It uses Kirby’s `$user->update($data, $language, $validate)` semantics. Recommended flow: call once with `confirm=false` to get a preview (`needsConfirm=true`, `updatedKeys`), then call again with `confirm=true` to actually write. Clients that support MCP elicitation may show an inline confirmation step; explicit `confirm=true` still works. Optional: `validate=true` to enforce blueprint rules; `language` to target a language. For field storage/payload guidance, see `kirby://fields/update-schema` and `kirby://field/{type}/update-schema`. See `kirby://tool-examples` for copy-ready inputs. Requires kirby_runtime_install first.',
        annotations: new ToolAnnotations(
            title: 'Update User Content',
            readOnlyHint: false,
            destructiveHint: true,
            openWorldHint: false,
        ),
    )]
    #[Schema(properties: ['data' => self::UPDATE_DATA_PROPERTY_SCHEMA])]
    public function updateUserContent(
        string $id,
        array|string $data,
        bool $payloadValidatedWithFieldSchemas = false,
        bool $confirm = false,
        bool $validate = false,
        ?string $language = null,
        int $maxCharsPerField = 20000,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $id = trim($id);
        if ($id === '') {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'id must not be empty.',
            ]);
        }

        if ($payloadValidatedWithFieldSchemas !== true) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'needsSchemaValidation' => true,
                'message' => 'Before updating, read kirby://blueprint/user/update-schema and kirby://field/{type}/update-schema for each field type involved, then retry with payloadValidatedWithFieldSchemas=true.',
                'schemaRefs' => [
                    'kirby://blueprints/update-schema',
                    'kirby://blueprint/user/update-schema',
                    'kirby://fields/update-schema',
                    'kirby://field/{type}/update-schema',
                ],
            ]);
        }

        if (is_string($data)) {
            $raw = trim($data);
            if ($raw === '') {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'data must be a non-empty JSON object (pass an object or a JSON string containing an object).',
                ]);
            }

            try {
                $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                return $this->maybeStructuredResult($context, [
                    'ok' => false,
                    'message' => 'Invalid JSON for data: ' . $exception->getMessage(),
                ]);
            }
        }

        if (!is_array($data)) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'data must be a JSON object mapping field keys to values.',
            ]);
        }

        $maxCharsPerField = max(0, $maxCharsPerField);

        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'message' => 'Unable to encode data to JSON: ' . $exception->getMessage(),
            ]);
        }

        $args = [
            RuntimeCommands::USER_UPDATE,
            $id,
            '--data=' . $json,
            '--max=' . $maxCharsPerField,
        ];

        if ($validate === true) {
            $args[] = '--validate';
        }

        if ($confirm === true) {
            $args[] = '--confirm';
        }

        if (is_string($language) && trim($language) !== '') {
            $args[] = '--language=' . trim($language);
        }

        $result = $runner->runMarkedJson(RuntimeCommands::USER_UPDATE_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]));
        }

        $payload = array_merge($result->payload, [
            'cli' => $result->cli(),
        ]);

        if (
            $confirm !== true &&
            $this->shouldRunWithElicitedConfirm(
                $context,
                $payload,
                'Run kirby_update_user_content for user "' . $id . '" and apply keys: ' . $this->previewList(array_keys($data)) . '?',
                ['tool' => 'kirby_update_user_content', 'target' => $id, 'data' => $data, 'language' => $language, 'validate' => $validate, 'schemaValidated' => $payloadValidatedWithFieldSchemas, 'maxCharsPerField' => $maxCharsPerField],
            )
        ) {
            $confirmedArgs = $args;
            $confirmedArgs[] = '--confirm';

            $confirmed = $runner->runMarkedJson(RuntimeCommands::USER_UPDATE_FILE, $confirmedArgs, timeoutSeconds: 60);

            if ($confirmed->installed !== true) {
                return $this->maybeStructuredResult($context, $confirmed->needsRuntimeInstallResponse());
            }

            if (!is_array($confirmed->payload)) {
                return $this->maybeStructuredResult($context, $confirmed->parseErrorResponse([
                    'cli' => $confirmed->cli(),
                ]));
            }

            $payload = array_merge($confirmed->payload, [
                'cli' => $confirmed->cli(),
                'confirmedVia' => 'elicitation',
            ]);
        }

        $this->notifyUpdatedResourceUris(
            $context,
            $payload,
            $this->templateResourceUris('user/content', [
                $id,
                is_array($payload['user'] ?? null) ? ($payload['user']['id'] ?? null) : null,
                is_array($payload['user'] ?? null) ? ($payload['user']['email'] ?? null) : null,
            ]),
        );

        return $this->maybeStructuredResult($context, $payload);
    }

    /**
     * Execute PHP code inside Kirby runtime via the installed CLI command `mcp:eval`.
     *
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Use like `tinker` / a REPL for quick inspection in Kirby runtime (execute small PHP snippets in project context). Disabled by default; requires explicit enable + confirm.',
        keywords: [
            'eval' => 100,
            'tinker' => 80,
            'php' => 30,
            '-r' => 70,
            'execute' => 60,
            'inspect' => 50,
            'debug' => 40,
            'repl' => 30,
            'runtime' => 30,
        ],
    )]
    #[McpTool(
        name: 'kirby_eval',
        title: 'Eval (CLI)',
        description: 'Tinker/REPL (`tinker`): Execute PHP code in Kirby runtime via the installed `kirby mcp:eval` CLI command and return structured JSON (captured stdout + return value). Call it repeatedly like a REPL for quick inspection/debugging; tip: end with `return ...;` to capture a value. Disabled by default; enable via env `KIRBY_MCP_ENABLE_EVAL=1` or `.kirby-mcp/mcp.json` `{\"eval\":{\"enabled\":true}}`. Requires confirmation (`confirm=true` or client-side MCP elicitation) and kirby_runtime_install first.',
        annotations: new ToolAnnotations(
            title: 'Eval (CLI)',
            readOnlyHint: false,
            destructiveHint: true,
            openWorldHint: false,
        ),
    )]
    public function evalPhp(
        string $code,
        bool $confirm = false,
        int $maxChars = 20000,
        int $timeoutSeconds = 60,
        bool $debug = false,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $projectRoot = $this->context->projectRoot();
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $enabled = $this->isEvalEnabled($projectRoot);
        if ($enabled !== true) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'enabled' => false,
                'needsEnable' => true,
                'message' => 'Eval is disabled by default. Enable via env ' . self::ENV_ENABLE_EVAL . '=1 or via .kirby-mcp/mcp.json: {"eval":{"enabled":true}}.',
            ]);
        }

        $args = [RuntimeCommands::EVAL, $code, '--max=' . max(0, $maxChars)];

        if ($confirm === true) {
            $args[] = '--confirm';
        }

        if ($debug === true) {
            $args[] = '--debug';
        }

        $result = $runner->runMarkedJson(RuntimeCommands::EVAL_FILE, $args, timeoutSeconds: $timeoutSeconds);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cliMeta' => $result->cliMeta(),
                'message' => $debug === true ? null : RuntimeCommandResult::DEBUG_RETRY_MESSAGE,
                'cli' => $debug === true ? $result->cli() : null,
            ]));
        }

        $payload = $result->payload;
        $confirmedViaElicitation = false;

        if (
            $confirm !== true &&
            $this->shouldRunWithElicitedConfirm(
                $context,
                $payload,
                'Run kirby_eval and execute this PHP snippet in Kirby runtime? ' . $this->previewText($code),
                ['tool' => 'kirby_eval', 'code' => $code, 'maxChars' => $maxChars, 'timeoutSeconds' => $timeoutSeconds, 'debug' => $debug],
            )
        ) {
            $confirmedArgs = $args;
            $confirmedArgs[] = '--confirm';

            $confirmed = $runner->runMarkedJson(RuntimeCommands::EVAL_FILE, $confirmedArgs, timeoutSeconds: $timeoutSeconds);

            if ($confirmed->installed !== true) {
                return $this->maybeStructuredResult($context, $confirmed->needsRuntimeInstallResponse());
            }

            if (!is_array($confirmed->payload)) {
                return $this->maybeStructuredResult($context, $confirmed->parseErrorResponse([
                    'cliMeta' => $confirmed->cliMeta(),
                    'message' => $debug === true ? null : RuntimeCommandResult::DEBUG_RETRY_MESSAGE,
                    'cli' => $debug === true ? $confirmed->cli() : null,
                ]));
            }

            $result = $confirmed;
            $payload = $confirmed->payload;
            $confirmedViaElicitation = true;
        }

        /** @var array<string, mixed> $response */
        $response = $payload;

        if (isset($response['blueprints']) && is_array($response['blueprints'])) {
            foreach ($response['blueprints'] as $index => $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                if (!is_array($entry['fieldSchemas'] ?? null)) {
                    $entry['fieldSchemas'] = is_array($entry['data'] ?? null)
                        ? FieldSchemaHelper::fromBlueprintData($entry['data'])
                        : [];
                }

                $response['blueprints'][$index] = $entry;
            }
        }
        $response['cliMeta'] = $result->cliMeta();

        if ($debug === true) {
            $response['cli'] = $result->cli();
        }

        if ($confirmedViaElicitation === true) {
            $response['confirmedVia'] = 'elicitation';
        }

        return $this->maybeStructuredResult($context, $response);
    }

    /**
     * Evaluate a Kirby query language (dot-notation) string in Kirby runtime.
     *
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Evaluate Kirby query language (dot-notation) strings to verify blueprint queries against runtime data. Enabled by default; requires confirm and can be disabled via config.',
        keywords: [
            'query' => 100,
            'dot' => 80,
            'dot-notation' => 60,
            'query-language' => 70,
            'blueprint' => 60,
            'options' => 40,
            'fetch' => 40,
            'evaluate' => 60,
            'runner' => 30,
            'ast' => 30,
        ],
    )]
    #[McpTool(
        name: 'kirby_query_dot',
        title: 'Query (Dot Notation)',
        description: 'Evaluate Kirby query language (dot-notation) strings in Kirby runtime via the installed `kirby mcp:query:dot` CLI command and return structured JSON. Enabled by default; disable via `.kirby-mcp/mcp.json` (`{\"query\":{\"enabled\":false}}`) and still requires confirmation (`confirm=true` or client-side MCP elicitation). Use `model` to set context (page id or UUID like `page://...`, `file://...`, `user://...`, user email, file path with extension, or `site`). See `kirby://glossary/query-language`. Requires kirby_runtime_install first.',
        annotations: new ToolAnnotations(
            title: 'Query (Dot Notation)',
            readOnlyHint: false,
            destructiveHint: true,
            openWorldHint: false,
        ),
    )]
    public function queryDot(
        string $query,
        ?string $model = null,
        bool $confirm = false,
        int $timeoutSeconds = 60,
        bool $debug = false,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $projectRoot = $this->context->projectRoot();
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $enabled = $this->isQueryEnabled($projectRoot);
        if ($enabled !== true) {
            return $this->maybeStructuredResult($context, [
                'ok' => false,
                'enabled' => false,
                'needsEnable' => true,
                'message' => 'Query evaluation is disabled. Enable via env ' . self::ENV_ENABLE_QUERY . '=1 or via .kirby-mcp/mcp.json: {"query":{"enabled":true}}.',
            ]);
        }

        $args = [RuntimeCommands::QUERY_DOT, $query];

        if (is_string($model) && trim($model) !== '') {
            $args[] = '--model=' . trim($model);
        }

        if ($confirm === true) {
            $args[] = '--confirm';
        }

        if ($debug === true) {
            $args[] = '--debug';
        }

        $result = $runner->runMarkedJson(RuntimeCommands::QUERY_DOT_FILE, $args, timeoutSeconds: $timeoutSeconds);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cliMeta' => $result->cliMeta(),
                'message' => $debug === true ? null : RuntimeCommandResult::DEBUG_RETRY_MESSAGE,
                'cli' => $debug === true ? $result->cli() : null,
            ]));
        }

        $payload = $result->payload;
        $confirmedViaElicitation = false;

        if (
            $confirm !== true &&
            $this->shouldRunWithElicitedConfirm(
                $context,
                $payload,
                'Run kirby_query_dot with query "' . $this->previewText($query, 220) . '"' . (is_string($model) && trim($model) !== '' ? ' on model "' . trim($model) . '"' : '') . '?',
                ['tool' => 'kirby_query_dot', 'query' => $query, 'model' => $model, 'timeoutSeconds' => $timeoutSeconds, 'debug' => $debug],
            )
        ) {
            $confirmedArgs = $args;
            $confirmedArgs[] = '--confirm';

            $confirmed = $runner->runMarkedJson(RuntimeCommands::QUERY_DOT_FILE, $confirmedArgs, timeoutSeconds: $timeoutSeconds);

            if ($confirmed->installed !== true) {
                return $this->maybeStructuredResult($context, $confirmed->needsRuntimeInstallResponse());
            }

            if (!is_array($confirmed->payload)) {
                return $this->maybeStructuredResult($context, $confirmed->parseErrorResponse([
                    'cliMeta' => $confirmed->cliMeta(),
                    'message' => $debug === true ? null : RuntimeCommandResult::DEBUG_RETRY_MESSAGE,
                    'cli' => $debug === true ? $confirmed->cli() : null,
                ]));
            }

            $result = $confirmed;
            $payload = $confirmed->payload;
            $confirmedViaElicitation = true;
        }

        /** @var array<string, mixed> $response */
        $response = $payload;
        $response['cliMeta'] = $result->cliMeta();

        if ($confirmedViaElicitation === true) {
            $response['confirmedVia'] = 'elicitation';
        }

        if ($debug === true) {
            $response['cli'] = $result->cli();
        }

        return $this->maybeStructuredResult($context, $response);
    }

    /**
     * List blueprint ids available at runtime (extensions + filesystem) via `mcp:blueprints`.
     *
     * @return array<string, mixed>
     */
    #[McpToolIndex(
        whenToUse: 'Use to list blueprint ids that Kirby has loaded at runtime (including plugin-registered ones) and whether a filesystem blueprint overrides them.',
        keywords: [
            'blueprints' => 60,
            'loaded' => 100,
            'runtime' => 60,
            'extensions' => 40,
            'plugin' => 30,
            'override' => 40,
            'overrides' => 40,
        ],
    )]
    #[McpTool(
        name: 'kirby_blueprints_loaded',
        title: 'Loaded Blueprints',
        description: 'List blueprint ids that Kirby knows about at runtime (extensions + filesystem). Defaults to idsOnly=true to avoid truncation; supports filters and pagination. Requires kirby_runtime_install first.',
        annotations: new ToolAnnotations(
            title: 'Loaded Blueprints',
            readOnlyHint: true,
            openWorldHint: false,
        ),
    )]
    public function blueprintsLoaded(
        bool $idsOnly = true,
        ?string $type = null,
        ?string $activeSource = null,
        bool $overriddenOnly = false,
        int $limit = 0,
        int $cursor = 0,
        bool $withDisplayName = false,
        bool $debug = false,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $runner = new RuntimeCommandRunner(new KirbyRuntimeContext($this->context));

        $args = [RuntimeCommands::BLUEPRINTS];
        if ($idsOnly === true) {
            $args[] = '--ids-only';
        } elseif ($withDisplayName === true) {
            $args[] = '--with-display-name';
        }

        if (is_string($type) && trim($type) !== '') {
            $args[] = '--type=' . trim($type);
        }

        if (is_string($activeSource) && trim($activeSource) !== '') {
            $args[] = '--active-source=' . trim($activeSource);
        }

        if ($overriddenOnly === true) {
            $args[] = '--overridden-only';
        }

        if ($cursor > 0) {
            $args[] = '--cursor=' . $cursor;
        }

        if ($limit > 0) {
            $args[] = '--limit=' . $limit;
        }

        if ($debug === true) {
            $args[] = '--debug';
        }

        $result = $runner->runMarkedJson(RuntimeCommands::BLUEPRINTS_FILE, $args, timeoutSeconds: 60);

        if ($result->installed !== true) {
            return $this->maybeStructuredResult($context, $result->needsRuntimeInstallResponse());
        }

        if (!is_array($result->payload)) {
            return $this->maybeStructuredResult($context, $result->parseErrorResponse([
                'cliMeta' => $result->cliMeta(),
                'message' => $debug === true ? null : RuntimeCommandResult::DEBUG_RETRY_MESSAGE,
                'cli' => $debug === true ? $result->cli() : null,
            ]));
        }

        /** @var array<string, mixed> $response */
        $response = $result->payload;
        $response['cliMeta'] = $result->cliMeta();

        if ($debug === true) {
            $response['cli'] = $result->cli();
        }

        return $this->maybeStructuredResult($context, $response);
    }

    /** @param array<string, mixed> $payload */
    private static function contentAsObject(array $payload): array
    {
        if (($payload['content'] ?? null) === []) {
            $payload['content'] = new \stdClass();
        }

        if (($payload['fieldSchemas'] ?? null) === []) {
            $payload['fieldSchemas'] = new \stdClass();
        }

        return $payload;
    }

    /**
     * @return array<int, string>
     */
    private function expectedCommandFiles(string $sourceRoot): array
    {
        $sourceRoot = rtrim($sourceRoot, DIRECTORY_SEPARATOR);
        if ($sourceRoot === '' || !is_dir($sourceRoot) || !is_readable($sourceRoot)) {
            return [];
        }

        $expected = [];

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($sourceRoot, \RecursiveDirectoryIterator::SKIP_DOTS)
            );
        } catch (\Throwable) {
            return [];
        }

        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $absolutePath = $file->getPathname();
            $relativePath = ltrim(substr($absolutePath, strlen($sourceRoot)), DIRECTORY_SEPARATOR);
            $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);

            if ($relativePath !== '') {
                $expected[] = $relativePath;
            }
        }

        $expected = array_values(array_unique($expected));
        sort($expected);

        return $expected;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function shouldRunWithElicitedConfirm(?RequestContext $context, array &$payload, string $message, array $operation): bool
    {
        if (($payload['needsConfirm'] ?? false) !== true) {
            return false;
        }

        $key = $this->confirmationKey($operation);
        $input = $context?->getInputContext();
        $responses = $input?->all() ?? [];
        if (
            $responses !== []
            && array_diff_key($responses, [$key => true]) !== []
            && $input?->elicitResult($key) === null
        ) {
            $notice = 'The supplied confirmation response belongs to different arguments. No operation was executed. Start a new tool call for these arguments to receive a fresh confirmation, or use confirm=true when intentionally authorized.';
            $existingMessage = is_string($payload['message'] ?? null) ? trim($payload['message']) : '';
            $payload['message'] = $existingMessage === '' ? $notice : $existingMessage . ' ' . $notice;
            $payload['confirmationStatus'] = 'stale_input_ignored';
            $payload['retryWithoutInputResponses'] = true;

            return false;
        }

        return $this->requestElicitedConfirm($context, $message, $operation);
    }

    /** @param array<string, mixed> $operation */
    private function requestElicitedConfirm(?RequestContext $context, string $message, array $operation = []): bool
    {
        if ($context === null) {
            return false;
        }

        $client = $context->getClientGateway();
        if ($client->supportsElicitation() !== true) {
            return false;
        }

        try {
            $result = $client->elicit(
                trim($message),
                new ElicitationSchema(
                    properties: [
                        'confirm' => new TitledEnumSchemaDefinition(
                            title: 'Confirm execution',
                            oneOf: [
                                ['const' => 'execute', 'title' => 'Execute now'],
                                ['const' => 'preview', 'title' => 'Keep dry-run preview'],
                            ],
                            description: 'Choose whether to execute now or keep the dry-run response.',
                            default: 'preview',
                        ),
                    ],
                    required: ['confirm'],
                ),
                key: $this->confirmationKey($operation),
            );
        } catch (\Throwable $exception) {
            try {
                McpLog::error($context, [
                    'message' => 'Elicitation failed; keeping dry-run response.',
                    'exception' => $exception->getMessage(),
                ]);
            } catch (\Throwable) {
                // Ignore logging failures outside transport fibers.
            }

            return false;
        }

        if ($result->isAccepted() !== true) {
            return false;
        }

        $confirm = $result->content['confirm'] ?? null;

        return $confirm === 'execute' || $confirm === true;
    }

    /** @param array<string, mixed> $operation */
    private function confirmationKey(array $operation): string
    {
        return 'kirby-confirm-' . hash('sha256', json_encode(
            $operation,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /**
     * @param array<int, mixed> $values
     */
    private function previewList(array $values, int $maxItems = 8): string
    {
        $trimmed = [];
        foreach ($values as $value) {
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                continue;
            }

            $candidate = trim((string) $value);
            if ($candidate !== '') {
                $trimmed[] = $candidate;
            }
        }

        if ($trimmed === []) {
            return '(none)';
        }

        $shown = array_slice($trimmed, 0, max(1, $maxItems));
        $preview = implode(', ', $shown);

        if (count($trimmed) > count($shown)) {
            $preview .= ', ...';
        }

        return $preview;
    }

    private function previewText(string $value, int $maxChars = 180): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);
        if ($value === '') {
            return '(empty)';
        }

        if (mb_strlen($value) <= $maxChars) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $maxChars - 3)) . '...';
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string>   $uris
     */
    private function notifyUpdatedResourceUris(?RequestContext $context, array $payload, array $uris): void
    {
        if (($payload['ok'] ?? false) !== true || $uris === []) {
            return;
        }

        foreach ($uris as $uri) {
            try {
                $this->notificationBus?->publish(new ResourceUpdatedNotification($uri));
            } catch (\Throwable $exception) {
                error_log('Kirby MCP failed to publish resource update for ' . $uri . ': ' . $exception->getMessage());
            }
        }

        if ($context === null) {
            return;
        }

        $subscriptions = $context->getSession()->get('resource_subscriptions', []);
        if (!is_array($subscriptions) || $subscriptions === []) {
            return;
        }

        foreach ($uris as $uri) {
            if (!isset($subscriptions[$uri])) {
                continue;
            }

            try {
                $context->getClientGateway()->notify(new ResourceUpdatedNotification($uri));
            } catch (\Throwable $exception) {
                McpLog::error($context, [
                    'message' => 'Failed to emit notifications/resources/updated.',
                    'uri' => $uri,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param array<int, mixed> $values
     * @return array<int, string>
     */
    private function templateResourceUris(string $resourcePrefix, array $values): array
    {
        $uris = [];

        foreach ($values as $value) {
            if (!is_string($value)) {
                continue;
            }

            $candidate = trim($value);
            if ($candidate === '') {
                continue;
            }

            $uris[] = 'kirby://' . $resourcePrefix . '/' . rawurlencode($candidate);

            if (str_contains($candidate, '://')) {
                $parts = explode('://', $candidate, 2);
                $stripped = trim((string) ($parts[1] ?? ''));

                if ($stripped !== '') {
                    $uris[] = 'kirby://' . $resourcePrefix . '/' . rawurlencode($stripped);
                }
            }
        }

        return array_values(array_unique($uris));
    }

    private function isEvalEnabled(string $projectRoot): bool
    {
        $raw = getenv(self::ENV_ENABLE_EVAL);
        if (is_string($raw) && $raw !== '') {
            $normalized = strtolower(trim($raw));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
        }

        return KirbyMcpConfig::load($projectRoot)->evalEnabled();
    }

    private function isQueryEnabled(string $projectRoot): bool
    {
        $raw = getenv(self::ENV_ENABLE_QUERY);
        if (is_string($raw) && $raw !== '') {
            $normalized = strtolower(trim($raw));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
        }

        return KirbyMcpConfig::load($projectRoot)->queryEnabled();
    }
}
