// Arrest player. Submit calls TESFaction::SendPlayerToJail(true, true), which calls
// PlayerCharacter::GoToPrison. That is the engine call. The Papyrus SendPlayerToJail delay functor is
// not used, because that functor only queues. Resist is Papyrus: SetPlayerEnemy(true) and
// Actor.StartCombat have no native wrapper here, so CHIM_Helpers.ResistOwnedArrest runs them only
// after beginResist accepts a one-shot token. The dialog is ConfirmationView::openArrest. A false
// open reports helper_unavailable and does not call either branch. stopAll() and holdForMicrophone()
// bump SpeakerManager's stop generation before they cut a line; that bump is the explicit speech
// stop. A skipped or failed playback that leaves the generation unchanged still reaches the dialog
// when the 12 seconds elapse. cancelReplies() and cancelRepliesForMicrophone() drop this offer before
// they stop speech. A load clears it before stopAll().

#include "features/dialogue/ArrestPlayer.h"
#include "skyrim/GameTask.h"

#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/CrimeGoldBinding.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GuardBounty.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <random>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        constexpr auto RESIST_PROOF_WINDOW = std::chrono::seconds(5);

        // What the player runtime and the faction jail marker say right now.
        struct JailView {
            bool readable = false;
            bool inFactionJail = false;
        };

        // Posts argReceipt when this load is still current. A replaced load is discarded instead.
        void finish(const std::optional<ActionReceipt>& argReceipt, ActionReceipts::Outcome argOutcome, const char* argReason) {
            if (!argReceipt) {
                return;
            }
            if (!LoadEpoch::matches(argReceipt->session)) {
                ActionReceipts::get().discard(*argReceipt);
                return;
            }
            ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
        }

        // The guard's current combat target is the player. A package or a dispatched call is not enough.
        bool fightingPlayer(const RE::Actor& argGuard, const RE::Actor& argPlayer) {
            if (!argGuard.IsInCombat() || argGuard.IsDead() || argGuard.IsDeleted()) {
                return false;
            }
            const auto target = argGuard.GetActorRuntimeData().currentCombatTarget.get();
            return target && target.get() == &argPlayer;
        }

        // Read the exact jail marker's cell. A queued request alone cannot change this witness.
        JailView readJail(const RE::PlayerCharacter& argPlayer, const RE::TESFaction& argFaction) {
            JailView view;
            const auto* cell = argPlayer.GetParentCell();
            const auto* marker = argFaction.crimeData.factionJailMarker;
            const auto* markerCell = marker && !marker->IsDeleted() ? marker->GetParentCell() : nullptr;
            view.readable = cell != nullptr && markerCell != nullptr;
            view.inFactionJail = view.readable && cell == markerCell;
            return view;
        }

        // The question the arrest dialog shows. The view owns Submit, Resist and Dismiss.
        std::string arrestMessage(RE::Actor& argGuard) {
            auto name = Text::from(argGuard.GetDisplayFullName());
            if (name.empty()) {
                name = "A guard";
            }
            return Text::limit(name + " is placing you under arrest. Submit?", ConfirmationView::MAX_MESSAGE_BYTES);
        }
    }

    ArrestPlayer& ArrestPlayer::get() {
        // One instance for the process. The offer is not saved.
        static ArrestPlayer instance;
        return instance;
    }

    bool ArrestPlayer::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        RE::FormID argFactionId, const std::string& argFactionPlugin, std::int32_t argTotal, std::uint32_t argPlayerHandle) {
        // Zero is a known total. A negative total is not a bounty this line may arrest on.
        if (argTotal < 0) {
            return false;
        }
        const auto captured = CrimeGoldBinding::capture(argActor, argSession, argChainId, argConnection, argFactionId, argFactionPlugin, argTotal,
            argPlayerHandle);
        if (!captured || captured->total != argTotal) {
            return false;
        }
        // Captured here, on the game thread that created the offer, before any later stop.
        const auto stopGeneration = SpeakerManager::get().currentStopGeneration();
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, captured->ownerRid, captured->actorId, captured->nativeHandle, captured->characterId,
            argConnection, captured->playerFormId, captured->playerHandle, captured->factionId, captured->factionPlugin, captured->total,
            stopGeneration, std::nullopt, std::nullopt};
        return true;
    }

    void ArrestPlayer::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        // A line that moved on also drops a dialog that has not yet changed the player.
        std::optional<ActionReceipt> dropped;
        std::uint64_t token = 0;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            if (waiting && (!same || waiting->chainId != argChainId || waiting->connection != argConnection)) {
                dropped = waiting->receipt;
                waiting.reset();
                ++waitTicket;
            }
            if (prompt && prompt->awaiting && (!same || prompt->pending.chainId != argChainId || prompt->pending.connection != argConnection)) {
                dropped = prompt->pending.receipt;
                token = prompt->uiToken;
                prompt.reset();
                ++waitTicket;
            }
        }
        wake.notify_all();
        if (token != 0) {
            closeDialog(token);
        }
        if (dropped) {
            spdlog::info("arrest_player_rejected reason=superseded");
            finish(dropped, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
    }

    void ArrestPlayer::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::optional<ActionReceipt> dropped;
        std::uint64_t token = 0;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->chainId == argChainId) {
                capturedOffer.reset();
                if (waiting && waiting->chainId == argChainId) {
                    dropped = waiting->receipt;
                    waiting.reset();
                    ++waitTicket;
                }
                if (prompt && prompt->awaiting && prompt->pending.chainId == argChainId) {
                    dropped = prompt->pending.receipt;
                    token = prompt->uiToken;
                    prompt.reset();
                    ++waitTicket;
                }
            }
        }
        wake.notify_all();
        if (token != 0) {
            closeDialog(token);
        }
        if (dropped) {
            spdlog::info("arrest_player_rejected reason=superseded");
            finish(dropped, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
    }

    void ArrestPlayer::noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
        std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted) {
        // The last bound reply is the newest NPC line this offer accepted for playback. A line that was
        // not queued leaves none, so a later action cannot arrest against an older reply.
        std::lock_guard lock(mutex);
        if (!capturedOffer || capturedOffer->acceptedMessageId || capturedOffer->chainId != argChainId ||
            capturedOffer->session.sessionId != argSessionId || capturedOffer->session.localEpoch != argOriginEpoch ||
            capturedOffer->actorId != argSpeakerId || argMessageId <= 0 || argRequestId.empty()) {
            return;
        }
        if (!argAccepted) {
            capturedOffer->reply.reset();
            return;
        }
        capturedOffer->reply = Reply{argMessageId, argRequestId, argSessionId, argOriginEpoch, argSpeakerId, false, false, false};
    }

    void ArrestPlayer::noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
        const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken) {
        // The first completion of the bound reply wins. A stop-generation change is an explicit speech
        // stop for this offer. Anything else, including a skip, keeps the donor timeout.
        std::optional<Pending> ready;
        std::optional<ActionReceipt> stopped;
        bool askNow = false;
        {
            std::lock_guard lock(mutex);
            if (!capturedOffer || !capturedOffer->reply || capturedOffer->reply->messageId != argMessageId || capturedOffer->chainId != argChainId ||
                capturedOffer->reply->requestId != argRequestId || capturedOffer->reply->sessionId != argSessionId ||
                capturedOffer->reply->originEpoch != argOriginEpoch || capturedOffer->reply->speakerId != argSpeakerId) {
                return;
            }
            if (capturedOffer->reply->played) {
                spdlog::info("arrest_player_speech_replay message_id={}", argMessageId);
                return;
            }
            capturedOffer->reply->played = true;
            capturedOffer->reply->spoken = argSpoken;
            capturedOffer->reply->speechStopped = SpeakerManager::get().currentStopGeneration() != capturedOffer->stopGeneration;
            if (!waiting || waiting->closingMessageId != argMessageId) {
                return;
            }
            if (capturedOffer->reply->speechStopped) {
                stopped = waiting->receipt;
                waiting.reset();
                ++waitTicket;
            } else if (argSpoken) {
                ready = takeWaitingLocked();
                askNow = true;
            }
        }
        wake.notify_all();
        if (stopped) {
            spdlog::info("arrest_player_rejected message_id={} reason=speech_stopped", argMessageId);
            finish(stopped, ActionReceipts::Outcome::CANCELLED, "cancelled");
        }
        if (askNow && ready) {
            schedule(std::move(*ready));
        }
    }

    void ArrestPlayer::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor, the chain, the faction and the closing reply the direct line captured.
        // The nested object has two fields and no others. The model does not choose a faction, an amount or a branch.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto arrest = result.find(RESULT_FIELD);
        const bool exactObject = arrest != result.end() && arrest->is_object() && arrest->size() == 2 && arrest->contains("faction_rid") &&
            arrest->contains("faction_plugin");
        const auto requestId = CrimeGoldBinding::text(argPayload, "origin_request_id");
        const auto chainId = CrimeGoldBinding::text(argPayload, "chain_id");
        const auto owner = CrimeGoldBinding::text(result, "owner_rid");
        const auto characterId = CrimeGoldBinding::integer(result, "character_id");
        const auto closingId = CrimeGoldBinding::integer(result, CLOSING_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto factionRid = exactObject ? CrimeGoldBinding::text(*arrest, "faction_rid") : std::string();
        const auto factionPlugin = exactObject ? CrimeGoldBinding::text(*arrest, "faction_plugin") : std::string();
        const auto factionId = ReferenceResolver::parseRid(factionRid);
        const auto connection = ServerHandshake::get().arrestPlayerGeneration();
        const bool bound = exactObject && !factionRid.empty() && !factionPlugin.empty() && !requestId.empty() && !chainId.empty() && actorId &&
            characterId && *characterId > 0 && factionId && closingId && *closingId > 0;
        if (!bound) {
            spdlog::info("arrest_player_rejected message_id={} reason=binding_mismatch", argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        bool speechStopped = false;
        bool wait = false;
        {
            std::lock_guard lock(mutex);
            const bool sameReply = capturedOffer && capturedOffer->reply && capturedOffer->reply->messageId == *closingId &&
                capturedOffer->reply->requestId == requestId && capturedOffer->reply->sessionId == argSession.sessionId &&
                capturedOffer->reply->originEpoch == argSession.localEpoch && capturedOffer->reply->speakerId == *actorId;
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (!sameReply || capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId || capturedOffer->factionId != *factionId ||
                !CrimeGoldBinding::samePlugin(capturedOffer->factionPlugin, factionPlugin)) {
                mismatch = true;
            } else if (capturedOffer->reply->speechStopped || SpeakerManager::get().currentStopGeneration() != capturedOffer->stopGeneration) {
                capturedOffer->acceptedMessageId = argMessageId;
                speechStopped = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                Pending pending{argMessageId, *closingId, argSession, chainId, requestId, owner, capturedOffer->actorId, capturedOffer->nativeHandle,
                    capturedOffer->characterId, capturedOffer->connection, capturedOffer->playerFormId, capturedOffer->playerHandle,
                    capturedOffer->factionId, capturedOffer->factionPlugin, capturedOffer->total, capturedOffer->stopGeneration,
                    Clock::now() + SPEECH_WAIT, std::move(argReceipt)};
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
            spdlog::info("arrest_player_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("arrest_player_rejected message_id={} reason=superseded", argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (mismatch) {
            spdlog::info("arrest_player_rejected message_id={} reason=binding_mismatch", argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        if (speechStopped) {
            spdlog::info("arrest_player_rejected message_id={} reason=speech_stopped", argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        if (wait) {
            spdlog::info("arrest_player_waiting message_id={} closing_message_id={}", argMessageId, *closingId);
            if (!ensureWaiter()) {
                std::optional<Pending> failed;
                {
                    std::lock_guard lock(mutex);
                    if (waiting && waiting->messageId == argMessageId) {
                        failed = takeWaitingLocked();
                    }
                }
                if (failed) {
                    finish(failed->receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
                }
            }
            return;
        }
        if (ready) {
            schedule(std::move(*ready));
        }
    }

    void ArrestPlayer::onPlayerUpdate() {
        // A dialog the view has dropped, or a load, stop or connection change, never reaches the engine.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        std::optional<ActionReceipt> dropped;
        std::uint64_t token = 0;
        const char* reason = nullptr;
        bool discard = false;
        {
            std::lock_guard lock(mutex);
            if (!prompt) {
                return;
            }
            token = prompt->uiToken;
            if (!LoadEpoch::matches(prompt->pending.session)) {
                dropped = prompt->pending.receipt;
                prompt.reset();
                discard = true;
            } else if (!prompt->claimed && SpeakerManager::get().currentStopGeneration() != prompt->pending.stopGeneration) {
                dropped = prompt->pending.receipt;
                prompt.reset();
                reason = "cancelled";
            } else if (!prompt->claimed && ServerHandshake::get().arrestPlayerGeneration() != prompt->pending.connection) {
                dropped = prompt->pending.receipt;
                prompt.reset();
                reason = "superseded";
            } else if (!prompt->awaiting && Clock::now() >= prompt->claimDeadline) {
                dropped = prompt->pending.receipt;
                reason = prompt->claimed ? "not_observed" : "helper_unavailable";
                prompt.reset();
            } else if (prompt->awaiting && !ConfirmationView::isAnswerable(token, ConfirmationView::Kind::ARREST)) {
                dropped = prompt->pending.receipt;
                prompt.reset();
                reason = "cancelled";
            } else {
                token = 0;
            }
        }
        if (token != 0 && reason) {
            closeDialog(token);
        }
        if (discard) {
            spdlog::info("arrest_player_unknown reason=load");
            if (dropped) {
                ActionReceipts::get().discard(*dropped);
            }
            return;
        }
        if (dropped && reason) {
            spdlog::info("arrest_player_rejected reason={}", reason);
            finish(dropped, (std::string_view(reason) == "helper_unavailable" || std::string_view(reason) == "not_observed") ? ActionReceipts::Outcome::UNKNOWN : ActionReceipts::Outcome::CANCELLED, reason);
        }
    }

    void ArrestPlayer::onAnswer(std::uint64_t argToken, std::uint64_t argEpoch, ConfirmationView::ArrestAnswer argAnswer) {
        // The view calls this on the game thread for the opening it still owns.
        get().answer(argToken, argEpoch, argAnswer);
    }

    void ArrestPlayer::clear() {
        // Local only. The player is not arrested from a load. A claim already in the engine call still checks the load.
        std::optional<ActionReceipt> dropped;
        std::uint64_t token = 0;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            if (waiting) {
                dropped = waiting->receipt;
                waiting.reset();
                ++waitTicket;
            }
            if (prompt) {
                dropped = prompt->pending.receipt;
                token = prompt->uiToken;
                prompt.reset();
                ++waitTicket;
            }
        }
        wake.notify_all();
        if (token != 0) {
            closeDialog(token);
        }
        if (dropped) {
            ActionReceipts::get().discard(*dropped);
        }
    }

    bool ArrestPlayer::ensureWaiter() {
        // The waiter joins before its mutex and pending state are destroyed.
        try {
            std::call_once(waiterStarted, [this] {
                waiter = std::jthread([this](std::stop_token argStop) { runWaiter(argStop); });
            });
            return true;
        } catch (const std::system_error& argError) {
            spdlog::error("arrest_player_waiter_failed code={}", argError.code().value());
            return false;
        }
    }

    std::optional<ArrestPlayer::Pending> ArrestPlayer::takeWaitingLocked() {
        // Caller holds mutex. The ticket moves so a waiter already asleep cannot ask this one later.
        if (!waiting) {
            return std::nullopt;
        }
        auto pending = std::move(*waiting);
        waiting.reset();
        ++waitTicket;
        return pending;
    }

    void ArrestPlayer::runWaiter(std::stop_token argStop) {
        // Sleeps until the armed deadline or until that action is taken. A stop-generation change at the
        // deadline cancels. An unchanged generation opens the dialog, which is the donor timeout.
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
                spdlog::info("arrest_player_rejected message_id={} reason=speech_stopped", pending.messageId);
                finish(pending.receipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            } else {
                spdlog::info("arrest_player_timeout message_id={}", pending.messageId);
                schedule(std::move(pending));
            }
            lock.lock();
        }
    }

    void ArrestPlayer::schedule(Pending argPending) {
        // The API worker and the waiter must not open a view or touch the player. The task rechecks the line.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("arrest_player_rejected message_id={} reason=helper_unavailable", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { present(pending); });
    }

    void ArrestPlayer::present(Pending argPending) {
        // Game thread. The dialog is the only next step. A failed open does not arrest and does not start combat.
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("arrest_player_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("arrest_player_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        const auto connection = ServerHandshake::get().arrestPlayerGeneration();
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = !prompt && capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argPending.messageId &&
                capturedOffer->chainId == argPending.chainId && capturedOffer->actorId == argPending.actorId &&
                capturedOffer->characterId == argPending.characterId && capturedOffer->connection == argPending.connection &&
                capturedOffer->session == argPending.session && capturedOffer->factionId == argPending.factionId &&
                capturedOffer->total == argPending.total && capturedOffer->playerHandle == argPending.playerHandle &&
                capturedOffer->stopGeneration == argPending.stopGeneration && activeChain == argPending.chainId && connection &&
                activeConnection && *activeConnection == *connection && *connection == argPending.connection;
        }
        if (!current) {
            spdlog::info("arrest_player_rejected message_id={} reason=superseded", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (SpeakerManager::get().currentStopGeneration() != argPending.stopGeneration) {
            spdlog::info("arrest_player_rejected message_id={} reason=speech_stopped", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle || !player || player->GetFormID() != argPending.playerFormId ||
            player->GetHandle().native_handle() != argPending.playerHandle) {
            spdlog::info("arrest_player_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        const auto characterId = CrimeGoldBinding::managedCharacter(*actor, argPending.session, argPending.nativeHandle);
        const auto reading = GuardBounty::read(actor, argPending.actorId);
        const auto plugin = reading && reading->factionId != 0 ? ReferenceResolver::owningPlugin(reading->factionId) : std::string();
        const bool stable = characterId && *characterId == argPending.characterId && reading && reading->factionId == argPending.factionId &&
            reading->total && *reading->total == argPending.total && argPending.total >= 0 &&
            CrimeGoldBinding::samePlugin(plugin, argPending.factionPlugin);
        if (!stable) {
            const char* reason = reading ? "actor_not_eligible" : "actors_unavailable";
            spdlog::info("arrest_player_rejected message_id={} reason={}", argPending.messageId, reason);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, reason);
            return;
        }
        auto* faction = actor->GetCrimeFaction();
        if (!faction || faction->IsDeleted() || faction->GetFormID() != argPending.factionId || !GuardBounty::pools(faction)) {
            spdlog::info("arrest_player_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            return;
        }
        const bool speechCurrent = SpeakerManager::get().currentStopGeneration() == argPending.stopGeneration;
        const bool linkCurrent = ServerHandshake::get().arrestPlayerGeneration() == argPending.connection && LoadEpoch::matches(argPending.session);
        if (!speechCurrent || !linkCurrent) {
            const char* reason = speechCurrent ? "superseded" : "cancelled";
            spdlog::info("arrest_player_rejected message_id={} reason={}", argPending.messageId, speechCurrent ? "superseded" : "speech_stopped");
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, reason);
            return;
        }
        const auto epoch = argPending.session.localEpoch;
        const auto messageId = argPending.messageId;
        const auto message = arrestMessage(*actor);
        std::uint64_t token = 0;
        std::optional<ActionReceipt> replaced;
        {
            std::lock_guard lock(mutex);
            const bool still = !prompt && capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argPending.messageId &&
                activeChain == argPending.chainId && activeConnection && *activeConnection == argPending.connection;
            if (still) {
                token = ++nextUiToken;
                Prompt opened;
                opened.pending = std::move(argPending);
                opened.uiToken = token;
                opened.awaiting = true;
                prompt = std::move(opened);
            } else {
                replaced = argPending.receipt;
            }
        }
        if (token == 0) {
            spdlog::info("arrest_player_rejected message_id={} reason=superseded", messageId);
            finish(replaced, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        const bool opened = ConfirmationView::openArrest(token, epoch, message, &ArrestPlayer::onAnswer);
        std::optional<ActionReceipt> failed;
        bool keep = false;
        {
            std::lock_guard lock(mutex);
            if (prompt && prompt->uiToken == token && prompt->awaiting) {
                if (opened) {
                    keep = true;
                } else {
                    failed = prompt->pending.receipt;
                    prompt.reset();
                }
            }
        }
        if (!opened) {
            spdlog::info("arrest_player_rejected token={} reason=helper_unavailable", token);
            closeDialog(token);
            finish(failed, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        if (!keep) {
            closeDialog(token);
            return;
        }
        spdlog::info("arrest_player_dialog token={} message_id={}", token, messageId);
    }

    void ArrestPlayer::answer(std::uint64_t argToken, std::uint64_t argEpoch, ConfirmationView::ArrestAnswer argAnswer) {
        // One answer. A later click of the same opening, or an opening that already closed, changes nothing.
        if (!ActorCondition::onMainThread()) {
            spdlog::info("arrest_player_rejected token={} reason=actors_unavailable", argToken);
            return;
        }
        std::optional<Pending> pending;
        bool dismiss = false;
        bool resist = false;
        bool loaded = false;
        {
            std::lock_guard lock(mutex);
            if (!prompt || prompt->uiToken != argToken || !prompt->awaiting || prompt->claimed || prompt->pending.session.localEpoch != argEpoch) {
                spdlog::info("arrest_player_rejected token={} reason=stale", argToken);
                return;
            }
            if (!LoadEpoch::matches(prompt->pending.session)) {
                pending = std::move(prompt->pending);
                prompt.reset();
                loaded = true;
            } else {
                prompt->awaiting = false;
                prompt->claimDeadline = Clock::now() + RESIST_PROOF_WINDOW;
                if (argAnswer == ConfirmationView::ArrestAnswer::SUBMIT || argAnswer == ConfirmationView::ArrestAnswer::RESIST) {
                    pending = prompt->pending;
                    resist = argAnswer == ConfirmationView::ArrestAnswer::RESIST;
                } else {
                    pending = std::move(prompt->pending);
                    prompt.reset();
                    dismiss = true;
                }
            }
        }
        if (loaded) {
            spdlog::info("arrest_player_unknown token={} reason=load", argToken);
            if (pending && pending->receipt) {
                ActionReceipts::get().discard(*pending->receipt);
            }
            return;
        }
        if (dismiss) {
            spdlog::info("arrest_player_rejected token={} reason=dismissed", argToken);
            finish(pending->receipt, ActionReceipts::Outcome::CANCELLED, "dismissed");
            return;
        }
        if (!pending) {
            return;
        }
        if (SpeakerManager::get().currentStopGeneration() != pending->stopGeneration) {
            std::lock_guard lock(mutex);
            if (prompt && prompt->uiToken == argToken) {
                prompt.reset();
            }
            spdlog::info("arrest_player_rejected message_id={} reason=speech_stopped", pending->messageId);
            finish(pending->receipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(pending->actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* faction = actor ? actor->GetCrimeFaction() : nullptr;
        const auto characterId = actor ? CrimeGoldBinding::managedCharacter(*actor, pending->session, pending->nativeHandle) : std::nullopt;
        const auto reading = actor ? GuardBounty::read(actor, pending->actorId) : std::nullopt;
        const auto plugin = reading && reading->factionId != 0 ? ReferenceResolver::owningPlugin(reading->factionId) : std::string();
        const bool live = actor && player && faction && !faction->IsDeleted() && actor->GetHandle().native_handle() == pending->nativeHandle &&
            player->GetFormID() == pending->playerFormId && player->GetHandle().native_handle() == pending->playerHandle &&
            faction->GetFormID() == pending->factionId && characterId && *characterId == pending->characterId && reading &&
            reading->factionId == pending->factionId && reading->total && *reading->total == pending->total &&
            CrimeGoldBinding::samePlugin(plugin, pending->factionPlugin) && GuardBounty::pools(faction) &&
            ServerHandshake::get().arrestPlayerGeneration() == pending->connection && LoadEpoch::matches(pending->session);
        if (!live) {
            std::lock_guard lock(mutex);
            if (prompt && prompt->uiToken == argToken) {
                prompt.reset();
            }
            const char* reason = reading ? "actor_not_eligible" : "actors_unavailable";
            spdlog::info("arrest_player_rejected message_id={} reason={}", pending->messageId, reason);
            finish(pending->receipt, ActionReceipts::Outcome::REFUSED, reason);
            return;
        }
        if (resist) {
            const auto claim = Uuid::random();
            // The proof compares with the state before the helper. beginResist reads it again on the game thread.
            const bool hostileBefore = faction->IsPlayerEnemy();
            const bool fightingBefore = fightingPlayer(*actor, *player);
            bool armed = false;
            {
                std::lock_guard lock(mutex);
                if (prompt && prompt->uiToken == argToken && !prompt->claimed && !prompt->awaiting) {
                    prompt->claimToken = claim;
                    prompt->hostileBefore = hostileBefore;
                    prompt->fightingBefore = fightingBefore;
                    armed = true;
                }
            }
            if (!armed || !Papyrus::resistOwnedArrest(actor, player, faction, claim)) {
                std::optional<ActionReceipt> failed;
                {
                    std::lock_guard lock(mutex);
                    if (prompt && prompt->uiToken == argToken && !prompt->claimed) {
                        failed = prompt->pending.receipt;
                        prompt.reset();
                    }
                }
                if (failed) {
                    spdlog::info("arrest_player_rejected message_id={} reason=helper_unavailable", pending->messageId);
                    finish(failed, ActionReceipts::Outcome::FAILED, "helper_unavailable");
                }
            }
            return;
        }
        bool claimed = false;
        {
            std::lock_guard lock(mutex);
            if (prompt && prompt->uiToken == argToken && !prompt->claimed && !prompt->awaiting &&
                SpeakerManager::get().currentStopGeneration() == pending->stopGeneration &&
                ServerHandshake::get().arrestPlayerGeneration() == pending->connection && LoadEpoch::matches(pending->session)) {
                prompt->claimed = true;
                claimed = true;
            }
        }
        if (!claimed) {
            spdlog::info("arrest_player_rejected token={} reason=stale", argToken);
            return;
        }
        submit(*pending);
    }

    void ArrestPlayer::submit(Pending argPending) {
        // The claim above is the last accept. This reads the jail once more and then calls GoToPrison once.
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* faction = actor ? actor->GetCrimeFaction() : nullptr;
        if (!actor || !player || !faction || faction->IsDeleted() || faction->GetFormID() != argPending.factionId ||
            actor->GetHandle().native_handle() != argPending.nativeHandle || player->GetHandle().native_handle() != argPending.playerHandle ||
            SpeakerManager::get().currentStopGeneration() != argPending.stopGeneration ||
            ServerHandshake::get().arrestPlayerGeneration() != argPending.connection || !LoadEpoch::matches(argPending.session)) {
            std::lock_guard lock(mutex);
            std::optional<ActionReceipt> dropped;
            if (prompt && prompt->pending.messageId == argPending.messageId && prompt->claimed) {
                dropped = prompt->pending.receipt;
                prompt.reset();
            }
            spdlog::info("arrest_player_rejected message_id={} reason=stale", argPending.messageId);
            finish(dropped, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        const auto before = readJail(*player, *faction);
        const auto guardName = Text::limit(Text::from(actor->GetDisplayFullName()), 48);
        spdlog::info("arrest_player_submit message_id={} npc={:08X} faction={:08X}", argPending.messageId, argPending.actorId, argPending.factionId);
        faction->SendPlayerToJail(true, true);
        if (!LoadEpoch::matches(argPending.session)) {
            std::lock_guard lock(mutex);
            std::optional<ActionReceipt> dropped;
            if (prompt && prompt->pending.messageId == argPending.messageId) {
                dropped = prompt->pending.receipt;
                prompt.reset();
            }
            spdlog::info("arrest_player_unknown message_id={} reason=load", argPending.messageId);
            if (dropped) {
                ActionReceipts::get().discard(*dropped);
            }
            return;
        }
        auto* playerAfter = RE::PlayerCharacter::GetSingleton();
        auto* factionAfter = RE::TESForm::LookupByID<RE::TESFaction>(argPending.factionId);
        std::optional<ActionReceipt> receipt;
        {
            std::lock_guard lock(mutex);
            if (prompt && prompt->pending.messageId == argPending.messageId) {
                receipt = prompt->pending.receipt;
                prompt.reset();
            }
        }
        if (!playerAfter || playerAfter->GetFormID() != argPending.playerFormId || !factionAfter || factionAfter->IsDeleted()) {
            spdlog::info("arrest_player_unknown message_id={} reason=unobservable", argPending.messageId);
            finish(receipt, ActionReceipts::Outcome::UNKNOWN, "unobservable");
            return;
        }
        const auto after = readJail(*playerAfter, *factionAfter);
        if (!after.readable) {
            spdlog::info("arrest_player_unknown message_id={} reason=unobservable", argPending.messageId);
            finish(receipt, ActionReceipts::Outcome::UNKNOWN, "unobservable");
            return;
        }
        if (after.inFactionJail && !before.inFactionJail) {
            spdlog::info("arrest_player_applied message_id={} npc={:08X} reason=jailed", argPending.messageId, argPending.actorId);
            finish(receipt, ActionReceipts::Outcome::APPLIED, "jailed");
            // The offer and prompt are one-shot. Roll only after witnessing this submit move the player.
            // Use a local notice so the guard can be identified after the player leaves the guard's cell.
            try {
                static std::mt19937 generator{std::random_device{}()};
                std::uniform_int_distribution<int> roll(1, 20);
                if (roll(generator) == 1) {
                    std::string line = guardName.empty() ? std::string{} : guardName + ": ";
                    line += "I thought for sure you would resist, after the stories I've heard";
                    RE::SendHUDMessage::ShowHUDMessage(line.c_str(), nullptr, false);
                }
            } catch (const std::exception& argError) {
                spdlog::warn("arrest_player_submit_line message_id={} error={}", argPending.messageId, argError.what());
            }
            return;
        }
        spdlog::info("arrest_player_unknown message_id={} reason=not_observed", argPending.messageId);
        finish(receipt, ActionReceipts::Outcome::UNKNOWN, "not_observed");
    }

    bool ArrestPlayer::beginResist(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction, const std::string& argToken) {
        // One accept, immediately before SetPlayerEnemy. A false result must not change hostility or start combat.
        // Papyrus registration does not keep this native on the game thread (see EquipGear::begin), so a call from
        // another thread is checked without reading live engine state.
        if (argToken.empty()) {
            return false;
        }
        if (!ActorCondition::onMainThread()) {
            return beginResistOffGameThread(argGuard, argPlayer, argFaction, argToken);
        }
        std::optional<ActionReceipt> refused;
        const char* reason = nullptr;
        bool accepted = false;
        {
            std::lock_guard lock(mutex);
            if (!prompt || prompt->claimed || prompt->awaiting || prompt->claimToken != argToken) {
                return false;
            }
            const auto& pending = prompt->pending;
            const bool actors = argGuard && argPlayer && argFaction && !argFaction->IsDeleted() &&
                argGuard->GetHandle().native_handle() == pending.nativeHandle && argGuard->GetFormID() == pending.actorId &&
                argPlayer->GetFormID() == pending.playerFormId && argPlayer->GetHandle().native_handle() == pending.playerHandle &&
                argFaction->GetFormID() == pending.factionId;
            const auto characterId = actors ? CrimeGoldBinding::managedCharacter(*argGuard, pending.session, pending.nativeHandle) : std::nullopt;
            const auto reading = actors ? GuardBounty::read(argGuard, pending.actorId) : std::nullopt;
            const auto plugin = reading && reading->factionId != 0 ? ReferenceResolver::owningPlugin(reading->factionId) : std::string();
            const auto* liveFaction = actors ? argGuard->GetCrimeFaction() : nullptr;
            const bool live = activeChain == pending.chainId && activeConnection == pending.connection &&
                capturedOffer && capturedOffer->chainId == pending.chainId && Clock::now() < prompt->claimDeadline &&
                actors && liveFaction && liveFaction->GetFormID() == pending.factionId && characterId &&
                *characterId == pending.characterId && reading && reading->factionId == pending.factionId && reading->total &&
                *reading->total == pending.total && CrimeGoldBinding::samePlugin(plugin, pending.factionPlugin) &&
                GuardBounty::pools(liveFaction) && ServerHandshake::get().arrestPlayerGeneration() == pending.connection &&
                SpeakerManager::get().currentStopGeneration() == pending.stopGeneration && LoadEpoch::matches(pending.session);
            if (!live) {
                refused = pending.receipt;
                reason = reading ? "actor_not_eligible" : "actors_unavailable";
                prompt.reset();
            } else {
                // Keep the accepted helper's bounded proof window separate from its wait to begin.
                prompt->claimed = true;
                prompt->claimDeadline = Clock::now() + RESIST_PROOF_WINDOW;
                prompt->hostileBefore = argFaction->IsPlayerEnemy();
                prompt->fightingBefore = fightingPlayer(*argGuard, *argPlayer);
                accepted = true;
            }
        }
        if (!accepted) {
            spdlog::info("arrest_player_rejected reason={}", reason ? reason : "stale");
            if (reason) {
                finish(refused, ActionReceipts::Outcome::REFUSED, reason);
            }
            return false;
        }
        return true;
    }

    bool ArrestPlayer::beginResistOffGameThread(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction,
        const std::string& argToken) {
        // answer() read the guard, player, faction, bounty and hostility baseline on the game thread just before it
        // queued the helper. Only CHIM's own state and the FormIDs are compared here. A refused token is settled
        // and its dialog closed. A load drops the receipt instead of reporting it.
        std::optional<ActionReceipt> receipt;
        std::uint64_t uiToken = 0;
        std::int64_t messageId = 0;
        const char* reason = "actors_unavailable";
        ActionReceipts::Outcome outcome = ActionReceipts::Outcome::REFUSED;
        bool discard = false;
        {
            std::lock_guard lock(mutex);
            if (!prompt || prompt->claimed || prompt->awaiting || prompt->claimToken != argToken) {
                return false;
            }
            const auto& pending = prompt->pending;
            messageId = pending.messageId;
            if (!LoadEpoch::matches(pending.session)) {
                discard = true;
            } else if (SpeakerManager::get().currentStopGeneration() != pending.stopGeneration) {
                reason = "cancelled";
                outcome = ActionReceipts::Outcome::CANCELLED;
            } else if (ServerHandshake::get().arrestPlayerGeneration() != pending.connection || activeChain != pending.chainId ||
                activeConnection != pending.connection || !capturedOffer || capturedOffer->chainId != pending.chainId) {
                reason = "superseded";
                outcome = ActionReceipts::Outcome::CANCELLED;
            } else if (argGuard && argPlayer && argFaction && argGuard->GetFormID() == pending.actorId &&
                argPlayer->GetFormID() == pending.playerFormId && argFaction->GetFormID() == pending.factionId &&
                Clock::now() < prompt->claimDeadline) {
                // Keep the accepted helper's bounded proof window separate from its wait to begin.
                prompt->claimed = true;
                prompt->claimDeadline = Clock::now() + RESIST_PROOF_WINDOW;
                spdlog::info("arrest_player_begin_off_game_thread message_id={} checked_by=request", messageId);
                return true;
            }
            uiToken = prompt->uiToken;
            receipt = prompt->pending.receipt;
            prompt.reset();
        }
        closeDialog(uiToken);
        if (discard) {
            spdlog::info("arrest_player_unknown message_id={} reason=load", messageId);
            if (receipt) {
                ActionReceipts::get().discard(*receipt);
            }
            return false;
        }
        spdlog::info("arrest_player_rejected message_id={} reason={}", messageId, reason);
        finish(receipt, outcome, reason);
        return false;
    }

    void ArrestPlayer::noteResist(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction, const std::string& argToken) {
        // Hostility and this guard's combat target after the two calls. A dispatch that did not land is unknown.
        // Those reads stay on a qualified thread, and only after the guard, player and faction match this prompt.
        // An unqualified call returns before them. A stale load is dropped before them and does not read the actors.
        if (!ActorCondition::onMainThread()) {
            spdlog::warn("arrest_player_note_refused reason=not_game_thread");
            return;
        }
        std::optional<ActionReceipt> receipt;
        bool hostileBefore = false;
        bool fightingBefore = false;
        std::int64_t messageId = 0;
        RE::FormID actorId = 0;
        std::uint32_t nativeHandle = 0;
        RE::FormID playerFormId = 0;
        std::uint32_t playerHandle = 0;
        RE::FormID factionId = 0;
        {
            std::lock_guard lock(mutex);
            if (!prompt || !prompt->claimed || prompt->claimToken != argToken) {
                return;
            }
            receipt = prompt->pending.receipt;
            hostileBefore = prompt->hostileBefore;
            fightingBefore = prompt->fightingBefore;
            messageId = prompt->pending.messageId;
            actorId = prompt->pending.actorId;
            nativeHandle = prompt->pending.nativeHandle;
            playerFormId = prompt->pending.playerFormId;
            playerHandle = prompt->pending.playerHandle;
            factionId = prompt->pending.factionId;
            if (!LoadEpoch::matches(prompt->pending.session)) {
                prompt.reset();
                spdlog::info("arrest_player_unknown message_id={} reason=load", messageId);
                if (receipt) {
                    ActionReceipts::get().discard(*receipt);
                }
                return;
            }
            prompt.reset();
        }
        const bool bound = argGuard && argPlayer && argFaction && argGuard->GetFormID() == actorId &&
            argGuard->GetHandle().native_handle() == nativeHandle && argPlayer->GetFormID() == playerFormId &&
            argPlayer->GetHandle().native_handle() == playerHandle && argFaction->GetFormID() == factionId && !argFaction->IsDeleted();
        if (!bound) {
            spdlog::info("arrest_player_unknown message_id={} reason=unobservable", messageId);
            finish(receipt, ActionReceipts::Outcome::UNKNOWN, "unobservable");
            return;
        }
        const bool hostile = argFaction->IsPlayerEnemy();
        const bool fighting = fightingPlayer(*argGuard, *argPlayer);
        const bool changed = (hostile && !hostileBefore) || (fighting && !fightingBefore);
        if (hostile && fighting && changed) {
            spdlog::info("arrest_player_applied message_id={} npc={:08X} reason=resisted", messageId, actorId);
            finish(receipt, ActionReceipts::Outcome::APPLIED, "resisted");
            return;
        }
        spdlog::info("arrest_player_unknown message_id={} reason=not_observed", messageId);
        finish(receipt, ActionReceipts::Outcome::UNKNOWN, "not_observed");
    }

    void ArrestPlayer::closeDialog(std::uint64_t argToken) {
        // close() is a game-thread view call. A worker only queues it.
        if (argToken == 0) {
            return;
        }
        if (ActorCondition::onMainThread()) {
            ConfirmationView::close(argToken, ConfirmationView::Kind::ARREST);
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("arrest_player_dialog_left token={} reason=helper_unavailable", argToken);
            return;
        }
        GameTask::add(tasks, [argToken]() { ConfirmationView::close(argToken, ConfirmationView::Kind::ARREST); });
    }
}
