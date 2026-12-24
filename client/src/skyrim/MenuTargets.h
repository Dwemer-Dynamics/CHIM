// Who the gift and barter menus are open with. The pinned CommonLib reads the wrong variable for both.
// A handle is a plain value that stays set after the menu closes, so any thread may read it; resolving
// it to a reference is up to the caller.

#pragma once

namespace chim {
    // Reads the engine's menu target handles.
    class MenuTargets {
    public:
        // Handle of the actor receiving the gift in GiftMenu: the NPC when the player gives.
        static RE::RefHandle giftReceiver();

        // Handle of the merchant in BarterMenu.
        static RE::RefHandle barterTarget();
    };
}
