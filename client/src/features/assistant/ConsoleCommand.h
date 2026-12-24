// Runs Skyrim console commands for the in-game assistant (AssistantDialogue). Only the assistant runs console
// commands: NPC dialogue, Cheat Mode included, is never offered one. The assistant's commands run with no
// confirmation and no blocked verbs, by owner decision; each must still be one printable line of at most
// MAX_LENGTH characters, as the server checks (AssistantTools::consoleLine).

#pragma once

#include <cstddef>
#include <optional>
#include <string>

namespace chim {
    // Console command checks and the engine call that runs one.
    class ConsoleCommand {
    public:
        // The most characters a command may have, as the server allows.
        static constexpr std::size_t MAX_LENGTH = 200;

        // The trimmed command, or nothing when it is empty, longer than MAX_LENGTH or not one printable line.
        // Any verb passes.
        static std::optional<std::string> consoleLine(const std::string& argCommand);

        // Game thread: hands one command to the engine's console compiler, as if typed in the console with
        // argSelected clicked (none by default). No confirmation and no verb check. "[player.]placeatme <form ID>
        // [count]" with no selected reference is run with PlaceObjectAtMe instead, because compiling it from the
        // plugin crashed the game; with a selected reference it is refused. False when the command could not be run.
        static bool execute(const std::string& argCommand, RE::TESObjectREFR* argSelected = nullptr);
    };
}
