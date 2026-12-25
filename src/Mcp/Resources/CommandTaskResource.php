<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Resources;

use Bnomei\KirbyMcp\Mcp\Attributes\McpToolIndex;
use Bnomei\KirbyMcp\Mcp\Http\HttpAuthScopes;
use Bnomei\KirbyMcp\Mcp\Permissions;
use Bnomei\KirbyMcp\Mcp\Policies\KirbyCliAllowlistPolicy;
use Bnomei\KirbyMcp\Mcp\Support\CommandTasks;
use Bnomei\KirbyMcp\Project\KirbyMcpConfig;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Extension\Apps\McpApps;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\RequestContext;

final class CommandTaskResource
{
    public const URI = 'ui://kirby/command-tasks';

    public function __construct(private readonly ?Permissions $permissions = null)
    {
    }

    #[McpResource(uri: self::URI, name: 'command_tasks', title: 'Kirby Command Tasks', description: 'Track and cancel your Kirby commands.', mimeType: McpApps::MIME_TYPE)]
    #[McpToolIndex(whenToUse: 'MCP Apps hosts display this view for kirby_command_tasks.', keywords: ['tasks' => 80])]
    public function view(RequestContext $context): TextResourceContents
    {
        $html = file_get_contents(__DIR__ . '/command-tasks.min.html');
        if ($html === false) {
            throw new \RuntimeException('Cannot load the command task view.');
        }
        $scopes = $context->getAccessToken()?->getScopes() ?? HttpAuthScopes::all();
        $names = [];
        if ($this->permissions?->resource('kirby://commands') !== false && in_array(HttpAuthScopes::READ, $scopes, true)) {
            try {
                $help = (new CliResources())->commands();
                $policy = new KirbyCliAllowlistPolicy(KirbyMcpConfig::load($help['projectRoot']));
                $write = in_array(HttpAuthScopes::WRITE, $scopes, true);
                foreach ($help['ok'] ? $help['commands'] : [] as $name) {
                    if (CommandTasks::supports($name) && $policy->evaluate($name, $write)->allowed) {
                        $names[] = $name;
                    }
                }
            } catch (\RuntimeException) {
                // A missing CLI should not prevent reviewing existing tasks.
            }
        }
        $html = str_replace('__COMMANDS__', json_encode($names, JSON_THROW_ON_ERROR | JSON_HEX_TAG), $html);
        return new TextResourceContents(self::URI, McpApps::MIME_TYPE, $html);
    }
}
