// Vampire feed: a vampire NPC drinks the blood of one helpless person nearby. A direct player line may offer
// vampire_feed: 1 beside dialogue_actions and action_receipts, while this connection's health answer has
// server.capabilities.vampire_feed as JSON true, always when the managed listener is a vampire to the server
// (reported with npc.add), alive, awake, out of combat, not mounted and not a Vampire Lord.
// There is no wait between feeds: a vampire may feed as often as it likes. The line also sends vampire_feed_targets: the
// living humanoid adults within RANGE that are not the player, as exact {rid, name, state, distance} rows,
// where state is bleeding_out, restrained, unconscious, sleeping, tied (knees-bound idle) or awake. A later
// dialogue.action names one of them with result.vampire_feed = {target_rid}. The game refuses a victim that
// is awake, with target_unavailable.
//
// Nothing is confirmed by the player. The binding is checked on the API worker and both actors again on the
// game thread, then CHIM_Helpers.VampireFeed walks the feeder to the victim and plays the paired vanilla
// feeding idle: VampireFeedingBed(Roll)Left/Right for a sleeper (bedroll when the bed has FurnitureBedRoll),
// Dawnguard's IdleVampireStandingFeedFront for someone bleeding out. The helper heals the feeder and reports
// through CHIM_Functions.notifyVampireFeed. A feed that played is reported as applied (fed) and sent to the
// server as the feeder's npc.action, so nearby NPCs know. The victim survives and no bounty is added.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    class VampireFeed {
    public:
        // Health capability, request flag, dialogue.action name and result field.
        static constexpr auto CAPABILITY = "vampire_feed";
        static constexpr auto ACTION = "vampire_feed";
        static constexpr auto RESULT_FIELD = "vampire_feed";
        // Frozen victims on the request.
        static constexpr auto TARGETS = "vampire_feed_targets";
        // Victims farther than this from the feeder are not listed. The server checks the same number.
        static constexpr float RANGE = 1024.0f;
        // Most victims one line lists, nearest first. The server refuses a longer list.
        static constexpr std::size_t MAX_TARGETS = 16;
        // How long an unanswered offer stays valid.
        static constexpr auto OFFER_LIFETIME = std::chrono::minutes(2);

        static VampireFeed& get();

        // Game thread, for a direct line to a managed NPC. Adds vampire_feed and vampire_feed_targets to argBody
        // when argActor may feed on at least one victim, and keeps the live handles. True when the flag was added.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            nlohmann::json& argBody);

        // Any thread. The direct line moved on. Keeps the captured offer only for argChainId on argConnection.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the request of argChainId was not queued.
        void withdrawOffer(const std::string& argChainId);

        // Any thread: a load, a new game or a disconnect. Drops the offer and a feed not started yet.
        void clear();

        // API worker. result.vampire_feed is exactly {target_rid}. The binding is checked here and again on the game thread.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread, from CHIM_Functions.notifyVampireFeed. argActor is null when the actor changed.
        void onHelperResult(RE::Actor* argActor, const std::string& argToken, const std::string& argReason);

        // Any thread: true when the game reports argActor as a vampire (the Vampire keyword on the actor or its race,
        // or VampireFaction). Sent with npc.add as is_vampire; the server decides the offer from it.
        static bool isVampire(RE::Actor& argActor);

    private:
        // One helpless actor the line listed.
        struct Target {
            RE::FormID formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string rid;
            std::string name;
        };

        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::chrono::steady_clock::time_point expiresAt;
            std::vector<Target> targets;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted feed, from the action until the helper reports.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            RE::FormID actorId = 0;
            std::uint32_t actorHandle = 0;
            Target target;
            std::optional<ActionReceipt> receipt;
            std::string token;
            bool running = false;
        };

        VampireFeed() = default;

        // Game thread: rechecks both actors, picks the idle and starts the helper.
        void start(const std::string& argToken);

        // Any thread: posts or discards the pending feed's receipt once.
        void finish(std::optional<Pending> argPending, ActionReceipts::Outcome argOutcome, const char* argReason);

        // Game thread: true when argActor may feed now, apart from the vampire check, which the server makes.
        static bool canFeed(RE::Actor& argActor);

        // Game thread: "bleeding_out" or "sleeping" when argActor may be fed on now, else empty.
        static std::string victimState(RE::Actor& argActor);

        std::mutex mutex;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> pending;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
    };
}
