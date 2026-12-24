// Inventory detail object. See InventoryDetail.h.

#include "features/dialogue/InventoryDetail.h"

#include "core/Text.h"

namespace chim {
    std::string InventoryDetail::cleanName(const std::string& argName, std::size_t argLimit) {
        // The same cleanup the listener inventory already applies, without its "Unnamed item" stand-in.
        std::string clean;
        clean.reserve(argName.size());
        std::size_t index = 0;
        while (index < argName.size()) {
            const auto    lead = static_cast<unsigned char>(argName[index]);
            std::size_t   length = 0;
            std::uint32_t codePoint = 0;
            if (lead < 0x80) {
                length = 1;
                codePoint = lead;
            } else if (lead >= 0xC2 && lead <= 0xDF) {
                length = 2;
                codePoint = lead & 0x1Fu;
            } else if (lead >= 0xE0 && lead <= 0xEF) {
                length = 3;
                codePoint = lead & 0x0Fu;
            } else if (lead >= 0xF0 && lead <= 0xF4) {
                length = 4;
                codePoint = lead & 0x07u;
            }
            bool valid = length > 0 && index + length <= argName.size();
            for (std::size_t offset = 1; valid && offset < length; ++offset) {
                const auto next = static_cast<unsigned char>(argName[index + offset]);
                valid = (next & 0xC0u) == 0x80u;
                codePoint = (codePoint << 6) | (next & 0x3Fu);
            }
            // Overlong forms, UTF-16 surrogates and values past U+10FFFF are not valid UTF-8 either.
            if (valid && ((length == 3 && codePoint < 0x800) || (length == 4 && (codePoint < 0x10000 || codePoint > 0x10FFFF)) ||
                             (codePoint >= 0xD800 && codePoint <= 0xDFFF))) {
                valid = false;
            }
            if (!valid) {
                clean += "\xEF\xBF\xBD";
                ++index;
                continue;
            }
            const bool control = codePoint < 0x20 || codePoint == 0x7F || (codePoint >= 0x80 && codePoint <= 0x9F);
            if (!control) {
                clean.append(argName, index, length);
            }
            index += length;
        }

        // Trimmed before the cut so leading spaces cost nothing, and again after it in case the cut ends on one.
        const auto trim = [](std::string argText) {
            const auto first = argText.find_first_not_of(' ');
            if (first == std::string::npos) {
                return std::string();
            }
            return argText.substr(first, argText.find_last_not_of(' ') - first + 1);
        };
        return trim(Text::limit(trim(std::move(clean)), argLimit));
    }

    nlohmann::json InventoryDetail::build(const std::vector<Stack>& argItems, std::optional<std::int32_t> argGold, bool argTruncated) {
        // Measured with truncated false, which is the longer spelling, then set to the real value.
        const bool goldKnown = argGold.has_value() && *argGold >= 0;
        bool       truncated = argTruncated || !goldKnown;
        nlohmann::json observation = {{"items", nlohmann::json::array()},
            {"gold", goldKnown ? nlohmann::json(*argGold) : nlohmann::json(nullptr)}, {"truncated", false}};
        auto& items = observation["items"];
        auto  bytes = observation.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace).size();
        for (const auto& item : argItems) {
            const auto name = cleanName(item.name);
            if (item.count <= 0 || name.empty()) {
                truncated = true;
                continue;
            }
            nlohmann::json entry = {{"name", name}, {"count", item.count}, {"equipped", item.equipped}};
            const auto     entryBytes = entry.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace).size() + (items.empty() ? 0 : 1);
            if (items.size() >= MAX_ITEMS || bytes + entryBytes > MAX_BYTES) {
                truncated = true;
                break;
            }
            bytes += entryBytes;
            items.push_back(std::move(entry));
        }
        observation["truncated"] = truncated;
        return observation;
    }
}
