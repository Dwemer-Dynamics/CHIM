// Object binding and eligibility for Item NPCs. See NarratorObject.h.

#include "features/narrator/NarratorObject.h"
#include "skyrim/PluginForms.h"
#include "skyrim/Crosshair.h"
#include "skyrim/LoadedCells.h"

#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"

#include <algorithm>
#include <chrono>
#include <cmath>

namespace chim {
    namespace {
        // The item last aimed at and when; game thread only. Trusted only while the handle still resolves to that FormID.
        RE::ObjectRefHandle                   recentAimed;
        RE::FormID                            recentAimedId = 0;
        std::chrono::steady_clock::time_point recentAimedAt;
        constexpr auto                        RECENT_AIM_LIFETIME = std::chrono::seconds(5);

        // How far the view ray looks for an item when the game's crosshair pick, which only reaches as far as
        // the player can take things, is empty; and how many references one look may visit.
        constexpr float       LOOK_DISTANCE = 1024.0f;
        constexpr std::size_t MAX_LOOK_VISITS = 4096;

        // True for the kinds of object Item NPC can bind: things that can be picked up, and activators,
        // containers, furniture and plants. Walls, floors and other statics never are.
        bool lookable(const RE::TESBoundObject& argBase) {
            switch (argBase.GetFormType()) {
            case RE::FormType::Misc:
            case RE::FormType::AlchemyItem:
            case RE::FormType::Ingredient:
            case RE::FormType::Weapon:
            case RE::FormType::Armor:
            case RE::FormType::Book:
            case RE::FormType::Ammo:
            case RE::FormType::KeyMaster:
            case RE::FormType::SoulGem:
            case RE::FormType::Scroll:
            case RE::FormType::Light:
            case RE::FormType::Activator:
            case RE::FormType::TalkingActivator:
            case RE::FormType::Container:
            case RE::FormType::Furniture:
            case RE::FormType::Flora:
            case RE::FormType::MovableStatic:
                return true;
            default:
                return false;
            }
        }

        // The nearest item the camera looks straight at within LOOK_DISTANCE, or null: the game's own pick only
        // covers pickup reach, so an item seen across a table or a shop counter is found here. Each candidate's 3D
        // bounds are tested against the view ray. Game thread only.
        RE::NiPointer<RE::TESObjectREFR> lookedAtItem() {
            auto*       player = RE::PlayerCharacter::GetSingleton();
            auto*       tes = RE::TES::GetSingleton();
            const auto* camera = RE::PlayerCamera::GetSingleton();
            const auto* root = camera ? camera->cameraRoot.get() : nullptr;
            if (!player || !tes || !root) {
                return {};
            }
            const auto& eye = root->world.translate;
            // The camera looks along its Y axis.
            RE::NiPoint3 forward{root->world.rotate.entry[0][1], root->world.rotate.entry[1][1], root->world.rotate.entry[2][1]};
            const auto length = forward.Length();
            if (!(length > 0.0f)) {
                return {};
            }
            forward = forward / length;
            RE::NiPointer<RE::TESObjectREFR> best;
            float       bestAlong = LOOK_DISTANCE;
            std::size_t visits = 0;
            const auto visit = [&](RE::TESObjectREFR* argReference) {
                if (++visits > MAX_LOOK_VISITS) {
                    return RE::BSContainer::ForEachResult::kStop;
                }
                const auto* base = argReference ? argReference->GetBaseObject() : nullptr;
                if (!base || !lookable(*base) || argReference->As<RE::Actor>() || argReference->IsDisabled() || argReference->IsDeleted() ||
                    !argReference->Is3DLoaded()) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                const auto* model = argReference->Get3D();
                const auto  center = model ? model->worldBound.center : argReference->GetPosition();
                const float radius = std::max(model ? model->worldBound.radius : 0.0f, 8.0f);
                const auto  toCenter = center - eye;
                const float along = toCenter.Dot(forward);
                if (!(along > 0.0f) || along >= bestAlong) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                const auto  offset = toCenter - forward * along;
                if (offset.Length() <= radius) {
                    bestAlong = along;
                    best.reset(argReference);
                }
                return RE::BSContainer::ForEachResult::kContinue;
            };
            const auto origin = player->GetPosition();
            for (auto* cell : LoadedCells::aroundPlayer(*tes, *player, LOOK_DISTANCE)) {
                if (visits > MAX_LOOK_VISITS) {
                    break;
                }
                cell->ForEachReferenceInRange(origin, LOOK_DISTANCE, visit);
            }
            return best;
        }

        using Json = nlohmann::json;

        // Bounds for one walk of the player's inventory. A larger inventory refuses the object rather
        // than guessing, so the walk can never stall the game thread.
        constexpr std::size_t MAX_INVENTORY_ENTRIES = 4096;
        constexpr std::size_t MAX_EXTRA_LISTS = 4096;
        constexpr std::size_t MAX_PLUGIN_NAME = 260;

        // The FormID with its load-order digits zeroed, as ReferenceResolver::findActor expects. A light
        // plugin (FE prefix) keeps only its 12-bit local part.
        RE::FormID localId(RE::FormID argFormId) {
            return (argFormId >> 24) == 0xFE ? (argFormId & 0xFFF) : (argFormId & 0xFFFFFF);
        }

        // Reads one eight-digit ID field of a binding; anything else is malformed.
        std::optional<RE::FormID> readId(const Json& argBinding, const char* argKey) {
            const auto found = argBinding.find(argKey);
            if (found == argBinding.end() || !found->is_string() || found->get_ref<const std::string&>().size() != 8) {
                return std::nullopt;
            }
            return ReferenceResolver::parseRid(found->get_ref<const std::string&>());
        }

        // Finds the one reference a binding names and its base. A plugin reference is looked up by its
        // plugin and local ID, a runtime reference by its exact FF ID in the current load. The reference
        // must have exactly the bound base; nothing else with the same base or name is ever adopted. A
        // runtime reference that is not persistent counts only while it still carries argName, the custom
        // name its Item NPC gave it, so a reused ID never adopts another object.
        RE::TESObjectREFR* resolve(const Json& argBinding, RE::TESBoundObject*& argBase, std::string_view argName = {}) {
            argBase = nullptr;
            auto* data = RE::TESDataHandler::GetSingleton();
            if (!data || !argBinding.is_object() || argBinding.size() != 4) {
                return nullptr;
            }
            const auto refId = readId(argBinding, "ref_id");
            const auto baseId = readId(argBinding, "base_id");
            const auto refPlugin = argBinding.find("ref_plugin");
            const auto basePlugin = argBinding.find("base_plugin");
            if (!refId || !baseId || (*baseId >> 24) != 0 || refPlugin == argBinding.end() || basePlugin == argBinding.end() ||
                !basePlugin->is_string() || (!refPlugin->is_null() && !refPlugin->is_string())) {
                return nullptr;
            }
            RE::TESForm* form = nullptr;
            if (refPlugin->is_null()) {
                form = ReferenceResolver::isRuntimeForm(*refId) ? RE::TESForm::LookupByID(*refId) : nullptr;
            } else if ((*refId >> 24) == 0) {
                form = PluginForms::lookup(*data, *refId, refPlugin->get_ref<const std::string&>());
            }
            auto* reference = form ? form->As<RE::TESObjectREFR>() : nullptr;
            auto* baseForm = PluginForms::lookup(*data, *baseId, basePlugin->get_ref<const std::string&>());
            // The base is kept even when the reference is gone, so a carried item can still be found by it.
            argBase = baseForm ? baseForm->As<RE::TESBoundObject>() : nullptr;
            if (!reference || !argBase || reference->GetBaseObject() != argBase || reference->As<RE::Actor>()) {
                return nullptr;
            }
            // A runtime reference that is not persistent may be discarded and its ID reused by the engine.
            if (refPlugin->is_null() && !reference->IsPersistent() &&
                (argName.empty() || std::string_view(reference->GetDisplayFullName()) != argName)) {
                return nullptr;
            }
            return reference;
        }

        // True when exactly one inventory instance of the base names this reference through its original
        // reference handle, or carries argName as its custom name, and that instance is a single item. The held
        // original is flagged deleted by the engine while it is in the inventory; that is normal membership, so the
        // flag is not checked here. The custom name an Item NPC gives its object travels with it into the inventory,
        // while most picked-up items keep no handle, so argReference may be null when only the name is known.
        bool held(RE::TESObjectREFR* argReference, RE::TESBoundObject* argBase, std::string_view argName = {}) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* changes = player ? player->GetInventoryChanges(true) : nullptr;
            if (!changes || !changes->entryList) {
                return false;
            }
            std::size_t entries = 0;
            std::size_t lists = 0;
            std::size_t matches = 0;
            bool single = false;
            for (auto* entry : *changes->entryList) {
                if (++entries > MAX_INVENTORY_ENTRIES) {
                    return false;
                }
                if (!entry || entry->GetObject() != argBase || !entry->extraLists) {
                    continue;
                }
                for (auto* extra : *entry->extraLists) {
                    if (++lists > MAX_EXTRA_LISTS) {
                        return false;
                    }
                    auto* handle = extra ? extra->GetByType<RE::ExtraReferenceHandle>() : nullptr;
                    auto* text = extra ? extra->GetByType<RE::ExtraTextDisplayData>() : nullptr;
                    if ((argReference && handle && handle->containerRef.get().get() == argReference) ||
                        (!argName.empty() && text && std::string_view(text->displayName.c_str()) == argName)) {
                        ++matches;
                        single = extra->GetCount() == 1;
                    }
                }
            }
            return matches == 1 && single;
        }
    }

    Json NarratorObject::capture(std::string& argReason, NarratorObjectSelection* argSelection, bool argRecent) {
        // Only a single, enabled, non-actor reference with a lasting identity can be bound.
        if (!ActorCondition::onMainThread()) {
            argReason = "The object cannot be read right now.";
            return nullptr;
        }
        auto* pick = RE::CrosshairPickData::GetSingleton();
        auto aimed = Crosshair::target(pick);
        if (!aimed && argRecent && recentAimedId != 0 && std::chrono::steady_clock::now() - recentAimedAt < RECENT_AIM_LIFETIME) {
            if (auto remembered = recentAimed.get(); remembered && remembered->GetFormID() == recentAimedId) {
                aimed = remembered;
            }
        }
        // Still nothing: the item the camera looks at beyond pickup reach.
        if (!aimed && argRecent) {
            aimed = lookedAtItem();
        }
        return bind(aimed.get(), argReason, argSelection);
    }

    Json NarratorObject::bind(RE::TESObjectREFR* argReference, std::string& argReason, NarratorObjectSelection* argSelection) {
        if (!ActorCondition::onMainThread()) {
            argReason = "The object cannot be read right now.";
            return nullptr;
        }
        auto* reference = argReference;
        const auto* base = reference ? reference->GetBaseObject() : nullptr;
        if (!reference || !base || reference->As<RE::Actor>() || reference->IsDisabled() || reference->IsDeleted()) {
            argReason = "Look at an item first. Stand close enough to see its name under the crosshair.";
            return nullptr;
        }
        if (reference->extraList.GetCount() != 1) {
            argReason = "A stack cannot be bound. Look at a single object.";
            return nullptr;
        }
        const auto refId = reference->GetFormID();
        const auto baseId = base->GetFormID();
        const bool runtime = ReferenceResolver::isRuntimeForm(refId);
        const auto refPlugin = runtime ? std::string() : ReferenceResolver::owningPlugin(refId);
        const auto basePlugin = ReferenceResolver::owningPlugin(baseId);
        if (runtime && !reference->IsPersistent()) {
            // An item dropped, bought or spawned in this game: the engine may reuse its ID, so it cannot be found again.
            argReason = "This item was dropped or spawned in this game, so CHIM cannot find it again. Use an item placed in the world.";
            return nullptr;
        }
        if ((!runtime && refPlugin.empty()) || basePlugin.empty() || refPlugin.size() > MAX_PLUGIN_NAME || basePlugin.size() > MAX_PLUGIN_NAME) {
            argReason = "This object has no lasting identity to bind.";
            return nullptr;
        }
        Json binding{{"ref_plugin", runtime ? Json(nullptr) : Json(refPlugin)},
            {"ref_id", ReferenceResolver::toRid(runtime ? refId : localId(refId))},
            {"base_plugin", basePlugin}, {"base_id", ReferenceResolver::toRid(localId(baseId))}};
        // The written binding must find this exact reference again, or it is never stored.
        RE::TESBoundObject* found = nullptr;
        if (resolve(binding, found) != reference) {
            argReason = "This object has no lasting identity to bind.";
            return nullptr;
        }
        if (argSelection) {
            const auto* cell = reference->GetParentCell();
            const auto* player = RE::PlayerCharacter::GetSingleton();
            const auto* playerCell = player ? player->GetParentCell() : nullptr;
            if (!reference->Is3DLoaded() || !cell || !cell->IsAttached() || !playerCell || !playerCell->IsAttached()) {
                argReason = "The object is no longer available.";
                return nullptr;
            }
            const auto position = reference->GetPosition();
            const auto playerPosition = player->GetPosition();
            const auto playerAngle = player->GetAngle();
            *argSelection = {binding, refId, baseId, cell->GetFormID(), {position.x, position.y, position.z},
                playerCell->GetFormID(), {playerPosition.x, playerPosition.y, playerPosition.z},
                {playerAngle.x, playerAngle.y, playerAngle.z}};
        }
        return binding;
    }

    void NarratorObject::noteAimed(RE::TESObjectREFR* argReference) {
        // Nothing under the crosshair keeps the last item, so it is still there when a power or menu clears the pick.
        if (!argReference || argReference->As<RE::Actor>()) {
            return;
        }
        recentAimed = argReference->GetHandle();
        recentAimedId = argReference->GetFormID();
        recentAimedAt = std::chrono::steady_clock::now();
    }

    std::vector<NarratorObjectSelection> NarratorObject::nearby(float argRadius, std::size_t argLimit) {
        // Every candidate passes the same checks as an aimed item, so a listed item can always be bound.
        std::vector<std::pair<float, NarratorObjectSelection>> found;
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* tes = RE::TES::GetSingleton();
        if (!ActorCondition::onMainThread() || !player || !tes || argLimit == 0) {
            return {};
        }
        const auto origin = player->GetPosition();
        std::size_t visits = 0;
        const auto visit = [&](RE::TESObjectREFR* argCandidate) {
            if (++visits > MAX_LOOK_VISITS) {
                return RE::BSContainer::ForEachResult::kStop;
            }
            const auto* base = argCandidate ? argCandidate->GetBaseObject() : nullptr;
            // Unnamed references are mostly triggers and markers, which the player could not pick from a list.
            const char* name = base ? argCandidate->GetDisplayFullName() : nullptr;
            if (!base || !lookable(*base) || !argCandidate->Is3DLoaded() || !name || *name == '\0') {
                return RE::BSContainer::ForEachResult::kContinue;
            }
            std::string reason;
            NarratorObjectSelection selection;
            if (!bind(argCandidate, reason, &selection).is_null()) {
                found.emplace_back(origin.GetDistance(argCandidate->GetPosition()), std::move(selection));
            }
            return RE::BSContainer::ForEachResult::kContinue;
        };
        for (auto* cell : LoadedCells::aroundPlayer(*tes, *player, argRadius)) {
            if (visits > MAX_LOOK_VISITS) {
                break;
            }
            cell->ForEachReferenceInRange(origin, argRadius, visit);
        }
        std::ranges::sort(found, {}, &std::pair<float, NarratorObjectSelection>::first);
        std::vector<NarratorObjectSelection> nearest;
        for (auto& entry : found) {
            if (nearest.size() >= argLimit) {
                break;
            }
            nearest.push_back(std::move(entry.second));
        }
        return nearest;
    }

    bool NarratorObject::revalidate(const NarratorObjectSelection& argSelection, bool argChosen) {
        // Focus may remove the live crosshair pick. Its absence never authorizes a new object:
        // the original reference, base, cell and position must still match while the game is paused.
        if (!ActorCondition::onMainThread()) {
            return false;
        }
        auto* ui = RE::UI::GetSingleton();
        if (!ui || !ui->GameIsPaused()) {
            return false;
        }
        RE::TESBoundObject* base = nullptr;
        auto* reference = resolve(argSelection.binding, base);
        const auto* cell = reference ? reference->GetParentCell() : nullptr;
        if (!reference || reference->GetFormID() != argSelection.reference || base->GetFormID() != argSelection.base ||
            reference->IsDisabled() || reference->IsDeleted() || !reference->Is3DLoaded() ||
            reference->extraList.GetCount() != 1 || !cell || !cell->IsAttached() || cell->GetFormID() != argSelection.cell) {
            return false;
        }
        const auto position = reference->GetPosition();
        if (std::array<float, 3>{position.x, position.y, position.z} != argSelection.position) {
            return false;
        }
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* playerCell = player ? player->GetParentCell() : nullptr;
        if (!playerCell || !playerCell->IsAttached() || playerCell->GetFormID() != argSelection.playerCell) {
            return false;
        }
        const auto playerPosition = player->GetPosition();
        const auto playerAngle = player->GetAngle();
        if (std::array<float, 3>{playerPosition.x, playerPosition.y, playerPosition.z} != argSelection.playerPosition ||
            std::array<float, 3>{playerAngle.x, playerAngle.y, playerAngle.z} != argSelection.playerAngle) {
            return false;
        }
        if (argChosen) {
            return true;
        }
        auto* pick = RE::CrosshairPickData::GetSingleton();
        const auto aimed = Crosshair::target(pick);
        return !aimed || aimed.get() == reference;
    }

    std::optional<NarratorObject::Located> NarratorObject::locate(const Json& argBinding, const NarratorObjectSelection* argSelection,
        std::string_view argName) {
        // Only the exact reference counts. An unresolved, changed or out-of-reach object refuses the turn.
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        RE::TESBoundObject* base = nullptr;
        auto* reference = resolve(argBinding, base, argName);
        if (!reference) {
            return std::nullopt;
        }
        auto* pick = RE::CrosshairPickData::GetSingleton();
        const auto aimed = Crosshair::target(pick);
        const auto* cell = reference->GetParentCell();
        const bool inView = aimed.get() == reference && !reference->IsDisabled() && !reference->IsDeleted() &&
                            reference->Is3DLoaded() && cell && cell->IsAttached() && reference->extraList.GetCount() == 1;
        if (!inView && !held(reference, base, argName) &&
            !(argSelection && argSelection->binding == argBinding && revalidate(*argSelection))) {
            return std::nullopt;
        }
        return Located{reference->GetFormID(), base->GetFormID()};
    }

    std::optional<NarratorObject::Located> NarratorObject::find(const Json& argBinding, bool& argHeld, std::string_view argName) {
        // The same exact-reference rules as locate(), without the crosshair: a held object counts only as the one
        // count-1 entry naming it, and a world object only while it is loaded, enabled and a single item.
        argHeld = false;
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        RE::TESBoundObject* base = nullptr;
        auto* reference = resolve(argBinding, base, argName);
        // A dropped item's reference is discarded once it is picked up again; the player then carries it by name.
        if (!reference) {
            if (!base || !held(nullptr, base, argName)) {
                return std::nullopt;
            }
            argHeld = true;
            return Located{0, base->GetFormID()};
        }
        const auto* cell = reference->GetParentCell();
        const bool placed = !reference->IsDisabled() && !reference->IsDeleted() && reference->Is3DLoaded() && cell && cell->IsAttached() &&
                            reference->extraList.GetCount() == 1;
        if (!placed) {
            argHeld = held(reference, base, argName);
            if (!argHeld) {
                return std::nullopt;
            }
        }
        return Located{reference->GetFormID(), base->GetFormID()};
    }

    std::optional<NarratorObject::Located> NarratorObject::identity(const Json& argBinding) {
        // Wherever the object is now: a picked-up plugin reference is deleted but keeps its FormID.
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        RE::TESBoundObject* base = nullptr;
        auto* reference = resolve(argBinding, base);
        if (!reference) {
            return std::nullopt;
        }
        return Located{reference->GetFormID(), base->GetFormID()};
    }
}
