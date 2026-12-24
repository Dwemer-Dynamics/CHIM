// Stores the direct-line spell offer. See CastSpellCapture.h. The nearby scan is FollowActor's.
// Spell.Cast, InterruptCast, and a FormID 0 cast are not used.

#include "features/actions/CastSpellCapture.h"

#include "core/AgentRegistry.h"
#include "features/actions/CastSpellRequest.h"
#include "features/orders/FollowActor.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <utility>

namespace chim {
    static_assert(CastSpellOffer::ACTOR_RANGE == FollowActor::RANGE, "spell targets use the same nearby range as follow");
    static_assert(CastSpellOffer::MAX_ACTOR_TARGETS == FollowActor::MAX_NPC_TARGETS, "the offer keeps the same actor cap as the scan");

    CastSpellCapture& CastSpellCapture::get() {
        // One instance for the process. The stored offer is guarded by mutex. The scan runs on the game thread.
        static CastSpellCapture instance;
        return instance;
    }

    std::optional<nlohmann::json> CastSpellCapture::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argConnection, std::int64_t argGamets, std::int64_t argGametm, const std::vector<CastSpellOffer::Spell>& argSpells,
        bool argSpellsComplete) {
        // The spell rows were already read for this line. This only adds the actors and the binding.
        // A published actor without the handle the scan just took is not sent.
        if (!ActorCondition::onMainThread() || argChainId.empty() || argConnection == 0 || !LoadEpoch::matches(argSession)) {
            return std::nullopt;
        }
        const auto ownerRid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(ownerRid);
        const auto nativeHandle = argActor.GetHandle().native_handle();
        if (ownerRid.empty() || nativeHandle == 0 || !agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 ||
            agent->sessionId != argSession.sessionId || (agent->actorHandle != 0 && agent->actorHandle != nativeHandle)) {
            return std::nullopt;
        }
        std::vector<FollowActor::SceneRow> rows;
        FollowActor::get().sceneRows(argActor, true, rows);
        std::vector<CastSpellOffer::ActorTarget> targets;
        targets.reserve(rows.size());
        for (const auto& row : rows) {
            if (row.formId == 0 || row.formId == argActor.GetFormID() || row.nativeHandle == 0 || row.rid.empty()) {
                continue;
            }
            CastSpellOffer::ActorTarget target;
            target.rid = row.rid;
            target.name = row.name;
            target.player = row.player;
            target.distance = row.distance;
            targets.push_back(std::move(target));
        }
        CastSpellOffer::Session bound;
        bound.ownerRid = ownerRid;
        bound.sessionId = argSession.sessionId;
        bound.playthroughId = argSession.playthroughId;
        bound.chainId = argChainId;
        bound.gamets = argGamets;
        bound.gametm = argGametm;
        auto frozen = CastSpellOffer::build(bound, argSpells, targets, argSpellsComplete);
        if (!frozen || !CastSpellRequest::matchesLine(frozen->wire(), ownerRid, argSession.playthroughId, argSession.sessionId, argChainId,
                            argGamets, argGametm)) {
            return std::nullopt;
        }
        std::vector<HeldTarget> heldTargets;
        heldTargets.reserve(frozen->actors().size());
        for (const auto& published : frozen->actors()) {
            const auto found = std::ranges::find_if(rows, [&](const FollowActor::SceneRow& argRow) {
                return argRow.rid == published.rid && argRow.player == published.player && argRow.nativeHandle != 0 &&
                    argRow.formId != argActor.GetFormID();
            });
            if (found == rows.end()) {
                spdlog::info("cast_spell_offer_dropped reason=target_handle owner_rid={}", ownerRid);
                return std::nullopt;
            }
            HeldTarget held;
            held.formId = found->formId;
            held.nativeHandle = found->nativeHandle;
            held.rid = published.rid;
            held.player = published.player;
            heldTargets.push_back(std::move(held));
        }
        Held held;
        held.session = argSession;
        held.chainId = argChainId;
        held.ownerRid = ownerRid;
        held.actorId = argActor.GetFormID();
        held.nativeHandle = nativeHandle;
        held.characterId = agent->characterId;
        held.connection = argConnection;
        held.gamets = argGamets;
        held.gametm = argGametm;
        held.targets = std::move(heldTargets);
        held.spells.reserve(frozen->spells().size());
        for (const auto& published : frozen->spells()) {
            HeldSpell spell;
            spell.rid = published.rid;
            spell.delivery = published.delivery;
            spell.casting = published.casting;
            held.spells.push_back(std::move(spell));
        }
        auto wire = frozen->wire();
        {
            std::lock_guard lock(mutex);
            captured = std::move(held);
        }
        spdlog::info("cast_spell_offered chain_id={} spells={} targets={}", argChainId, wire["spells"].size(), wire["targets"].size());
        return wire;
    }

    void CastSpellCapture::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A line that did not carry this generation drops the previous offer, so a later action cannot use it.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = captured && argConnection && captured->chainId == argChainId && captured->connection == *argConnection;
        if (!same) {
            captured.reset();
        }
    }

    void CastSpellCapture::withdrawOffer(const std::string& argChainId) {
        // The line never left with this offer, so the stored handles must not outlive it.
        std::lock_guard lock(mutex);
        if (captured && captured->chainId == argChainId) {
            captured.reset();
        }
    }

    CastSpellCapture::ClaimAttempt CastSpellCapture::claim(const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argConnection, std::int64_t argMessageId, const std::string& argOwnerRid, std::int64_t argCharacterId,
        const CastSpellReceipt::Order& argOrder) {
        // The offer, the owner and the published row are one check. A second message cannot take the same line.
        std::lock_guard lock(mutex);
        ClaimAttempt attempt;
        if (claimed && claimed->acceptedMessageId && *claimed->acceptedMessageId == argMessageId) {
            attempt.status = ClaimStatus::Replay;
            return attempt;
        }
        if (claimedLive) {
            // One delivered cast at a time. A second message does not take its handles.
            attempt.status = ClaimStatus::Used;
            return attempt;
        }
        const bool current = captured && argMessageId > 0 && argConnection != 0 && captured->chainId == argChainId &&
            captured->connection == argConnection && captured->session == argSession && activeChain == argChainId && activeConnection &&
            *activeConnection == argConnection;
        if (!current) {
            attempt.status = ClaimStatus::Stale;
            return attempt;
        }
        if (captured->acceptedMessageId && *captured->acceptedMessageId == argMessageId) {
            attempt.status = ClaimStatus::Replay;
            return attempt;
        }
        if (captured->acceptedMessageId) {
            attempt.status = ClaimStatus::Used;
            return attempt;
        }
        if (captured->ownerRid != argOwnerRid || captured->characterId != argCharacterId || argCharacterId <= 0) {
            attempt.status = ClaimStatus::Owner;
            return attempt;
        }
        std::vector<CastSpellReceipt::SpellRow> spells;
        spells.reserve(captured->spells.size());
        for (const auto& spell : captured->spells) {
            spells.push_back({spell.rid, spell.delivery, spell.casting});
        }
        std::vector<CastSpellReceipt::TargetRow> targets;
        targets.reserve(captured->targets.size());
        for (const auto& target : captured->targets) {
            targets.push_back({target.rid});
        }
        const auto matched = CastSpellReceipt::match(argOrder, captured->ownerRid, spells, targets);
        if (matched.match == CastSpellReceipt::Match::Spell) {
            attempt.status = ClaimStatus::Spell;
            return attempt;
        }
        if (matched.match == CastSpellReceipt::Match::Delivery) {
            attempt.status = ClaimStatus::Delivery;
            return attempt;
        }
        if (matched.match != CastSpellReceipt::Match::Ok) {
            attempt.status = ClaimStatus::Target;
            return attempt;
        }
        const auto spellForm = ReferenceResolver::parseRid(argOrder.spellRid);
        if (!spellForm || *spellForm == 0) {
            attempt.status = ClaimStatus::Spell;
            return attempt;
        }
        Claim taken;
        taken.session = captured->session;
        taken.chainId = captured->chainId;
        taken.ownerRid = captured->ownerRid;
        taken.actorId = captured->actorId;
        taken.nativeHandle = captured->nativeHandle;
        taken.characterId = captured->characterId;
        taken.connection = captured->connection;
        taken.spellRid = argOrder.spellRid;
        taken.delivery = matched.delivery;
        taken.spellFormId = *spellForm;
        taken.location = matched.location;
        taken.actorTarget = matched.actorTarget;
        if (matched.targetIndex < 0) {
            taken.targetFormId = captured->actorId;
            taken.targetHandle = captured->nativeHandle;
        } else if (static_cast<std::size_t>(matched.targetIndex) >= captured->targets.size()) {
            attempt.status = ClaimStatus::Target;
            return attempt;
        } else {
            const auto& target = captured->targets[static_cast<std::size_t>(matched.targetIndex)];
            if (target.formId == 0 || target.nativeHandle == 0 || target.rid != argOrder.targetRid) {
                attempt.status = ClaimStatus::Target;
                return attempt;
            }
            taken.targetFormId = target.formId;
            taken.targetHandle = target.nativeHandle;
        }
        // The delivered cast keeps these handles after the next line replaces the offer.
        captured->acceptedMessageId = argMessageId;
        claimed = captured;
        claimedLive = true;
        captured.reset();
        attempt.status = ClaimStatus::Taken;
        attempt.claim = std::move(taken);
        return attempt;
    }

    bool CastSpellCapture::holds(const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        std::int64_t argMessageId, RE::FormID argActorId, std::int64_t argCharacterId) {
        // The game-thread cast still has to be the delivered claim. A later line does not retire it.
        std::lock_guard lock(mutex);
        return claimedLive && claimed && claimed->acceptedMessageId && *claimed->acceptedMessageId == argMessageId &&
            claimed->chainId == argChainId && claimed->connection == argConnection && claimed->session == argSession &&
            claimed->actorId == argActorId && claimed->characterId == argCharacterId;
    }

    void CastSpellCapture::release(std::int64_t argMessageId) {
        // The receipt has been posted or dropped. The message stays a replay until a new claim replaces it.
        std::lock_guard lock(mutex);
        if (claimed && claimed->acceptedMessageId && *claimed->acceptedMessageId == argMessageId) {
            claimedLive = false;
        }
    }

    void CastSpellCapture::clear() {
        // The handles named the world that just ended.
        std::lock_guard lock(mutex);
        captured.reset();
        claimed.reset();
        claimedLive = false;
        activeChain.clear();
        activeConnection.reset();
    }
}
