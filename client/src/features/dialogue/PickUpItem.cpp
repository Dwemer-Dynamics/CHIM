// Pick up item. The offer reuses NearbyLooseItems (the same bounded scan, line-of-sight test and loose types the
// nearby-item observation reads) on the direct line and keeps only objects the NPC may take: not theft for the
// player, not filling a quest alias, enabled, loaded and not blocked. The walk is CHIM_Helpers.PickUpLooseItem
// (PathToReference, which also takes a seated NPC out of its furniture, then IdleTake). It does not use the
// shared KeepOffset slot and is refused while another action holds that slot. The reference moves only after the
// helper reports "arrived" and every capture is read again: Actor::PickUpObject, and the NPC's count of that base
// must have grown. The outcome is one action receipt. Nothing is saved.

#include "features/dialogue/PickUpItem.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ActionEvents.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/NearbyLooseItems.h"
#include "skyrim/Papyrus.h"
#include "skyrim/PlayerGrab.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <format>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NAME_BYTES = 160;

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing or not an integer.
        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            try {
                return found->get<std::int64_t>();
            } catch (const nlohmann::json::exception&) {
                return std::nullopt;
            }
        }

        // True when argActor is asleep or waking. Sitting is awake: the helper's walk takes it out of the seat.
        bool sleeping(const RE::Actor& argActor) {
            switch (argActor.AsActorState()->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSleep:
                case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
                case RE::SIT_SLEEP_STATE::kIsSleeping:
                case RE::SIT_SLEEP_STATE::kWantToWake:
                    return true;
                default:
                    return false;
            }
        }

        // True when argActor sits in furniture or is getting into or out of it.
        bool seated(const RE::Actor& argActor) {
            switch (argActor.AsActorState()->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSit:
                case RE::SIT_SLEEP_STATE::kWaitingForSitAnim:
                case RE::SIT_SLEEP_STATE::kIsSitting:
                case RE::SIT_SLEEP_STATE::kWantToStand:
                    return true;
                default:
                    return false;
            }
        }

        // Ordinary pickupable types with a playable base, the same set TakeHeldItem and the nearby loose items read.
        bool takeableBase(const RE::TESBoundObject& argBase) {
            using RE::FormType;
            switch (argBase.GetFormType()) {
                case FormType::Weapon:
                case FormType::Armor:
                case FormType::Ammo:
                case FormType::Misc:
                case FormType::Book:
                case FormType::AlchemyItem:
                case FormType::Ingredient:
                case FormType::KeyMaster:
                case FormType::SoulGem:
                case FormType::Scroll:
                    return argBase.GetPlayable() && !argBase.IsDeleted();
                default:
                    return false;
            }
        }

        // A loose world reference the NPC may pick up: not an actor, not blocked, not filling a quest alias.
        bool takeableRef(RE::TESObjectREFR& argRef) {
            const auto* base = argRef.GetBaseObject();
            return base && takeableBase(*base) && !argRef.As<RE::Actor>() && !argRef.IsDeleted() && !argRef.IsDisabled() &&
                argRef.Is3DLoaded() && !argRef.IsActivationBlocked() && !argRef.extraList.HasType(RE::ExtraDataType::kAliasInstanceArray);
        }

        // How many of argBase argActor carries, or nothing when the inventory cannot be read.
        std::optional<std::int32_t> carried(RE::Actor& argActor, RE::TESBoundObject* argBase) {
            if (!argBase) {
                return std::nullopt;
            }
            const auto counts = argActor.GetInventoryCounts();
            const auto found = counts.find(argBase);
            return found == counts.end() ? 0 : found->second;
        }

        // The helper reasons this plugin understands. Anything else is ignored.
        bool knownReason(const std::string& argReason) {
            return argReason == "arrived" || argReason == "out_of_reach" || argReason == "interrupted" || argReason == "actors_unavailable" ||
                argReason == "item_absent" || argReason == "not_game_thread";
        }

        // The receipt outcome of a reason that is not item_picked_up.
        ActionReceipts::Outcome outcomeOf(std::string_view argReason) {
            if (argReason == "actors_unavailable" || argReason == "movement_held" || argReason == "binding_mismatch" ||
                argReason == "not_game_thread" || argReason == "item_absent") {
                return ActionReceipts::Outcome::REFUSED;
            }
            if (argReason == "superseded" || argReason == "replaced") {
                return ActionReceipts::Outcome::CANCELLED;
            }
            if (argReason == "not_observed" || argReason == "unobservable") {
                return ActionReceipts::Outcome::UNKNOWN;
            }
            return ActionReceipts::Outcome::FAILED;
        }
    }

    PickUpItem& PickUpItem::get() {
        // One instance for the process. The offer and the pick-up are not saved.
        static PickUpItem instance;
        return instance;
    }

    std::optional<std::int64_t> PickUpItem::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
        std::uint32_t& argHandle) {
        // Game thread. The registered managed character, awake, alive and not fighting.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
            argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argActor.GetFormID()));
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle) || (argCharacterId != 0 && agent->characterId != argCharacterId)) {
            return std::nullopt;
        }
        if (argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || sleeping(argActor) || argActor.IsInCombat()) {
            return std::nullopt;
        }
        argHandle = handle;
        return agent->characterId;
    }

    RE::TESObjectREFR* PickUpItem::liveItem(const Item& argItem, RE::Actor& argNpc) {
        // Game thread. The same reference, still loose, still the same base, near the NPC in its cell.
        auto* ref = RE::TESForm::LookupByID<RE::TESObjectREFR>(argItem.itemId);
        if (!ref || ref->GetHandle().native_handle() != argItem.itemHandle || !takeableRef(*ref) || !ref->GetBaseObject() ||
            ref->GetBaseObject()->GetFormID() != argItem.baseId || ref->GetParentCell() != argNpc.GetParentCell()) {
            return nullptr;
        }
        const float gap = ActorApproach::distance(ref, &argNpc);
        return gap >= 0.0f && gap <= ITEM_RANGE ? ref : nullptr;
    }

    bool PickUpItem::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        nlohmann::json& argTargets) {
        // Offered on SE/AE and VR alike: NearbyLooseItems leaves out what the player holds, in a hand on VR.
        argTargets = nlohmann::json();
        if (argChainId.empty() || argConnection == 0) {
            return false;
        }
        std::uint32_t handle = 0;
        const auto characterId = gate(argActor, argSession, 0, handle);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!characterId || !player || !player->Is3DLoaded()) {
            return false;
        }
        const float gap = ActorApproach::distance(&argActor, player);
        if (gap < 0.0f || gap > CANDIDATE_RANGE) {
            return false;
        }
        const auto reading = NearbyLooseItems::read(&argActor, argActor.GetFormID());
        if (!reading) {
            spdlog::info("pick_up_item_declined chain_id={} reason=unobservable npc={:08X}", argChainId, argActor.GetFormID());
            return false;
        }
        spdlog::info("nearby_loose_items_scan chain_id={} npc={:08X} cell={:08X} visited={} candidates={} sight_checks={} "
            "accepted={} dropped_included={} partial={} elapsed_us={}", argChainId, argActor.GetFormID(), reading->cellId,
            reading->visited, reading->candidates, reading->sightChecks, reading->items.size(), reading->droppedIncluded,
            reading->partial, reading->elapsedMicros);
        if (reading->items.empty()) {
            spdlog::info("pick_up_item_declined chain_id={} reason=no_items_seen visited={} partial={}", argChainId,
                reading->visited, reading->partial);
            return false;
        }
        std::vector<Item> items;
        auto targets = nlohmann::json::array();
        std::size_t skipped = 0;
        for (const auto& seen : reading->items) {
            if (items.size() == MAX_TARGETS) {
                break;
            }
            auto* ref = RE::TESForm::LookupByID<RE::TESObjectREFR>(seen.refId);
            // Theft for the player is theft for the NPC too: an owned object is left where it lies.
            if (!ref || seen.stealing || !takeableRef(*ref) || !ref->GetBaseObject() || ref->GetBaseObject()->GetFormID() != seen.baseId ||
                !std::isfinite(seen.distance) || seen.distance < 0.0f || seen.distance > ITEM_RANGE) {
                ++skipped;
                continue;
            }
            auto name = Text::limit(Text::from(ref->GetDisplayFullName()), MAX_NAME_BYTES);
            if (name.empty()) {
                name = Text::limit(Text::from(ref->GetBaseObject()->GetName()), MAX_NAME_BYTES);
            }
            if (name.empty()) {
                ++skipped;
                continue;
            }
            const auto rid = ReferenceResolver::toRid(seen.refId);
            nlohmann::json row = {{"rid", rid}, {"name", name}, {"distance", std::round(seen.distance * 10.0f) / 10.0f}};
            try {
                // Skip malformed engine text before the request serializer substitutes bytes.
                (void)row.dump();
            } catch (const nlohmann::json::type_error&) {
                ++skipped;
                continue;
            }
            targets.push_back(std::move(row));
            items.push_back(Item{seen.refId, ref->GetHandle().native_handle(), seen.baseId, rid, std::move(name)});
        }
        if (items.empty()) {
            if (!reading->items.empty()) {
                spdlog::info("pick_up_item_declined chain_id={} reason=no_takeable_item seen={}", argChainId, reading->items.size());
            }
            return false;
        }
        const auto npcName = Text::limit(Text::from(argActor.GetDisplayFullName()), MAX_NAME_BYTES);
        const auto count = items.size();
        {
            std::lock_guard lock(mutex);
            capturedOffer = Offer{argSession, argChainId, ReferenceResolver::toRid(argActor.GetFormID()), npcName, argActor.GetFormID(), handle,
                *characterId, argConnection, std::move(items), std::nullopt};
        }
        argTargets = std::move(targets);
        spdlog::info("pick_up_item_offered chain_id={} npc={:08X} items={} skipped={}", argChainId, argActor.GetFormID(), count, skipped);
        return true;
    }

    void PickUpItem::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A new line or a cancel ends a pick-up this action still runs.
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            if (running && running->chainId != argChainId) {
                ended = std::move(running);
                running.reset();
            }
        }
        if (ended) {
            finish(std::move(*ended), "superseded", false);
        }
    }

    void PickUpItem::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void PickUpItem::finish(Pending argPending, const char* argReason, bool argApplied) {
        // One log line and at most one receipt per pick-up. The notice is shown only after the object is carried.
        if (argApplied) {
            spdlog::info("pick_up_item_applied message_id={} npc={:08X} item={:08X}", argPending.messageId, argPending.actorId,
                argPending.item.itemId);
            RE::SendHUDMessage::ShowHUDMessage(std::format("{} picks up {}.", argPending.npcName, argPending.item.name).c_str(), nullptr, false);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::APPLIED, "item_picked_up");
            }
            return;
        }
        const std::string_view reason = argReason ? argReason : "interrupted";
        spdlog::info("pick_up_item_result message_id={} item={:08X} reason={}", argPending.messageId, argPending.item.itemId, reason);
        if (!argPending.receipt) {
            return;
        }
        if (reason == "load") {
            ActionReceipts::get().discard(*argPending.receipt);
            return;
        }
        ActionReceipts::get().report(*argPending.receipt, outcomeOf(reason), std::string(reason).c_str());
    }

    void PickUpItem::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The nested object is exactly item_rid, and it must be one of the references this line offered.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto picked = result.find(RESULT_FIELD);
        const auto connection = ServerHandshake::get().pickUpItemGeneration();
        const bool shaped = picked != result.end() && picked->is_object() && picked->size() == 1 && picked->contains("item_rid");
        const auto itemRid = shaped ? text(*picked, "item_rid") : std::string();
        const auto refuse = [&argReceipt, argMessageId](const char* argReason) {
            spdlog::info("pick_up_item_rejected message_id={} reason={}", argMessageId, argReason);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, outcomeOf(argReason), argReason);
            }
        };
        if (requestId.empty() || chainId.empty() || owner.empty() || !characterId || *characterId <= 0 || itemRid.empty()) {
            refuse("binding_mismatch");
            return;
        }
        std::optional<Pending> ready;
        const char* refused = nullptr;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                spdlog::info("pick_up_item_replay message_id={}", argMessageId);
                return;
            }
            const auto offered = capturedOffer ? std::ranges::find(capturedOffer->items, itemRid, &Item::rid) : std::vector<Item>::iterator();
            if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                refused = "superseded";
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->characterId != *characterId ||
                       offered == capturedOffer->items.end()) {
                refused = "binding_mismatch";
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, capturedOffer->npcName, capturedOffer->actorId, capturedOffer->nativeHandle,
                    capturedOffer->characterId, capturedOffer->connection, *offered, Uuid::random(), std::move(argReceipt)};
            }
        }
        if (!ready) {
            refuse(refused ? refused : "binding_mismatch");
            return;
        }
        spdlog::info("pick_up_item_accepted message_id={} item={}", argMessageId, itemRid);
        schedule(std::move(*ready));
    }

    void PickUpItem::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain first.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            finish(std::move(argPending), "helper_unavailable", false);
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() mutable { start(std::move(pending)); });
    }

    void PickUpItem::start(Pending argPending) {
        // Game thread. The helper walks when the NPC is not already next to the object, then plays the animation.
        const auto connection = ServerHandshake::get().pickUpItemGeneration();
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            superseded = activeChain != argPending.chainId || activeConnection != argPending.connection || connection != argPending.connection;
        }
        if (superseded || !LoadEpoch::matches(argPending.session)) {
            finish(std::move(argPending), superseded ? "superseded" : "load", false);
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        std::uint32_t handle = 0;
        const auto opened = npc ? gate(*npc, argPending.session, argPending.characterId, handle) : std::nullopt;
        if (!opened || handle != argPending.nativeHandle) {
            finish(std::move(argPending), "actors_unavailable", false);
            return;
        }
        auto* item = liveItem(argPending.item, *npc);
        if (!item) {
            finish(std::move(argPending), "item_absent", false);
            return;
        }
        // Another action's KeepOffsetFromActor would fight the walk; that action keeps the NPC.
        if (ActorApproach::currentIssuedToken(argPending.actorId)) {
            finish(std::move(argPending), "movement_held", false);
            return;
        }
        const float gap = ActorApproach::distance(npc, item);
        const bool wasSeated = seated(*npc);
        std::optional<Pending> replaced;
        {
            std::lock_guard lock(mutex);
            replaced = std::move(running);
            running = argPending;
        }
        if (replaced) {
            finish(std::move(*replaced), "replaced", false);
        }
        if (Papyrus::pickUpLooseItem(npc, item, argPending.token)) {
            spdlog::info("pick_up_item_started message_id={} npc={:08X} item={:08X} distance={} seated={}", argPending.messageId,
                argPending.actorId, argPending.item.itemId, gap, wasSeated);
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (running && running->token == argPending.token) {
                running.reset();
            }
        }
        finish(std::move(argPending), "helper_unavailable", false);
    }

    void PickUpItem::pickUp(Pending argPending) {
        // Game thread. Every capture is read again before Actor::PickUpObject.
        if (!LoadEpoch::matches(argPending.session)) {
            finish(std::move(argPending), "load", false);
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        std::uint32_t handle = 0;
        const auto opened = npc ? gate(*npc, argPending.session, argPending.characterId, handle) : std::nullopt;
        if (!opened || handle != argPending.nativeHandle) {
            finish(std::move(argPending), "actors_unavailable", false);
            return;
        }
        auto* item = liveItem(argPending.item, *npc);
        auto* base = item ? item->GetBaseObject() : nullptr;
        if (!item || !base) {
            finish(std::move(argPending), "item_absent", false);
            return;
        }
        const float gap = ActorApproach::distance(npc, item);
        if (gap < 0.0f || gap > PICK_DISTANCE) {
            spdlog::info("pick_up_item_far message_id={} distance={}", argPending.messageId, gap);
            finish(std::move(argPending), "out_of_reach", false);
            return;
        }
        // The player may have grabbed it meanwhile (Z, or a VR hand); the NPC does not pull it out of the player's hands.
        if (PlayerGrab::holds(item)) {
            finish(std::move(argPending), "item_absent", false);
            return;
        }
        const auto before = carried(*npc, base);
        const auto count = std::max<std::int32_t>(1, item->extraList.GetCount());
        if (!before) {
            finish(std::move(argPending), "unobservable", false);
            return;
        }
        ActionEvents::claimPickup(argPending.actorId, argPending.item.baseId, argPending.item.itemHandle, argPending.session.localEpoch);
        npc->PickUpObject(item, count, false, true);
        auto* npcAfter = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        const auto after = npcAfter == npc ? carried(*npc, base) : std::nullopt;
        if (!after || *after <= *before) {
            finish(std::move(argPending), "not_observed", false);
            return;
        }
        if (LoadEpoch::matches(argPending.session) && npcAfter->GetHandle().native_handle() == argPending.nativeHandle) {
            ActionEvents::recordFollowerPickup(npcAfter, base, std::min(count, *after - *before), argPending.session.localEpoch);
        }
        finish(std::move(argPending), "item_picked_up", true);
    }

    bool PickUpItem::isCurrent(RE::Actor* argActor, const std::string& argToken) {
        // The helper's walk and its animation stop once the line, the connection or the load moved on.
        if (!argActor || argToken.empty()) {
            return false;
        }
        const auto connection = ServerHandshake::get().pickUpItemGeneration();
        std::lock_guard lock(mutex);
        return running && running->token == argToken && running->actorId == argActor->GetFormID() && running->chainId == activeChain &&
            running->connection == connection && LoadEpoch::matches(running->session);
    }

    void PickUpItem::onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason) {
        // Game thread. "arrived" is not trusted alone: pickUp() measures again before anything moves.
        if (!ActorCondition::onMainThread() || !knownReason(argReason) || argToken.empty()) {
            spdlog::info("pick_up_item_result_ignored reason=unrecognized");
            return;
        }
        std::optional<Pending> ended;
        bool superseded = false;
        const auto connection = ServerHandshake::get().pickUpItemGeneration();
        {
            std::lock_guard lock(mutex);
            if (!running || running->token != argToken) {
                spdlog::info("pick_up_item_result_ignored reason=no_pick_up");
                return;
            }
            if ((!argNpc && argReason != "actors_unavailable") ||
                (argNpc && (running->actorId != argNpc->GetFormID() || running->nativeHandle != argNpc->GetHandle().native_handle()))) {
                spdlog::info("pick_up_item_result_ignored message_id={} reason=actor", running->messageId);
                return;
            }
            superseded = activeChain != running->chainId || activeConnection != running->connection || connection != running->connection;
            ended = std::move(running);
            running.reset();
        }
        if (superseded) {
            finish(std::move(*ended), "superseded", false);
            return;
        }
        if (argReason != "arrived") {
            finish(std::move(*ended), argReason.c_str(), false);
            return;
        }
        pickUp(std::move(*ended));
    }

    void PickUpItem::onActorLost(RE::FormID argActorId) {
        // Combat or death ends the pick-up. The helper sees isCurrent() turn false and stops.
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            if (running && running->actorId == argActorId) {
                ended = std::move(running);
                running.reset();
            }
        }
        if (ended) {
            finish(std::move(*ended), "interrupted", false);
        }
    }

    void PickUpItem::clear() {
        // A load drops the offer and a running pick-up locally; its receipt is discarded, not posted.
        std::optional<Pending> dropped;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            dropped = std::move(running);
            running.reset();
        }
        if (dropped) {
            finish(std::move(*dropped), "load", false);
        }
    }
}
