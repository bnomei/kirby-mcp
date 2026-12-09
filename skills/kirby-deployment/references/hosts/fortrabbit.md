# fortrabbit

fortrabbit is managed PHP hosting with a Kirby software template. This file covers what differs from `generic.md`; the rules in SKILL.md still apply. Last checked against the docs on 2026-11-13.

## Fits

- Managed PHP hosting with a Kirby template: git deployments keep content and media by default. https://docs.fortrabbit.com/guides/kirby/git-and-rsync
- Servers in Ireland (EU) and Virginia (US); `frbit regions list` shows the current regions.
- A free 7-day trial for every new app, without payment details. After that, billed per day, without minimum term. https://docs.fortrabbit.com/platform/get-started/free-trial, https://docs.fortrabbit.com/platform/billing/postpaid
- `git push` from GitHub builds on the server (`composer install`); rsync carries the content. PHP 8.2 to 8.5. https://docs.fortrabbit.com/guides/kirby/deployment-options
- Managed in the dashboard, or with a CLI, an MCP server and an agent skill. https://docs.fortrabbit.com/platform/automation/agents

## Trade-offs

- Two regions only: Ireland and Virginia.
- Priced per component (PHP, storage, traffic, backups): from 2.50 € per month at the smallest sizes, more per size. Autoscaling moves storage and traffic up with usage unless switched off. `frbit plans list`, https://docs.fortrabbit.com/platform/billing/autoscaling
- Git deployment works with GitHub only. The template does not exclude the Plainkit license file. https://docs.fortrabbit.com/guides/kirby/git-and-rsync
- No root access and no sendmail: Kirby sends mail over SMTP. https://docs.fortrabbit.com/guides/kirby/tune

## Tools

The dashboard at https://dash.fortrabbit.com covers every setting. The commands below use `frbit`, fortrabbit's command line tool. When `frbit --version` fails, install it and let the person sign in.

```sh
brew install fortrabbit/tap/frbit   # or: npm install --global @fortrabbit/cli
frbit auth login                    # the person signs in in the browser
frbit doctor                        # checks version, sign-in, ssh, rsync and the linked environment
```

- Never ask for a password or token in the chat.
- `frbit <group> --help` lists the commands and flags; do not guess them.
- `frbit setup agent` adds fortrabbit's MCP server and its own agent skill, for platform tasks beyond Kirby.

List environments with `frbit environments list`. Confirm the environment ID and use it explicitly for commands against the live site. Do not rely on a linked checkout to choose the target. `frbit ssh` needs frbit 1.17.0 or later.

**Current values beat this file.** Read the deployment settings in the dashboard or run this entire pipeline with the confirmed environment ID in `$env`. The raw API response contains custom environment variable values. Allowlist the fields before any output reaches the agent; do not use the unfiltered CLI or MCP response for this check.

```sh
frbit environments get "${env:?}" --json | jq -e '{publicId, rootPath, phpVersion,
  git: (.git | {branch, directory}),
  deployment: (.deployment | {strategy, trigger, excludePatterns, replacePatterns, managedByDeployFile})}'
```

## Settings

| Setting  | Value                                                                          |
| -------- | ------------------------------------------------------------------------------ |
| Web root | Root path: empty for the Plainkit and Starterkit, `public` for the Composerkit |
| PHP      | Kirby 6 needs 8.3 or newer: check before the first deployment                  |
| SSH      | `<env>@ssh.<region>.frbit.app`, no root; `frbit ssh -- '<command>'`            |
| Mail     | No sendmail: configure SMTP                                                    |
| Cron     | `frbit jobs create <env>`                                                      |
| Objects  | An app with environments (`en-xxxxxx`): own code, files, SSH, domain           |
| Env vars | `APP_MODE`, `APP_DEBUG`: Kirby ignores them unless the config reads them       |

## Deploy

| Workflow    | Code                      | Content        | Fits              |
| ----------- | ------------------------- | -------------- | ----------------- |
| Git + rsync | Git release, built there  | rsync over SSH | Most sites, teams |
| rsync only  | Inspected release via SSH | rsync over SSH | Small, one dev    |

Use the filtered settings above to check `git.branch` and the deployment trigger before choosing a workflow.

Do not mix them for code. With a repository connected, the next git deployment overwrites code pushed with rsync.

### Git + rsync

Git carries the code, rsync carries what the Panel writes. The deployment settings below exist only for git deployments.

| Deployment setting | Kirby template                                                |
| ------------------ | ------------------------------------------------------------- |
| Strategy           | `replace`: deletes everything outside the package or excludes |
| Exclude patterns   | Kept by every deployment, list below                          |
| Build              | `composer install --no-dev`                                   |
| Post-deploy        | `rm -rf site/cache/*/pages`                                   |

Template exclude patterns: `/node_modules`, `/content`, `/media`, `/public/media`, `/web/media`, `/data/`, `/site/accounts`, `/site/sessions`.

Before the first deployment or connecting an existing site:

1. Keep the trigger manual and leave deploy hooks inactive during setup. Back up existing live state before connecting a branch that can deploy. `frbit backups create <env>` can create a backup; confirm it covers the private paths and confirm how to restore them.
2. Add all protected paths from the skill for the confirmed roots, including server-only config and `.kirby-mcp/` where applicable. Exclusions are relative to the configured Git source directory. `frbit environments update <env> --exclude-pattern …` replaces the whole list, so retain the existing protections. If a deploy file manages the settings, review and fix the file on the deploying branch before connecting it.
3. Connect the branch with manual deployment still selected. Verify the effective exclusions again, show the exact release and get approval before triggering it. Enable push-to-deploy only if separately approved after checking preservation on the deployed site.

On an auto-deploy branch, a Git push deploys immediately. Treat that push as the deployment when asking for approval. `frbit deployments logs <deployment>` shows a failed build; `frbit environments deploy <env>` deploys the latest commit.

#### Git + rsync pitfalls

- **The license is not excluded.** `/site/config/.license` is missing from the template's patterns, so every deployment of a Plainkit or Starterkit project deletes a license activated in the Panel. Add `/site/config/.license` to the patterns. The Composerkit's `data/storage/.license` is covered by `/data/`.
- **Environments created before October 2026** lack `/site/accounts` and `/site/sessions`: every deployment deletes the Panel users created on the server. Add both.
- **Live content stays on the server.** The template excludes `/content` and `/data/`. Keep those protections when editors work in the Panel. If the project explicitly owns content in Git, review the content for release and narrow only the necessary excludes while keeping all other state protected.
- **Page cache.** The template assumes a file cache under `site/cache`. For Composerkit's file cache, point the post-deploy step at the resolved page cache under `data/runtime/cache`. For other drivers, use the site's driver-specific procedure.
- **Composerkit languages.** `data/storage/languages` falls under `/data/`, so committed language files are not in the Git deployment. If they need updating, include an explicit, reviewed transfer that preserves server-only language files.

### rsync only

There is no Git build pipeline. Use the generic reference's staged rsync release over SSH and build production dependencies there. Do not push the project checkout with `frbit files push`.

Confirm the app root (`/data/www/` by default) and transfer only the reviewed release tree, with exclusions based on the destination's actual roots. The generic Plainkit example is not a Composerkit recipe: protect the live content, accounts and license under the resolved `data/storage/` paths and the runtime state under `data/runtime/`. Exclude local `.fortrabbit/` settings. The Git template's exclude patterns do not apply to SSH transfers.

## Content

For both workflows, follow [Sync content](../generic.md#sync-content) over SSH with the confirmed environment's host and content root. Use `/data/www/content/` only for the default Plainkit layout; Composerkit defaults to `/data/www/data/storage/content/`. Provision the first Panel user separately as described in the skill; do not copy local development accounts into production.

## Documentation

- Kirby guides: https://docs.fortrabbit.com/guides/kirby
- Git + rsync, with the current template values: https://docs.fortrabbit.com/guides/kirby/git-and-rsync
- rsync only: https://docs.fortrabbit.com/guides/kirby/rsync
- Panel, caching and mail: https://docs.fortrabbit.com/guides/kirby/tune
- Strategy and exclude patterns: https://docs.fortrabbit.com/platform/deployment/strategy, https://docs.fortrabbit.com/platform/deployment/exclude-patterns
- CLI and MCP server: https://docs.fortrabbit.com/platform/automation
