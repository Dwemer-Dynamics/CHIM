// Pay bounty. The engine call is TESFaction::PlayerPayCrimeGold(true, false): remove stolen items,
// do not send the player to jail. The donor at CHIM 3764eea9 reaches that call through Papyrus after
// a 12 second speech wait. This attempt uses the faction captured from the guard. stopAll() and
// holdForMicrophone() bump SpeakerManager's stop generation before they cut a line; that bump is the
// explicit speech stop. A skipped or failed playback that leaves the generation unchanged still pays
// when the 12 seconds elapse. The generation is captured on the game thread in offer(), then read
// again when the reply's playback result arrives, when the wait decides to fire, and immediately
// before PlayerPayCrimeGold. cancelReplies() and cancelRepliesForMicrophone() drop this offer before
// they stop speech. A load clears it before stopAll().

#include "features/dialogue/PayBounty.h"
#include "skyrim/GameTask.h"

#include "features/connection/ServerHandshake.h"
#include "features/dialogue/CrimeGoldBinding.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GuardBounty.h"

#include <spdlog/spdlog.h>

#include <limits>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        // Gold001. Any other form under that id is not the player's purse.
        constexpr RE::FormID GOLD_FORM_ID = 0xF;

        // The misc item the donor counts, or nothing when that form is missing or is not gold.
        RE::TESBoundObject* goldForm() {
            auto* gold = RE::TESForm::LookupByID<RE::TESBoundObject>(GOLD_FORM_ID);
            return gold && gold->Is(RE::FormType::Misc) && gold->IsGold() ? gold : nullptr;
        }

        // A JSON integer in 1..2147483647. A string, a fraction, zero and a partial numeric token are not.
        std::optional<std::int32_t> strictPositiveAmount(const nlohmann::json& argValue) {
            if (!argValue.is_number_integer()) {
                return std::nullopt;
            }
            std::int64_t wide = 0;
            try {
                wide = argValue.get<std::int64_t>();
            } catch (const nlohmann::json::exception&) {
                return std::nullopt;
            }
            constexpr auto MAX_GOLD = static_cast<std::int64_t>(std::numeric_limits<std::int32_t>::max());
            if (wide <= 0 || wide > MAX_GOLD) {
                return std::nullopt;
            }
            return static_cast<std::int32_t>(wide);
        }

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

        // True when the player's current Gold001 count can pay argAmount without leaving the int32 range.
        bool goldCovers(std::int32_t argCount, std::int32_t argAmount) {
            const auto wideCount = static_cast<std::int64_t>(argCount);
            const auto wideAmount = static_cast<std::int64_t>(argAmount);
            constexpr auto MAX_GOLD = static_cast<std::int64_t>(std::numeric_limits<std::int32_t>::max());
            return argAmount > 0 && wideCount >= 0 && wideCount <= MAX_GOLD && wideCount >= wideAmount &&
                (wideCount - wideAmount) <= MAX_GOLD;
        }
    }

    PayBounty& PayBounty::get() {
        // One instance for the process. The offer is not saved.
        static PayBounty instance;
        return instance;
    }

    bool PayBounty::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        RE::FormID argFactionId, const std::string& argFactionPlugin, std::int32_t argTotal, std::uint32_t argPlayerHandle) {
        // The flag is recorded only for a positive bounty this line can pay from Gold001.
        if (argTotal <= 0) {
            return false;
        }
        const auto captured = CrimeGoldBinding::capture(argActor, argSession, argChainId, argConnection, argFactionId, argFactionPlugin, argTotal,
            argPlayerHandle);
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* gold = goldForm();
        if (!captured || captured->total != argTotal || !player || !gold) {
            return false;
        }
        const auto count = player->GetItemCount(gold);
        if (!goldCovers(count, argTotal)) {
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

    void PayBounty::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        // A line that moved on also drops a payment that has not yet been handed to the game thread.
        std::optional<ActionReceipt> dropped;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            // A new offer can already have replaced the old one while its payment is still waiting.
            if (waiting && (!same || waiting->chainId != argChainId || waiting->connection != argConnection)) {
                dropped = waiting->receipt;
                waiting.reset();
                ++waitTicket;
            }
        }
        wake.notify_all();
        if (dropped) {
            spdlog::info("pay_bounty_rejected reason=superseded");
            finish(dropped, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
    }

    void PayBounty::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::optional<ActionReceipt> dropped;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->chainId == argChainId) {
                capturedOffer.reset();
                if (waiting && waiting->chainId == argChainId) {
                    dropped = waiting->receipt;
                    waiting.reset();
                    ++waitTicket;
                }
            }
        }
        wake.notify_all();
        if (dropped) {
            spdlog::info("pay_bounty_rejected reason=superseded");
            finish(dropped, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
    }

    void PayBounty::noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
        std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted) {
        // The last bound reply is the newest NPC line this offer accepted for playback. A line that was
        // not queued leaves none, so a later action cannot pay against an older reply.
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

    void PayBounty::noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
        const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken) {
        // The first completion of the bound reply wins. A stop-generation change is an explicit speech
        // stop for this offer. Anything else, including a skip, keeps the donor timeout.
        std::optional<Pending> ready;
        std::optional<ActionReceipt> stopped;
        bool payNow = false;
        {
            std::lock_guard lock(mutex);
            if (!capturedOffer || !capturedOffer->reply || capturedOffer->reply->messageId != argMessageId || capturedOffer->chainId != argChainId ||
                capturedOffer->reply->requestId != argRequestId || capturedOffer->reply->sessionId != argSessionId ||
                capturedOffer->reply->originEpoch != argOriginEpoch || capturedOffer->reply->speakerId != argSpeakerId) {
                return;
            }
            if (capturedOffer->reply->played) {
                spdlog::info("pay_bounty_speech_replay message_id={}", argMessageId);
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
                payNow = true;
            }
        }
        wake.notify_all();
        if (stopped) {
            spdlog::info("pay_bounty_rejected message_id={} reason=speech_stopped", argMessageId);
            finish(stopped, ActionReceipts::Outcome::CANCELLED, "cancelled");
        }
        if (payNow && ready) {
            schedule(std::move(*ready));
        }
    }

    void PayBounty::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor, the chain, the faction and the closing reply the direct line captured.
        // The nested object has three fields and no others. The amount has to be the captured total.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto bounty = result.find(RESULT_FIELD);
        const bool bountyObject = bounty != result.end() && bounty->is_object() && bounty->size() == 3 && bounty->contains("faction_rid") &&
            bounty->contains("faction_plugin") && bounty->contains("amount");
        const auto amount = bountyObject ? strictPositiveAmount(bounty->at("amount")) : std::nullopt;
        const bool exactObject = bountyObject && amount.has_value();
        const auto requestId = CrimeGoldBinding::text(argPayload, "origin_request_id");
        const auto chainId = CrimeGoldBinding::text(argPayload, "chain_id");
        const auto owner = CrimeGoldBinding::text(result, "owner_rid");
        const auto characterId = CrimeGoldBinding::integer(result, "character_id");
        const auto closingId = CrimeGoldBinding::integer(result, CLOSING_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto factionRid = exactObject ? CrimeGoldBinding::text(*bounty, "faction_rid") : std::string();
        const auto factionPlugin = exactObject ? CrimeGoldBinding::text(*bounty, "faction_plugin") : std::string();
        const auto factionId = ReferenceResolver::parseRid(factionRid);
        const auto connection = ServerHandshake::get().payBountyGeneration();
        const bool bound = exactObject && !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && factionId &&
            closingId && *closingId > 0;
        if (!bound) {
            spdlog::info("pay_bounty_rejected message_id={} reason=binding_mismatch", argMessageId);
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
                capturedOffer->characterId != *characterId || capturedOffer->factionId != *factionId || capturedOffer->total != *amount ||
                !CrimeGoldBinding::samePlugin(capturedOffer->factionPlugin, factionPlugin)) {
                mismatch = true;
            } else if (capturedOffer->reply->speechStopped ||
                SpeakerManager::get().currentStopGeneration() != capturedOffer->stopGeneration) {
                capturedOffer->acceptedMessageId = argMessageId;
                speechStopped = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                Pending pending{argMessageId, *closingId, argSession, chainId, requestId, owner, capturedOffer->actorId,
                    capturedOffer->nativeHandle, capturedOffer->characterId, capturedOffer->connection, capturedOffer->playerFormId,
                    capturedOffer->playerHandle, capturedOffer->factionId, capturedOffer->factionPlugin, capturedOffer->total, *amount,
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
            spdlog::info("pay_bounty_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("pay_bounty_rejected message_id={} reason=superseded", argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (mismatch) {
            spdlog::info("pay_bounty_rejected message_id={} reason=binding_mismatch", argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        if (speechStopped) {
            spdlog::info("pay_bounty_rejected message_id={} reason=speech_stopped", argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        if (wait) {
            spdlog::info("pay_bounty_waiting message_id={} closing_message_id={}", argMessageId, *closingId);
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

    void PayBounty::clear() {
        // Local only. Crime gold is not paid from a load. A payment already on the game thread checks the load.
        std::optional<ActionReceipt> dropped;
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
        }
        wake.notify_all();
        finish(dropped, ActionReceipts::Outcome::CANCELLED, "superseded");
    }

    bool PayBounty::ensureWaiter() {
        // The waiter joins before its mutex and pending state are destroyed.
        try {
            std::call_once(waiterStarted, [this] {
                waiter = std::jthread([this](std::stop_token argStop) { runWaiter(argStop); });
            });
            return true;
        } catch (const std::system_error& argError) {
            spdlog::error("pay_bounty_waiter_failed code={}", argError.code().value());
            return false;
        }
    }

    std::optional<PayBounty::Pending> PayBounty::takeWaitingLocked() {
        // Caller holds mutex. The ticket moves so a waiter already asleep cannot pay this one later.
        if (!waiting) {
            return std::nullopt;
        }
        auto pending = std::move(*waiting);
        waiting.reset();
        ++waitTicket;
        return pending;
    }

    void PayBounty::runWaiter(std::stop_token argStop) {
        // Sleeps until the armed deadline or until that payment is taken. A stop-generation change at the
        // deadline cancels. An unchanged generation pays, which is the donor timeout for a line that never played.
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
                spdlog::info("pay_bounty_rejected message_id={} reason=speech_stopped", pending.messageId);
                finish(pending.receipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            } else {
                spdlog::info("pay_bounty_timeout message_id={}", pending.messageId);
                schedule(std::move(pending));
            }
            lock.lock();
        }
    }

    void PayBounty::schedule(Pending argPending) {
        // The API worker and the waiter must not touch crime gold. The task rechecks the captured line.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("pay_bounty_rejected message_id={} reason=helper_unavailable", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void PayBounty::request(const Pending& argPending) {
        // Game thread. One attempt: the captured guard, player, faction, debt and gold are read again.
        // PlayerPayCrimeGold is called only when the speech generation is still the one offer() captured.
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("pay_bounty_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("pay_bounty_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        const auto connection = ServerHandshake::get().payBountyGeneration();
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argPending.messageId &&
                capturedOffer->chainId == argPending.chainId && capturedOffer->actorId == argPending.actorId &&
                capturedOffer->characterId == argPending.characterId && capturedOffer->connection == argPending.connection &&
                capturedOffer->session == argPending.session && capturedOffer->factionId == argPending.factionId &&
                capturedOffer->total == argPending.total && capturedOffer->playerHandle == argPending.playerHandle &&
                capturedOffer->stopGeneration == argPending.stopGeneration && activeChain == argPending.chainId && connection &&
                activeConnection && *activeConnection == *connection && *connection == argPending.connection;
        }
        if (!current) {
            spdlog::info("pay_bounty_rejected message_id={} reason=superseded", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (SpeakerManager::get().currentStopGeneration() != argPending.stopGeneration) {
            spdlog::info("pay_bounty_rejected message_id={} reason=speech_stopped", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* gold = goldForm();
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle || !player || player->GetFormID() != argPending.playerFormId ||
            player->GetHandle().native_handle() != argPending.playerHandle || !gold) {
            spdlog::info("pay_bounty_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        const auto characterId = CrimeGoldBinding::managedCharacter(*actor, argPending.session, argPending.nativeHandle);
        const auto reading = GuardBounty::read(actor, argPending.actorId);
        const auto plugin = reading && reading->factionId != 0 ? ReferenceResolver::owningPlugin(reading->factionId) : std::string();
        const bool stable = characterId && *characterId == argPending.characterId && reading && reading->factionId == argPending.factionId &&
            reading->total && *reading->total == argPending.total && argPending.total > 0 && argPending.amount == argPending.total &&
            CrimeGoldBinding::samePlugin(plugin, argPending.factionPlugin);
        if (!stable) {
            const char* reason = reading ? "actor_not_eligible" : "actors_unavailable";
            spdlog::info("pay_bounty_rejected message_id={} reason={}", argPending.messageId, reason);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, reason);
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("pay_bounty_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        auto* faction = actor->GetCrimeFaction();
        if (!faction || faction->IsDeleted() || faction->GetFormID() != argPending.factionId) {
            spdlog::info("pay_bounty_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            return;
        }
        const auto beforePools = GuardBounty::pools(faction);
        const auto beforeGold = player->GetItemCount(gold);
        if (!beforePools || beforePools->total != argPending.amount || beforePools->violent < 0 || beforePools->nonViolent < 0) {
            spdlog::info("pay_bounty_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            return;
        }
        if (!goldCovers(beforeGold, argPending.amount)) {
            spdlog::info("pay_bounty_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("pay_bounty_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        const bool speechCurrent = SpeakerManager::get().currentStopGeneration() == argPending.stopGeneration;
        const bool linkCurrent = ServerHandshake::get().payBountyGeneration() == argPending.connection;
        if (!speechCurrent || !linkCurrent) {
            // The speech generation is read again here, after the gold check and before the engine call.
            const char* reason = speechCurrent ? "superseded" : "speech_stopped";
            spdlog::info("pay_bounty_rejected message_id={} reason={}", argPending.messageId, reason);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, speechCurrent ? "superseded" : "cancelled");
            return;
        }
        // This faction only. Stolen items are requested here and are not read back.
        spdlog::info("pay_bounty_attempt message_id={} npc={:08X} faction={:08X} amount={}", argPending.messageId, argPending.actorId,
            argPending.factionId, argPending.amount);
        faction->PlayerPayCrimeGold(true, false);

        const auto afterReading = GuardBounty::read(actor, argPending.actorId);
        auto* confirmed = actor->GetCrimeFaction();
        const bool sameFaction = confirmed && !confirmed->IsDeleted() && confirmed->GetFormID() == argPending.factionId &&
            player->GetFormID() == argPending.playerFormId && player->GetHandle().native_handle() == argPending.playerHandle;
        const auto confirmedPlugin = sameFaction ? ReferenceResolver::owningPlugin(confirmed->GetFormID()) : std::string();
        const auto afterPools = sameFaction ? GuardBounty::pools(confirmed) : std::nullopt;
        const auto afterGold = sameFaction ? player->GetItemCount(gold) : std::int32_t{-1};
        const bool identity = sameFaction && afterReading && afterReading->factionId == argPending.factionId &&
            CrimeGoldBinding::samePlugin(confirmedPlugin, argPending.factionPlugin);
        if (!identity || !afterPools || afterGold < 0) {
            spdlog::info("pay_bounty_unknown message_id={} reason=unobservable", argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::UNKNOWN, "unobservable");
            return;
        }
        const auto goldDelta = static_cast<std::int64_t>(beforeGold) - static_cast<std::int64_t>(afterGold);
        const bool paid = afterPools->violent == 0 && afterPools->nonViolent == 0 && afterPools->total == 0 &&
            goldDelta == static_cast<std::int64_t>(argPending.amount);
        if (paid) {
            spdlog::info("pay_bounty_applied message_id={} npc={:08X}", argPending.messageId, argPending.actorId);
            if (argPending.receipt) {
                DialogueRequests::armBountyFollowUp(*argPending.receipt, argPending.actorId, argPending.nativeHandle, argPending.connection,
                    argPending.stopGeneration, true, "bounty_paid");
            }
            return;
        }
        spdlog::info("pay_bounty_unknown message_id={} reason=not_observed", argPending.messageId);
        finish(argPending.receipt, ActionReceipts::Outcome::UNKNOWN, "not_observed");
    }
}
