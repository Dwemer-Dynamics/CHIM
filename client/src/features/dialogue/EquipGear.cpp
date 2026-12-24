// Equip gear. CHIM_Helpers.EquipOwnedItem calls beginEquipGear and, only when that returns true,
// calls Actor.EquipItem(item, true, true) next: abPreventRemoval true and abSilent true, the donor
// SkyrimCommandBuilder EquipItem used by HerikaServer 015c076e EquipGear. The native SDK's
// ActorEquipManager::EquipObject takes no prevent-removal argument, so that SDK call cannot express
// the donor request and is not used. The stack has to be the one listener_inventory identified,
// still owned, and uniquely eligible at begin. applied is only a worn read after that call returns.
// An uncertain result is not requested again. An action may name several pieces of one outfit: they go
// through that same path one after another, and only the first one holds the receipt.

#include "features/dialogue/EquipGear.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <limits>
#include <string_view>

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

        // True for the eight-digit uppercase rid listener_inventory attaches as base_rid.
        bool canonicalRid(std::string_view argText) {
            if (argText.size() != 8) {
                return false;
            }
            for (const unsigned char character : argText) {
                const bool hex = (character >= '0' && character <= '9') || (character >= 'A' && character <= 'F');
                if (!hex) {
                    return false;
                }
            }
            return true;
        }

        // The refusal code for a base that must not be equipped. No Papyrus call uses these.
        const char* itemReason(EquipGear::ItemBlock argBlock) {
            switch (argBlock) {
                case EquipGear::ItemBlock::Ambiguous:
                    return "ambiguous_stack";
                case EquipGear::ItemBlock::Unequippable:
                    return "item_unequippable";
                case EquipGear::ItemBlock::Quest:
                    return "quest_item";
                case EquipGear::ItemBlock::Unverified:
                    return "item_unverified";
                case EquipGear::ItemBlock::Absent:
                    return "item_absent";
            }
            return "item_absent";
        }

        // True when the form is worn or is the equipped object in either hand, or the current ammo.
        // InventoryEntryData has IsWorn and no IsEquipped; the hand and ammo reads are that check.
        bool wornProof(RE::Actor& argActor, RE::TESBoundObject& argObject, RE::InventoryEntryData* argEntry) {
            if (argEntry && argEntry->IsWorn()) {
                return true;
            }
            if (argActor.GetEquippedObject(false) == &argObject || argActor.GetEquippedObject(true) == &argObject) {
                return true;
            }
            const auto* left = argActor.GetEquippedEntryData(false);
            const auto* right = argActor.GetEquippedEntryData(true);
            if ((left && left->object == &argObject && left->IsWorn()) || (right && right->object == &argObject && right->IsWorn())) {
                return true;
            }
            const auto* ammo = argObject.As<RE::TESAmmo>();
            return ammo && argActor.GetCurrentAmmo() == ammo;
        }

        // True when EquipItem on this form is a worn change this plugin can check, not a use or a guess.
        // Ok means the form may be equipped. Every other value is a refusal.
        EquipGear::ItemBlock eligibility(const RE::TESBoundObject& argObject) {
            if (argObject.IsDeleted() || argObject.IsIgnored() || argObject.Is(RE::FormType::LeveledItem)) {
                return EquipGear::ItemBlock::Unverified;
            }
            if (const auto* weapon = argObject.As<RE::TESObjectWEAP>()) {
                return weapon->GetPlayable() ? EquipGear::ItemBlock::Ok : EquipGear::ItemBlock::Unequippable;
            }
            if (const auto* armor = argObject.As<RE::TESObjectARMO>()) {
                if (!armor->GetPlayable() || armor->GetSlotMask() == RE::BGSBipedObjectForm::BipedObjectSlot::kNone) {
                    return EquipGear::ItemBlock::Unequippable;
                }
                return EquipGear::ItemBlock::Ok;
            }
            if (const auto* ammo = argObject.As<RE::TESAmmo>()) {
                return ammo->GetPlayable() ? EquipGear::ItemBlock::Ok : EquipGear::ItemBlock::Unequippable;
            }
            if (const auto* light = argObject.As<RE::TESObjectLIGH>()) {
                return light->CanBeCarried() ? EquipGear::ItemBlock::Ok : EquipGear::ItemBlock::Unverified;
            }
            return EquipGear::ItemBlock::Unverified;
        }

        // The live stack whose base rid and plugin are exactly the snapshot identity, when it is one stack.
        // All copies of one base are one equip target: EquipItem takes the base form and equips one of them. The
        // copies may hold different extra lists, such as one from the outfit and one that was given, and wearing
        // one of them splits it off into a list of its own. The live count must still equal the snapshot count.
        // worn is read before GetInventory releases the entry. The object pointer is the base form.
        struct LiveStack {
            RE::TESBoundObject* object = nullptr;
            RE::FormID formId = 0;
            std::int32_t count = 0;
            bool worn = false;
        };

        // Game thread. Reads argActor's inventory once. Absent, ambiguous, quest, unequippable and
        // unverified return nothing and set argBlock. A passing stack is the only match.
        std::optional<LiveStack> matchStack(RE::Actor& argActor, const std::string& argRid, const std::string& argPlugin,
            std::int32_t argCount, EquipGear::ItemBlock& argBlock) {
            argBlock = EquipGear::ItemBlock::Absent;
            const auto formIdWanted = ReferenceResolver::parseRid(argRid);
            if (!canonicalRid(argRid) || !formIdWanted || *formIdWanted == 0 || argPlugin.empty() || argCount < 1) {
                argBlock = EquipGear::ItemBlock::Ambiguous;
                return std::nullopt;
            }
            std::optional<LiveStack> found;
            const auto inventory = argActor.GetInventory([id = *formIdWanted](RE::TESBoundObject& argObject) {
                return argObject.GetFormID() == id;
            });
            for (const auto& [object, data] : inventory) {
                const auto& [count, entry] = data;
                if (!object || count <= 0 || !entry) {
                    continue;
                }
                const auto formId = object->GetFormID();
                if (ReferenceResolver::toRid(formId) != argRid || inventoryPlugin(ReferenceResolver::owningPlugin(formId)) != argPlugin) {
                    continue;
                }
                if (found) {
                    argBlock = EquipGear::ItemBlock::Ambiguous;
                    return std::nullopt;
                }
                found = LiveStack{object, formId, count, false};
                found->worn = wornProof(argActor, *object, entry.get());
                if (entry->IsLeveled()) {
                    argBlock = EquipGear::ItemBlock::Ambiguous;
                    return std::nullopt;
                }
                if (entry->IsQuestObject()) {
                    argBlock = EquipGear::ItemBlock::Quest;
                    return std::nullopt;
                }
            }
            if (!found) {
                return std::nullopt;
            }
            if (found->count != argCount) {
                argBlock = EquipGear::ItemBlock::Ambiguous;
                return std::nullopt;
            }
            const auto kind = eligibility(*found->object);
            if (kind != EquipGear::ItemBlock::Ok) {
                argBlock = kind;
                return std::nullopt;
            }
            return found;
        }

    }

    EquipGear& EquipGear::get() {
        // One instance for the process. The offer and the watch are not saved.
        static EquipGear instance(false);
        return instance;
    }

    EquipGear& EquipGear::remover() {
        // Both flags can be on one line without replacing each other's captured inventory.
        static EquipGear instance(true);
        return instance;
    }

    std::optional<std::uint64_t> EquipGear::connectionGeneration() const {
        // Recheck the negotiated action through the last token check.
        auto& server = ServerHandshake::get();
        return removing ? server.removeGearGeneration() : server.equipGearGeneration();
    }

    std::optional<EquipGear::Gate> EquipGear::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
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
        if ((removing && argActor.IsInCombat()) || argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive) {
            return std::nullopt;
        }
        return Gate{agent->characterId, handle};
    }

    bool EquipGear::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        const nlohmann::json& argInventory) {
        // The flag is recorded only for the actor this line is speaking to, with that line's bases.
        if (argChainId.empty() || argConnection == 0 || !argInventory.is_object()) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        std::vector<Identity> identities;
        const auto items = argInventory.find("items");
        if (items != argInventory.end() && items->is_array()) {
            for (const auto& item : *items) {
                if (!item.is_object() || (removing && (!item.contains("wear_slots") || !item.value("equipped", false)))) {
                    continue;
                }
                const auto rid = text(item, "base_rid");
                const auto plugin = inventoryPlugin(text(item, "base_plugin"));
                const auto count = integer(item, "count");
                if (!canonicalRid(rid) || plugin.empty() || plugin.size() > 255 || !count || *count < 1 || *count > std::numeric_limits<std::int32_t>::max()) {
                    continue;
                }
                const auto existing = std::ranges::find_if(identities, [&](const Identity& argIdentity) {
                    return argIdentity.baseRid == rid && argIdentity.basePlugin == plugin;
                });
                if (existing != identities.end()) {
                    existing->ambiguous = true;
                    continue;
                }
                identities.push_back(Identity{rid, plugin, static_cast<std::int32_t>(*count), false});
            }
        }
        if (std::ranges::none_of(identities, [](const Identity& argIdentity) { return !argIdentity.ambiguous; })) {
            return false;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, owner, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection,
            std::move(identities), std::nullopt};
        return true;
    }

    void EquipGear::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        Ended expired;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            expired = expireLocked(Clock::now());
        }
        finish(std::move(expired));
    }

    void EquipGear::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void EquipGear::releaseWatchLocked() {
        // The player update reads observing without this mutex, so the flag drops with the watch.
        watch.reset();
        observing.store(false, std::memory_order_relaxed);
        // The next piece of the same outfit starts once this one has ended, worn or not. schedule() only queues a
        // game task, and request() checks the line, the load and the actor again.
        if (!outfit.empty()) {
            auto next = std::move(outfit.front());
            outfit.pop_front();
            schedule(std::move(next));
        }
    }

    EquipGear::Ended EquipGear::expireLocked(Clock::time_point argNow) {
        // A watch past its window, or from a load that is no longer playing, cannot be applied.
        // begin() refreshes the window when it accepts the token, so the call in progress is not
        // taken by an update that runs inside EquipItem before those seconds pass.
        if (!watch) {
            observing.store(false, std::memory_order_relaxed);
            return {};
        }
        if (argNow <= watch->until && LoadEpoch::matches(watch->session)) {
            return {};
        }
        Ended ended;
        ended.taken = true;
        ended.messageId = watch->messageId;
        ended.actorId = watch->actorId;
        ended.reason = LoadEpoch::matches(watch->session) ? "not_observed" : "load";
        ended.receipt = std::move(watch->receipt);
        releaseWatchLocked();
        return ended;
    }

    void EquipGear::labelUnknown(std::int64_t argMessageId, const char* argReason) {
        // Records the missing worn proof locally even when a receipt was not negotiated.
        spdlog::info("{}_unknown message_id={} reason={}", removing ? REMOVE : ACTION, argMessageId, argReason ? argReason : "");
    }

    void EquipGear::finish(Ended argEnded) {
        // Applied requires the requested inventory state. A current unproven outcome is unknown. An old load drops its receipt.
        // A token taken off the game thread is refused. Stale and load keep their own endings.
        if (!argEnded.taken) {
            return;
        }
        if (argEnded.applied) {
            spdlog::info("{}_observed message_id={} npc={:08X}", removing ? REMOVE : ACTION, argEnded.messageId, argEnded.actorId);
            if (argEnded.receipt) {
                ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::APPLIED, argEnded.reason);
            }
            return;
        }
        if (!argEnded.reason) {
            return;
        }
        const auto reason = std::string_view(argEnded.reason);
        // Taken under the lock with the exact unissued token. A later watch is not this refusal.
        if (reason == "not_game_thread") {
            spdlog::info("{}_rejected message_id={} reason=not_game_thread", removing ? REMOVE : ACTION, argEnded.messageId);
            if (argEnded.receipt) {
                ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::REFUSED, argEnded.reason);
            }
            return;
        }
        if (!argEnded.receipt) {
            if (reason != "helper_unavailable" && reason != "superseded") {
                labelUnknown(argEnded.messageId, argEnded.reason);
            }
            return;
        }
        if (reason == "load") {
            labelUnknown(argEnded.messageId, argEnded.reason);
            ActionReceipts::get().discard(*argEnded.receipt);
            return;
        }
        if (reason == "helper_unavailable") {
            ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::FAILED, argEnded.reason);
            return;
        }
        if (reason == "superseded") {
            ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::CANCELLED, argEnded.reason);
            return;
        }
        labelUnknown(argEnded.messageId, argEnded.reason);
        ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::UNKNOWN, argEnded.reason);
    }

    void EquipGear::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor, the chain and one base the direct line captured.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto gear = result.find(removing ? REMOVE : RESULT_FIELD);
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto also = gear != result.end() && gear->is_object() ? gear->find(ALSO_FIELD) : decltype(gear->end()){};
        const bool hasAlso = gear != result.end() && gear->is_object() && also != gear->end();
        const bool gearObject = gear != result.end() && gear->is_object() && gear->size() == (hasAlso ? 3U : 2U) &&
            (!hasAlso || (also->is_array() && !also->empty() && also->size() < MAX_PIECES));
        const auto baseRid = gearObject ? text(*gear, "base_rid") : std::string();
        const auto basePlugin = gearObject ? text(*gear, "base_plugin") : std::string();
        const auto connection = connectionGeneration();
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && canonicalRid(baseRid) &&
            !basePlugin.empty() && basePlugin.size() <= 255;
        if (!bound) {
            spdlog::info("{}_rejected message_id={} reason=binding_mismatch", removing ? REMOVE : ACTION, argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        bool absent = false;
        bool ambiguous = false;
        Ended expired;
        {
            std::lock_guard lock(mutex);
            expired = expireLocked(Clock::now());
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId) {
                mismatch = true;
            } else {
                const auto identity = std::ranges::find_if(capturedOffer->identities, [&](const Identity& argIdentity) {
                    return argIdentity.baseRid == baseRid && argIdentity.basePlugin == basePlugin;
                });
                if (identity == capturedOffer->identities.end()) {
                    absent = true;
                } else if (identity->ambiguous) {
                    ambiguous = true;
                } else {
                    capturedOffer->acceptedMessageId = argMessageId;
                    ready = Pending{argMessageId, argSession, chainId, owner, identity->baseRid, identity->basePlugin, identity->count,
                        capturedOffer->actorId, capturedOffer->nativeHandle, capturedOffer->characterId, capturedOffer->connection, std::move(argReceipt)};
                    // The other pieces wait here. One the line did not offer is left out; the rest still go on.
                    outfit.clear();
                    for (const auto& piece : hasAlso ? *also : nlohmann::json::array()) {
                        const auto pieceRid = text(piece, "base_rid");
                        const auto piecePlugin = text(piece, "base_plugin");
                        const auto known = std::ranges::find_if(capturedOffer->identities, [&](const Identity& argIdentity) {
                            return argIdentity.baseRid == pieceRid && argIdentity.basePlugin == piecePlugin && !argIdentity.ambiguous;
                        });
                        if (known == capturedOffer->identities.end() || pieceRid == baseRid) {
                            spdlog::info("{}_piece_skipped message_id={} base={} reason=item_absent", removing ? REMOVE : ACTION, argMessageId, pieceRid);
                            continue;
                        }
                        auto next = *ready;
                        next.baseRid = known->baseRid;
                        next.basePlugin = known->basePlugin;
                        next.count = known->count;
                        next.receipt.reset();
                        outfit.push_back(std::move(next));
                    }
                }
            }
        }
        finish(std::move(expired));
        if (replay) {
            spdlog::info("{}_replay message_id={}", removing ? REMOVE : ACTION, argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("{}_rejected message_id={} reason=superseded", removing ? REMOVE : ACTION, argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (absent || ambiguous) {
            const char* reason = ambiguous ? "ambiguous_stack" : "item_absent";
            spdlog::info("{}_rejected message_id={} reason={}", removing ? REMOVE : ACTION, argMessageId, reason);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, reason);
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("{}_rejected message_id={} reason=binding_mismatch", removing ? REMOVE : ACTION, argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void EquipGear::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before the call.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("{}_rejected message_id={} reason=helper_unavailable", removing ? REMOVE : ACTION, argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    bool EquipGear::proven(const Watch& argWatch, bool& argLost) {
        // Both modes require the same stack to remain present. Removal also requires it to be unworn.
        argLost = true;
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argWatch.session) || argWatch.formId == 0 || argWatch.baseRid.empty()) {
            return false;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argWatch.actorId);
        if (!actor || actor->GetHandle().native_handle() != argWatch.nativeHandle) {
            return false;
        }
        ItemBlock block = ItemBlock::Absent;
        const auto stack = matchStack(*actor, argWatch.baseRid, argWatch.basePlugin, argWatch.count, block);
        if (!stack || stack->formId != argWatch.formId) {
            return false;
        }
        argLost = false;
        return stack->worn != removing;
    }

    void EquipGear::request(const Pending& argPending) {
        // Game thread. The actor, load, chain, generation and stack are read again before the one call.
        if (!LoadEpoch::matches(argPending.session)) {
            Ended ended;
            ended.taken = true;
            ended.messageId = argPending.messageId;
            ended.reason = "load";
            ended.receipt = argPending.receipt;
            finish(std::move(ended));
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("{}_rejected message_id={} reason=actors_unavailable", removing ? REMOVE : ACTION, argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        const auto connection = connectionGeneration();
        bool reserved = false;
        bool busy = false;
        bool current = false;
        Ended stale;
        {
            std::lock_guard lock(mutex);
            stale = expireLocked(Clock::now());
            current = capturedOffer && capturedOffer->chainId == argPending.chainId && capturedOffer->actorId == argPending.actorId &&
                capturedOffer->characterId == argPending.characterId && capturedOffer->connection == argPending.connection &&
                capturedOffer->session == argPending.session && activeChain == argPending.chainId && connection && activeConnection &&
                *activeConnection == *connection && *connection == argPending.connection;
            busy = watch && watch->messageId != argPending.messageId && Clock::now() <= watch->until && LoadEpoch::matches(watch->session);
            if (current && !busy) {
                Watch created;
                created.messageId = argPending.messageId;
                created.session = argPending.session;
                created.chainId = argPending.chainId;
                created.baseRid = argPending.baseRid;
                created.basePlugin = argPending.basePlugin;
                created.actorId = argPending.actorId;
                created.nativeHandle = argPending.nativeHandle;
                created.characterId = argPending.characterId;
                created.connection = argPending.connection;
                created.count = argPending.count;
                created.receipt = argPending.receipt;
                created.until = Clock::now() + OBSERVATION_WINDOW;
                watch = std::move(created);
                observing.store(true, std::memory_order_relaxed);
                reserved = true;
            }
        }
        finish(std::move(stale));
        if (!current) {
            spdlog::info("{}_rejected message_id={} reason=superseded", removing ? REMOVE : ACTION, argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (busy || !reserved) {
            spdlog::info("{}_rejected message_id={} reason=actor_not_eligible", removing ? REMOVE : ACTION, argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            }
            return;
        }
        // Drops the reserved watch when the actor or stack fails before the helper is queued.
        auto refuse = [&](const char* argReason, ActionReceipts::Outcome argOutcome) {
            reject(argPending.messageId, argReason, argOutcome);
        };
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle) {
            refuse("actors_unavailable", ActionReceipts::Outcome::REFUSED);
            return;
        }
        Block block = Block::Unavailable;
        if (!gate(*actor, argPending.session, argPending.characterId, block)) {
            refuse(block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable", ActionReceipts::Outcome::REFUSED);
            return;
        }
        ItemBlock itemBlock = ItemBlock::Absent;
        const auto stack = matchStack(*actor, argPending.baseRid, argPending.basePlugin, argPending.count, itemBlock);
        if (!stack) {
            refuse(itemReason(itemBlock), ActionReceipts::Outcome::REFUSED);
            return;
        }
        if (stack->worn != removing) {
            refuse(removing ? "not_equipped" : "already_equipped", ActionReceipts::Outcome::REFUSED);
            return;
        }
        const auto token = Uuid::random();
        bool armed = false;
        Ended dropped;
        const auto stillConnection = connectionGeneration();
        {
            std::lock_guard lock(mutex);
            const auto still = capturedOffer && capturedOffer->chainId == argPending.chainId && capturedOffer->connection == argPending.connection &&
                activeChain == argPending.chainId && activeConnection && *activeConnection == argPending.connection && stillConnection &&
                *stillConnection == argPending.connection && watch && watch->messageId == argPending.messageId && !watch->issued &&
                LoadEpoch::matches(argPending.session);
            if (still) {
                watch->formId = stack->formId;
                watch->token = token;
                watch->until = Clock::now() + OBSERVATION_WINDOW;
                armed = true;
            } else if (watch && watch->messageId == argPending.messageId && !watch->issued) {
                dropped.taken = true;
                dropped.messageId = watch->messageId;
                dropped.actorId = watch->actorId;
                dropped.reason = LoadEpoch::matches(argPending.session) ? "superseded" : "load";
                dropped.receipt = std::move(watch->receipt);
                releaseWatchLocked();
            }
        }
        finish(std::move(dropped));
        if (!armed) {
            return;
        }
        if (!Papyrus::equipOwnedItem(actor, stack->object, token, removing)) {
            Ended ended;
            {
                std::lock_guard lock(mutex);
                if (watch && watch->messageId == argPending.messageId && watch->token == token && !watch->returned) {
                    ended.taken = true;
                    ended.messageId = watch->messageId;
                    ended.actorId = watch->actorId;
                    ended.reason = "helper_unavailable";
                    ended.receipt = std::move(watch->receipt);
                    releaseWatchLocked();
                }
            }
            finish(std::move(ended));
        }
    }

    void EquipGear::reject(std::int64_t argMessageId, const char* argReason, ActionReceipts::Outcome argOutcome) {
        // The watch is the only copy that may report. A call that already returned is not refused here.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->messageId != argMessageId || watch->returned) {
                return;
            }
            ended.taken = true;
            ended.messageId = watch->messageId;
            ended.actorId = watch->actorId;
            ended.reason = argReason;
            ended.receipt = std::move(watch->receipt);
            releaseWatchLocked();
        }
        spdlog::info("{}_rejected message_id={} reason={}", removing ? REMOVE : ACTION, ended.messageId, argReason ? argReason : "");
        if (ended.receipt) {
            ActionReceipts::get().report(*ended.receipt, argOutcome, argReason);
        }
    }

    void EquipGear::prove(std::int64_t argMessageId) {
        // Game thread. The call has returned. A stack that is still there in its previous state
        // keeps waiting for the equip event. A different stack is unknown and is not requested again.
        Ended ended;
        bool check = false;
        Watch copy;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
            if (!ended.taken && watch && watch->returned && watch->messageId == argMessageId) {
                copy = *watch;
                check = true;
            }
        }
        finish(std::move(ended));
        if (!check) {
            return;
        }
        bool lost = false;
        const bool observed = proven(copy, lost);
        if (!observed && !lost) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->messageId != argMessageId || watch->token != copy.token || !watch->returned) {
                return;
            }
            Ended settled;
            settled.taken = true;
            settled.applied = observed && !lost;
            settled.messageId = watch->messageId;
            settled.actorId = watch->actorId;
            settled.reason = settled.applied ? (removing ? "gear_removed" : "gear_equipped") : "not_observed";
            settled.receipt = std::move(watch->receipt);
            releaseWatchLocked();
            ended = std::move(settled);
        }
        finish(std::move(ended));
    }

    bool EquipGear::begin(RE::Actor* argNpc, RE::TESForm* argItem, const std::string& argToken) {
        // One token, one acceptance. The helper's next call is EquipItem only when this returns true.
        // Chain, connection, load and the form ids are checked on any thread. The gate and the live stack
        // are read again only on the game thread. A stale line or an old load is unchanged.
        if (argToken.empty()) {
            return false;
        }
        // Papyrus registration does not keep this native on the game thread: some setups run it on a VM thread
        // (seen with bSpeedUpNativeCalls off). request() already read the actor and the live stack on the game
        // thread just before it queued the helper, so off that thread only the state checks and the form ids
        // are compared here, and no engine state is read. Worn proof is still read on the game thread after
        // the helper returns, so applied requires the requested worn state.
        const bool onMain = ActorCondition::onMainThread();
        Watch armed;
        Ended dropped;
        const char* early = nullptr;
        ActionReceipts::Outcome earlyOutcome = ActionReceipts::Outcome::REFUSED;
        std::int64_t earlyId = 0;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->token != argToken || watch->issued || watch->returned) {
                return false;
            }
            dropped = expireLocked(Clock::now());
            if (!dropped.taken && watch && watch->token == argToken && !watch->issued) {
                const auto generation = connectionGeneration();
                const bool bound = LoadEpoch::matches(watch->session) && activeChain == watch->chainId && activeConnection &&
                    *activeConnection == watch->connection && generation && *generation == watch->connection && capturedOffer &&
                    capturedOffer->chainId == watch->chainId && capturedOffer->connection == watch->connection &&
                    capturedOffer->actorId == watch->actorId && capturedOffer->characterId == watch->characterId &&
                    capturedOffer->session == watch->session;
                const bool sameActor = argNpc && argNpc->GetFormID() == watch->actorId &&
                    argNpc->GetHandle().native_handle() == watch->nativeHandle;
                const bool sameItem = argItem && watch->formId != 0 && argItem->GetFormID() == watch->formId;
                if (!bound) {
                    dropped.taken = true;
                    dropped.messageId = watch->messageId;
                    dropped.actorId = watch->actorId;
                    dropped.reason = LoadEpoch::matches(watch->session) ? "superseded" : "load";
                    dropped.receipt = std::move(watch->receipt);
                    releaseWatchLocked();
                } else if (!sameActor || !sameItem) {
                    early = sameActor ? "item_absent" : "actors_unavailable";
                    earlyId = watch->messageId;
                } else {
                    watch->issued = true;
                    watch->until = Clock::now() + OBSERVATION_WINDOW;
                    armed = *watch;
                }
            }
        }
        finish(std::move(dropped));
        if (early) {
            reject(earlyId, early, earlyOutcome);
            return false;
        }
        if (armed.messageId == 0 || armed.token != argToken) {
            return false;
        }
        if (onMain) {
            Block block = Block::Unavailable;
            if (!gate(*argNpc, armed.session, armed.characterId, block)) {
                reject(armed.messageId, block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable", ActionReceipts::Outcome::REFUSED);
                return false;
            }
            ItemBlock itemBlock = ItemBlock::Absent;
            const auto stack = matchStack(*argNpc, armed.baseRid, armed.basePlugin, armed.count, itemBlock);
            if (!stack || stack->formId != armed.formId || static_cast<RE::TESForm*>(stack->object) != argItem) {
                reject(armed.messageId, stack ? "item_absent" : itemReason(itemBlock), ActionReceipts::Outcome::REFUSED);
                return false;
            }
            if (stack->worn != removing) {
                reject(armed.messageId, removing ? "not_equipped" : "already_equipped", ActionReceipts::Outcome::REFUSED);
                return false;
            }
        } else {
            spdlog::info("{}_begin_off_game_thread message_id={} checked_by=request", removing ? REMOVE : ACTION, armed.messageId);
        }
        bool still = false;
        Ended rebound;
        {
            std::lock_guard lock(mutex);
            const auto generation = connectionGeneration();
            still = watch && watch->token == argToken && watch->issued && !watch->returned && watch->messageId == armed.messageId &&
                LoadEpoch::matches(armed.session) && activeChain == armed.chainId && activeConnection &&
                *activeConnection == armed.connection && generation && *generation == armed.connection;
            if (!still && watch && watch->messageId == armed.messageId && watch->token == argToken && !watch->returned) {
                rebound.taken = true;
                rebound.messageId = watch->messageId;
                rebound.actorId = watch->actorId;
                rebound.reason = LoadEpoch::matches(watch->session) ? "superseded" : "load";
                rebound.receipt = std::move(watch->receipt);
                releaseWatchLocked();
            }
        }
        finish(std::move(rebound));
        if (!still) {
            return false;
        }
        spdlog::info("{}_requested message_id={} npc={:08X} base={} plugin={}", removing ? REMOVE : ACTION, armed.messageId, armed.actorId, armed.baseRid,
            armed.basePlugin);
        return true;
    }

    void EquipGear::note(RE::Actor* argNpc, RE::TESForm* argItem, const std::string& argToken) {
        // Qualified thread. EquipItem has returned. Events that fired before this are not proof.
        // An unqualified call leaves the watch. A window that has already ended is the existing expiry,
        // not a longer wait and not worn proof. Papyrus queues one hop, and this return is not worn proof.
        if (argToken.empty() || !ActorCondition::onMainThread()) {
            if (!argToken.empty()) {
                spdlog::warn("{}_note_refused reason=not_game_thread", removing ? REMOVE : ACTION);
            }
            return;
        }
        Ended ended;
        std::int64_t messageId = 0;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->token != argToken || !watch->issued || watch->returned) {
                return;
            }
            const bool readable = argNpc && argItem && LoadEpoch::matches(watch->session) &&
                argNpc->GetFormID() == watch->actorId && argNpc->GetHandle().native_handle() == watch->nativeHandle &&
                argItem->GetFormID() == watch->formId;
            if (!readable) {
                ended.taken = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.reason = LoadEpoch::matches(watch->session) ? "unobservable" : "load";
                ended.receipt = std::move(watch->receipt);
                releaseWatchLocked();
            } else {
                // Same ending as the player update: a closed window is not_observed or load, and is not moved forward.
                ended = expireLocked(Clock::now());
                if (!ended.taken && watch && watch->token == argToken && watch->issued && !watch->returned) {
                    watch->returned = true;
                    watch->until = Clock::now() + OBSERVATION_WINDOW;
                    messageId = watch->messageId;
                }
            }
        }
        finish(std::move(ended));
        if (messageId != 0) {
            prove(messageId);
        }
    }

    void EquipGear::onPlayerUpdate() {
        // Idle cost is the atomic. The lock is taken only while an equip watch exists.
        if (!observing.load(std::memory_order_relaxed) || !ActorCondition::onMainThread()) {
            return;
        }
        Ended ended;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
        }
        finish(std::move(ended));
    }

    void EquipGear::onEquipEvent(RE::FormID argActorId, std::uint32_t argNativeHandle, RE::FormID argBaseId, bool argEquipped) {
        // Game thread. An equip before note(), or of another actor or base, does not settle this request.
        if (argEquipped == removing || !ActorCondition::onMainThread() || argBaseId == 0) {
            return;
        }
        Ended ended;
        std::int64_t messageId = 0;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
            if (!ended.taken && watch && watch->returned && watch->actorId == argActorId && watch->nativeHandle == argNativeHandle &&
                watch->formId == argBaseId) {
                messageId = watch->messageId;
            }
        }
        finish(std::move(ended));
        if (messageId != 0) {
            prove(messageId);
        }
    }

    void EquipGear::onActorLost(RE::FormID argActorId) {
        // The actor can no longer show the equip we asked for. The receipt is not applied.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
            if (!ended.taken && watch && watch->actorId == argActorId) {
                ended.taken = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.reason = "actor_lost";
                ended.receipt = std::move(watch->receipt);
                releaseWatchLocked();
            }
        }
        finish(std::move(ended));
    }

    void EquipGear::clear() {
        // Local only. An equip that was not proven is not posted after the load.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            activeChain.clear();
            activeConnection.reset();
            capturedOffer.reset();
            outfit.clear();
            if (watch) {
                ended.taken = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.reason = "load";
                ended.receipt = std::move(watch->receipt);
                releaseWatchLocked();
            }
        }
        finish(std::move(ended));
    }
}
