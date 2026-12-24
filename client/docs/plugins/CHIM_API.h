// CHIM_API.h: C++ interface for SKSE plugins that extend CHIM (chim.dll). Game API level 1.
// chim.dll sends it at kPostPostLoad. Spec: docs/plugins/game-api.md, "C++ API".
#pragma once

#include <cstddef>
#include <cstdint>

namespace RE {
    class Actor;
    class TESForm;
}

namespace ChimApi {
    // SKSE plugin name that sends the interface message.
    inline constexpr const char* SENDER_CHIM = "CHIM";

    // SKSE message type of the interface message: the characters 'CHI1'.
    inline constexpr std::uint32_t MESSAGE_INTERFACE = 0x43484931;

    // What one push to a listener carries.
    enum class PushKind : std::uint32_t {
        // game()->sendModEvent() of the listener's plugin. name is the part after CHIM_Plugin_<snake>_; json is
        // {"str_arg": "<text>", "num_arg": <number>}. The Papyrus mod event is sent as well. It can also
        // be one of chim's own happenings the plugin lists in plugin.json "game_events"; name is then the full event name,
        // such as CHIM_MemoryAdded. name SettingsChanged comes from chim after a save changed the plugin's settings:
        // str_arg is the changed names, comma-joined (cut at a name within 4 KiB), num_arg how many changed.
        MOD_EVENT = 1,
        // A plugin action run in game. name is the action's wire name; json is {"request_id", "actor_form_id",
        // "target_form_id" (0 for none), "value", "args_json"}. Answer with completeRequest. While the plugin has a
        // listener, the action goes here instead of <script>.OnChimAction.
        ACTION = 2,
    };

    // Receives one push for the listener's plugin, on the game thread. name and json are valid only during the call.
    using PushCallback = void (*)(PushKind kind, const char* name, const char* json, void* context);

    // Hears the answer to confirm on the game thread: 1 allowed, 0 cancelled or not shown, -1 no answer in 30 seconds.
    using ConfirmCallback = void (*)(int answer, void* context);

    // Hears how a turn of requestTurn ended, once, on the game thread: result 1 spoken, 0 skipped, -1 failed; reason is
    // a short snake_case word or "". reason is valid only during the call.
    using TurnResultCallback = void (*)(int result, const char* reason, void* context);

    // Hears the answer of callRoute, once, on the game thread. httpStatus 200: the route ran, and routeStatus and
    // bodyJson are its answer. Otherwise routeStatus is 0 and bodyJson is the server's error ({"error": "..."}): 404
    // plugin not enabled or no such route, 409 another load, 400 bad call, 500 server error; httpStatus 0 with bodyJson
    // "null" when no answer came (no connection, or a new load began). bodyJson is valid only during the call.
    // ask answers the same way: routeStatus and bodyJson are the ask's status and answer.
    using RouteCallback = void (*)(int httpStatus, int routeStatus, const char* bodyJson, void* context);

    // Function table sent once at kPostPostLoad. The pointer stays valid until the process exits.
    // Fields are only appended; check size before reading a field added after level 1.
    struct ChimApiV1 {
        // sizeof the struct chim.dll built.
        std::uint32_t size;
        // Same value as CHIM_API.GetApiLevel().
        std::uint32_t level;

        // Same rules as CHIM_API.SendContextEvent. actors and roles hold count entries, at most 16.
        bool (*sendContextEvent)(const char* eventType, RE::Actor* const* actors, const char* const* roles,
                                 std::uint32_t count, const char* payloadJson);

        // Same rules as CHIM_API.RequestTurn. detailsJson may be nullptr. callback (nullptr for none) is called once
        // after a true return; the mod event CHIM_PluginTurnResult is sent as well.
        bool (*requestTurn)(RE::Actor* speaker, const char* eventType, const char* detailsJson, bool inCombat,
                            TurnResultCallback callback, void* context);

        // Same rules as CHIM_API.SetMouthBusy. False only for a null actor.
        bool (*setMouthBusy)(RE::Actor* actor, bool busy);

        // Same rules as CHIM_API.IsMouthBusy.
        bool (*isMouthBusy)(RE::Actor* actor);

        // Same rules as CHIM_API.BeginOverride and CHIM_API.EndOverride.
        bool (*beginOverride)(RE::Actor* actor, const char* key, const char* value, const char* scopeId);
        bool (*endOverride)(const char* scopeId);

        // Same rules as CHIM_API.ReleaseActor and CHIM_API.ResumeActor.
        bool (*releaseActor)(RE::Actor* actor, const char* scopeId);
        bool (*resumeActor)(const char* scopeId);

        // Same rules as CHIM_API.Confirm. With callback the answer goes to it instead of the CHIM_Confirmed mod event;
        // a prompt that could not be shown after a true return answers 0.
        bool (*confirm)(RE::Actor* actor, const char* text, const char* token, ConfirmCallback callback, void* context);

        // Same codes as CHIM_API.GetPluginStatus.
        int (*pluginStatus)(const char* id);

        // Same as CHIM_API.GetPluginVersion, written like pluginSetting.
        std::size_t (*pluginVersion)(const char* id, char* buffer, std::size_t bufferSize);

        // Same rules as CHIM_API.IsPluginEnabled. minVersion nullptr or "" accepts any version.
        bool (*isPluginEnabled)(const char* id, const char* minVersion);

        // Writes the setting as NUL-terminated text into buffer and returns its full length.
        // Returns 0 when unknown. A result >= bufferSize means the copy was cut.
        std::size_t (*pluginSetting)(const char* id, const char* key, char* buffer, std::size_t bufferSize);

        // Same rules as CHIM_API.SetActorState. text nullptr or "" clears the key.
        bool (*setActorState)(RE::Actor* actor, const char* key, const char* text, std::uint32_t ttlSeconds);

        // Same rules as CHIM_API.ClearActorState.
        bool (*clearActorState)(RE::Actor* actor, const char* key);

        // Adds a listener for pushes to pluginId. Returns a handle, or 0 when refused.
        std::uint64_t (*addPushListener)(const char* pluginId, PushCallback callback, void* context);

        // Removes a listener. Unknown handles are ignored. A call already running on the game thread may still finish.
        void (*removePushListener)(std::uint64_t handle);

        // Same rules as CHIM_API.CompleteRequest.
        bool (*completeRequest)(const char* requestId, const char* status, const char* detail);

        // Same as CHIM_API.GetHostilesNearPlayer. Game thread only; -1 on any other thread.
        int (*hostilesNearPlayer)(float radius);

        // Same as CHIM_API.IsInputCaptured. Game thread only; false on any other thread.
        bool (*isInputCaptured)();

        // Calls a route of pluginId's server half through CHIM's connection, for the load being played. method is GET,
        // POST, PUT, PATCH or DELETE; path is what follows /api/v1/plugin/<id>/, at most 512 bytes and without '?';
        // queryJson is a JSON object of string values, or nullptr or "" for none; bodyJson is any JSON value (a JSON
        // string reaches the route as written), or nullptr or "" for none. The call is at most 64 KiB and at most 16
        // calls wait at once. Any thread. False when refused, with no callback; otherwise callback (nullptr for none) is
        // called once.
        bool (*callRoute)(const char* pluginId, const char* method, const char* path, const char* queryJson, const char* bodyJson,
                          RouteCallback callback, void* context);

        // Same as CHIM_API.FindNearbyActor. Game thread only; nullptr on any other thread.
        RE::Actor* (*findNearbyActor)(const char* name, float radius);

        // Same rules as CHIM_API.ClearActorStateForAll.
        bool (*clearActorStateForAll)(const char* key);

        // Same rules and codes as CHIM_API.RegisterInteractAction, UnregisterInteractAction, IsInteractActionPending and
        // CompleteInteractAction. handler is a form whose script has Event OnChimInteractAction; the action runs there.
        // Game thread only; registerInteractAction answers 0 and the others false on any other thread.
        std::int32_t (*registerInteractAction)(RE::TESForm* handler, const char* actionId, const char* description, std::int32_t targetFlags,
                                               std::int32_t itemRequirement, float minValue, float maxValue, bool wholeNumber);
        bool (*unregisterInteractAction)(RE::TESForm* handler, const char* actionId);
        bool (*isInteractActionPending)(RE::TESForm* handler, const char* requestId, std::int32_t step);
        bool (*completeInteractAction)(RE::TESForm* handler, const char* requestId, std::int32_t step, const char* status, const char* detail);

        // Same as CHIM_API.GetArgString and GetSettingString, written like pluginSetting.
        std::size_t (*argString)(const char* argsJson, const char* name, char* buffer, std::size_t bufferSize);
        std::size_t (*settingString)(const char* argsJson, const char* name, const char* defaultValue, char* buffer, std::size_t bufferSize);

        // Same as CHIM_API.GetSettingInt, GetSettingFloat and GetSettingBool.
        std::int32_t (*settingInt)(const char* argsJson, const char* name, std::int32_t defaultValue);
        float (*settingFloat)(const char* argsJson, const char* name, float defaultValue);
        bool (*settingBool)(const char* argsJson, const char* name, bool defaultValue);

        // Asks one question askName of pluginId's "content.asks" file, with argsJson (a JSON object of at most 2 KiB
        // filling the prompt's {{name}} values, or nullptr or "" for none). The server asks the model and the answer
        // reaches callback once, on the game thread: routeStatus 200 and bodyJson {"ask", "kind": "talk", "text"} or
        // {"ask", "kind": "decide", "choice", "source", "reason", "probability"}; otherwise {"error": "..."}. Counts
        // against the same 16 waiting calls as callRoute. Any thread. False when refused, with no callback.
        bool (*ask)(const char* pluginId, const char* askName, const char* argsJson, RouteCallback callback, void* context);

        // Form-id entries: the same calls as the RE::Actor* and RE::TESForm* entries above, for callers that do not use
        // CommonLibSSE. A form id is the game's runtime id, load order included. An id that is 0 or not a loaded actor
        // (or, for a handler, not a loaded form) counts as nullptr. Same threads as the entry each one names.

        // The runtime form id of localId (the id within plugin, without the load order byte) in the game file plugin,
        // such as "Skyrim.esm" and 0x14; 0 when that file is not loaded. Any thread after the game data loaded.
        std::uint32_t (*formIdOf)(const char* plugin, std::uint32_t localId);

        // sendContextEvent with actorFormIds in place of actors.
        bool (*sendContextEventById)(const char* eventType, const std::uint32_t* actorFormIds, const char* const* roles,
                                     std::uint32_t count, const char* payloadJson);

        // requestTurn, setMouthBusy and isMouthBusy by the actor's form id.
        bool (*requestTurnById)(std::uint32_t speakerFormId, const char* eventType, const char* detailsJson, bool inCombat,
                                TurnResultCallback callback, void* context);
        bool (*setMouthBusyById)(std::uint32_t actorFormId, bool busy);
        bool (*isMouthBusyById)(std::uint32_t actorFormId);

        // beginOverride, releaseActor and confirm by the actor's form id.
        bool (*beginOverrideById)(std::uint32_t actorFormId, const char* key, const char* value, const char* scopeId);
        bool (*releaseActorById)(std::uint32_t actorFormId, const char* scopeId);
        bool (*confirmById)(std::uint32_t actorFormId, const char* text, const char* token, ConfirmCallback callback, void* context);

        // setActorState and clearActorState by the actor's form id.
        bool (*setActorStateById)(std::uint32_t actorFormId, const char* key, const char* text, std::uint32_t ttlSeconds);
        bool (*clearActorStateById)(std::uint32_t actorFormId, const char* key);

        // findNearbyActor, answering the actor's form id, 0 for none. Game thread only; 0 on any other thread.
        std::uint32_t (*findNearbyActorId)(const char* name, float radius);

        // The four Interact chooser entries by the handler form's id.
        std::int32_t (*registerInteractActionById)(std::uint32_t handlerFormId, const char* actionId, const char* description,
                                                   std::int32_t targetFlags, std::int32_t itemRequirement, float minValue, float maxValue,
                                                   bool wholeNumber);
        bool (*unregisterInteractActionById)(std::uint32_t handlerFormId, const char* actionId);
        bool (*isInteractActionPendingById)(std::uint32_t handlerFormId, const char* requestId, std::int32_t step);
        bool (*completeInteractActionById)(std::uint32_t handlerFormId, const char* requestId, std::int32_t step, const char* status,
                                           const char* detail);

        // Same as CHIM_API.GetArgInt, GetArgFloat and GetArgBool: an action's top-level typed arguments.
        std::int32_t (*argInt)(const char* argsJson, const char* name, std::int32_t defaultValue);
        float (*argFloat)(const char* argsJson, const char* name, float defaultValue);
        bool (*argBool)(const char* argsJson, const char* name, bool defaultValue);

        // Same rules as CHIM_API.SetAnimationBusy, IsAnimationBusy, SetLocked and IsLocked. The setters return
        // false only for a refused actor. Check size before reading them.
        bool (*setAnimationBusy)(RE::Actor* actor, bool busy);
        bool (*isAnimationBusy)(RE::Actor* actor);
        bool (*setLocked)(RE::Actor* actor, bool locked);
        bool (*isLocked)(RE::Actor* actor);
        bool (*setAnimationBusyById)(std::uint32_t actorFormId, bool busy);
        bool (*isAnimationBusyById)(std::uint32_t actorFormId);
        bool (*setLockedById)(std::uint32_t actorFormId, bool locked);
        bool (*isLockedById)(std::uint32_t actorFormId);

        // Same as CHIM_API.GetPluginSettingInt, GetPluginSettingFloat and GetPluginSettingBool: setting key of plugin id
        // as that type, or defaultValue when it is unknown or of another type. Any thread. Check size before reading them.
        std::int32_t (*pluginSettingInt)(const char* id, const char* key, std::int32_t defaultValue);
        float (*pluginSettingFloat)(const char* id, const char* key, float defaultValue);
        bool (*pluginSettingBool)(const char* id, const char* key, bool defaultValue);
    };
}
