// Drink animation: tells a drink (wine, ale, mead) apart from food and potions, plays the stock
// drink idle on an NPC (one standing, another seated) and ends a drink or toast pose a few seconds
// later, so the actor never stays holding the cup. It also picks the stack DrinkPotion uses when one
// base sits in more than one stack. Every call that reads an actor runs on the game thread.

#pragma once

#include <chrono>
#include <cstdint>
#include <initializer_list>
#include <mutex>
#include <vector>

namespace chim {
    // Stock Skyrim.esm drink idles and the timed ending of a drink pose.
    class DrinkAnimation {
    public:
        // IdleDrinkPotion: a short standing drink that returns to normal on its own.
        static constexpr RE::FormID STANDING_IDLE = 0x000D33B0;
        // ChairDrinkingStart: the seated tankard loop the inns use. It needs the timed ending below.
        static constexpr RE::FormID SEATED_IDLE = 0x00065D07;
        // IdleStop_Loose: the stock IdleStop event that ends the current idle.
        static constexpr RE::FormID STOP_IDLE = 0x0010D9EE;
        // ITMPotionUse: the consumption sound every vanilla and DLC drink uses, while food uses ITMFoodEat.
        static constexpr RE::FormID DRINK_SOUND = 0x000B6435;
        // How long a standing drink or toast pose may last before IdleStop is requested.
        static constexpr auto STANDING_HOLD = std::chrono::seconds(6);
        // How long the seated drink loop runs before IdleStop is requested.
        static constexpr auto SEATED_HOLD = std::chrono::seconds(10);
        // Pending endings are bounded. A full list drops the oldest ending.
        static constexpr std::size_t ENDING_LIMIT = 64;

        // The one DrinkAnimation of the plugin.
        static DrinkAnimation& get();

        // True for food the game consumes as a drink: the drink sound, or a keyword whose EditorID
        // names a drink or alcohol (mods such as CACO tag drinks that way). Potions and poison are not drinks.
        static bool isDrink(const RE::AlchemyItem& argItem);

        // The extra list DrinkPotion should take one item from. nullptr means a plain item, which is
        // used first while the stack has items with no extra data. Otherwise the first extra list.
        static RE::ExtraDataList* pickStack(const RE::InventoryEntryData& argEntry, std::int32_t argCount);

        // Game thread. Requests the seated or the standing drink idle for argActor and schedules its
        // ending. False when the actor cannot play it (scene, combat, no AI process) or PlayIdle refused.
        bool play(RE::Actor& argActor);

        // Game thread. After argHold, requests IdleStop on argActor if its current or last idle is
        // still one of argIdles and nothing else has taken the actor. A reused FormID is not the same actor.
        void endLater(RE::Actor& argActor, std::initializer_list<RE::FormID> argIdles, std::chrono::steady_clock::duration argHold);

        // Game thread, from the player update. Ends the poses that are due. Returns at once when none waits.
        void onPlayerUpdate();

        // Any thread. A load drops every pending ending without touching the actors.
        void clear();

    private:
        struct Ending {
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            bool seated = false;
            std::vector<RE::FormID> idles;
            std::chrono::steady_clock::time_point due{};
        };

        DrinkAnimation() = default;

        // Game thread. Requests IdleStop for one due ending, when the pose is still ours.
        void finish(const Ending& argEnding);

        std::mutex mutex;
        std::vector<Ending> endings;
    };
}
