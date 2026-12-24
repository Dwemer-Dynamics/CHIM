// The game's own local map of a town, saved for the Background Life map. Skyrim draws its local map
// live, when the player opens it, into a render target that the map menu shows through Scaleform
// (img://Local_Map); there is no image file to read, and CHIM does not ask the engine to draw one. So
// while Background Life is in use (roster NPCs, or its page opened since the load) and the player stands
// in a discovered town (BglPlaces::townAt, once the places are read) and opens the local map there, the
// drawn image is copied once, read back without waiting on the GPU, and saved on a worker thread as
//   Data/PrismaUI/views/CHIM/cache/localmap/<playthrough>/<worldspace>/<town>.<time>.jpg
// with a sidecar <town>.json holding the world position of the image's corners, read from the local
// map camera in the same frame, and the game date. A capture is taken again only once it is older than
// RECAPTURE_DAYS of game time. The image is what the menu showed, so the game's fog of war is in it;
// only towns the player has discovered and stands in are saved, and a save is only shown the captures
// of its own playthrough. Any failure leaves the page on its
// terrain, or its plain ground, and is logged once per reason.
#pragma once

#include <cstddef>
#include <cstdint>
#include <string>

namespace chim {
    // Static. onMapMenu and onInputBatch may run on any thread; everything else runs on the game thread, except
    // the encode and file writes, which run on one worker thread of its own.
    class BglLocalMap {
    public:
        // Game days after which a town's capture is taken again on the next visit.
        static constexpr float RECAPTURE_DAYS = 3.0f;
        // Most captures and bytes kept; the oldest captures are removed past either.
        static constexpr std::size_t   MAX_CAPTURES = 120;
        static constexpr std::uintmax_t MAX_CACHE_BYTES = 48ull * 1024 * 1024;
        // How long the camera must stay still before the image is read, so the engine has drawn it.
        static constexpr int SETTLE_MS = 350;
        // Longest a map opening is watched, and frames the GPU copy may take before the capture is dropped.
        static constexpr int WATCH_SECONDS = 120;
        static constexpr int MAX_READ_FRAMES = 120;
        // The narrowest view captured, in game units: a closer zoom waits for the player to zoom out.
        static constexpr float MIN_SPAN = 6000.0f;
        // How far the camera may be from the player, in game units, for the image to be the player's town.
        static constexpr float MAX_CAMERA_OFFSET = 3.0f * 4096.0f;
        // Where the captures are saved, under the CHIM views folder, and the URL the page loads them by.
        static constexpr auto CACHE_URL = "cache/localmap/";

        // From the menu open/close event: the map menu opened or closed.
        static void onMapMenu(bool argOpening);
        // Pace capture retries while the map pauses gameplay, including batches with no keys pressed.
        static void onInputBatch();
        // The Background Life page opened: captures are taken from now on in this load. Game thread.
        static void onPageOpened();
        // The captures of the playthrough being played, for the page, as JSON text: {"now": {"day", "date"}, "maps": [{"town", "src", "nw", "ne",
        // "sw", "w", "h", "day", "date"}]}, nw/ne/sw being the [x, y] world position of the image's top-left,
        // top-right and bottom-left corners. Game thread.
        static std::string payload();
    };
}
