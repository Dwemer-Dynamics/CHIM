// Shared pieces for patches of the game's own code: the checks made before anything is written, and the
// one trampoline every patch takes its space from.

#pragma once

#include <cstddef>
#include <cstdint>
#include <cstring>

namespace chim {
    // Checks of the executable's code. Plugin load only, before game threads run game code.
    class CodePatch {
    public:
        // Room for every patch of the plugin: ContainerMenuPatch takes up to 73 bytes and BookMenuPatch 14.
        static constexpr std::size_t TRAMPOLINE_SIZE = 192;

        // Allocates the trampoline. Called once from the plugin entry point before any patch is installed:
        // a second SKSE::AllocTrampoline could free the memory the first patches jump to.
        static void allocateTrampoline() {
            SKSE::AllocTrampoline(TRAMPOLINE_SIZE);
        }

        // True when argSize bytes at argAddress lie inside the executable's code segment and equal argBytes.
        static bool codeMatches(std::uintptr_t argAddress, const std::uint8_t* argBytes, std::size_t argSize) {
            const auto text = REL::Module::get().segment(REL::Segment::textx);
            if (argAddress < text.address() || argAddress + argSize > text.address() + text.size()) {
                return false;
            }
            return std::memcmp(reinterpret_cast<const void*>(argAddress), argBytes, argSize) == 0;
        }

        // True when argCallSite, already checked to lie in the code segment, holds a 5-byte relative call to argExpected.
        static bool callsTarget(std::uintptr_t argCallSite, std::uintptr_t argExpected) {
            std::int32_t displacement = 0;
            std::memcpy(&displacement, reinterpret_cast<const void*>(argCallSite + 1), sizeof(displacement));
            const auto target = argCallSite + 5 + static_cast<std::intptr_t>(displacement);
            return *reinterpret_cast<const std::uint8_t*>(argCallSite) == 0xE8 && target == argExpected;
        }
    };
}
