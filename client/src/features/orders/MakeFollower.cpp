// Make follower. The helper is CHIM_Helpers.MakeFollower. It calls begin and, only when that
// returns true, DialogueFollowerScript.SetFollower for the captured actor, then note. The stock
// script sets the teammate flag, fills the Follower alias and updates the follower count.
// Applied requires observing exact stock membership after the helper returns.

#include "features/orders/MakeFollower.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/orders/CompanionOrders.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PlayerFollowers.h"

#include <spdlog/spdlog.h>

#include <array>
#include <string_view>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        // The result may carry only these fields. A model argument or a plugin flag is refused.
        constexpr std::array<std::string_view, 6> RESULT_KEYS = {
            "kind", "action", "owner_rid", "character_id", "make_follower", "closing_message_id"};

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing or not a JSON integer.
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

        // True when the result is exactly the make-follower action, the boolean true, and one closing id.
        bool exactResult(const nlohmann::json& argResult) {
            if (!argResult.is_object() || argResult.size() != RESULT_KEYS.size()) {
                return false;
            }
            for (const auto key : RESULT_KEYS) {
                if (!argResult.contains(key)) {
                    return false;
                }
            }
            const auto flag = argResult.find(MakeFollower::RESULT_FIELD);
            const auto closing = integer(argResult, MakeFollower::CLOSING_FIELD);
            return argResult.at("kind") == "npc_action" && argResult.at("action") == MakeFollower::ACTION && flag != argResult.end() &&
                flag->is_boolean() && flag->get<bool>() && closing && *closing > 0;
        }

        // Why this actor cannot be recruited now, or nullptr when they can still be asked.
        // A managed NPC who is not a potential follower is eligible. The alias grants the follower faction.
        // Every phase checks the exact live slot. Only callers outside Papyrus query the script VM.
        const char* refusal(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, RE::FormID argExpectedBase,
            bool argCheckScript) {
            const auto* state = argActor.AsActorState();
            if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
                argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess ||
                !state || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || argActor.IsInCombat() ||
                argActor.IsCommandedActor() || argActor.GetCurrentScene()) {
                return "actors_unavailable";
            }
            const auto* base = argActor.GetActorBase();
            const auto handle = argActor.GetHandle().native_handle();
            if (!base || handle == 0 || (argExpectedBase != 0 && base->GetFormID() != argExpectedBase)) {
                return "actors_unavailable";
            }
            const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argActor.GetFormID()));
            if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
                (agent->actorHandle != 0 && agent->actorHandle != handle) || (argCharacterId != 0 && agent->characterId != argCharacterId)) {
                return "actor_not_eligible";
            }
            // Already in the player's party through the stock alias, the follower faction, or a teammate package.
            if (PlayerFollowers::isExactStockMember(argActor) || PlayerFollowers::standingOf(argActor) == PlayerFollowers::Standing::ACTIVE) {
                return "already_following";
            }
            if (!PlayerFollowers::exactStockSlotVacant(argCheckScript)) {
                return "actor_not_eligible";
            }
            return nullptr;
        }

        // Queues CHIM_Helpers.MakeFollower. Papyrus recruits only after begin accepts the token.
        bool queueHelper(RE::Actor* argActor, const std::string& argToken) {
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            if (!vm || !argActor || argToken.empty()) {
                return false;
            }
            RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
            auto* args = RE::MakeFunctionArguments(std::move(argActor), RE::BSFixedString(argToken));
            if (!vm->DispatchStaticCall("CHIM_Helpers", "MakeFollower", args, noResult)) {
                spdlog::warn("make_follower_helper_failed");
                return false;
            }
            return true;
        }

        // The receipt outcome that belongs with one reason this feature produces.
        ActionReceipts::Outcome outcomeFor(const char* argReason) {
            const auto reason = std::string_view(argReason ? argReason : "");
            if (reason == "superseded" || reason == "cancelled" || reason == "new_line" || reason == "player_cancel" ||
                reason == "push_to_talk" || reason == "interrupted") {
                return ActionReceipts::Outcome::CANCELLED;
            }
            if (reason == "helper_unavailable" || reason == "recruit_failed" || reason == "actor_lost") {
                return ActionReceipts::Outcome::FAILED;
            }
            if (reason == "not_observed") {
                return ActionReceipts::Outcome::UNKNOWN;
            }
            if (reason == "recruit_follower") {
                return ActionReceipts::Outcome::APPLIED;
            }
            return ActionReceipts::Outcome::REFUSED;
        }
    }

    MakeFollower& MakeFollower::get() {
        // One instance for the process. The offer and the one recruitment are not saved.
        static MakeFollower instance;
        return instance;
    }

    void MakeFollower::post(const Closed& argClosed) {
        // A load or a disconnect that already ended the game drops the receipt. Anything else is one report.
        if (!argClosed.receipt) {
            return;
        }
        if (argClosed.discard || !LoadEpoch::matches(argClosed.receipt->session)) {
            ActionReceipts::get().discard(*argClosed.receipt);
            return;
        }
        ActionReceipts::get().report(*argClosed.receipt, argClosed.outcome, argClosed.reason);
    }

    bool MakeFollower::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection) {
        // The flag is recorded only for one living managed actor the stock slot can still accept.
        if (argChainId.empty() || argConnection == 0 || refusal(argActor, argSession, 0, 0, true)) {
            return false;
        }
        const auto* base = argActor.GetActorBase();
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argActor.GetFormID()));
        if (!base || !agent) {
            return false;
        }
        Identity identity{ReferenceResolver::toRid(argActor.GetFormID()), argActor.GetFormID(), argActor.GetHandle().native_handle(),
            base->GetFormID(), agent->characterId};
        const auto stopGeneration = SpeakerManager::get().currentStopGeneration();
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, std::move(identity), argConnection, stopGeneration, std::nullopt, std::nullopt};
        return true;
    }

    void MakeFollower::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        // A line that moved on also drops a recruitment that has not been handed to the helper.
        std::optional<Closed> dropped;
        std::optional<Closed> attemptDropped;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            if (waiting && (!same || waiting->chainId != argChainId || waiting->connection != *argConnection)) {
                dropped = Closed{waiting->receipt, ActionReceipts::Outcome::CANCELLED, "superseded", false};
                waiting.reset();
                ++waitTicket;
            }
            if (attempt && !attempt->authorized && (attempt->pending.chainId != argChainId || !argConnection ||
                attempt->pending.connection != *argConnection)) {
                attemptDropped = takeUnauthorizedLocked("superseded");
            }
        }
        wake.notify_all();
        if (dropped) {
            spdlog::info("make_follower_rejected reason=superseded");
            post(*dropped);
        }
        if (attemptDropped) {
            spdlog::info("make_follower_rejected reason=superseded");
            post(*attemptDropped);
        }
    }

    void MakeFollower::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::optional<Closed> dropped;
        std::optional<Closed> attemptDropped;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->chainId == argChainId) {
                capturedOffer.reset();
            }
            if (waiting && waiting->chainId == argChainId) {
                dropped = Closed{waiting->receipt, ActionReceipts::Outcome::CANCELLED, "superseded", false};
                waiting.reset();
                ++waitTicket;
            }
            if (attempt && !attempt->authorized && attempt->pending.chainId == argChainId) {
                attemptDropped = takeUnauthorizedLocked("superseded");
            }
        }
        wake.notify_all();
        if (dropped) {
            spdlog::info("make_follower_rejected reason=superseded");
            post(*dropped);
        }
        if (attemptDropped) {
            spdlog::info("make_follower_rejected reason=superseded");
            post(*attemptDropped);
        }
    }

    void MakeFollower::noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
        std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted) {
        // The closing reply is the newest NPC line this offer accepted for playback. A line that was
        // not queued leaves none, so a later action cannot recruit against an older reply.
        std::lock_guard lock(mutex);
        if (!capturedOffer || capturedOffer->acceptedMessageId || capturedOffer->chainId != argChainId ||
            capturedOffer->session.sessionId != argSessionId || capturedOffer->session.localEpoch != argOriginEpoch ||
            capturedOffer->identity.actorId != argSpeakerId || argMessageId <= 0 || argRequestId.empty()) {
            return;
        }
        if (!argAccepted) {
            capturedOffer->reply.reset();
            return;
        }
        capturedOffer->reply = Reply{argMessageId, argRequestId, argSessionId, argOriginEpoch, argSpeakerId, false, false, false};
    }

    void MakeFollower::noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
        const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken) {
        // The first completion of the bound reply wins. A stop-generation change is an explicit speech
        // stop for this offer. Anything else, including a skip, keeps the 12 second wait.
        std::optional<Pending> ready;
        std::optional<Closed> stopped;
        bool recruitNow = false;
        {
            std::lock_guard lock(mutex);
            if (!capturedOffer || !capturedOffer->reply || capturedOffer->reply->messageId != argMessageId || capturedOffer->chainId != argChainId ||
                capturedOffer->reply->requestId != argRequestId || capturedOffer->reply->sessionId != argSessionId ||
                capturedOffer->reply->originEpoch != argOriginEpoch || capturedOffer->reply->speakerId != argSpeakerId) {
                return;
            }
            if (capturedOffer->reply->played) {
                spdlog::info("make_follower_speech_replay message_id={}", argMessageId);
                return;
            }
            capturedOffer->reply->played = true;
            capturedOffer->reply->spoken = argSpoken;
            capturedOffer->reply->speechStopped = SpeakerManager::get().currentStopGeneration() != capturedOffer->stopGeneration;
            if (!waiting || waiting->closingMessageId != argMessageId) {
                return;
            }
            if (capturedOffer->reply->speechStopped) {
                stopped = Closed{waiting->receipt, ActionReceipts::Outcome::CANCELLED, "cancelled", false};
                waiting.reset();
                ++waitTicket;
            } else if (argSpoken) {
                ready = takeWaitingLocked();
                recruitNow = true;
            }
        }
        wake.notify_all();
        if (stopped) {
            spdlog::info("make_follower_rejected message_id={} reason=cancelled", argMessageId);
            post(*stopped);
        }
        if (recruitNow && ready) {
            schedule(std::move(*ready));
        }
    }

    void MakeFollower::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the speaking actor, the chain and the closing reply the direct line captured.
        // The boolean has to be JSON true. An integer, false, or an extra field is not an agreement.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const bool shaped = exactResult(result);
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto closingId = integer(result, CLOSING_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().makeFollowerGeneration();
        const bool bound = shaped && !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && closingId && *closingId > 0;
        if (!bound) {
            spdlog::info("make_follower_rejected message_id={} reason=binding_mismatch", argMessageId);
            post(Closed{std::move(argReceipt), ActionReceipts::Outcome::REFUSED, "binding_mismatch", false});
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        bool busy = false;
        bool speechStopped = false;
        bool wait = false;
        {
            std::lock_guard lock(mutex);
            const bool sameReply = capturedOffer && capturedOffer->reply && capturedOffer->reply->messageId == *closingId &&
                capturedOffer->reply->requestId == requestId && capturedOffer->reply->sessionId == argSession.sessionId &&
                capturedOffer->reply->originEpoch == argSession.localEpoch && capturedOffer->reply->speakerId == *actorId;
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (attempt || waiting) {
                busy = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (!sameReply || capturedOffer->acceptedMessageId || capturedOffer->identity.ownerRid != owner ||
                capturedOffer->identity.actorId != *actorId || capturedOffer->identity.characterId != *characterId) {
                mismatch = true;
            } else if (capturedOffer->reply->speechStopped || SpeakerManager::get().currentStopGeneration() != capturedOffer->stopGeneration) {
                capturedOffer->acceptedMessageId = argMessageId;
                speechStopped = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                Pending pending{argMessageId, *closingId, argSession, chainId, requestId, capturedOffer->identity, capturedOffer->connection,
                    capturedOffer->stopGeneration, Clock::now() + SPEECH_WAIT, std::move(argReceipt)};
                if (capturedOffer->reply->played && capturedOffer->reply->spoken) {
                    ready = std::move(pending);
                } else {
                    waiting = std::move(pending);
                    ++waitTicket;
                    wait = true;
                }
            }
        }
        wake.notify_all();
        if (replay) {
            spdlog::info("make_follower_replay message_id={}", argMessageId);
            return;
        }
        if (busy) {
            spdlog::info("make_follower_rejected message_id={} reason=pending", argMessageId);
            post(Closed{std::move(argReceipt), ActionReceipts::Outcome::REFUSED, "pending", false});
            return;
        }
        if (superseded) {
            spdlog::info("make_follower_rejected message_id={} reason=superseded", argMessageId);
            post(Closed{std::move(argReceipt), ActionReceipts::Outcome::CANCELLED, "superseded", false});
            return;
        }
        if (mismatch) {
            spdlog::info("make_follower_rejected message_id={} reason=binding_mismatch", argMessageId);
            post(Closed{std::move(argReceipt), ActionReceipts::Outcome::REFUSED, "binding_mismatch", false});
            return;
        }
        if (speechStopped) {
            spdlog::info("make_follower_rejected message_id={} reason=cancelled", argMessageId);
            post(Closed{std::move(argReceipt), ActionReceipts::Outcome::CANCELLED, "cancelled", false});
            return;
        }
        if (wait) {
            spdlog::info("make_follower_waiting message_id={} closing_message_id={}", argMessageId, *closingId);
            if (!ensureWaiter()) {
                std::optional<Pending> failed;
                {
                    std::lock_guard lock(mutex);
                    if (waiting && waiting->messageId == argMessageId) {
                        failed = takeWaitingLocked();
                    }
                }
                if (failed) {
                    post(Closed{std::move(failed->receipt), ActionReceipts::Outcome::FAILED, "helper_unavailable", false});
                }
            }
            return;
        }
        if (ready) {
            schedule(std::move(*ready));
        }
    }

    void MakeFollower::cancel(const char* argReason) {
        // A recruitment already accepted by begin stays, so a speech stop cannot race the stock call.
        // Everything older than that acceptance is dropped with the caller's reason.
        const char* reason = argReason && argReason[0] != '\0' ? argReason : "cancelled";
        std::optional<Closed> dropped;
        std::optional<Closed> attemptDropped;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            if (waiting) {
                dropped = Closed{std::move(waiting->receipt), outcomeFor(reason), reason, false};
                waiting.reset();
                ++waitTicket;
            }
            attemptDropped = takeUnauthorizedLocked(reason);
        }
        wake.notify_all();
        if (dropped) {
            spdlog::info("make_follower_rejected reason={}", reason);
            post(*dropped);
        }
        if (attemptDropped) {
            spdlog::info("make_follower_rejected reason={}", reason);
            post(*attemptDropped);
        }
    }

    void MakeFollower::clear() {
        // The save is ending. The receipt is not posted, including one whose helper already returned.
        std::optional<Closed> dropped;
        std::optional<Closed> attemptDropped;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            if (waiting) {
                dropped = Closed{std::move(waiting->receipt), ActionReceipts::Outcome::CANCELLED, "cancelled", true};
                waiting.reset();
                ++waitTicket;
            }
            if (attempt) {
                attemptDropped = Closed{std::move(attempt->pending.receipt), ActionReceipts::Outcome::CANCELLED, "cancelled", true};
                attempt.reset();
                observing.store(false, std::memory_order_relaxed);
            }
        }
        wake.notify_all();
        if (dropped) {
            post(*dropped);
        }
        if (attemptDropped) {
            post(*attemptDropped);
        }
    }

    bool MakeFollower::ensureWaiter() {
        // The waiter joins before its mutex and pending state are destroyed.
        try {
            std::call_once(waiterStarted, [this] {
                waiter = std::jthread([this](std::stop_token argStop) { runWaiter(argStop); });
            });
            return true;
        } catch (const std::system_error& argError) {
            spdlog::error("make_follower_waiter_failed code={}", argError.code().value());
            return false;
        }
    }

    std::optional<MakeFollower::Pending> MakeFollower::takeWaitingLocked() {
        // Caller holds mutex. The ticket moves so a waiter already asleep cannot recruit this one later.
        if (!waiting) {
            return std::nullopt;
        }
        auto pending = std::move(*waiting);
        waiting.reset();
        ++waitTicket;
        return pending;
    }

    std::optional<MakeFollower::Closed> MakeFollower::takeUnauthorizedLocked(const char* argReason) {
        // Caller holds mutex. begin is the gate. Once it has returned true the stock call may proceed.
        if (!attempt || attempt->authorized) {
            return std::nullopt;
        }
        Closed closed{std::move(attempt->pending.receipt), outcomeFor(argReason), argReason, false};
        attempt.reset();
        observing.store(false, std::memory_order_relaxed);
        return closed;
    }

    void MakeFollower::runWaiter(std::stop_token argStop) {
        // Sleeps until the armed deadline or until that recruitment is taken. A stop-generation change
        // at the deadline cancels. An unchanged generation recruits, which covers a line that never played.
        std::unique_lock lock(mutex);
        while (!argStop.stop_requested()) {
            if (!wake.wait(lock, argStop, [this] { return waiting.has_value(); }) || argStop.stop_requested()) {
                return;
            }
            const auto ticket = waitTicket;
            const auto when = waiting->deadline;
            const bool replaced = wake.wait_until(lock, argStop, when, [this, ticket] { return !waiting || waitTicket != ticket; });
            if (replaced || argStop.stop_requested() || !waiting || waitTicket != ticket) {
                continue;
            }
            const bool stopped = SpeakerManager::get().currentStopGeneration() != waiting->stopGeneration;
            auto pending = std::move(*waiting);
            waiting.reset();
            ++waitTicket;
            lock.unlock();
            if (stopped) {
                spdlog::info("make_follower_rejected message_id={} reason=cancelled", pending.messageId);
                post(Closed{std::move(pending.receipt), ActionReceipts::Outcome::CANCELLED, "cancelled", false});
            } else {
                spdlog::info("make_follower_timeout message_id={}", pending.messageId);
                schedule(std::move(pending));
            }
            lock.lock();
        }
    }

    void MakeFollower::schedule(Pending argPending) {
        // The API worker and the waiter must not touch the follower quest. The task rechecks the actor.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("make_follower_rejected message_id={} reason=helper_unavailable", argPending.messageId);
            post(Closed{std::move(argPending.receipt), ActionReceipts::Outcome::FAILED, "helper_unavailable", false});
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void MakeFollower::request(Pending argPending) {
        // Game thread. One attempt: the captured actor, load, connection and stock slot are read again.
        // The helper is queued only when the speech generation is still the one offer() captured.
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("make_follower_rejected message_id={} reason=load", argPending.messageId);
            post(Closed{std::move(argPending.receipt), ActionReceipts::Outcome::CANCELLED, "cancelled", true});
            return;
        }
        auto refuse = [&](const char* argReason) {
            spdlog::info("make_follower_rejected message_id={} reason={}", argPending.messageId, argReason ? argReason : "");
            post(Closed{std::move(argPending.receipt), outcomeFor(argReason), argReason, false});
        };
        if (!ActorCondition::onMainThread()) {
            refuse("actors_unavailable");
            return;
        }
        const auto connection = ServerHandshake::get().makeFollowerGeneration();
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = !attempt && capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argPending.messageId &&
                capturedOffer->chainId == argPending.chainId && capturedOffer->identity.actorId == argPending.identity.actorId &&
                capturedOffer->identity.nativeHandle == argPending.identity.nativeHandle &&
                capturedOffer->identity.baseId == argPending.identity.baseId &&
                capturedOffer->identity.characterId == argPending.identity.characterId && capturedOffer->connection == argPending.connection &&
                capturedOffer->session == argPending.session && capturedOffer->stopGeneration == argPending.stopGeneration &&
                activeChain == argPending.chainId && connection && activeConnection && *activeConnection == *connection &&
                *connection == argPending.connection;
        }
        if (!current) {
            refuse("superseded");
            return;
        }
        if (SpeakerManager::get().currentStopGeneration() != argPending.stopGeneration) {
            refuse("cancelled");
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.identity.actorId);
        if (!sameActor(actor, argPending.identity)) {
            refuse("actors_unavailable");
            return;
        }
        if (const char* why = refusal(*actor, argPending.session, argPending.identity.characterId, argPending.identity.baseId, true)) {
            refuse(why);
            return;
        }
        const auto token = Uuid::random();
        bool armed = false;
        {
            std::lock_guard lock(mutex);
            const auto stillConnection = ServerHandshake::get().makeFollowerGeneration();
            const bool still = !attempt && LoadEpoch::matches(argPending.session) && capturedOffer &&
                capturedOffer->chainId == argPending.chainId && capturedOffer->connection == argPending.connection &&
                capturedOffer->identity.actorId == argPending.identity.actorId && activeChain == argPending.chainId && activeConnection &&
                *activeConnection == argPending.connection && stillConnection && *stillConnection == argPending.connection &&
                SpeakerManager::get().currentStopGeneration() == argPending.stopGeneration;
            if (still) {
                Attempt created;
                created.pending = std::move(argPending);
                created.token = token;
                created.until = Clock::now() + PROOF_WAIT;
                attempt = std::move(created);
                observing.store(true, std::memory_order_relaxed);
                armed = true;
            }
        }
        if (!armed) {
            refuse("superseded");
            return;
        }
        // The helper can call begin and note before this returns. A missing attempt then was already settled.
        if (!queueHelper(actor, token)) {
            std::optional<Closed> failed;
            {
                std::lock_guard lock(mutex);
                if (attempt && attempt->token == token && !attempt->authorized && !attempt->noted) {
                    failed = Closed{std::move(attempt->pending.receipt), ActionReceipts::Outcome::FAILED, "helper_unavailable", false};
                    attempt.reset();
                    observing.store(false, std::memory_order_relaxed);
                }
            }
            if (failed) {
                spdlog::info("make_follower_rejected reason=helper_unavailable");
                post(*failed);
            }
        }
    }

    void MakeFollower::onPlayerUpdate() {
        // Idle cost is the atomic. The lock is taken only while the one recruitment exists.
        if (!observing.load(std::memory_order_relaxed) || !ActorCondition::onMainThread()) {
            return;
        }
        std::optional<Closed> expired;
        bool look = false;
        {
            std::lock_guard lock(mutex);
            if (!attempt) {
                observing.store(false, std::memory_order_relaxed);
                return;
            }
            if (!LoadEpoch::matches(attempt->pending.session)) {
                expired = Closed{std::move(attempt->pending.receipt), ActionReceipts::Outcome::CANCELLED, "cancelled", true};
                attempt.reset();
                observing.store(false, std::memory_order_relaxed);
            } else if (Clock::now() >= attempt->until) {
                const char* reason = attempt->authorized ? "not_observed" : "recruit_failed";
                expired = Closed{std::move(attempt->pending.receipt), outcomeFor(reason), reason, false};
                const auto messageId = attempt->pending.messageId;
                attempt.reset();
                observing.store(false, std::memory_order_relaxed);
                spdlog::info("make_follower_rejected message_id={} reason={}", messageId, reason);
            } else {
                look = attempt->noted;
            }
        }
        if (expired) {
            post(*expired);
            return;
        }
        if (look) {
            prove();
        }
    }

    void MakeFollower::prove() {
        // Observe stock membership on the game thread after the helper returns.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        Identity identity;
        LoadSession session;
        std::string token;
        std::int64_t messageId = 0;
        {
            std::lock_guard lock(mutex);
            if (!attempt || !attempt->noted) {
                return;
            }
            identity = attempt->pending.identity;
            session = attempt->pending.session;
            token = attempt->token;
            messageId = attempt->pending.messageId;
        }
        if (!LoadEpoch::matches(session)) {
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(identity.actorId);
        if (!sameActor(actor, identity)) {
            std::optional<Closed> lost;
            {
                std::lock_guard lock(mutex);
                if (attempt && attempt->token == token && attempt->noted) {
                    lost = Closed{std::move(attempt->pending.receipt), ActionReceipts::Outcome::FAILED, "actor_lost", false};
                    attempt.reset();
                    observing.store(false, std::memory_order_relaxed);
                }
            }
            if (lost) {
                spdlog::info("make_follower_rejected message_id={} reason=actor_lost", messageId);
                post(*lost);
            }
            return;
        }
        if (!PlayerFollowers::isExactStockMember(*actor)) {
            return;
        }
        std::optional<Closed> applied;
        {
            std::lock_guard lock(mutex);
            if (attempt && attempt->token == token && attempt->noted && LoadEpoch::matches(session) &&
                attempt->pending.identity.actorId == identity.actorId &&
                attempt->pending.identity.nativeHandle == identity.nativeHandle && attempt->pending.identity.baseId == identity.baseId) {
                applied = Closed{std::move(attempt->pending.receipt), ActionReceipts::Outcome::APPLIED, "recruit_follower", false};
                attempt.reset();
                observing.store(false, std::memory_order_relaxed);
            }
        }
        if (applied) {
            if (LoadEpoch::matches(session)) {
                CompanionOrders::get().releaseForRecruitment(*actor);
            }
            spdlog::info("make_follower_applied message_id={} npc={:08X}", messageId, identity.actorId);
            post(*applied);
        }
    }

    bool MakeFollower::sameActor(RE::Actor* argActor, const Identity& argIdentity) {
        // The form, the native handle and the actor base all have to name the one pending actor.
        const auto* base = argActor ? argActor->GetActorBase() : nullptr;
        return argActor && base && argActor->GetFormID() == argIdentity.actorId && argActor->GetHandle().native_handle() == argIdentity.nativeHandle &&
            base->GetFormID() == argIdentity.baseId;
    }

    bool MakeFollower::begin(RE::Actor* argActor, const std::string& argToken) {
        // Inside the helper and before SetFollower. One token is accepted once. Cancel, a second call, the wrong
        // actor, a save and a dropped connection return false on any thread. The actor and the stock slot are
        // read again only on the game thread, without re-entering the script VM.
        if (argToken.empty() || !argActor) {
            return false;
        }
        // Papyrus registration does not keep this native on the game thread (see EquipGear::begin). The actor was
        // checked on the game thread just before the helper was queued, and the helper itself requires the empty
        // stock alias, so off that thread only the state checks and the actor's FormID are compared.
        const bool onMain = ActorCondition::onMainThread();
        const char* why = nullptr;
        bool discard = false;
        std::optional<Closed> closed;
        {
            std::lock_guard lock(mutex);
            if (!attempt || attempt->token != argToken || attempt->authorized || attempt->noted) {
                return false;
            }
            const auto& pending = attempt->pending;
            const auto live = ServerHandshake::get().makeFollowerGeneration();
            const bool loaded = LoadEpoch::matches(pending.session);
            const bool bound = loaded && Clock::now() < attempt->until && activeChain == pending.chainId && activeConnection && *activeConnection == pending.connection && live &&
                *live == pending.connection && SpeakerManager::get().currentStopGeneration() == pending.stopGeneration && capturedOffer &&
                capturedOffer->chainId == pending.chainId && capturedOffer->connection == pending.connection &&
                capturedOffer->identity.actorId == pending.identity.actorId && capturedOffer->identity.nativeHandle == pending.identity.nativeHandle &&
                capturedOffer->identity.baseId == pending.identity.baseId && capturedOffer->session == pending.session;
            if (!loaded) {
                why = "cancelled";
                discard = true;
            } else if (onMain ? !sameActor(argActor, pending.identity) : argActor->GetFormID() != pending.identity.actorId) {
                why = "actors_unavailable";
            } else if (!bound) {
                why = "superseded";
            } else if (const char* blocked = onMain ?
                refusal(*argActor, pending.session, pending.identity.characterId, pending.identity.baseId, false) : nullptr) {
                why = blocked;
            } else {
                if (!onMain) {
                    spdlog::info("make_follower_begin_off_game_thread message_id={} checked_by=request", pending.messageId);
                }
                // Give the accepted stock call its own bounded window for the return and alias proof.
                attempt->authorized = true;
                attempt->until = Clock::now() + PROOF_WAIT;
                return true;
            }
            closed = Closed{std::move(attempt->pending.receipt), discard ? ActionReceipts::Outcome::CANCELLED : outcomeFor(why), why, discard};
            attempt.reset();
            observing.store(false, std::memory_order_relaxed);
        }
        if (closed) {
            spdlog::info("make_follower_rejected reason={}", why ? why : "");
            post(*closed);
        }
        return false;
    }

    void MakeFollower::note(RE::Actor* argActor, const std::string& argToken) {
        // Qualified thread. SetFollower has returned for this token. The wrong actor or a save ends the
        // proof without reporting applied. A matching call only records the return; the alias is read
        // afterwards. This call itself is not success. An unqualified call does not read the alias.
        if (argToken.empty() || !ActorCondition::onMainThread()) {
            if (!argToken.empty()) {
                spdlog::warn("make_follower_note_refused reason=not_game_thread");
            }
            return;
        }
        const char* why = nullptr;
        bool discard = false;
        std::optional<Closed> closed;
        bool accepted = false;
        std::int64_t messageId = 0;
        RE::FormID actorId = 0;
        {
            std::lock_guard lock(mutex);
            if (!attempt || attempt->token != argToken || !attempt->authorized || attempt->noted) {
                return;
            }
            messageId = attempt->pending.messageId;
            if (!LoadEpoch::matches(attempt->pending.session)) {
                why = "cancelled";
                discard = true;
            } else if (!sameActor(argActor, attempt->pending.identity)) {
                why = "actors_unavailable";
            } else {
                attempt->noted = true;
                actorId = attempt->pending.identity.actorId;
                accepted = true;
            }
            if (!accepted) {
                closed = Closed{std::move(attempt->pending.receipt), discard ? ActionReceipts::Outcome::CANCELLED : outcomeFor(why), why, discard};
                attempt.reset();
                observing.store(false, std::memory_order_relaxed);
            }
        }
        if (closed) {
            spdlog::info("make_follower_rejected message_id={} reason={}", messageId, why ? why : "");
            post(*closed);
            return;
        }
        if (!accepted) {
            return;
        }
        spdlog::info("make_follower_noted message_id={} npc={:08X}", messageId, actorId);
        prove();
    }
}
