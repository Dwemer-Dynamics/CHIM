// Consume. The donor command in CHIM Plugin/Commands.cpp calls Actor::DrinkPotion once for a food,
// drink or non-poison potion, then shows a notification and refreshes that NPC's inventory. CHIM
// keeps the drink on the game thread. The next listener_inventory read is the fresh inventory.
// The donor IdlePickup is not requested: that feedback returns before playing it when a scene is
// open, and this action is a dialogue action. A drink (wine, ale, mead) plays the stock drink idle,
// seated or standing. A base split over several extra lists is one drink: one copy is picked. Effects of the potion are logged as not observed.

#include "features/dialogue/ConsumeItem.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ActionEvents.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/DrinkAnimation.h"
#include "ui/ChatView.h"

#include <spdlog/spdlog.h>

#include <string>
#include <utility>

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

        // File names in the server's inventory snapshot use lower-case ASCII.
        std::string inventoryPlugin(std::string argPlugin) {
            for (auto& character : argPlugin) {
                if (character >= 'A' && character <= 'Z') {
                    character = static_cast<char>(character + ('a' - 'A'));
                }
            }
            return argPlugin;
        }

        // How many distinct extra lists this stack carries. Logged facts only: any of them is the same drink.
        std::size_t extraLists(const RE::InventoryEntryData& argEntry) {
            std::size_t lists = 0;
            if (!argEntry.extraLists) {
                return 0;
            }
            for (const auto& extra : *argEntry.extraLists) {
                if (extra) {
                    ++lists;
                }
            }
            return lists;
        }

        // The name the notification uses. The entry's display name wins when the engine has one.
        std::string stackName(const RE::TESBoundObject& argObject, RE::InventoryEntryData* argEntry) {
            if (argEntry) {
                const auto* display = argEntry->GetDisplayName();
                if (display && *display) {
                    return Text::from(display);
                }
            }
            return Text::from(argObject.GetName());
        }

        // One matching row while argInventory is still alive. extra is used only before that map dies.
        struct Match {
            ConsumeSelection::LiveFacts facts;
            RE::AlchemyItem* alchemy = nullptr;
            RE::ExtraDataList* extra = nullptr;
            std::string name;
        };

        template <typename TInventory>
        Match matchStack(const TInventory& argInventory, const std::string& argRid, const std::string& argPlugin) {
            Match match;
            for (const auto& [object, data] : argInventory) {
                const auto& [count, entry] = data;
                if (!object || count <= 0 || !entry) {
                    continue;
                }
                const auto formId = object->GetFormID();
                if (ReferenceResolver::toRid(formId) != argRid || inventoryPlugin(ReferenceResolver::owningPlugin(formId)) != argPlugin) {
                    continue;
                }
                if (match.facts.found) {
                    match.facts.multipleEntries = true;
                    match.alchemy = nullptr;
                    match.extra = nullptr;
                    continue;
                }
                match.facts.found = true;
                match.facts.count = count;
                match.facts.pluginMatches = true;
                match.facts.deleted = object->IsDeleted() || object->IsIgnored();
                // Only a base that is itself a leveled list is not a drink. A real bottle the NPC got from a leveled
                // list of its base container (ExtraLeveledItem, entry->IsLeveled()) is the same drink as any other.
                match.facts.leveled = object->Is(RE::FormType::LeveledItem);
                match.facts.quest = entry->IsQuestObject();
                match.facts.extraLists = extraLists(*entry);
                match.name = stackName(*object, entry.get());
                match.alchemy = object->As<RE::AlchemyItem>();
                if (match.alchemy) {
                    match.facts.poison = match.alchemy->IsPoison();
                    match.facts.food = match.alchemy->IsFood();
                    match.facts.medicine = match.alchemy->IsMedicine();
                }
                if (entry->extraLists) {
                    for (const auto& extra : *entry->extraLists) {
                        if (extra) {
                            match.facts.decoratedCount += extra->GetCount();
                        }
                    }
                }
                // Copies with and without extra data are the same base: one is picked, plain ones first.
                match.extra = DrinkAnimation::pickStack(*entry, count);
            }
            return match;
        }

        // Game thread. The count of that same base, or nothing when the stack is gone.
        // readable is false when the row is no longer one stack.
        struct Recount {
            bool readable = false;
            std::optional<std::int32_t> count;
        };

        Recount recount(RE::Actor& argActor, const std::string& argRid, const std::string& argPlugin) {
            const auto wanted = ReferenceResolver::parseRid(argRid);
            if (!wanted) {
                return {};
            }
            const auto inventory = argActor.GetInventory([id = *wanted](RE::TESBoundObject& argObject) { return argObject.GetFormID() == id; });
            const auto match = matchStack(inventory, argRid, argPlugin);
            if (!match.facts.found) {
                return {true, std::nullopt};
            }
            if (match.facts.multipleEntries || match.facts.leveled || !match.facts.pluginMatches) {
                return {};
            }
            return {true, match.facts.count};
        }
    }

    std::string ConsumeItem::noticeFor(RE::Actor& argActor, const std::string& argItem) {
        // The donor HUD line. Empty when either name is missing, so a blank notice is not shown.
        const auto actorName = Text::from(argActor.GetDisplayFullName());
        if (actorName.empty() || argItem.empty()) {
            return {};
        }
        return "[CHIM] " + actorName + " consumes " + argItem + ".";
    }

    void ConsumeItem::showNotice(const std::string& argNotice) {
        if (argNotice.empty()) {
            return;
        }
        RE::SendHUDMessage::ShowHUDMessage(argNotice.c_str(), nullptr, false);
        if (ChatView::isVisible()) {
            ChatView::addLine({}, argNotice, "system");
        }
    }

    ConsumeItem& ConsumeItem::get() {
        // One instance for the process. The offer is not saved.
        static ConsumeItem instance;
        return instance;
    }

    std::optional<ConsumeItem::Gate> ConsumeItem::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
        Block& argBlock) {
        // Game thread. The actor has to be this load's managed answering actor, still loaded and alive.
        argBlock = Block::Unavailable;
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
            argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle) || (argCharacterId != 0 && agent->characterId != argCharacterId)) {
            return std::nullopt;
        }
        argBlock = Block::Ineligible;
        if (argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive) {
            return std::nullopt;
        }
        return Gate{agent->characterId, handle};
    }

    bool ConsumeItem::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        const nlohmann::json& argInventory) {
        // The flag is recorded only for the actor this line is speaking to, with that line's bases.
        if (!ConsumeSelection::offerEnabled(true, argInventory.is_object(), true, argInventory) || argChainId.empty() || argConnection == 0) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        Offer offer;
        offer.fence.session = argSession;
        offer.fence.chainId = argChainId;
        offer.fence.ownerRid = ReferenceResolver::toRid(argActor.GetFormID());
        offer.fence.characterId = opened->characterId;
        offer.fence.connection = argConnection;
        offer.fence.identities = ConsumeSelection::identitiesFrom(argInventory);
        offer.actorId = argActor.GetFormID();
        offer.nativeHandle = opened->nativeHandle;
        std::lock_guard lock(mutex);
        capturedOffer = std::move(offer);
        return true;
    }

    void ConsumeItem::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->fence.chainId == argChainId &&
            capturedOffer->fence.connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
    }

    void ConsumeItem::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->fence.chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void ConsumeItem::finish(std::int64_t argMessageId, RE::FormID argActorId, ConsumeSelection::ReportPlan argPlan,
        std::optional<ActionReceipt> argReceipt, const std::string& argNotice) {
        // Applied is the only drink that shows the donor notification. A load drops the receipt.
        if (!argPlan.reason || argPlan.route == ConsumeSelection::ReportRoute::None) {
            return;
        }
        if (argPlan.route == ConsumeSelection::ReportRoute::Applied) {
            if (!argNotice.empty()) {
                showNotice(argNotice);
                spdlog::info("consume_hud message_id={} npc={:08X} chat_open={}", argMessageId, argActorId, ChatView::isVisible());
            }
            spdlog::info("consume_observed message_id={} npc={:08X}", argMessageId, argActorId);
            spdlog::info("consume_effects_unobserved message_id={} effects={}", argMessageId, ConsumeSelection::UNOBSERVED_EFFECTS);
            spdlog::info("consume_inventory_refresh message_id={} path=listener_inventory", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::APPLIED, argPlan.reason);
            }
            return;
        }
        spdlog::info("consume_rejected message_id={} reason={}", argMessageId, argPlan.reason);
        if (!argReceipt) {
            return;
        }
        if (argPlan.route == ConsumeSelection::ReportRoute::Discard) {
            ActionReceipts::get().discard(*argReceipt);
            return;
        }
        if (argPlan.route == ConsumeSelection::ReportRoute::Failed) {
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::FAILED, argPlan.reason);
            return;
        }
        if (argPlan.route == ConsumeSelection::ReportRoute::Cancelled) {
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, argPlan.reason);
            return;
        }
        if (argPlan.route == ConsumeSelection::ReportRoute::Unknown) {
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::UNKNOWN, argPlan.reason);
            return;
        }
        ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, argPlan.reason);
    }

    void ConsumeItem::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor, the chain and one base the direct line captured.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto consume = result.find(RESULT_FIELD);
        ConsumeSelection::ActionView action;
        action.messageId = argMessageId;
        action.session = argSession;
        action.requestId = text(argPayload, "origin_request_id");
        action.chainId = text(argPayload, "chain_id");
        action.ownerRid = text(result, "owner_rid");
        action.characterId = integer(result, "character_id").value_or(0);
        action.consume = consume != result.end() ? *consume : nlohmann::json(nullptr);
        const auto connection = ServerHandshake::get().consumeGeneration();
        std::optional<Pending> ready;
        ConsumeSelection::Decision decision;
        {
            std::lock_guard lock(mutex);
            const ConsumeSelection::Fence* fence = capturedOffer ? &capturedOffer->fence : nullptr;
            decision = ConsumeSelection::decide(fence, activeChain, activeConnection, connection, action);
            if (decision.kind == ConsumeSelection::DecisionKind::Ready && capturedOffer) {
                capturedOffer->fence.acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, action.chainId, capturedOffer->fence.ownerRid, decision.baseRid, decision.basePlugin,
                    decision.count, capturedOffer->actorId, capturedOffer->nativeHandle, capturedOffer->fence.characterId, capturedOffer->fence.connection,
                    false, std::move(argReceipt)};
            }
        }
        if (decision.kind == ConsumeSelection::DecisionKind::Replay) {
            spdlog::info("consume_replay message_id={}", argMessageId);
            return;
        }
        if (!ready) {
            finish(argMessageId, 0, ConsumeSelection::reportDecision(decision.kind), std::move(argReceipt), {});
            return;
        }
        schedule(std::move(*ready));
    }

    void ConsumeItem::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before the call.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            finish(argPending.messageId, argPending.actorId, {ConsumeSelection::ReportRoute::Failed, "helper_unavailable"},
                std::move(argPending.receipt), {});
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void ConsumeItem::request(Pending argPending) {
        // Game thread. The actor, load, chain, generation and stack are read again before the one call.
        if (!LoadEpoch::matches(argPending.session)) {
            finish(argPending.messageId, argPending.actorId, ConsumeSelection::reportLoad(), std::move(argPending.receipt), {});
            return;
        }
        if (!ActorCondition::onMainThread()) {
            finish(argPending.messageId, argPending.actorId, {ConsumeSelection::ReportRoute::Refused, "actors_unavailable"},
                std::move(argPending.receipt), {});
            return;
        }
        const auto connection = ServerHandshake::get().consumeGeneration();
        bool current = false;
        {
            std::lock_guard lock(mutex);
            const ConsumeSelection::Fence* fence = capturedOffer ? &capturedOffer->fence : nullptr;
            current = ConsumeSelection::stillBound(fence, activeChain, activeConnection, connection, argPending.session, argPending.chainId,
                argPending.connection, argPending.messageId, argPending.characterId, argPending.ownerRid);
            if (current) {
                pending = argPending;
            }
        }
        if (!current) {
            finish(argPending.messageId, argPending.actorId, {ConsumeSelection::ReportRoute::Cancelled, "superseded"}, std::move(argPending.receipt), {});
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle) {
            std::optional<ActionReceipt> receipt;
            {
                std::lock_guard lock(mutex);
                if (pending && pending->messageId == argPending.messageId && !pending->issued) {
                    receipt = std::move(pending->receipt);
                    pending.reset();
                }
            }
            finish(argPending.messageId, argPending.actorId, {ConsumeSelection::ReportRoute::Refused, "actors_unavailable"}, std::move(receipt), {});
            return;
        }
        Block block = Block::Unavailable;
        if (!gate(*actor, argPending.session, argPending.characterId, block)) {
            std::optional<ActionReceipt> receipt;
            {
                std::lock_guard lock(mutex);
                if (pending && pending->messageId == argPending.messageId && !pending->issued) {
                    receipt = std::move(pending->receipt);
                    pending.reset();
                }
            }
            const char* reason = block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable";
            finish(argPending.messageId, argPending.actorId, {ConsumeSelection::ReportRoute::Refused, reason}, std::move(receipt), {});
            return;
        }

        const auto wanted = ReferenceResolver::parseRid(argPending.baseRid);
        ConsumeSelection::Kind kind = ConsumeSelection::Kind::Absent;
        bool called = false;
        bool accepted = false;
        RE::AlchemyItem* drunkItem = nullptr;
        std::int32_t before = 0;
        std::string itemName;
        std::string notice;
        if (wanted) {
            const auto inventory = actor->GetInventory([id = *wanted](RE::TESBoundObject& argObject) { return argObject.GetFormID() == id; });
            const auto match = matchStack(inventory, argPending.baseRid, argPending.basePlugin);
            kind = ConsumeSelection::classify(match.facts, argPending.count);
            if (kind == ConsumeSelection::Kind::Ok && match.alchemy) {
                bool still = false;
                {
                    std::lock_guard lock(mutex);
                    const auto live = ServerHandshake::get().consumeGeneration();
                    const ConsumeSelection::Fence* fence = capturedOffer ? &capturedOffer->fence : nullptr;
                    still = pending && pending->messageId == argPending.messageId && !pending->issued &&
                        ConsumeSelection::stillBound(fence, activeChain, activeConnection, live, argPending.session, argPending.chainId,
                            argPending.connection, argPending.messageId, argPending.characterId, argPending.ownerRid) &&
                        LoadEpoch::matches(argPending.session);
                    if (still) {
                        pending->issued = true;
                    }
                }
                if (still) {
                    before = match.facts.count;
                    itemName = match.name;
                    notice = noticeFor(*actor, itemName);
                    spdlog::info("consume_requested message_id={} npc={:08X} base={} plugin={}", argPending.messageId, argPending.actorId,
                        argPending.baseRid, argPending.basePlugin);
                    accepted = actor->DrinkPotion(match.alchemy, match.extra);
                    drunkItem = match.alchemy;
                    called = true;
                }
            }
        }
        if (!called) {
            std::optional<ActionReceipt> receipt;
            bool owned = false;
            {
                std::lock_guard lock(mutex);
                if (pending && pending->messageId == argPending.messageId && !pending->issued) {
                    receipt = std::move(pending->receipt);
                    pending.reset();
                    owned = true;
                }
            }
            if (!owned) {
                return;
            }
            if (!LoadEpoch::matches(argPending.session)) {
                finish(argPending.messageId, argPending.actorId, ConsumeSelection::reportLoad(), std::move(receipt), {});
                return;
            }
            auto plan = ConsumeSelection::reportKind(kind);
            if (kind == ConsumeSelection::Kind::Ok) {
                plan = {ConsumeSelection::ReportRoute::Cancelled, "superseded"};
            }
            finish(argPending.messageId, argPending.actorId, plan, std::move(receipt), {});
            return;
        }

        std::optional<ActionReceipt> receipt;
        bool owned = false;
        {
            std::lock_guard lock(mutex);
            if (pending && pending->messageId == argPending.messageId && pending->issued) {
                receipt = std::move(pending->receipt);
                pending.reset();
                owned = true;
            }
        }
        if (!owned) {
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            finish(argPending.messageId, argPending.actorId, ConsumeSelection::reportLoad(), std::move(receipt), {});
            return;
        }
        const auto after = recount(*actor, argPending.baseRid, argPending.basePlugin);
        if (!after.readable) {
            finish(argPending.messageId, argPending.actorId, {ConsumeSelection::ReportRoute::Unknown, "unobservable"}, std::move(receipt), {});
            return;
        }
        const auto proof = ConsumeSelection::prove(accepted, before, after.count);
        if (proof == ConsumeSelection::Proof::Applied) {
            // A proven drink is also the NPC's own consume_item, which the server reads for its drunk state.
            ActionEvents::onNpcConsumed(actor, drunkItem);
            // A drink (not food or a potion) is shown: the seated or the standing drink idle, ended on a timer.
            if (drunkItem && DrinkAnimation::isDrink(*drunkItem)) {
                DrinkAnimation::get().play(*actor);
            }
        }
        finish(argPending.messageId, argPending.actorId, ConsumeSelection::reportProof(proof), std::move(receipt), notice);
    }

    void ConsumeItem::onActorLost(RE::FormID argActorId) {
        // A drink already handed to the engine is proved by the recount, not cancelled here.
        std::optional<ActionReceipt> receipt;
        std::int64_t messageId = 0;
        {
            std::lock_guard lock(mutex);
            if (!pending || pending->issued || pending->actorId != argActorId) {
                return;
            }
            messageId = pending->messageId;
            receipt = std::move(pending->receipt);
            pending.reset();
        }
        finish(messageId, argActorId, {ConsumeSelection::ReportRoute::Unknown, "actor_lost"}, std::move(receipt), {});
    }

    void ConsumeItem::clear() {
        // Local only. A drink that was not proved is not posted after the load.
        std::optional<ActionReceipt> receipt;
        std::int64_t messageId = 0;
        RE::FormID actorId = 0;
        {
            std::lock_guard lock(mutex);
            activeChain.clear();
            activeConnection.reset();
            capturedOffer.reset();
            if (!pending) {
                return;
            }
            messageId = pending->messageId;
            actorId = pending->actorId;
            receipt = std::move(pending->receipt);
            pending.reset();
        }
        finish(messageId, actorId, ConsumeSelection::reportLoad(), std::move(receipt), {});
    }
}
