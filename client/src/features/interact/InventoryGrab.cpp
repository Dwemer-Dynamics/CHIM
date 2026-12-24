// Inventory grab. See InventoryGrab.h and docs/design/inventory-grab.md.

#include "features/interact/InventoryGrab.h"

#include "core/LoadEpoch.h"
#include "skyrim/GameTask.h"
#include "skyrim/PlayerGrab.h"

#include <spdlog/spdlog.h>

#include <cmath>

namespace chim {
    InventoryGrab& InventoryGrab::get() {
        // One owner for the whole process, like the other features.
        static InventoryGrab instance;
        return instance;
    }

    void InventoryGrab::onKey() {
        // The input thread is not assumed to be the game thread: the press only queues the work.
        auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("inventory_grab_ignored reason=no_task_interface");
            return;
        }
        GameTask::add(tasks, [this]() { dropSelected(); });
    }

    void InventoryGrab::dropSelected() {
        // The key does nothing outside the inventory, and nothing on VR, where hands belong to HIGGS.
        auto* ui = RE::UI::GetSingleton();
        if (!ui || !ui->IsMenuOpen(RE::InventoryMenu::MENU_NAME)) {
            return;
        }
        if (REL::Module::IsVR()) {
            spdlog::info("inventory_grab_ignored reason=vr");
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto menu = ui->GetMenu<RE::InventoryMenu>();
        auto* list = menu ? menu->GetRuntimeData().itemList : nullptr;
        auto* item = list ? list->GetSelectedItem() : nullptr;
        auto* entry = item ? item->data.objDesc : nullptr;
        auto* object = entry ? entry->GetObject() : nullptr;
        if (!player || !object) {
            spdlog::info("inventory_grab_ignored reason=no_selection");
            return;
        }
        const std::string name = entry->GetDisplayName();
        if (entry->IsQuestObject()) {
            spdlog::info("inventory_grab_refused item={:08X} reason=quest_item", object->GetFormID());
            notify(name + " is a quest item and cannot be dropped.");
            return;
        }

        // One copy that is not worn: an extra list without the worn marks, else a plain copy with no extra list.
        RE::ExtraDataList* extra = nullptr;
        std::int32_t       special = 0;
        if (entry->extraLists) {
            for (auto* candidate : *entry->extraLists) {
                if (!candidate) {
                    continue;
                }
                special += candidate->GetCount();
                const bool worn = candidate->HasType(RE::ExtraDataType::kWorn) || candidate->HasType(RE::ExtraDataType::kWornLeft);
                if (!worn && !extra) {
                    extra = candidate;
                }
            }
        }
        if (!extra && entry->countDelta - special < 1) {
            spdlog::info("inventory_grab_refused item={:08X} reason=only_worn", object->GetFormID());
            notify("unequip " + name + " first.");
            return;
        }

        // Drop it in front of the player at chest height, so the grab does not pull it up from the floor.
        const float heading = player->GetAngleZ();
        RE::NiPoint3 position = player->GetPosition();
        position.x += std::sin(heading) * DROP_DISTANCE;
        position.y += std::cos(heading) * DROP_DISTANCE;
        position.z += DROP_HEIGHT;
        const auto dropped = player->RemoveItem(object, 1, RE::ITEM_REMOVE_REASON::kDropping, extra, nullptr, &position);
        if (!dropped.get()) {
            spdlog::warn("inventory_grab_failed item={:08X} reason=drop_failed", object->GetFormID());
            notify("could not drop " + name + ".");
            return;
        }

        // Physics only runs once the game is unpaused, so the inventory is closed and the grab waits for it.
        {
            std::lock_guard lock(mutex);
            if (active) {
                spdlog::info("inventory_grab_replaced previous={}", pending.name);
            }
            active = true;
            pending = Pending{dropped, LoadEpoch::current(), name, 0, 0};
        }
        // The Tab menu stays open, hidden and pausing the game, under an inventory opened from it, so it is closed
        // too; otherwise the cursor stays on screen and the grab waits until the player presses Tab.
        if (auto* queue = RE::UIMessageQueue::GetSingleton()) {
            queue->AddMessage(RE::InventoryMenu::MENU_NAME, RE::UI_MESSAGE_TYPE::kHide, nullptr);
            if (ui->IsMenuOpen(RE::TweenMenu::MENU_NAME)) {
                queue->AddMessage(RE::TweenMenu::MENU_NAME, RE::UI_MESSAGE_TYPE::kHide, nullptr);
            }
        }
        spdlog::info("inventory_grab_dropped item={:08X} ref={:08X} worn_lists={}", object->GetFormID(), dropped.get()->GetFormID(), special);
    }

    void InventoryGrab::onPlayerUpdate() {
        // Returns at once when nothing waits. A load, a vanished item, a menu or a missing 3D each end or delay it.
        std::unique_lock lock(mutex);
        if (!active) {
            return;
        }
        if (pending.epoch != LoadEpoch::current()) {
            active = false;
            spdlog::info("inventory_grab_dropped_by_load item={}", pending.name);
            return;
        }
        const auto ref = pending.ref.get();
        if (!ref || ref->IsDeleted() || ref->IsDisabled()) {
            active = false;
            spdlog::info("inventory_grab_failed item={} reason=reference_gone", pending.name);
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (ui && (ui->GameIsPaused() || ui->IsMenuOpen(RE::InventoryMenu::MENU_NAME))) {
            return;
        }
        ++pending.waitedUpdates;
        if (!ref->Get3D()) {
            if (pending.waitedUpdates >= MAX_WAIT_UPDATES) {
                active = false;
                spdlog::warn("inventory_grab_failed item={} reason=no_3d updates={}", pending.name, pending.waitedUpdates);
            }
            return;
        }
        if (++pending.loadedUpdates < SETTLE_UPDATES) {
            return;
        }

        // Several attempts: right after the drop the engine can refuse a grab it accepts a few frames later. If the
        // player already holds something else, or the engine keeps refusing, the item stays on the ground.
        if ((pending.loadedUpdates - SETTLE_UPDATES) % RETRY_UPDATES != 0) {
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        if (pending.attempts++ == 0) {
            pending.firstAttempt = now;
        }
        const bool        last = now - pending.firstAttempt >= RETRY_TIME;
        const int         attempts = pending.attempts;
        const std::string name = pending.name;
        const auto        holding = PlayerGrab::grabKeyRef();
        if (holding && holding.get() != ref.get()) {
            active = false;
            lock.unlock();
            spdlog::info("inventory_grab_failed item={} reason=already_holding", name);
            notify(name + " is on the ground: you are already holding something.");
            return;
        }
        // The player may have grabbed it by hand between two attempts.
        if (holding || PlayerGrab::startGrabKey(*ref)) {
            active = false;
            lock.unlock();
            spdlog::info("inventory_grab_started item={} ref={:08X} attempts={}", name, ref->GetFormID(), attempts);
            return;
        }
        if (!last) {
            return;
        }
        active = false;
        lock.unlock();
        const auto* player = RE::PlayerCharacter::GetSingleton();
        spdlog::warn("inventory_grab_failed item={} ref={:08X} reason=engine_refused attempts={} body={} distance={:.0f} weapon_drawn={}", name,
            ref->GetFormID(), attempts, PlayerGrab::hasBody(*ref), player ? player->GetPosition().GetDistance(ref->GetPosition()) : -1.0f,
            player && player->AsActorState()->IsWeaponDrawn());
        notify("could not grab " + name + "; it is on the ground.");
    }

    void InventoryGrab::notify(const std::string& argText) {
        // Same prefix as the plugin's other HUD notices.
        const std::string text = "CHIM: " + argText;
        RE::SendHUDMessage::ShowHUDMessage(text.c_str(), nullptr, false);
    }
}
