// travel_to destinations. See TravelDestinations.h.

#include "features/bgl/TravelDestinations.h"

#include "core/Text.h"
#include "features/bgl/BglPlaces.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/LoadDoors.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <string>
#include <vector>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NAME_BYTES = 96;

        struct Place {
            std::string rid;
            std::string name;
            float distance = 0.0f;
            RE::FormID formId = 0;
        };

        // Whether one can walk between two worldspaces on one map: a walled city shares its parent's coordinates.
        bool sameMap(const RE::TESWorldSpace* argLeft, const RE::TESWorldSpace* argRight) {
            if (argLeft == argRight) {
                return argLeft != nullptr;
            }
            const auto root = BglPlaces::mapRoot(argLeft);
            return root != 0 && root == BglPlaces::mapRoot(argRight);
        }
    }

    bool TravelDestinations::collect(RE::Actor& argListener, nlohmann::json& argPlaces) {
        argPlaces = nlohmann::json::array();
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!ActorCondition::onMainThread() || !data) {
            return false;
        }
        // Indoors the trip starts where the listener comes out.
        const auto outside = LoadDoors::outsideOf(argListener);
        if (!outside) {
            spdlog::info("travel_to_declined npc={:08X} reason=no_way_out", argListener.GetFormID());
            return false;
        }
        const auto origin = outside->position;
        std::vector<Place> places;
        for (const auto* location : data->GetFormArray<RE::BGSLocation>()) {
            if (!location || location->IsDeleted()) {
                continue;
            }
            const auto marker = location->worldLocMarker.get();
            if (!marker || marker->IsDeleted() || !sameMap(marker->GetWorldspace(), outside->world)) {
                continue;
            }
            const auto* map = marker->extraList.GetByType<RE::ExtraMapMarker>();
            if (!map || !map->mapData || !map->mapData->flags.all(RE::MapMarkerData::Flag::kCanTravelTo)) {
                continue;
            }
            const float distance = origin.GetDistance(marker->GetPosition());
            const auto name = Text::limit(Text::from(location->GetFullName()), MAX_NAME_BYTES);
            const auto rid = ReferenceResolver::toRid(location->GetFormID());
            if (!std::isfinite(distance) || distance < HERE_DISTANCE || name.empty() || rid.empty()) {
                continue;
            }
            places.push_back(Place{rid, name, distance, location->GetFormID()});
        }
        std::sort(places.begin(), places.end(), [](const Place& argLeft, const Place& argRight) {
            return argLeft.distance != argRight.distance ? argLeft.distance < argRight.distance : argLeft.formId < argRight.formId;
        });
        for (const auto& place : places) {
            if (argPlaces.size() == MAX_PLACES) {
                break;
            }
            nlohmann::json entry = {{"rid", place.rid}, {"name", place.name}, {"distance", std::round(place.distance)}};
            try {
                (void)entry.dump();
            } catch (const nlohmann::json::type_error&) {
                continue;
            }
            argPlaces.push_back(std::move(entry));
        }
        if (!argPlaces.empty()) {
            spdlog::info("travel_to_offered npc={:08X} places={}", argListener.GetFormID(), argPlaces.size());
        }
        return !argPlaces.empty();
    }
}
