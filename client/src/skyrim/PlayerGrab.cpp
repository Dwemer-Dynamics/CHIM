// The object the player holds. See PlayerGrab.h.

#include "skyrim/PlayerGrab.h"

#include "core/Text.h"

#include <spdlog/spdlog.h>

#include <atomic>
#include <chrono>

namespace chim {
    namespace {
        // HIGGS answers this SKSE message, sent to the plugin named "HIGGS", by filling in a function that
        // returns its API object for a revision number. Message number and layout are from HIGGS's public
        // header include/higgsinterface001.h.
        struct HiggsMessage {
            static constexpr std::uint32_t GET_INTERFACE = 0xF9279A57;
            void* (*getApiFunction)(unsigned int argRevision) = nullptr;
        };

        // Revision 1 of the hand API, declared up to the last call used here. The first nine slots have
        // kept this order since the API was published (HIGGS, February 2021); later slots are not declared
        // because they are never called. Unused slots preserve the published order.
        struct HiggsApi {
            virtual unsigned int buildNumber() = 0;              // 0 GetBuildNumber
            virtual void unusedPulledCallback(void*) = 0;        // 1 AddPulledCallback
            virtual void addGrabbedCallback(void (*)(bool, RE::TESObjectREFR*)) = 0;       // 2 AddGrabbedCallback
            virtual void addDroppedCallback(void (*)(bool, RE::TESObjectREFR*)) = 0;       // 3 AddDroppedCallback
            virtual void unusedStashedCallback(void*) = 0;       // 4 AddStashedCallback
            virtual void unusedConsumedCallback(void*) = 0;      // 5 AddConsumedCallback
            virtual void unusedCollisionCallback(void*) = 0;     // 6 AddCollisionCallback
            virtual void unusedGrabObject(void*, bool) = 0;      // 7 GrabObject
            virtual RE::TESObjectREFR* grabbedObject(bool argLeft) = 0;  // 8 GetGrabbedObject
        };

        std::atomic_bool dirty{true};

        // Set once at kPostPostLoad on VR, before any game thread asks.
        std::atomic<HiggsApi*> higgs{nullptr};

        // The object HIGGS reports in one hand, held as a reference so it cannot vanish while it is read.
        RE::NiPointer<RE::TESObjectREFR> heldIn(HiggsApi& argApi, bool argLeft) {
            auto* ref = argApi.grabbedObject(argLeft);
            if (!ref) {
                return {};
            }
            // The pointer is only trusted through its handle: a deleted or replaced reference reads as nothing.
            return ref->GetHandle().get();
        }
    }

    namespace {
        // Deepest node level searched for a physics body. Item models keep theirs on the root or one or two levels below.
        constexpr int MAX_BODY_DEPTH = 4;

        // Where CrosshairPickData keeps the grab pick on SE/AE.
        constexpr std::ptrdiff_t FLAT_GRAB_PICK_REF = 0x0C;
        constexpr std::ptrdiff_t FLAT_COLLISION_POINT = 0x10;
        constexpr std::ptrdiff_t FLAT_TARGET_COLLIDER = 0x20;

        // The first rigid body found on argNode or its children, depth first, or nullptr. Many models, bows among
        // them, carry their collision on a child node rather than on the root. Game thread.
        RE::bhkRigidBody* findRigidBody(RE::NiAVObject* argNode, int argDepth) {
            if (!argNode || argDepth > MAX_BODY_DEPTH) {
                return nullptr;
            }
            if (auto* collision = argNode->GetCollisionObject()) {
                if (auto* body = skyrim_cast<RE::bhkRigidBody*>(collision->body.get())) {
                    return body;
                }
            }
            auto* node = argNode->AsNode();
            if (!node) {
                return nullptr;
            }
            for (auto& child : node->GetChildren()) {
                if (auto* body = findRigidBody(child.get(), argDepth + 1)) {
                    return body;
                }
            }
            return nullptr;
        }
    }

    bool PlayerGrab::connected() {
        return higgs.load() != nullptr;
    }

    void PlayerGrab::connect() {
        // Only VR has hands. HIGGS registers its listener while plugins load, so it can answer after PostLoad.
        if (!REL::Module::IsVR() || higgs.load()) {
            return;
        }
        const auto* messaging = SKSE::GetMessagingInterface();
        if (!messaging) {
            spdlog::warn("vr_hands_unavailable reason=no_messaging");
            return;
        }
        HiggsMessage message;
        messaging->Dispatch(HiggsMessage::GET_INTERFACE, &message, sizeof(HiggsMessage*), "HIGGS");
        if (!message.getApiFunction) {
            spdlog::info("vr_hands_unavailable reason=higgs_not_loaded held_items=off");
            return;
        }
        auto* api = static_cast<HiggsApi*>(message.getApiFunction(1));
        if (!api) {
            spdlog::warn("vr_hands_unavailable reason=higgs_refused_revision revision=1");
            return;
        }
        higgs = api;
        // Callbacks can precede the hand update. Never retain or dereference the borrowed pointer.
        const auto notify = [](bool, RE::TESObjectREFR*) { PlayerGrab::changed(); };
        api->addGrabbedCallback(notify);
        api->addDroppedCallback(notify);
        spdlog::info("vr_hands_connected source=higgs build={}", api->buildNumber());
    }

    RE::NiPointer<RE::TESObjectREFR> PlayerGrab::grabKeyRef() {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return {};
        }
        if (REL::Module::IsVR()) {
            return player->GetGrabbedRef();
        }
        // Skyrim 1.7.99 grew PlayerCharacter by 8 bytes ahead of grabbedObject, and the pinned CommonLib only knows
        // 0x8C8 and 0x8D0. There its GetGrabbedRef reads the grab spring count, and because it resolves the handle
        // through a mutable reference the engine also clears that count, so the held object freezes in mid-air.
        // The handle is copied before it is resolved, so this read can never write to the player.
        constexpr REL::Version RUNTIME_SSE_1_7_99(1, 7, 99, 0);
        const auto version = REL::Module::get().version();
        std::ptrdiff_t offset = 0x8C8;
        if (version >= RUNTIME_SSE_1_7_99) {
            offset = 0x8D8;
        } else if (version >= SKSE::RUNTIME_SSE_1_6_629) {
            offset = 0x8D0;
        }
        const RE::ObjectRefHandle handle = REL::RelocateMember<RE::ObjectRefHandle>(player, offset);
        return handle.get();
    }

    PlayerGrab::Held PlayerGrab::held() {
        // SE/AE: the engine's own grab-key hold. VR: whatever HIGGS has in either hand.
        if (!REL::Module::IsVR()) {
            return Held{grabKeyRef(), Hand::FLAT};
        }
        const auto hands = heldRefs();
        if (hands[0] && hands[1] && hands[0].get() != hands[1].get()) {
            return {};
        }
        if (hands[0]) {
            return {hands[0], Hand::RIGHT};
        }
        return hands[1] ? Held{hands[1], Hand::LEFT} : Held{};
    }

    using HandRefs = std::array<RE::NiPointer<RE::TESObjectREFR>, 2>;

    // Read once per caller. A missing hand interface must not be reported as an observed release.
    static std::optional<HandRefs> readHands() {
        if (!REL::Module::IsVR()) {
            return HandRefs{PlayerGrab::grabKeyRef(), {}};
        }
        auto* api = higgs.load();
        if (!api) {
            return std::nullopt;
        }
        return HandRefs{heldIn(*api, false), heldIn(*api, true)};
    }

    HandRefs PlayerGrab::heldRefs() {
        // Existing reference comparisons need only the objects known to be held.
        return readHands().value_or(HandRefs{});
    }

    void PlayerGrab::changed() {
        // Native callbacks only wake the game-thread reader.
        dirty.store(true);
    }

    bool PlayerGrab::refreshDue() {
        // Reconcile missed notifications without scanning every frame. Let a VR hand switch settle first.
        using Clock = std::chrono::steady_clock;
        static Clock::time_point next{};
        static Clock::time_point reconcile{};
        const auto now = Clock::now();
        if (dirty.exchange(false)) {
            next = now + std::chrono::milliseconds(REL::Module::IsVR() ? 75 : 0);
        }
        if (now < next && now < reconcile) {
            return false;
        }
        reconcile = now + std::chrono::milliseconds(250);
        next = reconcile;
        return true;
    }

    std::optional<std::vector<PlayerGrab::Item>> PlayerGrab::items() {
        // Read both hands together on the game thread. A two-handed grip is one world object.
        std::vector<Item> result;
        const auto reading = readHands();
        if (!reading) {
            return std::nullopt;
        }
        const auto& refs = *reading;
        for (std::size_t i = 0; i < refs.size(); ++i) {
            const auto& ref = refs[i];
            if (!ref || ref->IsDeleted() || !ref->Is3DLoaded() || ref->As<RE::Actor>() || !ref->GetFormID() ||
                !ref->GetBaseObject() || (i && ref.get() == refs[0].get())) {
                continue;
            }
            auto name = Text::limit(Text::from(ref->GetDisplayFullName()), 80);
            if (name.empty()) {
                name = Text::limit(Text::from(ref->GetBaseObject()->GetName()), 80);
            }
            const auto hand = REL::Module::IsVR() ? (i ? Hand::LEFT : Hand::RIGHT) : Hand::FLAT;
            result.push_back({ref->GetFormID(), ref->GetBaseObject()->GetFormID(), name.empty() ? "an object" : name, handName(hand)});
        }
        return result;
    }

    bool PlayerGrab::holds(const RE::TESObjectREFR* argRef) {
        // Both VR hands are checked, so an object passed from one hand to the other still counts as held.
        const auto refs = heldRefs();
        return argRef && (refs[0].get() == argRef || refs[1].get() == argRef);
    }

    bool PlayerGrab::startGrabKey(RE::TESObjectREFR& argRef) {
        // The engine grabs what the crosshair pick offers, which it rewrites every frame. Pointing it at argRef
        // just before the call makes that one call take argRef; the next pick update restores the real target.
        if (REL::Module::IsVR()) {
            return false;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* pick = RE::CrosshairPickData::GetSingleton();
        auto* root = argRef.Get3D();
        if (!player || !pick || !root) {
            return false;
        }
        // CommonLibSSE-NG declares this object with its VR layout, one entry per device, so past target[0] its member
        // names land on the wrong bytes of SE/AE. These are the flat offsets.
        REL::RelocateMember<RE::ObjectRefHandle>(pick, FLAT_GRAB_PICK_REF) = argRef.GetHandle();
        REL::RelocateMember<RE::NiPoint3>(pick, FLAT_COLLISION_POINT) = argRef.GetPosition();
        // The spring attaches to the picked body, so the object's own body is offered too, from the root or a child
        // node. Without one only the reference is set, and the result check below decides.
        if (auto* body = findRigidBody(root, 0)) {
            REL::RelocateMember<RE::bhkRigidBody*>(pick, FLAT_TARGET_COLLIDER) = body;
        }
        player->StartGrabObject();
        return grabKeyRef().get() == &argRef;
    }

    bool PlayerGrab::hasBody(const RE::TESObjectREFR& argRef) {
        // Log detail for a refused grab.
        return findRigidBody(argRef.Get3D(), 0) != nullptr;
    }

    nlohmann::json PlayerGrab::describeHeld() {
        // The server reads at most this many bytes of each name.
        constexpr std::size_t MAX_NAME_BYTES = 160;
        const auto ref = held().ref;
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ref || !player || ref->As<RE::Actor>()) {
            return nullptr;
        }
        auto name = Text::limit(Text::from(ref->GetDisplayFullName()), MAX_NAME_BYTES);
        if (name.empty()) {
            return nullptr;
        }
        nlohmann::json object = {{"name", std::move(name)}};
        // A cell owner counts only when the engine would call it theft: the player's own things in an NPC's house
        // are not the NPC's.
        const auto* owner = ref->extraList.GetOwner();
        if (!owner && ref->IsCrimeToActivate()) {
            owner = ref->GetOwner();
        }
        const auto* npc = owner ? owner->As<RE::TESNPC>() : nullptr;
        if (npc && npc != player->GetActorBase()) {
            if (auto ownerName = Text::limit(Text::from(npc->GetName()), MAX_NAME_BYTES); !ownerName.empty()) {
                object["owner"] = std::move(ownerName);
            }
        }
        return object;
    }

    const char* PlayerGrab::handName(Hand argHand) {
        // Stable hand label for actions and scene readings.
        switch (argHand) {
            case Hand::LEFT:
                return "left";
            case Hand::RIGHT:
                return "right";
            default:
                return "flat";
        }
    }
}
