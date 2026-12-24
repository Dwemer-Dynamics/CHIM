// Background Life drive mode on the game side: the Background Life slots of CHIM.esp, through which the
// server sends an NPC to a place (Travel) and keeps it there (Stay). Each slot is one quest whose alias
// 0 holds the NPC and carries the slot's Travel and Stay packages, and whose alias 1 holds the target
// reference; the slot's mode global decides which package may run. Clearing the slot gives the NPC
// back to its own AI at once. Companion orders win: an NPC that gets an order leaves its slot first.
// Everything runs on the game thread. See docs/design/bgl-drive.md.

#pragma once

#include "features/bgl/BglAssignmentScope.h"
#include "features/rpc/RpcDispatcher.h"
#include "skyrim/QuestAliasHelpers.h"

#include <nlohmann/json.hpp>

#include <array>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Owns Background Life slots and answers their ordinary and dialogue-bound RPCs.
    class BglDrive {
    public:
        static constexpr auto DRIVE_METHOD = "bgl.drive";
        static constexpr auto DRIVE_FOR_DIALOGUE_METHOD = "bgl.drive.for_dialogue";
        static constexpr auto RELEASE_METHOD = "bgl.release";
        static constexpr auto RELEASE_FOR_DIALOGUE_METHOD = "bgl.release.for_dialogue";
        static constexpr auto LIST_METHOD = "bgl.drive.list";
        static constexpr auto ARRIVE_METHOD = "bgl.arrive";
        static constexpr auto PLUGIN = "CHIM.esp";
        // The slots of CHIM.esp: slot n (from 1) starts at FIRST_ID + BLOCK * (n - 1), with its mode
        // global, quest, Travel, Stay, Sleep and Eat packages in that order (plugin/build_companion_orders.py).
        // A CHIM.esp generated before Sleep and Eat has only the first four; its slots drive travel and stay.
        static constexpr std::size_t SLOTS = 10;
        static constexpr RE::FormID FIRST_ID = 0x81B;
        static constexpr RE::FormID BLOCK = 8;

        // The value of a slot's mode global, which selects the package that may run.
        enum class Mode : std::uint8_t { NONE = 0, TRAVEL = 1, STAY = 2, SLEEP = 3, EAT = 4 };

        // The save holds the quests. The co-save remembers which slots must yield to other packages.
        static constexpr std::uint32_t AUTO_RECORD = 'BGAD';
        std::uint32_t automaticSlots = 0;

        // The one instance for the process.
        static BglDrive& get();

        // Registers the game calls. Called once from the plugin entry point.
        static void installRpc();

        // kDataLoaded, game thread, once: checks every slot's records and the alias helpers. Slots that
        // fail are not used; true when at least one slot can be used.
        bool install();

        // True once this client has qualified Background Life slots. Read on the game thread.
        bool readyForDialogue() const { return available; }

        // Game thread: a load or new game replaced the world; each slot quest is asked to start now.
        void onGameStarted();

        // Game thread: true when argQuest is one of the Background Life quests, so the companion
        // orders do not count its alias as another system's.
        bool ownsQuest(const RE::TESQuest* argQuest) const;

        // Game thread: empties the slot that holds argActor, if any, and gives it back to its own AI.
        // argReason is logged. True when a slot held it.
        bool releaseFor(RE::Actor& argActor, const char* argReason);

        // Game thread, from go_through: walks argActor to argTarget with a travel slot the server does not know of, after
        // ending the companion order or schedule task it held. A player follower is set to wait meanwhile, so it is not
        // pulled along when the player leaves. Returns nullptr, or why not: no_free_slot or helper_unavailable.
        // bgl.drive.list leaves the slot out and bgl.drive is refused with has_order while it lasts. Any companion
        // order, dialogue travel, reset or releaseFor() ends it.
        const char* startLocal(RE::Actor& argActor, RE::TESObjectREFR& argTarget);

        // Game thread: the local slot's actor arrived and now stays around the target.
        void settleLocal(RE::Actor& argActor);

        // Game thread: true while a local slot holds argActor. Keeps that slot's packages first.
        bool keepLocal(RE::Actor& argActor);

        // Game thread: empties argActor's slot only when it is a local one.
        void releaseLocal(RE::Actor& argActor, const char* argReason);

        // Schedules may interrupt autonomous travel, never a player or dialogue assignment.
        void yieldAutomatic(RE::Actor& argActor);

        // Game thread, from the reset key: empties argActor's slot, if any, and refuses bgl.drive for it
        // (player_released) until the server answers with bgl.release, so a drive the server decided
        // before the reset cannot take the NPC again. bgl.drive.list reports these actors under
        // player_released. True when a slot held it.
        bool releaseByPlayer(RE::Actor& argActor);

        // Game thread. BglAssignmentScope::checkLoad against the load being played: that load, or nothing with
        // argFailure set to scope_required, bad_params or session_mismatch. Every Background Life write
        // (bgl.drive, bgl.release, bgl.arrive, bgl.transfer) calls it before it changes anything.
        static std::optional<LoadSession> requireLoad(const nlohmann::json& argParams, RpcOutcome& argFailure);

        // Creation uses the same destination validation and travel slots as Background Life.
        static RE::TESObjectREFR* creationMarker(const nlohmann::json& location);
        static RpcOutcome drive(const nlohmann::json& argParams);

    private:
        // One slot's records, found and checked by install().
        struct Slot {
            std::uint32_t number = 0;
            RE::TESGlobal* mode = nullptr;
            RE::TESQuest* quest = nullptr;
            RE::BGSRefAlias* actorAlias = nullptr;
            RE::BGSRefAlias* targetAlias = nullptr;
            RE::TESPackage* travel = nullptr;
            RE::TESPackage* stay = nullptr;
            // Null when this CHIM.esp has no Sleep or Eat package (generated before them).
            RE::TESPackage* sleep = nullptr;
            RE::TESPackage* eat = nullptr;
            bool startRequested = false;
            std::string dialogueRequestId;
            // Taken by startLocal(): the plugin's own, unknown to the server.
            bool local = false;
            // startLocal() set WaitingForPlayer on this follower; clear() takes it back.
            bool followerHeld = false;
            // Set only by a scoped ordinary drive, and dropped on clear, reset, release, replacement or load.
            std::optional<BglAssignmentScope::Evidence> assignment;

            // True once install() accepted the slot.
            bool usable() const { return quest != nullptr; }
        };

        // Game thread. params: actor, mode ("travel", "stay", "sleep" or "eat"), target ({location} or
        // {reference}), and the playthrough_id and session_id of the load being played (scope_required when
        // missing, session_mismatch for another one). An optional assignment_id names one assignment of that
        // load. Sleep and eat are refused with mode_unavailable when CHIM.esp lacks their packages. Every
        // outcome is sent only on the same connection and load. A call with an assignment returns
        // dialogue_owned and leaves a slot that still has a dialogue request unchanged.

        // Applies the normal drive. A dialogue owner is recorded when supplied. A ready assignment is stored
        // only after the slot accepts that actor, mode and target, and only when that slot has no dialogue
        // request. An unscoped drive clears any previous assignment and any dialogue request on its slot.
        static RpcOutcome assignDrive(const nlohmann::json& argParams, std::string argDialogueRequestId,
            const BglAssignmentScope::Identity* argAssignment);

        // Game thread. params: actor, playthrough_id and session_id (as for drive). Answers {released,
        // player_release_cleared}; the second is true when the call cleared a reset key mark, so bgl.drive
        // accepts the actor again.
        static RpcOutcome release(const nlohmann::json& argParams);

        // Releases only the exact actor's travel slot still owned by the original dialogue request.
        static RpcOutcome releaseForDialogue(const nlohmann::json& argParams);

        // Game thread. Answers {slots: [{slot, actor_rid, mode, target_rid}], player_released: [rid]}: the
        // slots in use, and the actors the reset key marked. Optional playthrough_id, session_id and
        // request_id ask for a load-scoped snapshot; assignment_id is added only when that slot's stored
        // assignment still has the same actor, mode and target. Before any alias reorder, the list drops
        // that assignment when the actor is dead, disabled, deleted, commanded, a player teammate (unless a dialogue
        // request owns the slot) or holding an order, or when the stored actor, mode or target changed, and it leaves the alias
        // order alone in those actor states. A return-home dialogue request id stays on the slot.
        static RpcOutcome list(const nlohmann::json& argParams);

        // Game thread. params: actor, target, playthrough_id and session_id (as for drive). Moves a travelling actor that is away from the
        // player to its slot's target at once, for a travel the engine did not finish while time passed (a
        // wait, a sleep, fast travel). Answers {moved: true, target_rid}. Refusals: not_travelling,
        // target_differs (not the slot's target), actor_loaded or target_loaded (the player could see it).
        static RpcOutcome arrive(const nlohmann::json& argParams);

        // Checks the records of one slot and fills argSlot when they are exactly the generated ones. The
        // Sleep and Eat packages are optional together: absent, the slot drives travel and stay only.
        bool qualify(Slot& argSlot, std::uint32_t argNumber, const RE::TESFile& argFile);

        // The slot whose actor alias holds argActor, or nullptr.
        Slot* slotOf(RE::Actor& argActor);

        // The first running slot with both aliases empty and the mode off, or nullptr. The first such
        // quest that is not running yet is asked to start; argStarting is then set.
        Slot* freeSlot(bool& argStarting);

        // Starts the quest once per world; true while it runs and its aliases can be used.
        bool ensureRunning(Slot& argSlot);

        // The reference alias argId of argSlot holds now, or an empty handle.
        static RE::ObjectRefHandle binding(const Slot& argSlot, std::uint32_t argId);

        // Ends the companion order and the schedule task argActor holds, for a movement agreed in conversation.
        static void endOtherOrders(RE::Actor& argActor);

        // Fills a slot's two aliases and reads each fill back; a mismatch empties the slot and returns false. argKept is
        // true when the slot already holds argActor.
        bool fill(Slot& argSlot, RE::Actor& argActor, RE::TESObjectREFR& argTarget, bool argKept);

        // Gives a follower startLocal() held back to its follower system. Forgets the local mark.
        static void endLocal(Slot& argSlot, RE::Actor* argActor);

        // Mode off, both aliases emptied, and the actor's AI asked to choose again.
        void clear(Slot& argSlot, const char* argReason);

        // The most actors the reset key may mark before the oldest mark is dropped.
        static constexpr std::size_t PLAYER_RELEASED_MAX = 32;

        std::array<Slot, SLOTS> slots{};
        QuestAliasHelpers::Helpers helpers{};
        // Actors the player reset, oldest first, until bgl.release or a new world clears them. Game thread only.
        std::vector<RE::FormID> playerReleased;
        bool available = false;
        // True when every usable slot has its Sleep and Eat packages.
        bool sleepAndEat = false;
    };
}
