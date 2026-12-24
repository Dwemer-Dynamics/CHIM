// The NPCs, items and letters a CHIM AI quest places when one of its steps becomes current. The server
// sends each activated quest's asset list once per load ("ai_quest.assets.sync") and the list of
// activated quests ("ai_quest.assets.retain"); the plugin decides what to place from the step it keeps
// in QuestProgress, so a step reached in game places its assets at once, without the server.
//
// Placed world objects (an NPC, or an item or letter placed nearby) are tracked by reference in their own
// co-save record, so loading a save returns exactly the objects that save had, and a placement is never
// repeated. A quest's world objects are deleted (Papyrus Delete: they go once nobody sees them) when the
// quest completes or is no longer activated. Items and letters already given to the player stay theirs.
// Letters reuse the Background Life note (BglLetterNotes): a renamed DBHandPrintNote whose text is stored
// on disk under its title and shown when it is read.

#pragma once

#include "core/LoadEpoch.h"
#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <map>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Game thread only: the RPC handlers, the advance hook and the co-save callbacks all run there, so
    // the state needs no lock.
    class QuestAssets {
    public:
        static constexpr auto SYNC_METHOD = "ai_quest.assets.sync";
        static constexpr auto RETAIN_METHOD = "ai_quest.assets.retain";
        static constexpr std::uint32_t RECORD_TYPE = 'QAST';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // Server limits: 8 assets a quest, 32 activated quests, 8 steps.
        static constexpr std::size_t MAX_QUEST_ASSETS = 8;
        static constexpr std::size_t MAX_QUESTS = 32;
        static constexpr std::uint32_t MAX_STEPS = 8;
        // Tracked placements kept at most; a placement past it is refused and logged.
        static constexpr std::size_t MAX_TRACKED = 256;
        // Text limits in bytes: four bytes for each character the server allows.
        static constexpr std::size_t MAX_ID_BYTES = 40;
        static constexpr std::size_t MAX_NAME_BYTES = 240;
        static constexpr std::size_t MAX_TITLE_BYTES = 320;
        static constexpr std::size_t MAX_TEXT_BYTES = 6000;
        static constexpr std::int32_t MAX_COUNT = 1000;

        // Registers both methods with RpcDispatcher. Called once from the plugin entry point.
        static void install();

        // Game thread, after QuestProgress applied an advance of argQuestId to argStep in argSession:
        // places that step's assets, or deletes the quest's world objects when it is complete.
        static void onAdvanced(const LoadSession& argSession, const std::string& argQuestId, std::uint32_t argRevision, std::uint32_t argStep);

        // Co-save: writes every tracked placement.
        static void write(SKSE::SerializationInterface& argInterface);

        // Co-save: reads the placements of the save being loaded.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

        // Another game is about to load or start: forgets placements and the server's lists.
        static void reset();

    private:
        enum class Kind : std::uint8_t { Npc = 1, Item = 2, Letter = 3 };

        // One asset of a quest, checked: its base form is resolved and of the right type.
        struct Asset {
            std::string        id;
            Kind               kind = Kind::Item;
            std::uint32_t      step = 0;
            RE::TESBoundObject* base = nullptr;
            std::int32_t       count = 1;
            bool               place = false;
            std::string        name;
            std::string        text;
        };

        // The server's list for one quest revision.
        struct QuestSpec {
            std::uint32_t      revision = 0;
            std::uint32_t      stepCount = 0;
            std::vector<Asset> assets;
        };

        // One placement made in this save: the asset, and the world reference (0 when given to the player).
        struct Tracked {
            std::string questId;
            std::string assetId;
            RE::FormID  refId = 0;
        };

        // params {playthrough_id, session_id, quest_id, revision, step_count, assets}: keeps the list for
        // this load and places what the quest's current step needs. Errors: bad_params, not_in_game,
        // session_mismatch.
        static RpcOutcome sync(const nlohmann::json& argParams);

        // params {playthrough_id, session_id, quest_ids}: deletes the world objects of every tracked quest
        // not listed. Errors: bad_params, not_in_game, session_mismatch.
        static RpcOutcome retain(const nlohmann::json& argParams);

        // The ready load when argParams names it exactly; otherwise argFailure is set.
        static std::optional<LoadSession> readSession(const nlohmann::json& argParams, RpcOutcome& argFailure);

        // One asset of a sync call, or nothing when it is malformed or its form is missing or of another type.
        static std::optional<Asset> readAsset(const nlohmann::json& argAsset);

        // Places what argQuestId's step argStep needs, or deletes its world objects when argStep is past its
        // last step. Returns {placed, present, failed} counts for the answer.
        static nlohmann::json reconcile(const std::string& argQuestId, const QuestSpec& argSpec, std::uint32_t argStep);

        // Places or gives one asset; true when it was placed or queued to be given.
        static bool place(const std::string& argQuestId, const Asset& argAsset);

        // Deletes the tracked world objects of argQuestId and forgets them; returns how many were deleted.
        static std::size_t clear(const std::string& argQuestId);

        // True when argQuestId's asset argAssetId was already placed in this save.
        static bool isTracked(const std::string& argQuestId, const std::string& argAssetId);

        // The server's lists for the load in specSession, by quest ID.
        static inline std::map<std::string, QuestSpec> specs;
        static inline std::optional<LoadSession>       specSession;
        // Placements of the save being played.
        static inline std::vector<Tracked> tracked;
    };
}
