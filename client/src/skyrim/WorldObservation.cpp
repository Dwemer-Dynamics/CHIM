// Player surroundings reading. See WorldObservation.h.

#include "skyrim/WorldObservation.h"

#include "core/Text.h"

namespace chim {
    // The header copies the weather flags so it can be checked without the game; they must stay equal.
    static_assert(WorldObservation::FLAG_PLEASANT == static_cast<std::uint8_t>(RE::TESWeather::WeatherDataFlag::kPleasant));
    static_assert(WorldObservation::FLAG_CLOUDY == static_cast<std::uint8_t>(RE::TESWeather::WeatherDataFlag::kCloudy));
    static_assert(WorldObservation::FLAG_RAINY == static_cast<std::uint8_t>(RE::TESWeather::WeatherDataFlag::kRainy));
    static_assert(WorldObservation::FLAG_SNOW == static_cast<std::uint8_t>(RE::TESWeather::WeatherDataFlag::kSnow));

    WorldSnapshot WorldObservation::read(const RE::BGSLocation* argLocation, const RE::TESObjectCELL* argCell) {
        // The name comes from the location, else from the cell. The hold is found only through the
        // LocTypeHold keyword on the location or one of its parents; a top-level parent or the
        // worldspace is never taken for a hold.
        WorldSnapshot snapshot;
        if (argLocation) {
            snapshot.locationId = argLocation->GetFormID();
            snapshot.name = Text::from(argLocation->GetFullName());
        }
        if (argCell) {
            snapshot.cellId = argCell->GetFormID();
            snapshot.interior = argCell->IsInteriorCell();
            if (snapshot.name.empty()) {
                snapshot.name = Text::from(argCell->GetFullName());
            }
        }
        const auto* hold = findFirst<RE::BGSLocation>(
            argLocation, [](const RE::BGSLocation* argNode) { return argNode->parentLoc; },
            [](const RE::BGSLocation* argNode) { return argNode->HasKeywordString(HOLD_KEYWORD); });
        if (hold) {
            snapshot.hold = Text::from(hold->GetFullName());
        }

        // The sky is copied into a reading first, so the weather rule itself stays pure. Without the
        // Sky singleton every sky value stays unset and the weather is unknown.
        WeatherReading reading;
        reading.hasCell = argCell != nullptr;
        reading.exterior = argCell && !argCell->IsInteriorCell();
        if (const auto* sky = RE::Sky::GetSingleton()) {
            reading.fullSky = sky->mode.get() == RE::Sky::Mode::kFull;
            reading.hasCurrent = sky->currentWeather != nullptr;
            reading.raining = sky->IsRaining();
            reading.snowing = sky->IsSnowing();
            reading.changing = sky->lastWeather && sky->lastWeather != sky->currentWeather;
            reading.currentPct = sky->currentWeatherPct;
            reading.flags = sky->currentWeather ? sky->currentWeather->data.flags.underlying() : 0;
        }
        snapshot.weather = classifyWeather(reading);
        return snapshot;
    }
}
