// Reports what the player and a follower handed each other in one follower inventory exchange, what the
// player gave an NPC in the GiftMenu, what the player sold to and bought from a merchant in the BarterMenu
// or in a confirmed purchase, how
// either one's worn equipment changed during it, and how the player's worn equipment changed in the
// player's own InventoryMenu, as npc.action context events (payload.action items_transferred or
// equipment_changed). The server writes the text and keeps them in the history of the actors and the
// party, so the follower's next reply can mention them.
//
// Follower exchange: only an exchange that ContainerMenuPatch can tie to one loaded, living player
// teammate in NPC mode is followed. Its first transfer, on the engine thread, checks that partner and
// reads both worn sets before the engine moves anything; every later transfer checks the partner again.
// Each give and take is counted as it happens, in order, and never netted, so giving two potions and
// taking one back is two facts. An equip or unequip of the player or the follower counts only when it
// arrives inside one of the window's transfer calls on the same thread (the follower's auto-equip was
// observed there in native run r5, a single sample, not a guarantee). When the menu closes (on the
// engine thread, before any later dialogue request) the worn sets are read again. An actor's equipment
// is reported only when its worn difference is exactly what its in-call receipts imply; otherwise that
// actor's equipment is dropped with one log line while the transfers are still sent. When the
// follower's own change is proven and all of its facts were passed to ContextEvents, background
// vision also reports it (BackgroundVision::onPartnerEquipmentChanged) with the same load and close
// time, so the server stops using the follower's out-of-date look; the player's change never is.
//
// Player InventoryMenu: it opens off the engine thread, where nothing may be read, so the opening only
// starts a window that collects the player's equip receipts. Each must arrive on the engine thread in
// the window's load, name no single instance and alternate in direction per item. At the close (engine
// thread) the worn set is read once, and an item whose receipt count is odd is reported in the
// direction of its last receipt when the worn set confirms it; equip then undo is left out. Anything
// else drops the whole window with one log line.
//
// GiftMenu: the player gives, and the receiver can be any loaded, living NPC. The window needs no patch.
// It collects the items that leave the player while the menu is open, as plain FormIDs, and the receiver
// is resolved and checked once, on the engine thread after the close. Only items that went to that
// receiver are sent. What the NPC then wears is not followed, and neither is a menu where the player
// receives.
//
// BarterMenu: the merchant can be any loaded, living NPC, and the window needs no patch either. It
// collects every item that moves between the player and any container while the menu is open, as plain
// FormIDs. After the close, on the engine thread, the merchant is resolved and checked once, and only
// moves with the merchant or with the merchant container of one of its vendor factions are kept (the
// engine may move sold goods to that container instead of the actor). They are sent as trade facts
// (payload.trade true): the items the player sold (give), the items the player bought (take), and last
// the gold that changed hands, added up to one amount in the direction the player paid or received it.
// A confirmed purchase (ConfirmedTrading) sends the same facts through reportPurchase().
//
// All facts of a window share its close time and are queued in order with the load captured at its
// start; the exchange uses the audience captured at its first transfer, the InventoryMenu the audience
// at its close. Anything unproven fails closed and sends nothing: another runtime, another menu mode
// (loot, pickpocket), a non-follower, an unloaded, reused or stale window, a transfer outside the
// engine's own call, a close off the engine thread or an unreadable worn set.
// Not covered: equipment changed in an exchange before its first transfer, in an exchange with no
// transfer, after a menu closed, or outside these two menus (hotkeys, Favorites); a worn change in the
// InventoryMenu that sent no receipt; a second worn copy of the same item (dual wield), which a
// worn-base comparison cannot see and which drops that actor's equipment. Transfers come first and may
// use all MAX_FACTS_PER_EXCHANGE facts, leaving none for the exchange's equipment.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <mutex>
#include <string>
#include <vector>

namespace chim {
    // Follows follower exchanges and the player's InventoryMenu and sends their facts. Every public
    // method may be called from any thread; engine data is only read on the engine's main thread.
    class ItemEvents {
    public:
        // The server's limits for one fact.
        static constexpr std::size_t  MAX_ITEMS_PER_FACT = 32;
        static constexpr std::int32_t MAX_ITEM_COUNT = 1000000;
        static constexpr std::size_t  MAX_NAME_LENGTH = 128;
        // At most this many facts per window, transfers and equipment together; the rest is dropped
        // with one warning.
        static constexpr std::size_t MAX_FACTS_PER_EXCHANGE = 8;
        // A worn set with more items than this is incomplete and never compared.
        static constexpr std::size_t MAX_WORN_ITEMS = 64;
        // At most this many distinct items are followed per actor and window; more makes that actor's
        // equipment ambiguous.
        static constexpr std::size_t MAX_EQUIP_RECORDS = 32;
        // At most this many item moves are kept per GiftMenu; the rest is dropped with one warning.
        static constexpr std::size_t MAX_GIFT_MOVES = 256;
        // At most this many item moves are kept per BarterMenu; the rest is dropped with one warning.
        static constexpr std::size_t MAX_BARTER_MOVES = 512;
        // The base form of gold coins.
        static constexpr RE::FormID GOLD_FORM_ID = 0xF;

        // The one shared instance.
        static ItemEvents& get();

        // Plugin load only, before game threads run game code: installs the ContainerMenu patches.
        // When they cannot be installed the feature stays off and says so once in the log.
        void install();

        // A menu opened or closed (any thread). Follows ContainerMenu, InventoryMenu, GiftMenu and BarterMenu; a
        // loading screen drops everything.
        void onMenu(const RE::BSFixedString& argMenuName, bool argOpening);

        // An item moved between containers. Only the plain FormIDs and count are used.
        void onContainerChanged(const RE::TESContainerChangedEvent& argEvent);

        // An actor equipped or unequipped an item. Only the actor's FormID and the plain fields are
        // used, and only for the player and the open exchange's partner.
        void onEquip(const RE::TESEquipEvent& argEvent);

        // Game thread. Queues "the player gave argCount argName to argNpc" for an item that changed hands outside any
        // menu, such as a held item the NPC took. Call it only after the item was seen in the NPC's inventory.
        static void reportGiven(RE::Actor& argNpc, RE::FormID argBase, const std::string& argName, std::int32_t argCount);

        // Game thread. Queues the trade facts of a completed confirmed purchase: the player bought argCount
        // of argBase from argNpc and paid argPrice gold. Call it only after the transfer completed.
        static void reportPurchase(RE::Actor& argNpc, RE::FormID argBase, std::int32_t argCount, std::int32_t argPrice);

    private:
        // How far an exchange window got.
        enum class WindowState { None, Waiting, Binding, Bound, Rejected };

        // The worn base items of one actor, sorted; complete is false when they could not all be read.
        // multiWorn lists, sorted, the bases worn as more than one instance.
        struct WornSet {
            bool                    complete = false;
            std::vector<RE::FormID> bases;
            std::vector<RE::FormID> multiWorn;
        };

        // The equip receipts of one item in a window. They strictly alternate in direction, so an odd
        // count is a change in the direction of the last one and an even count an undo.
        struct EquipRecord {
            RE::FormID    base = 0;
            bool          lastEquipped = false;
            std::uint32_t events = 0;
        };

        // The equip receipts of one actor in a window; ambiguous names the first reason they cannot
        // prove anything (static text).
        struct EquipTrail {
            const char*              ambiguous = nullptr;
            std::vector<EquipRecord> records;
        };

        // One proven worn change.
        struct EquipChange {
            RE::FormID base = 0;
            bool       equipped = false;
        };

        // One item in a transfer fact; equal items given one after another are added up.
        struct TransferItem {
            RE::FormID   base = 0;
            std::string  name;
            std::int32_t count = 0;
        };

        // Consecutive transfers in one direction, at most MAX_ITEMS_PER_FACT items: one fact.
        struct TransferBatch {
            bool                      give = true;
            std::vector<TransferItem> items;
        };

        // The ContainerMenu window currently open.
        struct Window {
            WindowState   state = WindowState::None;
            const char*   reason = nullptr;   // why it was rejected; static text
            std::uint64_t token = 0;
            std::uint64_t epoch = 0;          // LoadEpoch::current() when it opened
            std::uint64_t receiptsAtClaim = 0;
            std::uint32_t partnerHandle = 0;  // native handle value; resolved only on the engine thread
            RE::FormID    partnerFormId = 0;
            // Captured at the first transfer: the ready epoch, the audience and both worn sets.
            std::uint64_t              readyEpoch = 0;
            nlohmann::json             party;
            WornSet                    playerBefore;
            WornSet                    partnerBefore;
            std::vector<TransferBatch> batches;
            // Equip receipts from the first transfer on; only those inside the window's calls are followed.
            EquipTrail                 playerEquips;
            EquipTrail                 partnerEquips;
            // Items left out because they have no name the server accepts.
            std::uint32_t              unnamedItems = 0;
            bool                       truncated = false;
            // A trade with a merchant: every fact carries payload.trade true.
            bool                       trade = false;
        };

        // The player's InventoryMenu window currently open.
        struct InventoryWindow {
            bool          open = false;
            std::uint64_t token = 0;
            std::uint64_t epoch = 0;  // LoadEpoch::current() when it opened
            EquipTrail    equips;
        };

        // One item move from the player while a GiftMenu is open, as the event gave it.
        struct GiftMove {
            RE::FormID   receiver = 0;
            RE::FormID   base = 0;
            std::int32_t count = 0;
        };

        // The GiftMenu window currently open.
        struct GiftWindow {
            bool                  open = false;
            std::uint64_t         token = 0;
            std::uint64_t         epoch = 0;           // LoadEpoch::current() when it opened
            std::uint32_t         receiverHandle = 0;  // native handle value; resolved only on the engine thread
            std::vector<GiftMove> moves;
            bool                  truncated = false;
        };

        // One item move between the player and another container while a BarterMenu is open.
        struct BarterMove {
            RE::FormID   other = 0;  // the container on the other side
            RE::FormID   base = 0;
            std::int32_t count = 0;
            bool         give = true;  // true when the item left the player
        };

        // The BarterMenu window currently open.
        struct BarterWindow {
            bool                    open = false;
            std::uint64_t           token = 0;
            std::uint64_t           epoch = 0;           // LoadEpoch::current() when it opened
            std::uint32_t           merchantHandle = 0;  // native handle value; resolved only on the engine thread
            std::vector<BarterMove> moves;
            bool                    truncated = false;
        };

        // The patched transfer call running now, so an item event can be matched to it.
        struct ActiveCall {
            bool          active = false;
            std::uint64_t token = 0;
            std::uint32_t threadId = 0;
        };

        // The handler ContainerMenuPatch calls around each transfer. Never throws into the engine.
        static void onTransferCall(bool argStarting);

        // A ContainerMenu opened (any thread): starts a window from the claimed receipt, waiting for
        // its first transfer, or a rejected one that only marks the menu as open.
        void openWindow();

        // Before a transfer call: on the first call of a waiting window, checks the partner and reads
        // the audience and both worn sets; on every later call checks the partner again. The lock is
        // released for those reads.
        void beginTransferCall();

        // After a transfer call: forgets it.
        void endTransferCall();

        // Engine thread: ends the window, reads both worn sets again and queues its facts.
        void closeWindow();

        // An InventoryMenu opened (any thread): starts a window that only collects receipts.
        void openInventoryWindow();

        // An InventoryMenu closed: on the engine thread reads the player's worn set once and queues the
        // proven changes; anywhere else drops the window.
        void closeInventoryWindow();

        // A GiftMenu opened (any thread): starts a window with the receiver's handle.
        void openGiftWindow();

        // A GiftMenu closed (any thread): ends the window and sends it on the engine thread.
        void closeGiftWindow();

        // Engine thread: checks the receiver of a closed GiftMenu and queues what the player gave it.
        static void sendGift(const GiftWindow& argGift);

        // A BarterMenu opened (any thread): starts a window with the merchant's handle.
        void openBarterWindow();

        // A BarterMenu closed (any thread): ends the window and sends it on the engine thread.
        void closeBarterWindow();

        // Engine thread: checks the merchant of a closed BarterMenu and queues what the player sold and
        // bought there and the gold that changed hands.
        static void sendBarter(const BarterWindow& argBarter);

        // Engine thread: queues argMoves, all with argMerchant, as trade facts of the load argEpoch: sold
        // items, bought items, then the net gold. Returns the number of facts sent; argUnnamed counts the
        // items left out because they have no name.
        static std::size_t queueTrade(RE::Actor& argMerchant, std::uint64_t argToken, std::uint64_t argEpoch, const std::vector<BarterMove>& argMoves,
            std::uint32_t& argUnnamed);

        // Engine thread: the merchant containers of every vendor faction argActor belongs to now.
        static std::vector<RE::FormID> merchantContainers(RE::Actor& argActor);

        // Caller holds stateMutex: rejects the open window, keeping the first reason.
        void rejectLocked(const char* argReason);

        // Adds one transfer of argCount to the last batch of argWindow in its direction,
        // starting a new batch or item at each limit, up to MAX_FACTS_PER_EXCHANGE batches. Once the
        // limit was reached, every later transfer is dropped, so no later one joins an earlier batch.
        // The caller holds stateMutex when argWindow is the shared one.
        static void addTransfer(Window& argWindow, bool argGive, RE::FormID argBase, const std::string& argName, std::int32_t argCount);

        // Follows one receipt of argBase in argTrail, or makes the trail ambiguous when it names an
        // instance, repeats the item's last direction or passes MAX_EQUIP_RECORDS items.
        static void recordEquip(EquipTrail& argTrail, RE::FormID argBase, bool argEquipped, bool argInstance);

        // Returns nullptr and fills argChanges (removed first, then added, each in FormID order) when
        // argTrail proves the change to argAfter: every followed item is worn at argAfter exactly as its
        // last receipt says and never as two instances, and, when argBefore is given, it was worn there
        // as its receipt count implies and every other difference has a receipt. Otherwise returns the
        // first failed check (static text).
        static const char* reconcile(const EquipTrail& argTrail, const WornSet* argBefore, const WornSet& argAfter, std::vector<EquipChange>& argChanges);

        // Engine thread: queues every fact of a closed window, transfers first in order, then equipment.
        static void sendFacts(Window& argWindow, const WornSet& argPlayerAfter, const WornSet& argPartnerAfter);

        // Engine thread: queues the transfer batches of argWindow in order as items_transferred facts of
        // argGametm, counting the sent facts in argSent and the ones past the limit in argDropped.
        static void queueTransfers(const Window& argWindow, std::int64_t argGametm, std::size_t& argSent, std::size_t& argDropped);

        // Engine thread: queues argChanges as equipment_changed facts of at most MAX_ITEMS_PER_FACT
        // items while argSent is below MAX_FACTS_PER_EXCHANGE, counting the facts left out in
        // argDropped and the items without an accepted name in argUnnamed.
        static void queueEquipment(const std::vector<EquipChange>& argChanges, const nlohmann::json& argCharacters, const nlohmann::json& argParty,
            std::uint64_t argEpoch, std::int64_t argGametm, std::size_t& argSent, std::size_t& argDropped, std::uint32_t& argUnnamed);

        // Engine thread: resolves argHandle and returns "verified" when it is argFormId, a loaded, living
        // player teammate other than the player, holding the reference in argOut; else the failed check.
        static const char* verifyPartner(std::uint32_t argHandle, RE::FormID argFormId, RE::NiPointer<RE::TESObjectREFR>& argOut);

        // The same checks for any NPC: neither the FormID nor the follower state is compared.
        static const char* verifyNpc(std::uint32_t argHandle, RE::NiPointer<RE::TESObjectREFR>& argOut);

        // Engine thread: the worn armor, weapons, ammo and torches of argActor, without initialising an
        // inventory that was never loaded (that state is unknown, not "wears nothing").
        static WornSet readWorn(RE::Actor* argActor);

        // Engine thread: true when argBase is a kind readWorn reads (armor, weapon, ammo or torch).
        static bool isWearable(RE::FormID argBase);

        // Engine thread: the item's name as the server accepts it, empty when it has none.
        static std::string itemName(RE::FormID argBase);

        // True on the engine's main thread, the only thread where engine data is read.
        static bool isEngineThread();

        // Guards everything below. Never held while the engine's transfer call runs.
        std::mutex      stateMutex;
        Window          window;
        InventoryWindow inventory;
        GiftWindow      gift;
        BarterWindow    barter;
        ActiveCall      call;
        std::uint64_t   nextToken = 0;
        // Set once by install(), before any game thread runs game code; only read afterwards.
        bool            enabled = false;
    };
}
