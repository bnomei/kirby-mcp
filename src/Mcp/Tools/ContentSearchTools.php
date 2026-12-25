<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Tools;

use Bnomei\KirbyMcp\Mcp\Attributes\McpToolIndex;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\RequestContext;

final class ContentSearchTools
{
    use Concerns\StructuredToolResult;

    public const PARENT = [...NativeContentTools::PARENT, 'type' => ['object', 'null'], 'oneOf' => [...NativeContentTools::PARENT['oneOf'], ['type' => 'null']]];

    private const SURVEY = ' hasUnsavedChanges checks the selected language, or any language if omitted; true returns pendingChanges with languages, changed field names, timestamps, locks and Panel links. hasTranslation tests native saved translation presence on multilingual sites, not field completeness; the model itself can count in the default language. Filters combine; reuse them with nextCursor.';

    public function __construct(private readonly ProjectContext $context = new ProjectContext())
    {
    }

    #[McpTool(name: 'kirby_find_pages', title: 'Find Pages', description: 'Search permitted pages, including drafts. Omit parent for the whole site; explicit parent searches direct children unless recursive. Draft status is independent of unsaved edits.' . self::SURVEY, outputSchema: NativeContentTools::OUTPUT)]
    #[McpToolIndex(whenToUse: 'Find pages by text, template, status, stored translation or unsaved changes. For a visual review, pass one selected item’s id to kirby_render_page. Use Panel links for pending edits.', keywords: ['find' => 100, 'pages' => 100, 'search' => 100])]
    #[Schema(properties: ['parent' => self::PARENT, 'status' => ['type' => 'string', 'enum' => ['all', 'draft', 'listed', 'unlisted', 'published']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]])]
    public function pages(?array $parent = null, bool $recursive = false, ?string $template = null, string $status = 'all', ?string $language = null, ?string $query = null, int $limit = 20, ?string $cursor = null, ?RequestContext $requestContext = null, ?bool $hasTranslation = null, ?bool $hasUnsavedChanges = null): array|CallToolResult
    {
        return $this->maybeStructuredResult($requestContext, (new NativeContentTools($this->context))->run(['operation' => 'find_pages'] + array_filter(compact('parent', 'recursive', 'template', 'status', 'language', 'query', 'limit', 'cursor', 'hasTranslation', 'hasUnsavedChanges'), static fn ($v) => $v !== null), $requestContext));
    }

    #[McpTool(name: 'kirby_find_files', title: 'Find Files', description: 'Search permitted site/page files. Omit parent for the whole site; explicit parent searches own files, plus descendants when recursive. missingField tests for empty blueprint metadata (pending version if present, otherwise saved) in the selected or default language.' . self::SURVEY, outputSchema: NativeContentTools::OUTPUT)]
    #[McpToolIndex(whenToUse: 'Find files by text, template, type, missing metadata, stored translation or unsaved changes.', keywords: ['find' => 100, 'files' => 100, 'search' => 100])]
    #[Schema(properties: ['parent' => self::PARENT, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]])]
    public function files(?array $parent = null, bool $recursive = false, ?string $template = null, ?string $type = null, ?string $missingField = null, ?string $language = null, ?string $query = null, int $limit = 20, ?string $cursor = null, ?RequestContext $requestContext = null, ?bool $hasTranslation = null, ?bool $hasUnsavedChanges = null): array|CallToolResult
    {
        return $this->maybeStructuredResult($requestContext, (new NativeContentTools($this->context))->run(['operation' => 'find_files'] + array_filter(compact('parent', 'recursive', 'template', 'type', 'missingField', 'language', 'query', 'limit', 'cursor', 'hasTranslation', 'hasUnsavedChanges'), static fn ($v) => $v !== null), $requestContext));
    }
}
