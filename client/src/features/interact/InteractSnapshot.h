// What the free-text Interact view captures on the game thread: the target (crosshair, then the first
// camera-ray hit on scenery within interact.max_range, then the player), the Item and Magic picker rows,
// and the bounded snapshot sent with interact/plan. Nothing here posts, and nothing here changes the game.
// See docs/design/plugin-actions.md, "Free-text plans".

#pragma once

#include "features/interact/InteractExecutors.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Game-thread readers for one Interact opening.
    class InteractSnapshot {
    public:
        static constexpr std::size_t MAX_SNAPSHOT_BYTES = 24 * 1024;
        static constexpr std::size_t MAX_ITEM_ROWS = 300;
        static constexpr std::size_t MAX_MAGIC_ROWS = 200;
        static constexpr std::size_t MAX_LISTED_EFFECTS = 8;

        // The reference one opening acts on, and how the view names it.
        struct Target {
            RE::ObjectRefHandle handle;
            RE::FormID formId = 0;
            std::uint8_t bit = 0;
            std::string label;
            // crosshair, scenery or self, for the log.
            const char* source = "";
        };

        // One stack of the player's inventory as the Item picker shows it.
        struct ItemRow {
            std::string key;
            std::string name;
            std::string detail;
            int count = 0;
            RE::FormID base = 0;
            std::string fingerprint;
            bool quest = false;
        };

        // One known spell, power, highest unlocked shout rank or inventory scroll.
        struct MagicRow {
            std::string key;
            std::string name;
            std::string detail;
            std::string kind;
            RE::FormID spell = 0;
            RE::FormID shout = 0;
            int rank = 0;
        };

        // Game thread. The crosshair reference, else the first loaded non-actor hit within argMaxRange
        // (none when it is 0), else the player.
        static std::optional<Target> choose(int argMaxRange);

        // Game thread. The player's inventory, one row per distinct copy, at most MAX_ITEM_ROWS.
        static std::vector<ItemRow> inventory();

        // Game thread. Known spells and powers, the highest unlocked rank of each known shout, and scrolls carried.
        // The Interact power itself is left out.
        static std::vector<MagicRow> magic();

        // Game thread. The plan snapshot for argTarget, at most MAX_SNAPSHOT_BYTES. argContext receives the
        // dispellable spells and equipment the snapshot listed, so a later step can only name those.
        static nlohmann::json build(RE::TESObjectREFR& argTarget, std::uint8_t argBit, const ItemRow* argItem, const MagicRow* argMagic,
            InteractPlanContext& argContext);

        // The item object the plan request carries for argItem and the chosen amount.
        static nlohmann::json itemJson(const ItemRow& argItem, int argCount);

        // The magic object the plan request carries for argMagic.
        static nlohmann::json magicJson(const MagicRow& argMagic);

        // Plain text the page and the server may show: control bytes and broken UTF-8 dropped, cut at argLimit bytes.
        static std::string plainText(std::string_view argText, std::size_t argLimit);
    };
}
