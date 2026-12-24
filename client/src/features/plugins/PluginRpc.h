// Server-to-game pushes of plugin server halves (docs/plugins/game-api.md, "Wire messages"). chim's GameBridge
// sends them as RPC calls on the game socket; each is checked here and handed to its owner:
//   plugin.notify     one HUD line, optionally also a system line in CHIM's chat
//   plugin.turn       a waiting plugin turn (length short or full), asked for once the floor is free (PluginTurns)
//   plugin.director   a waiting plugin Director scene, started once the floor is free (PluginTurns)
//   plugin.letter     a readable letter for the player, by the courier or by hand (BglLetterNotes)
//   plugin.mod_event  the mod event CHIM_Plugin_<snake>_<name> to Papyrus
//   plugin.override   BeginOverride or EndOverride for a scene (NpcOverrides)
//   plugin.action     a plugin action run in game (PluginActions)
//   plugin.say        one fixed line for an NPC or the narrator, on the speech queue (SpeakerManager)
//   plugin.interrupt  stops the speech of everyone, the narrator or one NPC and drops their waiting lines
//   plugin.core_event one of chim's own happenings (CHIM_MemoryAdded, ...) for plugins that list it in game_events
// Every call names its load (playthrough_id, session_id), its plugin_id and its request_id. A call for a load the
// game no longer plays is answered not_in_game; any other well-formed call is answered {"accepted": true} at once and
// its work runs on the owner's own path.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <optional>
#include <string>

namespace chim {
    // Registers the plugin.* RPC methods and reads the fields every push shares.
    class PluginRpc {
    public:
        static constexpr auto NOTIFY_METHOD = "plugin.notify";
        static constexpr auto TURN_METHOD = "plugin.turn";
        static constexpr auto MOD_EVENT_METHOD = "plugin.mod_event";
        static constexpr auto OVERRIDE_METHOD = "plugin.override";
        static constexpr auto ACTION_METHOD = "plugin.action";
        static constexpr auto SAY_METHOD = "plugin.say";
        static constexpr auto INTERRUPT_METHOD = "plugin.interrupt";
        static constexpr auto DIRECTOR_METHOD = "plugin.director";
        static constexpr auto LETTER_METHOD = "plugin.letter";
        static constexpr auto CORE_EVENT_METHOD = "plugin.core_event";

        // The fields every push carries, checked against the ready load.
        struct Push {
            LoadSession session;
            std::string pluginId;
            std::string requestId;
        };

        // Plugin load, before the socket starts: adds the methods to RpcDispatcher.
        static void install();

        // Game thread: the loaded actor an actor reference names ({"plugin", "refid"}, plugin "" with the full rid for
        // a runtime actor, as BGL calls name actors), or nullptr.
        static RE::Actor* actorOf(const nlohmann::json& argReference);
    };
}
