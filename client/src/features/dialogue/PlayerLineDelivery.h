// How the player delivers their next line: the speech volume (whisper, close, normal, shout) and the player's mood,
// chosen in the chat window. They are sent as dialogue.speech_mode and dialogue.player_mood on ordinary typed
// and spoken lines only (input_mode "standard" or "voice"). "normal" and "neutral" are never sent, so the
// request is then exactly what it was before; a server that does not know the fields ignores them.
// A mood the player typed (the "custom" mood) is sent as dialogue.player_mood_custom in place of
// dialogue.player_mood; it is kept only as one line of at most CUSTOM_MOOD_MAX_CHARACTERS characters.
// The speech volume is for one line: it returns to normal once a line carries it. The mood stays until the
// player changes it; it starts at [Dialogue] PlayerMood. Nothing is saved with the game.
// The chat's Cheat Mode marks one typed line with dialogue.compliance "obey": the server then tells the NPC to go
// along with it using only the actions already offered on that turn. It grants no action of its own.
// Auto Chat (the chat's Auto Chat mode or ** prefix) is also for one line: it is sent as dialogue.auto_chat true, and
// the server writes the player's line from the typed instruction; the NPC answers the written line.

#pragma once

#include <nlohmann/json_fwd.hpp>

#include <array>
#include <atomic>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>

namespace chim {
    class PlayerLineDelivery {
    public:
        // The request fields inside "dialogue", as the server names them.
        static constexpr auto SPEECH_MODE_FIELD = "speech_mode";
        static constexpr auto MOOD_FIELD = "player_mood";
        static constexpr auto CUSTOM_MOOD_FIELD = "player_mood_custom";
        static constexpr auto COMPLIANCE_FIELD = "compliance";
        // The one compliance value the server accepts.
        static constexpr auto COMPLIANCE_OBEY = "obey";
        static constexpr auto AUTO_CHAT_FIELD = "auto_chat";
        // Every value the server accepts, in the order the chat shows them. The first of each is the default
        // and is never sent. "close" is the original chatbox's close-range talk that the nearby group hears.
        static constexpr std::array<std::string_view, 4> SPEECH_MODES{"normal", "whisper", "close", "shout"};
        static constexpr std::array<std::string_view, 16> MOODS{"neutral", "happy", "sad", "angry", "fearful",
            "surprised", "disgusted", "calm", "amused", "proud", "grateful", "hopeful", "worried", "ashamed",
            "affectionate", "curious"};
        // What mood() reports while a typed mood is in use; never sent as dialogue.player_mood.
        static constexpr std::string_view CUSTOM_MOOD = "custom";
        // The most characters (Unicode code points) a typed mood may have, as the server and the original chatbox allow.
        static constexpr std::size_t CUSTOM_MOOD_MAX_CHARACTERS = 80;

        // Any thread: the speech mode and mood the next ordinary line would carry. mood() is CUSTOM_MOOD while
        // a typed mood is in use; customMood() is its text then, and "" otherwise.
        static std::string_view speechMode();
        static std::string_view mood();
        static std::string customMood();
        // Any thread: uses the value when it is one of the lists above and returns false otherwise. setMood
        // does not take CUSTOM_MOOD; setCustomMood does.
        static bool setSpeechMode(std::string_view argMode);
        static bool setMood(std::string_view argMood);
        // Any thread: uses argText as the mood when it is one line of 1 to CUSTOM_MOOD_MAX_CHARACTERS characters
        // once runs of spaces, tabs and line breaks are one space and the ends are trimmed; returns false otherwise
        // and keeps the mood in use.
        static bool setCustomMood(std::string_view argText);
        // The text setCustomMood would keep for argText, or nothing when it would refuse it.
        static std::optional<std::string> normalizeCustomMood(std::string_view argText);

        // Adds the fields to argBody["dialogue"] when they are not normal or neutral, and puts the speech mode
        // back to normal. The caller passes only an ordinary typed or spoken line. Without argExtras (the server
        // has not reported chat_delivery_extras) close speech and a typed mood are left out, since an older server
        // refuses close with 400. Returns true when the speech mode was used up by this line, so the chat can show
        // Normal again.
        static bool attach(nlohmann::json& argBody, bool argExtras);

        // Any thread: whether the next ordinary line is a Cheat Mode line. The chat sets it for each typed line it
        // sends, so it never outlives the line it was set for by more than that.
        static void setComplianceNext(bool argOn);
        // Adds dialogue.compliance "obey" when the next line is a Cheat Mode line, and clears the mark. Without
        // argServer (the server has not reported player_compliance) it is left out. The caller passes only an
        // ordinary typed or spoken line, the only lines the server accepts it on.
        static void attachCompliance(nlohmann::json& argBody, bool argServer);

        // Any thread: marks the next ordinary typed line as Auto Chat, or clears the mark (a line that was not sent).
        static void setAutoChat(bool argOn);
        // Takes the Auto Chat mark and, when it was set, adds dialogue.auto_chat true. The caller passes only a typed
        // "standard" line. The field is added even when the server no longer reports auto_chat (a reconnect after the
        // chat checked it): that server then refuses the line and the player is told, rather than the instruction
        // being spoken as typed. Returns true when the field was added.
        static bool attachAutoChat(nlohmann::json& argBody, bool argCapable);

    private:
        // Indexes into SPEECH_MODES and MOODS; -1 for the mood means [Dialogue] PlayerMood is in use, and
        // CUSTOM_CHOICE that customText is.
        static constexpr int CUSTOM_CHOICE = -2;
        static inline std::atomic<int> speechChoice{0};
        static inline std::atomic<int> moodChoice{-1};
        static inline std::atomic<bool> complianceNext{false};
        static inline std::atomic<bool> autoChatNext{false};
        // The typed mood. Written with moodChoice under customMutex, so a reader never pairs one with the other's old value.
        static inline std::mutex customMutex;
        static inline std::string customText;
    };
}
