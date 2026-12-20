# Architecture

This describes Dibs as it actually exists today, not a proposal. For the product pitch and
quick start, see [`README.md`](../README.md); for the full MCP/CLI agent contract, see
[`agent-interface.md`](agent-interface.md).

## Temporary tasks

`issues.is_temporary` is an immutable creation-time flag. Temporary records remain local and discoverable, but are excluded from durable counts. They are hard-deleted on completion or deletion, with no restore; associated issue content and receipts are removed. A permanent parent may receive the completion summary as a normal comment, and permanent incoming link sources receive a consumed notice. Both use the ordinary local-first comment/mirror path. Temporary parents accept only temporary children, all children must be consumed before their parent, and dependencies involving temporary issues are forbidden. See [the agent interface](agent-interface.md#temporary-tasks) for the client contract.

## Stack

Laravel 13, Livewire 4 class-based single-file components, PHP 8.5, SQLite, Tailwind 4, Flux
UI. Docker Compose for local development (`docker/setup.sh`). Livewire components and Artisan
commands delegate business logic to typed Actions in `app/Actions/`, shared by the web UI and
the MCP/CLI agent surface — no business logic lives in a Blade component, console command, or
queue handler.

## Sync authority

**Local SQLite is authoritative. GitHub Issues/Projects are an asynchronous, mostly-read-only
mirror**. A write commits to SQLite immediately as the confirmed result
and enqueues a GitHub push rather than calling the GitHub API inline; the browser and every MCP
tool read SQLite only and never call GitHub directly.

There are no inbound webhooks and no scheduled freshness polling. The only path for GitHub → local data is a manual pull
(`scripts/github-pull`, `php artisan todo:sync`), used for initial import, disaster recovery,
and bringing a second instance in sync. It refuses to run while the push queue holds
pending, failed or needs-attention rows (`SyncGitHub`, the one entry point for the command, the script
and the top-bar refresh), because the pull replaces issue and comment text with GitHub's; drain or
resolve the queue first.

**Local-only mode.** Mirroring is optional. Whether writes are mirrored is decided from the
database, not from each process's environment: they are once a repository has been imported (a
`repositories` row with `is_local = false`, `App\Support\GitHubMirror::mirrored()`, one small
uncached query per call). Long-lived processes such as stdio MCP servers read `.env` once at boot,
so an environment check would leave sessions started before the switch writing local-only, their
edits never queued and liable to be overwritten by the next import. `DIBS_GITHUB_OWNER` and
`DIBS_GITHUB_REPO` (`GitHubMirror::enabled()`) only say which repository to import and whether a
process may contact GitHub (import, Refresh, the push-queue drain, which also need `GITHUB_TOKEN`).
With nothing imported and both blank, the instance is local-only. `ResolveActiveRepository` (the one place `CreateTodoIssue`, `UpdateTodoIssue` and
`CreateLabel` get "the repository" from) returns a single local `repositories` row
(`is_local = true`, `github_node_id`/`full_name` set to the sentinel `GitHubRepository::LOCAL_IDENTITY`,
`local`, which no real GitHub node id or `owner/name` can equal). It creates the row on first use with
`createOrFirst`, so repeated or concurrent calls always yield one row. `EnqueueGitHubPush` queues
nothing and returns `null`, `todo:push:drain` exits successfully without draining, `SyncGitHub` refuses
with a `GitHubSyncException`, and the UI hides **Refresh from GitHub**. Once a repository is imported,
`ResolveActiveRepository` returns it (`GitHubMirror::importedRepository()`) in every process, even one
whose GitHub variables are blank, and `EnqueueGitHubPush` queues. A process whose variables name a
repository that is not imported yet refuses, with a `TodoValidationException` telling you to run the
import, exactly the writes that resolve a repository through `ResolveActiveRepository`: creating a
task (`CreateTodoIssue`, so `todo_create` and the capture form), creating a label (`CreateLabel`)
and the UI edit form (`UpdateTodoIssue`), rather than writing to a local or older repository.
Everything that does not (`ReviseTodoIssue`/`todo_update`, comments, close/complete, reopen, claims)
is accepted and written locally before the import; `EnqueueGitHubPush` queues nothing until a
repository is imported, and the first import's `QueueLocalRecordsForGitHub` queues it all. `ResolveActiveRepository::local()`
itself refuses on an instance that already has an imported repository, so tasks are never split
across two repositories.

**Switching to GitHub.** The first `ApplyGitHubSnapshot` on an instance with a local row and no row
for the remote repository's node id adopts the local row: it is updated in place to the remote
identity (`is_local = false`), so every local issue, label and comment stays attached to the same
`repository_id`. Local labels whose names match remote ones are reconciled onto them by the
existing name match. Inside the same transaction, `QueueLocalRecordsForGitHub` then queues, for every
still-unpushed available record, the same pushes the original writes would have queued:
`create_label`, `create_issue`, `add_issue_labels`, `set_issue_parent` (only to a parent that is
itself queued), `close_issue` with its `stateReason`, and `create_comment`. A failed import rolls
back with the rest of the snapshot, so the instance stays local-only. Later imports find the row by
node id and never requeue anything. The import's "retire records GitHub no longer has" updates skip
rows with a null `github_node_id`, because a `whereNotIn` over an empty list would otherwise match
every row, including unpushed local-first records, when the remote repository has none of that kind
yet.

Identity: local integer primary keys plus a unique GitHub node ID on every mirrored entity.
Issue numbers are only unique within a repository; titles and field names are mutable and are
never used as identity.

## Schema

Grouped by purpose; see `database/migrations/` for exact columns and constraints, which change
more often than this document should try to track.

**GitHub mirror** (`repositories`, `projects`, `issues`, `project_fields`,
`project_field_options`, `project_items`, `labels`, `issue_label`, `comments`) — the read model
described above. `github_node_id` is nullable on `issues`, `labels`, `project_items`, and
`comments` specifically to allow local-first creation before a row has been pushed to GitHub
and gotten a real node ID back. `repositories.is_local` marks the local-only repository row (see
"Local-only mode" above). It is a plain added column rather than a nullable `github_node_id`,
because changing a column makes SQLite rebuild `repositories`, which `issues` and `labels`
reference with `ON DELETE CASCADE`. An issue can belong to multiple GitHub Projects even though the
normal convention is one primary Project; unexpected multiple memberships are preserved, not
collapsed. Status/Group/Priority/Planned/Due/Repeat live on `project_items`, not `issues`,
because those fields are Project-specific. `project_fields.semantic_key` maps a Project's own
field IDs to the meanings the app understands (status/group/priority/planned/due/repeat) so a
renamed GitHub field doesn't silently break the mapping.

`issue_links` (`from_issue_id`, `to_issue_id`, nullable `to_comment_id`, unique on the triple; all three cascade on delete) is local-only: explicit links between records, with the target's kind read from its labels rather than stored. Because NULLs are distinct in a unique index, `SyncIssueLinks` also checks for an existing issue-level link before inserting. It is part of the workspace archive.

Plan steps keep `issues.done_when`, `issues.evidence` and `issues.files_likely` (nullable text; an empty one falls back to the matching `Done-when:`/`Evidence:`/`Files likely:` body line, `App\Support\StepTemplate`) and `step_blockers` (`issue_id`, `blocked_by_issue_id`, unique pair, both cascade on delete): blocked-by edges between sibling steps, written only through `SyncStepFields`, which refuses self, cross-plan and cyclic edges. `delivered_rules` (`agent_name`, `rule_issue_id`, `revision`, unique per agent name and rule) records which rule revisions each agent identity has already received in a work order (`DescribeWorkOrder`); it is runtime state, not exported. Fields, edges and deliveries are local-only, never pushed to GitHub. The step fields and `step_blockers` are part of the workspace archive.

`issues.owner` (nullable string) is free text naming who is responsible for an issue, separate from a claim, which binds to a host process. It is written only through `SetTodoOwner` (spaces trimmed, blank clears, control characters, invalid UTF-8 and more than 100 characters refused, each change recorded in `change_logs`), never pushed to GitHub, does not bump `revision`, and is part of the workspace archive (format version 6).

`comments.kind` is nullable and only ever `null` or `Comment::KIND_CLOSING`; a closing-note comment is
an ordinary comment for GitHub's purposes (the `kind` column is local-only bookkeeping so the app can
find and highlight it). `CloseTodoIssue` creates one via `CreateClosingComment` when an issue is closed
with a note, never for an issue that was already closed. `comments.references` (nullable JSON, a list
of strings such as commit or PR references) is local-only structured data for the UI/`todo_show` to
render next to the note — it is not folded into the GitHub-pushed comment body. `comments.result` (nullable JSON) is
the same kind of local-only data: the completion evidence (`commit`, `tests`, `docs`, `done_when_held`)
an agent passed to `todo_complete`, checked by the completion guards (`docs/agent-interface.md`).

`issues.state_reason` (`CloseTodoIssue::REASONS`: `COMPLETED`, `NOT_PLANNED`, GitHub's own
`IssueClosedStateReason` values) is set locally on close and sent to GitHub as the `close_issue` push's
`stateReason` mutation variable; GitHub's echoed value then overwrites it, same as every other push
confirmation.

`issues.closed_at` is stamped by `CloseTodoIssue` (kept if closed again), cleared on reopen, and
overwritten by GitHub's own `closedAt` from the close confirmation and from every sync (the snapshot
query fetches it). The task list shows "Closed <date>" for a closed row (`closed_at`, falling back to
`remote_updated_at` for issues closed before the column existed) and "Modified <date>"
(`remote_updated_at`, falling back to `updated_at`) for an open one, in `config('dibs.timezone')`;
`updated_at` alone isn't used because every sync bumps it. The Deleted view shows when each task was
deleted.

Reopening (`ReopenTodoIssue`, the workspace detail panel's Reopen icon and the Reopen button beside Add comment, `todo_reopen`) sets `state` back to
`OPEN` and clears `state_reason`, and enqueues a `reopen_issue` push (GitHub's `reopenIssue` mutation).
Nothing is deleted: earlier closing comments stay in the thread, and the highlighted closing block
disappears because `closing` is only derived while the issue is `CLOSED`.

The workspace detail panel (`resources/views/partials/issue-detail.blade.php`) surfaces the current
close as a highlighted block above the comment thread — reason, rendered note, and reference chips —
built by `GetIssueDetails`'s own `closing` derivation (the same shape as `DescribeTodoIssue`'s, kept
separate since one renders markdown/formats dates for the UI and the other returns raw ISO8601 for
MCP). The comment box's red "Close" button (open issues only, with a confirm) calls
`closeWithComment(reason)` on the workspace component with reason `COMPLETED`, using the same
textarea as an ordinary comment for the note (`NOT_PLANNED` remains supported by the method and by
`todo_complete`, but no button offers it); the header "Mark done" icon still closes with no reason
or note. On a closed task the same spot shows "Reopen". The
current closing comment is excluded from the plain thread list so it isn't shown twice; an earlier
closing comment from a prior close/reopen cycle still appears there as ordinary history.

Label names are stored lowercase with single spaces (`App\Support\LabelName`). The import lowercases a remote label and queues a `rename_label` push so GitHub converges on the local spelling; `php artisan labels:normalize` (dry run unless `--apply`) does the same for labels already stored with capitals. `CreateLabel` is the standalone "new label, not attached to any task" write the Manage labels popup uses — unlike `ResolveLabels` (which reuses an existing same-named label when resolving an issue's own labels), a duplicate name here is a validation error, since the point of this one is a brand new label.

**`sync_states`** — one row per mirrored resource, tracking last successful/attempted sync and
the last error, read by the manual-pull path only; it drives no scheduled behavior.

**`github_push_queue`** — the durable outbound queue described below: `operation`, `target_type`
+ `target_id`, a JSON `payload`, `status` (pending/failed/needs_attention/pushed), `attempts`,
`last_error`, `next_attempt_at` (when a backing-off row is next due), `unconfirmed_create` (see
below), and a unique `idempotency_key`.

**`agent_sessions` / `task_claims`** — local worker identity and expiring task claims. A claim
may carry `paths` (JSON list of absolute files/directories the work will touch), used only to warn about overlapping live claims (`FindClaimPathOverlaps`). A claim
binds to the caller's real OS process (host, pid, process start time verified via
`/proc/<pid>/stat`) rather than a self-reported session string, plus a server-issued capability
token (`capability_token_hash`, SHA-256; the plaintext is returned once, at claim time, and
never stored). `is_verified_live` is false when the PID/start-time couldn't be independently
confirmed (cross-namespace caller, unreadable `/proc`) — the claim still succeeds but is flagged
as weaker assurance rather than silently trusted. Only the `app` container (MCP server and CLI) has
the host PID namespace; the `web` container runs with `DIBS_PROCESS_LIVENESS=false`, where a
liveness re-check reports unknown (null), never dead. The `app` container's main process,
`dibs:claims:watch`, re-checks every live claim on an interval and writes `liveness_alive` and
`liveness_checked_at` on `task_claims` (via `RecordClaimLiveness`), so the web UI can show the last
result until it goes stale. Those two columns are display-only; takeover and heartbeat always check
`/proc` directly. Full contract in `agent-interface.md`.

**`mcp_write_receipts`** — backs the idempotency-key mechanism every MCP write tool can use
(`ResolveIdempotentWrite`): a repeated call with the same key returns the original result
instead of repeating the write. The receipt lookup, the write and the receipt insert run in one
`DB::transaction` (the write Action's own transaction becomes a savepoint), so a write never
commits without its receipt and a failure leaves neither. Two concurrent calls with the same key
can't both commit: the loser hits the unique `idempotency_key` (or SQLite's "database is locked",
which the transaction retries), rolls back its write and returns the winner's result. A unique
violation that leaves no receipt for the key came from the write itself (e.g. two concurrent
creates of the same new label name), not from the key, and is rethrown unchanged. A key
already used for a different kind of write (`subject_type`, e.g. a comment key reused for a
create) is rejected with a `TodoValidationException`.

**`todo_capture_requests` / `capture_settings`** — schema for the natural-language capture
feature (an LLM structures free text into a draft task via the host capture bridge, see
`capture-bridge.md`). The bridge mechanism is built and verified; the Dibs-side feature that
uses these tables (capture UI, settings/opt-in) is not yet built.

Not built as separate tables: `research`/`lesson`/`decision` records, or organizational
parents — these are ordinary issues classified by label (`research`, `lesson`, `decision`,
`parent`), not distinct schema.

## Push queue and write model

Every write Action (`CreateTodoIssue`, `ReviseTodoIssue`, `ReviseTodoComment`,
`CreateTodoComment`, `CompleteTodoTask`, `ClaimTaskForAgent`, and their UI-facing equivalents)
follows the same shape: one short `DB::transaction()` per intent that writes SQLite as the
confirmed result, then calls `EnqueueGitHubPush` to durably record the outbound operation (a
no-op on a local-only instance). No Action calls the GitHub API inline.

`DrainGitHubPushQueue` (`app/Actions/DrainGitHubPushQueue.php`) delivers queued rows to GitHub
independently of the write that created them, one GraphQL/REST call per row, always *outside*
any DB transaction (a network call never holds a SQLite write lock). Operations run in a fixed
dependency order (`OPERATION_ORDER`), not insertion order — an issue must exist on GitHub
before its Project membership can, for example — and a handler whose dependency hasn't pushed
yet returns `waiting` and is retried on the next pass rather than failing.

**A push handler must never treat "the local field already matches the target value" as proof
the mutation already reached GitHub.** The originating write Action always applies its target state
locally *before* enqueueing the push, so that local state is the target value on every real attempt,
including the first, and can't distinguish "already pushed" from "just applied locally". A handler that
skipped its mutation on that basis would silently never call GitHub (`pushCloseIssue` checking
`state === 'CLOSED'` is the typical trap). The only reliable signal is a value the mutation's own response
sets (`github_node_id`, etc.). GitHub's mutations are idempotent, so calling one again for a state
GitHub already has is a harmless no-op, which is the correct way to handle "maybe already pushed".

`php artisan todo:push:drain` runs a single pass and exits, registered
`Schedule::command(...)->everyTenSeconds()->withoutOverlapping(1)` in `routes/console.php` (run
by the `dibs-scheduler` container's `schedule:work` daemon, which supports sub-minute frequencies
natively — no extra infra needed). A single quick pass fired every ten seconds gives near-real-time
delivery without the bookkeeping a long-lived internal loop would need, and keeps the window a
container restart could catch mid-run down to however long one pass's GitHub calls take rather
than up to a minute.

**Operational note:** the long-lived `schedule:work` process has been seen to stop matching its own
`everyTenSeconds()` schedule, with its internal due-check disagreeing with a fresh process's for hours
(root cause not identified). Symptom: the push-queue page shows items stuck `pending` with 0 attempts
well past a minute. `docker compose
logs scheduler` showing repeated "No scheduled commands are ready to run" while `php artisan
schedule:list`/`schedule:run` correctly see the job as due confirms it; `docker compose restart
scheduler` is the known recovery.

Pushes are last-local-write-wins: an update is sent as-is with no comparison against the remote
copy, so a remote edit made since the last pull is overwritten. A rejected push does not block or
roll back the local write — it marks the row `needs_attention` for human review. The push-queue UI (`/push-queue`, gated by
`config('dibs.push_queue_ui_enabled')`) shows pending/failed/needs-attention/pushed counts and
per-item detail; `DescribeGitHubPushQueue::counts()['actionable']` is `failed + needs_attention`
— the count that actually needs a human, as opposed to `pending`, which is just queue depth.

A failed push is retried only when a later attempt could succeed. `GitHubClient` classifies each
failure on the `GitHubSyncException` it throws: a rate limit carries the `retryAt` GitHub gave
(`Retry-After`, else `X-RateLimit-Reset` when `X-RateLimit-Remaining` is `0`, else a minute for a
secondary limit with no time), for a 403/429 or a GraphQL `RATE_LIMITED` error; network failures,
5xx, unconfirmed responses and untyped GraphQL errors are transient; other 4xx and GraphQL
`NOT_FOUND`/`FORBIDDEN`/`INSUFFICIENT_SCOPES`/`UNPROCESSABLE` errors are permanent. The drain
sends a permanent failure straight to `needs_attention`. A transient one stays `pending` with
`next_attempt_at` set to GitHub's `retryAt` or an exponential backoff (`backoff_base_seconds *
2^(failures - 1)`, capped at `backoff_cap_seconds`), and the drain skips rows that aren't due. A
rate limit also ends the pass and holds every other queued row until the same time without
spending their attempts, since the limit is per token; the rate-limited row itself does not spend
one either. A row needs attention once `max_attempts` calls have failed for a reason other than a
rate limit (`config('dibs.push_queue')`, defaults 8 / 30 s / 1 h, about two hours in all). A row
that is enqueued again under its idempotency key after leaving `pending` (e.g. from
`needs_attention`) starts a fresh budget: `attempts` back to 0 and no wait.

A timeout, 5xx or unconfirmed response to a create may mean GitHub applied it anyway, so retrying
blindly could duplicate it. The drain marks such a row `unconfirmed_create`, and its next attempt
looks on GitHub first, adopting what it finds (recording the node id/number and marking the row
pushed) instead of creating again. A rate limit or a permanent rejection was never applied, so it
doesn't mark the row. No marker is embedded in what GitHub shows; each create is identified by what
the app already has:

- `create_label`: the label's name, unique per repository (`repository.label(name:)`).
- `create_group_option`: the option's name among the field's current options, which the push reads
  anyway; a same-named option is always adopted rather than added twice.
- `create_issue` / `create_comment`: the 50 newest issues of the repository (or the issue's 100
  newest comments) are read, and the candidates are the ones this token's user created since the
  row was queued (less 5 minutes of clock skew) that no local record is linked to yet. A candidate
  with the same title and body (comment: body), line endings and outer whitespace aside, is
  adopted. With no candidates, and a page reaching back past the queued time, nothing was created
  and the create is retried. Otherwise, a candidate that doesn't match (an edit since, or something
  made by hand on GitHub) or a page too full to see that far back, the drain can't tell, and sends
  the row to `needs_attention` with that explanation and the flag cleared, so a person's Retry
  creates it without looking again. The push-queue page shows "retrying at …" under a backing-off row's status, and a
manual Retry clears the wait.

The MCP write Actions `CompleteTodoTask`, `ClaimTaskForAgent`, `ReviseTodoIssue`, `ReviseTodoComment`,
`CreateTodoComment` and `CreateTodoIssue` run their transaction with `attempts: 3`, because they can race
the scheduler's own writes to the same SQLite file and Laravel's `DB::transaction()` retries on a
`"database is locked"` SQLSTATE only when told to.

## Sub-task limit

`App\Support\ChildLimit` keeps a parent under GitHub's 100 sub-issue cap. `check($parent, $adding)` counts the parent's available, non-temporary direct children (open and closed) plus the ones being added, and `checkNew($title, $count)` does the same for a plan that does not exist yet. It returns null below `config('dibs.child_limit.warn_at')` (env `DIBS_CHILD_WARN_AT`, default 80), a warning string at or above it, and throws `TodoValidationException` above `refuse_above` (env `DIBS_CHILD_REFUSE_ABOVE`, default 100). It does nothing when the instance is not mirrored or the parent is temporary. `CreateTodoIssue`, `MoveIssueUnderParent`, `BulkSetIssuesParent` and `ScaffoldTodoPlan` call it inside their transactions.

`App\Support\WriteWarnings` is a scoped service (registered in `AppServiceProvider`, so one instance per request, command or queue job) that collects non-fatal notices. `add($message, $key)` replaces an earlier warning with the same key, so a batch reports one warning per parent (`ChildLimit::key()`). Callers flush it: `attachTo($result)` adds a top-level `warnings` list only when non-empty (MCP tools and `RunsBatch`), the CLI prints `Warning: <message>`, and the workspace page shows each as a `Flux::toast` (variant `warning`, heading "Sub-task limit", persistent). `resources/views/layouts/app.blade.php` carries the `<flux:toast />` outlet that renders them.

Known limitation: the count and the insert are not locked together, so two concurrent writers adding to the same parent can both pass the check and exceed the cap. A rejected surplus push marks its row `needs_attention` and does not roll back the local write.

## Agents and claims

The full MCP tool surface, the CLI fallback, and the claim/heartbeat/release/complete lifecycle
are documented in [`agent-interface.md`](agent-interface.md) — not duplicated here to avoid the
two documents drifting apart.

## Activity log

Two tables record what happened, linked by a shared `request_id`: `mcp_call_logs` (every MCP tool
call, reads included, with redacted and truncated arguments, status, duration and agent label) and
`change_logs` (Action-level data changes with a field-level `changes` diff, plus source, actor and
category). Write Actions record their own entries through `ActivityRecorder`; there are no model
observers. `ActivityContext` (request-scoped) supplies the actor, source and `request_id` for a web
request, an MCP call, a console command or a scheduler run. Values are redacted by key pattern
(`token`, `secret`, `password`, `authorization`, `key`) and truncated before they are stored, so a
`capabilityToken` never reaches either table.

Retention is per log, in days, from `DIBS_ACTIVITY_MCP_RETENTION_DAYS` and
`DIBS_ACTIVITY_CHANGE_RETENTION_DAYS` (default 30; `0` keeps that log forever). `activity:prune`
(a thin command over the `PruneActivityLog` Action) applies them and is scheduled daily; a row
exactly at the cutoff is kept. `ClearActivityLog` empties one log on request and records a single
`ClearActivityLog` row in the change log (who cleared, how many) after deleting, so the audit row
survives; clearing an already-empty log is a no-op.

The `/activity` page (`pages::activity`, behind `auth`, linked from the settings menu and the workspace
sidebar) is a Livewire page that reads through `ListActivityLog` (newest first, paginated, filtered by
date range, tool/action, status, category, source, request id and free text), `DescribeActivityFilterOptions`
(the dropdown values) and `CountRelatedActivity` (the link between an MCP call and the changes sharing its
`request_id`), and clears through `ClearActivityLog`; it never writes itself. Date filters are inclusive
days in `DIBS_TIMEZONE` (rows are stored in UTC), a date that doesn't parse is ignored and reported as a
validation error, and the active log name is a locked Livewire property so a tampered request can't choose
which log Clear empties. Following a request link pushes the current log, filters, page and open row onto a
locked history, which the Back button pops, so a drill-down across both logs can be walked back one hop at a time.

The Manage labels popup is its own Livewire component (`resources/views/livewire/manage-labels.blade.php`)
rendered once by the layout for signed-in users, so the gear menu's link works on every page (push queue,
activity), not only the workspace. It listens for `open-manage-labels` (dispatched by the gear menu and
the workspace sidebar link) and announces `labels-changed` and `label-deleted`; the workspace listens for
those to re-render and to drop a deleted label from its filter and pending selections.

Popups (Flux `<dialog>`s) stay inside the visible area on a notched phone: `resources/css/app.css` exposes
the safe-area insets as `--safe-top`/`--safe-bottom` and bounds plain dialogs to the viewport minus them,
scrolling inside, while `scroll="body"` dialogs are padded by them. Without it a tall popup started under
the iOS status bar (the app runs edge-to-edge with `viewport-fit=cover`). Overriding the two variables
simulates a notch in a desktop browser; `tests/Browser/ModalSafeAreaTest.php` does exactly that.

## Loading indicator

`resources/js/loading-indicator.js` gives one indicator for every Livewire request and every full-page
link navigation (which the installed iOS app otherwise shows no progress for): after
`dibs.loading_indicator_delay_ms` (`DIBS_LOADING_INDICATOR_DELAY_MS`, default 150, so fast requests never
flicker) a thin teal bar shows at the top and the lists marked `data-busy` (the task list, deleted list,
push queue table, activity list) dim and get `aria-busy`. The bar is a `popover="manual"` element so it
renders in the top layer above open popups, and sits below the status bar via `--safe-top`. It counts
requests in flight, clears when the last one finishes, fails or is cancelled, and resets when a page is
restored from the back/forward cache. Covered by `tests/Feature/Workspace/LoadingIndicatorMarkupTest.php`
and `tests/Browser/RequestFeedbackTest.php` (slow, quick and failing requests).

Filter chips, area pills, the sidebar area buttons and the Tasks/Knowledge/Deleted tabs look selected the
instant they are tapped instead of after the round trip. An element opts in with `data-optimistic`
(`teal`, `tealfill`, `slate` or `segment`, matching the classes it already uses for its real state) plus
`aria-pressed` for that real state, `data-optimistic-mode="toggle"` for a chip that flips on and off, and
`data-optimistic-group` on the container of an exclusive set. `resources/js/optimistic.js` only marks the
tapped element `data-pending`; `app.css` restyles it (and un-highlights the previously selected one in the
group) with `!important` rules, so the normal `wire:click` and the server stay the source of truth. The marks
clear on the `dibs:idle` event the loading indicator fires when the last request finishes, so a failed request
leaves the real unchanged state showing. Native selects and the search box are already immediate. Covered by
the browser tests in `tests/Browser/RequestFeedbackTest.php` (toggle on and off, failure, phone pills).

## Client-side request failures

Livewire 4 shows nothing when a request fails at the network level (only HTTP errors get its modal)
and has no request timeout, so one lost or hung response left taps changing the URL while the page
never re-rendered, and every later action queued silently behind the stuck request. It looked like a
frozen page that "fixed itself" on refresh, typically on a phone whose connection dropped or took the
Cloudflare path. `resources/js/connection-watchdog.js` hooks `Livewire.interceptRequest`: a failed
request, or one still pending after `dibs.livewire_request_timeout_seconds` (`DIBS_LIVEWIRE_REQUEST_TIMEOUT`,
default 20, `0` disables only the timeout), shows the `[data-connection-banner]` in
`layouts/app.blade.php` ("Lost contact with the server, so your last change may not have been saved"
with a Reload button); a timed-out request is cancelled so the queue drains. The next successful
request hides the banner again. Requests Livewire cancels itself, and failures while the page is
unloading, don't show it. The timeout reaches the script through a `dibs-request-timeout` meta tag.
Covered by `tests/Feature/Workspace/ConnectionBannerMarkupTest.php` and the real-browser
`tests/Browser/ConnectionBannerTest.php`, which replace `fetch` to simulate a lost and a hung response.

## Testing

Pest, run through `composer pint` → `composer phpstan` → `composer rector` (dry-run) →
`composer pest`, in that order so style/static-analysis issues don't get mixed into a
test-failure investigation. `Http::fake()` and `Http::preventStrayRequests()` (set globally in
`tests/Pest.php`) block real network calls. Feature tests run against an in-memory SQLite
database wrapped in `RefreshDatabase` (`tests/Pest.php`). `tests/TestCase.php` aborts the run
before `RefreshDatabase` touches anything if the configured connection is anything else (a
cached config or a `DB_URL` would otherwise beat `phpunit.xml`). The in-memory database means a real SQLite
file-locking/concurrency scenario (like the scheduler race above) cannot be exercised as a
Feature test: `RefreshDatabase`'s own wrapping transaction makes any `DB::transaction()` call
under test a *nested* transaction, and Laravel deliberately refuses to retry a nested
transaction (see `ManagesTransactions::handleTransactionException`), converting it straight to
a `DeadlockException` instead. That class of behavior is verified by reasoning about the code
and Laravel's own upstream test coverage, not by a Dibs-level regression test.

Browser tests (`composer pest:browser`, `tests/Browser/`) run locally in the `app-test` container (CI runs them
as a separate step of the `quality` job, since `phpunit.xml` doesn't include them), whose image
bakes Chromium for the Playwright version pinned in `docker/setup-test-container.sh`; that pin must move
together with `package.json` (a mismatch fails every browser test with "Playwright
is outdated" until the image is rebuilt).

Cover sad paths explicitly: validation failures, stale-revision conflicts, claim conflicts,
dead-process claim cleanup, and push-queue failures — not just the happy path.

## Not yet built

- The natural-language capture UI itself (bridge mechanism only — see `capture-bridge.md`)
- The rest of the activity log: change recording for the remaining write Actions, sign-in /
  GitHub pull / push-queue drain events, and an architecture guard that requires every write
  Action to record or be allowlisted
- Scheduling fields beyond Planned/Due, recurrence, and any calendar/notification integration
- Multiple configurable workspaces (repo + user) per Dibs instance — currently one instance
  targets one configured `DIBS_GITHUB_OWNER`/`DIBS_GITHUB_REPO`, or none (local-only)
- Areas, Groups and Priority on a local-only instance (they come only from GitHub Projects), and
  returning an imported instance to local-only

## Workspace content transfer

Authenticated JSON export/import reuses typed Actions via `/data-transfer`. Export reads an explicit content/history table allowlist in a transaction. Restore validates the entire archive, requires an empty destination and uses one insert-only transaction; it never calls GitHub or replays runtime queues/claims. Account credentials and coordination state are excluded. See [workspace transfer](workspace-transfer.md) for the versioned format, preview lifecycle, compatibility and tests.
