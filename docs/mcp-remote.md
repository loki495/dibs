# Remote MCP connector

Dibs can serve its MCP tools over HTTPS, so that a remote client such as a Claude custom connector can read
your workspace and make a few limited writes. The connector is off by default. The host-local stdio
server (`php artisan mcp:start todo`) is unaffected and remains the full agent interface.

The full contract (gate order, status codes, limits, tool arguments) is in
[agent-interface.md](agent-interface.md), section "Remote connector". This page covers setup and the
security model.

## What a remote client can do

- **Read**, with any token: `todo_status`, `todo_context`, `todo_metadata`, `todo_list`, `todo_search`,
  `todo_show`, `todo_peek`, `todo_queue_status`, `todo_next`, `todo_claim_status` and `todo_dropped`.
- **Write**, only with a token you granted write access to while `DIBS_MCP_WRITE_ENABLED=true`:
  - `todo_create` creates one durable task or knowledge record. Rule labels and rule-labelled parents
    are refused; batch creation, temporary tasks, links and other local-only create fields are unsupported.
  - `todo_comment` adds a comment. It cannot edit one, and rule records refuse it.
  - `todo_add_plan_step` adds a step under a plan.
  - `todo_set_owner` sets or clears an issue's free-text owner.
  - `todo_create_label` creates a normalized label with an optional description. Labels cannot be renamed or deleted remotely.
  - `todo_update_labels` atomically adds and removes labels on an existing issue while preserving other labels; rule records and temporary tasks are refused.
  - `todo_close` closes an issue (reason `COMPLETED` or `NOT_PLANNED`) and `todo_reopen` reopens one. Each needs a note, kept as the closing note or an ordinary comment. Rule records and temporary tasks are refused; repeating a close or reopen changes nothing.
  - `todo_release_claim` releases another agent's claim with a required note, only when its lease has expired or its holder process is verified dead. A live claim is refused. The connector never holds claims itself.
- **Not offered:** revising tasks, claim-scoped completion, scaffolding plans, any delete, and claiming,
  heartbeat or releasing a live claim. Claims bind to a process on the Dibs host, which a remote client does not have.

There are 11 read tools and nine write tools. Label creation accepts a name (1–50 characters after normalization) and an optional nullable description (up to 100 characters). Label updates accept an issue id and optional add/remove label id lists; contradictory deltas are refused. Remote `todo_create` accepts only `title`, `body`,
`parentId`, `area`, `groupId`, `labelNames`, `labelIds` and `idempotencyKey`; see the full contract for
parent assignment inheritance and retry behavior.

## Set it up

1. Put Dibs behind HTTPS on a public origin (for example `https://dibs.example.com`). Plain http is
   accepted only for `localhost`.
2. Create the approval passphrase hash:

   ```bash
   docker compose exec -u www-data app php artisan dibs:mcp:passphrase-hash
   ```

   It prompts twice for the passphrase (at least 12 characters, so it needs a terminal) and prints a `DIBS_MCP_PASSPHRASE_HASH='…'` line. Keep the single quotes, so
   the `$` signs stay literal.
3. Set in `.env`:

   ```ini
   DIBS_MCP_ENABLED=true
   DIBS_MCP_PUBLIC_BASE_URL=https://dibs.example.com
   DIBS_MCP_PASSPHRASE_HASH='<from step 2>'
   # Only if remote clients may write:
   DIBS_MCP_WRITE_ENABLED=true
   ```

   `DIBS_MCP_ALLOWED_REDIRECT_URIS` defaults to Claude's two OAuth callbacks. The other limits are listed in
   `.env.example`.
4. Run `composer artisan -- migrate` if you upgraded, then restart the containers (`docker compose restart`)
   so every long-running process reads the new values.
5. If an access proxy (such as Cloudflare Access) guards the whole host, let only these paths through
   without it: `/mcp`, `/oauth/*` and `/.well-known/oauth-*`. Keep everything else behind the proxy,
   because the web UI may trust LAN requests (see README, "Owner auto-login"). If a firewall blocks bots or
   scripted user agents, exempt the same paths: connector calls come from the client vendor's servers.
6. If the proxy sets the client IP in a header, set `TRUSTED_PROXIES` to the proxy's address range. The
   per-IP OAuth limits read `DIBS_MCP_CLIENT_IP_HEADER` (default `CF-Connecting-IP`) only from a trusted
   peer.

## Connect Claude

1. In Claude, add a custom connector with the URL `https://dibs.example.com/mcp`.
2. Claude registers itself and opens the Dibs approval page. Enter the passphrase. Tick **Also allow this
   client to create tasks and knowledge records, comment, …** (the write checkbox) only if this client should write.
3. Approve. Claude receives a token and lists the tools that token allows.

## Security model

- **Approval:** a passphrase on the approval page, checked against the stored hash. Five failed
  passphrases in 15 minutes lock approval for everyone. The lock is global, so spreading guesses across
  many addresses gains nothing. The cost is that a stranger can delay a new approval. Existing tokens keep
  working.
- **Tokens:** access tokens last one hour and refresh tokens 30 days. Each refresh rotates the refresh token,
  and replaying an old one revokes that whole token family. Only hashes are stored, in
  `storage/mcp/oauth.sqlite`, apart from the workspace database, so they are never exported or mirrored.
- **Scope:** write tools are hidden from and refused to a token without `dibs:write`, and every write call
  checks the scope again. Turning `DIBS_MCP_WRITE_ENABLED` off hides them from every token at once.
- **Limits:** 60 `/mcp` requests per minute and 10 write calls per 10 minutes, across all clients, plus
  per-IP limits on the OAuth routes.
- **Audit:** every remote call appears in the activity log as `mcp-remote:<client id prefix>`. The client's
  self-reported name is ignored.
- **Text from untrusted GitHub authors** is withheld from remote reads exactly as it is from local agents.

## Turn it off or revoke access

- Set `DIBS_MCP_ENABLED=false` and restart the containers. Every connector path then answers 404.
- To revoke every token while keeping the connector on, stop the containers and delete
  `storage/mcp/oauth.sqlite` (or the file in `DIBS_MCP_STATE_DIR`). Clients must register and be approved
  again.
