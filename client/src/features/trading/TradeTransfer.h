// The only code of confirmed trading that reads inventory stack shapes or moves items. It copies the
// stacks a transfer touches into plain values, decides whether the transfer may start, and runs it
// with the game's own item transfer. A purchase moves one plain unit of the item from the NPC to the
// player, then the price in the player's plain gold to the NPC, and checks the exact result after
// each step. Taking gold moves only that gold from the player to the NPC, once, and does not repair
// it. Any read or move is game thread only.

#pragma once

#include <compare>
#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // One extra-data list of an inventory stack, copied by value so no engine pointer outlives the read.
    struct TradeExtraList {
        // How the list's leveled-item entry was seen: the presence bit, the typed entry and the type
        // walk all agree it is absent or present, or they disagree.
        enum class Leveled : std::uint8_t { ABSENT, PRESENT, INCONSISTENT };

        std::int32_t               count = 0;
        RE::FormID                 ownerId = 0;
        // Extra-data type ids, sorted.
        std::vector<std::uint32_t> types;
        bool                       leveledBit = false;
        // Set only when the typed lookup returned a leveled-item entry.
        std::optional<RE::FormID>  leveledItemId;

        auto operator<=>(const TradeExtraList&) const = default;

        // Classifies the leveled-item entry; any disagreement is INCONSISTENT and refused.
        Leveled leveled() const;
    };

    // One object's stack in one inventory: the total the game reports and every extra-data list.
    struct TradeStack {
        bool                        readable = false;
        // More lists or types than TradeTransfer reads; such a stack is never used.
        bool                        truncated = false;
        std::int32_t                total = 0;
        std::int64_t                listedCount = 0;
        bool                        questObject = false;
        bool                        worn = false;
        bool                        enchanted = false;
        // Owner the inventory entry reports, 0 for none. Unset when the inventory had no entry for
        // the object, which is not the same as unowned.
        std::optional<RE::FormID>   entryOwnerId;
        // Sorted, so equal stacks compare equal.
        std::vector<TradeExtraList> lists;

        bool operator==(const TradeStack&) const = default;

        // Units that carry no extra data.
        std::int64_t plainCount() const { return std::int64_t{total} - listedCount; }
    };

    // The four stacks a purchase touches, read at one moment.
    struct TradeStacks {
        TradeStack playerItem;
        TradeStack npcItem;
        TradeStack playerGold;
        TradeStack npcGold;

        bool operator==(const TradeStacks&) const = default;
    };

    // The engine objects of one purchase. Valid only inside the game-thread call that resolved them.
    struct TradeParties {
        RE::PlayerCharacter* player = nullptr;
        RE::Actor*           npc = nullptr;
        RE::TESBoundObject*  item = nullptr;
        RE::TESBoundObject*  gold = nullptr;
    };

    // Reads and moves the stacks of one purchase, and moves confirmed gold from the player to the NPC.
    class TradeTransfer {
    public:
        // Gold is read from the inventory by its form; Actor::GetGoldAmount crashes on 1.6.1170.
        static constexpr RE::FormID   GOLD_FORM_ID = 0xF;
        static constexpr std::int32_t ITEM_COUNT = 1;
        // Bounds of what a stack may hold and how much of it is read.
        static constexpr std::int64_t MAX_STACK_TOTAL = 1000000;
        static constexpr std::size_t  MAX_EXTRA_LISTS = 16;
        static constexpr std::size_t  MAX_EXTRA_TYPES = 32;

        // Why a confirmed transfer may not start; NONE when it may.
        enum class Refusal : std::uint8_t { NONE, NO_FUNDS, ITEM_NOT_PLAIN, PLAYER_ITEM_NOT_PLAIN, GOLD_NOT_PLAIN, TOO_MUCH };

        // How a confirmed transfer ended. COMPLETED moved exactly what was confirmed. REFUSED moved
        // nothing. UNDONE is a purchase whose item went back exactly after no gold moved. BLOCKED means
        // a move was attempted and the result was partial or could not be proven safe.
        enum class Result : std::uint8_t { COMPLETED, REFUSED, UNDONE, BLOCKED };

        // The gold form, or null when the loaded data does not hold the expected one.
        static RE::TESBoundObject* goldForm();

        // Game thread. The filtered stack read a purchase uses, for one object in one container.
        static TradeStack captureOne(RE::TESObjectREFR* argOwner, RE::TESBoundObject* argObject);

        // True when argCount plain units can leave argStack. A purchase uses this rule for the item.
        static bool canGivePlain(const TradeStack& argStack, std::int32_t argCount);

        // True when argStack can take argCount new plain units and stay inside the read limit.
        static bool canReceivePlain(const TradeStack& argStack, std::int32_t argCount);

        // True when argAfter is argBefore with only argDelta plain units added or removed.
        static bool plainMoveExact(const TradeStack& argBefore, const TradeStack& argAfter, std::int64_t argDelta);

        // Reads the four stacks of argParties.
        static TradeStacks capture(const TradeParties& argParties);

        // Whether a purchase of one unit for argPrice may start from argStacks.
        static Refusal check(const TradeStacks& argStacks, std::int32_t argPrice);

        // Runs a purchase whose check() passed on argBefore, the stacks the player confirmed.
        // argSameParties must re-resolve the participants and the session and answer true only while
        // they are unchanged and may still trade; it is asked before and after each engine call.
        // UNDONE and BLOCKED must stop every later purchase; REFUSED moved nothing.
        static Result buy(const TradeParties& argParties, const TradeStacks& argBefore, std::int32_t argPrice,
            const std::function<bool()>& argSameParties);

        // Whether argAmount of argPlayerGold may move onto argNpcGold. Both stacks are already captured.
        // A non-positive amount, or one that would carry the NPC past the read limit, is TOO_MUCH.
        static Refusal checkGold(const TradeStack& argPlayerGold, const TradeStack& argNpcGold, std::int32_t argAmount);

        // Game thread. Moves argAmount gold from the player to the NPC when the two stacks are still
        // exactly the confirmed snapshots. argSameParties re-resolves the parties and answers true only
        // while they are unchanged; it is asked before the stacks are read, again immediately before the
        // transfer, and once after. One store into the NPC; it is never repeated, reversed or topped up.
        // COMPLETED requires the plain loss and the same plain gain. REFUSED moved nothing. BLOCKED means
        // the result was partial or could not be proven.
        static Result takeGold(RE::PlayerCharacter* argPlayer, RE::Actor* argNpc, RE::TESBoundObject* argGold, const TradeStack& argPlayerGold,
            const TradeStack& argNpcGold, std::int32_t argAmount, const std::function<bool()>& argSameParties);

        // Short text of four stacks for the log.
        static std::string describe(const TradeStacks& argStacks);

        // Short text of the two gold stacks of a gold request for the log.
        static std::string describeGold(const TradeStack& argPlayerGold, const TradeStack& argNpcGold);
    };
}
