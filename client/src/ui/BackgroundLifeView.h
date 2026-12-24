// The in-game Background Life page: the roster of the current load with each NPC's modes, state, last
// seen and last run, read from the server, plus where each NPC is now, read from the game; Run now for
// one NPC; and one NPC's History, a page at a time. The page never calls the server; native code does,
// fenced by the load session and the opening.
#pragma once

#include <atomic>
#include <chrono>
#include <cstdint>
#include <map>
#include <set>
#include <string>
#include <vector>
#include "core/LoadEpoch.h"
#include "features/bgl/BglTerrain.h"

namespace chim {
    class BackgroundLifeView {
    public:
        // background_life.js sets window.chimBglVersion; a page that answers another version is never shown.
        static constexpr auto PAGE_VERSION = "8";
        static constexpr auto ROSTER_PATH = "/api/v1/bgl/game-roster";
        // The maps the server's registry offers (chim GET /bgl/maps); without it the page shows Skyrim only.
        static constexpr auto MAPS_PATH = "/api/v1/bgl/maps";
        static constexpr std::size_t MAX_MAPS = 32;
        static constexpr auto RULES_PATH = "/api/v1/bgl/npc-rules";
        static constexpr auto RUN_PATH = "/api/v1/bgl/game-run";
        static constexpr auto JOURNAL_PATH = "/api/v1/bgl/game-journal";
        // History entries one read asks for, and the newest entries the server lets a page reach.
        static constexpr int HISTORY_PAGE = 20;
        static constexpr int HISTORY_WINDOW = 200;
        // Most roster rows the page is sent; the server sends at most this many too.
        static constexpr std::size_t MAX_NPCS = 200;
        // Created after the other views; there is no new shortcut or saved setting.
        static void init();
        // The CHIM menu releases its focus before this view takes it.
        static void openFromMenu(RE::FormID argActorId = 0);
        // For a window that has already closed itself and given up focus.
        static void openAfterHandoff();
        // Save invalidation retires every response and removes all displayed rows.
        static void onGameEnding();
        // Used by the gameplay admission guards on the game thread.
        static bool isVisible() { return isOpen; }

    private:
        static void openReady(RE::FormID argActorId);
        // DOM callbacks can arrive on another thread; generations invalidate the old page at once.
        static void onDomReady(std::uint64_t argGeneration);
        // Only commands of the current page and opening act; reads and writes also need the ready session.
        static void onCommand(std::string argJson, std::uint64_t argGeneration, std::uint64_t argEpoch);
        // How often, and for how long, a requested open waits for the released pause and focus to settle.
        static constexpr std::chrono::milliseconds SETTLE_INTERVAL{50};
        static constexpr std::chrono::milliseconds SETTLE_TIMEOUT{2000};
        // Starts the checks of one open under a new ticket, for the game that is loaded now.
        static void requestOpen(RE::FormID argActorId);
        // One check of a requested open (game thread); see BrowserView::settleOpen.
        static void settleOpen(std::uint64_t argTicket, const LoadSession& argSession, std::chrono::steady_clock::time_point argDeadline,
            RE::FormID argActorId);
        // Reads the roster for this opening. The answer returns to the game thread, where each NPC's
        // live position is read before the rows are sent to the page.
        static void refresh(std::uint64_t argRequest = 0);
        // Enrols (argEnabled true) or removes one NPC through the server's rules write.
        static void writeEnabled(std::uint64_t argWrite, RE::FormID argActor, bool argEnabled);
        // Queues a Run now for one roster NPC; a clear answer reads the roster again.
        static void runNow(std::uint64_t argRun, std::int64_t argCharacterId);
        // Reads one page of an NPC's History; each read retires the last one.
        static void readHistory(std::uint64_t argRead, std::int64_t argCharacterId, int argOffset);
        // Sends only constructed DTOs, never an HTTP body or error text.
        static void sendState(const std::string& argStatus, const std::string& argData = "null");
        // The places of the map (BglPlaces) and the saved local maps (BglLocalMap), once per opening.
        static void sendPlaces();
        // Reads the registry's maps for this opening and sends those whose worldspace is loaded.
        static void readMaps();
        static void sendMaps(const std::string& argMaps);
        // Terrain tiles that became known (BglTerrain), to the open page: [level, x, y, src], [level, x, y] when
        // missing, and [level, x, y] to ask for again when a full queue dropped it.
        static void sendTerrain(const std::vector<BglTerrain::Tile>& argTiles);
        static void sendWrite(std::uint64_t argWrite, const std::string& argOutcome, const std::string& argMessage);
        static void sendRun(std::uint64_t argRun, std::int64_t argCharacterId, const std::string& argOutcome, const std::string& argMessage);
        static void sendHistory(std::uint64_t argRead, const std::string& argStatus, const std::string& argData = "null");
        // Closes this view and opens the server's own page in the Server browser.
        static void openOnServer(bool argHistory);
        // Releases input and retires the current opening.
        static void close();
        static inline void* prisma = nullptr;
        static inline std::uint64_t view = 0;
        static inline std::atomic<std::uint64_t> latestGeneration{0};
        static inline std::uint64_t generation = 0;
        static inline std::uint64_t opening = 0;
        static inline std::uint64_t request = 0;
        static inline std::uint64_t write = 0;
        // The newest Run now and History read the page asked for in this opening.
        static inline std::uint64_t run = 0;
        static inline std::uint64_t historyRead = 0;
        static inline bool compatible = false;
        static inline bool isOpen = false;
        static inline LoadSession session;
        // The wheel NPC or, for a normal opening, the actor under the crosshair.
        static inline bool fromWheel = false;
        static inline RE::FormID targetActor = 0;
        static inline std::string targetName;
        // character_id => the actor found in this game by the last read, for Remove.
        static inline std::map<std::int64_t, RE::FormID> actorsById;
        // Every character_id of the last roster read, for Run now and History.
        static inline std::set<std::int64_t> rosterIds;
        // The registry's map ids of this opening, each with its worldspace's map root key, for the server's positions.
        static inline std::map<std::string, std::string> mapRoots;
        // Changes when an open is requested, started or dropped, and on every close.
        static inline std::atomic<std::uint64_t> pendingOpen{0};
    };
}
