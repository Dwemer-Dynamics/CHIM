// Checks a resolved_gesture object before it is allowed onto a speech line.

#include "features/speech/ResolvedGesture.h"

#include <string_view>
#include <utility>

namespace chim {
    namespace {
        constexpr std::size_t MAX_CUE_CHARS = 48;
        constexpr std::size_t MAX_VARIANT_CHARS = 64;
        constexpr std::size_t MAX_EVENT_CHARS = 64;
        constexpr std::size_t MAX_PLUGIN_CHARS = 123;

        // A letter of the English alphabet, independent of the machine's locale.
        bool isLetter(char argCharacter) {
            return (argCharacter >= 'A' && argCharacter <= 'Z') || (argCharacter >= 'a' && argCharacter <= 'z');
        }

        // A decimal digit.
        bool isDigit(char argCharacter) {
            return argCharacter >= '0' && argCharacter <= '9';
        }

        // Cue and event names: a letter, then letters, digits or underscores, within the bound.
        bool isName(std::string_view argText, std::size_t argMaxChars) {
            if (argText.empty() || argText.size() > argMaxChars || (!isLetter(argText.front()) && argText.front() != '_')) {
                return false;
            }
            for (const char character : argText) {
                if (!isLetter(character) && !isDigit(character) && character != '_') {
                    return false;
                }
            }
            return true;
        }

        // The catalog only sends shipped variant names.
        bool isVariant(std::string_view argText) {
            return !argText.empty() && isLetter(argText.front()) && isName(argText, MAX_VARIANT_CHARS);
        }

        // Match the server's basename contract and accept case-insensitive extension spelling.
        bool isPluginBasename(std::string_view argName) {
            if (argName.size() < 5 || argName.size() > MAX_PLUGIN_CHARS ||
                (!isLetter(argName.front()) && !isDigit(argName.front()))) {
                return false;
            }
            const auto dot = argName.size() - 4;
            if (argName[dot] != '.') {
                return false;
            }
            for (const char character : argName.substr(0, dot)) {
                if (!isLetter(character) && !isDigit(character) && character != ' ' &&
                    character != '_' && character != '-' && character != '.') {
                    return false;
                }
            }
            const auto lower = [](char argCharacter) {
                return static_cast<char>(argCharacter >= 'A' && argCharacter <= 'Z'
                    ? argCharacter + ('a' - 'A') : argCharacter);
            };
            const char suffix = lower(argName.back());
            return lower(argName[dot + 1]) == 'e' && lower(argName[dot + 2]) == 's' &&
                (suffix == 'm' || suffix == 'p' || suffix == 'l');
        }

        // Exactly eight uppercase hex digits, load-order byte zero, and not the null form.
        bool isLocalFormId(std::string_view argText, std::uint32_t& argValue) {
            if (argText.size() != 8) {
                return false;
            }
            std::uint32_t value = 0;
            for (const char character : argText) {
                value <<= 4;
                if (character >= '0' && character <= '9') {
                    value |= static_cast<std::uint32_t>(character - '0');
                } else if (character >= 'A' && character <= 'F') {
                    value |= static_cast<std::uint32_t>(character - 'A' + 10);
                } else {
                    return false;
                }
            }
            if (value == 0 || (value & 0xFF000000u) != 0) {
                return false;
            }
            argValue = value;
            return true;
        }

        // One required string field. argReason names the failure when it is missing or not text.
        const char* readString(const nlohmann::json& argObject, const char* argKey, std::string& argOut) {
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_string()) {
                return argKey;
            }
            argOut = found->get_ref<const std::string&>();
            return nullptr;
        }
    }

    ResolvedGesture::Decision ResolvedGesture::accept(const nlohmann::json& argGesture) {
        // Custom replies identify a local mapping. Only a stock reply can name an idle.
        Decision decision;
        if (argGesture.is_object() && argGesture.size() == 2 && argGesture.contains("custom_token")) {
            auto& gesture = decision.gesture;
            if (readString(argGesture, "cue", gesture.cue) || !isName(gesture.cue, MAX_CUE_CHARS) ||
                readString(argGesture, "custom_token", gesture.customToken) || gesture.customToken.size() != 32 ||
                gesture.customToken.find_first_not_of("0123456789abcdef") != std::string::npos) {
                decision.reason = "custom_mapping";
                return decision;
            }
            gesture.variant = gesture.customToken;
            decision.state = DecisionState::ACCEPTED;
            return decision;
        }
        if (!argGesture.is_object() || argGesture.size() != 5) {
            decision.reason = "shape";
            return decision;
        }
        ResolvedGesture gesture;
        if (const char* reason = readString(argGesture, "cue", gesture.cue)) {
            decision.reason = reason;
            return decision;
        }
        if (const char* reason = readString(argGesture, "variant", gesture.variant)) {
            decision.reason = reason;
            return decision;
        }
        if (const char* reason = readString(argGesture, "event", gesture.eventName)) {
            decision.reason = reason;
            return decision;
        }
        if (const char* reason = readString(argGesture, "plugin", gesture.plugin)) {
            decision.reason = reason;
            return decision;
        }
        const auto form = argGesture.find("form_id");
        if (form == argGesture.end() || !form->is_string() || !isLocalFormId(form->get_ref<const std::string&>(), gesture.localFormId)) {
            decision.reason = "form_id";
            return decision;
        }
        if (!isName(gesture.cue, MAX_CUE_CHARS)) {
            decision.reason = "cue";
            return decision;
        }
        if (!isVariant(gesture.variant)) {
            decision.reason = "variant";
            return decision;
        }
        if (!isName(gesture.eventName, MAX_EVENT_CHARS)) {
            decision.reason = "event";
            return decision;
        }
        if (!isPluginBasename(gesture.plugin)) {
            decision.reason = "plugin";
            return decision;
        }
        decision.state = DecisionState::ACCEPTED;
        decision.gesture = std::move(gesture);
        return decision;
    }
}
