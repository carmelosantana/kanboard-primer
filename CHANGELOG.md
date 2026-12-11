# Changelog

## 1.2.1 — 2026-12-11

- The MCP tool manifest declared an error code it did not list, so McpServer refused Primer's tools.
- More space under the tabs, muted hints and a bordered preview.

## 1.2.0 — 2026-11-30

- Primer's admin settings use Harbor's split layout and a single save bar for the default token budget and delivery log retention. Global docs have their own section.
- Long revision comparisons keep their scrollable fallback in Primer's stylesheet.

## 1.1.0 — 2026-11-29

- **Delivery log.** `contextGet` and MCP `context_read` action `get` record the caller, scope, document revisions, provider hashes, token budget and estimates, timing, and the outcome of live and replay requests. The log stores metadata only and omits document titles, bodies, provider text, and exception messages. Repeat deliveries with the same budget, replay time, outcome and hash increase the count on the latest entry. Primer keeps deliveries for 180 days by default, with an admin setting to keep them indefinitely. Project members, project managers, and app admins can read the log on the task’s **What agents saw** page or the project Context **Deliveries** tab, query it through `contextDeliveries` or the MCP `context_read` action `deliveries`, and download filtered rows as JSONL (up to 10,000 rows, then a truncation line).

## 1.0.0 — 2026-11-27

- **Curated context docs.** A project Context tab lists Markdown docs by layer. The editor has a live preview, a frontmatter form, `[[wikilink]]` autocomplete, revision history with a line diff, and invalidate-with-a-reason. Every save keeps an immutable revision with a SHA-256 hash. App admins keep a global layer in Settings.
- **Scoped bundles.** Docs attach to the suite, a project, a swimlane, a task, or a tag, column or category rule. `contextGet` gathers them global → project → swimlane → task and returns one Markdown bundle: an index of every doc in scope, the `always` tier in full, then `optional` docs in layer shares. Docs are never truncated; a bundle that can't fit fails with `-32001 context_overflow`.
- **Replay.** `as_of` rebuilds a past bundle from revisions, attachments, validity windows and removals. Each task's sidebar previews its bundle with a budget picker and a replay date.
- **Agent notes.** Each user keeps one notes doc per scope through `contextNoteAppend`, with an expected-revision check (`-32002`) and a secret check that refuses the append (`-32003`). Notes appear in bundles as index lines only and are fetched with an "unverified" header. Members promote a notes entry into a curated doc.
- **Read API.** `contextGet`, `contextDocGet`, `contextDocList` (full-text search on each engine) and `contextExport`, all under the caller's project role. Curated docs can't be written over the API. `docs/mcp-tools.json` describes the `context_read` and `context_write` MCP tools for McpServer.
- **Providers and embeds.** Other plugins add live, read-only docs on `primer:providers` and answer `![[type:id@version]]` embeds on `primer:embed`. Failures are isolated and logged by class name only.
- **Export and import.** A project's curated docs export as Markdown files with YAML frontmatter and import back by id or title, reporting unknown attachment names instead of creating them.
