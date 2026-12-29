// Chat window. See ChatView.h. The PrismaUI SDK header needs <Windows.h> for GetModuleHandle, as
// in the previous CHIM plugin; it is only included here.

#include "ui/ChatView.h"
#include "ui/ConfirmationView.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "skyrim/Papyrus.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/books/BookReads.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/saves/SaveState.h"
#include "features/context/SmartWait.h"
#include "features/songs/PlayerSong.h"
#include "features/context/VanillaDialogue.h"
#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/narrator/NarratorObject.h"
#include "features/orders/CompanionOrders.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "features/vision/ManualCapture.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "ui/ChatEventDelete.h"
#include "ui/ChatHypnosis.h"
#include "ui/ChatProfilePanel.h"
#include "ui/BrowserView.h"
#include "features/vision/AutoPortraits.h"
#include "ui/MasterMenuView.h"
#include "features/vision/SoulgazeHandoff.h"
#include "features/vision/Soulgaze.h"
#include "ui/ViewSupport.h"

// The SDK calls GetModuleHandle with a wide string, so this unit uses the Unicode Windows API.
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>
#include <algorithm>
#include <chrono>
#include <future>
#include <limits>
#include <memory>
#include <mutex>
#include <new>
#include <set>
#include <thread>
#include <utility>

namespace chim {
    namespace {

        // The chat modes the server last listed for the LLM Model control, [{key, name, icon, color}], at most
        // ChatView::MAX_MODEL_MODES. Game thread only.
        nlohmann::json modelModes = nlohmann::json::array();

        // Event threads retire a world selection without touching its game-thread-owned snapshot.
        struct ObjectOpeningLifetime {
            std::atomic<std::uint64_t> generation{1};

            // Regaining foreground cannot revive a selection captured before the loss.
            void foregroundChanged(bool argOwned) {
                if (!argOwned) {
                    ++generation;
                }
            }

            // The initial focus-menu open belongs to this opening; closing it ends that continuity.
            void menuChanged(std::string_view argName, bool argOpening) {
                if ((argOpening && argName != UiHost::focusMenuName()) || (!argOpening && argName == UiHost::focusMenuName())) {
                    ++generation;
                }
            }
        };
        ObjectOpeningLifetime objectLifetime;

        // The API worker checks this before spending a model call on a queued preview.
        std::atomic<std::uint64_t> suggestionGeneration{0};

        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // Dispatch outside the state lock: the SDK is free to invoke a listener synchronously.
        struct CueCall {
            PRISMA_UI_API::IVPrismaUI1* bridge = nullptr;
            PrismaView view = 0;
            const char* function = nullptr;
            std::string data;

            void dispatch() const {
                if (bridge) {
                    bridge->InteropCall(view, function, data.c_str());
                }
            }
        };

        // Worker and Prisma callbacks use this published page identity, never the chat window fields.
        struct CuePage {
            std::mutex mutex;
            PRISMA_UI_API::IVPrismaUI1* bridge = nullptr;
            PrismaView view = 0;
            std::string page;
            std::uint64_t generation = 0;
            std::uint64_t sequence = 0;
            std::uint64_t active = 0;
            std::uint64_t epoch = 0;
            std::uint64_t admission = 1;
            std::chrono::steady_clock::time_point deadline;
            bool available = false;
            bool chatFocused = false;
            bool menusKnown = false;
            bool foregroundHook = false;
            bool foregroundOwned = false;
            std::set<std::string, std::less<>> blockingMenus;
            ChatView::CueState state = ChatView::CueState::Unavailable;

            // The chat may submit while its own focus menu is open. The cue still waits for it to close.
            bool turnAllowed() const {
                return foregroundHook && menusKnown && (blockingMenus.empty() ||
                    (chatFocused && blockingMenus.size() == 1 && blockingMenus.contains(UiHost::focusMenuName())));
            }

            bool admissionCurrent(std::uint64_t argAdmission) const {
                return argAdmission != 0 && argAdmission == admission && foregroundHook && foregroundOwned &&
                    PushToTalk::gameInForeground();
            }

            // Voice begins and sends only in the closed game world, unlike typed chat submission.
            bool voiceAllowed() const {
                return menusKnown && blockingMenus.empty() && available && !chatFocused;
            }

            // Used only under mutex; current foreground is sampled at every cue boundary.
            bool validCue(std::uint64_t argCue, std::uint64_t argGeneration) const {
                return argCue != 0 && active == argCue && available && turnAllowed() && blockingMenus.empty() &&
                    generation == argGeneration && LoadEpoch::isReady(epoch) && std::chrono::steady_clock::now() < deadline &&
                    PushToTalk::gameInForeground();
            }

            // Caller holds mutex. The page tombstones the cue ID even if clear arrives before offer.
            CueCall clear() {
                CueCall call;
                const auto retired = std::exchange(active, 0);
                state = ChatView::CueState::Unavailable;
                if (retired != 0 && bridge) {
                    call = {bridge, view, "chimChatClearCue",
                        nlohmann::json{{"page", page}, {"cue", std::to_string(retired)}}.dump()};
                }
                return call;
            }

            // Caller holds mutex. Closing one menu leaves every other tracked menu in place.
            bool observeMenu(std::string_view argName, bool argOpening, CueCall& argClear) {
                if (argName == RE::HUDMenu::MENU_NAME || argName == RE::CursorMenu::MENU_NAME) {
                    return false;
                }
                objectLifetime.menuChanged(argName, argOpening);
                const auto existing = blockingMenus.find(argName);
                if (!argOpening) {
                    if (existing != blockingMenus.end()) {
                        blockingMenus.erase(existing);
                    }
                    if (argName == RE::LoadingMenu::MENU_NAME) {
                        menusKnown = true;
                    }
                    return false;
                }
                if (existing != blockingMenus.end()) {
                    return false;
                }
                blockingMenus.emplace(argName);
                ++admission;
                argClear = clear();
                return true;
            }

            // A loss retires the admission even if the window is already back by the time a reply arrives.
            bool observeForeground(bool argOwned, CueCall& argClear) {
                if (foregroundOwned == argOwned) {
                    return false;
                }
                foregroundOwned = argOwned;
                objectLifetime.foregroundChanged(argOwned);
                if (argOwned) {
                    return false;
                }
                ++admission;
                argClear = clear();
                return true;
            }
        };
        // SKSE keeps the plugin loaded. Avoid tearing down this state during DLL detach.
        CuePage& cuePage = *new CuePage;

        // Game-thread only. The opening's object is plain data and expires with its page or load.
        std::optional<NarratorObjectSelection> openingObject;
        // The item aimed at when the chat opened, whatever the narrator allows: the CHIM menu's Make this an NPC is
        // handed it when the chat's title opens the menu, since the crosshair pick is gone by then. Game thread only.
        std::optional<NarratorObjectSelection> menuObject;
        std::uint64_t objectEpoch = 0;
        std::uint64_t objectPage = 0;
        std::uint64_t objectOpening = 0;
        std::uint64_t objectLifetimeAtOpen = 0;

        // Game-thread only. The NPC who would answer a Soulgaze scene when this opening began, with
        // its actor pinned, and why Soulgaze is not offered when it is not. Read once per opening; the
        // Soulgaze button never chooses anyone else.
        std::optional<DialogueTarget> soulgazeListener;
        std::string soulgazeProblem;
        std::string portraitProblem;
        // Game-thread only. Why Capture Visual Description is not offered in this opening, empty when it is.
        // It needs no NPC, only Soulgaze itself and a location to describe.
        std::string captureProblem;

        thread_local HANDLE foregroundStopEvent = nullptr;

        // Disable before stopping the pump. Invalidation, speaker cancellation and Prisma stay separately ordered.
        void disableNarratorForeground() noexcept {
            try {
                CueCall clear;
                std::uint64_t retired;
                {
                    std::lock_guard lock(cuePage.mutex);
                    if (!cuePage.foregroundHook) {
                        return;
                    }
                    cuePage.foregroundHook = false;
                    cuePage.foregroundOwned = false;
                    retired = cuePage.admission++;
                    clear = cuePage.clear();
                }
                PushToTalk::get().cancelNarrator(retired, "foreground_disabled");
                SpeakerManager::get().stopObsoleteNarrator();
                clear.dispatch();
            } catch (...) {
                // The admission and active cue are retired before allocating the clear message.
            }
        }

        // WinEvent supplies the window of the transition, even if focus has since returned.
        void CALLBACK narratorForegroundChanged(HWINEVENTHOOK, DWORD, HWND argWindow, LONG, LONG, DWORD, DWORD) noexcept {
            try {
                DWORD processId = 0;
                const bool owned = argWindow && GetWindowThreadProcessId(argWindow, &processId) != 0 && processId == GetCurrentProcessId();
                CueCall clear;
                std::uint64_t retired;
                {
                    std::lock_guard lock(cuePage.mutex);
                    retired = cuePage.admission;
                    if (!cuePage.foregroundHook || !cuePage.observeForeground(owned, clear)) {
                        return;
                    }
                }
                PushToTalk::get().cancelNarrator(retired, "focus_lost");
                SpeakerManager::get().stopObsoleteNarrator();
                clear.dispatch();
                spdlog::info("narrator_admission_invalidated reason=foreground_lost thread={}", GetCurrentThreadId());
            } catch (...) {
                disableNarratorForeground();
                if (foregroundStopEvent) {
                    SetEvent(foregroundStopEvent);
                }
            }
        }

        // The same thread installs the hook, pumps callbacks and unhooks. It lives until process exit.
        struct NarratorForegroundPump {
            HANDLE stopEvent = nullptr;
            std::thread worker;
            std::atomic<bool> stopping = false;

            // Keep admission closed until the queue exists and the hook reports successful installation.
            bool start() {
                stopEvent = CreateEventW(nullptr, TRUE, FALSE, nullptr);
                if (!stopEvent) {
                    return false;
                }
                try {
                    std::promise<bool> started;
                    auto ready = started.get_future();
                    worker = std::thread([this, started = std::move(started)]() mutable { run(std::move(started)); });
                    if (ready.wait_for(std::chrono::seconds(2)) == std::future_status::ready && ready.get()) {
                        return true;
                    }
                } catch (...) {
                    // A startup error follows the same rollback as a failed registration.
                }
                stop();
                return false;
            }

            // Called only for controlled rollback, outside loader, cue and speaker locks.
            void stop() {
                stopping = true;
                disableNarratorForeground();
                SetEvent(stopEvent);
                if (worker.joinable()) {
                    worker.join();
                }
                CloseHandle(std::exchange(stopEvent, nullptr));
            }

            // Wait for either shutdown or the thread's message queue without polling the game window.
            void run(std::promise<bool> argStarted) noexcept {
                foregroundStopEvent = stopEvent;
                HWINEVENTHOOK hook = nullptr;
                try {
                    MSG message{};
                    PeekMessageW(&message, nullptr, 0, 0, PM_NOREMOVE);
                    hook = SetWinEventHook(EVENT_SYSTEM_FOREGROUND, EVENT_SYSTEM_FOREGROUND,
                        nullptr, narratorForegroundChanged, 0, 0, WINEVENT_OUTOFCONTEXT);
                    bool ready = false;
                    {
                        std::lock_guard lock(cuePage.mutex);
                        ready = hook && !stopping;
                        cuePage.foregroundOwned = ready && PushToTalk::gameInForeground();
                        cuePage.foregroundHook = ready;
                    }
                    if (ready) {
                        spdlog::info("narrator_foreground_hook_ready thread={}", GetCurrentThreadId());
                    }
                    argStarted.set_value(ready);
                    while (ready) {
                        const auto wait = MsgWaitForMultipleObjectsEx(1, &stopEvent, INFINITE, QS_ALLINPUT, MWMO_INPUTAVAILABLE);
                        if (wait != WAIT_OBJECT_0 + 1) {
                            if (wait == WAIT_FAILED) {
                                spdlog::warn("narrator_admission_disabled reason=foreground_wait code={}", GetLastError());
                            }
                            break;
                        }
                        while (WaitForSingleObject(stopEvent, 0) == WAIT_TIMEOUT && PeekMessageW(&message, nullptr, 0, 0, PM_REMOVE)) {
                            if (message.message == WM_QUIT) {
                                ready = false;
                                break;
                            }
                            TranslateMessage(&message);
                            DispatchMessageW(&message);
                        }
                    }
                } catch (...) {
                    // The caller sees a broken startup promise if registration never completed.
                }
                disableNarratorForeground();
                if (hook) {
                    UnhookWinEvent(hook);
                }
                foregroundStopEvent = nullptr;
            }
        };
    }

    void ChatView::init(SubmitHandler argOnSubmit, TargetHandler argDescribeTarget, CancelHandler argOnCancel, OpenHandler argOnOpen) {
        // The key sinks are registered even without PrismaUI, so the key can say why nothing opens, and even
        // without a key, since the MCM can bind [Chat] ToggleKey and ContextKey while the game runs.
        // The first page check applies a hidden viewer, so the setting needs no page call here.
        contextVisible = Config::get().chatShowRecentContext;
        onSubmit = std::move(argOnSubmit);
        describeTarget = std::move(argDescribeTarget);
        onCancel = std::move(argOnCancel);
        onOpen = std::move(argOnOpen);
        ViewSupport::listenForKeys([](std::uint32_t argKey) {
            if (const auto toggleKey = Config::key(Hotkey::ChatToggle); toggleKey != 0 && argKey == toggleKey) {
                toggle();
            }
        });
        // Config lets no two CHIM keys share a code, so this key never also opens the chat.
        ViewSupport::listenForKeys([](std::uint32_t argKey) {
            if (const auto contextKey = Config::key(Hotkey::ChatContext); contextKey != 0 && argKey == contextKey) {
                toggleContextFromKey();
            }
        });

        prisma = UiHost::request();
        if (!prisma) {
            spdlog::warn("chat_disabled reason=prisma_missing");
            return;
        }
        view = api(prisma)->CreateView(VIEW_PATH, [](PrismaView argView) {
            UiHost::scalePage(argView);
            // Counted here, not on the game thread, so the old page is refused from this moment on.
            std::uint64_t generation;
            {
                std::lock_guard lock(cuePage.mutex);
                generation = latestDomGeneration.fetch_add(1) + 1;
                cuePage.available = false;
                cuePage.active = 0;
            }
            UiHost::postFromPageCallback([generation]() { onDomReady(generation); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            spdlog::error("chat_disabled reason=view_create_failed path={}", VIEW_PATH);
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        UiHost::bindVrShortcut(view, UiHost::VrShortcut::Chat, &ChatView::toggle);
        api(prisma)->RegisterJSListener(view, COMMAND_FUNCTION, [](const char* argJson) {
            const auto originEpoch = LoadEpoch::ready();
            const auto generation = latestDomGeneration.load();
            const auto json = Text::from(argJson);
            const auto command = nlohmann::json::parse(json, nullptr, false);
            const auto action = command.is_object() ? command.find("action") : command.end();
            if (action != command.end() && (*action == "narratorCueReady" || *action == "narratorCueRendered")) {
                std::lock_guard lock(cuePage.mutex);
                if (generation == latestDomGeneration.load() && cuePage.validCue(cuePage.active, generation) &&
                    command.contains("page") && command["page"] == cuePage.page &&
                    command.contains("cue") && command["cue"] == std::to_string(cuePage.active) &&
                    cuePage.epoch == originEpoch && LoadEpoch::isReady(originEpoch) && std::chrono::steady_clock::now() < cuePage.deadline) {
                    if (*action == "narratorCueReady" && cuePage.state == CueState::Offered) {
                        cuePage.state = CueState::Ready;
                    } else if (*action == "narratorCueRendered" && cuePage.state == CueState::Pending) {
                        cuePage.state = CueState::Rendered;
                    }
                }
                return;
            }
            // Copied before leaving PrismaUI's thread; the page's string is not ours to keep. The game
            // being played and the page load are noted now, so a command that waits across a game load
            // or a page load is refused.
            UiHost::postFromPageCallback([json, originEpoch, generation]() {
                onCommand(json, originEpoch, generation);
            });
        });
        auto foreground = std::unique_ptr<NarratorForegroundPump>(new (std::nothrow) NarratorForegroundPump);
        if (foreground && foreground->start()) {
            // No SKSE unload callback is available. Never join from a static destructor or DllMain.
            static_cast<void>(foreground.release());
        } else {
            spdlog::warn("narrator_admission_disabled reason=foreground_hook_start");
        }
        spdlog::info("chat_view_created path={} toggle_key={}", VIEW_PATH, Config::key(Hotkey::ChatToggle));
    }

    // The first loading-menu close establishes a baseline. Treat unknown menu opens as blocking.
    // A passive overlay another mod keeps open over the world (GRIP_Overlay, for example) does not pause the
    // game, show the cursor, take input or stop lower menus, so it is never counted: it would otherwise hold
    // narrator speech, the bored minute and Director moments back for as long as it stays open.
    void ChatView::onNarratorMenu(std::string_view argName, bool argOpening) {
        if (argOpening) {
            auto* ui = RE::UI::GetSingleton();
            const auto menu = ui ? ui->GetMenu(RE::BSFixedString(std::string(argName))) : nullptr;
            using Flag = RE::UI_MENU_FLAGS;
            if (menu && !menu->menuFlags.any(Flag::kPausesGame, Flag::kUsesCursor, Flag::kUsesMenuContext, Flag::kModal,
                    Flag::kUpdateUsesCursor)) {
                spdlog::info("narrator_menu_ignored name={} reason=passive_overlay flags={:#x}", argName, menu->menuFlags.underlying());
                return;
            }
        }
        CueCall clear;
        std::uint64_t retired;
        {
            std::lock_guard lock(cuePage.mutex);
            retired = cuePage.admission;
            if (!cuePage.observeMenu(argName, argOpening, clear)) {
                return;
            }
        }
        PushToTalk::get().cancelNarrator(retired, "menu");
        SpeakerManager::get().stopObsoleteNarrator();
        clear.dispatch();
        spdlog::info("narrator_admission_invalidated reason=menu_open");
    }

    // Capture at input submission, before any network wait.
    std::uint64_t ChatView::narratorAdmission() {
        std::lock_guard lock(cuePage.mutex);
        return cuePage.turnAllowed() && cuePage.foregroundOwned && PushToTalk::gameInForeground() ? cuePage.admission : 0;
    }

    // A menu close or foreground regain can admit a fresh input only.
    bool ChatView::narratorAdmissionCurrent(std::uint64_t argGeneration) {
        std::lock_guard lock(cuePage.mutex);
        return cuePage.admissionCurrent(argGeneration);
    }

    // The input callback reads only the closed-chat, menu and foreground state published here.
    std::uint64_t ChatView::narratorVoiceAdmission() {
        std::lock_guard lock(cuePage.mutex);
        return cuePage.voiceAllowed() && cuePage.admissionCurrent(cuePage.admission) ? cuePage.admission : 0;
    }

    std::string ChatView::narratorVoiceBlocker() {
        // The same checks as narratorVoiceAdmission, named in order; every menu still counted as open is listed.
        std::lock_guard lock(cuePage.mutex);
        if (!cuePage.menusKnown) {
            return "menus_unknown";
        }
        if (!cuePage.blockingMenus.empty()) {
            std::string names;
            for (const auto& name : cuePage.blockingMenus) {
                names += (names.empty() ? "" : "+") + name;
            }
            return "menus:" + names;
        }
        if (!cuePage.available) {
            return "page_unavailable";
        }
        if (cuePage.chatFocused) {
            return "chat_focused";
        }
        return cuePage.admissionCurrent(cuePage.admission) ? std::string() : std::string("foreground");
    }

    bool ChatView::narratorVoiceAdmissionCurrent(std::uint64_t argGeneration) {
        std::lock_guard lock(cuePage.mutex);
        return cuePage.voiceAllowed() && cuePage.admissionCurrent(argGeneration);
    }

    // Read under the same lock that increments it on every blocking menu, focus loss and hook shutdown.
    std::uint64_t ChatView::narratorAdmissionWitness() {
        std::lock_guard lock(cuePage.mutex);
        return cuePage.foregroundHook && cuePage.foregroundOwned && PushToTalk::gameInForeground() ? cuePage.admission : 0;
    }

    void ChatView::onDomReady(std::uint64_t argGeneration) {
        // Only the newest reported load is taken in. An older one arriving late, or one replaced before
        // its turn, changes nothing: the newer load's own task does the work.
        if (argGeneration <= domGeneration || argGeneration != latestDomGeneration.load()) {
            spdlog::info("chat_page_load_ignored reason=replaced generation={}", argGeneration);
            return;
        }
        // Each page load gets a new opening, so nothing of the previous page can act on this one. A
        // window left open over a reloaded page is closed to give the keyboard back.
        domReady = true;
        pageCompatible = false;
        pageChecked = false;
        domGeneration = argGeneration;
        ++suggestionGeneration;
        domPageId.clear();
        openingObject.reset();
        api(prisma)->Hide(view);
        ++openingSequence;
        if (isOpen) {
            close();
        }
        // The page must be this plugin's chat.js: an older CHIM chat page (left in another mod or
        // folder) never answers our commands and would keep keyboard focus with no way to close it.
        // PrismaUI's callback cannot carry data, so the script echoes this page load's generation after
        // the version ("14/3"); an answer for a page replaced since is ignored.
        const auto script = std::string(PAGE_CHECK_SCRIPT) + " + '/" + std::to_string(domGeneration) + "'";
        api(prisma)->Invoke(view, script.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                // The result may come back as plain text or as a JSON string.
                auto answer = result;
                if (answer.size() >= 2 && answer.front() == '"' && answer.back() == '"') {
                    answer = answer.substr(1, answer.size() - 2);
                }
                // Only an answer for the page load taken in last, and not replaced since, counts.
                const auto separator = answer.rfind('/');
                if (separator == std::string::npos || answer.substr(separator + 1) != std::to_string(domGeneration) || !isCurrentPage(domGeneration)) {
                    spdlog::info("chat_page_check_ignored reason=other_page found={}", result);
                    return;
                }
                const auto pageSeparator = answer.find('/');
                const auto page = pageSeparator < separator ? answer.substr(pageSeparator + 1, separator - pageSeparator - 1) : std::string();
                pageCompatible = answer.substr(0, pageSeparator) == PAGE_VERSION && !page.empty() &&
                    page.size() <= MAX_PAGE_ID_LENGTH && page.find_first_not_of("0123456789abcdef") == std::string::npos;
                pageChecked = true;
                if (!pageCompatible) {
                    spdlog::error("chat_disabled reason=page_version_mismatch expected={} found={}", PAGE_VERSION, result);
                    return;
                }
                domPageId = page;
                // If the save became ready first, its history had no page to receive it yet.
                if (const auto session = LoadEpoch::sessionOf(LoadEpoch::ready())) {
                    showRecentLines(*session);
                }
                // A reloaded page shows the viewer again by itself; the player's choice is repeated.
                setContextVisible(contextVisible);
                // The compatible page starts unfocused, showing only its passive Recent Context viewer. Only JavaScript toggles its panels.
                api(prisma)->Show(view);
                std::lock_guard lock(cuePage.mutex);
                if (!isCurrentPage(domGeneration)) {
                    return;
                }
                cuePage.bridge = api(prisma);
                cuePage.view = view;
                cuePage.page = page;
                cuePage.generation = domGeneration;
                cuePage.available = !isOpen;
            });
        });
    }

    // Offers an identity without private text to the compatible, closed page of the current game.
    std::uint64_t ChatView::offerNarratorCue(std::uint64_t argEpoch, std::uint64_t argAdmission, std::chrono::steady_clock::time_point argDeadline) {
        using namespace std::chrono;
        CueCall clear;
        CueCall offer;
        std::uint64_t id;
        {
            std::lock_guard lock(cuePage.mutex);
            if (!cuePage.available || !cuePage.turnAllowed() || !cuePage.blockingMenus.empty() || argAdmission != cuePage.admission ||
                !PushToTalk::gameInForeground() || cuePage.generation != latestDomGeneration.load() || !LoadEpoch::isReady(argEpoch) ||
                steady_clock::now() >= argDeadline) {
                return 0;
            }
            clear = cuePage.clear();
            id = cuePage.active = ++cuePage.sequence;
            cuePage.epoch = argEpoch;
            cuePage.deadline = argDeadline;
            cuePage.state = CueState::Offered;
            offer = {cuePage.bridge, cuePage.view, "chimChatOfferCue",
                nlohmann::json{{"page", cuePage.page}, {"cue", std::to_string(id)}}.dump()};
        }
        clear.dispatch();
        offer.dispatch();
        return id;
    }

    // The speaker rechecks its operation before sending text to the page that accepted the offer.
    bool ChatView::showNarratorCue(std::uint64_t argCue, const std::string& argText) {
        using namespace std::chrono;
        CueCall show;
        {
            std::lock_guard lock(cuePage.mutex);
            const auto remaining = cuePage.deadline - steady_clock::now();
            if (cuePage.state != CueState::Ready || !cuePage.validCue(argCue, latestDomGeneration.load()) ||
                remaining <= steady_clock::duration::zero()) {
                return false;
            }
            cuePage.state = CueState::Pending;
            const auto expires = duration_cast<milliseconds>(system_clock::now().time_since_epoch() + remaining).count();
            show = {cuePage.bridge, cuePage.view, "chimChatShowCue",
                nlohmann::json{{"page", cuePage.page}, {"cue", std::to_string(argCue)}, {"expires", expires}, {"text", argText}}
                    .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace)};
        }
        show.dispatch();
        return true;
    }

    // Rechecks the page and load while waiting and again before admitting output.
    ChatView::CueState ChatView::narratorCueState(std::uint64_t argCue) {
        std::lock_guard lock(cuePage.mutex);
        if (!cuePage.validCue(argCue, latestDomGeneration.load())) {
            return CueState::Unavailable;
        }
        return cuePage.state;
    }

    // Caller owns the speaker lock. Only the local audio start runs under the cue lock.
    void ChatView::admitNarratorOutput(std::uint64_t argCue, const std::function<void()>& argStart) {
        std::lock_guard lock(cuePage.mutex);
        if (cuePage.state == CueState::Rendered && cuePage.validCue(argCue, latestDomGeneration.load())) {
            argStart();
        }
    }

    // Order a local checkpoint mutation or queue insertion with admission invalidation.
    bool ChatView::withNarratorAdmission(std::uint64_t argGeneration, bool argVoice, const std::function<bool()>& argWork) {
        std::lock_guard lock(cuePage.mutex);
        return cuePage.admissionCurrent(argGeneration) && (!argVoice || cuePage.voiceAllowed()) && argWork();
    }

    // An obsolete speaker can clear only its own cue.
    void ChatView::clearNarratorCue(std::uint64_t argCue) {
        CueCall clear;
        {
            std::lock_guard lock(cuePage.mutex);
            if (argCue != 0 && cuePage.active == argCue) {
                clear = cuePage.clear();
            }
        }
        clear.dispatch();
    }

    void ChatView::addLine(const std::string& argSpeaker, const std::string& argText, const char* argKind, bool argHistory, const std::string& argLineKey) {
        // The log keeps lines even while the window is hidden, so they are there when it opens. Each
        // line carries the local epoch it is shown in, so the page can drop one of a game already ended.
        callPage(ADD_LINE_FUNCTION, nlohmann::json{{"speaker", Text::limit(argSpeaker, 128)}, {"text", Text::limit(argText, MAX_LINE_LENGTH)}, {"kind", argKind},
                                        {"context", std::to_string(LoadEpoch::current())}, {"history", argHistory}, {"lineKey", argLineKey},
                                        {"vanillaDialogue", VanillaDialogue::isEnabled()}}
                                        .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::showRecentLines(const LoadSession& argSession) {
        // The same public history read the deletion check makes; its items come newest first. Only the answer for
        // the game still being played is shown, at most RECENT_LINES of it.
        if (!pageCompatible || !isCurrentPage(domGeneration)) {
            return;
        }
        static constexpr std::size_t RECENT_LINES = 30;
        const auto body = nlohmann::json{{"type", "history.read"}, {"include_vanilla", true},
            {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId}};
        ApiClient::get().post("/api/v1/context/history", body, [argSession, generation = domGeneration](const ApiResponse& argResponse) {
            const auto response = argResponse;
            ViewSupport::onGameThread([response, argSession, generation]() {
                if (!isCurrentPage(generation) || !LoadEpoch::matches(argSession)) {
                    return;
                }
                const auto& data = response.body;
                if (response.status != 200 || !data.is_object() || !data.contains("items") ||
                    !data["items"].is_array()) {
                    spdlog::warn("chat_history_read_failed status={}", response.status);
                    return;
                }
                const auto& items = data["items"];
                const auto count = (std::min)(items.size(), RECENT_LINES);
                for (std::size_t index = count; index-- > 0;) {
                    const auto& item = items[index];
                    if (!item.is_object() || !item.contains("speaker") || !item["speaker"].is_string() || !item.contains("text") ||
                        !item["text"].is_string()) {
                        continue;
                    }
                    const auto kind = item.find("kind");
                    if (kind == item.end() || (*kind != "player" && *kind != "npc" && *kind != "vanilla-player" && *kind != "vanilla-npc")) {
                        continue;
                    }
                    const auto id = item.find("id");
                    const auto key = id != item.end() && id->is_number_integer() && *id > 0 ? "event:" + id->dump() : std::string();
                    addLine(Text::limit(item["speaker"].get<std::string>(), 128), Text::limit(item["text"].get<std::string>(), MAX_LINE_LENGTH),
                        kind->get_ref<const std::string&>().c_str(), true, key);
                }
            });
        }, argSession.localEpoch);
    }

    void ChatView::clearContext() {
        // Only the public lines and their New context marker go; the private narrator, the status line
        // and a typed draft are left to their own rules. No page id is sent: it is unknown until the page
        // was checked, and lines shown before that must be cleared too.
        callPage(CLEAR_CONTEXT_FUNCTION, nlohmann::json{{"context", std::to_string(LoadEpoch::current())}}.dump());
    }

    void ChatView::setContextVisible(bool argVisible) {
        // The page stays shown either way: the narrator cue and the focused chat live in it too.
        contextVisible = argVisible;
        callPage(SET_CONTEXT_VISIBLE_FUNCTION, nlohmann::json{{"page", domPageId}, {"visible", argVisible},
            {"corner", Papyrus::contextCorner()}}.dump());
    }

    void ChatView::toggleContextFromKey() {
        // A focused view may be taking text, and a game menu means the player is not playing; both keep
        // the viewer as it is. setContextVisible() only reaches a page that passed its version check.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !pageChecked || !pageCompatible || api(prisma)->HasAnyActiveFocus() ||
            ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused())) {
            return;
        }
        setContextVisible(!contextVisible);
        spdlog::info("chat_context_toggled visible={} source=key", contextVisible);
    }

    void ChatView::setStatus(const std::string& argText) {
        // Like the log, the status is kept while the window is hidden.
        callPage(SET_STATUS_FUNCTION, nlohmann::json{{"text", Text::limit(argText, MAX_LINE_LENGTH)}}.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    // Do not exempt an unrelated menu that opened over Chat.
    bool ChatView::holdsChatPause() {
        return isOpen && prisma && view && api(prisma)->HasFocus(view) && !ViewSupport::isGameMenuBlocking();
    }

    const NarratorObjectSelection* ChatView::objectSelection() {
        // A snapshot cannot survive a load or page replacement, or authorize work outside this paused UI.
        if (!ActorCondition::onMainThread()) {
            return nullptr;
        }
        if (objectEpoch != LoadEpoch::current()) {
            openingObject.reset();
        }
        auto* ui = RE::UI::GetSingleton();
        if (!isOpen || !prisma || !view || !openingObject || objectOpening != openingSequence ||
            objectPage != domGeneration || !isCurrentPage(objectPage) || !LoadEpoch::isReady(objectEpoch) ||
            !api(prisma)->HasFocus(view) || !ui || !ui->GameIsPaused() || narratorAdmission() == 0) {
            return nullptr;
        }
        // Sample retirement last: a loss/menu event during the checks above cannot revive this borrow.
        if (objectLifetimeAtOpen != objectLifetime.generation.load()) {
            openingObject.reset();
            return nullptr;
        }
        return &*openingObject;
    }

    // The HTTP callback only queues plain values. The current game and opening decide whether to show them.
    void ChatView::refreshObjectHistory(std::uint64_t argEpoch, std::string argCheckpoint, std::string argObject) {
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return;
        }
        GameTask::add(tasks, [epoch = argEpoch, checkpoint = std::move(argCheckpoint), object = std::move(argObject)]() {
            const auto session = LoadEpoch::sessionOf(epoch);
            const auto current = session ? NarratorCheckpoint::view(*session) : nullptr;
            if (!isOpen || !isCurrentPage(domGeneration) || !current || current->token != checkpoint ||
                current->addressedId != object || NarratorDialogue::targetObject(*session) != object) {
                return;
            }
            const nlohmann::json data{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                {"token", std::to_string(epoch)}, {"checkpoint", checkpoint}, {"object", object},
                {"history", current->addressedHistory}};
            callPage("chimChatSetObjectHistory", data.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
        });
    }

    void ChatView::toggle() {
        // Ignored while a game menu is open, so the key does not fight the inventory or the console.
        if (isOpen) {
            close();
            return;
        }
        // The CHIM menu pauses the game itself, so the key takes over from it before the pause check.
        if (openFromMenu()) {
            return;
        }
        // While a book is open, the key asks the nearest NPC to summarize it instead; with Shift held it asks
        // the selected narrator to read the book. Shift is sampled now, on the key's own event.
        const bool shift = (GetAsyncKeyState(VK_SHIFT) & 0x8000) != 0;
        if (shift ? BookReads::onNarratorReadKey() : BookReads::onChatKey()) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (ui && ui->GameIsPaused()) {
            return;
        }
        open();
    }

    bool ChatView::openFromMenu() {
        // The menu closes first, so two CHIM windows never hold the keyboard together. If the chat then
        // cannot open, the game simply goes on: the menu is not brought back.
        if (isOpen || !MasterMenuView::releaseFocus()) {
            return false;
        }
        open();
        return true;
    }

    void ChatView::vrCommand(std::uint64_t argEpoch, bool argNarrator) {
        // The native question must belong to this load and receive an explicit positive answer.
        if (argNarrator) {
            if (const auto session = LoadEpoch::sessionOf(argEpoch)) {
                const bool leave = NarratorDialogue::isTarget(*session);
                switchTarget(*session, leave ? TalkTarget::NPC : TalkTarget::NARRATOR, {});
                RE::SendHUDMessage::ShowHUDMessage(leave ? "CHIM: NPC conversation." : "CHIM: Private narrator conversation.");
            }
        } else if (!ConfirmationView::openAction(argEpoch, argEpoch, "Stop all CHIM orders and replies?",
                       [](std::uint64_t token, std::uint64_t epoch, bool accepted) {
                           if (accepted) {
                               onOrderCommand("halt", token, epoch);
                           }
                       })) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Cannot confirm Halt AI Actions right now.");
        }
    }

    void ChatView::cancelPlayerWork(std::uint64_t argEpoch) {
        // The same work as Cancel reply, refused for a game other than the one being played.
        if (!LoadEpoch::isReady(argEpoch)) {
            spdlog::info("chat_command_refused action=cancel reason=other_game");
            return;
        }
        if (const auto session = LoadEpoch::sessionOf(argEpoch)) {
            NarratorDialogue::cancel(*session);
            AssistantDialogue::cancel(*session, "player_cancel");
        }
        if (onCancel) {
            onCancel();
        }
    }

    void ChatView::switchTarget(const LoadSession& argSession, TalkTarget argTarget, const std::string& argObject, bool argGroup) {
        // A take recorded for the old target must not be sent to the new one.
        PushToTalk::get().cancel("chat_target_changed");
        const bool narrator = argTarget == TalkTarget::NARRATOR;
        if (!narrator) {
            NarratorDialogue::cancel(argSession);
        }
        // The assistant is cleared before the narrator is set, so the two are never addressed together.
        AssistantDialogue::setTarget(argSession, argTarget == TalkTarget::ASSISTANT);
        NarratorDialogue::setTarget(argSession, narrator, argObject, argGroup);
    }

    void ChatView::onOrderCommand(const std::string& argAction, std::uint64_t argToken, std::uint64_t argOriginEpoch) {
        // Both need the game the opening was made in; the order itself applies when the game runs again.
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch) {
            spdlog::info("chat_command_refused action={} reason=other_game", argAction);
            return;
        }
        if (argAction == "halt") {
            cancelPlayerWork(argOriginEpoch);
            if (!CompanionOrders::get().requestHalt()) {
                setStatus("Companion orders are unavailable in this game; replies were stopped.");
                return;
            }
            setStatus("Halting every CHIM order. The NPCs return to their own behaviour when the game resumes.");
            return;
        }
        // Wait Here and Follow Me go to the NPC who would answer when the chat opened, pinned like Soulgaze's.
        const bool wait = argAction == "wait";
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        const auto actor = soulgazeListener ? soulgazeListener->listenerHandle.get() : RE::NiPointer<RE::Actor>();
        if (!session || !actor) {
            setStatus(wait ? "Look at an AI-enabled NPC, then open the chat to tell it to wait."
                           : "Look at an AI-enabled NPC, then open the chat to tell it to follow you.");
            return;
        }
        const std::string name = Text::limit(soulgazeListener->listenerName, MAX_LABEL_LENGTH);
        const auto verb = wait ? CompanionOrderCommand::Verb::WAIT : CompanionOrderCommand::Verb::FOLLOW;
        if (!CompanionOrders::get().queuePlayerOrder(*actor, verb, *session)) {
            setStatus(name + " can't take that order right now.");
            return;
        }
        // The order applies on the next player update, so the chat gives the game back at once.
        close();
        const auto notice = "CHIM: " + name + (wait ? " will wait here." : " will follow you.");
        RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
    }

    void ChatView::onContinue(std::uint64_t argToken, std::uint64_t argOriginEpoch, const std::string& argPage, std::uint64_t argNote) {
        // Like a typed line, it belongs to the game the opening was made in and goes to the NPCs only.
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch) {
            spdlog::info("chat_command_refused action=continue reason=other_game");
            setStatus("The game changed. Open the chat again to continue the conversation.");
            return;
        }
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (session && (NarratorDialogue::isTarget(*session) || AssistantDialogue::isTarget(*session))) {
            setStatus("Continue Speaking is for NPCs. Switch back to the NPCs first.");
            return;
        }
        // A push-to-talk take still being transcribed would answer after this turn, so it ends first.
        PushToTalk::get().cancel("continue_speaking");
        // Inject & Chat names the note it just posted; only the remembered, posted note of that page is named.
        std::string sceneNote;
        if (argNote != 0 && argPage == noteReceiptPage && argNote == noteReceiptRequest && noteReceiptOutcome == "posted") {
            sceneNote = noteReceiptId;
        } else if (argNote != 0) {
            spdlog::info("chat_continue_scene_note_unknown request={}", argNote);
        }
        if (DialogueRequests::sendContinue(session, sceneNote)) {
            // An NPC turn is newer than a narrator reading still waiting to start, as after a typed line.
            NarratorDialogue::retireBook("npc_turn");
            spdlog::info("chat_continue_speaking_queued");
            // Like a sent line, the chat closes so the player watches the reply in the game; it is not reopened.
            close();
        }
    }

    void ChatView::onSmartWait(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
        std::uint64_t argOriginEpoch) {
        // Like a typed line, it belongs to the game the opening was made in. It needs the chat in front with no game
        // menu open, so the Wait menu never opens over another one.
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch || !session) {
            spdlog::info("chat_command_refused action=smartWait reason=other_game");
            reportOutcome(argPage, argRequest, "other_game");
            setStatus("The game changed. Open the chat again to use Smart Wait.");
            return;
        }
        if (!api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
            spdlog::info("chat_command_refused action=smartWait reason=not_focused");
            reportOutcome(argPage, argRequest, "not_sent");
            setStatus("Smart Wait needs the chat in front with no other menu open.");
            return;
        }
        std::string problem;
        if (!SmartWait::begin(*session, argText, problem)) {
            spdlog::info("chat_command_refused action=smartWait reason=refused");
            reportOutcome(argPage, argRequest, "not_sent");
            setStatus(problem);
            return;
        }
        // The page clears the box on "accepted"; the chat then gives the keyboard and the pause back, and the Wait
        // menu opens once the game runs again. A push-to-talk take would answer into the wait, so it ends first.
        reportOutcome(argPage, argRequest, "accepted");
        PushToTalk::get().cancel("smart_wait");
        close();
        RE::SendHUDMessage::ShowHUDMessage("CHIM: Smart Wait. Choose how long to wait.", nullptr, false);
    }

    void ChatView::onPerform(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
        std::uint64_t argOriginEpoch) {
        // Like a typed line, it belongs to the game the opening was made in.
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch || !session) {
            spdlog::info("chat_command_refused action=perform reason=other_game");
            reportOutcome(argPage, argRequest, "other_game");
            setStatus("The game changed. Open the chat again to perform.");
            return;
        }
        std::string problem;
        if (!PlayerSong::begin(*session, argText, problem)) {
            spdlog::info("chat_command_refused action=perform reason=refused");
            reportOutcome(argPage, argRequest, "not_sent");
            setStatus(problem);
            return;
        }
        // The song takes a while to compose; the player waits in the game, where the notices and the song arrive.
        reportOutcome(argPage, argRequest, "accepted");
        close();
    }

    void ChatView::onLineDeliveryCommand(const std::string& argSpeech, const std::string& argMood, const std::string& argCustomMood) {
        if (!argSpeech.empty() && !PlayerLineDelivery::setSpeechMode(argSpeech)) {
            spdlog::warn("chat_command_ignored action=lineDelivery reason=unknown_speech_mode");
        }
        // A typed mood comes as mood "custom" with its text; one the server would refuse keeps the mood in use.
        if (argMood == PlayerLineDelivery::CUSTOM_MOOD) {
            if (!PlayerLineDelivery::setCustomMood(argCustomMood)) {
                spdlog::warn("chat_command_ignored action=lineDelivery reason=invalid_custom_mood");
            }
        } else if (!argMood.empty() && !PlayerLineDelivery::setMood(argMood)) {
            spdlog::warn("chat_command_ignored action=lineDelivery reason=unknown_mood");
        }
        spdlog::info("player_line_delivery_chosen speech_mode={} player_mood={}", PlayerLineDelivery::speechMode(), PlayerLineDelivery::mood());
        showLineDelivery();
        // The Speech mode sets how far the line carries, so who answers (with Wait Here and Follow Me) and the group
        // list are worked out and shown again, as a target change does; the chat stays open.
        if (isOpen) {
            prepareOpening();
        }
        publishGroup(LoadEpoch::current());
    }

    void ChatView::readModelMode() {
        // Asked once per opening. The answer counts only for the page load it was asked for; the mode is
        // a server-wide setting, so it is kept even when the window closed meanwhile.
        const auto page = domGeneration;
        const bool queued = ApiClient::get().get(std::string("/api/v1/edit/config/") + MODEL_KEY, [page](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, status = argResponse.status, body = argResponse.body]() {
                if (page != domGeneration || modelWriting) {
                    return;
                }
                const auto item = body.is_object() ? body.value("item", nlohmann::json()) : nlohmann::json();
                const auto value = item.is_object() ? item.value("value", nlohmann::json()) : nlohmann::json();
                // Only well-formed entries are kept: the page builds its tiles from them.
                const auto listed = body.is_object() ? body.value("modes", nlohmann::json()) : nlohmann::json();
                modelModes = nlohmann::json::array();
                for (const auto& mode : listed.is_array() ? listed : nlohmann::json::array()) {
                    const auto text = [&mode](const char* argKey) {
                        const auto found = mode.is_object() ? mode.find(argKey) : mode.end();
                        return mode.is_object() && found != mode.end() && found->is_string() ? found->get<std::string>() : std::string();
                    };
                    const auto key = text("key");
                    if (key.empty() || key.size() > MAX_MODE_KEY_LENGTH || key == ROTATE_MODE || modelModes.size() >= MAX_MODEL_MODES) {
                        continue;
                    }
                    modelModes.push_back({{"key", key}, {"name", Text::limit(text("name"), MAX_MODE_NAME_BYTES)},
                        {"icon", Text::limit(text("icon"), MAX_MODE_KEY_LENGTH)}, {"color", Text::limit(text("color"), 7)}});
                }
                modelKnown = status == 200 && item.value("key", std::string()) == MODEL_KEY && value.is_string() &&
                    modelModeOffered(value.get<std::string>());
                if (modelKnown) {
                    modelMode = value.get<std::string>();
                    modelStored = item.value("source", std::string()) == "global";
                } else {
                    spdlog::warn("chat_model_mode_unknown status={}", status);
                }
                showModelMode({});
            });
        });
        if (!queued) {
            modelKnown = false;
            showModelMode({});
        }
    }

    void ChatView::onModelCommand(const std::string& argMode) {
        // The server changes the mode only while the value this opening read is still stored, so two
        // editors never overwrite each other unseen.
        if (!modelModeOffered(argMode)) {
            spdlog::warn("chat_command_ignored action=llmMode reason=unknown_mode");
            showModelMode({});
            return;
        }
        if (!modelKnown || modelWriting) {
            showModelMode(modelWriting ? "The last LLM Model change is still waiting for the server." : "The server has not reported the LLM Model yet.");
            return;
        }
        if (argMode == modelMode) {
            showModelMode({});
            return;
        }
        nlohmann::json body = {{"present", true}, {"value", argMode},
            {"expected", {{"present", modelStored}, {"value", modelStored ? nlohmann::json(modelMode) : nlohmann::json()}}}};
        modelWriting = true;
        const bool queued = ApiClient::get().patch(std::string("/api/v1/edit/config/") + MODEL_KEY, std::move(body),
            [argMode](const ApiResponse& argResponse) {
                const auto& answer = argResponse.body;
                const auto item = answer.is_object() ? answer.value("item", nlohmann::json()) : nlohmann::json();
                const bool saved = argResponse.status == 200 && item.is_object() && item.value("key", std::string()) == MODEL_KEY &&
                    item.value("value", nlohmann::json()) == argMode && item.value("source", std::string()) == "global";
                ViewSupport::onGameThread([argMode, saved, status = argResponse.status]() {
                    modelWriting = false;
                    spdlog::info("chat_model_mode_saved mode={} saved={} status={}", argMode, saved, status);
                    if (saved) {
                        modelMode = argMode;
                        modelStored = true;
                        showModelMode({});
                        return;
                    }
                    // A refused or unclear answer: what the server now holds is read again and shown.
                    showModelMode("The server did not change the LLM Model.");
                    readModelMode();
                });
            },
            // A load withdraws the change before it is sent; the answer then reads the mode again.
            LoadEpoch::current(), []() { return true; });
        if (!queued) {
            modelWriting = false;
            showModelMode("The LLM Model change could not be sent. Try again.");
        }
    }

    void ChatView::readSpectator() {
        // Asked once per opening and kept for the page load it was asked for, like the LLM Model.
        const auto page = domGeneration;
        const bool queued = ApiClient::get().get(std::string("/api/v1/edit/config/") + SPECTATOR_KEY, [page](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, status = argResponse.status, body = argResponse.body]() {
                if (page != domGeneration || spectatorWriting) {
                    return;
                }
                const auto item = body.is_object() ? body.value("item", nlohmann::json()) : nlohmann::json();
                const auto value = item.is_object() ? item.value("value", nlohmann::json()) : nlohmann::json();
                spectatorKnown = status == 200 && item.value("key", std::string()) == SPECTATOR_KEY && value.is_boolean();
                if (spectatorKnown) {
                    spectatorOn = value.get<bool>();
                    spectatorStored = item.value("source", std::string()) == "global";
                } else {
                    spdlog::warn("chat_spectator_unknown status={}", status);
                }
                showSpectator({});
            });
        });
        if (!queued) {
            spectatorKnown = false;
            showSpectator({});
        }
    }

    void ChatView::onSpectatorCommand(const nlohmann::json& argEnabled) {
        // The server changes the value only while the one this opening read is still stored.
        if (!argEnabled.is_boolean()) {
            spdlog::warn("chat_command_ignored action=spectator reason=not_boolean");
            showSpectator({});
            return;
        }
        const bool wanted = argEnabled.get<bool>();
        if (!spectatorKnown || spectatorWriting) {
            showSpectator(spectatorWriting ? "The last Spectator change is still waiting for the server." : "The server has not reported Spectator yet.");
            return;
        }
        if (wanted == spectatorOn) {
            showSpectator({});
            return;
        }
        nlohmann::json body = {{"present", true}, {"value", wanted},
            {"expected", {{"present", spectatorStored}, {"value", spectatorStored ? nlohmann::json(spectatorOn) : nlohmann::json()}}}};
        spectatorWriting = true;
        const bool queued = ApiClient::get().patch(std::string("/api/v1/edit/config/") + SPECTATOR_KEY, std::move(body),
            [wanted](const ApiResponse& argResponse) {
                const auto& answer = argResponse.body;
                const auto item = answer.is_object() ? answer.value("item", nlohmann::json()) : nlohmann::json();
                const bool saved = argResponse.status == 200 && item.is_object() && item.value("key", std::string()) == SPECTATOR_KEY &&
                    item.value("value", nlohmann::json()) == wanted && item.value("source", std::string()) == "global";
                ViewSupport::onGameThread([wanted, saved, status = argResponse.status]() {
                    spectatorWriting = false;
                    spdlog::info("chat_spectator_saved enabled={} saved={} status={}", wanted, saved, status);
                    if (saved) {
                        spectatorOn = wanted;
                        spectatorStored = true;
                        showSpectator({});
                        return;
                    }
                    // A refused or unclear answer: what the server now holds is read again and shown.
                    showSpectator("The server did not change Spectator.");
                    readSpectator();
                });
            },
            // A load withdraws the change before it is sent; the answer then reads the value again.
            LoadEpoch::current(), []() { return true; });
        if (!queued) {
            spectatorWriting = false;
            showSpectator("The Spectator change could not be sent. Try again.");
        }
    }

    void ChatView::showSpectator(const std::string& argProblem) {
        // null tells the page the value is unknown or waiting, so the switch stays disabled rather than guessing.
        callPage(SET_SPECTATOR_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                             {"enabled", spectatorKnown && !spectatorWriting ? nlohmann::json(spectatorOn) : nlohmann::json()},
                                             {"problem", argProblem}}
                                             .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::onDeleteCommand(const std::string& argAction, const nlohmann::json& argCommand, std::uint64_t argToken, std::uint64_t argOriginEpoch) {
        // The page asks only after the player pressed twice. The result goes to the Recent Context as a
        // system line, and to the page so it can take the deleted lines out and free its controls.
        const auto request = argCommand.value("request", nlohmann::json());
        const auto session = LoadEpoch::isReady(argOriginEpoch) && argToken == argOriginEpoch ? LoadEpoch::sessionOf(argOriginEpoch) : std::nullopt;
        const auto page = domPageId;
        const auto opening = std::to_string(openingSequence);
        auto report = [page, opening, request](const nlohmann::json& argResult) {
            const auto message = argResult.value("message", std::string());
            if (!message.empty()) {
                addLine({}, message, "system");
            }
            auto data = argResult;
            data["page"] = page;
            data["opening"] = opening;
            data["request"] = request;
            callPage(DELETE_RESULT_FUNCTION, data.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
        };
        if (!session || !request.is_string() || request.get<std::string>().size() > MAX_PAGE_ID_LENGTH) {
            spdlog::info("chat_command_refused action={} reason=other_game", argAction);
            report({{"mode", argAction == "deleteLine" ? "line" : "recent"}, {"outcome", "other_game"}, {"deleted", nlohmann::json::array()},
                {"message", "Load a game before deleting conversation lines."}});
            return;
        }
        if (argAction == "deleteEvents") {
            const auto count = argCommand.value("count", nlohmann::json());
            ChatEventDelete::deleteRecent(*session, count.is_number_integer() ? count.get<int>() : 0, report);
            return;
        }
        const auto kind = argCommand.value("kind", nlohmann::json());
        const auto text = argCommand.value("text", nlohmann::json());
        const auto key = argCommand.find("lineKey");
        ChatEventDelete::deleteLine(*session,
            {kind.is_string() ? kind.get<std::string>() : std::string(), text.is_string() ? Text::limit(text.get<std::string>(), MAX_LINE_LENGTH) : std::string()},
            key != argCommand.end() && key->is_string() ? key->get<std::string>() : std::string(), report);
    }

    void ChatView::showModelMode(const std::string& argProblem) {
        // "" tells the page the mode is unknown, so the control stays disabled rather than guessing.
        callPage(SET_MODEL_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                         {"mode", modelKnown ? modelMode : std::string()}, {"modes", modelModes}, {"problem", argProblem}}
                                         .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    bool ChatView::modelModeOffered(const std::string& argMode) {
        // Rotate, or one of the chat modes the server last listed.
        return argMode == ROTATE_MODE ||
               std::ranges::any_of(modelModes, [&argMode](const nlohmann::json& argEntry) { return argEntry.value("key", std::string()) == argMode; });
    }

    void ChatView::showLineDelivery() {
        // Sent even while the window is hidden, so the next opening never shows a whisper already used.
        callPage(SET_LINE_DELIVERY_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                                 {"speech", std::string(PlayerLineDelivery::speechMode())},
                                                 {"mood", std::string(PlayerLineDelivery::mood())},
                                                 {"customMood", PlayerLineDelivery::customMood()}}
                                                 .dump());
    }

    void ChatView::open() {
        // Shows who will answer, then takes keyboard focus so typing goes to the page. Once open, the
        // open handler given by GameEvents runs.
        if (!prisma || !view) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM chat needs Magelight UI or PrismaUI.", nullptr, false);
            return;
        }
        if (!domReady || !pageChecked || !isCurrentPage(domGeneration)) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM chat is still loading.", nullptr, false);
            return;
        }
        if (!pageCompatible) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM chat files are outdated: reinstall PrismaUI/views/CHIM from this CHIM version.", nullptr, false);
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            return;
        }
        CueCall clear;
        {
            std::lock_guard lock(cuePage.mutex);
            cuePage.available = false;
            clear = cuePage.clear();
        }
        clear.dispatch();
        // Only a real opening notes who is looked at; the chat's own refreshes keep that choice.
        DialogueRequests::noteChatOpening();
        prepareOpening();
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            spdlog::warn("chat_open_failed reason=focus_refused");
            return;
        }
        isOpen = true;
        {
            std::lock_guard lock(cuePage.mutex);
            cuePage.chatFocused = true;
        }
        if (onOpen) {
            onOpen();
        }
    }

    void ChatView::prepareOpening() {
        // The token tells the page which load its draft belongs to: the newest local epoch, confirmed or
        // not, so a draft survives a temporary suspension of the same load and every real load (even
        // between two unconfirmed ones) clears it. It never makes a send acceptable: readiness is checked
        // in onCommand. The opening is new each time, so commands of an earlier opening are ignored.
        const auto currentEpoch = LoadEpoch::current();
        const auto token = currentEpoch == 0 ? std::string() : std::to_string(currentEpoch);
        ++openingSequence;
        // Soulgaze is offered only where its key would work, for the NPC who would answer now. The
        // narrator never answers a scene, so the page names the NPC that will.
        std::string nobody;
        soulgazeListener = DialogueRequests::prepareTarget(nobody, true);
        soulgazeProblem.clear();
        if (Config::key(Hotkey::Soulgaze) == 0) {
            soulgazeProblem = "Soulgaze has no key. Set one on the Controls page of CHIM's MCM.";
        } else if (REL::Module::IsVR() && !Soulgaze::mirrorAvailable()) {
            soulgazeProblem = "Soulgaze needs a single-eye VR mirror.";
        }
        // Capture Visual Description is of the place; Update Targeted NPC Portrait is of the same NPC as Describe Scene.
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* place = player ? player->GetCurrentLocation() : nullptr;
        captureProblem = !soulgazeProblem.empty() ? soulgazeProblem : (place ? std::string() : std::string("This place has no location to describe."));
        if (soulgazeProblem.empty() && !soulgazeListener) {
            soulgazeProblem = nobody;
        }
        portraitProblem = soulgazeProblem;
        if (REL::Module::IsVR()) {
            portraitProblem = !ManualCapture::hasActorRenderer() ? "Install Phantasm for VR portraits." :
                !Config::key(Hotkey::Soulgaze) ? "Set a Soulgaze key in Controls." : (soulgazeListener ? "" : nobody);
        }
        const bool offersSoulgaze = soulgazeListener && soulgazeProblem.empty();
        const auto readySession = LoadEpoch::sessionOf(currentEpoch);
        std::uint32_t targetHandle = 0;
        std::string targetRid;
        const auto label = describeTarget ? describeTarget(targetHandle, targetRid) : std::string();
        const auto playerImage = AutoPortraits::get().playerImage();
        nlohmann::json target{{"playerPortrait", playerImage.empty() ? "" : BrowserView::portraitUrl({{"portrait_image_id", playerImage}}, {}, true)}, {"name", label}, {"livePortrait", UiHost::portraitFor({}, targetHandle)}, {"token", token}, {"page", domPageId},
            {"opening", std::to_string(openingSequence)},
            {"soulgaze", {{"offered", offersSoulgaze}, {"reason", soulgazeProblem},
                             {"listener", soulgazeListener ? Text::limit(soulgazeListener->listenerName, MAX_LABEL_LENGTH) : std::string()},
                             {"capture", captureProblem.empty()}, {"captureReason", captureProblem},
                             {"portrait", soulgazeListener && portraitProblem.empty()}, {"portraitReason", portraitProblem}}},
            // The per-save Vanilla Dialogue switch, unknown (null) until a game is being played.
            {"vanillaDialogue", readySession ? nlohmann::json(VanillaDialogue::isEnabled()) : nlohmann::json()},
            // Wait Here and Follow Me name the NPC they would go to (empty when nobody would answer). The
            {"waitListener", soulgazeListener ? Text::limit(soulgazeListener->listenerName, MAX_LABEL_LENGTH) : std::string()},
            // How the player's next ordinary line is spoken, and their mood. Shown, not stored by the page.
            {"speechMode", std::string(PlayerLineDelivery::speechMode())}, {"playerMood", std::string(PlayerLineDelivery::mood())},
            {"playerMoodCustom", PlayerLineDelivery::customMood()},
            // Whether the server takes Cheat Mode lines, a hint for the page; onSend decides against the current connection.
            {"playerCompliance", ServerHandshake::get().playerCompliance()},
            // Whether the server writes Auto Chat lines; the page offers the mode and ** only then.
            {"autoChatSuggestions", ServerHandshake::get().autoChatSuggestions()},
            {"autoChat", ServerHandshake::get().autoChat()}};
        // Smart Wait is offered only by a server that takes the scene, and only where the game would let the player wait.
        const auto smartWaitProblem = readySession ? SmartWait::problem() : std::string("Load a game before using Smart Wait.");
        target["smartWait"] = {{"offered", smartWaitProblem.empty()}, {"reason", smartWaitProblem}};
        // Perform is offered only by a server that composes player songs, and only where the player could play.
        const auto performProblem = readySession ? PlayerSong::problem() : std::string("Load a game before using Perform.");
        target["perform"] = {{"offered", performProblem.empty()}, {"reason", performProblem}};
        bool narratorAddressed = false;
        if (const auto session = LoadEpoch::sessionOf(currentEpoch)) {
            // A target naming an entry that was retired (here or by the web editor's sync) is dropped first.
            NarratorDialogue::dropMissingTarget(*session);
            target["narratorStatus"] = NarratorDialogue::status(*session);
            if (const auto narrator = NarratorCheckpoint::view(*session)) {
                // "selected" is null when no narrator is selected; "object" names the unselected narrator talked to,
                // if any.
                const bool active = NarratorDialogue::isTarget(*session);
                narratorAddressed = active;
                const auto object = NarratorDialogue::targetObject(*session);
                if (!object.empty() && narrator->addressedId != object && !NarratorDialogue::hasPendingReply()) {
                    NarratorDialogue::refreshObjectHistory(*session, object, narrator->token);
                }
                // The page's own form edits only the six base settings, so the prompt texts merged into ordinary
                // definitions are left out of what it is sent; the server keeps them across such an edit.
                auto definitions = narrator->narrators;
                for (auto& entry : definitions) {
                    if (const auto settings = entry.find("settings"); settings != entry.end() && settings->is_object()) {
                        for (const auto& text : PROMPT_TEXT_LIMITS) {
                            settings->erase(text.first);
                        }
                    }
                }
                target["narrator"] = {{"selected", narrator->narratorId.empty() ? nlohmann::json(nullptr) : nlohmann::json(narrator->narratorId)},
                    {"checkpoint", narrator->token}, {"active", active}, {"object", object},
                    {"definitions", std::move(definitions)}, {"history", narrator->history},
                    {"automaticProblem", NarratorDialogue::automaticProblem()}, {"retire", ServerHandshake::get().narratorRetire()}};
                target["narrator"]["dynamicProfile"] = narrator->dynamicProfile;
                if (!narrator->addressedId.empty()) {
                    target["narrator"]["addressed"] = {{"id", narrator->addressedId}, {"history", narrator->addressedHistory}};
                }
                // The whole chorus is offered only by a server that takes it.
                const bool chorus = ServerHandshake::get().narratorGroup();
                target["narrator"]["chorus"] = chorus ? nlohmann::json(narrator->chorus) : nlohmann::json::array();
                target["narrator"]["chorusHistory"] = chorus ? narrator->chorusHistory : nlohmann::json::array();
                target["narrator"]["group"] = active && NarratorDialogue::targetGroup(*session);
                if (active) {
                    target["name"] = NarratorDialogue::targetName(*session);
                }
            } else {
                NarratorDialogue::onLoad(*session);
            }
        }
        // The in-game assistant is offered only while the server reports it; its tile and toggle stay hidden
        // otherwise, and a target left from a connection that no longer offers it goes back to the NPCs. The
        // generic label stands in only while the server sends no name; it is never spoken or credited.
        bool assistantAddressed = false;
        if (const auto session = LoadEpoch::sessionOf(currentEpoch)) {
            const bool offered = AssistantDialogue::available();
            if (!offered && AssistantDialogue::isTarget(*session)) {
                switchTarget(*session, TalkTarget::NPC, {});
            }
            assistantAddressed = offered && AssistantDialogue::isTarget(*session);
            const auto name = AssistantDialogue::name();
            target["assistant"] = {{"offered", offered}, {"active", assistantAddressed}, {"name", Text::limit(name, MAX_LABEL_LENGTH)}};
            if (assistantAddressed) {
                target["name"] = name.empty() ? std::string(AssistantDialogue::INTERNAL_LABEL) : Text::limit(name, MAX_LABEL_LENGTH);
            }
        }
        // Neither the narrator nor the assistant is an NPC, so the NPC menus below treat both alike.
        const bool privateAddressed = narratorAddressed || assistantAddressed;
        // Hypnosis is for the same NPC as the Profile menu, never the narrator.
        target["hypnosis"] = ChatHypnosis::open([](const char* argFunction, const std::string& argJson) { callPage(argFunction, argJson); },
            domPageId, openingSequence, LoadEpoch::sessionOf(currentEpoch), soulgazeListener ? soulgazeListener->listenerId : 0,
            soulgazeListener ? soulgazeListener->listenerName : std::string(), privateAddressed);
        callPage(SET_TARGET_FUNCTION, target.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
        // The LLM Model is a server setting that may have changed elsewhere, so each opening reads it again.
        showModelMode({});
        readModelMode();
        // So is Spectator.
        showSpectator({});
        readSpectator();
        // So is whether this place has a stored visual description: a capture may have stored one since.
        readVisualContext();
        // And the standing scene note, which another opening or the server's page may have changed.
        sendStandingNote("scene.note.read");
        publishGroup(currentEpoch);
        // The Profile menu and Add BGL button are about the NPC who would answer now, never the narrator.
        ChatProfilePanel::open([](const char* argFunction, const std::string& argJson) { callPage(argFunction, argJson); }, domPageId, openingSequence,
            LoadEpoch::sessionOf(currentEpoch), soulgazeListener ? soulgazeListener->listenerId : 0,
            soulgazeListener ? soulgazeListener->listenerName : std::string(), privateAddressed);
        // The game pauses while the chat has focus, like a menu, as the previous CHIM chat did.
        openingObject.reset();
        objectLifetimeAtOpen = objectLifetime.generation.load();
        menuObject.reset();
        NarratorObjectSelection selection;
        std::string openingReason;
        if (!NarratorObject::capture(openingReason, &selection).is_null()) {
            menuObject = selection;
            if (narratorAdmission() != 0) {
                openingObject = std::move(selection);
            }
        } else {
            // For Item NPC only, the item aimed at just before the chat opened also counts.
            std::string recentReason;
            if (NarratorObjectSelection recent; !NarratorObject::capture(recentReason, &recent, true).is_null()) {
                menuObject = std::move(recent);
            }
        }
        objectEpoch = currentEpoch;
        objectPage = domGeneration;
        objectOpening = openingSequence;
    }

    void ChatView::close() {
        openingObject.reset();
        soulgazeListener.reset();
        soulgazeProblem.clear();
        captureProblem.clear();
        ChatProfilePanel::close();
        ChatHypnosis::close();
        callPage("chimChatClearNarrator", nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)}}.dump());
        // Gives keyboard focus back to the game; the closed page keeps only its passive Recent Context viewer.
        if (prisma && view) {
            api(prisma)->Unfocus(view);
        }
        isOpen = false;
        ++suggestionGeneration;
        // Queued after the opening's own hold task, so a chat closed at once still lets its NPC go.
        GameTask::add(SKSE::GetTaskInterface(), []() { ConversationManners::onChatClosed(); });
        std::lock_guard lock(cuePage.mutex);
        cuePage.chatFocused = false;
        cuePage.available = pageCompatible && cuePage.generation == domGeneration && isCurrentPage(domGeneration);
    }

    bool ChatView::isCurrentPage(std::uint64_t argGeneration) {
        // A page load PrismaUI reported but the game thread has not taken in yet is not current.
        return argGeneration == domGeneration && argGeneration == latestDomGeneration.load();
    }

    void ChatView::onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration) {
        // Commands are data from the page: malformed ones, and those of an earlier opening or page, are
        // logged and ignored without any effect. A cancel of another game is refused before it can end a
        // push-to-talk take or reply of this one.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!command.is_object()) {
            spdlog::warn("chat_command_ignored reason=not_json");
            return;
        }
        const auto readText = [&command](const char* argKey) {
            const auto found = command.find(argKey);
            return found != command.end() && found->is_string() ? found->get<std::string>() : std::string();
        };
        const auto action = readText("action");
        if (!isCurrentPage(argGeneration)) {
            spdlog::info("chat_command_ignored action={} reason=other_page", action);
            return;
        }
        if (!isOpen || readText("opening") != std::to_string(openingSequence)) {
            spdlog::info("chat_command_ignored action={} reason=earlier_opening", action);
            return;
        }
        const auto token = LoadEpoch::parseToken(readText("token"));
        if (action == "close") {
            close();
        } else if (action == "menu") {
            if (!LoadEpoch::isReady(argOriginEpoch) || argOriginEpoch != objectEpoch ||
                !api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
                return;
            }
            // The chat closes first; a menu that cannot open leaves the game running. The item aimed at when the
            // chat opened goes along for Make this an NPC.
            MasterMenuView::handObject(menuObject ? &*menuObject : nullptr);
            close();
            MasterMenuView::openAfterHandoff();
        } else if (action == "soulgaze") {
            onSoulgaze(readText("kind"), token, argOriginEpoch);
        } else if (action == "vanillaDialogue") {
            const auto enabled = command.find("enabled");
            onVanillaDialogue(enabled != command.end() ? *enabled : nlohmann::json());
        } else if (action == "spectator") {
            const auto enabled = command.find("enabled");
            onSpectatorCommand(enabled != command.end() ? *enabled : nlohmann::json());
        } else if (action == "cancel") {
            if (token != argOriginEpoch) {
                spdlog::info("chat_command_refused action=cancel reason=other_game");
            } else {
                cancelPlayerWork(argOriginEpoch);
            }
        } else if (action == "wait" || action == "follow" || action == "halt") {
            onOrderCommand(action, token, argOriginEpoch);
        } else if (action == "standingNoteSave" || action == "standingNoteClear") {
            // The standing scene note of the opening's game. The chat stays open; the page shows the answer.
            if (!LoadEpoch::isReady(argOriginEpoch) || token != argOriginEpoch) {
                setStatus("The game changed. Open the chat again to change the scene note.");
                return;
            }
            const auto text = readText("text");
            if (action == "standingNoteSave" && (text.empty() || text.size() > 500)) {
                setStatus("Write a short scene note first.");
                return;
            }
            sendStandingNote(action == "standingNoteSave" ? "scene.note.save" : "scene.note.clear", action == "standingNoteSave" ? text : std::string());
        } else if (action == "continue") {
            onContinue(token, argOriginEpoch, readText("page"), LoadEpoch::parseToken(readText("note")));
        } else if (action == "smartWait") {
            // Settled like a typed line: a request is a positive decimal number, unique within one page.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action=smartWait reason=bad_request");
                return;
            }
            onSmartWait(page, request, readText("text"), token, argOriginEpoch);
        } else if (action == "perform") {
            // Settled like a typed line, as Smart Wait.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action=perform reason=bad_request");
                return;
            }
            onPerform(page, request, readText("text"), token, argOriginEpoch);
        } else if (action == "lineDelivery") {
            onLineDeliveryCommand(readText("speech"), readText("mood"), readText("customMood"));
        } else if (action == "llmMode") {
            onModelCommand(readText("mode"));
        } else if (action == "deleteEvents" || action == "deleteLine") {
            onDeleteCommand(action, command, token, argOriginEpoch);
        } else if (ChatProfilePanel::onCommand(action, command, token, argOriginEpoch)) {
            // The Profile menu and Add BGL button: handled, refused or ignored there.
        } else if (ChatHypnosis::onCommand(action, command, token, argOriginEpoch)) {
            // Hypnosis and its Undo: handled, refused or ignored there.
        } else if (action == "assistantTarget") {
            // "assistant" addresses the in-game assistant and "npc" the NPCs again; the chat stays open and shows the
            // new target. Anything else, another game or a server without the assistant changes nothing.
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            const auto choice = readText("target");
            if (!ActorCondition::onMainThread() || token != argOriginEpoch || !session || (choice != "assistant" && choice != "npc")) {
                spdlog::info("chat_command_ignored action=assistantTarget reason=bad_request");
                return;
            }
            if (choice == "assistant" && !AssistantDialogue::available()) {
                setStatus("This CHIM server does not offer the assistant.");
                return;
            }
            switchTarget(*session, choice == "assistant" ? TalkTarget::ASSISTANT : TalkTarget::NPC, {});
            prepareOpening();
        } else if (action == "narratorTarget" || action == "narratorPick" || action == "narratorSelect" || action == "narratorEdit" ||
                   action == "narratorCommentary" || action == "narratorUpdateProfile" || action == "narratorRetire") {
            if (!ActorCondition::onMainThread() || token != argOriginEpoch) {
                return;
            }
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            if (!session) {
                return;
            }
            if (action == "narratorPick") {
                // The Narrator tab: talk to the chosen narrator. Another than the selected one is talked to in
                // private and stays unselected; Make active is the separate narratorSelect.
                // The chat stays open either way.
                const auto narrator = readText("narrator");
                const auto view = NarratorCheckpoint::view(*session);
                // "group" talks to the whole chorus: each line goes to the member it is for, the lead voice by default.
                if (narrator == NarratorDialogue::GROUP_TARGET) {
                    if (!ServerHandshake::get().narratorGroup()) {
                        setStatus("Update the CHIM server to use this narrator feature.");
                        return;
                    }
                    if (!view || view->narratorId.empty() || view->chorus.size() < 2) {
                        setStatus("Add another narrator to the chorus on the Narrators page first.");
                        return;
                    }
                    switchTarget(*session, TalkTarget::NARRATOR, {}, true);
                    prepareOpening();
                    return;
                }
                const auto entry = view && !narrator.empty() ? view->narrators.find(narrator) : nlohmann::json::const_iterator{};
                const bool ordinary = view && !narrator.empty() && entry != view->narrators.end() && entry->is_object();
                if (!ordinary) {
                    setStatus("Choose a narrator first.");
                    return;
                }
                if (view->narratorId == narrator) {
                    switchTarget(*session, TalkTarget::NARRATOR, {});
                } else {
                    if (view->token != readText("checkpoint")) {
                        setStatus("The narrators changed. Reopen chat and choose again.");
                        return;
                    }
                    switchTarget(*session, TalkTarget::NARRATOR, narrator);
                    NarratorDialogue::refreshObjectHistory(*session, narrator, view->token);
                }
                prepareOpening();
                return;
            }
            if (action == "narratorTarget") {
                const bool narrator = readText("target") == "narrator";
                const auto view = NarratorCheckpoint::view(*session);
                if (narrator && !view) {
                    setStatus("Create or select a ready narrator first.");
                    NarratorDialogue::onLoad(*session);
                    return;
                }
                if (narrator && view->narratorId.empty()) {
                    setStatus("Create or select a ready narrator first.");
                    return;
                }
                switchTarget(*session, narrator ? TalkTarget::NARRATOR : TalkTarget::NPC, {});
                // The chat stays open on the new target; only sending a line closes it.
                prepareOpening();
                return;
            }
            bool queued = false;
            if (action == "narratorUpdateProfile") {
                queued = NarratorDialogue::updateProfile(*session, readText("checkpoint"), readText("target"));
            } else if (action == "narratorSelect") {
                queued = NarratorDialogue::select(*session, readText("narrator"), readText("checkpoint"));
            } else if (action == "narratorRetire") {
                // The page confirmed in place; the default narrator and the capability are checked again here.
                const auto narrator = readText("narrator");
                if (narrator == NarratorDialogue::DEFAULT_NARRATOR_ID) {
                    setStatus("The default narrator cannot be retired.");
                    return;
                }
                if (!ServerHandshake::get().narratorRetire()) {
                    setStatus("Update the CHIM server to use this narrator feature.");
                    return;
                }
                queued = NarratorDialogue::retire(*session, narrator, readText("checkpoint"));
            } else if (action == "narratorEdit") {
                const auto settings = command.find("settings");
                if (settings != command.end() && settings->is_object() && settings->dump().size() <= 20000) {
                    const auto narrator = readText("narrator");
                    queued = NarratorDialogue::edit(*session, narrator.empty() ? Uuid::random() : narrator, *settings, readText("checkpoint"));
                }
            } else {
                const auto expected = readText("target");
                const auto operation = expected.empty() ? std::nullopt : NarratorDialogue::begin(*session, expected);
                queued = operation && NarratorDialogue::requestCommentary(*operation);
            }
            if (queued) {
                close();
            } else {
                setStatus("The narrator action could not be queued.");
            }
        } else if (action == "group") {
            // A choice made in a list shown for another game, or delivered after a load, changes nothing, and
            // neither does one from the list of a replaced server connection or another player cell. The member
            // is checked again by DialogueRequests, and the page gets the list as it is now.
            const auto session = LoadEpoch::isReady(argOriginEpoch) && token == argOriginEpoch ? LoadEpoch::sessionOf(argOriginEpoch) : std::nullopt;
            const auto rid = readText("rid");
            const auto selected = command.find("selected");
            const auto connection = LoadEpoch::parseToken(readText("connection"));
            const auto cell = LoadEpoch::parseToken(readText("cell"));
            if (!session) {
                spdlog::info("chat_command_refused action=group reason=other_game");
                setStatus("The game changed since the chat opened. Reopen the chat to choose a group.");
                return;
            }
            if (rid.empty() || rid.size() > MAX_RID_LENGTH || selected == command.end() || !selected->is_boolean() ||
                cell > (std::numeric_limits<RE::FormID>::max)()) {
                spdlog::warn("chat_command_ignored action=group reason=malformed");
                publishGroup(argOriginEpoch);
                return;
            }
            std::string problem;
            if (!DialogueRequests::setGroupMember(rid, selected->get<bool>(), *session, connection, static_cast<RE::FormID>(cell), problem)) {
                setStatus(problem);
            }
            publishGroup(argOriginEpoch);
        } else if (action == "refreshTargets") {
            // Only the visible Scene list needs live distances and a listener preview.
            if (token == argOriginEpoch && LoadEpoch::isReady(argOriginEpoch)) {
                publishGroup(argOriginEpoch, true);
            }
        } else if (action == "cancelSuggestions") {
            ++suggestionGeneration;
        } else if (action == "suggest") {
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            const auto request = readText("request");
            if (session && token == argOriginEpoch && LoadEpoch::isReady(token) && holdsChatPause() && readText("page") == domPageId &&
                LoadEpoch::parseToken(request) && ServerHandshake::get().autoChatSuggestions() &&
                !NarratorDialogue::isTarget(*session) && !AssistantDialogue::isTarget(*session)) {
                requestSuggestions(*session, readText("rid"), request, readText("role"), readText("previous"));
            }
        } else if (action == "chooseTarget") {
            // The Scene drawer's NPC list: "" goes back to the NPC looked at, then the nearest. Only for this game.
            if (!LoadEpoch::isReady(argOriginEpoch) || token != argOriginEpoch) {
                setStatus("The game changed since the chat opened. Reopen the chat to choose who you talk to.");
                return;
            }
            const auto rid = readText("rid");
            std::string problem;
            if (rid.size() > MAX_RID_LENGTH || !DialogueRequests::chooseTarget(rid, problem)) {
                setStatus(problem.empty() ? std::string("That NPC cannot be chosen.") : problem);
            }
            // Who answers, Wait Here, Follow Me and the list are shown again; the chat stays open.
            prepareOpening();
            publishGroup(argOriginEpoch);
        } else if (action == "send" || action == "direct" || action == "query") {
            // A request is a positive decimal number, unique and increasing within one page.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action={} reason=bad_request", action);
                return;
            }
            if (action != "query") {
                onSend(page, request, readText("text"), readText("target"), token, argOriginEpoch, action == "direct", readText("speech"),
                    readText("compliance") == PlayerLineDelivery::COMPLIANCE_OBEY, readText("autoChat") == "1", readText("suggestedRid"));
            } else {
                onQuery(page, request);
            }
        } else if (action == "sceneNote" || action == "sceneNoteQuery") {
            // A scene note has its own requests and receipt; it never reaches onSend or the submit handler.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action={} reason=bad_request", action);
                return;
            }
            if (action == "sceneNote") {
                onSceneNote(page, request, readText("text"), token, argOriginEpoch);
            } else {
                onSceneNoteQuery(page, request);
            }
        } else {
            spdlog::warn("chat_command_ignored action={}", action);
        }
    }

    void ChatView::onSoulgaze(const std::string& argKind, std::uint64_t argToken, std::uint64_t argOriginEpoch) {
        // Admitted only for what this opening offered: the NPC it noted for Describe Scene and the portrait,
        // or the place for a capture, in the game the page was given and still played, while the chat holds
        // the keyboard and no game menu is open. A refusal keeps the chat open and says why, so the draft
        // and the window stay as they were. No kind is Describe Scene, as a version 29 page sent it.
        std::optional<ManualCapture::Subject> capture;
        if (argKind == "capture") {
            capture = ManualCapture::Subject::Place;
        } else if (argKind == "portrait") {
            capture = ManualCapture::Subject::Portrait;
        } else if (!argKind.empty() && argKind != "describe") {
            spdlog::warn("chat_command_ignored action=soulgaze reason=unknown_kind");
            return;
        }
        const bool isPlace = capture == ManualCapture::Subject::Place;
        const auto& problem = isPlace ? captureProblem :
            capture == ManualCapture::Subject::Portrait ? portraitProblem : soulgazeProblem;
        const bool offered = problem.empty() && (isPlace || soulgazeListener);
        if (!offered) {
            spdlog::info("chat_soulgaze_refused kind={} reason=not_offered", argKind.empty() ? "describe" : argKind);
            setStatus(problem.empty() ? std::string("Soulgaze is unavailable here.") : problem);
            return;
        }
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        const bool sameGame = isPlace ? session && LoadEpoch::matches(*session) :
            argOriginEpoch == soulgazeListener->session.localEpoch && LoadEpoch::matches(soulgazeListener->session);
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch || !session || !sameGame) {
            spdlog::info("chat_soulgaze_refused reason=other_game");
            setStatus("The game changed since the chat opened. Reopen the chat to use Soulgaze.");
            return;
        }
        if (!api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
            spdlog::info("chat_soulgaze_refused reason=not_focused");
            setStatus("Soulgaze needs the chat in front with no other menu open. Reopen the chat to use Soulgaze.");
            return;
        }
        // The chat gives up the keyboard and asks its page to hide the focused window first. The
        // listener is copied before close() forgets it. SoulgazeHandoff then waits for the
        // game to run again and checks the pinned actor once more before anything is captured. It
        // carries this opening and page load, so a later opening or page load ends it. The passive
        // Recent Context viewer stays on screen, as it does for the Soulgaze key.
        // A capture of the place needs no NPC, so it may go on without one.
        const auto listener = soulgazeListener;
        close();
        SoulgazeHandoff::start(isPlace ? *session : listener->session, listener ? &*listener : nullptr, openingSequence, domGeneration, capture);
    }

    void ChatView::onVanillaDialogue(const nlohmann::json& argEnabled) {
        // Changed only while a game is being played, and only to a boolean. The page is told the value in
        // use either way, so its button never stays waiting.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (session && argEnabled.is_boolean()) {
            VanillaDialogue::setEnabled(argEnabled.get<bool>());
        } else {
            spdlog::info("chat_vanilla_dialogue_refused reason={}", session ? "malformed" : "no_game");
        }
        callPage(SET_VANILLA_DIALOGUE_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                                    {"enabled", session ? nlohmann::json(VanillaDialogue::isEnabled()) : nlohmann::json()}}
                                                    .dump());
    }

    void ChatView::readVisualContext() {
        // Asked once per opening. The answer counts only for this opening of this page load; without a game,
        // a location or an answer the page keeps the dim "not said" dot rather than guessing.
        const auto page = domGeneration;
        const auto opening = openingSequence;
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* place = player ? player->GetCurrentLocation() : nullptr;
        if (!session || !place) {
            showVisualContext("unknown", {});
            return;
        }
        const auto name = Text::limit(Text::from(place->GetFullName()), MAX_LABEL_LENGTH);
        const auto path = "/api/v1/vision/status?playthrough_id=" + session->playthroughId + "&location_rid=" + ReferenceResolver::toRid(place->GetFormID());
        const bool queued = ApiClient::get().get(path, [page, opening, name](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, opening, name, status = argResponse.status, body = argResponse.body]() {
                if (page != domGeneration || opening != openingSequence || !isOpen) {
                    return;
                }
                const auto location = body.is_object() && body.value("type", std::string()) == "vision.status" ? body.value("location", nlohmann::json()) : nlohmann::json();
                const auto stored = location.is_object() ? location.value("stored", nlohmann::json()) : nlohmann::json();
                if (status != 200 || !stored.is_boolean()) {
                    // A server without the route, a place it does not know, or a refusal: not said.
                    spdlog::info("chat_visual_context_unknown status={}", status);
                    showVisualContext("unknown", name);
                    return;
                }
                const auto known = location.value("name", std::string());
                showVisualContext(stored.get<bool>() ? "stored" : "missing", known.empty() ? name : Text::limit(known, MAX_LABEL_LENGTH));
            });
        }, session->localEpoch);
        if (!queued) {
            showVisualContext("unknown", name);
        }
    }

    // Preview only. No dialogue turn, player speech or history entry until the player chooses a line.
    void ChatView::requestSuggestions(const LoadSession& argSession, const std::string& argRid, const std::string& argRequest,
        const std::string& argRole, const std::string& argPrevious) {
        std::uint32_t handle = 0;
        std::string rid;
        const auto name = describeTarget ? describeTarget(handle, rid) : std::string();
        if (rid.empty() || rid != argRid || name.empty() || argPrevious.size() > 1024 || argRole.size() > 256) {
            return;
        }
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* place = player ? player->GetCurrentLocation() : nullptr;
        const auto location = place ? Text::limit(Text::from(place->GetFullName()), MAX_LABEL_LENGTH) : std::string();
        const nlohmann::json body{{"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
            {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}, {"listener_rid", rid},
            {"listener", Text::limit(name, MAX_LABEL_LENGTH)}, {"role", argRole}, {"location", location}, {"previous", argPrevious}};
        const auto show = [page = domGeneration, opening = openingSequence, epoch = argSession.localEpoch, rid, argRequest]
            (const nlohmann::json& argReplies) {
            if (page == domGeneration && opening == openingSequence && isOpen && LoadEpoch::isReady(epoch)) {
                callPage("chimChatSuggestions", nlohmann::json{{"page", domPageId}, {"opening", std::to_string(opening)},
                    {"request", argRequest}, {"rid", rid}, {"replies", argReplies}}.dump());
            }
        };
        const auto generation = ++suggestionGeneration;
        const bool queued = ApiClient::get().post("/api/v1/dialogue/suggestions", body, [show](const ApiResponse& argResponse) {
            const auto& answer = argResponse.body;
            auto replies = answer.is_object() ? answer.value("replies", nlohmann::json()) : nlohmann::json();
            if (argResponse.status != 200 || !replies.is_array() || replies.size() != 2 ||
                !std::all_of(replies.begin(), replies.end(), [](const nlohmann::json& line) {
                    const auto* text = line.get_ptr<const std::string*>();
                    return text && !text->empty() && text->size() <= 480;
                })) {
                spdlog::info("chat_suggestions_failed status={}", argResponse.status);
                replies = nullptr;
            }
            ViewSupport::onGameThread([show, replies = std::move(replies)]() { show(replies); });
        }, argSession.localEpoch, [generation]() { return generation == suggestionGeneration.load(); });
        if (!queued) {
            spdlog::info("chat_suggestions_failed reason=queue");
            show(nullptr);
        }
    }

    void ChatView::sendStandingNote(const char* argType, const std::string& argText) {
        // One note per playthrough, kept until cleared. The page shows "loading" until the answer, and the answer
        // counts only for this opening of this page load; a refusal keeps what the page holds.
        const auto page = domGeneration;
        const auto opening = openingSequence;
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const auto show = [](const char* argStatus, const nlohmann::json& argText, bool argDirector) {
            callPage(SET_STANDING_NOTE_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)}, {"status", argStatus},
                                                     {"text", argText}, {"director", argDirector}}
                                                     .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
        };
        if (!session) {
            show("error", nullptr, false);
            return;
        }
        auto body = nlohmann::json{{"type", argType}, {"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}};
        if (!argText.empty()) {
            body["text"] = argText;
        }
        const bool queued = ApiClient::get().post("/api/v1/dialogue/scene-note", body, [page, opening, show](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, opening, show, status = argResponse.status, answer = argResponse.body]() {
                if (page != domGeneration || opening != openingSequence || !isOpen) {
                    return;
                }
                const auto text = answer.is_object() ? answer.value("text", nlohmann::json()) : nlohmann::json();
                const auto director = answer.is_object() ? answer.value("director", nlohmann::json()) : nlohmann::json();
                if (status != 200 || answer.value("type", std::string()) != "scene.note" || !(text.is_null() || text.is_string()) ||
                    !director.is_boolean()) {
                    spdlog::info("chat_standing_note_failed status={}", status);
                    show("error", nullptr, false);
                    return;
                }
                show("ready", text.is_string() ? nlohmann::json(Text::limit(text.get<std::string>(), 500)) : nlohmann::json(), director.get<bool>());
            });
        }, session->localEpoch);
        if (!queued) {
            show("error", nullptr, false);
        }
    }

    void ChatView::showVisualContext(const char* argState, const std::string& argLocation) {
        // "stored", "missing" or "unknown", with the place's name for the tooltip.
        callPage(SET_VISUAL_CONTEXT_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                                  {"state", argState}, {"location", argLocation}}
                                                  .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::onSend(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, const std::string& argTarget, std::uint64_t argToken,
        std::uint64_t argOriginEpoch, bool argDirector, const std::string& argSpeech, bool argCompliance, bool argAutoChat, const std::string& argSuggestedRid) {
        // A request already decided (a repeated Enter, or an older one arriving late) is never sent
        // again; the remembered outcome of the newest one is repeated so the page can settle it.
        if (argPage == receiptPage && argRequest <= receiptRequest) {
            spdlog::info("chat_send_ignored reason=repeated_request request={}", argRequest);
            if (argRequest == receiptRequest) {
                reportOutcome(argPage, argRequest, receiptOutcome);
            }
            return;
        }
        receiptPage = argPage;
        receiptRequest = argRequest;

        // The game must be confirmed both when PrismaUI delivered the line and now, and be the one the
        // text was typed for. The same load, only not confirmed yet (or suspended), keeps the draft and
        // the window; another load closes it, and the next opening clears the old text.
        const auto text = argDirector ? argText : Text::limit(argText, MAX_LINE_LENGTH);
        std::string outcome;
        std::string refusal;
        if (LoadEpoch::isReady(argOriginEpoch) && argToken == argOriginEpoch) {
            outcome = "not_sent";
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            // A Cheat Mode line is only an ordinary line to the NPCs, and only for a server that takes it. Otherwise
            // it is not sent at all, so the player never gets an ordinary answer to what was meant as an order.
            const bool compliance = argCompliance && !argDirector && argTarget == "npc";
            std::string currentRid;
            if (!argSuggestedRid.empty() && describeTarget) {
                std::uint32_t handle = 0;
                describeTarget(handle, currentRid);
            }
            if (!argSuggestedRid.empty() && (currentRid != argSuggestedRid || !session || !holdsChatPause() ||
                    NarratorDialogue::isTarget(*session) || AssistantDialogue::isTarget(*session))) {
                refusal = "The listener changed. Choose a new reply.";
            } else if (compliance && !ServerHandshake::get().playerCompliance()) {
                refusal = "This CHIM server does not offer Cheat Mode yet. Your line was kept.";
            } else if (!text.empty() && session) {
                // Set for every line, so an earlier Cheat Mode mark never reaches this one.
                PlayerLineDelivery::setComplianceNext(compliance);
                // A % or !! shortcut whispers or shouts this one line. It replaces the Speech mode only for the
                // line, which uses it up; a line that is not sent gives the earlier choice back.
                const auto previousSpeech = std::string(PlayerLineDelivery::speechMode());
                const bool speechShortcut = !argDirector && argTarget == "npc" && !argSpeech.empty() && PlayerLineDelivery::setSpeechMode(argSpeech);
                // Auto Chat (the mode or a ** line) marks this one NPC line; a line that is not sent clears the mark.
                const bool autoChat = argAutoChat && !argDirector && argTarget == "npc" && !NarratorDialogue::isTarget(*session) &&
                                      !AssistantDialogue::isTarget(*session);
                // Without the server's capability the line is not sent at all: it stays in the box with a status, so a
                // typed instruction is never spoken as the player's words.
                const bool autoChatRefused = autoChat && !ServerHandshake::get().autoChat();
                PlayerLineDelivery::setAutoChat(autoChat && !autoChatRefused);
                if (autoChatRefused) {
                    refusal = "Auto Chat needs a server that writes the player's line. Your line was kept.";
                    spdlog::info("chat_auto_chat_refused reason=server_capability");
                    if (speechShortcut) {
                        PlayerLineDelivery::setSpeechMode(previousSpeech);
                    }
                } else if (argTarget == "npc" && !NarratorDialogue::isTarget(*session) && !AssistantDialogue::isTarget(*session) && onSubmit &&
                           onSubmit(text, argOriginEpoch, argDirector)) {
                    // An NPC turn is newer than a narrator reading still waiting to start.
                    NarratorDialogue::retireBook("npc_turn");
                    outcome = "accepted";
                } else if (speechShortcut) {
                    PlayerLineDelivery::setSpeechMode(previousSpeech);
                }
                if (outcome != "accepted") {
                    PlayerLineDelivery::setComplianceNext(false);
                }
                if (outcome != "accepted") {
                    PlayerLineDelivery::setAutoChat(false);
                }
                // A line for the in-game assistant: typed while it is the target, or a ? line, which also makes it
                // the target, as choosing it does. It never reaches the NPCs or the narrator.
                if (outcome != "accepted" && !argDirector && argTarget == "assistant" && ActorCondition::onMainThread()) {
                    if (AssistantDialogue::available() && !AssistantDialogue::isTarget(*session)) {
                        switchTarget(*session, TalkTarget::ASSISTANT, {});
                    }
                    PushToTalk::get().cancel("typed_assistant_line");
                    std::string assistantRefusal;
                    if (AssistantDialogue::send(*session, text, "typed", assistantRefusal)) {
                        outcome = "accepted";
                    } else {
                        refusal = assistantRefusal;
                    }
                }
                if (outcome != "accepted" && !argDirector && !argTarget.empty() && argTarget != "npc" && NarratorDialogue::isTarget(*session) && ActorCondition::onMainThread()) {
                    const auto operation = NarratorDialogue::begin(*session, argTarget);
                    if (operation) {
                        PushToTalk::get().cancel("typed_narrator_line");
                        if (NarratorDialogue::sendLine(*operation, text)) {
                            outcome = "accepted";
                        }
                    } else if (!NarratorDialogue::targetObject(*session).empty()) {
                        // A refused line to an addressed narrator says why; the line itself stays in the box.
                        refusal = NarratorDialogue::status(*session);
                    }
                }
            }
        } else if (argToken != 0 && argToken == LoadEpoch::current() && (argOriginEpoch == 0 || argOriginEpoch == argToken)) {
            outcome = "not_ready";
        } else {
            outcome = "other_game";
        }
        receiptOutcome = outcome;
        spdlog::info("chat_send_decided request={} outcome={}", argRequest, outcome);
        reportOutcome(argPage, argRequest, outcome, refusal);
        // The window closes once the line is queued, so the player can watch the reply in the game.
        if (outcome == "accepted" || outcome == "other_game") {
            close();
        }
    }

    bool ChatView::sendTestLine(const std::string& argText, std::string& argReason) {
        // The same targets as onSend for an ordinary line: no Director, speech shortcut, Cheat Mode or Auto Chat.
        // The assistant and the narrator answer while either is the target; otherwise the NPC a typed line would reach.
        const auto epoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(epoch);
        const auto text = Text::limit(argText, MAX_LINE_LENGTH);
        if (!session || !ActorCondition::onMainThread()) {
            argReason = "no_game";
            return false;
        }
        if (text.empty()) {
            argReason = "empty";
            return false;
        }
        if (AssistantDialogue::isTarget(*session)) {
            PushToTalk::get().cancel("typed_assistant_line");
            std::string refusal;
            if (AssistantDialogue::send(*session, text, "typed", refusal)) {
                return true;
            }
            argReason = "assistant_refused";
            return false;
        }
        if (NarratorDialogue::isTarget(*session)) {
            const auto operation = NarratorDialogue::begin(*session);
            if (!operation) {
                argReason = "narrator_unavailable";
                return false;
            }
            PushToTalk::get().cancel("typed_narrator_line");
            if (NarratorDialogue::sendLine(*operation, text)) {
                return true;
            }
            argReason = "narrator_refused";
            return false;
        }
        PlayerLineDelivery::setComplianceNext(false);
        PlayerLineDelivery::setAutoChat(false);
        if (onSubmit && onSubmit(text, epoch, false)) {
            // An NPC turn is newer than a narrator reading still waiting to start.
            NarratorDialogue::retireBook("npc_turn");
            return true;
        }
        argReason = "no_target";
        return false;
    }

    void ChatView::onQuery(const std::string& argPage, std::uint64_t argRequest) {
        // Read back for a send whose outcome the page never got. An older request is no longer waited
        // on. A newer one never arrived here: it is recorded as not received, so if it arrives late it
        // is refused as repeated, and the page may offer to send the text again. Nothing is sent.
        if (argPage == receiptPage && argRequest < receiptRequest) {
            spdlog::info("chat_query_ignored reason=older_request request={}", argRequest);
            return;
        }
        if (argPage != receiptPage || argRequest > receiptRequest) {
            receiptPage = argPage;
            receiptRequest = argRequest;
            receiptOutcome = "not_received";
            spdlog::info("chat_query_marked_not_received request={}", argRequest);
        }
        reportOutcome(argPage, argRequest, receiptOutcome);
    }

    void ChatView::onSceneNote(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
        std::uint64_t argOriginEpoch) {
        // A request already decided is never posted again; the newest one's outcome is repeated.
        if (argPage == noteReceiptPage && argRequest <= noteReceiptRequest) {
            spdlog::info("chat_scene_note_ignored reason=repeated_request request={}", argRequest);
            if (argRequest == noteReceiptRequest) {
                reportSceneNote(argPage, argRequest);
            }
            return;
        }
        noteReceiptPage = argPage;
        noteReceiptRequest = argRequest;
        noteReceiptMessage.clear();
        noteReceiptId.clear();

        // Like a typed line, the note must belong to the game still played when PrismaUI delivered it.
        if (LoadEpoch::isReady(argOriginEpoch) && argToken == argOriginEpoch) {
            noteReceiptOutcome = "not_sent";
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            std::string problem = "The scene note could not be sent.";
            auto onSettled = [page = argPage, request = argRequest](const std::string& argOutcome, const std::string& argMessage) {
                settleSceneNote(page, request, argOutcome, argMessage);
            };
            if (session && DialogueRequests::sendDirectorNote(argText, *session, std::move(onSettled), problem, &noteReceiptId)) {
                noteReceiptOutcome = "posting";
            } else {
                noteReceiptMessage = problem;
            }
        } else if (argToken != 0 && argToken == LoadEpoch::current() && (argOriginEpoch == 0 || argOriginEpoch == argToken)) {
            noteReceiptOutcome = "not_ready";
        } else {
            noteReceiptOutcome = "other_game";
        }
        spdlog::info("chat_scene_note_decided request={} outcome={}", argRequest, noteReceiptOutcome);
        reportSceneNote(argPage, argRequest);
    }

    void ChatView::onSceneNoteQuery(const std::string& argPage, std::uint64_t argRequest) {
        // Read back for a note whose outcome the page never got; a newer request never seen is closed off.
        if (argPage == noteReceiptPage && argRequest < noteReceiptRequest) {
            spdlog::info("chat_scene_note_query_ignored reason=older_request request={}", argRequest);
            return;
        }
        if (argPage != noteReceiptPage || argRequest > noteReceiptRequest) {
            noteReceiptPage = argPage;
            noteReceiptRequest = argRequest;
            noteReceiptOutcome = "not_received";
            noteReceiptMessage.clear();
            noteReceiptId.clear();
            spdlog::info("chat_scene_note_query_marked_not_received request={}", argRequest);
        }
        reportSceneNote(argPage, argRequest);
    }

    void ChatView::settleSceneNote(const std::string& argPage, std::uint64_t argRequest, const std::string& argOutcome, const std::string& argMessage) {
        // Only the note still remembered is settled; a later request of the page has replaced an older one.
        if (argPage != noteReceiptPage || argRequest != noteReceiptRequest || noteReceiptOutcome != "posting") {
            spdlog::info("chat_scene_note_settle_ignored request={} outcome={}", argRequest, argOutcome);
            return;
        }
        noteReceiptOutcome = argOutcome;
        noteReceiptMessage = argMessage;
        spdlog::info("chat_scene_note_settled request={} outcome={}", argRequest, argOutcome);
        if (isOpen && argPage == domPageId) {
            reportSceneNote(argPage, argRequest);
            return;
        }
        // The chat was closed while waiting: the Recent Context keeps the answer; the page asks again on opening.
        if (argOutcome == "posted") {
            addLine({}, "Scene note posted for eligible NPCs in this game.", "system");
        } else if (argOutcome == "unconfirmed") {
            addLine({}, "Not sure the note arrived. Reopen the chat to check.", "system");
        } else if (argOutcome != "other_game") {
            addLine({}, argMessage.empty() ? std::string("The scene note was not posted.") : "The scene note was not posted: " + argMessage, "system");
        }
    }

    void ChatView::reportSceneNote(const std::string& argPage, std::uint64_t argRequest) {
        // Carries the current opening; the page ignores an answer for another page, opening or request.
        callPage(SCENE_NOTE_RESULT_FUNCTION, nlohmann::json{{"page", argPage}, {"request", std::to_string(argRequest)},
                                                 {"opening", std::to_string(openingSequence)}, {"outcome", noteReceiptOutcome},
                                                 {"message", Text::limit(noteReceiptMessage, 200)}}
                                                 .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::reportOutcome(const std::string& argPage, std::uint64_t argRequest, const std::string& argOutcome,
        const std::string& argRefusal) {
        // Keep the reason with its request so a late refusal cannot replace an unrelated notice.
        callPage(SEND_RESULT_FUNCTION, nlohmann::json{{"page", argPage}, {"request", std::to_string(argRequest)},
                                           {"refusal", Text::limit(argRefusal, MAX_LINE_LENGTH)},
                                           {"opening", std::to_string(openingSequence)}, {"outcome", argOutcome}}
                                           .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::publishGroup(std::uint64_t argEpoch, bool argTargetsOnly) {
        // The page keeps the list only for this page, opening and game token, so a list of an earlier opening
        // or game can never be clicked. Choosing members can change who answers, so the target goes along.
        const auto session = LoadEpoch::sessionOf(argEpoch);
        if (!session) {
            return;
        }
        auto data = DialogueRequests::groupChoices(*session, argTargetsOnly);
        data["page"] = domPageId;
        data["opening"] = std::to_string(openingSequence);
        data["token"] = std::to_string(argEpoch);
        std::uint32_t targetHandle = 0;
        std::string targetRid;
        data["target"] = describeTarget ? describeTarget(targetHandle, targetRid) : std::string();
        data["answerRid"] = targetRid;
        data["targetsOnly"] = argTargetsOnly;
        if (!argTargetsOnly) {
            data["livePortrait"] = UiHost::portraitFor({}, targetHandle);
        }
        // The NPCs the Scene drawer offers to talk to.
        auto targets = DialogueRequests::targetChoices(targetHandle);
        for (auto& row : targets) {
            if (!row.contains("handle")) {
                continue;
            }
            // Reuse the live texture and stored gallery image without requesting new captures.
            const auto image = AutoPortraits::get().imageFor(row.at("rid").get<std::string>());
            row["portrait"] = UiHost::portraitFor(image, row.at("handle").get<std::uint32_t>());
            row.erase("handle");
            if (!image.empty()) {
                row["portraitUrl"] = BrowserView::portraitUrl({{"portrait_image_id", image}}, {});
            }
        }
        data["targets"] = std::move(targets);
        callPage(SET_GROUP_FUNCTION, data.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::callPage(const char* argFunction, const std::string& argJson) {
        // Before the page is ready its functions do not exist yet; the call is dropped.
        if (prisma && view && domReady) {
            api(prisma)->InteropCall(view, argFunction, argJson.c_str());
        }
    }
}
