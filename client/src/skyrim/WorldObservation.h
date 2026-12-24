// Reads where the player is and what the sky shows into plain data that can leave the game thread:
// the place name, the location and cell, whether the cell is inside, the hold and the weather. Every
// value the game does not report clearly is left empty, so callers never send a guess. It knows
// nothing about how the result is sent.
//
// Only standard headers are included here and RE types appear only as pointers or FormID, so the two
// pure rules defined in this header (findFirst and classifyWeather) can be compiled and checked
// without the game. The real build gets RE from the precompiled header.

#pragma once

#include <array>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>

namespace chim {
    // The weather words the reader can be sure of. UNKNOWN means the weather is not reported.
    enum class WeatherKind {
        UNKNOWN,
        CLEAR,
        CLOUDY,
        RAIN,
        SNOW
    };

    // Where the player is at the moment it was read. Empty strings, zero IDs and an unset interior
    // mean "not known", never "none".
    struct WorldSnapshot {
        // Location name, else the cell name; empty when neither has one.
        std::string         name;
        // 0 when the player is in no location.
        RE::FormID          locationId = 0;
        // 0 when the player has no parent cell.
        RE::FormID          cellId = 0;
        // Unset without a cell.
        std::optional<bool> interior;
        // Name of the first hold the location belongs to; empty when none is found or it is unnamed.
        std::string         hold;
        WeatherKind         weather = WeatherKind::UNKNOWN;
    };

    // The raw sky values classifyWeather decides from, copied out of the game first.
    struct WeatherReading {
        bool          hasCell = false;
        bool          exterior = false;
        // The sky is fully drawn (Sky mode kFull), as it is outdoors.
        bool          fullSky = false;
        bool          hasCurrent = false;
        // Precipitation the game itself reports as falling (Sky::IsRaining / IsSnowing).
        bool          raining = false;
        bool          snowing = false;
        // A previous weather is set and differs from the current one: the sky is blending.
        bool          changing = false;
        // How far the blend towards the current weather has gone, 0 to 1.
        float         currentPct = 0.0f;
        // DATA flags of the current weather.
        std::uint8_t  flags = 0;
    };

    // Reads the player's surroundings. read() runs on the game thread; the two rules below are pure.
    class WorldObservation {
    public:
        // A location chain deeper than this many parent links is treated as broken.
        static constexpr std::size_t MAX_LOCATION_DEPTH = 16;
        // The only proof that a location is a hold.
        static constexpr auto        HOLD_KEYWORD = "LocTypeHold";
        // TESWeather DATA flags; WorldObservation.cpp checks them against the game's values.
        static constexpr std::uint8_t FLAG_PLEASANT = 1;
        static constexpr std::uint8_t FLAG_CLOUDY = 2;
        static constexpr std::uint8_t FLAG_RAINY = 4;
        static constexpr std::uint8_t FLAG_SNOW = 8;
        // Weather kind bits only; the aurora bits above them are ignored.
        static constexpr std::uint8_t FLAG_MASK = 0x0F;

        // Reads the location, the cell and the sky. Call on the game's main thread: it reads engine
        // objects and the Sky singleton. Null arguments give the matching fields as unknown.
        static WorldSnapshot read(const RE::BGSLocation* argLocation, const RE::TESObjectCELL* argCell);

        // Decides the weather word from a reading, or UNKNOWN when it is not certain. The checks run
        // in order: no outdoor sky, then a malformed blend value, then precipitation, then a dry blend
        // still in progress, then the weather flags. A blend value outside 0..1 (including NaN and
        // infinity) makes the whole reading unknown, so even rain is not reported from bad data. Rain
        // or snow the game reports as falling is reported during a blend, because it is visible; a
        // dry blend is not, because the sky is partly the old weather.
        static WeatherKind classifyWeather(const WeatherReading& argReading) {
            if (!argReading.hasCell || !argReading.exterior || !argReading.fullSky || !argReading.hasCurrent) {
                return WeatherKind::UNKNOWN;
            }
            // Written so that NaN fails too; infinity is outside the range.
            const float pct = argReading.currentPct;
            if (!(pct >= 0.0f && pct <= 1.0f)) {
                return WeatherKind::UNKNOWN;
            }
            if (argReading.raining && argReading.snowing) {
                return WeatherKind::UNKNOWN;
            }
            if (argReading.raining) {
                return WeatherKind::RAIN;
            }
            if (argReading.snowing) {
                return WeatherKind::SNOW;
            }
            if (argReading.changing && pct < 1.0f) {
                return WeatherKind::UNKNOWN;
            }
            const auto kind = static_cast<std::uint8_t>(argReading.flags & FLAG_MASK);
            if (kind == FLAG_CLOUDY) {
                return WeatherKind::CLOUDY;
            }
            if (kind == FLAG_PLEASANT) {
                return WeatherKind::CLEAR;
            }
            return WeatherKind::UNKNOWN;
        }

        // Walks from argStart up its parents (argParentOf) and returns the first node argMatches
        // accepts, including argStart itself. Returns nullptr when nothing matches, when a node is
        // reached a second time (any loop, not only one back to the start), or when more than
        // MAX_LOCATION_DEPTH parent links would be needed. The game's own IsChild/IsParent are not
        // used because they have no limit.
        template <class Node, class ParentOf, class Matches>
        static const Node* findFirst(const Node* argStart, ParentOf argParentOf, Matches argMatches) {
            std::array<const Node*, MAX_LOCATION_DEPTH + 1> visited{};
            std::size_t                                     count = 0;
            for (const Node* node = argStart; node; node = argParentOf(node)) {
                if (count == visited.size()) {
                    return nullptr;
                }
                for (std::size_t index = 0; index < count; ++index) {
                    if (visited[index] == node) {
                        return nullptr;
                    }
                }
                if (argMatches(node)) {
                    return node;
                }
                visited[count++] = node;
            }
            return nullptr;
        }
    };
}
