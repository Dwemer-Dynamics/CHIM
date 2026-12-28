// The game API for CHIM plugins (docs/plugins/game-api.md), game API level 1: the CHIM_API Papyrus natives this
// class owns and the mod events plugins listen for. The reference script is papyrus/Source/CHIM_API.psc, a byte copy
// of docs/plugins/CHIM_API.psc. Natives that reuse older implementations are bound by their owners: Papyrus
// (SendContextEvent, RequestTurn, SetMouthBusy, IsMouthBusy) and InteractActions (the Interact chooser's actions).
//
// Mod events sent here: CHIM_Ready, CHIM_PluginsReady, CHIM_ServerConnected, CHIM_ServerLost, CHIM_Confirmed,
// CHIM_Plugin_<snake>_<name>, CHIM_MenuOpened, CHIM_MenuClosed, CHIM_RouteAnswered and CHIM_AskAnswered. SpeakerManager
// sends CHIM_LineSpoken and CHIM_LineEmotion, PluginSync CHIM_PluginRemoved and CHIM_Plugin_<snake>_SettingsChanged,
// PluginTurns CHIM_PluginTurnResult and PluginRpc CHIM_MemoryAdded, CHIM_DiaryWritten and CHIM_PlanFinished, through
// sendModEvent.
// CHIM_SpeechStarted and CHIM_SpeechStopped stay with CHIM_Helpers, unchanged.
// The C++ interface for other SKSE plugins (ChimCppApi) calls the same natives.

#pragma once

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <functional>
#include <map>
#include <mutex>
#include <optional>
#include <string>
#include <utility>

namespace chim {
    // The CHIM_API natives and plugin mod events. Public methods are safe from any thread unless noted.
    class PluginApi {
    public:
        static constexpr auto SCRIPT_NAME = "CHIM_API";
        // Game API interface number and the additive level within it (game-api.md). The number is 1, as in ChimApiV1, and
        // changes only when the API breaks. Level 1 is the first release; each release that adds functions adds 1.
        static constexpr std::int32_t API_VERSION = 1;
        static constexpr std::int32_t API_LEVEL = 1;
        // Which game and which game client this is. The plugin sync sends both, and CHIM_Ready carries HOST_ID in strArg,
        // so the server and other mods can tell games and game clients apart (game-api.md, sync.md).
        static constexpr auto GAME_ID = "skyrim";
        static constexpr auto HOST_ID = "chim";

        static constexpr auto READY_EVENT = "CHIM_Ready";
        static constexpr auto PLUGINS_READY_EVENT = "CHIM_PluginsReady";
        static constexpr auto SERVER_CONNECTED_EVENT = "CHIM_ServerConnected";
        static constexpr auto SERVER_LOST_EVENT = "CHIM_ServerLost";
        static constexpr auto CONFIRMED_EVENT = "CHIM_Confirmed";
        static constexpr auto LINE_SPOKEN_EVENT = "CHIM_LineSpoken";
        // CHIM_LineSpoken's numArg flags (game-api.md): always set, so 0 means an older CHIM; CHIM sent a
        // subtitle to the game; an NPC said the line to another NPC.
        static constexpr int LINE_FLAGS_PRESENT = 1;
        static constexpr int LINE_SUBTITLE_SENT = 2;
        static constexpr int LINE_TO_NPC = 4;
        // An NPC line's emotion for DCMF, sent only with [LipSync] DCMFEmotions on (SpeakerManager).
        static constexpr auto LINE_EMOTION_EVENT = "CHIM_LineEmotion";
        static constexpr auto MENU_OPENED_EVENT = "CHIM_MenuOpened";
        static constexpr auto MENU_CLOSED_EVENT = "CHIM_MenuClosed";
        static constexpr auto PLUGIN_REMOVED_EVENT = "CHIM_PluginRemoved";
        // How a turn of CHIM_API.RequestTurn ended (PluginTurns sends it).
        static constexpr auto TURN_RESULT_EVENT = "CHIM_PluginTurnResult";
        // chim's own happenings, sent by PluginRpc's plugin.core_event while a plugin lists them in game_events.
        static constexpr auto MEMORY_ADDED_EVENT = "CHIM_MemoryAdded";
        static constexpr auto DIARY_WRITTEN_EVENT = "CHIM_DiaryWritten";
        static constexpr auto PLAN_FINISHED_EVENT = "CHIM_PlanFinished";
        // The answers of CHIM_API.CallRoute and CHIM_API.Ask, and the most bytes their strArg JSON holds.
        static constexpr auto ROUTE_ANSWERED_EVENT = "CHIM_RouteAnswered";
        static constexpr auto ASK_ANSWERED_EVENT = "CHIM_AskAnswered";
        static constexpr std::size_t MAX_ANSWER_EVENT_BYTES = 4096;
        static constexpr std::size_t MAX_ANSWER_TOKEN_BYTES = 128;
        // CHIM_Plugin_<snake>_SettingsChanged, which PluginSync sends after a save changed a plugin's settings; plugins
        // cannot send it themselves (PluginRpc plugin.mod_event). Its strArg, the changed names, holds at most
        // MAX_SETTINGS_CHANGED_BYTES.
        static constexpr auto SETTINGS_CHANGED_NAME = "SettingsChanged";
        static constexpr std::size_t MAX_SETTINGS_CHANGED_BYTES = 4096;
        // Largest radius GetHostilesNearPlayer accepts, in game units.
        static constexpr float MAX_HOSTILE_RADIUS = 8192.0f;
        // Largest radius FindNearbyActor accepts, in game units, and the longest name it looks for, in bytes.
        static constexpr float       MAX_FIND_RADIUS = 8192.0f;
        static constexpr std::size_t MAX_FIND_NAME_BYTES = 255;

        static constexpr auto ACTOR_STATE_PATH = "/api/v1/plugins/actor-state";
        static constexpr std::size_t MAX_CONFIRM_TEXT_CHARACTERS = 200;
        static constexpr std::size_t MAX_CONFIRM_TOKEN_BYTES = 128;
        static constexpr auto CONFIRM_TIMEOUT = std::chrono::seconds(30);
        static constexpr std::size_t MAX_ACTOR_STATE_TEXT_CHARACTERS = 160;
        static constexpr std::int32_t MAX_ACTOR_STATE_TTL_SECONDS = 3600;
        static constexpr std::size_t MAX_ACTOR_STATES = 256;
        // Longest argsJson the GetArgString and GetSetting* readers parse, in bytes; a longer one reads as the default.
        static constexpr std::size_t MAX_ARGS_JSON_BYTES = 4096;

        // Returns the shared instance. It lives for the whole process.
        static PluginApi& get();

        // SKSE Papyrus callback, from Papyrus::registerFunctions: binds this class's CHIM_API natives.
        static void bind(RE::BSScript::IVirtualMachine* argVm);

        // Any thread: queues the mod event argName with argText and argNumber, sent on the game thread. argSender
        // is a form ID sent as the event's sender, or 0 for none.
        static void sendModEvent(const std::string& argName, const std::string& argText, float argNumber, std::uint32_t argSender = 0);

        // Game thread, once each load or new game is ready: sends CHIM_Ready.
        void onLoadReady();

        // The server socket came up or went away: sends CHIM_ServerConnected or CHIM_ServerLost.
        void onServerConnected();
        void onServerLost();

        // Any thread, from the menu event sink: sends CHIM_MenuOpened or CHIM_MenuClosed with the menu name while a game is loaded.
        void onMenuChanged(const std::string& argMenuName, bool argOpening);

        // Any thread: the checks and the question of CHIM_API.Confirm. Without argDone the answer is the CHIM_Confirmed
        // mod event; with it, argDone hears it on the game thread instead. Off the game thread the question opens in a
        // game task, so True means asked and a refusal then answers 0.
        bool confirmQuestion(RE::Actor* argNpc, std::string argText, std::string argToken, std::function<void(int)> argDone);

        // Game thread: living actors within argRadius of the player that are hostile to the player or in combat, or -1
        // for a radius out of range, no game loaded or another thread. Reads the high process list, never the cell grid
        // walk TES::ForEachReference does.
        static std::int32_t hostilesNearPlayer(float argRadius);

        // Game thread: the loaded actor nearest the player, within argRadius, whose display name is argName (ignoring ASCII
        // case and outer spaces). "player", or the player's own name, is the player. A living actor wins over a dead one.
        // nullptr for no match, a bad name or radius, no game loaded or another thread. Reads the high process list and
        // compares cells, never the cell grid walk TES::ForEachReference does.
        static RE::Actor* nearbyActorNamed(std::string_view argName, float argRadius);

        // True while a CHIM window has the keyboard: the chat, a prompt or one of CHIM's menus. Read on the game thread.
        static bool inputCaptured();

        // Game thread, after each player update: ends a Confirm question that timed out or lost the screen.
        void onPlayerUpdate();

        // Any thread, when a load begins: a waiting Confirm question is answered as cancelled.
        void onGameEnding();

        // Game thread: asks Allow or Cancel for a plugin action with confirmation "ask".
        // argDone hears the answer once on the game thread (1 allowed, 0 cancelled or interrupted, -1 no answer within argTimeout);
        // a load drops the question without an answer. False when the prompt cannot be shown now.
        bool askAction(std::uint32_t argNpc, const std::string& argText, std::chrono::seconds argTimeout, std::function<void(int)> argDone);

    private:
        friend class ChimCppApi;

        // The one Confirm question shown at a time.
        struct Question {
            std::uint64_t                         dialogToken = 0;
            std::uint64_t                         epoch = 0;
            std::string                           token;
            std::uint32_t                         npc = 0;
            std::chrono::steady_clock::time_point deadline;
            // Set for an action's question: hears the answer instead of the CHIM_Confirmed mod event.
            std::function<void(int)>              done;
            // The question's text, and true once it moved to the game's message box because PrismaUI never gave the
            // dialog the focus.
            std::string                           text;
            bool                                  native = false;
        };

        PluginApi() = default;

        // Game thread: shows the Allow and Cancel question for CHIM_API.Confirm, or with argDone for an action. False
        // when it cannot be shown.
        bool openQuestion(std::uint32_t argNpc, const std::string& argText, const std::string& argToken, std::chrono::seconds argTimeout = CONFIRM_TIMEOUT,
            std::function<void(int)> argDone = {});

        // Ends the open question with argAnswer (1 allowed, 0 cancelled, -1 timed out): sends CHIM_Confirmed, or tells
        // an action's question its answer.
        void finishQuestion(std::uint64_t argDialogToken, int argAnswer, const char* argReason);

        // ConfirmationView's answer handler, on the game thread.
        static void onQuestionAnswered(std::uint64_t argDialogToken, std::uint64_t argEpoch, bool argAccepted);

        // Posts one actor state fact, or its removal when argText is empty. argAllActors posts the removal of argKey from
        // every actor of the playthrough instead (argActorId is then ignored). False when it could not be queued.
        bool postActorState(std::uint32_t argActorId, const std::string& argKey, const std::string& argText, std::int32_t argTtlSeconds,
            bool argAllActors = false);

        // The CHIM_API natives this class binds. Each checks its arguments and logs why it refuses.
        static std::int32_t getApiVersion(RE::StaticFunctionTag*);
        static std::int32_t getApiLevel(RE::StaticFunctionTag*);
        static bool beginOverride(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argKey, std::string argValue, std::string argScopeId);
        static bool endOverride(RE::StaticFunctionTag*, std::string argScopeId);
        static bool releaseActor(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argScopeId);
        static bool resumeActor(RE::StaticFunctionTag*, std::string argScopeId);
        static bool confirm(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argText, std::string argToken);
        static std::int32_t getPluginStatus(RE::StaticFunctionTag*, std::string argId);
        static std::string getPluginVersion(RE::StaticFunctionTag*, std::string argId);
        static bool isPluginEnabled(RE::StaticFunctionTag*, std::string argId, std::string argMinVersion);
        static std::string getPluginSetting(RE::StaticFunctionTag*, std::string argId, std::string argKey);
        static std::int32_t getPluginSettingInt(RE::StaticFunctionTag*, std::string argId, std::string argKey, std::int32_t argDefault);
        static float getPluginSettingFloat(RE::StaticFunctionTag*, std::string argId, std::string argKey, float argDefault);
        static bool getPluginSettingBool(RE::StaticFunctionTag*, std::string argId, std::string argKey, bool argDefault);
        static bool setActorState(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argKey, std::string argText, std::int32_t argTtlSeconds);
        static bool clearActorState(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argKey);
        static bool clearActorStateForAll(RE::StaticFunctionTag*, std::string argKey);
        static bool completeRequest(RE::StaticFunctionTag*, std::string argRequestId, std::string argStatus, std::string argDetail);
        static std::int32_t getHostilesNearPlayer(RE::StaticFunctionTag*, float argRadius);
        static RE::Actor* findNearbyActor(RE::StaticFunctionTag*, std::string argName, float argRadius);
        static bool isInputCaptured(RE::StaticFunctionTag*);
        static std::string getArgString(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName);
        static std::string getSettingString(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, std::string argDefault);
        static std::int32_t getSettingInt(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, std::int32_t argDefault);
        static float getSettingFloat(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, float argDefault);
        static bool getSettingBool(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, bool argDefault);
        static std::int32_t getArgInt(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, std::int32_t argDefault);
        static float getArgFloat(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, float argDefault);
        static bool getArgBool(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, bool argDefault);
        static bool callRoute(RE::StaticFunctionTag*, std::string argPluginId, std::string argMethod, std::string argPath, std::string argQueryJson,
            std::string argBodyJson, std::string argToken);
        static bool ask(RE::StaticFunctionTag*, std::string argPluginId, std::string argAskName, std::string argArgsJson, std::string argToken);

        // A JSON argument of CallRoute or Ask written in Papyrus, as JSON text with SendContextEvent's case rules; "" stays
        // "" (none).
        static std::string papyrusJsonText(const std::string& argJson);

        std::mutex              mutex;
        std::optional<Question> question;
        std::uint64_t           nextDialogToken = 1;
        // Under mutex: (actor, key) to the load epoch and expiry of a fact set this load (the far future for one kept until
        // cleared), which bounds how many facts one load sets.
        std::map<std::pair<std::uint32_t, std::string>, std::pair<std::uint64_t, std::chrono::steady_clock::time_point>> actorStates;
    };
}
