// Captures one bounded known-spell offer for the direct line that is about to be sent.
// The offer is built from the spell reading already taken for that line and from the nearby actors
// FollowActor lists. Nothing is cast. A display name is not used to choose a spell or a target.
// claim() hands the stored handles to one direct cast. Rechat and Director scene rosters
// are not captured here. That remains later work.

#pragma once

#include "core/LoadEpoch.h"
#include "features/actions/CastSpellOffer.h"
#include "features/actions/CastSpellReceipt.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // The one stored offer for the latest direct line. It is not saved.
    class CastSpellCapture {
    public:
        // The one capture for the process.
        static CastSpellCapture& get();

        // Game thread. Builds the offer for this listener and remembers the actor handles it published.
        // Nothing is stored when the line, the load, or a published actor handle cannot be kept.
        // argSpells is the reading already taken for listener_spells. argSpellsComplete is that reading's
        // own flag, before the prompt list trims it. The returned object is the offer, or nothing.
        std::optional<nlohmann::json> offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
            std::uint64_t argConnection, std::int64_t argGamets, std::int64_t argGametm, const std::vector<CastSpellOffer::Spell>& argSpells,
            bool argSpellsComplete);

        // Any thread. A direct line that did not keep the offer drops the previous one.
        // An order already absent stays absent. This does not cast and does not change a queued body.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // The request of argChainId was not sent, or its capability changed before it was written.
        void withdrawOffer(const std::string& argChainId);

        // The actor and spell handles one direct line may cast. targetFormId is the caster for self
        // and for a location anchored at the caster. Nothing in this record is a coordinate.
        struct Claim {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::string spellRid;
            std::string delivery;
            RE::FormID spellFormId = 0;
            RE::FormID targetFormId = 0;
            std::uint32_t targetHandle = 0;
            bool location = false;
            bool actorTarget = false;
        };

        // Why claim() did not hand back a cast. Replay is the same message and must not cast again.
        enum class ClaimStatus : std::uint8_t { Taken, Replay, Stale, Used, Owner, Spell, Delivery, Target };

        struct ClaimAttempt {
            ClaimStatus status = ClaimStatus::Stale;
            std::optional<Claim> claim;
        };

        // Any thread. One direct offer can be claimed once. The spell and target have to be rows this
        // offer published. A display name is not compared. This does not cast.
        ClaimAttempt claim(const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            std::int64_t argMessageId, const std::string& argOwnerRid, std::int64_t argCharacterId, const CastSpellReceipt::Order& argOrder);

        // Any thread. True when this delivered claim is still live. A later player line does not clear it.
        // The owner, target handles, load and cast_spell connection are the ones claim() stored.
        bool holds(const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection, std::int64_t argMessageId,
            RE::FormID argActorId, std::int64_t argCharacterId);

        // Any thread. The delivered cast has posted its receipt. A repeat of that message stays a replay.
        // The next direct line can capture its own offer.
        void release(std::int64_t argMessageId);

        // Any thread. Disconnect, load and a new game forget the stored offer and its handles.
        void clear();

    private:
        // One published actor whose live handle was still known when the offer was built.
        struct HeldTarget {
            RE::FormID formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string rid;
            bool player = false;
        };

        // One published spell. The name is not stored, so a later cast cannot fall back to it.
        struct HeldSpell {
            std::string rid;
            std::string delivery;
            std::string casting;
        };

        // The line that carried the offer. The handles belong to that load.
        struct Held {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::int64_t gamets = 0;
            std::int64_t gametm = 0;
            std::vector<HeldTarget> targets;
            std::vector<HeldSpell> spells;
            std::optional<std::int64_t> acceptedMessageId;
        };

        CastSpellCapture() = default;

        std::mutex mutex;
        std::optional<Held> captured;
        // One delivered cast. A new offer replaces captured and leaves this record until release or clear.
        std::optional<Held> claimed;
        bool claimedLive = false;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
    };
}
