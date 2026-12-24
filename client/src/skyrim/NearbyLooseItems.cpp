// Samples nearby pickupable objects and checks their visibility to the answering NPC.
#include "skyrim/NearbyLooseItems.h"
#include "skyrim/Crosshair.h"
#include "skyrim/PlayerGrab.h"

#include "skyrim/ActorCondition.h"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <limits>
#include <string_view>
#include <tuple>

namespace chim {
    namespace {
        // Loose, in-range references kept for sight checks. Other references never count against it.
        constexpr std::size_t MAX_CANDIDATES = 256;
        constexpr std::size_t MAX_SIGHT_CHECKS = 24;
        constexpr std::size_t MAX_ITEMS = 12;
        constexpr float MAX_DISTANCE = 600.0f;
        constexpr float MAX_EYE_OFFSET = 256.0f;
        constexpr float MAX_CENTER_OFFSET = 96.0f;
        constexpr float MAX_SIGHT_LENGTH = 800.0f;
        constexpr float SIGHT_EXTENSION = 4.0f;
        // Aim this fraction of the bound radius above the centre, at most AIM_LIFT_MAX units, so a flat
        // object lying on a surface is not hidden by the surface it rests on.
        constexpr float AIM_LIFT_FRACTION = 0.25f;
        constexpr float AIM_LIFT_MAX = 6.0f;
        // A ray that stops this close to the aimed point reached the object, whatever collidable it hit.
        constexpr float HIT_TOLERANCE_MIN = 16.0f;
        constexpr float HIT_TOLERANCE_MAX = 32.0f;
        // The maintained CHIM camera pick preserves the observer's Havok system group (upper 16 bits).
        constexpr std::uint32_t HAVOK_SYSTEM_GROUP_MASK = 0xFFFF0000u;
        // Main-thread budget: the walk of the whole cell, then the sight checks within the total.
        constexpr auto WALK_BUDGET = std::chrono::milliseconds(4);
        constexpr auto TOTAL_BUDGET = std::chrono::milliseconds(6);
        constexpr std::size_t MAX_NAME_BYTES = 384;

        struct Candidate {
            RE::NiPointer<RE::TESObjectREFR> ref;
            std::uint32_t refId;
            float distanceSquared;
        };

        // Restricts the sample to ordinary pickupable types with playable base forms.
        bool isLooseType(const RE::TESForm& base) {
            using RE::FormType;
            switch (base.GetFormType()) {
                case FormType::Weapon:
                case FormType::Armor:
                case FormType::Ammo:
                case FormType::Misc:
                case FormType::Book:
                case FormType::AlchemyItem:
                case FormType::Ingredient:
                case FormType::KeyMaster:
                case FormType::SoulGem:
                case FormType::Scroll:
                    return base.GetPlayable();
                default:
                    return false;
            }
        }

        // A ray succeeds when it hits the item first, or stops within a small radius of the aimed point
        // (a flat book can let the ray reach the table under it). A miss or a distant blocker fails.
        bool hitsItemFirst(RE::bhkWorld& world, float scale, std::uint32_t filter, const RE::NiPoint3& eye,
            RE::TESObjectREFR& item) {
            const auto* model = item.Get3D();
            const auto radius = model ? model->worldBound.radius : 0.0f;
            if (!model || !std::isfinite(radius) || radius <= 0.0f) {
                return false;
            }
            auto aim = model->worldBound.center;
            const auto offset = aim.GetSquaredDistance(item.GetPosition());
            aim.z += std::min(radius * AIM_LIFT_FRACTION, AIM_LIFT_MAX);
            const auto delta = aim - eye;
            const auto length = delta.Length();
            if (!std::isfinite(offset) || offset > MAX_CENTER_OFFSET * MAX_CENTER_OFFSET
                || !std::isfinite(length) || length <= 0.0f || length + SIGHT_EXTENSION > MAX_SIGHT_LENGTH) {
                return false;
            }

            const auto span = delta * (1.0f + SIGHT_EXTENSION / length);
            RE::bhkPickData pick{};
            pick.rayInput.from = RE::hkVector4(eye * scale);
            pick.rayInput.to = RE::hkVector4((eye + span) * scale);
            pick.rayInput.filterInfo.filter = filter;
            if (!world.PickObject(pick) || !pick.rayOutput.HasHit() || !std::isfinite(pick.rayOutput.hitFraction)
                || pick.rayOutput.hitFraction < 0.0f || pick.rayOutput.hitFraction > 1.0f) {
                return false;
            }
            if (pick.rayOutput.rootCollidable
                && RE::TESHavokUtilities::FindCollidableRef(*pick.rayOutput.rootCollidable) == &item) {
                return true;
            }
            const auto hitPoint = eye + span * pick.rayOutput.hitFraction;
            const auto tolerance = std::clamp(radius, HIT_TOLERANCE_MIN, HIT_TOLERANCE_MAX);
            const auto miss = hitPoint.GetSquaredDistance(aim);
            return std::isfinite(miss) && miss <= tolerance * tolerance;
        }

        // The reference can be offered at all: in the cell, present, loaded, takeable and of a loose type.
        const RE::TESBoundObject* looseBase(RE::TESObjectREFR& argRef, const RE::TESObjectCELL* argCell) {
            if (argRef.GetParentCell() != argCell || argRef.IsDisabled() || argRef.IsDeleted() || !argRef.Is3DLoaded()
                || argRef.IsActivationBlocked()) {
                return nullptr;
            }
            const auto* base = argRef.GetBaseObject();
            return base && base->GetFormID() && isLooseType(*base) ? base : nullptr;
        }

        // Appends the row when the reference has a usable display name.
        void addItem(NearbyLooseItemsReading& argReading, RE::TESObjectREFR& argRef, const RE::TESBoundObject& argBase,
            float argDistance, const RE::TESObjectREFR* argLookedAt) {
            const char* display = argRef.GetDisplayFullName();
            const std::string_view name = display ? display : "";
            if (name.empty() || name.size() > MAX_NAME_BYTES) {
                return;
            }
            // IsCrimeToActivate is the engine's own Steal decision for the player: the reference owner, else
            // the cell owner, with faction ownership allowed only while the player is in that faction at the
            // required rank. It only reads ownership data, so it is safe on the main thread here.
            argReading.items.push_back({argRef.GetFormID(), argBase.GetFormID(), std::string(name),
                std::string(RE::FormTypeToString(argBase.GetFormType())), argDistance,
                argRef.IsCrimeToActivate(), argLookedAt == &argRef});
        }
    }

    void NearbyLooseItems::noteDropped(std::uint32_t argHandle) {
        lastDropped.store(argHandle, std::memory_order_relaxed);
    }

    std::optional<NearbyLooseItemsReading> NearbyLooseItems::read(RE::Actor* listener, std::uint32_t expectedRef) {
        // On VR the held objects are the ones in the player's hands (PlayerGrab); without HIGGS none are known.
        if (!ActorCondition::onMainThread() || !listener
            || expectedRef == 0 || listener->GetFormID() != expectedRef
            || listener->IsPlayerRef() || listener->IsDead() || listener->IsDisabled() || listener->IsDeleted()
            || !listener->Is3DLoaded() || !listener->GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto* cell = listener->GetParentCell();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!cell || !cell->IsAttached() || !cell->GetFormID() || !player || player->GetParentCell() != cell) {
            return std::nullopt;
        }
        const auto origin = listener->GetPosition();
        const auto started = std::chrono::steady_clock::now();
        const auto walkDeadline = started + WALK_BUDGET;
        const auto deadline = started + TOTAL_BUDGET;
        auto* world = cell->GetbhkWorld();
        const auto* controller = listener->GetCharController();
        if (!world || !controller) {
            return std::nullopt;
        }
        RE::CFilter actorFilter{};
        controller->GetCollisionFilterInfo(actorFilter);
        const auto systemGroup = actorFilter.filter & HAVOK_SYSTEM_GROUP_MASK;
        const auto scale = RE::bhkWorld::GetWorldScale();
        if (!systemGroup || !std::isfinite(scale) || scale <= 0.0f) {
            return std::nullopt;
        }
        const auto filter = static_cast<std::uint32_t>(RE::COL_LAYER::kItemPick) | systemGroup;
        const auto unknown = std::numeric_limits<float>::quiet_NaN();
        RE::NiPoint3 eye{unknown, unknown, unknown}, direction{unknown, unknown, unknown};
        listener->GetEyeVector(eye, direction, false);
        const auto eyeOffset = eye.GetSquaredDistance(origin);
        if (!std::isfinite(eyeOffset) || eyeOffset <= 0.0f || eyeOffset > MAX_EYE_OFFSET * MAX_EYE_OFFSET) {
            return std::nullopt;
        }
        // Objects the player holds are not loose. VR can hold one in each hand.
        const auto grabbed = PlayerGrab::heldRefs();
        // Read the crosshair once, on this thread, so every row is marked against the same frame.
        const auto* pick = RE::CrosshairPickData::GetSingleton();
        const auto lookedAt = Crosshair::target(pick);
        NearbyLooseItemsReading reading{cell->GetFormID()};
        std::vector<Candidate> candidates;
        candidates.reserve(64);

        // The SDK locks the cell during the visit. Only loose, in-range references are retained, so a large
        // cell full of static clutter cannot crowd out the items. Sight queries and display-name work wait
        // until the visitor releases the lock.
        using Visit = RE::BSContainer::ForEachResult;
        cell->ForEachReference([&](RE::TESObjectREFR* ref) {
            ++reading.visited;
            if (ref != grabbed[0].get() && ref != grabbed[1].get() && ref->GetFormID() != 0 && ref->GetParentCell() == cell
                && !ref->IsDisabled() && !ref->IsDeleted()) {
                const auto* base = ref->GetBaseObject();
                if (base && isLooseType(*base)) {
                    const auto distanceSquared = origin.GetSquaredDistance(ref->GetPosition());
                    if (std::isfinite(distanceSquared) && distanceSquared <= MAX_DISTANCE * MAX_DISTANCE) {
                        if (candidates.size() < MAX_CANDIDATES) {
                            candidates.push_back({RE::NiPointer<RE::TESObjectREFR>(ref), ref->GetFormID(), distanceSquared});
                        } else {
                            reading.partial = true;
                        }
                    }
                }
            }
            if ((reading.visited & 0x3F) == 0 && std::chrono::steady_clock::now() >= walkDeadline) {
                reading.partial = true;
                return Visit::kStop;
            }
            return Visit::kContinue;
        });
        reading.candidates = candidates.size();
        reading.items.reserve(MAX_ITEMS);

        // The object the player just dropped is offered without a sight check while it lies in range: the
        // player put it there in front of everyone, and a thin object often fails the ray.
        std::uint32_t droppedId = 0;
        if (const auto handle = lastDropped.load(std::memory_order_relaxed); handle != 0) {
            const auto dropped = RE::TESObjectREFR::LookupByHandle(handle);
            if (auto* ref = dropped.get(); ref && ref != grabbed[0].get() && ref != grabbed[1].get() && ref->GetFormID() != 0) {
                const auto* base = looseBase(*ref, cell);
                const auto distanceSquared = origin.GetSquaredDistance(ref->GetPosition());
                if (base && std::isfinite(distanceSquared) && distanceSquared <= MAX_DISTANCE * MAX_DISTANCE) {
                    const auto before = reading.items.size();
                    addItem(reading, *ref, *base, std::sqrt(distanceSquared), lookedAt.get());
                    if (reading.items.size() > before) {
                        droppedId = ref->GetFormID();
                        reading.droppedIncluded = true;
                    }
                }
            }
        }

        std::sort(candidates.begin(), candidates.end(), [](const Candidate& left, const Candidate& right) {
            return std::tie(left.distanceSquared, left.refId) < std::tie(right.distanceSquared, right.refId);
        });
        for (const auto& candidate : candidates) {
            if (candidate.refId == droppedId) {
                continue;
            }
            if (reading.items.size() == MAX_ITEMS || reading.sightChecks == MAX_SIGHT_CHECKS
                || std::chrono::steady_clock::now() >= deadline) {
                reading.partial = true;
                break;
            }
            auto* ref = candidate.ref.get();
            const auto* base = looseBase(*ref, cell);
            if (!base) {
                continue;
            }
            // Skyrim's non-player Actor::HasLineOfSight path rejects non-actor targets.
            ++reading.sightChecks;
            if (hitsItemFirst(*world, scale, filter, eye, *ref)) {
                addItem(reading, *ref, *base, std::sqrt(candidate.distanceSquared), lookedAt.get());
            }
        }
        reading.elapsedMicros = std::chrono::duration_cast<std::chrono::microseconds>(
            std::chrono::steady_clock::now() - started).count();

        if (!cell->IsAttached() || listener->GetParentCell() != cell || player->GetParentCell() != cell) {
            return std::nullopt;
        }
        return reading;
    }
}
