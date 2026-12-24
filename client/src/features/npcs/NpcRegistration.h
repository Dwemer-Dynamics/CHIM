// DLL side of the server NpcRegistration: registers each NPC the player meets with POST
// /api/v1/npc/add, carrying the session_id of the game being played, and stores the character_id the
// server returns over the WebSocket when the result echoes that same session and request.

#pragma once

#include "core/AgentRegistry.h"
#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>

namespace chim {
    // Whether an NPC may take part in a group conversation now, and why not. A copy taken on the game
    // thread for one actor in the current load; nothing updates it afterwards, so it may travel with
    // queued work. isStillReady() checks it again from any thread.
    struct NpcReadiness {
        enum class Reason {
            READY,              // managed, active, valid character_id, confirmed on the current connection
            GAME_NOT_READY,     // no load session is ready
            ACTOR_UNAVAILABLE,  // no actor, the player, dead, disabled, deleted or without loaded 3D
            NOT_REGISTERED,     // not known to the registry in this load
            OTHER_ACTOR,        // the rid is registered for another actor (an FF FormID reused by the game)
            OTHER_SESSION,      // the last npc.add belongs to an earlier load session
            NOT_SENT,           // known, but npc.add has not reached the server (UNSENT)
            WAITING,            // npc.add sent in this session on the current connection, no result yet
            DISCONNECTED,       // the server socket is not connected
            UNCONFIRMED,        // requested or answered on another connection, not confirmed on the current one
            REFUSED,            // the server or the HTTP request refused the registration; detail holds why
            FAILED,             // the server failed the registration
            NOT_ACTIVE,         // managed, but the server did not activate it; detail holds why
            INVALID_CHARACTER,  // managed without a positive character_id
        };

        Reason        reason = Reason::GAME_NOT_READY;
        bool          ready = false;
        // The refusal or activation reason the server gave, when there is one.
        std::string   detail;
        std::string   rid;
        std::int64_t  characterId = 0;
        // The load session, npc.add request and socket connection the answer belongs to, and the native
        // handle of the queried actor, so game-thread work can find the same actor again without a pointer.
        LoadSession   session;
        std::string   requestId;
        std::uint64_t connectionEpoch = 0;
        std::uint32_t actorHandle = 0;
    };

    // Turns game actors into agents and keeps their server registration up to date.
    class NpcRegistration {
    public:
        static constexpr auto ADD_PATH = "/api/v1/npc/add";
        static constexpr std::size_t MAX_NAME_LENGTH = 255;
        static constexpr std::size_t MAX_DETAIL_LENGTH = 128;
        // npc.add fields for the NPC's voice (voice type editor ID and its rid). Names agreed with CHIM.
        static constexpr auto VOICE_FIELD = "voice_id";
        static constexpr auto VOICE_TYPE_FIELD = "voice_type_rid";
        static constexpr auto FACTIONS_FIELD = "factions";
        // npc.add boolean: whether the actor is essential now. Name agreed with CHIM.
        static constexpr auto ESSENTIAL_FIELD = "is_essential";
        // npc.add boolean: whether the game reports the actor as a vampire now. Sent on every registration.
        static constexpr auto VAMPIRE_FIELD = "is_vampire";
        // npc.add fields of an FF (run-time) actor's nearest base record from a plugin. Names agreed with CHIM.
        static constexpr auto TEMPLATE_RID_FIELD = "template_rid";
        static constexpr auto TEMPLATE_PLUGIN_FIELD = "template_plugin";
        // npc.add field sent when a registered NPC's display name changed (RealNames Extended renames
        // generic NPCs): the name the server knew it by. The new name is in "name".
        static constexpr auto PREVIOUS_NAME_FIELD = "previous_name";
        // npc.add activation: "manual" when the player asked for it (the server then always activates).
        static constexpr auto ACTIVATION_FIELD = "activation";
        static constexpr auto MANUAL_ACTIVATION = "manual";
        static constexpr auto MANUAL_OFF = "manual_off";
        // npc.add fields of a world object the player turned into an NPC: kind "object" and its short biography.
        static constexpr auto KIND_FIELD = "kind";
        static constexpr auto OBJECT_KIND = "object";
        static constexpr auto BIO_FIELD = "bio";
        static constexpr auto PRIVATE_FIELD = "private";
        // Top-level npc.add fields the server requires and echoes in every npc.add.result, also a
        // rejected or failed one. request_id is a new UUID for each attempt.
        static constexpr auto SESSION_FIELD = "session_id";
        static constexpr auto REQUEST_FIELD = "request_id";
        // Reason stored for a REJECTED agent whose npc.add.result status was "failed".
        static constexpr auto FAILED_REASON = "failed";

        // Upper bound on actors waiting to be registered; more are not remembered until a slot frees,
        // and are found again by the next save load scan or interaction.
        static constexpr std::size_t MAX_PENDING_ACTORS = 256;
        // How often waiting actors are checked again and nearby NPCs are checked for a new name.
        static constexpr auto PERIODIC_CHECK_INTERVAL = std::chrono::seconds(2);

        // An actor's 3D was loaded (game thread). A new NPC is remembered and registered later, once
        // its name has not changed for [Npcs] NameSettleSeconds and it is within [Npcs] AddDistance.
        // With both limits off this is registerActor.
        static void onActorLoaded(RE::Actor* argActor);

        // Registers argActor now, at any distance (game thread): the player or a game event involves
        // it. A new NPC is added to AgentRegistry and npc.add is queued; an NPC already known this
        // session is skipped.
        static void registerActor(RE::Actor* argActor);

        // Passes every actor the game is currently processing to onActorLoaded (game thread). Used
        // after a save loads, for actors whose load event came before the plugin was listening.
        static void scanLoadedActors();

        // Handles an npc.add.result notification (socket thread): stores managed, rejected or failed
        // in AgentRegistry, matched by npc.rid, only when its session_id is the ready session and its
        // session_id and request_id are those of the agent's last npc.add. Any other result, and one
        // without a valid request_id, is logged and ignored.
        static void onResult(const nlohmann::json& argData);

        // Sends npc.add for every agent known not to have reached the server in this session (game
        // thread): UNSENT agents, and SENT ones whose last request belongs to an earlier session. A SENT
        // request of this session is never sent again automatically: the server may have applied it.
        // Called once a session is ready after a load or new game, and after the socket reconnects.
        static void sendUnfinished();

        // Wheel actions are directional. Creator retries defer to the stored activation choice. The activation key keeps its toggle behaviour (game thread).
        enum class ManualAction { TOGGLE, ENABLE, DISABLE, CREATOR_RETRY };
        static void activateManually(RE::Actor* argActor, ManualAction argAction = ManualAction::TOGGLE);

        // Registers a world object the player turned into an NPC (game thread). argAgent carries the object's rid,
        // plugin, base, the player's chosen name, kind "object", its biography and activation "manual". A new agent,
        // or one known not to have reached the server, is sent now; returns whether npc.add was queued.
        static bool registerObject(const Agent& argAgent);

        // Starts the worker that, every PERIODIC_CHECK_INTERVAL, queues periodicCheck on the game
        // thread. Call once, while the plugin loads.
        static void startPeriodicCheck();

        // Forgets the actors waiting to be registered (game thread), before another game starts.
        static void clearPending();

        // Game thread. Known actors need AI enabled. New actors must qualify for Auto.
        static bool isAllowedKind(RE::Actor* argActor);

        // Whether argActor may join a group conversation now (game thread). Ready only when the actor
        // is present, is the actor registered under its rid (for a run-time FF rid, the same handle, not
        // only the same name), and its last
        // npc.add of the ready session was queued and answered managed, active, with a positive
        // character_id, on the same socket connection, which is still open. Sends nothing and changes
        // nothing: an attempt or approval of another connection stays UNCONFIRMED until a new request
        // (manual activation) confirms it.
        static NpcReadiness readiness(RE::Actor* argActor);

        // True while argReadiness was ready and its load session, npc.add request, character_id and
        // socket connection are all still current. Safe from any thread; it cannot check
        // that the actor is still loaded, so game-thread work should call readiness() again.
        static bool isStillReady(const NpcReadiness& argReadiness);

        // Short lowercase name of argReason for logs and messages, such as "waiting".
        static std::string_view reasonName(NpcReadiness::Reason argReason);

    private:
        // Reads the fields npc.add needs from argActor (game thread). argAnyKind skips the [Npcs] kind
        // policy (manual activation). Returns nothing for the player, dead or nameless actors, and
        // plugin actors whose plugin is not loaded. Actors created at run time (FF prefix) have no
        // plugin; their nearest base record from a plugin is read as the template instead.
        static std::optional<Agent> readActor(RE::Actor* argActor, bool argAnyKind);

        // Adds argAgent to AgentRegistry and returns true when it is new. A runtime (FF) rid seen
        // again under another name is a new actor that reuses the FormID, so it counts as new too.
        static bool remember(const Agent& argAgent);

        // Socket thread, after onResult stored the answer with its activation: logs npc.add.result active
        // and activation_reason for the request argRequestId of argSession, and tells the player the
        // outcome of a manual activation while argSession is still the ready one and argRequestId is
        // still the agent's last request.
        static void reportActivation(const nlohmann::json& argNpc, const std::string& argRid, const LoadSession& argSession, const std::string& argRequestId);

        // True when [Npcs] AddDistance is 0 or argActor is within it of the player (game thread). Also
        // true when there is no player yet, so nothing waits on a position that cannot be measured.
        static bool isWithinAddDistance(RE::Actor* argActor);

        // Game-thread task queued by the worker: registerSettled, then checkRenames.
        static void periodicCheck();

        // Registers the waiting actors whose name settled and that are within AddDistance; drops
        // those unloaded or dead, and restarts the wait of those renamed (game thread).
        static void registerSettled();

        // Finds known NPCs near the player whose display name changed after registration, updates
        // them and sends npc.add again with previous_name (game thread).
        static void checkRenames();

        // Queues npc.add for argAgent with the ready session and a new request_id and records SENT, or
        // leaves it UNSENT when no session is ready or it cannot be queued. argPreviousName, when set, is
        // sent as previous_name: the NPC was renamed. Returns whether it was queued.
        static bool send(const Agent& argAgent, const std::string& argPreviousName = {});
    };
}
