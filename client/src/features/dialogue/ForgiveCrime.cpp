// Forgive crime. The engine calls are TESFaction::SetCrimeGold(0) and SetCrimeGoldViolent(0), the
// synchronous wrappers of PlayerCharacter::SetCrimeGoldValue in the pinned engine library. The
// donor command at CHIM 3764eea clears both amounts for the guard's crime faction and does not pay
// gold, remove theft, or send the player to jail. This attempt does that for the faction captured
// on the direct line, then reads both amounts again before it reports applied.

#include "features/dialogue/ForgiveCrime.h"
#include "skyrim/GameTask.h"

#include "features/connection/ServerHandshake.h"
#include "features/dialogue/CrimeGoldBinding.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GuardBounty.h"

#include <spdlog/spdlog.h>

namespace chim {
    ForgiveCrime& ForgiveCrime::get() {
        // One instance for the process. The offer is not saved.
        static ForgiveCrime instance;
        return instance;
    }

    bool ForgiveCrime::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        RE::FormID argFactionId, const std::string& argFactionPlugin, std::int32_t argTotal, std::uint32_t argPlayerHandle) {
        // The flag is recorded only for a positive bounty. A known zero is not forgiveness. A later line replaces it.
        if (argTotal <= 0) {
            return false;
        }
        const auto captured = CrimeGoldBinding::capture(argActor, argSession, argChainId, argConnection, argFactionId, argFactionPlugin, argTotal,
            argPlayerHandle);
        if (!captured || captured->total != argTotal || captured->total <= 0) {
            return false;
        }
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, captured->ownerRid, captured->actorId, captured->nativeHandle, captured->characterId,
            argConnection, captured->playerFormId, captured->playerHandle, captured->factionId, captured->factionPlugin, captured->total,
            std::nullopt};
        return true;
    }

    void ForgiveCrime::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
    }

    void ForgiveCrime::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void ForgiveCrime::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor, the chain and the faction the direct line captured. The faction
        // object is only faction_rid and faction_plugin. A faction name is not read, and another field
        // is not an argument. The rid and the owning plugin have to be the captured pair.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto crime = result.find(RESULT_FIELD);
        const bool crimeObject = crime != result.end() && crime->is_object() && crime->size() == 2;
        const auto requestId = CrimeGoldBinding::text(argPayload, "origin_request_id");
        const auto chainId = CrimeGoldBinding::text(argPayload, "chain_id");
        const auto owner = CrimeGoldBinding::text(result, "owner_rid");
        const auto characterId = CrimeGoldBinding::integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto factionRid = crimeObject ? CrimeGoldBinding::text(*crime, "faction_rid") : std::string();
        const auto factionPlugin = crimeObject ? CrimeGoldBinding::text(*crime, "faction_plugin") : std::string();
        const auto factionId = ReferenceResolver::parseRid(factionRid);
        const auto connection = ServerHandshake::get().forgiveCrimeGeneration();
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && factionId;
        if (!bound) {
            spdlog::info("forgive_crime_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId || capturedOffer->factionId != *factionId ||
                !CrimeGoldBinding::samePlugin(capturedOffer->factionPlugin, factionPlugin)) {
                mismatch = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, owner, capturedOffer->actorId, capturedOffer->nativeHandle,
                    capturedOffer->characterId, capturedOffer->connection, capturedOffer->playerFormId, capturedOffer->playerHandle,
                    capturedOffer->factionId, capturedOffer->factionPlugin, capturedOffer->total, std::move(argReceipt)};
            }
        }
        if (replay) {
            spdlog::info("forgive_crime_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("forgive_crime_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("forgive_crime_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void ForgiveCrime::schedule(Pending argPending) {
        // The API worker must not touch crime gold. The task rechecks the captured line before the setters.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("forgive_crime_rejected message_id={} reason=helper_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void ForgiveCrime::request(const Pending& argPending) {
        // Game thread. One attempt: the captured guard, player, faction and total are read again, then
        // both setters run. A fresh violent and non-violent read decides applied. Anything uncertain
        // stays unknown and is not attempted again.
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("forgive_crime_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("forgive_crime_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        const auto connection = ServerHandshake::get().forgiveCrimeGeneration();
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argPending.messageId &&
                capturedOffer->chainId == argPending.chainId && capturedOffer->actorId == argPending.actorId &&
                capturedOffer->characterId == argPending.characterId && capturedOffer->connection == argPending.connection &&
                capturedOffer->session == argPending.session && capturedOffer->factionId == argPending.factionId &&
                capturedOffer->total == argPending.total && capturedOffer->playerHandle == argPending.playerHandle &&
                activeChain == argPending.chainId && connection && activeConnection && *activeConnection == *connection &&
                *connection == argPending.connection;
        }
        if (!current) {
            spdlog::info("forgive_crime_rejected message_id={} reason=superseded", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle || !player || player->GetFormID() != argPending.playerFormId ||
            player->GetHandle().native_handle() != argPending.playerHandle) {
            spdlog::info("forgive_crime_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        const auto characterId = CrimeGoldBinding::managedCharacter(*actor, argPending.session, argPending.nativeHandle);
        const auto reading = GuardBounty::read(actor, argPending.actorId);
        const auto plugin = reading && reading->factionId != 0 ? ReferenceResolver::owningPlugin(reading->factionId) : std::string();
        const bool stable = characterId && *characterId == argPending.characterId && reading && reading->factionId == argPending.factionId &&
            reading->total && *reading->total == argPending.total && argPending.total > 0 &&
            CrimeGoldBinding::samePlugin(plugin, argPending.factionPlugin);
        if (!stable) {
            const char* reason = reading ? "actor_not_eligible" : "actors_unavailable";
            spdlog::info("forgive_crime_rejected message_id={} reason={}", argPending.messageId, reason);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, reason);
            }
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("forgive_crime_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        auto* faction = actor->GetCrimeFaction();
        if (!faction || faction->IsDeleted() || faction->GetFormID() != argPending.factionId) {
            spdlog::info("forgive_crime_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            }
            return;
        }
        // Both amounts, this faction only. PayFine, jail and ClearAllCrimeGold are not called.
        spdlog::info("forgive_crime_attempt message_id={} npc={:08X} faction={:08X}", argPending.messageId, argPending.actorId, argPending.factionId);
        faction->SetCrimeGold(0);
        faction->SetCrimeGoldViolent(0);

        const auto after = GuardBounty::read(actor, argPending.actorId);
        auto* confirmed = actor->GetCrimeFaction();
        const bool sameFaction = confirmed && !confirmed->IsDeleted() && confirmed->GetFormID() == argPending.factionId && player->GetFormID() == argPending.playerFormId &&
            player->GetHandle().native_handle() == argPending.playerHandle;
        const auto violent = sameFaction ? confirmed->GetCrimeGoldViolent() : std::int32_t{-1};
        const auto nonViolent = sameFaction ? confirmed->GetCrimeGoldNonViolent() : std::int32_t{-1};
        const auto confirmedPlugin = sameFaction ? ReferenceResolver::owningPlugin(confirmed->GetFormID()) : std::string();
        const bool cleared = sameFaction && after && after->factionId == argPending.factionId && after->total && *after->total == 0 && violent == 0 &&
            nonViolent == 0 && CrimeGoldBinding::samePlugin(confirmedPlugin, argPending.factionPlugin);
        if (cleared) {
            spdlog::info("forgive_crime_applied message_id={} npc={:08X}", argPending.messageId, argPending.actorId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::APPLIED, "bounty_cleared");
            }
            return;
        }
        const char* uncertain = sameFaction && after && after->total ? "not_observed" : "unobservable";
        spdlog::info("forgive_crime_unknown message_id={} reason={}", argPending.messageId, uncertain);
        if (argPending.receipt) {
            ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::UNKNOWN, uncertain);
        }
    }

    void ForgiveCrime::clear() {
        // Local only. Crime gold is not changed from a load.
        std::lock_guard lock(mutex);
        capturedOffer.reset();
        activeChain.clear();
        activeConnection.reset();
    }
}
