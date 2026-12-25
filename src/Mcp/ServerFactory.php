<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp;

use Bnomei\KirbyMcp\Docs\ExtensionReferenceIndex;
use Bnomei\KirbyMcp\Docs\HookReferenceIndex;
use Bnomei\KirbyMcp\Docs\PanelReferenceIndex;
use Bnomei\KirbyMcp\Mcp\Handlers\BundledReadResourceHandler;
use Bnomei\KirbyMcp\Mcp\Handlers\CodexSafeListResourcesHandler;
use Bnomei\KirbyMcp\Mcp\Handlers\RequireInitForToolsHandler;
use Bnomei\KirbyMcp\Mcp\Resources\CliResources;
use Bnomei\KirbyMcp\Mcp\Resources\ExtensionReferenceResources;
use Bnomei\KirbyMcp\Mcp\Resources\GlossaryResources;
use Bnomei\KirbyMcp\Mcp\Resources\HookReferenceResources;
use Bnomei\KirbyMcp\Mcp\Resources\KbResources;
use Bnomei\KirbyMcp\Mcp\Resources\MetaResources;
use Bnomei\KirbyMcp\Mcp\Resources\PanelReferenceResources;
use Bnomei\KirbyMcp\Mcp\Resources\UpdateSchemaResources;
use Bnomei\KirbyMcp\Mcp\Subscription\FileNotificationBus;
use Bnomei\KirbyMcp\Mcp\Support\KbDocuments;
use Bnomei\KirbyMcp\Mcp\Tools\MetaTools;
use Bnomei\KirbyMcp\Mcp\Tools\RuntimeTools;
use Bnomei\KirbyMcp\Mcp\Tools\SessionTools;
use Bnomei\KirbyMcp\Project\KirbyMcpConfig;
use Composer\InstalledVersions;
use Mcp\Server\Capability\Discovery\Discoverer;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\Container;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Schema\Annotations;
use Mcp\Schema\Enum\CacheScope;
use Mcp\Schema\Enum\Role;
use Mcp\Schema\Extension\Apps\McpApps;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Server;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\Handler\Request\ReadResourceHandler;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Wire\CachePolicy;
use Mcp\Server\Subscription\InMemoryNotificationBus;
use Mcp\Server\Subscription\NotificationBusInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

final class ServerFactory
{
    public const HTTP_SESSION_TTL_SECONDS = 3600;
    public const SESSION_GC_PROBABILITY = 1;
    public const SESSION_GC_DIVISOR = 20;

    public function create(
        ?SessionStoreInterface $sessionStore = null,
        string $profile = ServerProfile::PROJECT,
        ?NotificationBusInterface $notificationBus = null,
        float $subscriptionLifetime = 30.0,
        bool $requireInit = true,
        ?string $oauthUserId = null,
        ?Permissions $permissions = null,
        ?string $uploadUrl = null,
    ): Server {
        $profile = ServerProfile::normalize($profile);
        $container = new Container();
        $registry = new Registry();
        $referenceHandler = new ReferenceHandler($container);
        $callToolHandler = new CallToolHandler($registry, $referenceHandler);
        $readResourceHandler = new BundledReadResourceHandler(new ReadResourceHandler($registry, $referenceHandler));
        if (!ServerProfile::isGlobalReference($profile)) {
            $activity = new Activity((new ProjectContext())->projectRoot());
            $callToolHandler = new Handlers\ActivityHandler($callToolHandler, $activity);
            $readResourceHandler = new Handlers\ActivityHandler($readResourceHandler, $activity);
        }

        $container->set(MetaResources::class, new MetaResources($profile, $permissions));
        $container->set(Resources\CommandTaskResource::class, new Resources\CommandTaskResource($permissions));
        $container->set(MetaTools::class, new MetaTools($profile, $permissions));
        $container->set(SessionTools::class, new SessionTools(profile: $profile));
        if (ServerProfile::isGlobalReference($profile)) {
            $this->registerProjectlessReferenceResources($container);
        }

        $notificationBus ??= new InMemoryNotificationBus();
        $nativeContext = new ProjectContext(oauthUserId: $oauthUserId, uploadUrl: $uploadUrl);
        $container->set(Tools\NativeContentTools::class, new Tools\NativeContentTools($nativeContext, $notificationBus));
        $container->set(Tools\ContentSearchTools::class, new Tools\ContentSearchTools($nativeContext));
        $container->set(Resources\NativeContentResources::class, new Resources\NativeContentResources($nativeContext));
        $container->set(Resources\SiteResources::class, new Resources\SiteResources($nativeContext));
        $canRender = $permissions === null || $permissions->tool('kirby_render_page');
        $container->set(Resources\PageResources::class, new Resources\PageResources($nativeContext, $canRender));
        $container->set(RuntimeTools::class, new RuntimeTools(
            context: $nativeContext,
            notificationBus: $notificationBus,
            canRender: $canRender,
        ));

        $builder = Server::builder()
            ->setContainer($container)
            ->setRegistry($registry)
            ->setNotificationBus($notificationBus)
            ->setSubscriptionLifetime($subscriptionLifetime)
            ->setServerInfo(
                ServerProfile::isGlobalReference($profile) ? 'Kirby MCP Reference' : 'Kirby MCP',
                $this->resolveVersion(),
            )
            ->setInstructions($this->instructions($profile, $requireInit) . ($oauthUserId !== null
                ? ' Remote capabilities use Kirby role permissions. Content updates (page/file/site/user) also use the authenticated Kirby user and native mutation checks. Allowed reads and previews are not isolated per target; enabled eval and generic CLI execution are not a permission sandbox.'
                : ''));

        if ($sessionStore !== null) {
            $builder->setSession(
                sessionStore: $sessionStore,
                gcProbability: self::SESSION_GC_PROBABILITY,
                gcDivisor: self::SESSION_GC_DIVISOR,
            );
        }

        if (ServerProfile::isGlobalReference($profile)) {
            $builder->setCachePolicy(
                CachePolicy::none()
                    ->withMethod('server/discover', BundledReadResourceHandler::TTL_MS, CacheScope::Public)
                    ->withMethod('tools/list', BundledReadResourceHandler::TTL_MS, CacheScope::Public)
                    ->withMethod('prompts/list', BundledReadResourceHandler::TTL_MS, CacheScope::Public)
                    ->withMethod('resources/list', BundledReadResourceHandler::TTL_MS, CacheScope::Public)
                    ->withMethod('resources/templates/list', BundledReadResourceHandler::TTL_MS, CacheScope::Public),
            );
            $builder->addLoader(new ProfileDiscoveryLoader(
                basePath: dirname(__DIR__, 2),
                scanDirs: ['src/Mcp/Tools', 'src/Mcp/Resources'],
                excludeDirs: [],
                discoverer: new Discoverer(),
                toolNames: ServerProfile::tools($profile),
                resourceUris: ServerProfile::resources($profile),
                resourceTemplateUris: ServerProfile::resourceTemplates($profile),
            ));
        } else {
            if ($canRender || $permissions?->tool('kirby_preview_file') || $permissions?->tool('kirby_command_tasks')) {
                $builder->enableExtension(new McpApps());
            }
            $builder->setDiscovery(dirname(__DIR__, 2), ['src/Mcp/Tools', 'src/Mcp/Resources']);
        }

        $builder
            ->addRequestHandler($readResourceHandler)
            ->addRequestHandler(new CodexSafeListResourcesHandler($registry));

        $builder->addRequestHandler(
            $requireInit ? new RequireInitForToolsHandler($callToolHandler) : $callToolHandler,
        );

        $server = $builder
            ->setCapabilities(new ServerCapabilities(
                tools: true,
                resources: true,
                resourcesSubscribe: true,
                prompts: false,
                logging: false,
                completions: true,
            ))
            ->build();

        if (!ServerProfile::isGlobalReference($profile)) {
            foreach (CustomTools::configured() as $customTool) {
                $customTool->register($registry);
            }
        }

        // Sizing is optional metadata and can execute runtime-backed resources.
        // Remote discovery must not invoke resources before permission filtering.
        if ($permissions === null) {
            $this->registerSizedMarkdownResources($registry, $profile);
        }
        $permissions?->filterRegistry($registry);

        if ($notificationBus instanceof FileNotificationBus) {
            $notificationBus->activate();
        }

        return $server;
    }

    private function instructions(string $profile, bool $requireInit): string
    {
        if ($requireInit === false) {
            if (ServerProfile::isGlobalReference($profile)) {
                return 'kirby_init is recommended for guidance but is not required for HTTP tool calls. This is the global Kirby reference MCP: it is not connected to a project.';
            }

            return 'kirby_init is recommended for audit and guidance but is not required for HTTP tool calls. Use kirby_tool_suggest if unsure which tool/resource to use.';
        }

        if (ServerProfile::isGlobalReference($profile)) {
            return 'For handshake sessions, call kirby_init once before other tools. Stateless modern calls may use kirby_init optionally for guidance. This is the global Kirby reference MCP: it is not connected to a project.';
        }

        return 'For handshake sessions, call kirby_init once before other tools. Stateless modern calls may call kirby_init for audit and guidance but do not require it. Use kirby_tool_suggest if unsure which tool/resource to use.';
    }

    private function registerProjectlessReferenceResources(Container $container): void
    {
        $docsTtlSeconds = KirbyMcpConfig::DEFAULT_DOCS_TTL_SECONDS;

        $container->set(ExtensionReferenceResources::class, new ExtensionReferenceResources(
            configuredDocsTtlSeconds: $docsTtlSeconds,
        ));
        $container->set(HookReferenceResources::class, new HookReferenceResources(
            configuredDocsTtlSeconds: $docsTtlSeconds,
        ));
        $container->set(PanelReferenceResources::class, new PanelReferenceResources(
            configuredDocsTtlSeconds: $docsTtlSeconds,
        ));
    }

    private function registerSizedMarkdownResources(Registry $registry, string $profile): void
    {
        $defaultAnnotations = new Annotations(
            audience: [Role::Assistant],
            priority: 0.4,
        );
        $importantAnnotations = new Annotations(
            audience: [Role::Assistant],
            priority: 0.5,
        );

        try {
            $contents = (new ExtensionReferenceResources())->extensionsList();
            $registry->registerResource(
                new ResourceDefinition(
                    uri: 'kirby://extensions',
                    name: 'extensions',
                    title: 'Kirby Extensions',
                    description: 'List Kirby plugin extensions (links to kirby://extension/{name}).',
                    mimeType: 'text/markdown',
                    annotations: $defaultAnnotations,
                    size: strlen($contents),
                    meta: $this->resourceMetaFromMtime($this->resolveClassMtime(ExtensionReferenceIndex::class)),
                ),
                [ExtensionReferenceResources::class, 'extensionsList'],
            );
        } catch (Throwable) {
            // Keep resource available via attribute discovery if sizing fails.
        }

        try {
            $contents = (new HookReferenceResources())->hooksList();
            $registry->registerResource(
                new ResourceDefinition(
                    uri: 'kirby://hooks',
                    name: 'hooks',
                    title: 'Kirby Hooks',
                    description: 'List Kirby plugin hook names (links to kirby://hook/{name}).',
                    mimeType: 'text/markdown',
                    annotations: $defaultAnnotations,
                    size: strlen($contents),
                    meta: $this->resourceMetaFromMtime($this->resolveClassMtime(HookReferenceIndex::class)),
                ),
                [HookReferenceResources::class, 'hooksList'],
            );
        } catch (Throwable) {
            // Keep resource available via attribute discovery if sizing fails.
        }

        try {
            $panel = new PanelReferenceResources();

            $fields = $panel->fieldsList();
            $registry->registerResource(
                new ResourceDefinition(
                    uri: 'kirby://fields',
                    name: 'panel_fields',
                    title: 'Panel Field Types',
                    description: 'List Kirby Panel field types (links to kirby://field/{type}).',
                    mimeType: 'text/markdown',
                    annotations: $defaultAnnotations,
                    size: strlen($fields),
                    meta: $this->resourceMetaFromMtime($this->resolveClassMtime(PanelReferenceIndex::class)),
                ),
                [PanelReferenceResources::class, 'fieldsList'],
            );

            $sections = $panel->sectionsList();
            $registry->registerResource(
                new ResourceDefinition(
                    uri: 'kirby://sections',
                    name: 'panel_sections',
                    title: 'Panel Section Types',
                    description: 'List Kirby Panel section types (links to kirby://section/{type}).',
                    mimeType: 'text/markdown',
                    annotations: $defaultAnnotations,
                    size: strlen($sections),
                    meta: $this->resourceMetaFromMtime($this->resolveClassMtime(PanelReferenceIndex::class)),
                ),
                [PanelReferenceResources::class, 'sectionsList'],
            );
        } catch (Throwable) {
            // Keep resources available via attribute discovery if sizing fails.
        }

        try {
            $contents = (new GlossaryResources())->glossaryList();
            $registry->registerResource(
                new ResourceDefinition(
                    uri: 'kirby://glossary',
                    name: 'glossary',
                    title: 'Kirby Glossary',
                    description: 'List bundled Kirby glossary terms (links to kirby://glossary/{term}).',
                    mimeType: 'text/markdown',
                    annotations: $defaultAnnotations,
                    size: strlen($contents),
                    meta: $this->resourceMetaFromMtime($this->resolveKbPrefixMtime('kb/glossary/')),
                ),
                [GlossaryResources::class, 'glossaryList'],
            );
        } catch (Throwable) {
            // Keep resource available via attribute discovery if sizing fails.
        }

        try {
            $contents = (new KbResources())->kbList();
            $registry->registerResource(
                new ResourceDefinition(
                    uri: 'kirby://kb',
                    name: 'kb',
                    title: 'Kirby Knowledge Base',
                    description: 'List bundled KB documents (links to kirby://kb/{path}).',
                    mimeType: 'text/markdown',
                    annotations: $defaultAnnotations,
                    size: strlen($contents),
                    meta: $this->resourceMetaFromMtime($this->resolveKbPrefixMtime('kb/')),
                ),
                [KbResources::class, 'kbList'],
            );
        } catch (Throwable) {
            // Keep resource available via attribute discovery if sizing fails.
        }

        try {
            $contents = (new UpdateSchemaResources())->contentFieldsList();
            $registry->registerResource(
                new ResourceDefinition(
                    uri: 'kirby://fields/update-schema',
                    name: 'update_schema_fields',
                    title: 'Content Field Update Schemas',
                    description: 'List bundled content field update schemas (links to kirby://field/{type}/update-schema).',
                    mimeType: 'text/markdown',
                    annotations: $importantAnnotations,
                    size: strlen($contents),
                    meta: $this->resourceMetaFromMtime($this->resolveKbPrefixMtime('kb/update-schema/')),
                ),
                [UpdateSchemaResources::class, 'contentFieldsList'],
            );
        } catch (Throwable) {
            // Keep resource available via attribute discovery if sizing fails.
        }

        if (!ServerProfile::isGlobalReference($profile)) {
            $context = new ProjectContext();
            try {
                $projectRoot = $context->projectRoot();
                $lastModified = $this->resolveProjectMtime($projectRoot);
                $size = null;

                try {
                    $payload = (new CliResources($context))->commands();
                    if (($payload['ok'] ?? false) === true) {
                        $size = $this->resolveJsonSize($payload);
                    }
                } catch (Throwable) {
                    // Ignore size calculation failures; still register metadata.
                }

                $registry->registerResource(
                    new ResourceDefinition(
                        uri: 'kirby://commands',
                        name: 'commands',
                        title: 'Kirby CLI Commands',
                        description: 'Kirby CLI command list for this project (parsed from `kirby help`).',
                        mimeType: 'application/json',
                        annotations: $importantAnnotations,
                        size: $size,
                        meta: $this->resourceMetaFromMtime($lastModified),
                    ),
                    [CliResources::class, 'commands'],
                );
            } catch (Throwable) {
                // Keep resource available via attribute discovery if registration fails.
            }
        }
    }

    /**
     * @param array<int, string> $paths
     */
    private function resolveMaxMtime(array $paths): ?int
    {
        $latest = null;

        foreach ($paths as $path) {
            if ($path === '' || !is_file($path)) {
                continue;
            }

            $mtime = @filemtime($path);
            if (is_int($mtime)) {
                $latest = $latest === null ? $mtime : max($latest, $mtime);
            }
        }

        return $latest;
    }

    /**
     * @param class-string $className
     */
    private function resolveClassMtime(string $className): ?int
    {
        try {
            $reflection = new \ReflectionClass($className);
            $path = $reflection->getFileName();
            if (is_string($path) && $path !== '') {
                $mtime = @filemtime($path);
                if (is_int($mtime)) {
                    return $mtime;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function resolveKbPrefixMtime(string $prefix): ?int
    {
        $kbRoot = KbDocuments::kbRoot();
        if (!is_dir($kbRoot)) {
            return null;
        }

        $projectRoot = KbDocuments::projectRoot();
        $prefix = ltrim($prefix, '/');

        $latest = null;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($kbRoot, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'md') {
                continue;
            }

            $name = strtolower($file->getFilename());
            if ($name === 'plan.md' || $name === 'agents.md') {
                continue;
            }

            $path = $file->getPathname();
            $relative = ltrim(substr($path, strlen($projectRoot)), \DIRECTORY_SEPARATOR);
            $relative = str_replace(\DIRECTORY_SEPARATOR, '/', $relative);

            if (!str_starts_with($relative, $prefix)) {
                continue;
            }

            $mtime = $file->getMTime();
            $latest = $latest === null ? $mtime : max($latest, $mtime);
        }

        return $latest;
    }

    private function resolveProjectMtime(string $projectRoot): ?int
    {
        $projectRoot = rtrim($projectRoot, \DIRECTORY_SEPARATOR);

        return $this->resolveMaxMtime([
            $projectRoot . \DIRECTORY_SEPARATOR . 'composer.json',
            $projectRoot . \DIRECTORY_SEPARATOR . 'composer.lock',
            $projectRoot . \DIRECTORY_SEPARATOR . 'vendor' . \DIRECTORY_SEPARATOR . 'bin' . \DIRECTORY_SEPARATOR . 'kirby',
        ]);
    }

    /**
     * @param array<string, mixed>|array<int, mixed> $payload
     */
    private function resolveJsonSize(array $payload): ?int
    {
        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        } catch (Throwable) {
            return null;
        }

        return is_string($encoded) ? strlen($encoded) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resourceMetaFromMtime(?int $mtime): ?array
    {
        if (!is_int($mtime)) {
            return null;
        }

        $formatted = gmdate(DATE_ATOM, $mtime);
        if (!is_string($formatted) || $formatted === '') {
            return null;
        }

        return ['lastModified' => $formatted];
    }

    private function resolveVersion(): string
    {
        $composerJson = dirname(__DIR__, 2) . \DIRECTORY_SEPARATOR . 'composer.json';
        $composerVersion = null;

        if (is_file($composerJson)) {
            $contents = file_get_contents($composerJson);
            if (is_string($contents) && trim($contents) !== '') {
                try {
                    $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $version = $decoded['version'] ?? null;
                        if (is_string($version) && trim($version) !== '') {
                            $composerVersion = trim($version);
                        }
                    }
                } catch (Throwable) {
                    // Ignore invalid JSON and fall back to other sources.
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
                            if (is_string($reference) && $reference !== '') {
                                return $composerVersion . '+' . substr($reference, 0, 7);
                            }

                            return $composerVersion;
                        }

                        if (is_string($reference) && $reference !== '') {
                            return $pretty . '+' . substr($reference, 0, 7);
                        }

                        return $pretty;
                    }
                }
            } catch (Throwable) {
                // Fall through to file-based/versionless fallback.
            }
        }

        if (is_string($composerVersion) && $composerVersion !== '') {
            return $composerVersion;
        }

        return '0.0.0';
    }
}
