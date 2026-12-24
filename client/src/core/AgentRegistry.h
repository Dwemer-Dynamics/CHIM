// Global list of the NPCs (agents) the plugin knows in this game session, keyed by rid. It holds
// plain data only, no game pointers, so any thread may use it.

#pragma once

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <unordered_map>
#include <vector>

namespace chim {
    // One faction an NPC belongs to, as npc.add sends it.
    struct AgentFaction {
        std::string  rid;
        std::string  plugin;
        // Display name of the faction; empty when the game has none for it.
        std::string  name;
        std::int32_t rank = 0;
        // The faction sells goods or services.
        bool         vendor = false;
        // The NPC reports crimes to this faction.
        bool         crime = false;
    };

    // One NPC as the plugin knows it: what was read from the game and what the server answered.
    struct Agent {
        // Where the server registration stands.
        enum class State {
            UNSENT,    // known not to have reached the server: not queued yet, refused by the queue or withdrawn
            SENT,      // npc.add queued or sent, outcome not known yet; never sent again automatically this session
            MANAGED,   // the server returned a character_id
            REJECTED,  // the server refused or failed the request; it is not sent again automatically this session
        };

        std::string   rid;
        std::string   baseRid;
        std::string   creationKey;
        std::string   plugin;
        std::string   name;
        std::string   race;
        // Whether the game marks the actor essential when it was read (a quest alias or SetEssential can change it).
        bool          essential = false;
        // Whether the game reports the actor as a vampire when it was read. The server decides vampire feed from it.
        bool          vampire = false;
        std::string   gender;
        std::string   className;
        // Voice type editor ID in lowercase (such as "femaleeventoned") and its rid; empty when none.
        std::string   voiceId;
        std::string   voiceTypeRid;
        // Actors created at run time (FF rid): the nearest base NPC record that comes from a plugin,
        // its rid and plugin. Empty for plugin actors and when no such record exists.
        std::string   templateRid;
        std::string   templatePlugin;
        // Every faction the NPC belonged to when it was read; empty when it belongs to none.
        std::vector<AgentFaction> factions;
        // Requested npc.activation, empty for automatic discovery.
        std::string   activation;
        // "object" for a world object the player turned into an NPC (npc.kind); empty for an actor.
        std::string   kind;
        // The player's short biography for that object (npc.bio); empty for an actor.
        std::string   bio;
        // Only the player hears that object (npc.private); false for an actor.
        bool          isPrivate = false;
        // Whether the server made the NPC AI-driven, and why (npc.add.result active, activation_reason).
        // Stored together with state by setResult, so both always describe the same answer.
        bool          active = false;
        std::string   activationReason;
        // ServerSocket connection epoch current when the last attempt was queued. The server pushes a
        // result to every client open when it is ready, so one that arrives on a later connection is
        // not proof that the request was made on it.
        std::uint64_t requestConnection = 0;
        // ServerSocket connection epoch on which the last result arrived; 0 for an HTTP answer or none.
        std::uint64_t resultConnection = 0;
        // Native value of the actor handle read with the agent, a plain number and not a pointer. A new
        // actor on a reused FF rid has another handle, so readiness never mistakes it for this one.
        std::uint32_t actorHandle = 0;
        // In-game time the NPC was first seen this session, in the server's gamets scale.
        std::int64_t  gamets = 0;
        State         state = State::UNSENT;
        std::int64_t  characterId = 0;
        std::string   managedBy;
        std::string   reason;
        // session_id and request_id of the last npc.add attempt for this agent. Only an answer or result
        // that echoes both changes the agent: one of an earlier load, of an earlier attempt or of the
        // actor that used this FF rid before belongs to another request and changes nothing.
        std::string   sessionId;
        std::string   requestId;
        // previous_name the last attempt carried (a rename), kept until the server settled that request,
        // so a resend of a request known not to have been sent still tells the server the old name.
        std::string   previousName;
    };

    // One settled npc.add answer. setResult stores all of it in a single step, so a reader never sees
    // the state of one answer next to the activation of an earlier one.
    struct AgentResult {
        Agent::State  state = Agent::State::REJECTED;
        std::int64_t  characterId = 0;
        std::string   managedBy;
        std::string   reason;
        bool          active = false;
        std::string   activationReason;
        std::uint64_t connectionEpoch = 0;
    };

    // Single shared registry. Every method locks one mutex for a short copy, so it is safe from the
    // game thread, the API worker and the socket thread alike.
    class AgentRegistry {
    public:
        // Returns the shared registry, created on first use.
        static AgentRegistry& get();

        // Adds argAgent unless its rid is already known. Returns true when it was added.
        bool add(const Agent& argAgent);

        // Like add(), but a known agent with the same rid and another name is replaced and true is
        // returned. For actors created at run time: the game gives a deleted runtime actor's FormID to
        // the next one it creates, and the name (RealNames Extended) is what tells them apart.
        bool addOrReplaceReused(const Agent& argAgent);

        // Sets the name of the agent with argRid to argName. Returns the previous name when it was
        // different, nothing when the rid is unknown or the name is the same.
        std::optional<std::string> rename(const std::string& argRid, const std::string& argName);

        // Hot actor scans only need the answer and discovery mode, without copying factions.
        struct Discovery {
            bool active;
            bool manual;
            bool explicitChoice;
        };
        std::optional<Discovery> discovery(const std::string& argRid, std::uint32_t argRuntimeHandle) const;

        // Returns a copy of the agent with argRid, if known.
        std::optional<Agent> find(const std::string& argRid) const;

        // A new npc.add attempt argRequestId of session argSessionId is about to be queued for argRid on
        // socket connection argConnectionEpoch: moves it to SENT and makes this the only request whose
        // answers may change it. Unknown rids are ignored.
        void markSent(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId, const std::string& argPreviousName,
            std::uint64_t argConnectionEpoch);

        // The attempt argRequestId is known not to have reached the server (refused by the queue or
        // withdrawn): moves the agent back to UNSENT, only while that is still its last attempt.
        // Returns whether it changed.
        bool markUnsent(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId);

        // Stores the server answer argResult for argRid (state, character_id, manager, reason, activation
        // and the connection it arrived on) and clears its previous name, only while its last attempt is
        // argSessionId and argRequestId. Returns whether it was stored.
        bool setResult(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId, const AgentResult& argResult);

        // Keep the requested mode across retries and renames.
        void setActivation(const std::string& argRid, const std::string& argActivation);

        // Returns a copy of the agent with argRid while its last attempt is argSessionId and argRequestId,
        // so work queued for one request never acts on a later one.
        std::optional<Agent> findRequest(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId) const;

        // Returns copies of all agents in argState.
        std::vector<Agent> withState(Agent::State argState) const;

        // Forgets every agent. Called when a new game starts or a save is loaded.
        void clear();

    private:
        AgentRegistry() = default;

        mutable std::mutex                     mutex;
        std::unordered_map<std::string, Agent> agents;
    };
}
