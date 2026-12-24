// Game call dispatching. See RpcDispatcher.h.

#include "features/rpc/RpcDispatcher.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "net/ServerSocket.h"

#include <algorithm>
#include <exception>

namespace chim {
    RpcDispatcher& RpcDispatcher::get() {
        // Heap allocated and never deleted: game tasks may still reference it while the process ends.
        static auto* instance = new RpcDispatcher();
        return *instance;
    }

    RpcDispatcher::RpcDispatcher() {
        // "ping" proves the whole path works without touching the game, so it answers on the socket thread.
        add("ping", Thread::Socket, [](const nlohmann::json&) { return RpcOutcome::success({{"pong", true}}); });
    }

    void RpcDispatcher::add(const std::string& argMethod, Thread argThread, Handler argHandler) {
        // Only called while the plugin loads, so there is no reader yet.
        if (methods.contains(argMethod)) {
            spdlog::warn("rpc_method_replaced method={}", argMethod);
        }
        methods[argMethod] = Method{argThread, std::move(argHandler)};
    }

    void RpcDispatcher::onRequest(const nlohmann::json& argMessage) {
        // Everything that can be refused is refused here, on the socket thread, without the game.
        // A request without an id cannot be answered at all, so it is only logged.
        const auto idField = argMessage.find("id");
        if (idField == argMessage.end() || !idField->is_string()) {
            spdlog::warn("rpc_request_ignored reason=missing_id");
            return;
        }
        const auto id = idField->get<std::string>();
        const auto method = argMessage.value("method", nlohmann::json()).is_string() ? argMessage["method"].get<std::string>() : std::string();

        const auto found = methods.find(method);
        if (found == methods.end()) {
            respond(id, method, RpcOutcome::failure("unknown_method", "The plugin has no method named '" + method + "'."));
            return;
        }
        const auto paramsField = argMessage.find("params");
        const auto params = paramsField == argMessage.end() || paramsField->is_null() ? nlohmann::json::object() : *paramsField;
        if (!params.is_object()) {
            respond(id, method, RpcOutcome::failure("bad_params", "params must be a JSON object."));
            return;
        }
        const auto timeoutField = argMessage.find("timeout_ms");
        const int  timeoutMs = timeoutField != argMessage.end() && timeoutField->is_number_integer()
                                   ? std::clamp(timeoutField->get<int>(), 1, MAX_TIMEOUT_MS)
                                   : DEFAULT_TIMEOUT_MS;
        const auto deadline = std::chrono::steady_clock::now() + std::chrono::milliseconds(timeoutMs);

        if (found->second.thread == Thread::Socket) {
            respond(id, method, invoke(found->second.handler, params));
            return;
        }

        if (found->second.thread == Thread::BoundSocket) {
            const auto connection = ServerSocket::get().connectionEpoch();
            const auto outcome = invoke(found->second.handler, params);
            respond(id, method, outcome, connection, deadline);
            return;
        }

        if (found->second.thread == Thread::BoundGame) {
            const auto connection = ServerSocket::get().connectionEpoch();
            if (!connection) {
                return;
            }
            const auto originEpoch = LoadEpoch::ready();
            if (!originEpoch) {
                respond(id, method, RpcOutcome::failure("not_in_game", "No game is loaded."), connection, deadline);
                return;
            }
            bool available;
            {
                std::lock_guard lock(boundCallsMutex);
                available = boundGameAvailable;
                if (available && boundCalls.size() < MAX_IN_FLIGHT) {
                    boundCalls.emplace_back([this, id, method, handler = found->second.handler, params, deadline, originEpoch, connection](bool argCanRun) {
                        if (!argCanRun) {
                            respond(id, method, RpcOutcome::failure("not_in_game", BOUND_GAME_UNAVAILABLE), connection, deadline);
                            return;
                        }
                        runGameCall(id, method, handler, params, deadline, originEpoch, connection, false);
                    });
                    return;
                }
            }
            if (!available) {
                respond(id, method, RpcOutcome::failure("not_in_game", BOUND_GAME_UNAVAILABLE), connection, deadline);
                return;
            }
            respond(id, method, RpcOutcome::failure("busy", "Too many game calls are waiting."), connection, deadline);
            return;
        }

        // Bound tasks use the same game queue as legacy calls and fence their replies to this connection.
        const bool boundTask = found->second.thread == Thread::BoundTask;
        const auto connection = boundTask ? ServerSocket::get().connectionEpoch() : 0;
        if (boundTask && !connection) {
            return;
        }
        // Game calls take an in-flight slot until the game thread has handled them.
        if (inFlight.fetch_add(1) >= MAX_IN_FLIGHT) {
            inFlight.fetch_sub(1);
            respond(id, method, RpcOutcome::failure("busy", "Too many game calls are waiting."), connection, deadline);
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            inFlight.fetch_sub(1);
            respond(id, method, RpcOutcome::failure("not_in_game", "The game task interface is not available."), connection, deadline);
            return;
        }
        // The game confirmed when the call arrived; a call that waits across a load is refused.
        const Handler handler = found->second.handler;
        const auto    originEpoch = LoadEpoch::ready();
        try {
            GameTask::add(tasks, [this, id, method, handler, params, deadline, originEpoch, connection]() {
                runGameCall(id, method, handler, params, deadline, originEpoch, connection, true);
            });
        } catch (const std::exception& argError) {
            inFlight.fetch_sub(1);
            spdlog::error("rpc_task_failed id={} method={} error={}", id, method, argError.what());
            respond(id, method, RpcOutcome::failure("internal_error", "The call could not be queued for the game."), connection, deadline);
        }
    }

    void RpcDispatcher::setBoundGameAvailable(bool argAvailable) {
        // The socket thread can check availability without reading game state.
        std::lock_guard lock(boundCallsMutex);
        boundGameAvailable = argAvailable;
    }

    void RpcDispatcher::pollBoundGameCall(bool argCanRun) {
        // A rejected update can answer one queued call without touching game state.
        std::function<void(bool)> work;
        {
            std::lock_guard lock(boundCallsMutex);
            boundGameAvailable = argCanRun;
            if (boundCalls.empty()) {
                return;
            }
            work = std::move(boundCalls.front());
            boundCalls.pop_front();
        }
        work(argCanRun);
    }

    void RpcDispatcher::runGameCall(const std::string& argId, const std::string& argMethod, const Handler& argHandler, const nlohmann::json& argParams,
        std::chrono::steady_clock::time_point argDeadline, std::uint64_t argOriginEpoch, std::uint64_t argConnection, bool argTaskSlot) {
        // A call whose time ran out is skipped: the server has already answered its caller with a
        // timeout, so reading the game would only cost a frame.
        struct InFlightRelease {
            std::atomic<std::size_t>* counter;
            ~InFlightRelease() {
                if (counter) {
                    counter->fetch_sub(1);
                }
            }
        } release{argTaskSlot ? &inFlight : nullptr};

        if (std::chrono::steady_clock::now() > argDeadline) {
            spdlog::warn("rpc_call_skipped id={} method={} reason=deadline_passed", argId, argMethod);
            return;
        }
        if (argConnection && argConnection != ServerSocket::get().connectionEpoch()) {
            return;
        }
        if (!LoadEpoch::isReady(argOriginEpoch)) {
            respond(argId, argMethod, RpcOutcome::failure("not_in_game", "The game changed before the call ran."), argConnection, argDeadline);
            return;
        }
        if (!isGameReady()) {
            respond(argId, argMethod, RpcOutcome::failure("not_in_game", "No game is loaded."), argConnection, argDeadline);
            return;
        }
        respond(argId, argMethod, invoke(argHandler, argParams), argConnection, argDeadline);
    }

    bool RpcDispatcher::isGameReady() {
        // Before a save loads, and during a loading screen, actors cannot be read reliably.
        auto* ui = RE::UI::GetSingleton();
        return RE::PlayerCharacter::GetSingleton() && ui && !ui->IsMenuOpen(RE::MainMenu::MENU_NAME) && !ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME);
    }

    RpcOutcome RpcDispatcher::invoke(const Handler& argHandler, const nlohmann::json& argParams) {
        // A handler bug must cost one call, not the thread it runs on.
        try {
            return argHandler(argParams);
        } catch (const std::exception& argError) {
            spdlog::error("rpc_handler_failed error={}", argError.what());
            return RpcOutcome::failure("internal_error", argError.what());
        }
    }

    void RpcDispatcher::respond(const std::string& argId, const std::string& argMethod, const RpcOutcome& argOutcome,
        std::uint64_t argConnectionEpoch, std::chrono::steady_clock::time_point argDeadline) {
        // ServerSocket only queues the message, so this is cheap on the game thread too.
        nlohmann::json message = {{"type", RESPONSE_TYPE}, {"id", argId}, {"ok", argOutcome.ok}};
        if (argOutcome.ok) {
            message["result"] = argOutcome.result;
            spdlog::info("rpc_answered id={} method={}", argId, argMethod);
        } else {
            message["error"] = {{"code", argOutcome.errorCode}, {"message", argOutcome.errorMessage}};
            spdlog::warn("rpc_failed id={} method={} code={}", argId, argMethod, argOutcome.errorCode);
        }
        if (argConnectionEpoch) {
            ServerSocket::get().send(std::move(message), argConnectionEpoch, [check = argOutcome.canSend, argDeadline] {
                return std::chrono::steady_clock::now() < argDeadline && (!check || check());
            });
        } else {
            ServerSocket::get().send(std::move(message));
        }
    }
}
