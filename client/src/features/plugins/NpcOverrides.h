// Scoped changes to how CHIM treats one NPC during a plugin's scene (docs/plugins/server-api.md, "Overrides"):
// mute, busy, listen_distance and comment_cooldown. A plugin starts one with CHIM_API.BeginOverride, or its server
// half with game()->beginOverride (RPC plugin.override). Every override ends on EndOverride with the same scope, on a
// game load and when the player moves to another place (interior cell or worldspace), so a scene that ends badly
// never leaves the NPC changed.
//
// This class is also the one place that tells the server what the game began or ended
// (POST /api/v1/plugins/override): a Papyrus override's begin and end, a busy-mouth mark as scope mouth:<rid> with
// key busy, and "clear" on each load and each change of place. Overrides the server sent are already known there.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // The one override registry of chim.dll. Public methods are safe from any thread unless noted.
    class NpcOverrides {
    public:
        static constexpr auto KEY_MUTE = "mute";
        static constexpr auto KEY_BUSY = "busy";
        static constexpr auto KEY_LISTEN_DISTANCE = "listen_distance";
        static constexpr auto KEY_COMMENT_COOLDOWN = "comment_cooldown";
        static constexpr auto REPORT_PATH = "/api/v1/plugins/override";
        // Busy-mouth marks are reported under this scope prefix and the NPC's rid; Papyrus scopes may not use it.
        static constexpr auto MOUTH_SCOPE_PREFIX = "mouth:";
        // Speech locks (ActorLocks) are reported under this scope prefix and the NPC's rid; Papyrus scopes may not use it.
        static constexpr auto LOCK_SCOPE_PREFIX = "locked:";
        static constexpr std::size_t MAX_OVERRIDES = 256;
        static constexpr std::size_t MAX_SCOPE_ID_BYTES = 64;
        static constexpr int MIN_LISTEN_DISTANCE = 64;
        static constexpr int MAX_LISTEN_DISTANCE = 4096;
        static constexpr int MAX_COMMENT_COOLDOWN_SECONDS = 3600;

        // Who began or ended an override: Papyrus changes are reported to the server, server changes are not.
        enum class Source { Papyrus, Server };

        // Returns the shared instance. It lives for the whole process.
        static NpcOverrides& get();

        // Starts an override of argKey with argValue on argActorId for argScopeId (1-64 of [A-Za-z0-9_.:-]) in the
        // ready load. The same scope, actor and key replace the earlier value. False when a value is refused, no load
        // is ready or MAX_OVERRIDES are active.
        bool begin(std::uint32_t argActorId, const std::string& argKey, const std::string& argValue, const std::string& argScopeId,
            Source argSource);

        // Ends every override of argScopeId. True when one was active.
        bool end(const std::string& argScopeId, Source argSource);

        // True while argActorId has an active mute override or a speech lock.
        bool isMuted(std::uint32_t argActorId);

        // True while argActorId has an active busy override. Busy-mouth marks are MouthBusy's.
        bool isBusy(std::uint32_t argActorId);

        // The listen distance for argActorId: its newest listen_distance override, else argDefault.
        float listenDistance(std::uint32_t argActorId, float argDefault);

        // Game thread, once each load is ready: remembers the player's place and tells the server to clear.
        void onLoadReady();

        // Game thread, after every player cell change: a new place ends every override and tells the server to clear.
        void onPlayerCellChanged();

        // CHIM_API.SetMouthBusy changed argActorId's mark: reports scope mouth:<rid>, key busy, begun or ended.
        void reportMouth(std::uint32_t argActorId, bool argBusy);

        // CHIM_API.SetLocked changed argActorId's speech lock: reports scope locked:<rid>, key mute, begun or ended.
        void reportLock(std::uint32_t argActorId, bool argLocked);

    private:
        // One active override.
        struct Entry {
            std::uint32_t actorId = 0;
            std::string   key;
            std::string   value;
            std::string   scopeId;
            std::uint64_t epoch = 0;
            // Higher is newer; the newest entry of an actor and key wins.
            std::uint64_t order = 0;
        };

        NpcOverrides() = default;

        // Under mutex: drops entries of an earlier load.
        void pruneStale();

        // Under mutex: the newest value of argKey on argActorId, or nothing.
        std::optional<std::string> valueOf(std::uint32_t argActorId, const char* argKey) const;

        // Posts one report with the ready load's ids; argBody holds op and its fields. Tied to the load, so a load
        // withdraws one not yet sent.
        static void report(nlohmann::json argBody);

        // Posts op begin for argActorId when the server knows its character; logged and skipped otherwise.
        static void reportBegin(std::uint32_t argActorId, const std::string& argScopeId, const std::string& argKey, const std::string& argValue);

        // Game thread: the player's place, the interior cell or else the worldspace; 0 when unknown.
        static std::uint32_t playerPlace();

        std::mutex         mutex;
        std::vector<Entry> entries;
        std::uint64_t      nextOrder = 1;
        // Game thread only: the place of the last cell change or load, 0 until known.
        std::uint32_t      lastPlace = 0;
    };
}
