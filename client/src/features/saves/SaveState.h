// DLL side of the server SaveState: keeps the playthrough ID and the game time of each save in the
// SKSE co-save, and tells the server when the game saves or a save finishes loading, so the
// server's NPC data follows the save being played. It owns the local LoadEpoch and its session:
// every load or new game withdraws the old game's queued work, creates a new session_id and makes
// the game ready at once, without waiting for any server answer.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <functional>
#include <limits>
#include <mutex>
#include <optional>
#include <string>

namespace chim {
    // Owns the playthrough ID, the load session and the save timeline messages. Every method runs on
    // the game's main thread (SKSE messages and serialization callbacks), so the state needs no lock;
    // other threads only read the published LoadEpoch.
    class SaveState {
    public:
        static constexpr auto CREATED_PATH = "/api/v1/save/created";
        static constexpr auto LOADED_PATH = "/api/v1/save/loaded";
        // SKSE co-save identifiers: the plugin's unique ID and the record holding the save state.
        static constexpr std::uint32_t COSAVE_ID = 'CHIM';
        static constexpr std::uint32_t RECORD_TYPE = 'SAVE';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // gamets is in-game days times 10,000,000, the scale the CHIM server uses
        // (gamets * 0.0000024 = game hours).
        static constexpr double GAMETS_PER_DAY = 10'000'000.0;
        // The last local epoch. Reaching it withdraws the old game's work like any new epoch, but no
        // game is played in it: no session starts and ready stays off for the rest of the process.
        static constexpr std::uint64_t TERMINAL_EPOCH = std::numeric_limits<std::uint64_t>::max();
        // Byte limits of the optional player object on save/created and save/loaded (the server
        // contract). Longer text is cut on a UTF-8 character boundary.
        static constexpr std::size_t PLAYER_NAME_BYTES = 64;
        static constexpr std::size_t PLAYER_RACE_BYTES = 64;
        static constexpr std::size_t PLAYER_VOICE_TYPE_BYTES = 128;
        // The player's voice type when the race, the sex or the race's default voice cannot be read.
        static constexpr auto DEFAULT_PLAYER_VOICE_TYPE = "malenord";
        static constexpr std::size_t PLAYER_LOCATION_BYTES = 128;
        static constexpr std::size_t SAVE_FILE_BYTES = 256;
        static constexpr std::uint16_t PLAYER_LEVEL_MAX = 1000;

        // Registers the co-save callbacks. Must be called from the plugin entry point. Returns false
        // when SKSE offers no serialization interface; the playthrough ID then lasts one session.
        static bool install();

        // Runs once per new session, on the game thread, right after it became ready: the plugin
        // manifest and NPC registration of the loaded game go out from here.
        static void setReadyHandler(std::function<void()> argHandler);

        // Reports a newly invalidated load to the UI without making save serialization depend on a view.
        static void setEndingHandler(std::function<void()> argHandler);

        // kPreLoadGame, kNewGame and onRevert: the game being played is about to be replaced.
        // Readiness and the session end at once and a new local epoch starts, so queued work of the
        // old game is withdrawn and late answers are dropped. Repeated calls before the next game
        // starts keep the same epoch. Once TERMINAL_EPOCH was reached, it only ends readiness.
        static void invalidate(const char* argReason);

        // kSaveGame: the SKSE name of the save about to be written (argData, argLength bytes, not
        // terminated). onSave sends it as player.save_file and then forgets it.
        static void noteSaveFile(const void* argData, std::uint32_t argLength);

        // kPreLoadGame: the SKSE name of the save about to be loaded. onGameLoaded sends it as
        // player.save_file and derives the UUID of a save that has no stored playthrough ID from it.
        static void noteLoadFile(const void* argData, std::uint32_t argLength);

        // kNewGame: creates a new playthrough ID, queues save/created and starts a new session.
        static void onNewGame();

        // kPostLoadGame (successful load): queues save/loaded with the gamets stored in the save and
        // starts a new session, even for a reload of the same save. A save made before this feature
        // gets a playthrough ID made from its file name and the current game time, so loading that
        // same save file again always gives the same ID.
        static void onGameLoaded();

        // True while a session is ready. Requests that place data on the timeline wait for it; work
        // that crosses threads keeps LoadEpoch::ready() or a LoadSession copy.
        static bool isTimelineReady();

        // Playthrough ID of the game being played; empty before a game starts or loads.
        static const std::string& playthroughId();

        // Current in-game time as gamets, or 0 before the calendar exists.
        static std::int64_t currentGamets();

        // Game thread, when the server link comes back: sends the current session's save/loaded, or its
        // new-game save/created, again when it failed because the server could not be reached. It is
        // queued before anything else the reconnect sends, so the server switches its timeline first.
        static void resendFailedActivation();

        // Game thread. The current gamets when GameDaysPassed names a real moment, otherwise nothing.
        // currentGamets() is unchanged; this only refuses a missing or unusable calendar.
        static std::optional<std::int64_t> exactGamets();

    private:
        // Co-save callbacks, called by SKSE on the main thread while the game saves, loads, or
        // starts over. They have the signature SKSE expects.
        static void onSave(SKSE::SerializationInterface* argInterface);
        static void onLoad(SKSE::SerializationInterface* argInterface);
        static void onRevert(SKSE::SerializationInterface* argInterface);

        // Starts the session of the current epoch: queues save/created (argNewGame) or save/loaded
        // with argGamets, publishes the new session as ready and runs the ready handler.
        static void activate(bool argNewGame, std::int64_t argGamets);

        // Queues argPath with {type, playthrough_id, gamets, session_id, player}. argSessionId is left
        // out when empty, and argPlayer when it is empty; argOriginEpoch, when not 0, withdraws the
        // request if a newer load starts first. argNewGame adds "new_game": true, so the server starts
        // the playthrough without recording a save point. An activating request (argOriginEpoch not 0)
        // that cannot reach the server is kept for resendFailedActivation().
        static void post(const char* argPath, const char* argType, std::int64_t argGamets, const std::string& argSessionId, std::uint64_t argOriginEpoch,
            nlohmann::json argPlayer, bool argNewGame = false);

        // Game thread. The player object of the contract: name, race display name, level, current
        // location display name and argSaveFile. A key whose value cannot be read is left out.
        static nlohmann::json readPlayer(const std::string& argSaveFile);

        static inline std::string  currentPlaythroughId;
        // gamets read from the loaded save's co-save; -1 when the save had none.
        static inline std::int64_t loadedGamets = -1;
        // True right after invalidate() started an epoch that no session has used yet.
        static inline bool         epochUnused = false;
        // Set once invalidate() reached TERMINAL_EPOCH; never cleared.
        static inline bool         epochExhausted = false;
        // SKSE names of the save being written (kSaveGame until onSave) and being loaded
        // (kPreLoadGame until the next load); empty when unknown.
        static inline std::string  pendingSaveFile;
        static inline std::string  loadingSaveFile;
        // The activating request that could not reach the server, kept until it is sent again. Written by
        // the API worker's answer callback, so it has its own lock.
        struct FailedActivation {
            const char*    path = nullptr;
            const char*    type = nullptr;
            std::int64_t   gamets = 0;
            std::string    sessionId;
            std::uint64_t  originEpoch = 0;
            nlohmann::json player;
            bool           newGame = false;
        };
        static inline std::mutex                      failedActivationMutex;
        static inline std::optional<FailedActivation> failedActivation;
        static inline std::function<void()> readyHandler;
        static inline std::function<void()> endingHandler;
    };
}
