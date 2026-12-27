// The owned order quest. See OrderQuest.h. The alias helpers that fill and clear aliases are found and
// checked by QuestAliasHelpers (desktop 1.6.1170 and 1.5.97, and VR; each helper's bytes pinned).

#include "features/orders/OrderQuest.h"
#include "skyrim/PluginForms.h"

#include "features/bgl/BglDrive.h"
#include "features/schedule/ScheduleTask.h"
#include "skyrim/QuestAliasHelpers.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <string>
#include <string_view>

namespace chim {
    namespace {
        constexpr RE::FormID XMARKER_ID = 0x3B;
        // Skyrim.esm SitCrossLeggedMarker: the ground seat placed when no furniture can be used.
        constexpr RE::FormID GROUND_SEAT_ID = 0xC4EFD;
        // How far from the object walkBeside() places its point, in game units: well within NpcPlanRpc::APPROACH_DISTANCE,
        // and off the object itself.
        constexpr float BESIDE_DISTANCE = 100.0f;
        constexpr std::uint32_t ACTOR_ALIAS = 0;
        constexpr std::uint32_t ACTOR_ALIAS_FLAGS = (1u << 1) | (1u << 18);
        constexpr std::uint32_t MARKER_ALIAS_FLAGS = 1u << 1;
        // The Skyrim.esm templates the generated packages name (PKCU), and their number of data inputs.
        constexpr RE::FormID FOLLOW_TEMPLATE_ID = 0x19B2C;
        constexpr RE::FormID WAIT_TEMPLATE_ID = 0x503D0;
        constexpr RE::FormID SIT_TEMPLATE_ID = 0xA9277;
        constexpr std::uint16_t FOLLOW_INPUTS = 6;
        constexpr std::uint16_t WAIT_INPUTS = 1;
        constexpr std::uint16_t SIT_INPUTS = 3;
        // Exact Sleep owns its procedure tree. Nearby Sleep uses Skyrim's Sleep template.
        constexpr RE::FormID SLEEP_EXACT_TEMPLATE_ID = 0;
        constexpr std::uint16_t SLEEP_EXACT_INPUTS = 5;
        constexpr RE::FormID SLEEP_FALLBACK_TEMPLATE_ID = 0x19717;
        constexpr std::uint16_t SLEEP_FALLBACK_INPUTS = 17;
        // The quest priority (DNAM) the generator now writes. Earlier plugins carry 10, below the
        // follower quests, so their packages cannot be trusted to outrank a teammate's follower package.
        constexpr std::int8_t TEAMMATE_QUEST_PRIORITY = 100;

        // An alias of argQuest with exactly argId, argFlags and argQuest as its owner, or nullptr.
        RE::BGSRefAlias* ownAlias(RE::TESQuest& argQuest, std::uint32_t argId, std::uint32_t argFlags) {
            if (argId >= argQuest.aliases.size()) {
                return nullptr;
            }
            auto* alias = argQuest.aliases[argId];
            if (!alias || alias->GetVMTypeID() != RE::BGSRefAlias::VMTYPEID || alias->owningQuest != &argQuest || alias->aliasID != argId ||
                static_cast<std::uint32_t>(*alias->flags) != argFlags) {
                return nullptr;
            }
            return static_cast<RE::BGSRefAlias*>(alias);
        }

        // Asks the AI to choose its package again now, when the actor has a process to do it.
        void reevaluate(RE::Actor& argActor) {
            if (argActor.Is3DLoaded() && argActor.GetActorRuntimeData().currentProcess) {
                argActor.EvaluatePackage(true, false);
            }
        }

        // The actor's handle as the alias stores it (a reference handle, not an actor handle).
        RE::ObjectRefHandle referenceHandle(RE::Actor& argActor) {
            return RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        }

        // A loaded actor with an AI process whose package slots can be read.
        bool hasReadableProcess(RE::Actor& argActor) {
            const auto* process = argActor.GetActorRuntimeData().currentProcess;
            return argActor.Is3DLoaded() && process && process->middleHigh;
        }

        // True when argForm comes from argFile alone, so no other plugin overrides CHIM's record.
        bool onlyFrom(const RE::TESForm& argForm, const RE::TESFile* argFile) {
            const auto* files = argForm.sourceFiles.array;
            return files && files->size() == 1 && (*files)[0] == argFile;
        }

        // True when argItem is "argFunction(argParam) == argValue" on the package's actor, joined by AND.
        bool conditionIs(const RE::TESConditionItem* argItem, RE::FUNCTION_DATA::FunctionID argFunction, const void* argParam, float argValue) {
            if (!argItem) {
                return false;
            }
            const auto& data = argItem->data;
            return data.functionData.function == argFunction && data.functionData.params[0] == argParam && !data.flags.isOR &&
                   !data.flags.global && !data.flags.swapTarget && data.flags.opCode == RE::CONDITION_ITEM_DATA::OpCode::kEqualTo &&
                   data.object == RE::CONDITIONITEMOBJECT::kSelf && data.comparisonValue.f == argValue;
        }

        // True when argPackage is exactly the generated record: only from CHIM's plugin, owned by
        // argQuest, neutral flags, any time, the expected template and input count, and exactly the
        // conditions "mode is argMode, not in combat, not in a scene". The follow target, Wait location
        // and radius are data inputs the pinned SDK does not describe, so the generator checks them.
        bool packageMatches(const RE::TESPackage* argPackage, const RE::TESFile* argFile, const RE::TESQuest* argQuest,
            const RE::TESGlobal* argGlobal, OrderQuest::Mode argMode, RE::FormID argTemplate, std::uint16_t argInputs) {
            if (!argPackage || !onlyFrom(*argPackage, argFile) || argPackage->ownerQuest != argQuest ||
                argPackage->packData.packType != RE::PACKAGE_TYPE::kPackage || argPackage->packData.packFlags.underlying() != 0 ||
                argPackage->packData.foBehaviorFlags.underlying() != 0) {
                return false;
            }
            const auto& schedule = argPackage->packSched.psData;
            const auto* custom = skyrim_cast<RE::TESCustomPackageData*>(argPackage->data);
            if (schedule.month != -1 || schedule.dayOfWeek.underlying() != -1 || schedule.date != 0 || schedule.hour != -1 ||
                schedule.minute != -1 || schedule.duration != 0 || !custom || custom->data.dataSize != argInputs ||
                (argTemplate == 0 ? custom->templateParent != nullptr
                                  : !custom->templateParent || custom->templateParent->GetFormID() != argTemplate)) {
                return false;
            }
            const auto* first = argPackage->packConditions.head;
            const auto* second = first ? first->next : nullptr;
            const auto* third = second ? second->next : nullptr;
            using Function = RE::FUNCTION_DATA::FunctionID;
            return conditionIs(first, Function::kGetGlobalValue, argGlobal, static_cast<float>(argMode)) &&
                   conditionIs(second, Function::kIsInCombat, nullptr, 0.0f) && conditionIs(third, Function::kIsInScene, nullptr, 0.0f) &&
                   !third->next;
        }

        // The reference argHandle names, only while it still has argFormId.
        RE::TESObjectREFR* resolveOwned(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId) {
            const auto reference = argHandle.get();
            return reference && reference->GetFormID() == argFormId ? reference.get() : nullptr;
        }

        // A legacy zero ID or missing optional record leaves Sleep unavailable. A mismatched
        // published record refuses the set so the unexpected alias package cannot run.
        struct OptionalSleep {
            RE::TESPackage* package = nullptr;
            bool rejectSet = false;
        };

        OptionalSleep optionalSleep(RE::TESDataHandler& argData, const RE::TESFile* argFile, const RE::TESQuest* argQuest,
            const RE::TESGlobal* argGlobal, OrderQuest::Mode argMode, RE::FormID argId, RE::FormID argTemplate, std::uint16_t argInputs,
            const char* argPlugin, const char* argSet, std::uint32_t argSlot, const char* argPackage) {
            OptionalSleep found;
            if (argId == 0) {
                return found;
            }
            auto* record = PluginForms::lookup(argData, argId, argPlugin);
            if (!record) {
                spdlog::info("companion_orders_sleep_unqualified reason=record_missing package={} plugin={} record_set={} slot={} form={:08X}", argPackage,
                    argPlugin, argSet, argSlot, argId);
                return found;
            }
            auto* package = record->As<RE::TESPackage>();
            if (!packageMatches(package, argFile, argQuest, argGlobal, argMode, argTemplate, argInputs)) {
                spdlog::warn("companion_orders_unavailable reason=sleep_record_differs package={} plugin={} record_set={} slot={} form={:08X}", argPackage,
                    argPlugin, argSet, argSlot, argId);
                found.rejectSet = true;
                return found;
            }
            found.package = package;
            return found;
        }
    }

    bool OrderQuest::qualify(const RecordSet& argRecords, std::uint32_t argSlot) {
        // CompanionOrders chose the record set (see slotRecords()); nothing of another set is read. If
        // the set fails a check, this slot stays unavailable.
        slotNumber = argSlot;
        auto* data = RE::TESDataHandler::GetSingleton();
        const auto& records = argRecords;
        const auto* recordSetName = &argRecords == &LEGACY_RECORDS ? "legacy" : "consolidated";
        const RE::TESFile* file = data ? PluginForms::loadedFile(*data, records.pluginName) : nullptr;
        if (!file) {
            spdlog::info("companion_orders_unavailable reason=plugin_not_loaded plugin={} record_set={} slot={}", records.pluginName, recordSetName,
                argSlot);
            return false;
        }

        // The mode global comes first: it is CHIM's own and disableMode() may use it on any runtime.
        auto* foundMode = PluginForms::lookup<RE::TESGlobal>(*data, records.modeId, records.pluginName);
        if (!foundMode) {
            // No global at that ID: a CHIM.esp built without the order records (no Skyrim.esm at
            // build time) ends here, as does any plugin whose record there is not a global. A CHIM.esp
            // built before the extra slots ends here for those slots, which is expected.
            if (argSlot > 1) {
                spdlog::info("companion_orders_slot_unavailable reason=records_missing plugin={} slot={}", records.pluginName, argSlot);
            } else {
                spdlog::warn("companion_orders_unavailable reason=records_missing plugin={} record_set={}", records.pluginName, recordSetName);
            }
            return false;
        }
        if (!onlyFrom(*foundMode, file)) {
            spdlog::warn("companion_orders_unavailable reason=records_differ plugin={} record_set={} slot={}", records.pluginName, recordSetName, argSlot);
            return false;
        }
        mode = foundMode;
        auto* foundQuest = PluginForms::lookup<RE::TESQuest>(*data, records.questId, records.pluginName);
        auto* foundFollow = PluginForms::lookup<RE::TESPackage>(*data, records.followId, records.pluginName);
        auto* foundWait = PluginForms::lookup<RE::TESPackage>(*data, records.waitId, records.pluginName);
        if (!foundQuest || !onlyFrom(*foundQuest, file) ||
            !packageMatches(foundFollow, file, foundQuest, foundMode, Mode::FOLLOW, FOLLOW_TEMPLATE_ID, FOLLOW_INPUTS) ||
            !packageMatches(foundWait, file, foundQuest, foundMode, Mode::WAIT, WAIT_TEMPLATE_ID, WAIT_INPUTS)) {
            spdlog::warn("companion_orders_unavailable reason=records_differ plugin={} record_set={} slot={}", records.pluginName, recordSetName, argSlot);
            return false;
        }
        // The Sit package is the one record a set may lack: a plugin built before it was added has no
        // record at its ID and keeps Follow and Wait. Any record there, of any type, must be the exact
        // generated package, or the whole set is refused.
        RE::TESPackage* foundSit = nullptr;
        if (auto* sitRecord = PluginForms::lookup(*data, records.sitId, records.pluginName)) {
            foundSit = sitRecord->As<RE::TESPackage>();
            if (!packageMatches(foundSit, file, foundQuest, foundMode, Mode::SIT, SIT_TEMPLATE_ID, SIT_INPUTS)) {
                spdlog::warn("companion_orders_unavailable reason=sit_record_differs plugin={} record_set={} slot={}", records.pluginName, recordSetName,
                    argSlot);
                return false;
            }
        }
        // The follow-actor package is optional in the same way. No record at its ID keeps every earlier
        // order. Any other record there refuses the whole set, so a bad package is never run.
        RE::TESPackage* foundFollowActor = nullptr;
        if (auto* followActorRecord = PluginForms::lookup(*data, records.followActorId, records.pluginName)) {
            foundFollowActor = followActorRecord->As<RE::TESPackage>();
            if (!packageMatches(foundFollowActor, file, foundQuest, foundMode, Mode::FOLLOW_ACTOR, FOLLOW_TEMPLATE_ID, FOLLOW_INPUTS)) {
                spdlog::warn("companion_orders_unavailable reason=follow_actor_record_differs plugin={} record_set={} slot={}", records.pluginName,
                    recordSetName, argSlot);
                return false;
            }
        }
        // Sleep records are optional for older companion plugins.
        const auto exactSleep = optionalSleep(*data, file, foundQuest, foundMode, Mode::SLEEP, records.sleepExactId, SLEEP_EXACT_TEMPLATE_ID,
            SLEEP_EXACT_INPUTS, records.pluginName, recordSetName, argSlot, "exact");
        if (exactSleep.rejectSet) {
            return false;
        }
        const auto fallbackSleep = optionalSleep(*data, file, foundQuest, foundMode, Mode::SLEEP_FALLBACK, records.sleepFallbackId,
            SLEEP_FALLBACK_TEMPLATE_ID, SLEEP_FALLBACK_INPUTS, records.pluginName, recordSetName, argSlot, "fallback");
        if (fallbackSleep.rejectSet) {
            return false;
        }
        auto* foundActorAlias = foundQuest->aliases.size() == 2 ? ownAlias(*foundQuest, ACTOR_ALIAS, ACTOR_ALIAS_FLAGS) : nullptr;
        auto* foundMarkerAlias = foundActorAlias ? ownAlias(*foundQuest, MARKER_ALIAS, MARKER_ALIAS_FLAGS) : nullptr;
        markerBase = RE::TESForm::LookupByID<RE::TESObjectSTAT>(XMARKER_ID);
        if (!foundMarkerAlias || !markerBase) {
            spdlog::warn("companion_orders_unavailable reason=aliases_differ slot={}", argSlot);
            return false;
        }
        // The ground seat is optional: without it a Sit order falls back to Wait directly.
        groundSeatBase = foundSit ? RE::TESForm::LookupByID<RE::TESFurniture>(GROUND_SEAT_ID) : nullptr;
        if (foundSit && !groundSeatBase) {
            spdlog::info("companion_orders_ground_seat_unavailable form={:08X}", GROUND_SEAT_ID);
        }
        // Read only: an earlier set keeps priority 10 and still serves non-teammates, so the record is
        // never raised at runtime; regenerating the plugin is the only way to raise it.
        const auto priority = foundQuest->data.priority;
        teammatePriority = priority >= TEAMMATE_QUEST_PRIORITY;
        if (!teammatePriority) {
            spdlog::info("companion_orders_teammates_unavailable reason=quest_priority priority={} required={}", static_cast<int>(priority),
                static_cast<int>(TEAMMATE_QUEST_PRIORITY));
        }
        quest = foundQuest;
        followPackage = foundFollow;
        waitPackage = foundWait;
        sitPackage = foundSit;
        followActorPackage = foundFollowActor;
        followGeneratedSpeed = foundFollow->packData.maxSpeed.get();
        followActorGeneratedSpeed = foundFollowActor ? foundFollowActor->packData.maxSpeed.get() : RE::PACKAGE_DATA::PreferredSpeed::kWalk;
        sleepPackage = exactSleep.package;
        sleepFallbackPackage = sleepPackage ? fallbackSleep.package : nullptr;

        // Only now the native helpers, on the runtime they were checked on, each matching its bytes.
        const auto helpers = QuestAliasHelpers::find("companion_orders", true, true);
        if (!helpers) {
            return false;
        }
        clear = helpers->clear;
        fill = helpers->fill;
        spdlog::info("companion_orders_qualified plugin={} record_set={} slot={} sit={} follow_actor={} sleep={} sleep_fallback={} teammates={} runtime={}",
            records.pluginName, recordSetName, argSlot, sitPackage != nullptr, followActorPackage != nullptr, sleepPackage != nullptr,
            sleepFallbackPackage != nullptr, teammatePriority, REL::Module::get().version().string("."));
        return true;
    }

    RE::BGSRefAlias* OrderQuest::actorAlias() const {
        // The same checks qualify() made on the alias, on the quest's current alias objects.
        return quest ? ownAlias(*quest, ACTOR_ALIAS, ACTOR_ALIAS_FLAGS) : nullptr;
    }

    RE::BGSRefAlias* OrderQuest::markerAlias() const {
        // The same checks qualify() made on the alias, on the quest's current alias objects.
        return quest ? ownAlias(*quest, MARKER_ALIAS, MARKER_ALIAS_FLAGS) : nullptr;
    }

    void OrderQuest::disableMode() {
        // The packages' conditions read this value, so 0 stops both even while an alias is filled.
        if (mode) {
            mode->value = static_cast<float>(Mode::NONE);
        }
    }

    bool OrderQuest::ensureRunning() {
        // Start() is asked once per world; the quest then needs a few frames before it runs.
        if (!isQualified()) {
            return false;
        }
        if (!quest->IsEnabled() && !startRequested) {
            startRequested = true;
            const bool started = quest->Start();
            spdlog::info("companion_orders_quest_start slot={} returned={}", slotNumber, started);
        }
        return quest->IsEnabled() && quest->IsRunning() && !quest->IsStopped();
    }

    namespace {
        // Applies argPace to one generated follow package. The generated record has no general flag set (qualify()
        // requires that), so clearing kPreferredSpeed and restoring the speed qualify() read puts it back exactly.
        // Nothing else on the package changes.
        void applyPackagePace(RE::TESPackage* argPackage, OrderQuest::Pace argPace, RE::PACKAGE_DATA::PreferredSpeed argGenerated) {
            if (!argPackage) {
                return;
            }
            using Flag = RE::PACKAGE_DATA::GeneralFlag;
            using Speed = RE::PACKAGE_DATA::PreferredSpeed;
            auto& data = argPackage->packData;
            if (argPace == OrderQuest::Pace::DEFAULT) {
                data.packFlags.reset(Flag::kPreferredSpeed);
                data.maxSpeed = argGenerated;
                return;
            }
            data.packFlags.set(Flag::kPreferredSpeed);
            switch (argPace) {
                case OrderQuest::Pace::WALK:
                    data.maxSpeed = Speed::kWalk;
                    break;
                case OrderQuest::Pace::JOG:
                    data.maxSpeed = Speed::kJog;
                    break;
                default:
                    data.maxSpeed = Speed::kRun;
                    break;
            }
        }
    }

    bool OrderQuest::setPace(RE::Actor& argActor, Pace argPace) {
        // Only this slot's own copies. The actor must be the one this slot bound; the caller checks the order.
        if (!isQualified()) {
            return false;
        }
        applyPackagePace(followPackage, argPace, followGeneratedSpeed);
        applyPackagePace(followActorPackage, argPace, followActorGeneratedSpeed);
        currentPace = argPace;
        reevaluate(argActor);
        spdlog::info("order_pace_set slot_quest={:08X} npc={:08X} pace={}", quest ? quest->GetFormID() : 0, argActor.GetFormID(),
            static_cast<int>(argPace));
        return true;
    }

    void OrderQuest::resetPace() {
        if (currentPace == Pace::DEFAULT || !isQualified()) {
            currentPace = Pace::DEFAULT;
            return;
        }
        applyPackagePace(followPackage, Pace::DEFAULT, followGeneratedSpeed);
        applyPackagePace(followActorPackage, Pace::DEFAULT, followActorGeneratedSpeed);
        currentPace = Pace::DEFAULT;
    }

    void OrderQuest::onWorldReplaced() {
        // Handles of the old world may name unrelated objects of the new one, so none is kept.
        resetPace();
        startRequested = false;
        boundActor = {};
        releasedActor = {};
        createdMarker = {};
        followTarget = {};
        scrub = true;
    }

    bool OrderQuest::adopt(RE::Actor& argActor, Mode argMode, RE::FormID argPointId, bool argCreatedPoint) {
        // Only a freshly replaced world with nothing in the ledger, and only a mode whose package qualified.
        if (!isQualified() || !scrub || boundActor || releasedActor || createdMarker || followTarget) {
            return false;
        }
        if (!quest->IsEnabled() || !quest->IsRunning() || quest->IsStopped()) {
            return false;
        }
        switch (argMode) {
            case Mode::FOLLOW:
            case Mode::WAIT:
                break;
            case Mode::SIT:
                if (!sitPackage) {
                    return false;
                }
                break;
            case Mode::FOLLOW_ACTOR:
                if (!followActorPackage) {
                    return false;
                }
                break;
            case Mode::SLEEP:
                if (!sleepPackage) {
                    return false;
                }
                break;
            case Mode::SLEEP_FALLBACK:
                if (!sleepFallbackPackage) {
                    return false;
                }
                break;
            default:
                return false;
        }
        const auto handle = referenceHandle(argActor);
        if (binding(ACTOR_ALIAS) != handle || !entries(argActor).ownExact) {
            return false;
        }
        const auto point = binding(MARKER_ALIAS);
        if (argMode == Mode::FOLLOW) {
            if (point || argCreatedPoint) {
                return false;
            }
        } else {
            const auto reference = point.get();
            if (!reference || reference->GetFormID() != argPointId || reference->IsDeleted()) {
                return false;
            }
        }
        boundActor = {handle, argActor.GetFormID()};
        if (argCreatedPoint) {
            createdMarker = {point, argPointId};
        }
        if (argMode == Mode::FOLLOW_ACTOR) {
            followTarget = point;
        }
        scrub = false;
        startRequested = true;
        mode->value = static_cast<float>(argMode);
        if (argActor.Is3DLoaded()) {
            QuestAliasHelpers::putFirst(argActor, quest);
        }
        return true;
    }

    bool OrderQuest::isClean() const {
        // Either alias may still hold a reference of an earlier order or of a save.
        return isQualified() && !scrub && !boundActor && !releasedActor && !createdMarker && !binding(ACTOR_ALIAS) && !binding(MARKER_ALIAS);
    }

    bool OrderQuest::isEligible(RE::Actor& argActor, bool argOwned) const {
        // Eligible when nothing refuses it.
        return ineligibility(argActor, argOwned) == nullptr;
    }

    const char* OrderQuest::ineligibility(RE::Actor& argActor, bool argOwned) const {
        // Anything another system may control, or that CHIM cannot read, refuses the order. Another
        // quest's alias is allowed only under a priority-100 quest (admitsForeign()): CHIM's entry is
        // put first in the actor's alias list, so its package is chosen, and the other quest's package
        // comes back when CHIM's alias is cleared. A player teammate is admitted on the same condition. Under an earlier priority-10 set every
        // player teammate is refused, whether or not another quest's alias holds it, because the
        // follower packages may outrank CHIM's.
        if (!isQualified()) {
            return "not_qualified";
        }
        if (argActor.IsPlayerRef() || argActor.IsDeleted() || argActor.IsDisabled() || argActor.IsDead()) {
            return "actor_unavailable";
        }
        if (argActor.IsCommandedActor()) {
            return "commanded";
        }
        if (argActor.IsInCombat()) {
            return "in_combat";
        }
        if (argActor.GetCurrentScene()) {
            return "in_scene";
        }
        if (!hasReadableProcess(argActor)) {
            return "no_ai_process";
        }
        const auto found = entries(argActor);
        const bool teammateRefused = argActor.IsPlayerTeammate() && !admitsTeammate(argActor);
        const bool foreignRefused = found.foreign != 0 && !admitsForeign();
        if (argOwned) {
            if (!holdsOrder(argActor)) {
                return "order_alias_changed";
            }
            return teammateRefused ? "teammate_low_priority" : (foreignRefused ? "in_other_quest_alias" : nullptr);
        }
        if (found.own) {
            return "order_alias_left";
        }
        if (teammateRefused) {
            return "teammate_low_priority";
        }
        if (foreignRefused) {
            return "in_other_quest_alias";
        }
        return runsOwnPackage(argActor) ? "runs_order_package" : nullptr;
    }

    bool OrderQuest::holdsOrder(RE::Actor& argActor) const {
        // The ledger, the alias fill and the actor's own alias entry must all name this actor.
        const auto handle = referenceHandle(argActor);
        return isQualified() && boundActor.handle == handle && boundActor.formId == argActor.GetFormID() && binding(ACTOR_ALIAS) == handle &&
               entries(argActor).ownExact;
    }

    bool OrderQuest::bind(RE::Actor& argActor) {
        // A new order starts at the generated speed. set_pace changes it only while that order runs.
        resetPace();
        // Nothing of an earlier order is left to take over, and the mode is off.
        if (!isClean() || mode->value != static_cast<float>(Mode::NONE) || !isEligible(argActor, false)) {
            return false;
        }
        fill(quest, ACTOR_ALIAS, &argActor);
        if (QuestAliasHelpers::putFirst(argActor, quest)) {
            spdlog::info("companion_orders_put_first slot={} npc={:08X}", slotNumber, argActor.GetFormID());
        }
        // Recorded before the check: whatever the fill did is undone by release().
        boundActor = {referenceHandle(argActor), argActor.GetFormID()};
        const bool filled = binding(ACTOR_ALIAS) == boundActor.handle;
        const bool exact = entries(argActor).ownExact;
        const bool shared = isShared(argActor);
        if (!filled || !exact || shared) {
            spdlog::warn("companion_orders_bind_unconfirmed slot={} npc={:08X} filled={} own_exact={} shared={} teammate={}", slotNumber,
                argActor.GetFormID(), filled, exact, shared, argActor.IsPlayerTeammate());
            logEntries(argActor);
            return false;
        }
        return true;
    }

    bool OrderQuest::keepFirst(RE::Actor& argActor) {
        // Only an order CHIM holds is reordered.
        if (!holdsOrder(argActor) || !QuestAliasHelpers::putFirst(argActor, quest)) {
            return false;
        }
        spdlog::info("companion_orders_put_first slot={} npc={:08X} during_order=true", slotNumber, argActor.GetFormID());
        reevaluate(argActor);
        return true;
    }

    bool OrderQuest::follow(RE::Actor& argActor) {
        // Only the mode changes; the alias already carries the Follow package.
        if (!holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker) {
            return false;
        }
        mode->value = static_cast<float>(Mode::FOLLOW);
        QuestAliasHelpers::putFirst(argActor, quest);
        reevaluate(argActor);
        return true;
    }

    bool OrderQuest::followActor(RE::Actor& argActor, RE::Actor& argTarget) {
        // Alias 1 names the actor to follow. It is not a marker CHIM created, so release() only clears it.
        if (!hasFollowActor() || !holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker || &argTarget == &argActor ||
            argTarget.IsPlayerRef() || argTarget.IsDead() || argTarget.IsDisabled() || argTarget.IsDeleted() || !argTarget.Is3DLoaded()) {
            return false;
        }
        const auto handle = referenceHandle(argTarget);
        followTarget = handle;
        fill(quest, MARKER_ALIAS, &argTarget);
        if (binding(MARKER_ALIAS) != handle || !holdsTargetAlias(argTarget)) {
            spdlog::warn("companion_orders_point_refused point=follow_target reason=fill_unconfirmed");
            return false;
        }
        mode->value = static_cast<float>(Mode::FOLLOW_ACTOR);
        QuestAliasHelpers::putFirst(argActor, quest);
        reevaluate(argActor);
        return true;
    }

    bool OrderQuest::wait(RE::Actor& argActor) {
        // The point is fixed where the actor stands now.
        if (!holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker) {
            return false;
        }
        auto* marker = placePoint(argActor, argActor.GetPosition(), markerBase, "wait_point");
        return marker && fillPoint(argActor, *marker, Mode::WAIT, "wait_point");
    }

    bool OrderQuest::walkBeside(RE::Actor& argActor, RE::TESObjectREFR& argObject) {
        // The point is on the straight line from the object to the actor, at the object's height. The exact Sleep package
        // is the one order package whose first procedure is Travel to alias 1 (HoldPosition and Sit never travel to a
        // plain marker), so its mode carries the walk; the step ends the order on arrival, before its Sleep procedure.
        if (!hasExactSleep() || !holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker) {
            return false;
        }
        auto spot = argObject.GetPosition();
        const auto from = argActor.GetPosition();
        const float dx = from.x - spot.x;
        const float dy = from.y - spot.y;
        const float length = std::sqrt(dx * dx + dy * dy);
        if (std::isfinite(length) && length > BESIDE_DISTANCE) {
            spot.x += dx / length * BESIDE_DISTANCE;
            spot.y += dy / length * BESIDE_DISTANCE;
        }
        auto* marker = placePoint(argObject, spot, markerBase, "walk_point");
        return marker && fillPoint(argActor, *marker, Mode::SLEEP, "walk_point");
    }

    bool OrderQuest::sit(RE::Actor& argActor, RE::TESObjectREFR& argSeat) {
        // The seat is someone else's furniture: it is only put in alias 1, never created or deleted.
        if (!hasSit() || !holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker || argSeat.IsDisabled() || argSeat.IsDeleted()) {
            return false;
        }
        return fillPoint(argActor, argSeat, Mode::SIT, "seat");
    }

    bool OrderQuest::sitOnGround(RE::Actor& argActor) {
        // The ground seat is CHIM's own, like the Wait marker, and is deleted when the order ends.
        if (!hasGroundSeat() || !holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker) {
            return false;
        }
        auto* seat = placePoint(argActor, argActor.GetPosition(), groundSeatBase, "ground_seat");
        return seat && fillPoint(argActor, *seat, Mode::SIT, "ground_seat");
    }

    bool OrderQuest::sleepOnBed(RE::Actor& argActor, RE::TESObjectREFR& argBed) {
        // The bed is someone else's furniture: it is only put in alias 1, never created or deleted.
        if (!hasExactSleep() || !holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker || argBed.IsDisabled() || argBed.IsDeleted()) {
            return false;
        }
        return fillPoint(argActor, argBed, Mode::SLEEP, "bed");
    }

    bool OrderQuest::sleepAtPlace(RE::Actor& argActor) {
        // The anchor is CHIM's own, like the Wait marker, and is deleted when the order ends. The mode
        // is the fallback sleep package, so a Wait package cannot run for this order.
        if (!hasSleepFallback() || !holdsOrder(argActor) || binding(MARKER_ALIAS) || createdMarker) {
            return false;
        }
        auto* anchor = placePoint(argActor, argActor.GetPosition(), markerBase, "sleep_anchor");
        return anchor && fillPoint(argActor, *anchor, Mode::SLEEP_FALLBACK, "sleep_anchor");
    }

    RE::TESObjectREFR* OrderQuest::placePoint(RE::TESObjectREFR& argNear, const RE::NiPoint3& argAnchor, RE::TESBoundObject* argBase, const char* argWhat) {
        // Placed in argNear's cell and worldspace.
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* cell = argNear.GetParentCell();
        if (!data || !cell || !argBase) {
            return nullptr;
        }
        const auto handle = data->CreateReferenceAtLocation(argBase, argAnchor, argNear.GetAngle(), cell, argNear.GetWorldspace(), nullptr, nullptr, {},
            false, true);
        const auto created = handle.get();
        if (!created) {
            spdlog::warn("companion_orders_point_refused point={} reason=not_created", argWhat);
            return nullptr;
        }
        // From here the point is CHIM's: release() deletes it even when a check below fails.
        createdMarker = {handle, created->GetFormID()};
        if (created->GetBaseObject() != argBase || created->GetFormID() < 0xFF000000 || created->GetParentCell() != cell ||
            created->GetPosition().GetDistance(argAnchor) > 1.0f) {
            spdlog::warn("companion_orders_point_refused point={} reason=differs", argWhat);
            return nullptr;
        }
        return created.get();
    }

    bool OrderQuest::fillPoint(RE::Actor& argActor, RE::TESObjectREFR& argPoint, Mode argMode, const char* argWhat) {
        // The alias must then hold exactly this reference, and the reference only CHIM's alias entry.
        fill(quest, MARKER_ALIAS, &argPoint);
        if (binding(MARKER_ALIAS) != RE::ObjectRefHandle(&argPoint) || !holdsMarkerAlias(argPoint)) {
            spdlog::warn("companion_orders_point_refused point={} reason=fill_unconfirmed", argWhat);
            return false;
        }
        mode->value = static_cast<float>(argMode);
        QuestAliasHelpers::putFirst(argActor, quest);
        reevaluate(argActor);
        return true;
    }

    OrderQuest::Release OrderQuest::clearPoint() {
        // Mode off first, so no package uses the point while it goes. CHIM's own alias is cleared for
        // any reference; only the recorded point CHIM created is disabled and deleted.
        if (!isQualified()) {
            return Release::FAILED;
        }
        disableMode();
        // Neither step needs the point's cell: waiting for it kept the slot taken for as long as the
        // player stayed away, and for good when that cell never loaded again.
        if (const auto point = binding(MARKER_ALIAS)) {
            auto* alias = markerAlias();
            if (!alias) {
                hold = "point_alias_differs";
                return Release::FAILED;
            }
            clear(quest, alias);
            if (binding(MARKER_ALIAS)) {
                hold = "point_clear_unconfirmed";
                spdlog::warn("companion_orders_point_refused reason=clear_unconfirmed");
                return Release::FAILED;
            }
            if (point != createdMarker.handle) {
                spdlog::info("companion_orders_point_cleared deleted=false reason=not_created_here");
            }
        }
        if (createdMarker) {
            if (auto* marker = resolveOwned(createdMarker.handle, createdMarker.formId)) {
                marker->Disable();
                marker->SetDelete(true);
            } else {
                spdlog::info("companion_orders_point_left slot={} point={:08X} reason=not_resolved", slotNumber, createdMarker.formId);
            }
            createdMarker = {};
        }
        return Release::DONE;
    }

    OrderQuest::Release OrderQuest::release() {
        // The checked sequence: mode off, actor alias, AI choice, then the Wait point. Authority comes
        // from the ledger; only a scrub may clear a saved fill CHIM did not record.
        if (!isQualified()) {
            return Release::FAILED;
        }
        resetPace();
        disableMode();
        hold = "";

        // Alias 1 on a targeted order is a borrowed actor. Clear our fill even after the target's
        // handle stops resolving, without touching the actor or delaying the giver's own cleanup.
        if (followTarget) {
            const auto bound = binding(MARKER_ALIAS);
            if (bound && bound != followTarget) {
                hold = "target_alias_changed";
                return Release::FAILED;
            }
            if (bound) {
                auto* alias = markerAlias();
                if (!alias) {
                    hold = "point_alias_differs";
                    return Release::FAILED;
                }
                clear(quest, alias);
                if (binding(MARKER_ALIAS)) {
                    hold = "point_clear_unconfirmed";
                    return Release::FAILED;
                }
            }
            followTarget = {};
        }
        if (const auto bound = binding(ACTOR_ALIAS); bound || boundActor) {
            if (bound && bound != boundActor.handle && (boundActor || !scrub)) {
                hold = "alias_holds_other_reference";
                spdlog::warn("companion_orders_release_refused reason=alias_holds_other_reference slot={}", slotNumber);
                return Release::FAILED;
            }
            auto* reference = bound ? bound.get().get() : nullptr;
            if (boundActor) {
                reference = resolveOwned(boundActor.handle, boundActor.formId);
            }
            auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
            if (!actor) {
                // The actor no longer exists as a reference, so it has no alias entry or package to check.
                if (bound) {
                    auto* alias = actorAlias();
                    if (!alias) {
                        hold = "actor_alias_differs";
                        return Release::FAILED;
                    }
                    clear(quest, alias);
                    if (binding(ACTOR_ALIAS)) {
                        hold = "actor_clear_unconfirmed";
                        return Release::FAILED;
                    }
                }
                spdlog::info("companion_orders_actor_gone slot={} npc={:08X}", slotNumber, boundActor.formId);
                boundActor = {};
            }
            const auto before = actor ? entries(*actor) : AliasEntries{};
            if (actor && bound) {
                // A scrub may also clear the Follow and Wait entry of a save made before the Sit package.
                if (!before.ownExact && !(scrub && !boundActor && before.ownEarlier)) {
                    hold = "alias_entry_not_owned";
                    spdlog::warn("companion_orders_release_refused reason=alias_entry_not_owned slot={}", slotNumber);
                    logEntries(*actor);
                    return Release::FAILED;
                }
                auto* alias = actorAlias();
                if (!alias) {
                    hold = "actor_alias_differs";
                    return Release::FAILED;
                }
                clear(quest, alias);
                const auto after = entries(*actor);
                if (binding(ACTOR_ALIAS) || after.own || after.foreign != before.foreign) {
                    hold = "actor_clear_unconfirmed";
                    spdlog::warn("companion_orders_release_refused reason=actor_clear_unconfirmed slot={}", slotNumber);
                    return Release::FAILED;
                }
            } else if (actor && before.own) {
                hold = "alias_entry_without_fill";
                spdlog::warn("companion_orders_release_refused reason=alias_entry_without_fill slot={}", slotNumber);
                return Release::FAILED;
            }
            if (actor) {
                releasedActor = {referenceHandle(*actor), actor->GetFormID()};
                boundActor = {};
                reevaluate(*actor);
            }
        }
        if (releasedActor) {
            // A loaded actor must have dropped CHIM's package. An unloaded one chooses again when the
            // engine next runs its AI: its alias entry is gone, so CHIM's package is not among its
            // choices. Until then touches() keeps every slot from binding that same actor.
            auto* reference = resolveOwned(releasedActor.handle, releasedActor.formId);
            auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
            if (actor && hasReadableProcess(*actor) && runsOwnPackage(*actor)) {
                hold = "still_runs_order_package";
                return Release::PENDING;
            }
            releasedActor = {};
        }
        // The point last, through the same steps a change of point uses.
        if (const auto outcome = clearPoint(); outcome != Release::DONE) {
            return outcome;
        }
        scrub = false;
        return Release::DONE;
    }

    RE::FormID OrderQuest::heldActorId() const {
        // The alias first: in a scrub the ledger is empty.
        if (quest) {
            if (const auto reference = binding(ACTOR_ALIAS).get()) {
                return reference->GetFormID();
            }
        }
        return boundActor ? boundActor.formId : releasedActor.formId;
    }

    RE::ObjectRefHandle OrderQuest::binding(std::uint32_t argId) const {
        // Reads the alias fill without changing it.
        const RE::ObjectRefHandle handle = quest->GetAliasedRef(argId);
        return handle;
    }

    OrderQuest::AliasEntries OrderQuest::entries(RE::Actor& argActor) const {
        // Reads the actor's alias list under its lock. CHIM's entry must carry exactly the selected
        // set's Follow, Wait and (when the set has it) Sit packages, once each; their order in the list
        // is not relied on. Only CHIM's own quest and alias count as CHIM's entry. A Background Life
        // slot and the schedule quest are not counted as foreign: an order releases them before binding.
        AliasEntries found;
        auto* extra = argActor.extraList.GetByType<RE::ExtraAliasInstanceArray>();
        if (!extra) {
            return found;
        }
        const auto* ownActorAlias = actorAlias();
        const auto same = [](const RE::TESPackage* argPackage, const RE::TESPackage* argExpected) {
            return argPackage && argPackage->GetFormID() == argExpected->GetFormID() && argPackage->ownerQuest == argExpected->ownerQuest;
        };
        const RE::BSReadLockGuard lock(extra->lock);
        for (const auto* entry : extra->aliases) {
            // A Background Life slot or the schedule quest is not foreign: an order releases it before binding.
            if (entry && entry->quest != quest && (BglDrive::get().ownsQuest(entry->quest) || ScheduleTask::get().ownsQuest(entry->quest))) {
                continue;
            }
            if (!entry || entry->quest != quest || !ownActorAlias || entry->alias != ownActorAlias) {
                ++found.foreign;
                continue;
            }
            const auto* packages = entry->instancedPackages;
            const auto count = [packages, &same](const RE::TESPackage* argExpected) {
                return std::count_if(packages->begin(), packages->end(), [&](const RE::TESPackage* argPackage) { return same(argPackage, argExpected); });
            };
            // A save made before Sit, or before the follow-actor package, still holds the shorter list.
            // That shorter list is accepted only while scrubbing; a new bind has to carry the packages
            // this plugin's quest actually gives the actor.
            const bool followAndWait = !found.own && packages && count(followPackage) == 1 && count(waitPackage) == 1;
            if (followAndWait) {
                const auto size = packages->size();
                const auto sitCount = sitPackage ? count(sitPackage) : 0;
                const auto actorCount = followActorPackage ? count(followActorPackage) : 0;
                // No qualified sleep package adds nothing, so the lists below stay the pre-sleep ones.
                const std::size_t sleepAdded = (sleepPackage ? 1u : 0u) + (sleepFallbackPackage ? 1u : 0u);
                const bool sleepListed = (!sleepPackage || count(sleepPackage) == 1) && (!sleepFallbackPackage || count(sleepFallbackPackage) == 1);
                const bool sleepAbsent = (!sleepPackage || count(sleepPackage) == 0) && (!sleepFallbackPackage || count(sleepFallbackPackage) == 0);
                if (followActorPackage && sitPackage) {
                    found.ownExact = sleepListed && size == 4 + sleepAdded && sitCount == 1 && actorCount == 1;
                    found.ownEarlier = sleepAbsent && actorCount == 0 && ((size == 3 && sitCount == 1) || (size == 2 && sitCount == 0));
                    if (sleepAdded != 0) {
                        found.ownEarlier = found.ownEarlier || (sleepAbsent && size == 4 && sitCount == 1 && actorCount == 1);
                    }
                } else if (followActorPackage) {
                    found.ownExact = sleepListed && size == 3 + sleepAdded && actorCount == 1 && sitCount == 0;
                    found.ownEarlier = sleepAbsent && size == 2 && actorCount == 0;
                    if (sleepAdded != 0) {
                        found.ownEarlier = found.ownEarlier || (sleepAbsent && size == 3 && actorCount == 1 && sitCount == 0);
                    }
                } else if (sitPackage) {
                    found.ownExact = sleepListed && size == 3 + sleepAdded && sitCount == 1;
                    found.ownEarlier = sleepAbsent && size == 2 && sitCount == 0;
                    if (sleepAdded != 0) {
                        found.ownEarlier = found.ownEarlier || (sleepAbsent && size == 3 && sitCount == 1);
                    }
                } else {
                    found.ownExact = sleepListed && size == 2 + sleepAdded;
                    if (sleepAdded != 0) {
                        found.ownEarlier = sleepAbsent && size == 2;
                    }
                }
            }
            found.own = true;
        }
        return found;
    }

    void OrderQuest::logEntries(RE::Actor& argActor) const {
        // One line per alias entry, with every package it carries, for diagnosing a refused bind.
        const auto expected = [](const RE::TESPackage* argPackage) { return argPackage ? argPackage->GetFormID() : 0u; };
        spdlog::info(
            "companion_orders_expected follow={:08X} wait={:08X} sit={:08X} follow_actor={:08X} sleep={:08X} sleep_fallback={:08X} quest={:08X}",
            expected(followPackage), expected(waitPackage), expected(sitPackage), expected(followActorPackage), expected(sleepPackage),
            expected(sleepFallbackPackage), quest ? quest->GetFormID() : 0u);
        auto* extra = argActor.extraList.GetByType<RE::ExtraAliasInstanceArray>();
        if (!extra) {
            spdlog::info("companion_orders_entry npc={:08X} none", argActor.GetFormID());
            return;
        }
        const auto* ownActorAlias = actorAlias();
        const RE::BSReadLockGuard lock(extra->lock);
        for (const auto* entry : extra->aliases) {
            if (!entry) {
                spdlog::info("companion_orders_entry npc={:08X} null", argActor.GetFormID());
                continue;
            }
            std::string packages;
            if (entry->instancedPackages) {
                for (const auto* package : *entry->instancedPackages) {
                    packages += fmt::format("{}{:08X}/{:08X}", packages.empty() ? "" : ",", package ? package->GetFormID() : 0u,
                        package && package->ownerQuest ? package->ownerQuest->GetFormID() : 0u);
                }
            }
            spdlog::info("companion_orders_entry npc={:08X} quest={:08X} alias={} own={} packages=[{}]", argActor.GetFormID(),
                entry->quest ? entry->quest->GetFormID() : 0u, entry->alias ? entry->alias->aliasID : 0u, entry->quest == quest && ownActorAlias && entry->alias == ownActorAlias,
                packages);
        }
    }

    bool OrderQuest::holdsTargetAlias(RE::TESObjectREFR& argTarget) const {
        // The follow target keeps any alias another quest already gave it. CHIM's own entry must be
        // alias 1 of this quest, once, with no package of its own.
        auto* extra = argTarget.extraList.GetByType<RE::ExtraAliasInstanceArray>();
        if (!extra) {
            return false;
        }
        const auto* ownMarkerAlias = markerAlias();
        const RE::BSReadLockGuard lock(extra->lock);
        bool own = false;
        for (const auto* entry : extra->aliases) {
            if (!entry || entry->quest != quest || !ownMarkerAlias || entry->alias != ownMarkerAlias) {
                continue;
            }
            if (own || (entry->instancedPackages && !entry->instancedPackages->empty())) {
                return false;
            }
            own = true;
        }
        return own;
    }

    bool OrderQuest::holdsMarkerAlias(RE::TESObjectREFR& argMarker) const {
        // The new marker holds alias 1, with no package, and no other alias.
        auto* extra = argMarker.extraList.GetByType<RE::ExtraAliasInstanceArray>();
        if (!extra) {
            return false;
        }
        const RE::BSReadLockGuard lock(extra->lock);
        const auto* entry = extra->aliases.size() == 1 ? extra->aliases[0] : nullptr;
        const auto* ownMarkerAlias = markerAlias();
        return entry && ownMarkerAlias && entry->quest == quest && entry->alias == ownMarkerAlias && (!entry->instancedPackages || entry->instancedPackages->empty());
    }

    bool OrderQuest::runsOwnPackage(RE::Actor& argActor) const {
        // The selected package can hide the other two slots, so all three are read.
        const auto* process = argActor.GetActorRuntimeData().currentProcess;
        const auto* middleHigh = process ? process->middleHigh : nullptr;
        const auto owned = [this](const RE::TESPackage* argPackage) { return argPackage && argPackage->ownerQuest == quest; };
        return owned(argActor.GetCurrentPackage()) || (process && owned(process->currentPackage.package)) ||
               (middleHigh && owned(middleHigh->runOncePackage.package));
    }
}
