// What brought an actor down. The game's death event names only a victim and a killer, so the newest hits on each
// actor are remembered and read when it dies: the weapon or spell of the blow, a follower's blow the game credited to
// the player, and whether the victim was a dragon or a foe far stronger than the player.

#pragma once

#include <nlohmann/json.hpp>

#include <array>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <string>
#include <unordered_map>

namespace chim {
    // One death as it is reported: who is credited, the structured fields of the event and whether it is a notable kill.
    struct KillReading {
        RE::NiPointer<RE::Actor> killer;
        nlohmann::json           details = nlohmann::json::object();
        // "dragon", "stronger" or empty.
        std::string foe;
        // A dragon or far stronger foe brought down by the player or a follower.
        bool notable = false;
    };

    // Remembers recent hits and reads deaths from them.
    class KillDetails {
    public:
        // A hit older than this did not bring its target down.
        static constexpr auto BLOW_WINDOW = std::chrono::seconds(5);
        // A follower's hit this close to a death the game credited to the player is taken as the killing blow.
        static constexpr auto ASSIST_WINDOW = std::chrono::milliseconds(1500);
        // A foe this many levels above the player is far stronger.
        static constexpr int STRONGER_FOE_LEVELS = 10;

        // Any thread. Notes who hit whom with what (TESHitEvent); only form IDs are kept.
        static void onHit(const RE::TESHitEvent& argEvent);

        // Game thread. Reads the death of argVictim, which the game credits to argKiller; argFinisher says one of the
        // two was in a kill move when the death was reported.
        static KillReading read(RE::Actor& argVictim, RE::Actor& argKiller, bool argFinisher);

    private:
        // One remembered hit.
        struct Hit {
            RE::FormID                            attacker = 0;
            RE::FormID                            source = 0;
            std::uint64_t                         epoch = 0;
            std::chrono::steady_clock::time_point at{};
        };

        // The newest hits on one actor, written in a ring.
        struct HitRing {
            std::array<Hit, 8> hits{};
            std::size_t        next = 0;
        };

        // Above this many remembered victims, those without a recent hit are dropped.
        static constexpr std::size_t MAX_VICTIMS = 128;

        // Adds the weapon, spell or bare hands of argKiller's newest blow in argRing to argDetails, when one is known.
        static void describeBlow(const HitRing& argRing, RE::FormID argKiller, std::uint64_t argEpoch, nlohmann::json& argDetails);

        // True when argHit happened in this load no longer than argWindow ago.
        static bool recent(const Hit& argHit, std::uint64_t argEpoch, std::chrono::milliseconds argWindow);

        // Hits arrive on whichever thread the game reports them on, so the memory is guarded.
        static inline std::mutex                              mutex;
        static inline std::unordered_map<RE::FormID, HitRing> victims;
    };
}
