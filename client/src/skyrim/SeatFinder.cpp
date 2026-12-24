// Seat search for the Sit companion order. See SeatFinder.h. Furniture is recognised by the sitting
// markers in its loaded model (BSFurnitureMarkerNode, animation type Sit), not by a list of known
// records, and a marker counts as free only while no other actor sits on it or has reserved it.

#include "skyrim/SeatFinder.h"

#include "core/Text.h"
#include "skyrim/LoadedCells.h"

#include <algorithm>
#include <array>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <unordered_map>

namespace chim {
    namespace {
        // References looked at by one search; a busy exterior stays bounded.
        constexpr std::size_t MAX_VISITED = 4096;
        // Furniture kept for the detailed checks after the visit.
        constexpr std::size_t MAX_FURNITURE = 256;
        constexpr auto MAX_SEARCH_TIME = std::chrono::milliseconds(4);
        // Skyrim.esm keywords of furniture that has a sitting marker but is not a seat: the mining
        // pickaxe marker and the three wounded floor markers.
        constexpr std::array<RE::FormID, 4> BUILT_IN_EXCLUDED_KEYWORDS = {0x0613A8, 0x0D873F, 0x0D8740, 0x0D8741};
        // furnFlags holds one "marker enabled" bit for each of the first 24 markers.
        constexpr std::uint32_t FLAGGED_MARKERS = 24;

        // The sitting marker indices of argSeat's loaded model, enabled in its furniture record.
        std::vector<std::uint32_t> sitMarkers(const RE::TESObjectREFR& argSeat) {
            std::vector<std::uint32_t> found;
            const auto* furniture = argSeat.GetBaseObject() ? argSeat.GetBaseObject()->As<RE::TESFurniture>() : nullptr;
            const auto* root = argSeat.Get3D();
            const auto* node = root ? netimmerse_cast<RE::BSFurnitureMarkerNode*>(root->GetExtraData("FRN")) : nullptr;
            if (!furniture || !node) {
                return found;
            }
            const auto flags = static_cast<std::uint32_t>(furniture->furnFlags.underlying());
            for (std::uint32_t index = 0; index < node->markers.size(); ++index) {
                const bool enabled = index >= FLAGGED_MARKERS || (flags & (1u << index)) != 0;
                if (enabled && node->markers[index].animationType.all(RE::BSFurnitureMarker::AnimationType::kSit)) {
                    found.push_back(index);
                }
            }
            return found;
        }

        // The marker each actor other than argNpc occupies, by furniture FormID. An actor sitting on a
        // marker whose index is unknown is recorded as UINT32_MAX and takes one marker away. The game keeps
        // the furniture an actor used after it stands up, so an actor in the normal posture occupies nothing:
        // such a stale record kept a chair taken for good (T4 rig: every later sit refused).
        std::unordered_map<RE::FormID, std::vector<std::uint32_t>> occupants(RE::Actor& argNpc) {
            std::unordered_map<RE::FormID, std::vector<std::uint32_t>> found;
            const auto record = [&](RE::Actor* argActor) {
                if (!argActor || argActor == &argNpc) {
                    return;
                }
                const auto* state = argActor->AsActorState();
                const auto seat = argActor->GetOccupiedFurniture().get();
                if (!seat || !state || state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kNormal) {
                    return;
                }
                const auto* process = argActor->GetActorRuntimeData().currentProcess;
                const auto* middleHigh = process ? process->middleHigh : nullptr;
                found[seat->GetFormID()].push_back(middleHigh ? middleHigh->currentFurnitureMarkerID : UINT32_MAX);
            };
            if (auto* lists = RE::ProcessLists::GetSingleton()) {
                lists->ForEachHighActor([&](RE::Actor* argActor) {
                    record(argActor);
                    return RE::BSContainer::ForEachResult::kContinue;
                });
            }
            record(RE::PlayerCharacter::GetSingleton());
            return found;
        }

        // True when a reservation on a seat still belongs to a live actor other than argNpc. The game can leave the
        // reservation of an actor that is gone, dead or disabled on the furniture.
        bool reservedByOther(const RE::MarkerUsedData& argEntry, RE::Actor& argNpc) {
            if (argEntry.actorinMarker == argNpc.GetHandle()) {
                return false;
            }
            const auto holder = argEntry.actorinMarker.get();
            return holder && !holder->IsDead() && !holder->IsDisabled() && !holder->IsDeleted();
        }

        // The free sitting markers of argSeat, given the occupants of every seat and argSeat's own
        // reservations (an actor walking to a marker reserves it before it sits).
        std::uint32_t countFree(RE::TESObjectREFR& argSeat, RE::Actor& argNpc, const std::unordered_map<RE::FormID, std::vector<std::uint32_t>>& argOccupants) {
            auto markers = sitMarkers(argSeat);
            if (markers.empty()) {
                return 0;
            }
            std::vector<std::uint32_t> busy;
            if (const auto found = argOccupants.find(argSeat.GetFormID()); found != argOccupants.end()) {
                busy = found->second;
            }
            if (const auto* reserved = argSeat.extraList.GetByType<RE::ExtraReservedMarkers>()) {
                for (const auto& entry : reserved->reservedMarkerArray) {
                    if (reservedByOther(entry, argNpc)) {
                        busy.push_back(entry.markerID);
                    }
                }
            }
            std::size_t unknown = 0;
            for (const auto marker : busy) {
                const auto found = std::find(markers.begin(), markers.end(), marker);
                if (found != markers.end()) {
                    markers.erase(found);
                } else if (marker == UINT32_MAX) {
                    ++unknown;
                }
            }
            return markers.size() > unknown ? static_cast<std::uint32_t>(markers.size() - unknown) : 0;
        }

        // True when argFurniture carries a built-in or configured keyword of furniture that is not a seat.
        bool excludedByKeyword(const RE::TESFurniture& argFurniture, const std::vector<std::string>& argEditorIds) {
            for (const auto* keyword : argFurniture.GetKeywords()) {
                if (!keyword) {
                    continue;
                }
                if (std::find(BUILT_IN_EXCLUDED_KEYWORDS.begin(), BUILT_IN_EXCLUDED_KEYWORDS.end(), keyword->GetFormID()) != BUILT_IN_EXCLUDED_KEYWORDS.end()) {
                    return true;
                }
                const std::string_view editorId = keyword->GetFormEditorID() ? keyword->GetFormEditorID() : "";
                if (!editorId.empty() && std::find(argEditorIds.begin(), argEditorIds.end(), editorId) != argEditorIds.end()) {
                    return true;
                }
            }
            return false;
        }

        // True when argReference is in any quest alias; such furniture belongs to a quest's scene.
        bool inAnyAlias(RE::TESObjectREFR& argReference) {
            auto* extra = argReference.extraList.GetByType<RE::ExtraAliasInstanceArray>();
            if (!extra) {
                return false;
            }
            const RE::BSReadLockGuard lock(extra->lock);
            return !extra->aliases.empty();
        }
    }

    SeatScan SeatFinder::find(RE::PlayerCharacter& argPlayer, RE::Actor& argNpc, const std::vector<RE::FormID>& argSkip, const Options& argOptions) {
        // First a cheap visit of the loaded references in range, holding only strong references to
        // furniture; the model, keyword and occupancy checks run after the visit releases its locks.
        SeatScan scan;
        auto* tes = RE::TES::GetSingleton();
        if (!tes || !argPlayer.GetParentCell()) {
            return scan;
        }
        const auto deadline = std::chrono::steady_clock::now() + MAX_SEARCH_TIME;
        std::vector<RE::NiPointer<RE::TESObjectREFR>> furniture;
        furniture.reserve(MAX_FURNITURE);
        const auto origin = argPlayer.GetPosition();
        for (auto* cell : LoadedCells::aroundPlayer(*tes, argPlayer, argOptions.radius)) {
            if (scan.partial) {
                break;
            }
            cell->ForEachReferenceInRange(origin, argOptions.radius, [&](RE::TESObjectREFR* argReference) {
                ++scan.visited;
                const auto* base = argReference ? argReference->GetBaseObject() : nullptr;
                if (base && base->Is(RE::FormType::Furniture) && !argReference->IsDisabled() && !argReference->IsDeleted()) {
                    furniture.emplace_back(argReference);
                }
                if (scan.visited >= MAX_VISITED || furniture.size() >= MAX_FURNITURE || std::chrono::steady_clock::now() >= deadline) {
                    scan.partial = true;
                    return RE::BSContainer::ForEachResult::kStop;
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
        }
        scan.furniture = furniture.size();

        const auto taken = occupants(argNpc);
        const auto playerPosition = argPlayer.GetPosition();
        for (const auto& reference : furniture) {
            auto& seat = *reference;
            const auto* base = seat.GetBaseObject() ? seat.GetBaseObject()->As<RE::TESFurniture>() : nullptr;
            if (!base || !seat.Is3DLoaded() || seat.GetWorldspace() != argPlayer.GetWorldspace() ||
                (!argPlayer.GetWorldspace() && seat.GetParentCell() != argPlayer.GetParentCell())) {
                continue;
            }
            if (std::find(argSkip.begin(), argSkip.end(), seat.GetFormID()) != argSkip.end()) {
                ++scan.triedBefore;
                continue;
            }
            if (base->workBenchData.benchType.get() != RE::TESFurniture::WorkBenchData::BenchType::kNone) {
                ++scan.workbench;
                continue;
            }
            if (excludedByKeyword(*base, argOptions.excludedKeywords)) {
                ++scan.excludedKeyword;
                continue;
            }
            if (sitMarkers(seat).empty()) {
                ++scan.noSitMarker;
                continue;
            }
            const auto height = std::fabs(seat.GetPositionZ() - playerPosition.z);
            if (height > argOptions.maxHeightDifference) {
                ++scan.tooHigh;
                continue;
            }
            if (inAnyAlias(seat)) {
                ++scan.inAlias;
                continue;
            }
            if (argOptions.respectOwnership && !seat.IsAnOwner(&argNpc, true, false)) {
                ++scan.owned;
                continue;
            }
            const auto free = countFree(seat, argNpc, taken);
            if (free == 0) {
                ++scan.occupied;
                continue;
            }
            const char* display = seat.GetDisplayFullName();
            scan.seats.push_back({seat.GetHandle(), seat.GetFormID(), Text::from(display ? display : ""), playerPosition.GetDistance(seat.GetPosition()),
                height, free});
        }

        // Nearest to the player first; a step up or down counts as extra distance, ties go by FormID.
        std::sort(scan.seats.begin(), scan.seats.end(), [](const SeatCandidate& argLeft, const SeatCandidate& argRight) {
            const auto left = argLeft.playerDistance + argLeft.heightDifference;
            const auto right = argRight.playerDistance + argRight.heightDifference;
            return left != right ? left < right : argLeft.formId < argRight.formId;
        });
        if (scan.seats.size() > argOptions.maxSeats) {
            scan.seats.resize(argOptions.maxSeats);
        }
        return scan;
    }

    std::uint32_t SeatFinder::freeMarkers(RE::TESObjectREFR& argSeat, RE::Actor& argNpc) {
        // The same count find() uses, for one seat.
        return countFree(argSeat, argNpc, occupants(argNpc));
    }

    std::uint32_t SeatFinder::sitMarkerCount(const RE::TESObjectREFR& argSeat) {
        return static_cast<std::uint32_t>(sitMarkers(argSeat).size());
    }

    void SeatFinder::logUse(RE::TESObjectREFR& argSeat, RE::Actor& argNpc) {
        // Who holds argSeat's markers, so a seat refused as taken can be checked against the game.
        std::string held;
        if (auto* lists = RE::ProcessLists::GetSingleton()) {
            lists->ForEachHighActor([&](RE::Actor* argActor) {
                const auto seat = argActor && argActor != &argNpc ? argActor->GetOccupiedFurniture().get() : nullptr;
                if (seat && seat.get() == &argSeat) {
                    const auto* state = argActor->AsActorState();
                    held += fmt::format(" occupant={:08X}:{}", argActor->GetFormID(), state ? static_cast<int>(state->GetSitSleepState()) : -1);
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
        }
        if (const auto* reserved = argSeat.extraList.GetByType<RE::ExtraReservedMarkers>()) {
            for (const auto& entry : reserved->reservedMarkerArray) {
                const auto holder = entry.actorinMarker.get();
                held += fmt::format(" reserved={:08X}:{}:{}", holder ? holder->GetFormID() : 0, entry.markerID, reservedByOther(entry, argNpc));
            }
        }
        spdlog::info("seat_use seat={:08X} npc={:08X} sit_markers={} free={}{}", argSeat.GetFormID(), argNpc.GetFormID(), sitMarkerCount(argSeat),
            freeMarkers(argSeat, argNpc), held);
    }

    bool SeatFinder::isSeatedOn(RE::Actor& argNpc, const RE::TESObjectREFR& argSeat) {
        // The AI process records the furniture an actor sits on. The record can be there while the actor
        // stands, so the normal posture never counts as seated.
        const auto* state = argNpc.AsActorState();
        if (!state || state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kNormal) {
            return false;
        }
        const auto occupied = argNpc.GetOccupiedFurniture().get();
        return occupied && occupied.get() == &argSeat;
    }

    std::optional<SeatCandidate> SeatFinder::currentSeat(RE::PlayerCharacter& argPlayer, RE::Actor& argNpc, const Options& argOptions) {
        // Only an NPC that has finished sitting down counts; one still walking to or leaving a seat does not.
        const auto* state = argNpc.AsActorState();
        if (!state || state->GetSitSleepState() != RE::SIT_SLEEP_STATE::kIsSitting) {
            return std::nullopt;
        }
        const auto seat = argNpc.GetOccupiedFurniture().get();
        const auto* base = seat && seat->GetBaseObject() ? seat->GetBaseObject()->As<RE::TESFurniture>() : nullptr;
        if (!base || seat->IsDisabled() || seat->IsDeleted() || !seat->Is3DLoaded()) {
            return std::nullopt;
        }
        // The same kinds of furniture find() turns away: workbenches, excluded markers, seats without a
        // sitting marker and furniture that belongs to a quest's scene.
        if (base->workBenchData.benchType.get() != RE::TESFurniture::WorkBenchData::BenchType::kNone ||
            excludedByKeyword(*base, argOptions.excludedKeywords) || sitMarkers(*seat).empty() || inAnyAlias(*seat)) {
            return std::nullopt;
        }
        const char* display = seat->GetDisplayFullName();
        const auto playerPosition = argPlayer.GetPosition();
        return SeatCandidate{seat->GetHandle(), seat->GetFormID(), Text::from(display ? display : ""), playerPosition.GetDistance(seat->GetPosition()),
            std::fabs(seat->GetPositionZ() - playerPosition.z), freeMarkers(*seat, argNpc)};
    }

    bool SeatFinder::hasCloserSeat(const SeatScan& argScan, const RE::PlayerCharacter& argPlayer, const RE::TESObjectREFR& argSeat) {
        // The scan is sorted, so its first seat is the best one; the NPC's own seat is never an improvement.
        if (argScan.seats.empty() || argScan.seats.front().formId == argSeat.GetFormID()) {
            return false;
        }
        const auto& best = argScan.seats.front();
        const auto position = argPlayer.GetPosition();
        const auto current = position.GetDistance(argSeat.GetPosition()) + std::fabs(argSeat.GetPositionZ() - position.z);
        return best.playerDistance + best.heightDifference + MIN_CLOSER <= current;
    }

    void SeatFinder::log(const SeatScan& argScan, RE::FormID argNpc) {
        // One summary line, then one line per seat in the order they will be tried.
        spdlog::info(
            "seat_scan npc={:08X} visited={} furniture={} seats={} no_sit_marker={} workbench={} excluded_keyword={} too_high={} in_alias={} "
            "owned={} occupied={} tried_before={} partial={}",
            argNpc, argScan.visited, argScan.furniture, argScan.seats.size(), argScan.noSitMarker, argScan.workbench, argScan.excludedKeyword,
            argScan.tooHigh, argScan.inAlias, argScan.owned, argScan.occupied, argScan.triedBefore, argScan.partial);
        for (const auto& seat : argScan.seats) {
            spdlog::info("seat_candidate seat={:08X} name=\"{}\" player_distance={:.0f} height={:.0f} free_markers={}", seat.formId, seat.name,
                seat.playerDistance, seat.heightDifference, seat.freeMarkers);
        }
    }
}
