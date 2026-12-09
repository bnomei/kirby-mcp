# Scenario: Migrate Kirby 5 to Kirby 6

## Baseline and scope

The migration target is **Kirby CMS 6.0.0**, the stable release also used by Starterkit and Plainkit 6.0.0. Rehearse on a disposable copy and keep the old site recoverable. Use the tagged source when online documentation differs from your installed version.

Preserve content and published URLs. Renaming a blueprint field's **type** is not renaming its content key, and converting a display section is not a content migration.

## Prepare a recoverable test copy

1. Back up content, accounts, configuration, plugins and the Composer lockfile. Keep secrets out of logs. Verify restoration before bulk writes.
2. First update the legacy site to a patched Kirby 5 release and resolve deprecations. Inventory every plugin, especially Panel plugins and custom auth.
3. The 6.0.0 Composer manifest accepts PHP 8.3, 8.4, 8.5 and 8.6. Verify required extensions: `ctype`, `curl`, `dom`, `filter`, `hash`, `iconv`, `json`, `libxml`, `mbstring`, `openssl`, `SimpleXML`. Audit YAML before editors use the upgraded copy (see below). For the stable 6.x line, run `composer require getkirby/cms:"^6.0" --with-all-dependencies`; check the resolved CMS version and review the lockfile diff.
4. Inspect `kirby://info`, `kirby://roots`, plugin inventory and runtime status. Do not infer the CMS version from the MCP version.
5. Enable debug only on the test copy; exercise templates, routes, Panel views, content saves, uploads and login with representative roles and languages.
6. Do not sync content saved on the Kirby 6 test copy back to a live Kirby 5 site. Serialized YAML can differ; rolling back dependencies does not roll back content writes.

## Convert blueprint types by their meaning

| Kirby 5 legacy definition | Kirby 6 replacement            | Content value?                     |
| ------------------------- | ------------------------------ | ---------------------------------- |
| `pages` **section**       | `pagelist` field               | No                                 |
| `files` **section**       | `filelist` field               | No                                 |
| `info` / `stats` section  | `info` / `stats` field         | No                                 |
| `fields` section wrapper  | Unwrap its fields              | Depends on each field              |
| `pages` **picker field**  | `pagepicker`                   | Yes, selected page references      |
| `files` **picker field**  | `filepicker`                   | Yes, selected file references      |
| `users` **picker field**  | `userpicker`                   | Yes, selected user references      |
| Custom plugin section     | Port to a `DisplayField` class | No, unless deliberately redesigned |

Existing built-in sections remain supported through automatic conversion when Kirby 6 loads a blueprint; they do not need an immediate rewrite. **Custom sections do not auto-convert.** Deprecated picker aliases still resolve, but use canonical picker names in new code. Never mechanically replace every `pages` or `files` type with a list.

When rewriting, replace section layout entries with fields, unwrap `fields` sections and replace section `headline` with `label`. Remove the obsolete `rawvalues` workaround. All names now share a case-insensitive namespace: a section called `Gallery` and a stored field called `gallery` collide. Rename the display entry first to avoid an unnecessary stored-content migration.

Use `blueprints` on `pagelist`, `blueprint` on `filelist` and `uploads.blueprint` on `filepicker`. Saving a model or changing its template no longer clears existing content keys that match non-value fields. If you relied on that cleanup, remove only the reviewed keys explicitly.

Presets (`preset: page`, `preset: pages`, `preset: files`) are removed and silently ignored. Write the fields explicitly. Root-level field definitions can be referenced from tabs and columns:

```yaml
title: Blog
fields:
  intro:
    type: textarea
  articles:
    type: pagelist
    label: Articles
    blueprints: article
  cover:
    type: filepicker
    max: 1
tabs:
  content:
    columns:
      - width: 2/3
        fields:
          - intro
          - articles
      - width: 1/3
        fields:
          - cover
```

`articles` displays child pages; it is not a value to send to `kirby_update_page_content`. `cover` stores references. See `kirby://field/filepicker/update-schema` and `kirby://kb/panel/reference-fields`. The new `buttons` display field provides Panel actions; it does not store content either.

## Option fields and YAML

For `checkboxes`, `color`, `multiselect`, `radio`, `select`, `tags` and `toggles`, replace legacy `options: query`/`options: api` plus separate configuration with configuration **inside** `options`:

```yaml
category:
  type: select
  options:
    type: query
    query: site.find('categories').children
    text: '{{ page.title }}'
    value: '{{ page.slug }}'
country:
  type: select
  options:
    type: api
    url: https://example.com/countries.json
    text: '{{ item.name }}'
    value: '{{ item.code }}'
```

The query-string shorthand `options: site.children` still works. Picker candidate `query` settings are a different API; do not move those mechanically. Option fields now preserve invalid values instead of silently dropping them on save. Validate explicitly and decide how to map removed options. Color options use `value: text`, e.g. `"#ff0000": Red`.

Symfony YAML replaces Spyc as default. Use `true`/`false`, not `yes`/`no`/`on`/`off` (now strings); quote dates to prevent timestamp conversion. Quote scalars beginning with `@`, `%`, backticks, `[` or `{`; use single quotes for regex backslashes. Fix duplicate keys and tab indentation.

Kirby CLI **2.1.0** ships `kirby migrate:to:symfony-yaml`. This is a Kirby CLI command, not an MCP tool. Check that `kirby` lists the command; an older project-local CLI does not provide it. Use a separately installed CLI 2.1.0 or newer for the migration instead of forcing a dependency upgrade in the site. Work on a backed-up copy before anyone saves content in the Panel:

1. Run `kirby migrate:to:symfony-yaml --dry-run` on Kirby 5 or 6. It compares parsers for blueprints and serialized YAML fields across model versions and languages; it does not write conversions.
2. Fix blueprint issues by hand. Review reported plugin fields and fields missing from blueprints separately: the command does not convert them. With the deprecated `'yaml.handler' => 'spyc'` fallback active, the command only reports issues.
3. Switch to Symfony YAML (the Kirby 6 default). Before editors resume, run `kirby migrate:to:symfony-yaml` and confirm conversion of the reported core YAML fields. Inspect the content diff, repeat the dry run and verify representative values by reading them back.

## Queries, templates and PHP

- Remove `query.runner`: Kirby 6 always uses the new runner. Inspect actual content keys: TXT decoding normalizes `My-field:` to `my_field`, accessed with `page.content.get("my_field")`; `-` in query expressions is subtraction. Quoting a key does not reverse storage-key normalization. Unknown field methods now throw instead of returning the field unchanged. Test query results as well as syntax.
- Use `Kirby\Blueprint\Blueprint` and related blueprint classes. `Blueprint::factory($page, 'pages/article')` takes the model first. `tabs()` returns a `Tabs` collection; `tab()` returns a `Tab` object. Replace removed `section()`/`sections()` with `field()`/`fields()`.
- `Blueprint::load()` data is raw; model `$page->blueprint()->fields()` data is normalized and includes display fields. MCP `fieldSchemas` retain them with `hasValue: false`; `true` means a value field and `null` means unresolved/static, not permission to write. Generated update-schema links require `hasValue === true` and an actual bundled guide; unknown/static fields omit links too. Direct reference resources remain readable, but their availability does not establish writability.
- Forms use named arguments, `fill()`/`submit()`, `toFormValues()` and `toStoredValues()`, not removed props-array constructors or `data()`/`content()` methods.
- Replace deprecated model permissions checks with `$page->guards()->isAvailable('update')`; execution checks use `ensureExecutable()`. **Role permission configuration and `$role->permissions()` are not this deprecated model API** and remain relevant.
- Use named arguments for Kirby exceptions instead of a single options array. Custom validators cannot override core validator names.
- Reserve `push()`, `endpush()` and `stack()` for template stacks; reserve `$slot` and `$slots` in template data. Replace the removed video KirbyTag `style` option with a CSS class.
- Audit plugins for removed content/lock methods (`readContent()`, `writeContent()`, `isLocked()`), array reads from `inventory()`, direct lazy-collection data access and custom cache drivers. See `kirby://kb/scenarios/84-kirby-6-core-contracts` for current APIs. Remove obsolete Kirby 3/4 `.lock` files from content and version control.
- Keep explicit representation URLs for clients that must still work against Kirby 5. On the upgraded site, verify header negotiation through HTTP, including shared cache hits if applicable.

## Panel plugins, authentication and editors

Follow `kirby://kb/panel/compat-k5-k6-migration` for PHP field classes, Vue 3, ESM, trusted HTML and Panel controllers. Rebuilding JavaScript alone does not port array-based PHP fields or custom sections.

- Remove `panel.vue.compiler`. Favicon arrays use per-icon `rel` and `href`, not the old keyed `url` notation. Check custom CSS for renamed field classes and removed variables.
- Tell editors to log in again after the switch. Old login cookies are rejected, and in-flight challenges must restart. Check their browser against the [Panel browser targets](https://github.com/getkirby/kirby/blob/6.0.0/panel/.browserslistrc) (including Chrome/Edge 124+, Firefox 125+ and Safari 17.5+).
- Replace `login2fa()` with `$kirby->auth()->authenticate('password', $email, $password)`. Inspect the returned `$status` with `$status->state()` or `$status->is(Kirby\Auth\State::Pending)` and complete a pending step with `verifyChallenge()`. Password-only `login()` cannot complete 2FA.
- Update built-in password, code and reset forms and API Basic Auth clients to use email addresses, not user IDs or UUIDs. Ordinary user lookup still accepts those identifiers.
- Users can opt into 2FA even when it is not globally required. Basic Auth cannot complete a second factor; use an appropriately scoped dedicated API user rather than weakening an editor's account.
- Passkeys require HTTPS (except localhost), are host-bound and need `webauthn` in the relevant configured methods/challenges. Staging credentials do not transfer automatically to a production hostname.
- Port custom challenges to `Kirby\Auth\Challenge`; the old Panel `login` extension is removed. Replace `user.changeTotp` hooks with `user.changeSecret` hooks.
- `$kirby->session()` remains the normal API. Handler integrations use `$kirby->sessions()`, `find($token)` and `Sessions::factory()`, not `sessionHandler()`, `get()` or direct construction.
- Show editors the account Security drawer, live editor preview, unsaved-field indicators and invalid-option/date messages. Verify a save/reload preserves intended values, including previously invalid ones.

## Acceptance checklist

- No duplicate blueprint names, ignored presets or custom-section error boxes.
- Lists render without content writes; picker selections survive save/reload. Test upload blueprint/destination and allowed and excluded moves.
- Serialized dates, booleans, nested fields and references round-trip on a sample in each language.
- Plugins load without console errors; field input, dialogs, drawers, API routes and authorization work for allowed and denied roles.
- Frontend login handles success, pending challenge, failure, logout and expired sessions; editors can recover access.
- Representative templates, query results and content representations match the expected output from the old site.

## Coverage map for current development

Use the release overview and migration guides for the upgrade sequence, and the following references for specific contracts:

| Topic                                                          | Canonical guidance                                                                                                           |
| -------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------- |
| Fields, list/upload rules, root references, options and YAML   | `kirby://kb/panel/reference-fields`, `kirby://glossary/blueprint`, `kirby://glossary/yaml`                                   |
| Picker storage and display exclusion                           | `kirby://field/pagepicker/update-schema`, `kirby://field/filepicker/update-schema`, `kirby://field/userpicker/update-schema` |
| Query operators, escaping and lazy branches                    | `kirby://glossary/query-language`                                                                                            |
| Template stacks, content negotiation and redirects             | `kirby://glossary/template`, `kirby://glossary/content-representation`, `kirby://kb/scenarios/13-custom-routes`              |
| PHP types, field methods, storage, HTTP and sessions           | `kirby://kb/scenarios/84-kirby-6-core-contracts`, `kirby://glossary/field-method`                                            |
| Guards and role permissions                                    | `kirby://glossary/permissions`                                                                                               |
| Auth policy, passkeys, pending challenges and recovery         | `kirby://kb/scenarios/43-user-registration-and-login`                                                                        |
| Live editor, date input, picker feedback, statuses and buttons | `kirby://kb/panel/reference-editor`, `kirby://glossary/status`                                                               |
| Vue components, ID previews, requests, CSRF and responses      | `kirby://kb/panel/reference-runtime`                                                                                         |
| Plugin build, PHP field/auth classes and controller ports      | `kirby://kb/panel/compat-k5-k6-migration`                                                                                    |

The advanced embed, SVG, map and barcode articles now describe Kirby 6 implementation contracts instead of copyable Vue 2 sketches. They are recipes, not certified third-party plugin builds. This coverage includes developer-facing features and breaking contracts; the upstream changelog remains the source for every internal refactor and cosmetic fix. Documentation/link checks do not prove every integration runs.

## Authoritative sources

- https://getkirby.com/releases/6
- https://getkirby.com/releases/6/changelog
- https://getkirby.com/releases/6/more-details
- https://getkirby.com/releases/6/blueprints
- https://getkirby.com/releases/6/migration/site-developers
- https://getkirby.com/releases/6/migration/plugin-developers
- https://getkirby.com/releases/6/migration/editors
- https://github.com/getkirby/kirby/tree/6.0.0
- https://github.com/getkirby/cli/blob/2.1.0/src/CLI/Commands/Migrate/To/SymfonyYaml.php
