// The speech volume and mood of the player's next ordinary line. See PlayerLineDelivery.h.

#include "features/dialogue/PlayerLineDelivery.h"

#include "core/Config.h"

#include <nlohmann/json.hpp>
#include <spdlog/spdlog.h>

#include <algorithm>

namespace chim {
    namespace {
        // The position of argValue in argList, or -1 when it is not there. Values are compared exactly.
        template <std::size_t N>
        int indexOf(const std::array<std::string_view, N>& argList, std::string_view argValue) {
            const auto found = std::find(argList.begin(), argList.end(), argValue);
            return found == argList.end() ? -1 : static_cast<int>(found - argList.begin());
        }

        // Reads one UTF-8 character of argText at argAt, moving argAt past it. Returns false for a malformed,
        // overlong or surrogate sequence, so only text the server would also accept as UTF-8 is kept.
        bool readCodePoint(std::string_view argText, std::size_t& argAt, char32_t& argCode) {
            const auto first = static_cast<unsigned char>(argText[argAt]);
            std::size_t length = 0;
            char32_t minimum = 0;
            if (first < 0x80) {
                argCode = first;
                ++argAt;
                return true;
            }
            if ((first & 0xE0) == 0xC0) {
                length = 2;
                minimum = 0x80;
                argCode = first & 0x1F;
            } else if ((first & 0xF0) == 0xE0) {
                length = 3;
                minimum = 0x800;
                argCode = first & 0x0F;
            } else if ((first & 0xF8) == 0xF0) {
                length = 4;
                minimum = 0x10000;
                argCode = first & 0x07;
            } else {
                return false;
            }
            if (argAt + length > argText.size()) {
                return false;
            }
            for (std::size_t index = 1; index < length; ++index) {
                const auto next = static_cast<unsigned char>(argText[argAt + index]);
                if ((next & 0xC0) != 0x80) {
                    return false;
                }
                argCode = (argCode << 6) | (next & 0x3F);
            }
            if (argCode < minimum || argCode > 0x10FFFF || (argCode >= 0xD800 && argCode <= 0xDFFF)) {
                return false;
            }
            argAt += length;
            return true;
        }

        // True for a character that would end or break the line: a control character or a line or paragraph separator.
        bool breaksLine(char32_t argCode) {
            return argCode < 0x20 || (argCode >= 0x7F && argCode <= 0x9F) || argCode == 0x2028 || argCode == 0x2029;
        }

        // True for the ASCII whitespace the chat's text box may hold, which becomes one space.
        bool isSpace(char argChar) {
            return argChar == ' ' || argChar == '\t' || argChar == '\n' || argChar == '\r' || argChar == '\v' || argChar == '\f';
        }
    }

    std::string_view PlayerLineDelivery::speechMode() {
        // An index outside the list cannot be stored, but normal is returned for it all the same.
        const auto choice = speechChoice.load();
        if (choice > 0 && choice < static_cast<int>(SPEECH_MODES.size())) {
            return SPEECH_MODES[static_cast<std::size_t>(choice)];
        }
        return SPEECH_MODES[0];
    }

    std::string_view PlayerLineDelivery::mood() {
        // The chat's choice wins; before the player chose, [Dialogue] PlayerMood is used.
        const auto choice = moodChoice.load();
        if (choice == CUSTOM_CHOICE) {
            return CUSTOM_MOOD;
        }
        if (choice >= 0 && choice < static_cast<int>(MOODS.size())) {
            return MOODS[static_cast<std::size_t>(choice)];
        }
        // chim.ini's value is only lowercased when it is read, so an unlisted one counts as neutral here.
        const auto configured = indexOf(MOODS, Config::get().playerMood);
        return MOODS[configured < 0 ? 0 : static_cast<std::size_t>(configured)];
    }

    std::string PlayerLineDelivery::customMood() {
        // A copy, taken with the choice, so it is never the text of a mood the player has just replaced.
        std::lock_guard lock(customMutex);
        return moodChoice.load() == CUSTOM_CHOICE ? customText : std::string();
    }

    std::optional<std::string> PlayerLineDelivery::normalizeCustomMood(std::string_view argText) {
        // Runs of whitespace become one space and the ends are trimmed, as the original chatbox did; then the
        // text must be valid UTF-8, one line, and 1 to CUSTOM_MOOD_MAX_CHARACTERS characters, as the server checks.
        std::string text;
        text.reserve(argText.size());
        bool space = false;
        for (const auto character : argText) {
            if (isSpace(character)) {
                space = !text.empty();
                continue;
            }
            if (space) {
                text.push_back(' ');
                space = false;
            }
            text.push_back(character);
        }
        std::size_t characters = 0;
        for (std::size_t at = 0; at < text.size();) {
            char32_t code = 0;
            if (!readCodePoint(text, at, code) || breaksLine(code) || ++characters > CUSTOM_MOOD_MAX_CHARACTERS) {
                return std::nullopt;
            }
        }
        if (characters == 0) {
            return std::nullopt;
        }
        return text;
    }

    bool PlayerLineDelivery::setCustomMood(std::string_view argText) {
        // Only text the server would accept is kept, so a typed mood never makes the next line fail.
        auto text = normalizeCustomMood(argText);
        if (!text) {
            return false;
        }
        std::lock_guard lock(customMutex);
        customText = std::move(*text);
        moodChoice = CUSTOM_CHOICE;
        return true;
    }

    bool PlayerLineDelivery::setSpeechMode(std::string_view argMode) {
        // Only an exact listed value is kept, so the server never receives one it would refuse.
        const auto index = indexOf(SPEECH_MODES, argMode);
        if (index < 0) {
            return false;
        }
        speechChoice = index;
        return true;
    }

    void PlayerLineDelivery::setAutoChat(bool argOn) {
        autoChatNext = argOn;
    }

    bool PlayerLineDelivery::attachAutoChat(nlohmann::json& argBody, bool argCapable) {
        // The mark is taken in one step, so one Auto Chat never reaches two lines.
        if (!autoChatNext.exchange(false)) {
            return false;
        }
        if (!argBody.is_object() || !argBody.contains("dialogue") || !argBody["dialogue"].is_object()) {
            spdlog::warn("player_line_auto_chat_unattached reason=no_dialogue");
            return false;
        }
        // Never dropped silently: a server that cannot write the line (no capability any more, no listener) refuses
        // it with 400 or 409 and DialogueRequests::onRefused tells the player, so a typed instruction is never spoken.
        argBody["dialogue"][AUTO_CHAT_FIELD] = true;
        spdlog::info("player_line_auto_chat server_capable={}", argCapable);
        return true;
    }

    bool PlayerLineDelivery::setMood(std::string_view argMood) {
        // Only an exact listed value is kept, so the server never receives one it would refuse.
        const auto index = indexOf(MOODS, argMood);
        if (index < 0) {
            return false;
        }
        std::lock_guard lock(customMutex);
        moodChoice = index;
        customText.clear();
        return true;
    }

    bool PlayerLineDelivery::attach(nlohmann::json& argBody, bool argExtras) {
        // Normal and neutral add nothing, so the field is left out rather than sent; null is never sent.
        if (!argBody.is_object() || !argBody.contains("dialogue") || !argBody["dialogue"].is_object()) {
            return false;
        }
        // The speech mode is taken and reset in one step, so one whisper never reaches two lines.
        const auto speech = speechChoice.exchange(0);
        const bool used = speech > 0 && speech < static_cast<int>(SPEECH_MODES.size());
        std::string current;
        std::string custom;
        {
            // The mood and its typed text are read together, so a change in the chat cannot pair one with the other.
            std::lock_guard lock(customMutex);
            current = std::string(mood());
            if (current == CUSTOM_MOOD) {
                custom = customText;
            }
        }
        auto& dialogue = argBody["dialogue"];
        // Close and a typed mood need a server that reported chat_delivery_extras; otherwise the line goes as normal speech.
        const bool sendSpeech = used && (argExtras || SPEECH_MODES[static_cast<std::size_t>(speech)] != "close");
        if (used && !sendSpeech) {
            spdlog::info("player_line_delivery_dropped field=speech_mode reason=server_capability");
        }
        if (sendSpeech) {
            dialogue[SPEECH_MODE_FIELD] = std::string(SPEECH_MODES[static_cast<std::size_t>(speech)]);
        }
        // The server refuses a request with both mood fields, so a typed mood is sent alone.
        if (current == CUSTOM_MOOD) {
            if (!argExtras) {
                spdlog::info("player_line_delivery_dropped field=player_mood_custom reason=server_capability");
            } else if (!custom.empty()) {
                dialogue[CUSTOM_MOOD_FIELD] = custom;
            }
        } else if (current != MOODS[0]) {
            dialogue[MOOD_FIELD] = current;
        }
        if (used || current != MOODS[0]) {
            // The typed text is the player's own words and stays out of the log; only its length is written.
            spdlog::info("player_line_delivery speech_mode={} player_mood={} custom_mood_bytes={}",
                used ? SPEECH_MODES[static_cast<std::size_t>(speech)] : SPEECH_MODES[0], current, custom.size());
        }
        return used;
    }

    void PlayerLineDelivery::setComplianceNext(bool argOn) {
        complianceNext = argOn;
    }

    void PlayerLineDelivery::attachCompliance(nlohmann::json& argBody, bool argServer) {
        // Taken and cleared in one step, so one Cheat Mode line never marks a second.
        if (!complianceNext.exchange(false)) {
            return;
        }
        if (!argBody.is_object() || !argBody.contains("dialogue") || !argBody["dialogue"].is_object()) {
            return;
        }
        if (!argServer) {
            spdlog::info("player_line_delivery_dropped field=compliance reason=server_capability");
            return;
        }
        argBody["dialogue"][COMPLIANCE_FIELD] = COMPLIANCE_OBEY;
        spdlog::info("player_line_delivery compliance={}", COMPLIANCE_OBEY);
    }
}
