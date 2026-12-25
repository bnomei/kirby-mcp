<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Resources;

use Bnomei\KirbyMcp\Mcp\Attributes\McpToolIndex;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Bnomei\KirbyMcp\Mcp\Support\KirbyRuntimeContext;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommands;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommandRunner;
use Bnomei\KirbyMcp\Project\KirbyMcpConfig;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Extension\Apps\McpApps;
use Mcp\Schema\Extension\Apps\UiResourceContentMeta;
use Mcp\Schema\Extension\Apps\UiResourceCsp;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;

final class PageResources
{
    public const PREVIEW_URI = 'ui://kirby/page-preview';
    public const FILE_PREVIEW_URI = 'ui://kirby/file-preview';

    private readonly KirbyRuntimeContext $runtime;
    private readonly RuntimeCommandRunner $runner;

    public function __construct(
        private readonly ProjectContext $context = new ProjectContext(),
        private readonly bool $canRender = true,
    ) {
        $this->runtime = new KirbyRuntimeContext($this->context);
        $this->runner = new RuntimeCommandRunner($this->runtime);
    }

    #[McpResource(
        uri: self::PREVIEW_URI,
        name: 'page_preview',
        title: 'Kirby Page Preview',
        description: 'Static HTML preview sized to the host frame. Call kirby_render_page to select the page, language and #anchor. Keep this UI URI fixed.',
        mimeType: McpApps::MIME_TYPE,
    )]
    #[McpToolIndex(
        whenToUse: 'MCP Apps hosts load this viewer automatically. Select the page with kirby_render_page, not by changing the UI URI.',
        keywords: ['viewer' => 100, 'inline' => 80, 'app' => 60],
    )]
    public function pagePreview(): TextResourceContents
    {
        return $this->preview(self::PREVIEW_URI);
    }

    #[McpResource(uri: self::FILE_PREVIEW_URI, name: 'file_preview', title: 'Kirby File Preview', description: 'Show one attachment with kirby_preview_file.', mimeType: McpApps::MIME_TYPE)]
    #[McpToolIndex(whenToUse: 'MCP Apps hosts load this viewer for kirby_preview_file.', keywords: ['file' => 100, 'viewer' => 90])]
    public function filePreview(): TextResourceContents
    {
        return $this->preview(self::FILE_PREVIEW_URI);
    }

    private function preview(string $uri): TextResourceContents
    {
        $html = file_get_contents(__DIR__ . '/' . basename($uri) . '.min.html');
        if ($html === false) {
            throw new \RuntimeException('Cannot load the Kirby preview.');
        }
        $origins = $this->previewOrigins();

        return new TextResourceContents(
            $uri,
            McpApps::MIME_TYPE,
            str_replace('__ASSET_ORIGINS__', json_encode($origins, JSON_THROW_ON_ERROR | JSON_HEX_TAG), $html),
            meta: ['ui' => new UiResourceContentMeta(
                csp: $origins === [] ? null : new UiResourceCsp(resourceDomains: $origins, baseUriDomains: $origins),
                prefersBorder: true,
            )],
        );
    }

    /** @return list<string> */
    private function previewOrigins(): array
    {
        $root = $this->context->projectRoot();
        $origins = KirbyMcpConfig::load($root)->previewAssetOrigins();
        $active = $this->runner->runMarkedJson(RuntimeCommands::CONFIG_GET_FILE, [RuntimeCommands::CONFIG_GET, 'url']);
        $value = $active->payload['value'] ?? null;
        $urls = is_string($value) && str_starts_with($value, '[') ? json_decode($value, true) : [$value];
        $urls = is_array($urls) ? $urls : [];

        // Inactive environments may run arbitrary setup. Read only literal, top-level URL options.
        $config = $this->runtime->root('config', $root . '/site/config');
        $languages = $this->runtime->root('languages', $root . '/site/languages');
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $host = $this->runtime->host();
        $hosts = $host === null ? [] : ['https://' . $host];
        $files = [
            $config . '/config.php',
            $config . '/env.php',
            ...(glob($config . '/config.*.php') ?: []),
            ...(glob($languages . '/*.php') ?: []),
        ];
        foreach ($files as $file) {
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }
            if (dirname($file) === $config && preg_match('/^config\.(localhost|[a-z0-9.-]+\.[a-z0-9-]+)\.php$/iD', basename($file), $match)) {
                $hosts[] = 'https://' . $match[1];
            }
            try {
                $statements = $parser->parse((string)file_get_contents($file));
            } catch (\PhpParser\Error) {
                continue;
            }
            foreach ($statements ?? [] as $statement) {
                if (!$statement instanceof Return_ || !$statement->expr instanceof Array_) {
                    continue;
                }
                foreach ($statement->expr->items as $option) {
                    if (!$option?->key instanceof String_ || $option->key->value !== 'url') {
                        continue;
                    }
                    foreach ($option->value instanceof Array_ ? $option->value->items : [$option] as $item) {
                        if ($item?->value instanceof String_) {
                            $urls[] = $item->value->value;
                        }
                    }
                }
            }
        }
        foreach ([...$urls, ...$hosts] as $url) {
            if (is_string($url) && preg_match('~^(https?://[^/?#]+)(?:[/?#]|$)~iD', $url, $match)
                && KirbyMcpConfig::isPreviewOrigin($match[1])) {
                $origins[] = $match[1];
            }
        }
        return array_values(array_unique($origins));
    }

    /**
     * @return array<string, mixed>
     */
    #[McpResourceTemplate(
        uriTemplate: 'kirby://page/content/{encodedIdOrUuid}',
        name: 'page_content',
        title: 'Page Content',
        description: 'Read a page’s content by id or uuid. The id must be URL-encoded (e.g. home or blog%2Fpost). UUIDs can be passed as the raw UUID (preferred) or as a URL-encoded Kirby UUID like page%3A%2F%2F<uuid>.',
        mimeType: 'application/json',
    )]
    #[McpToolIndex(
        whenToUse: 'Use to read page content by id or uuid via the resource template kirby://page/content/{encodedIdOrUuid}.',
        keywords: [
            'page' => 80,
            'content' => 100,
            'read' => 60,
            'uuid' => 40,
            'fields' => 30,
            'runtime' => 20,
        ],
    )]
    public function pageContent(string $encodedIdOrUuid): array
    {
        $id = trim(rawurldecode($encodedIdOrUuid));
        if ($id === '') {
            return [
                'ok' => false,
                'message' => 'Page id/uuid must not be empty.',
            ];
        }

        $result = $this->runner->runMarkedJson(
            expectedCommandRelativePath: RuntimeCommands::PAGE_CONTENT_FILE,
            args: [RuntimeCommands::PAGE_CONTENT, $id],
            timeoutSeconds: 60,
        );

        if ($result->installed === false) {
            return $result->needsRuntimeInstallResponse();
        }

        if (!is_array($result->payload)) {
            return $result->parseErrorResponse([
                'cli' => $result->cli(),
            ]);
        }

        return self::withSavedPagePreview(array_merge($result->payload, [
            'cli' => $result->cli(),
        ]), $this->canRender);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function withSavedPagePreview(array $payload, bool $canRender): array
    {
        // Kirby accepts language aliases on content operations, but rendering requires a configured code.
        $language = $payload['previewLanguage'] ?? null;
        unset($payload['previewLanguage']);
        $id = $payload['page']['id'] ?? null;
        if (!$canRender || ($payload['ok'] ?? false) !== true || !is_string($id) || $id === '') {
            return $payload;
        }

        $arguments = ['id' => $id, 'noCache' => true];
        if ($language !== null) {
            $arguments['language'] = $language;
        }
        $payload['savedPagePreview'] = ['name' => 'kirby_render_page', 'arguments' => $arguments];

        return $payload;
    }
}
