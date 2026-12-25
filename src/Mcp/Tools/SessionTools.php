<?php

declare(strict_types=1);

namespace Bnomei\KirbyMcp\Mcp\Tools;

use Bnomei\KirbyMcp\Cli\KirbyCliRunner;
use Bnomei\KirbyMcp\Cli\McpMarkedJsonExtractor;
use Bnomei\KirbyMcp\Mcp\Attributes\McpToolIndex;
use Bnomei\KirbyMcp\Mcp\McpLog;
use Bnomei\KirbyMcp\Mcp\ProjectContext;
use Bnomei\KirbyMcp\Mcp\ServerProfile;
use Bnomei\KirbyMcp\Mcp\SessionState;
use Bnomei\KirbyMcp\Mcp\Support\KirbyRuntimeContext;
use Bnomei\KirbyMcp\Mcp\Support\RuntimeCommands;
use Bnomei\KirbyMcp\Project\ComposerInspector;
use Bnomei\KirbyMcp\Project\EnvironmentDetector;
use Bnomei\KirbyMcp\Project\RuntimeCompatibility;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\RequestContext;

final class SessionTools
{
    public static function initRequiredMessage(?string $requestedTool = null): string
    {
        $requestedTool = is_string($requestedTool) ? trim($requestedTool) : null;

        $retry = is_string($requestedTool) && $requestedTool !== ''
            ? ' Then retry `' . $requestedTool . '`.'
            : '';

        return 'Call `kirby_init` once per session before using other Kirby MCP tools.' . $retry;
    }

    public function __construct(
        private readonly ProjectContext $context = new ProjectContext(),
        private readonly string $profile = ServerProfile::PROJECT,
    ) {
    }

    /**
     * @return string
     */
    #[McpToolIndex(
        whenToUse: 'Required once at the start of a handshake session; optional in stateless modern calls for Kirby-specific guidance and a quick project audit.',
        keywords: [
            'init' => 100,
            'initialize' => 80,
            'session' => 60,
            'setup' => 60,
            'start' => 40,
            'instructions' => 40,
            'guidelines' => 40,
            'workflow' => 20,
            'mcp' => 20,
        ],
    )]
    #[McpTool(
        name: 'kirby_init',
        title: 'Kirby Init',
        description: 'Return Kirby MCP guidance + project-specific audit. Required before other tools in handshake sessions; optional for stateless modern calls.',
        annotations: new ToolAnnotations(
            title: 'Kirby Init',
            readOnlyHint: true,
            openWorldHint: true,
        ),
    )]
    public function init(?RequestContext $context = null): string
    {
        $session = $context?->getSession();

        try {
            if (ServerProfile::isGlobalReference($this->profile)) {
                SessionState::markInitCalled($session);

                return $this->globalReferenceInit();
            }

            $projectRoot = $this->context->projectRoot();

            $composerAudit = (new ComposerInspector())->inspect($projectRoot);
            if (!isset($composerAudit->composerJson['require']['getkirby/cms'])) {
                throw new ToolCallException('This MCP server supports composer-based Kirby installs only (missing getkirby/cms).');
            }

            $environment = (new EnvironmentDetector())->detect($projectRoot);

            $instructions = <<<'TEXT'
Kirby MCP initialization (tool-first)

Hard constraints:
- Composer-based Kirby installs only (must have `composer.json` and `getkirby/cms`).
- This MCP server uses Kirby CLI as the “runtime truth” under the hood; prefer Kirby MCP tools/resources over manual bootstrapping or guessing.
- Blueprints are the “schema/models” of Kirby: treat them as a primary source of truth for types/IDE helpers/indexing.
- Blueprint schema validation is advisory-only (real projects use `extends` and dynamic patterns).

Tool/resource-first guidance:
- Interact with the project through Kirby MCP tools. Do not ask the user to run `vendor/bin/kirby` directly.
- Prefer MCP resources for read-only context (project info/roots/composer, tool index, blueprints, page content) when your client supports them.
- IMPORTANT: Immediately after `kirby_init`, discover available MCP resources and resource templates by calling `list_mcp_resources` and `list_mcp_resource_templates` next.
- Use `kirby://...` resources and resource templates first; only fall back to `kirby_search`, `kirby_online`, `kirby_online_plugins` or the open web when a relevant MCP resource/template is missing.
- Use `kirby://tool-examples` for safe, copy-ready inputs when a tool requires strict data shapes or confirm flows.
- Panel reference resources (fields/sections): `kirby://fields`, `kirby://field/{type}`, `kirby://sections`, `kirby://section/{type}` (example: `kirby://field/text`).
- Content field storage guides: `kirby://fields/update-schema` and `kirby://field/{type}/update-schema` (example: `kirby://field/blocks/update-schema`).
- If the request involves page “render/rendering” or page “content”, prefer the dedicated tools (`kirby_render_page`, `kirby_read_page_content`, `kirby_update_page_content`) instead of guessing from templates/content files.
- For visual review, call `kirby_render_page` with the returned `savedPagePreview.arguments` when available. Append a known HTML anchor to `id` to show a section. Skip rendering for data-only requests. Use Panel comparison links for pending edits. See `kirby://kb/scenarios%2F86-inline-page-preview`.
- To show one attachment, call `kirby_preview_file` with its path ID or file UUID. For a temporary crop, pass `ratio` (16:9) and optionally override `focus` (30% 75%). The app applies the crop; the model receives the full bounded image. See `kirby://glossary/media`.
- To let the user run a command, open `kirby_command_tasks` with `{}`. Prefer it for approved long-running commands when progress matters. Call once with `action=start` and track the returned taskId. Use `kirby_run_cli_command` instead when you need output. See `kirby://kb/scenarios%2F87-command-dashboard`.
- If the request involves Kirby config values/options, prefer the config resource (`kirby://config/{option}`) instead of calling `kirby_run_cli_command` with `mcp:config:get`.
- If the request involves IDE/DX or “types”, call `kirby_ide_helpers_status` to check missing template/snippet PHPDoc `@var` hints and whether any helper files look stale.
- If IDE helper files are stale, regenerate via `kirby_generate_ide_helpers` (writes optional/regeneratable files into `.kirby-mcp/`).
- If you’re unsure what to call next, use `kirby_tool_suggest` (or read `kirby://tools`).

Runtime commands:
- Some tools/resources require project-local Kirby MCP runtime CLI commands. If a response indicates `needsRuntimeInstall`, call `kirby_runtime_install` first.

## Before Updates
- Always read current content with `kirby_read_page_content`, `kirby_read_site_content`, `kirby_read_file_content`, or `kirby_read_user_content`.
- Before constructing update payloads, read `kirby://blueprint/{type}/update-schema` and `kirby://field/{type}/update-schema` for each field type involved, then set `payloadValidatedWithFieldSchemas=true`.

Debugging with `mcp_dump()` (render → inspect → fix):
- Add temporary `mcp_dump()` calls in routes/controllers/templates/snippets to capture intermediate values during runtime execution (example: `mcp_dump($page)->label('home')->caller();`).
- Reproduce via `kirby_render_page(...)` (it returns a `traceId` and ties `mcp_dump()` output to that render run).
- Inspect dumps via `kirby_dump_log_tail(traceId=...)` (or call `kirby_dump_log_tail()` right after `kirby_render_page` to use the last `traceId`).
- If reproducing via a real request/route instead of `kirby_render_page`, filter by `path` (example: `kirby_dump_log_tail(path='/about')`).
- Remove temporary `mcp_dump()` instrumentation after verification.

Quality tooling:
- Before generating non-trivial changes, run the project’s test/static-analysis/formatting commands discovered by `kirby_composer_audit`.

KB-first guidance:
- For quick “what to do next” MCP guidance and Kirby terminology, prefer the bundled knowledge base + glossary first:
  - `kirby_search` (bundled markdown under `kb/`)
  - KB resources: `kirby://kb` and `kirby://kb/{path}`
  - Glossary resources: `kirby://glossary` and `kirby://glossary/{term}`
- Use `kirby_online` (official Kirby docs) and `kirby_online_plugins` (plugin directory) only when the KB/glossary didn’t provide enough context.
TEXT;

            $kirbyVersionError = null;
            $kirbyVersion = null;
            $coreSecurity = ['status' => 'unavailable'];
            try {
                $cli = new KirbyCliRunner();
                $env = (new KirbyRuntimeContext($this->context))->env();
                $cliResult = $cli->run(
                    projectRoot: $projectRoot,
                    args: ['version'],
                    env: $env,
                    timeoutSeconds: 30,
                );
                $kirbyVersion = trim($cliResult->stdout);
                if ($kirbyVersion === '') {
                    $kirbyVersion = null;
                }
                if ($cliResult->exitCode !== 0) {
                    $kirbyVersionError = trim($cliResult->stderr) !== '' ? trim($cliResult->stderr) : 'Kirby CLI returned a non-zero exit code.';
                } elseif (preg_match('/\b(\d+\.\d+\.\d+(?:-[a-zA-Z0-9.-]+)?)\b/', $kirbyVersion ?? '', $matches) && RuntimeCompatibility::supports($matches[1])) {
                    $coreSecurity = $this->coreSecurity($cli, $projectRoot, $env);
                }
            } catch (\Throwable $exception) {
                $kirbyVersionError = $exception->getMessage();
            }

            $projectInfo = [
                'projectRoot' => $projectRoot,
                'phpVersion' => PHP_VERSION,
                'kirbyVersion' => $kirbyVersion,
                'coreSecurity' => $coreSecurity,
                'environment' => $environment->toArray(),
                'composer' => $composerAudit->toArray(),
            ];
            if (is_string($kirbyVersionError) && $kirbyVersionError !== '') {
                $projectInfo['kirbyVersionError'] = $kirbyVersionError;
            }

            $toPrettyJson = static function (mixed $value): string {
                try {
                    $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    return is_string($json) ? $json : 'null';
                } catch (\Throwable $exception) {
                    return json_encode(['error' => $exception->getMessage()]);
                }
            };

            $markdown = $instructions
                . (in_array($coreSecurity['status'], ['security-update', 'security-upgrade'], true)
                    ? "\n\n## Attention: Kirby core security fix\nFlag the installed version. Suggest Kirby's `recommended` version if given, otherwise say the feed did not name a target. Do not install updates."
                    : '')
                . "\n\n## Project Root\n"
                . '`' . $projectRoot . '`'
                . "\n\n## Environment\n```json\n"
                . $toPrettyJson($environment->toArray())
                . "\n```\n\n## Composer Audit\n```json\n"
                . $toPrettyJson($composerAudit->toArray())
                . "\n```\n\n## Project Info\n```json\n"
                . $toPrettyJson($projectInfo)
                . "\n```\n";

            try {
                $ideStatus = (new IdeTools($this->context))->ideHelpersStatus(
                    withDetails: false,
                    limit: 10,
                );
                $markdown .= "\n\n## IDE Helpers Status\n```json\n"
                    . $toPrettyJson($ideStatus)
                    . "\n```\n";
            } catch (\Throwable $exception) {
                $markdown .= "\n\n## IDE Helpers Status\n```json\n"
                    . $toPrettyJson(['error' => $exception->getMessage()])
                    . "\n```\n";
            }

            SessionState::markInitCalled($session);

            return "<Kirby>\n" . $markdown . "</Kirby>";
        } catch (ToolCallException $exception) {
            McpLog::error($context, [
                'tool' => 'kirby_init',
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        } catch (\Throwable $exception) {
            McpLog::error($context, [
                'tool' => 'kirby_init',
                'error' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
            throw new ToolCallException($exception->getMessage());
        }
    }

    /**
     * @param array<string, string> $env
     * @return array<string, mixed>
     */
    private function coreSecurity(KirbyCliRunner $cli, string $projectRoot, array $env): array
    {
        try {
            $result = $cli->run($projectRoot, [RuntimeCommands::CORE_SECURITY], $env, timeoutSeconds: 10);
            if ($result->exitCode === 0) {
                $payload = McpMarkedJsonExtractor::extract($result->stdout);
                if (($payload['ok'] ?? false) && isset($payload['coreSecurity']['status'])) {
                    return $payload['coreSecurity'];
                }
            }
        } catch (\Throwable) {
            // A failed runtime check must not block project initialization.
        }

        return ['status' => 'unavailable'];
    }

    private function globalReferenceInit(): string
    {
        $instructions = <<<'TEXT'
Kirby MCP initialization (global reference mode)

Hard constraints:
- This MCP server is not connected to any Kirby project.
- Do not use it for project inspection, rendering, content updates, CLI commands, runtime install, eval/query tools, or IDE helper generation.
- Use a separate project-local Kirby MCP server when a task needs real project context or mutations.

Tool/resource-first guidance:
- Prefer bundled resources before online search: `kirby://kb`, `kirby://glossary`, `kirby://fields`, `kirby://sections`, `kirby://hooks`, `kirby://extensions`, and update schema resources.
- Use `kirby_search` for bundled KB search.
- Use `kirby_online` for official Kirby docs fallback.
- Use `kirby_online_plugins` for official plugin directory research.
- Use `kirby_tool_suggest` or `kirby://tools` when unsure which reference tool/resource to use.

Available scope:
- Local KB, glossary, panel field/section reference, hooks, extensions, content update schemas, blueprint update schemas, official docs search, and official plugin search.
TEXT;

        $projectInfo = [
            'mode' => ServerProfile::GLOBAL_REFERENCE,
            'projectRoot' => null,
            'phpVersion' => PHP_VERSION,
            'capabilities' => [
                'reference' => true,
                'project' => false,
                'runtime' => false,
                'writes' => false,
            ],
        ];

        $json = json_encode($projectInfo, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            $json = '{}';
        }

        return "<Kirby>\n"
            . $instructions
            . "\n\n## Mode\n```json\n"
            . $json
            . "\n```\n"
            . "</Kirby>";
    }
}
