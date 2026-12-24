// NPC-relative surroundings scan. See NpcSurroundings.h.

#include "skyrim/NpcSurroundings.h"

#include "core/Text.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <exception>

namespace chim {
    namespace {
        // True when argTarget is in the same interior cell as argSource, or, outdoors, in the same
        // worldspace. A detached cell is not the same place.
        bool samePlace(RE::Actor* argSource, RE::Actor* argTarget) {
            auto* sourceCell = argSource->GetParentCell();
            auto* targetCell = argTarget->GetParentCell();
            if (!sourceCell || !targetCell || !sourceCell->IsAttached() || !targetCell->IsAttached()) {
                return false;
            }
            if (sourceCell->IsInteriorCell() != targetCell->IsInteriorCell()) {
                return false;
            }
            if (sourceCell->IsInteriorCell()) {
                return sourceCell == targetCell;
            }
            auto* sourceWorld = argSource->GetWorldspace();
            return sourceWorld && sourceWorld == argTarget->GetWorldspace();
        }

        // One state cue, in the donor order. Earlier cues hide later ones. Far away is not used:
        // RANGE already excluded anyone the donor would have called far.
        void applyCue(SurroundingsActor& argActor, RE::Actor* argTarget) {
            if (argTarget->IsDead()) {
                argActor.dead = true;
                return;
            }
            auto* state = argTarget->AsActorState();
            if (argTarget->GetCurrentScene()) {
                argActor.busy = true;
                return;
            }
            if (argTarget->IsInCombat()) {
                argActor.inCombat = true;
                return;
            }
            if (state && state->GetLifeState() == RE::ACTOR_LIFE_STATE::kRestrained) {
                argActor.restrained = true;
                return;
            }
            if (state && state->GetLifeState() == RE::ACTOR_LIFE_STATE::kUnconcious) {
                argActor.unconscious = true;
                return;
            }
            if (state && state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSleeping) {
                argActor.sleeping = true;
            }
        }
    }

    SurroundingsScan NpcSurroundings::read(RE::Actor* argNpc) {
        // Game thread. Walks the live high-actor list from argNpc and does not keep the result.
        // Handles past MAX_ACTORS_SCANNED are not visited; the scan says it was cut short.
        SurroundingsScan scan;
        auto* processLists = RE::ProcessLists::GetSingleton();
        if (!argNpc || !processLists || !samePlace(argNpc, argNpc)) {
            return scan;
        }
        scan.ready = true;
        const auto origin = argNpc->GetPosition();
        const auto consider = [&](RE::Actor* argTarget) {
            if (!argTarget || argTarget == argNpc || argTarget->IsDeleted() || argTarget->IsDisabled() || !argTarget->Is3DLoaded() ||
                !argTarget->GetActorRuntimeData().currentProcess || !samePlace(argNpc, argTarget)) {
                return;
            }
            try {
                const auto name = Text::from(argTarget->GetDisplayFullName());
                if (name.empty()) {
                    return;
                }
                const auto distance = origin.GetDistance(argTarget->GetPosition());
                if (!std::isfinite(distance) || distance >= RANGE) {
                    return;
                }
                SurroundingsActor actor;
                actor.distance = distance;
                actor.name = name;
                actor.creature = !argTarget->HasKeywordString("ActorTypeNPC");
                actor.hostile = !argTarget->IsDead() && argTarget->IsHostileToActor(argNpc);
                applyCue(actor, argTarget);
                scan.actors.push_back(std::move(actor));
            } catch (const std::exception& error) {
                spdlog::warn("surroundings_actor_skipped form={:08X} reason={}", argTarget->GetFormID(), error.what());
            } catch (...) {
                spdlog::warn("surroundings_actor_skipped form={:08X} reason=unknown", argTarget->GetFormID());
            }
        };

        std::size_t scanned = 0;
        auto* player = RE::PlayerCharacter::GetSingleton();
        bool sawPlayer = false;
        for (auto& handle : processLists->highActorHandles) {
            if (scanned >= MAX_ACTORS_SCANNED) {
                scan.truncated = true;
                break;
            }
            ++scanned;
            const auto actor = handle.get();
            if (player && actor && actor.get() == player) {
                sawPlayer = true;
            }
            consider(actor.get());
        }
        // The process list often omits the player. Add them when this pass did not already visit them.
        if (player && player != argNpc && !sawPlayer) {
            consider(player);
        }
        std::sort(scan.actors.begin(), scan.actors.end(), [](const SurroundingsActor& argLeft, const SurroundingsActor& argRight) {
            if (argLeft.distance == argRight.distance) {
                return argLeft.name < argRight.name;
            }
            return argLeft.distance < argRight.distance;
        });
        return scan;
    }
}
