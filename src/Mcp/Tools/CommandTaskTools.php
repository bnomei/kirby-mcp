<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Tools;

use Bnomei\KirbyMcp\Mcp\Attributes\McpToolIndex;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Bnomei\KirbyMcp\Mcp\Resources\CommandTaskResource;
use Bnomei\KirbyMcp\Mcp\Support\CommandTasks;
use Bnomei\KirbyMcp\Mcp\Tools\Concerns\StructuredToolResult;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\RequestContext;

final class CommandTaskTools
{
    use StructuredToolResult;

    private const TASK = [
        'type' => 'object',
        'required' => ['taskId', 'command', 'status', 'statusMessage', 'createdAt', 'lastUpdatedAt', 'ttlMs', 'pollIntervalMs'],
        'properties' => [
            'taskId' => ['type' => 'string'],
            'command' => ['type' => 'string'],
            'status' => ['type' => 'string', 'enum' => ['working', 'completed', 'failed', 'cancelled']],
            'statusMessage' => ['type' => 'string'],
            'createdAt' => ['type' => 'string'],
            'lastUpdatedAt' => ['type' => 'string'],
            'ttlMs' => ['type' => 'integer'],
            'pollIntervalMs' => ['type' => 'integer'],
            'cancelRequested' => ['type' => 'boolean'],
            'result' => [
                'type' => 'object',
                'required' => ['isError', 'exitCode', 'timedOut'],
                'properties' => [
                    'isError' => ['type' => 'boolean'],
                    'exitCode' => ['type' => 'integer'],
                    'timedOut' => ['type' => 'boolean'],
                ],
            ],
        ],
    ];

    /** @param list<string> $arguments */
    #[McpToolIndex(whenToUse: 'Open the inline command dashboard for the user or run a Kirby command in the background and show progress. Use kirby_run_cli_command for raw output.', keywords: ['tasks' => 100, 'command' => 90, 'dashboard' => 100, 'progress' => 100, 'background' => 100, 'poll' => 100, 'cancel' => 100])]
    #[McpTool(
        name: 'kirby_command_tasks',
        title: 'Kirby Command Tasks',
        description: 'Call with {} to show recent tasks and let the user run commands in an MCP Apps host. To start once and show live status, pass action=start, command (no kirby prefix) and separate arguments. Only allowlisted non-interactive commands, no make:*, mcp:* or uuid:duplicates --fix. Set allowWrite=true only with explicit approval. Poll action=get with taskId at pollIntervalMs or use cancel (cannot undo writes). Check task.result.isError even when completed. No terminal output. If a start response is lost, list before retrying.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, openWorldHint: true),
        outputSchema: [
            'type' => 'object',
            'required' => ['task', 'tasks', 'sampledAtMs'],
            'properties' => [
                'sampledAtMs' => ['type' => 'integer'],
                'revision' => ['type' => 'string'],
                'unchanged' => ['type' => 'boolean'],
                'task' => [...self::TASK, 'type' => ['object', 'null']],
                'tasks' => ['type' => 'array', 'items' => self::TASK],
            ],
        ],
        meta: ['ui' => ['resourceUri' => CommandTaskResource::URI]],
    )]
    public function tasks(
        #[Schema(enum: ['list', 'start', 'get', 'cancel'])] string $action = 'list',
        ?string $taskId = null,
        ?string $command = null,
        #[Schema(items: ['type' => 'string'])] array $arguments = [],
        bool $allowWrite = false,
        int $timeoutSeconds = 60,
        ?RequestContext $context = null,
    ): array|CallToolResult {
        $project = new ProjectContext();
        $host = $project->kirbyHost();
        $owner = hash('sha256', serialize([$context?->getAccessToken()?->getPrincipal(), $host]));
        $tasks = new CommandTasks($project->projectRoot(), $owner);
        try {
            if ($action === 'start') {
                $taskId = $tasks->start($command ?? '', $arguments, $allowWrite, $timeoutSeconds, $host);
            } elseif ($action === 'list') {
                $taskId = null;
            } elseif (!in_array($action, ['get', 'cancel'], true) || !$taskId) {
                throw new \InvalidArgumentException('Use list, start, get or cancel. Get and cancel require taskId.');
            }
            $snapshot = $tasks->snapshot($taskId, $action === 'cancel', $action === 'get');
            $meta = $context?->getRequest()->getMeta();
            if ($action !== 'get') {
                $snapshot['revision'] = hash('xxh128', json_encode($snapshot['tasks'], JSON_THROW_ON_ERROR));
            }
            if (($meta['kirby-mcp/app'] ?? false) === true) {
                if ($action === 'list' && ($meta['kirby-mcp/revision'] ?? null) === $snapshot['revision']) {
                    $snapshot['tasks'] = [];
                    $snapshot['unchanged'] = true;
                }
                return new CallToolResult([], structuredContent: $snapshot);
            }
            return $this->maybeStructuredResult($context, $snapshot);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw new ToolCallException($e->getMessage());
        }
    }
}
