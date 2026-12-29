// Own the chat window, its opening snapshots, page callbacks and narrator cue lifetime.

#include "ui/ChatView.h"
#include "ui/ChatViewInternal.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/books/BookReads.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/SmartWait.h"
#include "features/context/VanillaDialogue.h"
#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorCheckpoint.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/narrator/NarratorObject.h"
#include "features/orders/CompanionOrders.h"
#include "features/songs/PlayerSong.h"
#include "features/speech/SpeakerManager.h"
#include "features/vision/AutoPortraits.h"
#include "features/vision/ManualCapture.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/SoulgazeHandoff.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "ui/BrowserView.h"
#include "ui/ChatHypnosis.h"
#include "ui/ChatProfilePanel.h"
#include "ui/MasterMenuView.h"
#include "ui/UiHost.h"
#include "ui/ViewSupport.h"

// The SDK calls GetModuleHandle with a wide string, so this unit uses the Unicode Windows API.
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>
#include <chrono>
#include <future>
#include <memory>
#include <mutex>
#include <new>
#include <optional>
#include <set>
#include <thread>
#include <utility>

namespace chim {
    using chatViewDetail::api;
    using chatViewDetail::menuObject;
    using chatViewDetail::objectEpoch;
    using chatViewDetail::suggestionGeneration;

    namespace chatViewDetail {
        // The chat modes the server last listed for the LLM Model control, [{key, name, icon, color}], at most
        // ChatView::MAX_MODEL_MODES. Game thread only.
        nlohmann::json modelModes = nlohmann::json::array();
    }

    namespace {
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
    }

    namespace chatViewDetail {
        // The API worker checks this before spending a model call on a queued preview.
        std::atomic<std::uint64_t> suggestionGeneration{0};

        // The host returns an opaque pointer to the PrismaUI-compatible interface.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }
    }

    namespace {
        // Dispatch outside the state lock: the SDK is free to invoke a listener synchronously.
        struct CueCall {
            PRISMA_UI_API::IVPrismaUI1* bridge = nullptr;
            PrismaView view = 0;
            const char* function = nullptr;
            std::string data;

            // The caller has released the cue lock before entering the host.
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

            // A generation is usable only while the game still owns the foreground.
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
    }

    namespace chatViewDetail {
        // The item aimed at when the chat opened, whatever the narrator allows: the CHIM menu's Make this an NPC is
        // handed it when the chat's title opens the menu, since the crosshair pick is gone by then. Game thread only.
        std::optional<NarratorObjectSelection> menuObject;
        std::uint64_t objectEpoch = 0;
    }

    namespace {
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
            // Sent while the chat is closed, so it skips the opening checks of onCommand.
            if (action != command.end() && *action == "narratorCueHidden") {
                std::uint64_t cue = 0;
                if (const auto found = command.find("cue"); found != command.end() && found->is_string()) {
                    const auto& text = found->get_ref<const std::string&>();
                    std::from_chars(text.data(), text.data() + text.size(), cue);
                }
                UiHost::postFromPageCallback([cue]() { showIdlePage(cue); });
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

    // Recheck the closed page and the same foreground admission before sending voice.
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
                // A reloaded page shows the viewer again by itself; the player's choice is repeated. The compatible
                // page starts unfocused, showing only its passive Recent Context viewer, and setContextVisible() shows
                // it when there is something to see. Only JavaScript toggles its panels.
                setContextVisible(contextVisible);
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
            // A hidden Magelight page runs no animation frames, so it could never render the cue. Shown under the
            // lock, so showIdlePage() cannot hide it after reading the cue as absent.
            if (UiHost::isMagelight() && cuePage.bridge && cuePage.bridge->IsHidden(cuePage.view)) {
                cuePage.bridge->Show(cuePage.view);
            }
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
        // On Magelight the closed page may be hidden; showIdlePage() hides it again if the focus is refused.
        if (api(prisma)->IsHidden(view)) {
            api(prisma)->Show(view);
        }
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
        showIdlePage();
        ++suggestionGeneration;
        // Queued after the opening's own hold task, so a chat closed at once still lets its NPC go.
        GameTask::add(SKSE::GetTaskInterface(), []() { ConversationManners::onChatClosed(); });
        std::lock_guard lock(cuePage.mutex);
        cuePage.chatFocused = false;
        cuePage.available = pageCompatible && cuePage.generation == domGeneration && isCurrentPage(domGeneration);
    }

    void ChatView::showIdlePage(std::uint64_t argDroppedCue) {
        // PrismaUI keeps no menu open for a shown page, so there the closed page always stays shown.
        if (isOpen || !prisma || !view || !pageChecked || !pageCompatible) {
            return;
        }
        // Decided and applied under the cue lock, so a cue offered meanwhile is never hidden.
        std::lock_guard lock(cuePage.mutex);
        const bool cueShown = cuePage.active != 0 && cuePage.active != argDroppedCue && std::chrono::steady_clock::now() < cuePage.deadline;
        const bool wanted = !UiHost::isMagelight() || contextVisible || cueShown;
        if (wanted && api(prisma)->IsHidden(view)) {
            api(prisma)->Show(view);
        } else if (!wanted && !api(prisma)->IsHidden(view)) {
            api(prisma)->Hide(view);
        }
    }

    bool ChatView::isCurrentPage(std::uint64_t argGeneration) {
        // A page load PrismaUI reported but the game thread has not taken in yet is not current.
        return argGeneration == domGeneration && argGeneration == latestDomGeneration.load();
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

    void ChatView::callPage(const char* argFunction, const std::string& argJson) {
        // Before the page is ready its functions do not exist yet; the call is dropped.
        if (prisma && view && domReady) {
            api(prisma)->InteropCall(view, argFunction, argJson.c_str());
        }
    }
}
