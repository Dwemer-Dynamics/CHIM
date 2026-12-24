// The in-game distro assistant lane. See AssistantDialogue.h. A turn is posted to the server, which answers 202
// and later completes a message announced on the websocket; the plugin then reads the message, fetches the voice
// when there is one and presents the answer. Every step checks that the turn is still the newest one of its load,
// so a cancelled, superseded or expired turn never speaks. Network callbacks hold only plain values.
#include "features/assistant/AssistantDialogue.h"

#include "audio/WavData.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/assistant/ConsoleCommand.h"
#include "features/connection/ServerHandshake.h"
#include "features/narrator/NarratorActions.h"
#include "features/speech/SpeakerManager.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "ui/ChatView.h"

#include <spdlog/spdlog.h>

#include <Windows.h>
#include <wincrypt.h>

#include <atomic>
#include <mutex>
#include <optional>
#include <vector>

namespace chim {
    namespace {
        using Json = nlohmann::json;
        using Clock = std::chrono::steady_clock;

        constexpr auto MESSAGE_PATH = "/api/v1/messages/";
        // The same bounds as narrator audio: the server keeps at most 4 MB of WAV per answer.
        constexpr std::size_t MAX_AUDIO = 4 * 1024 * 1024;
        constexpr double MAX_AUDIO_SECONDS = 90.0;
        // The spoken part of an answer, used for the voice and the HUD cue.
        constexpr std::size_t MAX_SPOKEN = 1024;
        constexpr std::size_t MAX_NAME = 128;
        // The most console commands one answer runs, as the server allows.
        constexpr std::size_t MAX_CONSOLE_COMMANDS = 20;
        // The full answer goes to the chat log in lines the log accepts; anything past this is left out.
        constexpr std::size_t MAX_LOG_TEXT = 8000;
        constexpr std::size_t AUDIO_TOKEN_LENGTH = 32;

        // The one turn waiting for its answer. generation is the lane generation it began with.
        struct PendingTurn {
            LoadSession session;
            std::string operationId;
            std::uint64_t generation = 0;
            Clock::time_point deadline;
            bool fetching = false;
        };

        // An answer handed to the speaker, kept until its playback ends so a cancel can still stop it.
        struct PresentingTurn {
            LoadSession session;
            std::string operationId;
        };

        // What a finished turn carries, read from the message payload. action is null or the game action result;
        // console holds the console commands to run in order.
        struct Reply {
            std::string name;
            std::string text;
            std::string spoken;
            Json action;
            std::vector<std::string> console;
        };

        std::mutex turnMutex;
        std::optional<PendingTurn> pending;
        std::optional<PresentingTurn> presenting;
        // Lets the player update skip the lock while nothing is pending.
        std::atomic_bool turnPending{false};
        // Moves on every new turn and cancel; a presentation plays only while it is unchanged.
        std::atomic<std::uint64_t> laneGeneration{0};
        // The load in which the assistant is the chat target, or 0 while it is not.
        std::atomic<std::uint64_t> targetEpoch{0};
        // Game thread only: the load and place of the last player cell event (an interior cell or a worldspace).
        std::uint64_t placeEpoch = 0;
        RE::FormID currentPlace = 0;

        // The string field argKey of argBody, or empty when it is missing or not a string.
        std::string field(const Json& argBody, const char* argKey) {
            if (!argBody.is_object()) {
                return {};
            }
            const auto value = argBody.find(argKey);
            return value != argBody.end() && value->is_string() ? value->get<std::string>() : std::string();
        }

        // How the player's notices refer to the assistant: its configured name, or a plain description.
        std::string spokenName() {
            const auto configured = AssistantDialogue::name();
            return configured.empty() ? std::string("The assistant") : configured;
        }

        // Shows argText as a game notice and on the chat's status line, on the game thread.
        void tell(std::string argText) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [text = std::move(argText)]() {
                RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + text).c_str(), nullptr, false);
                ChatView::setStatus(text);
            });
        }

        // Best-effort and fire-and-forget: asks the server to drop the turn argOperation of argSession. The request
        // is not tied to the load, so a cancel sent while a new game starts still goes out; the answer is only logged.
        void sendCancel(const LoadSession& argSession, const std::string& argOperation, const char* argReason) {
            if (!Uuid::isValid(argOperation) || argSession.playthroughId.empty() || argSession.sessionId.empty()) {
                return;
            }
            Json body{{"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId}, {"operation_id", argOperation}};
            const std::string reason(argReason);
            const auto queued = ApiClient::get().post(AssistantDialogue::CANCEL_PATH, std::move(body), [reason](const ApiResponse& argResponse) {
                bool cancelled = false;
                if (argResponse.body.is_object()) {
                    const auto value = argResponse.body.find("cancelled");
                    cancelled = value != argResponse.body.end() && value->is_boolean() && value->get<bool>();
                }
                spdlog::info("assistant_cancel_answered reason={} status={} cancelled={}", reason, argResponse.status, cancelled);
            });
            spdlog::info("assistant_cancel_sent reason={} queued={}", argReason, queued);
        }

        // Frees the lane when argOperation is still the pending turn. Returns true when it was.
        bool clearTurn(const std::string& argOperation) {
            std::lock_guard lock(turnMutex);
            if (!pending || pending->operationId != argOperation) {
                return false;
            }
            pending.reset();
            turnPending = false;
            return true;
        }

        // True while argOperation is still the pending turn and its answer is not being fetched.
        bool isPending(const std::string& argOperation) {
            std::lock_guard lock(turnMutex);
            return pending && pending->operationId == argOperation && !pending->fetching;
        }

        // Drops the presenting marker only while it is still argOperation's.
        void forgetPresenting(const std::string& argOperation) {
            std::lock_guard lock(turnMutex);
            if (presenting && presenting->operationId == argOperation) {
                presenting.reset();
            }
        }

        // Ends the pending turn and the playback that match argMatch, moves the lane generation so nothing of them
        // plays, and asks the server to cancel a dropped turn. argMatch null ends them whatever their load.
        void endLane(const LoadSession* argMatch, const char* argReason) {
            std::optional<PendingTurn> dropped;
            bool stopped = false;
            {
                std::lock_guard lock(turnMutex);
                if (pending && (!argMatch || pending->session == *argMatch)) {
                    dropped = std::move(pending);
                    pending.reset();
                    turnPending = false;
                }
                if (presenting && (!argMatch || presenting->session == *argMatch)) {
                    presenting.reset();
                    stopped = true;
                }
                ++laneGeneration;
            }
            if (dropped) {
                sendCancel(dropped->session, dropped->operationId, argReason);
            }
            SpeakerManager::get().stopObsoleteNarrator();
            // The assistant speaks as a narration line through the player, so its line is stopped with that speaker.
            if (stopped) {
                SpeakerManager::get().stopSpeaker(SpeechLine::NARRATOR_ID);
            }
            if (dropped || stopped) {
                spdlog::info("assistant_turn_cancelled reason={} pending={} presenting={}", argReason, dropped.has_value(), stopped);
            }
        }

        // The text the player is told when the server refused a turn with argResponse.
        std::string refusalText(const ApiResponse& argResponse) {
            const auto who = spokenName();
            if (argResponse.status == 409) {
                const auto reason = field(argResponse.body, "reason");
                if (reason == "busy") {
                    return who + " is still answering your last question.";
                }
                if (reason == "disabled") {
                    return who + " is turned off on the CHIM server.";
                }
                if (reason == "session") {
                    return "The CHIM server does not know this game session yet. Try again in a moment.";
                }
            }
            if (argResponse.status == 429) {
                return who + " has had too many questions. Wait a moment and try again.";
            }
            if (argResponse.status == 503) {
                return who + " is unavailable right now.";
            }
            if (!argResponse.connected) {
                return "The CHIM server could not be reached.";
            }
            return who + " could not take that question.";
        }

        // Decodes the base64 WAV of an audio answer; nothing when it is missing, too large or not a usable WAV.
        std::shared_ptr<const WavData> parseAudio(const Json& argBody) {
            const auto audio = field(argBody, "audio");
            if (audio.empty() || audio.size() > ((MAX_AUDIO + 2) / 3) * 4) {
                return {};
            }
            DWORD size = 0;
            if (!CryptStringToBinaryA(audio.data(), static_cast<DWORD>(audio.size()), CRYPT_STRING_BASE64 | CRYPT_STRING_STRICT,
                    nullptr, &size, nullptr, nullptr) || size == 0 || size > MAX_AUDIO) {
                return {};
            }
            std::string bytes(size, '\0');
            if (!CryptStringToBinaryA(audio.data(), static_cast<DWORD>(audio.size()), CRYPT_STRING_BASE64 | CRYPT_STRING_STRICT,
                    reinterpret_cast<BYTE*>(bytes.data()), &size, nullptr, nullptr)) {
                return {};
            }
            bytes.resize(size);
            std::string error;
            const auto wav = WavData::parse(std::move(bytes), error);
            return wav && wav->durationSeconds() <= MAX_AUDIO_SECONDS ? wav : nullptr;
        }

        // True for exactly 32 hexadecimal characters, the shape of an audio token.
        bool isAudioToken(const std::string& argToken) {
            return argToken.size() == AUDIO_TOKEN_LENGTH && argToken.find_first_not_of("0123456789abcdefABCDEF") == std::string::npos;
        }

        // Game thread: adds the full answer to the chat log under argName, cut into lines the log accepts at spaces
        // where it can. The log is display only: nothing here is sent to the server or the NPCs.
        void addToChatLog(const std::string& argName, const std::string& argText) {
            auto rest = Text::limit(argText, MAX_LOG_TEXT);
            while (!rest.empty()) {
                auto piece = Text::limit(rest, ChatView::MAX_LINE_LENGTH);
                if (piece.size() < rest.size()) {
                    const auto space = piece.find_last_of(" \n");
                    if (space != std::string::npos && space > piece.size() / 2) {
                        piece.resize(space);
                    }
                }
                rest.erase(0, piece.size());
                const auto first = rest.find_first_not_of(" \n");
                rest.erase(0, first == std::string::npos ? rest.size() : first);
                ChatView::addLine(argName, piece, "assistant");
            }
        }

        // Presents the answer of argTurn while it is still the pending turn and its lane has not moved: the chat log
        // gets the full text, and the spoken part plays as an ordinary narration line, voiced through the player with
        // the game's subtitles reading "Name: text", with argAudio or as timed text when there is none. Playback stops
        // when the turn is cancelled or the load changes.
        void present(const PendingTurn& argTurn, const Reply& argReply, std::shared_ptr<const WavData> argAudio) {
            {
                std::lock_guard lock(turnMutex);
                if (!pending || pending->operationId != argTurn.operationId || laneGeneration.load() != argTurn.generation ||
                    !LoadEpoch::matches(argTurn.session)) {
                    return;
                }
                pending.reset();
                turnPending = false;
                presenting = PresentingTurn{argTurn.session, argTurn.operationId};
            }
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                // The game action and the console commands run with the answer, only while this turn's lane is unchanged
                // and its load still plays.
                GameTask::add(tasks, [session = argTurn.session, generation = argTurn.generation, name = argReply.name, text = argReply.text,
                                         action = argReply.action, console = argReply.console]() {
                    if (!LoadEpoch::matches(session)) {
                        return;
                    }
                    addToChatLog(name, text);
                    if (laneGeneration.load() != generation) {
                        return;
                    }
                    if (action.is_object()) {
                        NarratorActions::runForAssistant(session, action);
                    }
                    for (const auto& command : console) {
                        // The console compiler reports no result; the log records each command handed to it.
                        const bool run = ConsoleCommand::execute(command);
                        spdlog::info("assistant_console_run command={} run={}", command, run);
                    }
                });
            }
            SpeechLine line;
            line.speakerId = SpeechLine::NARRATOR_ID;
            line.text = argReply.spoken;
            // The subtitle is said by the narration speaker under the assistant's name, so it carries no name itself.
            line.subtitleSpeaker = argReply.name;
            line.audio = std::move(argAudio);
            line.utteranceId = argTurn.operationId;
            line.originEpoch = argTurn.session.localEpoch;
            line.microphoneEpoch = SpeakerManager::get().microphoneEpoch();
            // A line of a turn that was cancelled or replaced, or of another load, never starts.
            line.journalCurrent = [generation = argTurn.generation, session = argTurn.session]() {
                return laneGeneration.load() == generation && LoadEpoch::matches(session);
            };
            // The chat log already has the full answer, so the line itself adds nothing to it.
            line.onPresentation = [](const char*, bool) {};
            line.onEnded = [operation = argTurn.operationId](SpeechOutcome argOutcome) {
                forgetPresenting(operation);
                spdlog::info("assistant_presentation_ended outcome={}", static_cast<int>(argOutcome));
            };
            if (!SpeakerManager::get().say(std::move(line))) {
                forgetPresenting(argTurn.operationId);
                spdlog::warn("assistant_presentation_refused reason=speech_queue");
            }
        }

        // Reads a ready payload into argReply. The name must be the server's, since the plugin never invents one.
        bool readReply(const Json& argPayload, Reply& argReply) {
            argReply.name = Text::limit(field(argPayload, "name"), MAX_NAME);
            argReply.text = field(argPayload, "text");
            argReply.spoken = field(argPayload, "spoken");
            if (argReply.spoken.empty() || argReply.spoken.size() > MAX_SPOKEN) {
                argReply.spoken = Text::limit(argReply.text, MAX_SPOKEN);
            }
            if (argReply.text.empty()) {
                argReply.text = argReply.spoken;
            }
            // Only a server this connection told it runs game actions may send one.
            const auto action = argPayload.find("action");
            argReply.action = action != argPayload.end() && action->is_object() && ServerHandshake::get().assistantGameActions() ? *action : Json();
            // Likewise console commands; each must still be one console line, and at most MAX_CONSOLE_COMMANDS run.
            const auto console = argPayload.find("console");
            if (console != argPayload.end() && console->is_array() && ServerHandshake::get().assistantConsole()) {
                for (const auto& entry : *console) {
                    const auto command = entry.is_string() ? ConsoleCommand::consoleLine(entry.get<std::string>()) : std::nullopt;
                    if (command && argReply.console.size() < MAX_CONSOLE_COMMANDS) {
                        argReply.console.push_back(*command);
                    }
                }
            }
            return !argReply.name.empty() && argReply.name.find_first_not_of(" \t") != std::string::npos && !argReply.spoken.empty();
        }
    }

    bool AssistantDialogue::available() {
        return ServerHandshake::get().distroAssistant();
    }

    std::string AssistantDialogue::name() {
        return ServerHandshake::get().assistantName();
    }

    void AssistantDialogue::setTarget(const LoadSession& argSession, bool argAssistant) {
        if (!LoadEpoch::matches(argSession)) {
            return;
        }
        const bool wasTarget = isTarget(argSession);
        targetEpoch = argAssistant ? argSession.localEpoch : 0;
        // Leaving the assistant retires its pending turn and playback, as leaving the narrator does.
        if (wasTarget && !argAssistant) {
            cancel(argSession, "target_switch");
        }
        if (wasTarget != argAssistant) {
            spdlog::info("assistant_target_set active={}", argAssistant);
        }
    }

    bool AssistantDialogue::isTarget(const LoadSession& argSession) {
        return targetEpoch.load() == argSession.localEpoch && argSession.localEpoch != 0 && LoadEpoch::matches(argSession);
    }

    bool AssistantDialogue::send(const LoadSession& argSession, std::string argText, const char* argSource, std::string& argRefusal) {
        // 1. Check the assistant is offered and addressed in this load, and that there is something to send.
        // 2. Replace any pending turn, which is cancelled on the server, and stop its playback.
        // 3. Post the turn; a refusal frees the lane again and tells the player why.
        argRefusal.clear();
        if (!available()) {
            argRefusal = "This CHIM server does not offer the assistant.";
            return false;
        }
        if (!isTarget(argSession)) {
            argRefusal = "Choose the assistant as the chat target first.";
            return false;
        }
        const auto first = argText.find_first_not_of(" \t\r\n");
        const auto last = argText.find_last_not_of(" \t\r\n");
        argText = first == std::string::npos ? std::string() : Text::limit(argText.substr(first, last - first + 1), MAX_TEXT_BYTES);
        if (argText.empty()) {
            argRefusal = "Type a question for the assistant first.";
            return false;
        }
        const auto operation = Uuid::random();
        std::optional<PendingTurn> superseded;
        {
            std::lock_guard lock(turnMutex);
            superseded = std::move(pending);
            presenting.reset();
            pending = PendingTurn{argSession, operation, ++laneGeneration, Clock::now() + RESULT_WAIT};
            turnPending = true;
        }
        if (superseded) {
            sendCancel(superseded->session, superseded->operationId, "new_turn");
        }
        SpeakerManager::get().stopObsoleteNarrator();
        Json body{{"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId}, {"operation_id", operation},
            {"text", argText}, {"source", argSource}};
        // Older servers refuse unknown fields, so game_actions and console go only to a server that reports them.
        if (ServerHandshake::get().assistantGameActions()) {
            body["game_actions"] = true;
        }
        if (ServerHandshake::get().assistantConsole()) {
            body["console"] = true;
        }
        if (ServerHandshake::get().assistantProgress()) {
            body["progress"] = true;
        }
        const auto bytes = argText.size();
        const auto queued = ApiClient::get().post(GAME_PATH, std::move(body), [operation](const ApiResponse& argResponse) {
            if (argResponse.status == 202) {
                spdlog::info("assistant_turn_accepted");
                // The answer can take a while; the player sees it is being worked on.
                if (isPending(operation)) {
                    tell(spokenName() + " is thinking...");
                }
                return;
            }
            // A turn withdrawn because the game changed, or already replaced, says nothing.
            if (!clearTurn(operation) || argResponse.withdrawn) {
                return;
            }
            spdlog::info("assistant_turn_refused status={} reason={}", argResponse.status, field(argResponse.body, "reason"));
            tell(refusalText(argResponse));
        }, argSession.localEpoch);
        if (!queued) {
            clearTurn(operation);
            argRefusal = "The question could not be queued for the CHIM server.";
            return false;
        }
        spdlog::info("assistant_turn_sent source={} bytes={}", argSource, bytes);
        return true;
    }

    void AssistantDialogue::onMessageAvailable(const Json& argFrame) {
        // Only a notice for the pending turn of the ready load is read; the payload names the turn by operation_id.
        if (field(argFrame, "message_type") != MESSAGE_TYPE || !argFrame.contains("message_id") || !argFrame["message_id"].is_number_integer()) {
            return;
        }
        const auto epoch = LoadEpoch::ready();
        const auto id = argFrame["message_id"].get<std::int64_t>();
        if (epoch == 0 || id < 1) {
            return;
        }
        ApiClient::get().get(MESSAGE_PATH + std::to_string(id), [epoch](const ApiResponse& argResponse) {
            if (argResponse.status != 200 || !argResponse.body.is_object() || !argResponse.body.contains("payload")) {
                return;
            }
            const auto& payload = argResponse.body["payload"];
            const auto operation = field(payload, "operation_id");
            // A "waiting" notice only says the request queues for the DwemerDistro assistant; the answer follows.
            if (field(payload, "outcome") == "waiting") {
                if (isPending(operation)) {
                    spdlog::info("assistant_turn_waiting");
                    tell(spokenName() + " is waiting for the DwemerDistro assistant...");
                }
                return;
            }
            PendingTurn turn;
            {
                std::lock_guard lock(turnMutex);
                if (!pending || pending->fetching || pending->session.localEpoch != epoch || pending->operationId != operation ||
                    Clock::now() >= pending->deadline) {
                    return;
                }
                pending->fetching = true;
                turn = *pending;
            }
            const auto outcome = field(payload, "outcome");
            if (outcome == "cancelled") {
                clearTurn(operation);
                spdlog::info("assistant_turn_ended outcome=cancelled");
                return;
            }
            Reply reply;
            if (outcome != "ready" || !readReply(payload, reply)) {
                if (clearTurn(operation)) {
                    spdlog::info("assistant_turn_ended outcome={}", outcome.empty() ? "malformed" : outcome);
                    tell(spokenName() + " could not answer that.");
                }
                return;
            }
            const auto token = field(payload, "audio_token");
            if (!isAudioToken(token)) {
                present(turn, reply, nullptr);
                return;
            }
            // A failed or missing voice still presents the answer as timed text.
            const bool queued = ApiClient::get().post(AUDIO_PATH, Json{{"token", token}}, [turn, reply](const ApiResponse& argAudio) {
                auto wav = argAudio.status == 200 ? parseAudio(argAudio.body) : nullptr;
                if (!wav) {
                    spdlog::info("assistant_audio_unavailable status={}", argAudio.status);
                }
                present(turn, reply, std::move(wav));
            }, epoch);
            if (!queued) {
                present(turn, reply, nullptr);
            }
        }, epoch);
    }

    void AssistantDialogue::cancel(const LoadSession& argSession, const char* argReason) {
        endLane(&argSession, argReason);
    }

    void AssistantDialogue::onGameEnding() {
        // The old load's turn is cancelled on the server with its own session, and its playback stops.
        endLane(nullptr, "load");
    }

    void AssistantDialogue::onPlayerCellChanged() {
        // Same places as the narrator: an interior cell is its own place and every exterior cell of one worldspace is
        // one place, so crossing a cell border outdoors keeps the answer while a door or a new worldspace ends it.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* cell = player ? player->GetParentCell() : nullptr;
        const auto epoch = LoadEpoch::ready();
        if (!cell || epoch == 0) {
            return;
        }
        const auto* world = cell->IsInteriorCell() ? nullptr : player->GetWorldspace();
        const RE::FormID place = world ? world->GetFormID() : cell->GetFormID();
        const bool moved = placeEpoch == epoch && currentPlace != 0 && currentPlace != place;
        placeEpoch = epoch;
        currentPlace = place;
        if (!moved) {
            return;
        }
        if (const auto session = LoadEpoch::sessionOf(epoch)) {
            cancel(*session, "cell_change");
        }
    }

    void AssistantDialogue::poll() {
        // A lost notice must never keep the lane busy, so a turn past its deadline is dropped and the player told.
        if (!turnPending.load()) {
            return;
        }
        std::optional<PendingTurn> expired;
        {
            std::lock_guard lock(turnMutex);
            if (pending && Clock::now() >= pending->deadline) {
                expired = std::move(pending);
                pending.reset();
                turnPending = false;
                ++laneGeneration;
            }
        }
        if (!expired) {
            return;
        }
        sendCancel(expired->session, expired->operationId, "deadline");
        spdlog::info("assistant_turn_ended outcome=deadline");
        tell(spokenName() + " did not answer in time.");
    }
}
