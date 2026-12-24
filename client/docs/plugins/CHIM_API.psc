Scriptname CHIM_API Hidden
{Game API for CHIM plugins, game API level 1. chim.dll registers these natives.
Compile against this file; never ship CHIM_API.pex, the CHIM mod ships it.
Spec: docs/plugins/game-api.md}

; ----- Host -----

; Returns 1, or 0 when chim.dll is not loaded. 1 is the interface number (as in the C++ ChimApiV1); it changes
; only when the game API breaks.
Int Function GetApiVersion() Global Native

; Returns the game API level, 1 now. Level 1 is the first release and has every function in this file. Each
; release that adds functions adds 1.
Int Function GetApiLevel() Global Native

; Mod event CHIM_Ready comes once per load or new game, when these natives accept calls: strArg = the game client
; id, "chim" for CHIM; numArg = 1, the interface number.

; ----- Events and turns -----

; Records one context event "plugin.<id>.<name>" declared by an enabled plugin. actors and roles have
; the same length, at most 16. payloadJson is a JSON object of at most 16 KiB with a "text".
; Returns True when sent. The server may still refuse the event; its log then names the plugin
; (plugin_event_refused, with the reason).
Bool Function SendContextEvent(String eventType, Actor[] actors, String[] roles, String payloadJson) Global Native

; Asks speaker to take one turn about a plugin event "plugin.<id>.<name>". The owner plugin answers on the
; server in plugin.turn.requested: a short line, a full turn, or a skip. detailsJson is a JSON object of at
; most 2 KiB, or "". inCombat lets the turn be asked for and played while the player or the speaker fights.
; Returns True when queued. Every True return ends with mod event CHIM_PluginTurnResult (sender = speaker,
; strArg = JSON with plugin_id, event, turn_id, speaker_character_id, status, reason, in_combat; numArg 1 spoken,
; 0 skipped, -1 failed).
Bool Function RequestTurn(Actor speaker, String eventType, String detailsJson, Bool inCombat) Global Native

; ----- Busy mouth and overrides -----

; Marks or clears an NPC whose mouth an animation uses. The server is told. Marks end on load.
Function SetMouthBusy(Actor npc, Bool busy) Global Native

; Returns True while npc is marked busy.
Bool Function IsMouthBusy(Actor npc) Global Native

; Starts a scoped override: key "mute", "busy", "listen_distance" or "comment_cooldown". Ends on
; EndOverride, a game load, or when the player enters another interior cell or worldspace. Refuses the
; player. Returns True when applied.
Bool Function BeginOverride(Actor npc, String key, String value, String scopeId) Global Native

; Ends every override started with scopeId. Returns True when one was active.
Bool Function EndOverride(String scopeId) Global Native

; ----- Scene locks -----

; While busy is True, CHIM sends npc no animation: no talking gestures, action idles, stumbles or paired idles.
; Stays until SetAnimationBusy(npc, False) or a load.
Function SetAnimationBusy(Actor npc, Bool busy) Global Native

; Returns True while npc is marked animation-busy.
Bool Function IsAnimationBusy(Actor npc) Global Native

; While locked is True, npc does not talk: its AI lines are skipped and the server does not pick it.
; A line already playing finishes. Refuses the player. Stays until SetLocked(npc, False) or a load.
Function SetLocked(Actor npc, Bool locked) Global Native

; Returns True while npc is locked from talking.
Bool Function IsLocked(Actor npc) Global Native

; ----- NPC control -----

; Stops CHIM's companion orders, Background Life driving and schedule tasks for npc until ResumeActor
; or a game load. Returns True when released.
Bool Function ReleaseActor(Actor npc, String scopeId) Global Native

; Gives control back to CHIM for the NPC released with scopeId. Returns True when one was released.
Bool Function ResumeActor(String scopeId) Global Native

; ----- Player confirmation -----

; Shows Allow and Cancel with text. The answer arrives as mod event CHIM_Confirmed (strArg = token,
; numArg 1 allowed, 0 cancelled, -1 timed out). Returns False when the prompt cannot be shown.
Bool Function Confirm(Actor npc, String text, String token) Global Native

; ----- Plugin status and settings -----

; Returns 0 disabled (not by the player: new, absent, unlinked or folder missing) or unknown, 1 pending,
; 2 enabled, 3 disabled by the player, 4 incompatible, 5 failed, 6 missing a required game file.
Int Function GetPluginStatus(String id) Global Native

; Returns the version the game knows for id, or "".
String Function GetPluginVersion(String id) Global Native

; Returns True when id is enabled and at least minVersion ("" = any version).
Bool Function IsPluginEnabled(String id, String minVersion) Global Native

; Returns the current value of a plugin setting as text, or "" when unknown.
String Function GetPluginSetting(String id, String key) Global Native

; Each returns the current value of a plugin setting, or default when it is unknown or of another type. Int takes a
; whole number, Float any number, Bool only true or false. Secrets are never in the game and read as default.
Int Function GetPluginSettingInt(String id, String key, Int default) Global Native
Float Function GetPluginSettingFloat(String id, String key, Float default) Global Native
Bool Function GetPluginSettingBool(String id, String key, Bool default) Global Native

; Mod event CHIM_Plugin_<snake id>_SettingsChanged (the id with - as _) comes after a save changed the plugin's
; settings, in game or on the web page, once the new values are readable: strArg = the changed names, comma-joined
; (cut at a name within 4 KiB); numArg = how many changed. Only CHIM sends it.

; ----- Live actor state -----

; Shows a short fact (1-160 characters) about npc in nearby NPCs' prompts for ttlSeconds (1-3600), or with
; ttlSeconds 0 until ClearActorState: the server keeps it for the whole playthrough, across loads.
; key is "<plugin id>.<name>". npc may be the player. Returns True when set.
Bool Function SetActorState(Actor npc, String key, String text, Int ttlSeconds) Global Native

; Removes a fact set by SetActorState, also one kept from an earlier load. Returns True when the removal was
; queued, False for a bad npc or key.
Bool Function ClearActorState(Actor npc, String key) Global Native

; Removes key from every actor of the playthrough, kept and timed facts alike. Call it in a load
; script before publishing the loaded save's states again. Returns True when queued, False for a bad key.
Bool Function ClearActorStateForAll(String key) Global Native

; ----- Actions -----

; Reports the outcome of a plugin action chim.dll passed to <script>.OnChimAction. status is
; succeeded, failed, skipped or unknown; detail at most 200 bytes. Exactly one call returns True.
Bool Function CompleteRequest(String requestId, String status, String detail) Global Native

; Returns the top-level string value name of argsJson, such as "target" or "item", or "" when it is missing,
; not a string, or argsJson is bad or longer than 4096 bytes.
String Function GetArgString(String argsJson, String name) Global Native

; Each returns the top-level value name of argsJson, such as an action's typed argument, or default when it is
; missing, of another type, or argsJson is bad or longer than 4096 bytes. Int takes a whole number, Float any
; number, Bool only true or false.
Int Function GetArgInt(String argsJson, String name, Int default) Global Native
Float Function GetArgFloat(String argsJson, String name, Float default) Global Native
Bool Function GetArgBool(String argsJson, String name, Bool default) Global Native

; Each returns setting name from the "settings" object of argsJson, or default when it is missing, of another type,
; or argsJson is bad or longer than 4096 bytes. Int takes a whole number, Float any number, Bool only
; true or false.
String Function GetSettingString(String argsJson, String name, String default) Global Native
Int Function GetSettingInt(String argsJson, String name, Int default) Global Native
Float Function GetSettingFloat(String argsJson, String name, Float default) Global Native
Bool Function GetSettingBool(String argsJson, String name, Bool default) Global Native

; ----- Load hook -----

; A plugin whose plugin.json names "load_script" gets that script's global function called once per game
; load while the plugin is enabled, also when its status arrives after the load:
;   Function OnChimGameLoaded() Global

; ----- Interact chooser actions (game only) -----

; Registrations belong to the current game load only and are discarded when a save is loaded or a new
; game starts. CHIM sends the mod event "CHIM_InteractActionsReady" once per load when it is ready: in
; OnInit and in a player alias's OnPlayerLoadGame, call RegisterForModEvent("CHIM_InteractActionsReady", ...),
; register immediately, and register again whenever the event arrives.
;
; actionId: "namespace:action", lowercase letters, digits and underscores, each part 1-31 characters,
;   starting with a letter. The namespace "chim" is reserved. One handler form owns an ID per load.
; description: 1-240 bytes of UTF-8 without control characters. It is shown to the player as data.
; targetFlags: sum of 1 (living actor), 2 (dead actor), 4 (non-actor reference).
; itemRequirement: 0 optional, 1 a selected inventory item is required, 2 no item may be selected.
; minValue/maxValue: finite inclusive bounds within -1000000 to 1000000. wholeNumber requires integers.
;
; Returns 1 registered, 2 updated by the same handler, or an error: -1 invalid handler, -2 invalid ID,
; -3 invalid description, -4 invalid target flags, -5 invalid item requirement, -6 invalid bounds,
; -7 ID owned by another handler, -8 registry full.
Int Function RegisterInteractAction(Form handler, String actionId, String description, Int targetFlags, Int itemRequirement, Float minValue, Float maxValue, Bool wholeNumber) Global Native

; Removes an action registered by handler. Returns True when handler owned it.
Bool Function UnregisterInteractAction(Form handler, String actionId) Global Native

; When the player starts one registered action in the Interact chooser, or a free-text Interact plan runs it
; as a step, CHIM sends one event to the owning handler form:
;   Event OnChimInteractAction(String requestId, Int step, String actionId, ObjectReference target, Form itemBase, Float value)
; itemBase is read-only context: the base form of the selected item, or None. Never move or remove inventory
; through it.
;
; IsInteractActionPending is the live check: True only while this handler's exact request step is open,
; before its 15-second real-time deadline, while this handler still owns the registration and the target
; is still loaded and eligible.
Bool Function IsInteractActionPending(Form handler, String requestId, Int step) Global Native

; Reports "succeeded", "failed", "skipped" or "unknown" with up to 200 bytes of detail for the attempt
; captured at dispatch. Exactly one call returns True; a second call, a stale id or step, another form, a
; new load or a passed deadline returns False. CHIM records "unknown" if no result arrives within 15 seconds.
Bool Function CompleteInteractAction(Form handler, String requestId, Int step, String status, String detail) Global Native

; ----- Player surroundings and input -----

; Returns how many living actors within radius game units of the player are hostile to the player or in
; combat. radius is 1 to 8192. Returns -1 for a radius out of range or while no game is loaded.
Int Function GetHostilesNearPlayer(Float radius) Global Native

; Returns the loaded actor nearest the player whose name is name (case and outer spaces ignored): in the player's
; interior cell, or outdoors within radius game units (1 to 8192). "player" or the player's own name returns the player.
; A living actor wins over a dead one. Returns None when none matches, for a bad name or radius, or while no game is loaded.
Actor Function FindNearbyActor(String name, Float radius) Global Native

; Returns True while a CHIM window (chat, prompts, menus) has the keyboard, so hotkeys should not act.
Bool Function IsInputCaptured() Global Native

; ----- Plugin routes and asks -----

; Calls a route of pluginId's server half, for the load being played. method is GET, POST, PUT, PATCH or DELETE;
; path is what follows /api/v1/plugin/<id>/, at most 512 bytes, without "?", and is lowercased (Papyrus may change a
; string's case, so send case-sensitive values in bodyJson). queryJson is a JSON object of string values or "";
; bodyJson is any JSON value or "". At most 16 calls and asks wait at once. Returns True when sent. Every True return
; ends with one mod event CHIM_RouteAnswered: strArg = JSON {token, plugin_id, http_status, route_status, body},
; where body is the route's answer as JSON text (cut, with "truncated": true, so strArg stays within 4 KiB), and
; numArg = route_status. http_status 200 means the route ran; 0 means no answer came (no connection, or a new load).
Bool Function CallRoute(String pluginId, String method, String path, String queryJson, String bodyJson, String token) Global Native

; Asks one question askName of pluginId's "content.asks" file. argsJson is a JSON object of at most 2 KiB whose values
; fill the prompt's {{name}} placeholders, or "". A talk ask answers model text; a decide ask answers one of its
; options, picked by CHIM's decision model, or its fallback. Never waits: returns True when sent, and every True return
; ends with one mod event CHIM_AskAnswered: strArg = JSON {token, plugin_id, ask, http_status, status, kind, choice,
; source, error, text}, every field a string except the two statuses, so GetArgString reads them; numArg = status:
; 200 answered, 400 bad or missing args, 404 unknown ask or plugin not enabled, 429 over the plugin's ask rate, 503 the
; model failed (talk only), 0 no answer came.
Bool Function Ask(String pluginId, String askName, String argsJson, String token) Global Native
