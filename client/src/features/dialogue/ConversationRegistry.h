// Live conversations and their current exchanges. No state survives a game session.
#pragma once

#include <atomic>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <set>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct LoadSession;

    class ConversationRegistry {
    public:
        // One group member, kept by its registered handle and registration.
        struct Member {
            RE::FormID      formId = 0;
            RE::ActorHandle handle;
            std::string     rid;
            std::int64_t    characterId = 0;
            std::string     registration;
            std::string     name;
            // Which joining this is: a member removed or dropped and chosen again gets a new one, so a chain
            // that captured the earlier joining never lets it answer again.
            std::uint64_t   joined = 0;
            bool            automatic = false;
            // An explicit crosshair address can reach this member at shout distance.
            float           aimedRange = 0.0f;
        };

        // Only the game thread touches actor handles and membership.
        struct Conversation {
            std::uint64_t            localEpoch = 0;
            std::string              sessionId;
            std::uint64_t            connection = 0;
            RE::FormID               cell = 0;
            std::string              id;
            std::vector<Member>      group;
            std::set<RE::FormID>     excluded;
            RE::ActorHandle          voiceFocus;
            RE::FormID               focusId = 0;
            RE::FormID               addressed = 0;
            std::string              rootChain;
            std::uint64_t            rootJoined = 0;
            std::chrono::steady_clock::time_point reservedUntil{};
        };

        // Game-thread live members. The exchange freezes a fresh copy only for the next reply.
        static const std::vector<Member>& members(std::size_t argChannel);
        static bool enabled();
        static void poll();
        // Open a scoped NPC exchange and retire it when its game-thread membership is no longer valid.
        static bool startBackground(const LoadSession& argSession, const Conversation& argGroup, std::size_t argChannel);
        static bool maintainBackground(const Conversation& argGroup, std::size_t argChannel, bool argEligible);
        // Game thread. Check interior cell or shared exterior worldspace before comparing distances.
        // argOther is the player when null.
        static bool samePlace(RE::Actor& argActor, RE::Actor* argOther = nullptr);
        static bool releaseIdleExchange(const std::string& argConversation);
        static bool currentPlayerTurn(const std::string& argChain);
        static bool ownsConversation(const std::string& argSession, const std::string& argId);

        // The result handler owns the exchange lock and all playback evidence.
        struct Exchange;
    };
}
