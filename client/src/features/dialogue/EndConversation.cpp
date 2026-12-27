// End conversation. The server names the closing reply message; SpeakerManager's existing completion
// decides whether that line was spoken. A spoken close ends that NPC's part of the conversation.

#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/EndConversation.h"
#include "features/dialogue/PlayerAttention.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"

#include <spdlog/spdlog.h>

namespace chim {
    namespace {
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

        // Posts argReceipt after the lock is released. A load uses discard instead, so nothing is sent late.
        void report(const std::optional<ActionReceipt>& argReceipt, ActionReceipts::Outcome argOutcome, const char* argReason) {
            if (!argReceipt) {
                return;
            }
            ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
        }

        // Game thread. Lets the NPC's own AI choose its package again, unless a scene, combat or a quest package
        // owns it: those are left exactly as they are. Returns the receipt reason. No walk is ordered.
        const char* resumeOwnBehaviour(RE::FormID argSpeakerId) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
            if (!actor || !actor->Is3DLoaded() || actor->IsDead()) {
                return "conversation_ended";
            }
            const auto* package = actor->GetCurrentPackage();
            const char* kept = actor->GetCurrentScene() ? "ended_scene"
                : actor->IsInCombat()                   ? "ended_combat"
                : package && package->ownerQuest        ? "ended_quest_package"
                                                        : nullptr;
            if (kept) {
                spdlog::info("end_conversation_ai_untouched npc={:08X} reason={}", argSpeakerId, kept);
                return kept;
            }
            if (actor->GetActorRuntimeData().currentProcess) {
                actor->EvaluatePackage(true, false);
            }
            return "conversation_ended";
        }
    }

    EndConversation& EndConversation::get() {
        // One instance for the process. The hold is not saved, so nothing is loaded here.
        static EndConversation instance;
        return instance;
    }

    void EndConversation::trackTurn(std::string argChainId, std::optional<std::uint64_t> argConnection) {
        std::vector<ActionReceipt> cancelled;
        {
            std::lock_guard lock(mutex);
            if (activeChain == argChainId && activeConnection == argConnection) {
                return;
            }
            activeChain = std::move(argChainId);
            activeConnection = argConnection;
            for (const auto& [id, pending] : waiting) {
                if (pending.receipt) {
                    cancelled.push_back(*pending.receipt);
                }
            }
            waiting.clear();
            closing.clear();
            terminalMessages.clear();
        }
        for (const auto& receipt : cancelled) {
            ActionReceipts::get().report(receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
    }

    EndConversation::Sweep EndConversation::sweepLocked(Clock::time_point argNow) {
        // Notes from another load cannot settle an action of this one. A waiting action that outlives
        // its memory is expired only while that load is still the one being played.
        Sweep sweep;
        for (auto entry = closing.begin(); entry != closing.end();) {
            if (argNow - entry->second.at > MEMORY || !LoadEpoch::matches(entry->second.originEpoch, entry->second.sessionId)) {
                entry = closing.erase(entry);
            } else {
                ++entry;
            }
        }
        for (auto entry = holds.begin(); entry != holds.end();) {
            if (argNow >= entry->second.until || !LoadEpoch::matches(entry->second.session)) {
                entry = holds.erase(entry);
            } else {
                ++entry;
            }
        }
        for (auto entry = waiting.begin(); entry != waiting.end();) {
            const bool aged = argNow - entry->second.at > MEMORY;
            const bool current = LoadEpoch::matches(entry->second.session);
            if (!aged && current) {
                ++entry;
                continue;
            }
            if (entry->second.receipt) {
                auto& receipts = current ? sweep.expired : sweep.dropped;
                receipts.push_back(*entry->second.receipt);
            }
            entry = waiting.erase(entry);
        }
        return sweep;
    }

    void EndConversation::finishSweep(const Sweep& argSweep) {
        for (const auto& receipt : argSweep.expired) {
            ActionReceipts::get().report(receipt, ActionReceipts::Outcome::EXPIRED, "lifetime");
        }
        for (const auto& receipt : argSweep.dropped) {
            ActionReceipts::get().discard(receipt);
        }
    }

    void EndConversation::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names one reply message. It waits for that message's first SpeakerManager outcome.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto closingId = integer(result, CLOSING_FIELD);
        const auto speakerId = ReferenceResolver::parseRid(owner);
        const bool bound = !requestId.empty() && !chainId.empty() && speakerId && characterId && *characterId > 0 && closingId && *closingId > 0;
        if (!bound) {
            spdlog::info("end_conversation_rejected message_id={} reason=binding_mismatch", argMessageId);
            report(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        std::optional<Pending> ready;
        bool spoken = false;
        Sweep sweep;
        std::optional<ActionReceipt> refused;
        bool superseded = false;
        const auto connection = ServerHandshake::get().endConversationGeneration();
        {
            std::lock_guard lock(mutex);
            sweep = sweepLocked(Clock::now());
            if (activeChain != chainId || !connection || activeConnection != connection) {
                superseded = true;
            } else if (const auto terminal = terminalMessages.find(*speakerId); terminal != terminalMessages.end()) {
                // One close per NPC and chain: a Rechat responder may leave after another NPC already did.
                if (terminal->second != argMessageId) {
                    refused = std::move(argReceipt);
                }
            } else {
                terminalMessages.emplace(*speakerId, argMessageId);
                Pending pending{argMessageId, *closingId, argSession, requestId, chainId, owner, *speakerId, *characterId,
                    std::move(argReceipt), Clock::now()};
                const auto found = closing.find(*closingId);
                if (found == closing.end()) {
                    waiting.emplace(*closingId, std::move(pending));
                    spdlog::info("end_conversation_waiting message_id={} closing_message_id={}", argMessageId, *closingId);
                } else {
                    const bool sameLine = found->second.requestId == requestId && found->second.chainId == chainId &&
                        found->second.sessionId == argSession.sessionId && found->second.originEpoch == argSession.localEpoch;
                    const bool sameSpeaker = found->second.speakerId != 0 && found->second.speakerId == *speakerId;
                    if (!sameLine || (found->second.spoken && !sameSpeaker)) {
                        refused = std::move(pending.receipt);
                    } else {
                        spoken = found->second.spoken;
                        ready = std::move(pending);
                    }
                }
            }
        }
        finishSweep(sweep);
        if (superseded) {
            report(argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
        report(refused, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
        if (ready) {
            schedule(std::move(*ready), spoken);
        }
    }

    void EndConversation::noteClosingSpeech(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
        const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken) {
        // The first completion wins. SpeakerManager does not replay a skipped line, and a second callback
        // must not start a hold the cancellation already refused.
        if (argMessageId <= 0 || argChainId.empty() || argSessionId.empty()) {
            return;
        }
        std::optional<Pending> ready;
        bool spoken = false;
        Sweep sweep;
        std::optional<ActionReceipt> mismatched;
        {
            std::lock_guard lock(mutex);
            if (!activeConnection || activeChain != argChainId) {
                return;
            }
            sweep = sweepLocked(Clock::now());
            if (closing.contains(argMessageId)) {
                spdlog::info("end_conversation_speech_replay message_id={}", argMessageId);
            } else {
                if (closing.size() >= MAX_CLOSING_NOTES) {
                    closing.erase(closing.begin());
                }
                closing.emplace(argMessageId, Closing{argRequestId, argChainId, argSessionId, argOriginEpoch, argSpeakerId, argSpoken,
                    Clock::now()});
                const auto found = waiting.find(argMessageId);
                if (found != waiting.end()) {
                    const bool sameLine = found->second.requestId == argRequestId && found->second.chainId == argChainId &&
                        found->second.session.sessionId == argSessionId && found->second.session.localEpoch == argOriginEpoch;
                    const bool sameSpeaker = argSpeakerId != 0 && argSpeakerId == found->second.speakerId;
                    if (!sameLine || (argSpoken && !sameSpeaker)) {
                        mismatched = std::move(found->second.receipt);
                        waiting.erase(found);
                    } else {
                        spoken = argSpoken;
                        ready = std::move(found->second);
                        waiting.erase(argMessageId);
                    }
                }
            }
        }
        finishSweep(sweep);
        if (mismatched) {
            spdlog::info("end_conversation_rejected message_id={} reason=binding_mismatch", mismatched->messageId);
            ActionReceipts::get().report(*mismatched, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
        }
        if (ready) {
            schedule(std::move(*ready), spoken);
        }
    }

    void EndConversation::schedule(Pending argPending, bool argSpoken) {
        // The speaker thread must not touch the actor. The task applies the ending, or records that the line
        // was not spoken. OrderQuest and Background Life are not asked to release a package.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("end_conversation_rejected message_id={} reason=helper_unavailable", argPending.actionMessageId);
            report(argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending), argSpoken]() { apply(pending, argSpoken); });
    }

    void EndConversation::apply(const Pending& argPending, bool argSpoken) {
        // Game thread. An unspoken close cancels the hold. A spoken close remembers this actor until HOLD
        // elapses or the load changes, whichever comes first, then ends its part of the conversation: its
        // remaining lines, its Rechat turns, the reply wait, the listener hold and the head turn. No package
        // stack is edited.
        if (!LoadEpoch::matches(argPending.session)) {
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        if (!argSpoken) {
            spdlog::info("end_conversation_cancelled message_id={} closing_message_id={} reason=unspoken", argPending.actionMessageId,
                argPending.closingMessageId);
            report(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "unspoken");
            return;
        }
        const auto agent = AgentRegistry::get().find(argPending.ownerRid);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId != argPending.characterId ||
            agent->sessionId != argPending.session.sessionId) {
            spdlog::info("end_conversation_rejected message_id={} reason=actors_unavailable", argPending.actionMessageId);
            report(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        const auto connection = ServerHandshake::get().endConversationGeneration();
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = activeChain == argPending.chainId && connection && activeConnection == connection;
            if (current) {
                holds[argPending.speakerId] = Hold{argPending.session, argPending.ownerRid, argPending.characterId, Clock::now() + HOLD};
            }
        }
        if (!current) {
            report(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        // 1. Lines of this NPC still queued or playing stop; other speakers keep theirs. 2. Its reply wait and
        //    listener hold end, so it walks again, and its head turn is released. 3. It leaves a group
        //    conversation that goes on; alone, the exchange ends on the server too, so no follow-up is asked for.
        SpeakerManager::get().stopSpeaker(argPending.speakerId);
        ConversationManners::endConversationWith(argPending.speakerId);
        PlayerAttention::release(argPending.speakerId);
        const bool othersStay = DialogueRequests::endConversationWith(argPending.speakerId);
        if (!othersStay) {
            DialogueResults::endRechatChain(argPending.chainId);
        }
        const char* reason = resumeOwnBehaviour(argPending.speakerId);
        spdlog::info("end_conversation_applied message_id={} npc={:08X} character_id={} seconds={} group_continues={} reason={}",
            argPending.actionMessageId, argPending.speakerId, argPending.characterId, static_cast<int>(HOLD.count()), othersStay, reason);
        report(argPending.receipt, ActionReceipts::Outcome::APPLIED, reason);
    }

    bool EndConversation::offerRechat(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argGeneration) {
        // Game thread. The continuation's responder may close its own part of the conversation, on the chain the
        // player's line opened. A chain the root already tracks with this connection keeps its waiting actions.
        if (argChainId.empty() || argGeneration == 0 || !LoadEpoch::matches(argSession)) {
            return false;
        }
        if (argResponder.IsDead() || !argResponder.Is3DLoaded() || unavailable(&argResponder)) {
            spdlog::info("rechat_end_conversation_not_offered npc={:08X} reason=actor_unavailable", argResponder.GetFormID());
            return false;
        }
        trackTurn(argChainId, argGeneration);
        return true;
    }

    bool EndConversation::rechatLive(const std::string& argChainId, std::uint64_t argGeneration) {
        // API worker, just before the continuation is sent: the chain is still the tracked one on that connection.
        std::lock_guard lock(mutex);
        return activeChain == argChainId && activeConnection == argGeneration;
    }

    bool EndConversation::unavailable(RE::Actor* argActor) {
        // Game thread. A hold for another character that reused this FormID does not block the new actor.
        if (!argActor) {
            return false;
        }
        const auto formId = argActor->GetFormID();
        Sweep sweep;
        std::optional<Hold> hold;
        {
            std::lock_guard lock(mutex);
            sweep = sweepLocked(Clock::now());
            const auto found = holds.find(formId);
            if (found != holds.end()) {
                hold = found->second;
            }
        }
        finishSweep(sweep);
        if (!hold) {
            return false;
        }
        const auto agent = AgentRegistry::get().find(hold->rid);
        if (agent && agent->characterId != hold->characterId) {
            std::lock_guard lock(mutex);
            const auto found = holds.find(formId);
            if (found != holds.end() && found->second.characterId == hold->characterId) {
                holds.erase(found);
            }
            return false;
        }
        return true;
    }

    void EndConversation::clear() {
        // Local only. Receipts already copied out fail their own send check after the load invalidates them.
        std::vector<ActionReceipt> dropped;
        {
            std::lock_guard lock(mutex);
            for (auto& entry : waiting) {
                if (entry.second.receipt) {
                    dropped.push_back(*entry.second.receipt);
                }
            }
            waiting.clear();
            closing.clear();
            holds.clear();
            terminalMessages.clear();
            activeChain.clear();
            activeConnection.reset();
        }
        for (const auto& receipt : dropped) {
            ActionReceipts::get().discard(receipt);
        }
    }
}
