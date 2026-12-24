// Map icon sync: hands the server the world-map art this game uses, so the server pages and the in-game
// Background Life map can show each place with the game's own map icon. Once per session, after the load
// order is accepted, it reads interface/map.swf (and SkyUI's interface/skyui/mapmarkerart.swf when the load
// order has it) through the game's archives and loose files, asks the server whether it already has icons for
// that content, and uploads the files when it does not. The server converts them to SVG; nothing of the game's
// art is shipped with CHIM. The SVGs it returns are kept for the Background Life view.

#pragma once

#include <cstdint>
#include <mutex>
#include <string>

namespace chim {
    // Single shared sync. onManifestAccepted() runs on any thread; the files are read on the game thread and the
    // answers arrive on the ApiClient worker, so the kept icons are guarded by a mutex.
    class MapIconSync {
    public:
        static constexpr auto PATH = "/api/v1/locations/map-icons";
        // The server's limit for one file (MapIcons::MAX_BYTES).
        static constexpr std::size_t MAX_BYTES = 4194304;

        static MapIconSync& get();

        // Called once this load's load order was accepted; the first call of a session reads and offers the files.
        void onManifestAccepted(std::uint64_t argEpoch);

        // The icons as a JSON object of SVG markup by marker type, "{}" until the server has sent them.
        std::string payload() const;

    private:
        MapIconSync() = default;

        // Game thread: reads the two files and asks the server for icons of their signature.
        void offer(std::uint64_t argEpoch);
        // Sends the request; with argFiles the files go too, else only the signature.
        void send(std::uint64_t argEpoch, bool argFiles);

        mutable std::mutex lock;
        bool               started = false;
        std::string        mapSwf;
        std::string        markerArt;
        std::string        signature;
        std::string        icons = "{}";
    };
}
