# MessageHandler

`MessageHandler` manages persistent outbound work and completed responses for
the DLL. It provides durable delivery semantics without knowing the schema of
the payload produced by dialogue, health, or other application subsystems.

The implementation is in
[`MessageHandler.php`](MessageHandler.php).

## Responsibilities

The handler:

- creates request contexts with server-generated UUIDs;
- stores pending outbound work;
- stores the final JSON response payload;
- validates message envelopes and payload limits;
- notifies `notify-server` after completion;
- retrieves a completed message by its explicit ID;
- marks a delivered message so it is not returned twice;
- cancels superseded work;
- expires old work;
- retries failed notifications within a bounded limit;
- records operational failures through `Logger`.

The handler does not:

- call an LLM or TTS provider;
- interpret domain payloads;
- open WebSocket connections;
- depend on `$_SERVER`;
- decide how a dialogue, health result, or other domain response is shaped.

`Database::boot()` must be called by the current process before using the
default handler or any queue entity operation.

## Delivery lifecycle

The normal lifecycle is:

```text
create request
    ↓
enqueue pending message
    ↓
subsystem performs its work
    ↓
complete with final payload
    ↓
notify-server receives message_available
    ↓
DLL retrieves GET /api/v1/messages/{id}
    ↓
message becomes delivered
```

The allowed state transitions are:

```text
pending   -> completed
pending   -> cancelled
pending   -> expired
completed -> delivered
completed -> cancelled
completed -> expired
```

`delivered`, `cancelled`, and `expired` are terminal states. There is
deliberately no `claimed` state: the DLL retrieves one explicit message ID,
and the row remains available until that retrieval succeeds.

## Request and response separation

`request_id` identifies the originating request and can be shared by multiple
outbound messages:

```text
request_id = request-123
  ├── message 101: dialogue
  ├── message 102: tts_ready
  └── message 103: metadata
```

The generated request context contains:

```php
MessageRequest {
    requestId,
    scope,
    createdAt,
    payload
}
```

The originating `payload` is stored as `request_payload` for tracing. It is
not the completion payload and is never returned to the DLL as the delivered
result.

The final result is stored separately in `payload` by `complete()`. This is
the payload returned by the messages API.

This distinction is important for dialogue:

```text
request_payload = dialogue.request
payload         = dialogue.result
```

## Public API

Typical usage:

```php
$handler = MessageHandler::createDefault();

$request = $handler->createRequest(
    scope: 'player',
    requestPayload: $originalRequest
);

$message = $handler->enqueue($request, 'dialogue');

// Provider work happens outside MessageHandler.
$handler->complete($message->id, $dialogueResult);
```

### `createRequest()`

Creates an immutable request context:

```php
createRequest(
    string $scope = 'default',
    ?array $requestPayload = null,
    ?DateTimeImmutable $createdAt = null
): MessageRequest
```

The handler generates a cryptographically random UUID version 4. Callers must
not provide arbitrary request IDs.

Scopes in use: `player` for `POST /api/v1/dialogue/request` and `user_input`
for `POST /api/v1/user/input`, so a line sent through one endpoint never
cancels undelivered messages of the other. A save load cancels both.

The scope identifies the conversation or client whose older work may need to
be cancelled. It accepts up to 128 characters from:

```text
A-Z a-z 0-9 _ . : -
```

### `enqueue()`

Creates a pending message:

```php
enqueue(
    MessageRequest $request,
    string $messageType,
    ?DateTimeImmutable $expiresAt = null
): MessageEnvelope
```

Message types are lowercase identifiers of up to 64 characters, for example:

```text
dialogue
tts_ready
health
```

The payload is null while the message is pending. If no expiry is supplied,
the configured default lifetime is used.

### `complete()`

Stores the final JSON object and changes the message to `completed`:

```php
complete(
    int $messageId,
    array $payload,
    bool $notifyClients = true
): MessageEnvelope
```

The payload must be a JSON object within the configured depth and byte limits.
Reserved envelope fields cannot be used as top-level payload keys:

```text
id
status
message_type
request_id
request_created_at
completed_at
delivered_at
```

The database update occurs before notification. If notification fails, the
message remains completed and available for retry; it is not lost.

Set `notifyClients` to `false` for internal work that should be persisted but
not announced to the DLL.

### `getCompleted()`

Retrieves one message by ID and marks it delivered in the same transaction:

```php
getCompleted(int $messageId): ?MessageDelivery
```

The row is locked while it is read and transitioned. Concurrent retrievals
cannot both deliver the same message.

The returned `MessageDelivery` contains:

```json
{
  "id": 101,
  "message_type": "dialogue",
  "payload": {
    "type": "dialogue.result"
  },
  "request_id": "uuid",
  "request_created_at": "2026-10-28T17:00:00.000Z",
  "completed_at": "2026-10-28T17:00:01.250Z",
  "delivered_at": "2026-10-28T17:00:01.500Z"
}
```

The original `request_payload` is intentionally not exposed in
`MessageDelivery`.

### Cancellation and expiration

The handler supports cancellation of superseded work and expiration of stale
work. Cancellation methods return the number of affected rows.

Typical dialogue usage:

```php
$cancelledIds = $handler->cancelOlderRequests($request);
$handler->cancelScope('player');
```

`cancelOlderRequests()` returns the IDs of the messages it cancelled (only
pending or completed ones; delivered messages are never cancelled), so the
caller can close what depended on them, such as pending dialogue context
events.

`cancelInScopes(['player', 'user_input'], $requestIds)` does the same for the
player's cancel (`POST /api/v1/dialogue/cancel`): with `null` it cancels every
active message of those scopes, with a list only the messages of those
requests, and it returns the cancelled IDs.

Expiration is bounded by the message lifetime and is handled through the
queue entity/DAO operations. Terminal messages cannot be transitioned again.

## Notification contract

After a message is completed, the handler sends a small notification to the
configured `notify-server`:

```json
{
  "type": "message_available",
  "message_id": 101,
  "message_type": "dialogue",
  "request_id": "uuid"
}
```

The notification contains only the message identity. The DLL must retrieve
the actual payload through the messages API.

This design prevents large or domain-specific response payloads from being
duplicated in the WebSocket notification.

`MessageNotification::fromArray()` rejects unknown fields and malformed IDs.
Notification failures are logged and retried up to the configured bounded
attempt count. A failed notification does not cancel or remove the completed
message.

The notifier abstraction is:

```php
interface MessageNotifierInterface
{
    public function notify(MessageNotification $notification): int;

    public function push(array $data): int;
}
```

`push()` is for transient direct results where durable queue delivery is not
required.

## Persistence

The queue is stored in:

```text
core_message_queue
```

Important fields:

| Field | Purpose |
|---|---|
| `id` | Message ID retrieved by the DLL |
| `message_type` | Stable lowercase type |
| `payload` | Final result, null while pending |
| `request_payload` | Original request for tracing |
| `request_id` | Shared originating request ID |
| `request_scope` | Cancellation scope |
| `request_created_at` | Request creation time |
| `created_at` | Queue creation time |
| `status` | Current lifecycle state |
| `completed_at` | Completion time |
| `delivered_at` | Successful delivery time |
| `cancelled_at` | Cancellation time |
| `expires_at` | Expiration deadline |
| `notified_at` | Last successful notification time |
| `notify_attempts` | Notification attempt count |
| `last_error` | Bounded diagnostic text |

Recommended indexes include:

```text
(status, created_at, id)
(request_id, request_created_at)
(request_scope, status, request_created_at)
```

Payload and request payload are JSON objects/values subject to the handler's
size and nesting limits. Secrets, authorization tokens, and provider request
bodies must not be stored.

## API integration

The queue library is used by:

- the dialogue endpoint to enqueue and complete DLL-facing dialogue results;
- the messages endpoint to retrieve and deliver a specific message;
- `notify-server.php` to announce completed message IDs;
- other future subsystems that need durable outbound delivery.

The HTTP route is:

```text
GET /api/v1/messages/{id}
```

The route should return the completed `MessageDelivery` envelope and perform
the delivered transition atomically. Pending messages must not expose partial
payloads.

An unknown, cancelled, expired, or already delivered message returns the
documented API error instead of being republished.

## Configuration

`MessageHandler::createDefault()` reads:

```text
config/config.inc.php
```

Relevant settings include:

```php
'message_lifetime_seconds' => 600
```

The default implementation uses `HttpMessageNotifier` to contact the internal
notification service. Tests can inject a fake
`MessageNotifierInterface`, clock, lifetime, and payload size.

## Error handling

Errors must remain explicit:

- `InvalidArgumentException`: malformed scope, message type, expiry, or
  payload;
- `MessageStateException`: missing message or invalid state transition;
- `MessageException`: notifier or queue configuration failure;
- logged notification failures: completed data remains available;
- bounded `last_error`: diagnostics are retained without storing unbounded or
  sensitive data.

The handler must not convert a failed completion into a success-shaped empty
payload, silently discard a notification failure, or expose a pending result
as completed.

## Implementation structure

```text
managers/MessageHandler/
├── MessageHandler.php
├── README.md
├── Message/
│   ├── MessageDelivery.php
│   ├── MessageEnvelope.php
│   ├── MessageException.php
│   ├── MessageNotification.php
│   ├── MessageRequest.php
│   ├── MessageStateException.php
│   └── MessageStatus.php
└── Notification/
    ├── HttpMessageNotifier.php
    └── MessageNotifierInterface.php
```

Persistence is implemented outside this directory:

```text
core/entities/base/AbstractQueuedMessage.php
core/entities/system/QueuedMessage.php
core/dbmanager/dao/QueuedMessageDAO.php
api/v1/messages.php
```

## Testing requirements

Tests should cover:

- UUID generation and request scope validation;
- multiple messages sharing one request ID;
- payload/request-payload separation;
- message type and payload validation;
- reserved payload keys;
- pending, completed, delivered, cancelled, and expired transitions;
- invalid transition rejection;
- atomic retrieval and duplicate delivery protection;
- notification success and retry behavior;
- notification payload validation;
- cancellation of older requests by scope;
- expiration handling;
- configured payload size and nesting limits;
- `notifyClients = false`;
- UTC timestamp serialization.
