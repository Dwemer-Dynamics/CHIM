// Raw actor position samples. See ActorPosition.h.

#include "skyrim/ActorPosition.h"

#include "features/references/ReferenceResolver.h"

#include <array>
#include <cmath>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    namespace {
        // Procedure names in PACKAGE_TYPE order (0 to 38), as the Creation Kit shows them.
        constexpr std::array<std::string_view, 39> PROCEDURE_NAMES = {
            "Find", "Follow", "Escort", "Eat", "Sleep", "Wander", "Travel", "Accompany", "UseItemAt", "Ambush",
            "FleeNotCombat", "CastMagic", "Sandbox", "Patrol", "Guard", "Dialogue", "UseWeapon", "Find2", "Package",
            "PackageTemplate", "Activate", "Alarm", "Flee", "Trespass", "Spectator", "ReactToDead", "GetUpFromChairBed",
            "DoNothing", "InGameDialogue", "Surface", "SearchForAttacker", "AvoidPlayer", "ReactToDestroyedObject",
            "ReactToGrenadeOrMine", "StealWarning", "PickPocketWarning", "MovementBlocked", "VampireFeed", "Cannibal",
        };

        // True for the two values a package built from a Creation Kit template reports as its own type:
        // they say how the package is made, not what it does.
        bool isTemplateType(RE::PACKAGE_TYPE argType) {
            return argType == RE::PACKAGE_TYPE::kPackage || argType == RE::PACKAGE_TYPE::kPackageTemplate;
        }

        // The MSVC RTTI class name of a game object (".?AVBGSProcedureTravel@@"), read from its vtable's
        // complete object locator, or an empty view when it cannot be read.
        std::string_view rttiName(const void* argObject) {
            if (!argObject) {
                return {};
            }
            const auto* const* vtable = *static_cast<const void* const* const*>(argObject);
            const auto* locator = vtable ? static_cast<const RE::RTTI::CompleteObjectLocator*>(vtable[-1]) : nullptr;
            const auto* type = locator ? locator->typeDescriptor.get() : nullptr;
            return type ? std::string_view(type->mangled_name()) : std::string_view();
        }

        // Every procedure of a procedure tree in order, depth first, by its class name without the
        // "BGSProcedure" prefix ("Travel", "Sandbox", "Sleep", "Eat"...). A branch (sequence, stacked,
        // random, simultaneous) is followed into its children; at most MAX_TREE_NODES nodes are visited.
        void collectProcedures(RE::IProcedureTreeItem* argItem, std::vector<std::string>& argOut, std::size_t& argVisited) {
            constexpr std::size_t MAX_TREE_NODES = 64;
            if (!argItem || ++argVisited > MAX_TREE_NODES) {
                return;
            }
            if (const auto* leaf = skyrim_cast<RE::BGSProcedureTreeProcedure*>(argItem)) {
                constexpr std::string_view PREFIX = ".?AVBGSProcedure";
                constexpr std::string_view SUFFIX = "@@";
                const auto name = rttiName(leaf->procedure);
                if (name.starts_with(PREFIX) && name.ends_with(SUFFIX) && name.size() > PREFIX.size() + SUFFIX.size()) {
                    argOut.emplace_back(name.substr(PREFIX.size(), name.size() - PREFIX.size() - SUFFIX.size()));
                }
                return;
            }
            if (const auto* branch = skyrim_cast<RE::BGSProcedureTreeBranch*>(argItem)) {
                for (auto* child : branch->conditions) {
                    collectProcedures(child, argOut, argVisited);
                }
            }
        }

        // What a procedure tree is for: most templates first travel to their place and then do the real
        // activity, so the last procedure that is not Travel names it; a tree of Travel only is "Travel",
        // and an empty string means the tree named none.
        std::string mainProcedure(RE::IProcedureTreeItem* argTree) {
            std::vector<std::string> procedures;
            std::size_t              visited = 0;
            collectProcedures(argTree, procedures, visited);
            for (auto it = procedures.rbegin(); it != procedures.rend(); ++it) {
                if (*it != "Travel") {
                    return *it;
                }
            }
            return procedures.empty() ? std::string() : std::string("Travel");
        }

        // What a package does. A package made from a template reports kPackage as its type, so its
        // procedure is read from the procedure tree (its own, or else its template's) with
        // mainProcedure(). A package that is not made from a template keeps its own type's name.
        std::string procedureOf(const RE::TESPackage& argPackage) {
            const auto own = argPackage.packData.packType.get();
            if (!isTemplateType(own)) {
                return std::string(ActorPosition::procedureName(own));
            }
            const auto* package = &argPackage;
            for (int depth = 0; package && depth < 4; ++depth) {
                auto* custom = package->data ? skyrim_cast<RE::TESCustomPackageData*>(package->data) : nullptr;
                if (!custom) {
                    break;
                }
                auto found = mainProcedure(custom->procedureTree);
                if (!found.empty()) {
                    return found;
                }
                package = custom->templateParent;
            }
            return std::string(ActorPosition::procedureName(own));
        }

        // Returns the rid of argForm, or null when there is none.
        nlohmann::json ridOf(const RE::TESForm* argForm) {
            return argForm ? nlohmann::json(ReferenceResolver::toRid(argForm->GetFormID())) : nlohmann::json();
        }
    }

    nlohmann::json ActorPosition::routines(RE::Actor& argActor) {
        constexpr std::size_t MAX_ROWS = 48;
        auto* base = argActor.GetActorBase();
        const auto* clock = RE::Calendar::GetSingleton();
        if (!base || !clock || argActor.IsPlayerRef()) {
            return nullptr;
        }
        const auto* current = argActor.Is3DLoaded() ? argActor.GetCurrentPackage() : nullptr;
        auto rows = nlohmann::json::array();
        bool truncated = false;
        // Only fixed reference inputs can name a place. A player, alias or moving target is not a destination.
        const auto append = [&](const RE::TESPackage* package, bool alias) {
            if (!package) {
                return;
            }
            const auto* file = package->GetFile(0);
            if (file && _stricmp(file->GetFilename().data(), "CHIM.esp") == 0) {
                return;
            }
            for (auto& row : rows) {
                if (row["rid"] == ridOf(package)) {
                    if (alias) {
                        row["alias"] = true;
                    }
                    return;
                }
            }
            if (rows.size() >= MAX_ROWS) {
                truncated = true;
                return;
            }
            const auto& time = package->packSched.psData;
            std::string place;
            auto* data = package->data ? skyrim_cast<RE::TESCustomPackageData*>(package->data) : nullptr;
            if (data && data->data.data && data->data.dataSize <= 128) {
                for (unsigned i = 0; i < data->data.dataSize; ++i) {
                    auto* item = data->data.data[i];
                    auto* input = item ? skyrim_cast<RE::BGSPackageDataLocation*>(item) : nullptr;
                    auto* location = input ? input->pointer : nullptr;
                    if (!location || location->locType.get() != RE::PackageLocation::Type::kNearReference) {
                        continue;
                    }
                    auto ref = location->data.refHandle.get();
                    if (!ref || ref->As<RE::Actor>()) {
                        continue;
                    }
                    auto* area = ref->GetCurrentLocation();
                    auto* cell = ref->GetParentCell();
                    const char* name = area ? area->GetName() : cell ? cell->GetName() : nullptr;
                    if (name && *name && std::string_view(name).size() <= 128) {
                        if (!place.empty() && place != name) {
                            place.clear();
                            break;
                        }
                        place = name;
                    }
                }
            }
            rows.push_back({{"rid", ridOf(package)}, {"procedure", procedureOf(*package)}, {"place", place},
                {"active", package == current}, {"alias", alias || package->ownerQuest != nullptr},
                {"conditional", package->packConditions.head != nullptr}, {"hour", int(time.hour)}, {"minute", int(time.minute)},
                {"duration", time.duration}, {"weekday", int(time.dayOfWeek.underlying())}, {"month", int(time.month)}, {"date", int(time.date)}});
        };
        append(current, false);
        // Copy only game-thread pointers while holding the alias lock. Resolve places after releasing it.
        std::vector<const RE::TESPackage*> aliases;
        if (auto* extra = argActor.extraList.GetByType<RE::ExtraAliasInstanceArray>()) {
            const RE::BSReadLockGuard lock(extra->lock);
            for (const auto* entry : extra->aliases) {
                if (entry && entry->instancedPackages) {
                    for (const auto* package : *entry->instancedPackages) {
                        if (aliases.size() >= MAX_ROWS) {
                            truncated = true;
                            break;
                        }
                        aliases.push_back(package);
                    }
                }
            }
        }
        for (const auto* package : base->aiPackages.packages) {
            if (rows.size() == MAX_ROWS) {
                truncated = true;
                break;
            }
            append(package, false);
        }
        for (const auto* package : aliases) {
            append(package, true);
        }
        return {{"rid", ridOf(&argActor)}, {"weekday", clock->GetDayOfWeek()}, {"month", clock->GetMonth()},
            {"date", int(clock->GetDay())}, {"minute", int(clock->GetHour() * 60)}, {"truncated", truncated}, {"rows", std::move(rows)}};
    }

    nlohmann::json ActorPosition::read(const RE::Actor& argActor, std::int64_t argGamets) {
        // 1. The cell: the live parent cell while the actor is in a loaded cell, else the cell the
        //    save keeps for it, so unloaded persistent NPCs are placed too.
        // 2. Indoors there is no worldspace; the server then relies on the reported location.
        const auto* cell = argActor.GetParentCell();
        if (!cell) {
            cell = argActor.GetSaveParentCell();
        }
        const bool interior = cell && cell->IsInteriorCell();
        const auto* worldspace = interior ? nullptr : argActor.GetWorldspace();
        const auto  position = argActor.GetPosition();

        nlohmann::json sample = {
            {"rid", ReferenceResolver::toRid(argActor.GetFormID())},
            {"gamets", argGamets},
            {"loaded", argActor.Is3DLoaded()},
            {"interior", interior},
            {"worldspace_rid", ridOf(worldspace)},
            {"cell_rid", ridOf(cell)},
            {"location_rid", ridOf(argActor.GetCurrentLocation())},
            {"x", position.x},
            {"y", position.y},
            {"z", position.z},
            {"package", nullptr},
        };
        if (const auto* package = argActor.GetCurrentPackage()) {
            const auto procedure = procedureOf(*package);
            // The editor ID is in memory only when a plugin keeps it (po3 Tweaks and the like).
            const std::string editorId = package->GetFormEditorID();
            sample["package"] = {
                {"rid", ReferenceResolver::toRid(package->GetFormID())},
                {"procedure", procedure.empty() ? nlohmann::json() : nlohmann::json(std::string(procedure))},
                {"editor_id", editorId.empty() ? nlohmann::json() : nlohmann::json(editorId)},
            };
        }
        return sample;
    }

    nlohmann::json ActorPosition::mapPosition(const RE::Actor& argActor) {
        // Only a loaded outdoor cell has coordinates that mean something on a map; an interior's
        // x/y are local to its cell.
        const auto* cell = argActor.GetParentCell();
        if (!cell || cell->IsInteriorCell()) {
            return nullptr;
        }
        const auto* worldspace = argActor.GetWorldspace();
        const auto  position = argActor.GetPosition();
        if (!worldspace || !std::isfinite(position.x) || !std::isfinite(position.y) || !std::isfinite(position.z)) {
            return nullptr;
        }
        return {{"worldspace_rid", ReferenceResolver::toRid(worldspace->GetFormID())}, {"x", position.x}, {"y", position.y}, {"z", position.z}};
    }

    std::string_view ActorPosition::procedureName(RE::PACKAGE_TYPE argProcedure) {
        // kNone and the unnamed values above Cannibal have no name.
        const auto index = static_cast<std::int32_t>(argProcedure);
        if (index < 0 || index >= static_cast<std::int32_t>(PROCEDURE_NAMES.size())) {
            return {};
        }
        return PROCEDURE_NAMES[static_cast<std::size_t>(index)];
    }
}
