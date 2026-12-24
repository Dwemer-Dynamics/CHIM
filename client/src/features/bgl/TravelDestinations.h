// travel_to destinations: the places a direct line attests for "lead the way". The game lists at most MAX_PLACES
// locations the player has discovered on the world map (their map marker can be fast travelled to), whose marker
// is on the map the listener stands on (a walled city is on its parent's map), nearest first, leaving out one the
// listener is already at. Indoors the distances count from where the listener comes out (LoadDoors). Each row
// is exactly {rid, name, distance}: the location's runtime FormID, its name and the distance in game units. The
// server keeps only the ones its location catalog knows and drives the NPC there through Background Life
// (bgl.drive.for_dialogue), so nothing here starts a trip. A cancelled reply never starts one either: the server
// claims the drive only after the reply's closing line has played. Game thread only; keeps no state.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>

namespace chim {
    class TravelDestinations {
    public:
        // server.capabilities.travel_to, the integer flag and the attested list.
        static constexpr auto CAPABILITY = "travel_to";
        static constexpr auto DESTINATIONS = "travel_to_destinations";
        // The server takes at most 25 places.
        static constexpr std::size_t MAX_PLACES = 25;
        // A place whose marker is this close to the listener is where it already is, so it is not listed.
        static constexpr float HERE_DISTANCE = 4096.0f;

        // Game thread. Fills argPlaces and returns true when at least one place was listed. A listener
        // with no discovered place on its map, or in an interior without a known way out, lists none.
        static bool collect(RE::Actor& argListener, nlohmann::json& argPlaces);
    };
}
