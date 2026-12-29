// The NPC schedule task slot. See ScheduleTask.h. The alias fill and clear helpers are
// QuestAliasHelpers (desktop 1.6.1170 and 1.5.97, and VR), and the session check is the one
// schedule.clock.get uses. Package location inputs are checked by the generator; this file checks
// the fields the pinned SDK exposes, then refuses the slot when they differ.

#include "features/schedule/ScheduleTask.h"
#include "skyrim/PluginForms.h"

#include "features/npcs/NpcControl.h"
#include "features/bgl/BglDrive.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/ScheduleClockRpc.h"
#include "features/saves/SaveState.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PlayerFollowers.h"

#include <array>
#include <cmath>
#include <limits>
#include <string_view>

namespace chim {
    namespace {
        constexpr std::uint32_t ACTOR_ALIAS = 0;
        constexpr std::uint32_t TARGET_ALIAS = 1;
        constexpr std::uint32_t ACTOR_ALIAS_FLAGS = (1u << 1) | (1u << 18);
        constexpr std::uint32_t TARGET_ALIAS_FLAGS = 1u << 1;
        constexpr auto MODE_NAME = "CHIM_ScheduleMode";
        constexpr auto QUEST_NAME = "CHIM_ScheduleQuest";
        constexpr std::string_view ACTOR_ALIAS_NAME = "ScheduleActor";
        constexpr std::string_view TARGET_ALIAS_NAME = "ScheduleTarget";
        // Below the order quests (100), the same as Background Life. Read and checked, never changed.
        constexpr std::int8_t QUEST_PRIORITY = 99;
        constexpr RE::FormID TRAVEL_TEMPLATE_ID = 0x16FAA;
        constexpr RE::FormID STAY_TEMPLATE_ID = 0x1C254;
        constexpr std::uint16_t TRAVEL_INPUTS = 3;
        constexpr std::uint16_t STAY_INPUTS = 12;
        // XMarker and XMarkerHeading, the only bases a schedule target may use.
        constexpr std::array<RE::FormID, 2> MARKER_BASE_IDS = {0x3B, 0x34};
        constexpr std::array<std::string_view, 2> CHIM_PLUGINS = {"CHIM.esp", "CHIM_CompanionOrders.esp"};
        constexpr auto TOKEN_FIELD = "operation_token";

        // The operation token of a call: 1 to TOKEN_MAX letters, digits, '.', '_', ':' or '-'.
        std::optional<std::string> tokenOf(const nlohmann::json& argParams) {
            const auto value = argParams.find(TOKEN_FIELD);
            if (value == argParams.end() || !value->is_string()) {
                return std::nullopt;
            }
            const auto& token = value->get_ref<const std::string&>();
            if (token.empty() || token.size() > ScheduleTask::TOKEN_MAX) {
                return std::nullopt;
            }
            for (const auto character : token) {
                const bool allowed = (character >= 'a' && character <= 'z') || (character >= 'A' && character <= 'Z') ||
                                     (character >= '0' && character <= '9') || character == '.' || character == '_' || character == ':' ||
                                     character == '-';
                if (!allowed) {
                    return std::nullopt;
                }
            }
            return token;
        }

        // A JSON integer that fits in int64, or nothing. Floats and values past int64 are refused.
        std::optional<std::int64_t> integerOf(const nlohmann::json& argValue) {
            if (!argValue.is_number_integer()) {
                return std::nullopt;
            }
            if (argValue.is_number_unsigned()) {
                const auto wide = argValue.get<std::uint64_t>();
                if (wide > static_cast<std::uint64_t>(std::numeric_limits<std::int64_t>::max())) {
                    return std::nullopt;
                }
                return static_cast<std::int64_t>(wide);
            }
            return argValue.get<std::int64_t>();
        }

        // The placed reference {"plugin", "refid"} names. argMalformed is set when the object is not
        // that shape. The result is null when no such reference exists, it was created at runtime, or it is deleted.
        RE::TESObjectREFR* placedReference(const nlohmann::json& argReference, bool& argMalformed) {
            argMalformed = true;
            if (!argReference.is_object() || argReference.size() != 2) {
                return nullptr;
            }
            const auto plugin = argReference.find("plugin");
            const auto refid = argReference.find("refid");
            if (plugin == argReference.end() || refid == argReference.end() || !plugin->is_string() || !refid->is_string() ||
                plugin->get_ref<const std::string&>().empty()) {
                return nullptr;
            }
            const auto local = ReferenceResolver::parseRid(refid->get_ref<const std::string&>());
            if (!local) {
                return nullptr;
            }
            argMalformed = false;
            auto* data = RE::TESDataHandler::GetSingleton();
            // A placed NPC has record type ACHR. The typed REFR lookup excludes actors.
            auto* form = data ? PluginForms::lookup(*data, *local, plugin->get_ref<const std::string&>()) : nullptr;
            auto* found = form ? form->As<RE::TESObjectREFR>() : nullptr;
            if (!found || ReferenceResolver::isRuntimeForm(found->GetFormID()) || found->IsDeleted()) {
                return nullptr;
            }
            // LookupForm keeps the low 24 bits, or the low 12 for a light plugin. A longer refid
            // must not resolve to that other record. The named id has to be the resolved local id.
            if (ReferenceResolver::localFormId(found->GetFormID()) != *local) {
                return nullptr;
            }
            return found;
        }

        // True when argActor holds an alias of a CHIM quest other than the schedule quest.
        bool holdsOtherChimAlias(RE::Actor& argActor, const ScheduleTask& argTask) {
            auto* extra = argActor.extraList.GetByType<RE::ExtraAliasInstanceArray>();
            if (!extra) {
                return false;
            }
            const RE::BSReadLockGuard lock(extra->lock);
            for (const auto* entry : extra->aliases) {
                const auto* file = entry && entry->quest ? entry->quest->GetFile(0) : nullptr;
                if (!file || argTask.ownsQuest(entry->quest)) {
                    continue;
                }
                for (const auto name : CHIM_PLUGINS) {
                    if (file->GetFilename() == name) {
                        return true;
                    }
                }
            }
            return false;
        }

        // A dialogue or tracking alias alone does not own movement. Protect current quest
        // packages and every alias carrying packages, even when it is temporarily inactive.
        std::optional<int> foreignQuestPriority(RE::Actor& argActor, const ScheduleTask& argTask) {
            auto* extra = argActor.extraList.GetByType<RE::ExtraAliasInstanceArray>();
            if (!extra) {
                return std::nullopt;
            }
            const auto* package = argActor.GetCurrentPackage();
            std::optional<int> strongest;
            const RE::BSReadLockGuard lock(extra->lock);
            for (const auto* entry : extra->aliases) {
                if (!entry || !entry->quest || argTask.ownsQuest(entry->quest)) {
                    continue;
                }
                if ((!package || package->ownerQuest != entry->quest) &&
                    (!entry->instancedPackages || entry->instancedPackages->empty())) {
                    continue;
                }
                const auto* file = entry->quest->GetFile(0);
                bool chim = false;
                if (file) {
                    for (const auto name : CHIM_PLUGINS) {
                        if (file->GetFilename() == name) {
                            chim = true;
                        }
                    }
                }
                if (chim) {
                    continue;
                }
                const auto priority = static_cast<int>(entry->quest->data.priority);
                if (!strongest || priority > *strongest) {
                    strongest = priority;
                }
            }
            return strongest;
        }

        // Why argActor no longer belongs to the schedule, or nullptr.
        const char* takeoverOf(RE::Actor& argActor, const ScheduleTask& argTask) {
            if (argActor.IsDead()) {
                return "dead";
            }
            if (argActor.IsDisabled()) {
                return "disabled";
            }
            if (argActor.IsCommandedActor()) {
                return "commanded";
            }
            if (PlayerFollowers::standingOf(argActor) == PlayerFollowers::Standing::ACTIVE) {
                return "player_follower";
            }
            return holdsOtherChimAlias(argActor, argTask) ? "chim_controlled" : nullptr;
        }

        // True when argTarget's base is XMarker or XMarkerHeading.
        bool isMarker(RE::TESObjectREFR& argTarget) {
            const auto* base = argTarget.GetBaseObject();
            if (!base) {
                return false;
            }
            for (const auto id : MARKER_BASE_IDS) {
                if (base->GetFormID() == id) {
                    return true;
                }
            }
            return false;
        }

        // Asks the AI to choose its package again now, whenever the actor has a process.
        void reevaluate(RE::Actor& argActor) {
            if (argActor.GetActorRuntimeData().currentProcess) {
                argActor.EvaluatePackage(true, false);
            }
        }

        // The handle as an alias stores it (a reference handle, not an actor handle).
        RE::ObjectRefHandle referenceHandle(RE::TESObjectREFR& argReference) {
            return RE::ObjectRefHandle(&argReference);
        }

        // The reference argHandle names, only while it still has argFormId.
        RE::TESObjectREFR* resolve(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId) {
            const auto reference = argHandle.get();
            return reference && reference->GetFormID() == argFormId ? reference.get() : nullptr;
        }

        // A persistent reference in an exterior cell that is not loaded has no parent cell, only the one the save keeps.
        RE::TESObjectCELL* cellOf(const RE::TESObjectREFR& argReference) {
            auto* cell = argReference.GetParentCell();
            return cell ? cell : argReference.GetSaveParentCell();
        }

        // The distance between two references in the same interior cell or the same exterior world.
        std::optional<float> sameAreaDistance(RE::TESObjectREFR& argFrom, RE::TESObjectREFR& argTo) {
            const auto* fromCell = cellOf(argFrom);
            const auto* toCell = cellOf(argTo);
            if (!fromCell || !toCell) {
                return std::nullopt;
            }
            const bool sameInterior = fromCell->IsInteriorCell() && fromCell == toCell;
            const auto* world = argFrom.GetWorldspace();
            const bool sameWorld = !fromCell->IsInteriorCell() && !toCell->IsInteriorCell() && world && world == argTo.GetWorldspace();
            if (!sameInterior && !sameWorld) {
                return std::nullopt;
            }
            const auto distance = argFrom.GetPosition().GetDistance(argTo.GetPosition());
            return std::isfinite(distance) ? std::optional(distance) : std::nullopt;
        }

        // True when argActor is loaded, at argTarget, on the Stay package, and not fighting or in a scene.
        // Any one miss breaks a Stay watch. The package's own conditions are not treated as proof.
        // With argOffscreen an unloaded NPC counts by its position, and may have no running package
        // until it loads again; another package is still a miss.
        bool stayObserved(RE::Actor& argActor, RE::TESObjectREFR& argTarget, const RE::TESPackage* argStay, bool argOffscreen) {
            const auto* state = argActor.AsActorState();
            const bool attacking = state && state->GetAttackState() != RE::ATTACK_STATE_ENUM::kNone;
            const bool loaded = argActor.Is3DLoaded();
            if (attacking || argActor.IsInCombat() || argActor.GetCurrentScene() || (!loaded && !argOffscreen)) {
                return false;
            }
            const auto* package = argActor.GetCurrentPackage();
            if (!argStay || (package && package != argStay) || (!package && loaded)) {
                return false;
            }
            const auto distance = sameAreaDistance(argActor, argTarget);
            return distance && *distance <= ScheduleTask::STAY_RADIUS;
        }

        // The session fields and the token of a call, repeated at the start of every answer.
        nlohmann::json echoOf(const nlohmann::json& argParams) {
            return {{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")},
                {TOKEN_FIELD, argParams.at(TOKEN_FIELD)}};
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

        // True when argPackage is owned by argQuest, neutral, any time, the expected template and
        // input count, and gated on argGlobal == argMode, not in combat and not in a scene.
        bool packageMatches(const RE::TESPackage* argPackage, const RE::TESFile* argFile, const RE::TESQuest* argQuest,
            const RE::TESGlobal* argGlobal, float argMode, RE::FormID argTemplate, std::uint16_t argInputs) {
            if (!argPackage || !onlyFrom(*argPackage, argFile) || argPackage->ownerQuest != argQuest ||
                argPackage->packData.packType != RE::PACKAGE_TYPE::kPackage || argPackage->packData.packFlags.underlying() != 0 ||
                argPackage->packData.foBehaviorFlags.underlying() != 0) {
                return false;
            }
            const auto& schedule = argPackage->packSched.psData;
            const auto* custom = skyrim_cast<RE::TESCustomPackageData*>(argPackage->data);
            if (schedule.month != -1 || schedule.dayOfWeek.underlying() != -1 || schedule.date != 0 || schedule.hour != -1 ||
                schedule.minute != -1 || schedule.duration != 0 || !custom || !custom->templateParent ||
                custom->templateParent->GetFormID() != argTemplate || custom->data.dataSize != argInputs) {
                return false;
            }
            const auto* first = argPackage->packConditions.head;
            const auto* second = first ? first->next : nullptr;
            const auto* third = second ? second->next : nullptr;
            using Function = RE::FUNCTION_DATA::FunctionID;
            return conditionIs(first, Function::kGetGlobalValue, argGlobal, argMode) && conditionIs(second, Function::kIsInCombat, nullptr, 0.0f) &&
                   conditionIs(third, Function::kIsInScene, nullptr, 0.0f) && third && !third->next;
        }

        // The reference alias argId when it has that id, flags, name and argQuest as its owner.
        RE::BGSRefAlias* ownAlias(RE::TESQuest& argQuest, std::uint32_t argId, std::uint32_t argFlags, std::string_view argName) {
            if (argId >= argQuest.aliases.size()) {
                return nullptr;
            }
            auto* alias = argQuest.aliases[argId];
            if (!alias || alias->GetVMTypeID() != RE::BGSRefAlias::VMTYPEID || alias->owningQuest != &argQuest || alias->aliasID != argId ||
                static_cast<std::uint32_t>(*alias->flags) != argFlags || !alias->aliasName.c_str() || std::string_view(alias->aliasName.c_str()) != argName) {
                return nullptr;
            }
            return static_cast<RE::BGSRefAlias*>(alias);
        }
    }

    ScheduleTask* ScheduleTask::slots() {
        // Each quest owns its aliases, retries and cleanup independently on the game thread.
        static ScheduleTask pool[SLOT_COUNT];
        return pool;
    }

    ScheduleTask& ScheduleTask::get() {
        // Existing callers use the first slot to access the pool.
        return slots()[0];
    }

    ScheduleTask& ScheduleTask::forToken(const std::string& argToken) {
        // Resolve retries and terminal receipts before considering an unused quest.
        ScheduleTask* freeSlot = nullptr;
        for (std::size_t index = 0; index < SLOT_COUNT; ++index) {
            auto& slot = slots()[index];
            if ((slot.owner && slot.owner->token == argToken) || slot.retiredEntry(argToken)) {
                return slot;
            }
            if (!freeSlot && slot.available && !slot.owner && !slot.blocked && slot.hasRetiredRoom()) {
                freeSlot = &slot;
            }
        }
        return freeSlot ? *freeSlot : get();
    }

    void ScheduleTask::installRpc() {
        // All four read or change engine state, so they run on the game thread as bound tasks,
        // whether or not the player update hook is installed. The dispatcher keeps the connection
        // each call arrived on and skips that call, before the slot is read or written, when the
        // connection has been replaced. It still refuses them across a load.
        auto& dispatcher = RpcDispatcher::get();
        dispatcher.add(APPLY_METHOD, RpcDispatcher::Thread::BoundTask, apply);
        dispatcher.add(STATUS_METHOD, RpcDispatcher::Thread::BoundTask, status);
        dispatcher.add(RELEASE_METHOD, RpcDispatcher::Thread::BoundTask, release);
        dispatcher.add(ARRIVE_METHOD, RpcDispatcher::Thread::BoundTask, arrive);
    }

    bool ScheduleTask::install() {
        // A CHIM.esp generated before the schedule quest has no record at FIRST_ID, and the slot stays off.
        available = false;
        auto* data = RE::TESDataHandler::GetSingleton();
        const auto* file = data ? PluginForms::loadedFile(*data, PLUGIN) : nullptr;
        if (!file || !PluginForms::lookup(*data, FIRST_ID, PLUGIN)) {
            spdlog::info("schedule_task_unavailable reason=records_missing plugin={} first_id={:03X}", PLUGIN, FIRST_ID);
            return false;
        }
        const auto found = QuestAliasHelpers::find("schedule_task", true, true);
        if (!found) {
            return false;
        }
        std::size_t count = 0;
        for (std::size_t index = 0; index < SLOT_COUNT; ++index) {
            auto& slot = slots()[index];
            slot.available = slot.qualify(*file, index);
            if (slot.available) {
                slot.helpers = *found;
                ++count;
            }
        }
        spdlog::info("schedule_task_qualified plugin={} slots={} runtime={}", PLUGIN, count, REL::Module::get().version().string("."));
        return count != 0;
    }

    bool ScheduleTask::qualify(const RE::TESFile& argFile, std::size_t argIndex) {
        // Slot one predates Interact. The other nine follow the narration speaker.
        const auto first = argIndex == 0 ? FIRST_ID : static_cast<RE::FormID>(0x8C0 + (argIndex - 1) * 4);
        const auto suffix = std::to_string(argIndex + 1);
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* foundMode = PluginForms::lookup<RE::TESGlobal>(*data, first, PLUGIN);
        auto* foundQuest = PluginForms::lookup<RE::TESQuest>(*data, first + 1, PLUGIN);
        auto* foundTravel = PluginForms::lookup<RE::TESPackage>(*data, first + 2, PLUGIN);
        auto* foundStay = PluginForms::lookup<RE::TESPackage>(*data, first + 3, PLUGIN);
        const auto named = [](const RE::TESForm* argForm, std::string_view argName) {
            const char* editorId = argForm ? argForm->GetFormEditorID() : nullptr;
            return editorId && std::string_view(editorId) == argName;
        };
        if (!foundMode || !foundQuest || !onlyFrom(*foundMode, &argFile) || !onlyFrom(*foundQuest, &argFile) || !named(foundMode, MODE_NAME + suffix) ||
            !named(foundQuest, QUEST_NAME + suffix) || foundMode->value != static_cast<float>(Mode::NONE)) {
            spdlog::warn("schedule_task_unavailable reason=records_differ");
            return false;
        }
        if (foundQuest->data.priority != QUEST_PRIORITY) {
            spdlog::warn("schedule_task_unavailable reason=priority_differs priority={} required={}", static_cast<int>(foundQuest->data.priority),
                static_cast<int>(QUEST_PRIORITY));
            return false;
        }
        auto* foundActorAlias =
            foundQuest->aliases.size() == 2 ? ownAlias(*foundQuest, ACTOR_ALIAS, ACTOR_ALIAS_FLAGS, ACTOR_ALIAS_NAME) : nullptr;
        auto* foundTargetAlias = foundActorAlias ? ownAlias(*foundQuest, TARGET_ALIAS, TARGET_ALIAS_FLAGS, TARGET_ALIAS_NAME) : nullptr;
        if (!foundTargetAlias) {
            spdlog::warn("schedule_task_unavailable reason=aliases_differ");
            return false;
        }
        if (!packageMatches(foundTravel, &argFile, foundQuest, foundMode, static_cast<float>(Mode::TRAVEL), TRAVEL_TEMPLATE_ID, TRAVEL_INPUTS) ||
            !packageMatches(foundStay, &argFile, foundQuest, foundMode, static_cast<float>(Mode::STAY), STAY_TEMPLATE_ID, STAY_INPUTS)) {
            spdlog::warn("schedule_task_unavailable reason=package_differs");
            return false;
        }
        mode = foundMode;
        quest = foundQuest;
        actorAlias = foundActorAlias;
        targetAlias = foundTargetAlias;
        travel = foundTravel;
        stay = foundStay;
        return true;
    }

    void ScheduleTask::onGameStarted(bool argLoaded) {
        // Apply the lifecycle event to the relevant quests, including saved alias fills.
        for (std::size_t index = 0; index < SLOT_COUNT; ++index) {
            slots()[index].resetSlot(argLoaded);
        }
    }

    void ScheduleTask::resetSlot(bool argLoaded) {
        // The old owner's session ended with its world. After a failed load no quest is started and
        // no global or alias is written. Otherwise the mode goes off before a saved package can run.
        owner.reset();
        retired.clear();
        startRequested = false;
        blocked = false;
        worldLoaded = argLoaded;
        scrubPending = available;
        if (!available) {
            return;
        }
        if (!argLoaded) {
            spdlog::info("schedule_task_cleanup_deferred reason=load_failed");
            return;
        }
        mode->value = static_cast<float>(Mode::NONE);
        settle();
    }

    bool ScheduleTask::ownsQuest(const RE::TESQuest* argQuest) const {
        // Only the qualified quest counts. An unqualified record is not this slot's.
        for (std::size_t index = 0; index < SLOT_COUNT; ++index) {
            if (argQuest && slots()[index].quest == argQuest) {
                return true;
            }
        }
        return false;
    }

    bool ScheduleTask::controls(RE::FormID argActor) const {
        // Prevent two simultaneous movement owners for the same reference.
        for (std::size_t index = 0; index < SLOT_COUNT; ++index) {
            const auto& current = slots()[index].owner;
            if (current && current->actorId == argActor) {
                return true;
            }
        }
        return false;
    }

    void ScheduleTask::onPlayerUpdate() {
        // Apply the lifecycle event to the relevant quests, including saved alias fills.
        for (std::size_t index = 0; index < SLOT_COUNT; ++index) {
            slots()[index].updateSlot();
        }
    }

    void ScheduleTask::updateSlot() {
        // The player update is the clock the server does not have to call. A failed load and an idle
        // slot return before any quest global or alias is written. Companion orders release first.
        if (!ActorCondition::onMainThread() || !available || !worldLoaded || blocked) {
            return;
        }
        if (!owner && !scrubPending) {
            return;
        }
        if (settle() != Readiness::READY) {
            return;
        }
        serviceOwner();
    }

    bool ScheduleTask::releaseFor(RE::Actor& argActor, const char* argReason) {
        // Apply the lifecycle event to the relevant quests, including saved alias fills.
        for (std::size_t index = 0; index < SLOT_COUNT; ++index) {
            if (slots()[index].releaseActor(argActor, argReason)) {
                return true;
            }
        }
        return false;
    }

    bool ScheduleTask::releaseActor(RE::Actor& argActor, const char* argReason) {
        // The companion order was already admitted. Only this slot is cleared. Nothing is touched
        // after a failed load, before a world has loaded.
        if (!available || !worldLoaded || binding(ACTOR_ALIAS) != referenceHandle(argActor)) {
            return false;
        }
        if (owner && owner->actorId == argActor.GetFormID()) {
            retire(Disposition::PREEMPTED, argReason);
        } else {
            clear(argReason);
        }
        return true;
    }

    bool ScheduleTask::ensureRunning() {
        // Start() is asked once per world. The quest then needs a few frames before it runs.
        if (!quest->IsEnabled() && !startRequested) {
            startRequested = quest->Start();
            spdlog::info("schedule_task_quest_start returned={}", startRequested);
        }
        return quest->IsEnabled() && quest->IsRunning() && !quest->IsStopped();
    }

    RE::ObjectRefHandle ScheduleTask::binding(std::uint32_t argId) const {
        // Reads the alias fill without changing it.
        const RE::ObjectRefHandle handle = quest->GetAliasedRef(argId);
        return handle;
    }

    ScheduleTask::Readiness ScheduleTask::settle() {
        // Nothing is changed before a world loaded, and nothing more once a clear failed. An owner
        // from another session is dropped. A saved fill is cleared once the quest runs.
        if (!worldLoaded) {
            return Readiness::NOT_LOADED;
        }
        if (blocked) {
            return Readiness::BLOCKED;
        }
        if (owner && !LoadEpoch::matches(owner->session)) {
            spdlog::info("schedule_task_owner_dropped reason=stale_session token={}", owner->token);
            clear("stale_session");
        }
        if (scrubPending && !blocked) {
            if (!ensureRunning()) {
                return Readiness::STARTING;
            }
            if (binding(ACTOR_ALIAS) || binding(TARGET_ALIAS)) {
                clear("saved_fill");
            }
            scrubPending = blocked;
        }
        return blocked ? Readiness::BLOCKED : Readiness::READY;
    }

    bool ScheduleTask::clear(const char* argReason) {
        // Mode first, so the package stops while the aliases are emptied.
        mode->value = static_cast<float>(Mode::NONE);
        const auto actorHandle = binding(ACTOR_ALIAS);
        if (actorHandle) {
            helpers.clear(quest, actorAlias);
        }
        if (binding(TARGET_ALIAS)) {
            helpers.clear(quest, targetAlias);
        }
        owner.reset();
        const auto reference = actorHandle.get();
        auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
        if (actor) {
            reevaluate(*actor);
        }
        const bool confirmed = !binding(ACTOR_ALIAS) && !binding(TARGET_ALIAS);
        blocked = blocked || !confirmed;
        if (confirmed) {
            spdlog::info("schedule_task_released actor={:08X} reason={}", actor ? actor->GetFormID() : 0, argReason);
        } else {
            spdlog::warn("schedule_task_release_unconfirmed actor={:08X} reason={}", actor ? actor->GetFormID() : 0, argReason);
        }
        return confirmed;
    }

    bool ScheduleTask::retire(Disposition argDisposition, const char* argReason) {
        // The Stay judgement is copied before the owner is dropped, and it is not revised later.
        // apply() only takes an owner while the ledger has room. If it ever does not, the slot is
        // blocked rather than a token still inside its retry window being forgotten.
        const bool stayComplete = owner->stayComplete;
        if (hasRetiredRoom()) {
            retired.push_back(Retired{owner->token, argDisposition, argReason, std::chrono::steady_clock::now(), stayComplete,
                owner->arrival, owner->actorId, owner->targetId});
            spdlog::info("schedule_task_retired token={} disposition={} reason={} stay_complete={}", owner->token, nameOf(argDisposition),
                argReason, stayComplete);
        } else {
            blocked = true;
            spdlog::error("schedule_task_retired_ledger_full token={} reason={} stay_complete={}", owner->token, argReason, stayComplete);
        }
        return clear(argReason);
    }

    void ScheduleTask::serviceOwner() {
        // One sample of the current owner. Another quest, a direct order or a lost actor ends the
        // task without moving this alias in front of anyone. A Stay past its time always ends here.
        // The first observation must be close to apply time. Any later interruption is permanent.
        if (!owner) {
            return;
        }
        auto* actorReference = resolve(owner->actor, owner->actorId);
        auto* actor = actorReference ? actorReference->As<RE::Actor>() : nullptr;
        if (!actor || binding(ACTOR_ALIAS) != owner->actor || binding(TARGET_ALIAS) != owner->target ||
            mode->value != static_cast<float>(owner->mode)) {
            retire(Disposition::PREEMPTED, "slot_lost");
            return;
        }
        if (const char* takeover = takeoverOf(*actor, *this)) {
            retire(Disposition::PREEMPTED, takeover);
            return;
        }
        if (foreignQuestPriority(*actor, *this)) {
            retire(Disposition::PREEMPTED, "foreign_quest");
            return;
        }
        auto* target = resolve(owner->target, owner->targetId);
        if (!target) {
            retire(Disposition::PREEMPTED, "target_lost");
            return;
        }
        const auto now = SaveState::exactGamets();
        if (!now || *now < 0) {
            retire(Disposition::PREEMPTED, "clock_unavailable");
            return;
        }
        // Neither phase may keep its aliases when the game clock moves backwards.
        if (*now < owner->lastCheckedGamets) {
            retire(Disposition::EXPIRED, "clock_rewound");
            return;
        }
        owner->lastCheckedGamets = *now;
        if (owner->mode == Mode::TRAVEL) {
            if (*now >= owner->untilGamets) {
                retire(Disposition::EXPIRED, "travel_timeout");
                return;
            }
            if (!owner->scheduled || actor->IsInCombat() || actor->GetCurrentScene() ||
                !actor->Is3DLoaded() || actor->GetCurrentPackage() != travel) {
                return;
            }
            const auto distance = sameAreaDistance(*actor, *target);
            if (!distance || *distance > ARRIVAL_DISTANCE) {
                return;
            }
            if (!owner->stayAt) {
                owner->arrival = *now;
                retire(Disposition::RELEASED, "arrived");
                return;
            }
            if (*now < *owner->stayAt) {
                return;
            }
            // The same aliases remain filled. No server round trip can delay the package switch.
            owner->arrival = *now;
            owner->mode = Mode::STAY;
            owner->appliedGamets = *now;
            mode->value = static_cast<float>(Mode::STAY);
            reevaluate(*actor);
            spdlog::info("schedule_task_stay_started token={} gamets={}", owner->token, *now);
            return;
        }
        const bool seen = !owner->stayInterrupted && stayObserved(*actor, *target, stay, owner->offscreen);
        const auto previous = owner->lastStayGamets.value_or(owner->appliedGamets);
        const bool withinGap = *now - previous <= STAY_CONTINUITY_GAMETS;
        if (!withinGap || (owner->lastStayGamets && !seen)) {
            owner->stayInterrupted = true;
        }
        if (*now < owner->untilGamets) {
            if (seen && !owner->stayInterrupted) {
                owner->lastStayGamets = *now;
            }
            return;
        }
        owner->stayComplete = seen && !owner->stayInterrupted && owner->lastStayGamets.has_value();
        spdlog::info("schedule_task_stay_due token={} gamets={} last_sample={} seen={} stay_complete={}", owner->token, *now,
            owner->lastStayGamets.value_or(-1), seen, owner->stayComplete);
        retire(Disposition::EXPIRED, owner->stayComplete ? "stayed" : "expired");
    }

    bool ScheduleTask::hasRetiredRoom() {
        // Entries are oldest first, so only the front can have passed its window.
        const auto now = std::chrono::steady_clock::now();
        while (!retired.empty() && now - retired.front().endedAt >= RETRY_WINDOW) {
            retired.pop_front();
        }
        return retired.size() < RETIRED_MAX;
    }

    const ScheduleTask::Retired* ScheduleTask::retiredEntry(const std::string& argToken) const {
        // An entry past its window but not yet forgotten still answers, which only refuses more.
        for (const auto& entry : retired) {
            if (entry.token == argToken) {
                return &entry;
            }
        }
        return nullptr;
    }

    const char* ScheduleTask::nameOf(Disposition argDisposition) {
        // The names the server reads in state and disposition.
        switch (argDisposition) {
            case Disposition::RELEASED:
                return "released";
            case Disposition::EXPIRED:
                return "expired";
            case Disposition::PREEMPTED:
                return "preempted";
        }
        return "preempted";
    }

    const char* ScheduleTask::stateOf(const Retired& argEnded) {
        // stayed is only the stored judgement. A deadline with no continuous sample stays expired.
        return argEnded.stayComplete ? "stayed" : (argEnded.reason == "arrived" ? "arrived" : nameOf(argEnded.disposition));
    }

    const char* ScheduleTask::nameOf(Mode argMode) {
        // The names the server reads in mode.
        return argMode == Mode::STAY ? "stay" : "travel";
    }

    RpcOutcome ScheduleTask::apply(const nlohmann::json& argParams) {
        // The call is bound to the ready load. A token whose task already ended is refused. The same
        // token, NPC, marker, mode and Stay time answer unchanged. A new Stay is accepted only when
        // its end time is still ahead and within STAY_LIMIT_GAMETS.
        RpcOutcome refusal;
        const bool scheduled = argParams.contains("stay_at");
        const auto session = scheduled ?
            ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "target", "mode", "until_gamets", "stay_at"}, refusal) :
            ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "target", "mode", "until_gamets"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto token = tokenOf(argParams);
        if (!token) {
            return RpcOutcome::failure("bad_params", "operation_token must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        const auto& modeValue = argParams.at("mode");
        const auto& untilValue = argParams.at("until_gamets");
        if (!modeValue.is_string()) {
            return RpcOutcome::failure("bad_params", "mode must be \"travel\" or \"stay\".");
        }
        const auto& modeText = modeValue.get_ref<const std::string&>();
        Mode wanted = Mode::TRAVEL;
        std::int64_t until = 0;
        std::optional<std::int64_t> stayAt;
        if (scheduled) {
            const auto deadline = integerOf(untilValue);
            if (!argParams.at("stay_at").is_null()) {
                stayAt = integerOf(argParams.at("stay_at"));
                if (!stayAt || *stayAt < 0 || !deadline || *stayAt >= *deadline) {
                    return RpcOutcome::failure("bad_params", "Invalid schedule activity window.");
                }
            }
            if (!deadline || modeText != "travel") {
                return RpcOutcome::failure("bad_params", "Scheduled travel requires a deadline.");
            }
            until = *deadline;
        } else if (modeText == "travel") {
            if (!untilValue.is_null()) {
                return RpcOutcome::failure("bad_params", "until_gamets must be null for travel.");
            }
        } else if (modeText == "stay") {
            const auto parsed = integerOf(untilValue);
            if (!parsed) {
                return RpcOutcome::failure("bad_params", "until_gamets must be an integer gamets value for stay.");
            }
            wanted = Mode::STAY;
            until = *parsed;
        } else {
            return RpcOutcome::failure("bad_params", "mode must be \"travel\" or \"stay\".");
        }
        auto& self = forToken(*token);
        if (!self.available) {
            return RpcOutcome::failure("schedule_unavailable", "This CHIM.esp has no qualified schedule task slot.");
        }
        if (self.settle() == Readiness::READY) {
            self.serviceOwner();
        }
        if (const auto* ended = self.retiredEntry(*token)) {
            // The slot is not filled again. The ended token's Stay judgement is the one stored as it ended.
            auto result = echoOf(argParams);
            result["token_retired"] = true;
            result["unchanged"] = false;
            result["state"] = stateOf(*ended);
            result["disposition"] = nameOf(ended->disposition);
            result["reason"] = ended->reason;
            result["stay_complete"] = ended->stayComplete;
            result["actor_rid"] = ReferenceResolver::toRid(ended->actorId);
            result["target_rid"] = ReferenceResolver::toRid(ended->targetId);
            if (ended->arrival) {
                result["observed_arrival"] = *ended->arrival;
            }
            spdlog::info("schedule_task_repeat_retired token={} state={} stay_complete={}", *token, stateOf(*ended), ended->stayComplete);
            return RpcOutcome::success(std::move(result));
        }
        bool malformed = false;
        auto* actorReference = placedReference(argParams.at("actor"), malformed);
        if (malformed) {
            return RpcOutcome::failure("bad_params", "actor must be exactly {plugin, refid}.");
        }
        auto* actor = actorReference ? actorReference->As<RE::Actor>() : nullptr;
        if (!actor) {
            return RpcOutcome::failure("actor_not_found", "No placed actor matches the reference.");
        }
        auto* target = placedReference(argParams.at("target"), malformed);
        if (malformed) {
            return RpcOutcome::failure("bad_params", "target must be exactly {plugin, refid}.");
        }
        if (!target) {
            return RpcOutcome::failure("target_not_found", "No placed reference matches the target.");
        }
        switch (self.settle()) {
            case Readiness::READY:
                break;
            case Readiness::STARTING:
                return RpcOutcome::failure("quest_starting", "The schedule quest is starting; try again.");
            case Readiness::NOT_LOADED:
                return RpcOutcome::failure("not_in_game", "No world has loaded since the last failed load.");
            case Readiness::BLOCKED:
                return RpcOutcome::failure("cleanup_failed", "The slot could not be cleared; it is unused until the next load.");
        }

        auto result = echoOf(argParams);
        result["actor_rid"] = ReferenceResolver::toRid(actor->GetFormID());
        result["target_rid"] = ReferenceResolver::toRid(target->GetFormID());
        result["mode"] = nameOf(wanted);
        result["until_gamets"] = scheduled || wanted == Mode::STAY ? nlohmann::json(until) : nlohmann::json();
        if (self.owner) {
            if (self.owner->token != *token) {
                return RpcOutcome::failure("slot_held", "Another operation holds the schedule slot until it is released.");
            }
            if (self.owner->actorId != actor->GetFormID() || self.owner->targetId != target->GetFormID() || self.owner->scheduled != scheduled ||
                self.owner->stayAt != stayAt || (!scheduled && self.owner->mode != wanted) ||
                ((scheduled || wanted == Mode::STAY) && self.owner->untilGamets != until)) {
                return RpcOutcome::failure("token_conflict", "This operation token already holds another task.");
            }
            wanted = self.owner->mode;
            result["mode"] = nameOf(wanted);
            const auto* expectedPackage = wanted == Mode::STAY ? self.stay : self.travel;
            if (self.binding(ACTOR_ALIAS) != self.owner->actor || self.binding(TARGET_ALIAS) != self.owner->target ||
                self.mode->value != static_cast<float>(wanted) || !expectedPackage) {
                return RpcOutcome::failure("slot_changed", "The slot no longer holds this task; release it first.");
            }
            result["unchanged"] = true;
            result["stay_complete"] = self.owner->stayComplete;
            return RpcOutcome::success(std::move(result));
        }

        std::int64_t appliedGamets = 0;
        {
            const auto now = SaveState::exactGamets();
            if (!now || *now < 0) {
                return RpcOutcome::failure("clock_unavailable", "The game calendar cannot give the current time.");
            }
            if (!scheduled && wanted == Mode::TRAVEL) {
                // Older destination tasks do not carry a deadline. Bound their lifetime too.
                until = *now + STAY_LIMIT_GAMETS;
            }
            if (until <= *now || until - *now > STAY_LIMIT_GAMETS) {
                return RpcOutcome::failure("bad_params", "until_gamets must be after the current time and at most two game days ahead.");
            }
            appliedGamets = *now;
        }
        if (actor->IsPlayerRef() || actor->IsDisabled() || actor->IsDead()) {
            return RpcOutcome::failure("actor_unavailable", "The actor is the player, dead or disabled.");
        }
        if (actor->IsCommandedActor()) {
            return RpcOutcome::failure("commanded", "The actor is a summon or a commanded actor.");
        }
        if (NpcControl::get().isReleased(actor->GetFormID())) {
            return RpcOutcome::failure("plugin_released", "A plugin holds this actor for a scene (CHIM_API.ReleaseActor).");
        }
        if (PlayerFollowers::standingOf(*actor) == PlayerFollowers::Standing::ACTIVE) {
            return RpcOutcome::failure("player_teammate", "The actor is following the player.");
        }
        if (self.controls(actor->GetFormID()) || actor->IsInCombat() || actor->GetCurrentScene()) {
            return RpcOutcome::failure("actor_busy", "Another task, combat or a scene controls this actor.");
        }
        if (const auto foreign = foreignQuestPriority(*actor, self)) {
            spdlog::info("schedule_task_refused reason=foreign_quest actor={:08X} schedule_priority={} foreign_priority={}", actor->GetFormID(),
                static_cast<int>(self.quest->data.priority), *foreign);
            return RpcOutcome::failure("in_other_quest_alias", "Another quest controls this actor's movement.");
        }
        // Persistent, so the marker stays in memory, and its alias fill stays valid, when its cell unloads.
        if (target->As<RE::Actor>() || !isMarker(*target) || target->IsDisabled() || !target->IsPersistent() || !cellOf(*target)) {
            return RpcOutcome::failure("target_unavailable", "The target is not an enabled, persistent, placed XMarker or XMarkerHeading.");
        }
        if (!self.ensureRunning()) {
            return RpcOutcome::failure("quest_starting", "The schedule quest is starting; try again.");
        }
        if (!self.hasRetiredRoom()) {
            return RpcOutcome::failure("retry_ledger_full", "Too many schedule tasks ended within the retry window; try again later.");
        }
        if (self.binding(ACTOR_ALIAS) || self.binding(TARGET_ALIAS) || self.mode->value != static_cast<float>(Mode::NONE)) {
            return RpcOutcome::failure("cleanup_pending", "The schedule slot is not empty yet.");
        }
        if (scheduled) {
            BglDrive::get().yieldAutomatic(*actor);
        }
        if (holdsOtherChimAlias(*actor, self)) {
            return RpcOutcome::failure("chim_controlled", "Another CHIM activity owns this actor.");
        }
        const auto actorHandle = referenceHandle(*actor);
        const auto targetHandle = referenceHandle(*target);
        self.helpers.fill(self.quest, ACTOR_ALIAS, actor);
        if (self.binding(ACTOR_ALIAS) == actorHandle) {
            self.helpers.fill(self.quest, TARGET_ALIAS, target);
        }
        if (self.binding(ACTOR_ALIAS) != actorHandle || self.binding(TARGET_ALIAS) != targetHandle) {
            self.clear("fill_failed");
            return RpcOutcome::failure("fill_failed", "The schedule aliases could not be filled.");
        }
        self.mode->value = static_cast<float>(wanted);
        // List order, not the quest priority of 99, selects the package. putFirst runs only while no
        // other quest holds this actor; a quest that gained it while the aliases were filling clears.
        bool first = false;
        if (const auto foreign = foreignQuestPriority(*actor, self)) {
            spdlog::info("schedule_task_refused reason=foreign_quest actor={:08X} schedule_priority={} foreign_priority={}", actor->GetFormID(),
                static_cast<int>(self.quest->data.priority), *foreign);
            self.clear("foreign_quest");
            return RpcOutcome::failure("in_other_quest_alias", "Another quest controls this actor's movement.");
        }
        first = QuestAliasHelpers::putFirst(*actor, self.quest);
        reevaluate(*actor);
        self.owner = Owner{*token, *session, actorHandle, actor->GetFormID(), targetHandle, target->GetFormID(), wanted, until, appliedGamets, appliedGamets, std::nullopt, scheduled, stayAt, std::nullopt};
        spdlog::info("schedule_task_applied token={} actor={:08X} target={:08X} mode={} until={} put_first={}", *token, actor->GetFormID(),
            target->GetFormID(), nameOf(wanted), until, first);
        result["unchanged"] = false;
        result["stay_complete"] = false;
        return RpcOutcome::success(std::move(result));
    }

    RpcOutcome ScheduleTask::status(const nlohmann::json& argParams) {
        // A token that ended in this session answers the judgement stored as it ended. An NPC that
        // was taken over gives up only this slot. Travel arrives only from the Travel package, a
        // loaded NPC and distance. A Stay is stayed only when that stored judgement says so.
        RpcOutcome refusal;
        if (!ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD}, refusal)) {
            return refusal;
        }
        const auto token = tokenOf(argParams);
        if (!token) {
            return RpcOutcome::failure("bad_params", "operation_token must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = forToken(*token);
        if (!self.available) {
            return RpcOutcome::failure("schedule_unavailable", "This CHIM.esp has no qualified schedule task slot.");
        }
        if (self.settle() == Readiness::READY) {
            self.serviceOwner();
        }
        auto result = echoOf(argParams);
        if (const auto* ended = self.retiredEntry(*token)) {
            result["state"] = stateOf(*ended);
            result["disposition"] = nameOf(ended->disposition);
            result["reason"] = ended->reason;
            result["stay_complete"] = ended->stayComplete;
            result["actor_rid"] = ReferenceResolver::toRid(ended->actorId);
            result["target_rid"] = ReferenceResolver::toRid(ended->targetId);
            if (ended->arrival) {
                result["observed_arrival"] = *ended->arrival;
            }
            return RpcOutcome::success(std::move(result));
        }
        if (!self.owner || self.owner->token != *token) {
            return RpcOutcome::failure("not_held", "This operation token holds no schedule task.");
        }
        auto* actorReference = resolve(self.owner->actor, self.owner->actorId);
        auto* actor = actorReference ? actorReference->As<RE::Actor>() : nullptr;
        const char* takeover = actor && self.binding(ACTOR_ALIAS) == self.owner->actor ? takeoverOf(*actor, self) : nullptr;
        if (takeover) {
            if (!self.retire(Disposition::PREEMPTED, takeover)) {
                return RpcOutcome::failure("release_failed", "The slot could not be cleared; it is unused until the next load.");
            }
            const auto* ended = self.retiredEntry(*token);
            result["state"] = ended ? stateOf(*ended) : nameOf(Disposition::PREEMPTED);
            result["disposition"] = nameOf(Disposition::PREEMPTED);
            result["reason"] = takeover;
            result["stay_complete"] = ended && ended->stayComplete;
            return RpcOutcome::success(std::move(result));
        }
        auto* target = resolve(self.owner->target, self.owner->targetId);
        const auto wanted = self.owner->mode;
        const auto* expectedPackage = wanted == Mode::STAY ? self.stay : self.travel;
        if (!actor || !target || !expectedPackage || self.binding(ACTOR_ALIAS) != self.owner->actor || self.binding(TARGET_ALIAS) != self.owner->target ||
            self.mode->value != static_cast<float>(wanted)) {
            return RpcOutcome::failure("slot_changed", "The slot no longer holds this task; release it first.");
        }
        // Another quest's alias is not moved behind this one. serviceOwner already ended the task
        // when one was present, so a live owner is not put ahead of a story or follower alias.
        const auto* package = actor->GetCurrentPackage();
        const bool assigned = package && package == expectedPackage;
        const auto distance = sameAreaDistance(*actor, *target);
        const bool loaded = actor->Is3DLoaded();
        const bool withinRadius = loaded && distance && *distance <= (wanted == Mode::STAY ? STAY_RADIUS : ARRIVAL_DISTANCE);
        const auto now = wanted == Mode::STAY ? SaveState::exactGamets() : std::optional<std::int64_t>();
        const bool deadlineReached = wanted == Mode::STAY && now && *now >= self.owner->untilGamets;
        // The latched flag is the only Stay completion. A deadline, by itself, is not stayed.
        const bool stayComplete = self.owner->stayComplete;
        const char* state = "unobserved";
        if (stayComplete) {
            state = "stayed";
        } else if (wanted == Mode::STAY) {
            if (assigned) {
                state = "staying";
            }
        } else if (!assigned) {
            state = "unobserved";
        } else if (withinRadius) {
            state = "arrived";
        } else {
            state = "travelling";
        }
        result["actor_rid"] = ReferenceResolver::toRid(actor->GetFormID());
        result["target_rid"] = ReferenceResolver::toRid(target->GetFormID());
        result["mode"] = nameOf(wanted);
        result["state"] = state;
        result["package_observed"] = assigned;
        result["distance"] = distance ? nlohmann::json(*distance) : nlohmann::json();
        result["actor_loaded"] = loaded;
        result["within_radius"] = withinRadius;
        result["stay_complete"] = stayComplete;
        result["deadline_reached"] = deadlineReached;
        result["until_gamets"] = self.owner->scheduled || wanted == Mode::STAY ? nlohmann::json(self.owner->untilGamets) : nlohmann::json();
        result["gamets"] = now ? nlohmann::json(*now) : nlohmann::json();
        return RpcOutcome::success(std::move(result));
    }

    RpcOutcome ScheduleTask::release(const nlohmann::json& argParams) {
        // A token that holds nothing is not an error. It never empties a slot another token holds.
        RpcOutcome refusal;
        if (!ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD}, refusal)) {
            return refusal;
        }
        const auto token = tokenOf(argParams);
        if (!token) {
            return RpcOutcome::failure("bad_params", "operation_token must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = forToken(*token);
        if (!self.available) {
            return RpcOutcome::failure("schedule_unavailable", "This CHIM.esp has no qualified schedule task slot.");
        }
        if (self.settle() == Readiness::READY) {
            self.serviceOwner();
        }
        auto result = echoOf(argParams);
        if (!self.owner || self.owner->token != *token) {
            const auto* ended = self.retiredEntry(*token);
            result["released"] = false;
            result["disposition"] = ended ? nlohmann::json(nameOf(ended->disposition)) : nlohmann::json();
            result["state"] = ended ? nlohmann::json(stateOf(*ended)) : nlohmann::json();
            result["stay_complete"] = ended && ended->stayComplete;
            return RpcOutcome::success(std::move(result));
        }
        const bool stayComplete = self.owner->stayComplete;
        if (!self.retire(Disposition::RELEASED, "server")) {
            return RpcOutcome::failure("release_failed", "The slot could not be cleared; it is unused until the next load.");
        }
        result["released"] = true;
        result["disposition"] = nameOf(Disposition::RELEASED);
        result["state"] = stayComplete ? "stayed" : nameOf(Disposition::RELEASED);
        result["stay_complete"] = stayComplete;
        return RpcOutcome::success(std::move(result));
    }

    RpcOutcome ScheduleTask::arrive(const nlohmann::json& argParams) {
        // Nobody can see a distant NPC arrive, so the server finishes its walk once the walk's time has passed,
        // as Background Life does. Only a scheduled Travel is moved, and only while neither the NPC nor its
        // marker is near the player, so nobody sees it appear.
        RpcOutcome refusal;
        if (!ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD}, refusal)) {
            return refusal;
        }
        const auto token = tokenOf(argParams);
        if (!token) {
            return RpcOutcome::failure("bad_params", "operation_token must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = forToken(*token);
        if (!self.available) {
            return RpcOutcome::failure("schedule_unavailable", "This CHIM.esp has no qualified schedule task slot.");
        }
        if (self.settle() == Readiness::READY) {
            self.serviceOwner();
        }
        if (!self.owner || self.owner->token != *token) {
            return RpcOutcome::failure("not_held", "This operation token holds no schedule task.");
        }
        if (!self.owner->scheduled || self.owner->mode != Mode::TRAVEL) {
            return RpcOutcome::failure("not_travelling", "Only a scheduled Travel can be finished off-screen.");
        }
        auto* actorReference = resolve(self.owner->actor, self.owner->actorId);
        auto* actor = actorReference ? actorReference->As<RE::Actor>() : nullptr;
        auto* target = resolve(self.owner->target, self.owner->targetId);
        if (!actor || !target || self.binding(ACTOR_ALIAS) != self.owner->actor || self.binding(TARGET_ALIAS) != self.owner->target ||
            self.mode->value != static_cast<float>(Mode::TRAVEL)) {
            return RpcOutcome::failure("slot_changed", "The slot no longer holds this task; release it first.");
        }
        if (actor->IsInCombat() || actor->GetCurrentScene()) {
            return RpcOutcome::failure("actor_busy", "Combat or a scene controls this actor.");
        }
        if (actor->Is3DLoaded()) {
            return RpcOutcome::failure("actor_loaded", "The actor is near the player.");
        }
        if (target->Is3DLoaded()) {
            return RpcOutcome::failure("target_loaded", "The marker is near the player.");
        }
        const auto now = SaveState::exactGamets();
        if (!now || *now < 0) {
            return RpcOutcome::failure("clock_unavailable", "The game calendar cannot give the current time.");
        }
        if (self.owner->stayAt && *now < *self.owner->stayAt) {
            return RpcOutcome::failure("too_early", "The Stay has not started yet.");
        }
        actor->MoveTo(target);
        self.owner->arrival = *now;
        self.owner->offscreen = true;
        spdlog::info("schedule_task_arrived_offscreen token={} actor={:08X} target={:08X} gamets={}", *token, actor->GetFormID(),
            target->GetFormID(), *now);
        auto result = echoOf(argParams);
        result["moved"] = true;
        if (!self.owner->stayAt) {
            if (!self.retire(Disposition::RELEASED, "arrived")) {
                return RpcOutcome::failure("release_failed", "The slot could not be cleared; it is unused until the next load.");
            }
            result["state"] = "arrived";
            return RpcOutcome::success(std::move(result));
        }
        // The same aliases remain filled, as when a loaded NPC is seen arriving.
        self.owner->mode = Mode::STAY;
        self.owner->appliedGamets = *now;
        self.mode->value = static_cast<float>(Mode::STAY);
        reevaluate(*actor);
        spdlog::info("schedule_task_stay_started token={} gamets={} offscreen=true", *token, *now);
        result["state"] = "staying";
        return RpcOutcome::success(std::move(result));
    }
}
