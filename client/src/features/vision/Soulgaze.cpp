// One capture and one description request per Soulgaze press.
#include "features/vision/Soulgaze.h"
#include "skyrim/GameTask.h"

#include "features/references/ReferenceResolver.h"
#include "features/dialogue/PushToTalk.h"
#include "features/vision/UseSoulGaze.h"
#include "features/vision/InterfaceHide.h"
#include "features/vision/ManualCapture.h"
#include "features/vision/WindowCapture.h"
#include "net/ApiClient.h"
#include "ui/ChatView.h"
#include "ui/MasterMenuView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/BackgroundLifeView.h"
#include "ui/BrowserView.h"
#include "ui/ConfirmationView.h"
#include "ui/InteractView.h"
#include "ui/ConfigManagerView.h"
#include "ui/UtilitiesView.h"

#include <future>
#include <thread>

namespace chim {
    Soulgaze& Soulgaze::get() {
        static auto* instance = new Soulgaze();
        return *instance;
    }

    bool Soulgaze::mirrorAvailable() {
        if (!REL::Module::IsVR()) {
            return false;
        }
        const auto settings = RE::INISettingCollection::GetSingleton();
        const auto* mode = settings ? settings->GetSetting("uraVrEyePresentMode:VR") : nullptr;
        return mode && mode->GetType() == RE::Setting::Type::kUnsignedInteger && mode->GetUnsignedInteger() <= 1;
    }

    std::optional<std::string> Soulgaze::captureMirror(const SKSE::TaskInterface* argTasks, std::uintptr_t argWindow,
        const LoadSession& argSession, std::stop_token argStop, RE::FormID argPlaceOrCell, const DialogueTarget* argTarget) {
        // Capture only the game's own eye mirror. Never open the desktop or a compositor overlay.
        auto image = captureSkyrimWindow(argWindow, argSession.localEpoch, argStop, nullptr, true);
        if (!image || argStop.stop_requested() || !LoadEpoch::matches(argSession)) {
            return std::nullopt;
        }
        auto check = std::make_shared<std::promise<bool>>();
        auto ready = check->get_future();
        GameTask::add(argTasks, [check, argSession, argStop, argPlaceOrCell, scene = argTarget != nullptr,
            handle = argTarget ? argTarget->listenerHandle : RE::ActorHandle{}] {
            bool valid = false;
            if (!argStop.stop_requested() && LoadEpoch::matches(argSession) && !inputBlocked() &&
                PushToTalk::gameInForeground() && mirrorAvailable()) {
                const auto* player = RE::PlayerCharacter::GetSingleton();
                const auto* cell = player ? player->GetParentCell() : nullptr;
                const auto actor = handle.get();
                if (!scene) {
                    const auto* place = player ? player->GetCurrentLocation() : nullptr;
                    valid = place && place->GetFormID() == argPlaceOrCell;
                } else if (actor && cell && cell->GetFormID() == argPlaceOrCell) {
                    std::string problem;
                    const auto selected = DialogueRequests::prepareTarget(problem);
                    valid = selected && selected->listenerId == actor->GetFormID() &&
                        RE::TESForm::LookupByID<RE::Actor>(selected->listenerId) == actor.get();
                }
            }
            check->set_value(valid);
        });
        if (ready.wait_for(std::chrono::milliseconds(750)) != std::future_status::ready || !ready.get() || argStop.stop_requested()) {
            return std::nullopt;
        }
        return image;
    }

    bool Soulgaze::inputBlocked() {
        auto* ui = RE::UI::GetSingleton();
        return !ui || ChatView::isVisible() || UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() || BackgroundLifeView::isVisible() || BrowserView::isVisible() || ConfirmationView::isVisible() || InteractView::isVisible() || ConfigManagerView::isVisible() || ui->GameIsPaused() || ui->IsItemMenuOpen() ||
               ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME) || ui->IsMenuOpen(RE::Console::MENU_NAME) ||
               ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME);
    }

    void Soulgaze::onMenuOpened() {
        if (busy.load() && inputBlocked()) {
            cancel();
        }
    }

    void Soulgaze::cancel() {
        std::stop_source request{std::nostopstate};
        {
            std::lock_guard lock(stopMutex);
            request = stop;
        }
        request.request_stop();
    }

    void Soulgaze::onKeyDown(Deliver argDeliver, const DialogueTarget* argExpected) {
        // The key keeps the window. An autonomous capture in flight is stopped before this one starts.
        UseSoulGaze::get().cancel("superseded");
        const bool vr = REL::Module::IsVR();
        if (vr && !mirrorAvailable()) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze needs a single-eye VR mirror.", nullptr, false);
            return;
        }
        const bool isBusy = busy.load() || ManualCapture::get().isBusy();
        if (isBusy || inputBlocked()) {
            // The key stays silent here. A menu closed itself for this, so it is told why nothing follows.
            if (argExpected) {
                spdlog::info("soulgaze_refused reason={}", isBusy ? "busy" : "blocked");
                RE::SendHUDMessage::ShowHUDMessage(isBusy ? "CHIM: Soulgaze is already running." : "CHIM: Soulgaze is unavailable here.", nullptr, false);
            }
            return;
        }
        std::string problem;
        auto target = DialogueRequests::prepareTarget(problem, vr);
        if (argExpected) {
            // The earlier choice is compared by game, form and live actor, so no capture starts for
            // another NPC, for a reused form or for a game loaded since.
            const auto expected = argExpected->listenerHandle.get();
            if (!target || target->session != argExpected->session || target->listenerId != argExpected->listenerId ||
                !expected || RE::TESForm::LookupByID<RE::Actor>(target->listenerId) != expected.get()) {
                spdlog::info("soulgaze_refused reason=target_changed listener={:08X}", argExpected->listenerId);
                RE::SendHUDMessage::ShowHUDMessage("CHIM: the Soulgaze target changed; nothing was captured.", nullptr, false);
                return;
            }
            // The pin travels with the target, so the delivery can tell that actor from a later one
            // with the same form. It is a plain number; only the game thread resolves it.
            target->listenerHandle = argExpected->listenerHandle;
        }
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* cell = player ? player->GetParentCell() : nullptr;
        const auto* window = RE::BSGraphics::Renderer::GetCurrentRenderWindow();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!target || !cell || !window || !window->hWnd || !tasks) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is unavailable here.", nullptr, false);
            return;
        }
        if (busy.exchange(true)) {
            if (argExpected) {
                RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is already running.", nullptr, false);
            }
            return;
        }

        // Freeze only plain values. The worker never dereferences game objects.
        const auto hwnd = reinterpret_cast<std::uintptr_t>(window->hWnd);
        const auto cellId = cell->GetFormID();
        std::stop_token token;
        {
            std::lock_guard lock(stopMutex);
            stop = std::stop_source{};
            token = stop.get_token();
        }
        try {
            std::thread([this, target = *target, vr, hwnd, cellId, token, tasks, deliver = std::move(argDeliver)] {
                try {
                    std::string description;
                    const auto image = vr ? captureMirror(tasks, hwnd, target.session, token, cellId, &target) :
                        InterfaceHide::capture(tasks, hwnd, target.session.localEpoch, token);
                    if (image && !token.stop_requested() && LoadEpoch::matches(target.session)) {
                        const ApiClient::Headers headers{
                            {"X-Chim-Listener-Rid", ReferenceResolver::toRid(target.listenerId)},
                            {"X-Chim-Playthrough-Id", target.session.playthroughId},
                        };
                        const auto answer = ApiClient::get().postJpeg("/api/v1/vision/describe", *image, token, headers);
                        if (answer.status == 200 && answer.body.is_object() &&
                            answer.body.value("type", std::string{}) == "vision.description") {
                            const auto text = answer.body.find("text");
                            if (text != answer.body.end() && text->is_string()) {
                                description = text->get<std::string>();
                            }
                        }
                    }

                    GameTask::add(tasks, [this, target, cellId, token, deliver, description = std::move(description)] {
                        busy.store(false);
                        if (token.stop_requested() || !LoadEpoch::matches(target.session) || inputBlocked()) {
                            return;
                        }
                        const auto* player = RE::PlayerCharacter::GetSingleton();
                        const auto* cell = player ? player->GetParentCell() : nullptr;
                        std::string problem;
                        const auto selected = DialogueRequests::prepareTarget(problem);
                        if (!cell || cell->GetFormID() != cellId || !selected || selected->listenerId != target.listenerId) {
                            return;
                        }
                        if (description.empty() || description.size() > 1024) {
                            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze could not describe this scene.", nullptr, false);
                            return;
                        }
                        deliver(target, description);
                    });
                } catch (...) {
                    busy.store(false);
                    spdlog::warn("soulgaze_failed reason=worker");
                }
            }).detach();
        } catch (const std::system_error&) {
            busy.store(false);
            spdlog::warn("soulgaze_failed reason=thread_start");
        }
    }
}
