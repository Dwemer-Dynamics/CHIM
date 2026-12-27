// Normalizes VR controller holds and optional background keyboard input into CHIM hotkey events.
// Only copied values cross from the input thread to a bounded game-thread batch.
#pragma once

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "skyrim/GameTask.h"
#include "ui/ChatView.h"

#include <Windows.h>

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <mutex>
#include <span>
#include <utility>
#include <vector>

namespace chim {
    class VrInput final : public RE::BSTEventSink<RE::InputEvent*> {
    public:
        struct Key {
            Hotkey binding;
            std::uint32_t code;
            bool down;
            bool up;
            float seconds;
            const char* wheelAction = nullptr;
        };

        // Detect the optional add-on through the same virtual Data directory as the plugin.
        static bool wheelInstalled() {
            static const bool installed = GetModuleHandleW(L"SpellWheelVR.dll") &&
                GetFileAttributesW(L"Data\\SKSE\\Plugins\\SpellWheelVR_CustomKeypress_CHIM.ini") != INVALID_FILE_ATTRIBUTES;
            return installed;
        }

        using Handler = void (*)(std::span<const Key>, bool);

        // Registered once after all view listeners exist. The event source retains this process-lifetime sink.
        VrInput(Handler argHandler, bool (*argForeground)()) : handler(argHandler), foreground(argForeground) {}

        // A suspended input stream cannot signal release. Let the microphone worker discard the take itself.
        static bool stalled() {
            return Clock::now() - lastBatch.load() >= STALL_TIMEOUT;
        }

        RE::BSEventNotifyControl ProcessEvent(RE::InputEvent* const* argEvents, RE::BSTEventSource<RE::InputEvent*>*) override {
            // VR input can move between threads. Never queue a pointer into the engine's event chain.
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return RE::BSEventNotifyControl::kContinue;
            }
            {
                std::lock_guard lock(mutex);
                const auto now = Clock::now();
                const auto epoch = LoadEpoch::current();
                if (epoch != inputEpoch) {
                    inputEpoch = epoch;
                    cancelTalk = false;
                    states = {};
                    pending.clear();
                }
                const bool acceptKeyboard = Config::get().vrBackgroundKeyboard || foreground();
                if (!acceptKeyboard) {
                    // The game may miss a keyboard release while the desktop is elsewhere.
                    std::erase_if(pending, [this](const Key& argKey) {
                        if (argKey.code >= Config::FIRST_VR_KEY) {
                            return false;
                        }
                        if (argKey.binding == Hotkey::PushToTalk && argKey.up) {
                            cancelTalk = true;
                        }
                        return true;
                    });
                }
                // The preset sends virtual keys. Translate each to the scan codes seen by Skyrim.
                if (wheelInstalled() && foreground() && !ChatView::isVisible()) {
                    static constexpr const char* ACTIONS[] = {
                        "CHIM_VoiceChat",
                        "CHIM_OpenMic",
                        "CHIM_Interact",
                        "CHIM_ActivateNPC",
                        "CHIM_CancelReply",
                        "CHIM_HUD",
                        "CHIM_Menu",
                        "CHIM_Narrator",
                        "CHIM_Chat",
                        "CHIM_Context",
                        "CHIM_HaltAIActions",
                    };
                    for (auto* event = argEvents ? *argEvents : nullptr; event; event = event->next) {
                        const auto* button = event->GetEventType() == RE::INPUT_EVENT_TYPE::kButton ? event->AsButtonEvent() : nullptr;
                        if (!button || button->GetDevice() != RE::INPUT_DEVICE::kKeyboard || !button->IsDown()) {
                            continue;
                        }
                        const auto code = buttonCode(*button);
                        const auto key = MapVirtualKeyW(code, MAPVK_VSC_TO_VK_EX);
                        if (key < VK_F13 || key >= VK_F13 + std::size(ACTIONS) || pending.size() >= MAX_EVENTS) {
                            continue;
                        }
                        // A player's explicit CHIM binding wins. Never dispatch both for one key.
                        bool bound = false;
                        for (std::size_t i = 0; i < states.size(); ++i) {
                            bound |= Config::key(static_cast<Hotkey>(i)) == code;
                        }
                        if (!bound) {
                            pending.push_back({Hotkey::Count, code, true, false, 0, ACTIONS[key - VK_F13]});
                        }
                    }
                }
                for (std::size_t i = 0; i < states.size(); ++i) {
                    const auto binding = static_cast<Hotkey>(i);
                    if (binding == Hotkey::UtilitiesToggle) {
                        continue;  // Utilities opens through the CHIM menu.
                    }
                    auto code = Config::key(binding);
                    if (code < Config::FIRST_VR_KEY && !acceptKeyboard) {
                        code = 0;
                    }
                    auto& state = states[i];
                    if (state.code != code) {
                        if (state.held && binding == Hotkey::PushToTalk) {
                            cancelTalk = true;
                        }
                        state = {code};
                    }
                    if (code == 0) {
                        continue;
                    }
                    if (code < Config::FIRST_VR_KEY && Config::get().vrBackgroundKeyboard) {
                        update(binding, state, keyboardHeld(code), now);
                        continue;
                    }
                    // Expire the previous hold before a new press can overwrite its last repeat.
                    if (state.held && code >= Config::FIRST_VR_KEY && now - state.last >= RELEASE_GAP) {
                        update(binding, state, false, state.last);
                    }
                    for (auto* event = argEvents ? *argEvents : nullptr; event; event = event->next) {
                        if (event->GetEventType() != RE::INPUT_EVENT_TYPE::kButton) {
                            continue;
                        }
                        const auto* button = event->AsButtonEvent();
                        if (button && buttonCode(*button) == code) {
                            update(binding, state, button->IsPressed(), now);
                        }
                    }
                }
                if (scheduled) {
                    return RE::BSEventNotifyControl::kContinue;
                }
                scheduled = true;
                scheduledAt = now;
            }
            // Even an empty batch services voice and dialogue when the player update hook is unavailable.
            GameTask::add(tasks, [this]() {
                std::vector<Key> batch;
                bool cancel;
                {
                    std::lock_guard lock(mutex);
                    scheduled = false;
                    cancel = std::exchange(cancelTalk, false);
                    batch.swap(pending);
                    if (inputEpoch != LoadEpoch::current()) {
                        return;
                    }
                    // Count delivered batches only. Input can keep arriving while the game queue is stalled.
                    const auto now = Clock::now();
                    if (now - scheduledAt >= STALL_TIMEOUT) {
                        cancel = true;
                        batch.clear();
                    }
                    lastBatch.store(now);
                }
                handler(batch, cancel);
            });
            return RE::BSEventNotifyControl::kContinue;
        }

    private:
        using Clock = std::chrono::steady_clock;
        static constexpr auto STALL_TIMEOUT = std::chrono::seconds(1);
        static constexpr auto RELEASE_GAP = std::chrono::milliseconds(150);
        static constexpr std::size_t MAX_EVENTS = 64;
        struct State {
            std::uint32_t code = 0;
            bool held = false;
            Clock::time_point start{};
            Clock::time_point last{};
        };

        // SKSEVR assigns one block per controller device, starting after the gamepad range.
        static std::uint32_t buttonCode(const RE::ButtonEvent& argButton) {
            const auto id = argButton.GetIDCode();
            const auto device = static_cast<std::uint32_t>(argButton.GetDevice());
            if (argButton.GetDevice() == RE::INPUT_DEVICE::kKeyboard) {
                return id <= 255 ? id : 0;
            }
            return device >= 3 && device <= 8 && id < 64 ? Config::FIRST_VR_KEY + (device - 3) * 64 + id : 0;
        }

        // Read only bound keys. The numeric keypad shares scan codes with navigation keys under Num Lock.
        static bool keyboardHeld(std::uint32_t argCode) {
            const auto scan = argCode < 128 ? argCode : (argCode & 0x7Fu) | 0xE000u;
            auto key = MapVirtualKeyW(scan, MAPVK_VSC_TO_VK_EX);
            if (argCode >= 0x47 && argCode <= 0x53 && (GetKeyState(VK_NUMLOCK) & 1)) {
                constexpr UINT KEYPAD[] = {VK_NUMPAD7, VK_NUMPAD8, VK_NUMPAD9, VK_SUBTRACT, VK_NUMPAD4, VK_NUMPAD5,
                    VK_NUMPAD6, VK_ADD, VK_NUMPAD1, VK_NUMPAD2, VK_NUMPAD3, VK_NUMPAD0, VK_DECIMAL};
                key = KEYPAD[argCode - 0x47];
            }
            return key != 0 && (GetAsyncKeyState(static_cast<int>(key)) & 0x8000) != 0;
        }

        void update(Hotkey argBinding, State& argState, bool argPressed, Clock::time_point argNow) {
            // Repeated controller downs extend a single press. Only Soulgaze needs intermediate hold durations.
            const bool down = argPressed && !argState.held;
            if (down) {
                argState.start = argNow;
            }
            argState.last = argNow;
            if (argPressed == argState.held && (!argPressed || argBinding != Hotkey::Soulgaze)) {
                return;
            }
            argState.held = argPressed;
            // Track physical holds even while typing so a key still down at chat close is not a new
            // press. Let an existing microphone take receive its release.
            if (argState.code < Config::FIRST_VR_KEY && ChatView::isVisible() &&
                !(argBinding == Hotkey::PushToTalk && !argPressed)) {
                return;
            }
            // A stalled game thread must never leave the microphone held or replay an unbounded input history.
            if (pending.size() == MAX_EVENTS) {
                pending.clear();
                cancelTalk = true;
            }
            pending.push_back({argBinding, argState.code, down, !argPressed, std::chrono::duration<float>(argNow - argState.start).count()});
        }

        static inline std::atomic<Clock::time_point> lastBatch{};
        Handler handler;
        bool (*foreground)();
        std::mutex mutex;
        std::array<State, static_cast<std::size_t>(Hotkey::Count)> states{};
        std::vector<Key> pending;
        std::uint64_t inputEpoch = 0;
        Clock::time_point scheduledAt{};
        bool scheduled = false;
        bool cancelTalk = false;
    };
}
