// The chat's Perform mode: one song at a time, composed by the server and sung by the player. See PlayerSong.h.

#include "features/songs/PlayerSong.h"

#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ActionEvents.h"
#include "features/context/ContextEvents.h"
#include "features/saves/SaveState.h"
#include "features/speech/SpeakerManager.h"
#include "net/ApiClient.h"
#include "skyrim/GameTask.h"
#include "ui/ChatView.h"

#include <spdlog/spdlog.h>

#include <chrono>
#include <mutex>
#include <optional>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;

        constexpr auto MESSAGE_PATH = "/api/v1/messages/";
        // Longer than the server's own limit for one song (330 s), so a slow song is never dropped here first.
        constexpr auto PENDING_TIMEOUT = std::chrono::seconds(360);

        // The one song being composed, until its message is read.
        struct Pending {
            LoadSession       session;
            std::string       operationId;
            Clock::time_point deadline;
        };

        std::mutex             pendingMutex;
        std::optional<Pending> pending;

        std::string field(const nlohmann::json& argBody, const char* argKey) {
            if (!argBody.is_object()) {
                return {};
            }
            const auto value = argBody.find(argKey);
            return value != argBody.end() && value->is_string() ? value->get<std::string>() : std::string();
        }

        // Any thread: shows argText as a HUD notice and on the chat's status line.
        void tell(std::string argText) {
            GameTask::add(SKSE::GetTaskInterface(), [text = std::move(argText)]() {
                RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + text).c_str(), nullptr, false);
                ChatView::setStatus(text);
            });
        }

        // Clears the pending song when it is still argOperation; false when another song or nothing is pending.
        bool clearPending(const std::string& argOperation) {
            std::lock_guard lock(pendingMutex);
            if (!pending || pending->operationId != argOperation) {
                return false;
            }
            pending.reset();
            return true;
        }

        // Game thread, after the song played to the end: the server gives it to the NPCs who were nearby.
        void reportPerformed(const LoadSession& argSession, const std::string& argOperation, const std::string& argSong) {
            if (!LoadEpoch::matches(argSession)) {
                return;
            }
            auto nearby = ActionEvents::scanDiaryNearby(false);
            if (!nearby || nearby->empty()) {
                return;
            }
            nlohmann::json body = {{"action", "performed"}, {"playthrough_id", argSession.playthroughId},
                {"session_id", argSession.sessionId}, {"operation_id", argOperation}, {"song", argSong},
                {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}, {"nearby", std::move(*nearby)}};
            ApiClient::get().post(PlayerSong::PATH, std::move(body), [](const ApiResponse& argResponse) {
                spdlog::info("player_song_performed status={} recorded={}", argResponse.status,
                    argResponse.body.is_object() && argResponse.body.value("recorded", false));
            }, argSession.localEpoch);
        }

        // Worker thread: hands a ready song to the player's voice as a bard song.
        void perform(const LoadSession& argSession, const std::string& argOperation, const nlohmann::json& argPayload) {
            const auto lyrics = field(argPayload, "lyrics");
            const auto audio = field(argPayload, "audio_file");
            const auto song = field(argPayload, "song");
            const auto title = field(argPayload, "title");
            if (lyrics.empty() || audio.empty() || song.empty()) {
                tell("Your song could not be composed.");
                return;
            }
            SpeechLine line;
            line.speakerId = SpeechLine::PLAYER_ID;
            line.text = lyrics;
            line.audioPath = audio;
            line.bardSong = true;
            line.originEpoch = argSession.localEpoch;
            line.utteranceId = "player-song-" + argOperation;
            line.onEnded = [argSession, argOperation, song](SpeechOutcome argOutcome) {
                spdlog::info("player_song_ended outcome={}", static_cast<int>(argOutcome));
                if (argOutcome != SpeechOutcome::SPOKEN && argOutcome != SpeechOutcome::OUTPUT_COMPLETED) {
                    return;
                }
                GameTask::add(SKSE::GetTaskInterface(), [argSession, argOperation, song]() { reportPerformed(argSession, argOperation, song); });
            };
            if (!SpeakerManager::get().say(std::move(line))) {
                tell("Your song could not be performed.");
                return;
            }
            tell(title.empty() ? std::string("You perform your song.") : "You perform \"" + Text::limit(title, 100) + "\".");
        }
    }

    std::string PlayerSong::problem() {
        if (!ServerHandshake::get().playerSong()) {
            return "This CHIM server does not offer Perform. Update the server to use it.";
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !LoadEpoch::sessionOf(LoadEpoch::ready())) {
            return "Load a game before using Perform.";
        }
        if (player->IsInCombat()) {
            return "You cannot perform during combat.";
        }
        if (player->IsOnMount()) {
            return "Dismount before performing.";
        }
        if (player->AsActorState()->IsWeaponDrawn()) {
            return "Sheathe your weapon before performing.";
        }
        return {};
    }

    bool PlayerSong::begin(const LoadSession& argSession, const std::string& argTopic, std::string& argProblem) {
        argProblem = problem();
        if (!argProblem.empty()) {
            return false;
        }
        // One line: runs of white space become one space, and control characters are refused.
        std::string topic;
        for (const char character : argTopic) {
            const auto byte = static_cast<unsigned char>(character);
            if (byte == ' ' || byte == '\t' || byte == '\r' || byte == '\n') {
                if (!topic.empty() && topic.back() != ' ') {
                    topic.push_back(' ');
                }
            } else if (byte < 0x20 || byte == 0x7F) {
                argProblem = "Describe the song in plain text.";
                return false;
            } else {
                topic.push_back(character);
            }
        }
        while (!topic.empty() && topic.back() == ' ') {
            topic.pop_back();
        }
        if (topic.empty() || topic.size() > MAX_TOPIC_BYTES) {
            argProblem = topic.empty() ? "Say what your song is about." : "The song topic is too long. Shorten it.";
            return false;
        }
        const auto operation = Uuid::random();
        {
            std::lock_guard lock(pendingMutex);
            if (pending && LoadEpoch::matches(pending->session) && Clock::now() < pending->deadline) {
                argProblem = "Your last song is still being composed.";
                return false;
            }
            pending = Pending{argSession, operation, Clock::now() + PENDING_TIMEOUT};
        }
        std::string location;
        if (auto* place = RE::PlayerCharacter::GetSingleton()->GetCurrentLocation()) {
            location = Text::limit(Text::from(place->GetName()), 180);
        }
        nlohmann::json body = {{"action", "start"}, {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
            {"operation_id", operation}, {"topic", topic}, {"gamets", SaveState::currentGamets()}, {"location", location}};
        const bool queued = ApiClient::get().post(PATH, std::move(body), [operation](const ApiResponse& argResponse) {
            if (argResponse.status == 202) {
                spdlog::info("player_song_accepted");
                tell("Composing your song...");
                return;
            }
            if (!clearPending(operation) || argResponse.withdrawn) {
                return;
            }
            const auto reason = field(argResponse.body, "reason");
            spdlog::info("player_song_refused status={} reason={}", argResponse.status, reason);
            tell(reason == "off" ? "Perform needs a music connector. Choose one under Global Settings first."
                                 : "The CHIM server could not start your song.");
        }, argSession.localEpoch);
        if (!queued) {
            clearPending(operation);
            argProblem = "The song could not be queued for the CHIM server.";
            return false;
        }
        spdlog::info("player_song_sent bytes={}", topic.size());
        return true;
    }

    void PlayerSong::onMessageAvailable(const nlohmann::json& argFrame) {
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
            const auto  operation = field(payload, "operation_id");
            LoadSession session;
            {
                std::lock_guard lock(pendingMutex);
                if (!pending || pending->session.localEpoch != epoch || pending->operationId != operation ||
                    !LoadEpoch::matches(pending->session)) {
                    return;
                }
                session = pending->session;
                pending.reset();
            }
            const auto outcome = field(payload, "outcome");
            spdlog::info("player_song_received outcome={}", outcome.empty() ? "malformed" : outcome);
            if (outcome == "ready") {
                perform(session, operation, payload);
            } else if (outcome == "busy") {
                tell("Another song is being composed. Try again in a moment.");
            } else if (outcome == "limit") {
                tell("The song limit is reached. Try again later.");
            } else {
                tell("Your song could not be composed.");
            }
        }, epoch);
    }
}
