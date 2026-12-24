// Picks a fighting managed NPC on a fixed cadence, asks the server for its combat bark, binds the result
// to the live speaker for playback and retires or cancels that one bark. See CombatBark.h.
#include "features/dialogue/CombatBark.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "core/Config.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "audio/AudioManager.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/speech/SpeakerManager.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"

#include <algorithm>
#include <thread>
#include <vector>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;

        // The original plugin's IsActorLoadedInPlayerCell plus IsInCombat: a living, loaded, processed
        // NPC in the player's own cell that is fighting now.
        bool fightingInPlayerCell(RE::Actor& argActor, const RE::PlayerCharacter& argPlayer) {
            const auto* cell = argPlayer.GetParentCell();
            return cell && !argActor.IsPlayerRef() && !argActor.IsDead() && argActor.Is3DLoaded() &&
                argActor.GetActorRuntimeData().currentProcess && argActor.IsInCombat() && argActor.GetParentCell() == cell;
        }

        // Only an active, managed agent registered in argSession with a character may bark.
        std::optional<Agent> managedAgent(const std::string& argRid, const LoadSession& argSession) {
            auto agent = AgentRegistry::get().find(argRid);
            if (!agent || !agent->active || agent->state != Agent::State::MANAGED || agent->characterId <= 0 ||
                agent->sessionId != argSession.sessionId) {
                return std::nullopt;
            }
            return agent;
        }
    }

    // Created on first use and never destroyed.
    CombatBark& CombatBark::get() {
        static CombatBark instance;
        return instance;
    }

    // Runs on every qualified player update. An outstanding bark is rechecked first; otherwise real work
    // happens at most twice per cadence: one look at the actor list, then one recheck and send on the
    // following update. A choice is consumed before it is checked, so repeated updates can never send it
    // twice. Without the combat_bark capability no actor is read and nothing is sent.
    void CombatBark::onPlayerUpdate(RE::PlayerCharacter& argPlayer) {
        const auto ready = LoadEpoch::ready();
        const auto now = Clock::now();
        if (ready != epoch) {
            // A changed ready epoch (a new load, or 0 while none is ready) drops the choice and the slot, and
            // waits a full cadence. A request still queued then fails current() and is dropped unsent; the
            // cancel is only posted while the request's own load still matches.
            epoch = ready;
            selections.clear();
            invalidate("epoch");
            nextLook = now + CADENCE;
            return;
        }
        if (!epoch) {
            return;
        }

        for (const auto& slot : pending) {
            if (const auto request = slot.load()) {
                watch(request, argPlayer, now);
            }
        }

        if (!selections.empty()) {
            auto chosen = std::move(selections);
            selections.clear();
            if (!idle()) {
                return;
            }
            std::erase_if(chosen, [&](const Selection& actor) { return !stillEligible(actor, argPlayer); });
            if (!chosen.empty()) {
                // Link only this pair. Either request can reach the server first.
                const auto first = Uuid::random();
                const auto second = chosen.size() == 2 ? Uuid::random() : std::string{};
                const auto conversation = ConversationRegistry::enabled() ? Uuid::random() : std::string{};
                send(chosen.front(), 0, first, second, conversation);
                if (!second.empty()) {
                    send(chosen.back(), 1, second, first, conversation);
                }
            }
            return;
        }

        if (now < nextLook) {
            return;
        }
        nextLook = now + CADENCE;
        const auto capability = ServerHandshake::get().combatBarkGeneration();
        if (!capability) {
            return;
        }
        const auto session = LoadEpoch::sessionOf(epoch);
        if (!session || !idle()) {
            return;
        }
        selections = chooseSpeakers(argPlayer, *session);
        for (auto& chosen : selections) {
            chosen.capability = *capability;
        }
    }

    // Bounded by MAX_ACTORS_SCANNED reads and MAX_CANDIDATES kept. Shuffle once so the first
    // fighter stays uniformly random even when there is no eligible second voice.
    std::vector<CombatBark::Selection> CombatBark::chooseSpeakers(RE::PlayerCharacter& argPlayer, const LoadSession& argSession) {
        auto* process = RE::ProcessLists::GetSingleton();
        auto* cell = argPlayer.GetParentCell();
        if (!process || !cell) {
            return {};
        }
        const auto input = inputGeneration.load();
        std::vector<Selection> candidates;
        candidates.reserve(MAX_CANDIDATES);
        std::size_t scanned = 0;
        for (const auto& handle : process->highActorHandles) {
            if (scanned++ == MAX_ACTORS_SCANNED || candidates.size() == MAX_CANDIDATES) {
                break;
            }
            const auto actor = handle.get();
            if (!actor || !fightingInPlayerCell(*actor, argPlayer)) {
                continue;
            }
            const auto rid = ReferenceResolver::toRid(actor->GetFormID());
            const auto agent = managedAgent(rid, argSession);
            if (!agent) {
                continue;
            }
            candidates.push_back({handle, actor->GetFormID(), cell, rid, agent->characterId, argSession, 0, input});
        }
        std::shuffle(candidates.begin(), candidates.end(), random);
        if (candidates.size() > 1 && ConversationRegistry::enabled() && SpeakerManager::extraVoiceAvailable()) {
            const auto& first = candidates.front();
            const auto other = std::find_if(candidates.begin() + 1, candidates.end(), [&](const Selection& actor) {
                return actor.characterId != first.characterId && actor.formId != first.formId;
            });
            if (other != candidates.end()) {
                std::iter_swap(candidates.begin() + 1, other);
                candidates.resize(2);
            } else {
                candidates.resize(1);
            }
        } else if (candidates.size() > 1) {
            candidates.resize(1);
        }
        return candidates;
    }

    // The original plugin rechecked life, combat and cell on its worker; here the recheck runs on the
    // player update, on the game thread, against the exact actor, cell, load and registration. The same
    // check guards the choice before sending and the bark while it is prepared and played.
    bool CombatBark::stillEligible(const Selection& argSelection, RE::PlayerCharacter& argPlayer) const {
        if (inputGeneration.load() != argSelection.input || ServerHandshake::get().combatBarkGeneration() != argSelection.capability ||
            !LoadEpoch::matches(argSelection.session) || argPlayer.GetParentCell() != argSelection.cell) {
            return false;
        }
        const auto actor = argSelection.handle.get();
        if (!actor || actor->GetFormID() != argSelection.formId || !fightingInPlayerCell(*actor, argPlayer) ||
            ReferenceResolver::toRid(actor->GetFormID()) != argSelection.rid) {
            return false;
        }
        const auto agent = managedAgent(argSelection.rid, argSelection.session);
        return agent && agent->characterId == argSelection.characterId;
    }

    // The same "nothing else is talking" checks the companion comment uses, plus a pending companion comment
    // and this feature's own slot. Every check only reads; none cancels or changes other work.
    bool CombatBark::idle() const {
        return !pending[0].load() && !pending[1].load() && !DialogueRequests::companionCommentPending() && !PushToTalk::get().busyForCombatBark() &&
            !SpeakerManager::get().busyForCompanionComment() && !NarratorDialogue::hasPendingReply() &&
            !ServerSocket::get().clientId().empty();
    }

    // Covers both the wait for the result and the playback. Lines of other features stay untouched:
    // the bark yields to ordinary speech queued or playing (busyForCompanionComment does not count the
    // bark's own line), to a push-to-talk press or blocked input, and to a narrator reply. A check the
    // speech worker is waiting on is answered on this update; otherwise checks are spaced by
    // RECHECK_INTERVAL to keep the registry and handle reads off most frames.
    void CombatBark::watch(const std::shared_ptr<Request>& argRequest, RE::PlayerCharacter& argPlayer, Clock::time_point argNow) {
        if (!current(argRequest)) {
            spdlog::info("combat_bark_retired reason=stale chain_id={}", argRequest->chainId);
            retire(argRequest, true);
            return;
        }
        const auto ticket = argRequest->validationRequested.load();
        const bool asked = ticket != argRequest->validationPassed.load();
        if (!asked && argNow < argRequest->nextRecheck) {
            return;
        }
        argRequest->nextRecheck = argNow + RECHECK_INTERVAL;
        const char* reason = nullptr;
        if (!stillEligible(argRequest->selection, argPlayer)) {
            reason = "speaker";
        } else if (PushToTalk::get().busyForCombatBark()) {
            reason = "input";
        } else if (SpeakerManager::get().busyForCompanionComment()) {
            reason = "other_speech";
        } else if (NarratorDialogue::hasPendingReply()) {
            reason = "narrator";
        }
        if (reason) {
            spdlog::info("combat_bark_retired reason={} chain_id={}", reason, argRequest->chainId);
            retire(argRequest, true);
            return;
        }
        if (asked) {
            argRequest->validationPassed.store(ticket);
        }
    }

    // Reserve the actor's slot before posting so a fast answer can bind immediately.
    // Any answer but 202, and a request the queue refuses, free it again; a 202 keeps it until its line
    // ends, it is retired, or REQUEST_LIFETIME passes without its line starting.
    void CombatBark::send(const Selection& argSelection, std::size_t argSlot, const std::string& argChain, const std::string& argPartner,
        const std::string& argConversation) {
        const auto request = std::make_shared<Request>();
        request->selection = argSelection;
        request->chainId = argChain;
        request->conversation = argConversation;
        request->slot = argSlot;
        request->gamets = SaveState::currentGamets();
        request->gametm = ContextEvents::currentGametm();
        request->connection = ServerSocket::get().connectionEpoch();
        request->expires = Clock::now() + REQUEST_LIFETIME;
        std::shared_ptr<Request> empty;
        if (!pending[argSlot].compare_exchange_strong(empty, request)) {
            return;
        }
        const auto& session = argSelection.session;
        spdlog::info("combat_bark_sent chain_id={} rid={} character_id={}", request->chainId, argSelection.rid, argSelection.characterId);

        nlohmann::json body = {{"type", REQUEST_TYPE}, {"chain_id", request->chainId},
            {"playthrough_id", session.playthroughId}, {"session_id", session.sessionId},
            {"gamets", request->gamets}, {"gametm", request->gametm}, {"speaker_rid", argSelection.rid},
            {"speaker_character_id", argSelection.characterId}};
        if (!argConversation.empty()) {
            body["conversation_id"] = argConversation;
            body["multichat"] = true;
            body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
        }
        if (!argPartner.empty()) {
            body["partner_chain"] = argPartner;
        }
        const bool queued = ApiClient::get().post(DialogueRequests::REQUEST_PATH, std::move(body),
            [this, request](const ApiResponse& argResponse) {
                if (argResponse.status != 202) {
                    // Only a transport failure may have reached the server, so only it is cancelled there.
                    spdlog::info("combat_bark_not_accepted chain_id={} status={} withdrawn={}", request->chainId,
                        argResponse.status, argResponse.withdrawn);
                    retire(request, !argResponse.withdrawn && argResponse.status == 0);
                }
            },
            session.localEpoch, [this, request]() { return current(request); });
        if (!queued) {
            spdlog::warn("combat_bark_not_queued chain_id={}", request->chainId);
            retire(request, false);
        }
    }

    // Accepts only the request's own line: same chain, load, speaker reference and RID, and character,
    // claimed once. The witness closures hold the request itself, so a later bark never satisfies them.
    // The actor handle is the one chosen in the look, which SpeakerManager compares with the speaker it
    // resolves before every game-thread touch. Text, subtitle and audio path are left as they came, so a
    // text-only bark is still shown as a timed subtitle.
    bool CombatBark::bind(SpeechLine& argLine, const nlohmann::json& argResult, const std::string& argConversation) {
        auto request = pending[0].load();
        if (!request || request->chainId != argLine.chainId) {
            request = pending[1].load();
        }
        const auto kind = argResult.find("kind");
        const auto character = argResult.find("speaker_character_id");
        if (!request || !current(request) || kind == argResult.end() || !kind->is_string() || *kind != RESULT_KIND ||
            argLine.chainId != request->chainId || argConversation != request->conversation || argLine.originEpoch != request->selection.session.localEpoch ||
            argLine.speakerId != request->selection.formId || ReferenceResolver::toRid(argLine.speakerId) != request->selection.rid ||
            character == argResult.end() || !character->is_number_integer() || *character != request->selection.characterId ||
            request->claimed.exchange(true)) {
            spdlog::info("combat_bark_result_unbound chain_id={}", argLine.chainId);
            return false;
        }
        argLine.readingPassage = false;
        argLine.extraBark = request->slot != 0;
        argLine.hideSubtitle = ConversationRegistry::enabled();
        argLine.commentSpeaker = request->selection.handle;
        argLine.commentCurrent = [this, request]() { return current(request); };
        argLine.commentActorsCurrent = [this, request]() {
            // Only the speech worker waits here; the player update answers and never blocks for speech.
            const auto ticket = ++request->validationRequested;
            const auto deadline = Clock::now() + VALIDATION_TIMEOUT;
            while (current(request) && Clock::now() < deadline) {
                if (request->validationPassed.load() == ticket) {
                    return true;
                }
                std::this_thread::sleep_for(std::chrono::milliseconds(5));
            }
            return false;
        };
        argLine.commentStarted = [request]() { request->started = true; };
        const auto report = std::move(argLine.onEnded);
        argLine.onEnded = [this, request, report](SpeechOutcome argOutcome) {
            // The line ended on its own or was refused: nothing is left for the server to cancel.
            if (request->settled.exchange(true)) {
                return;
            }
            retire(request, false);
            if (report) {
                report(argOutcome);
            }
        };
        spdlog::info("combat_bark_result_bound chain_id={} rid={}", request->chainId, request->selection.rid);
        return true;
    }

    // The raised generation also fails a choice still waiting for its recheck on the game thread, and a
    // request between send() and the slot, without touching game-thread state from here.
    void CombatBark::invalidate(const char* argReason) {
        ++inputGeneration;
        for (const auto& slot : pending) {
            if (const auto request = slot.load()) {
                spdlog::info("combat_bark_retired reason={} chain_id={}", argReason, request->chainId);
                retire(request, true);
            }
        }
    }

    // A stale slot does not keep the idle poll busy.
    bool CombatBark::ownsOutput() const {
        return std::ranges::any_of(pending, [this](const auto& slot) {
            const auto request = slot.load();
            return request && current(request);
        });
    }

    // Read on the API and speech workers; it only compares plain values, atomics and the handshake state
    // under its own lock. A lost or renewed combat_bark answer withdraws the request and stops its line.
    bool CombatBark::current(const std::shared_ptr<Request>& argRequest) const {
        return pending[argRequest->slot].load() == argRequest && inputGeneration.load() == argRequest->selection.input &&
            LoadEpoch::matches(argRequest->selection.session) && ServerSocket::get().connectionEpoch() == argRequest->connection &&
            ServerHandshake::get().combatBarkGeneration() == argRequest->selection.capability &&
            (argRequest->started.load() || Clock::now() < argRequest->expires);
    }

    // A late answer for a replaced request leaves the newer one in place. The slot is freed before the
    // speaker is told, so the active line's witness already reads false: stopObsoleteCompanionComment
    // stops only a line whose own witness failed, never a live companion comment or ordinary speech.
    void CombatBark::retire(const std::shared_ptr<Request>& argRequest, bool argNotifyServer) {
        auto expected = argRequest;
        if (!pending[argRequest->slot].compare_exchange_strong(expected, nullptr)) {
            return;
        }
        SpeakerManager::get(argRequest->slot ? AudioManager::EXTRA_VOICE : 0).stopObsoleteCompanionComment();
        const auto& session = argRequest->selection.session;
        if (argNotifyServer && LoadEpoch::matches(session)) {
            ApiClient::get().post(CANCEL_PATH, {{"type", "dialogue.cancel"}, {"combat_bark_only", true},
                {"playthrough_id", session.playthroughId}, {"session_id", session.sessionId},
                {"chain_id", argRequest->chainId}, {"gamets", argRequest->gamets}, {"gametm", argRequest->gametm}},
                nullptr, session.localEpoch);
        }
    }
}
