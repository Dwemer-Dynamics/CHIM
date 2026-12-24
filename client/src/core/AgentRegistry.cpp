// AgentRegistry implementation. See AgentRegistry.h.

#include "core/AgentRegistry.h"

#include <utility>

namespace chim {
    namespace {
        // True when argAgent's last npc.add attempt is exactly argSessionId and argRequestId. Called
        // under the registry lock, so the check and the change that follows are one step.
        bool isLastRequest(const Agent& argAgent, const std::string& argSessionId, const std::string& argRequestId) {
            return !argSessionId.empty() && !argRequestId.empty() && argAgent.sessionId == argSessionId && argAgent.requestId == argRequestId;
        }
    }

    AgentRegistry& AgentRegistry::get() {
        // Heap allocated and never deleted, like the other process-lifetime singletons, so no
        // destructor runs while worker threads may still use it at process exit.
        static auto* instance = new AgentRegistry();
        return *instance;
    }

    bool AgentRegistry::add(const Agent& argAgent) {
        // try_emplace leaves an existing entry untouched, so a second sighting changes nothing.
        std::lock_guard lock(mutex);
        const auto [found, added] = agents.try_emplace(argAgent.rid, argAgent);
        // A player can bind the same reference again after an object registration was refused.
        if (!added && !argAgent.kind.empty() && argAgent.kind == found->second.kind && found->second.state == Agent::State::REJECTED) {
            found->second = argAgent;
            return true;
        }
        return added;
    }

    bool AgentRegistry::addOrReplaceReused(const Agent& argAgent) {
        // The replaced agent's result belonged to the previous actor, so the new one starts UNSENT.
        std::lock_guard lock(mutex);
        const auto [found, added] = agents.try_emplace(argAgent.rid, argAgent);
        if (added) {
            return true;
        }
        if (found->second.name == argAgent.name && found->second.actorHandle == argAgent.actorHandle) {
            return false;
        }
        found->second = argAgent;
        return true;
    }

    std::optional<AgentRegistry::Discovery> AgentRegistry::discovery(const std::string& argRid, std::uint32_t argRuntimeHandle) const {
        // A recycled runtime reference must not inherit the old actor's key override.
        std::lock_guard lock(mutex);
        const auto found = agents.find(argRid);
        if (found == agents.end() || (argRid.starts_with("FF") && (!argRuntimeHandle || found->second.actorHandle != argRuntimeHandle))) {
            return std::nullopt;
        }
        const auto& agent = found->second;
        return Discovery{agent.active && agent.state == Agent::State::MANAGED, agent.activation == "inactive",
            agent.activation == "manual" || agent.activation == "manual_off"};
    }

    std::optional<Agent> AgentRegistry::find(const std::string& argRid) const {
        // A copy is returned, so the caller never holds a reference into the locked map.
        std::lock_guard lock(mutex);
        const auto found = agents.find(argRid);
        if (found == agents.end()) {
            return std::nullopt;
        }
        return found->second;
    }

    void AgentRegistry::markSent(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId,
        const std::string& argPreviousName, std::uint64_t argConnectionEpoch) {
        // Unknown rids are ignored: the session may have been cleared while the request was built. The
        // new request_id replaces the old one, so answers of every earlier attempt stop matching. The
        // connection is stored with the attempt, so a copy never pairs it with another request.
        std::lock_guard lock(mutex);
        if (const auto found = agents.find(argRid); found != agents.end()) {
            found->second.state = Agent::State::SENT;
            found->second.sessionId = argSessionId;
            found->second.requestId = argRequestId;
            found->second.previousName = argPreviousName;
            found->second.requestConnection = argConnectionEpoch;
        }
    }

    bool AgentRegistry::markUnsent(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId) {
        // Compared under the lock, so a refused or withdrawn attempt never undoes a newer one.
        std::lock_guard lock(mutex);
        const auto      found = agents.find(argRid);
        if (found == agents.end() || !isLastRequest(found->second, argSessionId, argRequestId)) {
            return false;
        }
        found->second.state = Agent::State::UNSENT;
        return true;
    }

    bool AgentRegistry::setResult(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId, const AgentResult& argResult) {
        // Same request rule as markUnsent. Every field of the answer changes under one lock, so a copy
        // never mixes it with an earlier answer. The request is settled, so its previous name is not
        // sent again.
        std::lock_guard lock(mutex);
        const auto      found = agents.find(argRid);
        if (found == agents.end() || !isLastRequest(found->second, argSessionId, argRequestId)) {
            return false;
        }
        found->second.state = argResult.state;
        found->second.characterId = argResult.characterId;
        found->second.managedBy = argResult.managedBy;
        found->second.reason = argResult.reason;
        found->second.active = argResult.active;
        found->second.activationReason = argResult.activationReason;
        found->second.resultConnection = argResult.connectionEpoch;
        found->second.previousName.clear();
        return true;
    }

    std::optional<std::string> AgentRegistry::rename(const std::string& argRid, const std::string& argName) {
        // Only the name changes; state and the server result stay, as the server keeps the character.
        std::lock_guard lock(mutex);
        const auto found = agents.find(argRid);
        if (found == agents.end() || found->second.name == argName) {
            return std::nullopt;
        }
        auto previous = std::exchange(found->second.name, argName);
        return previous;
    }

    void AgentRegistry::setActivation(const std::string& argRid, const std::string& argActivation) {
        // Unknown rids are ignored. Only the flag changes; the send that follows starts a new request.
        std::lock_guard lock(mutex);
        if (const auto found = agents.find(argRid); found != agents.end()) {
            found->second.activation = argActivation;
        }
    }

    std::optional<Agent> AgentRegistry::findRequest(const std::string& argRid, const std::string& argSessionId, const std::string& argRequestId) const {
        // One locked copy: the caller sees the agent as it was while this request was its last.
        std::lock_guard lock(mutex);
        const auto      found = agents.find(argRid);
        if (found == agents.end() || !isLastRequest(found->second, argSessionId, argRequestId)) {
            return std::nullopt;
        }
        return found->second;
    }

    std::vector<Agent> AgentRegistry::withState(Agent::State argState) const {
        // Copies under the lock; the caller works on the copies after it is released.
        std::lock_guard    lock(mutex);
        std::vector<Agent> result;
        for (const auto& [rid, agent] : agents) {
            if (agent.state == argState) {
                result.push_back(agent);
            }
        }
        return result;
    }

    void AgentRegistry::clear() {
        // Drops every agent; their registrations are sent again as the NPCs are met.
        std::lock_guard lock(mutex);
        agents.clear();
    }
}
