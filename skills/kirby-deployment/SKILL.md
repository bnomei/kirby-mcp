---
name: kirby-deployment
description: Deploys a Kirby site and keeps Panel content, accounts and the license safe across deployments (git, rsync or a hosting platform, content sync, per-domain config, Panel setup on a new server). Use when deploying Kirby, choosing a host for it, moving it to a new host, or syncing content between local and a server.
---

# Kirby Deployment

Use Kirby 6 conventions. Keep code deployment separate from live content and persistent state. Resolve the local and server paths independently before preparing a transfer or configuring a release.

## Quick start

- Resolve the target and the roots, decide where content is edited, then follow the host's reference file. Stop before a write if the target, protected paths or rollback are uncertain.

## KB entry points

- `kirby://glossary/roots`
- `kirby://glossary/content`
- `kirby://glossary/media`
- `kirby://glossary/cache`

## Required inputs

- The host, exact environment or SSH destination and project path, and any branch or hook that can deploy to it. If there is no host, see "No host yet".
- Where editors change content: locally and committed, or in the Panel on the server.
- Whether the server already has content, accounts, a license, private configuration or other writable state that must survive.

## Keep persistent state out of code releases

Use `kirby:kirby_roots` for the inspected project. It does not establish the remote paths; verify the target's actual roots and document roots separately. Custom roots can move any of these paths.

| Root        | Plainkit, Starterkit   | Composerkit                         | Treatment                                                      |
| ----------- | ---------------------- | ----------------------------------- | -------------------------------------------------------------- |
| `content`   | `content/`             | `data/storage/content/`             | Protect when edited live; ship only reviewed Git-owned content |
| `_changes`  | `content/**/_changes/` | `data/storage/content/**/_changes/` | Preserve live copies; exclude from code and normal sync        |
| `media`     | `media/`               | `public/media/`                     | Exclude; Kirby regenerates it                                  |
| `accounts`  | `site/accounts/`       | `data/storage/accounts/`            | Protect; provision separately                                  |
| `languages` | `site/languages/`      | `data/storage/languages/`           | Protect Panel-edited translations; deploy Git-owned files      |
| `sessions`  | `site/sessions/`       | `data/runtime/sessions/`            | Protect; never content-sync                                    |
| `cache`     | `site/cache/`          | `data/runtime/cache/`               | Exclude; clear only the page cache after deploy                |
| `license`   | `site/config/.license` | `data/storage/.license`             | Protect; provision separately                                  |

Also protect server-only config, secrets (including `.env`), plugin data, and `.kirby-mcp/` when using remote MCP. Its OAuth state is private and must survive deployments. Keep credentials and live snapshots out of Git, release packages, and command output. Build and inspect a release from approved inputs; a `.gitignore` entry does not exclude files from a filesystem upload.

On an existing target, obtain a private, restorable backup of state the operation could overwrite or delete. Confirm what the backup covers and how to restore it. Verify preservation rules before enabling any trigger that can deploy, and check the effective settings before each replacing deployment.

## Host reference

Load the matching `references/hosts/<host>.md` when it exists. Read [the generic reference](references/generic.md) for other hosts and for shared rsync, SFTP and release-based procedures.

### No host yet

When the user asks where to host, read only the `## Fits` and `## Trade-offs` sections of each file in `references/hosts/`. List the hosts side by side with those facts and their links, ask what matters to the user (budget, data location, server maintenance, deployment workflow), and let the user decide. Do not rank the hosts or pick one.

- Kirby 6 needs PHP 8.3 or newer; check it for every host.
- Any other host with PHP and SSH or SFTP works too, with `references/generic.md`.

## Per-domain config

- Keep shared options in `site/config/config.php`; put server-only options in `site/config/config.<domain>.php`, which Kirby loads on that domain only.
- Turn `debug` off on public servers. Read secrets from server environment variables without printing their values.
- Keep private directories and dotfiles outside all document roots or explicitly deny direct web access. Verify those denials for every mapped domain before opening the site to the public. Follow [Kirby's web-server rules](https://getkirby.com/docs/guide/quickstart#web-server-configuration); nginx and Caddy ignore `.htaccess`.
- Create the initial administrator privately. If using `panel.install`, restrict HTTP access to the entire setup site first, let the owner create the account, then turn installation off and verify it is disabled before removing the restriction. Never enable the installer on an unrestricted host.

## Content sync

- For a server-to-local sync, back up the entire local content root privately, preview the pull against that same root, then apply only the approved changes there. For inspection alone, download to a new private directory and leave the project untouched. Follow [Sync content](references/generic.md#sync-content) for both directions.
- For a push, pause Panel and background writes before taking the final server snapshot. Keep them paused through reconciliation, the exact dry run, approval, transfer and verification. If writes cannot be paused or the target changes, stop and prepare a fresh plan.
- Transfer only the agreed files under the resolved content root. Exclude `_changes` and `.lock` from normal sync, but keep unsaved edits in the private recovery backup. Do not mirror or delete by default. A requested delete needs its own recovery backup and an approved preview that includes the exact deletions.
- Uploads travel with `content/`: Kirby stores each original file next to its page's text file, e.g. `content/blog/post/photo.jpg` with its metadata in `photo.jpg.txt`.
- Leave `media/` out of the sync. Kirby regenerates thumbs and public copies on the destination.
- Migrate accounts and the license only as a separate approved operation to the confirmed destination. Never overwrite an existing account store with development accounts.

## Cache after a deployment

- After a code deployment, clear the page cache if active, unless the host already did it. For the file driver, use the site's resolved page-cache directory. For other drivers, confirm the clear affects only this site's page cache; do not flush a shared store.
- `kirby:kirby_cache_clear` only clears caches of the MCP process. It does not touch `site/cache` on any server.

## Common pitfalls

- Excluding `site/accounts` but not `site/config/.license`: the license activated in the Panel disappears with the next replacing deployment.
- Committing `content/` and editing in the Panel on the server: the next deployment overwrites the Panel edits, or the git copy drifts.
- Hardcoding Plainkit paths in a Composerkit or custom-roots project.
- Uploading a local `vendor/` built with another PHP version than the server's.
- With `bnomei/kirby-mcp` in `require-dev`, `composer install --no-dev` leaves the copied adapter inactive. Kirby can still serve the site. To serve MCP too, [install the package as a production dependency](https://github.com/bnomei/kirby-mcp/blob/main/docs/install/remote.md).

## Workflow

1. Call `kirby:kirby_init` and `kirby:kirby_roots` for the local project. Verify the target, effective roots, document roots and host deployment settings. On the target, confirm debug is off, whether page caching is active and which driver it uses. Read only those settings; the full cache configuration can contain credentials.
2. Prepare the release or reconciled content transfer and identify the protected data, backup and rollback. Keep automatic deployments disabled during initial configuration on existing environments.
3. Show the exact destination and itemized dry run, including any overwrites and deletions. If the platform cannot dry-run a release, show the reviewed commit and file list, effective preservation rules and expected changes. Get approval before deploying, enabling triggers, modifying live configuration or transferring into an existing tree. Any change to the approved scope, target or operation requires a new preview and approval.
4. Execute the approved operation. Sync content only if separately requested and approved; code deployment alone does not authorize a content push.
5. After a code deploy, check the page cache as described above. Verify the site, existing content, private-path blocks and a Panel login before resuming editor writes or removing setup restrictions.
