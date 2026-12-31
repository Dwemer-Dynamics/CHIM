// Push-to-talk. See PushToTalk.h. A take moves through: key down (listener chosen, pending server
// replies cancelled) -> speech held quiet -> recording -> key up -> upload. NPC text goes to the
// guarded gameplay poll. Narrator text uses the worker and its frozen admission.
// Desktop focus protects open mic and keyboard input unless the user allows background VR hotkeys.

#include "skyrim/VrHaptics.h"
#include "skyrim/VrWrist.h"
#include "features/dialogue/PushToTalk.h"

#include "audio/Microphone.h"
#include "core/Config.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/OpenMic.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "features/references/ReferenceResolver.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/speech/SpeakerManager.h"
#include "features/trading/ConfirmedTrading.h"
#include "features/trading/RoomRental.h"
#include "features/orders/MakeFollower.h"
#include "features/trading/HireCarriage.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/UseSoulGaze.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "ui/ChatView.h"
#include "ui/ConfirmationView.h"
#include "ui/InteractView.h"

#include "skyrim/VrInput.h"

#include <Windows.h>

#include <format>

namespace chim {
    // Plain Win32 so the worker can check even while the game thread is suspended.
    bool PushToTalk::gameInForeground() {
        const auto window = GetForegroundWindow();
        DWORD      processId = 0;
        return window && GetWindowThreadProcessId(window, &processId) != 0 && processId == GetCurrentProcessId();
    }

    namespace {
        // Headset input is independent of the desktop window. Keep open mic and ordinary keyboard takes protected.
        bool allowsBackgroundTalk() {
            const auto& config = Config::get();
            return config.vr && (Config::key(Hotkey::PushToTalk) >= Config::FIRST_VR_KEY || config.vrBackgroundKeyboard);
        }
    }

    PushToTalk& PushToTalk::get() {
        // Heap allocated and never deleted, so no destructor joins the worker at process exit.
        static auto* instance = new PushToTalk();
        return *instance;
    }

    bool PushToTalk::start(bool argOpenMic) {
        // Off unless a key is set or open mic needs the worker for its takes.
        if (Config::key(Hotkey::PushToTalk) == 0 && !argOpenMic) {
            spdlog::info("push_to_talk_disabled reason=no_key");
            return false;
        }
        if (running) {
            return true;
        }
        try {
            worker = std::thread(&PushToTalk::run, this);
        } catch (const std::system_error& argError) {
            spdlog::error("push_to_talk_disabled reason=thread_start_failed code={}", argError.code().value());
            return false;
        }
        running = true;
        spdlog::info("push_to_talk_ready key={} max_seconds={} open_mic={}", Config::key(Hotkey::PushToTalk), Config::get().voice.maxSeconds, argOpenMic);
        return true;
    }

    // This path uses the explicit target and published admission only, even on the input thread.
    bool PushToTalk::onNarratorKeyDown(bool argGesture) {
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || !NarratorDialogue::isTarget(*session)) {
            return false;
        }
        const auto admission = ChatView::narratorVoiceAdmission();
        if (!running || admission == 0) {
            spdlog::info("push_to_talk_press_refused reason=narrator_voice_admission");
            return true;
        }
        const auto press = cancelTake("new_take", 0, true);
        if (press == 0) {
            return true;
        }
        // An accepted press withdraws a purchase or a room that has not been paid, even when the narrator then refuses the take.
        ConfirmedTrading::get().cancelPending("push_to_talk");
        RoomRental::get().cancelPending("push_to_talk");
        HireCarriage::get().cancel("push_to_talk");
        MakeFollower::get().cancel("push_to_talk");
        Soulgaze::get().cancel();
        UseSoulGaze::get().cancel("push_to_talk");
        const auto maxLength = std::chrono::milliseconds(static_cast<long long>(Config::get().voice.maxSeconds * 1000.0f));
        // Outside the chat nothing else shows that the key now talks to the narrator, so the take names who hears it.
        const auto listener = NarratorDialogue::targetName(*session);
        std::uint64_t takeId;
        {
            std::lock_guard lock(mutex);
            if (narratorPress != press || !isCurrent(press)) {
                return true;
            }
            auto turn = NarratorDialogue::beginVoice(*session, admission);
            if (!turn || !NarratorDialogue::voiceCurrent(*turn)) {
                spdlog::info("push_to_talk_press_refused reason=narrator_unavailable");
                return true;
            }
            takeId = ++currentTake;
            heldTake = takeId;
            narratorTakeAdmission = admission;
            pending = Take{takeId, {}, std::move(turn), maxLength};
            listenerLabel = "Narrator";
            pending->gesture = argGesture;
            gestureTake = argGesture ? takeId : 0;
        }
        wakeUp.notify_all();
        spdlog::info("push_to_talk_pressed take={} mode=narrator", takeId);
        // The input poll skips notices while a narrator take is held, so this one goes straight to the game thread,
        // shown only while that same take is still current.
        if (const auto* tasks = listener.empty() ? nullptr : SKSE::GetTaskInterface()) {
            GameTask::add(tasks, [this, takeId, text = "CHIM: Speaking privately to " + listener + "."]() {
                if (isCurrent(takeId)) {
                    RE::SendHUDMessage::ShowHUDMessage(text.c_str(), nullptr, false);
                }
            });
        }
        return true;
    }

    // A changed target or cancelled take cannot redirect the original narrator key release.
    bool PushToTalk::onNarratorKeyUp() {
        std::lock_guard lock(mutex);
        if (gestureTake && gestureTake == heldTake) {
            return true;
        }
        if (narratorPress == 0) {
            return false;
        }
        const bool heldNarratorTake = heldTake != 0 && narratorTakeAdmission != 0;
        const bool ownedRelease = isCurrent(narratorPress) || heldNarratorTake;
        narratorPress = 0;
        if (heldNarratorTake) {
            releasedTake = heldTake;
            heldTake = 0;
        }
        return ownedRelease;
    }

    void PushToTalk::queueKeyDown() {
        const auto generation = currentTake.load();
        const auto epoch = LoadEpoch::ready();
        if (!running || epoch == 0 || (!allowsBackgroundTalk() && !gameInForeground())) {
            return;
        }
        std::lock_guard lock(mutex);
        if (isCurrent(generation) && LoadEpoch::isReady(epoch)) {
            queuedPress = QueuedPress{++keyEdge, generation, epoch, std::chrono::steady_clock::now() + DELIVERY_TIMEOUT};
            spdlog::info("push_to_talk_input_receipt outcome=queued");
        }
    }

    void PushToTalk::toggleGesture() {
        // Never submit a button-owned take or treat a stale release as a new press.
        {
            std::lock_guard lock(mutex);
            if (gestureTake && heldTake == gestureTake) {
                releasedTake = heldTake;
                heldTake = 0;
                narratorPress = 0;
                return;
            }
            if (heldTake || queuedPress) {
                return;
            }
        }
        if (gameInForeground() && !onNarratorKeyDown(true)) {
            startOrdinaryTake(nullptr, true);
        }
    }

    void PushToTalk::onKeyDown() {
        startOrdinaryTake(nullptr);
    }

    void PushToTalk::startOrdinaryTake(const QueuedPress* argPress, bool argGesture) {
        // Presses in menus and the chat are ignored, as the key may mean something else there. The
        // listener is chosen now, when the player starts speaking, and kept for the whole take. Speaking
        // interrupts the NPCs: replies the server has not delivered yet are cancelled now, so none of
        // them is heard after this take, even when it records nothing.
        if (!running) {
            spdlog::info("push_to_talk_press_refused reason=not_running");
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("push_to_talk_press_refused reason=press_thread");
            return;
        }
        if (inputBlocked()) {
            spdlog::info("push_to_talk_press_refused reason=ui_blocked");
            return;
        }
        if (argPress && (!LoadEpoch::isReady(argPress->epoch) || (!allowsBackgroundTalk() && !gameInForeground()) ||
                         std::chrono::steady_clock::now() >= argPress->expires)) {
            return;
        }
        const auto* main = RE::Main::GetSingleton();
        if (argPress && !allowsBackgroundTalk() && main && !main->GetRuntimeData().gameActive) {
            return;
        }
        const auto previousTake = cancelTake("new_take", 0, false, argPress);
        if (previousTake == 0) {
            return;
        }
        // An accepted press withdraws a purchase or a room that has not been paid, even when no listener is found below.
        ConfirmedTrading::get().cancelPending("push_to_talk");
        RoomRental::get().cancelPending("push_to_talk");
        HireCarriage::get().cancel("push_to_talk");
        MakeFollower::get().cancel("push_to_talk");
        UseSoulGaze::get().cancel("push_to_talk");
        if (argPress) {
            Soulgaze::get().cancel();
        }
        // While the in-game assistant is the chat target the take goes to it: no NPC is chosen and NPC replies are
        // left alone, as for the narrator. The press names who hears it, since nothing else shows it outside the chat.
        const auto readySession = LoadEpoch::sessionOf(LoadEpoch::ready());
        const bool toAssistant = readySession && AssistantDialogue::isTarget(*readySession);
        std::optional<DialogueTarget> target;
        if (!toAssistant) {
            std::string problem;
            // Pin the aimed actor before recording and defer any join until delivery.
            target = DialogueRequests::prepareTarget(problem, true, true, true, true);
            if (!target) {
                RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + problem).c_str(), nullptr, false);
                return;
            }
            DialogueRequests::cancelRepliesForMicrophone();
            ConversationManners::holdListener(target->listenerHandle.get().get(), "push_to_talk");
        }
        std::uint64_t    takeId = 0;
        const auto       maxLength = std::chrono::milliseconds(static_cast<long long>(Config::get().voice.maxSeconds * 1000.0f));
        {
            std::lock_guard lock(mutex);
            if (!isCurrent(previousTake) || (argPress && (keyEdge != argPress->edge || !LoadEpoch::isReady(argPress->epoch)))) {
                return;
            }
            takeId = ++currentTake;
            heldTake = takeId;
            openMicTake = 0;
            auto* player = RE::PlayerCharacter::GetSingleton();
            const auto* cell = player ? player->GetParentCell() : nullptr;
            pending = Take{takeId, target ? *target : DialogueTarget{}, std::nullopt, maxLength,
                ServerSocket::get().connectionEpoch(), cell ? cell->GetFormID() : 0};
            pending->gesture = argGesture;
            gestureTake = argGesture ? takeId : 0;
            if (toAssistant) {
                pending->assistant = *readySession;
            }
            listenerLabel = toAssistant ? "Assistant" : pending->target.listenerLabel();
            transcript.reset();
            notice.clear();
        }
        wakeUp.notify_all();
        if (toAssistant) {
            spdlog::info("push_to_talk_pressed take={} mode=assistant", takeId);
            return;
        }
        spdlog::info("push_to_talk_pressed take={} listener={:08X} reason={}", takeId, target->listenerId, target->reason);
    }

    bool PushToTalk::startOpenMicTake(std::uint64_t argUtterance) {
        // The same steps as a key press (startOrdinaryTake), without a key: nothing is shown when no take can
        // start, because open mic hears many sounds the player did not mean as a line.
        if (!running || !ActorCondition::onMainThread() || inputBlocked() || !gameInForeground() || keyTakeActive()) {
            return false;
        }
        const auto* main = RE::Main::GetSingleton();
        if (main && !main->GetRuntimeData().gameActive) {
            return false;
        }
        const auto previousTake = cancelTake("open_mic", 0, false);
        if (previousTake == 0) {
            return false;
        }
        std::string problem;
        // Background speech cannot recruit a new group member.
        const auto target = DialogueRequests::prepareTarget(problem, true, true, true);
        if (!target) {
            spdlog::info("open_mic_take_refused utterance={} reason=no_listener", argUtterance);
            return false;
        }
        // Speaking is a new player turn, as with a key press: unpaid purchases and rooms are withdrawn.
        ConfirmedTrading::get().cancelPending("push_to_talk");
        RoomRental::get().cancelPending("push_to_talk");
        HireCarriage::get().cancel("push_to_talk");
        MakeFollower::get().cancel("push_to_talk");
        UseSoulGaze::get().cancel("push_to_talk");
        Soulgaze::get().cancel();
        DialogueRequests::cancelRepliesForMicrophone();
        ConversationManners::holdListener(target->listenerHandle.get().get(), "open_mic");
        std::uint64_t takeId = 0;
        {
            std::lock_guard lock(mutex);
            if (!isCurrent(previousTake) || heldTake != 0 || narratorPress != 0) {
                return false;
            }
            takeId = ++currentTake;
            openMicTake = argUtterance;
            auto* player = RE::PlayerCharacter::GetSingleton();
            const auto* cell = player ? player->GetParentCell() : nullptr;
            pending = Take{takeId, *target, std::nullopt,
                std::chrono::milliseconds(static_cast<long long>(Config::MAX_VOICE_SECONDS * 1000.0f)),
                ServerSocket::get().connectionEpoch(), cell ? cell->GetFormID() : 0, argUtterance};
            listenerLabel = target->listenerLabel();
            transcript.reset();
            notice.clear();
        }
        wakeUp.notify_all();
        if (Config::get().vr && Config::get().vrShowTarget) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + target->listenerLabel()).c_str());
        }
        spdlog::info("push_to_talk_pressed take={} listener={:08X} reason={} source=open_mic utterance={}", takeId, target->listenerId, target->reason,
            argUtterance);
        return true;
    }

    void PushToTalk::cancelOpenMic(const char* argReason) {
        {
            std::lock_guard lock(mutex);
            if (openMicTake == 0) {
                return;
            }
        }
        cancel(argReason);
    }

    std::string PushToTalk::recordingListener() {
        std::lock_guard lock(mutex);
        if (pending || transcript || targeting || (activeTake && isCurrent(activeTake))) {
            return listenerLabel.empty() ? "No listener" : listenerLabel;
        }
        return {};
    }

    bool PushToTalk::recordingHeld() {
        std::lock_guard lock(mutex);
        return heldTake != 0;
    }

    bool PushToTalk::keyTakeActive() {
        std::lock_guard lock(mutex);
        const bool takeInProgress = pending.has_value() || transcript.has_value() || targeting.has_value() || activeTake != 0;
        // A finished narrator take leaves its admission set until the next cancel, so only one still in progress counts.
        const bool narratorTake = narratorTakeAdmission != 0 && (pending.has_value() || activeTake != 0);
        return queuedPress.has_value() || heldTake != 0 || narratorPress != 0 || narratorTake || (takeInProgress && openMicTake == 0);
    }

    bool PushToTalk::openMicTakeActive() {
        std::lock_guard lock(mutex);
        return openMicTake != 0 && (pending.has_value() || transcript.has_value() || targeting.has_value() || activeTake != 0);
    }

    void PushToTalk::onKeyUp() {
        // A release before dispatch drops the queued press. A release during dispatch also
        // changes the edge so the main thread cannot publish a take that will never see key-up.
        std::lock_guard lock(mutex);
        ++keyEdge;
        queuedPress.reset();
        if (heldTake != 0 && heldTake != gestureTake) {
            releasedTake = heldTake;
            heldTake = 0;
        }
    }

    void PushToTalk::onMenuOpened(std::string_view argMenuName) {
        // The menus named here do not all pause the game, but each takes the player out of speaking to the NPC.
        auto* ui = RE::UI::GetSingleton();
        if (!ui) {
            return;
        }
        const bool takesOver = argMenuName == RE::DialogueMenu::MENU_NAME || argMenuName == RE::Console::MENU_NAME || argMenuName == RE::InventoryMenu::MENU_NAME ||
                               argMenuName == RE::ContainerMenu::MENU_NAME || argMenuName == RE::BarterMenu::MENU_NAME || argMenuName == RE::GiftMenu::MENU_NAME;
        const auto menu = ui->GetMenu(argMenuName);
        if (takesOver || (menu && menu->PausesGame())) {
            cancel("menu");
        }
    }

    std::uint64_t PushToTalk::cancel(const char* argReason) {
        return cancelTake(argReason, 0, false);
    }

    void PushToTalk::cancelNarrator(std::uint64_t argAdmission, const char* argReason) {
        if (argAdmission != 0) {
            cancelTake(argReason, argAdmission, false);
        }
    }

    std::uint64_t PushToTalk::cancelTake(const char* argReason, std::uint64_t argAdmission, bool argReserveNarrator,
        const QueuedPress* argPress) {
        // A new take ID makes every later step of the old take drop it, including a transcript already
        // on its way to the game thread. The upload is stopped without waiting for it.
        std::uint64_t    cancelledTake = 0;
        bool             active = false;
        std::stop_source upload{std::nostopstate};
        std::stop_source decision{std::nostopstate};
        {
            std::lock_guard lock(mutex);
            // A new first press can recover when focus loss swallowed the cancelled take's key-up.
            const bool narratorPressActive = narratorPress != 0 && (isCurrent(narratorPress) || (heldTake != 0 && narratorTakeAdmission != 0));
            if ((argAdmission != 0 && narratorTakeAdmission != argAdmission) || (argReserveNarrator && narratorPressActive) ||
                (argPress && (keyEdge != argPress->edge || !isCurrent(argPress->generation)))) {
                return 0;
            }
            cancelledTake = currentTake++;
            queuedPress.reset();
            if (argReserveNarrator) {
                narratorPress = cancelledTake + 1;
            }
            active = pending.has_value() || transcript.has_value() || targeting.has_value() || (activeTake != 0 && activeTake == cancelledTake);
            heldTake = 0;
            gestureTake = 0;
            openMicTake = 0;
            if (narratorTakeAdmission != 0) {
                NarratorDialogue::retireVoiceStatus(cancelledTake);
            }
            narratorTakeAdmission = 0;
            pending.reset();
            listenerLabel.clear();
            transcript.reset();
            notice.clear();
            upload = uploadStop;
            if (targeting) {
                decision = targeting->stop;
                targeting.reset();
            }
        }
        wakeUp.notify_all();
        upload.request_stop();
        decision.request_stop();
        if (active) {
            if (std::string_view(argReason) == "player_cancel") {
                VrHaptics::play(VrHaptics::Cue::CANCEL);
            }
            spdlog::info("push_to_talk_cancelled take={} reason={}", cancelledTake, argReason);
        }
        return cancelledTake + 1;
    }

    void PushToTalk::run() {
        // One take at a time. A take that throws is logged and its hold released; the worker goes on.
        // First, once, the recording devices are listed in the log on this worker (never the game
        // thread), so the player can copy an ID for [Voice] MicrophoneDeviceId. It cannot throw.
        Microphone::logCaptureDevices(Config::get().voice.microphoneDeviceId);
        while (true) {
            Take take;
            std::string decisionBody;
            std::stop_token decisionStop;
            std::uint64_t decisionTake = 0;
            std::chrono::steady_clock::time_point decisionDeadline;
            {
                std::unique_lock lock(mutex);
                if (gestureTake && gestureTake == activeTake) {
                    if (heldTake == gestureTake) {
                        heldTake = 0;
                        narratorPress = 0;
                    }
                    gestureTake = 0;
                }
                activeTake = 0;
                wakeUp.wait(lock, [this]() { return pending || (targeting && !targeting->request.empty()); });
                if (pending) {
                    take = std::move(*pending);
                    pending.reset();
                    activeTake = take.id;
                } else {
                    decisionBody.swap(targeting->request);
                    decisionStop = targeting->stop.get_token();
                    decisionTake = targeting->line.take.id;
                    decisionDeadline = targeting->deadline;
                }
            }
            if (decisionTake != 0) {
                askForTarget(decisionTake, decisionBody, decisionStop, decisionDeadline);
                continue;
            }
            try {
                process(take);
            } catch (const std::exception& argError) {
                spdlog::error("push_to_talk_failed take={} error={}", take.id, argError.what());
                SpeakerManager::get().releaseMicrophone(take.id);
                notify(take, "Voice input failed.");
            }
        }
    }

    void PushToTalk::process(const Take& argTake) {
        // 1. Silence NPC voices and keep them silent until the text is sent (SpeakerManager hold).
        // 2. Record and transcribe.
        // 3. Publish one transcript. The input poll ends the hold before sending. If the poll
        //    stalls, this worker clears the slot and releases the hold at the deadline.
        if (!takeCurrent(argTake)) {
            return;
        }
        auto& speaker = SpeakerManager::get();
        std::function<bool()> holdCurrent;
        if (argTake.narrator) {
            holdCurrent = [&]() { return takeCurrent(argTake); };
        }
        if (!speaker.holdForMicrophone(argTake.id, QUIET_TIMEOUT, holdCurrent)) {
            if (argTake.openMic == 0) {
                notify(argTake, "NPC voices did not stop in time; nothing was recorded.");
            }
            return;
        }
        if (!takeCurrent(argTake)) {
            speaker.releaseMicrophone(argTake.id);
            return;
        }
        auto text = listen(argTake);
        if (argTake.narrator) {
            speaker.releaseMicrophone(argTake.id);
            if (text) {
                std::lock_guard lock(mutex);
                // The input response must win against cancellation again before applying its child.
                const auto commit = [this, id = argTake.id](const std::function<bool()>& argApply) {
                    std::lock_guard commitLock(mutex);
                    return isCurrent(id) && argApply();
                };
                if (takeCurrent(argTake) && NarratorDialogue::sendVoice(*argTake.narrator, std::move(*text), commit)) {
                    spdlog::info("push_to_talk_narrator_enqueued take={}", argTake.id);
                }
            }
            return;
        }
        // An assistant take is sent from this worker as its own turn; the assistant lane is safe from any thread.
        if (argTake.assistant) {
            speaker.releaseMicrophone(argTake.id);
            std::string refusal;
            if (text) {
                // Decided under the take lock, so a cancel either comes first and nothing is sent, or after.
                std::lock_guard lock(mutex);
                if (takeCurrent(argTake) && AssistantDialogue::send(*argTake.assistant, std::move(*text), "ptt", refusal)) {
                    spdlog::info("push_to_talk_assistant_enqueued take={}", argTake.id);
                }
            }
            if (!refusal.empty()) {
                notify(argTake, refusal);
            }
            return;
        }
        if (text) {
            std::unique_lock lock(mutex);
            if (isCurrent(argTake.id)) {
                const auto expires = std::chrono::steady_clock::now() + DELIVERY_TIMEOUT;
                transcript.emplace(Transcript{argTake, std::move(*text), expires});
                if (!wakeUp.wait_until(lock, expires, [this, id = argTake.id]() { return !transcript || !isCurrent(id); })) {
                    transcript.reset();
                    spdlog::warn("push_to_talk_discarded take={} reason=input_poll_timeout", argTake.id);
                }
            }
        }
        speaker.releaseMicrophone(argTake.id);
    }

    // The worker holds only the frozen turn and never consults engine objects for narrator voice.
    bool PushToTalk::takeCurrent(const Take& argTake) const {
        return isCurrent(argTake.id) && (!argTake.narrator || NarratorDialogue::voiceCurrent(*argTake.narrator)) &&
               (!argTake.assistant || AssistantDialogue::isTarget(*argTake.assistant));
    }

    std::optional<std::string> PushToTalk::listen(const Take& argTake) {
        // Recording ends when the key is released; a replaced or cancelled take, or one whose game window
        // left the foreground, is discarded at once. Reaching the limit with the key still down usually
        // means its release was lost (such as alt-tab), so that recording is discarded rather than sent.
        // Narrator capture requires closed chat. Persist only a terminal notice for the next opening.
        // An open mic take receives the utterance open mic is cutting instead of recording while a key is held.
        // It shows no progress and no notice for nothing heard: open mic hears many sounds that were not a line.
        const bool openMic = argTake.openMic != 0;
        const auto key = Config::key(Hotkey::PushToTalk);
        const bool automatic = Config::get().vrHapticHand == 0 && !argTake.gesture && key >= Config::FIRST_VR_KEY;
        const auto hand = automatic ? (((key - Config::FIRST_VR_KEY) / 64) % 2 ? VrHaptics::Hand::LEFT : VrHaptics::Hand::RIGHT)
                                    : VrHaptics::Hand::AUTO_HAND;
        const auto tell = [this, &argTake, openMic](const std::string& argText, bool argImportant) {
            if (!openMic) {
                notify(argTake, argText);
            } else if (argImportant && isCurrent(argTake.id)) {
                OpenMic::get().notice(argText);
            }
        };
        bool           focusLost = false;
        // The headers come from the take's frozen target and nothing later. Both are sent or neither:
        // the server needs both, and without them it transcribes exactly as for an older client.
        ApiClient::Headers uploadHeaders;
        if (Uuid::isValid(argTake.target.session.playthroughId)) {
            uploadHeaders = {{LISTENER_RID_HEADER, ReferenceResolver::toRid(argTake.target.listenerId)},
                             {PLAYTHROUGH_ID_HEADER, argTake.target.session.playthroughId}};
        }
        ApiClient::SpeechStream stream;
        MicrophoneTake recording;
        if (openMic) {
            auto utterance = OpenMic::get().awaitUtterance(argTake.openMic, [this, &argTake, &focusLost]() {
                if (!takeCurrent(argTake)) {
                    return false;
                }
                if (!gameInForeground()) {
                    focusLost = true;
                    return false;
                }
                return true;
            });
            if (utterance) {
                recording.wav = std::move(utterance->wav);
                recording.seconds = utterance->seconds;
                recording.peak = utterance->peak;
            } else {
                recording.discarded = true;
            }
        } else {
            if (argTake.assistant) {
                // Outside the chat nothing else shows that the key now talks to the assistant.
                const auto name = AssistantDialogue::name();
                notify(argTake, "Speaking to " + (name.empty() ? std::string("the assistant") : name) + ".");
            } else if (!argTake.narrator) {
                notify(argTake, "Listening...");
            }
            // First captured samples prove the microphone started. Gestures have no controller ID.
            bool started = false;
            recording = Microphone::record(
                OpenMic::get().recordingDevice(),
                [this, &argTake, &focusLost]() {
                    if (!takeCurrent(argTake)) {
                        return Microphone::Control::DISCARD;
                    }
                    if ((argTake.gesture || !allowsBackgroundTalk()) && !gameInForeground()) {
                        focusLost = true;
                        return Microphone::Control::DISCARD;
                    }
                    if (releasedTake.load() == argTake.id) {
                        return Microphone::Control::FINISH;
                    }
                    // If VR stops sending entire batches there is no game-thread release poll to stop capture.
                    return Config::get().vr && VrInput::stalled() ? Microphone::Control::DISCARD : Microphone::Control::KEEP_RECORDING;
                },
                argTake.maxLength, [&](std::string_view argSamples) {
                    VrWrist::samples(argSamples);
                    if (!started && takeCurrent(argTake)) {
                        started = true;
                        VrHaptics::play(VrHaptics::Cue::START, hand);
                        if (Config::get().vr && Config::get().vrShowTarget && !argTake.narrator) {
                            auto name = argTake.assistant ? std::string("Assistant") : argTake.target.listenerLabel();
                            GameTask::add(SKSE::GetTaskInterface(), [this, id = argTake.id, name = std::move(name)]() {
                                if (isCurrent(id) && !name.empty()) {
                                    RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + name).c_str());
                                }
                            });
                        }
                    }
                    if (!argTake.narrator && !argTake.assistant && Config::get().voice.streamPushToTalk) {
                        stream.append(argSamples, uploadHeaders);
                    }
                });
        }
        if (focusLost) {
            spdlog::info("push_to_talk_discarded take={} reason=focus_lost", argTake.id);
            tell("The game lost focus; that recording was discarded.", false);
            return std::nullopt;
        }
        if (!takeCurrent(argTake) || recording.discarded) {
            spdlog::info("push_to_talk_discarded take={} reason=cancelled", argTake.id);
            return std::nullopt;
        }
        if (!openMic && (!recording.error.empty() || recording.reachedLimit ||
                recording.seconds < std::chrono::duration<double>(MIN_RECORDING).count() || recording.peak < SILENCE_PEAK)) {
            VrHaptics::play(VrHaptics::Cue::ERROR_TAKE, hand);
        }
        if (!recording.error.empty()) {
            tell(recording.error, true);
            return std::nullopt;
        }
        spdlog::info("push_to_talk_recorded take={} seconds={:.2f} peak={} limit={}", argTake.id, recording.seconds, recording.peak, recording.reachedLimit);
        if (recording.reachedLimit) {
            notify(argTake, std::format("The key was held for {} seconds; that recording was discarded.", argTake.maxLength.count() / 1000));
            return std::nullopt;
        }
        if (recording.seconds < std::chrono::duration<double>(MIN_RECORDING).count()) {
            tell("Hold the key while you speak.", false);
            return std::nullopt;
        }
        if (recording.peak < SILENCE_PEAK) {
            tell("Nothing was heard.", false);
            return std::nullopt;
        }

        // The upload is registered under the lock after the stale check, so a cancel either sees it
        // and stops it or happened before and is caught here. The input poll keeps checking focus and
        // menus during the upload.
        if (!argTake.narrator) {
            tell("Transcribing...", false);
        }
        std::stop_source stop;
        {
            std::lock_guard lock(mutex);
            if (!takeCurrent(argTake)) {
                return std::nullopt;
            }
            uploadStop = stop;
        }
        if (!openMic) {
            VrHaptics::play(VrHaptics::Cue::SEND, hand);
        }
        // While the upload blocks, a scoped observer polls only the Win32 foreground window. Focus
        // lost even once stops this upload and fails the take, even if it is regained before the
        // answer. It touches only this upload's own stop source and flag, so it cannot change a newer
        // take, and it is stopped and joined when the block ends (also if postWav throws).
        std::atomic<bool> uploadFocusLost = false;
        // Open mic shows Transcribing while the upload runs; the guard clears it even if the upload throws.
        struct TranscribingScope {
            std::uint64_t utterance;
            explicit TranscribingScope(std::uint64_t argUtterance) : utterance(argUtterance) {
                if (utterance != 0) {
                    OpenMic::get().setTranscribing(utterance, true);
                }
            }
            ~TranscribingScope() {
                if (utterance != 0) {
                    OpenMic::get().setTranscribing(utterance, false);
                }
            }
            TranscribingScope(const TranscribingScope&) = delete;
            TranscribingScope& operator=(const TranscribingScope&) = delete;
        };
        if (openMic) {
            uploadHeaders.emplace_back(OpenMic::INPUT_SOURCE_HEADER, OpenMic::INPUT_SOURCE);
        }
        TranscribingScope transcribingScope(argTake.openMic);
        ApiResponse response;
        {
            std::jthread observer([this, &argTake, &uploadFocusLost, stop](std::stop_token argStop) mutable {
                while (!argStop.stop_requested()) {
                    if ((argTake.openMic != 0 || !allowsBackgroundTalk()) && !gameInForeground()) {
                        uploadFocusLost = true;
                        stop.request_stop();
                        return;
                    }
                    if (argTake.narrator && !takeCurrent(argTake)) {
                        stop.request_stop();
                        return;
                    }
                    std::this_thread::sleep_for(Microphone::POLL_INTERVAL);
                }
            });
            const char* path = TRANSCRIBE_PATH;
            if (argTake.narrator) {
                path = NarratorDialogue::TRANSCRIBE_PATH;
            } else if (argTake.assistant) {
                path = AssistantDialogue::TRANSCRIBE_PATH;
            }
            response = stream.finish(stop.get_token());
            // A completed empty transcript is authoritative. Never retry a refusal or a cancelled take.
            if (response.status == 0 && !stop.stop_requested() && takeCurrent(argTake)) {
                response = ApiClient::get().postWav(path, recording.wav, stop.get_token(), uploadHeaders);
            }
        }
        {
            std::lock_guard lock(mutex);
            uploadStop = std::stop_source(std::nostopstate);
        }

        if (!takeCurrent(argTake)) {
            spdlog::info("push_to_talk_discarded take={} reason=stale_transcript", argTake.id);
            return std::nullopt;
        }
        if (uploadFocusLost || ((openMic || !allowsBackgroundTalk()) && !gameInForeground())) {
            spdlog::info("push_to_talk_discarded take={} reason=focus_lost", argTake.id);
            tell("The game lost focus; that line was discarded.", false);
            return std::nullopt;
        }
        const auto& body = response.body;
        if (response.status != 200 || !body.is_object() || !body.contains("text") || !body["text"].is_string()) {
            // The server's error texts are written for the player; nothing else from the answer is shown.
            // Without one, ApiResponse::connected tells a server that is down from one that was too slow.
            const bool hasError = body.is_object() && body.contains("error") && body["error"].is_string();
            spdlog::warn("push_to_talk_transcribe_failed take={} status={} connected={} error={}", argTake.id, response.status, response.connected,
                hasError ? body["error"].get<std::string>() : response.error);
            // A busy server (429 without a code) only means an earlier line is still being transcribed.
            const bool busy = response.status == 429 && !(body.is_object() && body.contains("code"));
            if (hasError) {
                tell(Text::limit(body["error"].get<std::string>(), 200), !busy);
            } else if (!response.connected) {
                tell("The CHIM server could not be reached.", true);
            } else if (response.status == 0) {
                tell("The CHIM server did not answer in time.", true);
            } else {
                tell("Speech recognition failed.", true);
            }
            return std::nullopt;
        }
        const auto text = Text::limit(body["text"].get<std::string>(), ChatView::MAX_LINE_LENGTH);
        // Only the length is logged: the words are the player's.
        spdlog::info("push_to_talk_transcribed take={} bytes={}", argTake.id, text.size());
        if (text.find_first_not_of(" \t\r\n") == std::string::npos) {
            tell("No words were recognised.", false);
            return std::nullopt;
        }
        return text;
    }

    void PushToTalk::onInputPoll() {
        if (!running || !ActorCondition::onMainThread()) {
            return;
        }
        std::optional<QueuedPress> press;
        {
            std::lock_guard lock(mutex);
            press.swap(queuedPress);
        }
        if (press) {
            startOrdinaryTake(&*press);
        }
        std::optional<Transcript> completed;
        std::string              message;
        std::uint64_t            takeId;
        bool                     active;
        bool                     openMic;
        {
            std::lock_guard lock(mutex);
            if (narratorTakeAdmission != 0) {
                return;
            }
            takeId = currentTake.load();
            openMic = openMicTake != 0;
            active = pending.has_value() || targeting.has_value() || (activeTake != 0 && activeTake == takeId);
            completed.swap(transcript);
            message.swap(notice);
        }
        if (completed) {
            wakeUp.notify_all();
            // Release only this take's hold before a reply can arrive.
            SpeakerManager::get().releaseMicrophone(completed->take.id);
        }
        if (!message.empty() && isCurrent(takeId)) {
            RE::SendHUDMessage::ShowHUDMessage(message.c_str(), nullptr, false);
        }
        if (!active && !completed) {
            return;
        }

        const auto* main = RE::Main::GetSingleton();
        const bool  focusLost = (openMic || !allowsBackgroundTalk()) && (!gameInForeground() || (main && !main->GetRuntimeData().gameActive));
        if (focusLost || inputBlocked()) {
            cancel(focusLost ? "focus_lost" : "menu");
            return;
        }
        finishTargeting();
        if (!completed || !isCurrent(completed->take.id) || std::chrono::steady_clock::now() >= completed->expires) {
            return;
        }
        if (startTargeting(*completed)) {
            return;
        }
        const auto& take = completed->take;
        applyLoudness(take);
        if (!DialogueRequests::sendPlayerLine(completed->text, take.target, take.id, take.openMic != 0)) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + take.target.listenerName + " can no longer hear you; nothing was sent.").c_str(), nullptr, false);
        }
    }

    // Check the take's exact origin on the game thread before querying or using a result.
    bool PushToTalk::targetContextCurrent(const Take& argTake) const {
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* cell = player ? player->GetParentCell() : nullptr;
        return isCurrent(argTake.id) && LoadEpoch::matches(argTake.target.session) &&
            ServerSocket::get().connectionEpoch() == argTake.connection && cell && cell->GetFormID() == argTake.cell;
    }

    // Spoken names outrank aimed and nearest targets for actor voice takes; aimed object NPCs keep their path.
    bool PushToTalk::startTargeting(Transcript& argLine) {
        const auto reason = std::string_view(argLine.take.target.reason);
        const bool aimed = reason == "crosshair" || reason == "chosen";
        if ((!argLine.take.target.objectRid.empty() && aimed) || !targetContextCurrent(argLine.take)) {
            return false;
        }
        auto candidates = DialogueRequests::speechCandidates(argLine.take.target);
        if (candidates.size() < 2 || argLine.text.size() > 600) {
            return false;
        }

        auto offered = nlohmann::json::array();
        bool aimedOffered = false;
        for (const auto& candidate : candidates) {
            if (aimed && candidate.formId == argLine.take.target.listenerId) {
                aimedOffered = true;
            }
            offered.push_back({{"id", ReferenceResolver::toRid(candidate.formId)}, {"name", candidate.name}, {"distance", candidate.distance}});
        }
        const auto& session = argLine.take.target.session;
        nlohmann::json request = {{"playthrough_id", session.playthroughId}, {"session_id", session.sessionId},
            {"text", argLine.text}, {"candidates", std::move(offered)}};
        if (aimedOffered) {
            request["aimed_id"] = ReferenceResolver::toRid(argLine.take.target.listenerId);
        }
        auto body = request.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        if (body.size() > 4096) {
            return false;
        }

        {
            std::lock_guard lock(mutex);
            if (!isCurrent(argLine.take.id)) {
                return true;
            }
            targeting.emplace(Targeting{std::move(argLine), std::move(candidates), std::move(body),
                std::chrono::steady_clock::now() + std::chrono::seconds(2), std::stop_source{}, false, {}});
        }
        wakeUp.notify_all();
        return true;
    }

    // The worker publishes at most one answer for a still-current take and never resolves actors.
    void PushToTalk::askForTarget(std::uint64_t argId, const std::string& argBody, std::stop_token argStop,
        std::chrono::steady_clock::time_point argDeadline) {
        std::string selected;
        bool ambiguous = false;
        try {
            if (!argStop.stop_requested() && isCurrent(argId) && std::chrono::steady_clock::now() < argDeadline) {
                const auto response = ApiClient::get().postSpeechTarget(argBody, argStop);
                if (response.status == 200 && response.body.is_object() && response.body.size() == 2 &&
                    response.body.contains("type") && response.body["type"] == "speech.target" &&
                    response.body.contains("id") && response.body["id"].is_string()) {
                    selected = response.body["id"].get<std::string>();
                } else if (response.status == 200 && response.body == nlohmann::json{{"type", "speech.ambiguous"}, {"id", nullptr}}) {
                    ambiguous = true;
                }
            }
        } catch (const std::exception&) {
            // A failed decision falls back locally. Provider responses are never logged.
        }
        std::lock_guard lock(mutex);
        if (targeting && targeting->line.take.id == argId && isCurrent(argId)) {
            if (std::chrono::steady_clock::now() < targeting->deadline) {
                targeting->selected = std::move(selected);
                targeting->ambiguous = ambiguous;
            }
            targeting->finished = true;
        }
    }

    // Consume the result once on the game thread, even when the network worker answers late.
    void PushToTalk::finishTargeting() {
        std::optional<Targeting> completed;
        {
            std::lock_guard lock(mutex);
            if (!targeting) {
                return;
            }
            const auto now = std::chrono::steady_clock::now();
            if (!targeting->finished && now < targeting->deadline) {
                return;
            }
            completed.swap(targeting);
        }
        completed->stop.request_stop();
        const auto& take = completed->line.take;
        if (!targetContextCurrent(take) || std::chrono::steady_clock::now() >= completed->deadline + DELIVERY_TIMEOUT) {
            return;
        }
        // A known tie must never turn into a command for whoever happens to stand closest.
        if (completed->ambiguous) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Who did you mean? Look at them and say it again.", nullptr, false);
            return;
        }
        const auto target = DialogueRequests::resolveSpeechTarget(take.target, completed->candidates, completed->selected);
        if (target) {
            applyLoudness(take);
        }
        if (!target || !DialogueRequests::sendPlayerLine(completed->line.text, *target, take.id, take.openMic != 0,
                !completed->selected.empty())) {
            const auto reason = std::string_view(take.target.reason);
            const bool keptAimed = completed->selected.empty() && (reason == "crosshair" || reason == "chosen");
            const auto text = keptAimed
                ? "CHIM: " + take.target.listenerName + " can no longer hear you; nothing was sent."
                : std::string("CHIM: Nobody is close enough to hear you.");
            RE::SendHUDMessage::ShowHUDMessage(text.c_str(), nullptr, false);
        }
    }

    void PushToTalk::applyLoudness(const Take& argTake) {
        // Open mic's loudness speech mode sets this one line's speech mode, unless the chat already chose one.
        if (argTake.openMic == 0) {
            return;
        }
        const auto mode = OpenMic::get().speechModeFor(argTake.openMic);
        if (!mode.empty() && PlayerLineDelivery::speechMode() == PlayerLineDelivery::SPEECH_MODES[0] && PlayerLineDelivery::setSpeechMode(mode)) {
            spdlog::info("open_mic_loudness_speech_mode take={} mode={}", argTake.id, mode);
        }
    }

    std::optional<bool> PushToTalk::postVoice(std::uint64_t argTakeId, nlohmann::json argBody,
        ApiClient::Callback argCallback, const LoadSession& argSession, const std::string& argChainId, ApiClient::PrepareBody argPrepareBody) {
        std::lock_guard lock(mutex);
        if ((openMicTake != 0 || !allowsBackgroundTalk()) && !gameInForeground()) {
            return std::nullopt;
        }
        if (!isCurrent(argTakeId) || !LoadEpoch::matches(argSession)) {
            return std::nullopt;
        }
        SpeakerManager::get().setReadingChain(argChainId);
        return ApiClient::get().post(DialogueRequests::REQUEST_PATH, std::move(argBody), std::move(argCallback), argSession.localEpoch, {},
            std::move(argPrepareBody));
    }

    // Narrator notices are owned status for the next chat opening, never engine notifications.
    void PushToTalk::notify(const Take& argTake, const std::string& argText) {
        std::lock_guard lock(mutex);
        if (!isCurrent(argTake.id)) {
            return;
        }
        if (argTake.narrator) {
            NarratorDialogue::voiceStatus(*argTake.narrator, argTake.id, argText);
        } else {
            notice = "CHIM: " + argText;
        }
    }

    bool PushToTalk::inputBlocked() {
        // Menus that pause the game, the vanilla dialogue, item menus, the console and the chat window.
        auto* ui = RE::UI::GetSingleton();
        if (ChatView::isVisible() || ConfirmationView::isVisible() || InteractView::isVisible() || !ui) {
            return true;
        }
        return ui->GameIsPaused() || ui->IsItemMenuOpen() || ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME) || ui->IsMenuOpen(RE::Console::MENU_NAME);
    }

    // The same blocked-input and take checks the companion comment makes, without touching any state.
    bool PushToTalk::busyForCombatBark() {
        if (inputBlocked()) {
            return true;
        }
        std::lock_guard lock(mutex);
        return queuedPress || pending || transcript || heldTake || activeTake;
    }
}
