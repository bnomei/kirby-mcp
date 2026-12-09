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
  --exclude=/site/config/.license --exclude=/site/languages \
  "${release_dir:?}/" user@example.com:/var/www/example.com/
```

- The example protects Panel-edited language files. Omit the `languages` exclusion if Git owns those files.
- Confirm `$release_dir` names the inspected staging directory, then run the preview. If it skips any required files, stop and revise the release plan. Apply it only after approval, changing only `--dry-run`. Do not add `--delete`. For an explicitly requested cleanup, back up the destination and preview and approve the exact cleanup separately.
- Build dependencies with `composer install --no-dev` in the staged release on compatible PHP, or in a private release directory on the server before making it live. Do not upload the working copy's `vendor/`.
- For SFTP, use the same inspected release and compare the file list against the target before approval. Upload only the approved files; do not mirror, delete or fall back to plain FTP.

## Sync content

### Pull server edits into the local project

Resolve both filesystem content roots independently. Set `remote_content` to the confirmed SSH source (e.g. `user@example.com:/var/www/example.com/content`) and `local_content` to the existing absolute local content directory (`content/` for Plainkit, `data/storage/content/` for Composerkit, or a custom root). Confirm the local project is private and suitable for live content, including draft pages and original uploads. Use this recipe for regular Kirby files and directories; stop for symlinks, nested private stores or custom storage that needs its own transfer plan.

1. Pause local writers until verification. Set `private_dir` to an owner-only directory outside both content roots, the checkout, releases and web roots. Back up the **local** tree, including dotfiles, `_changes` and `.lock`, with no sync exclusions. Stop if the backup fails or cannot be restored.

   ```sh
   backup_dir=$(mktemp -d "${private_dir:?}/kirby-pull.XXXXXXXX") &&
     tar -cf "${backup_dir:?}/content.tar" -C "${local_content:?}" .
   ```

2. Keep the source stable through preview and apply: use a read-only server snapshot or coordinate a pause of all content writers. For SFTP or host download tools, download from that stable source into a new private directory, then set `remote_content` to the downloaded directory containing the page folders. Preview against the actual local project:

   ```sh
   rsync -ricz --dry-run --exclude=_changes --exclude=.lock \
     "${remote_content:?}/" "${local_content:?}/"
   ```

3. Show the source, local destination and itemized additions and overwrites. Resolve conflicting local edits, including pending Panel edits, before applying. Compare the two path lists separately: a no-delete preview omits local-only paths. If the server moved `1_news/` to `_drafts/news/`, leaving both folders would give Kirby two copies of the page. Stop for such moves or file/directory collisions and reconcile them separately; never silently add `--delete`.
4. After approval, run the same command **without `--dry-run`**. The trailing slash copies the contents into the project: server `1_news/default.txt` becomes local `content/1_news/default.txt` in Plainkit. Nothing is written back to the server. If either tree changes before applying, repeat the preview and approval; renew the backup if the local tree changed.
5. Verify the pages, drafts and uploads in local Kirby. Keep the backup path for rollback. If rollback is needed, pause local writes, preserve the failed tree privately, and restore `content.tar` into an empty directory at the resolved local content root. Extracting over the failed tree would leave newly downloaded files behind.

### Push reconciled edits to the server

Back up the full live destination privately before overwriting it. With live writers paused, pull a fresh private comparison copy and reconcile it with local content. For moves, renames and status changes, use Kirby's page actions or plan the move separately: pushing `_drafts/news/` alone leaves the old `1_news/` public. Put only the agreed file additions and updates in a separate private `transfer_dir`, relative to the content root. Preview the push:

```sh
rsync -ricz --dry-run --exclude=_changes --exclude=.lock \
  "${transfer_dir:?}/" user@example.com:/var/www/example.com/content/
```

Use the confirmed server root in place of the example. Push only after reviewing the exact changes and getting approval. Keep writers paused until verification; stop and take a fresh snapshot if the target changed. With SFTP, compare against the snapshot to produce the same file-level preview and transfer only the approved files. A local pull never authorizes a push.

## Release-based tools

Configure shared directories and shared files outside the release tree before the first release. With Deployer, put live content, accounts and other persistent directories in `shared_dirs`; put the license file and any server-only config files in `shared_files`. Before migrating an existing site, back up and seed the shared paths from the live site while writes are paused. Verify private permissions and links before switching the document root. Keep the previous release available for rollback.

## After a deployment

If page caching is active, clear only this site's page cache using its configured driver. Open the site, check existing content and a Panel login, and confirm private paths are blocked over HTTP on every mapped domain.

## Documentation

- Kirby requirements: https://getkirby.com/docs/guide/quickstart#requirements
- Kirby roots: https://getkirby.com/docs/reference/system/roots
- Multi-environment config: https://getkirby.com/docs/guide/configuration#multi-environment-setup
- Git deployment with Dokku: https://getkirby.com/docs/cookbook/development-deployment/git-based-deployment-with-dokku
- Deployer shared files and directories: https://deployer.org/docs/8.x/recipe/deploy/shared
