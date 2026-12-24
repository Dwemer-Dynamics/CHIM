// Offline checks for dialogue.inventory_observation. This program does not link the game or the plugin.

#include "features/dialogue/InventoryDetail.h"

#include <iostream>
#include <string>

namespace {
    int failures = 0;

    // Records one failed check. A passing check is silent.
    void expect(bool argPassed, const char* argName) {
        if (!argPassed) {
            std::cerr << "FAIL " << argName << '\n';
            ++failures;
        }
    }

    std::size_t compactSize(const nlohmann::json& argJson) {
        return argJson.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace).size();
    }

    chim::InventoryDetail::Stack stack(std::string argName, std::int32_t argCount, bool argEquipped, std::uint32_t argFormId) {
        return chim::InventoryDetail::Stack{std::move(argName), argFormId, argCount, argEquipped};
    }
}

int main() {
    using chim::InventoryDetail;
    const auto empty = InventoryDetail::build({}, 0, false);
    expect(empty["items"].empty() && empty["gold"] == 0 && empty["truncated"] == false, "empty known gold");

    const auto cutGold = InventoryDetail::build({stack("Sword", 1, true, 1)}, 42, true);
    expect(cutGold["gold"] == 42 && cutGold["truncated"] == true && cutGold["items"].size() == 1, "known gold when cut");
    expect(cutGold["items"][0]["name"] == "Sword" && cutGold["items"][0]["count"] == 1 && cutGold["items"][0]["equipped"] == true, "stack fields");

    const auto unknown = InventoryDetail::build({stack("Sword", 1, false, 1)}, std::nullopt, false);
    expect(unknown["gold"].is_null() && unknown["truncated"] == true, "null gold forces truncated");

    const auto badCount = InventoryDetail::build({stack("Sword", 0, false, 1), stack("Bow", -2, false, 2), stack("Axe", 3, false, 3)}, 0, false);
    expect(badCount["truncated"] == true && badCount["items"].size() == 1 && badCount["items"][0]["name"] == "Axe", "positive counts only");

    const auto blank = InventoryDetail::build({stack(" \t", 1, false, 1), stack("Helm", 1, false, 2)}, 1, false);
    expect(blank["truncated"] == true && blank["items"].size() == 1 && blank["items"][0]["name"] == "Helm", "empty cleaned name");

    const auto noisy = InventoryDetail::cleanName(std::string(" \x01Iron\x7F "), 160);
    expect(noisy == "Iron", "control characters");

    std::string longName(159, 'A');
    longName += "\xC3\xA1";
    const auto cut = InventoryDetail::cleanName(longName, 160);
    expect(cut.size() <= 160 && cut == std::string(159, 'A'), "utf-8 name cut");

    std::vector<InventoryDetail::Stack> many;
    for (int index = 0; index < 501; ++index) {
        many.push_back(stack("Item " + std::to_string(index), 1, index == 500, static_cast<std::uint32_t>(index)));
    }
    bool truncated = false;
    InventoryDetail::retain(many, InventoryDetail::MAX_ITEMS, truncated);
    expect(truncated && many.size() == 500, "cap 500");
    expect(!many.empty() && many.front().equipped && many.front().name == "Item 500", "equipped kept first");

    std::vector<InventoryDetail::Stack> wide;
    for (int index = 0; index < 500; ++index) {
        wide.push_back(stack(std::string(160, 'B'), 1, false, static_cast<std::uint32_t>(index)));
    }
    const auto packed = InventoryDetail::build(wide, 7, false);
    const auto packedBytes = compactSize(packed);
    expect(packed["truncated"] == true && packedBytes <= InventoryDetail::MAX_BYTES && !packed["items"].empty(), "envelope 96 KiB");
    expect(packed["gold"] == 7, "gold kept under envelope");

    const auto complete = InventoryDetail::build({stack("Gem", 2, false, 9)}, 5, false);
    expect(complete["truncated"] == false && complete["gold"] == 5 && compactSize(complete) <= InventoryDetail::MAX_BYTES, "complete list");

    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "inventory detail checks passed\n";
    return 0;
}
