# Scenario: Show a saved page or scroll to a section with an inline MCP Apps preview

When someone asks “Show me where that changed” or wants to discuss a layout, call `kirby_render_page` for the page they are reviewing. In an MCP Apps host this can put the page directly in the conversation. For a list, field value or audit, answer the question without rendering every page.

## Pick the page and version

- If you already know the path or `page://` UUID, pass it directly as `id`. Omit `id` for the home page. No preliminary read is required.
- After `kirby_read_page_content`, `kirby://page/content/{encodedIdOrUuid}` or a successful `kirby_update_page_content`, reuse `savedPagePreview.arguments` when present. The ID is ready for the tool, without resource URI encoding. Keep `noCache: true` and use the arguments as returned: Kirby resolves `current` and `default` to language codes and omits `language` on single-language sites.
- From `kirby_find_pages` or `kirby_list_children`, choose the relevant item's `id` or `pathId`. If the user wants a specific translation, pass its configured language code. Omit `language` on single-language sites.
- A render shows the saved frontend. A proposed update has not been saved. For pending Panel changes, use the returned `pendingChanges[].panelUrl` when available. Never save or publish just to get a preview.

## Focus the part under discussion

For “Show me the German contact section”, check the template or rendered HTML for the actual target. If it contains `id="contact"` or `<a name="contact">`, call `kirby_render_page` with:

```json
{ "id": "about#contact", "language": "de", "noCache": true }
```

Append the fragment to the page identifier, including a UUID if used. A field name, block UUID or heading is not automatically an HTML ID. If the target is unknown, show the page without a fragment. A missing target leaves the preview at the top. On a one-pager, target the page containing the section, not a child that redirects.

## Discuss the result

Check `ok` and `truncated` before describing the result. If needed, retry with `maxChars: 524288`. Only complete HTML displays inline. Give the user a concrete question about the change, such as “Does the new contact heading fit above the form?” If the host lacks an inline viewer, summarize the result and share `page.url` when accessible.

The user can switch pages in supporting hosts. If their next request is ambiguous, ask for the current path and language. The result contains markup, not their screen or scroll position. A narrow chat pane can trigger the mobile layout. Use a browser for interactive behavior, exact breakpoints or visual verification.
