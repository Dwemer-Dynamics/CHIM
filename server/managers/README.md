# Managers

The `managers/` directory contains application-level managers that coordinate
API-facing workflows and domain operations.

Managers are responsible for turning validated application requests into
state changes, persistence operations, notifications, or responses. They may
coordinate entities, DAOs, drivers, and other managers, but they must expose
explicit contracts and keep their responsibilities focused.

## What belongs here

A component belongs in `managers/` when it:

- serves one or more API or application workflows;
- coordinates multiple repositories, entities, or infrastructure services;
- owns a domain/application lifecycle;
- exposes contracts used by API controllers, workers, or command-line entry
  points;
- contains policy or orchestration that is specific to this application.

Current managers include:

| Manager | Responsibility |
|---|---|
| [`ContextManager`](./ContextManager/) | Records game events and builds dialogue context. |
| [`BookManager`](./BookManager/) | Stores the books, notes and letters the player reads, and records each read as a context event. |
| [`CharacterManager`](./CharacterManager/) | Reads an NPC's profile (`Npc`) and current state (`Npc.extended_data.state`). |
| [`FactionManager`](./FactionManager/) | Stores the factions NPCs belong to, decides who may hear of each and serves the Factions page. |
| [`WorldManager`](./WorldManager/) | Describes location, game date/time and nearby items; hold, weather and items wait for WorldState. |
| [`LocationManager`](./LocationManager/) | Keeps the location catalog the DLL exports: stable location IDs, hierarchy, holds and global positions. |
| [`AssistantManager`](./AssistantManager/) | The distro assistant: web bubble and in-game target, tools over DwemerDistro, chim settings and the database; changes run at once, audited. |
| [`SentimentManager`](./SentimentManager/README.md) | Sentiments (trial): the 17-feeling vector and labels an enabled NPC learns toward the player, the `sentiments` worker's engine, and its prompt block. |
| [`MemoryManager`](./MemoryManager/) | Gives the dialogue the NPC's Recollections (internally middle-term), written by the `middle-term` worker (see [`workers/README.md`](../workers/README.md)). |
| [`OghmaManager`](./OghmaManager/README.md) | Gives the dialogue the Skyrim knowledge articles an NPC may know for the place and the player's line, with authored additions; the catalog is imported with `bin/oghma-catalog.php`. |
| [`RumorManager`](./RumorManager/) | Gives the dialogue the live Dynamic Oghma rumors that have reached an NPC (witnesses, spread steps, hand-written rumors); see [`OghmaManager`](./OghmaManager/README.md#rumors-severity-and-the-rumor-judge). |
| [`ActionsManager`](./ActionsManager/README.md) | Lists the book actions the prompt offers an NPC; `CompanionOrders` adds the Follow, Wait and Release orders, and `ConfirmedTrading` the one-item sale, when the game offered them for the line. |
| [`PromptManager`](./PromptManager/) | Writes a `DialogueContext` as LLM messages from editable templates. |
| [`McpAdapter`](./McpAdapter/README.md) | Serves `/api/v1/mcp`: lets an AI agent read and, when allowed, edit the current playthrough by turning MCP tool calls into edit API routes. Off by default. |
| [`ConfigManager`](./ConfigManager/) | Stores and validates global behaviour settings. |
| [`DecisionManager`](./DecisionManager/README.md) | Asks a cheap model to pick one of a closed list of options (`TypedChoice`), with a probability per option and the caller's fallback when the model gives no usable answer. |
| [`PluginManager`](./PluginManager/) | Loads server plugins from `plugins/`, runs their hooks and manages their lifecycle. |
| [`GameRpc`](./GameRpc/) | Calls the running game and waits for its answer, through notify-server's `/rpc`. |
| [`MessageHandler`](./MessageHandler/) | Queues, completes, notifies, and delivers outbound DLL messages. |
| [`Narrator`](./Narrator/) | Private narrator checkpoints, replies and voice: welcome, random, bored and quest lines (a declined trigger answers `skipped`), books, Smart Wait, `cancel` and `retire`; the request fields are described in `NarratorCheckpoints.php`. `NarratorAuthoring` is the offline Narrators page (every ordinary setting, retire) applied by `sync_authored`. |
| [`NpcRegistration`](./NpcRegistration/) | Registers runtime NPC references and maintains their stable links. |
| [`ReferenceResolver`](./ReferenceResolver/) | Resolves runtime IDs into stable application references. |
| [`SaveState`](./SaveState/) | Keeps NPC state and dialogue work consistent with save/load timelines. |
| [`VisionManager`](./VisionManager/README.md) | Background vision: decides, within the server's limits, whether a game frame is described, and stores NPC and place looks for the prompt. |
| [`ReplyReview`](./ReplyReview/README.md) | Ratings of stored NPC replies, their summary per connector and model, and side-by-side replays of a recorded request on other connectors (never delivered to the game). |
| [`NpcPlanManager`](./NpcPlanManager/README.md) | NPC plans: the assistant's multi-step NPC errands (travel, stay, wait, say, follow, approach, give), run by the `npc-plan` worker. |
| [`ServerStatus`](./ServerStatus/) | Checks PHP extensions, pending migrations, server plugins and the notification server for the root page, which redirects to the UI when all is ready. |

Each manager should document its contract and implementation in a local
`README.md`.

## What belongs in `lib/`

The [`lib/`](../lib/) directory is reserved for generic, reusable
application-independent utilities.

Examples include:

- logging helpers;
- small generic value objects;
- shared formatting or validation utilities;
- infrastructure-neutral helpers.

Code should not be placed in `lib/` merely because it is used by an API
endpoint. If it coordinates an application workflow or owns domain policy,
it belongs in `managers/`.

## Manager design rules

Top-level application code—including API routes, managers, drivers, and
scripts—must use the application-facing entity classes in `core/entities/`.
It must never use the mapped `Abstract*` classes in `core/entities/base/`.
When an entity operation is missing, add a method to the relevant
application-facing class and use that method; do not bypass it by reaching
into the base mapping or its DAO.

Managers should:

- expose explicit typed contracts;
- validate inputs at their boundary;
- preserve domain state transitions;
- use application-facing entities rather than embedding persistence or
  transport concerns;
- report failures explicitly;
- avoid silently returning success-shaped fallbacks;
- be testable with injected collaborators;
- keep provider-specific behavior in drivers;
- keep HTTP routing in `api/`;
- keep command-line process startup in `bin/`.

Managers may depend on:

```text
application-facing entities in core/entities/
drivers
lib utilities
other manager contracts
```

They should not depend directly on:

```text
$_SERVER
raw WebSocket connections
HTTP routing globals
provider-specific transport details
```

## Namespaces and autoloading

Managers use the `Chim\Managers` namespace and are loaded through Composer:

```json
{
  "autoload": {
    "psr-4": {
      "Chim\\Managers\\": "managers/"
    }
  }
}
```

For example:

```php
namespace Chim\Managers\ContextManager;
```

The corresponding file path is:

```text
managers/ContextManager/ContextManager.php
```

## Relationship with API routes

API routes should remain thin:

```text
HTTP request
    ↓
api/v1 route validation and response mapping
    ↓
manager contract
    ↓
entities, DAOs, drivers, and notifications
```

The route owns HTTP-specific concerns such as status codes, headers, and JSON
decoding. The manager owns the application operation and should be usable from
another entry point, such as a worker or CLI command, without requiring an
HTTP environment.

## Adding a new manager

When adding a manager:

1. Choose a focused application responsibility.
2. Create a directory under `managers/`.
3. Use the `Chim\Managers\<Name>` namespace.
4. Define typed input/output contracts.
5. Inject external collaborators where practical.
6. Add a local `README.md` describing the public contract.
8. Add targeted tests under `tests/<Name>/`.
9. Run `composer dump-autoload` after changing Composer mappings.
10. Validate the API and command-line callers that use the manager.

Managers should not become general-purpose utility collections. If a helper
has no application workflow or domain policy, keep it in `lib/` instead.
