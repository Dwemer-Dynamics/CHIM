// Custom locations (named places): the player saves the spot they stand on as a custom location,
// with a name, a size, types (Camp, Home, Town...) and a description, and updates or removes such a
// place, from the Utilities window. The DLL sends only the player's position, the worldspace and the
// chosen values; the server stores the place, picks its parent and hold, decides which place holds a
// position and tells NPCs about it in the dialogue scene. Places exist outdoors only: an interior has
// no map position. The same places are edited on chim's Locations page (Custom Locations).
// Server side: POST /api/v1/locations/place (chim, managers/LocationManager/README.md).

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <functional>
#include <string>
#include <vector>

namespace chim {
    // Single shared service. Every public method runs on the game thread; requests run on the
    // ApiClient worker and hand their answers back to the game thread, so the state is only touched there.
    class NamedPlaces {
    public:
        static constexpr auto PLACE_PATH = "/api/v1/locations/place";
        // The server takes names of at most 80 characters; in UTF-8 that is at most 320 bytes.
        static constexpr std::size_t MAX_NAME_BYTES = 320;
        // The server's radius range, in game units.
        static constexpr double MIN_RADIUS = 256.0;
        static constexpr double MAX_RADIUS = 8192.0;
        // The server takes at most 12 types and descriptions of at most 1000 characters (4000 bytes in UTF-8).
        static constexpr std::size_t MAX_TAGS = 12;
        static constexpr std::size_t MAX_TAG_BYTES = 160;
        static constexpr std::size_t MAX_DESCRIPTION_BYTES = 4000;

        // What the Utilities window shows.
        struct State {
            // A request is on its way; the buttons wait for its answer.
            bool         busy = false;
            // The player stood outdoors, in a worldspace, when last looked at.
            bool         outdoors = false;
            // A named place holds the player's position.
            bool         hasPlace = false;
            std::int64_t placeId = 0;
            std::string  placeName;
            // "player" (this playthrough only) or "curated" (every playthrough).
            std::string  placeKind;
            // The place's types and description, and the game location and hold the server hung it from.
            std::vector<std::string> placeTags;
            std::string  placeDescription;
            std::string  placeParent;
            std::string  placeHold;
            // Background Life can send NPCs there: typed City, Town or Home and hanging from a game location.
            bool         bglPlace = false;
            // Places this playthrough has named, and how many it may name; 0 when not known yet.
            std::size_t  count = 0;
            std::size_t  limit = 0;
            std::string  message;
        };

        // Called on the game thread each time the state changes.
        using StateHandler = std::function<void(const State&)>;

        // Returns the shared service.
        static NamedPlaces& get();

        // Sets who hears about the state (the Utilities window). Call once, at kDataLoaded.
        void setStateHandler(StateHandler argHandler);

        // Asks the server which named place holds the player's position, such as when the window opens.
        void look();

        // Names the spot the player stands on. argShared keeps the place for every playthrough
        // instead of this one only. argTags are its types; an empty argDescription means none.
        void create(const std::string& argName, double argRadius, bool argShared, const std::vector<std::string>& argTags,
            const std::string& argDescription);

        // Renames the place with this server ID.
        void rename(std::int64_t argPlaceId, const std::string& argName);

        // Sets the name (kept when empty), size (kept when 0), types and description (cleared when empty) of the place with this server ID.
        void update(std::int64_t argPlaceId, const std::string& argName, double argRadius, const std::vector<std::string>& argTags,
            const std::string& argDescription);

        // Removes the place with this server ID.
        void remove(std::int64_t argPlaceId);

    private:
        NamedPlaces() = default;

        // The plain values of one server answer, copied on the worker thread.
        struct Answer {
            int          status = 0;
            bool         connected = false;
            bool         withdrawn = false;
            std::string  error;
            std::string  outcome;
            bool         hasPlace = false;
            std::int64_t placeId = 0;
            std::string  placeName;
            std::string  placeKind;
            std::vector<std::string> placeTags;
            std::string  placeDescription;
            std::string  placeParent;
            std::string  placeHold;
            bool         bglPlace = false;
            std::size_t  count = 0;
            std::size_t  limit = 0;
        };

        // Returns the types the server may take: at most MAX_TAGS, each non-empty and short; others are dropped.
        static nlohmann::json tagsOf(const std::vector<std::string>& argTags);

        // Game thread: adds the player's position to argBody and queues it. Says in the window why
        // nothing was sent when the player is indoors, no game is loaded or a request is on its way.
        // First drops the state and the waiting request of an earlier load. A non-zero
        // argShownPlaceId is the place a rename or removal was pressed for; nothing is sent unless
        // it is still the place shown.
        void send(nlohmann::json argBody, std::int64_t argShownPlaceId = 0);

        // Worker thread: copies what the window needs out of the server's answer.
        static Answer readAnswer(int argStatus, bool argConnected, bool argWithdrawn, const nlohmann::json& argBody, const std::string& argError);

        // Game thread: applies an answer to the state and tells the window, unless a load happened
        // since argOriginEpoch; then it frees the buttons and clears the state.
        void onAnswered(std::uint64_t argRequestId, std::uint64_t argOriginEpoch, const Answer& argAnswer);

        // The line shown for an answer: what happened, or why the server refused.
        static std::string messageFor(const Answer& argAnswer);

        // Game thread: passes the state to the handler.
        void report();

        StateHandler  onState;
        State         state;
        // Changes with every request, so the answer of an older one is ignored.
        std::uint64_t requestId = 0;
        // The ready LoadEpoch the state belongs to: the one read at the last request, 0 before the
        // first request or when it was asked during a load.
        std::uint64_t stateEpoch = 0;
    };
}
