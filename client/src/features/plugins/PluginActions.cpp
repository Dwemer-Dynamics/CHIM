// PluginActions implementation. The question and the script call run on the game thread; a timer thread expires
// requests on real time, also while the game is paused. Each request is reported exactly once: by complete(), by a
// refusal or cancel on the game thread, by the timer or by a load.

#include "features/plugins/PluginActions.h"

#include "core/Text.h"
#include "features/plugins/ChimCppApi.h"
#include "features/plugins/PluginApi.h"
#include "features/rpc/RpcDispatcher.h"
#include "net/ApiClient.h"

#include <algorithm>
#include <cmath>
#include <format>
#include <regex>

namespace chim {
    namespace {
        // A string field of argParams that matches argPattern, or nothing.
        std::optional<std::string> textField(const nlohmann::json& argParams, const char* argName, const std::regex& argPattern) {
            const auto value = argParams.value(argName, nlohmann::json());
            if (!value.is_string() || !std::regex_match(value.get_ref<const std::string&>(), argPattern)) {
                return std::nullopt;
            }
            return value.get<std::string>();
        }
    }

    PluginActions& PluginActions::get() {
        // Heap allocated and never deleted, so no destructor joins the timer at process exit.
        static auto* instance = []() {
            auto* actions = new PluginActions();
            actions->timer = std::jthread([actions](std::stop_token argStop) { actions->runTimer(argStop); });
            return actions;
        }();
        return *instance;
    }

    RpcOutcome PluginActions::dispatch(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
        // Params besides the shared ones: action, script, actor, actor_character_id, target (or null), value,
        // args_json, confirmation, timeout_seconds. The request id is the push's own.
        static const std::regex ACTION_NAME(R"(^[A-Za-z][A-Za-z0-9_]{0,63}$)");
        static const std::regex SCRIPT_NAME(R"(^[A-Za-z_][A-Za-z0-9_]{0,63}$)");
        const auto action = textField(argParams, "action", ACTION_NAME);
        const auto script = textField(argParams, "script", SCRIPT_NAME);
        const auto valueField = argParams.value("value", nlohmann::json(0.0));
        const auto argsJson = argParams.value("args_json", nlohmann::json("{}"));
        const auto confirmation = argParams.value("confirmation", nlohmann::json("none"));
        const auto timeout = argParams.value("timeout_seconds", nlohmann::json(15));
        if (!action || !script || !valueField.is_number() || !std::isfinite(valueField.get<double>()) || !argsJson.is_string() ||
            argsJson.get_ref<const std::string&>().size() > MAX_ARGS_JSON_BYTES || !confirmation.is_string() ||
            (confirmation != "none" && confirmation != CONFIRMATION_ASK) || !timeout.is_number_integer() ||
            timeout.get<int>() < MIN_TIMEOUT_SECONDS || timeout.get<int>() > MAX_TIMEOUT_SECONDS) {
            return RpcOutcome::failure("bad_params",
                "action, script, a finite value, args_json (text up to 4 KiB), confirmation none or ask and "
                "timeout_seconds are required.");
        }
        auto* actor = PluginRpc::actorOf(argParams.value("actor", nlohmann::json()));
        if (!actor) {
            return RpcOutcome::failure("actor_not_found", "No loaded actor matches actor.");
        }
        RE::Actor* target = nullptr;
        const auto targetField = argParams.value("target", nlohmann::json());
        if (!targetField.is_null()) {
            target = PluginRpc::actorOf(targetField);
            if (!target) {
                return RpcOutcome::failure("target_not_found", "No loaded actor matches target.");
            }
        }
        Request request;
        request.requestId = argPush.requestId;
        request.plugin = argPush.pluginId;
        request.action = *action;
        request.script = *script;
        request.actorId = actor->GetFormID();
        request.targetId = target ? target->GetFormID() : 0;
        request.value = static_cast<float>(valueField.get<double>());
        request.argsJson = argsJson.get<std::string>();
        request.session = argPush.session;
        request.timeout = std::chrono::seconds(timeout.get<int>());
        request.confirming = confirmation != "none";
        // A confirmation waits for the player first; the question ends itself after the same timeout.
        request.deadline = std::chrono::steady_clock::now() + request.timeout * (request.confirming ? 2 : 1);
        {
            std::lock_guard lock(mutex);
            if (std::any_of(open.begin(), open.end(), [&](const Request& argRequest) { return argRequest.requestId == request.requestId; })) {
                return RpcOutcome::failure("duplicate_request", "This request is already open.");
            }
            if (open.size() >= MAX_OPEN) {
                return RpcOutcome::failure("busy", "Too many plugin actions are waiting.");
            }
            open.push_back(request);
        }
        wakeUp.notify_all();
        spdlog::info("plugin_action_accepted request_id={} plugin={} action={} script={} actor={:08X} confirmation={}", request.requestId,
            request.plugin, request.action, request.script, request.actorId, confirmation.get_ref<const std::string&>());

        if (!request.confirming) {
            runScript(request.requestId);
            return RpcOutcome::success({{"accepted", true}});
        }
        const auto name = Text::from(actor->GetDisplayFullName());
        const auto text = std::format("Allow {} to do {}?", name.empty() ? std::string("this NPC") : name, request.action);
        const auto requestId = request.requestId;
        if (!PluginApi::get().askAction(request.actorId, text, request.timeout, [requestId](int argAnswer) { get().onAnswer(requestId, argAnswer); })) {
            if (const auto refused = take(requestId)) {
                postResult(*refused, "skipped", "confirmation_unavailable");
            }
        }
        return RpcOutcome::success({{"accepted", true}});
    }

    void PluginActions::onAnswer(const std::string& argRequestId, int argAnswer) {
        if (argAnswer == 1) {
            runScript(argRequestId);
            return;
        }
        if (const auto request = take(argRequestId)) {
            postResult(*request, "skipped", argAnswer == 0 ? "cancelled" : "no_answer");
        }
    }

    void PluginActions::runScript(const std::string& argRequestId) {
        // The request stays open while the script runs; its deadline starts now.
        Request request;
        {
            std::lock_guard lock(mutex);
            const auto found = std::find_if(open.begin(), open.end(), [&](const Request& argRequest) { return argRequest.requestId == argRequestId; });
            if (found == open.end()) {
                return;
            }
            found->confirming = false;
            found->deadline = std::chrono::steady_clock::now() + found->timeout;
            request = *found;
        }
        wakeUp.notify_all();
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(request.actorId);
        auto* target = request.targetId ? RE::TESForm::LookupByID<RE::Actor>(request.targetId) : nullptr;
        if (!request.targetId) {
            // The server names a content action's target only in args_json: the nearest loaded actor of that name, when
            // one is near the player, becomes akTarget. No match keeps None and the action still runs.
            const auto args = nlohmann::json::parse(request.argsJson, nullptr, false);
            if (args.is_object() && args.contains("target") && args["target"].is_string()) {
                target = PluginApi::nearbyActorNamed(args["target"].get_ref<const std::string&>(), NAMED_TARGET_RADIUS);
            }
        }
        const std::uint32_t targetId = target ? target->GetFormID() : 0;
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        const char* failure = nullptr;
        if (!LoadEpoch::matches(request.session)) {
            failure = "load";
        } else if (!actor || (request.targetId && !target)) {
            failure = "actor_gone";
        } else if (ChimCppApi::get().hasListener(request.plugin)) {
            // An SKSE plugin of this CHIM plugin listens: it gets the action instead of the script, and answers with
            // ChimApiV1::completeRequest under the same deadline.
            const nlohmann::json call = {{"request_id", request.requestId}, {"actor_form_id", request.actorId}, {"target_form_id", targetId},
                {"value", request.value}, {"args_json", request.argsJson}};
            ChimCppApi::get().deliver(request.plugin, ChimApi::PushKind::ACTION, request.action, call.dump());
            spdlog::info("plugin_action_dispatched request_id={} plugin={} action={} listener=cpp actor={:08X}", request.requestId,
                request.plugin, request.action, request.actorId);
            return;
        } else if (!vm) {
            failure = "no_virtual_machine";
        } else {
            // MakeFunctionArguments takes its values by move: requestId, action, actor, target, value, argsJson.
            std::string        idArgument = request.requestId;
            std::string        actionArgument = request.action;
            RE::Actor*         actorArgument = actor;
            RE::TESObjectREFR* targetArgument = target;
            float              value = request.value;
            std::string        argsJson = request.argsJson;
            auto* args = RE::MakeFunctionArguments(std::move(idArgument), std::move(actionArgument), std::move(actorArgument), std::move(targetArgument),
                std::move(value), std::move(argsJson));
            RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
            if (!vm->DispatchStaticCall(RE::BSFixedString(request.script.c_str()), RE::BSFixedString(HANDLER_FUNCTION), args, noResult)) {
                failure = "script_unavailable";
            }
        }
        if (failure) {
            spdlog::warn("plugin_action_refused request_id={} plugin={} action={} script={} reason={}", request.requestId, request.plugin,
                request.action, request.script, failure);
            if (const auto refused = take(argRequestId)) {
                postResult(*refused, "failed", failure);
            }
            return;
        }
        spdlog::info("plugin_action_dispatched request_id={} plugin={} action={} script={} actor={:08X} target={:08X}", request.requestId,
            request.plugin, request.action, request.script, request.actorId, targetId);
    }

    bool PluginActions::complete(const std::string& argRequestId, const std::string& argStatus, const std::string& argDetail) {
        // The first call for an open request whose script was called wins; a replay or an unknown id is refused.
        if (argStatus != "succeeded" && argStatus != "failed" && argStatus != "skipped" && argStatus != "unknown") {
            spdlog::warn("plugin_action_completion_refused request_id={} reason=status", argRequestId.substr(0, MAX_REQUEST_ID_BYTES));
            return false;
        }
        if (argDetail.size() > MAX_DETAIL_BYTES) {
            spdlog::warn("plugin_action_completion_refused request_id={} reason=detail_size", argRequestId.substr(0, MAX_REQUEST_ID_BYTES));
            return false;
        }
        Request request;
        {
            std::lock_guard lock(mutex);
            const auto found = std::find_if(open.begin(), open.end(), [&](const Request& argRequest) { return argRequest.requestId == argRequestId; });
            if (found == open.end() || found->confirming || !LoadEpoch::matches(found->session) || std::chrono::steady_clock::now() >= found->deadline) {
                spdlog::info("plugin_action_completion_refused request_id={} reason=not_open", argRequestId.substr(0, MAX_REQUEST_ID_BYTES));
                return false;
            }
            request = std::move(*found);
            open.erase(found);
        }
        postResult(request, argStatus, argDetail);
        return true;
    }

    void PluginActions::onGameEnding() {
        // Each open request is answered once, as expired: the script of the old load will never answer.
        std::vector<Request> ended;
        {
            std::lock_guard lock(mutex);
            ended.swap(open);
        }
        for (const auto& request : ended) {
            postResult(request, "expired", "load");
        }
    }

    std::optional<PluginActions::Request> PluginActions::take(const std::string& argRequestId) {
        std::lock_guard lock(mutex);
        const auto found = std::find_if(open.begin(), open.end(), [&](const Request& argRequest) { return argRequest.requestId == argRequestId; });
        if (found == open.end()) {
            return std::nullopt;
        }
        auto request = std::move(*found);
        open.erase(found);
        return request;
    }

    void PluginActions::runTimer(std::stop_token argStop) {
        // Sleeps until the earliest deadline, then reports every request past it. A changed deadline wakes it.
        std::unique_lock lock(mutex);
        while (!argStop.stop_requested()) {
            if (open.empty()) {
                wakeUp.wait(lock, argStop, [this]() { return !open.empty(); });
                continue;
            }
            const auto earliest = std::min_element(open.begin(), open.end(), [](const Request& argLeft, const Request& argRight) {
                return argLeft.deadline < argRight.deadline;
            })->deadline;
            wakeUp.wait_until(lock, argStop, earliest, [this, earliest]() {
                return std::any_of(open.begin(), open.end(), [earliest](const Request& argRequest) { return argRequest.deadline < earliest; });
            });
            const auto now = std::chrono::steady_clock::now();
            std::vector<Request> expired;
            for (auto request = open.begin(); request != open.end();) {
                if (request->deadline <= now) {
                    expired.push_back(std::move(*request));
                    request = open.erase(request);
                } else {
                    ++request;
                }
            }
            lock.unlock();
            for (const auto& request : expired) {
                postResult(request, "expired", "");
            }
            lock.lock();
        }
    }

    void PluginActions::postResult(const Request& argRequest, const std::string& argStatus, const std::string& argDetail) {
        // Sent outside the load fence: an action that expired because of a load is still reported; the server answers
        // stale_session once another load is active.
        nlohmann::json body = {{"playthrough_id", argRequest.session.playthroughId}, {"session_id", argRequest.session.sessionId},
            {"request_id", argRequest.requestId}, {"status", argStatus}, {"detail", argDetail}};
        spdlog::info("plugin_action_completed request_id={} plugin={} action={} status={} detail={}", argRequest.requestId, argRequest.plugin,
            argRequest.action, argStatus, argDetail);
        const bool queued = ApiClient::get().post(RESULT_PATH, std::move(body), [requestId = argRequest.requestId](const ApiResponse& argResponse) {
            if (argResponse.status != 200) {
                spdlog::warn("plugin_action_result_failed request_id={} status={} error={}", requestId, argResponse.status, argResponse.error);
            }
        });
        if (!queued) {
            spdlog::warn("plugin_action_result_not_queued request_id={}", argRequest.requestId);
        }
    }
}
