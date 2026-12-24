// The check-inventory detail object. Plain data only: no game objects and no request state.

#pragma once

#include "core/NamedStackOrder.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Builds dialogue.inventory_observation from stacks the game already read.
    class InventoryDetail {
    public:
        // At most this many named stacks, each name at most this many UTF-8 bytes, and the compact
        // object at most this many bytes. 96 KiB is 98304.
        static constexpr std::size_t MAX_ITEMS = 500;
        static constexpr std::size_t MAX_NAME_BYTES = 160;
        static constexpr std::size_t MAX_BYTES = 96 * 1024;

        // One stack before name cleanup. formId orders equal names; it is not sent.
        struct Stack {
            std::string  name;
            std::uint32_t formId = 0;
            std::int32_t count = 0;
            bool         equipped = false;
        };

        // Invalid UTF-8 becomes U+FFFD, control characters are removed, surrounding spaces are trimmed,
        // and the rest is cut to argLimit without splitting a character. Empty when nothing remains.
        static std::string cleanName(const std::string& argName, std::size_t argLimit = MAX_NAME_BYTES);

        // Same order as the named-stack reader: equipped, then name, then form. A dropped tail sets
        // argTruncated.
        template <typename T>
        static void retain(std::vector<T>& argItems, std::size_t argLimit, bool& argTruncated) {
            NamedStackOrder::retain(argItems, argLimit, argTruncated);
        }

        // items, gold and truncated. Gold null forces truncated. Names that clean to empty and
        // counts that are not positive are left out and set truncated. The first stack that does
        // not fit ends the list, so the stacks already kept stay the equipped-first prefix.
        static nlohmann::json build(const std::vector<Stack>& argItems, std::optional<std::int32_t> argGold, bool argTruncated);
    };
}
