// Add bounty. The engine call is TESFaction::ModCrimeGold, which adds to one crime-gold pool on the
// player for that faction. The donor command at CHIM 3764eea9 reaches the same engine call through
// Papyrus and then waits on speech. This attempt does not. It uses the faction captured from the
// guard, checks both pools before and after the call, and does not pay gold or send the player to jail.

#include "features/dialogue/AddBounty.h"
#include "skyrim/GameTask.h"

#include "features/connection/ServerHandshake.h"
#include "features/dialogue/CrimeGoldBinding.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GuardBounty.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <limits>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // One transported crime whose amount and pool are fixed. Custom is not in this table.
        struct FixedCrime {
            std::string_view type;
            std::int32_t amount;
            bool violent;
        };

        // Donor amounts, with assault and murder on the violent pool. The order is the transport order.
        constexpr FixedCrime FIXED_CRIMES[] = {
            {"assault", 40, true},
            {"murder", 1000, true},
            {"theft", 100, false},
            {"pickpocketing", 25, false},
            {"trespassing", 5, false},
            {"jailbreak", 100, false},
        };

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
            constexpr auto MAX_CRIME_GOLD = static_cast<std::int64_t>(std::numeric_limits<std::int32_t>::max());
            if (wide <= 0 || wide > MAX_CRIME_GOLD) {
                return std::nullopt;
            }
            return static_cast<std::int32_t>(wide);
        }

        // The five-field object, or nothing when the crime, amount and pool do not match the policy.
        std::optional<std::pair<std::int32_t, bool>> resolveCrime(const nlohmann::json& argObject, std::string& argType) {
            if (!argObject.is_object() || argObject.size() != 5 || !argObject.contains("faction_rid") || !argObject.contains("faction_plugin") ||
                !argObject.contains("crime_type") || !argObject.contains("amount") || !argObject.contains("violent")) {
                return std::nullopt;
            }
            const auto violentValue = argObject.find("violent");
            const auto amountValue = argObject.find("amount");
            if (violentValue == argObject.end() || amountValue == argObject.end() || !violentValue->is_boolean()) {
                return std::nullopt;
            }
            const auto type = CrimeGoldBinding::text(argObject, "crime_type");
            const bool violent = violentValue->get<bool>();
            const auto amount = strictPositiveAmount(*amountValue);
            if (!amount || type.empty()) {
                return std::nullopt;
            }
            if (type == "custom") {
                if (violent) {
                    return std::nullopt;
                }
                argType = type;
                return std::pair<std::int32_t, bool>{*amount, false};
            }
            for (const auto& crime : FIXED_CRIMES) {
                if (type == crime.type && *amount == crime.amount && violent == crime.violent) {
                    argType = type;
                    return std::pair<std::int32_t, bool>{crime.amount, crime.violent};
                }
            }
            return std::nullopt;
        }

        // True when the stored crime is still one exact policy row. Custom stays non-violent.
        bool samePolicy(std::string_view argType, std::int32_t argAmount, bool argViolent) {
            if (argAmount <= 0) {
                return false;
            }
            if (argType == "custom") {
                return !argViolent;
            }
            for (const auto& crime : FIXED_CRIMES) {
                if (argType == crime.type) {
                    return argAmount == crime.amount && argViolent == crime.violent;
                }
            }
            return false;
        }

        // True when the selected pool and the sum of both pools can take argAmount as int32 values.
        bool fitsPools(const CrimeGoldPools& argGold, std::int32_t argAmount, bool argViolent) {
            const auto selected = static_cast<std::int64_t>(argViolent ? argGold.violent : argGold.nonViolent);
            const auto nextSelected = selected + static_cast<std::int64_t>(argAmount);
            const auto nextTotal = static_cast<std::int64_t>(argGold.total) + static_cast<std::int64_t>(argAmount);
            constexpr auto MIN_CRIME_GOLD = static_cast<std::int64_t>(std::numeric_limits<std::int32_t>::min());
            constexpr auto MAX_CRIME_GOLD = static_cast<std::int64_t>(std::numeric_limits<std::int32_t>::max());
            return nextSelected >= MIN_CRIME_GOLD && nextSelected <= MAX_CRIME_GOLD && nextTotal >= MIN_CRIME_GOLD && nextTotal <= MAX_CRIME_GOLD;
        }
    }

    AddBounty& AddBounty::get() {
        // One instance for the process. The offer is not saved.
        static AddBounty instance;
        return instance;
    }

    bool AddBounty::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        RE::FormID argFactionId, const std::string& argFactionPlugin, std::int32_t argTotal, std::uint32_t argPlayerHandle) {
        // The flag is recorded only for the bounty this line is about to send. A known zero may be offered.
        // The stop generation is the one a later comment must still see. The gold call does not use it.
        const auto captured = CrimeGoldBinding::capture(argActor, argSession, argChainId, argConnection, argFactionId, argFactionPlugin, argTotal,
            argPlayerHandle);
        if (!captured || captured->total != argTotal) {
            return false;
        }
        const auto stopGeneration = SpeakerManager::get().currentStopGeneration();
        std::lock_guard lock(mutex);
        // The new capture has no accepted id of its own. Ids already accepted on this chain and session stay.
        useAcceptedChain(argSession, argChainId);
        capturedOffer = Offer{argSession, argChainId, captured->ownerRid, captured->actorId, captured->nativeHandle, captured->characterId,
            argConnection, captured->playerFormId, captured->playerHandle, captured->factionId, captured->factionPlugin, captured->total,
            stopGeneration, std::nullopt};
        return true;
    }

    void AddBounty::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        // A different chain forgets accepted ids. The same chain keeps them when this line drops the offer.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
        if (acceptedChain != argChainId) {
            acceptedMessageIds.clear();
            acceptedChain.clear();
            acceptedSession = {};
        }
    }

    void AddBounty::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        // Accepted ids for this chain stay, so a later offer cannot apply the same message again.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void AddBounty::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor, the chain and the faction the direct line captured. The nested
        // object has five fields and no others. The faction has to be the captured pair. The crime
        // has to be one transported literal with its fixed amount and pool, or a positive custom amount.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto bounty = result.find(RESULT_FIELD);
        const bool bountyObject = bounty != result.end() && bounty->is_object();
        std::string crimeType;
        const auto resolved = bountyObject ? resolveCrime(*bounty, crimeType) : std::nullopt;
        const auto requestId = CrimeGoldBinding::text(argPayload, "origin_request_id");
        const auto chainId = CrimeGoldBinding::text(argPayload, "chain_id");
        const auto owner = CrimeGoldBinding::text(result, "owner_rid");
        const auto characterId = CrimeGoldBinding::integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto factionRid = bountyObject ? CrimeGoldBinding::text(*bounty, "faction_rid") : std::string();
        const auto factionPlugin = bountyObject ? CrimeGoldBinding::text(*bounty, "faction_plugin") : std::string();
        const auto factionId = ReferenceResolver::parseRid(factionRid);
        const auto connection = ServerHandshake::get().addBountyGeneration();
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && factionId && resolved;
        if (!bound) {
            spdlog::info("add_bounty_rejected message_id={} reason=binding_mismatch", argMessageId);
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
            // The current offer's id, then every id this chain and session already accepted. A fresh
            // offer and a withdrawal leave those earlier ids in place, including the one before the latest.
            if ((capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) ||
                alreadyAccepted(argSession, chainId, argMessageId)) {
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
                useAcceptedChain(argSession, chainId);
                acceptedMessageIds.push_back(argMessageId);
                ready = Pending{argMessageId, argSession, chainId, owner, capturedOffer->actorId, capturedOffer->nativeHandle,
                    capturedOffer->characterId, capturedOffer->connection, capturedOffer->playerFormId, capturedOffer->playerHandle,
                    capturedOffer->factionId, capturedOffer->factionPlugin, capturedOffer->total, crimeType, resolved->first, resolved->second,
                    capturedOffer->stopGeneration, std::move(argReceipt)};
            }
        }
        if (replay) {
            spdlog::info("add_bounty_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("add_bounty_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("add_bounty_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void AddBounty::schedule(Pending argPending) {
        // The API worker must not touch crime gold. The task rechecks the captured line before the add.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("add_bounty_rejected message_id={} reason=helper_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void AddBounty::request(const Pending& argPending) {
        // Game thread. One attempt: the captured guard, player, faction and total are read again.
        // Both pools are checked before ModCrimeGold and both deltas are checked after it.
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("add_bounty_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("add_bounty_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        const auto connection = ServerHandshake::get().addBountyGeneration();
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
            spdlog::info("add_bounty_rejected message_id={} reason=superseded", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (!samePolicy(argPending.crimeType, argPending.amount, argPending.violent)) {
            spdlog::info("add_bounty_rejected message_id={} reason=binding_mismatch", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle || !player || player->GetFormID() != argPending.playerFormId ||
            player->GetHandle().native_handle() != argPending.playerHandle) {
            spdlog::info("add_bounty_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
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
            spdlog::info("add_bounty_rejected message_id={} reason={}", argPending.messageId, reason);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, reason);
            }
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("add_bounty_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        auto* faction = actor->GetCrimeFaction();
        if (!faction || faction->IsDeleted() || faction->GetFormID() != argPending.factionId) {
            spdlog::info("add_bounty_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            }
            return;
        }
        const auto before = GuardBounty::pools(faction);
        if (!before || before->total != argPending.total) {
            spdlog::info("add_bounty_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            }
            return;
        }
        if (!fitsPools(*before, argPending.amount, argPending.violent)) {
            spdlog::info("add_bounty_rejected message_id={} reason=bounty_overflow", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "bounty_overflow");
            }
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("add_bounty_unknown message_id={} reason=load", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        // The connection can change on the network thread while the game-thread checks run.
        if (ServerHandshake::get().addBountyGeneration() != argPending.connection) {
            spdlog::info("add_bounty_rejected message_id={} reason=superseded", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        // This faction only. The model text selected the crime; the live guard selected the faction.
        spdlog::info("add_bounty_attempt message_id={} npc={:08X} faction={:08X} crime={} amount={} violent={}", argPending.messageId,
            argPending.actorId, argPending.factionId, argPending.crimeType, argPending.amount, argPending.violent);
        faction->ModCrimeGold(argPending.amount, argPending.violent);

        const auto afterReading = GuardBounty::read(actor, argPending.actorId);
        auto* confirmed = actor->GetCrimeFaction();
        const bool sameFaction = confirmed && !confirmed->IsDeleted() && confirmed->GetFormID() == argPending.factionId &&
            player->GetFormID() == argPending.playerFormId && player->GetHandle().native_handle() == argPending.playerHandle;
        const auto confirmedPlugin = sameFaction ? ReferenceResolver::owningPlugin(confirmed->GetFormID()) : std::string();
        const auto after = sameFaction ? GuardBounty::pools(confirmed) : std::nullopt;
        const bool identity = sameFaction && afterReading && afterReading->factionId == argPending.factionId &&
            CrimeGoldBinding::samePlugin(confirmedPlugin, argPending.factionPlugin);
        if (!identity || !after) {
            spdlog::info("add_bounty_unknown message_id={} reason=unobservable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::UNKNOWN, "unobservable");
            }
            return;
        }
        const auto violentDelta = static_cast<std::int64_t>(after->violent) - static_cast<std::int64_t>(before->violent);
        const auto nonViolentDelta = static_cast<std::int64_t>(after->nonViolent) - static_cast<std::int64_t>(before->nonViolent);
        const auto totalDelta = static_cast<std::int64_t>(after->total) - static_cast<std::int64_t>(before->total);
        const auto expectedViolent = argPending.violent ? static_cast<std::int64_t>(argPending.amount) : std::int64_t{0};
        const auto expectedNonViolent = argPending.violent ? std::int64_t{0} : static_cast<std::int64_t>(argPending.amount);
        const bool added = violentDelta == expectedViolent && nonViolentDelta == expectedNonViolent &&
            totalDelta == static_cast<std::int64_t>(argPending.amount);
        if (added) {
            spdlog::info("add_bounty_applied message_id={} npc={:08X}", argPending.messageId, argPending.actorId);
            if (argPending.receipt) {
                DialogueRequests::armBountyFollowUp(*argPending.receipt, argPending.actorId, argPending.nativeHandle, argPending.connection,
                    argPending.stopGeneration, false, "bounty_added");
            }
            return;
        }
        spdlog::info("add_bounty_unknown message_id={} reason=not_observed", argPending.messageId);
        if (argPending.receipt) {
            ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::UNKNOWN, "not_observed");
        }
    }

    void AddBounty::clear() {
        // Local only. Crime gold is not changed from a load. Accepted ids belong to the load that ended.
        std::lock_guard lock(mutex);
        capturedOffer.reset();
        activeChain.clear();
        activeConnection.reset();
        acceptedMessageIds.clear();
        acceptedChain.clear();
        acceptedSession = {};
    }

    bool AddBounty::alreadyAccepted(const LoadSession& argSession, const std::string& argChainId, std::int64_t argMessageId) const {
        // Another chain or session is not this message's one use. The caller holds mutex.
        if (acceptedChain != argChainId || acceptedSession != argSession) {
            return false;
        }
        return std::find(acceptedMessageIds.begin(), acceptedMessageIds.end(), argMessageId) != acceptedMessageIds.end();
    }

    void AddBounty::useAcceptedChain(const LoadSession& argSession, const std::string& argChainId) {
        // The caller holds mutex. The same chain and session keep every id. Anything else starts empty.
        if (acceptedChain != argChainId || acceptedSession != argSession) {
            acceptedMessageIds.clear();
            acceptedChain = argChainId;
            acceptedSession = argSession;
        }
    }
}
