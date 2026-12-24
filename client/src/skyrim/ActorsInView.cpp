// Finds the actors inside the camera's view with a clear line of sight from the player.
#include "skyrim/ActorsInView.h"

#include <algorithm>
#include <iterator>

namespace chim {
    namespace {
        // Heights above the feet of a standing humanoid that are tested, head first: head, chest and waist.
        // One of them on screen is enough, so an actor counts when only its face fills the picture (the
        // player standing close and looking at it) and also when its head is cut off at the top.
        constexpr float TEST_HEIGHTS[] = {120.0f, 80.0f, 40.0f};
        // Points this close to the screen edge are treated as outside: the actor is mostly cut off.
        constexpr float SCREEN_MARGIN = 0.05f;

        // True when argPoint projects inside the camera's picture, in front of the camera.
        bool isOnScreen(const RE::NiCamera& argCamera, const RE::NiPoint3& argPoint) {
            float x = 0.0f;
            float y = 0.0f;
            float depth = 0.0f;
            if (!RE::NiCamera::WorldPtToScreenPt3(argCamera.GetRuntimeData().worldToCam, argCamera.GetRuntimeData2().port, argPoint, x, y, depth, 1e-5f)) {
                return false;
            }
            return depth > 0.0f && x >= SCREEN_MARGIN && x <= 1.0f - SCREEN_MARGIN && y >= SCREEN_MARGIN && y <= 1.0f - SCREEN_MARGIN;
        }
    }

    std::vector<ActorInView> ActorsInView::read(float argMaxDistance, std::size_t argLimit) {
        std::vector<ActorInView> inView;
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        const auto camera = RE::Main::WorldRootCamera();
        if (!player || !processLists || !camera || argLimit == 0 || processLists->highActorHandles.size() > MAX_ACTORS_SCANNED) {
            return inView;
        }

        // Cheap checks first: state, distance and the camera's picture. Sight is asked only for the nearest.
        std::vector<std::pair<float, RE::NiPointer<RE::Actor>>> candidates;
        const auto origin = player->GetPosition();
        for (auto& handle : processLists->highActorHandles) {
            auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || actor->IsDead() || actor->IsDisabled() || !actor->Is3DLoaded()) {
                continue;
            }
            const auto feet = actor->GetPosition();
            const auto distance = origin.GetDistance(feet);
            if (distance > argMaxDistance) {
                continue;
            }
            const bool onScreen = std::any_of(std::begin(TEST_HEIGHTS), std::end(TEST_HEIGHTS), [&](float argHeight) {
                return isOnScreen(*camera, RE::NiPoint3{feet.x, feet.y, feet.z + argHeight});
            });
            if (onScreen) {
                candidates.emplace_back(distance, std::move(actor));
            }
        }
        std::sort(candidates.begin(), candidates.end(), [](const auto& argLeft, const auto& argRight) { return argLeft.first < argRight.first; });

        std::size_t sightChecks = 0;
        for (const auto& [distance, actor] : candidates) {
            if (inView.size() >= argLimit || sightChecks >= MAX_SIGHT_CHECKS) {
                break;
            }
            ++sightChecks;
            bool unused = false;
            if (player->HasLineOfSight(actor.get(), unused)) {
                inView.push_back({actor->GetFormID(), distance});
            }
        }
        return inView;
    }
}
