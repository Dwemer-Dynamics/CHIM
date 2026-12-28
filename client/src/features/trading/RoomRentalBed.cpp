// Reads RentRoomScript's Bed and that bed's current owner. See RoomRentalBed.h.

#include "features/trading/RoomRentalBed.h"

#include "skyrim/ActorCondition.h"

#include <optional>

namespace chim {
    namespace {
        // JobInnkeeperFaction and PlayerFaction, local ids in Skyrim.esm.
        constexpr RE::FormID JOB_INNKEEPER_FACTION = 0x0005091B;
        constexpr RE::FormID PLAYER_FACTION = 0x00000DB1;
        constexpr auto RENT_ROOM_SCRIPT = "RentRoomScript";
        constexpr auto BED_PROPERTY = "Bed";

        // The Skyrim.esm form argLocalId as type T, or nullptr when it is missing or of another type.
        template <class T>
        T* skyrimForm(RE::FormID argLocalId) {
            auto* data = RE::TESDataHandler::GetSingleton();
            return data ? data->LookupForm<T>(argLocalId, "Skyrim.esm") : nullptr;
        }

        // True when argActor is going to sleep, sleeping or waking. Sitting and riding stay awake.
        // A missing actor state is not awake.
        bool sleeping(const RE::Actor& argActor) {
            const auto* state = argActor.AsActorState();
            if (!state) {
                return true;
            }
            switch (state->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSleep:
                case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
                case RE::SIT_SLEEP_STATE::kIsSleeping:
                case RE::SIT_SLEEP_STATE::kWantToWake:
                    return true;
                default:
                    return false;
            }
        }

        // True on the game thread when argActor is loaded, enabled, alive, conscious, awake, and a
        // current JobInnkeeper. The life, conscious and awake reads need the actor's AI process.
        // Rank below 0 is not a current member. The actor value and the bed are checked by the caller.
        bool liveInnkeeper(RE::Actor& argActor) {
            if (!ActorCondition::onMainThread() || argActor.IsPlayerRef() || argActor.IsDeleted() || argActor.IsDisabled() ||
                !argActor.Is3DLoaded() || !argActor.GetActorRuntimeData().currentProcess || argActor.IsDead()) {
                return false;
            }
            const auto* state = argActor.AsActorState();
            if (!state || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || state->IsUnconscious() || sleeping(argActor)) {
                return false;
            }
            auto* faction = skyrimForm<RE::TESFaction>(JOB_INNKEEPER_FACTION);
            return faction && argActor.GetFactionRank(faction, false) >= 0;
        }

        // RentRoomScript sets Variable09 to 1 for a rental and back to 0 when the room is clear.
        bool variable09Clear(RE::Actor& argActor) {
            auto* values = argActor.AsActorValueOwner();
            return values && values->GetActorValue(RE::ActorValue::kVariable09) == 0.0f;
        }

        // The reference bound to one script object, or nullptr when it does not resolve to that type.
        template <class T>
        T* resolveBound(const RE::BSScript::Object& argObject) {
            return static_cast<T*>(argObject.Resolve(static_cast<RE::VMTypeID>(T::FORMTYPE)));
        }

        // The Bed property of argActor's bound RentRoomScript, when it is an enabled furniture bed.
        // The owner and Variable09 are not read here.
        struct AttachedBed {
            RE::TESObjectREFR* reference = nullptr;
            RoomRentalBed::BoundBed bound;
        };

        std::optional<AttachedBed> attachedBed(RE::Actor& argActor) {
            // Same bound-object lookup PlayerFollowers uses, then the Bed property on that script.
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            if (!vm || !policy) {
                return std::nullopt;
            }
            const auto scriptHandle = policy->GetHandleForObject(argActor.GetFormType(), &argActor);
            RE::BSTSmartPointer<RE::BSScript::Object> script;
            if (scriptHandle == policy->EmptyHandle() || !vm->FindBoundObject(scriptHandle, RENT_ROOM_SCRIPT, script) ||
                !script || !script->IsValid()) {
                return std::nullopt;
            }
            RE::BSScript::Variable bedValue;
            // Read the stored auto property first: the VM call gave no bed on SE 1.5.97.
            if (const auto* stored = script->GetProperty(RE::BSFixedString(BED_PROPERTY))) {
                bedValue = *stored;
            } else if (!vm->GetPropertyValue(script, BED_PROPERTY, bedValue)) {
                return std::nullopt;
            }
            if (!bedValue.IsObject() || bedValue.IsNoneObject()) {
                return std::nullopt;
            }
            const auto bedObject = bedValue.GetObject();
            auto* reference = bedObject && bedObject->IsValid() ? resolveBound<RE::TESObjectREFR>(*bedObject) : nullptr;
            if (!reference || reference == &argActor || reference->IsDeleted() || reference->IsDisabled() || reference->GetFormID() == 0 ||
                RE::TESForm::LookupByID<RE::TESObjectREFR>(reference->GetFormID()) != reference) {
                return std::nullopt;
            }
            const auto* base = reference->GetBaseObject();
            const auto* furniture = base ? base->As<RE::TESFurniture>() : nullptr;
            if (!furniture || furniture->IsDeleted() || RE::TESForm::LookupByID(furniture->GetFormID()) != furniture ||
                furniture->workBenchData.benchType.get() != RE::TESFurniture::WorkBenchData::BenchType::kNone ||
                !furniture->furnFlags.any(RE::TESFurniture::ActiveMarker::kCanSleep)) {
                return std::nullopt;
            }
            // The handle the coordinator matches later. An empty handle is not that bed.
            const RE::ObjectRefHandle bed(reference);
            const auto held = bed.get();
            if (!held || held.get() != reference) {
                return std::nullopt;
            }
            return AttachedBed{reference, RoomRentalBed::BoundBed{bed, reference->GetFormID()}};
        }

        // The bed's extra owner when the extra, GetOwner and the typed owner all name one live form.
        // Absent, player-owned and unresolved owners are refused. The speaker is not consulted.
        struct CapturedOwner {
            RoomRentalBed::OwnerKind kind = RoomRentalBed::OwnerKind::NPC;
            RE::FormID id = 0;
        };

        std::optional<CapturedOwner> capturedOwner(RE::TESObjectREFR& argBed) {
            const auto* extra = argBed.extraList.GetByType<RE::ExtraOwnership>();
            const auto* recorded = extra ? extra->owner : nullptr;
            const auto* reported = argBed.GetOwner();
            if (!recorded || recorded != reported || recorded->IsDeleted() || recorded->GetFormID() == 0 ||
                RE::TESForm::LookupByID(recorded->GetFormID()) != recorded) {
                return std::nullopt;
            }
            const auto* player = RE::PlayerCharacter::GetSingleton();
            const auto* playerBase = player ? player->GetActorBase() : nullptr;
            const auto* playerFaction = skyrimForm<RE::TESFaction>(PLAYER_FACTION);
            if (!player || !playerBase || recorded == player || recorded == playerBase || (playerFaction && recorded == playerFaction)) {
                return std::nullopt;
            }
            const auto* actorOwner = argBed.GetActorOwner();
            const auto* factionOwner = argBed.GetFactionOwner();
            if (recorded->Is(RE::FormType::NPC) && actorOwner == recorded && !factionOwner) {
                return CapturedOwner{RoomRentalBed::OwnerKind::NPC, recorded->GetFormID()};
            }
            if (recorded->Is(RE::FormType::Faction) && factionOwner == recorded && !actorOwner) {
                return CapturedOwner{RoomRentalBed::OwnerKind::FACTION, recorded->GetFormID()};
            }
            return std::nullopt;
        }

        // The speaking innkeeper's actor base, which the donor writes back when a rental expires.
        // This is not the bed's current owner.
        std::optional<RE::FormID> speakingBase(RE::Actor& argActor) {
            const auto* base = argActor.GetActorBase();
            if (!base || base->IsDeleted() || !base->Is(RE::FormType::NPC) || base->GetFormID() == 0 ||
                RE::TESForm::LookupByID(base->GetFormID()) != base) {
                return std::nullopt;
            }
            const auto* player = RE::PlayerCharacter::GetSingleton();
            if (player && base == player->GetActorBase()) {
                return std::nullopt;
            }
            return base->GetFormID();
        }

        // The handle argActor has now, or nothing when it does not still name argActor.
        std::optional<RE::ObjectRefHandle> takenHandle(RE::Actor& argActor) {
            const RE::ObjectRefHandle handle(static_cast<RE::TESObjectREFR*>(&argActor));
            const auto held = handle.get();
            if (!held || held.get() != &argActor || argActor.GetFormID() == 0) {
                return std::nullopt;
            }
            return handle;
        }
    }

    std::optional<RoomRentalBed::Eligibility> RoomRentalBed::read(RE::Actor& argInnkeeper) {
        // Variable09 and the original owner are required only before a grant changes them.
        if (!liveInnkeeper(argInnkeeper) || !variable09Clear(argInnkeeper)) {
            return std::nullopt;
        }
        const auto attached = attachedBed(argInnkeeper);
        const auto owner = attached ? capturedOwner(*attached->reference) : std::nullopt;
        const auto baseId = owner ? speakingBase(argInnkeeper) : std::nullopt;
        const auto innkeeper = baseId ? takenHandle(argInnkeeper) : std::nullopt;
        if (!attached || !owner || !baseId || !innkeeper) {
            return std::nullopt;
        }
        return Eligibility{*innkeeper, argInnkeeper.GetFormID(), *baseId, attached->bound, owner->kind, owner->id};
    }

    std::optional<RoomRentalBed::BoundBed> RoomRentalBed::resolveBoundBed(RE::Actor& argInnkeeper) {
        // Used again after a grant. The bed is resolved from the script; the owner and Variable09 are not.
        if (!ActorCondition::onMainThread() || argInnkeeper.IsPlayerRef() || argInnkeeper.IsDeleted() ||
            !takenHandle(argInnkeeper)) {
            return std::nullopt;
        }
        const auto attached = attachedBed(argInnkeeper);
        if (!attached) {
            return std::nullopt;
        }
        return attached->bound;
    }
}
