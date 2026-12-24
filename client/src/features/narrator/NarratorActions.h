// Typed narrator actions: on a private narrator reply to the player, a server that reports narrator_actions may
// publish one narrator.action: narrator_spawn_item (a few common vanilla items), narrator_give_gold (a capped amount)
// or narrator_teleport (to a place whose map marker the player discovered). They replace the main Cheat Mode console
// uses with typed, bounded actions. A server that also reports narrator_npc_actions may publish narrator_teleport_npc
// (one registered NPC to the player's side) or narrator_spawn_npc (a character the Create Character generator drafted,
// placed through the Create Character placement after the server imports it). See docs/design/narrator-actions.md.
//
// The plugin offers them on the narrator checkpoint generate that answers the player's own line (no trigger, book,
// summary, Smart Wait or commentary) and remembers that operation. An action is accepted only for that
// operation, on the same load and connection, for an offered name, once. It waits until the narrator's reply of that
// operation has been played and the screen is free, then shows the exact effect in the CHIM confirmation
// (Allow / Cancel), or the game's message box when the dialog cannot own the screen. Only Allow runs it, after the
// form, count, amount or marker is checked again. Cancel, a new narrator or NPC line, push-to-talk, a cancelled
// reply, a load or no answer in time runs nothing and asks for no reply. The server hears the outcome through the
// shared action receipts: applied (item_spawned, gold_given, teleported, npc_teleported, npc_spawned), refused
// (binding_mismatch, form_invalid, count_invalid, amount_invalid, marker_unavailable, marker_undiscovered, combat,
// confirm_unavailable, npc_invalid, npc_unavailable, npc_not_registered, npc_dead, npc_protected, npc_in_combat,
// npc_in_scene, npc_sleeping, npc_other_worldspace, in_scene, place_unavailable, place_forbidden and the server's
// spawn refusals), cancelled (player_cancel, new_line, push_to_talk, reply_cancelled, superseded, expired, interrupted)
// or failed (apply_failed, place_failed). Nothing is saved.
//
// The in-game distro assistant reuses the first three actions through runForAssistant(): its answer may carry one
// result of the same shape, which runs as the answer is presented, with no confirmation and no receipt. The checks
// against the game (form, marker discovered, combat) are the same.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <array>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Offers the typed narrator actions on a narrator reply and runs the one published for it once the player allowed it.
    class NarratorActions {
    public:
        // Health capability, generate field, queue message type and result kind.
        static constexpr auto CAPABILITY = "narrator_actions";
        static constexpr auto MESSAGE_TYPE = "narrator.action";
        static constexpr auto SPAWN_ITEM = "narrator_spawn_item";
        static constexpr auto GIVE_GOLD = "narrator_give_gold";
        static constexpr auto TELEPORT = "narrator_teleport";
        static constexpr auto TELEPORT_NPC = "narrator_teleport_npc";
        static constexpr auto SPAWN_NPC = "narrator_spawn_npc";
        static constexpr std::array<std::string_view, 5> ACTIONS{SPAWN_ITEM, GIVE_GOLD, TELEPORT, TELEPORT_NPC, SPAWN_NPC};
        // Hard limits, the same as the server's.
        static constexpr std::int32_t MAX_COUNT = 100;
        static constexpr std::int32_t MAX_AMOUNT = 10000;
        // The checkpoint route and its action that places an allowed narrator_spawn_npc.
        static constexpr auto SPAWN_PATH = "/api/v1/narrator/checkpoint";
        static constexpr auto SPAWN_ROUTE_ACTION = "spawn_npc";
        // How long an accepted action may wait for its reply to play and the screen to be free, and how long a shown
        // question waits for its answer.
        static constexpr auto SHOW_WAIT = std::chrono::seconds(90);
        static constexpr auto ANSWER_WAIT = std::chrono::seconds(60);
        // Message box buttons, in order. Cancel comes first so the resting choice runs nothing.
        static constexpr std::int32_t BOX_CANCEL = 0;
        static constexpr std::int32_t BOX_ALLOW = 1;

        // The one NarratorActions of the plugin.
        static NarratorActions& get();

        // Any thread: records the offer of the narrator reply generate argOperationId and returns the list to send,
        // or null when the connection does not report narrator_actions. The two NPC actions are in it only while the
        // connection also reports narrator_npc_actions. A newer offer replaces an older one, and a question of another
        // operation still waiting is cancelled (new_line).
        nlohmann::json offer(const LoadSession& argSession, const std::string& argOperationId);

        // Any thread: the narrator reply of argOperationId finished playing; its action may now be shown.
        void noteReplyPlayed(const std::string& argOperationId);

        // Any thread: the narrator reply of argOperationId will not be played (cancelled, refused, unavailable).
        // Its offer ends and a waiting action is cancelled (reply_cancelled).
        void noteReplyDropped(const std::string& argOperationId);

        // Any thread: a narrator turn was cancelled or replaced (Cancel Reply, a new turn, a target switch, a cell
        // change). Ends the offer and cancels a waiting action with argReason.
        void noteNarratorCancel(const char* argReason);

        // Any thread: an NPC direct line, the player's reply cancel or push-to-talk. Ends the offer and cancels a
        // waiting action with argReason (new_line, player_cancel or push_to_talk).
        void noteDirectLine(const char* argReason);

        // Any thread, from the socket observer: fetches a narrator.action message and hands it to onMessage().
        static void onMessageAvailable(const nlohmann::json& argFrame);

        // API worker: one fetched narrator.action payload of the game ready at argOriginEpoch.
        void onMessage(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload);

        // Game thread, after each player update: shows a waiting question once its reply played and the screen is
        // free, and drops one that waited too long or lost its dialog. Returns at once when none waits.
        void onPlayerUpdate();

        // Any thread: a load or a new game drops the offer and a waiting question. Nothing is run or reported.
        void clear();

        // Any thread: the message box's button index. Moved to the game thread before it acts.
        void queueBoxAnswer(std::uint64_t argToken, std::uint64_t argEpoch, std::int32_t argButton);

        // Game thread: runs one assistant answer's action result for argSession at once, without asking and without a
        // receipt. A malformed result, an NPC action or a game that changed runs nothing and tells the player.
        static void runForAssistant(const LoadSession& argSession, const nlohmann::json& argResult);

        // The question shown to the player: the narrator's name, then the exact effect.
        static std::string question(const std::string& argNarratorName, const std::string& argEffect);

    private:
        using Clock = std::chrono::steady_clock;

        // The generate that offered the actions.
        struct Offer {
            LoadSession session;
            std::string operationId;
            std::uint64_t connection = 0;
            bool replyPlayed = false;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // A checked action, as published. An NPC move keeps the actor's plugin in basePlugin ("" for a runtime FF
        // actor) and its refid in baseId; a spawn keeps the drafted character's description.
        struct Effect {
            std::string action;
            std::string basePlugin;
            std::string baseId;
            std::string location;
            std::string markerPlugin;
            std::string markerId;
            std::string name;
            std::int32_t count = 0;
            std::int32_t amount = 0;
            std::int64_t characterId = 0;
            std::string occupation;
            std::string race;
            std::string sex;
            std::string idea;
        };

        // An accepted action waiting for the player's answer.
        struct Confirmation {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string operationId;
            std::string narratorName;
            Effect effect;
            std::optional<ActionReceipt> receipt;
            std::uint64_t token = 0;
            bool shown = false;
            bool inDialog = false;
            bool chatNoticeSent = false;
            Clock::time_point showBy{};
            Clock::time_point answerBy{};
        };

        NarratorActions() = default;

        // The checked effect of a payload's result, or nothing with argReason set to the refusal code.
        static std::optional<Effect> parse(const nlohmann::json& argResult, const char*& argReason);

        // What the player is asked: "give you 3 × Potion of Healing", "give you 250 gold", "move you to Whiterun",
        // "bring Lydia to your side", "bring a new character near you: ...".
        static std::string describe(const Effect& argEffect);

        // ConfirmationView's answer, on the game thread.
        static void onViewAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted);

        // Game thread: ends the question of argToken. Runs the action only when argRun is true and the question is
        // still the current one of the game being played; otherwise reports cancelled (player_cancel).
        void finish(std::uint64_t argToken, std::uint64_t argEpoch, bool argRun);

        // Any thread: ends the waiting question, if any, without running it. Posts argOutcome / argReason when the
        // server asked for a receipt and closes its dialog on the game thread. argToken 0 ends whichever waits;
        // a non-empty argOperation ends it only when it belongs to that operation.
        void drop(ActionReceipts::Outcome argOutcome, const char* argReason, std::uint64_t argToken = 0, const std::string& argOperation = {});

        // Game thread: checks the effect again and applies it to the player. Reports the outcome.
        static void run(const Confirmation& argConfirmation);

        // Game thread: moves the published NPC next to argPlayer when every safety rule still holds; else refuses
        // with the rule's reason. Reports the outcome.
        static void moveNpc(const Confirmation& argConfirmation, RE::PlayerCharacter& argPlayer);

        // Game thread: when the player's place allows it, grants Create Character one spawn ticket and asks the server
        // to place the drafted character. The server's answer, on an API worker, reports the outcome.
        static void spawnNpc(const Confirmation& argConfirmation, RE::PlayerCharacter& argPlayer);

        // Game thread: shows argText in ConfirmationView, else in the game's message box. False when neither could
        // be shown. argInDialog tells which one asks.
        static bool ask(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argText, bool& argInDialog);

        std::mutex mutex;
        std::optional<Offer> capturedOffer;
        std::optional<Confirmation> confirmation;
        std::uint64_t nextToken = 0;
    };
}
