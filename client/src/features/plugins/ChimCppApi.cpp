// ChimCppApi implementation. Table entries run on the caller's thread: they copy their arguments and call the CHIM_API
// natives that may already run on any Papyrus thread, so the thread rules stay those of the natives. Actor pointers are
// read only for their form ID on the caller's thread and looked up again on the game thread by the code they reach.

#include "features/plugins/ChimCppApi.h"

#include "core/LoadEpoch.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/interact/InteractActions.h"
#include "features/plugins/PluginApi.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"

#include <algorithm>
#include <cstring>
#include <functional>
#include <regex>
#include <stop_token>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        // A C string from another plugin as a string; nullptr is "".
        std::string textOf(const char* argText) {
            return argText ? std::string(argText) : std::string();
        }

        // The loaded actor with this runtime form id, or nullptr for 0, an unknown id or a form that is not an actor.
        RE::Actor* actorById(std::uint32_t argFormId) {
            return argFormId == 0 ? nullptr : RE::TESForm::LookupByID<RE::Actor>(argFormId);
        }

        // The loaded form with this runtime form id, or nullptr for 0 or an unknown id.
        RE::TESForm* formById(std::uint32_t argFormId) {
            return argFormId == 0 ? nullptr : RE::TESForm::LookupByID(argFormId);
        }

        // Writes argValue NUL-terminated into argBuffer, cut to fit, and returns its full length.
        std::size_t copyOut(const std::string& argValue, char* argBuffer, std::size_t argBufferSize) {
            if (argBuffer && argBufferSize > 0) {
                const auto copied = std::min(argValue.size(), argBufferSize - 1);
                std::memcpy(argBuffer, argValue.data(), copied);
                argBuffer[copied] = '\0';
            }
            return argValue.size();
        }
    }

    ChimCppApi& ChimCppApi::get() {
        // Heap allocated and never deleted: other plugins keep the table pointer until the process exits.
        static auto* instance = new ChimCppApi();
        return *instance;
    }

    ChimCppApi::ChimCppApi() {
        // Fields are filled in the order of CHIM_API.h; size and level tell readers what this build has.
        table.size = static_cast<std::uint32_t>(sizeof(ChimApi::ChimApiV1));
        table.level = static_cast<std::uint32_t>(PluginApi::API_LEVEL);
        table.sendContextEvent = &ChimCppApi::sendContextEvent;
        table.requestTurn = &ChimCppApi::requestTurn;
        table.setMouthBusy = &ChimCppApi::setMouthBusy;
        table.isMouthBusy = &ChimCppApi::isMouthBusy;
        table.beginOverride = &ChimCppApi::beginOverride;
        table.endOverride = &ChimCppApi::endOverride;
        table.releaseActor = &ChimCppApi::releaseActor;
        table.resumeActor = &ChimCppApi::resumeActor;
        table.confirm = &ChimCppApi::confirm;
        table.pluginStatus = &ChimCppApi::pluginStatus;
        table.pluginVersion = &ChimCppApi::pluginVersion;
        table.isPluginEnabled = &ChimCppApi::isPluginEnabled;
        table.pluginSetting = &ChimCppApi::pluginSetting;
        table.setActorState = &ChimCppApi::setActorState;
        table.clearActorState = &ChimCppApi::clearActorState;
        table.addPushListener = &ChimCppApi::addPushListener;
        table.removePushListener = &ChimCppApi::removePushListener;
        table.completeRequest = &ChimCppApi::completeRequest;
        table.hostilesNearPlayer = &ChimCppApi::hostilesNearPlayer;
        table.isInputCaptured = &ChimCppApi::isInputCaptured;
        table.callRoute = &ChimCppApi::callRoute;
        table.findNearbyActor = &ChimCppApi::findNearbyActor;
        table.clearActorStateForAll = &ChimCppApi::clearActorStateForAll;
        table.registerInteractAction = &ChimCppApi::registerInteractAction;
        table.unregisterInteractAction = &ChimCppApi::unregisterInteractAction;
        table.isInteractActionPending = &ChimCppApi::isInteractActionPending;
        table.completeInteractAction = &ChimCppApi::completeInteractAction;
        table.argString = &ChimCppApi::argString;
        table.settingString = &ChimCppApi::settingString;
        table.settingInt = &ChimCppApi::settingInt;
        table.settingFloat = &ChimCppApi::settingFloat;
        table.settingBool = &ChimCppApi::settingBool;
        table.ask = &ChimCppApi::ask;
        table.formIdOf = &ChimCppApi::formIdOf;
        table.sendContextEventById = &ChimCppApi::sendContextEventById;
        table.requestTurnById = &ChimCppApi::requestTurnById;
        table.setMouthBusyById = &ChimCppApi::setMouthBusyById;
        table.isMouthBusyById = &ChimCppApi::isMouthBusyById;
        table.beginOverrideById = &ChimCppApi::beginOverrideById;
        table.releaseActorById = &ChimCppApi::releaseActorById;
        table.confirmById = &ChimCppApi::confirmById;
        table.setActorStateById = &ChimCppApi::setActorStateById;
        table.clearActorStateById = &ChimCppApi::clearActorStateById;
        table.findNearbyActorId = &ChimCppApi::findNearbyActorId;
        table.registerInteractActionById = &ChimCppApi::registerInteractActionById;
        table.unregisterInteractActionById = &ChimCppApi::unregisterInteractActionById;
        table.isInteractActionPendingById = &ChimCppApi::isInteractActionPendingById;
        table.completeInteractActionById = &ChimCppApi::completeInteractActionById;
        table.argInt = &ChimCppApi::argInt;
        table.argFloat = &ChimCppApi::argFloat;
        table.argBool = &ChimCppApi::argBool;
        table.setAnimationBusy = &ChimCppApi::setAnimationBusy;
        table.isAnimationBusy = &ChimCppApi::isAnimationBusy;
        table.setLocked = &ChimCppApi::setLocked;
        table.isLocked = &ChimCppApi::isLocked;
        table.setAnimationBusyById = &ChimCppApi::setAnimationBusyById;
        table.isAnimationBusyById = &ChimCppApi::isAnimationBusyById;
        table.setLockedById = &ChimCppApi::setLockedById;
        table.isLockedById = &ChimCppApi::isLockedById;
        table.pluginSettingInt = &ChimCppApi::pluginSettingInt;
        table.pluginSettingFloat = &ChimCppApi::pluginSettingFloat;
        table.pluginSettingBool = &ChimCppApi::pluginSettingBool;
    }

    void ChimCppApi::announce() {
        // Receiver nullptr: every plugin that registered a listener for sender "CHIM" at kPostLoad gets the message.
        if (announced) {
            return;
        }
        announced = true;
        const auto* messaging = SKSE::GetMessagingInterface();
        if (!messaging) {
            spdlog::warn("chim_cpp_api_not_sent reason=no_messaging_interface");
            return;
        }
        const bool sent = messaging->Dispatch(ChimApi::MESSAGE_INTERFACE, &table, static_cast<std::uint32_t>(sizeof(table)), nullptr);
        spdlog::info("chim_cpp_api_sent level={} size={} dispatched={}", table.level, table.size, sent);
    }

    bool ChimCppApi::hasListener(const std::string& argPluginId) {
        std::lock_guard lock(mutex);
        return std::any_of(listeners.begin(), listeners.end(), [&argPluginId](const Listener& argListener) {
            return argListener.pluginId == argPluginId;
        });
    }

    void ChimCppApi::deliver(const std::string& argPluginId, ChimApi::PushKind argKind, const std::string& argName, const std::string& argJson) {
        // The listeners are copied first, so a callback may add or remove listeners without a deadlock.
        std::vector<Listener> matching;
        {
            std::lock_guard lock(mutex);
            for (const auto& listener : listeners) {
                if (listener.pluginId == argPluginId) {
                    matching.push_back(listener);
                }
            }
        }
        for (const auto& listener : matching) {
            try {
                listener.callback(argKind, argName.c_str(), argJson.c_str(), listener.context);
            } catch (...) {
                spdlog::error("chim_cpp_api_listener_failed plugin={} handle={} name={}", argPluginId, listener.handle, argName);
            }
        }
    }

    bool ChimCppApi::reserveCall() {
        // Counts calls between the caller and their game task; a full count refuses the call.
        if (queuedCalls.fetch_add(1) >= MAX_QUEUED_CALLS) {
            queuedCalls.fetch_sub(1);
            return false;
        }
        return true;
    }

    void ChimCppApi::finishCall(bool argQueued) {
        // Game tasks run in the order they were added, so this release runs right after the call's own task.
        if (!argQueued || !SKSE::GetTaskInterface()) {
            queuedCalls.fetch_sub(1);
            return;
        }
        GameTask::add(SKSE::GetTaskInterface(), []() { get().queuedCalls.fetch_sub(1); });
    }

    bool ChimCppApi::sendContextEvent(const char* argEventType, RE::Actor* const* argActors, const char* const* argRoles, std::uint32_t argCount,
        const char* argPayloadJson) {
        // The native checks the event, roles and payload; only the arrays are checked here before they are copied.
        if (argCount > Papyrus::MAX_EVENT_ACTORS || (argCount > 0 && (!argActors || !argRoles))) {
            spdlog::warn("chim_cpp_api_refused call=sendContextEvent reason=actors count={}", argCount);
            return false;
        }
        std::vector<RE::Actor*>  actors(argActors, argActors + argCount);
        std::vector<std::string> roles;
        roles.reserve(argCount);
        for (std::uint32_t index = 0; index < argCount; ++index) {
            roles.push_back(textOf(argRoles[index]));
        }
        auto& self = get();
        if (!self.reserveCall()) {
            spdlog::warn("chim_cpp_api_refused call=sendContextEvent reason=queue_full");
            return false;
        }
        const bool queued = Papyrus::sendContextEvent(nullptr, textOf(argEventType), std::move(actors), std::move(roles), textOf(argPayloadJson));
        self.finishCall(queued);
        return queued;
    }

    bool ChimCppApi::requestTurn(RE::Actor* argSpeaker, const char* argEventType, const char* argDetailsJson, bool argInCombat,
        ChimApi::TurnResultCallback argCallback, void* argContext) {
        // Same bounded queue as context events; the native checks the rest. The result reaches the callback on the game thread.
        auto& self = get();
        if (!self.reserveCall()) {
            spdlog::warn("chim_cpp_api_refused call=requestTurn reason=queue_full");
            return false;
        }
        PluginTurnOptions options;
        options.inCombat = argInCombat;
        if (argCallback) {
            options.done = [argCallback, argContext](int argResult, const std::string& argReason) {
                argCallback(argResult, argReason.c_str(), argContext);
            };
        }
        const bool queued = Papyrus::queuePluginTurn(textOf(argEventType), argSpeaker, textOf(argDetailsJson), std::move(options));
        self.finishCall(queued);
        return queued;
    }

    bool ChimCppApi::setMouthBusy(RE::Actor* argActor, bool argBusy) {
        // The native returns nothing; only a missing actor is refused.
        if (!argActor) {
            return false;
        }
        Papyrus::setMouthBusy(nullptr, argActor, argBusy);
        return true;
    }

    bool ChimCppApi::setAnimationBusy(RE::Actor* argActor, bool argBusy) {
        if (!argActor) {
            return false;
        }
        Papyrus::setAnimationBusy(nullptr, argActor, argBusy);
        return true;
    }

    bool ChimCppApi::isAnimationBusy(RE::Actor* argActor) {
        return Papyrus::isAnimationBusy(nullptr, argActor);
    }

    bool ChimCppApi::setLocked(RE::Actor* argActor, bool argLocked) {
        if (!argActor || argActor->IsPlayerRef()) {
            return false;
        }
        Papyrus::setLocked(nullptr, argActor, argLocked);
        return true;
    }

    bool ChimCppApi::isLocked(RE::Actor* argActor) {
        return Papyrus::isLocked(nullptr, argActor);
    }

    bool ChimCppApi::setActorState(RE::Actor* argActor, const char* argKey, const char* argText, std::uint32_t argTtlSeconds) {
        // An empty text clears the key; a TTL above the native's range stays out of range instead of wrapping.
        if (!argText || argText[0] == '\0') {
            return clearActorState(argActor, argKey);
        }
        const auto ttl = static_cast<std::int32_t>(std::min<std::uint32_t>(argTtlSeconds, PluginApi::MAX_ACTOR_STATE_TTL_SECONDS + 1));
        return PluginApi::setActorState(nullptr, argActor, textOf(argKey), textOf(argText), ttl);
    }

    int ChimCppApi::pluginStatus(const char* argId) {
        return PluginApi::getPluginStatus(nullptr, textOf(argId));
    }

    std::size_t ChimCppApi::pluginSetting(const char* argId, const char* argKey, char* argBuffer, std::size_t argBufferSize) {
        return copyOut(PluginApi::getPluginSetting(nullptr, textOf(argId), textOf(argKey)), argBuffer, argBufferSize);
    }

    std::uint64_t ChimCppApi::addPushListener(const char* argPluginId, ChimApi::PushCallback argCallback, void* argContext) {
        // The id is a plugin id as manifest.md defines it; pushes name plugins in that form.
        static const std::regex PLUGIN_ID(R"(^[a-z][a-z0-9]*(-[a-z0-9]+)*$)");
        const auto id = textOf(argPluginId);
        if (!argCallback || id.size() > 64 || !std::regex_match(id, PLUGIN_ID)) {
            spdlog::warn("chim_cpp_api_refused call=addPushListener reason=arguments plugin={}", id.substr(0, 64));
            return 0;
        }
        auto&           self = get();
        std::lock_guard lock(self.mutex);
        if (self.listeners.size() >= MAX_LISTENERS) {
            spdlog::warn("chim_cpp_api_refused call=addPushListener reason=full plugin={}", id);
            return 0;
        }
        const auto handle = self.nextHandle++;
        self.listeners.push_back(Listener{handle, id, argCallback, argContext});
        spdlog::info("chim_cpp_api_listener_added plugin={} handle={}", id, handle);
        return handle;
    }

    void ChimCppApi::removePushListener(std::uint64_t argHandle) {
        auto&           self = get();
        std::lock_guard lock(self.mutex);
        std::erase_if(self.listeners, [argHandle](const Listener& argListener) { return argListener.handle == argHandle; });
    }

    bool ChimCppApi::isMouthBusy(RE::Actor* argActor) {
        return Papyrus::isMouthBusy(nullptr, argActor);
    }

    bool ChimCppApi::beginOverride(RE::Actor* argActor, const char* argKey, const char* argValue, const char* argScopeId) {
        return PluginApi::beginOverride(nullptr, argActor, textOf(argKey), textOf(argValue), textOf(argScopeId));
    }

    bool ChimCppApi::endOverride(const char* argScopeId) {
        return PluginApi::endOverride(nullptr, textOf(argScopeId));
    }

    bool ChimCppApi::releaseActor(RE::Actor* argActor, const char* argScopeId) {
        return PluginApi::releaseActor(nullptr, argActor, textOf(argScopeId));
    }

    bool ChimCppApi::resumeActor(const char* argScopeId) {
        return PluginApi::resumeActor(nullptr, textOf(argScopeId));
    }

    bool ChimCppApi::confirm(RE::Actor* argActor, const char* argText, const char* argToken, ChimApi::ConfirmCallback argCallback, void* argContext) {
        // Without a callback the answer is the CHIM_Confirmed mod event, as for Papyrus.
        std::function<void(int)> done;
        if (argCallback) {
            done = [argCallback, argContext](int argAnswer) { argCallback(argAnswer, argContext); };
        }
        return PluginApi::get().confirmQuestion(argActor, textOf(argText), textOf(argToken), std::move(done));
    }

    std::size_t ChimCppApi::pluginVersion(const char* argId, char* argBuffer, std::size_t argBufferSize) {
        return copyOut(PluginApi::getPluginVersion(nullptr, textOf(argId)), argBuffer, argBufferSize);
    }

    bool ChimCppApi::isPluginEnabled(const char* argId, const char* argMinVersion) {
        return PluginApi::isPluginEnabled(nullptr, textOf(argId), textOf(argMinVersion));
    }

    bool ChimCppApi::clearActorState(RE::Actor* argActor, const char* argKey) {
        return PluginApi::clearActorState(nullptr, argActor, textOf(argKey));
    }

    bool ChimCppApi::completeRequest(const char* argRequestId, const char* argStatus, const char* argDetail) {
        return PluginApi::completeRequest(nullptr, textOf(argRequestId), textOf(argStatus), textOf(argDetail));
    }

    int ChimCppApi::hostilesNearPlayer(float argRadius) {
        return PluginApi::hostilesNearPlayer(argRadius);
    }

    bool ChimCppApi::isInputCaptured() {
        // The views change their state on the game thread, so another thread gets false.
        return ActorCondition::onMainThread() && PluginApi::inputCaptured();
    }

    bool ChimCppApi::callRoute(const char* argPluginId, const char* argMethod, const char* argPath, const char* argQueryJson,
        const char* argBodyJson, ChimApi::RouteCallback argCallback, void* argContext) {
        RouteDone done;
        if (argCallback) {
            done = [argCallback, argContext](int argHttpStatus, int argRouteStatus, const std::string& argBodyJson) {
                argCallback(argHttpStatus, argRouteStatus, argBodyJson.c_str(), argContext);
            };
        }
        return get().sendRoute(textOf(argPluginId), textOf(argMethod), textOf(argPath), textOf(argQueryJson), textOf(argBodyJson), std::move(done),
            "callRoute");
    }

    bool ChimCppApi::reserveRoute() {
        if (routeCalls.fetch_add(1) >= MAX_ROUTE_CALLS) {
            routeCalls.fetch_sub(1);
            return false;
        }
        return true;
    }

    void ChimCppApi::answerRoute(const char* argCaller, const std::string& argPluginId, const ApiResponse& argResponse, const RouteDone& argDone,
        bool argAsk) {
        // The server answers {status, body} with HTTP 200 once the route or ask ran; anything else is its own error.
        get().routeCalls.fetch_sub(1);
        int         httpStatus = argResponse.withdrawn ? 0 : argResponse.status;
        int         routeStatus = 0;
        std::string json = "null";
        if (httpStatus == 200 && argResponse.body.is_object() && argResponse.body.value("status", nlohmann::json()).is_number_integer()) {
            routeStatus = argResponse.body["status"].get<int>();
            json = argResponse.body.value("body", nlohmann::json()).dump();
        } else if (httpStatus != 0 && !argResponse.body.is_null()) {
            json = argResponse.body.dump();
        }
        spdlog::info("chim_cpp_api_{}_answered call={} plugin={} http_status={} route_status={}", argAsk ? "ask" : "route", argCaller, argPluginId, httpStatus,
            routeStatus);
        if (argDone) {
            GameTask::add(SKSE::GetTaskInterface(), [argDone, httpStatus, routeStatus, json]() { argDone(httpStatus, routeStatus, json); });
        }
    }

    bool ChimCppApi::sendRoute(const std::string& argPluginId, const std::string& argMethod, const std::string& argPath, const std::string& argQueryJson,
        const std::string& argBodyJson, RouteDone argDone, const char* argCaller) {
        // The server checks the same rules again; these refuse a call that could never succeed before it is sent.
        static const std::regex PLUGIN_ID(R"(^[a-z][a-z0-9]*(-[a-z0-9]+)*$)");
        const auto& id = argPluginId;
        const auto refuse = [&id, argCaller](const char* argReason) {
            spdlog::warn("chim_cpp_api_refused call={} reason={} plugin={}", argCaller, argReason, id.substr(0, 64));
            return false;
        };
        if (id.size() > 64 || !std::regex_match(id, PLUGIN_ID)) {
            return refuse("plugin_id");
        }
        if (argMethod != "GET" && argMethod != "POST" && argMethod != "PUT" && argMethod != "PATCH" && argMethod != "DELETE") {
            return refuse("method");
        }
        if (argPath.size() > MAX_ROUTE_PATH_BYTES || argPath.find('?') != std::string::npos) {
            return refuse("path");
        }
        if (argQueryJson.size() + argBodyJson.size() + argPath.size() > MAX_ROUTE_BYTES) {
            return refuse("too_large");
        }
        auto query = argQueryJson.empty() ? nlohmann::json::object() : nlohmann::json::parse(argQueryJson, nullptr, false);
        if (query.is_discarded() || !query.is_object() ||
            std::any_of(query.begin(), query.end(), [](const nlohmann::json& argValue) { return !argValue.is_string(); })) {
            return refuse("query");
        }
        auto body = argBodyJson.empty() ? nlohmann::json() : nlohmann::json::parse(argBodyJson, nullptr, false);
        if (body.is_discarded()) {
            return refuse("body");
        }
        const auto epoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(epoch);
        if (!session) {
            return refuse("not_in_game");
        }
        if (!reserveRoute()) {
            return refuse("busy");
        }
        nlohmann::json request = {{"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}, {"plugin_id", id},
            {"method", argMethod}, {"path", argPath}};
        if (!query.empty()) {
            request["query"] = std::move(query);
        }
        if (!argBodyJson.empty()) {
            request["body"] = std::move(body);
        }
        // Answered on the API worker; the caller hears it on the game thread, like the other C++ callbacks.
        const auto answered = [argCaller, id, done = std::move(argDone)](const ApiResponse& argResponse) {
            answerRoute(argCaller, id, argResponse, done, false);
        };
        if (!ApiClient::get().post(ROUTE_PATH, std::move(request), answered, epoch)) {
            routeCalls.fetch_sub(1);
            return refuse("not_queued");
        }
        spdlog::info("chim_cpp_api_route_called call={} plugin={} method={} path_bytes={}", argCaller, id, argMethod, argPath.size());
        return true;
    }

    bool ChimCppApi::sendAsk(const std::string& argPluginId, const std::string& argAskName, const std::string& argArgsJson, RouteDone argDone,
        const char* argCaller) {
        // Same checks as the server; the model call may take long, so the request never waits in the ordered queue.
        static const std::regex PLUGIN_ID(R"(^[a-z][a-z0-9]*(-[a-z0-9]+)*$)");
        static const std::regex ASK_NAME(R"(^[a-z][a-z0-9_]{0,31}$)");
        const auto& id = argPluginId;
        const auto refuse = [&id, argCaller](const char* argReason) {
            spdlog::warn("chim_cpp_api_refused call={} reason={} plugin={}", argCaller, argReason, id.substr(0, 64));
            return false;
        };
        if (id.size() > 64 || !std::regex_match(id, PLUGIN_ID)) {
            return refuse("plugin_id");
        }
        if (!std::regex_match(argAskName, ASK_NAME)) {
            return refuse("ask");
        }
        if (argArgsJson.size() > MAX_ASK_ARGS_BYTES) {
            return refuse("too_large");
        }
        auto args = argArgsJson.empty() ? nlohmann::json::object() : nlohmann::json::parse(argArgsJson, nullptr, false);
        if (args.is_discarded() || !args.is_object()) {
            return refuse("args");
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            return refuse("not_in_game");
        }
        if (!reserveRoute()) {
            return refuse("busy");
        }
        nlohmann::json request = {{"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}, {"plugin_id", id},
            {"ask", argAskName}, {"args", std::move(args)}};
        auto text = request.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        std::shared_ptr<std::stop_source> stop;
        {
            std::lock_guard lock(mutex);
            stop = askStop;
        }
        try {
            std::thread([text = std::move(text), session = *session, stop, id, done = std::move(argDone), argCaller]() {
                ApiResponse response;
                try {
                    response = ApiClient::get().postPluginAsk(text, stop->get_token());
                } catch (const std::exception& argError) {
                    spdlog::warn("chim_cpp_api_ask_failed plugin={} what={}", id, argError.what());
                }
                // An answer for a load that ended is dropped, as the ordered queue drops a withdrawn request.
                if (stop->stop_requested() || !LoadEpoch::matches(session)) {
                    response = ApiResponse{};
                    response.withdrawn = true;
                }
                answerRoute(argCaller, id, response, done, true);
            }).detach();
        } catch (const std::system_error& argError) {
            routeCalls.fetch_sub(1);
            spdlog::warn("chim_cpp_api_refused call={} reason=not_queued plugin={} code={}", argCaller, id, argError.code().value());
            return false;
        }
        spdlog::info("chim_cpp_api_ask_called call={} plugin={} ask={} args_bytes={}", argCaller, id, argAskName, argArgsJson.size());
        return true;
    }

    void ChimCppApi::cancelAsks() {
        std::shared_ptr<std::stop_source> stopped;
        {
            std::lock_guard lock(mutex);
            stopped = std::exchange(askStop, std::make_shared<std::stop_source>());
        }
        // Outside the lock: a cancelled upload closes its connection, and its thread may answer right away.
        stopped->request_stop();
    }

    RE::Actor* ChimCppApi::findNearbyActor(const char* argName, float argRadius) {
        return PluginApi::nearbyActorNamed(textOf(argName), argRadius);
    }

    bool ChimCppApi::clearActorStateForAll(const char* argKey) {
        return PluginApi::clearActorStateForAll(nullptr, textOf(argKey));
    }

    std::int32_t ChimCppApi::registerInteractAction(RE::TESForm* argHandler, const char* argActionId, const char* argDescription, std::int32_t argTargetFlags,
        std::int32_t argItemRequirement, float argMinValue, float argMaxValue, bool argWholeNumber) {
        // The registry reads forms, so like the Papyrus native it runs on the game thread only; 0 elsewhere.
        if (!ActorCondition::onMainThread()) {
            return 0;
        }
        return InteractActions::registerActionNative(nullptr, argHandler, textOf(argActionId), textOf(argDescription), argTargetFlags, argItemRequirement,
            argMinValue, argMaxValue, argWholeNumber);
    }

    bool ChimCppApi::unregisterInteractAction(RE::TESForm* argHandler, const char* argActionId) {
        return ActorCondition::onMainThread() && InteractActions::unregisterActionNative(nullptr, argHandler, textOf(argActionId));
    }

    bool ChimCppApi::isInteractActionPending(RE::TESForm* argHandler, const char* argRequestId, std::int32_t argStep) {
        return ActorCondition::onMainThread() && InteractActions::actionPendingNative(nullptr, argHandler, textOf(argRequestId), argStep);
    }

    bool ChimCppApi::completeInteractAction(RE::TESForm* argHandler, const char* argRequestId, std::int32_t argStep, const char* argStatus,
        const char* argDetail) {
        return ActorCondition::onMainThread() &&
               InteractActions::completeActionNative(nullptr, argHandler, textOf(argRequestId), argStep, textOf(argStatus), textOf(argDetail));
    }

    std::size_t ChimCppApi::argString(const char* argArgsJson, const char* argName, char* argBuffer, std::size_t argBufferSize) {
        return copyOut(PluginApi::getArgString(nullptr, textOf(argArgsJson), textOf(argName)), argBuffer, argBufferSize);
    }

    std::size_t ChimCppApi::settingString(const char* argArgsJson, const char* argName, const char* argDefault, char* argBuffer, std::size_t argBufferSize) {
        return copyOut(PluginApi::getSettingString(nullptr, textOf(argArgsJson), textOf(argName), textOf(argDefault)), argBuffer, argBufferSize);
    }

    std::int32_t ChimCppApi::settingInt(const char* argArgsJson, const char* argName, std::int32_t argDefault) {
        return PluginApi::getSettingInt(nullptr, textOf(argArgsJson), textOf(argName), argDefault);
    }

    float ChimCppApi::settingFloat(const char* argArgsJson, const char* argName, float argDefault) {
        return PluginApi::getSettingFloat(nullptr, textOf(argArgsJson), textOf(argName), argDefault);
    }

    bool ChimCppApi::settingBool(const char* argArgsJson, const char* argName, bool argDefault) {
        return PluginApi::getSettingBool(nullptr, textOf(argArgsJson), textOf(argName), argDefault);
    }

    std::int32_t ChimCppApi::argInt(const char* argArgsJson, const char* argName, std::int32_t argDefault) {
        return PluginApi::getArgInt(nullptr, textOf(argArgsJson), textOf(argName), argDefault);
    }

    float ChimCppApi::argFloat(const char* argArgsJson, const char* argName, float argDefault) {
        return PluginApi::getArgFloat(nullptr, textOf(argArgsJson), textOf(argName), argDefault);
    }

    bool ChimCppApi::argBool(const char* argArgsJson, const char* argName, bool argDefault) {
        return PluginApi::getArgBool(nullptr, textOf(argArgsJson), textOf(argName), argDefault);
    }

    std::int32_t ChimCppApi::pluginSettingInt(const char* argId, const char* argKey, std::int32_t argDefault) {
        return PluginApi::getPluginSettingInt(nullptr, textOf(argId), textOf(argKey), argDefault);
    }

    float ChimCppApi::pluginSettingFloat(const char* argId, const char* argKey, float argDefault) {
        return PluginApi::getPluginSettingFloat(nullptr, textOf(argId), textOf(argKey), argDefault);
    }

    bool ChimCppApi::pluginSettingBool(const char* argId, const char* argKey, bool argDefault) {
        return PluginApi::getPluginSettingBool(nullptr, textOf(argId), textOf(argKey), argDefault);
    }

    bool ChimCppApi::ask(const char* argPluginId, const char* argAskName, const char* argArgsJson, ChimApi::RouteCallback argCallback, void* argContext) {
        RouteDone done;
        if (argCallback) {
            done = [argCallback, argContext](int argHttpStatus, int argRouteStatus, const std::string& argBodyJson) {
                argCallback(argHttpStatus, argRouteStatus, argBodyJson.c_str(), argContext);
            };
        }
        return get().sendAsk(textOf(argPluginId), textOf(argAskName), textOf(argArgsJson), std::move(done), "ask");
    }

    std::uint32_t ChimCppApi::formIdOf(const char* argPlugin, std::uint32_t argLocalId) {
        // The data handler answers 0 for a game file that is not loaded or an id it does not hold.
        auto* data = RE::TESDataHandler::GetSingleton();
        const auto plugin = textOf(argPlugin);
        return data && !plugin.empty() ? data->LookupFormID(argLocalId, plugin) : 0;
    }

    bool ChimCppApi::sendContextEventById(const char* argEventType, const std::uint32_t* argActorFormIds, const char* const* argRoles,
        std::uint32_t argCount, const char* argPayloadJson) {
        // The ids become actors here; sendContextEvent checks the count, the roles and the actors themselves.
        if (argCount > Papyrus::MAX_EVENT_ACTORS || (argCount > 0 && !argActorFormIds)) {
            spdlog::warn("chim_cpp_api_refused call=sendContextEventById reason=actors count={}", argCount);
            return false;
        }
        std::vector<RE::Actor*> actors;
        actors.reserve(argCount);
        for (std::uint32_t index = 0; index < argCount; ++index) {
            actors.push_back(actorById(argActorFormIds[index]));
        }
        return sendContextEvent(argEventType, actors.data(), argRoles, argCount, argPayloadJson);
    }

    bool ChimCppApi::requestTurnById(std::uint32_t argSpeakerFormId, const char* argEventType, const char* argDetailsJson, bool argInCombat,
        ChimApi::TurnResultCallback argCallback, void* argContext) {
        return requestTurn(actorById(argSpeakerFormId), argEventType, argDetailsJson, argInCombat, argCallback, argContext);
    }

    bool ChimCppApi::setMouthBusyById(std::uint32_t argActorFormId, bool argBusy) {
        return setMouthBusy(actorById(argActorFormId), argBusy);
    }

    bool ChimCppApi::isMouthBusyById(std::uint32_t argActorFormId) {
        return isMouthBusy(actorById(argActorFormId));
    }

    bool ChimCppApi::setAnimationBusyById(std::uint32_t argActorFormId, bool argBusy) {
        return setAnimationBusy(actorById(argActorFormId), argBusy);
    }

    bool ChimCppApi::isAnimationBusyById(std::uint32_t argActorFormId) {
        return isAnimationBusy(actorById(argActorFormId));
    }

    bool ChimCppApi::setLockedById(std::uint32_t argActorFormId, bool argLocked) {
        return setLocked(actorById(argActorFormId), argLocked);
    }

    bool ChimCppApi::isLockedById(std::uint32_t argActorFormId) {
        return isLocked(actorById(argActorFormId));
    }

    bool ChimCppApi::beginOverrideById(std::uint32_t argActorFormId, const char* argKey, const char* argValue, const char* argScopeId) {
        return beginOverride(actorById(argActorFormId), argKey, argValue, argScopeId);
    }

    bool ChimCppApi::releaseActorById(std::uint32_t argActorFormId, const char* argScopeId) {
        return releaseActor(actorById(argActorFormId), argScopeId);
    }

    bool ChimCppApi::confirmById(std::uint32_t argActorFormId, const char* argText, const char* argToken, ChimApi::ConfirmCallback argCallback,
        void* argContext) {
        return confirm(actorById(argActorFormId), argText, argToken, argCallback, argContext);
    }

    bool ChimCppApi::setActorStateById(std::uint32_t argActorFormId, const char* argKey, const char* argText, std::uint32_t argTtlSeconds) {
        return setActorState(actorById(argActorFormId), argKey, argText, argTtlSeconds);
    }

    bool ChimCppApi::clearActorStateById(std::uint32_t argActorFormId, const char* argKey) {
        return clearActorState(actorById(argActorFormId), argKey);
    }

    std::uint32_t ChimCppApi::findNearbyActorId(const char* argName, float argRadius) {
        const auto* actor = findNearbyActor(argName, argRadius);
        return actor ? actor->GetFormID() : 0;
    }

    std::int32_t ChimCppApi::registerInteractActionById(std::uint32_t argHandlerFormId, const char* argActionId, const char* argDescription,
        std::int32_t argTargetFlags, std::int32_t argItemRequirement, float argMinValue, float argMaxValue, bool argWholeNumber) {
        return registerInteractAction(formById(argHandlerFormId), argActionId, argDescription, argTargetFlags, argItemRequirement, argMinValue,
            argMaxValue, argWholeNumber);
    }

    bool ChimCppApi::unregisterInteractActionById(std::uint32_t argHandlerFormId, const char* argActionId) {
        return unregisterInteractAction(formById(argHandlerFormId), argActionId);
    }

    bool ChimCppApi::isInteractActionPendingById(std::uint32_t argHandlerFormId, const char* argRequestId, std::int32_t argStep) {
        return isInteractActionPending(formById(argHandlerFormId), argRequestId, argStep);
    }

    bool ChimCppApi::completeInteractActionById(std::uint32_t argHandlerFormId, const char* argRequestId, std::int32_t argStep,
        const char* argStatus, const char* argDetail) {
        return completeInteractAction(formById(argHandlerFormId), argRequestId, argStep, argStatus, argDetail);
    }
}
