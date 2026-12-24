// Location export. See LocationExport.h. Like the voice export, one batch is built on the game
// thread at a time and the next one only after the server answered, so the game never stalls and
// the ApiClient queue never fills up, however many locations the load order has. The DLL sends
// only what the game knows; the server works out parents, holds, tags and map positions.

#include "features/locations/LocationExport.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/references/PluginEditorIds.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "net/ApiClient.h"
#include "skyrim/WorldLod.h"

#include <algorithm>
#include <cctype>
#include <cmath>
#include <filesystem>
#include <format>
#include <fstream>
#include <set>
#include <utility>

namespace chim {
    namespace {
        // Runs argWork on the game thread. Returns false when SKSE has no task interface.
        bool onGameThread(std::function<void()> argWork) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return false;
            }
            GameTask::add(tasks, std::move(argWork));
            return true;
        }

        // The BGSLocationRefType forms the previous plugin used to place a location; all are in Skyrim.esm.
        constexpr RE::FormID LOCATION_CENTER_REF_TYPE = 0x0001BDF1;
        constexpr RE::FormID INSIDE_ENTRANCE_REF_TYPE = 0x000130FC;
        constexpr RE::FormID BOSS_TREASURE_REF_TYPE = 0x000130F9;
        constexpr RE::FormID OUTSIDE_ENTRANCE_REF_TYPE = 0x000130FB;
        constexpr RE::FormID MAP_MARKER_REF_TYPE = 0x0010F63C;

        RE::TESObjectCELL* cellOf(const RE::TESObjectREFR& argReference) {
            auto* cell = argReference.GetParentCell();
            return cell ? cell : argReference.GetSaveParentCell();
        }

        // The other side of a load door, or null when the door has none or it is not in memory (as BglPlaces reads it).
        RE::NiPointer<RE::TESObjectREFR> linkedDoorOf(const RE::TESObjectREFR& argReference) {
            const auto* teleport = argReference.extraList.GetByType<RE::ExtraTeleport>();
            return teleport && teleport->teleportData ? teleport->teleportData->linkedDoor.get() : RE::NiPointer<RE::TESObjectREFR>();
        }

        // EXPORT_STATE_FILE in the SKSE log folder, or an empty path when SKSE has no log folder.
        std::filesystem::path exportStateFile() {
            const auto logDirectory = SKSE::log::log_directory();
            return logDirectory ? *logDirectory / LocationExport::EXPORT_STATE_FILE : std::filesystem::path();
        }

        // The saved formats by ApiUrl; an object, empty when the file is missing or malformed.
        nlohmann::json loadExportState() {
            std::ifstream file(exportStateFile(), std::ios::binary);
            if (!file) {
                return nlohmann::json::object();
            }
            auto saved = nlohmann::json::parse(file, nullptr, false);
            if (saved.is_discarded() || !saved.is_object()) {
                spdlog::warn("location_export_state_ignored path={} reason=malformed", LocationExport::EXPORT_STATE_FILE);
                return nlohmann::json::object();
            }
            return saved;
        }
    }

    LocationExport& LocationExport::get() {
        // Heap allocated and never deleted, like the other shared game-thread services.
        static auto* instance = new LocationExport();
        return *instance;
    }

    void LocationExport::setProgressHandler(ProgressHandler argHandler) {
        // Set once at kDataLoaded, on the game thread, before any export can start.
        onProgress = std::move(argHandler);
    }

    void LocationExport::start() {
        // The Utilities window's Send locations button.
        begin(false);
    }

    void LocationExport::begin(bool argAutomatic) {
        // Every loaded location with a name is listed once by FormID; the records are built batch by batch.
        if (progress.running) {
            // Pressing the button during an automatic export makes it the player's own: a load no longer stops it quietly.
            if (!argAutomatic) {
                automatic = false;
            }
            report();
            return;
        }
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        std::deque<RE::FormID> locations;
        if (dataHandler) {
            for (const auto* location : dataHandler->GetFormArray<RE::BGSLocation>()) {
                if (location && isNamed(location)) {
                    locations.push_back(location->GetFormID());
                }
            }
        }
        automatic = argAutomatic;
        quietFinish = false;
        batchFailed = false;
        finalSent = false;
        if (locations.empty()) {
            progress = {};
            finish("No named locations are loaded.");
            return;
        }

        ++runId;
        stopRequested = false;
        exportServer = Config::get().apiUrl;
        editorIdsKnown = PluginEditorIds::get().isFinished();
        // A full export reads the doors again, so doors a mod added since the last export are included.
        buildDoorIndex();
        queue = std::move(locations);
        exportId = Uuid::random();
        sequence = 0;
        progress = {};
        progress.running = true;
        progress.total = queue.size();
        spdlog::info("location_export_started locations={} export_id={} automatic={}", progress.total, exportId, automatic);
        sendNextBatch();
    }

    void LocationExport::stop() {
        // The batch on its way still arrives; its answer then ends the export.
        if (!progress.running) {
            return;
        }
        stopRequested = true;
        queue.clear();
        progress.message = "Stopping after the current batch...";
        report();
    }

    void LocationExport::onManifestAccepted(std::uint64_t argEpoch) {
        // Called from the ApiClient worker; the check itself runs on the game thread.
        if (!onGameThread([argEpoch]() {
                LocationExport::get().requestSyncStatus(argEpoch);
                LocationExport::get().sendVisited(argEpoch);
            })) {
            spdlog::warn("location_sync_status_skipped reason=no_task_interface");
        }
    }

    void LocationExport::requestSyncStatus(std::uint64_t argEpoch) {
        // At most once per load, never for a load that was already replaced.
        if (!Config::get().utilitiesAutoSyncLocations || !LoadEpoch::isReady(argEpoch) || syncCheckedEpoch == argEpoch) {
            return;
        }
        syncCheckedEpoch = argEpoch;
        const auto queued = ApiClient::get().get(
            SYNC_STATUS_PATH,
            [argEpoch](const ApiResponse& argResponse) {
                // Worker thread: anything but a well-formed 200 means unknown, logged once, never retried.
                if (argResponse.withdrawn) {
                    return;
                }
                const auto& answer = argResponse.body;
                const auto  needsSync = answer.is_object() ? answer.find("needs_sync") : answer.end();
                if (argResponse.status != 200 || !answer.is_object() || needsSync == answer.end() || !needsSync->is_boolean()) {
                    spdlog::warn("location_sync_status_unknown status={} error={}", argResponse.status, argResponse.error);
                    return;
                }
                const auto reasonField = answer.find("reason");
                auto       reason = reasonField != answer.end() && reasonField->is_string() ? reasonField->get<std::string>() : std::string();
                spdlog::info("location_sync_status needs_sync={} reason={} game_locations={}", needsSync->get<bool>(), reason.empty() ? "none" : reason,
                    answer.contains("game_locations") && answer["game_locations"].is_number_unsigned() ? answer["game_locations"].get<std::uint64_t>() : 0);
                if (!needsSync->get<bool>()) {
                    // A catalog the server calls current may still hold records of an older export format.
                    const auto queued = onGameThread([argEpoch]() {
                        if (exportedFormatOf(Config::get().apiUrl) < EXPORT_FORMAT) {
                            LocationExport::get().onSyncNeeded(argEpoch, "export_format");
                        }
                    });
                    if (!queued) {
                        spdlog::warn("location_auto_sync_skipped reason=no_task_interface");
                    }
                    return;
                }
                if (!onGameThread([argEpoch, reason = std::move(reason)]() { LocationExport::get().onSyncNeeded(argEpoch, reason); })) {
                    spdlog::warn("location_auto_sync_skipped reason=no_task_interface");
                }
            },
            argEpoch);
        if (!queued) {
            spdlog::warn("location_sync_status_unknown reason=not_queued");
        }
    }

    void LocationExport::onSyncNeeded(std::uint64_t argEpoch, const std::string& argReason) {
        // The same export as the button; a running export, manual or automatic, is left alone.
        if (!LoadEpoch::isReady(argEpoch)) {
            spdlog::info("location_auto_sync_skipped reason=load_changed");
            return;
        }
        if (progress.running) {
            spdlog::info("location_auto_sync_skipped reason=export_running");
            return;
        }
        if (!PluginEditorIds::get().isFinished()) {
            // Comes back here, on the game thread, once the plugin files are read; the load is checked again then.
            spdlog::info("location_auto_sync_waiting reason=editor_ids");
            PluginEditorIds::get().whenFinished([argEpoch, argReason]() { LocationExport::get().onSyncNeeded(argEpoch, argReason); });
            return;
        }
        spdlog::info("location_auto_sync_started reason={}", argReason.empty() ? "unknown" : argReason);
        begin(true);
    }

    void LocationExport::onGameEnding() {
        // stop() sends nothing more, so the server never gets final for a stopped export.
        if (!progress.running || !automatic) {
            return;
        }
        spdlog::info("location_auto_sync_stopping reason=load_changed");
        quietFinish = true;
        stop();
    }

    void LocationExport::sendOnFirstEntry(RE::BGSLocation* argLocation) {
        markVisited(argLocation);
        // Once per location and process: the catalog keeps it, and a full export refreshes it.
        // Unnamed locations are never sent.
        if (!argLocation || argLocation->IsDynamicForm() || !isNamed(argLocation) || !sentThisSession.insert(argLocation->GetFormID()).second) {
            return;
        }
        nlohmann::json body{{"type", "locations.upsert"}, {"location", recordOf(argLocation)}};
        if (!SaveState::playthroughId().empty()) {
            body["playthrough_id"] = SaveState::playthroughId();
        }
        const auto locationId = argLocation->GetFormID();
        const auto queued = ApiClient::get().post(UPSERT_PATH, std::move(body), [locationId](const ApiResponse& argResponse) {
            // Worker thread: only logs. A failed upsert is retried by the next export.
            if (argResponse.status != 200) {
                spdlog::warn("location_upsert_failed location={:08X} status={} error={}", locationId, argResponse.status, argResponse.error);
            }
        });
        if (!queued) {
            // Not sent: let the next entry try again.
            sentThisSession.erase(locationId);
        }
    }

    nlohmann::json LocationExport::recordOf(RE::BGSLocation* argLocation) {
        // Name, editor ID, parent, keywords and cleared flag, then the markers, each reference once.
        nlohmann::json record{{"rid", ReferenceResolver::toRid(argLocation->GetFormID())},
            {"name", Text::limit(Text::from(argLocation->GetFullName()), MAX_NAME_BYTES)}, {"cleared", argLocation->IsCleared()}};
        // The game keeps editor IDs only with a mod that keeps them; without one the plugin file's is used.
        auto editorId = usableEditorId(argLocation->GetFormEditorID());
        if (editorId.empty()) {
            editorId = usableEditorId(PluginEditorIds::get().locationEditorId(argLocation->GetFormID()));
        }
        if (!editorId.empty()) {
            record["editor_id"] = std::move(editorId);
        }
        if (const auto* parent = namedParentOf(argLocation)) {
            record["parent_rid"] = ReferenceResolver::toRid(parent->GetFormID());
        }

        auto keywords = nlohmann::json::array();
        for (const auto* keyword : argLocation->GetKeywords()) {
            const auto editorId = keyword ? usableEditorId(keyword->GetFormEditorID()) : std::string();
            if (!editorId.empty() && keywords.size() < MAX_KEYWORDS) {
                keywords.push_back(editorId);
            }
        }
        record["keywords"] = std::move(keywords);

        auto                                     markers = nlohmann::json::array();
        std::set<std::pair<std::string, RE::FormID>> seen;
        const auto add = [&markers, &seen](const char* argType, RE::FormID argRefId) {
            if (argType && argRefId != 0 && markers.size() < MAX_MARKERS && seen.emplace(argType, argRefId).second) {
                markers.push_back(markerOf(argType, argRefId));
            }
        };
        for (const auto& special : argLocation->specialRefs) {
            if (special.type) {
                add(markerTypeOf(special.type->GetFormID()), special.refData.refID);
            }
        }
        if (const auto world = argLocation->worldLocMarker.get()) {
            add("world_marker", world->GetFormID());
        }
        if (const auto horse = argLocation->horseLocMarker.get()) {
            add("horse_marker", horse->GetFormID());
        }
        // The load doors outside that lead into this location, enabled ones first.
        if (!doorIndexBuilt) {
            buildDoorIndex();
        }
        if (const auto doors = doorIndex.find(argLocation->GetFormID()); doors != doorIndex.end()) {
            std::size_t sent = 0;
            for (const bool wantDisabled : {false, true}) {
                for (const auto doorId : doors->second) {
                    const auto* door = RE::TESForm::LookupByID<RE::TESObjectREFR>(doorId);
                    if (sent < MAX_DOORS && door && door->IsDisabled() == wantDisabled) {
                        add("outside_door", doorId);
                        ++sent;
                    }
                }
            }
        }
        for (const auto markerId : namedMarkersOf(argLocation)) {
            add("map_marker", markerId);
        }
        record["markers"] = std::move(markers);
        return record;
    }

    std::vector<RE::FormID> LocationExport::namedMarkersOf(RE::BGSLocation* argLocation) {
        // A city, town or settlement also has the world map markers named like it near it: the game's own city icon,
        // which in some load orders no location lists (Whiterun's capitol marker). Near means near its world marker,
        // else near the first of its own references that stands in a worldspace.
        std::vector<RE::FormID> found;
        if (!doorIndexBuilt) {
            buildDoorIndex();
        }
        RE::NiPointer<RE::TESObjectREFR> anchor = argLocation->worldLocMarker.get();
        for (const auto& special : argLocation->specialRefs) {
            if (anchor && anchor->GetWorldspace()) {
                break;
            }
            anchor = RE::NiPointer<RE::TESObjectREFR>(RE::TESForm::LookupByID<RE::TESObjectREFR>(special.refData.refID));
        }
        if (!anchor || anchor->IsDeleted() || !anchor->GetWorldspace()
            || !(argLocation->HasKeywordString("LocTypeCity") || argLocation->HasKeywordString("LocTypeTown") || argLocation->HasKeywordString("LocTypeSettlement"))) {
            return found;
        }
        auto name = Text::from(argLocation->GetFullName());
        std::transform(name.begin(), name.end(), name.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
        if (const auto named = markerNameIndex.find(name); named != markerNameIndex.end()) {
            for (const auto markerId : named->second) {
                const auto* marker = RE::TESForm::LookupByID<RE::TESObjectREFR>(markerId);
                if (marker && marker->GetWorldspace() == anchor->GetWorldspace()
                    && marker->GetPosition().GetDistance(anchor->GetPosition()) <= MAX_NAMED_MARKER_DISTANCE) {
                    found.push_back(markerId);
                }
            }
        }
        return found;
    }

    bool LocationExport::visitedOnMap(RE::BGSLocation* argLocation) {
        // The game lets the player fast travel to a map marker only after being there, so one such marker of the
        // location (its world marker, its own references or its named city marker) means the player has been to it.
        const auto travelable = [](RE::FormID argRefId) {
            const auto* reference = argRefId != 0 ? RE::TESForm::LookupByID<RE::TESObjectREFR>(argRefId) : nullptr;
            const auto* map = reference && !reference->IsDeleted() ? reference->extraList.GetByType<RE::ExtraMapMarker>() : nullptr;
            return map && map->mapData && map->mapData->flags.all(RE::MapMarkerData::Flag::kCanTravelTo);
        };
        if (const auto world = argLocation->worldLocMarker.get(); world && travelable(world->GetFormID())) {
            return true;
        }
        for (const auto& special : argLocation->specialRefs) {
            if (travelable(special.refData.refID)) {
                return true;
            }
        }
        for (const auto markerId : namedMarkersOf(argLocation)) {
            if (travelable(markerId)) {
                return true;
            }
        }
        return false;
    }

    void LocationExport::sendVisited(std::uint64_t argEpoch) {
        // After each load (and after a full export, which may store locations the server could not name before): every
        // named location the player has been to by the map. The server replaces the playthrough's list with it.
        visitedThisLoad.clear();
        auto*       data = RE::TESDataHandler::GetSingleton();
        const auto  playthrough = SaveState::playthroughId();
        if (!data || playthrough.empty() || !LoadEpoch::isReady(argEpoch)) {
            return;
        }
        auto rids = nlohmann::json::array();
        for (auto* location : data->GetFormArray<RE::BGSLocation>()) {
            if (location && !location->IsDynamicForm() && isNamed(location) && visitedOnMap(location)) {
                rids.push_back(ReferenceResolver::toRid(location->GetFormID()));
                visitedThisLoad.insert(location->GetFormID());
            }
        }
        const auto count = rids.size();
        nlohmann::json body{{"type", "locations.visited"}, {"playthrough_id", playthrough}, {"complete", true}, {"rids", std::move(rids)}};
        const auto queued = ApiClient::get().post(VISITED_PATH, std::move(body), [count](const ApiResponse& argResponse) {
            // Worker thread: only logs. The next load sends the list again.
            if (argResponse.status != 200) {
                spdlog::warn("location_visited_failed status={} error={}", argResponse.status, argResponse.error);
                return;
            }
            spdlog::info("location_visited_sent locations={}", count);
        }, argEpoch);
        if (!queued) {
            spdlog::warn("location_visited_skipped reason=not_queued");
        }
    }

    void LocationExport::markVisited(RE::BGSLocation* argLocation) {
        // The player is in this location now: it is added to the playthrough's list, once per load.
        const auto playthrough = SaveState::playthroughId();
        if (!argLocation || argLocation->IsDynamicForm() || !isNamed(argLocation) || playthrough.empty()
            || !visitedThisLoad.insert(argLocation->GetFormID()).second) {
            return;
        }
        nlohmann::json body{{"type", "locations.visited"}, {"playthrough_id", playthrough}, {"complete", false},
            {"rids", nlohmann::json::array({ReferenceResolver::toRid(argLocation->GetFormID())})}};
        const auto locationId = argLocation->GetFormID();
        const auto queued = ApiClient::get().post(VISITED_PATH, std::move(body), [locationId](const ApiResponse& argResponse) {
            if (argResponse.status != 200) {
                spdlog::warn("location_visited_failed location={:08X} status={} error={}", locationId, argResponse.status, argResponse.error);
            }
        });
        if (!queued) {
            visitedThisLoad.erase(locationId);
        }
    }

    nlohmann::json LocationExport::markerOf(const char* argType, RE::FormID argRefId) {
        // A reference that is not in memory (an unloaded, non-persistent one) is sent by rid only.
        nlohmann::json marker{{"type", argType}, {"rid", ReferenceResolver::toRid(argRefId)}};
        auto*          reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(argRefId);
        if (!reference) {
            return marker;
        }
        // A persistent reference in a cell that is not loaded has no parent cell; the cell the save keeps for it
        // (its interior, or its worldspace's persistent cell) still says whether it stands outside, as ActorPosition reads it.
        const auto* cell = cellOf(*reference);
        const bool  interior = cell && cell->IsInteriorCell();
        if (cell) {
            marker["cell_rid"] = ReferenceResolver::toRid(cell->GetFormID());
            marker["interior"] = interior;
        }
        if (auto* worldspace = interior ? nullptr : reference->GetWorldspace()) {
            marker["worldspace"] = worldspaceOf(worldspace);
        }
        const auto position = reference->GetPosition();
        if (std::isfinite(position.x) && std::isfinite(position.y) && std::isfinite(position.z)) {
            marker["position"] = {position.x, position.y, position.z};
        }
        marker["disabled"] = reference->IsDisabled();
        // A map marker carries the icon the game shows for it on the world map (city, cave, Dwarven ruin and so on).
        if (const auto* mapMarker = reference->extraList.GetByType<RE::ExtraMapMarker>(); mapMarker && mapMarker->mapData) {
            marker["map_icon"] = mapMarker->mapData->type.underlying();
        }
        return marker;
    }

    nlohmann::json LocationExport::worldspaceOf(RE::TESWorldSpace* argWorldspace) {
        // The server uses the parent and the map flag to compare positions across city worldspaces.
        nlohmann::json worldspace{{"rid", ReferenceResolver::toRid(argWorldspace->GetFormID())},
            {"uses_parent_map", sharesParentCoordinates(*argWorldspace)}};
        if (const auto editorId = usableEditorId(argWorldspace->GetFormEditorID()); !editorId.empty()) {
            worldspace["editor_id"] = editorId;
        }
        if (const auto name = Text::limit(Text::from(argWorldspace->GetFullName()), MAX_NAME_BYTES); !name.empty()) {
            worldspace["name"] = name;
        }
        if (argWorldspace->parentWorld) {
            worldspace["parent_rid"] = ReferenceResolver::toRid(argWorldspace->parentWorld->GetFormID());
        }
        // The area and levels of its terrain LOD, so the server knows which map tiles it can have.
        if (const auto lod = WorldLod::of(argWorldspace)) {
            worldspace["lod"] = {{"x0", lod->x0}, {"y0", lod->y0}, {"stride", lod->stride}, {"min_level", lod->minLevel}, {"max_level", lod->maxLevel}};
        }
        return worldspace;
    }

    bool LocationExport::sharesParentCoordinates(const RE::TESWorldSpace& argWorldspace) {
        // kUseMapData alone only means "show the parent's map". The offset tells whether positions line up too:
        // a scale of 1 with no offset, or all zero (a worldspace without ONAM data).
        if (!argWorldspace.parentWorld || !argWorldspace.parentUseFlags.all(RE::TESWorldSpace::ParentUseFlag::kUseMapData)) {
            return false;
        }
        const auto& offset = argWorldspace.worldMapOffsetData;
        if (std::abs(offset.mapOffsetX) >= 1.0f || std::abs(offset.mapOffsetY) >= 1.0f) {
            return false;
        }
        return std::abs(offset.mapScale - 1.0f) < 0.001f || offset.mapScale == 0.0f;
    }

    void LocationExport::buildDoorIndex() {
        // Only persistent references are walked: load doors are persistent, and the walk stays cheap.
        doorIndex.clear();
        markerNameIndex.clear();
        doorIndexBuilt = true;
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        if (!dataHandler) {
            return;
        }
        std::size_t doors = 0;
        for (auto* world : dataHandler->GetFormArray<RE::TESWorldSpace>()) {
            if (!world || !world->persistentCell) {
                continue;
            }
            world->persistentCell->ForEachReference([&doors](RE::TESObjectREFR* argReference) {
                if (!argReference || argReference->IsDeleted()) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                if (const auto* map = argReference->extraList.GetByType<RE::ExtraMapMarker>(); map && map->mapData) {
                    auto name = Text::from(map->mapData->locationName.GetFullName());
                    std::transform(name.begin(), name.end(), name.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
                    if (!name.empty()) {
                        markerNameIndex[name].push_back(argReference->GetFormID());
                    }
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                if (!argReference->extraList.HasType<RE::ExtraTeleport>()) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                const auto  linked = linkedDoorOf(*argReference);
                const auto* cell = linked ? cellOf(*linked) : nullptr;
                const auto* location = cell && cell->IsInteriorCell() ? cell->GetLocation() : nullptr;
                if (location && !location->IsDynamicForm()) {
                    auto& list = doorIndex[location->GetFormID()];
                    if (list.size() < MAX_INDEXED_DOORS) {
                        list.push_back(argReference->GetFormID());
                        ++doors;
                    }
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
        }
        spdlog::info("location_door_index locations={} doors={} map_names={}", doorIndex.size(), doors, markerNameIndex.size());
    }

    bool LocationExport::isNamed(const RE::BGSLocation* argLocation) {
        // A location without a full name cannot be named to an NPC, so the server does not store it.
        const auto name = Text::from(argLocation ? argLocation->GetFullName() : nullptr);
        return name.find_first_not_of(" \t\r\n") != std::string::npos;
    }

    const RE::BGSLocation* LocationExport::namedParentOf(const RE::BGSLocation* argLocation) {
        // Unnamed parents are not sent, so the hierarchy skips over them. The depth limit guards
        // against a mod that makes locations each other's parent.
        const auto* parent = argLocation->parentLoc;
        for (std::size_t depth = 0; parent && depth < MAX_PARENT_DEPTH; ++depth, parent = parent->parentLoc) {
            if (parent->IsDynamicForm()) {
                return nullptr;
            }
            if (isNamed(parent)) {
                return parent;
            }
        }
        return nullptr;
    }

    const char* LocationExport::markerTypeOf(RE::FormID argRefTypeId) {
        // Other ref types (boss, patrol and the like) say nothing about where the location is.
        switch (argRefTypeId) {
            case LOCATION_CENTER_REF_TYPE:
                return "location_center";
            case INSIDE_ENTRANCE_REF_TYPE:
                return "inside_entrance";
            case BOSS_TREASURE_REF_TYPE:
                return "boss_treasure";
            case OUTSIDE_ENTRANCE_REF_TYPE:
                return "outside_entrance";
            case MAP_MARKER_REF_TYPE:
                return "map_marker";
            default:
                return nullptr;
        }
    }

    std::string LocationExport::usableEditorId(const char* argEditorId) {
        // The server refuses a whole record for a malformed editor ID, so such IDs are left out here.
        const auto editorId = Text::from(argEditorId);
        if (editorId.empty() || editorId.size() > MAX_NAME_BYTES) {
            return {};
        }
        for (const unsigned char character : editorId) {
            if (character < 0x21 || character > 0x7E) {
                return {};
            }
        }
        return editorId;
    }

    void LocationExport::sendNextBatch() {
        // Locations that no longer resolve are skipped; an empty queue ends the export.
        nlohmann::json records = nlohmann::json::array();
        while (!queue.empty() && records.size() < BATCH_SIZE) {
            auto* location = RE::TESForm::LookupByID<RE::BGSLocation>(queue.front());
            queue.pop_front();
            if (location) {
                records.push_back(recordOf(location));
                sentThisSession.insert(location->GetFormID());
            }
        }
        // When the last locations stopped resolving after a batch already went out without final, an empty batch
        // still closes the export, so the server records it as complete. Refused records do not hold final back:
        // they are runtime or unknown-plugin forms that a later export could not store either.
        const bool closeOnly = records.empty() && !stopRequested && !batchFailed && !finalSent && sequence > 0;
        if (records.empty() && !closeOnly) {
            finish(stopRequested ? "Stopped." : "Done.");
            return;
        }

        const auto count = records.size();
        ++sequence;
        progress.message = std::format("Sending locations ({} of {})...", progress.sent + count, progress.total);
        report();
        finalSent = queue.empty() && !batchFailed;
        nlohmann::json body{{"type", "locations.batch"}, {"export_id", exportId}, {"sequence", sequence}, {"final", finalSent},
            {"locations", std::move(records)}};
        if (!SaveState::playthroughId().empty()) {
            body["playthrough_id"] = SaveState::playthroughId();
        }
        const auto queued = ApiClient::get().post(BATCH_PATH, std::move(body), [id = runId, count](const ApiResponse& argResponse) {
            // Worker thread: only plain values go back to the game thread.
            const auto&       answer = argResponse.body;
            const std::size_t stored = answer.is_object()
                ? answer.value("inserted", std::size_t{0}) + answer.value("updated", std::size_t{0}) + answer.value("unchanged", std::size_t{0})
                : 0;
            const auto  refusedList = answer.is_object() ? answer.find("refused") : answer.end();
            std::size_t refused = answer.is_object() && refusedList != answer.end() && refusedList->is_array() ? refusedList->size() : 0;
            auto        error = answer.is_object() ? answer.value("error", std::string()) : std::string();
            if (error.empty()) {
                error = argResponse.error;
            }
            onGameThread([id, count, status = argResponse.status, connected = argResponse.connected, stored, refused, error = std::move(error)]() {
                LocationExport::get().onBatchAnswered(id, count, status, connected, stored, refused, error);
            });
        });
        if (!queued) {
            finish("The server connection is not available; check ApiUrl in chim.ini.");
        }
    }

    void LocationExport::onBatchAnswered(std::uint64_t argRunId, std::size_t argCount, int argStatus, bool argConnected, std::size_t argStored,
        std::size_t argRefused, const std::string& argError) {
        // A failed batch counts all its locations as refused; a server that cannot be reached ends the export.
        if (argRunId != runId || !progress.running) {
            return;
        }
        progress.sent += argCount;
        if (argStatus == 200) {
            // Only one batch is on its way at a time, so this is the final batch's answer: the export is complete. One
            // that began before the editor IDs were known does not count, so the next load sends them.
            if (finalSent && editorIdsKnown) {
                saveExportedFormat(exportServer);
            }
            progress.stored += argStored;
            progress.refused += argRefused;
            if (argRefused > 0) {
                spdlog::warn("location_export_refused count={} sequence={}", argRefused, sequence);
            }
        } else {
            progress.refused += argCount;
            // The server did not store this batch, so the export is not complete: the last batch must not claim final.
            batchFailed = true;
            spdlog::warn("location_export_batch_failed status={} error={}", argStatus, argError);
        }
        if (!argConnected) {
            finish("The server could not be reached.");
            return;
        }
        if (stopRequested) {
            finish("Stopped.");
            return;
        }
        sendNextBatch();
    }

    void LocationExport::finish(const std::string& argMessage) {
        // The summary goes to the window, the log and, since the window may be closed, a notification.
        progress.running = false;
        queue.clear();
        progress.message = std::format("{} {} of {} locations stored, {} refused.", argMessage, progress.stored, progress.total, progress.refused);
        report();
        spdlog::info("location_export_finished stored={} refused={} total={} automatic={} message={}", progress.stored, progress.refused, progress.total,
            automatic, argMessage);
        // An automatic export that a load stopped ends without a notification: the player did not start it.
        if (!quietFinish) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM locations: " + progress.message).c_str(), nullptr, false);
        }
        automatic = false;
        quietFinish = false;
    }

    int LocationExport::exportedFormatOf(const std::string& argServer) {
        // A missing file or server means no complete export was recorded yet.
        const auto saved = loadExportState();
        const auto entry = saved.find(argServer);
        return entry != saved.end() && entry->is_number_integer() ? entry->get<int>() : 0;
    }

    void LocationExport::saveExportedFormat(const std::string& argServer) {
        // A small file rewritten whole; a failed write only means one more full export next load.
        auto saved = loadExportState();
        saved[argServer] = EXPORT_FORMAT;
        std::ofstream file(exportStateFile(), std::ios::binary | std::ios::trunc);
        if (!file || !(file << saved.dump())) {
            spdlog::warn("location_export_state_not_written path={}", EXPORT_STATE_FILE);
        }
    }

    void LocationExport::report() {
        // Game thread, so the handler may call into the Utilities window directly.
        if (onProgress) {
            onProgress(progress);
        }
    }
}
