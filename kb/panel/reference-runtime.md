# Panel component and request contracts

Use Vue 3 components and the Panel's own Vue instance. These contracts complement `kirby://kb/panel/reference-fields`, `kirby://kb/panel/reference-areas` and `kirby://kb/panel/tooling-kirbyup`.

## Model IDs and previews

Picker fields exchange UUIDs/IDs with their backend and dialogs, not full display objects. Image/gallery/video block previews likewise receive file UUIDs. Resolve preview data when needed:

```js
const file = await this.$helper.items('items/files', 'file://abc');
const pages = await this.$helper.items('items/pages', ['page://a', 'page://b']);
```

IDs here are placeholders; supply actual authorized model IDs. Calls in the same tick are batched and list results follow requested order. Handle missing/inaccessible models without deleting their stored references. `k-image-frame` accepts a file ID/UUID via `file`; use ratio/cover settings for previews. Its images load lazily by default; set `:lazy="false"` for immediately visible images.

When a selected model no longer exists, the [model picker](https://github.com/getkirby/kirby/blob/6.0.0/src/Form/Field/ModelPickerField.php) keeps the stored ID in both form and storage values and returns a missing-item placeholder. Let the editor remove or replace it deliberately.

`k-collection`/`k-items` selection events pass an array of selected IDs. Keep the parent's selected list as IDs; do not treat the payload as a single item object. `k-item` supports `selected` and `selectmode`.

## Components and presentation

- Use `k-dropdown` and `align-x`, `k-state-dialog`, `k-state-drawer`, `k-tag`, `k-tags` and `k-tags-field-preview`.
- Use `k-model-picker-dialog` or `k-page-picker-dialog` for model picking. Use `k-model-form` for model forms, not section components.
- Supply `k-panel-menu` props explicitly and model-view props at the top level. `k-structure-drawer` expects boolean `prev`/`next`.
- Use toggles when a resettable choice is needed; radio inputs do not support `reset`.
- Use `k-text :text="value"` for text, and `v-safe-html` for intentionally trusted markup. `k-box` slot data contains `text`, not a separate `html` flag. `$helper.string.sanitizeHTML()` is asynchronous; await it before using the result. Trust wrappers do not sanitize.
- `k-table` is responsive by default; set `responsive: false` only when implementing your own narrow-width behavior. `k-progress` wraps its progress element in a label; list items contain `.k-item-box`.
- The icon sprite lives at `$panel.urls.icons`; hand-written SVG references need that URL plus the fragment. Prefer registered icons through core components.
- Target `.k-pagepicker-field`, `.k-filepicker-field`, `.k-userpicker-field` and current display-field classes. Detect overlays with `:has(.k-overlay[open])`.

## Requests, errors and areas

Use `window.panelState`, `X-Panel` headers and unprefixed response keys for Panel state integrations. `$panel.urls.panel` gives the Panel URL. Throw backend exceptions for failures; do not bury errors in a nested state object. `panel.notification.error()` receives errors, and request-error dialogs can show structured details.

Prefer `panel.get()`, `panel.post()` or `panel.request()` for Panel routes. They send the CSRF token; custom `fetch()` calls to dialogs, drawers, dropdowns, searches and request routes must include `X-CSRF: window.panel.system.csrf`. For third-party URLs use `panel.request(url, { external: true })` to omit Panel headers.

Use `panel.act()` to handle `message`, `event`, `redirect` and `reload` in a response to a custom request:

```js
await window.panel.act(await window.panel.post('shop/sync'));
```

Dialog and drawer submit handlers can return `reload: false` in the response to skip reloading the view.

Set an area definition to `false` to remove a core search, dialog, drawer, dropdown, request or view:

```php
Kirby::plugin('example/no-file-search', [
    'areas' => [
        'site' => ['searches' => ['files' => false]],
    ],
]);
```

Removing UI routes does not revoke underlying API permissions. Keep authorization checks in the owning backend operation.

Use controller `factory()`/`load()` for core route reuse. View-related behavior belongs on `ModelViewController` (`breadcrumb`, `buttons`, `prev`, `next`, `props`, `versions`, `load`), not Panel model adapters. UI namespaces are singular `Kirby\Panel\Ui\Button` and `FilePreview`; HTTP response classes live under `Kirby\Panel\Response`. `$kirby->panel()->areas()` returns an `Areas` collection, not an array.

## List endpoints and plugin assets

Use the `field` query parameter in blueprint API requests, `endpoints.field` for field endpoints and `field.loaded` for list loading events. Open the `create` dialog belonging to the `pagelist` field.

Plugin assets are separate modules/stylesheets at hashed per-plugin URLs. `Plugins::css()` and `js()` expose asset URLs. Top-level module variables are private to the plugin; share code with imports or explicit interfaces.

Use Panel CSS tokens such as `--color-red-600`, `--panel-color-back`, `--color-text-dimmed` and `--text-sm`. Check overrides against actual DOM and styles. For ports, see `kirby://kb/panel/compat-k5-k6-migration`.

## Sources

- https://getkirby.com/releases/6/changelog#breaking-changes__panel
- https://getkirby.com/releases/6/migration/plugin-developers/vue-3
- https://getkirby.com/releases/6/migration/plugin-developers/panel-backend
