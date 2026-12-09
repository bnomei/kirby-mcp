# VPS or shared hosting

For a server reached over SSH or SFTP, without a hosting platform in between. Resolve the roots first; examples use an existing Plainkit site with live Panel edits.

## Requirements

- PHP version and extensions as listed in Kirby's requirements, the same major PHP version locally and on the server.
- The web root points at the folder with `index.php`: the project root for the Plainkit and Starterkit, `public/` for the Composerkit.
- Enforce [Kirby's web-server rules](https://getkirby.com/docs/guide/quickstart#web-server-configuration) before the site is reachable. On Apache that means shipping `.htaccess` and confirming the server honors it. Keep private roots and dotfiles outside the served tree or deny them explicitly. Check every domain that maps to the project.
- Grant PHP write access only where needed, including the resolved content, accounts, sessions, cache and license paths. Keep credentials and writable state private.

## Deploy the code with rsync

Create a fresh release directory outside the checkout from an approved commit or explicit file list. Review the staged files, including dotfiles, and remove any private or server-owned paths. The exclusions below are a second check, not a release manifest. Replace them with the resolved equivalents and extend them for server-specific configuration and plugin state.

```sh
rsync -ricz --dry-run \
  --exclude=.git --exclude='.env*' --exclude=/.kirby-mcp \
  --exclude=/content --exclude=/media \
  --exclude=/site/accounts --exclude=/site/sessions --exclude=/site/cache \
  --exclude=/site/config/.license \
  "${release_dir:?}/" user@example.com:/var/www/example.com/
```

- Confirm `$release_dir` names the inspected staging directory, then run the preview. If it skips any required files, stop and revise the release plan. Apply it only after approval, changing only `--dry-run`. Do not add `--delete`. For an explicitly requested cleanup, back up the destination and preview and approve the exact cleanup separately.
- Build dependencies with `composer install --no-dev` in the staged release on compatible PHP, or in a private release directory on the server before making it live. Do not upload the working copy's `vendor/`.
- For SFTP, use the same inspected release and compare the file list against the target before approval. Upload only the approved files; do not mirror, delete or fall back to plain FTP.

## Sync content

Confirm the server content root. Keep backups in an owner-only directory outside checkout, release and web roots. Take the final snapshot with live writes paused when preparing a push. Set `$snapshot_dir` to a new, empty directory under that private directory and `$transfer_dir` to a separate private directory holding only reconciled content changes, with paths relative to the content root. Treat both commands as previews:

```sh
# Pull into the private snapshot, never the working copy.
(umask 077; rsync -ricz --dry-run --exclude=_changes --exclude=.lock \
  user@example.com:/var/www/example.com/content/ "${snapshot_dir:?}/")

# Push only the reconciled files, with no deletions.
rsync -ricz --dry-run --exclude=_changes --exclude=.lock \
  "${transfer_dir:?}/" user@example.com:/var/www/example.com/content/
```

After the pull preview, save the snapshot and reconcile it with a private copy of the local content. Push only after reviewing the exact changes and getting approval. Keep writers paused until verification; stop and take a fresh snapshot if the target changed. With SFTP, compare against the snapshot to produce the same file-level preview and transfer only the approved files.

## Release-based tools

Configure shared directories and shared files outside the release tree before the first release. With Deployer, put live content, accounts and other persistent directories in `shared_dirs`; put the license file and any server-only config files in `shared_files`. Before migrating an existing site, back up and seed the shared paths from the live site while writes are paused. Verify private permissions and links before switching the document root. Keep the previous release available for rollback.

## After a deployment

Clear only the page cache at the confirmed server cache path. Open the site, check existing content and a Panel login, and confirm private paths are blocked over HTTP on every mapped domain.

## Documentation

- Kirby requirements: https://getkirby.com/docs/guide/quickstart#requirements
- Kirby roots: https://getkirby.com/docs/reference/system/roots
- Multi-environment config: https://getkirby.com/docs/guide/configuration#multi-environment-setup
- Git deployment with Dokku: https://getkirby.com/docs/cookbook/development-deployment/git-based-deployment-with-dokku
- Deployer shared files and directories: https://deployer.org/docs/8.x/recipe/deploy/shared
