// Map icon sync. See MapIconSync.h.

#include "features/locations/MapIconSync.h"
#include "core/Text.h"
#include "net/ApiClient.h"
#include "skyrim/GameTask.h"

#include <nlohmann/json.hpp>

#include <format>
#include <utility>

namespace chim {
    namespace {
        constexpr auto MAP_SWF = "Interface\\map.swf";
        constexpr auto MARKER_ART_SWF = "Interface\\skyui\\mapmarkerart.swf";

        // The whole file at argPath (relative to Data), through archives and loose files alike; empty when it is
        // missing or larger than the server accepts.
        std::string readFile(const char* argPath) {
            RE::BSResourceNiBinaryStream stream(argPath);
            if (!stream.good() || !stream.stream) {
                return {};
            }
            const auto size = stream.stream->totalSize;
            if (size == 0 || size > MapIconSync::MAX_BYTES) {
                return {};
            }
            std::string bytes(size, '\0');
            return stream.read(bytes.data(), size) ? bytes : std::string();
        }

        // 64-bit FNV-1a, as 16 lower-case hex digits: a content signature, not a security check.
        std::string signatureOf(const std::string& argFirst, const std::string& argSecond) {
            std::uint64_t hash = 0xcbf29ce484222325ULL;
            const auto    add = [&hash](const std::string& argBytes) {
                for (const auto byte : argBytes) {
                    hash ^= static_cast<std::uint8_t>(byte);
                    hash *= 0x100000001b3ULL;
                }
            };
            add(argFirst);
            add(std::string(1, '\0'));
            add(argSecond);
            return std::format("{:016x}", hash);
        }
    }

    MapIconSync& MapIconSync::get() {
        static MapIconSync instance;
        return instance;
    }

    void MapIconSync::onManifestAccepted(std::uint64_t argEpoch) {
        {
            const std::lock_guard guard(lock);
            if (started) {
                return;
            }
            started = true;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("map_icons_skipped reason=no_task_interface");
            return;
        }
        GameTask::add(tasks, [argEpoch]() { MapIconSync::get().offer(argEpoch); });
    }

    std::string MapIconSync::payload() const {
        const std::lock_guard guard(lock);
        return icons;
    }

    void MapIconSync::offer(std::uint64_t argEpoch) {
        auto map = readFile(MAP_SWF);
        if (map.empty()) {
            spdlog::warn("map_icons_skipped reason=no_map_swf");
            return;
        }
        auto art = readFile(MARKER_ART_SWF);
        {
            const std::lock_guard guard(lock);
            signature = signatureOf(map, art);
            mapSwf = std::move(map);
            markerArt = std::move(art);
        }
        send(argEpoch, false);
    }

    void MapIconSync::send(std::uint64_t argEpoch, bool argFiles) {
        nlohmann::json body{{"type", "locations.map_icons"}};
        {
            const std::lock_guard guard(lock);
            body["sig"] = signature;
            if (argFiles) {
                body["map_swf"] = Text::base64(mapSwf);
                if (!markerArt.empty()) {
                    body["marker_art"] = Text::base64(markerArt);
                }
            }
        }
        const auto queued = ApiClient::get().post(
            PATH, std::move(body),
            [argEpoch, argFiles](const ApiResponse& argResponse) {
                // Worker thread. A withdrawn or failed offer is logged once and made again on the next load.
                const auto retryNextLoad = []() {
                    auto&                 self = MapIconSync::get();
                    const std::lock_guard guard(self.lock);
                    self.started = false;
                };
                if (argResponse.withdrawn) {
                    retryNextLoad();
                    return;
                }
                const auto& answer = argResponse.body;
                if (argResponse.status != 200 || !answer.is_object() || !answer.contains("known") || !answer["known"].is_boolean()) {
                    spdlog::warn("map_icons_failed status={} files={} error={}", argResponse.status, argFiles, argResponse.error);
                    retryNextLoad();
                    return;
                }
                if (!answer["known"].get<bool>()) {
                    if (argFiles) {
                        spdlog::warn("map_icons_failed reason=not_stored");
                        retryNextLoad();
                    } else {
                        MapIconSync::get().send(argEpoch, true);
                    }
                    return;
                }
                const auto found = answer.find("icons");
                if (found == answer.end() || !found->is_object()) {
                    spdlog::warn("map_icons_failed reason=no_icons");
                    return;
                }
                auto& self = MapIconSync::get();
                const std::lock_guard guard(self.lock);
                self.icons = found->dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                // The files are only needed until the server has them.
                self.mapSwf.clear();
                self.markerArt.clear();
                spdlog::info("map_icons_ready icons={} uploaded={} sig={}", found->size(), argFiles, self.signature);
            },
            argEpoch);
        if (!queued) {
            spdlog::warn("map_icons_failed reason=not_queued");
            const std::lock_guard guard(lock);
            started = false;
        }
    }
}
