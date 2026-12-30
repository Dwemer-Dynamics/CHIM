// Shows the plugin's AI lines as game subtitles. The subtitles carry a mark so the ambient
// dialogue capture (ContextEvents) does not report the plugin's own lines back to the server.
// Narrator and assistant lines are shown on CHIM.esp's narration speaker (plugin/build_speaker_records.py), an
// invisible marker placed next to the player and named after whoever speaks, so subtitle mods that put the speaker's
// name before a line show that name and not the player's.

#pragma once

#include <chrono>
#include <cstdint>
#include <string>

namespace chim {
    // Game-thread helper around RE::SubtitleManager.
    class Subtitles {
    public:
        // Value written to SubtitleInfo::pad04 on the plugin's own subtitles.
        static constexpr std::uint32_t AI_SUBTITLE_MARK = 0xABCD;

        // Schedule a local test after the settings menu closes. Game thread only.
        static void requestPreview();
        static void pollTimedSubtitles();

        // Seconds a player echo stays up when it does not hold the reply (Speak my lines off, or a typed preview).
        static constexpr double ECHO_SECONDS = 2.0;

        // Replace only the marked line for this speaker. A player echo (argEchoSeconds above zero) has no audio, so it
        // stays on screen that long and then expires. With argHoldReplies, NPC lines wait for it (playerEchoEnd()).
        // Showing a foreground line clears any active background subtitles so player-facing dialogue keeps priority.
        // Game thread only.
        static bool show(RE::TESObjectREFR* argSpeaker, const std::string& argText, double argEchoSeconds = 0.0,
            bool argHoldReplies = false);

        // Shows a background-channel subtitle when no foreground AI subtitle, player echo or vanilla dialogue menu is
        // active and argSpeaker is within Skyrim's fMaxSubtitleDistance and CHIM's ListenDistance. Game thread only.
        static bool showBackground(RE::TESObjectREFR* argSpeaker, const std::string& argText);

        // When the player's echo that holds replies finishes being "said", or the epoch value when none does. Any thread.
        static std::chrono::steady_clock::time_point playerEchoEnd();

        // Removes the plugin's own subtitles said by argSpeaker, leaving the game's subtitles alone.
        // Game thread only.
        static void clear(RE::TESObjectREFR* argSpeaker, bool argKeepTimed = false);

        // Removes only the plugin's active background subtitles, leaving foreground and game subtitles alone.
        // Game thread only.
        static void clearBackground();

        // Shows argText as a narration line said by argName (the record's own "Narrator" when empty), on the narration
        // speaker placed next to the player. Without that record in CHIM.esp, or while the player has no cell, it is
        // shown on the player as before. Returns whether the entry was dispatched. Game thread only.
        static bool showNarration(const std::string& argName, const std::string& argText);

        // Takes a narration line off the screen and removes the narration speaker until the next one. Game thread only.
        static void clearNarration();
    };
}
