// The Vanilla Dialogue switch: whether vanilla dialogue-menu conversations and the ambient chatter of NPCs
// nearby are added to AI context. It starts from [Context] VanillaDialogue in chim.ini, the chat's Vanilla
// Dialogue button changes it for the game being played, and each save keeps its own choice in the co-save,
// as the original per-save MCM setting did. A save without the record uses the chim.ini value.

#pragma once

#include <atomic>
#include <cstdint>

namespace chim {
    // isEnabled may be read from any thread; the other methods run on the game thread.
    class VanillaDialogue {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 'VDLG';
        static constexpr std::uint32_t RECORD_VERSION = 1;

        // True while vanilla and ambient dialogue are added to AI context. Any thread, including the
        // actor-update job threads that report dialogue topics.
        static bool isEnabled() { return enabled.load(); }

        // Game thread: the chat's switch. Kept until the game is saved, loaded or a new game starts.
        static void setEnabled(bool argEnabled);

        // Co-save: writes the current choice.
        static void write(SKSE::SerializationInterface& argInterface);

        // Co-save: takes the loaded save's choice. A record of another version or size is skipped,
        // which leaves the chim.ini value.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

        // Before a load or a new game: back to the chim.ini value, so a save without the record never
        // inherits the previous game's choice.
        static void reset();

    private:
        static inline std::atomic_bool enabled{true};
    };
}
