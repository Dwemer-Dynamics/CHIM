// Merchant container refills for Background Life trades. See BglMerchantRestock.h.

#include "features/bgl/BglMerchantRestock.h"

#include <algorithm>
#include <cmath>
#include <vector>

namespace chim {
    namespace {
        // The game day now, or -1 before a calendar exists.
        float today() {
            auto* calendar = RE::Calendar::GetSingleton();
            return calendar ? calendar->GetDaysPassed() : -1.0f;
        }

        // Game days between merchant refills: the game's iDaysToRespawnVendor, or the vanilla value when unset.
        float refillDays() {
            auto* collection = RE::GameSettingCollection::GetSingleton();
            auto* setting = collection ? collection->GetSetting("iDaysToRespawnVendor") : nullptr;
            const auto days = setting ? setting->GetInteger() : 0;
            return days > 0 ? static_cast<float>(days) : BglMerchantRestock::FALLBACK_DAYS;
        }

        // True while the player has a menu open that shows or changes an inventory.
        bool inventoryMenuOpen() {
            auto* ui = RE::UI::GetSingleton();
            return ui && (ui->IsMenuOpen(RE::BarterMenu::MENU_NAME) || ui->IsMenuOpen(RE::ContainerMenu::MENU_NAME) ||
                             ui->IsMenuOpen(RE::GiftMenu::MENU_NAME));
        }
    }

    BglMerchantRestock::Outcome BglMerchantRestock::restockIfDue(RE::TESObjectREFR& argContainer) {
        // 1. A container the game never refills (no Respawn flag, such as a player-run shop chest) is never reset.
        // 2. While the player can see the container (its cell attached) the game refills it itself, so that
        //    moment is noted as a refill and nothing is reset.
        // 3. Otherwise it is reset once the refill days have passed since the last noted refill. A container
        //    never noted starts its count now, so a read never refills a merchant sooner than the game would.
        const auto* base = argContainer.GetBaseObject() ? argContainer.GetBaseObject()->As<RE::TESObjectCONT>() : nullptr;
        if (!base || !base->data.flags.all(RE::CONT_DATA::Flag::kRespawn)) {
            return Outcome::NO_RESPAWN;
        }
        const auto now = today();
        const auto* cell = argContainer.GetParentCell();
        if (now < 0.0f || (cell && cell->IsAttached())) {
            if (now >= 0.0f) {
                refills[argContainer.GetFormID()] = now;
            }
            return Outcome::LOADED;
        }
        const auto found = refills.find(argContainer.GetFormID());
        if (found != refills.end() && now - found->second < refillDays() && now >= found->second) {
            return Outcome::NOT_DUE;
        }
        // Before a new entry would pass the cap, the oldest refill is forgotten; that container starts its
        // count again the next time it is read.
        if (found == refills.end() && refills.size() >= MAX_CONTAINERS) {
            const auto oldest = std::min_element(refills.begin(), refills.end(),
                [](const auto& argLeft, const auto& argRight) { return argLeft.second < argRight.second; });
            refills.erase(oldest);
        }
        if (found == refills.end()) {
            refills[argContainer.GetFormID()] = now;
            return Outcome::NOT_DUE;
        }
        if (inventoryMenuOpen()) {
            return Outcome::MENU_OPEN;
        }
        const auto last = found->second;
        argContainer.ResetInventory(false);
        found->second = now;
        spdlog::info("bgl_merchant_restocked container={:08X} day={:.2f} last={:.2f}", argContainer.GetFormID(), now, last);
        return Outcome::RESTOCKED;
    }

    const char* BglMerchantRestock::name(Outcome argOutcome) {
        // Fixed words, read by the server and the log.
        switch (argOutcome) {
        case Outcome::RESTOCKED:
            return "restocked";
        case Outcome::NOT_DUE:
            return "not_due";
        case Outcome::LOADED:
            return "loaded";
        case Outcome::MENU_OPEN:
            return "menu_open";
        case Outcome::NO_RESPAWN:
            return "no_respawn";
        }
        return "unknown";
    }

    void BglMerchantRestock::write(SKSE::SerializationInterface& argInterface) {
        // Load-order FormIDs; SKSE's ResolveFormID fixes them if the load order changes. Nothing is written
        // when no refill is kept, and an older plugin skips the record type.
        if (refills.empty()) {
            return;
        }
        std::vector<SavedRefill> saved;
        saved.reserve(refills.size());
        for (const auto& [containerId, day] : refills) {
            saved.push_back({containerId, day});
        }
        const auto count = static_cast<std::uint32_t>(saved.size());
        if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface.WriteRecordData(&count, sizeof(count)) ||
            !argInterface.WriteRecordData(saved.data(), static_cast<std::uint32_t>(saved.size() * sizeof(SavedRefill)))) {
            spdlog::error("bgl_merchant_restock_write_failed count={}", count);
        }
    }

    void BglMerchantRestock::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // A record of another version or size is skipped whole; a container whose plugin was removed is dropped.
        std::uint32_t count = 0;
        if (argVersion != RECORD_VERSION || argLength < sizeof(count) || argInterface.ReadRecordData(&count, sizeof(count)) != sizeof(count) ||
            count > MAX_CONTAINERS || argLength != sizeof(count) + count * sizeof(SavedRefill)) {
            spdlog::warn("bgl_merchant_restock_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        refills.clear();
        for (std::uint32_t index = 0; index < count; ++index) {
            SavedRefill entry;
            if (argInterface.ReadRecordData(&entry, sizeof(entry)) != sizeof(entry)) {
                spdlog::error("bgl_merchant_restock_read_failed index={}", index);
                break;
            }
            RE::FormID containerId = 0;
            if (std::isfinite(entry.day) && argInterface.ResolveFormID(entry.containerId, containerId)) {
                refills[containerId] = entry.day;
            }
        }
        spdlog::info("bgl_merchant_restock_loaded count={} resolved={}", count, refills.size());
    }

    void BglMerchantRestock::reset() {
        // A new game or a load starts with no refill noted until its co-save gives them.
        refills.clear();
    }
}
