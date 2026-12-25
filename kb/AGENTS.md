# Knowledge Base Guidelines

## Mission

Maintain the bundled Markdown knowledge base shipped with Kirby MCP (used by tools like `kirby_search`).

## System

- Shipped KB content is under `kb/`:
  - `kb/glossary/*.md` – short definitions (file name is the term slug).
  - `kb/scenarios/*.md` – longer how-to guides (typically `NN-title.md`; Panel extension scenarios may use `panel-` prefixes).
  - `kb/update-schema/` – content field update schema guidance (storage + payloads) plus blueprint update guides (`blueprint-*.md`).
  - `kb/panel/` – Panel extension development KB (recipes, reference, tooling).
- `kb/` is the curated output for the shipped knowledge base.
- KB resources: use `kirby://kb` to list documents and `kirby://kb/{path}` (no `.md`) to read a file.

## Workflows

- Add a glossary term: `kb/glossary/<term>.md` with a clear H1 + concise body.
- Add a scenario: `kb/scenarios/NN-title.md` (avoid renames once published).
- Keep the editorial survey skill and the read-only filter examples in `scenarios/85-editorial-attention.md` aligned with the runtime search semantics.
- Link visual review steps to `kirby://kb/scenarios%2F86-inline-page-preview`. Use real frontend anchors and distinguish saved pages from pending Panel edits.
- For one attachment or a temporary focal crop, point to `kirby_preview_file` in `kirby://glossary/media`. Distinguish the displayed crop from a saved file edit.
- Link background Kirby commands to `kirby://kb/scenarios%2F87-command-dashboard`. Distinguish opening the dashboard from authorizing a command and monitoring status from retrieving output.
- Add a content field guide: `kb/update-schema/<field>.md` with storage and update details.
- Keep tool references in KB aligned with new MCP capabilities (e.g. query-language helpers).
- Format Markdown: `npm run format` (Prettier).

## Maintenance baseline

- Teach current Kirby behavior directly. Keep Kirby 5 comparisons and the verified baseline in migration guides; qualify versions only when needed for a specific API or tooling instruction. Do not map CMS versions to MCP release lines in task guidance.
- Preserve the v1.15.1 maintenance improvements and published article paths. Keep section resources useful for existing configuration: built-in sections remain supported through automatic conversion. Prefer canonical fields for new work, without implying all older syntax is removed. Label actual Kirby 5 code sketches and link their migration instructions.
- Entry point: `scenarios/83-migrate-kirby-5-to-6.md`. A `pages` section becomes `pagelist`, but a `pages` picker becomes `pagepicker` (likewise files/filelist/filepicker). Built-in sections auto-convert; custom sections require a field-class port.
- Keep its coverage map synchronized with developer-facing release/changelog changes. Put current PHP contracts in `scenarios/84-kirby-6-core-contracts.md`, list and picker configuration in `panel/reference-fields.md`, editor workflows in `panel/reference-editor.md`, and component/request contracts in `panel/reference-runtime.md`. Link to these guides from task-specific recipes instead of repeating them.
- Display fields never receive content update payloads. Schema `hasValue` can be true, false or null; null is unresolved, not writable. Generated update-schema links require `hasValue === true` and an actual guide; unknown/static fields omit links and aliases are not guessed. Direct reference resources remain readable. Blueprint load data is raw; model fields are normalized.
- For release updates, prioritize `docs:` commits and other documentation fixes in `getkirby/getkirby.com`, and stable release notes in `getkirby/kirby`. Compare the guides with tagged CMS source, CLI migration commands with a released `getkirby/cli`, and Panel build instructions with published npm versions. Use runtime checks for storage/payload changes.
- `PLAN.md` files are historical authoring plans, not verified reference material. In particular, the old update-schema seed examples for entries/link are superseded by `entries.md` and `link.md`.

## Guardrails

- No secrets/tokens/private URLs.
- Keep Markdown plain (no binaries); avoid huge files.
- If you rename/move articles, update any tests/tools that reference paths or titles.
