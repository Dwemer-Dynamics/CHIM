// Set pace. See FollowPace.h. The offer is game-thread work; the action is checked on the API worker and applied
// in one SKSE task, which reads the order again, so a pace never lands on an order that has ended or changed.

#include "features/orders/FollowPace.h"

#include "core/AgentRegistry.h"
#include "features/connection/ServerHandshake.h"
#include "features/orders/CompanionOrders.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <string_view>

namespace chim {
    namespace {
        constexpr std::array<OrderQuest::Pace, 4> PACES = {OrderQuest::Pace::WALK, OrderQuest::Pace::JOG, OrderQuest::Pace::RUN,
            OrderQuest::Pace::DEFAULT};

        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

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

        void report(const std::optional<ActionReceipt>& argReceipt, ActionReceipts::Outcome argOutcome, const char* argReason) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
            }
        }
    }

    FollowPace& FollowPace::get() {
        static FollowPace instance;
        return instance;
    }

    const char* FollowPace::word(OrderQuest::Pace argPace) {
        switch (argPace) {
            case OrderQuest::Pace::WALK:
                return "walk";
            case OrderQuest::Pace::JOG:
                return "jog";
            case OrderQuest::Pace::RUN:
                return "run";
            default:
                return "default";
        }
    }

    std::optional<OrderQuest::Pace> FollowPace::parse(const std::string& argWord) {
        for (const auto pace : PACES) {
            if (argWord == word(pace)) {
                return pace;
            }
        }
        return std::nullopt;
    }

    bool FollowPace::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        nlohmann::json& argOptions) {
        // Only the managed listener of this line, while it holds a CHIM follow order. The current pace is left out.
        argOptions = nlohmann::json::array();
        if (argChainId.empty() || argConnection == 0 || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) ||
            argActor.IsPlayerRef() || argActor.IsDead() || argActor.IsDisabled() || argActor.IsDeleted()) {
            return false;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle)) {
            return false;
        }
        const auto current = CompanionOrders::get().followPace(argActor);
        if (!current) {
            return false;
        }
        std::vector<OrderQuest::Pace> paces;
        for (const auto pace : PACES) {
            if (pace != *current) {
                paces.push_back(pace);
                argOptions.push_back(word(pace));
            }
        }
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, rid, argActor.GetFormID(), handle, agent->characterId, argConnection, std::move(paces), std::nullopt};
        spdlog::info("set_pace_offered chain_id={} npc={:08X} current={}", argChainId, argActor.GetFormID(), word(*current));
        return true;
    }

    void FollowPace::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A line that did not carry the flag drops the previous offer, so a late action cannot use it.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
    }

    void FollowPace::withdrawOffer(const std::string& argChainId) {
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void FollowPace::clear() {
        std::lock_guard lock(mutex);
        capturedOffer.reset();
        activeChain.clear();
        activeConnection.reset();
    }

    void FollowPace::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // result.set_pace is exactly {pace}, and that pace has to be one this line offered.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto field = result.find(RESULT_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().setPaceGeneration();
        const bool shaped = field != result.end() && field->is_object() && field->size() == 1 && field->contains("pace");
        const auto pace = shaped ? parse(text(*field, "pace")) : std::nullopt;
        if (requestId.empty() || chainId.empty() || !actorId || !characterId || *characterId <= 0 || !pace) {
            spdlog::info("set_pace_rejected message_id={} reason=binding_mismatch", argMessageId);
            report(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        std::optional<Offer> accepted;
        bool replay = false;
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (!capturedOffer->acceptedMessageId && capturedOffer->ownerRid == owner && capturedOffer->actorId == *actorId &&
                capturedOffer->characterId == *characterId &&
                std::find(capturedOffer->paces.begin(), capturedOffer->paces.end(), *pace) != capturedOffer->paces.end()) {
                capturedOffer->acceptedMessageId = argMessageId;
                accepted = *capturedOffer;
            }
        }
        if (replay) {
            spdlog::info("set_pace_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("set_pace_rejected message_id={} reason=superseded", argMessageId);
            report(argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (!accepted) {
            spdlog::info("set_pace_rejected message_id={} reason=binding_mismatch", argMessageId);
            report(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            report(argReceipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        GameTask::add(tasks, [this, argMessageId, offer = std::move(*accepted), chosen = *pace, receipt = std::move(argReceipt)]() mutable {
            apply(argMessageId, offer, chosen, std::move(receipt));
        });
    }

    void FollowPace::apply(std::int64_t argMessageId, const Offer& argOffer, OrderQuest::Pace argPace, std::optional<ActionReceipt> argReceipt) {
        // Game thread. A newer line, a cancel, a lost connection or a load since the action arrived cancels it here.
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = activeChain == argOffer.chainId && activeConnection && *activeConnection == argOffer.connection;
        }
        if (!LoadEpoch::matches(argOffer.session)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return;
        }
        if (!current || ServerHandshake::get().setPaceGeneration() != argOffer.connection) {
            spdlog::info("set_pace_result message_id={} reason=superseded", argMessageId);
            report(argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argOffer.actorId);
        if (!actor || actor->GetHandle().native_handle() != argOffer.nativeHandle || actor->IsDead() || actor->IsDisabled() || actor->IsDeleted()) {
            spdlog::info("set_pace_result message_id={} reason=actors_unavailable", argMessageId);
            report(argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        const char* reason = CompanionOrders::get().setFollowPace(*actor, argPace);
        spdlog::info("set_pace_result message_id={} npc={:08X} pace={} reason={}", argMessageId, argOffer.actorId, word(argPace), reason);
        report(argReceipt, std::string_view(reason) == "pace_set" ? ActionReceipts::Outcome::APPLIED : ActionReceipts::Outcome::REFUSED, reason);
    }
}
