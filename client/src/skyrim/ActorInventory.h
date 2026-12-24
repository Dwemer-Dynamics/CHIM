// Reads what an actor carries into plain data that can leave the game thread. Any feature that needs
// an inventory uses it (a server call today, a regular sync later); it knows nothing about how the
// result is sent.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <string>
#include <vector>

namespace chim {
    // One stack of objects in the inventory.
    struct InventoryItem {
        RE::FormID   formId = 0;
        // File that owns the object; empty for objects created while the game runs (FF).
        std::string  plugin;
        std::string  name;
        // Record type as the game names it, such as WEAP, ARMO or ALCH.
        std::string  type;
        std::int32_t count = 0;
        bool         equipped = false;
        std::int32_t value = 0;
        float        weight = 0.0f;
    };

    // The inventory at the moment it was read. Gold is kept apart from the items.
    struct InventorySnapshot {
        std::vector<InventoryItem> items;
        std::int32_t               gold = 0;
        // True when the actor carried more stacks than the limit and the rest were left out.
        bool                       truncated = false;
    };

    // The named-stack read used by a check-inventory detail. snapshot is the retained list.
    // goldKnown is true only when snapshot.gold is every gold stack in the container and that sum
    // fits in a non-negative 32-bit integer. A cut list can still know its gold.
    struct InventoryObservationRead {
        InventorySnapshot snapshot;
        bool              goldKnown = false;
    };

    // Reads actor inventories.
    class ActorInventory {
    public:
        // Enough for any normal NPC; a merchant's chest-sized inventory is cut here.
        static constexpr std::size_t DEFAULT_LIMIT = 500;

        // Reads the inventory of an actor or a container (such as a merchant's chest), at most argLimit
        // stacks. Call on the game's main thread: it walks engine containers. A null reference gives an
        // empty snapshot. Stops once argLimit stacks are stored, in container order, so gold and worn
        // stacks later in that order can be missed.
        static InventorySnapshot read(RE::TESObjectREFR* argActor, std::size_t argLimit = DEFAULT_LIMIT);

        // Game thread. Walks the whole container once. Counts every gold stack, then keeps at most
        // argLimit stacks that have a name: equipped first, then by name and form. Empty names are left
        // out and do not take a slot. Does not change the stacks read() returns.
        static InventoryObservationRead readNamedStacks(RE::Actor* argActor, std::size_t argLimit = DEFAULT_LIMIT);

        // Turns a snapshot into the JSON sent to the server: items, gold and truncated. Safe from any
        // thread, because the snapshot holds no game objects.
        static nlohmann::json toJson(const InventorySnapshot& argSnapshot);
    };
}
