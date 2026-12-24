// Places for the Background Life map. See BglPlaces.h. The engine is read only on the game thread;
// the payload is built once and rebuilt only when a loaded cell adds a door.

#include "features/bgl/BglPlaces.h"

#include "core/Text.h"
#include "features/locations/LocationExport.h"
#include "skyrim/GameTask.h"

#include <nlohmann/json.hpp>

#include <algorithm>
#include <chrono>
#include <cmath>
#include <format>
#include <unordered_map>

namespace chim {
    namespace {
        // Skyrim's own worldspace.
        constexpr RE::FormID TAMRIEL = 0x3C;
        // Parent levels looked through; guards against a mod that makes worldspaces each other's parent.
        constexpr int MAX_PARENT_DEPTH = 8;
        // Width of an exterior cell in game units.
        constexpr float EXTERIOR_CELL_SIZE = 4096.0f;
        // Cells on each side of the player's cell that are looked up for loaded doors; the default
        // uGridsToLoad of 5 loads 2 on each side, and a larger grid's outer cells are left to the
        // attach events.
        constexpr std::int32_t LOADED_GRID_REACH = 2;

        // The capital marker types: the generic city and each hold capital's own icon.
        bool isCapital(std::uint16_t argType) {
            using Type = RE::MARKER_TYPE;
            switch (static_cast<Type>(argType)) {
                case Type::kCity:
                case Type::kRiftenCapitol:
                case Type::kWindhelmCapitol:
                case Type::kWhiterunCapitol:
                case Type::kSolitudeCapitol:
                case Type::kMarkarthCapitol:
                case Type::kWinterholdCapitol:
                case Type::kMorthalCapitol:
                case Type::kFalkreathCapitol:
                case Type::kDawnstarCapitol:
                    return true;
                default:
                    return false;
            }
        }

        bool isTown(std::uint16_t argType) {
            return argType == static_cast<std::uint16_t>(RE::MARKER_TYPE::kTown) || argType == static_cast<std::uint16_t>(RE::MARKER_TYPE::kSettlement);
        }

        bool hasText(const std::string& argText) {
            return argText.find_first_not_of(" \t\r\n") != std::string::npos;
        }

        RE::TESObjectCELL* cellOf(const RE::TESObjectREFR& argReference) {
            auto* cell = argReference.GetParentCell();
            return cell ? cell : argReference.GetSaveParentCell();
        }

        // The other side of a load door, or null when the door has none or it is not in memory.
        RE::NiPointer<RE::TESObjectREFR> linkedDoorOf(const RE::TESObjectREFR& argReference) {
            const auto* teleport = argReference.extraList.GetByType<RE::ExtraTeleport>();
            return teleport && teleport->teleportData ? teleport->teleportData->linkedDoor.get() : RE::NiPointer<RE::TESObjectREFR>();
        }

        bool isLoadDoor(const RE::TESObjectREFR& argReference) {
            return argReference.extraList.HasType<RE::ExtraTeleport>();
        }

        // Whether the player has discovered the place of a map marker: the flag that lets the world map
        // fast travel there. A marker the player has only heard of is shown greyed on the world map
        // without it, and is left out here.
        bool isDiscovered(const RE::MapMarkerData& argData) {
            return argData.flags.all(RE::MapMarkerData::Flag::kCanTravelTo);
        }
    }

    void BglPlaces::update() {
        if (!walked) {
            walk();
        }
    }

    const std::string& BglPlaces::payload() {
        update();
        if (readDiscovered() || dirty) {
            build();
        }
        return text;
    }

    bool BglPlaces::onSkyrimMap(const RE::TESWorldSpace* argWorld) {
        return mapRoot(argWorld) == TAMRIEL;
    }

    RE::FormID BglPlaces::mapRoot(const RE::TESWorldSpace* argWorld) {
        update();
        return argWorld ? rootOfId(argWorld->GetFormID()) : 0;
    }

    RE::FormID BglPlaces::rootOfId(RE::FormID argWorld) {
        const auto found = rootOf.find(argWorld);
        return found == rootOf.end() ? 0 : found->second;
    }

    std::string BglPlaces::rootKey(RE::FormID argRoot) {
        return std::format("{:08X}", argRoot);
    }

    void BglPlaces::walk() {
        // One pass over each persistent cell collects the markers, the doors and whether the worldspace
        // opens onto its parent at its own position; the map roots are worked out afterwards.
        walked = true;
        dirty = true;
        const auto started = std::chrono::steady_clock::now();
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        if (!dataHandler) {
            return;
        }
        std::vector<Marker> foundMarkers;
        std::vector<std::pair<Door, RE::FormID>> foundDoors;
        std::size_t worlds = 0, references = 0;
        // Each walked worldspace's parent when it shares the parent's coordinates, else 0.
        std::unordered_map<RE::FormID, RE::FormID> sharedParent;
        for (auto* world : dataHandler->GetFormArray<RE::TESWorldSpace>()) {
            if (!world || !world->persistentCell || worlds >= MAX_WORLDS) {
                continue;
            }
            ++worlds;
            const auto  worldId = world->GetFormID();
            const auto* parent = world->parentWorld;
            const auto  parentId = parent ? parent->GetFormID() : RE::FormID{0};
            bool shared = LocationExport::sharesParentCoordinates(*world);
            world->persistentCell->ForEachReference([&](RE::TESObjectREFR* argReference) {
                ++references;
                if (!argReference || argReference->IsDeleted()) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                if (const auto* marker = argReference->extraList.GetByType<RE::ExtraMapMarker>(); marker && marker->mapData) {
                    auto       name = Text::limit(Text::from(marker->mapData->locationName.GetFullName()), MAX_NAME);
                    const auto position = argReference->GetPosition();
                    if (hasText(name) && std::isfinite(position.x) && std::isfinite(position.y) && foundMarkers.size() < MAX_MARKERS) {
                        foundMarkers.push_back({std::move(name), marker->mapData->type.underlying(), worldId, position.x, position.y,
                            argReference->GetFormID(), isDiscovered(*marker->mapData)});
                    }
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                if (!isLoadDoor(*argReference)) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                // A door that lands in the parent next to itself shows this worldspace sits on its parent's map.
                const auto linked = linkedDoorOf(*argReference);
                if (!shared && parent && linked) {
                    const auto* linkedCell = cellOf(*linked);
                    const auto* linkedWorld = linkedCell && !linkedCell->IsInteriorCell() ? linked->GetWorldspace() : nullptr;
                    if (linkedWorld && linkedWorld->GetFormID() == parentId &&
                        argReference->GetPosition().GetDistance(linked->GetPosition()) < GATE_DISTANCE) {
                        shared = true;
                    }
                }
                Door door;
                if (foundDoors.size() < MAX_DOORS && readDoor(*argReference, worldId, door)) {
                    foundDoors.emplace_back(std::move(door), argReference->GetFormID());
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
            sharedParent[worldId] = shared ? parentId : RE::FormID{0};
        }
        // A root is the first worldspace up the parents that does not share its parent's coordinates. A parent
        // the walk did not read (no persistent cell) ends the climb at the last one read.
        for (const auto& [worldId, parentId] : sharedParent) {
            auto root = worldId;
            for (int depth = 0; depth < MAX_PARENT_DEPTH; ++depth) {
                const auto found = sharedParent.find(root);
                if (found == sharedParent.end() || found->second == 0 || !sharedParent.contains(found->second)) {
                    break;
                }
                root = found->second;
            }
            rootOf[worldId] = root;
        }
        addLocations(*dataHandler, foundMarkers);
        for (auto& marker : foundMarkers) {
            markers.push_back(std::move(marker));
        }
        for (auto& [door, reference] : foundDoors) {
            if (doorRefs.insert(reference).second) {
                doors.push_back(std::move(door));
            }
        }
        persistentDoors = doors.size();

        // Doors of the exterior cells loaded now that are not persistent, which the walk above cannot see.
        // TES::ForEachReference is not used: it also reads TES::worldSpace, which holds a bad pointer in an
        // interior on 1.6.1170 and crashed in GetSkyCell when the Background Life menu opened indoors.
        // Only exterior doors are kept (addLoadedDoor), so an interior has nothing to add here; outside,
        // the attached cells around the player are found with TES::GetCell, as SeatFinder does.
        auto* tes = RE::TES::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* parent = player ? player->GetParentCell() : nullptr;
        if (tes && parent && !parent->IsInteriorCell()) {
            std::vector<RE::FormID> loaded;
            const auto origin = player->GetPosition();
            if (std::isfinite(origin.x) && std::isfinite(origin.y)) {
                const auto centreX = static_cast<std::int32_t>(std::floor(origin.x / EXTERIOR_CELL_SIZE));
                const auto centreY = static_cast<std::int32_t>(std::floor(origin.y / EXTERIOR_CELL_SIZE));
                std::vector<RE::TESObjectCELL*> cells;
                for (auto cellX = centreX - LOADED_GRID_REACH; cellX <= centreX + LOADED_GRID_REACH; ++cellX) {
                    for (auto cellY = centreY - LOADED_GRID_REACH; cellY <= centreY + LOADED_GRID_REACH; ++cellY) {
                        const RE::NiPoint3 centre{(static_cast<float>(cellX) + 0.5f) * EXTERIOR_CELL_SIZE,
                            (static_cast<float>(cellY) + 0.5f) * EXTERIOR_CELL_SIZE, origin.z};
                        auto* cell = tes->GetCell(centre);
                        if (cell && cell->IsAttached() && !cell->IsInteriorCell() && std::find(cells.begin(), cells.end(), cell) == cells.end()) {
                            cells.push_back(cell);
                        }
                    }
                }
                for (auto* cell : cells) {
                    cell->ForEachReference([&loaded](RE::TESObjectREFR* argReference) {
                        if (argReference && !argReference->IsDeleted() && !argReference->IsPersistent() && isLoadDoor(*argReference)) {
                            loaded.push_back(argReference->GetFormID());
                        }
                        return RE::BSContainer::ForEachResult::kContinue;
                    });
                }
            }
            for (const auto reference : loaded) {
                addLoadedDoor(reference);
            }
        }
        walkMs = std::chrono::duration<double, std::milli>(std::chrono::steady_clock::now() - started).count();
        listening.store(true);
        std::unordered_set<RE::FormID> roots;
        for (const auto& [worldId, root] : rootOf) {
            roots.insert(root);
        }
        spdlog::info("bgl_places_walk worlds={} roots={} references={} markers={} location_places={} persistent_doors={} loaded_doors={} unresolved_doors={} ms={:.1f}",
            worlds, roots.size(), references, markers.size(), locationPlaces, persistentDoors, loadedDoors, unresolvedDoors, walkMs);
    }

    void BglPlaces::addLocations(RE::TESDataHandler& argData, std::vector<Marker>& argMarkers) {
        // A named location whose world marker stands outside is a place even without a map marker of its
        // own: a mod place, a farm or a camp the game draws no icon for. A location that a map marker of
        // its name already shows nearby, or that lies inside a town (its buildings are on the town's local
        // map), is left out. The location's type keywords make it a city or a town.
        const auto before = argMarkers.size();
        std::vector<Marker> added;
        for (auto* location : argData.GetFormArray<RE::BGSLocation>()) {
            if (!location || argMarkers.size() + added.size() >= MAX_MARKERS) {
                continue;
            }
            auto name = Text::limit(Text::from(location->GetFullName()), MAX_NAME);
            const auto anchor = location->worldLocMarker.get();
            if (!hasText(name) || !anchor || anchor->extraList.HasType<RE::ExtraMapMarker>()) {
                continue;
            }
            const auto* cell = cellOf(*anchor);
            const auto* world = cell && !cell->IsInteriorCell() ? anchor->GetWorldspace() : nullptr;
            const auto  root = world ? rootOfId(world->GetFormID()) : RE::FormID{0};
            const auto  position = anchor->GetPosition();
            if (root == 0 || !std::isfinite(position.x) || !std::isfinite(position.y)) {
                continue;
            }
            auto type = RE::MARKER_TYPE::kNone;
            if (location->HasKeywordString("LocTypeCity")) {
                type = RE::MARKER_TYPE::kCity;
            } else if (location->HasKeywordString("LocTypeTown") || location->HasKeywordString("LocTypeSettlement")) {
                type = RE::MARKER_TYPE::kTown;
            }
            const bool settled = type != RE::MARKER_TYPE::kNone;
            bool       covered = false;
            for (std::size_t index = 0; index < before && !covered; ++index) {
                const auto& marker = argMarkers[index];
                if (rootOfId(marker.world) != root) {
                    continue;
                }
                const float distance = std::hypot(position.x - marker.x, position.y - marker.y);
                const float townReach = isCapital(marker.type) ? CAPITAL_RADIUS : (isTown(marker.type) ? TOWN_RADIUS : 0.0f);
                covered = (marker.name == name && distance < DUPLICATE_DISTANCE) || (!settled && distance < townReach);
            }
            const bool repeated = std::any_of(added.begin(), added.end(), [&](const Marker& argOther) {
                return argOther.name == name && rootOfId(argOther.world) == root;
            });
            if (covered || repeated) {
                continue;
            }
            // Without a map marker there is nothing to discover, so it is drawn as a known place.
            added.push_back({std::move(name), static_cast<std::uint16_t>(type), world->GetFormID(), position.x, position.y, 0, true});
        }
        locationPlaces = added.size();
        for (auto& marker : added) {
            argMarkers.push_back(std::move(marker));
        }
    }

    bool BglPlaces::readDoor(RE::TESObjectREFR& argReference, RE::FormID argWorld, Door& argOut) {
        // The building's name is the location of the interior the door leads into.
        const auto linked = linkedDoorOf(argReference);
        if (!linked) {
            ++unresolvedDoors;
            return false;
        }
        const auto* cell = cellOf(*linked);
        const auto* location = cell && cell->IsInteriorCell() ? cell->GetLocation() : nullptr;
        auto        name = Text::limit(Text::from(location ? location->GetFullName() : nullptr), MAX_NAME);
        const auto  position = argReference.GetPosition();
        if (!hasText(name) || !std::isfinite(position.x) || !std::isfinite(position.y)) {
            return false;
        }
        argOut = {std::move(name), argWorld, position.x, position.y};
        return true;
    }

    void BglPlaces::onReferenceAttached(RE::TESObjectREFR* argReference) {
        // Called for every attached reference: only a door's ID is taken here, and only after the walk.
        if (!listening.load() || !argReference) {
            return;
        }
        const auto* base = argReference->GetBaseObject();
        if (!base || !base->Is(RE::FormType::Door)) {
            return;
        }
        if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, [reference = argReference->GetFormID()]() { addLoadedDoor(reference); });
        }
    }

    void BglPlaces::addLoadedDoor(RE::FormID argReference) {
        // Persistent doors were all read by the walk; this adds the others once each.
        if (doors.size() >= MAX_DOORS || doorRefs.contains(argReference)) {
            return;
        }
        auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(argReference);
        const auto* cell = reference ? cellOf(*reference) : nullptr;
        if (!reference || reference->IsPersistent() || !cell || cell->IsInteriorCell() || !isLoadDoor(*reference)) {
            return;
        }
        const auto* world = reference->GetWorldspace();
        Door door;
        if (!world || rootOfId(world->GetFormID()) == 0 || !readDoor(*reference, world->GetFormID(), door)) {
            return;
        }
        doorRefs.insert(argReference);
        doors.push_back(std::move(door));
        ++loadedDoors;
        dirty = true;
        spdlog::info("bgl_places_loaded_door name={} loaded_doors={}", doors.back().name, loadedDoors);
    }

    bool BglPlaces::readDiscovered() {
        // Discovery only ever turns on in a game, but another save may have discovered less, so both ways count.
        bool changed = false;
        for (auto& marker : markers) {
            // A place read from a location has no map marker and keeps its flag.
            if (marker.reference == 0) {
                continue;
            }
            const auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(marker.reference);
            const auto* data = reference ? reference->extraList.GetByType<RE::ExtraMapMarker>() : nullptr;
            const bool  discovered = data && data->mapData && isDiscovered(*data->mapData);
            if (discovered != marker.discovered) {
                marker.discovered = discovered;
                changed = true;
            }
        }
        return changed;
    }

    void BglPlaces::build() {
        // Towns are the capital, town and settlement markers, per map root. A capital with its own worldspace (a
        // walled city) takes every door of that worldspace; any other door joins the nearest town of its root.
        dirty = false;
        struct Town {
            const Marker*                            marker = nullptr;
            bool                                     capital = false;
            RE::FormID                               ownWorld = 0;
            // Each building: its name and its doors; a name can repeat for doors far apart.
            std::vector<std::pair<std::string, std::vector<const Door*>>> buildings;
        };
        std::vector<Town> towns;
        std::unordered_map<std::string, std::size_t> byName;
        for (const auto& marker : markers) {
            const bool capital = isCapital(marker.type);
            if ((!capital && !isTown(marker.type)) || towns.size() >= MAX_TOWNS) {
                continue;
            }
            // The first marker of a name on a map wins, except that a capital replaces a town of the same name.
            const auto root = rootOfId(marker.world);
            const auto own = marker.world != root ? marker.world : RE::FormID{0};
            const auto key = rootKey(root) + "/" + marker.name;
            const auto found = byName.find(key);
            if (found != byName.end()) {
                if (capital && !towns[found->second].capital) {
                    towns[found->second] = {&marker, true, own, {}};
                }
                continue;
            }
            byName.emplace(key, towns.size());
            towns.push_back({&marker, capital, capital ? own : RE::FormID{0}, {}});
        }
        std::unordered_map<RE::FormID, std::size_t> cityOfWorld;
        for (std::size_t index = 0; index < towns.size(); ++index) {
            if (towns[index].ownWorld != 0) {
                cityOfWorld.emplace(towns[index].ownWorld, index);
            }
        }
        for (const auto& door : doors) {
            Town* home = nullptr;
            if (const auto city = cityOfWorld.find(door.world); city != cityOfWorld.end()) {
                home = &towns[city->second];
            } else {
                // A root's own doors go to towns in the root; doors of a worldspace sharing it may join any of its towns.
                const auto root = rootOfId(door.world);
                float      best = 0.0f;
                for (auto& town : towns) {
                    const auto townWorld = town.marker->world;
                    if (rootOfId(townWorld) != root || (door.world == root && townWorld != root)) {
                        continue;
                    }
                    const float distance = std::hypot(door.x - town.marker->x, door.y - town.marker->y);
                    const float reach = town.capital ? CAPITAL_RADIUS : TOWN_RADIUS;
                    if (distance < reach && (!home || distance < best)) {
                        home = &town;
                        best = distance;
                    }
                }
            }
            if (!home) {
                continue;
            }
            // The door joins the building of its name whose first door is close, else starts a building.
            auto building = std::find_if(home->buildings.begin(), home->buildings.end(), [&door](const auto& argBuilding) {
                const auto* first = argBuilding.second.front();
                return argBuilding.first == door.name && std::hypot(door.x - first->x, door.y - first->y) < BUILDING_SPREAD;
            });
            if (building != home->buildings.end()) {
                building->second.push_back(&door);
            } else if (home->buildings.size() < MAX_BUILDINGS) {
                home->buildings.push_back({door.name, {&door}});
            }
        }

        // Every marker and town is sent with its discovered flag; the page dims the undiscovered ones.
        auto        markerList = nlohmann::json::array();
        std::size_t discoveredCount = 0;
        for (const auto& marker : markers) {
            const char* kind = isCapital(marker.type) ? "capital" : (isTown(marker.type) ? "town" : "place");
            // icon is the game's map icon (MARKER_TYPE); the page draws it as the place's symbol.
            markerList.push_back({{"name", marker.name}, {"kind", kind}, {"icon", marker.type}, {"map", rootKey(rootOfId(marker.world))},
                {"x", std::lround(marker.x)}, {"y", std::lround(marker.y)}, {"discovered", marker.discovered}});
            discoveredCount += marker.discovered ? 1 : 0;
        }
        auto townList = nlohmann::json::array();
        townAreas.clear();
        std::size_t buildingCount = 0;
        for (const auto& town : towns) {
            auto buildings = nlohmann::json::array();
            for (const auto& [name, entrances] : town.buildings) {
                double sumX = 0.0, sumY = 0.0;
                auto   points = nlohmann::json::array();
                for (const auto* door : entrances) {
                    sumX += door->x;
                    sumY += door->y;
                    if (points.size() < MAX_DOORS_PER_BUILDING) {
                        points.push_back({std::lround(door->x), std::lround(door->y)});
                    }
                }
                const auto count = static_cast<double>(entrances.size());
                buildings.push_back({{"name", name}, {"x", std::lround(sumX / count)}, {"y", std::lround(sumY / count)}, {"doors", std::move(points)}});
            }
            buildingCount += buildings.size();
            const auto townRoot = rootOfId(town.marker->world);
            townAreas.push_back({town.marker->name, town.capital, town.marker->discovered, !buildings.empty(), town.ownWorld, town.marker->world,
                townRoot, town.marker->x, town.marker->y});
            townList.push_back({{"name", town.marker->name}, {"capital", town.capital}, {"map", rootKey(townRoot)}, {"discovered", town.marker->discovered},
                {"x", std::lround(town.marker->x)},
                {"y", std::lround(town.marker->y)}, {"buildings", std::move(buildings)}});
        }
        const nlohmann::json places{{"markers", std::move(markerList)}, {"towns", std::move(townList)},
            {"stats", {{"worlds", rootOf.size()}, {"doors", doors.size()}, {"loadedDoors", loadedDoors}, {"buildings", buildingCount},
                          {"ms", std::lround(walkMs)}}}};
        text = places.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        spdlog::info("bgl_places_payload towns={} buildings={} markers={} discovered={} bytes={}", towns.size(), buildingCount, markers.size(),
            discoveredCount, text.size());
    }

    std::optional<BglPlaces::TownHere> BglPlaces::townAt(const RE::TESWorldSpace* argWorld, float argX, float argY) {
        const auto root = argWorld && std::isfinite(argX) && std::isfinite(argY) ? mapRoot(argWorld) : RE::FormID{0};
        if (root == 0) {
            return std::nullopt;
        }
        // payload() rebuilds the towns when a door was added or a marker discovered since the last build.
        payload();
        const auto      world = argWorld->GetFormID();
        const TownArea* home = nullptr;
        float           best = 0.0f;
        for (const auto& town : townAreas) {
            if (town.ownWorld != 0 && town.ownWorld == world) {
                home = &town;
                break;
            }
            if (town.root != root || (world == root && town.markerWorld != root)) {
                continue;
            }
            const float distance = std::hypot(argX - town.x, argY - town.y);
            const float reach = town.capital ? CAPITAL_RADIUS : TOWN_RADIUS;
            if (distance < reach && (!home || distance < best)) {
                home = &town;
                best = distance;
            }
        }
        if (!home || !home->hasBuildings) {
            return std::nullopt;
        }
        return TownHere{home->name, home->capital};
    }
}
