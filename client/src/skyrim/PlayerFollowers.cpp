// The vanilla follower system. See PlayerFollowers.h.

#include "skyrim/PlayerFollowers.h"

#include "skyrim/ActorCondition.h"

#include <optional>
#include <string_view>

namespace chim {
    namespace {
        // The Skyrim.esm form argLocalId as type T, or nullptr when it is missing or of another type.
        template <class T>
        T* skyrimForm(RE::FormID argLocalId) {
            auto* data = RE::TESDataHandler::GetSingleton();
            return data ? data->LookupForm<T>(argLocalId, "Skyrim.esm") : nullptr;
        }

        // True when argActor is in argFaction with a rank of 0 or more; a dismissed follower keeps
        // CurrentFollowerFaction at rank -1.
        bool inFaction(RE::Actor& argActor, RE::TESFaction* argFaction) {
            return argFaction && argActor.GetFactionRank(argFaction, false) >= 0;
        }

        // The Papyrus handle of argQuest when it carries a bound argScript, or nothing.
        std::optional<RE::VMHandle> scriptHandle(RE::TESQuest* argQuest, const char* argScript) {
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            if (!argQuest || !policy) {
                return std::nullopt;
            }
            const auto handle = policy->GetHandleForObject(RE::FormType::Quest, argQuest);
            RE::BSTSmartPointer<RE::BSScript::Object> object;
            if (handle == policy->EmptyHandle() || !vm->FindBoundObject(handle, argScript, object) || !object) {
                return std::nullopt;
            }
            return handle;
        }
    }

    bool PlayerFollowers::isFollower(RE::Actor& argActor) {
        // A player teammate follows through its own package even outside CurrentFollowerFaction, as
        // quest companions and framework followers do. A summon or a thrall is commanded by its caster.
        if (argActor.IsPlayerRef() || argActor.IsCommandedActor() || argActor.IsSummoned()) {
            return false;
        }
        return argActor.IsPlayerTeammate() || inFaction(argActor, skyrimForm<RE::TESFaction>(CURRENT_FOLLOWER_FACTION));
    }

    PlayerFollowers::Standing PlayerFollowers::standingOf(RE::Actor& argActor) {
        if (isFollower(argActor)) {
            return Standing::ACTIVE;
        }
        if (inFaction(argActor, skyrimForm<RE::TESFaction>(POTENTIAL_FOLLOWER_FACTION))) {
            return Standing::POTENTIAL;
        }
        return Standing::NONE;
    }

    bool PlayerFollowers::resumeFollowing(RE::Actor& argActor) {
        // Only a set WaitingForPlayer is cleared; a follower already following is left untouched.
        auto* values = argActor.AsActorValueOwner();
        if (!values || values->GetActorValue(RE::ActorValue::kWaitingForPlayer) == 0.0f) {
            return false;
        }
        values->SetActorValue(RE::ActorValue::kWaitingForPlayer, 0.0f);
        if (argActor.Is3DLoaded() && argActor.GetActorRuntimeData().currentProcess) {
            argActor.EvaluatePackage(true, false);
        }
        spdlog::info("follower_wait_ended npc={:08X}", argActor.GetFormID());
        return true;
    }

    RE::BGSRefAlias* PlayerFollowers::stockFollowerAlias() {
        // Identity is the winning DialogueFollower quest plus alias 0 named Follower. A different
        // alias at that index, including Animal, is not the stock slot. Nothing is filled or cleared.
        if (!ActorCondition::onMainThread()) {
            return nullptr;
        }
        auto* quest = skyrimForm<RE::TESQuest>(DIALOGUE_FOLLOWER_QUEST);
        const char* editorId = quest ? quest->GetFormEditorID() : nullptr;
        if (!quest || !editorId || std::string_view(editorId) != "DialogueFollower" || STOCK_FOLLOWER_ALIAS >= quest->aliases.size()) {
            return nullptr;
        }
        auto* alias = quest->aliases[STOCK_FOLLOWER_ALIAS];
        if (!alias || alias->aliasID != STOCK_FOLLOWER_ALIAS || alias->owningQuest != quest ||
            alias->GetVMTypeID() != RE::BGSRefAlias::VMTYPEID || alias->aliasName != "Follower") {
            return nullptr;
        }
        return static_cast<RE::BGSRefAlias*>(alias);
    }

    bool PlayerFollowers::isExactStockMember(RE::Actor& argActor) {
        // The alias, teammate flag, faction and count must agree after the stock call.
        const auto* alias = stockFollowerAlias();
        if (!alias) {
            return false;
        }
        const RE::ObjectRefHandle handle = alias->owningQuest->GetAliasedRef(alias->aliasID);
        const auto member = handle.get();
        const auto* count = skyrimForm<RE::TESGlobal>(PLAYER_FOLLOWER_COUNT);
        return member.get() == &argActor && argActor.IsPlayerTeammate() && count && count->value == 1.0f &&
            inFaction(argActor, skyrimForm<RE::TESFaction>(CURRENT_FOLLOWER_FACTION));
    }

    bool PlayerFollowers::exactStockSlotVacant(bool argCheckScript) {
        // Open only when the exact slot is empty, the stock quest is running, the count is a finite
        // zero, and the follower script is bound. This read does not call SetFollower.
        const auto* alias = stockFollowerAlias();
        auto* quest = alias ? alias->owningQuest : nullptr;
        const auto* count = skyrimForm<RE::TESGlobal>(PLAYER_FOLLOWER_COUNT);
        const char* countId = count ? count->GetFormEditorID() : nullptr;
        if (!alias || !quest || !quest->IsRunning() || !count || !countId ||
            std::string_view(countId) != "PlayerFollowerCount" || count->value != 0.0f) {
            return false;
        }
        // An occupied handle that cannot currently resolve is still an occupied slot.
        const RE::ObjectRefHandle handle = quest->GetAliasedRef(alias->aliasID);
        return handle.native_handle() == 0 && (!argCheckScript || scriptHandle(quest, FOLLOWER_SCRIPT).has_value());
    }
}
