// Supervision of the Sit companion order. See SeatOrder.h.

#include "features/orders/SeatOrder.h"

#include "core/Config.h"
#include "skyrim/SeatFinder.h"

#include <algorithm>
#include <cstring>

namespace chim {
    namespace {
        // Seconds from the [Seat] settings as a steady clock duration.
        std::chrono::steady_clock::duration seconds(float argSeconds) {
            return std::chrono::duration_cast<std::chrono::steady_clock::duration>(std::chrono::duration<float>(argSeconds));
        }

        // The game hours passed since the start of the game, from the in-game calendar, or a negative
        // value when the calendar cannot be read.
        float gameHours() {
            const auto* calendar = RE::Calendar::GetSingleton();
            return calendar ? calendar->GetHoursPassed() : -1.0f;
        }

        // True when argNpc and argPlayer can no longer be together: too far apart, or in different
        // cells while either is indoors.
        bool playerLeft(RE::Actor& argNpc, RE::PlayerCharacter& argPlayer) {
            const auto* npcCell = argNpc.GetParentCell();
            const auto* playerCell = argPlayer.GetParentCell();
            if (!npcCell || !playerCell) {
                return true;
            }
            if (npcCell != playerCell && (npcCell->IsInteriorCell() || playerCell->IsInteriorCell())) {
                return true;
            }
            return argNpc.GetPosition().GetDistance(argPlayer.GetPosition()) > Config::get().seat.leaveDistance;
        }
    }

    bool SeatOrder::canStart(RE::Actor& argNpc) {
        const auto* state = argNpc.AsActorState();
        if (!state || state->IsUnconscious() || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive) {
            return false;
        }
        // Standing, seated and everything between them is fine: an NPC that stood up to talk is on its way
        // back to its seat, and furniture may still be recorded for one that left it. Only a bed is not.
        switch (state->GetSitSleepState()) {
            case RE::SIT_SLEEP_STATE::kWantToSleep:
            case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
            case RE::SIT_SLEEP_STATE::kIsSleeping:
            case RE::SIT_SLEEP_STATE::kWantToWake:
                return false;
            default:
                return true;
        }
    }

    void SeatOrder::begin(bool argResumeFollow) {
        // The order's own time starts now and covers every seat and fallback it goes through.
        resumeFollow = argResumeFollow;
        onlySeat = false;
        current = Kind::FURNITURE;
        point = {};
        pointId = 0;
        seated = false;
        triedGround = false;
        furnitureAttempts = 0;
        tried.clear();
        orderStartHours = gameHours();
    }

    void SeatOrder::restore(bool argResumeFollow, float argStartHours, Kind argKind, RE::ObjectRefHandle argPoint, RE::FormID argFormId, bool argSeated,
        RE::Actor& argNpc) {
        // The calendar is part of the save, so the saved start time still measures the order's duration.
        begin(argResumeFollow);
        orderStartHours = argStartHours;
        target(argKind, argPoint, argFormId, argNpc);
        seated = argSeated;
    }

    void SeatOrder::target(Kind argKind, RE::ObjectRefHandle argPoint, RE::FormID argFormId, RE::Actor& argNpc) {
        // Progress is measured from the NPC's distance to the new point.
        current = argKind;
        point = argPoint;
        pointId = argFormId;
        seated = false;
        arrivedAt.reset();
        attemptStart = lastProgress = Clock::now();
        const auto reference = argPoint.get();
        bestDistance = reference ? argNpc.GetPosition().GetDistance(reference->GetPosition()) : 0.0f;
        if (argKind == Kind::FURNITURE) {
            ++furnitureAttempts;
            tried.push_back(argFormId);
        } else if (argKind == Kind::GROUND) {
            triedGround = true;
        }
    }

    SeatOrder::Step SeatOrder::check(RE::Actor& argNpc, RE::PlayerCharacter& argPlayer, const char*& argReason) {
        // The end of the order comes first: its game time is up. Without a readable calendar the order
        // ends only in the other ways.
        const auto& settings = Config::get().seat;
        const auto now = Clock::now();
        if (expired()) {
            argReason = "duration";
            return Step::FINISH;
        }
        // Waiting in place, or already seated once: nothing more to watch, and the player going away
        // does not end it; the NPC stays until the order's time is up. A seated NPC may stand up for a
        // moment to talk; its package seats it again.
        if (holdsWithoutPlayer()) {
            return Step::KEEP;
        }
        // Still on its way to a seat: a player who went away ends the order, as the seat was chosen near them.
        if (playerLeft(argNpc, argPlayer)) {
            argReason = "player_left";
            return Step::FINISH;
        }
        const auto reference = point.get();
        if (!reference || reference->GetFormID() != pointId || reference->IsDisabled() || reference->IsDeleted()) {
            argReason = "seat_gone";
            return Step::RETRY;
        }
        // A point without its 3D yet (a ground seat placed this frame) gets LOAD_GRACE to load it;
        // one that stays unloaded after that is lost.
        if (!reference->Is3DLoaded()) {
            if (now - attemptStart < LOAD_GRACE) {
                return Step::KEEP;
            }
            argReason = "seat_gone";
            return Step::RETRY;
        }
        if (SeatFinder::isSeatedOn(argNpc, *reference)) {
            seated = true;
            spdlog::info("seat_seated npc={:08X} seat={:08X} kind={} seconds={}", argNpc.GetFormID(), pointId,
                current == Kind::GROUND ? "ground" : "furniture", std::chrono::duration_cast<std::chrono::seconds>(now - attemptStart).count());
            return Step::KEEP;
        }
        if (current == Kind::FURNITURE && SeatFinder::freeMarkers(*reference, argNpc) == 0) {
            argReason = "seat_taken";
            return Step::RETRY;
        }
        const auto distance = argNpc.GetPosition().GetDistance(reference->GetPosition());
        if (distance < bestDistance - PROGRESS_STEP) {
            bestDistance = distance;
            lastProgress = now;
        }
        if (distance <= ARRIVED_DISTANCE) {
            if (!arrivedAt) {
                arrivedAt = now;
            }
            if (now - *arrivedAt >= SIT_DOWN_TIME) {
                argReason = "not_seated";
                return Step::RETRY;
            }
            return Step::KEEP;
        }
        arrivedAt.reset();
        if (now - lastProgress >= seconds(settings.noProgressSeconds)) {
            argReason = "no_progress";
            return Step::RETRY;
        }
        if (now - attemptStart >= seconds(settings.maxWalkSeconds)) {
            argReason = "walk_timeout";
            return Step::RETRY;
        }
        return Step::KEEP;
    }

    bool SeatOrder::expired() const {
        const auto hours = gameHours();
        return orderStartHours >= 0.0f && hours >= 0.0f && hours - orderStartHours >= Config::get().seat.durationGameHours;
    }

    bool SeatOrder::currentlySeated(RE::Actor& argNpc) const {
        const auto* state = argNpc.AsActorState();
        if (current == Kind::WAIT || !state || state->GetSitSleepState() != RE::SIT_SLEEP_STATE::kIsSitting) {
            return false;
        }
        const auto reference = point.get();
        return reference && reference->GetFormID() == pointId &&
            !reference->IsDisabled() && !reference->IsDeleted() && SeatFinder::isSeatedOn(argNpc, *reference);
    }

    void SeatOrder::markFailed(const char* argReason) {
        // A seat someone else took may be free again later; one the NPC could not reach is skipped for a while.
        if (current == Kind::FURNITURE && pointId != 0 && std::strcmp(argReason, "seat_taken") != 0) {
            unreachable[pointId] = Clock::now() + UNREACHABLE_FOR;
        }
    }

    std::vector<RE::FormID> SeatOrder::skipped() {
        // The seats of this order first, then the ones that failed lately.
        auto skip = tried;
        const auto failed = recentlyUnreachable();
        skip.insert(skip.end(), failed.begin(), failed.end());
        return skip;
    }

    std::vector<RE::FormID> SeatOrder::recentlyUnreachable() {
        // Expired entries are dropped here, so the list stays small.
        const auto now = Clock::now();
        std::erase_if(unreachable, [now](const auto& argEntry) { return argEntry.second <= now; });
        std::vector<RE::FormID> failed;
        failed.reserve(unreachable.size());
        for (const auto& [formId, until] : unreachable) {
            failed.push_back(formId);
        }
        return failed;
    }
}
