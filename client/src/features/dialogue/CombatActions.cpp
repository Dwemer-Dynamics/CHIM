// Combat dialogue actions. See CombatActions.h. The offer reuses FollowActor's nearby scan; the question is
// ConfirmationView::openAction; the game change is one CHIM_Helpers function, which reports back through
// CHIM_Functions.notifyCombatAction.

#include "features/dialogue/CombatActions.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/ConversationManners.h"
#include "features/orders/FollowActor.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"
#include "ui/ConfirmationView.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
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

        // The integer at argObject[argKey], or nothing when it is missing or not an integer.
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

        // A live actor for the handle, or null when it is gone, disabled, deleted or unloaded.
        RE::NiPointer<RE::Actor> liveActor(std::uint32_t argHandle, RE::FormID argFormId) {
            auto actor = RE::Actor::LookupByHandle(argHandle);
            if (!actor || actor->GetFormID() != argFormId || actor->IsDisabled() || actor->IsDeleted() || !actor->Is3DLoaded() ||
                actor->IsDead()) {
                return {};
            }
            return actor;
        }

        // The question shown to the player. Names come from the game, not from the model.
        std::string question(const std::string& argAction, const std::string& argNpc, const std::string& argTarget, bool argTargetIsPlayer) {
            if (argAction == CombatActions::ATTACK) {
                return argNpc + (argTargetIsPlayer ? " wants to attack you." : " wants to attack " + argTarget + ".") +
                       " This starts a real fight and may be a crime. Let it happen?";
            }
            if (argAction == CombatActions::BRAWL) {
                return argNpc + " wants to settle this with a fist fight. Nobody dies and there is no bounty. Accept the brawl?";
            }
            return argNpc + " wants to surrender and stop fighting. Accept the surrender?";
        }

        // The CHIM_Helpers function for an action.
        const char* helperFunction(const std::string& argAction) {
            if (argAction == CombatActions::ATTACK) {
                return "CombatAttack";
            }
            if (argAction == CombatActions::BRAWL) {
                return "CombatBrawl";
            }
            return "CombatSurrender";
        }

        // The reason the helper reports when it applied an action.
        const char* appliedReason(const std::string& argAction) {
            if (argAction == CombatActions::ATTACK) {
                return "combat_started";
            }
            if (argAction == CombatActions::BRAWL) {
                return "brawl_started";
            }
            return "surrendered";
        }
    }

    CombatActions& CombatActions::get() {
        static CombatActions instance;
        return instance;
    }

    bool CombatActions::isCombat(const std::string& argAction) {
        return argAction == ATTACK || argAction == BRAWL || argAction == SURRENDER;
    }

    bool CombatActions::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        nlohmann::json& argBody) {
        // The game decides what is on offer. A child, a dead actor or an unmanaged one gets none of these.
        if (argChainId.empty() || argConnection == 0 || !ActorCondition::onMainThread() || argActor.IsDead() || argActor.IsChild()) {
            return false;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != argActor.GetHandle().native_handle())) {
            return false;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || player->IsDead()) {
            return false;
        }
        std::vector<FollowActor::SceneRow> rows;
        FollowActor::get().sceneRows(argActor, true, rows);
        std::vector<Target> targets;
        nlohmann::json exposure = nlohmann::json::array();
        bool playerNear = false;
        for (const auto& row : rows) {
            auto actor = liveActor(row.nativeHandle, row.formId);
            if (!actor || row.formId == argActor.GetFormID() || (!row.player && actor->IsChild())) {
                continue;
            }
            playerNear = playerNear || row.player;
            exposure.push_back({{"rid", row.rid}, {"name", row.name}, {"player", row.player}, {"distance", std::round(row.distance * 100.0f) / 100.0f}});
            targets.push_back(Target{row.formId, row.nativeHandle, row.rid, row.name, row.player});
        }
        // A hostile actor past the follow range can still be attacked (log 16677: a wolf 2824 units away).
        // The server takes at most FollowActor::MAX_NPC_TARGETS rows, so the far ones fill what is left.
        std::vector<FollowActor::SceneRow> hostiles;
        const auto room = rows.size() < FollowActor::MAX_NPC_TARGETS ? FollowActor::MAX_NPC_TARGETS - rows.size() : 0;
        FollowActor::get().hostileRows(argActor, HOSTILE_RANGE, room, hostiles);
        for (const auto& row : hostiles) {
            if (exposure.size() >= FollowActor::MAX_NPC_TARGETS) {
                break;
            }
            auto actor = liveActor(row.nativeHandle, row.formId);
            if (!actor) {
                continue;
            }
            exposure.push_back({{"rid", row.rid}, {"name", row.name}, {"player", false}, {"distance", std::round(row.distance * 100.0f) / 100.0f}});
            targets.push_back(Target{row.formId, row.nativeHandle, row.rid, row.name, false});
        }
        const bool fighting = argActor.IsInCombat();
        std::vector<std::string> actions;
        if (!targets.empty()) {
            actions.emplace_back(ATTACK);
        }
        if (playerNear && !fighting && !player->IsInCombat()) {
            actions.emplace_back(BRAWL);
        }
        if (fighting) {
            actions.emplace_back(SURRENDER);
        }
        if (actions.empty()) {
            return false;
        }
        for (const auto& action : actions) {
            argBody[action] = 1;
        }
        if (std::ranges::find(actions, std::string(ATTACK)) != actions.end()) {
            argBody[TARGETS] = std::move(exposure);
        } else {
            targets.clear();
        }
        std::lock_guard lock(mutex);
        const Target playerRow{player->GetFormID(), player->GetHandle().native_handle(), ReferenceResolver::toRid(player->GetFormID()), "you", true};
        capturedOffer = Offer{argSession, argChainId, rid, argActor.GetFormID(), argActor.GetHandle().native_handle(), agent->characterId, argConnection,
            std::chrono::steady_clock::now() + OFFER_LIFETIME, actions, std::move(targets), playerRow, std::nullopt};
        spdlog::info("combat_actions_offered chain_id={} actions={} targets={}", argChainId, actions.size(), capturedOffer->targets.size());
        return true;
    }

    void CombatActions::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
    }

    void CombatActions::cancelOtherLines(const std::string& argChainId, const char* argReason) {
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            // A helper already running is not stopped here; its own loop restores what it changed.
            if (pending && !pending->running && pending->chainId != argChainId) {
                ended = std::move(pending);
                pending.reset();
            }
        }
        if (ended) {
            spdlog::info("combat_action_cancelled message_id={} action={} reason={}", ended->messageId, ended->action, argReason);
            finish(std::move(ended), ActionReceipts::Outcome::CANCELLED, argReason);
        }
    }

    void CombatActions::withdrawOffer(const std::string& argChainId) {
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void CombatActions::clear() {
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            if (pending && !pending->running) {
                ended = std::move(pending);
            }
            pending.reset();
        }
        if (ended && ended->receipt) {
            // The load ended the world the question belonged to. Nothing is posted.
            ActionReceipts::get().discard(*ended->receipt);
        }
        if (ended && ended->asking && ActorCondition::onMainThread()) {
            ConfirmationView::close(ended->uiToken, ConfirmationView::Kind::ACTION);
        }
    }

    void CombatActions::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto action = text(result, "action");
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().combatActionsGeneration();
        const auto field = isCombat(action) ? result.find(action) : result.end();
        const bool shaped = field != result.end() && field->is_object() && field->size() == 1 && field->contains("target_rid");
        const auto targetRid = shaped ? text(*field, "target_rid") : std::string();
        const auto refuse = [&](ActionReceipts::Outcome argOutcome, const char* argReason) {
            spdlog::info("combat_action_rejected message_id={} action={} reason={}", argMessageId, action, argReason);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
            }
        };
        if (!argReceipt) {
            // Every combat action is confirmed and reported. An unmarked message cannot be, so it does nothing.
            spdlog::info("combat_action_rejected message_id={} action={} reason=receipt_required", argMessageId, action);
            return;
        }
        if (requestId.empty() || chainId.empty() || !actorId || !characterId || *characterId <= 0 || targetRid.empty() || !isCombat(action)) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        Pending accepted;
        bool superseded = false;
        bool mismatch = false;
        bool busy = false;
        bool replay = false;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                       capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession ||
                       std::chrono::steady_clock::now() >= capturedOffer->expiresAt) {
                superseded = true;
            } else if (pending) {
                busy = true;
            } else {
                const auto offered = std::ranges::find(capturedOffer->actions, action) != capturedOffer->actions.end();
                const Target* target = nullptr;
                if (action == ATTACK) {
                    const auto found = std::ranges::find_if(capturedOffer->targets, [&](const Target& argRow) { return argRow.rid == targetRid; });
                    target = found != capturedOffer->targets.end() ? &*found : nullptr;
                }
                if (capturedOffer->acceptedMessageId || !offered || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                    capturedOffer->characterId != *characterId || (action == ATTACK && (!target || target->formId == capturedOffer->actorId)) ||
                    (action != ATTACK && targetRid != capturedOffer->player.rid)) {
                    mismatch = true;
                } else {
                    capturedOffer->acceptedMessageId = argMessageId;
                    accepted.messageId = argMessageId;
                    accepted.session = capturedOffer->session;
                    accepted.chainId = chainId;
                    accepted.action = action;
                    accepted.actorId = capturedOffer->actorId;
                    accepted.actorHandle = capturedOffer->nativeHandle;
                    accepted.target = target ? *target : capturedOffer->player;
                    accepted.receipt = std::move(argReceipt);
                    accepted.uiToken = ++nextUiToken;
                    accepted.helperToken = Uuid::random();
                    accepted.answerBy = std::chrono::steady_clock::now() + ANSWER_LIFETIME;
                    pending = accepted;
                }
            }
        }
        if (replay) {
            spdlog::info("combat_action_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            refuse(ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (busy) {
            refuse(ActionReceipts::Outcome::REFUSED, "busy");
            return;
        }
        if (mismatch) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        const auto token = accepted.uiToken;
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            std::optional<Pending> ended;
            {
                std::lock_guard lock(mutex);
                ended = std::move(pending);
                pending.reset();
            }
            finish(std::move(ended), ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        // An attack or surrender the server decided before the reply runs now; anything else asks the player first.
        const auto direct = argPayload.find(DIRECT);
        if (direct != argPayload.end() && direct->is_number_integer() && direct->get<int>() == 1 && (action == ATTACK || action == SURRENDER)) {
            GameTask::add(tasks, [token]() { CombatActions::get().run(token); });
            return;
        }
        GameTask::add(tasks, [token]() { CombatActions::get().present(token); });
    }

    void CombatActions::present(std::uint64_t argUiToken) {
        Pending copy;
        {
            std::lock_guard lock(mutex);
            if (!pending || pending->uiToken != argUiToken || pending->asking || pending->running) {
                return;
            }
            copy = *pending;
        }
        const auto takeAndFinish = [this, argUiToken](ActionReceipts::Outcome argOutcome, const char* argReason) {
            std::optional<Pending> ended;
            {
                std::lock_guard lock(mutex);
                if (pending && pending->uiToken == argUiToken) {
                    ended = std::move(pending);
                    pending.reset();
                }
            }
            finish(std::move(ended), argOutcome, argReason);
        };
        if (!LoadEpoch::matches(copy.session)) {
            takeAndFinish(ActionReceipts::Outcome::CANCELLED, "load");
            return;
        }
        auto actor = liveActor(copy.actorHandle, copy.actorId);
        auto target = liveActor(copy.target.nativeHandle, copy.target.formId);
        if (!actor || !target) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        if (copy.action == BRAWL && (actor->IsInCombat() || target->IsInCombat())) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, "already_in_combat");
            return;
        }
        if (copy.action == SURRENDER && !actor->IsInCombat()) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, "not_in_combat");
            return;
        }
        auto npcName = std::string(actor->GetDisplayFullName() ? actor->GetDisplayFullName() : "");
        if (npcName.empty()) {
            npcName = "The NPC";
        }
        const auto message = question(copy.action, npcName, copy.target.name, copy.target.player);
        if (!ConfirmationView::openAction(argUiToken, copy.session.localEpoch, message, &CombatActions::onAnswer)) {
            // No dialog means no confirmation, so nothing happens.
            takeAndFinish(ActionReceipts::Outcome::FAILED, "confirmation_unavailable");
            return;
        }
        bool orphaned = false;
        {
            std::lock_guard lock(mutex);
            if (pending && pending->uiToken == argUiToken) {
                pending->asking = true;
                pending->answerBy = std::chrono::steady_clock::now() + ANSWER_LIFETIME;
            } else {
                orphaned = true;
            }
        }
        if (orphaned) {
            // The action was cancelled while the dialog opened. Its receipt was already reported.
            ConfirmationView::close(argUiToken, ConfirmationView::Kind::ACTION);
            return;
        }
        spdlog::info("combat_action_asking message_id={} action={}", copy.messageId, copy.action);
    }

    void CombatActions::onPlayerUpdate() {
        std::optional<Pending> ended;
        const char* reason = nullptr;
        {
            std::lock_guard lock(mutex);
            if (!pending || !pending->asking || pending->running) {
                return;
            }
            if (std::chrono::steady_clock::now() >= pending->answerBy) {
                reason = "expired";
            } else if (!ConfirmationView::isAnswerable(pending->uiToken, ConfirmationView::Kind::ACTION)) {
                reason = "dismissed";
            }
            if (reason) {
                ended = std::move(pending);
                pending.reset();
            }
        }
        if (ended) {
            const auto outcome = std::string_view(reason) == "expired" ? ActionReceipts::Outcome::EXPIRED : ActionReceipts::Outcome::CANCELLED;
            finish(std::move(ended), outcome, reason);
        }
    }

    void CombatActions::onAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
        auto& self = get();
        std::optional<Pending> ended;
        {
            std::lock_guard lock(self.mutex);
            if (!self.pending || self.pending->uiToken != argToken || !self.pending->asking || self.pending->session.localEpoch != argEpoch) {
                return;
            }
            self.pending->asking = false;
            if (!argAccepted) {
                ended = std::move(self.pending);
                self.pending.reset();
            }
        }
        if (ended) {
            // Hard cancel: a cancelled receipt only. No reply is requested.
            spdlog::info("combat_action_declined message_id={} action={}", ended->messageId, ended->action);
            self.finish(std::move(ended), ActionReceipts::Outcome::CANCELLED, "player_declined");
            return;
        }
        self.run(argToken);
    }

    void CombatActions::run(std::uint64_t argUiToken) {
        Pending copy;
        {
            std::lock_guard lock(mutex);
            if (!pending || pending->uiToken != argUiToken || pending->running) {
                return;
            }
            copy = *pending;
        }
        const auto takeAndFinish = [this, argUiToken](ActionReceipts::Outcome argOutcome, const char* argReason) {
            std::optional<Pending> ended;
            {
                std::lock_guard lock(mutex);
                if (pending && pending->uiToken == argUiToken) {
                    ended = std::move(pending);
                    pending.reset();
                }
            }
            finish(std::move(ended), argOutcome, argReason);
        };
        auto actor = liveActor(copy.actorHandle, copy.actorId);
        auto target = liveActor(copy.target.nativeHandle, copy.target.formId);
        if (!LoadEpoch::matches(copy.session) || !actor || !target) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        if ((copy.action == BRAWL && (actor->IsInCombat() || target->IsInCombat())) || (copy.action == SURRENDER && !actor->IsInCombat())) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, copy.action == BRAWL ? "already_in_combat" : "not_in_combat");
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (!pending || pending->uiToken != argUiToken) {
                return;
            }
            pending->running = true;
        }
        if (copy.action != SURRENDER) {
            // The conversation hold keeps the NPC standing with an offset on the player; a fight must not start under it.
            ConversationManners::releaseHoldOn(copy.actorId, "combat_action");
        }
        if (!Papyrus::combatAction(helperFunction(copy.action), actor.get(), target.get(), copy.helperToken)) {
            takeAndFinish(ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        spdlog::info("combat_action_confirmed message_id={} action={} target={}", copy.messageId, copy.action, copy.target.rid);
    }

    void CombatActions::onHelperResult(RE::Actor* argActor, const std::string& argToken, const std::string& argReason) {
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            if (!pending || !pending->running || pending->helperToken != argToken) {
                // A brawl or surrender reports its end after the receipt; that is only logged.
                spdlog::info("combat_action_helper token={} reason={}", argToken, argReason);
                return;
            }
            ended = std::move(pending);
            pending.reset();
        }
        if (!argActor) {
            finish(std::move(ended), ActionReceipts::Outcome::UNKNOWN, "actor_lost");
            return;
        }
        if (argReason == appliedReason(ended->action)) {
            finish(std::move(ended), ActionReceipts::Outcome::APPLIED, appliedReason(ended->action));
            return;
        }
        if (argReason == "actors_unavailable") {
            finish(std::move(ended), ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        finish(std::move(ended), ActionReceipts::Outcome::UNKNOWN, "not_observed");
    }

    void CombatActions::finish(std::optional<Pending> argPending, ActionReceipts::Outcome argOutcome, const char* argReason) {
        if (!argPending) {
            return;
        }
        if (argPending->asking && ActorCondition::onMainThread()) {
            ConfirmationView::close(argPending->uiToken, ConfirmationView::Kind::ACTION);
        } else if (argPending->asking) {
            const auto token = argPending->uiToken;
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [token]() { ConfirmationView::close(token, ConfirmationView::Kind::ACTION); });
            }
        }
        spdlog::info("combat_action_finished message_id={} action={} reason={}", argPending->messageId, argPending->action, argReason);
        if (!argPending->receipt) {
            return;
        }
        if (ActionReceipts::get().current(*argPending->receipt) && LoadEpoch::matches(argPending->session)) {
            ActionReceipts::get().report(*argPending->receipt, argOutcome, argReason);
        } else {
            ActionReceipts::get().discard(*argPending->receipt);
        }
    }
}
