# Media (aliases: `media/`, `$file->mediaUrl()`, “thumbs folder”)

## Meaning

Kirby’s `media` folder contains generated, cacheable runtime files like image thumbs and other file versions. In a default setup, thumbs are stored under `/media` and grouped into hashed subfolders.

If your project uses thumbnails heavily, the media folder is often where “where did all this disk usage come from?” investigations end up.

## In prompts (what it usually implies)

- “Show me this photo as a cover” → find the attachment with `kirby_list_files` or `kirby_find_files`, then call `kirby_preview_file` with its path ID or `file://` UUID. For example, use `{"id":"notes/chasing-waterfalls/waterfall.jpg","ratio":"16:9"}`. Omit `ratio` to show the full image. Kirby uses the saved focus or center. Pass `"focus":"30% 75%"` to try another focal point without saving it. The app shows the crop; the agent gets an uncropped JPEG and crop coordinates. Use the Panel to edit the file.
- “Play this clip” → use the same preview tool with the attachment ID. Playback requires a browser-accessible, allowed media origin. PDFs and other documents show metadata only.
- “Clear thumbnails” often means clearing parts of the `media` folder (or running a CLI clear command).
- “Pre-generate thumbs and deploy them” means ensuring consistent hashing across environments (often via `content.salt`).
- “Why are thumb URLs different between envs?” is often the same hashing/salt issue.

## Variants / aliases

- Configurable root: `media` (see kirby://glossary/roots)
- Related methods:
  - `$file->mediaUrl()`, `$file->mediaRoot()`
  - `$page->mediaUrl()`, `$page->mediaRoot()`
- Hashing is influenced by `$kirby->contentToken()` and (when set) `content.salt`

## Security

Set `content.salt` and `cookie.key` to distinct, long cryptographically random secrets instead of relying on defaults. Kirby 5.4.4 added system-view warnings for default values. The salt protects preview/media URL tokens; it is not merely a deployment hashing preference. Keep these secrets out of source control and logs, and do not treat an unguessable media URL as a substitute for authorization on protected downloads.

## Example

```php
<?php if ($image = $page->image()): ?>
  <a href="<?= $image->mediaUrl() ?>"><?= $image->filename() ?></a>
<?php endif ?>
```

## MCP: Inspect/verify

- Use `kirby_roots` to locate the resolved `media` root (it may be customized).
- Inspect thumb-related config via `kirby://config/thumbs` and `kirby://config/content.salt`.
- Discover project-specific maintenance commands via `kirby://commands`. To let the user run one or follow an approved background job, use the [command dashboard](kirby://kb/scenarios%2F87-command-dashboard). Choose `kirby_run_cli_command` when you need output.

## Related terms

- kirby://glossary/thumb
- kirby://glossary/cache
- kirby://glossary/option
- kirby://glossary/roots

## Links

- https://getkirby.com/docs/guide/files/resize-images-on-the-fly
- https://getkirby.com/docs/reference/system/options/thumbs
- https://getkirby.com/docs/reference/system/options/content#salt-for-drafts-and-media-files
- https://getkirby.com/docs/reference/system/options/cookie
- https://github.com/getkirby/kirby/releases/tag/5.4.4
