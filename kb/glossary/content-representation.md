# Content representation (aliases: `.json` templates, “representation template”, `blog.json.php`)

## Meaning

Content representations let you render the **same page** in different formats by adding template variants like `<template>.json.php`, `<template>.txt.php`, etc.

This is commonly used for lightweight project-local JSON endpoints (e.g. “load more” Ajax) or RSS feeds.

## Request a format with Accept

Kirby selects an existing representation from the HTTP `Accept` header at the page's ordinary URL. Use `application/json` for `article.json.php` or `text/markdown` for `article.md.php`. An explicit `.json` or `.md` URL takes precedence over `Accept`; if negotiation finds no match, Kirby renders HTML.

```sh
curl -i -H 'Accept: text/html' https://example.com/blog/article
curl -i -H 'Accept: application/json' https://example.com/blog/article
curl -i -H 'Accept: text/html' https://example.com/blog/article.json
```

Compare body and `Content-Type` at the origin. At a shared cache, warm HTML first, then test the other format; repeat with a cold cache in reverse order. Verify both variants on cache hits and check the final `Vary` headers. If the cache relies on `Vary`, ensure both variants include `Accept` without dropping other values. Test weighted, wildcard or `q=0` headers if clients depend on them. Render-tool `contentType` tests do not exercise HTTP negotiation.

## In prompts (what it usually implies)

- “Add JSON output” usually means: create a `<template>.json.php` template (and optionally a `<template>.json.php` controller).
- “Render `.json`” means: request the representation or render it via tooling with content type `json`.
- “API endpoint” might mean content representation (simple) or Kirby’s API (more formal).

## Variants / aliases

- Representation template: `…/templates/<template>.<type>.php` (e.g. `blog.json.php`)
- Representation controller: `…/controllers/<template>.<type>.php` (e.g. `blog.json.php`)

## Example

```php
// site/templates/blog.json.php
echo json_encode([
    'title' => $page->title()->value(),
    'items' => $page->children()->listed()->pluck('id'),
]);
```

## MCP: Inspect/verify

- Use `kirby_templates_index` / `kirby_controllers_index` to confirm the representation template/controller exists.
- Render the representation with `kirby_render_page` using `contentType: json` to capture output and errors (install runtime commands via `kirby_runtime_install` if prompted).
- If the representation depends on page content, inspect fields via `kirby_read_page_content` first.

## Related terms

- kirby://glossary/template
- kirby://glossary/controller
- kirby://glossary/page
- kirby://glossary/route

## Links

- https://getkirby.com/docs/guide/templates/content-representations
