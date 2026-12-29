// Resolve the quest alias functions for companion orders, schedules and Background Life.
// Check the selected runtime, function boundaries and code before returning either pointer.

#pragma once

#include <cstdint>
#include <optional>

namespace chim {
    // Finds and checks the two alias helpers.
    class QuestAliasHelpers {
    public:
        using Fill = void (*)(RE::TESQuest*, std::uint32_t, RE::TESObjectREFR*);
        using Clear = void (*)(RE::TESQuest*, RE::BGSBaseAlias*);

        // The two checked functions.
        struct Helpers {
            Fill fill = nullptr;
            Clear clear = nullptr;
        };

        // Any thread, normally at kDataLoaded: VR is opt-in for orders and schedules, and
        // desktop 1.5.97 for orders, schedules and Background Life. Both
        // functions must match the selected build. A refusal is logged as
        // "<argLogPrefix>_unavailable reason=unsupported_runtime" or "reason=helper_fingerprint".
        static std::optional<Helpers> find(const char* argLogPrefix, bool argAllowVr = false,
            bool argAllowSe = false);

        // Game thread: moves argActor's alias entry of argQuest to the front of its alias list
        // (ExtraAliasInstanceArray) and says whether it moved. The engine looks for an alias package
        // in the order of that list, not by quest priority, so another mod's alias filled earlier
        // would otherwise win (My Home Is Your Home's did, under a lower-priority quest).
        static bool putFirst(RE::Actor& argActor, const RE::TESQuest* argQuest);
    };
}
