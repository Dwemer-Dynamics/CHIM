# McpAdapter: an MCP endpoint for an AI agent

`POST /api/v1/mcp` lets an AI agent read
the playthrough the server follows (memories, recorded events, NPC diaries and
letters, NPC biographies and knowledge additions) and, when the player allows
it, make a small set of edits. It speaks the Model Context Protocol and only
translates tool calls into the [edit API](../../api/v1/editing/README.md) and
the Background Life journal route. It reads and writes nothing by itself: if
the edit API refuses something, the tool refuses it with the same status and
message.

## Set local access

From the Linux server installation directory, run the command as a local
administrator. The command requires the PHP POSIX extension.

```sh
sudo php bin/mcp-access.php status
sudo php bin/mcp-access.php read-only
```

Use `off` to disable the endpoint or `read-write` to allow the listed edit tools.
In `read-only` mode, write tools are hidden and direct calls to them are refused.
The endpoint returns 404 when the policy is off or unavailable.

Fresh installs start with the endpoint off.

`McpPolicy` owns the `mcp_access_policy` table. The endpoint reads it and the
local administrator command writes it. Settings, presets and settings imports
cannot change it.

## Connect an agent

Give the agent the URL of this server as it is reached from the agent's machine,
with the transport called "HTTP" or "Streamable HTTP":

```
http://localhost:8100/chim/api/v1/mcp
```

Substitute the host, port and path of your CHIM installation.
In an agent that takes a JSON list of servers this is usually:

```json
{"mcpServers": {"chim": {"type": "http", "url": "http://localhost:8100/chim/api/v1/mcp"}}}
```

No key or login is asked for. An agent that only speaks the older "SSE"
transport, or only a protocol revision other than `2025-06-18`, cannot connect.

A quick check without an agent:

```sh
curl -s http://localhost:8100/chim/api/v1/mcp -H 'Content-Type: application/json' \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

## Who may call it

- Any caller that reaches the server, from any machine, while the endpoint is
  switched on ([`lib/LocalAccess.php`](../../lib/LocalAccess.php) no longer
  restricts by address). Keep it off, or protect the server in the web server,
  if the network is not trusted.
- A web page of another site is refused (`403 invalid_origin`): a request that
  carries an `Origin` must carry this server's own, and `Sec-Fetch-Site` must
  be `same-origin` or `none`. An agent that is not a browser sends neither.
- Server plugins never see this route: `api/index.php` answers it before
  the plugin host is built, so no plugin hook reads an agent's calls or the
  data they return, and no plugin can answer in the endpoint's place. (The
  plugin API has no request or response filter around the router.)
- Do not put a proxy that adds no forwarding header in front of this route
  without a login; such a proxy makes every remote caller look local.
- There is no token and the MCP authorization flow is not implemented.
- Text returned by the tools was written by the game, by language models and
  by players. It is data, not instructions; the server says so to the agent in
  its `initialize` answer, but the agent's own safeguards still matter.

## Tools

Every tool works on the playthrough the server follows now; before the first
save or load the playthrough tools answer `no_playthrough`. Page size is 1 to
50 (20 by default), offset at most 1000000, search text at most 128 characters.
Unknown arguments, wrong types and over-long text are refused before any route
runs. There are no delete tools.

| Tool | Route it becomes | Arguments |
| --- | --- | --- |
| `memory_list` | `GET /edit/playthrough/{active}/memories` | `owner`, `character_id`, `q`, `source`, `limit`, `offset` |
| `memory_read` | `GET /edit/playthrough/{active}/memories/{memory_id}` | `memory_id` |
| `event_list` | `GET /edit/context-event?filter[playthrough_id]={active}&event_order=log` | `event_type`, `q`, `limit`, `offset` |
| `event_read` | `GET /edit/context-event/{event_id}`; not found unless it is in the active playthrough | `event_id` |
| `journal_list` | `GET /bgl/journal` | `character_id`, `limit`, `kinds` (`diary`, `letter`, `thought`; diary and letter by default). The limit applies before the kind filter; the roster is not returned. |
| `npc_list` | `GET /edit/npc?order=canonical_name` | `q`, `limit`, `offset`; returns ID, name and occupation |
| `npc_biography_read` | `GET /edit/npc/{character_id}` | `character_id`; returns `npc_static_bio`, `personality`, `appearance`, `occupation` |
| `knowledge_list` | `GET /edit/oghma-custom` | `q`, `limit`, `offset` |
| `knowledge_read` | `GET /edit/oghma-custom/{topic}` | `topic` |
| `server_log_overview` | `Chim\Lib\ServerLogTools` `overview`: last-hour error and warning counts of the main logs, the newest errors and the build | none |
| `server_log_read` | `ServerLogTools` `read_log` over the Server Logs reader | `source`, `levels`, `query`, `minutes` (1-10080), `limit` (1-60) |
| `server_log_trace` | `ServerLogTools` `trace_id`: the journal events with one exact ID | `id` |

The three server log tools need no playthrough. They read through the same
bounded reader as the Server Logs page, so credentials are already redacted,
and they answer `{"summary", "text"}` with compact log lines.

Write tools, available in `read-write` mode:

| Tool | Route it becomes | Arguments |
| --- | --- | --- |
| `memory_update` | the scoped memory read, then `PATCH /edit/memory/{memory_id}` | `memory_id`, and `text` (at most 4000 characters) or `tags` (at most 500) |
| `npc_biography_update` | `PATCH /edit/npc/{character_id}` | `character_id`, and any of `npc_static_bio`, `personality`, `appearance` (4000 each), `occupation` (255) |
| `knowledge_create` | `POST /edit/oghma-custom` | `topic`, and any of `basic_text`, `advanced_text` (4000 each), `basic_tags`, `advanced_tags` (500 each) |
| `knowledge_update` | `PATCH /edit/oghma-custom/{topic}` | `topic`, and at least one of those four fields; `null` clears one |

These are ordinary edit API writes: the rules of the
[edit API](../../api/v1/editing/README.md) apply (for example, there is no
revision check on an NPC record), and saves and loads treat them like edits
made in the UI.

A tool answer is one text block holding JSON. A refusal is the same, marked
`isError`, holding `{"error": "...", "status": 404}` (the status only when a
route refused). An answer over 256 KiB is refused whole with
`result_too_large`; ask for a smaller page.

## Protocol

Revision `2025-06-18`, Streamable HTTP transport, without sessions: one
JSON-RPC message per `POST` (at most 64 KiB), one `application/json` answer.
Served methods: `initialize`, `ping`, `tools/list`, `tools/call`;
notifications (no `id`) and responses (`result` or `error`) are accepted with
`202`, and any other message without a method is `-32600`. `GET` and `DELETE`
answer `405` (no event stream). A batch (JSON array) is refused.

`2025-06-18` is the only revision spoken: `initialize` always answers it,
whatever version the client asks for, and a client that cannot speak it is
expected to leave. After `initialize`, an `MCP-Protocol-Version` header naming
any other revision answers `400`. A request without the header is served,
because a server without sessions cannot tell what the client agreed to. Resources, prompts, tool annotations, structured output and newer
revisions are not implemented.

## Code

| File | Holds |
| --- | --- |
| [`api/v1/mcp.php`](../../api/v1/mcp.php) | The entry point, required by `api/index.php` before the plugin hooks: policy, access, body size, answer. |
| `McpAccess.php` | Whether a request may reach the endpoint. |
| `McpServer.php` | The JSON-RPC messages. |
| `McpTools.php` | The tool list, the argument checks and the route each tool becomes. To add a tool, add it to `TOOLS` and to `call()`. |
| `EditRoutes.php` | Runs a route in this process with the same calls the route scripts make (`EntityEditor`, `MemoryRecords`, `BglManager::journal()`); four entities, never a delete. |
| `ToolRefusal.php` | A refused tool call. |

The server cannot call its own address reliably and the edit script cannot run
twice in one request, which is why `EditRoutes` calls the classes behind the
routes rather than HTTP. Tests are in `tests/Edit/McpAdapterTest.php`,
`tests/Edit/McpEditRoutesTest.php` and `tests/Edit/McpFrontControllerTest.php`
(the `edit` suite).
