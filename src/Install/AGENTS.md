# Runtime Installation Guidelines

## Mission

Install/update Kirby runtime command wrappers and the copied Kirby plugin adapter into a host project without surprising edits.

## System

- `RuntimeCommandsInstaller` copies this package’s `commands/` directory into the host commands root
  (default `site/commands`, or discovered via `KirbyRootsInspector`).
- It also copies the thin `plugin/index.php` adapter and static `index.js`/`index.css` Panel assets and generates its `composer.json` in the resolved
  plugins root (`site/plugins/kirby-mcp` by default). Never symlink or copy library/dependency code there.
- The adapter skips registration when the implementation class cannot autoload, so a local-only `--no-dev` deployment can still boot Kirby.
- Installed files should stay thin proxies to `Bnomei\\KirbyMcp\\Mcp\\Commands\\*::definition()`.

## Workflows

- When adding/removing a runtime command, update both:
  - `src/Mcp/Commands/<Command>.php`
  - `commands/mcp/...` template path (maps to the `mcp:*` CLI command name)
- Content commands now include `mcp:site:*`, `mcp:file:*`, and `mcp:user:*`; keep install/update tests in sync when adding new ones.
- Verify install/update behavior with integration tests (install + command availability).

## Guardrails

- Keep installs idempotent: respect `force=false` and only overwrite when explicitly requested.
- Only write inside the resolved commands and plugins roots; don’t touch unrelated project files from this layer.
- Write command templates atomically (temp file + rename) to avoid partial/corrupted installs.
- Templates must be safe to copy verbatim (no absolute paths, no env-specific logic).
