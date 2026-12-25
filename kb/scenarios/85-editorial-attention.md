# Scenario: What needs my attention? An editorial review queue

An editor opening Kirby on Monday needs to know which edits to review, which images need descriptions, which translations to start and which drafts remain unpublished. The bundled `surveying-kirby-content` skill uses these read-only calls; the same queries work without installing the skill.

## Start with scope

Call `kirby_init`. Its `coreSecurity` entry uses the same core update check as the Panel. For `security-update` or `security-upgrade`, flag the affected installation. Include Kirby’s recommended version and link when available; if the feed did not name a target, say so. A routine release is not a security finding. `disabled` or `unavailable` means **not checked**, not “secure.” This does not check plugins or install updates.

Read `kirby_read_site_content` for `languageCodes`, `defaultLanguage` and the site's own `pendingChanges`. An empty language list means single-language: omit `language` even for pending edits and metadata checks. In a multilingual site, omitting `language` searches edits in **any** language, but text, titles and missing metadata use the default language. To survey only German, pass `"language":"de"` explicitly.

Omit `parent` for the whole site. For files of `news` and its descendants, pass `{"parent":{"type":"page","id":"news"},"recursive":true}`. For pages this finds descendants, not the parent itself. File templates and page templates are separate; don't pass a page template to the file finder to scope its attachments.

## Four independent questions

| Editorial question                       | Tool and example arguments                                                                                                                               | What a match means                                                                                                                                                                                                                                                |
| ---------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| What changed?                            | `kirby_find_pages` and `kirby_find_files`: `{"hasUnsavedChanges":true}`; also inspect the site record.                                                   | One model, one or more pending versions. Each `pendingChanges` entry gives its language, compared field names, modification time, native lock state and Panel review link when available. A file's edits are not counted as changes to its page.                  |
| Which images need an alt-text review?    | `kirby_find_files`: `{"type":"image","missingField":"alt","language":"de"}`                                                                              | The blueprint declares this field and its value is empty in the pending version if present, otherwise the saved version. A pending fix does not create another assignment. A template without the field is outside this check, not evidence of accessible output. |
| Which translations haven't been started? | Both finders: `{"language":"de","hasTranslation":false,"hasUnsavedChanges":false}`. For the site use `kirby_read_site_content` with `{"language":"de"}`. | Neither a saved German translation nor a pending German edit exists. A fallback title is not a translation. For **all** missing saved translations, omit `hasUnsavedChanges`; the total then includes work already in progress.                                   |
| What is still a draft?                   | `kirby_find_pages`: `{"status":"draft"}`                                                                                                                 | Page status is independent of edit and language state. A listed page can have pending changes; a draft can have none. A draft may be intentional.                                                                                                                 |

## Hand the work back to the editor

Opening a form can leave a changes version containing only a lock. It belongs in the coordination queue, but `changedFields` is empty. The metadata check uses the saved value in this case, just as the Panel does.

For example, if `news/opening` has pending German changes to `title` but no saved German translation, report **review the German title**, not **start translating**. If `lockedByOther` is true, Kirby currently considers the model locked by another account, possibly in another language. A lock is not an authorship record and its expiry does not discard edits. `modified` is the pending version's timestamp, not a deadline. `changedFields` compares stored keys and values, excluding lock and UUID; it does not assess the prose or indicate that a translation is ready.

Use the returned `panelUrl`: pages and the site can open Compare versions; files and models without previews open their edit form. A missing link does not invalidate a match. `kirby_render_page` with `language` renders the latest **saved** page, not the pending version. Rendering does not establish that the selected language has its own content.

If the editor wants to see one item in context, [show the saved page inline](kirby://kb/scenarios%2F86-inline-page-preview) using the selected page’s `id` and language. Append a known HTML fragment to focus the relevant section. Keep the queue itself text-only.

Report counts for the scope actually inspected. Counts are per model, not per language-version; a draft with changes may appear in two queues. `total` counts all matches, while `items` is one page. A role restriction, missing runtime or failed tool call is not a clean bill of health.

Related: `kirby://kb/panel/reference-editor` for comparing versions, `kirby://kb/scenarios/72-filter-by-language` for fallback, and `kirby://kb/scenarios/75-update-file-metadata` for a separately requested metadata update.
