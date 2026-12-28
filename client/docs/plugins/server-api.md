# Server API

The PHP API of a plugin's server half, plugin API 1.0. Classes live in
`Chim\Managers\PluginManager\Api`. For autocomplete, add a chim checkout (or
`\\wsl$\DwemerAI4Skyrim3\opt\chim`) to your editor's include path.

## One way per job

Each job has one supported way. Start here.

| Job | The one way |
|---|---|
| Add prompt text | `$registrar->promptSection('name', fn (ContextSectionsPayload $turn): array => [...lines], after: 'world')` |
| Fixed prompt text, no PHP | Manifest `content.prompt_fragments` ([layout.md](layout.md#prompt-fragments)) |
| Static lore, NPC biographies or World Oghma rules | Manifest `content.lore`, `content.bios` and `content.world_rules` ([layout.md](layout.md#content)) |
| Lore your plugin writes while it runs | `$context->core()->oghma()->add($topic, ['basic_text' => '...'])` ([below](#change-chims-data)) |
| Shape the reply | Filter `dialogue.context.sections`: `withForcedEmotion()`, `withForcedListener($characterId)`, `withoutActions()`, `withEmotions()`, `withEnforcedActions()` |
| Quick changes to what an NPC or the narrator says (a word list, censoring, a speech style) | Filter `dialogue.reply.text`: `$line->withText($text)` ([below](#rewrite-reply-lines)) |
| NPCs answer in another language | A prompt fragment or `promptSection()` that asks the model to answer in that language. `dialogue.reply.text` cannot call a model. |
| Add text to background prompts (Background Life talk and runs, memory summaries, profile updates) | `promptSection()` or a prompt fragment that names the [turn kind](#turn-kinds) |
| Speak a fixed line (no AI) | `$context->game()->say($speaker, $text)` |
| Speak an AI line, started by the server | `$context->game()->startTurn($speaker, $instruction, ['length' => 'short'])` or `'full'`; returns a turn id |
| Speak an AI line, asked for by the game | Papyrus `CHIM_API.RequestTurn`; answer in `plugin.turn.requested` |
| Know how a turn ended | `plugin.turn.completed`, once per turn id |
| Speak after an action | `$done->followUp($instruction)` in `plugin.action.completed` |
| A scene among NPCs | `$context->game()->director($direction, $characterIds)` |
| An action NPCs pick | Manifest `actions.<Name>` + one `ActionProvider`; with a game half, Papyrus `OnChimAction` → `CHIM_API.CompleteRequest` |
| An action the server starts | `$context->game()->runAction()` |
| An Interact chooser entry, no server half | Papyrus `CHIM_API.RegisterInteractAction` ([game-api.md](game-api.md#interact-chooser-actions)) |
| User settings | Manifest `settings`, read with `$context->setting($name)` |
| Data for every playthrough | `$context->globalStore()` |
| Data that follows saves | `$context->saveStore()`; per NPC `$context->npcData()` |
| Big or relational data | Own tables from `migrations/*.sql`, `$context->database()`; rewind on `save.loaded` |
| Events from the game | Manifest `event_types` (a `text_template` writes the prompt line); Papyrus `CHIM_API.SendContextEvent`; react in `game.event.received` or `game.event.recorded` |
| A page | Manifest `page`, served from `web/` |
| A tab in the NPC editor | Manifest `npc_tab`, a `web/` page for the open NPC ([below](#npc-editor-tab)) |
| Know when an NPC was saved | `npc.saved` (deferred), with the fields that changed |
| Know what Background Life NPCs did | `bgl.event.recorded` (deferred): thoughts, diary entries, talks, trips and trades |
| HTTP routes | `$registrar->route('GET', 'notes/{id}', $handler)` |
| Background work | Manifest `workers.<name>` + `$registrar->worker()` |
| NPC scripts and triggers | Manifest `content.scripts` and `content.triggers`; from PHP while it runs, `$context->core()->automations()` ([below](#automations), [automations.md](automations.md)) |
| Share code between plugins | `$registrar->service()`; the user lists the provider in `requires` or `suggests` |

`runAction()` sends an action the way content actions are sent.

## The entry class

```php
final class MyModPlugin implements PluginInterface {
    public function register(PluginRegistrar $registrar): void {
        $context = $registrar->context();
        $registrar->promptSection('my_mod', fn (ContextSectionsPayload $turn): array => [(string) $context->setting('prompt_line')]);
        $registrar->on(Hooks::SAVE_LOADED, fn (SaveEvent $save) => $this->rewind($context, $save));
    }
}
```

- `register()` runs once per PHP process, the first time one of the plugin's hooks, routes or pages
  is used. Only attach handlers there. Do not read the database or call services.
- Optional `InstallablePlugin` adds `install($context)`, `upgrade($context, $fromVersion)` and
  `uninstall($context, $deleteData)`. They run on install, upgrade and uninstall, never during a game
  request. `install()` and `upgrade()` run inside the install transaction with your migrations, which is
  for database work only: `llm()`, `tts()`, `stt()`, `vision()` and `game()` throw `\LogicException` there.
- While an install or upgrade migrates an enabled plugin, its hooks may wait on its locked tables. Their
  failures are not counted until the migrations end.
- Handlers run by priority (lower first), then load order (required plugins first), then
  registration order.
- Each handler runs in its own `try`/`catch`. A throw is one failure. A filter, event or action that
  takes longer than 500 ms is one failure too (its result still counts); a slow SQL statement that was
  stopped counts once, not twice. 5 failures in 10 minutes switch
  the plugin off (`auto_disabled`) until the user turns it on again. Handlers slower than 50 ms are
  logged.
- Dialogue hooks on a background turn kind (`bgl_conversation`, `bgl_thought`, `memory_summary`, `profile_update`) run
  in a worker: they get the worker's 30 s SQL timeout, and their time is logged, never counted.

## Registrar

| Method | What it does |
|---|---|
| `context(): PluginContext` | The plugin's services ([below](#context-services)) |
| `filter($hook, $handler, $priority = 100, $turnKinds = [])` | A filter: the handler returns a value of the same class, changed or not. `$turnKinds` only on `dialogue.context.sections`, `dialogue.prompt.messages` and `dialogue.reply.text` ([turn kinds](#turn-kinds)). |
| `on($hook, $handler, $priority = 100)` | An event or deferred event handler |
| `promptSection($name, $lines, $after = 'character', $priority = 100, $turnKinds = [])` | One prompt section. `$lines` gets the turn's `ContextSectionsPayload` and returns a list of strings; `[]` leaves it out. `$turnKinds` names the [turn kinds](#turn-kinds) it goes into. Uses `dialogue.context.sections`. |
| `action(ActionProvider $provider, $priority = 100)` | An action NPCs may pick ([actions](#actions)). Uses `dialogue.context.sections`. |
| `route($method, $pattern, $handler)` | An HTTP route ([routes](#routes)) |
| `worker(WorkerInterface $worker)` | A background worker ([workers](#workers)) |
| `service($name, $object)` | An object other plugins may use ([services](#services)) |

`$after` is one of the core sections: `world`, `character`, `inventory`,
`knowledge`, `memories`, `rumors`, `general_instructions`, `available_actions_list`, `nearby_actors`,
`nearby_creatures`, `nearby_items`, `adventuring_party`, `points_of_interest`.

## Hooks

28 hooks. List each one you use in the manifest `hooks`.

- A **filter** runs while the game waits and returns its value object. Keep it quick.
- An **event** tells handlers something happened while the game waits.
- A **deferred** event runs later in the `plugin-events` worker, at least once. Make handlers safe to
  run twice, for example with the event id as a unique key. Queuing one wakes the worker, so it usually
  runs within a few seconds. While another background job is running it waits for that run to end, which
  can take a few minutes. A failed handler is retried after 1, 2, 4... minutes.

| Hook | Kind | Payload | When |
|---|---|---|---|
| `game.event.received` | filter | `GameEventPayload` | A game event arrives, before it is stored. `withEvent()` or `drop()`. |
| `game.event.recorded` | deferred | `GameEventRecordedEvent` | A game event was stored |
| `dialogue.request.received` | filter | `DialogueRequestPayload` | The player's line arrives. `text()`, `presentActors()` (the present NPCs as `[{rid, name}]`, the candidates of `withListener()`), `withText()`, `withListener($rid)`, `skip()`, and `withInput($input)` to replace the whole request (`input`); core checks the result again with the same rules. |
| `dialogue.context.sections` | filter | `ContextSectionsPayload` | Every AI turn, on the data its prompt is written from. `turnKind()` says which turn. |
| `dialogue.prompt.messages` | filter | `PromptMessagesPayload` | Every AI turn, on the finished messages |
| `dialogue.response.schema` | filter | `ResponseSchemaPayload` | Extra answer fields the model is asked for |
| `dialogue.reply.completed` | deferred | `DialogueReplyCompletedEvent` | Every line of a reply reached the game. `turnId` names a plugin turn. |
| `dialogue.line.spoken` | deferred | `GameEventRecordedEvent` | A line was really heard: played, or the player's own |
| `dialogue.unprompted.decide` | filter | `UnpromptedDecisionPayload` | Core is about to speak unprompted. `withCandidates()` or `skip()`. |
| `tts.text` | filter | `TtsTextPayload` | A line is about to be voiced |
| `plugin.turn.requested` | filter, owner only | `TurnRequestedPayload` | The game asked an NPC to take a turn for this plugin ([turns](#turns-the-game-asks-for)) |
| `plugin.turn.completed` | deferred, owner only | `TurnCompletedEvent` | One of this plugin's turns ended |
| `plugin.action.completed` | filter, owner only | `ActionCompletedPayload` | The game reported one of this plugin's actions |
| `core.action.completed` | deferred | `CoreActionCompletedEvent` | The game reported one of core's dialogue actions |
| `save.created`, `save.loaded` | event | `SaveEvent` | A save was made or loaded. Rewind your own tables on `save.loaded`. |
| `playthrough.started` | deferred | `PlaythroughStartedEvent` | A new playthrough began |
| `playthrough.copied`, `playthrough.deleted` | deferred | `PlaythroughCopiedEvent`, `PlaythroughDeletedEvent` | A playthrough copy was stored or restored, or a playthrough was deleted |
| `memory.recorded` | deferred | `MemoryRecordedEvent` | NPC memories were stored: a summarized context window, an individual memory, copied entries or an NPC script's `remember` (source `script`). Texts are cut to 1,000 characters. |
| `diary.published` | deferred | `DiaryPublishedEvent` | A diary entry was written: `requested`, `wait` or the `player`'s own |
| `bgl.event.recorded` | deferred | `GameEventRecordedEvent` | Background Life stored an event: `bgl.thought`, `bgl.diary`, `bgl.conversation`, `bgl.travel` or `bgl.trade` (`eventType`). `payload` holds its `text` and the event's own fields. Thoughts, diaries and trips are private to their NPC in core's prompts; a plugin sees them all. `game.event.recorded` never gets these. |
| `npc.plan.finished` | deferred | `NpcPlanFinishedEvent` | An NPC plan or script ended (`kind` `plan` or `script`): `completed`, `failed`, `cancelled` or `rewound`, with its `reason` |
| `speech.transcript` | filter | `SpeechTranscriptPayload` | Speech-to-text heard the player. `withText()` or `drop()`. chim has already fixed the misheard names it was sure of: read `heardText` (null when unchanged), `listenerName` and `knownNames`. Private narrator speech never reaches it. |
| `dialogue.reply.checked` | filter | `ReplyCheckedPayload` | The model's validated reply. Read every field; change only your `dialogue.response.schema` fields with `withField()`. |
| `tts.voice` | filter | `TtsVoicePayload` | The voice an NPC reply is about to use. `withVoiceId()`. Give the same answer for the same NPC every time: the voice cache depends on it. |
| `dialogue.reply.text` | filter | `ReplyTextPayload` | One line of an NPC's or the narrator's reply, before it is shown, voiced and stored. `npcCharacterId` is null for the narrator. `withText()` ([rewrite reply lines](#rewrite-reply-lines)). |
| `plugin.settings.changed` | event, owner only | `SettingsChangedEvent` | A save changed some of this plugin's own settings. `changed` lists them in manifest order, secret ones too; `old` and `new` hold the values of the ones that are not secret. Fires once per save, in the saving request, after `setting()` returns the new values. A disabled plugin hears nothing. |
| `npc.saved` | deferred | `NpcSavedEvent` | An NPC record was saved and some fields changed: `characterId`, `name` and `fields`, the changed fields by their NPC editor names (`npc_static_bio`, `appearance`, `speechstyle`, `plugins_data`, ...). The NPC editor's Save, the edit API, MCP edits, `profiles()->update()`, Hypnosis in chat, the gallery's appearance from a picture and the automatic appearance from the game's portrait fire it. Imports, biography generation, restoring a version (Hypnosis Undo too), the game's registration and `setNpcData()` do not. Your own `profiles()->update()` is not sent back to your plugin; other plugins still hear it, so write only when a field you watch changed. |

The plugin's game half can hear memory, diary and plan happenings too, through the
manifest's [`game_events`](layout.md#game_events).

No hook turns line streaming off. To fix the reply's emotion or listener, use
`withForcedEmotion()` and `withForcedListener()` in `dialogue.context.sections`.

## Prompt text and reply shaping

`promptSection()` covers plain lines. For anything more, filter `dialogue.context.sections`:

| `ContextSectionsPayload` method | Effect for this turn |
|---|---|
| `withPluginSection($name, $lines, $after)` | What `promptSection()` does |
| `withSection($name, $value)` | Replace one core section, such as `world` or `memories`. `plugins` is refused; use `withPluginSection()` |
| `withoutSection($name)` | Remove one core section, so the prompt leaves it out. Core still offers its own actions; use `withoutActions()` to hide them |
| `withNearbyActorCustomState($position, $fact)` | A short fact about one nearby actor |
| `withoutActions($names)` | Hide core or plugin actions |
| `withEmotions($words)` | Add emotion words the model may pick |
| `withEnforcedActions()` | Ask the model to pick an action |
| `withForcedEmotion($emotion, $intensity)` | Fix the reply's emotion |
| `withForcedListener($characterId)` | Fix who the reply is addressed to; `ContextSectionsPayload::PLAYER` for the player |

Fields: `playthroughId`, `npcCharacterId`, `npcName`, `speakerCharacterId`, `speakerName`,
`gamets`, `chainId`, `sections`. `chainId` is the conversation chain the turn belongs to: the player's
line and every reply and Rechat line it led to share it. It is null when the turn has none, such as a
background prompt. `ContextSectionsPayload` has no request id.

### Turn kinds

`dialogue.context.sections`, `dialogue.prompt.messages`, `dialogue.reply.text` and
`dialogue.reply.completed` say which kind of turn they run for: `turnKind()`, one of `TurnKind`.

| Kind | The turn |
|---|---|
| `player` | The player spoke |
| `rechat` | An NPC answers another NPC in Rechat |
| `companion`, `bored`, `event_comment`, `quest_comment` | A companion's comment after a fight, an idle line, a comment on a game event or on a quest |
| `plugin_turn` | A turn a plugin or the game asked for |
| `narrator`, `director`, `bark`, `greeting` | A narrator line, a Director turn, a combat shout, a greeting |
| `bgl_conversation` | Background Life: two NPCs talk while the player is elsewhere |
| `bgl_thought` | Background Life: one NPC's run decides its thought, diary entry, letter and next action |
| `memory_summary` | An NPC's recent events become a memory, or its memories a longer summary |
| `profile_update` | The dynamic biography rewrites an NPC's profile, one call per field |

The last four are **background** kinds (`TurnKind::BACKGROUND`). A handler, section or fragment gets
them only when it names them:

```php
// Every dialogue turn, never a background prompt.
$registrar->promptSection('my_mod', fn (ContextSectionsPayload $turn): array => ['...']);
// Only profile updates, for example to steer what the biography keeps.
$registrar->promptSection('my_mod_profile', fn (ContextSectionsPayload $turn): array => [
    "Keep the NPC's faction rank in the occupation.",
], turnKinds: [TurnKind::PROFILE_UPDATE]);
$registrar->filter(Hooks::DIALOGUE_PROMPT_MESSAGES, $handler, turnKinds: [TurnKind::MEMORY_SUMMARY]);
```

- `$turnKinds = []` (the default) means every kind but the background ones. A list means exactly
  those kinds, background or not. `TurnKind::ALL` lists every kind, background ones included, and
  `TurnKind::BACKGROUND` the four background ones. An unknown kind refuses the plugin at load.
- A `bgl_conversation` prompt is about the Background Life NPC whose talk it is: `npcCharacterId` and
  `npcName` are that NPC, and `speakerCharacterId` and `speakerName` are null. The partner (another NPC
  or a merchant) is not in the payload. `dialogue.reply.text` then runs once per line, with the NPC who
  says it as `npcCharacterId` (null for a partner CHIM has not registered).
- A `bgl_thought` prompt is about the NPC whose run it is (`npcCharacterId`, `npcName`). The model
  answers in JSON, so `dialogue.reply.text` and `dialogue.reply.completed` do not run for it.
  `dialogue.prompt.messages` has the `requestId` `npc:<id>`. What the run stores reaches
  `bgl.event.recorded`.
- Background prompts have no core sections. Your sections and fragments go in as one message before
  the prompt's last message, headed as notes for the task. `dialogue.prompt.messages` sees the
  finished messages and may change them.
- A `profile_update` section cannot tell which field is being rewritten: `dialogue.context.sections`
  runs once per field with the same payload. `dialogue.prompt.messages` can: its `requestId` is
  `npc:<id>:<field>`, such as `npc:42:personality`.
- Background prompts run in workers, so the game never waits on them. The usual filter budget and
  failure rules still apply.
- A diary entry is no turn kind. The player consented to that call as previewed, so plugins neither
  read nor change its prompt.

### Rewrite reply lines

Filter `dialogue.reply.text` to change what an NPC says. The new text is the line everywhere: the
subtitle, the voice (`tts.text` still runs on it), the dialogue history, the memories made from it
and `dialogue.reply.completed`.

```php
$registrar->filter(Hooks::DIALOGUE_REPLY_TEXT, fn (ReplyTextPayload $line): ReplyTextPayload =>
    $line->withText(str_ireplace('milk drinker', 'friend', $line->text)));
```

- It runs **once per line**, never on the whole reply. A streamed reply sends its first lines while
  the model still writes the rest, so each line is rewritten as it is cut. `$line->index` is its
  place in the reply, from 0. Short turns (comments, barks, greetings, Director lines) are one line.
- It runs on the player and Rechat replies, plugin turns, comments, quest comments, barks, greetings,
  Director lines and each line of a Background Life conversation (`bgl_conversation`, so only when
  you name that kind), and each narrator line (`narrator`). A book read aloud word for word, by the
  narrator or an NPC, is not rewritten.
- Use it for fast local changes: word lists, censoring, a speech style. Model calls are refused inside
  it and the budget is 500 ms, so it cannot translate with a model. For another language, add a prompt
  fragment or section that asks the model to answer in that language.
- A rewrite must still keep the line's own rules. A rewrite that breaks them is dropped with a warning
  in the log, and the original line is used:

  | Line | Rule a rewrite must keep |
  |---|---|
  | Player and Rechat replies, full plugin turns | At most 200 characters per line, or no longer than the original when that was longer |
  | Short plugin turns | One line, at most `max_words` words and `max_words` × 12 characters |
  | Comments, idle lines, barks, greetings | Some letter or digit; line breaks become spaces |
  | Director lines | One line, at most 320 characters and 50 words |
  | Director scene lines | At most 600 characters |
  | Narrator lines | At most 1,024 bytes, with no line breaks or control characters |
  | Background Life lines | Cut to 400 characters, never dropped |
- With inline narration on, a line may hold `*stage directions*` between asterisks. Keep the
  asterisks.
- `withText()` takes 1 to 2,000 characters. A handler that throws or returns another type is
  skipped, and the line keeps the text it had. A handler that runs past the budget keeps its result,
  but counts as a failure toward switching the plugin off. It runs once per line while the player
  waits, so keep it quick.
- Fields: `requestId`, `playthroughId`, `npcCharacterId` (the speaker; null for the narrator), `text`,
  `index`.

## Turns

A turn is one AI line (short) or one AI dialogue turn (full) by an NPC, or one narration line,
started by a plugin. Every turn has a turn id and ends once in `plugin.turn.completed`.

```php
$turnId = $context->game()->startTurn($npcId, 'Warn the player that the bridge is out.', ['length' => 'short', 'max_words' => 30]);
$turnId = $context->game()->startTurn($npcId, 'Answer the guard.', ['length' => 'full', 'as_player' => 'Halt!', 'rechat' => false]);
$turnId = $context->game()->startTurn(GameService::NARRATOR, 'Describe the storm rolling in.');
```

- **Full** (the default for an NPC) runs the normal player-turn pipeline: a reply of normal length,
  the NPC's actions, every dialogue hook and Rechat unless `'rechat' => false`. `as_player` (1 to 1,000
  characters) is shown first as the player's line.
- **Short** writes one line with no actions, at most `max_words` (1 to 60, default 60) words. The
  narrator's turn is always short.
- The game asks for the turn when nobody else is speaking. A full turn is a typed line to that NPC, so
  while it waits the player's open Rechat ends, as a typed line ends it: the turn waits only for the line
  already playing, not for the rest of the exchange (`plugin_turn_rechat_ended`). A newer player line, a
  cell change or a load cancels it like any other reply, so no stale line plays.
- A plugin may start 4 turns per 10 seconds. `startTurn()` throws `GameNotConnectedException` with no
  game, and `\InvalidArgumentException` for a bad option, an unknown NPC or the rate.

### Turns the game asks for

Papyrus `CHIM_API.RequestTurn(npc, "plugin.<id>.<name>", detailsJson, inCombat)` asks an NPC to take
a turn about one of your event types. Only your plugin hears it. Answer with `speak()` or `skip()`;
with no answer the turn is skipped.

```php
$registrar->filter(Hooks::PLUGIN_TURN_REQUESTED, static function (TurnRequestedPayload $turn): TurnRequestedPayload {
    if ($turn->name() !== 'wound_cry') {
        return $turn->skip('not_mine');
    }

    return $turn->inCombat
        ? $turn->speak('Cry out in pain.', ['max_words' => 8])
        : $turn->speak('React to the wound.', ['length' => 'full']);
});
```

- `speak()` options: `length` (`short` by default here). Short takes `situation` (game text the NPC
  sees, at most 3,000 characters) and `max_words` (1 to 60, default 25). Full takes `as_player` and
  `rechat`.
- `skip($reason)`: lowercase snake_case, at most 40 characters. A bad reason throws.
- Fields: `turnId`, `playthroughId`, `eventType`, `pluginId()` (the plugin id in `eventType`),
  `name()` (the name after it), `speakerCharacterId`, `speakerName`,
  `gamets`, `details` (at most 2 KiB), `inCombat`.
- The filter runs before any model call while the game waits. Keep it quick.

### How a turn ended

```php
$registrar->on(Hooks::PLUGIN_TURN_COMPLETED, static function (TurnCompletedEvent $done): void {
    // $done->turnId, status, reason, source (start_turn, follow_up, request), length, speakerCharacterId, eventType
});
```

| `status` | Meaning |
|---|---|
| `spoken` | chim wrote the line and handed it to the game |
| `skipped` | No line: `busy`, `stale`, `unsupported`, the game's own reason, or your `skip()` reason |
| `failed` | Taken but never written (`cancelled`, `no_line`, `no_reply`), or the game reports it never played |
| `expired` | The game never asked for it within 120 seconds |

`dialogue.reply.completed` carries the same `turnId` for a full turn's reply.

## Actions

```php
final class ShareRumor implements ActionProvider {
    public function name(): string { return 'ShareRumor'; }
    public function description(ContextSectionsPayload $context): ?string { return 'Tell the listener a rumor you heard.'; }
    public function declaration(): ActionContract {
        return ActionContract::server('ShareRumor', [ActionArgument::string('target', true, 'Who you tell.')]);
    }
    public function execute(ActionCall $call): ActionOutcome { return ActionOutcome::accepted(null, ['told' => $call->arguments['target']]); }
}
```

1. Register it with `$registrar->action(new ShareRumor())`, list `dialogue.context.sections`, and
   give it an `actions.ShareRumor` entry in `plugin.json`.
2. `description()` is the line the action list shows, or null when this NPC cannot use it now. Core
   applies the manifest cooldown and `available_to` first.
3. Arguments: `target` and `item` bind to the dialogue's own fields, as `ActionArgument::string()` or
   `ActionArgument::enum()` with no limits or default. Up to 8 other names are typed arguments the
   model fills in. They follow the same rules as typed `params` of content actions
   ([actions.md](actions.md#arguments-the-model-fills-in)): the model writes them in `action_args`,
   core checks the type, range, options and length, and a value that does not fit refuses the action
   with a log line. `$call->arguments` holds them typed (`int`, `float`, `bool` or `string`).

   | Factory | Notes |
   |---|---|
   | `ActionArgument::string($name, $required, $instruction, $maxLength = null, $default = null)` | `$maxLength` 1 to 200 characters (default 200); a value is also never over 200 bytes |
   | `ActionArgument::enum($name, $required, $instruction, $options, $default = null)` | 1 to 16 different options, each one line of at most 200 bytes, without `;` |
   | `ActionArgument::integer($name, $required, $instruction, $min = null, $max = null, $default = null)` | Whole-number `$min` and `$max` within ±2,147,483,647 |
   | `ActionArgument::number($name, $required, $instruction, $min = null, $max = null, $default = null)` | `int` or `float` bounds within ±2,147,483,647 |
   | `ActionArgument::boolean($name, $required, $instruction, $default = null)` | |

   A typed name is 1 to 32 lowercase letters, digits or underscores, starting with a letter, and not
   `settings`. `$instruction` is 1 to 300 bytes. A required argument has no default, and a default must
   fit the argument's own rules. A required argument that breaks these rules refuses the action at
   load; an optional one is left out of the prompt, with a log line.
4. Core checks the arguments and calls `execute()`. Keep it quick: the game waits. Return
   `ActionOutcome::accepted($message, $data)`; `$data` is at most 8 entries and 1 KiB.
5. With `game.script` in the manifest, the action then runs in game: chim.dll calls that script's
   `OnChimAction` with `argsJson` ([game-api.md](game-api.md#actions-run-in-game)). It holds the
   checked arguments, then the `$data` entries. A `$data` key with the same name as an argument is
   dropped, so the argument's value wins.
6. The game's result reaches `plugin.action.completed`:

```php
$registrar->filter(Hooks::PLUGIN_ACTION_COMPLETED, function (ActionCompletedPayload $done): ActionCompletedPayload {
    if ($done->action !== 'ShareRumor' || $done->status !== 'succeeded') {
        return $done;
    }

    return $done->followUp('Say in one sentence that you told them.');
});
```

`status` is `succeeded`, `failed`, `skipped`, `unknown` or `expired`. `followUp()` is a short turn;
core drops it after a cancelled, unanswered or expired action. The payload also has `requestId`,
`actorCharacterId` (the NPC that acted, or null when CHIM has not registered it), `detail` (what your
script answered) and `firstResult`.

**Who acts, and on whom.** `execute()` gets no character id. It has the names the model wrote:

| Value | Holds |
|---|---|
| `$call->reply->data['character']` | The acting NPC's name |
| `$call->reply->data['listener']` | Who the NPC speaks to |
| `$call->arguments['target']` | The target's name, when you declare a `target` argument |

Look a name up with `$context->core()->npcs()->byName($name)`; when two NPCs share a name it returns
the one with the lowest character id. For the exact NPCs, give the action a `game.script`:
`OnChimAction` gets the acting `akActor` and the `akTarget` the game found
([game-api.md](game-api.md#actions-run-in-game)), and `plugin.action.completed` gets
`actorCharacterId`.

`ActionContract::server($wireName, $arguments = [], $capabilities = [], $metadata = null)` takes two
optional parts:

- `$capabilities` names behaviour the action asks for (`ActionContract::CAPABILITY_CLIENT_RPC`,
  `CAPABILITY_HTTP_DISPATCH`, `CAPABILITY_CONTEXT_MUTATION`, `CAPABILITY_SCRIPT`). This server performs
  none of them; each is logged at load as not offered, and the action still registers.
- `$metadata`, an `ActionMetadataOptIn($summary, $description, $enabled = true, $values = [])`, lets the
  user edit the action on the Action Catalog page: switch it on or off and change its label, summary
  (1 to 240 characters) and description (1 to 500). `$values` are up to 8 `ActionMetadataValue`s,
  `boolean($name, $default)`, `integer($name, $default, $min, $max)` or
  `string($name, $default, $minLength, $maxLength)`, the user may change there. `execute()` reads them
  in `$call->settings` (core attaches them with `ActionCall::withSettings()`). Without `$metadata` the
  action has no catalog edits and `$call->settings` is `[]`.

`$context->game()->runAction($actorCharacterId, $action, $targetCharacterId, $value, $arguments)`
runs one of your game-script actions without the AI choosing it, and returns its request id.

## Talk to the game

`$context->game()` sends to the game being played now. Nothing is kept across a load or disconnect.
Speakers are character ids or `GameService::NARRATOR`.

| Method | What it does |
|---|---|
| `notify($text, ['chat' => true, 'delay_seconds' => n])` | One HUD line, 1 to 160 characters; with `chat`, also in CHIM's chat |
| `say($speaker, $text, ['voice' => false, 'delay_seconds' => n])` | One fixed line, 1 to 500 characters, voiced with the speaker's voice. Not written to history: call `core()->recordEvent()` if NPCs should remember it. Voicing blocks, so in a filter, event or action the game waits on it throws `\LogicException`; pass `'voice' => false` there. |
| `startTurn($speaker, $instruction, $options)` | An AI line ([turns](#turns)) |
| `director($instruction, $characterIds)` | A scene among 1 to 6 NPCs; returns its id, or null when no usable Director model is chosen or the plugin is over its rate |
| `interrupt($target = 'all')` | Stops speech now: `all`, the narrator or one NPC |
| `giveLetter($from, GameService::PLAYER, $title, $body, ['delivery' => 'hand'])` | A readable letter; `$from` is an NPC or `GameService::COURIER` |
| `sendModEvent($name, $json, $num, ['delay_seconds' => n])` | Mod event `CHIM_Plugin_<snake id>_<name>` to Papyrus and C++ listeners; `$json` (at most 4 KiB) becomes `strArg` and `$num` `numArg`. The game refuses `<name>` `SettingsChanged`, which only CHIM sends |
| `runAction(...)` | [Above](#actions) |
| `beginOverride(...)`, `endOverride($scopeId)` | [Below](#overrides) |

Methods that return `bool` return false when the push was dropped (no game, or over the rate). Rates
are per plugin, per 10 seconds: `notify()` 4, `say()` 4, `interrupt()` 4, `sendModEvent()` 8,
`giveLetter()` 2, `director()` 2 and `startTurn()` 4 (follow-up turns count too).
`delay_seconds` (1 to 3,600) holds the push in chim unless the game loads or disconnects first.

### Make an NPC speak from the game

`CHIM_API` has no call that speaks a line; your server half writes it. Two ways:

- **An AI line:** declare an event type, call `CHIM_API.RequestTurn(npc, "plugin.<id>.<name>",
  detailsJson, inCombat)`, and answer in a `plugin.turn.requested` filter
  ([turns the game asks for](#turns-the-game-asks-for)). List `plugin.turn.requested` in `hooks`.
  Without a handler in the plugin that declares the event type, or for an NPC CHIM has not registered,
  the turn is skipped with reason `unsupported`.
- **A fixed line:** call a route of yours with `CHIM_API.CallRoute`, and call `game()->say()` in it.
  A route is not a hook the game waits on, so `say()` voices the line there; the route answers once
  the voice is made. The line is not written to history; call `core()->recordEvent()` too if NPCs
  should remember it.

```php
$registrar->route('POST', 'say', function (PluginRoute $route) use ($context): ApiResponse {
    $npc = $context->core()->npcs()->byName((string) ($route->json()['npc'] ?? ''));
    if ($npc === null) {
        return new ApiResponse(404, ['error' => 'unknown_npc']);
    }

    return new ApiResponse(200, ['sent' => $context->game()->say($npc['characterId'], 'The bridge is out. Go around.')]);
});
```

```papyrus
CHIM_API.CallRoute("my-mod", "POST", "say", "", "{\"npc\": \"" + akNpc.GetDisplayName() + "\"}", "say-1")
```

## Overrides

Scoped changes to how core treats one NPC during a scene.

| Key | Value | Effect |
|---|---|---|
| `mute` | `"true"` | The NPC says nothing: no replies, comments or barks |
| `busy` | `"true"` | Same as a busy mouth: core does not pick the NPC to speak |
| `listen_distance` | `"64"` to `"4096"` | Replaces `[Context] ListenDistance` around this NPC |
| `comment_cooldown` | `"0"` to `"3600"` seconds | Replaces the comment cooldown for this NPC |

Start with `game()->beginOverride($characterId, $key, $value, $scopeId)` or Papyrus
`CHIM_API.BeginOverride`, and end with the same scope id (1 to 64 characters). The player cannot be
overridden. Every override also ends on a game load, or when the player enters another interior cell or
worldspace, so a scene that ends badly never leaves the user's settings changed. Walking between
exterior cells of one worldspace keeps them.

## Context services

`$registrar->context()` returns a `PluginContext`. Data services connect on first use, so call them
in handlers, never in `register()`.

| Method | What it does |
|---|---|
| `id()`, `version()` | From the manifest |
| `setting($name)` | The saved value or the default. Throws for an undeclared name. Secret settings are readable here only. |
| `log($level, $message)` | `Logger::ERROR`, `WARN`, `INFO` or `DEBUG`, under `Plugin:<id>` in chim's log |
| `globalStore()` | Key/value store for every playthrough; loads do not change it |
| `saveStore()` | Key/value store that follows saves |
| `npcData($id)`, `setNpcData($id, $data)` | Per-NPC data that follows saves |
| `database()` | Own tables |
| `core()` | Read and write chim's data ([below](#core-data)) |
| `game()` | Talk to the game ([above](#talk-to-the-game)) |
| `llm()`, `tts()`, `stt()`, `vision()` | Model, voice, speech-to-text and vision calls ([below](#models-voices-speech-and-vision)) |
| `wakeWorker($name)` | Ask the supervisor to run one of your workers soon |
| `service($pluginId, $name)` | Another plugin's service, or null |

### Data

| Store | Follows saves | Rules |
|---|---|---|
| `globalStore()` | No | `get($key, $default)`, `set()`, `delete()`, `keys($prefix)`. Keys 1 to 200 characters, values up to 1 MiB as JSON. |
| `saveStore()` | Yes | Same methods. Each write is stamped with the playthrough and game time; loading an older save rewinds it, and another playthrough sees its own values. Before a save is loaded, reads return the default and `set()` throws `\LogicException`. |
| `npcData($id)`, `setNpcData($id, $data)` | Yes | Part of the NPC's state, at most 64 KiB per NPC. `setNpcData()` returns false on a stale read. |
| `database()` | No | Your own tables ([below](#own-tables)) |

### Own tables

Each plugin has its own PostgreSQL schema, `plugin_<snake>` (`plugin_shrine_blessings`). Your SQL runs
with that schema first on the search path, so plain names such as `log` are your own tables.
`database()`: `table($name)` gives the schema-qualified name (`"plugin_shrine_blessings"."log"`), which
works anywhere; `fetchAll()`, `fetchOne()` and `execute()` take SQL with `?` parameters (never paste
values into SQL); `transactional($work)` runs one transaction.

- Migrations are `migrations/NNNN_name.sql`, with an optional `NNNN_name.down.sql`. They run in order
  on install and upgrade, inside your schema, all in one transaction with your `install()` or `upgrade()`
  step (each file in a savepoint). `CREATE TABLE log (...)` makes `plugin_<snake>.log`. A failure rolls
  back the whole install or upgrade and the plugin is `failed` (`migration_failed`). A migration that
  waits more than 10 s for a lock fails, so it never holds up chim's own queries for long.
- Before migrations change a schema that holds tables, chim saves it to
  `<backup folder>/plugins/<id>/<id>-<installed version>-<UTC time>.dump` (restore with `pg_restore`).
  The backup folder is `CHIM_PLUGIN_BACKUPS`, or `plugins/` in the Control Panel backup folder
  (`database_backup_directory`, default `/var/lib/chim/db-backups`). The newest 5 per plugin are kept.
  Without `pg_dump`, or when it takes over 2 minutes, the file is `.sql` with only the rows, as `COPY`
  blocks. A failed migration leaves the file for a manual restore. When no backup could be made, the
  update goes on and Server Plugins says so on the plugin's card.
- Uninstall with "also delete its data" runs your `.down.sql` files and drops the whole schema. The
  schema backups stay in the backup folder unless the user also ticks "delete the backups"
  (`delete_backups`, `bin/plugins.php uninstall <id> --delete-data --delete-backups`).
- chim's own database backups include plugin schemas, and a restore loads them back.
- A factory reset (Control Panel) deletes every playthrough, then sends `playthrough.deleted` for each,
  as a single save delete does. Delete your rows of those playthroughs there.
- Ship a `.down.sql` for every migration if you want users to be able to go back to an older version.
- Tables do not follow saves. Store `playthrough_id` and `gamets` in rows that depend on the game, and
  delete the rows a loaded save made untrue on `save.loaded`.
- Read chim's own data through `core()`: core tables may change in any release. Your SQL may read them,
  and write only the short list in [Change chim's data](#change-chims-data).

**Guard against mistakes.** When the server's database account can, plugin SQL (calls through
`database()`, migrations and `.down.sql` files) runs as the role `chim_plugins`. It may do anything in
plugin schemas and only `SELECT` from chim's own tables, apart from its own NPC data and Oghma topics
([below](#with-sql)), so any other `UPDATE` and every `DROP`, `ALTER` or `TRUNCATE` on a core table is
refused. Foreign keys to core tables are refused too. `core()`, the stores, `npcData()` and the other
services keep chim's full rights. When the account cannot create or join that role, Server Plugins and
`/api/v1/health/db` (`plugin_database_guard`) say so and plugin SQL keeps the account's rights; your
schema is still your own. This guards against mistakes. It is not a security sandbox: your PHP runs
inside chim and is trusted.

**Statement timeouts.** Each plugin statement may run 2 s in routes and pages, 30 s in deferred events,
workers and `install()`, `upgrade()` and `uninstall()`, and 5 minutes in a migration. In a hook the game
waits on it may run only what is left of the hook's 500 ms (at least 50 ms). A statement stopped at its timeout throws and counts as a plugin failure, even when you
catch the error. Move slow queries to a deferred event or a worker, or add an index.

### Core data

| Helper | Returns or does |
|---|---|
| `core()->playthrough()` | `{id, gamets, gametm}` of the active playthrough, or null |
| `core()->requirePlaythrough()` | The same, but throws `\LogicException` when no save is loaded |
| `core()->party()` | The player's party: `[{characterId, name, rid, order}]` |
| `core()->npcs()->get($id)`, `byRid($rid)`, `byName($name)` | `{characterId, name, rid, race, gender, isFollower, isDead, isChild, isEssential, profileId, bio, personality, occupation, appearance, speechStyle, skills, plugin, basePlugin, tasks}`, or null. The deprecated `skills` key always returns an empty string. `profileId` is the NPC's chim profile, or null for the Global defaults. |
| `core()->npcs()->factions($id)` | Every faction the game reported for the NPC: `[{name, gameName, plugin, formId, rank, crime, vendor, visibility}]`. `visibility` is `public`, `secret` or `hidden`, as the Factions page sets it for prompts. |
| `core()->npcs()->inventory($id)` | The NPC's last known inventory: `{items: [{name, count, equipped}], gold, truncated, gamets}`, or null. The game reads it when the player speaks to the NPC; at most 64 stacks. |
| `core()->npcs()->list($nameContains, $limit, $offset)` | `[{characterId, name}]` by name |
| `core()->events()->recent($types, $limit, $characterId)` | Newest context events first |
| `core()->events()->tags($eventId)` | Tags stored with `tagEvent()` |
| `core()->world()->location()` | `{locationId, name, hold, interior, weather, parentName, town, holdName}`, or null |
| `core()->world()->nearbyActors()` | Who the game last saw around the player: `{eventId, gamets, actors: [{characterId, name, rid, role}], others}`, or null before the game sent anything. It is as old as that event (`gamets`). `actors` are the NPCs chim manages, the player left out; `role` is how the event listed them, such as `speaker`, `listener` or `present`. `others` are the creatures and other actors a dialogue line saw nearby, as the game listed them: `[{rid, name, distance, is_creature, hostile, in_combat, dead, far}]`, with `distance` and the flags only where the game sent them. |
| `core()->world()->holds()` | Each Civil War hold: `[{name, side, jarl, bounty}]`. `side` is `imperial` or `sons`. Recorded while World Oghma is on. |
| `core()->player()->summary()` | `{characterId: 'player', name, race, gender, level, equipped, naked}` |
| `core()->player()->bounties()` | The player's bounty per hold: `[{hold, bounty}]`. Recorded while World Oghma is on. |
| `core()->narrator()->name()` | The narrator's configured name |
| `core()->recordEvent($name, $actors, $roles, $payload)` | Records `plugin.<id>.<name>` from PHP; returns the event id |
| `core()->tagEvent($eventId, $tag)` | Tags a core event in a record your plugin owns |
| `core()->addPrivateThought($id, $text)` | A thought the NPC sees in its own prompt |
| `core()->memories()->add($id, $text, $gamets)` | A long-term memory your plugin owns. NPCs recall it only while your plugin is enabled. |
| `core()->memories()->list($id, $options)` | Memories the NPC can recall now; options `limit`, `offset`, `fromGamets`, `toGamets`, `onlyMine`, `withEmbedding` |
| `core()->memories()->remove($memoryId)` | Deletes a memory your plugin added (the `id` from `list()`); false for any other memory |
| `core()->memories()->edit($memoryId, $changes)`, `forget($ids)`, `restore($ids)` | Edits, forgets or restores any memory ([below](#change-chims-data)) |
| `core()->speech()->recent($characterId, $limit)` | Spoken dialogue lines, newest first: `[{eventId, gamets, gametm, speaker, speakerName, listenerName, text}]`. `speaker` is a character id, `CoreService::PLAYER` or null. `$characterId` (optional) keeps the lines that NPC was there for. Up to 100. |
| `core()->books()->recent($limit)` | Books, notes and letters the player read: `[{eventId, gamets, bookId, title, kind, readFrom}]`. Up to 50. |
| `core()->quests()->recent($limit)` | Quest objectives shown as new, completed or failed: `[{eventId, gamets, quest, objective, state, plugin, baseId}]`. Up to 50. |
| `core()->quests()->journal()` | The player's journal as the game last sent it: `{gamets, complete, quests: [{name, objectives, active}]}`, or null |
| `core()->quests()->drafts()`, `saveDraft()`, `activate()`, `stop()` | Authored quests ([below](#change-chims-data)) |
| `core()->diaries()->recent($characterId, $limit)` | Diary entries, newest first: `[{entryId, source, characterId, gamets, text}]`. An NPC's id, `CoreService::PLAYER`, or null for all. Up to 20. |
| `core()->config()->get($key)`, `set($key, $value, $reason)` | Any Global chim setting ([below](#change-chims-data)) |
| `core()->config()->getFor($scope, $id, $key)`, `setFor()`, `clearFor()` | A setting's override on one NPC or NPC profile ([below](#change-chims-data)) |
| `core()->npcEditor()->update($id, $fields, $reason)` | An NPC's name, voice, profile, profile lock, favourite flag and AI switch ([below](#change-chims-data)) |
| `core()->tasks()->list()`, `assign()`, `edit()`, `cancel()`, `complete()` | NPC tasks ([below](#change-chims-data)) |
| `core()->npcProfiles()->list()`, `get()`, `create()`, `update()`, `delete()` | NPC profiles, the sets of connectors NPCs pick ([below](#change-chims-data)) |
| `core()->prompts()->get($templateId)`, `setAddition()` | The user's prompt template additions ([below](#change-chims-data)) |
| `core()->actions()->get($owner, $id)`, `set()`, `setPolicy()` | Action overrides such as `enabled`, and offer rules ([below](#change-chims-data)) |
| `core()->profiles()->update($id, $fields, $reason)` | Changes an NPC's profile texts ([below](#change-chims-data)) |
| `core()->events()->hide($eventId)`, `unhide()`, `annotate($eventId, $note)`, `marks()` | Hides an event from the dialogue history, or adds a note to its line ([below](#change-chims-data)) |
| `core()->events()->delete($eventIds, $includeDiaries)`, `undoDelete($branchId)` | Deletes events, as the History page does ([below](#change-chims-data)) |
| `core()->oghma()->add($topic, $article)`, `update()`, `remove()`, `list()` | Oghma topics your plugin owns ([below](#change-chims-data)) |
| `core()->automations()->saveScript()`, `addTrigger()`, `run()`, `stop()`, `triggers()`, `runs()` ... | Your own NPC scripts and triggers ([below](#automations)) |

Readers return plain arrays in these shapes, never chim's own objects. Everything is for the active
playthrough and up to its newest game time, so a loaded older save never shows what came after it.

Not available, because chim does not store it: the player's inventory and carried gold (only the Settings
Player page reads them, live from the game), any bounty or hold outside World Oghma's records, an NPC's
inventory before the player first speaks to it, and the in-game AI package an NPC runs.

### Change chim's data

Change chim's own data through `core()` and `setNpcData()`. Every helper goes through the same code and
checks as the page that makes the change, with chim's full rights. Every change is tagged with your plugin
id and written to chim's log under `Plugin:<id>`, with your reason where the helper takes one. Power users
may also write a short list with SQL ([below](#with-sql)); `core()` is the easier and safer way.

**What uninstall puts back.** Changed values go back when your plugin is uninstalled, each one only where
nobody changed it since: Global settings, NPC and profile setting overrides, NPC fields, NPC profile
texts, NPC profile columns, prompt additions and action overrides and rules. Things you create or remove
stay: tasks, authored quests, NPC profiles you create or delete, deleted events, and edited, forgotten or
restored memories (event deletes and memory edits can be undone on the History and Memories pages).
When another plugin changed the same value after yours, its value stays.

**NPC profiles.** `core()->profiles()->update($id, ['personality' => '...'], 'Why')` writes some of
`bio`, `personality`, `occupation`, `appearance` and `speechStyle` (each up to 4,000 characters; `''`
empties one). Fields you leave out keep their text. It returns `{status, fields}`:

| `status` | Meaning |
|---|---|
| `changed` | Saved like an edit in the NPC editor. The profile from before is a version in the NPC's history, where the user can see and restore it. |
| `unchanged` | Every text already had that value. Nothing was saved. |
| `locked` | The user locked this NPC's profile. Nothing was saved, and your log says so. |
| `not_found` | No NPC has this id. |

With a dynamic biography on, the prompt may show the NPC's own evolved text for a field instead.

**Events.** `core()->events()->hide($eventId)` leaves any event, core's own too, out of the dialogue
history NPC prompts are written from. `annotate($eventId, 'Said in jest.')` adds your note (one line, up
to 300 characters) in brackets after the line; `annotate($eventId, null)` removes it. `unhide()` brings
an event back, and `marks($eventId)` returns your `{hidden, note}`, or null. Nothing is ever deleted:
the event row does not change, and memories, diaries and the readers still see it. Hides and notes
count only while your plugin is enabled. Like tags, they go with their event and are not copied with a
playthrough copy.

**Settings.** Your own settings stay in the manifest `settings`. `core()->config()->get($key)` reads any
chim setting's Global value and `set($key, $value, $reason)` sets any setting that has a Global scope, with
the settings pages' checks (type, choices, ranges); a refused key or value throws
`\InvalidArgumentException`. API keys are not settings, so they are out of reach.

`getFor($scope, $id, $key)` reads a setting's override on one NPC (`'npc'`, by character id) or NPC profile
(`'profile'`): `{present, value, effective}`. `setFor($scope, $id, $key, $value, $reason)` sets it and
`clearFor($scope, $id, $key, $reason)` removes it, for settings whose scopes allow that, as the Settings tabs
of the NPC editor and the Profiles page do.

**NPCs.** `core()->npcEditor()->update($id, $fields, $reason)` writes any of `name` (one line, up to 100
characters), `voice` (a voice id, `''` for none), `profile` (an NPC profile id, or null; NPC Defaults
cannot be assigned), `profileLocked`, `favorite` and `active` (the AI switch, saved as an explicit choice).
It returns `{status, fields}` with `changed`, `unchanged` or `not_found`. Name, voice, profile and lock go
through the NPC editor's save, so `npc.saved` hears them.

**NPC tasks.** `core()->tasks()` works on the active playthrough, through the NPC editor's Tasks store:
`list($characterId)` (with the `witness` `complete()` needs), `assign($characterId, $definition)`,
`edit($taskId, $characterId, $definition, $expectedRevision)`, `cancel(...)` and `complete(...)`. A
definition is `{"format_version": 1, "kind": "reminder", "text": "..."}` or
`{"format_version": 1, "kind": "destination", "destination": {"location_id": "<id>"}}`. Each answers the
store's `{outcome, changed, reason, task}`; a refusal has `outcome` `rejected` and a `reason`.

**Authored quests.** `core()->quests()->drafts()` lists the Quest Authoring drafts of the active
playthrough. `saveDraft($questId, $expectedRevision, $definition)` saves a new revision (null `$questId`
creates a quest), `activate($questId, $revision)` activates the latest revision and `stop($questId)` stops
one, or every one with null, in the current load. A definition is
`{"version": 1, "title", "briefing", "steps": [{"id", "objective", "trigger": {"type": "dialogue_intent", "character_id", "intent"}}]}`,
with the optional `cast`, `topics` and step `assets` the editor allows. A refusal has `outcome` `rejected`.

**Deleting events.** `core()->events()->delete($eventIds, $includeDiaries)` deletes up to 200 events of the active
playthrough under the History page's rules: an event still in progress, or that a
diary was written from (unless `$includeDiaries`) is kept, with a reason. `branch.branch_id` in the answer
undoes it with `undoDelete($branchId)`, or the History page can, for 30 days.

**Memories.** `core()->memories()->edit($memoryId, $changes)` changes any memory's `text`, `tags`,
`emotion`, `importance` or `memory_type`; `forget($memoryIds)` stops up to 200 memories being recalled and
`restore($memoryIds)` brings them back. They go through the Memories page's editor and its undo.

**NPC profiles (connector sets).** `core()->npcProfiles()` lists, reads, creates, updates and deletes the
profiles on the Profiles page, by column (`label`, `tts_connector_id`, `itt_connector_id`, `llm_formatter_id`,
`llm_fallback_id`, `diary_connector_id`). NPC Defaults is never listed. Settings on a profile go through
`config()->setFor('profile', ...)`, so `metadata` is refused here.

**Prompts.** `core()->prompts()->get($templateId)` returns a template as the Prompts Manager shows it, with
its addition. `setAddition($templateId, $text, $reason)` sets the user's addition to an editable template
(up to 4,000 characters, only the placeholders the template allows); `''` or null removes it.

**Actions.** `core()->actions()->get($owner, $id)` returns an action's `{revision, overrides, policy}`
(built-in actions have owner `core`). `set($owner, $id, $set, $reset, $reason)` sets field overrides such
as `enabled` or `description` and clears the fields in `$reset`; `setPolicy($owner, $id, $policy, $reason)`
replaces its offer rules (`[]` clears them). Both use the Actions page's checks.

**NPC data.** Your own data on an NPC goes in `setNpcData($id, $data)`: your key of the NPC's
`core_npc.plugins_data`. It is saved with the game and comes back when an older save loads. Other plugins'
keys and chim's own NPC columns never change.

**Oghma topics.** `core()->oghma()` adds lore while your plugin runs, beside the fixed lore of
`content.lore`. Each topic is stored like an Oghma addition the user types, with your plugin as owner, so
Oghma search and NPC prompts read it like chim's own lore while your plugin is enabled. It does not
follow saves.

| Call | Does |
|---|---|
| `add($topic, $article)` | Adds a topic. `$article` holds any of `basic_text`, `basic_tags`, `advanced_text` and `advanced_tags`, as in `content.lore`. A topic of a stock article adds to it (`kind` `addition`); any other topic is its own article (`custom_only`) and needs some text. Returns false when the topic already has additions (the user's, another plugin's or yours), chim holds 5,000 such topics, or no Oghma catalog is imported yet. |
| `update($topic, $article)` | Changes the fields you give of a topic you added; `null` or `''` clears one. False for any other topic. |
| `remove($topic)` | Deletes a topic you added. False for any other topic. |
| `list()` | Your topics: `[{topic, kind, basic_text, basic_tags, advanced_text, advanced_tags}]` |

Topics use Oghma's form (lower case, `_` for spaces), so `add('Debt Book', ...)` stores `debt_book`. An
invalid topic or field throws `\InvalidArgumentException`. The topics of your `content.lore` stay managed
by that file; these calls never change them. The Oghma pages show your topics as Custom; the user may
edit or delete them there.

#### With SQL

When the `chim_plugins` role is in use, your SQL may write exactly this in chim's own tables:

| Table | Your SQL may | Only |
|---|---|---|
| `core_npc` | `UPDATE` the column `plugins_data` | Your own key, `plugins_data -> '<your id>'`. Changing any other key, or any other column, is refused. |
| `core_oghma_custom` | `INSERT`, `UPDATE`, `DELETE` | Rows with `plugin_id` = your id. Insert `topic`, `kind`, `source` (`'import'`), `plugin_id` and the four text and tag columns; `kind` must be `addition` when `core_oghma_article` has the topic, else `custom_only`. Update only the text and tag columns and `updated_at`. Other rows, and the rows your `content.lore` made, are invisible to `UPDATE` and `DELETE` (0 rows): change those in the lore file, or the next lore sync writes them back. |

```sql
UPDATE core_npc SET plugins_data = jsonb_set(COALESCE(plugins_data, '{}'), '{shrine-blessings}', '{"blessed": true}')
WHERE character_id = 42;
INSERT INTO core_oghma_custom (topic, kind, source, plugin_id, basic_text)
VALUES ('shrine_of_talos', 'custom_only', 'import', 'shrine-blessings', 'A shrine to Talos.');
```

Everything else stays read-only. chim passes your id to the database as `chim.plugin_id` while your
SQL runs; the guards check it. They guard against mistakes; they are not a security sandbox. SQL skips
what the `core()` calls do for you: the save lock of `setNpcData()`, the topic checks, the default tags
and the 5,000-topic limit of `oghma()`. Without the role, plugin SQL keeps chim's full rights and these
guards do not apply.

**Uninstall.** Uninstalling your plugin puts back each NPC profile and setting you changed, as it was
before your first change, unless the user (or anyone) changed it since; then it stays and chim's log
says so. A setting another installed plugin changed after yours keeps that plugin's value; when that
plugin is removed later, the value from before both comes back. "Also delete its data" also deletes your event hides and notes, your NPC data (in saves too)
and your Oghma topics. Without it they stay, unused, for a later install.

### Automations

`core()->automations()` makes, runs and stops your plugin's own NPC scripts and triggers while it runs,
beside the fixed ones of `content.scripts` and `content.triggers`. The script and trigger shapes, the
trigger events and the limits are in [automations.md](automations.md). Names are your scripts' own,
without the plugin id. Triggers and runs need a loaded playthrough. A refusal throws
`\InvalidArgumentException` with a plain message.

| Call | Does |
|---|---|
| `saveScript($name, $description, $params, $program)` | Saves your script as `<id>.<name>`, or replaces the one you saved under that name. A name your `content.scripts` uses is refused. Returns the stored name. |
| `deleteScript($name)` | Deletes a script you saved, and its triggers in every playthrough. False when there is none. |
| `addTrigger($event, $filter, $script, $args, $once, $cooldownMinutes)` | Adds a trigger to the active playthrough for one of your scripts (shipped or saved). Returns `{trigger_id, event, when, script, once, cooldown_minutes}`. |
| `editTrigger($triggerId, $args, $once, $cooldownMinutes, $filter)` | Changes a trigger you added; `null` keeps a value. |
| `removeTrigger($triggerId)` | Deletes a trigger you added, or switches off one you ship. False when it is not yours. |
| `triggers()` | All your triggers in the active playthrough (no page limit), as the assistant's list shows them, with `runtime` true for the ones you added. |
| `run($script, $args)` | Runs one of your scripts now. Returns `{script_id, name, nodes, npcs}`. |
| `stop($scriptId)` | Stops a run you started. False when it is not yours or has ended. |
| `runs($limit = 10)` | Your newest runs, active ones first: `[{script_id, name, status, reason}]`. `$limit` is 1 to 50; any other value returns `[]`. |

There is no limit on how many scripts and triggers you make. Your runs are named after your plugin on
the Automations page. `npc.plan.finished` tells you how each run ended: `origin` is `plugin:<id>` for `run()`.
Disabling the plugin hides what you made; "Also delete its data" deletes it.

### Models, voices, speech and vision

Plugins can use every kind of connector the user set up. Each call takes the name of one of your
connector settings ([layout.md](layout.md#settings)) or null; null, or a setting holding `0`, uses the
Global connector of that kind.

| Call | Setting type | Global connector |
|---|---|---|
| `llm()->chat($messages, $setting, $options)` | `llm_connector` | the dialogue connector |
| `llm()->decide($purpose, $instruction, $context, $choices, $fallback, $setting, $options)` | `decision_connector` | the Decisions connector |
| `tts()->synthesizeWith($setting, $voice, $text)` | `tts_connector` | the NPC voice connector |
| `stt()->transcribe($wav, $setting)` | `stt_connector` | the speech-to-text connector |
| `vision()->describe($jpeg, $instruction, $setting)` | `vision_connector` | the vision connector |

```php
$text = $context->llm()->chat(
    [['role' => 'system', 'content' => 'Answer in one word.'], ['role' => 'user', 'content' => 'Sky colour?']],
    'summary_connector',   // an llm_connector setting, or null for the dialogue connector
    ['max_tokens' => 200, 'temperature' => 0.7, 'json' => false],
);

$answer = $context->llm()->decide(
    'shrine.worthy',
    'Decide whether the priest blesses the player.',
    ['deeds' => $deeds],
    [['id' => 'bless', 'description' => 'The priest blesses the player.'],
     ['id' => 'refuse', 'description' => 'The priest refuses.']],
    'refuse',
    null,                  // a decision_connector setting, or null for the Decisions connector
    ['timeout_ms' => 1500],
);
if ($answer['chosen'] === 'bless' && $answer['source'] === 'model') { /* ... */ }
```

- `llm()->chat()` uses the connector and core's fallback order, and throws `LlmCallFailedException`
  when every route fails. A decision connector cannot write text, so a `chat()` call to one fails.
- `llm()->decide()` asks a decision model to pick one of 1 to 12 choices, each a unique `id` and a
  one-line `description` of at most 300 characters. The instruction is at most 2,000 characters and
  the context is sent as JSON the model treats as untrusted text. It never throws for a model failure:
  it answers `{chosen, source, reason, probability, options, duration_ms}`, where `source` is `model`,
  or `fallback` with a `reason` such as `disabled`, `no_connector`, `timeout` or `low_confidence`.
  Options: `allow_none` (`"none"` becomes a possible answer and fallback), `none_description` (one line
  saying when nothing should happen; it sharpens the answer a lot) and `timeout_ms` (200 to 10000,
  default 1500). The global Decisions switch and confidence floor apply. Small background handles
  missing or failed decision calls.
- `tts()->synthesize($speaker, $text)` voices a line with the speaker's own voice.
  `tts()->synthesizeWith($setting, $voice, $text)` uses the connector you choose and its voice id `$voice`
  (`''` for the connector's default voice). Both return `{file, path, bytes}`, or null. `tts()->speak()`
  is `game()->say()`.
- `stt()->transcribe($wav, $setting)` returns the words of a 16 kHz mono 16-bit PCM WAV of 0.3 to 30
  seconds, or `''` when none were heard.
- `vision()->describe($jpeg, $instruction, $setting)` returns the model's short text about a JPEG of at
  most 512 KiB and 1280 pixels per side, following your instruction of 1 to 2,000 characters.
- `stt()` and `vision()` throw `ConnectorCallFailedException` when no connector is chosen, it cannot be
  used or the provider failed.
- All of these block. Use them in workers, routes and deferred hooks. In a filter, event or action the
  game waits on, they throw `\LogicException`.
- Every call is logged with chim's own model calls. `llm()->chat()` is in the language-model request
  log with the purpose `plugin:<id>`, its model, tokens, cost when the provider reports it, and
  duration. `llm()->decide()` writes the INFO line `decision.plugin.<id>.<purpose>`. `tts()`, `stt()` and
  `vision()` calls are in the speech log with the request id `plugin-<id>-…`; recordings and images are
  never stored. All are on the request logs page, where you can filter by purpose or request id.

## Unprompted speech

`dialogue.unprompted.decide` runs before core speaks on its own: kinds `idle`, `rechat`,
`narration`, `core_comment`, `director`, `bgl`, `combat_bark` and `greeting`. Narrow the speakers
with `withCandidates($characterIds)`, or `skip($reason)`. To speak instead, skip and call
`game()->startTurn()`.

## Pages

The manifest `page` opens a file in `web/`, served at `/ui/plugin/<id>/web/`. A `.php` file runs with:

- `$web` (`PluginWebRequest`): `pluginId`, `pluginName`, `version`, `path`, `page`, `request` (PSR-7),
  `baseUrl` (the `web/` folder's URL), `apiBase`, `assetsBase`, `uiBase`, `method()` and `navBar()`;
- `$context`: the plugin's context, as routes get it. The plugin's classes are loaded.

It may echo HTML, call `header()`, read `$_GET` and `$_POST`, or return a PSR-7 response. Other files
are sent as they are.

- With frame `shell` (default) print a fragment. chim puts it inside its page shell, under the
  page head with your title.
- With frame `none` print the whole document. Print `$web->navBar()` for chim's top bar.
- **Settings:** the page is for your plugin's own UI. Do not draw a settings form on it. chim draws
  your manifest `settings` on Server Plugins and in the in-game Plugins window
  ([one declaration, two forms](layout.md#one-declaration-two-forms)).
- **chim's plugin write routes:** a page that calls `PATCH /api/v1/plugins/<id>/settings` or `POST
  /api/v1/plugins/scan`, `/<id>/enable`, `/disable` or `/uninstall` must send `Content-Type:
  application/json`, `X-Chim-Request: plugins` and an `Origin` (or `Referer`) equal to the address the
  request went to. A browser sends that `Origin` for a `fetch()` from a page of the same server.
  Without them the answer is 403 `{"error": "invalid_origin"}`. This works from any machine that
  reaches the server; it only stops other web sites. Your own routes (below) need none of this.
- Escape everything you print. The scaffold's `web/index.php` is a working starting point.

## NPC editor tab

The manifest `npc_tab` ([layout.md](layout.md#npc_tab)) adds a tab to chim's NPC editor, after the
core tabs. It shows your `web/` page for the open NPC in a frame that grows with the page. The page
runs like any other `web/` page, always inside chim's page shell without menus or page head, so it
has chim's look. Read the NPC from `$_GET['character_id']`:

```php
<?php
$id = (int) ($_GET['character_id'] ?? 0);
$npc = $context->core()->npcs()->get($id);
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
if ($npc === null) { echo '<p class="muted">No such NPC.</p>'; return; }
$data = $context->npcData($id);
?>
<p><?= $h($npc['name']) ?> owes <?= (int) ($data['debt'] ?? 0) ?> gold.</p>
```

The tab saves nothing through the editor's Save. Save through your own routes, for example into
`setNpcData()`. This is also the place for per-NPC settings of your plugin: manifest `settings` are
global only. To merge your data when the user changes the NPC itself, handle `npc.saved`.

## Routes

`$registrar->route('GET', 'notes/{id}', $handler)` answers `/api/v1/plugin/<id>/notes/12`. Methods:
`GET`, `POST`, `PUT`, `PATCH`, `DELETE`. The handler gets a `PluginRoute` (`method`, `path`,
`parameters`, `body`, `query`, `json()`, `fromGame()`) and returns `new ApiResponse($status, $body)`.

Your own SKSE DLL calls its routes through CHIM's connection with `callRoute`
([game-api.md](game-api.md#c-api)), and your Papyrus scripts with
`CHIM_API.CallRoute` ([game-api.md](game-api.md#plugin-routes-and-asks)). Then `fromGame()` is true and
`$route->game` holds the load's `playthrough_id` and `session_id`.

A question that only needs a model's answer needs no route: declare it in `content.asks`
([layout.md](layout.md#content)) and call `CHIM_API.Ask`. chim runs it with `llm()->chat()` (talk) or
the decision model (decide), without loading any PHP of the plugin.

## Workers

A class implementing `Chim\Managers\PluginManager\Api\WorkerInterface` (`name()`, `description()`,
`pendingUnits()`, `run(WorkerLimits): WorkerReport`, all three under `Api\`), registered with `$registrar->worker()` and named in the manifest
`workers`. The supervisor runs it as `<id>:<name>`, and picks up new and removed workers without a
restart. Its exceptions count as plugin failures.

- With `interval_seconds` it runs on that interval.
- `kind: persistent` runs one long process: loop until `$limits->stopRequested()`, and let blocking
  reads time out every few seconds. It restarts after an exit, with a growing wait, and restarts with
  fresh code and settings when the plugin changes. Its error output goes to
  `log/persistent-<id>-<name>.log`.

## Services

Offer an object in `register()`: `$registrar->service('scenes', $object)`. Another plugin gets it in a
handler with `$context->service('my-scenes', 'scenes')`. That plugin must be in its `requires` or
`suggests`; the call returns null when it is missing, off or out of range, so check for null. Keep the
object's methods small and stable: they are your public API.

## Errors

| Exception | When |
|---|---|
| `\InvalidArgumentException` | A bad argument: an undeclared setting, a text too long, an unknown section anchor, a bad turn option, a worker or service you did not declare, an unknown chim setting or a value its checks refuse |
| `\LogicException` | `saveStore()->set()` or `core()->requirePlaythrough()` before a save is loaded; an `llm()`, `tts()`, `stt()` or `vision()` call or a voiced `say()` in a filter, event or action; `llm()`, `tts()`, `stt()`, `vision()` or `game()` in `install()` or `upgrade()` |
| `GameNotConnectedException` | `startTurn()`, `runAction()` or `director()` with no game connected |
| `LlmCallFailedException` | Every `llm()->chat()` route failed |
| `ConnectorCallFailedException` | `stt()` or `vision()` had no usable connector, or its provider failed |

A throw inside a handler counts as one failure of the plugin ([the entry class](#the-entry-class)).

## Compatibility policy

What a plugin written for 1.0.0 can count on in every 1.x release:

- **Stable:** every class, method and constant marked `@api` under `Chim\Managers\PluginManager\Api`,
  the hook names and kinds in `Hooks`, the manifest fields in [plugin.schema.json](plugin.schema.json),
  and the routes and table prefix on this page. Members marked `@internal` (such as the `core()`
  reader constructors) are chim's own and may change.
- **Additive only:** a minor release adds hooks, payload fields, methods, services and manifest fields.
  It never removes or renames one, or changes what an existing one means. Anything that would needs
  plugin API 2.0.
- **Read payload fields with defaults.** A payload may gain fields. A deferred event queued by an older
  chim lacks the newer fields: they read as `""`, `0`, `false`, `[]` or null, and fields you do not
  know are ignored. Do not treat a missing field as an error.
- Your `plugin.json` `"api"` range says which releases you accept: `^1.0` takes every 1.x.
