// Combines the server roster with live actor positions on the game thread for this opening.
#include "ui/BackgroundLifeView.h"
#include "features/bgl/BglPlaces.h"
#include "features/bgl/BglTerrain.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "ui/BrowserView.h"
#include "ui/ViewSupport.h"
#include "ui/BackgroundLifeViewInternal.h"
#include <cmath>
#include <initializer_list>
#include <utility>

namespace chim {
    using backgroundLifeViewDetail::api;
    using backgroundLifeViewDetail::flagOf;
    using backgroundLifeViewDetail::MAX_NAME;
    using backgroundLifeViewDetail::MAX_WORD;
    using backgroundLifeViewDetail::textOrNull;

    namespace {
        constexpr std::size_t MAX_TEXT = 160;

        // Where an NPC is on a map, as the page draws it.
        struct Placement {
            // The map root the position is drawn on, as BglPlaces::rootKey names it ("0000003C" for Skyrim),
            // "other" for a worldspace whose map is not known, or "none" when the position is unknown.
            std::string map = "none";
            std::string worldspace;
            double      x = 0.0;
            double      y = 0.0;
            bool        interior = false;
            std::string cell;
            // "live" (the actor itself), "door" (the door out of its interior), "location" (its
            // location's map marker), "server" (the server's newest sample) or "none".
            std::string source = "none";
        };

        // A worldspace's name for the page: its display name, else its editor ID.
        std::string worldName(const RE::TESWorldSpace& argWorld) {
            auto name = Text::from(argWorld.GetFullName());
            if (name.empty()) {
                name = Text::from(argWorld.GetFormEditorID());
            }
            return Text::limit(name, MAX_TEXT);
        }

        // Fills argOut with where an outdoor reference stands. False indoors, without a worldspace or
        // when the game gives a position that is not a number.
        bool exteriorPoint(const RE::TESObjectREFR& argRef, Placement& argOut, const char* argSource) {
            const auto* cell = argRef.GetParentCell();
            if (!cell) {
                cell = argRef.GetSaveParentCell();
            }
            const auto* world = cell && !cell->IsInteriorCell() ? argRef.GetWorldspace() : nullptr;
            const auto  position = argRef.GetPosition();
            if (!world || !std::isfinite(position.x) || !std::isfinite(position.y)) {
                return false;
            }
            // Drawn on the map of its root: Tamriel for the walled cities, Solstheim for itself, and so on.
            const auto root = BglPlaces::mapRoot(world);
            argOut.map = root != 0 ? BglPlaces::rootKey(root) : "other";
            argOut.worldspace = worldName(*world);
            argOut.x = position.x;
            argOut.y = position.y;
            argOut.source = argSource;
            return true;
        }

        // The outside end of a door in argCell that leads out of it, if any of its doors does.
        bool exteriorDoor(const RE::TESObjectCELL& argCell, Placement& argOut) {
            bool found = false;
            argCell.ForEachReference([&](RE::TESObjectREFR* argRef) {
                auto* teleport = argRef ? argRef->extraList.GetByType<RE::ExtraTeleport>() : nullptr;
                const auto linked = teleport && teleport->teleportData ? teleport->teleportData->linkedDoor.get() : RE::NiPointer<RE::TESObjectREFR>();
                if (linked && exteriorPoint(*linked, argOut, "door")) {
                    found = true;
                    return RE::BSContainer::ForEachResult::kStop;
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
            return found;
        }

        // The map marker of argLocation or of the nearest location above it that has one.
        bool locationMarker(const RE::BGSLocation* argLocation, Placement& argOut) {
            for (int depth = 0; argLocation && depth < 6; ++depth, argLocation = argLocation->parentLoc) {
                const auto marker = argLocation->worldLocMarker.get();
                if (marker && exteriorPoint(*marker, argOut, "location")) {
                    return true;
                }
            }
            return false;
        }

        // Where argActor is now. Indoors it is drawn at the door out of its building, else at its
        // location's map marker; an unloaded persistent actor keeps the cell and position the save holds.
        Placement livePlacement(RE::Actor& argActor) {
            Placement placement;
            const auto* cell = argActor.GetParentCell();
            if (!cell) {
                cell = argActor.GetSaveParentCell();
            }
            if (!cell) {
                return placement;
            }
            if (!cell->IsInteriorCell()) {
                exteriorPoint(argActor, placement, "live");
                return placement;
            }
            const auto cellName = Text::limit(Text::from(cell->GetFullName()), MAX_TEXT);
            const auto* location = argActor.GetCurrentLocation();
            if (!location) {
                location = cell->GetLocation();
            }
            if (!exteriorDoor(*cell, placement)) {
                locationMarker(location, placement);
            }
            placement.interior = true;
            placement.cell = cellName;
            return placement;
        }

        // The actor of one server reference {"plugin", "refid"}: plugin + local FormID, or the full
        // runtime FormID when the plugin is empty. Game thread.
        RE::Actor* findActor(const nlohmann::json& argReference) {
            if (!argReference.is_object() || !argReference.contains("plugin") || !argReference["plugin"].is_string() ||
                !argReference.contains("refid") || !argReference["refid"].is_string()) {
                return nullptr;
            }
            const auto plugin = argReference["plugin"].get<std::string>();
            const auto formId = ReferenceResolver::parseRid(argReference["refid"].get<std::string>());
            if (!formId) {
                return nullptr;
            }
            return plugin.empty() ? ReferenceResolver::findActor(*formId) : ReferenceResolver::findActor(plugin, *formId);
        }

        // One word field of argObject from argAllowed, or "" when it is anything else.
        std::string wordOf(const nlohmann::json& argObject, const char* argKey, std::initializer_list<const char*> argAllowed) {
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_string()) {
                return {};
            }
            const auto value = found->get<std::string>();
            for (const auto* allowed : argAllowed) {
                if (value == allowed) {
                    return value;
                }
            }
            return {};
        }
    }

    void BackgroundLifeView::refresh(std::uint64_t argRequest) {
        // Each read retires the last one, including a refused enqueue.
        request = argRequest == 0 ? request + 1 : argRequest;
        sendState("loading");
        const auto origin = session;
        const auto originOpening = opening;
        const auto originRequest = request;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.game.roster"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId}};
        const bool queued = ApiClient::get().post(ROSTER_PATH, body,
            [origin, originOpening, originRequest, originPage](const ApiResponse& argResponse) {
                // No page calls or engine reads occur on the HTTP worker.
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originRequest, originPage]() {
                    if (!isOpen || opening != originOpening || request != originRequest || generation != originPage ||
                        latestGeneration.load() != originPage || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 409) {
                        sendState("stale");
                        return;
                    }
                    if (response.status == 404 || response.status == 405) {
                        // A server from before the roster read.
                        sendState("unsupported");
                        return;
                    }
                    if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "bgl.game.roster" ||
                        data.value("playthrough_id", nlohmann::json()) != origin.playthroughId ||
                        data.value("session_id", nlohmann::json()) != origin.sessionId || !data.contains("npcs") ||
                        !data["npcs"].is_array() || data["npcs"].size() > MAX_NPCS) {
                        sendState("error");
                        return;
                    }
                    actorsById.clear();
                    rosterIds.clear();
                    auto npcs = nlohmann::json::array();
                    std::string targetId;
                    for (const auto& npc : data["npcs"]) {
                        const auto id = npc.is_object() ? npc.value("character_id", nlohmann::json()) : nlohmann::json();
                        const auto name = npc.is_object() ? npc.value("name", nlohmann::json()) : nlohmann::json();
                        if (!id.is_number_integer() || id.get<std::int64_t>() < 1 || !name.is_string()) {
                            sendState("error");
                            return;
                        }
                        const auto characterId = id.get<std::int64_t>();
                        rosterIds.insert(characterId);
                        // Prefer the wheel reference when several actors share a roster entry.
                        RE::Actor* actor = nullptr;
                        if (npc.contains("actors") && npc["actors"].is_array()) {
                            for (const auto& reference : npc["actors"]) {
                                auto* candidate = findActor(reference);
                                if (!candidate) {
                                    continue;
                                }
                                if (!fromWheel || candidate->GetFormID() == targetActor) {
                                    actor = candidate;
                                    break;
                                }
                                if (!actor) {
                                    actor = candidate;
                                }
                            }
                        }
                        Placement placement;
                        if (actor) {
                            actorsById[characterId] = actor->GetFormID();
                            if (actor->GetFormID() == targetActor) {
                                targetId = std::to_string(characterId);
                            }
                            placement = livePlacement(*actor);
                        }
                        // Without a live map position, the server's newest sample is drawn.
                        const auto map = npc.value("map", nlohmann::json());
                        if (placement.source == "none" && map.is_object() && map.contains("x") && map["x"].is_number() &&
                            map.contains("y") && map["y"].is_number()) {
                            // The server names the map; this opening's registry knows its worldspace.
                            const auto mapId = map.value("map_id", nlohmann::json());
                            const auto known = mapId.is_string() ? mapRoots.find(mapId.get<std::string>()) : mapRoots.end();
                            if (known != mapRoots.end()) {
                                placement.map = known->second;
                            } else if (flagOf(map, "skyrim")) {
                                placement.map = BglPlaces::rootKey(BglTerrain::TAMRIEL);
                            } else {
                                placement.map = "other";
                            }
                            placement.x = map["x"].get<double>();
                            placement.y = map["y"].get<double>();
                            placement.interior = placement.interior || flagOf(map, "interior");
                            placement.source = "server";
                        }
                        nlohmann::json seen;
                        if (const auto raw = npc.value("seen", nlohmann::json()); raw.is_object()) {
                            seen = {{"date", textOrNull(raw, "date", MAX_WORD * 2)}, {"time", textOrNull(raw, "time", MAX_WORD)},
                                {"near", flagOf(raw, "near_player")}};
                        }
                        nlohmann::json lastRun;
                        if (const auto raw = npc.value("last_run", nlohmann::json()); raw.is_object()) {
                            lastRun = {{"date", textOrNull(raw, "date", MAX_WORD * 2)}, {"time", textOrNull(raw, "time", MAX_WORD)},
                                {"status", wordOf(raw, "status", {"done", "invalid"})}, {"trigger", wordOf(raw, "trigger", {"manual", "schedule", "auto"})}};
                        }
                        nlohmann::json drive;
                        if (const auto raw = npc.value("drive", nlohmann::json()); raw.is_object()) {
                            drive = {{"action", wordOf(raw, "action", {"travel", "stay"})}, {"place", textOrNull(raw, "place", MAX_TEXT)},
                                {"status", wordOf(raw, "status", {"proposed", "executed"})}, {"home", flagOf(raw, "home")},
                                {"intent", wordOf(raw, "intent", {"sleep", "eat", "work", "socialize", "relax"})}};
                        }
                        const auto finite = std::isfinite(placement.x) && std::isfinite(placement.y);
                        npcs.push_back({
                            {"id", std::to_string(characterId)},
                            {"livePortrait", BrowserView::livePortrait(npc)},
                            {"portrait", BrowserView::portraitUrl(npc)},
                            {"name", Text::limit(name.get<std::string>(), MAX_NAME)},
                            {"schedule", wordOf(npc, "schedule", {"standard", "daily"})},
                            {"control", wordOf(npc, "control", {"observe", "drive"})},
                            {"relation", wordOf(npc, "relation", {"detached", "companion"})},
                            {"state", wordOf(npc, "state", {"travel", "stay", "own"})},
                            {"drive", drive},
                            {"place", textOrNull(npc, "place", MAX_TEXT)},
                            {"seen", seen},
                            {"lastRun", lastRun},
                            {"runPending", flagOf(npc, "run_pending")},
                            {"found", actor != nullptr},
                            {"pos", {{"map", finite ? placement.map : std::string("none")}, {"worldspace", placement.worldspace},
                                        {"x", finite ? placement.x : 0.0}, {"y", finite ? placement.y : 0.0},
                                        {"interior", placement.interior}, {"cell", placement.cell}, {"source", finite ? placement.source : std::string("none")}}},
                        });
                    }
                    const auto state = nlohmann::json{{"npcs", std::move(npcs)}, {"truncated", flagOf(data, "truncated")},
                        {"target", targetActor ? nlohmann::json{{"name", targetName}, {"enrolled", !targetId.empty()},
                            {"fromWheel", fromWheel}, {"id", targetId}} : nlohmann::json()}};
                    sendState("ready", state.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
                });
            }, origin.localEpoch);
        if (!queued) {
            sendState("error");
        }
    }

    void BackgroundLifeView::sendState(const std::string& argStatus, const std::string& argData) {
        // The public DTO and receipts are the only values sent to Prisma.
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"request", std::to_string(request)},
                {"status", argStatus}, {"data", nlohmann::json::parse(argData, nullptr, false)}}
                                   .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            api(prisma)->InteropCall(view, "chimBglSetState", state.c_str());
        }
    }
}
