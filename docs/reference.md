# Tools, resources and skills

[README](../README.md) · [Configuration](configuration.md) · [Remote HTTP and permissions](remote.md) · [Global reference mode](global-reference.md)

Use `kirby_tool_suggest` or `kirby://tools` to find the next operation. Run `kirby_init` once per stdio handshake session before other tools. HTTP does not require this tool, but it remains useful for project audit and guidance; it is optional for stateless `2026-07-28` calls. Runtime-backed operations need installed wrappers and a supported Kirby CMS.

## Tools by task

### Orient and inspect a project

In project mode `kirby_init` checks for **core security fixes** with the local `mcp:core-security` runtime command. Kirby reads its `updates` cache and, on a miss, requests [the official feed](https://getkirby.com/security.json); it normally caches the feed for three days. Calling init again uses the same cache, not a forced refresh. Set `updates.kirby` to `false` to opt out. A missing wrapper, unsupported runtime or unavailable feed is **not checked**. No plugin lookup, background poll or automatic upgrade runs.

| Tool                      | Purpose                                                                             |
| ------------------------- | ----------------------------------------------------------------------------------- |
| `kirby_init`              | Session guidance and project audit; global mode returns reference guidance instead. |
| `kirby_info`              | Runtime info, Composer audit and local environment detection.                       |
| `kirby_roots`             | Resolve Kirby roots through CLI, respecting the configured host.                    |
| `kirby_composer_audit`    | Inspect Composer scripts and quality tooling.                                       |
| `kirby_cli_version`       | Run `kirby version`, returning stdout, stderr and exit code.                        |
| `kirby_blueprints_index`  | Index filesystem and, when runtime is installed, plugin-registered blueprints.      |
| `kirby_blueprints_loaded` | List blueprint IDs loaded at runtime.                                               |
| `kirby_blueprint_read`    | Read one raw blueprint by ID.                                                       |
| `kirby_templates_index`   | Index templates, including runtime plugin registrations when available.             |
| `kirby_snippets_index`    | Index snippets, including runtime plugin registrations when available.              |
| `kirby_collections_index` | Index named collections, including runtime registrations when available.            |
| `kirby_controllers_index` | Index controllers, including runtime registrations when available.                  |
| `kirby_models_index`      | List registered page models with class and file paths.                              |
| `kirby_plugins_index`     | List plugins, preferring runtime truth when installed.                              |
| `kirby_routes_index`      | List routes with best-effort config/plugin source locations.                        |

`kirby_info` and `kirby://info` may include `blueprintSchema` with `path` (an absolute server-local file path) and `draft` (`https://json-schema.org/draft/2020-12/schema`). For a detected, supported Kirby 6 runtime, each request checks for a readable `bnomei/kirby-schema/kirby6-blueprints.schema.json` under the host project's vendor directory. `COMPOSER_VENDOR_DIR` overrides `config.vendor-dir` in the host's `composer.json`; the default is `vendor`. Relative vendor paths start at the host project root. The hint is omitted when detection fails or the file is absent, unreadable, invalid JSON, or declares a different draft. A declaration in `require-dev` alone is insufficient after `composer install --no-dev`.

The hint does not run a validator or confirm that a blueprint works. It points to an optional, advisory lint check before verifying the blueprint in Kirby and the Panel.

### Read and update content

| Tool                        | Purpose                                   |
| --------------------------- | ----------------------------------------- |
| `kirby_read_page_content`   | Read page content by ID or UUID.          |
| `kirby_read_file_content`   | Read file content/metadata by ID or UUID. |
| `kirby_read_site_content`   | Read site content.                        |
| `kirby_read_user_content`   | Read user content by ID or email.         |
| `kirby_update_page_content` | Confirmed page-content update.            |
| `kirby_update_file_content` | Confirmed file metadata/content update.   |
| `kirby_update_site_content` | Confirmed site-content update.            |
| `kirby_update_user_content` | Confirmed user-content update.            |

Read first, inspect `fieldSchemas`, then use the matching blueprint and field update-schema resources for payload shapes. Update `data` accepts a JSON object or a JSON-encoded object string. Remote updates run as the authenticated Kirby user; [capabilities and native mutation checks](remote.md#security-boundaries) both apply.

### Manage and find content

| Tool                       | Purpose                                                                                                                                                        |
| -------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `kirby_create_page`        | Create a confirmed draft with parent, slug, template and initial content. Native model permission applies; Panel page-list field creation restrictions do not. |
| `kirby_delete_page`        | Preview affected pages/files; confirm deletion, with explicit recursion for descendants.                                                                       |
| `kirby_change_page_slug`   | Change a slug in the selected language, checking sibling collisions including drafts.                                                                          |
| `kirby_change_page_status` | Set draft/unlisted/listed status and optional listed position.                                                                                                 |
| `kirby_delete_file`        | Preview and confirm attachment deletion without repairing references.                                                                                          |
| `kirby_find_pages`         | Paginated native text search with fixed parent/subtree, template, status and language filters.                                                                 |
| `kirby_find_files`         | Paginated native text search with fixed parent/subtree, template, type, language and missingField filters.                                                     |

Lifecycle tools preview by default and require `confirm: true` to write. Creation takes `parent`, `slug`, `template`, and initial `content`, and always creates a draft. Status changes accept `draft`, `unlisted`, or `listed`, with optional positive `position` for listed pages; slug changes accept an optional `language`. Page deletion previews affected pages and files and requires `recursive: true` for descendants. Native guards run as the connected user; field save handlers and hooks run only on confirmation. These previews do not create editorial unsaved changes.

Creation is a model-level API: it enforces native page creation permissions, not a Panel page-list field's `create`, template selection or capacity settings. Grant `content.pages.create` only to agents allowed this direct creation access. Deletion is not transactional if a native hook or filesystem operation fails midway.

For `kirby_find_pages` and `kirby_find_files`, omit `parent` to search the whole site including drafts. Use `{ "type": "site" }` for top-level pages/site attachments or `{ "type": "page", "id": "…" }` for direct children/attachments; `recursive: true` includes descendants. Filters combine with AND: `template`, `status` (pages), `type` (files), and plain-text `query`. Files also accept `missingField`, matching only blueprint-declared metadata with an empty effective value. Text and field checks use the selected `language` (site default if omitted), with normal Kirby fallback. Text search uses the project's Kirby search component over content metadata, not binary file contents.

Both searches accept two optional boolean filters. Set a filter to `false` to find absence, `true` to find presence, or omit it for either:

- `hasTranslation` checks whether Kirby's latest translation exists in the selected language. A title or caption inherited from the default language does not count, and an existing translation need not have every field filled. For the default language, Kirby's native storage can consider the page or file itself sufficient. This filter is rejected on single-language sites.
- `hasUnsavedChanges` checks for a native `changes` version in the selected language, or **any language** if omitted. With `true`, each matching model includes `pendingChanges` entries for the matching languages: stored field names that differ, saved translation presence, modification time, whether another account currently locks the model, and an available Panel review link. This is not draft status. `missingField` checks the pending version for the selected language when it exists, otherwise the saved version. See the [editorial survey](../kb/scenarios/85-editorial-attention.md) for example calls.

For example, `kirby_find_pages` with `{ "language": "de", "hasTranslation": false, "hasUnsavedChanges": true }` finds permitted pages with German edits but no saved German translation. Results contain `items`, `total`, and `nextCursor`; repeat filters with the cursor, with `limit` 1–100 (default 20). Pagination is not a snapshot of concurrent edits. These tools do not require arbitrary query execution.

### Research Kirby

| Tool                   | Purpose                                                            |
| ---------------------- | ------------------------------------------------------------------ |
| `kirby_search`         | Search bundled KB Markdown. Exact title words break score ties.    |
| `kirby_online`         | Search official Kirby docs and optionally fetch Markdown.          |
| `kirby_online_plugins` | Search the official plugin directory and optionally fetch details. |
| `kirby_tool_suggest`   | Suggest tools/resources for a task.                                |

These tools plus `kirby_init` form the smaller [global profile](global-reference.md).

### Render, debug and execute

| Tool                    | Purpose                                                                           |
| ----------------------- | --------------------------------------------------------------------------------- |
| `kirby_render_page`     | Render a page by ID/UUID; return HTML, errors and a trace ID.                     |
| `kirby_dump_log_tail`   | Tail events from `.kirby-mcp/dumps.jsonl`, optionally filtered by trace/path.     |
| `kirby_query_dot`       | Evaluate Kirby query-language strings; enabled by default but confirmation-gated. |
| `kirby_eval`            | Execute PHP in Kirby runtime; disabled by default and confirmation-gated.         |
| `kirby_run_cli_command` | Execute an allowlisted Kirby CLI command; writes require `allowWrite=true`.       |
| `kirby_command_tasks`   | Start, list, poll or cancel background Kirby commands without terminal output.    |

`kirby_render_page` accepts a configured `language` code, e.g. `{"id":"about","language":"de"}`. It returns the effective `language` (`null` on single-language sites), localized `page.url` and, when available, `page.panelPreviewUrl` for the latest saved page. Panel links require ordinary Panel access and an absolute site URL; configure Kirby's `url` option when the CLI cannot determine the origin. The same argument works over stdio and HTTP: `X-Language` is for Kirby Panel/API requests; `Accept-Language` can inform frontend route detection, but neither selects a CLI tool's render language. `kirby_read_site_content` also returns `languageCodes`, `defaultLanguage`, saved translation presence and the site's own pending edits (any language when omitted).

For dot queries, UUID contexts resolve through Kirby's UUID API. Unknown field methods error; use bracket/member access for unusual names. Kirby TXT decoding normalizes dashes to underscores. Query/eval and generic CLI execution are trusted execution, not a restricted content API. See [configuration](configuration.md#project-options) and [dump storage](configuration.md#dump-storage-and-redaction).

#### File preview

Use [`kirby_preview_file`](native-content.md#preview-one-file-in-chat) to show a file, try an image crop or play media in chat. Use `kirby_view_image` for a bounded image alone.

#### Command tasks

Call `kirby_command_tasks` with `{}` to list recent tasks. MCP Apps hosts load `ui://kirby/command-tasks`. Hosts with app tool calls can start one command per line, refresh the list and cancel running commands. The optional `kirby` prefix is for the UI only. Quotes group arguments containing spaces. There is no shell, stdin, output stream or automatic retry.

The visible dashboard checks for tasks after 5 seconds idle or 1.5 seconds while work is running. It waits for each response before scheduling another check. It pauses when hidden and checks immediately on return. Only list requests repeat. Foreground CLI calls never appear here.

The command bar suggests permitted names from `kirby help` when you can read `kirby://commands`. Press **Tab** to accept a suggestion and **Enter** to run. Suggestions load with the app, so typing and refreshing the list never request completions. The server checks the current command policy on every start. Commands that require write approval show **Confirm** for that run only. Editing the command resets confirmation.

Long commands wrap automatically and scroll after six lines. Paste one command at a time. History shows the command name without its arguments, the local start time and the elapsed time since the server accepted the task. The timer stops when the task finishes, including cancellation. `sampledAtMs` is the server time in Unix milliseconds when it returned the task list.

1. Start once with `{"action":"start","command":"uuid:duplicates"}`. Pass flags as individual strings in `arguments`. Discovery: `kirby://commands` and `kirby://cli/command/{command}`. If the response is lost, list before starting again.
2. Use `{"action":"get","taskId":"…"}` at `task.pollIntervalMs` while `task.status` is `working`. A `completed` command has `result.exitCode`, `result.timedOut` and `result.isError`. A nonzero exit or timeout is a command error. `failed` means the worker could not deliver a result.
3. `{"action":"cancel","taskId":"…"}` requests cancellation. Keep polling until terminal. A command can finish first. Stopping the direct process cannot undo writes or stop independent processes a plugin started.

The usual CLI allowlist applies. Tasks cannot answer prompts, so they exclude `make:*`, `uuid:duplicates --fix`, known interactive installers and `mcp:*` wrappers. Only allow non-interactive custom commands. Use `allowWrite: true` only after approval. Generic CLI execution runs as the server process, without Kirby user impersonation. Restrict it to trusted users. HTTP requires `execution.cli` and `kirby-mcp:execute`, plus `kirby-mcp:write` for write opt-in.

`get` returns the selected task only. Use `list` for history. The dashboard sends the last list revision as `kirby-mcp/revision` with `kirby-mcp/app: true` in request metadata. When the server returns `unchanged: true`, keep the current rows. See the [command dashboard recipe](../kb/scenarios/87-command-dashboard.md).

Workers use the configured PHP CLI (`KIRBY_MCP_PHP_BINARY`), `pcntl_fork` and `posix_setsid`. Use a single host with a private, writable `.kirby-mcp/tasks` directory outside public access. Up to four tasks run concurrently per project. Up to 256 records remain readable for one hour from creation; the next access prunes expired records. Records contain a hashed owner, command name, timing and outcome, never arguments or output. Local stdio clients share one identity per project and host. HTTP separates the validated issuer, client and subject. `timeoutSeconds` defaults to 60, clamped to 5–300 per process including the separate version check.

These are ordinary tool calls. PHP SDK 0.10 does not yet serve the [Tasks extension](https://tasks.extensions.modelcontextprotocol.io/specification/2026-07-28/tasks). Clients should use the actions above rather than `tasks/get` or `tasks/cancel`.

#### Page preview

Successful agent renders include CLI exit and timeout metadata. Pass `debug: true` for raw CLI diagnostics. The app requests structured results without duplicating the markup in text. Both apps accept regular tool results when a host drops custom metadata.

Successful page content reads (tool or resource) and confirmed page content updates include `savedPagePreview` when the role allows rendering. This optional follow-up contains `name: "kirby_render_page"` and `arguments` with the page ID, `noCache: true` and the resolved language code when requested on a multilingual site. Nothing renders automatically. For a visual review, append a known HTML fragment to `arguments.id` and call the tool. Use Panel comparison links for pending edits. See the [inline review recipe](../kb/scenarios/86-inline-page-preview.md) or `kirby://tool-examples`.

MCP Apps hosts can display `kirby_render_page` results in `ui://kirby/page-preview`. This single project-only app receives the page from the tool result. Hosts that support tool calls from the app let you enter a page ID or UUID and optional language and press **Render**. Leave the ID blank for the home page. Each submission calls the same tool with `noCache: true` and a 512 KiB limit. The initial tool call keeps its normal 20,000-byte default. The viewer reports truncated, empty and non-HTML results instead of displaying incomplete markup.

The agent selects the page with the tool's `id` and `language`. Hosts that stream partial tool input can populate the fields while the agent is still composing the call. Only the result displays HTML. The host decides whether a later call opens a new view or reuses one.

For example, to show the German contact section, call `kirby_render_page` with `{"id":"about#contact","language":"de"}`. The preview fills the width the host gives it and scrolls inside a 500 px high frame. A phone or a narrow desktop sidebar may trigger the site's mobile layout. The tool returns markup, not a screenshot, frame dimensions or confirmation that the anchor was visible. To check a particular breakpoint, inspect the page at that width in a browser.

Type a path prefix such as `notes/ch` to see the remaining characters in gray. **Tab** accepts the suggestion, **Escape** dismisses it and **Enter** renders the current value. The app requests up to 100 top-level pages when you first focus the field. It loads child paths when you enter a branch and caches permitted paths until you close or reload the preview. Both previews fetch at most three batches of 100 per listing per edit. For larger collections, keep typing to continue the search. If the host or role disallows listing, enter the path or UUID manually.

Use `about#contact`, `page://YOUR_UUID#contact` or a site URL such as `https://example.com/about#contact` in the field or the tool's `id`. A bare `#contact` in the field uses the current page. The tool resolves only local pages, ignores query strings and never fetches a supplied URL. For a translated site URL, pass the matching `language`. The fragment stays in `page.url` and **Open in browser**. After loading, the preview scrolls to the matching element ID or named anchor. If neither exists, it starts at the top.

The snapshot disables page scripts, forms and navigation. [Configured Kirby origins](configuration.md#page-preview) supply external styles and images. **Open in browser** requests the live page through the host when it supports opening links and the viewer can resolve an HTTP(S) URL.

### Maintain runtime and IDE support

| Tool                         | Purpose                                                                                      |
| ---------------------------- | -------------------------------------------------------------------------------------------- |
| `kirby_runtime_status`       | Check installed runtime wrappers.                                                            |
| `kirby_runtime_install`      | Install project-local runtime CLI commands.                                                  |
| `kirby_cache_clear`          | Clear current-process in-memory caches: static data, config, Composer, roots and tool index. |
| `kirby_ide_helpers_status`   | Check baseline PHPDoc hints and mtime-based generated-helper freshness.                      |
| `kirby_generate_ide_helpers` | Generate regeneratable IDE helper files under `.kirby-mcp/`.                                 |

## Resources and URI templates

Resources are read-only. URL-encode IDs inside URI path parameters (`pages/home` becomes `pages%2Fhome`). Concrete URIs can be read directly; placeholders must be filled first.

### Bundled and online reference

| Resource                                 | Purpose                                                                                            |
| ---------------------------------------- | -------------------------------------------------------------------------------------------------- |
| `kirby://kb`                             | Bundled KB index.                                                                                  |
| `kirby://kb/{path}`                      | KB document relative to `kb/`, without `.md`.                                                      |
| `kirby://glossary`                       | Glossary index.                                                                                    |
| `kirby://glossary/{term}`                | Bundled glossary entry, e.g. `collection`.                                                         |
| `kirby://fields`                         | Panel field-type index.                                                                            |
| `kirby://field/{type}`                   | Official Panel field reference Markdown.                                                           |
| `kirby://sections`                       | Panel section-type index.                                                                          |
| `kirby://section/{type}`                 | Official section reference Markdown.                                                               |
| `kirby://extensions`                     | Plugin-extension index.                                                                            |
| `kirby://extension/{name}`               | Official extension reference, e.g. `commands`.                                                     |
| `kirby://hooks`                          | Hook-name index.                                                                                   |
| `kirby://hook/{name}`                    | Official hook reference; accepts names such as `file.changeName:after` or `file-changename-after`. |
| `kirby://fields/update-schema`           | Bundled field-content guide index.                                                                 |
| `kirby://field/{type}/update-schema`     | Bundled field storage/update guide.                                                                |
| `kirby://blueprints/update-schema`       | Blueprint update-guide index.                                                                      |
| `kirby://blueprint/{type}/update-schema` | Bundled `page`, `file`, `site` or `user` update guide.                                             |
| `kirby://tool-examples`                  | Tool request examples.                                                                             |
| `kirby://susie/{phase}/{step}`           | Bundled easter-egg template.                                                                       |

### Project inspection and content

| Resource                                  | Purpose                                                                              |
| ----------------------------------------- | ------------------------------------------------------------------------------------ |
| `kirby://info`                            | Same project info and optional local blueprint schema hint as `kirby_info`.          |
| `kirby://roots`                           | Resolved roots, respecting the configured host.                                      |
| `kirby://composer`                        | Composer scripts and quality tooling.                                                |
| `kirby://commands`                        | CLI command list parsed from `kirby help`.                                           |
| `kirby://cli/command/{command}`           | Parsed `kirby <command> --help`.                                                     |
| `kirby://config/{option}`                 | Kirby config value by dot path.                                                      |
| `kirby://blueprint/{encodedId}`           | Raw blueprint, e.g. `pages%2Fhome`.                                                  |
| `kirby://page/content/{encodedIdOrUuid}`  | Page content.                                                                        |
| `kirby://file/content/{encodedIdOrUuid}`  | File content/metadata.                                                               |
| `kirby://site/content`                    | Site content (a concrete URI).                                                       |
| `kirby://user/content/{encodedIdOrEmail}` | User content.                                                                        |
| `kirby://uuid/new`                        | New UUID string, respecting the project's `content.uuid` format.                     |
| `kirby://tools`                           | Weighted keyword tool/resource/template index; remote access is permission-filtered. |

For the exact remote authorization mapping, use the [complete capability map](remote.md#complete-capability-map), not the grouping on this page.

## Understand `fieldSchemas`

Raw blueprint inspection (`Kirby\Blueprint\Blueprint::load()`) does not normalize layouts or validate a model-bound blueprint. Content reads use normalized `blueprint()->fields()` and include `fieldSchemas`, retaining display fields for inspection.

- `hasValue: true` identifies Kirby `ValueField` subclasses; `false` identifies display fields; `null` means type resolution was unavailable.
- It is **not** write permission or Kirby's language-dependent `isStorable(language)` decision.
- `pagepicker`, `filepicker` and `userpicker` hold selections; `pagelist` and `filelist` are display-only.
- Update-schema links are included only for value fields with an existing bundled guide. Display/unresolved types omit them even if a similarly named guide exists. Guides remain directly readable through their reference resources.
- Unknown custom fields do not receive invented Panel reference URIs.
- Root blueprint field references use list entries (`- related`), not `related: true`.

Existing built-in sections remain supported by Kirby's automatic conversion and need no immediate rewrite. Prefer canonical fields for new blueprints; custom sections require ports. Section resources remain available for inspection and migration guidance.

## Confirmations and resource links

`kirby_update_*_content`, `kirby_eval`, and `kirby_query_dot` accept explicit `confirm=true`. Clients with MCP elicitation may instead show an inline confirmation and continue on acceptance. Authorization, enablement and confirmation are separate controls.

Modern confirmations bind to the complete operation inputs. Changing inputs on a retry makes the old response stale: the tool returns a safe preview with `confirmationStatus: "stale_input_ignored"` and `retryWithoutInputResponses: true`. Start a fresh call to confirm the changed operation.

Modern tool results with concrete `kirby://` references also include navigable resource links. URI templates remain structured references rather than clickable concrete resources.

## Cache and subscription semantics

Protocol `2026-07-28` clients receive one-hour public cache hints for deployment-static global-profile discovery and bundled KB/reference index reads in either profile. Externally fetched docs and project-specific results remain private and immediately stale. The permission-filtered remote `kirby://tools` index has zero cache TTL. These client hints are separate from the server's configurable [internal TTLs](configuration.md#project-options).

Successful `kirby_update_*_content` writes emit `notifications/resources/updated` for subscribed content resources: `kirby://site/content`, page, file and user content URIs. This is not a general filesystem watcher. HTTP authentication, session and cross-worker delivery limits are covered in [remote streaming](remote.md#sessions-streaming-and-subscriptions).

## Skills catalog

Bundled skills are installed at `vendor/bnomei/kirby-mcp/skills`; copy them to your agent's local skills directory using the [README client instructions](../README.md). Skills guide work; they do not grant tool permissions.

| Skill                               | Task                                                                                                                                            |
| ----------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `kirby-project-tour`                | Inventory roots, blueprints and plugins; recommend next steps.                                                                                  |
| `kirby-content-migration`           | Plan safe content migrations using reads, updates and schemas.                                                                                  |
| `kirby-scaffold-page-type`          | Create a blueprint, template and optional controller/model using project conventions.                                                           |
| `kirby-routing-and-representations` | Routes, redirects and JSON/XML/RSS representations.                                                                                             |
| `kirby-collections-and-navigation`  | Listings, pagination, search, filtering, sorting, grouping and menus.                                                                           |
| `kirby-panel-and-blueprints`        | Panel UX, blueprint design, `extends`, custom areas/fields/sections.                                                                            |
| `kirby-plugin-development`          | Hooks/extensions, KirbyTags, blocks and reusable plugin code.                                                                                   |
| `kirby-headless-api`                | Kirby API, KQL and JSON representations.                                                                                                        |
| `kirby-i18n-workflows`              | Languages, translation keys, localized labels and import/export.                                                                                |
| `surveying-kirby-content`           | [Editorial review queue](../kb/scenarios/85-editorial-attention.md): pending edits, locks, drafts, translations and missing image descriptions. |
| `kirby-security-and-auth`           | Login, roles, permissions, access restrictions and protected downloads.                                                                         |
| `kirby-performance-and-media`       | Caches, CDN/media routing, responsive images and lazy loading.                                                                                  |
| `kirby-debugging-and-tracing`       | Render reproduction, `mcp_dump()` tracing and code-path discovery.                                                                              |
| `kirby-ide-support`                 | Helper freshness and focused PHPDoc/type-hint improvements.                                                                                     |
| `kirby-upgrade-and-maintenance`     | Composer audit, plugin checks and upgrade verification.                                                                                         |
| `kirby-forms-and-frontend-actions`  | Forms, uploads, email and validated frontend page creation.                                                                                     |
| `kirby-deployment`                  | Deploy Kirby, reconcile content and preserve live state across releases.                                                                        |

## Compatibility and reference limits

MCP 6.x requires PHP 8.3+ and stable Kirby 6 for runtime operations. The CMS, Starterkit and Plainkit fixtures use **6.0.4**. Install Kirby separately; see the [quickstart](../README.md#quickstart). Kirby 7+ is unsupported; use MCP `^1.15` for Kirby 5. Projectless reference access does not require the CMS.

Historical note: Starterkit 6.0.0-beta.1 had a case-sensitive `Sortable.min.js` import mismatch. The [6.0.0 Starterkit](https://github.com/getkirby/starterkit/tree/6.0.0/kirby/panel/dist/js) imports and ships lowercase `sortable.min.js`; no file rename is needed.

Online docs and marketplace availability depend on upstream services; a catalog entry does not prove every upstream URL or Kirby 6 plugin listing exists. Bundled implementation recipes are not certified third-party builds. Review compatibility in your project, including external dependencies and authentication integrations; see [remote integration limits](remote.md#troubleshoot-http).
