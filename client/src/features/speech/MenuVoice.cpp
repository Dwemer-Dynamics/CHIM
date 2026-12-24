// Dialogue-menu player voice: the Accept wrap, the prefetch of visible choices and the click gate.
// See MenuVoice.h for the flow.

#include "features/speech/MenuVoice.h"
#include "features/speech/SilentLineVoice.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "net/ApiClient.h"

#include <condition_variable>
#include <format>
#include <optional>
#include <thread>

namespace chim {
    namespace {
        using CallbackFn = RE::FxDelegateHandler::CallbackFn;
        using AcceptFn = void (*)(RE::IMenu*, RE::FxDelegateHandler::CallbackProcessor*);

        // DialogueMenu::Accept is slot 0x01 of the menu's own table. Address Library ID 51507 is the
        // vanilla function on 1.6.1170, read from the game's table, so a slot another mod already
        // took is left alone. On Skyrim VR 1.4.15 it is the same slot: slot 0x01 of the VR DialogueMenu
        // table holds 0x1408A1870, read from SkyrimVR.exe 1.4.15.0 offline. The VR Address Library has
        // no ID for it (a missing ID stops the game), so VR uses the offset itself.
        constexpr std::size_t ACCEPT_SLOT = 0x01;
        constexpr std::uint64_t ACCEPT_ID = 51507;
        constexpr std::size_t VR_ACCEPT_OFFSET = 0x8A1870;

        constexpr auto PREFETCH_PATH = "/api/v1/player-voice/menu-prefetch";
        constexpr auto LINE_PATH = "/api/v1/player-voice/menu-line";
        constexpr auto CANCEL_PATH = "/api/v1/player-voice/menu-cancel";
        // The menu fills its list a moment after it opens and after each NPC line ends.
        constexpr auto LIST_SETTLE = std::chrono::milliseconds(300);
        // How often the gate asks again for a line the server is still making.
        constexpr auto LINE_RETRY = std::chrono::milliseconds(200);
        // The clicked entry's text in the vanilla, VR and common replacement menus (TopicList.selectedEntry).
        constexpr auto SELECTED_TEXT_PATH = "_root.DialogueMenu_mc.TopicList.selectedEntry.text";
        // Longest wait for the server's first answer about a clicked line, whatever the cold wait.
        constexpr auto FIRST_ANSWER_WAIT = std::chrono::milliseconds(800);

        AcceptFn                 originalAccept = nullptr;
        std::atomic<CallbackFn*> originalTopicClicked{nullptr};
        std::atomic<CallbackFn*> originalSkipText{nullptr};

        // Reads the protected response ID of a delegate call, which the game's handler needs back.
        struct ArgsPeek : RE::FxDelegateArgs {
            static const RE::GFxValue& responseId(const RE::FxDelegateArgs& argArgs) {
                return static_cast<const ArgsPeek&>(argArgs)._responseID;
            }
        };

        // Passes every callback the menu registers, putting MenuVoice in front of TopicClicked and SkipText.
        class Registrar final : public RE::FxDelegateHandler::CallbackProcessor {
        public:
            Registrar(RE::FxDelegateHandler::CallbackProcessor* argInner, CallbackFn* argTopicClicked, CallbackFn* argSkipText)
                : inner(argInner), topicClicked(argTopicClicked), skipText(argSkipText) {}

            // Swaps in the two handlers and remembers the game's own; every other name goes through as it is.
            void Process(const RE::GString& argName, CallbackFn* argMethod) override {
                const char*            name = argName.c_str();
                const std::string_view view = name ? name : "";
                if (view == "TopicClicked" && argMethod) {
                    originalTopicClicked = argMethod;
                    inner->Process(argName, topicClicked);
                    return;
                }
                if (view == "SkipText" && argMethod) {
                    originalSkipText = argMethod;
                    inner->Process(argName, skipText);
                    return;
                }
                inner->Process(argName, argMethod);
            }

        private:
            RE::FxDelegateHandler::CallbackProcessor* inner;
            CallbackFn*                               topicClicked;
            CallbackFn*                               skipText;
        };

        // The open dialogue menu and its movie, or nulls (UI thread).
        std::pair<RE::IMenu*, RE::GFxMovieView*> openDialogueMenu() {
            auto* ui = RE::UI::GetSingleton();
            if (!ui || !ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME)) {
                return {nullptr, nullptr};
            }
            const auto menu = ui->GetMenu(RE::DialogueMenu::MENU_NAME);
            return {menu.get(), menu ? menu->uiMovie.get() : nullptr};
        }

        // A server answer delivered to a waiting gate thread.
        struct PendingAnswer {
            std::mutex              mutex;
            std::condition_variable ready;
            bool                    done = false;
            ApiResponse             response;
        };
    }

    struct MenuVoice::HeldClick {
        // The call the game's handler gets when the click is released. Only number arguments are
        // held, so no Scaleform-managed value outlives the call it came from.
        RE::GFxValue              responseId;
        RE::FxDelegateHandler*    handler = nullptr;
        RE::GFxMovieView*         movie = nullptr;
        std::vector<RE::GFxValue> values;
        // Which click this is, the choice's text and the NPC spoken to.
        std::uint64_t                         generation = 0;
        std::chrono::steady_clock::time_point heldAt;
        std::string                           text;
        RE::FormID                            listenerId = 0;
        // The menu's session and the server settings when it was clicked.
        std::uint64_t epoch = 0;
        LoadSession   session;
        Settings      settings;
        // The player's line is voiced (menu voice on and the text read); false when the click is held only
        // while the NPC finishes a reply SilentLineVoice voiced.
        bool voicePlayer = false;
        // True while the gate waits for that NPC reply to end; a second click then skips it.
        std::atomic_bool waitingForNpc{false};
        // Set once the click went back to the game or was dropped.
        std::atomic_bool released{false};
    };

    MenuVoice& MenuVoice::get() {
        // Function-local static: created on first use, never destroyed (SKSE never unloads plugins).
        static MenuVoice* instance = new MenuVoice();
        return *instance;
    }

    void MenuVoice::install() {
        // Only the verified runtime, and only while the slot still holds the game's own Accept.
        const auto version = REL::Module::get().version();
        const bool vr = REL::Module::IsVR();
        if (vr ? version != REL::Version{1, 4, 15, 0} : version != REL::Version{1, 6, 1170, 0}) {
            spdlog::warn("menu_voice_hook_refused reason=unsupported_runtime version={} vr={}", version.string("."), vr);
            return;
        }
        REL::Relocation<std::uintptr_t> table{RE::VTABLE_DialogueMenu[0]};
        const auto* slots = reinterpret_cast<const std::uintptr_t*>(table.address());
        const std::uintptr_t expected = vr ? REL::Offset{VR_ACCEPT_OFFSET}.address() : REL::ID{ACCEPT_ID}.address();
        if (slots[ACCEPT_SLOT] != expected) {
            spdlog::warn("menu_voice_hook_refused reason=slot_mismatch current={:#x} expected={:#x}", slots[ACCEPT_SLOT], expected);
            return;
        }
        const auto accept = [](RE::IMenu* argMenu, RE::FxDelegateHandler::CallbackProcessor* argProcessor) {
            // A new menu instance: anything held for an earlier one is dropped first.
            get().dropHeldClick("menu_recreated");
            if (!argProcessor) {
                originalAccept(argMenu, argProcessor);
                return;
            }
            Registrar registrar(argProcessor, &MenuVoice::topicClicked, &MenuVoice::skipText);
            originalAccept(argMenu, &registrar);
        };
        originalAccept = reinterpret_cast<AcceptFn>(table.write_vfunc(ACCEPT_SLOT, static_cast<AcceptFn>(accept)));
        installed = true;
        spdlog::info("menu_voice_hook_installed slot={:#x} vr={}", ACCEPT_SLOT, vr);
    }

    void MenuVoice::onMenuOpened() {
        // A new conversation gets its own chain; the server prepares lines per chain.
        if (!installed) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            chainId = Uuid::random();
            menuEpoch = LoadEpoch::ready();
            ++menuGeneration;
            lastPrefetch.clear();
            settings = Settings{};
        }
        schedulePrefetch(LIST_SETTLE);
    }

    void MenuVoice::onMenuClosed() {
        // The player's line stops, a held click is dropped and the server stops preparing lines.
        if (!installed) {
            return;
        }
        dropHeldClick("menu_closed");
        std::string   closedChain;
        std::uint64_t closedEpoch = 0;
        {
            std::lock_guard lock(mutex);
            closedChain = std::exchange(chainId, std::string());
            closedEpoch = std::exchange(menuEpoch, 0);
            ++menuGeneration;
            lastPrefetch.clear();
        }
        const auto session = LoadEpoch::sessionOf(closedEpoch);
        if (closedChain.empty() || !session) {
            return;
        }
        ApiClient::get().post(CANCEL_PATH, {{"session_id", session->sessionId}, {"chain_id", closedChain}}, nullptr, closedEpoch);
    }

    void MenuVoice::onTopicEnded() {
        // After an NPC line ends the menu shows the next choices; they are read once the list settled.
        if (!installed) {
            return;
        }
        bool open = false;
        {
            std::lock_guard lock(mutex);
            open = !chainId.empty();
        }
        if (open) {
            schedulePrefetch(LIST_SETTLE);
        }
    }

    void MenuVoice::schedulePrefetch(std::chrono::milliseconds argDelay) {
        // A short timer thread, then a game-thread task; a menu closed or replaced meanwhile sends nothing.
        std::uint64_t generation = 0;
        {
            std::lock_guard lock(mutex);
            generation = menuGeneration;
        }
        std::thread([this, generation, argDelay]() {
            std::this_thread::sleep_for(argDelay);
            GameTask::add(SKSE::GetTaskInterface(), [this, generation]() {
                {
                    std::lock_guard lock(mutex);
                    if (generation != menuGeneration) {
                        return;
                    }
                }
                sendPrefetch();
            });
        }).detach();
    }

    void MenuVoice::sendPrefetch() {
        // Reads the visible choices in menu order and sends them when they differ from the last prefetch.
        const auto* topics = RE::MenuTopicManager::GetSingleton();
        if (!topics || !topics->dialogueList) {
            return;
        }
        auto        lines = nlohmann::json::array();
        std::string joined;
        for (const auto* dialogue : *topics->dialogueList) {
            if (lines.size() >= MAX_LINES) {
                break;
            }
            const auto text = dialogue ? Text::limit(Text::from(dialogue->topicText.c_str()), MAX_LINE_BYTES) : std::string();
            lines.push_back(text);
            joined += text + '\n';
        }
        if (lines.empty()) {
            return;
        }

        std::string   chain;
        std::uint64_t epoch = 0;
        std::uint64_t generation = 0;
        {
            std::lock_guard lock(mutex);
            if (chainId.empty() || joined == lastPrefetch) {
                return;
            }
            chain = chainId;
            epoch = menuEpoch;
            generation = menuGeneration;
        }
        const auto session = LoadEpoch::sessionOf(epoch);
        if (!session) {
            return;
        }
        nlohmann::json body = {{"type", "player_voice.menu_prefetch"}, {"session_id", session->sessionId}, {"chain_id", chain}, {"lines", lines}};
        ApiClient::get().post(PREFETCH_PATH, std::move(body), [this, generation, joined](const ApiResponse& argResponse) {
            // The answer carries the settings; it is kept only for the menu that asked. Only an answered
            // list counts as sent, so a list the server missed is sent again after the next NPC line.
            if (argResponse.status != 202 || !argResponse.body.is_object()) {
                spdlog::info("menu_voice_prefetch_refused status={} error={}", argResponse.status, argResponse.error);
                return;
            }
            const auto& answer = argResponse.body;
            Settings    received;
            received.enabled = answer.value("enabled", false);
            received.wait = answer.value("wait", std::string("finish"));
            received.coldWaitMs = std::clamp(answer.value("cold_wait_ms", 1500), 0, 5000);
            std::lock_guard lock(mutex);
            if (generation == menuGeneration) {
                settings = received;
                lastPrefetch = joined;
            }
            spdlog::debug("menu_voice_prefetch_answered enabled={} wait={} cold_wait_ms={}", received.enabled, received.wait, received.coldWaitMs);
        }, epoch);
    }

    void MenuVoice::topicClicked(const RE::FxDelegateArgs& argArgs) {
        // A held click is released later by the gate; anything else goes to the game's handler now.
        auto* original = originalTopicClicked.load();
        if (!original) {
            return;
        }
        if (!get().holdClick(argArgs)) {
            original(argArgs);
        }
    }

    void MenuVoice::skipText(const RE::FxDelegateArgs& argArgs) {
        // A second click while a choice is held asks to skip a line that has not started; it is ignored.
        std::shared_ptr<HeldClick> held;
        {
            std::lock_guard lock(get().mutex);
            held = get().heldClick;
        }
        if (held && !held->released) {
            spdlog::debug("menu_voice_skip_ignored reason=choice_held");
            return;
        }
        // The line being skipped stops its CHIM voice too.
        SilentLineVoice::get().onSkipText();
        if (auto* original = originalSkipText.load()) {
            original(argArgs);
        }
    }

    bool MenuVoice::holdClick(const RE::FxDelegateArgs& argArgs) {
        // UI thread. A click is held only when the server said the feature is on for this menu, the
        // clicked choice can be read and nothing else is speaking.
        std::lock_guard lock(mutex);
        // A released click stays here until its UI task handed it to the game, so a click in between waits too.
        if (heldClick) {
            // A click while the held one waits for the NPC's voiced reply skips that reply.
            if (heldClick->waitingForNpc) {
                SilentLineVoice::get().onSkipText();
            }
            spdlog::debug("menu_voice_click_ignored reason=choice_held");
            return true;
        }
        const auto session = LoadEpoch::sessionOf(menuEpoch);
        // A reply SilentLineVoice voiced may still be playing: the choice then waits for it, voiced or not.
        const bool npcHold = SilentLineVoice::get().holdsNextChoice();
        if ((!settings.enabled && !npcHold) || chainId.empty() || !session || argArgs.GetArgCount() < 1 || !argArgs[0].IsNumber()) {
            return false;
        }
        for (std::uint32_t index = 0; index < argArgs.GetArgCount(); ++index) {
            if (!argArgs[index].IsNumber() && !argArgs[index].IsUndefined()) {
                return false;
            }
        }
        const auto& responseId = ArgsPeek::responseId(argArgs);
        if (!responseId.IsNumber() && !responseId.IsUndefined() && !responseId.IsNull()) {
            return false;
        }
        const auto* topics = RE::MenuTopicManager::GetSingleton();
        if (!topics || !topics->dialogueList) {
            return false;
        }
        // The words to speak are the ones the menu shows for the clicked entry. When the movie cannot be
        // read, the choice's topicIndex, its position in the manager's dialogue list, gives them instead.
        std::string  text;
        RE::GFxValue shown;
        if (auto* movie = argArgs.GetMovie(); movie && movie->GetVariable(&shown, SELECTED_TEXT_PATH) && shown.IsString()) {
            text = Text::limit(Text::from(shown.GetString()), MAX_LINE_BYTES);
        }
        if (text.empty()) {
            const auto   wanted = static_cast<std::int64_t>(argArgs[0].GetNumber());
            std::int64_t position = 0;
            for (const auto* dialogue : *topics->dialogueList) {
                if (position++ == wanted) {
                    text = dialogue ? Text::limit(Text::from(dialogue->topicText.c_str()), MAX_LINE_BYTES) : std::string();
                    break;
                }
            }
        }
        if (text.empty() && !npcHold) {
            return false;
        }
        if (!npcHold && SpeakerManager::get().busyForCompanionComment()) {
            spdlog::info("menu_voice_click_passed reason=speaker_busy");
            return false;
        }

        auto click = std::make_shared<HeldClick>();
        click->responseId = responseId;
        click->handler = argArgs.GetHandler();
        click->movie = argArgs.GetMovie();
        for (std::uint32_t index = 0; index < argArgs.GetArgCount(); ++index) {
            click->values.push_back(argArgs[index]);
        }
        click->generation = ++clickGeneration;
        click->heldAt = std::chrono::steady_clock::now();
        click->text = std::move(text);
        const auto speaker = topics->speaker.get();
        click->listenerId = speaker ? speaker->GetFormID() : 0;
        click->epoch = menuEpoch;
        click->session = *session;
        click->settings = settings;
        click->voicePlayer = settings.enabled && !click->text.empty();
        click->waitingForNpc = npcHold;
        heldClick = click;
        std::thread([this, click]() { runGate(click); }).detach();
        return true;
    }

    void MenuVoice::runGate(std::shared_ptr<HeldClick> argClick) {
        // First lets the NPC finish a reply SilentLineVoice voiced, then asks for the line until it is ready or
        // the cold wait ran out, plays it, and releases the click when the server's wait setting says the NPC
        // may answer.
        const auto current = [this, argClick]() { return clickGeneration.load() == argClick->generation && !argClick->released; };
        if (argClick->waitingForNpc) {
            const auto npcDeadline = argClick->heldAt + SilentLineVoice::MAX_CHOICE_HOLD;
            while (current() && SilentLineVoice::get().holdsNextChoice() && std::chrono::steady_clock::now() < npcDeadline) {
                std::this_thread::sleep_for(std::chrono::milliseconds(20));
            }
            argClick->waitingForNpc = false;
            if (!current()) {
                return;
            }
            if (!argClick->voicePlayer) {
                release(argClick, "npc_line_ended");
                return;
            }
        }
        const auto gateStart = std::chrono::steady_clock::now();
        const auto coldDeadline = gateStart + std::chrono::milliseconds(argClick->settings.coldWaitMs);
        // The first answer always gets a short wait, so a ready line still plays with a cold wait of 0.
        const auto answerDeadline = std::max(coldDeadline, gateStart + FIRST_ANSWER_WAIT);
        const auto hardDeadline = gateStart + MAX_HOLD;
        // The line itself stops only when the click is dropped (menu closed, another click), never when
        // the click goes back to the game: the NPC may start while the player is still talking.
        const auto generation = argClick->generation;
        const auto lineCurrent = [this, generation]() { return clickGeneration.load() == generation; };

        std::optional<nlohmann::json> ready;
        while (current()) {
            auto pending = std::make_shared<PendingAnswer>();
            nlohmann::json body = {{"session_id", argClick->session.sessionId}, {"text", argClick->text}};
            const bool queued = ApiClient::get().post(LINE_PATH, std::move(body), [pending](const ApiResponse& argResponse) {
                std::lock_guard lock(pending->mutex);
                pending->response = argResponse;
                pending->done = true;
                pending->ready.notify_all();
            }, argClick->epoch);
            if (!queued) {
                break;
            }
            {
                std::unique_lock lock(pending->mutex);
                pending->ready.wait_until(lock, answerDeadline, [&pending]() { return pending->done; });
                if (!pending->done) {
                    break;
                }
            }
            const auto& answer = pending->response.body;
            const auto  state = pending->response.status == 200 && answer.is_object() ? answer.value("state", std::string()) : std::string();
            if (state == "ready") {
                ready = answer;
                break;
            }
            if (state != "queued" || std::chrono::steady_clock::now() + LINE_RETRY >= coldDeadline) {
                spdlog::info("menu_voice_line_unvoiced state={} status={}", state.empty() ? "none" : state, pending->response.status);
                break;
            }
            std::this_thread::sleep_for(LINE_RETRY);
        }
        if (!ready || !current()) {
            release(argClick, "unvoiced");
            return;
        }

        // The line plays as the player's own voice; the choice is already on screen, so no subtitle.
        auto ended = std::make_shared<std::atomic_bool>(false);
        SpeechLine line;
        line.speakerId = SpeechLine::PLAYER_ID;
        line.listenerId = argClick->listenerId;
        line.text = ready->value("text", argClick->text);
        line.audioPath = ready->value("audio_file", std::string());
        line.hideSubtitle = true;
        line.originEpoch = argClick->epoch;
        line.utteranceId = std::format("menu-voice-{}", argClick->generation);
        line.playbackCurrent = lineCurrent;
        line.onPresentation = [ended](const char*, bool) { ended->store(true); };
        if (line.audioPath.empty() || !SpeakerManager::get().say(std::move(line))) {
            release(argClick, "not_queued");
            return;
        }
        const auto duration = std::chrono::milliseconds(std::max(0, ready->value("duration_ms", 0)));
        const auto& wait = argClick->settings.wait;
        if (wait == "none") {
            release(argClick, "no_wait");
            return;
        }
        // Overlap releases a little before the clip's end, counted from when the player starts speaking
        // (SpeakerManager reports the player as its speaker once the audio was fetched and begun).
        const bool overlap = wait == "overlap" && duration > OVERLAP;
        std::optional<std::chrono::steady_clock::time_point> earlyRelease;
        while (current() && !ended->load()) {
            const auto now = std::chrono::steady_clock::now();
            if (overlap && !earlyRelease && SpeakerManager::get().activeSpeaker() == SpeechLine::PLAYER_ID) {
                earlyRelease = now + duration - OVERLAP;
            }
            if ((earlyRelease && now >= *earlyRelease) || now >= hardDeadline) {
                break;
            }
            std::this_thread::sleep_for(std::chrono::milliseconds(20));
        }
        if (current()) {
            release(argClick, ended->load() ? "line_ended" : "timer");
        }
    }

    void MenuVoice::release(std::shared_ptr<HeldClick> argClick, const char* argReason) {
        // The game's handler runs on the UI thread, once, and only for the menu that was clicked.
        if (argClick->released.exchange(true)) {
            return;
        }
        const auto heldMs = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - argClick->heldAt).count();
        spdlog::info("menu_voice_click_released reason={} held_ms={}", argReason, heldMs);
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("menu_voice_release_failed reason=no_task_interface");
            std::lock_guard lock(mutex);
            if (heldClick == argClick) {
                heldClick.reset();
            }
            return;
        }
        tasks->AddUITask([this, argClick]() {
            {
                std::lock_guard lock(mutex);
                if (heldClick == argClick) {
                    heldClick.reset();
                }
            }
            const auto [menu, movie] = openDialogueMenu();
            auto* original = originalTopicClicked.load();
            if (!original || !menu || movie != argClick->movie || static_cast<RE::FxDelegateHandler*>(menu) != argClick->handler) {
                spdlog::info("menu_voice_release_dropped reason=menu_gone");
                return;
            }
            const RE::FxDelegateArgs args(argClick->responseId, argClick->handler, argClick->movie, argClick->values.data(),
                static_cast<std::uint32_t>(argClick->values.size()));
            original(args);
        });
    }

    void MenuVoice::dropHeldClick(const char* argReason) {
        // A new click generation makes the gate and the playing line stop; the click never reaches the game.
        std::shared_ptr<HeldClick> held;
        {
            std::lock_guard lock(mutex);
            held = std::exchange(heldClick, nullptr);
        }
        ++clickGeneration;
        if (held && !held->released.exchange(true)) {
            spdlog::info("menu_voice_click_dropped reason={}", argReason);
        }
    }
}
