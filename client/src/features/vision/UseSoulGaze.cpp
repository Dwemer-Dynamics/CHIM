// Autonomous Soulgaze capture. See UseSoulGaze.h and docs/design/dialogue-actions.md.
#include "features/vision/UseSoulGaze.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "core/Log.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/references/ReferenceResolver.h"
#include "features/vision/BackgroundVision.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/InterfaceHide.h"
#include "features/vision/WindowCapture.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"

#include <string_view>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        constexpr std::size_t MAX_DESCRIPTION_BYTES = 8192;

        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            return found->get<std::int64_t>();
        }

        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        bool described(int argStatus, const std::string& argType, const std::string& argText) {
            if (argStatus != 200) {
                return false;
            }
            return argType == "vision.description" && !argText.empty() && argText.size() <= MAX_DESCRIPTION_BYTES;
        }
    }

    UseSoulGaze& UseSoulGaze::get() {
        // Leaked for the process, like Soulgaze, so a capture thread can outlive shutdown unwinding.
        static auto* instance = new UseSoulGaze();
        return *instance;
    }

    UseSoulGaze::Gate UseSoulGaze::examine(const Frozen& argFrozen, bool argRequireActive, bool argRequireWindow, bool argRequireMenu) {
        // Game thread. The handle, both cells, the load, the chain and the permission are the same
        // values the offer froze. A covered view is refused only once a capture could include it.
        if (!ActorCondition::onMainThread()) {
            return Gate::Capture;
        }
        if (!Config::get().visionUseSoulGaze) {
            return Gate::Permission;
        }
        if (REL::Module::IsVR()) {
            return Gate::Capture;
        }
        if (argFrozen.chainId.empty() || argFrozen.connection == 0 || argFrozen.nativeHandle == 0 || argFrozen.characterId <= 0) {
            return Gate::Chain;
        }
        if (!LoadEpoch::matches(argFrozen.session)) {
            return Gate::Load;
        }
        const auto generation = ServerHandshake::get().useSoulGazeGeneration();
        if (!generation || *generation != argFrozen.connection) {
            return Gate::Permission;
        }
        if (argRequireMenu && Soulgaze::inputBlocked()) {
            return Gate::Menu;
        }
        if (argRequireWindow) {
            const auto* window = RE::BSGraphics::Renderer::GetCurrentRenderWindow();
            if (!window || !window->hWnd) {
                return Gate::Capture;
            }
        }
        auto* listener = RE::TESForm::LookupByID<RE::Actor>(argFrozen.listenerId);
        const auto* listenerCell = listener ? listener->GetParentCell() : nullptr;
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* playerCell = player ? player->GetParentCell() : nullptr;
        if (!listener || listener->IsDeleted() || listener->GetHandle().native_handle() != argFrozen.nativeHandle) {
            return Gate::Listener;
        }
        if (!listenerCell || listenerCell->GetFormID() != argFrozen.listenerCellId || !playerCell ||
            playerCell->GetFormID() != argFrozen.playerCellId) {
            return Gate::Cell;
        }
        if (argRequireActive) {
            std::lock_guard lock(mutex);
            if (activeChain != argFrozen.chainId || !activeConnection || *activeConnection != argFrozen.connection ||
                !offered || offered->acceptedMessageId != argFrozen.acceptedMessageId) {
                return Gate::Chain;
            }
        }
        return Gate::Open;
    }

    bool UseSoulGaze::offer(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argConnection) {
        // The flag is recorded only for the actor this original line is speaking to.
        if (argChainId.empty() || argConnection == 0 || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            return false;
        }
        const auto* listenerCell = argListener.GetParentCell();
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* playerCell = player ? player->GetParentCell() : nullptr;
        const auto handle = argListener.GetHandle().native_handle();
        const auto owner = ReferenceResolver::toRid(argListener.GetFormID());
        const auto agent = AgentRegistry::get().find(owner);
        if (!listenerCell || !playerCell || handle == 0 || argListener.IsPlayerRef() || !agent ||
            agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle)) {
            return false;
        }
        Frozen frozen{argSession, argChainId, owner, argListener.GetFormID(), handle, listenerCell->GetFormID(), playerCell->GetFormID(),
            agent->characterId, argConnection, std::nullopt};
        if (examine(frozen, false, true, false) != Gate::Open) {
            return false;
        }
        {
            std::lock_guard lock(mutex);
            offered = std::move(frozen);
        }
        spdlog::info("use_soulgaze_offered listener={:08X} chain_id={}", argListener.GetFormID(), Log::shown(argChainId));
        return true;
    }

    void UseSoulGaze::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        bool dropFlight = false;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = offered && argConnection && offered->chainId == argChainId && offered->connection == *argConnection;
            if (!same) {
                offered.reset();
            }
            dropFlight = flight && flight->frozen.chainId != argChainId;
        }
        if (dropFlight) {
            cancel("superseded");
        }
    }

    void UseSoulGaze::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (offered && offered->chainId == argChainId && !offered->acceptedMessageId) {
            offered.reset();
        }
    }

    void UseSoulGaze::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor and the chain the direct line captured. The capture and scene are tied to the same action.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto flag = result.find(RESULT_FIELD);
        const bool enabled = flag != result.end() && flag->is_boolean() && flag->get<bool>();
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().useSoulGazeGeneration();
        if (!enabled || chainId.empty() || !actorId || !characterId || *characterId <= 0 || !connection) {
            spdlog::info("use_soulgaze_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Frozen> ready;
        bool replay = false;
        bool superseded = false;
        bool bindingMismatch = false;
        {
            std::lock_guard lock(mutex);
            if ((flight && flight->messageId == argMessageId) ||
                (offered && offered->acceptedMessageId && *offered->acceptedMessageId == argMessageId)) {
                replay = true;
            } else if (!offered || activeChain != chainId || !activeConnection || *activeConnection != *connection ||
                offered->chainId != chainId || offered->connection != *connection || offered->session != argSession) {
                superseded = true;
            } else if (offered->acceptedMessageId || flight || offered->ownerRid != owner || offered->listenerId != *actorId ||
                offered->characterId != *characterId) {
                bindingMismatch = true;
            } else {
                offered->acceptedMessageId = argMessageId;
                ready = *offered;
            }
        }
        if (replay) {
            spdlog::info("use_soulgaze_replay message_id={}", argMessageId);
            return;
        }
        if (bindingMismatch) {
            spdlog::info("use_soulgaze_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (superseded || !ready) {
            spdlog::info("use_soulgaze_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("use_soulgaze_rejected message_id={} reason=helper_unavailable", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, frozen = std::move(*ready), argMessageId, receipt = std::move(argReceipt)]() mutable {
            begin(std::move(frozen), argMessageId, std::move(receipt));
        });
    }

    void UseSoulGaze::begin(Frozen argFrozen, std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt) {
        // Game thread, before any frame is taken. Manual Soulgaze keeps the window when it is already running.
        auto fail = [&](ActionReceipts::Outcome argOutcome, const char* argReason) {
            spdlog::info("use_soulgaze_rejected message_id={} reason={}", argMessageId, argReason);
            if (argReceipt) {
                if (std::string_view(argReason) == "load") {
                    ActionReceipts::get().discard(*argReceipt);
                } else {
                    ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
                }
            }
        };
        if (Soulgaze::get().isBusy()) {
            fail(ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        const auto gate = examine(argFrozen, true, true, true);
        if (gate != Gate::Open) {
            const char* reason = "helper_unavailable";
            auto outcome = ActionReceipts::Outcome::FAILED;
            if (gate == Gate::Load) {
                reason = "load";
            } else if (gate == Gate::Listener) {
                reason = "actors_unavailable";
                outcome = ActionReceipts::Outcome::REFUSED;
            } else if (gate == Gate::Cell) {
                reason = "stale";
                outcome = ActionReceipts::Outcome::REFUSED;
            } else if (gate == Gate::Chain) {
                reason = "superseded";
                outcome = ActionReceipts::Outcome::CANCELLED;
            } else if (gate == Gate::Permission) {
                reason = "permission";
                outcome = ActionReceipts::Outcome::REFUSED;
            } else if (gate == Gate::Menu) {
                reason = "menu_opened";
                outcome = ActionReceipts::Outcome::CANCELLED;
            }
            fail(outcome, reason);
            return;
        }
        const auto* window = RE::BSGraphics::Renderer::GetCurrentRenderWindow();
        if (!window || !window->hWnd) {
            fail(ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        const auto hwnd = reinterpret_cast<std::uintptr_t>(window->hWnd);
        std::uint64_t id = 0;
        std::stop_token token;
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            superseded = !offered || offered->chainId != argFrozen.chainId || offered->connection != argFrozen.connection ||
                offered->nativeHandle != argFrozen.nativeHandle || activeChain != argFrozen.chainId;
            if (!superseded) {
                stop = std::stop_source{};
                token = stop.get_token();
                id = ++nextId;
                flight = Flight{argMessageId, id, argFrozen, std::move(argReceipt), hwnd};
                busy.store(true);
            }
        }
        if (superseded) {
            fail(ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        // The key press does this too: a background frame in flight would be a second capture.
        BackgroundVision::get().cancel();
        const auto* tasks = SKSE::GetTaskInterface();
        try {
            std::thread([this, id, hwnd, token, session = argFrozen.session, tasks] {
                std::optional<std::string> image;
                try {
                    image = InterfaceHide::capture(tasks, hwnd, session.localEpoch, token);
                } catch (...) {
                    spdlog::warn("use_soulgaze_failed message_id_flight={} reason=worker", id);
                }
                if (!tasks) {
                    settle(id, ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
                    return;
                }
                GameTask::add(tasks, [this, id, token, image = std::move(image)]() mutable {
                    approveUpload(id, std::move(image), token);
                });
            }).detach();
        } catch (const std::system_error&) {
            settle(id, ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
            spdlog::warn("use_soulgaze_failed message_id={} reason=thread_start", argMessageId);
        }
    }

    void UseSoulGaze::approveUpload(std::uint64_t argId, std::optional<std::string> argImage, std::stop_token argStop) {
        // Game thread. The JPEG exists only in memory. Nothing is posted until this recheck passes.
        std::optional<Flight> copy;
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = flight && flight->id == argId;
            if (current) {
                copy = *flight;
            }
        }
        if (!current || !copy) {
            markIdle(argId);
            return;
        }
        if (argStop.stop_requested() || !argImage || argImage->empty()) {
            settle(argId, ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
            return;
        }
        const auto gate = examine(copy->frozen, true, false, true);
        if (gate != Gate::Open) {
            settleGate(argId, gate);
            return;
        }
        const ApiClient::Headers headers{
            {"X-Chim-Vision-Mode", VISION_MODE},
            {"X-Chim-Action-Message-Id", std::to_string(copy->messageId)},
            {"X-Chim-Session-Id", copy->frozen.session.sessionId},
            {"X-Chim-Chain-Id", copy->frozen.chainId},
            {"X-Chim-Playthrough-Id", copy->frozen.session.playthroughId},
            {"X-Chim-Listener-Rid", copy->frozen.ownerRid},
        };
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            settle(argId, ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
            return;
        }
        try {
            std::thread([this, argId, argStop, headers, image = std::move(*argImage), tasks] {
                int status = 0;
                std::string type;
                std::string description;
                try {
                    if (!argStop.stop_requested()) {
                        const auto answer = ApiClient::get().postJpeg("/api/v1/vision/describe", image, argStop, headers);
                        status = answer.status;
                        if (answer.body.is_object()) {
                            type = answer.body.value("type", std::string{});
                            const auto textValue = answer.body.find("text");
                            if (textValue != answer.body.end() && textValue->is_string()) {
                                description = textValue->get<std::string>();
                            }
                        }
                    }
                } catch (...) {
                    spdlog::warn("use_soulgaze_failed flight={} reason=upload", argId);
                }
                GameTask::add(tasks, [this, argId, argStop, status, type = std::move(type), description = std::move(description)]() mutable {
                    deliver(argId, status, std::move(type), std::move(description), argStop);
                });
            }).detach();
        } catch (const std::system_error&) {
            settle(argId, ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
        }
    }

    void UseSoulGaze::deliver(std::uint64_t argId, int argStatus, std::string argType, std::string argText, std::stop_token argStop) {
        // Game thread. Hand the description to the exact NPC as a bound scene observation.
        std::optional<Flight> copy;
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = flight && flight->id == argId;
            if (current) {
                copy = *flight;
            }
        }
        if (!current || !copy) {
            markIdle(argId);
            return;
        }
        if (argStop.stop_requested()) {
            settle(argId, ActionReceipts::Outcome::CANCELLED, "cancelled", false);
            return;
        }
        const auto gate = examine(copy->frozen, true, false, true);
        if (gate != Gate::Open) {
            settleGate(argId, gate);
            return;
        }
        if (!described(argStatus, argType, argText)) {
            spdlog::info("use_soulgaze_rejected message_id={} reason=apply_failed status={} type={}", copy->messageId, argStatus, argType);
            settle(argId, ActionReceipts::Outcome::FAILED, "apply_failed", false);
            return;
        }
        auto* listener = RE::TESForm::LookupByID<RE::Actor>(copy->frozen.listenerId);
        if (!listener || listener->GetHandle().native_handle() != copy->frozen.nativeHandle ||
            !DialogueRequests::sendActionResult(listener, argText, copy->messageId, copy->frozen.session, copy->frozen.chainId)) {
            settle(argId, ActionReceipts::Outcome::FAILED, "apply_failed", false);
            return;
        }
        spdlog::info("use_soulgaze_described message_id={} type={} bytes={}", copy->messageId, argType, argText.size());
        settle(argId, ActionReceipts::Outcome::APPLIED, "scene_described", false);
    }

    void UseSoulGaze::settleGate(std::uint64_t argId, Gate argGate) {
        // One receipt for a recheck that failed after the action was accepted.
        const char* reason = "helper_unavailable";
        auto outcome = ActionReceipts::Outcome::FAILED;
        bool discard = false;
        if (argGate == Gate::Load) {
            reason = "load";
            discard = true;
        } else if (argGate == Gate::Listener) {
            reason = "actors_unavailable";
            outcome = ActionReceipts::Outcome::REFUSED;
        } else if (argGate == Gate::Cell) {
            reason = "stale";
            outcome = ActionReceipts::Outcome::REFUSED;
        } else if (argGate == Gate::Chain) {
            reason = "superseded";
            outcome = ActionReceipts::Outcome::CANCELLED;
        } else if (argGate == Gate::Permission) {
            reason = "permission";
            outcome = ActionReceipts::Outcome::REFUSED;
        } else if (argGate == Gate::Menu) {
            reason = "menu_opened";
            outcome = ActionReceipts::Outcome::CANCELLED;
        }
        std::int64_t messageId = 0;
        {
            std::lock_guard lock(mutex);
            if (flight && flight->id == argId) {
                messageId = flight->messageId;
            }
        }
        spdlog::info("use_soulgaze_rejected message_id={} reason={}", messageId, reason);
        settle(argId, outcome, reason, discard);
    }

    void UseSoulGaze::settle(std::uint64_t argId, ActionReceipts::Outcome argOutcome, const char* argReason, bool argDiscard) {
        // The receipt leaves with this call. A cancel that already took it does not post a second time.
        auto receipt = takeReceipt(argId);
        {
            std::lock_guard lock(mutex);
            if (flight && flight->id == argId) {
                flight.reset();
            }
        }
        if (receipt) {
            if (argDiscard) {
                ActionReceipts::get().discard(*receipt);
            } else {
                ActionReceipts::get().report(*receipt, argOutcome, argReason);
            }
        }
        markIdle(argId);
    }

    std::optional<ActionReceipt> UseSoulGaze::takeReceipt(std::uint64_t argId) {
        // A second take returns nothing, so a late worker cannot report a capture that was cancelled.
        std::lock_guard lock(mutex);
        if (!flight || flight->id != argId || !flight->receipt) {
            return std::nullopt;
        }
        auto receipt = std::move(*flight->receipt);
        flight->receipt.reset();
        return receipt;
    }

    void UseSoulGaze::markIdle(std::uint64_t argId) {
        // Leaves busy set when a newer capture has already taken the slot.
        std::lock_guard lock(mutex);
        if (flight && flight->id == argId) {
            flight.reset();
        }
        if (!flight && nextId == argId) {
            busy.store(false);
        }
    }

    void UseSoulGaze::cancel(const char* argReason) {
        // Stops the frame in flight. An unaccepted offer stays unless the caller also moves the direct line on.
        std::stop_source request{std::nostopstate};
        std::optional<ActionReceipt> receipt;
        std::int64_t messageId = 0;
        const bool load = argReason && std::string_view(argReason) == "load";
        {
            std::lock_guard lock(mutex);
            request = stop;
            if (offered && offered->acceptedMessageId) {
                offered.reset();
            }
            if (flight && flight->receipt) {
                messageId = flight->messageId;
                receipt = std::move(*flight->receipt);
                flight->receipt.reset();
                flight.reset();
            } else if (flight) {
                messageId = flight->messageId;
                flight.reset();
            }
        }
        request.request_stop();
        if (!receipt) {
            return;
        }
        spdlog::info("use_soulgaze_cancelled message_id={} reason={}", messageId, argReason ? argReason : "");
        if (load) {
            ActionReceipts::get().discard(*receipt);
            return;
        }
        const bool refused = argReason && std::string_view(argReason) == "permission";
        const auto outcome = refused ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::CANCELLED;
        ActionReceipts::get().report(*receipt, outcome, argReason);
    }

    void UseSoulGaze::clear() {
        // The old game's offer cannot accept an action, and its receipt is not posted later.
        {
            std::lock_guard lock(mutex);
            offered.reset();
            activeChain.clear();
            activeConnection.reset();
        }
        cancel("load");
    }
}
