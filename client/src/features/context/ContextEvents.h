// DLL side of the server ContextManager: reports what happens in the game (location changes,
// ambient dialogue, weapon actions) with POST /api/v1/context/event, so NPCs can take it into
// account when they talk.

#pragma once

#include "core/LoadEpoch.h"
#include "net/ApiClient.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <cstdint>
#include <initializer_list>
#include <optional>
#include <map>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace chim {
    struct WorldSnapshot;

    // Builds and sends context events. Every public method runs on the game's main thread, because
    // it reads engine objects; only the finished JSON goes to the API worker.
    class ContextEvents {
    public:
        static constexpr auto EVENT_PATH = "/api/v1/context/event";
        // Optional root list on a finished identified time.skip. Objects are {"rid"} only.
        static constexpr const char* DIARY_NEARBY_FIELD = "diary_nearby";
        // Optional root object {"text"} on a finished identified time.skip wait (the chat's Smart Wait).
        static constexpr const char* SMART_WAIT_FIELD = "smart_wait";
        // Longest dialogue line sent; the request body limit is 64 KB.
        static constexpr std::size_t MAX_TEXT_LENGTH = 4000;

        // The player's location changed to argLocationId (0 for no location). GameEvents captured the
        // ID, the ready epoch and gametm when the event arrived and queued this on the game thread.
        // The change waits [Context] LocationSettleSeconds; a later change replaces it and restarts the
        // wait. See onLocationSettled for when it is sent.
        static void onPlayerLocationChanged(RE::FormID argLocationId, std::uint64_t argOriginEpoch, std::int64_t argGametm);

        // Turns a WorldSnapshot into the location JSON shared by location events and dialogue requests.
        // Each key (name, location_rid, cell_rid, interior, hold, weather) is written only when known;
        // nothing is written as null and no name or location_id is invented. Safe from any thread.
        static nlohmann::json locationJson(const WorldSnapshot& argSnapshot);

        // A dialogue line began or ended (TESTopicInfoEvent, any thread). In the dialogue menu it
        // reports the player's chosen line and, when the line ends, the NPC's reply; otherwise it
        // checks the subtitles for ambient dialogue.
        // argSpeaker and argTopicInfo are the event's speaker and topic info; at a line's begin they record what kind
        // of topic the speaker is saying, which the ambient_dialogue of its subtitle then carries.
        static void onTopicInfo(bool argEnded, RE::FormID argSpeaker = 0, RE::FormID argTopicInfo = 0);

        // Reads the subtitles on screen (game thread) and sends ambient_dialogue once for each new
        // line of a managed NPC within [Context] ListenDistance of the player.
        static void scanSubtitles();

        // The topic_kind an ambient_dialogue line carries for a topic subtype (RE::DIALOGUE_DATA::Subtype).
        static const char* topicKind(std::uint16_t argSubtype);

        // The dialogue menu opened (game thread): starts a new conversation chain_id.
        static void onDialogueMenuOpened();

        // Real time in nanoseconds from high_resolution_clock, sent as gametm (the old plugin's "ts").
        static std::int64_t currentGametm();

        // One actor taking part in an event and its role (speaker, actor, target, ...).
        struct Character {
            RE::Actor*  actor;
            const char* role;
        };

        // Adds the common fields and queues the event (game thread). Used by every context feature.
        // argChainId, when set, groups the lines of one conversation. Skipped until the server knows
        // which save is played, because events are only accepted for the playthrough it follows. The
        // ready epoch and gametm are read once here and passed on to sendFrom.
        static void send(const char* argEventType, std::initializer_list<Character> argCharacters, nlohmann::json argPayload,
            const std::string& argChainId = {});

        // An event another mod sent with CHIM_API.SendContextEvent (game thread). argEventType is an
        // plugin type (plugin.<plugin id>.<name>) that the caller already checked; the server refuses it
        // unless that plugin is enabled and declares the type. argCharacters are the actors the mod
        // named, each with its role. Every witnesses() rid not already listed is added with role present,
        // the same audience as a spoken line, so the NPCs near the player learn of it as they would hear
        // a line said there. Same readiness rules as send().
        static void sendExternal(const std::string& argEventType, const std::vector<std::pair<RE::Actor*, std::string>>& argCharacters,
            nlohmann::json argPayload);

        // The player's followers, as [{rid}] (game thread): loaded ones and remembered unloaded ones, as
        // FollowerParty::members() reads them. Also sent with book reads, which the server turns into context events.
        static nlohmann::json party();

        // True when argListener hears what happens at argSource (game thread): both are in the same place
        // (one interior cell, or the same exterior worldspace) and argListener is within argRadius of it,
        // or within half of it without a line of sight to argSource, as walls and doors muffle sound.
        static bool canHear(RE::Actor& argListener, RE::Actor& argSource, float argRadius);

        // rids of the managed-kind NPCs that hear an event at argSource (the player when null), nearest
        // first: alive, loaded and passing canHear with argRadius ([Context] ListenDistance when 0) or
        // their own listen_distance override (game thread). Action events come in bursts (a fight sends
        // several a second), so one scan for the same source and radius is reused for WITNESS_SCAN_TTL
        // within the same load instead of walking the actor list for every event.
        static const std::vector<std::string>& witnesses(RE::Actor* argSource = nullptr, float argRadius = 0.0f);

        // Identity of one event the server must be able to recognise: a lowercase UUID request_id made
        // once when the event happened, and the load session it happened in. A plain copy, so it may be
        // captured on the game thread and kept with the event.
        struct EventIdentity {
            std::string requestId;
            LoadSession session;
        };

        // Queues an event whose audience the caller captured earlier: argCharacters as [{rid, role}] and
        // argParty as party() returned it then, with the ready epoch and gametm of that moment. Used
        // when an observation spans a while, such as an item exchange, so its audience stays the one
        // it began with. Same readiness rules as send(); game thread, because gamets is read here.
        // argIdentity, when set, adds request_id and session_id at the root of the body, but only while
        // its session is still the ready one of argOriginEpoch and of the playthrough sent; otherwise the
        // event is sent without them, exactly as before. argDiaryNearby, when it is an array, is written
        // as diary_nearby only after that identity is written. argPrepareBody runs on the API worker
        // immediately before the body is sent and may remove diary_nearby. Party and characters stay.
        // argSmartWait, when set, is written as smart_wait {"text"} on the same terms as diary_nearby;
        // argPrepareBody may remove it too.
        static void sendCaptured(const char* argEventType, nlohmann::json argCharacters, nlohmann::json argParty, nlohmann::json argPayload,
            std::uint64_t argOriginEpoch, std::int64_t argGametm, const std::string& argChainId = {},
            const std::optional<EventIdentity>& argIdentity = std::nullopt, std::optional<nlohmann::json> argDiaryNearby = std::nullopt,
            ApiClient::PrepareBody argPrepareBody = {}, std::optional<std::string> argSmartWait = std::nullopt);

    private:

        // The body of send, with the epoch and gametm the caller captured. argOriginEpoch is never read
        // again or replaced: 0 means not ready and nothing is sent. gamets is read here, on the game
        // thread, so it may be one task later than argGametm.
        static void sendFrom(const char* argEventType, std::initializer_list<Character> argCharacters, nlohmann::json argPayload,
            const std::string& argChainId, std::uint64_t argOriginEpoch, std::int64_t argGametm);

        // send() for a spoken line (menu_dialogue, ambient_dialogue): adds every witness() not already
        // listed with role present, because the server lets an NPC hear a spoken line only when it is in
        // characters_present (being in the party is not enough). Game thread.
        static void sendSpoken(const char* argEventType, std::initializer_list<Character> argCharacters, nlohmann::json argPayload,
            const std::string& argChainId = {});

        // Game thread, once the waiting change has settled: sends one location event built from the
        // player's current surroundings, unless the load changed, the player's current location is no
        // longer the announced one, or that location is the last one reported in this load. Each drop
        // is logged and never retried. The old location is never read.
        static void onLocationSettled();

        // Starts the one thread that waits for the settle deadline and then queues onLocationSettled,
        // unless it is already waiting. Returns false when no thread could be started.
        static bool startSettleWaiter();

        // Dialogue menu: sends menu_dialogue for the player's selected line, and for the NPC's full reply once
        // argEnded, with the conversation's chain_id.
        static void captureMenuDialogue(const RE::MenuTopicManager* argMenu, RE::Actor* argNpc, bool argEnded);

        // API worker: logs the answer and, from the game thread, registers the actors the server did
        // not know (unresolved_references), so it can link them to the event.
        static void onRecorded(const ApiResponse& argResponse);

        // Clear prior-load state before either the topic callback or the periodic scan uses it.
        static void prepareDialogueEpoch(std::uint64_t argEpoch);

        // Speaker rid + text of the subtitles seen in the previous scan. A line is sent when it first
        // appears; once it leaves the screen, the same line said again later is sent again. Only the
        // game thread uses it.
        static inline std::set<std::string> subtitlesOnScreen;

        // The topic each speaker began most recently, by speaker form ID: its subtype, its quest and the
        // speaker's scene then. Only the game thread uses it; it is cleared with the subtitles on a new load.
        static constexpr std::uint16_t NO_TOPIC = 0xFFFF;
        struct SpokenTopic {
            // NO_TOPIC until a topic is seen: 0 would read as kCustom, which can pair as a conversation.
            std::uint16_t subtype = NO_TOPIC;
            RE::FormID    quest = 0;
            RE::FormID    scene = 0;
        };
        static inline std::map<RE::FormID, SpokenTopic> spokenTopics;

        // Last player line and NPC reply reported from the dialogue menu, so a line is sent once even
        // though begin and end events repeat it. Only the game thread uses them.
        static inline std::string lastMenuPlayerLine;
        static inline std::string lastMenuReply;
        // chain_id of the current dialogue-menu conversation.
        static inline std::string menuChainId;

        // How long one witnesses() scan is reused, at most WITNESS_LIMIT rids.
        static constexpr auto        WITNESS_SCAN_TTL = std::chrono::milliseconds(1000);
        static constexpr std::size_t WITNESS_LIMIT = 24;
        // Last witnesses() scan, the time it was read, the load, source and radius it belongs to. Only the game thread uses them.
        static inline std::vector<std::string>                 scannedWitnesses;
        static inline std::chrono::steady_clock::time_point    witnessesScannedAt;
        static inline std::uint64_t                            witnessesEpoch = 0;
        static inline RE::FormID                               witnessesSource = 0;
        static inline float                                    witnessesRadius = 0.0f;

        // The newest location change, waiting to settle. Game thread only.
        struct PendingLocation {
            bool          waiting = false;
            RE::FormID    locationId = 0;
            std::uint64_t originEpoch = 0;
            std::int64_t  gametm = 0;
        };
        static inline PendingLocation pendingLocation;
        // When the waiting change settles, in steady_clock nanoseconds. Written on the game thread and
        // read by the waiter thread.
        static inline std::atomic<std::int64_t> settleDeadline = 0;
        // True while the waiter thread runs, so at most one exists whatever the number of changes.
        static inline std::atomic<bool> settleWaiterRunning = false;
        // Location last reported (0 = no location) and the ready epoch it was reported in, so the same
        // location is not reported twice in a row within one load. Game thread only.
        static inline RE::FormID lastReportedLocation = 0;
        static inline std::uint64_t lastReportedEpoch = 0;
    };
}
