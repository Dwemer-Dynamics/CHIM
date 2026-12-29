// Background Life drive mode. See BglDrive.h. The record checks follow OrderQuest's: every record only
// from CHIM.esp, the packages owned by their slot's quest, with neutral flags, any time, the expected
// template and input count and exactly the conditions "mode is N, not in combat, not in a scene".

#include "features/bgl/BglDrive.h"
#include "features/schedule/ScheduleTask.h"
#include "skyrim/PluginForms.h"

#include "core/LoadEpoch.h"
#include "core/Uuid.h"
#include "features/bgl/BglAssignmentScope.h"
#include "features/npcs/NpcControl.h"
#include "features/orders/CompanionOrders.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/PlayerFollowers.h"

#include <algorithm>
#include <cmath>
#include <optional>
#include <string>

namespace chim {
    namespace {
        constexpr std::uint32_t ACTOR_ALIAS = 0;
        constexpr std::uint32_t TARGET_ALIAS = 1;
        constexpr std::uint32_t ACTOR_ALIAS_FLAGS = (1u << 1) | (1u << 18);
        constexpr std::uint32_t TARGET_ALIAS_FLAGS = 1u << 1;
        // The Skyrim.esm templates the two packages name (PKCU), and their number of data inputs.
        constexpr RE::FormID TRAVEL_TEMPLATE_ID = 0x16FAA;
        constexpr RE::FormID STAY_TEMPLATE_ID = 0x1C254;
        constexpr std::uint16_t TRAVEL_INPUTS = 3;
        constexpr std::uint16_t STAY_INPUTS = 12;
        constexpr RE::FormID SLEEP_TEMPLATE_ID = 0x19717;
        constexpr RE::FormID EAT_TEMPLATE_ID = 0x19714;
        constexpr std::uint16_t SLEEP_INPUTS = 17;
        constexpr std::uint16_t EAT_INPUTS = 21;
        // Location reference types of Skyrim.esm, in the order a target marker is chosen.
        constexpr RE::FormID LOCATION_CENTER_REF_TYPE = 0x0001BDF1;
        constexpr RE::FormID MAP_MARKER_REF_TYPE = 0x0010F63C;
        // The plugins whose quests hold CHIM's companion orders.
        constexpr std::string_view ORDER_PLUGINS[] = {"CHIM.esp", "CHIM_CompanionOrders.esp"};

        // True when argForm comes from argFile alone, so no other plugin overrides CHIM's record.
        bool onlyFrom(const RE::TESForm& argForm, const RE::TESFile* argFile) {
            const auto* files = argForm.sourceFiles.array;
            return files && files->size() == 1 && (*files)[0] == argFile;
        }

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

        // True when argPackage is exactly the generated record of its slot (see the file comment). The
        // location input (alias 1 and its radius) is a data input the pinned SDK does not describe, so
        // the generator checks it.
        bool packageMatches(const RE::TESPackage* argPackage, const RE::TESFile* argFile, const RE::TESQuest* argQuest,
            const RE::TESGlobal* argGlobal, BglDrive::Mode argMode, RE::FormID argTemplate, std::uint16_t argInputs) {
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
            return conditionIs(first, Function::kGetGlobalValue, argGlobal, static_cast<float>(argMode)) &&
                   conditionIs(second, Function::kIsInCombat, nullptr, 0.0f) && conditionIs(third, Function::kIsInScene, nullptr, 0.0f) &&
                   !third->next;
        }

        // The actor a call names: {"plugin", "refid"} or {"rid"}; nullopt when the params are malformed.
        std::optional<RE::Actor*> actorOf(const nlohmann::json& argReference) {
            if (!argReference.is_object()) {
                return std::nullopt;
            }
            const auto plugin = argReference.value("plugin", nlohmann::json());
            const auto refid = argReference.value("refid", nlohmann::json());
            const auto rid = argReference.value("rid", nlohmann::json());
            if (plugin.is_string() && refid.is_string()) {
                const auto local = ReferenceResolver::parseRid(refid.get<std::string>());
                return local ? std::optional(ReferenceResolver::findActor(plugin.get<std::string>(), *local)) : std::nullopt;
            }
            if (rid.is_string()) {
                const auto formId = ReferenceResolver::parseRid(rid.get<std::string>());
                return formId ? std::optional(ReferenceResolver::findActor(*formId)) : std::nullopt;
            }
            return std::nullopt;
        }

        // The reference a location is reached at: its center marker, else its world marker, else its map marker.
        RE::TESObjectREFR* markerOf(RE::BGSLocation& argLocation) {
            const auto special = [&argLocation](RE::FormID argType) -> RE::TESObjectREFR* {
                for (const auto& entry : argLocation.specialRefs) {
                    if (entry.type && entry.type->GetFormID() == argType) {
                        if (auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(entry.refData.refID)) {
                            return reference;
                        }
                    }
                }
                return nullptr;
            };
            if (auto* center = special(LOCATION_CENTER_REF_TYPE)) {
                return center;
            }
            if (const auto world = argLocation.worldLocMarker.get()) {
                return world.get();
            }
            return special(MAP_MARKER_REF_TYPE);
        }

        // The target reference of a call, or nullptr with argError set (bad_params, target_not_found, no_marker).
        RE::TESObjectREFR* targetOf(const nlohmann::json& argTarget, std::string& argError) {
            auto* data = RE::TESDataHandler::GetSingleton();
            const auto location = argTarget.is_object() ? argTarget.value("location", nlohmann::json()) : nlohmann::json();
            const auto reference = argTarget.is_object() ? argTarget.value("reference", nlohmann::json()) : nlohmann::json();
            argError = "bad_params";
            if (location.is_object() && location.value("plugin", nlohmann::json()).is_string() && location.value("baseid", nlohmann::json()).is_string()) {
                const auto local = ReferenceResolver::parseRid(location["baseid"].get<std::string>());
                auto* found = local && data ? PluginForms::lookup<RE::BGSLocation>(*data, *local, location["plugin"].get<std::string>()) : nullptr;
                argError = found ? "no_marker" : "target_not_found";
                return found ? markerOf(*found) : nullptr;
            }
            if (reference.is_object()) {
                const auto plugin = reference.value("plugin", nlohmann::json());
                const auto refid = reference.value("refid", nlohmann::json());
                const auto rid = reference.value("rid", nlohmann::json());
                RE::TESObjectREFR* found = nullptr;
                if (plugin.is_string() && refid.is_string()) {
                    const auto local = ReferenceResolver::parseRid(refid.get<std::string>());
                    if (!local || !data) {
                        return nullptr;
                    }
                    // The typed LookupForm<T> accepts only T's exact form type, so an actor (ACHR) would not count as a
                    // reference; As<> follows the class tree and takes placed objects and actors alike.
                    auto* form = PluginForms::lookup(*data, *local, plugin.get<std::string>());
                    found = form ? form->As<RE::TESObjectREFR>() : nullptr;
                } else if (rid.is_string()) {
                    const auto formId = ReferenceResolver::parseRid(rid.get<std::string>());
                    if (!formId) {
                        return nullptr;
                    }
                    found = RE::TESForm::LookupByID<RE::TESObjectREFR>(*formId);
                } else {
                    return nullptr;
                }
                argError = "target_not_found";
                return found && !found->IsDeleted() ? found : nullptr;
            }
            return nullptr;
        }

        // True when argActor holds an alias of a CHIM quest other than Background Life's: a companion order.
        bool holdsOrderAlias(RE::Actor& argActor, const BglDrive& argDrive) {
            auto* extra = argActor.extraList.GetByType<RE::ExtraAliasInstanceArray>();
            if (!extra) {
                return false;
            }
            const RE::BSReadLockGuard lock(extra->lock);
            for (const auto* entry : extra->aliases) {
                const auto* file = entry && entry->quest ? entry->quest->GetFile(0) : nullptr;
                if (!file || argDrive.ownsQuest(entry->quest)) {
                    continue;
                }
                for (const auto name : ORDER_PLUGINS) {
                    if (file->GetFilename() == name) {
                        return true;
                    }
                }
            }
            return false;
        }

        // Automatic movement yields to quest packages, including aliases whose packages are not running yet.
        bool hasPackageConflict(RE::Actor& argActor, const BglDrive& argDrive) {
            const auto* package = argActor.GetCurrentPackage();
            if (package && package->ownerQuest && !argDrive.ownsQuest(package->ownerQuest)) {
                return true;
            }
            auto* extra = argActor.extraList.GetByType<RE::ExtraAliasInstanceArray>();
            if (!extra) {
                return false;
            }
            // Only inspect alias data while locked. Clearing a slot or evaluating AI needs the lock released.
            const RE::BSReadLockGuard lock(extra->lock);
            for (const auto* entry : extra->aliases) {
                if (entry && !argDrive.ownsQuest(entry->quest) && entry->instancedPackages && !entry->instancedPackages->empty()) {
                    return true;
                }
            }
            return false;
        }

        // Asks the AI to choose its package again now, whenever the actor has a process. An actor away from
        // the player has one too (a low process) and must leave its old package, or a Travel never starts.
        void reevaluate(RE::Actor& argActor) {
            if (argActor.GetActorRuntimeData().currentProcess) {
                argActor.EvaluatePackage(true, false);
            }
            const auto* package = argActor.GetCurrentPackage();
            spdlog::info("bgl_drive_evaluated actor={:08X} loaded={} package={:08X}", argActor.GetFormID(), argActor.Is3DLoaded(),
                package ? package->GetFormID() : 0);
        }

        // The actor's handle as the alias stores it (a reference handle, not an actor handle).
        RE::ObjectRefHandle referenceHandle(RE::Actor& argActor) {
            return RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        }

        // The straight-line distance between two references in the same exterior worldspace or the same cell, or null.
        nlohmann::json distanceOf(RE::TESObjectREFR& argFrom, RE::TESObjectREFR& argTo) {
            const auto* fromCell = argFrom.GetParentCell();
            const auto* toCell = argTo.GetParentCell();
            const bool sameInterior = fromCell && fromCell == toCell && fromCell->IsInteriorCell();
            const auto* fromWorld = argFrom.GetWorldspace();
            const bool sameWorld = fromWorld && fromWorld == argTo.GetWorldspace() && fromCell && !fromCell->IsInteriorCell() && toCell &&
                                   !toCell->IsInteriorCell();
            if (!sameInterior && !sameWorld) {
                return nullptr;
            }
            const auto distance = argFrom.GetPosition().GetDistance(argTo.GetPosition());
            return std::isfinite(distance) ? nlohmann::json(distance) : nlohmann::json();
        }

        // The name of a mode for the log and the list.
        const char* nameOf(BglDrive::Mode argMode) {
            switch (argMode) {
                case BglDrive::Mode::TRAVEL:
                    return "travel";
                case BglDrive::Mode::STAY:
                    return "stay";
                case BglDrive::Mode::SLEEP:
                    return "sleep";
                case BglDrive::Mode::EAT:
                    return "eat";
                default:
                    return "none";
            }
        }
    }

    RE::TESObjectREFR* BglDrive::creationMarker(const nlohmann::json& location) {
        // Only accept named locations here, never arbitrary placed references.
        std::string error;
        return targetOf({{"location", location}}, error);
    }

    BglDrive& BglDrive::get() {
        // One instance for the process, created on first use.
        static BglDrive instance;
        return instance;
    }

    void BglDrive::installRpc() {
        // These calls read or change engine state, so they run on the game thread.
        auto& dispatcher = RpcDispatcher::get();
        // Ordinary drive and list bind the socket and the reply deadline. A scope is checked on the game thread.
        dispatcher.add(DRIVE_METHOD, RpcDispatcher::Thread::BoundTask, drive);
        dispatcher.add(DRIVE_FOR_DIALOGUE_METHOD, RpcDispatcher::Thread::BoundTask, [](const nlohmann::json& argParams) {
            // Bind the original dialogue load before changing the actor's travel package.
            if (!argParams.is_object() || argParams.size() != 6 || !argParams.contains("actor") || !argParams.contains("target") ||
                (argParams.value("mode", nlohmann::json()) != "travel" && argParams.value("mode", nlohmann::json()) != "auto_travel")) {
                return RpcOutcome::failure("bad_params", "Dialogue drive needs a travel mode, actor, target and load identity.");
            }
            const auto& actor = argParams.at("actor");
            const auto& target = argParams.at("target");
            const bool exactActor = actor.is_object() && ((actor.size() == 1 && actor.contains("rid")) ||
                (actor.size() == 2 && actor.contains("plugin") && actor.contains("refid")));
            const bool exactTarget = target.is_object() && target.size() == 1 && target.contains("location") &&
                target.at("location").is_object() && target.at("location").size() == 2 &&
                target.at("location").contains("plugin") && target.at("location").contains("baseid");
            if (!exactActor || !exactTarget) {
                return RpcOutcome::failure("bad_params", "Dialogue drive needs one actor identity and one location target.");
            }
            const auto playthrough = argParams.find("playthrough_id");
            const auto load = argParams.find("session_id");
            const auto request = argParams.find("request_id");
            if (playthrough == argParams.end() || !playthrough->is_string() || !Uuid::isValid(playthrough->get_ref<const std::string&>()) ||
                load == argParams.end() || !load->is_string() || !Uuid::isValid(load->get_ref<const std::string&>()) ||
                request == argParams.end() || !request->is_string() || !Uuid::isValid(request->get_ref<const std::string&>())) {
                return RpcOutcome::failure("bad_params", "playthrough_id, session_id and request_id must be lowercase UUIDs.");
            }
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            if (!session || session->playthroughId != playthrough->get_ref<const std::string&>() ||
                session->sessionId != load->get_ref<const std::string&>()) {
                return RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
            }
            auto outcome = assignDrive(argParams, request->get<std::string>(), nullptr);
            if (outcome.ok) {
                outcome.result["dialogue_request_id"] = *request;
            }
            outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
            return outcome;
        });
        dispatcher.add(RELEASE_METHOD, RpcDispatcher::Thread::Game, release);
        dispatcher.add(RELEASE_FOR_DIALOGUE_METHOD, RpcDispatcher::Thread::BoundTask, releaseForDialogue);
        dispatcher.add(LIST_METHOD, RpcDispatcher::Thread::BoundTask, list);
        dispatcher.add(ARRIVE_METHOD, RpcDispatcher::Thread::Game, arrive);
    }

    bool BglDrive::install() {
        // A CHIM.esp generated before the Background Life slots has no record at the first slot's ID.
        auto* data = RE::TESDataHandler::GetSingleton();
        const auto* file = data ? PluginForms::loadedFile(*data, PLUGIN) : nullptr;
        if (!file || !PluginForms::lookup<RE::TESGlobal>(*data, FIRST_ID, PLUGIN)) {
            spdlog::info("bgl_drive_unavailable reason=records_missing plugin={}", PLUGIN);
            return false;
        }
        std::size_t usable = 0;
        std::size_t withSleepAndEat = 0;
        for (std::size_t index = 0; index < slots.size(); ++index) {
            const bool ok = qualify(slots[index], static_cast<std::uint32_t>(index + 1), *file);
            usable += ok ? 1 : 0;
            withSleepAndEat += ok && slots[index].sleep ? 1 : 0;
        }
        if (usable == 0) {
            return false;
        }
        sleepAndEat = withSleepAndEat == usable;
        const auto found = QuestAliasHelpers::find("bgl_drive", false, true);
        if (!found) {
            return false;
        }
        helpers = *found;
        available = true;
        spdlog::info("bgl_drive_qualified slots={} of={} sleep_eat={}", usable, slots.size(), sleepAndEat);
        return true;
    }

    bool BglDrive::qualify(Slot& argSlot, std::uint32_t argNumber, const RE::TESFile& argFile) {
        // The records of the block, each exactly as generated; anything else leaves the slot out. Sleep and
        // Eat are both absent (an older CHIM.esp) or both exactly as generated.
        auto* data = RE::TESDataHandler::GetSingleton();
        const auto base = FIRST_ID + BLOCK * (argNumber - 1);
        auto* mode = PluginForms::lookup<RE::TESGlobal>(*data, base, PLUGIN);
        auto* quest = PluginForms::lookup<RE::TESQuest>(*data, base + 1, PLUGIN);
        auto* travel = PluginForms::lookup<RE::TESPackage>(*data, base + 2, PLUGIN);
        auto* stay = PluginForms::lookup<RE::TESPackage>(*data, base + 3, PLUGIN);
        if (!mode || !onlyFrom(*mode, &argFile) || !quest || !onlyFrom(*quest, &argFile) ||
            !packageMatches(travel, &argFile, quest, mode, Mode::TRAVEL, TRAVEL_TEMPLATE_ID, TRAVEL_INPUTS) ||
            !packageMatches(stay, &argFile, quest, mode, Mode::STAY, STAY_TEMPLATE_ID, STAY_INPUTS)) {
            spdlog::warn("bgl_drive_slot_unavailable reason=records_differ slot={}", argNumber);
            return false;
        }
        RE::TESPackage* sleep = nullptr;
        RE::TESPackage* eat = nullptr;
        if (PluginForms::lookup(*data, base + 4, PLUGIN) || PluginForms::lookup(*data, base + 5, PLUGIN)) {
            sleep = PluginForms::lookup<RE::TESPackage>(*data, base + 4, PLUGIN);
            eat = PluginForms::lookup<RE::TESPackage>(*data, base + 5, PLUGIN);
            if (!packageMatches(sleep, &argFile, quest, mode, Mode::SLEEP, SLEEP_TEMPLATE_ID, SLEEP_INPUTS) ||
                !packageMatches(eat, &argFile, quest, mode, Mode::EAT, EAT_TEMPLATE_ID, EAT_INPUTS)) {
                spdlog::warn("bgl_drive_slot_unavailable reason=records_differ slot={} package=sleep_eat", argNumber);
                return false;
            }
        }
        auto* actorAlias = quest->aliases.size() == 2 ? ownAlias(*quest, ACTOR_ALIAS, ACTOR_ALIAS_FLAGS) : nullptr;
        auto* targetAlias = actorAlias ? ownAlias(*quest, TARGET_ALIAS, TARGET_ALIAS_FLAGS) : nullptr;
        if (!targetAlias) {
            spdlog::warn("bgl_drive_slot_unavailable reason=aliases_differ slot={}", argNumber);
            return false;
        }
        argSlot = Slot{argNumber, mode, quest, actorAlias, targetAlias, travel, stay, sleep, eat};
        return true;
    }

    void BglDrive::onGameStarted() {
        // A loaded save has its own quest state; Start() may be needed again in the new world. The quests are
        // asked to start now, so they run by the time the server sends its first bgl.drive. Reset key marks
        // belong to the old world and are dropped.
        playerReleased.clear();
        for (auto& slot : slots) {
            slot.startRequested = false;
            slot.dialogueRequestId.clear();
            slot.local = false;
            slot.followerHeld = false;
            slot.assignment.reset();
            if (!slot.usable()) {
                continue;
            }
            // A go_through saved midway kept its follower waiting (startLocal). The save holds that value but not
            // followerHeld, so a following teammate still waiting in a travel slot is taken as held, and the
            // release of the slot gives the follow back.
            const auto reference = binding(slot, ACTOR_ALIAS).get();
            auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
            auto* values = actor ? actor->AsActorValueOwner() : nullptr;
            slot.followerHeld = values && slot.mode->value == static_cast<float>(Mode::TRAVEL) &&
                                PlayerFollowers::standingOf(*actor) == PlayerFollowers::Standing::ACTIVE &&
                                values->GetActorValue(RE::ActorValue::kWaitingForPlayer) == 1.0f;
            ensureRunning(slot);
        }
    }

    bool BglDrive::ownsQuest(const RE::TESQuest* argQuest) const {
        // Only the qualified quests count; an unqualified record is not CHIM's to handle.
        if (!argQuest) {
            return false;
        }
        for (const auto& slot : slots) {
            if (slot.usable() && slot.quest == argQuest) {
                return true;
            }
        }
        return false;
    }

    void BglDrive::yieldAutomatic(RE::Actor& argActor) {
        // Only relinquish the exact automatic slot, leaving unrelated actors and player marks alone.
        auto* slot = available ? slotOf(argActor) : nullptr;
        if (slot && slot->dialogueRequestId.empty() && (automaticSlots & (1u << slot->number)) != 0) {
            clear(*slot, "schedule");
        }
    }

    bool BglDrive::releaseFor(RE::Actor& argActor, const char* argReason) {
        // Only the slot whose actor alias names this actor is touched.
        if (!available) {
            return false;
        }
        auto* slot = slotOf(argActor);
        if (!slot) {
            return false;
        }
        clear(*slot, argReason);
        return true;
    }

    bool BglDrive::releaseByPlayer(RE::Actor& argActor) {
        // The mark is kept even when no slot holds the actor: the server may still have a drive for it
        // waiting (refused before with has_order), which must not run after the reset. The list is
        // bounded; the oldest mark goes first.
        if (!available) {
            return false;
        }
        const auto formId = argActor.GetFormID();
        if (std::find(playerReleased.begin(), playerReleased.end(), formId) == playerReleased.end()) {
            if (playerReleased.size() >= PLAYER_RELEASED_MAX) {
                playerReleased.erase(playerReleased.begin());
            }
            playerReleased.push_back(formId);
        }
        return releaseFor(argActor, "player_reset");
    }

    RE::ObjectRefHandle BglDrive::binding(const Slot& argSlot, std::uint32_t argId) {
        // Reads the alias fill without changing it.
        const RE::ObjectRefHandle handle = argSlot.quest->GetAliasedRef(argId);
        return handle;
    }

    BglDrive::Slot* BglDrive::slotOf(RE::Actor& argActor) {
        // An actor is in at most one slot: drive() fills only a free slot for an actor no slot holds.
        const auto handle = referenceHandle(argActor);
        for (auto& slot : slots) {
            if (slot.usable() && binding(slot, ACTOR_ALIAS) == handle) {
                return &slot;
            }
        }
        return nullptr;
    }

    bool BglDrive::ensureRunning(Slot& argSlot) {
        // Start() is asked once per world; the quest then needs a few frames before it runs.
        // A refused Start() is asked again on the next call.
        if (!argSlot.quest->IsEnabled() && !argSlot.startRequested) {
            const bool started = argSlot.quest->Start();
            argSlot.startRequested = started;
            spdlog::info("bgl_drive_quest_start slot={} returned={}", argSlot.number, started);
        }
        return argSlot.quest->IsEnabled() && argSlot.quest->IsRunning() && !argSlot.quest->IsStopped();
    }

    BglDrive::Slot* BglDrive::freeSlot(bool& argStarting) {
        // The first free slot that runs, so the slots are always used in the same order.
        argStarting = false;
        for (auto& slot : slots) {
            if (!slot.usable() || binding(slot, ACTOR_ALIAS) || binding(slot, TARGET_ALIAS) || slot.mode->value != 0.0f) {
                continue;
            }
            // A running free slot is taken; only the first quest that is not running is asked to start.
            const bool running = slot.quest->IsEnabled() && slot.quest->IsRunning() && !slot.quest->IsStopped();
            if (running || (!argStarting && ensureRunning(slot))) {
                return &slot;
            }
            argStarting = true;
        }
        return nullptr;
    }

    void BglDrive::clear(Slot& argSlot, const char* argReason) {
        automaticSlots &= ~(1u << argSlot.number);
        argSlot.dialogueRequestId.clear();
        argSlot.assignment.reset();
        // Mode first, so no package of the slot can run while the aliases are emptied.
        const auto actorHandle = binding(argSlot, ACTOR_ALIAS);
        argSlot.mode->value = static_cast<float>(Mode::NONE);
        helpers.clear(argSlot.quest, argSlot.actorAlias);
        helpers.clear(argSlot.quest, argSlot.targetAlias);
        const auto reference = actorHandle.get();
        auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
        endLocal(argSlot, actor);
        if (actor) {
            reevaluate(*actor);
        }
        spdlog::info("bgl_drive_released slot={} actor={:08X} reason={}", argSlot.number, actor ? actor->GetFormID() : 0, argReason);
    }

    void BglDrive::endLocal(Slot& argSlot, RE::Actor* argActor) {
        // A value someone changed meanwhile is left as it is.
        auto* values = argSlot.followerHeld && argActor ? argActor->AsActorValueOwner() : nullptr;
        if (values && values->GetActorValue(RE::ActorValue::kWaitingForPlayer) == 1.0f) {
            values->SetActorValue(RE::ActorValue::kWaitingForPlayer, 0.0f);
        }
        argSlot.followerHeld = false;
        argSlot.local = false;
    }

    void BglDrive::endOtherOrders(RE::Actor& argActor) {
        CompanionOrders::get().endForTravel(argActor);
        ScheduleTask::get().releaseFor(argActor, "dialogue_travel");
    }

    bool BglDrive::fill(Slot& argSlot, RE::Actor& argActor, RE::TESObjectREFR& argTarget, bool argKept) {
        if (!argKept) {
            helpers.fill(argSlot.quest, ACTOR_ALIAS, &argActor);
            if (binding(argSlot, ACTOR_ALIAS) != referenceHandle(argActor)) {
                clear(argSlot, "actor_fill_failed");
                return false;
            }
        }
        const RE::ObjectRefHandle targetHandle(&argTarget);
        if (binding(argSlot, TARGET_ALIAS) != targetHandle) {
            // The mode is off while the target changes, so the old target's package does not run on.
            argSlot.mode->value = static_cast<float>(Mode::NONE);
            helpers.fill(argSlot.quest, TARGET_ALIAS, &argTarget);
            if (binding(argSlot, TARGET_ALIAS) != targetHandle) {
                clear(argSlot, "target_fill_failed");
                return false;
            }
        }
        return true;
    }

    const char* BglDrive::startLocal(RE::Actor& argActor, RE::TESObjectREFR& argTarget) {
        if (!available || NpcControl::get().isReleased(argActor.GetFormID())) {
            return "helper_unavailable";
        }
        auto* slot = slotOf(argActor);
        const bool kept = slot != nullptr;
        bool starting = false;
        slot = slot ? slot : freeSlot(starting);
        if (!slot) {
            return "no_free_slot";
        }
        endOtherOrders(argActor);
        if (!fill(*slot, argActor, argTarget, kept)) {
            return "helper_unavailable";
        }
        slot->dialogueRequestId.clear();
        slot->assignment.reset();
        automaticSlots &= ~(1u << slot->number);
        slot->local = true;
        auto* values = argActor.AsActorValueOwner();
        if (!slot->followerHeld && values && PlayerFollowers::standingOf(argActor) == PlayerFollowers::Standing::ACTIVE &&
            values->GetActorValue(RE::ActorValue::kWaitingForPlayer) == 0.0f) {
            values->SetActorValue(RE::ActorValue::kWaitingForPlayer, 1.0f);
            slot->followerHeld = true;
        }
        slot->mode->value = static_cast<float>(Mode::TRAVEL);
        const bool moved = QuestAliasHelpers::putFirst(argActor, slot->quest);
        reevaluate(argActor);
        spdlog::info("bgl_drive_local slot={} actor={:08X} target={:08X} kept_slot={} put_first={} follower_held={}", slot->number,
            argActor.GetFormID(), argTarget.GetFormID(), kept, moved, slot->followerHeld);
        return nullptr;
    }

    void BglDrive::settleLocal(RE::Actor& argActor) {
        auto* slot = available ? slotOf(argActor) : nullptr;
        if (slot && slot->local) {
            slot->mode->value = static_cast<float>(Mode::STAY);
            reevaluate(argActor);
        }
    }

    bool BglDrive::keepLocal(RE::Actor& argActor) {
        auto* slot = available ? slotOf(argActor) : nullptr;
        if (!slot || !slot->local) {
            return false;
        }
        // An order alias still being cleaned up stays first; its packages are already off.
        if (!holdsOrderAlias(argActor, *this) && QuestAliasHelpers::putFirst(argActor, slot->quest)) {
            spdlog::info("bgl_drive_put_first slot={} actor={:08X}", slot->number, argActor.GetFormID());
            reevaluate(argActor);
        }
        return true;
    }

    void BglDrive::releaseLocal(RE::Actor& argActor, const char* argReason) {
        auto* slot = available ? slotOf(argActor) : nullptr;
        if (slot && slot->local) {
            clear(*slot, argReason);
        }
    }

    std::optional<LoadSession> BglDrive::requireLoad(const nlohmann::json& argParams, RpcOutcome& argFailure) {
        // Every write names the playthrough and load it was decided for. A server that names none, or an older
        // load, changes nothing.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        switch (BglAssignmentScope::checkLoad(argParams, session)) {
            case BglAssignmentScope::LoadCheck::Ready:
                return session;
            case BglAssignmentScope::LoadCheck::Missing:
                argFailure = RpcOutcome::failure("scope_required", "playthrough_id and session_id of the load being played are required.");
                return std::nullopt;
            case BglAssignmentScope::LoadCheck::Invalid:
                argFailure = RpcOutcome::failure("bad_params", "playthrough_id and session_id must be lowercase UUIDs.");
                return std::nullopt;
            default:
                argFailure = RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
                return std::nullopt;
        }
    }

    RpcOutcome BglDrive::drive(const nlohmann::json& argParams) {
        // The load is required. Without assignment_id the drive drops any assignment remembered for the slot.
        // Once the named load matches, every outcome, including a refusal, stays on that connection and load.
        RpcOutcome failure;
        const auto session = requireLoad(argParams, failure);
        if (!session) {
            return failure;
        }
        BglAssignmentScope::Identity identity;
        const bool assigned = argParams.contains("assignment_id");
        if (assigned && BglAssignmentScope::readDrive(argParams, identity) != BglAssignmentScope::Presence::Ready) {
            return RpcOutcome::failure("bad_params", "assignment_id must be a lowercase UUID.");
        }
        auto outcome = assignDrive(argParams, {}, assigned ? &identity : nullptr);
        if (outcome.ok && assigned) {
            outcome.result["playthrough_id"] = session->playthroughId;
            outcome.result["session_id"] = session->sessionId;
            outcome.result["assignment_id"] = identity.token;
        }
        outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return outcome;
    }

    RpcOutcome BglDrive::assignDrive(const nlohmann::json& argParams, std::string argDialogueRequestId,
        const BglAssignmentScope::Identity* argAssignment) {
        // 1. Everything is checked before any alias changes. 2. The actor keeps its slot from call to
        // call; a new one takes the first free slot. 3. Each fill is read back; a mismatch empties the slot.
        auto& self = get();
        if (!self.available) {
            return RpcOutcome::failure("drive_unavailable", "This CHIM.esp has no usable Background Life slot.");
        }
        // Older clients reject the prefixed modes instead of treating automatic movement as a manual override.
        const auto requested = argParams.value("mode", nlohmann::json());
        const bool automatic = requested.is_string() && requested.get_ref<const std::string&>().starts_with("auto_");
        const auto modeName = automatic ? nlohmann::json(requested.get<std::string>().substr(5)) : requested;
        std::optional<Mode> parsed;
        for (const auto candidate : {Mode::TRAVEL, Mode::STAY, Mode::SLEEP, Mode::EAT}) {
            if (modeName.is_string() && modeName == nameOf(candidate)) {
                parsed = candidate;
            }
        }
        if (!parsed) {
            return RpcOutcome::failure("bad_params", "mode must be travel, stay, sleep or eat.");
        }
        const auto mode = *parsed;
        if ((mode == Mode::SLEEP || mode == Mode::EAT) && !self.sleepAndEat) {
            return RpcOutcome::failure("mode_unavailable", "This CHIM.esp has no Sleep and Eat packages; send stay instead.");
        }
        const auto found = actorOf(argParams.value("actor", nlohmann::json()));
        if (!found) {
            return RpcOutcome::failure("bad_params", "actor needs plugin and refid, or rid.");
        }
        auto* actor = *found;
        if (!actor) {
            return RpcOutcome::failure("actor_not_found", "No actor matches the reference.");
        }
        if (actor->IsPlayerRef() || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead()) {
            return RpcOutcome::failure("actor_unavailable", "The actor is the player, dead, disabled or deleted.");
        }
        if (actor->IsCommandedActor()) {
            return RpcOutcome::failure("commanded", "The actor is a summon or a commanded actor.");
        }
        // What the NPC agreed to in conversation replaces its follow, its companion order and its schedule task.
        const bool dialogue = !argDialogueRequestId.empty();
        if (!dialogue && actor->IsPlayerTeammate()) {
            return RpcOutcome::failure("player_teammate", "The actor is following the player.");
        }
        if (!dialogue && ScheduleTask::get().controls(actor->GetFormID())) {
            return RpcOutcome::failure("package_conflict", "This NPC is following a scheduled assignment.");
        }
        if (automatic && (actor->IsInCombat() || actor->GetCurrentScene() || hasPackageConflict(*actor, self))) {
            return RpcOutcome::failure("package_conflict", "Automatic movement yielded to another package or scene.");
        }
        // A quest scene keeps its actor even when the NPC agreed to travel in conversation.
        if (dialogue && actor->GetCurrentScene()) {
            return RpcOutcome::failure("package_conflict", "The actor is in a scene.");
        }
        auto* slot = self.slotOf(*actor);
        if (!dialogue && (holdsOrderAlias(*actor, self) || (slot && slot->local))) {
            return RpcOutcome::failure("has_order", "The actor holds a companion order.");
        }
        if (std::find(self.playerReleased.begin(), self.playerReleased.end(), actor->GetFormID()) != self.playerReleased.end()) {
            return RpcOutcome::failure("player_released", "The player reset this actor; bgl.release acknowledges it first.");
        }
        if (NpcControl::get().isReleased(actor->GetFormID())) {
            return RpcOutcome::failure("plugin_released", "A plugin holds this actor for a scene (CHIM_API.ReleaseActor).");
        }
        std::string targetError;
        auto* target = targetOf(argParams.value("target", nlohmann::json()), targetError);
        if (!target) {
            return RpcOutcome::failure(targetError, targetError == "no_marker" ? "The location has no center, world or map marker."
                                                                                : "target needs a location {plugin, baseid} or a reference.");
        }

        const bool kept = slot != nullptr;
        if (!slot) {
            bool starting = false;
            slot = self.freeSlot(starting);
            if (!slot) {
                return starting ? RpcOutcome::failure("quest_starting", "A Background Life quest is starting; try again.")
                                : RpcOutcome::failure("no_free_slot", "Every Background Life slot is in use.");
            }
        }
        // A scoped drive must not take a slot a dialogue return still owns. An unscoped drive still clears that owner.
        if (argAssignment != nullptr && !slot->dialogueRequestId.empty()) {
            return RpcOutcome::failure("dialogue_owned", "A dialogue return still owns this actor's slot.");
        }
        if (dialogue) {
            endLocal(*slot, actor);
            endOtherOrders(*actor);
        }
        if (!self.fill(*slot, *actor, *target, kept)) {
            return RpcOutcome::failure("fill_failed", "The actor or target alias could not be filled.");
        }
        slot->mode->value = static_cast<float>(mode);
        slot->dialogueRequestId = std::move(argDialogueRequestId);
        if (argAssignment != nullptr) {
            // Remember the actor, mode and target this assignment filled, so a later list can require the same tuple.
            BglAssignmentScope::Evidence evidence;
            evidence.playthroughId = argAssignment->playthroughId;
            evidence.sessionId = argAssignment->sessionId;
            evidence.assignmentId = argAssignment->token;
            evidence.actorRid = ReferenceResolver::toRid(actor->GetFormID());
            evidence.mode = nameOf(mode);
            evidence.targetRid = ReferenceResolver::toRid(target->GetFormID());
            slot->assignment = std::move(evidence);
        } else {
            slot->assignment.reset();
        }
        const auto bit = 1u << slot->number;
        self.automaticSlots = automatic ? self.automaticSlots | bit : self.automaticSlots & ~bit;
        const bool moved = !automatic && QuestAliasHelpers::putFirst(*actor, slot->quest);
        reevaluate(*actor);
        spdlog::info("bgl_drive_applied slot={} actor={:08X} mode={} target={:08X} kept_slot={} put_first={}", slot->number,
            actor->GetFormID(), nameOf(mode), target->GetFormID(), kept, moved);
        auto outcome = RpcOutcome::success({{"slot", slot->number}, {"target_rid", ReferenceResolver::toRid(target->GetFormID())},
            {"distance", distanceOf(*actor, *target)}, {"kept_slot", kept}});
        if (slot->assignment) {
            outcome.result["actor_rid"] = slot->assignment->actorRid;
            outcome.result["mode"] = slot->assignment->mode;
        }
        return outcome;
    }

    RpcOutcome BglDrive::release(const nlohmann::json& argParams) {
        // An actor that holds no slot is not an error: the server may release twice. The release is also
        // the server's acknowledgement of a reset key mark, so the mark is cleared here. Only for this load.
        RpcOutcome failure;
        const auto session = requireLoad(argParams, failure);
        if (!session) {
            return failure;
        }
        const auto found = actorOf(argParams.value("actor", nlohmann::json()));
        if (!found) {
            return RpcOutcome::failure("bad_params", "actor needs plugin and refid, or rid.");
        }
        if (!*found) {
            return RpcOutcome::failure("actor_not_found", "No actor matches the reference.");
        }
        auto& self = get();
        const auto formId = (*found)->GetFormID();
        const bool cleared = std::erase(self.playerReleased, formId) > 0;
        if (cleared) {
            spdlog::info("bgl_drive_player_release_cleared actor={:08X}", formId);
        }
        // A local slot is the plugin's own; the server never drove it.
        const auto* slot = self.slotOf(**found);
        const bool released = !(slot && slot->local) && self.releaseFor(**found, "server");
        auto outcome = RpcOutcome::success({{"released", released}, {"player_release_cleared", cleared}});
        outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return outcome;
    }

    RpcOutcome BglDrive::releaseForDialogue(const nlohmann::json& argParams) {
        if (!argParams.is_object() || argParams.size() != 4) {
            return RpcOutcome::failure("bad_params", "Dialogue release needs the original actor, request and load identity.");
        }
        const auto actorRid = argParams.value("actor_rid", nlohmann::json());
        const auto playthrough = argParams.value("playthrough_id", nlohmann::json());
        const auto load = argParams.value("session_id", nlohmann::json());
        const auto request = argParams.value("request_id", nlohmann::json());
        if (!actorRid.is_string() || !playthrough.is_string() || !Uuid::isValid(playthrough.get_ref<const std::string&>()) ||
            !load.is_string() || !Uuid::isValid(load.get_ref<const std::string&>()) ||
            !request.is_string() || !Uuid::isValid(request.get_ref<const std::string&>())) {
            return RpcOutcome::failure("bad_params", "Dialogue release needs the original actor, request and load identity.");
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || session->playthroughId != playthrough.get_ref<const std::string&>() || session->sessionId != load.get_ref<const std::string&>()) {
            return RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
        }
        const auto actor = actorOf({{"rid", actorRid}});
        if (!actor) {
            return RpcOutcome::failure("bad_params", "Dialogue release needs a runtime actor ID.");
        }
        auto& self = get();
        auto* slot = *actor ? self.slotOf(**actor) : nullptr;
        const bool owned = slot && slot->dialogueRequestId == request.get_ref<const std::string&>() &&
            slot->mode->value == static_cast<float>(Mode::TRAVEL);
        if (owned) {
            self.clear(*slot, "dialogue_return_home");
        }
        auto outcome = RpcOutcome::success({{"released", owned}, {"dialogue_request_id", request}});
        outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return outcome;
    }

    RpcOutcome BglDrive::arrive(const nlohmann::json& argParams) {
        // Only the slot's own travel target, and only out of the player's sight: neither the actor nor the
        // target may have its 3D loaded, so nobody vanishes or appears in front of the player. Only for this load.
        RpcOutcome failure;
        const auto session = requireLoad(argParams, failure);
        if (!session) {
            return failure;
        }
        auto& self = get();
        if (!self.available) {
            return RpcOutcome::failure("drive_unavailable", "This CHIM.esp has no usable Background Life slot.");
        }
        const auto found = actorOf(argParams.value("actor", nlohmann::json()));
        if (!found) {
            return RpcOutcome::failure("bad_params", "actor needs plugin and refid, or rid.");
        }
        auto* actor = *found;
        if (!actor) {
            return RpcOutcome::failure("actor_not_found", "No actor matches the reference.");
        }
        auto* slot = self.slotOf(*actor);
        if (!slot || slot->mode->value != static_cast<float>(Mode::TRAVEL)) {
            return RpcOutcome::failure("not_travelling", "The actor holds no Background Life slot in travel mode.");
        }
        std::string targetError;
        auto* target = targetOf(argParams.value("target", nlohmann::json()), targetError);
        if (!target) {
            return RpcOutcome::failure(targetError, "target needs a location {plugin, baseid} or a reference.");
        }
        // Never force an overdue automatic trip past an intervening quest package.
        if ((self.automaticSlots & (1u << slot->number)) != 0) {
            return RpcOutcome::failure("automatic_travel", "Automatic travel waits for the actor's package.");
        }
        if (binding(*slot, TARGET_ALIAS) != RE::ObjectRefHandle(target)) {
            return RpcOutcome::failure("target_differs", "The target is not the one the slot travels to.");
        }
        if (actor->Is3DLoaded()) {
            return RpcOutcome::failure("actor_loaded", "The actor is near the player.");
        }
        if (target->Is3DLoaded()) {
            return RpcOutcome::failure("target_loaded", "The target is near the player.");
        }
        actor->MoveTo(target);
        reevaluate(*actor);
        spdlog::info("bgl_drive_arrived slot={} actor={:08X} target={:08X}", slot->number, actor->GetFormID(), target->GetFormID());
        auto outcome = RpcOutcome::success({{"moved", true}, {"target_rid", ReferenceResolver::toRid(target->GetFormID())}});
        outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return outcome;
    }

    RpcOutcome BglDrive::list(const nlohmann::json& argParams) {
        // Every slot with an actor or a target, as the save or the last calls left it, then the reset key marks.
        // A stored assignment is dropped before any alias reorder when the actor can no longer be driven or the
        // stored actor, mode or target changed. A scoped call then adds assignment_id only for a tuple that remains.
        BglAssignmentScope::Identity identity;
        const auto presence = BglAssignmentScope::readList(argParams, identity);
        if (presence == BglAssignmentScope::Presence::Invalid) {
            return RpcOutcome::failure("bad_params", "playthrough_id, session_id and request_id must all be lowercase UUIDs when any is sent.");
        }
        std::optional<LoadSession> session;
        if (presence == BglAssignmentScope::Presence::Ready) {
            session = LoadEpoch::sessionOf(LoadEpoch::ready());
            if (!session || session->playthroughId != identity.playthroughId || session->sessionId != identity.sessionId) {
                return RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
            }
        }
        auto& self = get();
        nlohmann::json used = nlohmann::json::array();
        for (auto& slot : self.slots) {
            if (!slot.usable() || slot.local) {
                continue;
            }
            const auto actor = binding(slot, ACTOR_ALIAS).get();
            const auto target = binding(slot, TARGET_ALIAS).get();
            if (!actor && !target) {
                continue;
            }
            auto* driven = actor ? actor->As<RE::Actor>() : nullptr;
            const auto modeName = nameOf(static_cast<Mode>(static_cast<int>(slot.mode->value)));
            const auto actorRid = actor ? ReferenceResolver::toRid(actor->GetFormID()) : std::string();
            const auto targetRid = target ? ReferenceResolver::toRid(target->GetFormID()) : std::string();
            // A dead, disabled, deleted, commanded or ordered actor, or a teammate outside a dialogue travel, must not have its
            // Background Life alias moved forward: that would undo the alias that preempted it. A stored actor, mode or target
            // that no longer matches is cleared before that reorder, which still runs when the actor is not blocked.
            const bool actorBlocked = actor != nullptr && (driven == nullptr || actor->IsDeleted() || actor->IsDisabled() || driven->IsDead() ||
                driven->IsCommandedActor() || (driven->IsPlayerTeammate() && slot.dialogueRequestId.empty()) ||
                holdsOrderAlias(*driven, self));
            const bool assignmentStale = slot.assignment.has_value() &&
                (slot.assignment->actorRid != actorRid || slot.assignment->mode != modeName || slot.assignment->targetRid != targetRid);
            if (slot.assignment && (actorBlocked || assignmentStale)) {
                spdlog::info("bgl_drive_assignment_dropped slot={} reason={}", slot.number, actorBlocked ? "actor_unavailable" : "tuple_changed");
                slot.assignment.reset();
            }
            const bool automatic = (self.automaticSlots & (1u << slot.number)) != 0;
            if (automatic && driven && (actorBlocked || NpcControl::get().isReleased(driven->GetFormID()) ||
                hasPackageConflict(*driven, self))) {
                self.clear(slot, "automatic_conflict");
                continue;
            }
            if (!automatic && driven && !actorBlocked && slot.mode->value != 0.0f && QuestAliasHelpers::putFirst(*driven, slot.quest)) {
                spdlog::info("bgl_drive_put_first slot={} actor={:08X}", slot.number, driven->GetFormID());
                reevaluate(*driven);
            }
            used.push_back({{"slot", slot.number}, {"actor_rid", actor ? nlohmann::json(actorRid) : nullptr},
                {"mode", modeName},
                {"target_rid", target ? nlohmann::json(targetRid) : nullptr}});
            if (actor && target && !slot.dialogueRequestId.empty()) {
                used.back()["dialogue_request_id"] = slot.dialogueRequestId;
            }
            if (presence == BglAssignmentScope::Presence::Ready && actor && target && slot.assignment &&
                BglAssignmentScope::reports(*slot.assignment, identity, actorRid, modeName, targetRid)) {
                used.back()["assignment_id"] = slot.assignment->assignmentId;
            }
        }
        nlohmann::json released = nlohmann::json::array();
        for (const auto formId : self.playerReleased) {
            released.push_back(ReferenceResolver::toRid(formId));
        }
        auto outcome = RpcOutcome::success({{"available", self.available}, {"slots", std::move(used)}, {"player_released", std::move(released)}});
        if (session) {
            outcome.result["playthrough_id"] = session->playthroughId;
            outcome.result["session_id"] = session->sessionId;
            outcome.result["request_id"] = identity.token;
            outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
        }
        return outcome;
    }
}
