// Helpers shared by the PrismaUI views (ChatView, UtilitiesView): moving work to the game thread and
// listening for the key that opens a view.

#pragma once

#include "core/Config.h"
#include "skyrim/GameTask.h"
#include "ui/ChatView.h"
#include "ui/UiHost.h"

#include <cstdint>
#include <functional>
#include <utility>
#include <vector>

namespace chim {
    // Small helpers with no PrismaUI dependency, so each view keeps its own PrismaUI code.
    class ViewSupport {
    public:
        // A CHIM handoff must not take input from a game menu, even while CHIM itself pauses the game.
        static bool isGameMenuBlocking() {
            auto* ui = RE::UI::GetSingleton();
            // Phantasm's item carrier sets the item-menu flag for about half a second per item picture (Create
            // Character's outfit cards); it takes no input and draws nothing, so alone it never blocks.
            const bool onlyItemCarrier = ui && ui->numItemMenus == 1 && ui->IsMenuOpen("PhantasmItemCarrier");
            return !ui || (ui->IsItemMenuOpen() && !onlyItemCarrier) || ui->IsMenuOpen(RE::Console::MENU_NAME) ||
                ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME) || ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME) ||
                ui->IsMenuOpen(RE::MainMenu::MENU_NAME) || ui->IsMenuOpen(RE::MessageBoxMenu::MENU_NAME);
        }

        // Non-page work such as HTTP completions goes directly to SKSE, even on VR.
        static void onGameThread(std::function<void()> argWork) {
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, std::move(argWork));
            }
        }

        // The CHIM key code of a flat-Skyrim button: the keyboard code, SKSE's 266 to 281 for a gamepad button,
        // or 0 for any other device. VrInput reads VR controllers itself.
        static std::uint32_t keyCode(const RE::ButtonEvent& argButton) {
            if (argButton.GetDevice() == RE::INPUT_DEVICE::kKeyboard) {
                return argButton.GetIDCode();
            }
            if (argButton.GetDevice() != RE::INPUT_DEVICE::kGamepad || Config::get().vr) {
                return 0;
            }
            // An unknown button maps to 282, the first VR code, so the range check keeps it unbound.
            const auto code = SKSE::InputMap::GamepadMaskToKeycode(argButton.GetIDCode());
            return code >= Config::FIRST_GAMEPAD_KEY && code <= Config::LAST_GAMEPAD_KEY ? code : 0;
        }

        // Calls argOnKeyDown with the keyboard or controller code of a pressed key. The game keeps a
        // pointer to the listener and the plugin is never unloaded, so it lives for the whole process.
        static void listenForKeys(std::function<void(std::uint32_t)> argOnKeyDown) {
            if (Config::get().vr) {
                // The VR sink delivers only bound codes, on the game thread after view initialization.
                vrListeners.push_back(std::move(argOnKeyDown));
            } else if (auto* input = RE::BSInputDeviceManager::GetSingleton()) {
                input->AddEventSink<RE::InputEvent*>(new KeySink([argOnKeyDown = std::move(argOnKeyDown)](std::uint32_t argCode, bool argDown, bool, float) {
                    if (argDown) {
                        argOnKeyDown(argCode);
                    }
                }));
            }
        }

        // Like listenForKeys, but also reports holds and releases, so a key can tell a tap from a hold:
        // argOnKey gets the code, whether the key went down, whether it went up, and how long it has been
        // held in seconds. VR delivers presses only, as a down with no hold time.
        static void listenForKeyEdges(std::function<void(std::uint32_t, bool, bool, float)> argOnKey) {
            if (Config::get().vr) {
                vrListeners.push_back([argOnKey = std::move(argOnKey)](std::uint32_t argCode) { argOnKey(argCode, true, false, 0.0f); });
            } else if (auto* input = RE::BSInputDeviceManager::GetSingleton()) {
                input->AddEventSink<RE::InputEvent*>(new KeySink(std::move(argOnKey)));
            }
        }

        // GameEvents routes one down edge per VR press to the same listeners as desktop input.
        static void onVrKeyDown(std::uint32_t argCode) {
            for (const auto& listener : vrListeners) {
                listener(argCode);
            }
        }

    private:
        static inline std::vector<std::function<void(std::uint32_t)>> vrListeners;

        // Reports presses, holds and releases of the keyboard and gamepad. Called by the game on the main thread for
        // every batch of input events.
        class KeySink : public RE::BSTEventSink<RE::InputEvent*> {
        public:
            explicit KeySink(std::function<void(std::uint32_t, bool, bool, float)> argOnKey) : onKey(std::move(argOnKey)) {}

            // A key can open chat mid-batch. Leave the remaining events for the page, including the
            // chat shortcut itself when it is bound to a printable character.
            RE::BSEventNotifyControl ProcessEvent(RE::InputEvent* const* argEvents, RE::BSTEventSource<RE::InputEvent*>*) override {
                for (auto* event = argEvents ? *argEvents : nullptr; event && !ChatView::isVisible(); event = event->next) {
                    const auto* button = event->GetEventType() == RE::INPUT_EVENT_TYPE::kButton ? event->AsButtonEvent() : nullptr;
                    // A press and release in the same poll arrives as a release with no hold time, which IsUp() does
                    // not count; it is still a release.
                    const bool released = button && !button->IsDown() && button->Value() == 0.0f;
                    const auto code = button ? keyCode(*button) : 0;
                    if (code != 0 && (button->IsDown() || button->IsHeld() || released)) {
                        onKey(code, button->IsDown(), released, button->HeldDuration());
                    }
                }
                return RE::BSEventNotifyControl::kContinue;
            }

        private:
            std::function<void(std::uint32_t, bool, bool, float)> onKey;
        };
    };
}
