// Binds one Item NPC (ObjectNpcs) to one exact object reference and checks that the player can address it.
// The binding names the reference and its base by plugin and local ID, or a runtime (FF) reference by its full
// ID. Matching requires that exact reference; another copy is never chosen by base, name or position.
#pragma once

#include <nlohmann/json.hpp>

#include <array>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Plain snapshot of the single world reference aimed at before the paused chat takes focus.
    struct NarratorObjectSelection {
        nlohmann::json binding;
        std::uint32_t reference = 0;
        std::uint32_t base = 0;
        std::uint32_t cell = 0;
        std::array<float, 3> position{};
        std::uint32_t playerCell = 0;
        std::array<float, 3> playerPosition{};
        std::array<float, 3> playerAngle{};
    };

    // Every method reads engine objects, so each one runs on the game's main thread and refuses work
    // elsewhere. Only plain values leave this class; no engine pointer is kept or handed to another thread.
    class NarratorObject {
    public:
        // Runtime FormIDs of the located object, plain data that event callbacks on any thread may compare.
        struct Located {
            std::uint32_t reference = 0;
            std::uint32_t base = 0;
        };

        // Reads the reference under the crosshair as {ref_plugin, ref_id, base_plugin, base_id}. Returns null
        // and sets argReason when there is no usable single object there. An optional opening snapshot
        // additionally requires a loaded, attached world reference and freezes its exact cell and position.
        static nlohmann::json capture(std::string& argReason, NarratorObjectSelection* argSelection = nullptr, bool argRecent = false);

        // capture()'s checks for one given reference instead of the crosshair's.
        static nlohmann::json bind(RE::TESObjectREFR* argReference, std::string& argReason, NarratorObjectSelection* argSelection = nullptr);

        // Named items within argRadius of the player that capture() would accept, nearest first, at most argLimit.
        // Each comes with its opening snapshot, as capture() with a selection gives.
        static std::vector<NarratorObjectSelection> nearby(float argRadius, std::size_t argLimit);

        // Game thread, from the crosshair change event: remembers argReference, when it is an item rather than an
        // actor, as the item last aimed at. capture() with argRecent uses it for a few seconds once the crosshair
        // shows nothing, as while a power is cast or a menu opens.
        static void noteAimed(RE::TESObjectREFR* argReference);

        // Revalidates the same world instance during the paused opening; never adopts another target. argChosen
        // is set for an item the player picked from a list, which need not be the one under the crosshair.
        static bool revalidate(const NarratorObjectSelection& argSelection, bool argChosen = false);

        // Finds the exact bound reference and confirms the player can address it now: it is under the
        // crosshair, held as the one count-1 inventory entry that names it, or revalidated from the current
        // paused chat opening. The caller must not supply a snapshot outside that opening's focus. argName is the
        // Item NPC's name: a carried item is the one count-1 inventory item of the base with that custom name, and a
        // dropped (non-persistent runtime) reference counts only while it still carries it.
        static std::optional<Located> locate(const nlohmann::json& argBinding, const NarratorObjectSelection* argSelection = nullptr,
            std::string_view argName = {});

        // Finds the exact bound reference in this load whether or not the player addresses it: an enabled single
        // object whose 3D is loaded in an attached cell, or one the player holds as the one count-1 inventory entry
        // that names it (argHeld then becomes true). Nothing else with the same base or name is ever adopted.
        // argName works as for locate(); a carried item whose world reference is gone is found with reference 0.
        static std::optional<Located> find(const nlohmann::json& argBinding, bool& argHeld, std::string_view argName = {});

        // The reference and base a binding names, wherever the object is now (placed, picked up or deleted), or
        // nothing when the binding no longer resolves in this load.
        static std::optional<Located> identity(const nlohmann::json& argBinding);
    };
}
