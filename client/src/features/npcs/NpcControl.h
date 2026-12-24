// Who may move an NPC: CHIM or a plugin. Three CHIM systems move NPCs with AI packages: companion orders, Background
// Life driving and schedule tasks. CHIM_API.ReleaseActor hands an NPC to a plugin (for example an animation
// framework) for a scene: this class ends what those three systems hold on it, in that order, and each of them asks
// isReleased() before it takes the NPC again. CHIM_API.ResumeActor, or a game load, gives the NPC back to CHIM.
// This is the one owner of that decision; no system releases or takes an NPC for a plugin on its own.

#pragma once

#include <cstddef>
#include <cstdint>
#include <mutex>
#include <string>
#include <vector>

namespace chim {
    // The one NPC control owner of the plugin. Public methods are safe from any thread.
    class NpcControl {
    public:
        static constexpr std::size_t MAX_RELEASED = 64;
        static constexpr std::size_t MAX_SCOPE_ID_BYTES = 64;

        // Returns the shared instance. It lives for the whole process.
        static NpcControl& get();

        // Releases argActor to the plugin that owns argScopeId in the ready load, then ends its companion order,
        // Background Life slot and schedule task on the game thread. True when released, also when the same scope
        // already holds it. False for the player, a scope or actor held by another release, no ready load or a full list.
        bool release(RE::Actor* argActor, const std::string& argScopeId);

        // Gives the NPC of argScopeId back to CHIM. True when one was released.
        bool resume(const std::string& argScopeId);

        // True while a plugin holds argActorId in the ready load. Companion orders, Background Life and schedule
        // tasks refuse to take such an NPC.
        bool isReleased(std::uint32_t argActorId);

    private:
        // One NPC a plugin holds.
        struct Release {
            std::uint32_t actorId = 0;
            std::string   scopeId;
            std::uint64_t epoch = 0;
        };

        NpcControl() = default;

        // Game thread: ends what CHIM holds on argActorId, in the documented order.
        static void letGo(std::uint32_t argActorId, std::uint64_t argEpoch);

        std::mutex           mutex;
        std::vector<Release> released;
    };
}
