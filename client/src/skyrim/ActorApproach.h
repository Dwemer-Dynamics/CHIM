// One KeepOffsetFromActor slot per actor, shared by Inspect, Come Closer, Give Gold, Give Item, Take Held Item, NPC plan steps
// and the conversation hold that keeps a listener standing while the player talks to it.
// The game exposes one offset per actor and no owner when clearing it. This record lets Inspect and
// Come Closer agree on who can issue or clear that offset. A load invalidates the old record without
// touching actors in the loaded game. The engine calls stay in Papyrus.

#pragma once

#include "core/LoadEpoch.h"

#include <cstdint>
#include <optional>
#include <string>

namespace chim {
    // Synchronized owner of one actor's approach offset. Papyrus performs the engine calls.
    class ActorApproach {
    public:
        // Who may hold the actor's slot. A second purpose is refused while the first still holds it, except
        // that any action takes the slot from Converse, the conversation hold, which then inherits its offset.
        // Plan is an NPC plan step (approach or give) walking the NPC toward its target.
        enum class Purpose : std::uint8_t { Inspect, ComeCloser, GiveGold, GiveItem, TakeItem, Converse, Plan };

        // grant() result. Inherited means this purpose already had an offset live and the new token
        // now owns that offset, so the new caller must issue again or clear it.
        enum class Grant : std::uint8_t { Rejected, Granted, Inherited };

        // About 5 m. Inspect does not walk when the actors are already this close. Come Closer treats
        // the same gap as close enough to measure without issuing movement. CHIM_Helpers uses the same
        // number.
        static constexpr float NEAR_DISTANCE = 384.0f;
        // Inspect's bounded walk still counts as reaching the target at this distance, and Come Closer
        // reports arrival only when a fresh read is within it. CHIM_Helpers uses the same number.
        static constexpr float ARRIVED_DISTANCE = 512.0f;

        // The actor, target, load and chain a later issue or clear has to match.
        struct Request {
            std::string token;
            Purpose purpose = Purpose::Inspect;
            LoadSession session;
            std::string chainId;
            RE::FormID actorId = 0;
            RE::FormID targetId = 0;
            std::uint32_t actorHandle = 0;
            std::uint32_t targetHandle = 0;
        };

        // Game thread. Takes the actor's slot for argRequest when it is free or already this purpose.
        // A different purpose, or a clear already under way, is Rejected and is not changed.
        static Grant grant(const Request& argRequest);

        // Distance in game units, or a negative value when either reference is missing.
        static float distance(const RE::TESObjectREFR* argFrom, const RE::TESObjectREFR* argTo);

        // Any thread, immediately before KeepOffsetFromActor. True only when argToken still owns argActor
        // and the target, load and chain are current. On the game thread argActor must also be loaded,
        // alive and not in combat; off it, the feature and the helper have already checked that.
        static bool beginIssue(RE::Actor* argActor, RE::Actor* argTarget, const std::string& argToken);

        // Immediately after KeepOffsetFromActor. Marks the offset as ours.
        static bool noteIssued(RE::Actor* argActor, const std::string& argToken);

        // True while argToken still owns argActor on the current load and chain.
        static bool owns(RE::Actor* argActor, const std::string& argToken);

        // True once, when argToken still owns an offset it issued (or inherited) and the
        // load and chain are current. The caller may then ClearKeepOffsetFromActor and must finishClear.
        // A token that never issued, or a load that has moved on, returns false and clears nothing.
        static bool beginClear(RE::Actor* argActor, const std::string& argToken);

        // After the matching ClearKeepOffsetFromActor. Drops the slot.
        static void finishClear(RE::Actor* argActor, const std::string& argToken);

        // The token of an offset this plugin still owns for argActorId, when a later
        // clear is still allowed. Empty during issue and after a clear has already been armed.
        static std::optional<std::string> currentIssuedToken(RE::FormID argActorId);

        // If argToken still owns an issued offset, returns it and leaves the slot so the
        // caller can queue the clear. If it never issued one, drops it and returns nothing. A token
        // that is no longer current is left alone.
        static std::optional<std::string> releaseOrDrop(const std::string& argToken);

        // Load or new game. Forgets every slot. Does not call ClearKeepOffsetFromActor.
        static void dropAll();

    private:
        ActorApproach() = default;
    };
}
