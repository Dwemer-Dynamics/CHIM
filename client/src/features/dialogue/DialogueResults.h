// Receives the server's AI dialogue replies: a "message_available" WebSocket frame announces a
// dialogue message, which is fetched once from GET /api/v1/messages/{id}; its dialogue.result
// becomes a SpeechLine for SpeakerManager.

#pragma once

#include "core/LoadEpoch.h"
#include "features/speech/SpeakerManager.h"
#include "net/ApiClient.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <cstdint>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    struct ObjectNpcPresence;

    // Turns dialogue.result messages into spoken lines. Only the guarded input poll
    // and initial request capture read Rechat actors.
    class DialogueResults {
    public:
        static constexpr auto MESSAGES_PATH = "/api/v1/messages/";
        static constexpr auto SPOKEN_PATH = "/api/v1/dialogue/spoken";

        // A message_available frame (socket thread). dialogue and dialogue.action messages are fetched; others are ignored.
        static void onMessageAvailable(const nlohmann::json& argFrame);

        // Builds the line to speak from a dialogue.result payload, or nothing when it has no speaker or
        // no text. Public so the mapping can be checked on its own.
        static std::optional<SpeechLine> toSpeechLine(const nlohmann::json& argPayload);

        // Reply fence for push-to-talk. While it is up, every fetched dialogue result is dropped (and an
        // NPC reply reported skipped), because the server may still hold replies the player has
        // interrupted. Raised (game thread) before a dialogue.cancel is queued; returns the ticket the
        // cancel's acknowledgement passes to releaseOlderReplies().
        static std::uint64_t holdOlderReplies();

        // Captures the original registered audience at player input and opts this request in. argGroup holds
        // the group conversation captured for this line, rid to the number of its joining: when it is not
        // empty only those members may follow up (rechat_roster), and only while each is still that same
        // joining, while the audience and its hearers stay everyone who can hear.
        // argNarrationV2Generation is set only when both narration capabilities returned that same
        // generation. Follow-ups send both flags only while both still return it, and neither without it.
        // argObjectResponder, with argResponder nullptr, is the object NPC the line was sent to. Object NPCs
        // listed in actors.present join the audience as well; they speak and hear but take no action.
        static void beginRechat(nlohmann::json& argRequest, const LoadSession& argSession, RE::Actor* argResponder,
            const std::map<std::string, std::uint64_t>& argGroup = {},
            std::optional<std::uint64_t> argNarrationV2Generation = std::nullopt,
            const ObjectNpcPresence* argObjectResponder = nullptr);

        // Any thread, plain IDs only: argReference was unloaded or detached, or a reference of argBase changed
        // container. An exchange whose audience holds that object NPC stops its line and ends, on the server too.
        static void onObjectChanged(RE::FormID argReference, RE::FormID argBase);

        // The active load's selected ordinary narrator token, when that narrator and token are usable.
        // Empty for object-only state, a private narrator, or a token this plugin would not accept.
        static std::optional<std::string> inlineNarrationCheckpoint(const LoadSession& argSession);

        // Samples active Rechat hearing and queues a confirmed child from the guarded input poll.
        static void onInputPoll();

        // Rechat sample itself. The caller is on the game thread: the input poll above, or an SKSE task.
        static void pollRechat();

        // Game thread, each player update. Polls Rechat only while a follow-up waits for or is parked by a random
        // narrator line, so a pause or sparse input cannot stall it; otherwise returns after one atomic load.
        static void pollNarratorWait();

        // The scripted scheduler cannot borrow a responder or member of the active player exchange.
        static bool reservedForPlayer(const std::string& argRid);

        // True while the player exchange (channel 0) is open. A full plugin turn uses it to end that Rechat while it waits.
        static bool hasPlayerRechat();

        // Invalidates the exchange across new input, disconnect and load, and drops every stored
        // Rechat sleep offer, including ones kept after the exchange already ended. A direct companion
        // offer is left stored.
        // A player interruption preserves negotiated independent casts. Load and disconnect always reset all.
        static void resetRechat(bool argCloseServer = false, bool argPlayerOnly = false);

        // Game thread. An NPC ended the conversation of argChain and nobody stays in it: the player exchange of that
        // chain ends, on the server too, so no follow-up is asked for. Another chain's exchange is left alone.
        static void endRechatChain(const std::string& argChain);

        // Game thread, after each player cell event. Ends the exchange, on the server too, once the player has left
        // the place its root line was spoken in: an interior is its own place, and every exterior cell of one
        // worldspace is one place, so walking across a cell border in the wild keeps the conversation going.
        static void onPlayerCellChanged();

        // Send the legacy ordering hint only when the server has enabled exchange admission.
        static std::string_view rechatMode();

        // The latest ticket. A request queued now passes it to releaseOlderReplies() once the server
        // accepted it, because the server then cancelled every older undelivered player reply.
        static std::uint64_t olderRepliesTicket() { return repliesHeld.load(); }

        // API worker: the server confirmed that no reply older than argTicket can still be delivered.
        // The fence drops when no newer hold is waiting for its own confirmation.
        static void releaseOlderReplies(std::uint64_t argTicket);

    private:
        // Poll one occupied conversation slot on the game thread.
        static void pollExchange(std::size_t argChannel);
        // Tells the server how a reply ended (spoken, interrupted or skipped), so its context marks the
        // NPC line spoken or drops it. Called on the speaker's worker thread.
        // argOriginEpoch and argSessionId are the session the reply belongs to; a report of a replaced
        // game or session is dropped. argPartProofs, when set, is the echoed result's part proofs; a
        // none is sent as skipped and an empty list is left off. The report omits latency durations.
        // argOnRecorded, when set, runs on the request worker once the server answered 200 to a "spoken"
        // report, so work that needs the reply recorded as played can start after it.
        static void reportSpoken(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId, SpeechOutcome argOutcome,
            std::uint64_t argOriginEpoch, const std::string& argSessionId, const char* argPresentation = nullptr, bool argSubtitleDispatched = false,
            std::optional<std::vector<SpeechOutputProof>> argPartProofs = std::nullopt, std::function<void()> argOnRecorded = {});

        // API worker: the answer to GET /api/v1/messages/{id}. argMicrophoneEpoch is the speaker's
        // microphone epoch when the message was announced, so a reply announced before push-to-talk
        // recorded is never spoken after it. argOriginEpoch is LoadEpoch::ready() at the announcement:
        // a reply fetched after another load began, or whose echoed session_id is not that epoch's
        // session, is dropped before it has any effect.
        static void onMessageFetched(std::int64_t argMessageId, std::uint64_t argMicrophoneEpoch, std::uint64_t argOriginEpoch,
            const ApiResponse& argResponse);

        // The audio file name under /cache/audio/: speech.audio_file, or the part of audio.path after
        // "cache/audio/" (the server sends an absolute path on its own disk).
        static std::string audioFile(const nlohmann::json& argResult);

        // Maps the LLM's mood ("happy", "angry"...) to a SpeakerManager expression name; an exact
        // expression name passes through.
        static std::string expressionFor(const std::string& argMood);

        // Sets argLine's expression, DCMF emotion word and emotion strength from the reply's speech.mood and
        // speech.emotion_intensity, then takes the server's resolved speech.expression (name, intensity,
        // strength, clear_on_end) when it sent one.
        static void setMood(SpeechLine& argLine, const nlohmann::json& argSpeech);

        // Tickets handed out by holdOlderReplies() and the highest one confirmed; the fence is up while they differ.
        static inline std::atomic<std::uint64_t> repliesHeld{0};
        static inline std::atomic<std::uint64_t> repliesReleased{0};
    };
}
