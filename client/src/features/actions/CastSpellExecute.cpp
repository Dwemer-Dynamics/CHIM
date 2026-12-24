// Direct-line known-spell cast. See CastSpellExecute.h.
// CHIM_Helpers.CastOwnedSpell calls begin and, only when that returns true, Spell.Cast(caster, target).
// The target is the captured actor. Self and a location anchored at the caster pass the caster.
// No coordinate is built. A display name is not looked up. Concentration, constant-effect and the
// donor's named cast modes are not started. A later line does not cancel a cast already accepted.
// The witness window ends as unknown with dispatch_confirmed. Cancelled and expired are not sent.

#include "features/actions/CastSpellExecute.h"

#include "core/AgentRegistry.h"
#include "features/orders/CompanionOrders.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/EffectList.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/ActorEffects.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing or not a JSON integer.
        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            return found->get<std::int64_t>();
        }

        // The offer word for one engine delivery. Empty when this cast does not name it.
        std::string_view deliveryKey(RE::MagicSystem::Delivery argDelivery) {
            using Delivery = RE::MagicSystem::Delivery;
            switch (argDelivery) {
            case Delivery::kSelf:
                return CastSpellOffer::DELIVERY_SELF;
            case Delivery::kTouch:
                return CastSpellOffer::DELIVERY_TOUCH;
            case Delivery::kAimed:
                return CastSpellOffer::DELIVERY_AIMED;
            case Delivery::kTargetActor:
                return CastSpellOffer::DELIVERY_TARGET_ACTOR;
            case Delivery::kTargetLocation:
                return CastSpellOffer::DELIVERY_TARGET_LOCATION;
            default:
                return {};
            }
        }

        // True when this live spell is still the ordinary fire-and-forget form the offer named.
        // A concentration spell, a constant effect, a power and a mixed effect delivery are not cast.
        bool spellReady(const RE::SpellItem& argSpell, std::string_view argDelivery) {
            if (argSpell.GetSpellType() != RE::MagicSystem::SpellType::kSpell ||
                argSpell.GetCastingType() != RE::MagicSystem::CastingType::kFireAndForget) {
                return false;
            }
            const auto header = deliveryKey(argSpell.GetDelivery());
            if (header.empty() || header != argDelivery || argSpell.effects.empty()) {
                return false;
            }
            for (const auto* effect : argSpell.effects) {
                if (!effect || !effect->baseEffect || deliveryKey(effect->baseEffect->data.delivery) != header) {
                    return false;
                }
            }
            return true;
        }

        // Bleedout, named for the server's closed refusal list. Null otherwise. A caster in combat may cast: spells are
        // a combat action the server can decide before the reply.
        const char* casterBlock(const RE::Actor& argActor) {
            const auto* state = argActor.AsActorState();
            if (state && state->IsBleedingOut()) {
                return CastSpellReceipt::REASON_BLEEDOUT;
            }
            return nullptr;
        }

        // True when the actor is the managed listener this load still has. Combat and bleedout are separate.
        bool casterReady(RE::Actor& argActor, const LoadSession& argSession, std::string_view argOwnerRid, std::int64_t argCharacterId,
            std::uint32_t argHandle) {
            const auto agent = AgentRegistry::get().find(std::string(argOwnerRid));
            const auto* state = argActor.AsActorState();
            return state && state->GetLifeState() == RE::ACTOR_LIFE_STATE::kAlive && !argActor.IsDead() && argActor.Is3DLoaded() &&
                !argActor.IsDisabled() && !argActor.IsDeleted() && argActor.GetHandle().native_handle() == argHandle && agent &&
                agent->state == Agent::State::MANAGED && agent->characterId == argCharacterId && agent->sessionId == argSession.sessionId &&
                (agent->actorHandle == 0 || agent->actorHandle == argHandle);
        }

        // The captured target is still that handle. A rid is not resolved again.
        bool targetReady(RE::Actor* argTarget, RE::FormID argFormId, std::uint32_t argHandle) {
            return argTarget && argTarget->GetFormID() == argFormId && argTarget->GetHandle().native_handle() == argHandle &&
                !argTarget->IsDeleted() && !argTarget->IsDisabled() && argTarget->Is3DLoaded();
        }

        // True when this actor's active-effect list exists and is empty. The shared reader does not
        // return that list, and an empty list means this spell is not already active.
        bool effectListEmpty(RE::Actor* argTarget, RE::FormID argFormId) {
            if (!ActorCondition::onMainThread() || !argTarget || argFormId == 0 || argTarget->GetFormID() != argFormId || argTarget->IsPlayerRef() ||
                argTarget->IsDead() || argTarget->IsDisabled() || argTarget->IsDeleted() || !argTarget->Is3DLoaded() || !argTarget->GetParentCell() ||
                !argTarget->GetActorRuntimeData().currentProcess) {
                return false;
            }
            auto* magicTarget = argTarget->AsMagicTarget();
            const auto list = EffectList::read(magicTarget, 1);
            return list && list->empty();
        }

        // True when the target's effect list names this spell form. A missing or player read is not proof.
        bool effectListed(RE::Actor* argTarget, RE::FormID argFormId, std::uint32_t argHandle, RE::FormID argSpellId) {
            if (!targetReady(argTarget, argFormId, argHandle)) {
                return false;
            }
            const auto reading = ActorEffects::read(argTarget, argFormId);
            if (!reading) {
                return false;
            }
            return std::ranges::any_of(reading->effects, [&](const ActorEffectEntry& argEntry) { return argEntry.sourceId == argSpellId; });
        }
    }

    CastSpellExecute& CastSpellExecute::get() {
        // One instance for the process. The watch is guarded by mutex. The cast runs on the game thread.
        static CastSpellExecute instance;
        return instance;
    }

    CastSpellExecute::EffectBaseline CastSpellExecute::readEffectBaseline(RE::Actor* argTarget, RE::FormID argFormId,
        std::uint32_t argHandle, RE::FormID argSpellId) {
        // Game thread. A pre-existing spell is Present even when the reading is incomplete.
        // A confirmed empty list is absence. A player or a missing list stays ambiguous.
        if (!targetReady(argTarget, argFormId, argHandle)) {
            return EffectBaseline::Ambiguous;
        }
        const auto reading = ActorEffects::read(argTarget, argFormId);
        if (!reading) {
            return effectListEmpty(argTarget, argFormId) ? EffectBaseline::Absent : EffectBaseline::Ambiguous;
        }
        const bool present = std::ranges::any_of(reading->effects, [&](const ActorEffectEntry& argEntry) { return argEntry.sourceId == argSpellId; });
        if (present) {
            return EffectBaseline::Present;
        }
        if (!reading->complete) {
            return EffectBaseline::Ambiguous;
        }
        return EffectBaseline::Absent;
    }

    void CastSpellExecute::finish(Ended argEnded) {
        // A load drops the receipt. Every other outcome is posted once. Applied was chosen by decide().
        // Cancelled and expired are not posted. A delivered message stays delivered.
        if (argEnded.releaseClaim) {
            CastSpellCapture::get().release(argEnded.messageId);
        }
        if (!argEnded.taken || !argEnded.reason) {
            return;
        }
        if (std::string_view(argEnded.reason) == "load") {
            spdlog::info("cast_known_spell_dropped message_id={} reason=load", argEnded.messageId);
            if (argEnded.receipt) {
                ActionReceipts::get().discard(*argEnded.receipt);
            }
            return;
        }
        if (argEnded.outcome == ActionReceipts::Outcome::CANCELLED || argEnded.outcome == ActionReceipts::Outcome::EXPIRED) {
            argEnded.outcome = ActionReceipts::Outcome::FAILED;
            argEnded.reason = CastSpellReceipt::REASON_FAILED;
        }
        const char* outcome = "unknown";
        switch (argEnded.outcome) {
        case ActionReceipts::Outcome::APPLIED:
            outcome = "applied";
            break;
        case ActionReceipts::Outcome::REFUSED:
            outcome = "refused";
            break;
        case ActionReceipts::Outcome::CANCELLED:
            outcome = "cancelled";
            break;
        case ActionReceipts::Outcome::FAILED:
            outcome = "failed";
            break;
        case ActionReceipts::Outcome::UNKNOWN:
        case ActionReceipts::Outcome::EXPIRED:
            outcome = "unknown";
            break;
        }
        spdlog::info("cast_known_spell_settled message_id={} outcome={} reason={}", argEnded.messageId, outcome, argEnded.reason);
        if (argEnded.receipt) {
            ActionReceipts::get().report(*argEnded.receipt, argEnded.outcome, argEnded.reason, {}, argEnded.selection);
        }
    }

    void CastSpellExecute::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // Direct typed and spoken lines only. Rechat and a scene roster are not claimed and are not cast.
        const auto result = argPayload.value("result", nlohmann::json::object());
        if (text(result, "action") != CastSpellReceipt::ACTION) {
            spdlog::info("cast_known_spell_ignored message_id={} reason=other_action", argMessageId);
            return;
        }
        const bool rechat = argPayload.contains("rechat_parent_request_id") || result.contains("rechat_parent_request_id");
        const bool otherOrder = result.contains(CompanionOrders::RESULT_FIELD);
        if (!argReceipt || argReceipt->action != CastSpellReceipt::ACTION) {
            // A missing receipt is not posted. A receipt for another action is left for that action.
            spdlog::info("cast_known_spell_rejected message_id={} reason=receipt_required", argMessageId);
            return;
        }
        const auto selectionNode = result.find(CastSpellReceipt::RESULT_FIELD);
        const auto order = selectionNode != result.end() ? CastSpellReceipt::parse(*selectionNode) : std::nullopt;
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto connection = ServerHandshake::get().castSpellGeneration();
        const bool bound = order && !owner.empty() && owner == argReceipt->ownerRid && characterId && *characterId == argReceipt->characterId &&
            argReceipt->chainId == text(argPayload, "chain_id") && argReceipt->originRequestId == text(argPayload, "origin_request_id") &&
            argReceipt->session == argSession && !argReceipt->originRequestId.empty() && !argReceipt->chainId.empty();
        if (!bound || rechat || otherOrder || !connection) {
            // Without the published selection the server would reject the body, so nothing is posted.
            spdlog::info("cast_known_spell_rejected message_id={} reason={}", argMessageId, order ? CastSpellReceipt::REASON_FAILED : "selection");
            if (order) {
                Ended ended;
                ended.taken = true;
                ended.messageId = argMessageId;
                ended.outcome = ActionReceipts::Outcome::FAILED;
                ended.reason = CastSpellReceipt::REASON_FAILED;
                ended.selection = CastSpellReceipt::selection(*order);
                ended.receipt = std::move(argReceipt);
                finish(std::move(ended));
            }
            return;
        }
        const auto published = CastSpellReceipt::selection(*order);
        const auto attempt = CastSpellCapture::get().claim(argSession, argReceipt->chainId, *connection, argMessageId, owner, *characterId, *order);
        if (attempt.status == CastSpellCapture::ClaimStatus::Replay) {
            spdlog::info("cast_known_spell_replay message_id={}", argMessageId);
            return;
        }
        const char* refusal = nullptr;
        ActionReceipts::Outcome refusalOutcome = ActionReceipts::Outcome::REFUSED;
        switch (attempt.status) {
        case CastSpellCapture::ClaimStatus::Taken:
            break;
        case CastSpellCapture::ClaimStatus::Replay:
            return;
        case CastSpellCapture::ClaimStatus::Stale:
        case CastSpellCapture::ClaimStatus::Used:
        case CastSpellCapture::ClaimStatus::Owner:
            refusal = CastSpellReceipt::REASON_FAILED;
            refusalOutcome = ActionReceipts::Outcome::FAILED;
            break;
        case CastSpellCapture::ClaimStatus::Delivery:
            refusal = CastSpellReceipt::REASON_DELIVERY;
            break;
        case CastSpellCapture::ClaimStatus::Spell:
            refusal = CastSpellReceipt::REASON_UNKNOWN_SPELL;
            break;
        case CastSpellCapture::ClaimStatus::Target:
            refusal = CastSpellReceipt::REASON_UNREACHABLE;
            break;
        }
        if (refusal || !attempt.claim) {
            spdlog::info("cast_known_spell_rejected message_id={} reason={}", argMessageId, refusal ? refusal : CastSpellReceipt::REASON_FAILED);
            Ended ended;
            ended.taken = true;
            ended.messageId = argMessageId;
            ended.outcome = refusalOutcome;
            ended.reason = refusal ? refusal : CastSpellReceipt::REASON_FAILED;
            ended.selection = published;
            ended.receipt = std::move(argReceipt);
            finish(std::move(ended));
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("cast_known_spell_rejected message_id={} reason={}", argMessageId, CastSpellReceipt::REASON_FAILED);
            Ended ended;
            ended.taken = true;
            ended.releaseClaim = true;
            ended.messageId = argMessageId;
            ended.outcome = ActionReceipts::Outcome::FAILED;
            ended.reason = CastSpellReceipt::REASON_FAILED;
            ended.selection = published;
            ended.receipt = std::move(argReceipt);
            finish(std::move(ended));
            return;
        }
        Watch pending;
        pending.messageId = argMessageId;
        pending.session = attempt.claim->session;
        pending.chainId = attempt.claim->chainId;
        pending.ownerRid = attempt.claim->ownerRid;
        pending.actorId = attempt.claim->actorId;
        pending.nativeHandle = attempt.claim->nativeHandle;
        pending.characterId = attempt.claim->characterId;
        pending.connection = attempt.claim->connection;
        pending.spellRid = attempt.claim->spellRid;
        pending.delivery = attempt.claim->delivery;
        pending.spellFormId = attempt.claim->spellFormId;
        pending.targetFormId = attempt.claim->targetFormId;
        pending.targetHandle = attempt.claim->targetHandle;
        pending.location = attempt.claim->location;
        pending.actorTarget = attempt.claim->actorTarget;
        pending.receipt = std::move(argReceipt);
        pending.selection = published;
        pending.until = Clock::now() + OBSERVATION_WINDOW;
        GameTask::add(tasks, [this, pending = std::move(pending)]() mutable {
            // Game thread. The handles are resolved here, before the helper is queued.
            auto stop = [&](ActionReceipts::Outcome argOutcome, const char* argReason) {
                Ended ended;
                ended.taken = true;
                ended.releaseClaim = true;
                ended.messageId = pending.messageId;
                ended.outcome = argOutcome;
                ended.reason = argReason;
                ended.selection = pending.selection;
                ended.receipt = std::move(pending.receipt);
                finish(std::move(ended));
            };
            if (!ActorCondition::onMainThread() || !LoadEpoch::matches(pending.session)) {
                stop(LoadEpoch::matches(pending.session) ? ActionReceipts::Outcome::FAILED : ActionReceipts::Outcome::UNKNOWN,
                    LoadEpoch::matches(pending.session) ? CastSpellReceipt::REASON_FAILED : "load");
                return;
            }
            auto* caster = RE::TESForm::LookupByID<RE::Actor>(pending.actorId);
            auto* target = RE::TESForm::LookupByID<RE::Actor>(pending.targetFormId);
            auto* spell = RE::TESForm::LookupByID<RE::SpellItem>(pending.spellFormId);
            if (!caster || !target) {
                stop(ActionReceipts::Outcome::REFUSED, CastSpellReceipt::REASON_UNREACHABLE);
                return;
            }
            if (const char* block = casterBlock(*caster)) {
                stop(ActionReceipts::Outcome::REFUSED, block);
                return;
            }
            if (!casterReady(*caster, pending.session, pending.ownerRid, pending.characterId, pending.nativeHandle)) {
                stop(ActionReceipts::Outcome::FAILED, CastSpellReceipt::REASON_FAILED);
                return;
            }
            if (!targetReady(target, pending.targetFormId, pending.targetHandle)) {
                stop(ActionReceipts::Outcome::REFUSED, CastSpellReceipt::REASON_UNREACHABLE);
                return;
            }
            if (!spell || !caster->HasSpell(spell)) {
                stop(ActionReceipts::Outcome::REFUSED, CastSpellReceipt::REASON_UNKNOWN_SPELL);
                return;
            }
            if (!spellReady(*spell, pending.delivery)) {
                stop(ActionReceipts::Outcome::REFUSED, CastSpellReceipt::REASON_DELIVERY);
                return;
            }
            pending.token = Uuid::random();
            // begin reads this again when it runs on the game thread. Otherwise this is the reading before Spell.Cast.
            if (pending.actorTarget) {
                pending.effectBaseline = readEffectBaseline(target, pending.targetFormId, pending.targetHandle, pending.spellFormId);
            }
            bool armed = false;
            {
                std::lock_guard lock(mutex);
                const auto generation = ServerHandshake::get().castSpellGeneration();
                const bool still = !watch && generation && *generation == pending.connection &&
                    CastSpellCapture::get().holds(pending.session, pending.chainId, pending.connection, pending.messageId, pending.actorId,
                        pending.characterId);
                if (still) {
                    watch = pending;
                    observing.store(true, std::memory_order_relaxed);
                    armed = true;
                }
            }
            if (!armed) {
                stop(LoadEpoch::matches(pending.session) ? ActionReceipts::Outcome::FAILED : ActionReceipts::Outcome::UNKNOWN,
                    LoadEpoch::matches(pending.session) ? CastSpellReceipt::REASON_FAILED : "load");
                return;
            }
            if (!Papyrus::castOwnedSpell(caster, spell, target, pending.token)) {
                Ended ended;
                {
                    std::lock_guard lock(mutex);
                    if (watch && watch->messageId == pending.messageId && !watch->issued) {
                        ended.taken = true;
                        ended.releaseClaim = true;
                        ended.messageId = watch->messageId;
                        ended.outcome = ActionReceipts::Outcome::FAILED;
                        ended.reason = CastSpellReceipt::REASON_FAILED;
                        ended.selection = watch->selection;
                        ended.receipt = std::move(watch->receipt);
                        watch.reset();
                        observing.store(false, std::memory_order_relaxed);
                    }
                }
                finish(std::move(ended));
            }
        });
    }

    void CastSpellExecute::consider(std::int64_t argMessageId) {
        // Game thread. Location is unknown once Spell.Cast has returned. Self waits for the cast event.
        // An actor effect counts only when begin recorded a qualified absence of this spell.
        if (!ActorCondition::onMainThread() || argMessageId <= 0) {
            return;
        }
        RE::FormID targetId = 0;
        std::uint32_t targetHandle = 0;
        RE::FormID spellId = 0;
        bool readEffect = false;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->messageId != argMessageId || !watch->returned) {
                return;
            }
            if (watch->actorTarget && watch->castSeen && !watch->effectSeen && watch->effectBaseline == EffectBaseline::Absent) {
                targetId = watch->targetFormId;
                targetHandle = watch->targetHandle;
                spellId = watch->spellFormId;
                readEffect = true;
            }
        }
        if (readEffect) {
            auto* target = RE::TESForm::LookupByID<RE::Actor>(targetId);
            if (effectListed(target, targetId, targetHandle, spellId)) {
                std::lock_guard lock(mutex);
                if (watch && watch->messageId == argMessageId && watch->returned && watch->spellFormId == spellId &&
                    watch->effectBaseline == EffectBaseline::Absent) {
                    watch->effectSeen = true;
                }
            }
        }
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->messageId != argMessageId || !watch->returned) {
                return;
            }
            if (!LoadEpoch::matches(watch->session)) {
                ended.taken = true;
                ended.releaseClaim = true;
                ended.messageId = watch->messageId;
                ended.reason = "load";
                ended.selection = watch->selection;
                ended.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            } else {
                CastSpellReceipt::Evidence evidence;
                evidence.dispatched = true;
                evidence.location = watch->location;
                evidence.actorTarget = watch->actorTarget;
                evidence.castSeen = watch->castSeen;
                evidence.effectSeen = watch->effectSeen;
                const auto decision = CastSpellReceipt::decide(evidence);
                const bool witnessed = decision.outcome == ActionReceipts::Outcome::APPLIED || watch->location;
                if (!witnessed) {
                    return;
                }
                ended.taken = true;
                ended.releaseClaim = true;
                ended.messageId = watch->messageId;
                ended.outcome = decision.outcome;
                ended.reason = decision.reason;
                ended.selection = watch->selection;
                ended.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            }
        }
        finish(std::move(ended));
    }

    bool CastSpellExecute::begin(RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget, const std::string& argToken) {
        // One token, one acceptance. The helper's next call is Spell.Cast only when this returns true.
        // The claim, connection, load and FormIDs are checked on any thread. The caster, spell and target are
        // read again only on the game thread.
        if (argToken.empty()) {
            return false;
        }
        // Papyrus registration does not keep this native on the game thread (see EquipGear::begin). The request task
        // read the caster, spell, target and effect baseline on the game thread just before it queued the helper,
        // so off that thread only the state checks and the FormIDs are compared here.
        const bool onMain = ActorCondition::onMainThread();
        Watch armed;
        Ended dropped;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->token != argToken || watch->issued || watch->returned) {
                return false;
            }
            const auto generation = ServerHandshake::get().castSpellGeneration();
            const bool bound = LoadEpoch::matches(watch->session) && generation && *generation == watch->connection &&
                CastSpellCapture::get().holds(watch->session, watch->chainId, watch->connection, watch->messageId, watch->actorId,
                    watch->characterId);
            const bool sameCaster = argCaster && argCaster->GetFormID() == watch->actorId &&
                (!onMain || argCaster->GetHandle().native_handle() == watch->nativeHandle);
            const bool sameSpell = argSpell && argSpell->GetFormID() == watch->spellFormId;
            const bool sameTarget = onMain ? targetReady(argTarget, watch->targetFormId, watch->targetHandle) :
                argTarget && argTarget->GetFormID() == watch->targetFormId;
            if (!bound || !LoadEpoch::matches(watch->session)) {
                // A reconnect or a load stops the cast. A delivered message is not reported as cancelled.
                dropped.taken = true;
                dropped.releaseClaim = true;
                dropped.messageId = watch->messageId;
                dropped.selection = watch->selection;
                dropped.reason = LoadEpoch::matches(watch->session) ? CastSpellReceipt::REASON_FAILED : "load";
                dropped.outcome = dropped.reason == std::string_view("load") ? ActionReceipts::Outcome::UNKNOWN : ActionReceipts::Outcome::FAILED;
                dropped.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            } else if (const char* block = onMain && argCaster ? casterBlock(*argCaster) : nullptr) {
                dropped.taken = true;
                dropped.releaseClaim = true;
                dropped.messageId = watch->messageId;
                dropped.selection = watch->selection;
                dropped.outcome = ActionReceipts::Outcome::REFUSED;
                dropped.reason = block;
                dropped.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            } else if (!sameCaster || !sameTarget || !sameSpell ||
                (onMain && (!casterReady(*argCaster, watch->session, watch->ownerRid, watch->characterId, watch->nativeHandle) ||
                    !spellReady(*argSpell, watch->delivery) || !argCaster->HasSpell(argSpell)))) {
                dropped.taken = true;
                dropped.releaseClaim = true;
                dropped.messageId = watch->messageId;
                dropped.selection = watch->selection;
                dropped.outcome = ActionReceipts::Outcome::REFUSED;
                if (!sameTarget) {
                    dropped.reason = CastSpellReceipt::REASON_UNREACHABLE;
                } else if (!argCaster || !sameSpell || (onMain && !argCaster->HasSpell(argSpell))) {
                    dropped.reason = CastSpellReceipt::REASON_UNKNOWN_SPELL;
                } else if (onMain && !spellReady(*argSpell, watch->delivery)) {
                    dropped.reason = CastSpellReceipt::REASON_DELIVERY;
                } else {
                    dropped.outcome = ActionReceipts::Outcome::FAILED;
                    dropped.reason = CastSpellReceipt::REASON_FAILED;
                }
                dropped.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            } else {
                watch->issued = true;
                watch->until = Clock::now() + OBSERVATION_WINDOW;
                armed = *watch;
            }
        }
        finish(std::move(dropped));
        if (armed.messageId == 0 || armed.token != argToken || !armed.issued) {
            return false;
        }
        // The baseline is taken before Spell.Cast. An effect already present cannot prove this cast.
        // Off the game thread the one the request task read is kept.
        const auto baseline = onMain && armed.actorTarget
            ? readEffectBaseline(argTarget, armed.targetFormId, armed.targetHandle, armed.spellFormId)
            : armed.effectBaseline;
        bool accepted = false;
        {
            std::lock_guard lock(mutex);
            if (watch && watch->messageId == armed.messageId && watch->token == argToken && watch->issued && !watch->returned) {
                watch->effectBaseline = baseline;
                accepted = true;
            }
        }
        if (!accepted) {
            return false;
        }
        if (!onMain) {
            spdlog::info("cast_known_spell_begin_off_game_thread message_id={} checked_by=request", armed.messageId);
        }
        const char* baselineName = "unread";
        if (baseline == EffectBaseline::Absent) {
            baselineName = "absent";
        } else if (baseline == EffectBaseline::Present) {
            baselineName = "present";
        } else if (baseline == EffectBaseline::Ambiguous) {
            baselineName = "ambiguous";
        }
        spdlog::info("cast_known_spell_requested message_id={} npc={:08X} spell={} delivery={} effect_baseline={}", armed.messageId, armed.actorId,
            armed.spellRid, armed.delivery, baselineName);
        return true;
    }

    void CastSpellExecute::note(RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget, const std::string& argToken) {
        // Qualified thread. Spell.Cast has returned. The receipt is still unknown until the exact witness is present.
        // An unqualified call does not read the cast and does not report it applied. A window that has already
        // ended stays unknown with dispatch_confirmed and is not moved forward.
        if (argToken.empty() || !ActorCondition::onMainThread()) {
            if (!argToken.empty()) {
                spdlog::warn("cast_known_spell_note_refused reason=not_game_thread");
            }
            return;
        }
        std::int64_t messageId = 0;
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->token != argToken || !watch->issued || watch->returned) {
                return;
            }
            const bool readable = LoadEpoch::matches(watch->session) && argCaster && argSpell &&
                argCaster->GetFormID() == watch->actorId && argCaster->GetHandle().native_handle() == watch->nativeHandle &&
                argSpell->GetFormID() == watch->spellFormId && targetReady(argTarget, watch->targetFormId, watch->targetHandle);
            if (!readable) {
                ended.taken = true;
                ended.releaseClaim = true;
                ended.messageId = watch->messageId;
                ended.selection = watch->selection;
                ended.reason = LoadEpoch::matches(watch->session) ? CastSpellReceipt::UNKNOWN_REASON : "load";
                ended.outcome = ActionReceipts::Outcome::UNKNOWN;
                ended.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            } else if (Clock::now() > watch->until) {
                // Same ending as the player update once Spell.Cast was issued: unknown, not a new window, and not applied.
                ended.taken = true;
                ended.releaseClaim = true;
                ended.messageId = watch->messageId;
                ended.selection = watch->selection;
                ended.reason = CastSpellReceipt::UNKNOWN_REASON;
                ended.outcome = ActionReceipts::Outcome::UNKNOWN;
                ended.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            } else {
                watch->returned = true;
                watch->until = Clock::now() + OBSERVATION_WINDOW;
                messageId = watch->messageId;
            }
        }
        finish(std::move(ended));
        if (messageId != 0) {
            consider(messageId);
        }
    }

    void CastSpellExecute::onSpellCast(RE::Actor* argCaster, RE::FormID argSpellId) {
        // Game thread. An event before begin, or for another handle or spell, is not this token.
        if (!observing.load(std::memory_order_relaxed) || !ActorCondition::onMainThread() || !argCaster || argSpellId == 0) {
            return;
        }
        std::int64_t messageId = 0;
        {
            std::lock_guard lock(mutex);
            if (!watch || !watch->issued || watch->spellFormId != argSpellId || argCaster->GetFormID() != watch->actorId ||
                argCaster->GetHandle().native_handle() != watch->nativeHandle || !LoadEpoch::matches(watch->session)) {
                return;
            }
            watch->castSeen = true;
            if (watch->returned) {
                messageId = watch->messageId;
            }
        }
        if (messageId != 0) {
            consider(messageId);
        }
    }

    void CastSpellExecute::onPlayerUpdate() {
        // Idle cost is the atomic. The lock is taken only while a cast watch exists.
        if (!observing.load(std::memory_order_relaxed) || !ActorCondition::onMainThread()) {
            return;
        }
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (!watch) {
                observing.store(false, std::memory_order_relaxed);
                return;
            }
            if (Clock::now() <= watch->until && LoadEpoch::matches(watch->session)) {
                if (watch->returned) {
                    ended.messageId = watch->messageId;
                }
            } else {
                // The local witness window ended. The server expires only a message that was not delivered.
                ended.taken = true;
                ended.releaseClaim = true;
                ended.messageId = watch->messageId;
                ended.selection = watch->selection;
                if (!LoadEpoch::matches(watch->session)) {
                    ended.reason = "load";
                    ended.outcome = ActionReceipts::Outcome::UNKNOWN;
                } else if (!watch->issued) {
                    ended.reason = CastSpellReceipt::REASON_FAILED;
                    ended.outcome = ActionReceipts::Outcome::FAILED;
                } else {
                    ended.reason = CastSpellReceipt::UNKNOWN_REASON;
                    ended.outcome = ActionReceipts::Outcome::UNKNOWN;
                }
                ended.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            }
        }
        if (ended.taken) {
            finish(std::move(ended));
            return;
        }
        if (ended.messageId != 0) {
            consider(ended.messageId);
        }
    }

    void CastSpellExecute::onActorLost(RE::FormID argActorId) {
        // The caster or the captured target can no longer show this cast. It is not reported as applied.
        if (!observing.load(std::memory_order_relaxed) || argActorId == 0) {
            return;
        }
        // Bleedout is read outside the lock. A cast already handed to Spell.Cast stays unknown.
        bool issued = false;
        bool matched = false;
        {
            std::lock_guard lock(mutex);
            matched = watch && (watch->actorId == argActorId || watch->targetFormId == argActorId);
            if (matched) {
                issued = watch->issued;
            }
        }
        const auto* actor = matched && !issued ? RE::TESForm::LookupByID<RE::Actor>(argActorId) : nullptr;
        const auto* state = actor ? actor->AsActorState() : nullptr;
        const bool bleeding = state && state->IsBleedingOut();
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (!watch || (watch->actorId != argActorId && watch->targetFormId != argActorId)) {
                return;
            }
            ended.taken = true;
            ended.releaseClaim = true;
            ended.messageId = watch->messageId;
            ended.selection = watch->selection;
            if (watch->issued) {
                ended.reason = CastSpellReceipt::UNKNOWN_REASON;
                ended.outcome = ActionReceipts::Outcome::UNKNOWN;
            } else if (bleeding) {
                ended.reason = CastSpellReceipt::REASON_BLEEDOUT;
                ended.outcome = ActionReceipts::Outcome::REFUSED;
            } else {
                ended.reason = CastSpellReceipt::REASON_FAILED;
                ended.outcome = ActionReceipts::Outcome::FAILED;
            }
            ended.receipt = std::move(watch->receipt);
            watch.reset();
            observing.store(false, std::memory_order_relaxed);
        }
        finish(std::move(ended));
    }

    void CastSpellExecute::clear() {
        // Local only. A cast that was not witnessed is not posted after the load.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (watch) {
                ended.taken = true;
                ended.releaseClaim = true;
                ended.messageId = watch->messageId;
                ended.reason = "load";
                ended.selection = watch->selection;
                ended.receipt = std::move(watch->receipt);
                watch.reset();
            }
            observing.store(false, std::memory_order_relaxed);
        }
        finish(std::move(ended));
    }
}
