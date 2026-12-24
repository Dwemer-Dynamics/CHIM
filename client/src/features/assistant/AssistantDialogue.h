// The in-game distro assistant: an out-of-character helper the server offers beside the NPCs and the private
// narrator. The player addresses it by typing, with the chat's "?" shortcut or with push-to-talk while it is the
// chat target. Its answers are spoken through the narrator presentation (centered audio, the HUD cue and timed
// text when there is no audio) and the full answer is added to the chat log under the name the server gives.
// When the server reports assistant_game_actions, an answer may carry one narrator action (an item, gold or a
// teleport), and when it reports assistant_console, up to 20 Skyrim console commands of any verb. Both run on the
// game thread as the answer is presented, without a confirmation; a turn that was cancelled or superseded runs
// nothing. Nothing it says reaches NPC prompts, memories or the recent context. The DwemerDistro assistant can be
// slow, so an accepted question shows "<name> is thinking...", and a server that reports assistant_progress may
// also say the question is waiting for the DwemerDistro assistant before the answer arrives.
#pragma once

#include "core/LoadEpoch.h"

#include <chrono>
#include <cstdint>
#include <nlohmann/json.hpp>
#include <string>
#include <string_view>

namespace chim {
    // One pending assistant turn per load at most. Every method is safe from any thread unless it says otherwise;
    // engine objects are read only on the game thread.
    class AssistantDialogue {
    public:
        static constexpr auto GAME_PATH = "/api/v1/assistant/game";
        static constexpr auto AUDIO_PATH = "/api/v1/assistant/audio";
        static constexpr auto CANCEL_PATH = "/api/v1/assistant/cancel";
        static constexpr auto TRANSCRIBE_PATH = "/api/v1/assistant/transcribe";
        // The message_type of the websocket notice that announces a finished assistant turn.
        static constexpr auto MESSAGE_TYPE = "assistant";
        // The longest line the server takes, in UTF-8 bytes; longer text is cut, never refused.
        static constexpr std::size_t MAX_TEXT_BYTES = 2000;
        // A turn with no finished reply after this long is dropped and cancelled on the server. The DwemerDistro
        // assistant may queue a request for up to 10 minutes and then run a long turn; the server gives up at 15
        // minutes (AssistantRelay::TURN_SECONDS), so this waits a minute longer.
        static constexpr auto RESULT_WAIT = std::chrono::seconds(960);
        // The label the chat's mode tile uses while the server reports no name. It is never spoken or credited.
        static constexpr auto INTERNAL_LABEL = "Assistant";

        // True while the current connection reports server.capabilities.distro_assistant as JSON true and has not
        // switched the assistant off; every assistant control is hidden otherwise.
        static bool available();
        // The name the server configured for the assistant, or empty when it reports none.
        static std::string name();

        // Game thread: makes the assistant the chat target of argSession, or stops addressing it. Leaving the
        // assistant, or a new load, cancels its pending turn and playback. The chat keeps the NPC and narrator
        // targets exclusive of this one; see ChatView::switchTarget.
        static void setTarget(const LoadSession& argSession, bool argAssistant);
        static bool isTarget(const LoadSession& argSession);

        // Sends one line as a new assistant turn of argSession. argSource is "typed" or "ptt". A turn still
        // pending is cancelled first. Returns false, with argRefusal set to what the player should be told, when
        // nothing was sent: the assistant is not offered, not the target, or the line is empty.
        static bool send(const LoadSession& argSession, std::string argText, const char* argSource, std::string& argRefusal);

        // Socket thread: one message_available frame. Only message_type "assistant" is handled.
        static void onMessageAvailable(const nlohmann::json& argFrame);

        // Cancels argSession's pending turn and stops its playback; the server is asked to cancel too, best-effort.
        static void cancel(const LoadSession& argSession, const char* argReason);
        // Any thread, after the local epoch moved (a load or a new game): the old load's turn and playback end.
        static void onGameEnding();
        // Game thread, after a player cell event: going through a door or changing worldspace cancels the turn.
        static void onPlayerCellChanged();
        // Game thread, from the player update: a turn past RESULT_WAIT is dropped and cancelled. Returns at once
        // when no turn is pending.
        static void poll();
    };
}
