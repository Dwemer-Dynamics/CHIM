// Actor-scoped KeepOffset ownership. See ActorApproach.h. Papyrus is the only caller of
// KeepOffsetFromActor and ClearKeepOffsetFromActor for these two actions. Every release checks the
// token, the actor, the current load and the chain stored when the slot was taken. Give Gold and
// Give Item use the same slot and do not replace an offset another purpose still owns.

#include "skyrim/ActorApproach.h"

#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <mutex>
#include <unordered_map>
#include <utility>

namespace chim {
    namespace {
        enum class Phase : std::uint8_t { Permitted, Issuing, Issued, Clearing };

        // The one live slot for an actor. There is no second offset to preserve.
        struct Slot {
            std::string token;
            ActorApproach::Purpose purpose = ActorApproach::Purpose::Inspect;
            LoadSession session;
            std::string chainId;
            RE::FormID actorId = 0;
            RE::FormID targetId = 0;
            std::uint32_t actorHandle = 0;
            std::uint32_t targetHandle = 0;
            std::uintptr_t actorIdentity = 0; // Compared with the live caller argument, never dereferenced.
            Phase phase = Phase::Permitted;
            bool engineLive = false;
        };

        std::mutex slotsMutex;
        std::unordered_map<RE::FormID, Slot> slots;

        // Finds the slot for this token. The caller holds slotsMutex.
        Slot* findToken(const std::string& argToken) {
            if (argToken.empty()) {
                return nullptr;
            }
            for (auto& entry : slots) {
                if (entry.second.token == argToken) {
                    return &entry.second;
                }
            }
            return nullptr;
        }

        // Compare the exact actor supplied at grant without resolving a handle on the VM thread.
        bool sameActor(const Slot* slot, RE::Actor* actor) {
            return slot && actor && slot->actorId == actor->GetFormID() &&
                slot->actorIdentity == reinterpret_cast<std::uintptr_t>(actor);
        }

        // True when this slot's offset may still be cleared by its owner. Issuing is excluded because
        // KeepOffsetFromActor may not have returned yet, and a load that has moved on is excluded.
        bool clearable(const Slot& argSlot) {
            return argSlot.engineLive && argSlot.phase != Phase::Issuing && argSlot.phase != Phase::Clearing &&
                !argSlot.chainId.empty() && LoadEpoch::matches(argSlot.session);
        }
    }

    ActorApproach::Grant ActorApproach::grant(const Request& argRequest) {
        // A different purpose keeps its slot. Replacing our own earlier token stops that earlier
        // caller from clearing after we have taken the actor.
        if (!ActorCondition::onMainThread() || argRequest.token.empty() || argRequest.chainId.empty() || argRequest.actorId == 0 ||
            argRequest.targetId == 0 || argRequest.actorId == argRequest.targetId || !argRequest.actorHandle ||
            !argRequest.targetHandle || !LoadEpoch::matches(argRequest.session)) {
            return Grant::Rejected;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argRequest.actorId);
        if (!actor || actor->GetHandle().native_handle() != argRequest.actorHandle) {
            return Grant::Rejected;
        }
        const auto actorIdentity = reinterpret_cast<std::uintptr_t>(actor);
        std::lock_guard lock(slotsMutex);
        auto found = slots.find(argRequest.actorId);
        if (found != slots.end() &&
            (!LoadEpoch::matches(found->second.session) || found->second.actorHandle != argRequest.actorHandle)) {
            slots.erase(found);
            found = slots.end();
        }
        if (found != slots.end()) {
            // An action asked for by the reply outranks the conversation hold it interrupts.
            const bool yields = found->second.purpose == Purpose::Converse;
            if (found->second.phase == Phase::Clearing || found->second.phase == Phase::Issuing || (found->second.purpose != argRequest.purpose && !yields)) {
                spdlog::info("approach_refused actor={:08X} purpose={} reason=held", argRequest.actorId, static_cast<int>(argRequest.purpose));
                return Grant::Rejected;
            }
            const bool inherited = found->second.engineLive;
            slots.erase(found);
            slots.emplace(argRequest.actorId, Slot{argRequest.token, argRequest.purpose, argRequest.session, argRequest.chainId,
                argRequest.actorId, argRequest.targetId, argRequest.actorHandle, argRequest.targetHandle, actorIdentity, Phase::Permitted, inherited});
            return inherited ? Grant::Inherited : Grant::Granted;
        }
        slots.emplace(argRequest.actorId, Slot{argRequest.token, argRequest.purpose, argRequest.session, argRequest.chainId,
            argRequest.actorId, argRequest.targetId, argRequest.actorHandle, argRequest.targetHandle, actorIdentity, Phase::Permitted, false});
        return Grant::Granted;
    }

    float ActorApproach::distance(const RE::TESObjectREFR* argFrom, const RE::TESObjectREFR* argTo) {
        // The same 3D distance Papyrus GetDistance uses for the walk bound.
        if (!argFrom || !argTo) {
            return -1.0f;
        }
        const auto* fromCell = argFrom->GetParentCell();
        const auto* toCell = argTo->GetParentCell();
        if (!fromCell || !toCell || fromCell->IsInteriorCell() != toCell->IsInteriorCell()) {
            return -1.0f;
        }
        if (fromCell->IsInteriorCell() ? fromCell != toCell :
            (!argFrom->GetWorldspace() || argFrom->GetWorldspace() != argTo->GetWorldspace())) {
            return -1.0f;
        }
        return argFrom->GetPosition().GetDistance(argTo->GetPosition());
    }

    bool ActorApproach::beginIssue(RE::Actor* argActor, RE::Actor* argTarget, const std::string& argToken) {
        // Last check before KeepOffsetFromActor. Papyrus registration does not keep the caller on the game thread
        // (see EquipGear::begin). The feature read both actors there before it queued the helper, and the helper
        // checks death, combat and distance itself, so off that thread only the slot and the FormIDs are compared.
        const bool onMain = ActorCondition::onMainThread();
        std::lock_guard lock(slotsMutex);
        auto* slot = findToken(argToken);
        if (!sameActor(slot, argActor) || !argTarget || slot->targetId != argTarget->GetFormID() || slot->phase != Phase::Permitted ||
            slot->chainId.empty() || !LoadEpoch::matches(slot->session)) {
            return false;
        }
        if (onMain && (slot->actorHandle != argActor->GetHandle().native_handle() || slot->targetHandle != argTarget->GetHandle().native_handle() ||
            !argActor->Is3DLoaded() || !argTarget->Is3DLoaded() || argActor->IsDead() || argActor->IsInCombat() ||
            distance(argActor, argTarget) < 0.0f)) {
            return false;
        }
        if (!onMain) {
            spdlog::info("approach_begin_off_game_thread actor={:08X} purpose={} checked_by=request", slot->actorId, static_cast<int>(slot->purpose));
        }
        slot->phase = Phase::Issuing;
        return true;
    }

    bool ActorApproach::noteIssued(RE::Actor* argActor, const std::string& argToken) {
        // The script calls this immediately after KeepOffsetFromActor, with no wait between them.
        std::lock_guard lock(slotsMutex);
        auto* slot = findToken(argToken);
        if (!sameActor(slot, argActor) || slot->phase != Phase::Issuing ||
            !LoadEpoch::matches(slot->session)) {
            return false;
        }
        slot->phase = Phase::Issued;
        slot->engineLive = true;
        spdlog::info("approach_issued actor={:08X} purpose={}", slot->actorId, static_cast<int>(slot->purpose));
        return true;
    }

    bool ActorApproach::owns(RE::Actor* argActor, const std::string& argToken) {
        // The walk loop stops when a newer token, a clear, combat handling or a load took the slot.
        std::lock_guard lock(slotsMutex);
        const auto* slot = findToken(argToken);
        return sameActor(slot, argActor) && !slot->chainId.empty() &&
            LoadEpoch::matches(slot->session) && slot->phase != Phase::Clearing;
    }

    bool ActorApproach::beginClear(RE::Actor* argActor, const std::string& argToken) {
        // One caller wins. A token that does not own a live offset must not clear whatever is there now.
        const bool checkHandle = ActorCondition::onMainThread();
        std::lock_guard lock(slotsMutex);
        auto* slot = findToken(argToken);
        if (!sameActor(slot, argActor) || (checkHandle && slot->actorHandle != argActor->GetHandle().native_handle())) {
            return false;
        }
        // The helper can finish before issuing if the actor moved into range after dispatch.
        if (slot->phase == Phase::Permitted && !slot->engineLive) {
            slots.erase(slot->actorId);
            return false;
        }
        if (!clearable(*slot)) {
            return false;
        }
        slot->phase = Phase::Clearing;
        spdlog::info("approach_clear actor={:08X} purpose={}", slot->actorId, static_cast<int>(slot->purpose));
        return true;
    }

    void ActorApproach::finishClear(RE::Actor* argActor, const std::string& argToken) {
        // Drops the slot only after the matching clear. A newer token is not removed here.
        std::lock_guard lock(slotsMutex);
        const auto* slot = findToken(argToken);
        if (!sameActor(slot, argActor) || slot->phase != Phase::Clearing) {
            return;
        }
        slots.erase(argActor->GetFormID());
    }

    std::optional<std::string> ActorApproach::currentIssuedToken(RE::FormID argActorId) {
        // Combat and death read this and queue the same Papyrus clear the walk uses.
        std::lock_guard lock(slotsMutex);
        const auto found = slots.find(argActorId);
        if (found == slots.end() || !clearable(found->second)) {
            return std::nullopt;
        }
        return found->second.token;
    }

    std::optional<std::string> ActorApproach::releaseOrDrop(const std::string& argToken) {
        // A cancelled walk that never issued movement is forgotten. One that did is returned for a
        // clear, and only that token can pass beginClear.
        std::lock_guard lock(slotsMutex);
        const auto* slot = findToken(argToken);
        if (!slot) {
            return std::nullopt;
        }
        if (clearable(*slot)) {
            return slot->token;
        }
        const auto actorId = slot->actorId;
        if (slot->phase != Phase::Issuing && slot->phase != Phase::Clearing) {
            slots.erase(actorId);
        }
        return std::nullopt;
    }

    void ActorApproach::dropAll() {
        // The loaded game has rebuilt actor AI. Clearing an offset now would touch the new load.
        std::lock_guard lock(slotsMutex);
        slots.clear();
    }
}
