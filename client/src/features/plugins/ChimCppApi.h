// The C++ interface other SKSE plugins use instead of CHIM_API Papyrus calls (docs/plugins/game-api.md, "C++ API").
// At kPostPostLoad chim.dll sends one SKSE message from sender "CHIM": type ChimApi::MESSAGE_INTERFACE with a pointer to
// the ChimApiV1 table of CHIM_API.h, a byte copy of docs/plugins/CHIM_API.h. Each table entry checks and copies its
// arguments and calls the same code as the matching CHIM_API native. This class also keeps the push listeners that hear
// a plugin's mod events and its actions run in game. CHIM_API.CallRoute and CHIM_API.Ask send through sendRoute and
// sendAsk here too, so Papyrus and C++ share one implementation and one limit.

#pragma once

#include "features/plugins/CHIM_API.h"

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <stop_token>
#include <string>
#include <vector>

namespace chim {
    struct ApiResponse;

    // The one C++ interface table of chim.dll and its push listeners. Public methods are safe from any thread unless noted.
    class ChimCppApi {
    public:
        // Most listeners at once, and most context events and turns queued for the game thread at once.
        static constexpr std::size_t MAX_LISTENERS = 64;
        static constexpr std::size_t MAX_QUEUED_CALLS = 64;
        // Most route calls waiting for the server at once, and the largest call body.
        static constexpr std::size_t MAX_ROUTE_CALLS = 16;
        static constexpr std::size_t MAX_ROUTE_BYTES = 64 * 1024;
        static constexpr std::size_t MAX_ROUTE_PATH_BYTES = 512;
        static constexpr auto ROUTE_PATH = "/api/v1/plugins/route";
        // The longest args JSON of one ask; the server takes at most 2 KiB.
        static constexpr std::size_t MAX_ASK_ARGS_BYTES = 2048;

        // Hears a route call's or ask's answer once, on the game thread: the HTTP status, the route's status and its
        // body as JSON text, as RouteCallback documents them.
        using RouteDone = std::function<void(int argHttpStatus, int argRouteStatus, const std::string& argBodyJson)>;

        // Returns the shared instance. It lives for the whole process, so the table pointer handed out stays valid.
        static ChimCppApi& get();

        // Main thread at kPostPostLoad: sends the table to every plugin listening to sender "CHIM". Once only.
        void announce();

        // True when an SKSE plugin listens for pushes to argPluginId.
        bool hasListener(const std::string& argPluginId);

        // Game thread: calls every listener of argPluginId with one push. A listener that throws is logged and kept.
        void deliver(const std::string& argPluginId, ChimApi::PushKind argKind, const std::string& argName, const std::string& argJson);

        // Any thread: checks and sends one route call of argPluginId (callRoute's rules). argCaller names the caller in
        // log lines. False when refused, without argDone; otherwise argDone (may be empty) hears the answer once.
        bool sendRoute(const std::string& argPluginId, const std::string& argMethod, const std::string& argPath, const std::string& argQueryJson,
            const std::string& argBodyJson, RouteDone argDone, const char* argCaller);

        // Any thread: checks and sends one "content.asks" question of argPluginId with argArgsJson (a JSON object, or ""
        // for none) outside the ordered queue, on its own thread, since the server waits for a model. It counts against
        // the same MAX_ROUTE_CALLS. False when refused, without argDone; otherwise argDone (may be empty) hears the answer.
        // The ask thread stops waiting as soon as the load ends (cancelAsks()), so none outlives the game it served.
        bool sendAsk(const std::string& argPluginId, const std::string& argAskName, const std::string& argArgsJson, RouteDone argDone,
            const char* argCaller);

        // Any thread, when the load ends: cancels every ask still waiting for the server. Their callers hear a withdrawn
        // answer, and the threads end within moments instead of waiting out the model timeout.
        void cancelAsks();

    private:
        // One registered listener.
        struct Listener {
            std::uint64_t         handle = 0;
            std::string           pluginId;
            ChimApi::PushCallback callback = nullptr;
            void*                 context = nullptr;
        };

        ChimCppApi();

        // Takes one place on the game-thread queue of context events and turns; false when it is full.
        bool reserveCall();

        // Gives the place back after the call was refused, or queues its release behind the call's own game task.
        void finishCall(bool argQueued);

        // The table entries. Each logs why it refuses; see CHIM_API.h for their rules.
        static bool sendContextEvent(const char* argEventType, RE::Actor* const* argActors, const char* const* argRoles, std::uint32_t argCount,
            const char* argPayloadJson);
        static bool requestTurn(RE::Actor* argSpeaker, const char* argEventType, const char* argDetailsJson, bool argInCombat,
            ChimApi::TurnResultCallback argCallback, void* argContext);
        static bool setMouthBusy(RE::Actor* argActor, bool argBusy);
        static bool setAnimationBusy(RE::Actor* argActor, bool argBusy);
        static bool isAnimationBusy(RE::Actor* argActor);
        static bool setLocked(RE::Actor* argActor, bool argLocked);
        static bool isLocked(RE::Actor* argActor);
        static bool setActorState(RE::Actor* argActor, const char* argKey, const char* argText, std::uint32_t argTtlSeconds);
        static int pluginStatus(const char* argId);
        static std::size_t pluginSetting(const char* argId, const char* argKey, char* argBuffer, std::size_t argBufferSize);
        static std::uint64_t addPushListener(const char* argPluginId, ChimApi::PushCallback argCallback, void* argContext);
        static void removePushListener(std::uint64_t argHandle);
        static bool isMouthBusy(RE::Actor* argActor);
        static bool beginOverride(RE::Actor* argActor, const char* argKey, const char* argValue, const char* argScopeId);
        static bool endOverride(const char* argScopeId);
        static bool releaseActor(RE::Actor* argActor, const char* argScopeId);
        static bool resumeActor(const char* argScopeId);
        static bool confirm(RE::Actor* argActor, const char* argText, const char* argToken, ChimApi::ConfirmCallback argCallback, void* argContext);
        static std::size_t pluginVersion(const char* argId, char* argBuffer, std::size_t argBufferSize);
        static bool isPluginEnabled(const char* argId, const char* argMinVersion);
        static bool clearActorState(RE::Actor* argActor, const char* argKey);
        static bool completeRequest(const char* argRequestId, const char* argStatus, const char* argDetail);
        static int hostilesNearPlayer(float argRadius);
        static bool isInputCaptured();
        static bool callRoute(const char* argPluginId, const char* argMethod, const char* argPath, const char* argQueryJson,
            const char* argBodyJson, ChimApi::RouteCallback argCallback, void* argContext);
        static RE::Actor* findNearbyActor(const char* argName, float argRadius);
        static bool clearActorStateForAll(const char* argKey);
        static std::int32_t registerInteractAction(RE::TESForm* argHandler, const char* argActionId, const char* argDescription, std::int32_t argTargetFlags,
            std::int32_t argItemRequirement, float argMinValue, float argMaxValue, bool argWholeNumber);
        static bool unregisterInteractAction(RE::TESForm* argHandler, const char* argActionId);
        static bool isInteractActionPending(RE::TESForm* argHandler, const char* argRequestId, std::int32_t argStep);
        static bool completeInteractAction(RE::TESForm* argHandler, const char* argRequestId, std::int32_t argStep, const char* argStatus,
            const char* argDetail);
        static std::size_t argString(const char* argArgsJson, const char* argName, char* argBuffer, std::size_t argBufferSize);
        static std::size_t settingString(const char* argArgsJson, const char* argName, const char* argDefault, char* argBuffer, std::size_t argBufferSize);
        static std::int32_t settingInt(const char* argArgsJson, const char* argName, std::int32_t argDefault);
        static float settingFloat(const char* argArgsJson, const char* argName, float argDefault);
        static bool settingBool(const char* argArgsJson, const char* argName, bool argDefault);
        static std::int32_t argInt(const char* argArgsJson, const char* argName, std::int32_t argDefault);
        static std::int32_t pluginSettingInt(const char* argId, const char* argKey, std::int32_t argDefault);
        static float pluginSettingFloat(const char* argId, const char* argKey, float argDefault);
        static bool pluginSettingBool(const char* argId, const char* argKey, bool argDefault);
        static float argFloat(const char* argArgsJson, const char* argName, float argDefault);
        static bool argBool(const char* argArgsJson, const char* argName, bool argDefault);
        static bool ask(const char* argPluginId, const char* argAskName, const char* argArgsJson, ChimApi::RouteCallback argCallback, void* argContext);
        // The form-id entries: each looks the form up and calls its pointer entry above.
        static std::uint32_t formIdOf(const char* argPlugin, std::uint32_t argLocalId);
        static bool sendContextEventById(const char* argEventType, const std::uint32_t* argActorFormIds, const char* const* argRoles, std::uint32_t argCount,
            const char* argPayloadJson);
        static bool requestTurnById(std::uint32_t argSpeakerFormId, const char* argEventType, const char* argDetailsJson, bool argInCombat,
            ChimApi::TurnResultCallback argCallback, void* argContext);
        static bool setMouthBusyById(std::uint32_t argActorFormId, bool argBusy);
        static bool isMouthBusyById(std::uint32_t argActorFormId);
        static bool setAnimationBusyById(std::uint32_t argActorFormId, bool argBusy);
        static bool isAnimationBusyById(std::uint32_t argActorFormId);
        static bool setLockedById(std::uint32_t argActorFormId, bool argLocked);
        static bool isLockedById(std::uint32_t argActorFormId);
        static bool beginOverrideById(std::uint32_t argActorFormId, const char* argKey, const char* argValue, const char* argScopeId);
        static bool releaseActorById(std::uint32_t argActorFormId, const char* argScopeId);
        static bool confirmById(std::uint32_t argActorFormId, const char* argText, const char* argToken, ChimApi::ConfirmCallback argCallback,
            void* argContext);
        static bool setActorStateById(std::uint32_t argActorFormId, const char* argKey, const char* argText, std::uint32_t argTtlSeconds);
        static bool clearActorStateById(std::uint32_t argActorFormId, const char* argKey);
        static std::uint32_t findNearbyActorId(const char* argName, float argRadius);
        static std::int32_t registerInteractActionById(std::uint32_t argHandlerFormId, const char* argActionId, const char* argDescription,
            std::int32_t argTargetFlags, std::int32_t argItemRequirement, float argMinValue, float argMaxValue, bool argWholeNumber);
        static bool unregisterInteractActionById(std::uint32_t argHandlerFormId, const char* argActionId);
        static bool isInteractActionPendingById(std::uint32_t argHandlerFormId, const char* argRequestId, std::int32_t argStep);
        static bool completeInteractActionById(std::uint32_t argHandlerFormId, const char* argRequestId, std::int32_t argStep, const char* argStatus,
            const char* argDetail);

        // Takes one place among the route calls and asks waiting for the server; false when MAX_ROUTE_CALLS wait already.
        bool reserveRoute();

        // API worker or ask thread: gives the route place back, logs the answer (ask_answered when argAsk) and hands it to
        // argDone on the game thread.
        static void answerRoute(const char* argCaller, const std::string& argPluginId, const ApiResponse& argResponse, const RouteDone& argDone,
            bool argAsk);

        ChimApi::ChimApiV1         table{};
        bool                       announced = false;
        std::mutex                 mutex;
        // Under mutex: the listeners and the next handle to hand out.
        std::vector<Listener>      listeners;
        std::uint64_t              nextHandle = 1;
        // Context events and turns queued for the game thread and not run yet.
        std::atomic<std::size_t>   queuedCalls{0};
        // Route calls and asks sent and not answered yet.
        std::atomic<std::size_t>   routeCalls{0};
        // Under mutex: the stop every ask of the current load shares; cancelAsks() fires it and starts a new one.
        std::shared_ptr<std::stop_source> askStop = std::make_shared<std::stop_source>();
    };
}
