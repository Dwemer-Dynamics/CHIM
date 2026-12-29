// Sends places, map metadata and terrain tiles for the current Background Life opening.
#include "ui/BackgroundLifeView.h"
#include "features/bgl/BglLocalMap.h"
#include "features/bgl/BglPlaces.h"
#include "features/bgl/BglTerrain.h"
#include "features/locations/MapIconSync.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "skyrim/PluginForms.h"
#include "skyrim/WorldLod.h"
#include "ui/ViewSupport.h"
#include "ui/BackgroundLifeViewInternal.h"
#include <utility>

namespace chim {
    using backgroundLifeViewDetail::api;
    using backgroundLifeViewDetail::MAX_NAME;

    void BackgroundLifeView::sendPlaces() {
        // Built from the game only; the opening lets the page drop places meant for an earlier one.
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto message = "{\"opening\":\"" + std::to_string(opening) + "\",\"places\":" + BglPlaces::payload() + "}";
            api(prisma)->InteropCall(view, "chimBglSetPlaces", message.c_str());
            // The game's own map icons, converted by the server from this game's map.swf; "{}" until it has them.
            const auto icons = "{\"opening\":\"" + std::to_string(opening) + "\",\"icons\":" + MapIconSync::get().payload() + "}";
            api(prisma)->InteropCall(view, "chimBglSetMapIcons", icons.c_str());
            // The game's own local maps saved on the player's visits (BglLocalMap), after the towns they belong to.
            const auto maps = "{\"opening\":\"" + std::to_string(opening) + "\",\"localMaps\":" + BglLocalMap::payload() + "}";
            api(prisma)->InteropCall(view, "chimBglSetLocalMaps", maps.c_str());
        }
    }

    void BackgroundLifeView::readMaps() {
        // Each opening reads the registry again, so a map added on the server shows on the next opening.
        mapRoots.clear();
        const auto originOpening = opening;
        const auto originPage = generation;
        const bool queued = ApiClient::get().get(MAPS_PATH, [originOpening, originPage](const ApiResponse& argResponse) {
            const auto response = argResponse;
            ViewSupport::onGameThread([response, originOpening, originPage]() {
                if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage) {
                    return;
                }
                // A map is offered when its worldspace is in this load order; Tamriel always is.
                auto  list = nlohmann::json::array();
                auto* data = RE::TESDataHandler::GetSingleton();
                const auto& maps = response.body.is_object() ? response.body.value("maps", nlohmann::json()) : nlohmann::json();
                if (response.status == 200 && maps.is_array() && data) {
                    for (const auto& entry : maps) {
                        if (list.size() >= MAX_MAPS || !entry.is_object()) {
                            continue;
                        }
                        const auto id = entry.value("id", nlohmann::json());
                        const auto name = entry.value("name", nlohmann::json());
                        const auto worldspace = entry.value("worldspace", nlohmann::json());
                        if (!id.is_string() || id.get<std::string>().size() > 64 || !name.is_string() || !worldspace.is_object() ||
                            !worldspace.value("plugin", nlohmann::json()).is_string() || !worldspace.value("baseid", nlohmann::json()).is_string()) {
                            continue;
                        }
                        const auto local = ReferenceResolver::parseRid(worldspace["baseid"].get<std::string>());
                        auto* world = local ? PluginForms::lookup<RE::TESWorldSpace>(*data, *local, worldspace["plugin"].get<std::string>()) : nullptr;
                        const auto root = world ? BglPlaces::mapRoot(world) : RE::FormID{0};
                        if (root == 0) {
                            continue;
                        }
                        const auto key = BglPlaces::rootKey(root);
                        mapRoots[id.get<std::string>()] = key;
                        // The terrain grid's origin: the root's LOD settings, else cell 0 (Tamriel's tiles fit both).
                        const auto lod = WorldLod::of(RE::TESForm::LookupByID<RE::TESWorldSpace>(root));
                        // Built field by field: nested brace lists make nlohmann's constructors very slow to compile.
                        nlohmann::json grid = nlohmann::json::object();
                        grid["x0"] = lod ? lod->x0 : 0;
                        grid["y0"] = lod ? lod->y0 : 0;
                        nlohmann::json item = nlohmann::json::object();
                        item["id"] = id;
                        item["name"] = Text::limit(name.get<std::string>(), MAX_NAME);
                        item["world"] = key;
                        item["cells"] = entry.value("cells", nlohmann::json());
                        item["levels"] = entry.value("levels", nlohmann::json());
                        item["grid"] = std::move(grid);
                        item["regions"] = entry.value("regions", std::string("none"));
                        list.push_back(std::move(item));
                    }
                }
                if (list.empty()) {
                    // An older server, or none: Skyrim only, as before.
                    const auto key = BglPlaces::rootKey(BglTerrain::TAMRIEL);
                    mapRoots["skyrim"] = key;
                    nlohmann::json cells = nlohmann::json::object();
                    cells["x0"] = BglTerrain::MIN_CELL;
                    cells["y0"] = BglTerrain::MIN_CELL;
                    cells["x1"] = BglTerrain::MAX_CELL - 1;
                    cells["y1"] = BglTerrain::MAX_CELL - 1;
                    nlohmann::json item = nlohmann::json::object();
                    item["id"] = "skyrim";
                    item["name"] = "Skyrim";
                    item["world"] = key;
                    item["cells"] = std::move(cells);
                    item["levels"] = nlohmann::json::array({32, 16, 8, 4});
                    item["regions"] = "holds";
                    list.push_back(std::move(item));
                }
                sendMaps(list.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
            });
        }, LoadEpoch::current());
        if (!queued) {
            // No server: Skyrim only.
            sendMaps("[{\"id\":\"skyrim\",\"name\":\"Skyrim\",\"world\":\"" + BglPlaces::rootKey(BglTerrain::TAMRIEL) +
                     "\",\"cells\":{\"x0\":-96,\"y0\":-96,\"x1\":95,\"y1\":95},\"levels\":[32,16,8,4],\"regions\":\"holds\"}]");
        }
    }

    // Tag the selected maps with the opening that owns their worldspace keys.
    void BackgroundLifeView::sendMaps(const std::string& argMaps) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto message = "{\"opening\":\"" + std::to_string(opening) + "\",\"maps\":" + argMaps + "}";
            api(prisma)->InteropCall(view, "chimBglSetMaps", message.c_str());
        }
    }

    void BackgroundLifeView::sendTerrain(const std::vector<BglTerrain::Tile>& argTiles) {
        // Tiles are facts of the game's textures, not of an opening; only an open page is sent them.
        if (!prisma || !view || !compatible || !isOpen || generation != latestGeneration.load()) {
            return;
        }
        for (std::size_t start = 0; start < argTiles.size(); start += BglTerrain::MAX_REQUEST) {
            auto tiles = nlohmann::json::array();
            auto missing = nlohmann::json::array();
            // A dropped tile can be requested again, while a missing tile has no image.
            auto retry = nlohmann::json::array();
            for (std::size_t i = start; i < argTiles.size() && i < start + BglTerrain::MAX_REQUEST; ++i) {
                const auto& tile = argTiles[i];
                if (tile.retry) {
                    retry.push_back({tile.level, tile.x, tile.y});
                } else if (tile.src.empty()) {
                    missing.push_back({tile.level, tile.x, tile.y});
                } else {
                    tiles.push_back({tile.level, tile.x, tile.y, tile.src});
                }
            }
            const auto message = nlohmann::json{{"opening", std::to_string(opening)}, {"world", BglPlaces::rootKey(argTiles[start].world)},
                {"tiles", std::move(tiles)}, {"missing", std::move(missing)}, {"retry", std::move(retry)}}.dump();
            api(prisma)->InteropCall(view, "chimBglSetTerrain", message.c_str());
        }
    }
}
