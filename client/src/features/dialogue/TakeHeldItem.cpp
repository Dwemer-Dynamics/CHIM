// Take held item. The offer reads PlayerGrab (the grab key on SE/AE, a HIGGS hand on VR) on the direct line.
// The walk uses the shared KeepOffsetFromActor slot through CHIM_Helpers.TakeHeldItemFromPlayer, which also
// plays IdleTake; a near NPC does not take the slot. The reference moves only after the helper reports
// "arrived" and every capture is read again: the player's grab ends (on VR the hand must let go by itself),
// then Actor::PickUpObject, and the NPC's count of that base must have grown. The transfer is
// then sent to the history (ItemEvents::reportGiven). Nothing is saved and no receipt is sent.

#include "skyrim/VrHaptics.h"
#include "features/dialogue/TakeHeldItem.h"

#include "core/AgentRegistry.h"
#include "features/context/ActionEvents.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ItemEvents.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"
#include "skyrim/PlayerGrab.h"

#include <spdlog/spdlog.h>

#include <algorithm>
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

        // True when argActor is asleep or waking. Sitting and riding are awake.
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

        // Ordinary pickupable types with a playable base, the same set the nearby loose items read.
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

        // A loose world reference the NPC may take: not an actor, not blocked. A quest alias is allowed; offer() warns.
        bool takeableRef(RE::TESObjectREFR& argRef) {
            const auto* base = argRef.GetBaseObject();
            return base && takeableBase(*base) && !argRef.As<RE::Actor>() && !argRef.IsDeleted() && !argRef.IsDisabled() &&
                argRef.Is3DLoaded() && !argRef.IsActivationBlocked();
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
                argReason == "movement_held" || argReason == "not_game_thread";
        }
    }

    TakeHeldItem& TakeHeldItem::get() {
        // One instance for the process. The offer and the take are not saved.
        static TakeHeldItem instance;
        return instance;
    }

    std::optional<std::int64_t> TakeHeldItem::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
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

    RE::TESObjectREFR* TakeHeldItem::liveItem(RE::FormID argItemId, std::uint32_t argHandle, RE::FormID argBaseId) {
        // Game thread. The same reference, still loose, still the same base, near the player.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* ref = RE::TESForm::LookupByID<RE::TESObjectREFR>(argItemId);
        if (!player || !ref || ref->GetHandle().native_handle() != argHandle || !takeableRef(*ref) || !ref->GetBaseObject() ||
            ref->GetBaseObject()->GetFormID() != argBaseId) {
            return nullptr;
        }
        // The distance is negative in another interior or worldspace. Cells are not compared: outdoors a persistent
        // reference, such as a quest item, belongs to the worldspace's persistent cell and not to the player's.
        const float gap = ActorApproach::distance(ref, player);
        return gap >= 0.0f && gap <= ITEM_RANGE ? ref : nullptr;
    }

    RE::ObjectRefHandle TakeHeldItem::captureHeldItem() {
        const auto holding = PlayerGrab::held();
        return holding.ref ? holding.ref->GetHandle() : RE::ObjectRefHandle{};
    }

    bool TakeHeldItem::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        const std::optional<RE::ObjectRefHandle>& argHeldAtStart,
        nlohmann::json& argHeld) {
        // Never substitute another object while speech is being transcribed.
        argHeld = nlohmann::json();
        if (argChainId.empty() || argConnection == 0) {
            return false;
        }
        std::uint32_t handle = 0;
        const auto characterId = gate(argActor, argSession, 0, handle);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!characterId || !player || !player->Is3DLoaded()) {
            return false;
        }
        const auto holding = PlayerGrab::held();
        const auto& grabbed = holding.ref;
        if (!grabbed || (argHeldAtStart && argHeldAtStart->get().get() != grabbed.get())) {
            return false;
        }
        if (!takeableRef(*grabbed)) {
            spdlog::info("take_held_item_declined chain_id={} item={:08X} reason=item_not_takeable", argChainId, grabbed->GetFormID());
            return false;
        }
        // Negative in another interior or worldspace; see liveItem() for why cells are not compared.
        if (ActorApproach::distance(grabbed.get(), player) < 0.0f) {
            spdlog::info("take_held_item_declined chain_id={} item={:08X} reason=item_out_of_place", argChainId, grabbed->GetFormID());
            return false;
        }
        const float gap = ActorApproach::distance(&argActor, player);
        if (gap < 0.0f || gap > CANDIDATE_RANGE) {
            spdlog::info("take_held_item_declined chain_id={} item={:08X} reason=npc_out_of_range distance={}", argChainId,
                grabbed->GetFormID(), gap);
            return false;
        }
        if (grabbed->extraList.HasType(RE::ExtraDataType::kAliasInstanceArray)) {
            // Offered anyway: the NPC may take a quest object, which can stall or break that quest.
            spdlog::warn("take_held_item_quest_object chain_id={} item={:08X} the held object fills a quest alias", argChainId,
                grabbed->GetFormID());
        }
        auto name = Text::limit(Text::from(grabbed->GetDisplayFullName()), MAX_NAME_BYTES);
        if (name.empty()) {
            name = Text::limit(Text::from(grabbed->GetBaseObject()->GetName()), MAX_NAME_BYTES);
        }
        const auto rid = ReferenceResolver::toRid(grabbed->GetFormID());
        if (name.empty() || grabbed->GetFormID() == 0) {
            return false;
        }
        nlohmann::json held = {{"rid", rid}, {"name", name}};
        try {
            (void)held.dump();
        } catch (const nlohmann::json::type_error&) {
            return false;
        }
        const auto npcName = Text::limit(Text::from(argActor.GetDisplayFullName()), MAX_NAME_BYTES);
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, ReferenceResolver::toRid(argActor.GetFormID()), npcName, argActor.GetFormID(), handle,
            *characterId, argConnection, grabbed->GetFormID(), grabbed->GetHandle().native_handle(), grabbed->GetBaseObject()->GetFormID(), rid,
            name, std::nullopt};
        argHeld = std::move(held);
        spdlog::info("take_held_item_offered chain_id={} item={} base={:08X} hand={}", argChainId, rid, capturedOffer->baseId,
            PlayerGrab::handName(holding.hand));
        return true;
    }

    void TakeHeldItem::releaseToken(RE::FormID argActorId, const std::string& argToken) {
        // Queues the clear only when this token still owns an offset. The script checks the token again.
        const auto release = ActorApproach::releaseOrDrop(argToken);
        if (!release) {
            return;
        }
        if (auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId)) {
            Papyrus::releaseOwnedApproach(actor, *release);
        }
    }

    void TakeHeldItem::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A new line or a cancel ends a take this action still runs. Another action's slot is not taken.
        std::optional<Pending> ended;
        std::optional<Pending> waited;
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
            if (releaseWait && releaseWait->chainId != argChainId) {
                waited = std::move(releaseWait);
                releaseWait.reset();
                waitingForRelease = false;
            }
        }
        if (ended) {
            releaseToken(ended->actorId, ended->token);
            finish(*ended, "superseded", false);
        }
        if (waited) {
            finish(*waited, "superseded", false);
        }
    }

    void TakeHeldItem::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void TakeHeldItem::finish(const Pending& argPending, const char* argReason, bool argApplied) {
        // One log line and one receipt per take. The notice is shown only after the item is in the NPC's inventory.
        // A load is discarded locally. A line that moved on cancels; a move the game could not observe is unknown.
        const std::string_view reason = argReason ? argReason : "";
        if (argApplied) {
            spdlog::info("take_held_item_applied message_id={} npc={:08X} item={:08X}", argPending.messageId, argPending.actorId, argPending.itemId);
            RE::SendHUDMessage::ShowHUDMessage(std::format("{} takes {}.", argPending.npcName, argPending.itemName).c_str(), nullptr, false);
        } else {
            spdlog::info("take_held_item_result message_id={} reason={}", argPending.messageId, reason);
        }
        if (!argPending.receipt) {
            return;
        }
        if (reason == "load") {
            ActionReceipts::get().discard(*argPending.receipt);
            return;
        }
        auto outcome = ActionReceipts::Outcome::REFUSED;
        if (argApplied) {
            outcome = ActionReceipts::Outcome::APPLIED;
        } else if (reason == "superseded" || reason == "replaced" || reason == "interrupted") {
            outcome = ActionReceipts::Outcome::CANCELLED;
        } else if (reason == "not_observed" || reason == "unobservable") {
            outcome = ActionReceipts::Outcome::UNKNOWN;
        } else if (reason == "helper_unavailable" || reason == "not_game_thread") {
            outcome = ActionReceipts::Outcome::FAILED;
        }
        ActionReceipts::get().report(*argPending.receipt, outcome, argReason);
    }

    void TakeHeldItem::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The nested object is exactly item_rid, and it must be the reference this line exposed.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto taken = result.find(RESULT_FIELD);
        const auto connection = ServerHandshake::get().takeHeldItemGeneration();
        const bool shaped = taken != result.end() && taken->is_object() && taken->size() == 1 && taken->contains("item_rid");
        const auto itemRid = shaped ? text(*taken, "item_rid") : std::string();
        if (requestId.empty() || chainId.empty() || owner.empty() || !characterId || *characterId <= 0 || itemRid.empty()) {
            spdlog::info("take_held_item_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
        const char* refused = nullptr;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                spdlog::info("take_held_item_replay message_id={}", argMessageId);
                return;
            }
            if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                refused = "superseded";
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->characterId != *characterId ||
                       capturedOffer->itemRid != itemRid) {
                refused = "binding_mismatch";
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, capturedOffer->npcName, capturedOffer->actorId, capturedOffer->nativeHandle,
                    capturedOffer->characterId, capturedOffer->connection, capturedOffer->itemId, capturedOffer->itemHandle, capturedOffer->baseId,
                    capturedOffer->itemName, Uuid::random(), std::move(argReceipt)};
            }
        }
        if (!ready) {
            spdlog::info("take_held_item_rejected message_id={} reason={}", argMessageId, refused ? refused : "binding_mismatch");
            if (argReceipt) {
                const bool superseded = refused && std::string_view(refused) == "superseded";
                ActionReceipts::get().report(*argReceipt, superseded ? ActionReceipts::Outcome::CANCELLED : ActionReceipts::Outcome::REFUSED,
                    refused ? refused : "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void TakeHeldItem::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain first.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            finish(argPending, "helper_unavailable", false);
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { start(pending); });
    }

    void TakeHeldItem::start(Pending argPending) {
        // Game thread. A far NPC takes the approach slot first; a near one only plays the animation.
        const auto connection = ServerHandshake::get().takeHeldItemGeneration();
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            superseded = activeChain != argPending.chainId || activeConnection != argPending.connection || connection != argPending.connection;
        }
        if (superseded || !LoadEpoch::matches(argPending.session)) {
            finish(argPending, superseded ? "superseded" : "load", false);
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        std::uint32_t handle = 0;
        const auto opened = npc ? gate(*npc, argPending.session, argPending.characterId, handle) : std::nullopt;
        if (!opened || handle != argPending.nativeHandle || !player || !player->Is3DLoaded()) {
            finish(argPending, "actors_unavailable", false);
            return;
        }
        if (!liveItem(argPending.itemId, argPending.itemHandle, argPending.baseId)) {
            finish(argPending, "item_absent", false);
            return;
        }
        const float gap = ActorApproach::distance(npc, player);
        if (gap < 0.0f || gap > CANDIDATE_RANGE) {
            finish(argPending, "out_of_reach", false);
            return;
        }
        std::optional<Pending> replaced;
        {
            std::lock_guard lock(mutex);
            replaced = std::move(running);
            running = argPending;
        }
        if (replaced) {
            releaseToken(replaced->actorId, replaced->token);
            finish(*replaced, "replaced", false);
        }
        if (gap > WALK_DISTANCE) {
            const auto granted = ActorApproach::grant(ActorApproach::Request{argPending.token, ActorApproach::Purpose::TakeItem, argPending.session,
                argPending.chainId, argPending.actorId, player->GetFormID(), argPending.nativeHandle, player->GetHandle().native_handle()});
            if (granted == ActorApproach::Grant::Rejected) {
                {
                    std::lock_guard lock(mutex);
                    if (running && running->token == argPending.token) {
                        running.reset();
                    }
                }
                finish(argPending, "movement_held", false);
                return;
            }
        }
        if (Papyrus::takeHeldItemFromPlayer(npc, player, argPending.token)) {
            spdlog::info("take_held_item_started message_id={} npc={:08X} item={:08X} walk={}", argPending.messageId, argPending.actorId,
                argPending.itemId, gap > WALK_DISTANCE);
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (running && running->token == argPending.token) {
                running.reset();
            }
        }
        releaseToken(argPending.actorId, argPending.token);
        finish(argPending, "helper_unavailable", false);
    }

    void TakeHeldItem::take(Pending argPending, bool argAfterRelease) {
        // Game thread. Every capture is read again. The grab ends only for this exact reference.
        if (!LoadEpoch::matches(argPending.session)) {
            finish(argPending, "load", false);
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        std::uint32_t handle = 0;
        const auto opened = npc ? gate(*npc, argPending.session, argPending.characterId, handle) : std::nullopt;
        if (!opened || handle != argPending.nativeHandle || !player || !player->Is3DLoaded()) {
            finish(argPending, "actors_unavailable", false);
            return;
        }
        const float gap = ActorApproach::distance(npc, player);
        if (gap < 0.0f || gap > TAKE_DISTANCE) {
            finish(argPending, "out_of_reach", false);
            return;
        }
        auto* item = liveItem(argPending.itemId, argPending.itemHandle, argPending.baseId);
        auto* base = item ? item->GetBaseObject() : nullptr;
        if (!item || !base) {
            finish(argPending, "item_absent", false);
            return;
        }
        const auto before = carried(*npc, base);
        const auto count = std::max<std::int32_t>(1, item->extraList.GetCount());
        if (!before) {
            finish(argPending, "unobservable", false);
            return;
        }
        // VR: HIGGS owns an object in the player's hand, and no call here may take it out. The NPC waits for the
        // hand to let go (onPlayerUpdate); after that wait an item still held ends the take.
        if (REL::Module::IsVR() && PlayerGrab::holds(item)) {
            if (argAfterRelease) {
                finish(argPending, "still_held", false);
                return;
            }
            const auto hands = PlayerGrab::heldRefs();
            VrHaptics::play(VrHaptics::Cue::RELEASE, hands[0].get() == item ? VrHaptics::Hand::RIGHT : VrHaptics::Hand::LEFT);
            RE::SendHUDMessage::ShowHUDMessage(std::format("Let go of {} for {}.", argPending.itemName, argPending.npcName).c_str(), nullptr, false);
            spdlog::info("take_held_item_waiting_release message_id={} item={:08X}", argPending.messageId, argPending.itemId);
            std::optional<Pending> replaced;
            {
                std::lock_guard lock(mutex);
                replaced = std::move(releaseWait);
                releaseWait = std::move(argPending);
                releaseDeadline = std::chrono::steady_clock::now() + RELEASE_WAIT;
                waitingForRelease = true;
            }
            if (replaced) {
                finish(*replaced, "replaced", false);
            }
            return;
        }
        // EndGrabObject is compiled out of a VR-enabled CommonLib build; this is what it does on SE/AE.
        // That build also empties PLAYER_RUNTIME_DATA, so grabType is read by offset as PlayerGrab::grabKeyRef does.
        // Skyrim 1.7.99 moved the whole block 8 bytes later, so grabType is at 0xAF4 / 0xAFC / 0xB04 by runtime.
        // VR never gets here with the item held: it waited above, and the grab key holds nothing there.
        if (!REL::Module::IsVR() && PlayerGrab::grabKeyRef().get() == item) {
            constexpr REL::Version RUNTIME_SSE_1_7_99(1, 7, 99, 0);
            const auto version = REL::Module::get().version();
            std::ptrdiff_t grabTypeOffset = 0xAF4;
            if (version >= RUNTIME_SSE_1_7_99) {
                grabTypeOffset = 0xB04;
            } else if (version >= SKSE::RUNTIME_SSE_1_6_629) {
                grabTypeOffset = 0xAFC;
            }
            const auto grabType = REL::RelocateMember<SKSE::stl::enumeration<RE::PlayerCharacter::GrabbingType, std::uint32_t>>(
                player, grabTypeOffset);
            if (grabType == RE::PlayerCharacter::GrabbingType::kNormal) {
                player->DestroyMouseSprings();
            }
        }
        // This world reference is a handoff, already recorded by reportGiven on success.
        ActionEvents::claimPickup(argPending.actorId, argPending.baseId, argPending.itemHandle, argPending.session.localEpoch);
        npc->PickUpObject(item, count, false, true);
        auto* npcAfter = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        const auto after = npcAfter == npc ? carried(*npc, base) : std::nullopt;
        if (!after || *after <= *before) {
            finish(argPending, "not_observed", false);
            return;
        }
        // The history says who has the item now, so the NPC does not ask for it, or accept it, again.
        ItemEvents::reportGiven(*npc, argPending.baseId, argPending.itemName, count);
        {
            std::lock_guard lock(mutex);
            justTookActor = argPending.actorId;
            justTookAt = std::chrono::steady_clock::now();
        }
        ActionEvents::pollGrabs(argPending.itemId);
        finish(argPending, "item_transferred", true);
    }

    bool TakeHeldItem::isCurrent(RE::Actor* argActor, const std::string& argToken) {
        // The helper's wait and its animation stop once the line, the connection or the load moved on.
        if (!argActor || argToken.empty()) {
            return false;
        }
        const auto connection = ServerHandshake::get().takeHeldItemGeneration();
        std::lock_guard lock(mutex);
        return running && running->token == argToken && running->actorId == argActor->GetFormID() && running->chainId == activeChain &&
            running->connection == connection && LoadEpoch::matches(running->session);
    }

    void TakeHeldItem::onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason) {
        // Game thread. "arrived" is not trusted alone: take() measures again before anything moves.
        if (!ActorCondition::onMainThread() || !knownReason(argReason) || argToken.empty()) {
            spdlog::info("take_held_item_result_ignored reason=unrecognized");
            return;
        }
        std::optional<Pending> ended;
        bool superseded = false;
        const auto connection = ServerHandshake::get().takeHeldItemGeneration();
        {
            std::lock_guard lock(mutex);
            if (!running || running->token != argToken) {
                spdlog::info("take_held_item_result_ignored reason=no_take");
                return;
            }
            if ((!argNpc && argReason != "actors_unavailable") ||
                (argNpc && (running->actorId != argNpc->GetFormID() || running->nativeHandle != argNpc->GetHandle().native_handle()))) {
                spdlog::info("take_held_item_result_ignored message_id={} reason=actor", running->messageId);
                return;
            }
            superseded = activeChain != running->chainId || activeConnection != running->connection || connection != running->connection;
            ended = std::move(running);
            running.reset();
        }
        releaseToken(ended->actorId, ended->token);
        if (superseded) {
            finish(*ended, "superseded", false);
            return;
        }
        if (argReason != "arrived") {
            finish(*ended, argReason.c_str(), false);
            return;
        }
        take(std::move(*ended));
    }

    void TakeHeldItem::onActorLost(RE::FormID argActorId) {
        // Combat or death ends the take. The caller clears an offset this plugin still owns.
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            if (running && running->actorId == argActorId) {
                ended = std::move(running);
                running.reset();
            } else if (releaseWait && releaseWait->actorId == argActorId) {
                ended = std::move(releaseWait);
                releaseWait.reset();
                waitingForRelease = false;
            }
        }
        if (ended) {
            finish(*ended, "interrupted", false);
        }
    }

    bool TakeHeldItem::consumeJustTook(RE::FormID argActorId) {
        // A line to another NPC leaves the mark for the one that took the item.
        std::lock_guard lock(mutex);
        if (justTookActor == 0 || justTookActor != argActorId) {
            return false;
        }
        justTookActor = 0;
        return std::chrono::steady_clock::now() - justTookAt <= JUST_TOOK;
    }

    void TakeHeldItem::clear() {
        // A load drops the offer locally and does not clear an offset on the actors of the new game.
        std::optional<Pending> dropped;
        std::optional<Pending> waited;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            justTookActor = 0;
            activeChain.clear();
            activeConnection.reset();
            dropped = std::move(running);
            running.reset();
            waited = std::move(releaseWait);
            releaseWait.reset();
            waitingForRelease = false;
        }
        if (dropped) {
            finish(*dropped, "load", false);
        }
        if (waited) {
            finish(*waited, "load", false);
        }
    }

    void TakeHeldItem::onPlayerUpdate() {
        // VR only in practice: releaseWait is filled only there. The atomic keeps the idle cost to one read.
        if (!waitingForRelease.load(std::memory_order_relaxed) || !ActorCondition::onMainThread()) {
            return;
        }
        std::optional<Pending> due;
        bool expired = false;
        {
            std::lock_guard lock(mutex);
            if (!releaseWait) {
                waitingForRelease = false;
                return;
            }
            expired = std::chrono::steady_clock::now() >= releaseDeadline;
            auto* item = RE::TESForm::LookupByID<RE::TESObjectREFR>(releaseWait->itemId);
            if (!expired && item && PlayerGrab::holds(item)) {
                return;
            }
            due = std::move(releaseWait);
            releaseWait.reset();
            waitingForRelease = false;
        }
        // Let go (or gone): take() reads everything again. Still held at the deadline: take() ends it as still_held.
        take(std::move(*due), true);
    }
}
