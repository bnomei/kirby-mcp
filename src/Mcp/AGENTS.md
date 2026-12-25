# MCP Layer Guidelines

## Mission

Maintain a stable and secure MCP surface: tools, resources, and completions for Kirby projects.

## System

- Tools live in `src/Mcp/Tools/` as public methods annotated with `#[McpTool]` and `#[McpToolIndex]`.
  `src/Mcp/ToolIndex.php` discovers them via reflection.
- `ServerFactory` supports profiles. The default `project` profile exposes the full project/runtime surface.
  The `global-reference` profile is projectless and must expose only reference/K.B./docs/search tools and static
  resources; keep `ServerProfile` allowlists and `ToolIndex` filtering aligned when adding reference-safe entries.
- `McpToolIndex` keyword matching is token-based; avoid multi-word keywords and add single-token synonyms for tool suggestion queries (e.g. matrix/ratings/score).
- Prompt generators remain in `src/Mcp/Prompts/` (annotated with `#[McpPrompt]`) but are not registered with the MCP server.
- Resources live in `src/Mcp/Resources/` and expose `kirby://...` URIs. Keep the project-only `ui://kirby/page-preview` URI fixed. Select pages in `kirby_render_page` calls and sandbox the returned HTML separately from the app bridge.
- Edit MCP App shells in `apps/`, run `npm run build:apps` and include the generated `*.min.html` resources. Minify only the shells, never the site's rendered HTML. Treat `kirby-mcp/app` request metadata as a response format preference, never as permission. Hosts can drop it, so handle normal results too.
- Preview suggestions use permission-filtered `kirby_list_children` and, for files, `kirby_list_files`. Defer site listings until path focus. Load only entered branches, project paths inside the runtime after permission checks and cap each listing at three requests per edit. Keep cached paths local to the app instance. Never run inactive config files to discover asset origins or trust origins from rendered markup.
- Keep render fragments in `page.url`, outside page lookup and the fixed app URI. Pasted URLs identify local pages only.
- Build both previews from `apps/preview.html`. Advertise MCP Apps when any one app is permitted. Keep `kirby_preview_file` and `ui://kirby/file-preview` under file read permission and runtime scope. Use native attachment guards and Kirby crop coordinates. Only audio/video load external media; never embed arbitrary documents.
- Keep preview guidance in `kirby_render_page` discovery metadata. The agent gets markup, not the user's viewport or a visual confirmation of scrolling.
- Offer `savedPagePreview` only on successful page reads and saves with render permission. Never trigger a render as part of a read or write.
- UUIDs for new content/blocks are generated via `kirby://uuid/new` using Kirby's UUID generator (no project-level uniqueness check).
- Content field guides live in `kb/update-schema/` and are exposed via `kirby://fields/update-schema` and `kirby://field/{type}/update-schema`.
- Blueprint update guides live in `kb/update-schema/blueprint-*.md` and are exposed via `kirby://blueprints/update-schema` and `kirby://blueprint/{type}/update-schema`.
- KB document list/read resources: `kirby://kb` and `kirby://kb/{path}`. Encode the entire relative path without `.md` as one URI component, including slashes (`%2F`).
- Blueprint/page content outputs may include `fieldSchemas` maps with `_schemaRef` pointers to both panel refs and update schemas.
- Kirby MCP 6 targets Kirby >=6.0.0 within major 6. Gate runtime commands on the caller side before invoking project-local wrappers (which can load an older MCP installation), as well as inside commands and non-diagnostic generic CLI execution; do not gate projectless/static reference access.
- `fieldSchemas.hasValue` is true for Kirby `ValueField` subclasses, false for display fields, null when unresolved. This is not a per-language write-permission check. Emit update-schema links only for existing bundled guides with `hasValue: true`; unresolved/static and display fields omit them.
- `Kirby\Blueprint\Blueprint::load()` returns raw props, not normalized/model-bound definitions. Root references use list syntax; only model blueprints resolve layouts/legacy sections. Never imply raw inspection validates a complete blueprint.
- Command execution is routed through `src/Cli/` and guarded by `src/Mcp/Policies/`.
- `kirby_command_tasks` and `ui://kirby/command-tasks` require `execution.cli` and execute scope. Keep the CLI allowlist, separate write opt-in and write scope, and exclude `mcp:*`. Bind tasks to the validated principal and project host. Never store arguments or output.
- For user-driven commands, open the dashboard with `{}`. For an authorized background command, `action=start` opens it and starts work in one call. Follow `kirby://kb/scenarios%2F87-command-dashboard` for status and cancellation.
- Use `kirby_command_tasks` for all dashboard actions. If the host rejects the list method or parameters, stop polling and preserve the last snapshot.
- Poll only lists, while visible: 5 seconds idle, 1.5 seconds working, immediately on return. Seed the revision from the initial full snapshot. Preserve input and pending confirmation across refreshes. Mark automatic lists with `kirby-mcp/poll` so they do not count as Panel activity.
- Suggest commands only to callers who can read `kirby://commands`. Filter names by CLI policy and write scope, and recheck execution independently of suggestions.
- Keep `CommandTasks` independent of protocol dispatch. When the SDK ships Tasks, map negotiated starts and worker transitions to the SDK manager/store with one shared ID and cancellation state. Preserve ordinary tool calls for app polling and clients without the extension. Do not advertise native Tasks before the handlers exist.
- `kirby_runtime_status` uses one roots inspection for both install paths. If `cli.rootsTimeoutSeconds` expires, report that status checked only the default paths.
- Project-only `customTools` in `.kirby-mcp/mcp.json` register fixed non-`mcp:*` CLI targets under `custom_*` names. Reuse `CliTools` policy/execution, require `allowWrite=true` for write-capable definitions, and never forward it to the command. Keep registration, `ToolIndex`, `execution.cli` permissions and execute/write HTTP scopes aligned. No automatic plugin exposure, per-tool consent or remote-user impersonation; document this boundary in `docs/custom-tools.md`.
- `src/Mcp/ToolIndex.php` may add curated “instance” entries for common resource templates (e.g. `kirby://section/pages`) to improve `kirby_tool_suggest`; keep these aligned with the corresponding docs/index sources.
- Custom schemas use an explicit keyword subset; reject references/dialect overrides and independently check raw write opt-in, required inputs and scalar types. Fixed options with dynamic inputs require canonical long names. Exclude numeric-only custom keyword tokens so PHP integer array keys cannot break fuzzy matching.
- Tool methods should accept `Mcp\Server\RequestContext` when they need session/client access (for example, structured output). Do not type-hint `ClientGateway` directly.
- `DocsTools` and `OnlinePluginsTools` are intentionally extensible so tests can override their HTTP fetches; keep network calls out of unit tests.

## Workflows

- Add/modify a tool:
  1. Implement in `src/Mcp/Tools/*` and keep the tool `name` (`kirby_*`) backward compatible when possible.
  2. Add/adjust completions in `src/Mcp/Completion/*` for any user-facing params.
  3. Add/adjust tests in `tests/Unit` (pure logic) or `tests/Integration` (runtime/CLI).
  4. Update `README.md` when tool names, params, or outputs change.
- If discovery/indexing looks stale, clear caches (`ToolIndex::clearCache()`) or restart the server.

## Guardrails

- Treat tool names, parameter schemas, and `kirby://...` URIs as public API; changes must be reflected in tests + docs.
- Keep tool input schemas aligned with actual payload handling (e.g. `kirby_update_page_content.data` accepts an object and a JSON string for compatibility; expose both types in schema and parse strings explicitly).
- Any write-capable tool/command must be explicitly gated (allowlist + confirmation) and reviewed for abuse paths.
- If you add MCP elicitation to a confirm-gated tool, keep explicit `confirm=true` support and preserve dry-run fallback when elicitation is unavailable/declined.
- Bind modern confirmation keys to all security-relevant operation inputs. If a retry supplies confirmation input for different arguments, return the marked dry-run preview (`confirmationStatus=stale_input_ignored`, `retryWithoutInputResponses=true`) instead of executing or adding persistent request state for the single-ask flow.
- Keep `kirby_run_cli_command` defaults minimal; prefer dedicated tools/resources over broad allowlist patterns (especially for `mcp:*` runtime wrappers).
- Return structured data; avoid `echo`/side effects from tools/resources.
- Treat query evaluation tools (e.g. `kirby_query_dot`) as sensitive; keep confirm gating and document default enablement/disable switches.
- Stdio handshake-era tool calls (except `kirby_init`) are init-guarded. HTTP calls are scope-authorized and may call
  `kirby_init` for audit/guidance but do not require it because remote clients may use a fresh session per tool call.
  Modern `2026-07-28` calls remain stateless.
- In `global-reference` mode, `kirby_init` must not require or discover a Kirby project. It should describe the
  reference-only scope and explicitly direct project work to a separate project-local MCP server.
- Project init surfaces native core security fixes only. Unavailable and disabled checks must not block init or imply a clean result.
- Init gating is session-scoped via `SessionInterface`; use `RequestContext` to access per-session state from tools when needed.
- Dump trace convenience is handshake-session scoped. Stateless calls must correlate explicitly with `traceId` or `path`; do not persist modern dump state.
- Provide tool output schemas via `#[McpTool(outputSchema: ...)]` (SDK v0.3+); keep `structuredContent` + JSON text in sync.
- Validate representative success payloads against declared output schemas, including nullable values and empty PHP maps
  that must serialize as JSON objects rather than arrays.
- Modern structured tool results may append resource links for concrete `kirby://` URIs from explicit semantic fields; preserve structured fields and JSON text, filter templates, and never scan arbitrary content.
- SDK v0.4 validates tool input before method execution and adds resource subscribe/unsubscribe handlers; when behavior depends on legacy-compatible inputs or mutable resources, reflect that in schemas and tests.
- SDK v0.5 exposes top-level `title` on tools/prompts; keep `#[McpTool(title: ...)]` and `#[McpPrompt(title: ...)]` populated and aligned with display titles.
- Prefer SDK v0.5 titled enum elicitation schemas for choice-style client prompts; keep legacy explicit parameters (e.g. `confirm=true`) working.
- SDK v0.6 renames `Mcp\Schema\Resource` to `ResourceDefinition` and removes the manual-registration flag from `Registry::registerResource()`; keep sized manual resources registered after discovery so they override discovered definitions.
- SDK v0.6 adds default Streamable HTTP middleware. `HttpMcpHandler` disables the transport's default CORS/DNS middleware so this repo's outer auth/origin/CORS/host controls remain authoritative.
- SDK v0.8 serves both handshake and modern/stateless protocol eras. Keep POST classification/validation in the SDK and retain custom validation for GET/SSE.
- SDK v0.9 also serves modern stdio and validates structured tool outputs. Completion providers use `provider`, and elicitation suspends with a typed `RequestSuspension` rather than an array.
- SDK v0.10 uses `Mcp\Server\Capability`, `Mcp\Server\Exception`, `Mcp\Server\Server` and `Mcp\Schema\MessageFactory`. The factory returns one message, not a batch. Use `list<T>` for list-valued public parameters; `array<int, T>` now permits JSON objects too.
- OAuth validators return `AuthorizationResult::allow(AccessToken)`; read identity and scopes from the validated token, never client metadata. External JWT verification uses PSR-6-cached JWKS with an explicit RS256/RS384/RS512 allowlist; omitted JWKS URI enables issuer discovery. The built-in provider uses its local RS256 key set.
- Invalid request-derived SDK metadata URLs must return HTTP 400 without terminating the listener. Shared-token HTTP on other valid 127/8 literals omits OAuth discovery rather than advertising a fabricated URL; bearer validation and operation scopes still apply.
- Protected-resource metadata paths include the configured resource path. Route the well-known prefix through Kirby, but only serve the exact SDK-derived path/query. Allow OPTIONS after origin/query-credential checks without bearer authentication; actual MCP operations remain auth-gated.
- Modern global-reference discovery/list results and immutable bundled resource reads may carry public cache hints. Keep project-specific, externally fetched, runtime, auth, session, user, and mutable results at the SDK default (`ttlMs: 0`, private), and do not leak modern hints onto handshake-era responses.
- Keep `kirby://tools` private with zero TTL: its contents depend on the current user's permissions.
- Optional `activity.enabled` records only successful tool/resource results after authorization/init gating. Global reference mode must not discover or write project activity. The Panel activity API requires Kirby admin authentication and returns only age/state; polling must never refresh activity. Keep the adapter assets static and the timestamp best-effort and shared between stdio and HTTP.
- Supported older initialize revisions remain handshake-compatible; modern `2026-07-28` requests use stateless dispatch. Keep MCP logging disabled; diagnostics go to stderr.
- Diagnostic correlation may include only a validated W3C v00 `traceparent`; allow the native header through HTTP CORS, and never log `tracestate` or `baggage`.
- Successful mutations publish resource updates to the modern notification bus and retain direct handshake notifications for session subscribers. Require each subscribed resource URI's normal bearer scope. HTTP uses bounded local-filesystem sharing with portable per-file sequence cursors; it is not multi-host, NFS, durable, or exactly-once.
- Capture each HTTP stream’s starting cursor before the SDK flushes its acknowledgment. Never rewind to replay earlier updates.
- Apply resource scopes to legacy subscribe/unsubscribe and recheck all stored subscription scopes against the current token before opening GET/SSE; a session is not an authorization grant.
- `kirby_ide_helpers_status` template/snippet PHPDoc warnings must be usage-aware: only PHP-code references to `$kirby`, `$site`, and `$page` require matching `@var` hints.
- `resources/list` entries must stay Codex-compatible plain descriptors: `uri`, `name`, `title`, `description`, and `mimeType` only. Strip descriptor-level `annotations`, `size`, `icons`, and `_meta` at list serialization time; keep richer metadata on `resources/read` contents when available.
- Resource and resource-template definitions should include MCP `title` values; keep attribute titles and sized manual `ResourceDefinition` titles aligned.
- HTTP `/mcp` operations are auth-gated before MCP protocol handling: validate Origin, reject query-string credentials, require Bearer auth, attach the validated SDK `AccessToken`, and enforce operation scopes. Scopes alone do not filter discovery; Kirby capability permissions do.
- OAuth and remote-token requests resolve an existing Kirby user and apply the hierarchical `bnomei.kirby-mcp` permission map to discovery and operations. Content-update commands impersonate that user. Carry identity per request through `ProjectContext` and the subprocess environment, never tool arguments, client metadata, or session state. Missing/deleted users must not fall back to superuser. Local stdio and loopback shared-token operations remain trusted. Do not claim per-target isolation or protection against permitted eval/generic CLI execution.
- Reject NUL-containing OAuth subjects before environment propagation. Select user binding alongside OAuth validation, including empty listener token overrides. Keep preview-only blueprint/schema inspection out of confirmed writes so dynamic blueprint permissions are evaluated during the impersonated mutation.
- Kirby HTTP exposure is an explicit copied route via `KirbyMcpRoutes::routes()` or `KirbyMcpRoute::handle()`; do not auto-register routes from this Composer dependency. Keep the route disabled by default through config and fail closed when enabled config is invalid.
- Route actions returned by `KirbyMcpRoutes::routes()` must remain non-static closures so Kirby can bind them to its route instance before invocation.
- `KirbyMcpRoutes::routes()` also exposes the optional built-in OAuth provider routes for Claude Desktop/Claude.ai custom connectors. Keep `http.oauthProvider.enabled` disabled by default; when enabled, clients, auth codes, refresh tokens, sessions, remembered consents, and signing keys must stay under `.kirby-mcp/oauth`. Consent must default to an explicit approve/deny step (`snippet`, with built-in form fallback); `auto` is only for trusted private deployments.
- OAuth login delegates to Panel via `panel.path` and a queryless `/resume` route. Bind the pending transaction to the Kirby browser session, reject expired/replaced/foreign transactions, and require explicit consent after login. Never collect credentials or bypass Panel's configured authentication methods. Panel's return destination is a single slot; a new handoff replaces the previous one.
- Lock browser state before resolving/replacing OAuth handoffs, resolve saved parameters once, and atomically claim the transaction after CSRF validation before approval/denial. Both consent renderers must send `frame-ancestors 'none'` and `X-Frame-Options: DENY`. The provider's HTTP exemption requires a real loopback IP peer and an exact loopback host, never a `127.*` DNS prefix.
- Keep HTTP as a transport wrapper around the same MCP server surface as stdio, filtered by remote Kirby permissions. Scope failures use structured 403/`insufficient_scope` responses; Kirby permission failures use HTTP 403 independently of discovery filtering.
- HTTP session state is per MCP session and uses the `MCP-Session-Id` header contract across POST/GET/DELETE requests. Keep explicit `setSession()` opt-in. Custom GET/SSE must match the SDK's principal binding before reading subscriptions or queued messages; unknown, foreign and pre-binding sessions return 404, unreadable stores 503. Init gating, dump trace IDs, subscriptions, and confirm state remain session-scoped.
- File-backed HTTP session stores should use `ServerFactory::HTTP_SESSION_TTL_SECONDS` and `ServerFactory` should pass explicit SDK v0.6 GC settings through `Builder::setSession()`.
- Shared-token HTTP auth is loopback/local-development only. The Kirby route must reject shared-token requests unless PHP reports `REMOTE_ADDR` as loopback and the request host is an exact loopback host (`localhost`, `::1`, or a valid IPv4 literal in `127.0.0.0/8`; never a DNS name that merely starts with `127.`). Public header-capable clients may use explicit `remote-token` auth with hashed token records, HTTPS for non-loopback requests, and normal scope checks. OAuth JWT validation and the built-in OAuth provider remain the Claude Desktop/Claude.ai custom connector path.
- Keep init/info payloads lean; omit heavy blobs like `composer.lock` from tool/resource outputs (composer audit does not return lock data).
- Keep `kirby_info` and `kirby://info` aligned through `ProjectInfoInspector`. Probe the optional local `blueprintSchema` file independently of the Composer audit cache; neither surface runs lint.
- NativeContent tools/resources share `mcp:native` readers. `content` stays metadata; `file/read` serves bounded original text/blob bytes and `view_image` emits MCP image content. Prefer UUIDs with explicit path fallback. Browse permitted site/page models only, with native user read/access/list guards and bounded cursor pagination. Byte reads/previews reject physical path aliases below the configured content root before reading or thumbnailing, including symlinks to another model's files.
- Native uploads require a blueprint file picker/list context unless Kirby config explicitly permits direct/default-template uploads. Read the list's `blueprint()` or picker's normalized `uploads()['blueprint']` for the file template. Resolve context under impersonation, serialize MCP checks/creation, reject original and transformed filename collisions, and stage under the requested filename before native validation. Preserve local sources and supply initial metadata/translations during creation.
- HTTP uploads use `/upload` beside the MCP endpoint, bearer write scope, current capability permissions, and private ten-minute single-use user-bound tickets in `.kirby-mcp/uploads`. Never accept remote source paths. Recheck context/native permissions on redemption and bind the effective destination/template/limit before persistence. Confirm-gated moves use native `Page::move()`.
- Reject upload metadata `template`/`uuid` case-insensitively before preview or ticket issuance. Require a `FileVersion` before saving previews: Kirby may return the original File on thumbnail failure. Only exact static schema URI shapes bypass runtime resource scopes, never a substring in a model ID.
- Validate CLI names with `KirbyCliCommand` before help reads, dedicated-tool routing, allowlist matching and spawning; never normalize alternative path spellings into commands. Public OAuth MCP operations require HTTPS just like remote-token operations.
- Built-in OAuth scopes are intersected with current provider/client policy at issuance, including omitted scope defaults and code redemption. Refresh token records retain their family link as replay tombstones; hold a family lock across checking the active token and rotating or revoking. Reject legacy refresh records without family state. Existing signed access tokens are not immediately revoked by this mechanism.
- Native lifecycle tools create drafts, delete pages/files, and change slug/status under native guards with explicit confirmation. Preflight every descendant and attachment before recursive deletion; never repair references implicitly. Summaries must read stored UUIDs without lazily writing them during previews.
- Creation deliberately exposes native model-level permission, not Panel page-list field creation/template/capacity restrictions; keep that boundary explicit in tool/docs. Slug collision checks must include translated siblings/drafts and languages inheriting a changed canonical slug.
- ContentSearch runs inside the native impersonation boundary. Use fixed AND filters and native plain-text search, never query evaluation. Omitted parent searches the whole site including drafts; explicit parents are direct unless recursive. Bind pagination to filters/language and gate results by read/access/list permissions. missingField requires a blueprint-defined empty effective metadata value.
- Editorial surveys distinguish saved translation presence, pending versions, model-wide locks and draft status. Omit language to search changes across languages; missing metadata uses the selected language's pending version before saved content. Only expose review details for permitted models. Render in the native page visit context so template strings, fields and URLs agree; return absolute Panel links, never preview tokens.
