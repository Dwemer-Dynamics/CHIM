// The Settings window, a PrismaUI web view (Data/PrismaUI/views/CHIM/config_manager.html) laid out
// like the original CHIM Settings hub: Global Settings, Profiles and CHIM NPCs. Profiles can also be
// created and deleted, one saved override copied to every profile, and profile presets applied, saved
// and overwritten. Native code owns every
// server request. The page only names what to read or save from a fixed list, and receives values
// picked field by field from the server's answer, never an answer as a whole. The NPC editor also
// shows the NPC's recent history and daily schedules in the playthrough being played. Its Actions tab moves
// the player to the NPC, or the NPC to the player and back.
// PrismaUI stays in src/ui.

#pragma once

#include "core/LoadEpoch.h"
#include "net/ApiClient.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <map>
#include <set>
#include <string>

namespace chim {
    // Single Settings window. Every public method runs on the game's main thread; PrismaUI and HTTP
    // callbacks are moved to the game thread before they act.
    class ConfigManagerView {
    public:
        static constexpr auto VIEW_PATH = "CHIM/config_manager.html";
        // JavaScript functions: web -> native command, native -> web state and save outcome.
        static constexpr auto COMMAND_FUNCTION = "chimConfigCommand";
        static constexpr auto SET_STATE_FUNCTION = "chimConfigSetState";
        static constexpr auto SAVE_RESULT_FUNCTION = "chimConfigSaveResult";
        // Native -> web outcome of a Visit, Teleport or Return of the NPC editor.
        static constexpr auto MOVE_RESULT_FUNCTION = "chimConfigMoveResult";
        // Native -> web outcome of a profile action (create, delete, copy, presets).
        static constexpr auto PROFILE_RESULT_FUNCTION = "chimConfigProfileResult";
        // Native -> web answer of a History or Schedules read, kept apart from the state of the main read.
        static constexpr auto SET_RELATION_FUNCTION = "chimConfigSetRelation";
        // Native -> web answer of a command of the CHIM MCM tab, with every value that tab shows.
        static constexpr auto MCM_RESULT_FUNCTION = "chimConfigMcmResult";
        // config_manager.js sets window.chimConfigVersion; only a page of this version is opened.
        static constexpr auto PAGE_VERSION = "15";
        // Longest command the page may send (a save of several long texts); a longer one is ignored.
        static constexpr std::size_t MAX_COMMAND_LENGTH = 64 * 1024;
        // Longest text shown or saved, in bytes. A longer stored text is shown as not editable here,
        // so it is never cut and then saved back shortened.
        static constexpr std::size_t MAX_TEXT_LENGTH = 8000;
        static constexpr std::size_t MAX_LABEL_LENGTH = 128;
        static constexpr std::size_t MAX_SEARCH_LENGTH = 64;
        // List sizes asked of the server and accepted from it.
        static constexpr std::size_t NPC_PAGE_SIZE = 24;
        // History events asked for per page, and the longest history text passed on, in bytes. The
        // History tab only shows events, so a longer text is cut for display.
        static constexpr std::size_t HISTORY_PAGE_SIZE = 25;
        static constexpr std::size_t HISTORY_TEXT_LENGTH = 4000;
        // Most schedules accepted in one answer; the server keeps at most 12 per NPC and playthrough.
        static constexpr std::size_t MAX_SCHEDULES = 32;
        // Most profile presets listed, as the server stores at most 500, and the longest preset name in
        // characters. Most destination names shown before a copy to every profile.
        static constexpr std::size_t MAX_PRESETS = 500;
        static constexpr std::size_t PRESET_NAME_CHARACTERS = 60;
        static constexpr std::size_t COPY_NAMES_SHOWN = 12;
        static constexpr std::size_t MAX_PROFILES = 100;
        // Most setting definitions accepted in one answer. The server listed 341 by December 2026, so
        // this leaves room to grow while still bounding a malformed answer.
        static constexpr std::size_t MAX_SETTINGS = 1000;
        static constexpr std::size_t MAX_OPTIONS = 200;
        // Most records whose last save has an unknown outcome that are remembered one by one. Beyond
        // this every save is refused until the game is restarted.
        static constexpr std::size_t MAX_FENCES = 64;
        // The current view and record gate each save.
        static constexpr bool WRITE_AVAILABLE = true;

        // Creates the hidden view. Called once at kDataLoaded, after the CHIM menu.
        static void init();
        // Opens the window in place of the CHIM menu, which must give up its own focus first.
        static void openFromMenu();
        // [Npcs] EditKey, game thread: opens the window straight on the NPC editor of the NPC under the
        // crosshair, or of the NPC last spoken to when the crosshair is on no actor. The NPC must be one
        // the server manages in this load; otherwise the player is told why and nothing opens. Esc or
        // the editor's close button then closes the whole window, asking first about unsaved edits.
        // argTab names the editor tab to show first (the CHIM menu's NPC wheel); empty shows Roleplay.
        static void openNpcEditorFromKey(RE::FormID argActorId = 0, const std::string& argTab = {});
        // A load or new game closes the window, withdraws a save not yet sent and retires every answer.
        static void onGameEnding();
        // True while the window is shown and owns the keyboard (game thread).
        static bool isVisible() { return isOpen; }

    private:
        // Called with the JSON object of a 200 answer, on the game thread, while the read is current.
        using BodyHandler = std::function<void(const nlohmann::json&)>;
        // Called with any answer of a side read, on the game thread, while that read is current.
        using AnswerHandler = std::function<void(const ApiResponse&)>;
        // The reads of the NPC editor's tabs that never replace the NPC read: one page of the NPC's
        // history and the NPC's schedules.
        enum class SideRead { HISTORY, SCHEDULES };

        static void openReady();
        static void openEditorReady(const LoadSession& argSession, std::int64_t characterId);
        // The page was loaded or reloaded (game thread): closes the window and checks the new page.
        static void onDomReady(std::uint64_t argGeneration);
        // A command from the page (game thread): {"action": "close" | "read" | "save" | "relation" |
        // "historyInject" | "profileAction" | "npcMove" | "mcm", "opening", ...}.
        // Commands of an earlier opening, page or game do nothing.
        static void onCommand(const std::string& argJson, std::uint64_t argGeneration, std::uint64_t argEpoch);
        // Runs one command of the CHIM MCM tab (game thread): {"op": "read" | "setKey" | "setFlag" |
        // "setNumber" | "setText" | "factionStart" | "factionProgress", "write", "setting", "value"}.
        // Settings go through the CHIM_Functions natives CHIM_MCMConfig.psc calls, so the tab and the MCM
        // share values, checks and when a change applies. Every write number taken in gets one answer.
        // argCurrent is false when the window lost its game or its focus; changes are then not sent.
        static void mcmCommand(const nlohmann::json& argCommand, bool argCurrent);
        // Every value the CHIM MCM tab shows: each setting with its built-in default, the keyboard keys
        // the game's controls use, the plugin's status and the Send All Factions progress. Game thread.
        static nlohmann::json mcmValues();
        // Starts the side read named by a "relation" command: {"read", "what": "history",
        // "offset"} or {"read", "what": "schedules"}. "read" must name the
        // completed, current read of the NPC the editor shows; a command of an earlier read is
        // ignored before it takes a number. The NPC read is never replaced. argCurrent is false when
        // the window lost its game or its focus; the page is then told the read failed.
        static void readRelation(const nlohmann::json& argCommand, bool argCurrent);
        // Adds an event to the history of the NPC the completed read shows, from a "historyInject"
        // command: {"read", "write", "text"}. The server stores it at the playthrough's newest game
        // time and gives the NPC a memory of it, wherever the NPC is. argCurrent is false when the
        // window lost its game or its focus; the page is then told the event was not sent.
        static void injectHistory(const nlohmann::json& argCommand, bool argCurrent);
        // Tells the page how history event argWrite ended: "saved", "refused", "not_sent", "unknown",
        // "busy" or "invalid".
        static void sendInjectResult(std::uint64_t argWrite, const char* argOutcome);
        // Runs one action of the Profiles page named by a "profileAction" command: {"op", "write", ...}
        // with op "create" {"label"}, "delete" {"id"}, "copyPreview" or "copy" {"id", "key"},
        // "presets", "presetApply" or "presetOverwrite" {"id", "preset"}, or "presetSave" {"id",
        // "name"}. A profile it names must be the one the completed read shows; a preset one the last
        // preset list showed. argCurrent is false when the window lost its game or its focus.
        static void profileAction(const nlohmann::json& argCommand, bool argCurrent);
        // Tells the page how profile action argWrite ended: "done", "conflict", "refused", "not_sent",
        // "unknown", "busy" or "invalid", with argMessage (the server's refusal) and argData.
        static void sendProfileResult(std::uint64_t argWrite, const std::string& argOp, const char* argOutcome,
            const std::string& argMessage = {}, const nlohmann::json& argData = nullptr);
        // Runs a Visit, Teleport or Return named by an "npcMove" command: {"op": "visit" | "teleport" |
        // "return", "id", "write"}. The NPC must be the one the completed read shows, registered in
        // this game and placed in the world. A Visit closes the window first. argCurrent is false when
        // the window lost its game or its focus.
        static void moveNpc(const nlohmann::json& argCommand, bool argCurrent);
        // Tells the page how move argWrite ended: "done", "absent", "blocked", "no_return", "full",
        // "not_sent", "busy" or "invalid".
        static void sendMoveResult(std::uint64_t argWrite, const std::string& argOp, const char* argOutcome);
        // The actor of the editor's NPC in this game: the one placed actor the plugin registered with
        // argCharacterId in this session, or nullptr when there is none or more than one.
        static RE::Actor* editorActor(std::int64_t argCharacterId);
        // The editor NPC's daily schedules in the playthrough being played, read only.
        static void readSchedules(std::uint64_t argRequest);
        // One page of the editor NPC's recent history in the playthrough being played, newest first.
        static void readHistory(const nlohmann::json& argCommand, std::uint64_t argRequest);
        // The number of the newest side read of one kind in this opening.
        static std::uint64_t& latestSideRead(SideRead argKind);
        // Queues one GET for the newest side read of its kind and hands the answer on. The
        // answer is dropped when the opening, the NPC read, the page, the game or that read moved on.
        static void fetchRelation(const std::string& argPath, SideRead argKind, AnswerHandler argOnAnswer);
        // Sends the page the answer of a side read: "ready", "missing", "malformed" or "error";
        // argData holds only fields built here.
        static void sendRelation(SideRead argKind, std::uint64_t argRequest, const char* argStatus, const nlohmann::json& argData = nullptr);
        // Starts the read named by a "read" command; each new read retires the previous one.
        static void read(const nlohmann::json& argCommand, std::uint64_t argRequest);
        // Queues one GET for the current read and hands its JSON object to argOnBody. With argOptional,
        // an answer other than a 200 JSON object hands on null instead of failing the read.
        static void fetch(const std::string& argPath, BodyHandler argOnBody, bool argOptional = false);
        // The five reads: each asks the server and sends the page the fields it may show.
        static void readGlobals();
        static void readProfiles();
        static void readProfile(std::int64_t argId);
        static void readNpcs(const nlohmann::json& argCommand);
        static void readNpc(std::int64_t argId);
        // What the completed read showed, and so what a save may name. Emptied when any read starts
        // and when the window closes; filled only when a read of the global settings, of one profile
        // or of one NPC ends well.
        struct Loaded {
            // The read these values came from; 0 while nothing may be saved.
            std::uint64_t request = 0;
            // "globals", "profile:<id>" or "npc:<id>", and the record's ID (0 for globals).
            std::string  owner;
            std::int64_t id = 0;
            // Global settings shown with an editable control.
            std::map<std::string, std::int64_t> chatModes;
            std::set<std::string> globalKeys;
            // For each global connector setting shown as a choice: the IDs a save may name.
            std::map<std::string, std::set<std::int64_t>> connectorChoices;
            // Columns of the record shown as editable ("npc_favorite" stands for the favorite switch).
            std::set<std::string> columns;
            // Overrides of the record shown with an editable control.
            std::set<std::string> settingKeys;
            // Profiles an NPC may be given.
            std::set<std::int64_t> profileIds;
            // Voice filter IDs an NPC may be given; empty while its voice filter is read only.
            std::set<std::string> voiceFilters;
            // For a profile: every override revision its settings read showed, by key, as preset
            // actions must name them, and whether all of them were well formed. A valid empty map (a
            // profile with no profile-scoped settings) is sent as it is.
            std::map<std::string, std::string> overrideRevisions;
            bool revisionsValid = false;
        };
        // One save as it was checked: where it goes, what it sends and what its answer must confirm.
        struct WriteIntent;

        // Checks a "save" command against the completed read and queues its one request.
        static void save(const nlohmann::json& argCommand);
        // Fills argIntent from a save command, or returns false when the command is not allowed.
        static bool buildWrite(const nlohmann::json& argCommand, WriteIntent& argIntent);
        // True when a 200 answer names the record and holds every value of the save it answers. Reads
        // only its arguments, so it may run on the HTTP worker.
        static bool isAcknowledged(const WriteIntent& argIntent, const nlohmann::json& argAnswer);
        // The answer of the save in flight arrived (game thread). argOutcome is one of the words of
        // sendSaveResult(); the page hears it only while everything the save was made for still holds.
        static void finishWrite(std::uint64_t argToken, const char* argOutcome, int argStatus);
        // Routes a fixed settings command through the shared queue and its send admission checks.
        // argCanSend is the check ApiClient must run on its worker right before sending: it reads two
        // atomics only, and is false once the window closed, another read started or the page reloaded.
        static bool queueWrite(const std::string& argPath, nlohmann::json argBody, ApiClient::Callback argCallback,
            std::uint64_t argEpoch, std::function<bool()> argCanSend);
        // Remembers that the last save of argOwner may or may not be stored. Saves of it are refused
        // until a read of it that started after read argRequest ends well; a failed read changes nothing.
        static void fence(const std::string& argOwner, std::uint64_t argRequest);
        static bool isFenced(const std::string& argOwner);
        // The current read of argOwner ended well: lifts a fence set before this read started.
        static void reconcile(const std::string& argOwner);
        // The owner name of what the current read is of; empty for the two lists.
        static std::string readingOwner();
        // Gives the keyboard back to the game, hides the page and retires its receipts.
        static void close();
        // Send a checked result to the current view on the game thread.
        static void sendToPage(const char* argFunction, const char* argJson);
        // Sends the page the state of the current read; argData holds only fields built here.
        static void sendState(const char* argStatus, const nlohmann::json& argData = nullptr);
        // Tells the page how save argWrite ended: "saved", "conflict", "refused", "not_sent",
        // "unknown", "unreconciled", "unavailable", "busy" or "invalid".
        static void sendSaveResult(std::uint64_t argWrite, const char* argOutcome);

        static inline void*         prisma = nullptr;
        static inline std::uint64_t view = 0;
        // Newest page load PrismaUI reported, counted on PrismaUI's thread.
        static inline std::atomic<std::uint64_t> latestGeneration{0};
        // Changes whenever a save that was queued but not yet sent must not be sent any more: on every
        // close (which a load and a page reload cause too) and every read start. Written on the game
        // thread, read by the HTTP worker through the send check of a save.
        static inline std::atomic<std::uint64_t> admission{0};
        // Game thread only from here on. generation is the page load taken in last.
        static inline std::uint64_t generation = 0;
        static inline bool          compatible = false;
        static inline bool          isOpen = false;
        // Change on every opening, read and save; the page echoes them, so a late answer or click of
        // an earlier one does nothing.
        static inline std::uint64_t opening = 0;
        static inline std::uint64_t request = 0;
        static inline std::uint64_t write = 0;
        // The save in flight: its number among all saves of this process (0 when none), and the
        // opening, read, page load, game, record and page number it was made for. It outlives a
        // close, because its answer still decides what is stored.
        static inline std::uint64_t pendingWrite = 0;
        static inline std::uint64_t pendingOpening = 0;
        static inline std::uint64_t pendingRequest = 0;
        static inline std::uint64_t pendingPage = 0;
        static inline std::uint64_t pendingSerial = 0;
        static inline LoadSession   pendingSession;
        static inline std::string   pendingOwner;
        static inline std::uint64_t lastWriteToken = 0;
        // What the current read is of ("globals", "profile", ...) and the record it names, if any.
        static inline std::string   reading;
        static inline std::int64_t  readingId = 0;
        // The editor tab a direct NPC opening shows first; the page checks it against its own tabs.
        static inline std::string   startTab;
        // The game the window was opened in.
        static inline LoadSession   session;
        static inline Loaded        loaded;
        // Side reads of this opening: the newest number of each kind. Reset when the window closes.
        static inline std::uint64_t historyRequest = 0;
        static inline std::uint64_t schedulesRequest = 0;
        // History events added in this opening, and the one waiting for its answer (0 when none).
        static inline std::uint64_t injectWrite = 0;
        static inline std::uint64_t pendingInjectWrite = 0;
        // Profile actions: the newest number the page sent in this opening, the one whose answer is
        // awaited (0 when none), the presets the last list showed with their revisions, and the copy
        // the last preview reviewed (profile, key and digest), which only that copy may apply.
        static inline std::uint64_t profileWrite = 0;
        // The newest Visit, Teleport or Return number the page sent in this opening.
        static inline std::uint64_t moveWrite = 0;
        // The newest CHIM MCM tab command number the page sent in this opening.
        static inline std::uint64_t mcmWrite = 0;
        static inline std::uint64_t pendingProfileWrite = 0;
        static inline std::map<std::int64_t, std::int64_t> presetRevisions;
        static inline std::int64_t  copyProfile = 0;
        static inline std::string   copyKey;
        static inline std::string   copyDigest;
        // Records whose last save has an unknown outcome, each with the read that was current when the
        // save was queued. Kept across closing and loading: only a later read that ends well lifts one.
        static inline std::map<std::string, std::uint64_t> fences;
        static inline bool          fenceOverflow = false;
    };
}
