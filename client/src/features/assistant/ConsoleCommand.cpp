// In-game assistant console commands. See ConsoleCommand.h. A command goes to the engine's own console compiler
// (RE::Script::CompileAndRun, with no selected reference unless a script names one), so it behaves as if typed in
// the console.

#include "features/assistant/ConsoleCommand.h"

#include "core/Text.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cctype>
#include <charconv>
#include <memory>
#include <sstream>

namespace chim {
    namespace {
        // argText without spaces and tabs at either end.
        std::string trimmed(const std::string& argText) {
            const auto first = argText.find_first_not_of(" \t");
            if (first == std::string::npos) {
                return {};
            }
            const auto last = argText.find_last_not_of(" \t");
            return argText.substr(first, last - first + 1);
        }

        // The command's verb in lower case: its first word without a leading "reference." prefix.
        std::string verbOf(const std::string& argCommand) {
            const auto end = argCommand.find_first_of(" \t");
            std::string first = argCommand.substr(0, end);
            const auto dot = first.rfind('.');
            if (dot != std::string::npos) {
                first = first.substr(dot + 1);
            }
            std::transform(first.begin(), first.end(), first.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
            return first;
        }

        // Most references one placeatme may create.
        constexpr std::int32_t MAX_PLACED = 10;

        // Runs "[player.]placeatme <form ID in hex> [count]" with PlaceObjectAtMe on the player. The console compiler
        // crashed the game compiling placeatme from the plugin, so this verb never reaches it. Any other reference,
        // an editor ID or a form that cannot be placed is refused. Game thread only.
        bool placeAtPlayer(const std::string& argCommand) {
            std::istringstream words(argCommand);
            std::string        verb;
            std::string        formText;
            std::string        countText;
            words >> verb >> formText >> countText;
            if (const auto dot = verb.rfind('.'); dot != std::string::npos) {
                auto prefix = verb.substr(0, dot);
                std::transform(prefix.begin(), prefix.end(), prefix.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
                if (prefix != "player") {
                    spdlog::warn("console_command_refused verb=placeatme reason=not_player");
                    return false;
                }
            }
            if (formText.starts_with("0x") || formText.starts_with("0X")) {
                formText.erase(0, 2);
            }
            RE::FormID formId = 0;
            const auto parsed = std::from_chars(formText.data(), formText.data() + formText.size(), formId, 16);
            std::int32_t count = 1;
            if (!countText.empty()) {
                const auto parsedCount = std::from_chars(countText.data(), countText.data() + countText.size(), count);
                if (parsedCount.ec != std::errc() || parsedCount.ptr != countText.data() + countText.size()) {
                    count = 1;
                }
            }
            count = std::clamp(count, 1, MAX_PLACED);
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* base = parsed.ec == std::errc() && parsed.ptr == formText.data() + formText.size() ? RE::TESForm::LookupByID<RE::TESBoundObject>(formId) : nullptr;
            if (!player || !base || !player->GetParentCell()) {
                spdlog::warn("console_command_refused verb=placeatme reason=no_form form={}", Text::limit(formText, 16));
                return false;
            }
            for (std::int32_t index = 0; index < count; ++index) {
                player->PlaceObjectAtMe(base, false);
            }
            spdlog::info("console_command_placed form={:08X} count={}", formId, count);
            return true;
        }
    }

    std::optional<std::string> ConsoleCommand::consoleLine(const std::string& argCommand) {
        // One line of printable text. Control characters (line breaks included) are refused, not stripped.
        for (const unsigned char character : argCommand) {
            if (character < 0x20 || character == 0x7F) {
                return std::nullopt;
            }
        }
        auto command = trimmed(argCommand);
        // Code points, counted by their lead bytes, as the server counts characters.
        const auto characters = static_cast<std::size_t>(
            std::count_if(command.begin(), command.end(), [](unsigned char argChar) { return (argChar & 0xC0) != 0x80; }));
        if (command.empty() || characters > MAX_LENGTH) {
            return std::nullopt;
        }
        return command;
    }

    bool ConsoleCommand::execute(const std::string& argCommand, RE::TESObjectREFR* argSelected) {
        if (verbOf(argCommand) == "placeatme") {
            return argSelected ? false : placeAtPlayer(argCommand);
        }
        const auto factory = RE::IFormFactory::GetConcreteFormFactoryByType<RE::Script>();
        const auto created = factory ? factory->Create() : nullptr;
        auto* script = created ? created->As<RE::Script>() : nullptr;
        if (!script) {
            return false;
        }
        // The form is the engine's temporary console script; it is deleted once the command has run.
        const std::unique_ptr<RE::Script> owned(script);
        owned->SetCommand(argCommand);
        owned->CompileAndRun(argSelected);
        return true;
    }
}
