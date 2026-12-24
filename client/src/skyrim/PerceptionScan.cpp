// The NPC point-of-view scan. See PerceptionScan.h.
#include "skyrim/PerceptionScan.h"

#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"

#include <algorithm>
#include <chrono>
#include <cstdio>
#include <cmath>
#include <limits>
#include <numbers>
#include <string_view>
#include <tuple>

namespace chim {
    namespace {
        constexpr std::size_t MAX_VISITED = 1024;
        constexpr std::size_t MAX_CANDIDATES = 160;
        constexpr std::size_t MAX_SIGHT_CHECKS = 48;
        constexpr std::size_t MAX_NAME_BYTES = 160;
        constexpr float MAX_EYE_OFFSET = 256.0f;
        constexpr float EXTERIOR_CELL_SIZE = 4096.0f;
        constexpr float MAX_VERTICAL_DEGREES = 50.0f;
        constexpr float IN_REACH = 160.0f;
        constexpr float SIGHT_EXTENSION = 4.0f;
        // A ray that reaches this far along the line without meeting anything else counts as a clear view.
        constexpr float CLEAR_FRACTION = 0.97f;
        constexpr std::uint32_t HAVOK_SYSTEM_GROUP_MASK = 0xFFFF0000u;
        constexpr auto WORK_BUDGET = std::chrono::milliseconds(3);

        struct Candidate {
            RE::NiPointer<RE::TESObjectREFR> ref;
            const char* category = nullptr;
            int priority = 0;
            float distance = 0.0f;
            float yaw = 0.0f;    // signed horizontal angle from the NPC's facing, degrees, left positive
            float pitch = 0.0f;  // vertical angle, degrees, up positive
            float dz = 0.0f;
        };

        // The kind of reference, or null for one the scan does not tag. Loose items must be playable.
        const char* categoryOf(RE::TESObjectREFR& argRef, const RE::TESForm& argBase, int& argPriority) {
            using RE::FormType;
            if (argRef.As<RE::Actor>()) {
                argPriority = 0;
                return "actor";
            }
            switch (argBase.GetFormType()) {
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
                    argPriority = 1;
                    return argBase.GetPlayable() ? "item" : nullptr;
                case FormType::Container:
                    argPriority = 2;
                    return "container";
                case FormType::Door:
                    argPriority = 2;
                    return "door";
                case FormType::Furniture:
                    argPriority = 3;
                    return "furniture";
                case FormType::Activator:
                case FormType::TalkingActivator:
                    argPriority = 3;
                    return "activator";
                case FormType::Flora:
                case FormType::Tree:
                    argPriority = 4;
                    return "flora";
                case FormType::Light:
                    argPriority = 4;
                    return "light";
                default:
                    return nullptr;
            }
        }

        // The loaded cells around argOrigin: the interior cell itself, or the attached exterior cells the square of
        // side 2 * argRange touches (looked up at each cell's centre, as SeatFinder does, without TES::worldSpace).
        std::vector<RE::TESObjectCELL*> cellsAround(RE::TESObjectCELL& argParent, const RE::NiPoint3& argOrigin, float argRange) {
            std::vector<RE::TESObjectCELL*> cells{&argParent};
            auto* tes = RE::TES::GetSingleton();
            if (argParent.IsInteriorCell() || !tes) {
                return cells;
            }
            const auto firstX = static_cast<std::int32_t>(std::floor((argOrigin.x - argRange) / EXTERIOR_CELL_SIZE));
            const auto lastX = static_cast<std::int32_t>(std::floor((argOrigin.x + argRange) / EXTERIOR_CELL_SIZE));
            const auto firstY = static_cast<std::int32_t>(std::floor((argOrigin.y - argRange) / EXTERIOR_CELL_SIZE));
            const auto lastY = static_cast<std::int32_t>(std::floor((argOrigin.y + argRange) / EXTERIOR_CELL_SIZE));
            for (auto cellX = firstX; cellX <= lastX; ++cellX) {
                for (auto cellY = firstY; cellY <= lastY; ++cellY) {
                    const RE::NiPoint3 centre{(static_cast<float>(cellX) + 0.5f) * EXTERIOR_CELL_SIZE,
                        (static_cast<float>(cellY) + 0.5f) * EXTERIOR_CELL_SIZE, argOrigin.z};
                    auto* cell = tes->GetCell(centre);
                    if (cell && cell->IsAttached() && !cell->IsInteriorCell() && std::find(cells.begin(), cells.end(), cell) == cells.end()) {
                        cells.push_back(cell);
                    }
                }
            }
            return cells;
        }

        // Where to aim at a reference: the centre of its loaded model, else a point a little above its origin.
        RE::NiPoint3 aimPoint(const RE::TESObjectREFR& argRef, bool argActor) {
            const auto* model = argRef.Get3D();
            if (!argActor && model && std::isfinite(model->worldBound.radius) && model->worldBound.radius > 0.0f) {
                return model->worldBound.center;
            }
            auto point = argRef.GetPosition();
            point.z += argActor ? 90.0f : 20.0f;
            return point;
        }

        // A clear view: the ray from the eye meets the reference itself first, or nothing before it.
        bool clearView(RE::bhkWorld& argWorld, float argScale, std::uint32_t argFilter, const RE::NiPoint3& argEye,
            const RE::NiPoint3& argTarget, const RE::TESObjectREFR& argRef) {
            const auto delta = argTarget - argEye;
            const auto length = delta.Length();
            if (!std::isfinite(length) || length <= 1.0f) {
                return true;
            }
            RE::bhkPickData pick{};
            pick.rayInput.from = RE::hkVector4(argEye * argScale);
            pick.rayInput.to = RE::hkVector4((argEye + delta * (1.0f + SIGHT_EXTENSION / length)) * argScale);
            pick.rayInput.filterInfo.filter = argFilter;
            if (!argWorld.PickObject(pick) || !pick.rayOutput.HasHit()) {
                return true;
            }
            const auto fraction = pick.rayOutput.hitFraction;
            if (!std::isfinite(fraction) || fraction >= CLEAR_FRACTION) {
                return true;
            }
            const auto* hit = pick.rayOutput.rootCollidable ? RE::TESHavokUtilities::FindCollidableRef(*pick.rayOutput.rootCollidable) : nullptr;
            return hit == &argRef;
        }

        std::string bearingOf(float argYaw) {
            const auto magnitude = std::fabs(argYaw);
            if (magnitude <= 20.0f) {
                return "ahead";
            }
            if (magnitude <= 45.0f) {
                return argYaw > 0.0f ? "ahead_left" : "ahead_right";
            }
            return argYaw > 0.0f ? "left" : "right";
        }

        // Owner flags as the NPC would judge them: its own (or its faction's) things, or someone else's.
        void addOwnerFlags(RE::TESObjectREFR& argRef, RE::Actor& argNpc, std::vector<std::string>& argFlags) {
            const auto* owner = argRef.GetOwner();
            if (!owner) {
                return;
            }
            const auto* faction = owner->As<RE::TESFaction>();
            const bool mine = owner == argNpc.GetActorBase() || owner == &argNpc || (faction && argNpc.IsInFaction(faction));
            argFlags.emplace_back(mine ? "owned_by_self" : "owned_by_other");
        }

        std::string nameOf(RE::TESObjectREFR& argRef) {
            const char* display = argRef.GetDisplayFullName();
            const std::string_view name = display ? display : "";
            return name.empty() || name.size() > MAX_NAME_BYTES ? std::string() : std::string(name);
        }

        std::string doorDestination(const RE::TESObjectREFR& argDoor) {
            const auto* teleport = argDoor.extraList.GetByType<RE::ExtraTeleport>();
            const auto linked = teleport && teleport->teleportData ? teleport->teleportData->linkedDoor.get() : RE::NiPointer<RE::TESObjectREFR>();
            const auto* cell = linked ? linked->GetParentCell() : nullptr;
            if (!cell) {
                return {};
            }
            if (cell->IsInteriorCell()) {
                const char* name = cell->GetFullName();
                return name && *name ? std::string(name) : std::string();
            }
            const auto* space = linked->GetWorldspace();
            const char* name = space ? space->GetFullName() : nullptr;
            return name && *name ? std::string(name) : std::string();
        }
    }

    nlohmann::json PerceptionReading::toJson() const {
        auto tagsJson = nlohmann::json::array();
        for (const auto& tag : tags) {
            nlohmann::json row{{"name", tag.name}, {"category", tag.category}, {"distance", tag.distance},
                {"bearing", tag.bearing}, {"height", tag.height}, {"flags", tag.flags}};
            if (tag.category == "actor") {
                row["rid"] = ReferenceResolver::toRid(tag.refId);
            }
            if (!tag.leadsTo.empty()) {
                row["leads_to"] = tag.leadsTo;
            }
            if (!tag.basePlugin.empty() && !tag.baseLocal.empty()) {
                row["base"] = {{"plugin", tag.basePlugin}, {"baseid", tag.baseLocal}};
            }
            tagsJson.push_back(std::move(row));
        }
        nlohmann::json out{{"owner_rid", ReferenceResolver::toRid(ownerId)}, {"tags", std::move(tagsJson)}};
        if (!cell.empty()) {
            out["cell"] = cell;
        }
        return out;
    }

    std::string PerceptionReading::toText() const {
        std::string text;
        for (const auto& tag : tags) {
            std::string line = tag.name + " (" + (tag.category == "actor" ? std::string("person") : tag.category) + ", "
                + std::to_string(std::max<std::uint32_t>(1, tag.distance / 70)) + " m " + tag.bearing;
            for (const auto& flag : tag.flags) {
                line += ", " + flag;
            }
            if (!tag.leadsTo.empty()) {
                line += ", leads to " + tag.leadsTo;
            }
            line += ")";
            if (text.size() + line.size() + 2 > 3000) {
                break;
            }
            text += (text.empty() ? "" : "; ") + line;
        }
        return text;
    }

    std::optional<PerceptionReading> PerceptionScan::read(RE::Actor* argNpc, float argFovDegrees, float argRange) {
        if (!ActorCondition::onMainThread() || !argNpc || argNpc->IsPlayerRef() || argNpc->IsDead() || argNpc->IsDisabled()
            || argNpc->IsDeleted() || !argNpc->Is3DLoaded()) {
            return std::nullopt;
        }
        auto* parent = argNpc->GetParentCell();
        auto* world = parent && parent->IsAttached() ? parent->GetbhkWorld() : nullptr;
        const auto* controller = argNpc->GetCharController();
        if (!parent || !world || !controller) {
            return std::nullopt;
        }
        RE::CFilter actorFilter{};
        controller->GetCollisionFilterInfo(actorFilter);
        const auto systemGroup = actorFilter.filter & HAVOK_SYSTEM_GROUP_MASK;
        const auto scale = RE::bhkWorld::GetWorldScale();
        if (!systemGroup || !std::isfinite(scale) || scale <= 0.0f) {
            return std::nullopt;
        }
        const auto filter = static_cast<std::uint32_t>(RE::COL_LAYER::kLOS) | systemGroup;

        // The eye and where it looks; a bad look direction falls back to the body's heading.
        const auto origin = argNpc->GetPosition();
        const auto unknown = std::numeric_limits<float>::quiet_NaN();
        RE::NiPoint3 eye{unknown, unknown, unknown}, look{unknown, unknown, unknown};
        argNpc->GetEyeVector(eye, look, false);
        const auto eyeOffset = eye.GetSquaredDistance(origin);
        if (!std::isfinite(eyeOffset) || eyeOffset > MAX_EYE_OFFSET * MAX_EYE_OFFSET) {
            eye = origin;
            eye.z += 120.0f;
        }
        float facing = std::atan2(look.y, look.x);
        if (!std::isfinite(facing) || (std::fabs(look.x) < 1e-4f && std::fabs(look.y) < 1e-4f)) {
            const auto heading = argNpc->GetAngleZ();
            facing = std::atan2(std::cos(heading), std::sin(heading));
        }
        const float range = std::clamp(std::isfinite(argRange) ? argRange : 2048.0f, 256.0f, 8192.0f);
        const float halfFov = std::clamp(std::isfinite(argFovDegrees) ? argFovDegrees : 110.0f, 30.0f, 170.0f) * 0.5f;
        constexpr float toDegrees = 180.0f / std::numbers::pi_v<float>;

        PerceptionReading reading;
        reading.ownerId = argNpc->GetFormID();
        if (const char* cellName = parent->GetFullName(); cellName && *cellName) {
            reading.cell = cellName;
        }
        const auto deadline = std::chrono::steady_clock::now() + WORK_BUDGET;
        auto* player = RE::PlayerCharacter::GetSingleton();
        std::vector<Candidate> candidates;
        candidates.reserve(MAX_CANDIDATES);

        // Cheap filters inside the cell visit (distance, cone, kind); sight checks and names come after the lock is released.
        for (auto* cell : cellsAround(*parent, origin, range)) {
            if (reading.partial) {
                break;
            }
            cell->ForEachReferenceInRange(origin, range, [&](RE::TESObjectREFR* argRef) {
                ++reading.visited;
                const auto* base = argRef ? argRef->GetBaseObject() : nullptr;
                if (base && argRef != argNpc && argRef != player && !argRef->IsDisabled() && !argRef->IsDeleted() && argRef->Is3DLoaded()) {
                    int priority = 9;
                    const char* category = categoryOf(*argRef, *base, priority);
                    if (category) {
                        const auto target = aimPoint(*argRef, priority == 0);
                        const auto delta = target - eye;
                        const auto flat = std::sqrt(delta.x * delta.x + delta.y * delta.y);
                        const auto distance = delta.Length();
                        auto yaw = (std::atan2(delta.y, delta.x) - facing) * toDegrees;
                        while (yaw > 180.0f) yaw -= 360.0f;
                        while (yaw < -180.0f) yaw += 360.0f;
                        const auto pitch = std::atan2(delta.z, flat) * toDegrees;
                        if (std::isfinite(distance) && distance <= range && std::fabs(yaw) <= halfFov && std::fabs(pitch) <= MAX_VERTICAL_DEGREES
                            && candidates.size() < MAX_CANDIDATES) {
                            candidates.push_back({RE::NiPointer<RE::TESObjectREFR>(argRef), category, priority, distance, yaw, pitch, delta.z});
                        }
                    }
                }
                if (reading.visited >= MAX_VISITED || std::chrono::steady_clock::now() >= deadline) {
                    reading.partial = true;
                    return RE::BSContainer::ForEachResult::kStop;
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
        }

        // People first, then items, containers and doors, then the rest; nearer first within each.
        std::sort(candidates.begin(), candidates.end(), [](const Candidate& argLeft, const Candidate& argRight) {
            return std::tie(argLeft.priority, argLeft.distance) < std::tie(argRight.priority, argRight.distance);
        });
        for (const auto& candidate : candidates) {
            if (reading.tags.size() >= MAX_TAGS || reading.sightChecks >= MAX_SIGHT_CHECKS || std::chrono::steady_clock::now() >= deadline) {
                reading.partial = true;
                break;
            }
            auto* ref = candidate.ref.get();
            if (!ref || ref->IsDisabled() || ref->IsDeleted() || !ref->Is3DLoaded()) {
                continue;
            }
            auto name = nameOf(*ref);
            if (name.empty()) {
                continue;
            }
            auto* actor = ref->As<RE::Actor>();
            ++reading.sightChecks;
            bool visible = false;
            if (actor) {
                bool unused = false;
                visible = argNpc->HasLineOfSight(actor, unused);
            } else {
                visible = clearView(*world, scale, filter, eye, aimPoint(*ref, false), *ref);
            }
            if (!visible) {
                continue;
            }
            PerceptionTag tag;
            tag.refId = ref->GetFormID();
            tag.name = std::move(name);
            tag.category = candidate.category;
            tag.distance = static_cast<std::uint32_t>(std::clamp(candidate.distance, 0.0f, 8192.0f));
            tag.bearing = bearingOf(candidate.yaw);
            tag.height = candidate.dz > 150.0f ? "above" : (candidate.dz < -220.0f ? "below" : "level");
            const auto point = aimPoint(*ref, actor != nullptr);
            tag.pointX = point.x;
            tag.pointY = point.y;
            tag.pointZ = point.z;
            // The base form of an object (not a person), for the server's note on what it is for.
            if (const auto* base = ref->GetBaseObject(); base && !actor) {
                const auto plugin = ReferenceResolver::owningPlugin(base->GetFormID());
                if (!plugin.empty()) {
                    char local[9];
                    std::snprintf(local, sizeof(local), "%08X", static_cast<unsigned>(ReferenceResolver::localFormId(base->GetFormID())));
                    tag.basePlugin = plugin;
                    tag.baseLocal = local;
                }
            }
            if (actor) {
                if (actor->IsDead()) {
                    tag.flags.emplace_back("dead");
                } else {
                    if (actor->IsHostileToActor(argNpc)) {
                        tag.flags.emplace_back("hostile");
                    }
                    const auto* state = actor->AsActorState();
                    if (state && state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSitting) {
                        tag.flags.emplace_back("sitting");
                    } else if (state && state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSleeping) {
                        tag.flags.emplace_back("sleeping");
                    }
                    if (state && state->IsWeaponDrawn()) {
                        tag.flags.emplace_back("weapon_drawn");
                    }
                }
                if (!actor->HasKeywordString("ActorTypeNPC")) {
                    tag.flags.emplace_back("creature");
                } else if (actor->IsChild()) {
                    tag.flags.emplace_back("child");
                }
            } else {
                if ((tag.category == "container" || tag.category == "door") && ref->IsLocked()) {
                    tag.flags.emplace_back("locked");
                }
                if (tag.category == "item" || tag.category == "container" || tag.category == "furniture") {
                    addOwnerFlags(*ref, *argNpc, tag.flags);
                }
                if (tag.category == "door") {
                    tag.leadsTo = doorDestination(*ref);
                }
            }
            if (candidate.distance <= IN_REACH) {
                tag.flags.emplace_back("in_reach");
            }
            reading.tags.push_back(std::move(tag));
        }
        if (argNpc->GetParentCell() != parent) {
            return std::nullopt;
        }
        return reading;
    }
}
