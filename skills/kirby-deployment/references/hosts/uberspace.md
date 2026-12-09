# Uberspace

Uberspace is shared hosting run from the shell. This file follows Uberspace 8 and covers what differs from `generic.md`; the rules in SKILL.md still apply. Last checked against the docs on 2026-11-13.

## Fits

- Shared hosting run from the shell: Uberspace runs the server, the account is set up over SSH. https://u8manual.uberspace.de/basics_ssh/
- The manual does not say where the servers are.
- The first month is free, without payment details. After that, prepaid and pay what you want: 6, 9 or 12 € per month, cancellable every month. https://u8manual.uberspace.de/billing_general/
- Deploys with rsync or SFTP; Composer runs on the server. PHP 8.3 to 8.5. https://u8manual.uberspace.de/lang_php/
- Kirby runs on Apache with its own `.htaccess`. Uberspace's Kirby guide covers Uberspace 7 only. https://lab.uberspace.de/guide_kirby/

## Trade-offs

- 10 GB storage, up to 100 GB at 3 € per 10 GB. Above 110 % writes are blocked, so Panel uploads fail. https://u8manual.uberspace.de/basics_resources/
- 1500 MiB RAM and 300 % CPU per account, on a shared host. https://u8manual.uberspace.de/basics_resources/
- No deploy pipeline: builds run locally or over SSH.

## Tools

- A web interface for the account and domains; no local CLI. Everything else runs over SSH.
- On the server, the `uberspace` command sets the PHP version and adds domains: `uberspace tool php version set 8.4`, `uberspace web domain list`.

## Settings

| Setting  | Value                                                                                           |
| -------- | ----------------------------------------------------------------------------------------------- |
| Web root | `/var/www/virtual/<user>/html`, shared by all domains unless split                              |
| PHP      | `uberspace tool php version set 8.4`; own `.ini` files in `~/.config/php/`                      |
| SSH      | `<user>@<host>.uberspace.de`; ask the user for the account and server names                     |
| Mail     | SMTP at `<host>.uberspace.de`, port 465, login with the full address                            |
| Cron     | `crontab -e`                                                                                    |
| Rights   | Preserve `0750` on `/var/www/virtual/<user>`; adjust permissions only where the site needs them |

## Deploy

Follow `generic.md`. List the domains with `uberspace web domain list` and resolve their document roots before planning a transfer. Each domain starts with a symlink to `html`. Leave shared `html` untouched when deploying for one domain; use its [separate document root](https://u8manual.uberspace.de/web_documentroot/#additional-documentroots) at `/var/www/virtual/<user>/<domain>`.

- **Plainkit, Starterkit:** deploy into the confirmed domain root. Use `html` only if every domain that resolves to it is in the approved plan.
- **Composerkit:** stage the complete site before changing any domain root. Keep the private project under `/var/www/virtual/<user>/` but outside every document root, not under `/home`. For a separate domain root, stage only Composerkit's public files there. In its `index.php`, point the Composer autoloader and `$base` at the confirmed private project, and keep the Kirby `index` root at `__DIR__`. The stock entry point assumes the private project is one level above it. https://github.com/getkirby/composerkit/blob/6.0.1/public/index.php
- **Permissions:** if needed, set only the directories and files Apache needs to read to `0755` and `0644` respectively. Keep private paths restricted even when they sit below a Plainkit or Starterkit document root. Never recursively change permissions on `/var/www/virtual/<user>`; its `0750` mode protects against access by other local users.
- **Cutover:** verify the staged site and its permissions first. Get approval for the exact switch of the intended domain to its populated document root and for the rollback. Preserve the previous directory or record the exact symlink target and how to restore it. Switch the intended domain to the prepared directory on the same filesystem, not to an empty directory. Check the intended domain and any domains still using `html`; restore the previous mapping if validation fails. Empty the page cache as in `generic.md`.

## Content

Sync with rsync as in `generic.md`, using the resolved content root on `<user>@<host>.uberspace.de`. Do not assume `html/content/` belongs to the intended domain or contains Composerkit's content.

## Documentation

- Uberspace 8 manual: https://u8manual.uberspace.de/
- Document root: https://u8manual.uberspace.de/web_documentroot/
- Domains: https://u8manual.uberspace.de/web_domains/
- Mail: https://u8manual.uberspace.de/mail_access/
- Cron: https://u8manual.uberspace.de/services_cron/
- Uberspace 7 Kirby guide: https://lab.uberspace.de/guide_kirby/
