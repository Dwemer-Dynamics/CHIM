// The one place where the plugin subscribes to events: SKSE messages (data loaded, new game,
// save loaded), the script events of RE::ScriptEventSourceHolder and the server socket. Reading
// registerScriptEvents() tells which game events the plugin listens to.

#pragma once

#include <nlohmann/json.hpp>

#include <functional>
#include <source_location>
#include <utility>

namespace chim {
    struct ApiResponse;

    // Forwards one game event type to a callback. The game calls ProcessEvent on its main thread,
    // so the callback must be quick: hand network or disk work to a worker instead of doing it here.
    template <class EventType>
    class CallbackEventSink : public RE::BSTEventSink<EventType> {
    public:
        using Callback = std::function<void(const EventType&)>;

        // Keeps the callback that every event of this type is passed to.
        explicit CallbackEventSink(Callback argCallback) : callback(std::move(argCallback)) {}

        // Called by the game for each event; a null event is ignored.
        RE::BSEventNotifyControl ProcessEvent(const EventType* argEvent, RE::BSTEventSource<EventType>*) override {
            if (argEvent) {
                callback(*argEvent);
            }
            return RE::BSEventNotifyControl::kContinue;
        }

    private:
        Callback callback;
    };

    // Subscribes the plugin to SKSE messages and game events, and routes each one to the module
    // that handles it.
    class GameEvents {
    public:
        // Registers the SKSE message listener. Called once from the plugin entry point. Returns false
        // when SKSE has no messaging interface, in which case no game event will ever arrive.
        static bool start();

        // Route optional gesture callbacks through the bounded game queue.
        static std::string vrStatus(RE::StaticFunctionTag*, std::int32_t argRow);
        static void vrGesture(RE::StaticFunctionTag*, std::string argAction);

        // Server socket connected (socket thread). A new connection may be a restarted server, so
        // the plugin manifest is sent again from the game thread.
        static void onServerConnected();

        // Server socket attempt failed or the open link dropped (socket thread). Passed on to
        // ConnectionNotice, which tells the player once per outage.
        static void onServerDisconnected(bool argWasOpen, const std::string& argDetail);

        // A queued API request finished (API worker); forward its status without retaining the response.
        static void onApiResult(const ApiResponse& argResponse, const std::string& argPath);

        // One JSON message from the server (socket thread). Routes each notification type, such as
        // npc.add.result, to the feature that handles it, and game calls (rpc.request) to RpcDispatcher.
        static void onServerMessage(const nlohmann::json& argMessage);

        // Any thread: true once the native hook or the VR input fallback supplies player updates.
        // Every automatic narrator feature (welcome, book readings and summaries, random and bored lines, quest
        // comments, Smart Wait and the authored sync retry) runs from that update, so callers refuse or fall back
        // while it is false rather than arming work that would never start.
        static bool playerUpdateHooked();

        // Game thread. Push-to-talk or open mic started after load, from a key first bound in the MCM: the
        // player update that already runs polls their keys and the microphone from now on, as if the key had
        // been set at load.
        static void enableVoicePolling();

    private:
        // Handles SKSE lifecycle messages on the game's main thread.
        static void onSkseMessage(SKSE::MessagingInterface::Message* argMessage);

        // Adds every script event sink. Runs once, on kDataLoaded, when the event holder exists.
        static void registerScriptEvents();

        // Creates the Utilities window and connects its tools, such as the voice export. kDataLoaded only.
        static void initUtilities();

        // Subscribes argCallback to EventType. The sink lives for the whole process, because the
        // game keeps a pointer to it and the plugin is never unloaded. A runtime without that event
        // (Skyrim VR has no fast travel end event) is skipped and logged.
        template <class EventType>
        static void listen(typename CallbackEventSink<EventType>::Callback argCallback) {
            auto* source = RE::ScriptEventSourceHolder::GetSingleton()->GetEventSource<EventType>();
            if (!source) {
                spdlog::warn("script_event_unavailable listener={}", std::source_location::current().function_name());
                return;
            }
            source->AddEventSink(new CallbackEventSink<EventType>(std::move(argCallback)));
        }
    };
}
