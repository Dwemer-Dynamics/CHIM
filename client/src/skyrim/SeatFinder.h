// Finds furniture an NPC can sit on near the player, for the Sit companion order. A seat is any
// loaded furniture whose model has at least one free sitting marker, so seats added by other mods
// (Campfire's camp seats, for example) count as well as Skyrim's own chairs and benches. Reads only;
// it changes nothing in the game. Call it on the game thread.

#pragma once

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // One usable seat, nearest to the player first.
    struct SeatCandidate {
        RE::ObjectRefHandle handle;
        RE::FormID formId = 0;
        std::string name;
        float playerDistance = 0.0f;
        float heightDifference = 0.0f;
        std::uint32_t freeMarkers = 0;
    };

    // The result of one search, with how many references each check turned away, for the log.
    struct SeatScan {
        std::vector<SeatCandidate> seats;
        std::size_t visited = 0;
        std::size_t furniture = 0;
        std::size_t noSitMarker = 0;
        std::size_t workbench = 0;
        std::size_t excludedKeyword = 0;
        std::size_t owned = 0;
        std::size_t inAlias = 0;
        std::size_t tooHigh = 0;
        std::size_t occupied = 0;
        std::size_t triedBefore = 0;
        bool partial = false;
    };

    // Searches and checks seats. Stateless; every method reads the game as it is now.
    class SeatFinder {
    public:
        // A seated NPC changes seat only to get at least this much nearer to the player, so it does not
        // stand up to take the next chair at the same table.
        static constexpr float MIN_CLOSER = 64.0f;

        // How far and how wide the search looks.
        struct Options {
            float radius = 1500.0f;
            float maxHeightDifference = 256.0f;
            bool respectOwnership = false;
            std::size_t maxSeats = 5;
            // Editor IDs of keywords that make furniture unusable as a seat, on top of the built-in ones.
            std::vector<std::string> excludedKeywords;
        };

        // Game thread: the free seats around argPlayer that argNpc may use, nearest to the player
        // first, at most argOptions.maxSeats. Seats in argSkip (FormIDs) are left out.
        static SeatScan find(RE::PlayerCharacter& argPlayer, RE::Actor& argNpc, const std::vector<RE::FormID>& argSkip, const Options& argOptions);

        // Game thread: the sitting markers of argSeat that nobody other than argNpc uses or has
        // reserved. 0 when its model is not loaded or has no sitting marker.
        static std::uint32_t freeMarkers(RE::TESObjectREFR& argSeat, RE::Actor& argNpc);

        // Game thread: the enabled sitting markers of argSeat's loaded model, used or not. 0 when its model is not
        // loaded or has no sitting marker.
        static std::uint32_t sitMarkerCount(const RE::TESObjectREFR& argSeat);

        // Game thread: writes one seat_use line to chim.log with argSeat's markers, the actors recorded on it and
        // its reservations, for a sit refused because the seat was taken.
        static void logUse(RE::TESObjectREFR& argSeat, RE::Actor& argNpc);

        // Game thread: true while argNpc occupies argSeat and is not in the normal (standing) posture.
        static bool isSeatedOn(RE::Actor& argNpc, const RE::TESObjectREFR& argSeat);

        // Game thread: the seat argNpc is sitting on right now, when it is one a Sit order may keep: loaded
        // furniture with a sitting marker that is not a workbench, an excluded marker or in a quest alias.
        // Distance, height and ownership are not checked; the NPC is already there. Null otherwise.
        static std::optional<SeatCandidate> currentSeat(RE::PlayerCharacter& argPlayer, RE::Actor& argNpc, const Options& argOptions);

        // Game thread: true when the best seat of argScan is at least MIN_CLOSER nearer to argPlayer than
        // argSeat, the one the NPC sits on now. Measured as find() sorts: distance plus height difference.
        static bool hasCloserSeat(const SeatScan& argScan, const RE::PlayerCharacter& argPlayer, const RE::TESObjectREFR& argSeat);

        // Writes one search to chim.log: every candidate and the count of each refusal.
        static void log(const SeatScan& argScan, RE::FormID argNpc);
    };
}
