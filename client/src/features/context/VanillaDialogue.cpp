// The per-save Vanilla Dialogue switch. See VanillaDialogue.h.

#include "features/context/VanillaDialogue.h"

#include "core/Config.h"

namespace chim {
    void VanillaDialogue::setEnabled(bool argEnabled) {
        // Logged only when it changes, so the log shows when capture stopped or started again.
        if (enabled.exchange(argEnabled) != argEnabled) {
            spdlog::info("vanilla_dialogue_changed enabled={} source=chat", argEnabled);
        }
    }

    void VanillaDialogue::write(SKSE::SerializationInterface& argInterface) {
        // One byte: 1 on, 0 off. A failed write only loses the choice; the save itself goes on.
        const std::uint8_t value = enabled.load() ? 1 : 0;
        if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface.WriteRecordData(&value, sizeof(value))) {
            spdlog::error("vanilla_dialogue_write_failed");
        }
    }

    void VanillaDialogue::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // Anything but the one byte this version writes is skipped and keeps the chim.ini value set by reset().
        std::uint8_t value = 0;
        if (argVersion != RECORD_VERSION || argLength != sizeof(value) || argInterface.ReadRecordData(&value, sizeof(value)) != sizeof(value) ||
            value > 1) {
            spdlog::warn("vanilla_dialogue_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        enabled.store(value == 1);
        spdlog::info("vanilla_dialogue_loaded enabled={}", value == 1);
    }

    void VanillaDialogue::reset() {
        // The previous game's choice is gone; the loaded save's record, if any, is read after this.
        enabled.store(Config::get().vanillaDialogue);
    }
}
