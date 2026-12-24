// Game calls of Background Life's real economy. "bgl.merchant.get" finds an NPC's vendor faction and
// reads what its merchant container holds, so the server can offer real goods at real prices.
// "bgl.merchant.list" lists every merchant the game knows, loaded or not, with where it lives, so the
// server can keep a catalog of who sells where.
// "bgl.transfer" carries out one deal the server already decided and priced: a wage, a sale to the
// market or to a merchant, a purchase from a merchant, or a work shift's output (an item made from nothing,
// with or without a pay). It moves the item first and the gold second, reads every stack it touches before
// and after each step, and undoes the item when no gold moved.
// "bgl.item.find" finds the plain items a shift may produce by display name, so the server can turn a
// name typed in its UI into an item reference.
// Game thread only. The design is in docs/design/bgl-economy.md.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>

namespace chim {
    // Registers and answers bgl.merchant.get, bgl.merchant.list, bgl.transfer and bgl.item.find.
    class BglEconomyRpc {
    public:
        static constexpr auto MERCHANT_METHOD = "bgl.merchant.get";
        static constexpr auto TRANSFER_METHOD = "bgl.transfer";
        static constexpr auto LIST_METHOD = "bgl.merchant.list";
        static constexpr auto ITEM_FIND_METHOD = "bgl.item.find";
        // Items one bgl.item.find answer lists when the call names no limit, the most it may ask for, and the
        // longest name it accepts.
        static constexpr std::size_t DEFAULT_ITEM_FIND_LIMIT = 5;
        static constexpr std::size_t MAX_ITEM_FIND_LIMIT = 20;
        static constexpr std::size_t MAX_ITEM_FIND_NAME = 255;
        // Merchants one bgl.merchant.list answer lists when the call names no limit, and the most it may ask for.
        static constexpr std::size_t DEFAULT_LIST_LIMIT = 300;
        static constexpr std::size_t MAX_LIST_LIMIT = 500;
        // Most stacks of a merchant container one answer lists.
        static constexpr std::size_t MERCHANT_ITEM_LIMIT = 200;
        // Most units of one item and most gold one transfer moves or makes.
        static constexpr std::int32_t MAX_ITEM_COUNT = 50;
        static constexpr std::int32_t MAX_GOLD = 10000;
        // Rolling budget of one load: at most this many new transfers, moving or making at most this much gold in
        // all, within WINDOW. A call past it answers busy and changes nothing; the server asks again later.
        static constexpr auto WINDOW = std::chrono::seconds(60);
        static constexpr std::size_t MAX_TRANSFERS_PER_WINDOW = 30;
        static constexpr std::int64_t MAX_GOLD_PER_WINDOW = 30000;
        // Transfers remembered by id, so a repeated call answers the first outcome instead of moving twice.
        static constexpr std::size_t REMEMBERED_TRANSFERS = 256;
        static constexpr std::size_t MAX_TRANSFER_ID = 64;

        // Registers the methods with RpcDispatcher. Called once from the plugin entry point.
        static void install();

        // The vendor faction an actor belongs to now that has a merchant container and opens at some hour, or
        // null. A faction change of the save overrides the base record's rank; a negative rank means not a member.
        // A vendor whose start and end hours are equal never opens: vanilla WhiterunBanneredMareFaction is 0-0 and
        // points at Belethor's chest. Vendors that are always open use 0-24. The one definition of a merchant for
        // bgl.merchant.list, bgl.merchant.get, bgl.transfer and the merchant fact of bgl.nearby.get.
        static RE::TESFaction* vendorFactionOf(RE::Actor& argActor);

    private:
        // params {actor}: answers the vendor faction, its hours and flags, and the container's items and
        // gold. Errors: bad_params, actor_not_found, not_a_merchant.
        static RpcOutcome getMerchant(const nlohmann::json& argParams);

        // params {limit?, offset?}: every actor reference the game holds whose vendor faction has a merchant
        // container, ordered by FormID, one page at a time. Errors: bad_params.
        static RpcOutcome listMerchants(const nlohmann::json& argParams);

        // params {transfer_id, actor, merchant?, give?, take?, produce?, gold, playthrough_id, session_id}: see
        // docs/design/bgl-economy.md for the accepted shapes and the error codes. The load must be the one played.
        static RpcOutcome transfer(const nlohmann::json& argParams);

        // params {name, limit?}: the items a work shift may produce (isProducible in the .cpp) whose display
        // name equals the asked one, ignoring ASCII case and outer spaces, ordered by FormID. Errors: bad_params.
        static RpcOutcome findItems(const nlohmann::json& argParams);
    };
}
