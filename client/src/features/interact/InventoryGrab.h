// Inventory grab: inside the inventory, [Inventory] GrabKey drops one of the selected item and puts it in the
// player's hands with the vanilla grab, so an item carried in the pack can be held and shown in the world.
// After the grab everything is vanilla: the player carries, drops or throws it as with any grabbed object.
// SE/AE only. See docs/design/inventory-grab.md.

#pragma once

#include <chrono>
#include <cstdint>
#include <mutex>
#include <string>

namespace chim {
    // Owns the one item on its way from the inventory to the player's hands.
    class InventoryGrab {
    public:
        // Player updates to wait for the dropped item's 3D before giving up and leaving it on the ground.
        static constexpr int MAX_WAIT_UPDATES = 300;
        // Player updates to wait after the 3D appears, so its physics body is in the world before the grab.
        static constexpr int SETTLE_UPDATES = 2;
        // The engine may refuse the first grabs of an item that has just appeared, so the grab is tried again every
        // this many player updates, for at most this long after the first try.
        static constexpr int RETRY_UPDATES = 3;
        static constexpr std::chrono::milliseconds RETRY_TIME{1500};
        // Where the item is dropped: this far in front of the player and this high above the feet, in game units.
        static constexpr float DROP_DISTANCE = 70.0f;
        static constexpr float DROP_HEIGHT = 100.0f;

        static InventoryGrab& get();

        // Input thread, on a GrabKey press. Only queues the work; the game thread checks the inventory is open.
        void onKey();

        // Game thread, after every player update (the game is not paused). Grabs the dropped item once it can.
        void onPlayerUpdate();

    private:
        InventoryGrab() = default;

        // Game thread task of a key press: drops one of the selected item in front of the player, closes the
        // inventory and remembers the dropped reference for onPlayerUpdate.
        void dropSelected();

        // Shows argText as a HUD notification prefixed with "CHIM: ". Game thread.
        static void notify(const std::string& argText);

        // The item waiting to be grabbed. Written by the key task and read by the player update, which the
        // engine may run on different threads, so it is kept under mutex.
        struct Pending {
            RE::ObjectRefHandle ref;
            std::uint64_t       epoch = 0;
            std::string         name;
            int                 waitedUpdates = 0;
            int                 loadedUpdates = 0;
            int                 attempts = 0;
            std::chrono::steady_clock::time_point firstAttempt{};
        };

        std::mutex mutex;
        bool       active = false;
        Pending    pending;
    };
}
