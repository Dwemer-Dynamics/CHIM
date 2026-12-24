// Inventory journals. Only the author-to-book assignment belongs in a save, never the diary text.
#pragma once

#include <optional>
#include <string>

namespace chim {
    class PhysicalDiaries {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 'DRYB';

        // Enable issue only when the native menu can display the text.
        static void enable();
        // Refresh the current load's permissions and entries on the player update.
        static void poll();
        // Keep these forms out of ordinary book capture, lookup and summaries.
        static bool owns(const RE::TESForm* argForm);
        // Supply private pages only to the native menu opening this book.
        static std::optional<std::string> open(const RE::TESObjectBOOK& argBook);
        // Preserve issued books across transfers, drops and reloads.
        static void write(SKSE::SerializationInterface& argStream);
        // Restore the exact slot order without compacting disabled authors.
        static void read(SKSE::SerializationInterface& argStream, std::uint32_t argVersion, std::uint32_t argLength);
        // Clear an old session before another save is read.
        static void reset();
    };
}
