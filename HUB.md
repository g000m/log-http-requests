# Log hub prototype (branch `prototype/log-hub`)

Fork-only prototype. Not on `build`, not released, not for upstream.

The plugin grows from "log WP HTTP API requests" into a small log hub:
it still logs outgoing requests, and it also takes logs from anything over
HTTP, acts on them with rules and webhooks, ships them to aggregators, and
answers questions about them over a REST API and an MCP server.

```
 outgoing WP HTTP API ──► Recorder ──┐                 ┌──► Webhooks (search-triggered, queued, signed)
 (rules: block/mock/                 ├──► wp_lhr_log ──┼──► Forwarders (Loki, Datadog, Better Stack, generic JSON)
  rewrite/mutate/tag)                │   one table     ├──► Read API  /wp-json/lhr/v1/logs, /stats, /rules
 POST /lhr/v1/ingest ────────────────┘                 └──► MCP       /wp-json/lhr/v1/mcp  (+ WP Abilities)
```

## Pieces (`includes/hub/`)

| Class | Job |
|---|---|
| `LHR_Hub` | Loads everything, runs the background worker (`lhr_hub_tick`: WP-Cron every minute, Action Scheduler async if present, or `wp lhr hub run`). |
| `LHR_Recorder` | Replaces the old `start_timer` / `capture_request`. Logs requests other plugins short-circuit (`pre_http_request` at `PHP_INT_MAX`, with the likely culprit from the hook's callbacks). Per-request timers, so nested requests no longer clobber each other. Logs the final response after response rules. |
| `LHR_Context` | Caller (`plugin:slug`, `theme:slug`, `mu-plugin:slug`, `core`) from the stack, context (admin, front, cron, rest, ajax, cli), page path. |
| `LHR_Rules` | One engine for block, mock, rewrite, mutate_request, mutate_response, tag. Match on host, path, URL, method, caller, context (wildcards). Dry run per rule or global. Rules from the Rules tab and the `lhr_rules` filter. WordPress.org hosts are only touched by a rule naming the exact host. Rewrites skip rules on the inner request, so they can't loop. |
| `LHR_Store` | Entry model and repository over `wp_lhr_log` (schema v3 adds source, level, method, status_code, host, caller, context, page, rule_id, rule_action, message, meta). Search, stats, export shape for aggregators. |
| `LHR_Matcher` | Wildcards, and the admin search syntax evaluated in PHP (used by webhook triggers). |
| `LHR_Sources` | Ingest sources: per-source token (stored as an HMAC), per-minute rate limit. |
| `LHR_REST` | `POST /ingest` (token or application password; JSON, list, `{events:[]}` or NDJSON; 100 events, 256 KB, 32 KB meta), `GET /logs`, `/logs/<id>`, `/stats`, `/rules`. |
| `LHR_MCP` | Streamable HTTP MCP endpoint, JSON-RPC: `initialize`, `ping`, `tools/list`, `tools/call`. Read-only tools: `search_logs`, `get_log`, `log_stats`, `list_rules`, `search_syntax`. |
| `LHR_Abilities` | Same tools as WordPress Abilities (`lhr/search-logs`, ...), so the official MCP Adapter can expose them. |
| `LHR_Webhooks` + `LHR_Outbox` | `when` is a search (`status:429`, `rule:block-telemetry`, `source:shop level:error`). Matching on insert in PHP, delivery queued in `wp_lhr_outbox`, HMAC-signed, throttled, retried 1/2/4/8 min. |
| `LHR_Forwarders` + `forwarders/` | Per-forwarder cursor, optional search filter, batch size, backoff. Sinks: `http` (generic JSON, signable), `loki`, `datadog`, `betterstack`. New sinks via `lhr_forwarder_types`. |
| `LHR_Admin` | Log / Rules / Hub tabs. |
| `LHR_CLI` | `wp lhr source|hub|search|rules|mu`. |

## New search terms

`source:` `level:` `host:` (wildcards) `caller:` `context:` `rule:` `action:`
(`blocked`, `mocked`, `rewritten`, `rewrite-target`, `mutated`,
`mutated-response`, `tagged`, `dry-run`, `short-circuited`, `hub`) `msg:`.
`status:` and `method:` now use indexed columns, with the old JSON match as a
fallback for rows logged before schema v3.

## Safety choices

- Hub deliveries use `wp_safe_remote_post()` (no private addresses unless
  allowed by filter), are flagged internal, logged as `action:hub`, and never
  trigger rules, webhooks or forwarding.
- Ingest tokens shown once, stored as HMAC with the auth salt, options not
  autoloaded. Forwarder tokens and webhook secrets show as `__keep__` in the
  admin.
- Read API, MCP and abilities need `manage_options` (filter
  `lhr_read_capability`); MCP is read-only. Rule header values that look like
  secrets are redacted in `/rules` and `list_rules`.
- Forwarders send summaries by default; request and response bodies only with
  `"bodies": true`.
- A rule must have at least one match condition.

## Stubbed or left out

- Rules, forwarders and webhooks are edited as JSON on the admin tabs (with
  validation), not with forms.
- MCP: JSON responses only (no SSE stream), no sessions, no OAuth discovery;
  auth is an application password.
- Rate limiting is a fixed one-minute window in transients (single server).
- No retention setting beyond the existing `lhr_expiration_days` filter
  (default 1 day), which also covers ingested events. The outbox is not
  pruned yet.
- No tests beyond the demo harness in `dev/hub-demo/`.

## Cloudflare path

The table, the export shape and the forwarder contract are the seams:

1. Put a Worker in front of `/wp-json/lhr/v1/ingest` for edge rate limits and
   auth, forwarding accepted events to WordPress (or straight to step 2).
2. Point the `http` forwarder at a Worker that writes to D1 or R2 and fans out
   to aggregators with Queues, so WordPress only does one POST per batch.
3. Serve the read API and MCP from the Worker over D1, with the same search
   syntax, leaving WordPress as the capture point and admin UI.

## Next steps worth doing

1. Rule and webhook forms, and a "test this rule" box using `wp lhr rules test` logic.
2. Retention per source, outbox pruning, and a cap on table size.
3. Webhook payload templates (Slack, Discord) and per-webhook filters on fields.
4. MCP over SSE and OAuth, or rely on the MCP Adapter via abilities.
5. Split the upstream-friendly parts (short-circuit logging, caller column,
   `&#038;` fix, nested timer fix) into their own `fix/*` and `feature/*` branches.
