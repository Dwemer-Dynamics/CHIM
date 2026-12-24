// Binds each scene action to the actor and line it followed. Actions that advertise a handshake
// capability keep that generation. Direct-line offers stay untouched.

#include "features/dialogue/DirectorSceneActions.h"
#include "skyrim/GameTask.h"

#include "features/connection/ServerHandshake.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/dialogue/ComeCloser.h"
#include "features/dialogue/DialogueActions.h"
#include "features/dialogue/OpenInventory.h"
#include "features/dialogue/SheatheWeapon.h"
#include "features/dialogue/Toast.h"
#include "features/dialogue/Training.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "features/orders/CompanionOrders.h"
#include "features/trading/RoomRental.h"
#include "features/orders/FollowActor.h"
#include "features/orders/SeatOrder.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <atomic>
#include <functional>
#include <future>
#include <utility>

namespace chim {
    std::mutex DirectorSceneActions::mutex;
    std::vector<DirectorSceneActions::Armed> DirectorSceneActions::armed;
    std::vector<DirectorSceneActions::SceneTicket> DirectorSceneActions::tickets;

    namespace {
        constexpr auto GAME_THREAD_TIMEOUT = std::chrono::seconds(3);

        // Runs argWork on the game thread. False on timeout or when the task cannot be queued.
        bool onGameThread(const std::function<bool()>& argWork) {
            if (ActorCondition::onMainThread()) {
                return argWork();
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return false;
            }
            auto done = std::make_shared<std::promise<bool>>();
            auto claimed = std::make_shared<std::atomic_bool>(false);
            auto future = done->get_future();
            try {
                GameTask::add(tasks, [done, claimed, argWork]() {
                    if (claimed->exchange(true)) {
                        return;
                    }
                    bool passed = false;
                    try {
                        passed = ActorCondition::onMainThread() && argWork();
                    } catch (const std::exception& argError) {
                        spdlog::error("director_scene_action_failed error={}", argError.what());
                    }
                    try {
                        done->set_value(passed);
                    } catch (const std::future_error&) {
                    }
                });
            } catch (const std::exception& argError) {
                spdlog::error("director_scene_action_failed error={}", argError.what());
                return false;
            }
            if (future.wait_for(GAME_THREAD_TIMEOUT) != std::future_status::ready) {
                // Cancel work still in the queue. An executor that already started must settle
                // before playback advances to the next line.
                if (!claimed->exchange(true)) {
                    return false;
                }
            }
            return future.get();
        }

        // A string field of an object, or empty when it is missing or not a string.
        std::string textOf(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The actor frozen for this scene action, still carrying the captured handle.
        RE::Actor* liveTarget(const DirectorSceneRequest::FrozenTarget& argTarget) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argTarget.formId);
            if (!actor || actor->GetFormID() != argTarget.formId || actor->GetHandle().native_handle() != argTarget.nativeHandle ||
                ReferenceResolver::toRid(argTarget.formId) != argTarget.rid) {
                return nullptr;
            }
            return actor;
        }

        // Game thread. The executor that owns argAction, after its own eligibility check.
        // follow_actor and inspect must still name a target frozen for this actor.
        // An action that captured an offer generation passes that stored generation to its executor.
        bool run(const DirectorSceneActions::SceneTicket& argTicket, std::int64_t argMessageId, RE::Actor& argActor, const nlohmann::json& argPayload) {
            const auto& action = argTicket.action;
            const auto refuse = [&](const char* argReason) {
                if (const auto receipt = ActionReceipts::prepare(argMessageId, argPayload, argTicket.session)) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, argReason);
                }
                return false;
            };
            const auto result = argPayload.value("result", nlohmann::json::object());
            if (action == FollowActor::ACTION || action == "inspect") {
                const auto field = result.find(action);
                const bool follow = action == FollowActor::ACTION;
                if (field == result.end() || !field->is_object()) {
                    return refuse("binding_mismatch");
                }
                const auto targetRid = textOf(*field, "target_rid");
                const auto targetName = follow ? std::string() : textOf(*field, "target_name");
                const auto frozen = DirectorSceneRequest::frozenTarget(argTicket.chainId, argActor.GetFormID(), action, targetRid, targetName);
                auto* target = frozen ? liveTarget(*frozen) : nullptr;
                if (!frozen || !target || (follow && frozen->followConnection == 0)) {
                    return refuse("actors_unavailable");
                }
                auto receipt = ActionReceipts::prepare(argMessageId, argPayload, argTicket.session);
                if (follow) {
                    return CompanionOrders::get().runSceneFollow(argActor, argTicket.session, argTicket.chainId, argTicket.sceneId, argTicket.lineIndex,
                        argTicket.connection, frozen->followConnection, *target, frozen->player, std::move(receipt));
                }
                return DialogueActions::get().runSceneInspect(argTicket.session, argTicket.chainId, argTicket.sceneId, argTicket.lineIndex, argActor,
                    argTicket.characterId, argTicket.connection, argMessageId, targetRid, targetName, target->GetFormID(), frozen->nativeHandle,
                    std::move(receipt));
            }
            if (action == "follow_player" || action == "wait_here" || action == "end_order" || action == "take_seat") {
                return CompanionOrders::get().runScene(argActor, argTicket.session, argTicket.chainId, argTicket.sceneId, argTicket.lineIndex,
                    action, ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == CompanionOrders::SLEEP_ACTION) {
                // The generic receipt gate. An unmarked or mismatched sleep message is not queued.
                auto receipt = ActionReceipts::prepare(argMessageId, argPayload, argTicket.session);
                const auto order = result.find(CompanionOrders::RESULT_FIELD);
                const bool orderObject = order != result.end() && order->is_object();
                bool characterMatches = false;
                if (orderObject) {
                    const auto character = order->find("character_id");
                    characterMatches = character != order->end() && character->is_number_integer() &&
                        character->get<std::int64_t>() == argTicket.characterId;
                }
                const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
                const bool marked = receipt && receipt->action == CompanionOrders::SLEEP_ACTION && receipt->chainId == argTicket.chainId &&
                    receipt->ownerRid == owner && receipt->characterId == argTicket.characterId && orderObject && characterMatches &&
                    textOf(*order, "verb") == "sleep" && textOf(*order, "chain_id") == argTicket.chainId && textOf(*order, "owner_rid") == owner &&
                    textOf(result, "action") == CompanionOrders::SLEEP_ACTION && textOf(result, "owner_rid") == owner;
                if (!marked) {
                    if (receipt) {
                        ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED,
                            receipt->action == CompanionOrders::SLEEP_ACTION ? "binding_mismatch" : "receipt_required");
                    }
                    return false;
                }
                return CompanionOrders::get().runSceneSleep(argActor, argTicket.session, argTicket.chainId, argTicket.sceneId, argTicket.lineIndex,
                    argTicket.connection, argTicket.offerGeneration, std::move(receipt));
            }
            const auto offered = argTicket.offerGeneration;
            if (action == DialogueActions::SURROUNDINGS_ACTION) {
                return DialogueActions::get().runSceneSurroundings(argTicket.session, argTicket.chainId, argActor, argTicket.characterId, offered,
                    argMessageId, ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == DialogueActions::CHECK_INVENTORY_ACTION) {
                return DialogueActions::get().runSceneInventory(argTicket.session, argTicket.chainId, argActor, argTicket.characterId, offered,
                    argMessageId, ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == SheatheWeapon::ACTION) {
                return SheatheWeapon::get().runScene(argActor, argTicket.session, argTicket.chainId, offered, argMessageId,
                    ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == ComeCloser::ACTION) {
                return ComeCloser::get().runScene(argActor, argTicket.session, argTicket.chainId, offered, argMessageId,
                    ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == Toast::ACTION) {
                return Toast::get().runScene(argActor, argTicket.session, argTicket.chainId, offered, argMessageId);
            }
            if (action == OpenInventory::OPEN_ACTION) {
                return OpenInventory::get().runScene(argActor, argTicket.session, argTicket.chainId, offered, argMessageId, false,
                    ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == OpenInventory::GIFT_ACTION) {
                return OpenInventory::get().runScene(argActor, argTicket.session, argTicket.chainId, offered, argMessageId, true,
                    ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == Training::ACTION) {
                return Training::get().runScene(argActor, argTicket.session, argTicket.chainId, offered, argMessageId,
                    ActionReceipts::prepare(argMessageId, argPayload, argTicket.session));
            }
            if (action == RoomRental::ACTION) {
                if (RoomRental::get().admitScene(argActor, argTicket.session, argTicket.chainId, argTicket.connection, argMessageId, argTicket.costGold,
                        argPayload, ActionReceipts::prepare(argMessageId, argPayload, argTicket.session))) {
                    return true;
                }
                return refuse("binding_mismatch");
            }
            spdlog::info("director_scene_action_refused action={} reason=unsupported", action);
            return refuse("binding_mismatch");
        }
    }

    bool DirectorSceneActions::requiresOfferGeneration(const std::string& argAction) {
        // These executors reject a value that is not the capability generation captured with the offer.
        return argAction == DialogueActions::SURROUNDINGS_ACTION || argAction == DialogueActions::CHECK_INVENTORY_ACTION ||
            argAction == SheatheWeapon::ACTION || argAction == ComeCloser::ACTION || argAction == Toast::ACTION ||
            argAction == OpenInventory::OPEN_ACTION || argAction == OpenInventory::GIFT_ACTION || argAction == Training::ACTION ||
            argAction == CompanionOrders::SLEEP_ACTION;
    }

    nlohmann::json DirectorSceneActions::offersFor(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
        std::vector<std::string>& argActions, std::unordered_map<std::string, std::uint64_t>& argOfferGenerations) {
        // Flags are the same integers a direct line sends. Nothing here records that line's offer.
        // The generation read for an advertised action is kept for dispatch.
        argActions.clear();
        argOfferGenerations.clear();
        nlohmann::json offers = nlohmann::json::object();
        if (CompanionOrders::get().sceneEligible(argActor, argSession)) {
            offers[CompanionOrders::CAPABILITY] = 1;
            argActions.emplace_back("follow_player");
            argActions.emplace_back("wait_here");
            argActions.emplace_back("end_order");
            if (CompanionOrders::get().supportsSit() && SeatOrder::canStart(argActor)) {
                offers[CompanionOrders::SEAT_CAPABILITY] = 1;
                argActions.emplace_back("take_seat");
            }
            // Sleep rides the companion offer. Scene sleep, ordinary sleep and receipts must be the
            // same live generation. A server without scene sleep keeps the other offers on this actor.
            const auto receiptGeneration = ServerHandshake::get().actionReceiptsGeneration();
            const auto sleepGeneration = ServerHandshake::get().sleepOrdersGeneration();
            const auto sceneSleepGeneration = ServerHandshake::get().directorSceneSleepGeneration();
            if (receiptGeneration && sleepGeneration && sceneSleepGeneration && *receiptGeneration == *sleepGeneration &&
                *sceneSleepGeneration == *sleepGeneration && CompanionOrders::get().canOfferSleep(argActor)) {
                offers[CompanionOrders::SLEEP_CAPABILITY] = 1;
                offers[ActionReceipts::CAPABILITY] = 1;
                argActions.emplace_back(CompanionOrders::SLEEP_ACTION);
                argOfferGenerations.emplace(CompanionOrders::SLEEP_ACTION, *sleepGeneration);
            }
        }
        if (const auto generation = ServerHandshake::get().inspectSurroundingsGeneration()) {
            offers[DialogueActions::SURROUNDINGS_ACTION] = 1;
            argActions.emplace_back(DialogueActions::SURROUNDINGS_ACTION);
            argOfferGenerations.emplace(DialogueActions::SURROUNDINGS_ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().checkInventoryGeneration()) {
            offers[DialogueActions::CHECK_INVENTORY_ACTION] = 1;
            argActions.emplace_back(DialogueActions::CHECK_INVENTORY_ACTION);
            argOfferGenerations.emplace(DialogueActions::CHECK_INVENTORY_ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().sheatheWeaponGeneration();
            generation && SheatheWeapon::get().sceneEligible(argActor, argSession)) {
            offers[SheatheWeapon::CAPABILITY] = 1;
            argActions.emplace_back(SheatheWeapon::ACTION);
            argOfferGenerations.emplace(SheatheWeapon::ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().comeCloserGeneration();
            generation && ComeCloser::get().sceneEligible(argActor, argSession)) {
            offers[ComeCloser::CAPABILITY] = 1;
            argActions.emplace_back(ComeCloser::ACTION);
            argOfferGenerations.emplace(ComeCloser::ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().toastGeneration(); generation && Toast::get().sceneEligible(argActor, argSession)) {
            offers[Toast::CAPABILITY] = 1;
            argActions.emplace_back(Toast::ACTION);
            argOfferGenerations.emplace(Toast::ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().openInventoryGeneration();
            generation && OpenInventory::get().sceneEligible(argActor, argSession, false)) {
            offers[OpenInventory::OPEN_CAPABILITY] = 1;
            argActions.emplace_back(OpenInventory::OPEN_ACTION);
            argOfferGenerations.emplace(OpenInventory::OPEN_ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().acceptGiftGeneration();
            generation && OpenInventory::get().sceneEligible(argActor, argSession, true)) {
            offers[OpenInventory::GIFT_CAPABILITY] = 1;
            argActions.emplace_back(OpenInventory::GIFT_ACTION);
            argOfferGenerations.emplace(OpenInventory::GIFT_ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().trainingGeneration();
            generation && Training::get().sceneEligible(argActor, argSession)) {
            offers[Training::CAPABILITY] = 1;
            argActions.emplace_back(Training::ACTION);
            argOfferGenerations.emplace(Training::ACTION, *generation);
        }
        if (const auto generation = ServerHandshake::get().rentRoomGeneration();
            generation && RoomRental::get().captureScene(argActor, argSession, argChainId, *generation)) {
            offers[RoomRental::CAPABILITY] = 1;
            argActions.emplace_back(RoomRental::ACTION);
        }
        return offers;
    }

    void DirectorSceneActions::arm(const DirectorScenePlan& argPlan, std::int64_t argMessageId, std::uint64_t argConnection) {
        // The previous scene's tickets must not authorize an action from this plan.
        // argConnection stays the socket epoch. The offer generation is copied from the action.
        std::lock_guard lock(mutex);
        // A different cast can still be waiting for its own single-use action.
        std::erase_if(armed, [&](const Armed& row) { return row.ticket.chainId == argPlan.chainId; });
        std::erase_if(tickets, [&](const SceneTicket& ticket) { return ticket.chainId == argPlan.chainId; });
        for (const auto& line : argPlan.lines) {
            for (const auto& action : line.actions) {
                Armed row;
                row.messageId = argMessageId;
                row.ticket.sceneId = argPlan.sceneId;
                row.ticket.chainId = argPlan.chainId;
                row.ticket.lineIndex = line.index;
                row.ticket.action = action.name;
                row.ticket.session = argPlan.session;
                row.ticket.actorId = action.actor.formId;
                row.ticket.characterId = action.actor.characterId;
                row.ticket.connection = argConnection;
                row.ticket.offerGeneration = action.offerGeneration;
                row.ticket.costGold = action.costGold;
                armed.push_back(std::move(row));
            }
        }
    }

    void DirectorSceneActions::disarm(const std::string& argChainId) {
        // Dialogue reset, a replaced scene and a refused plan all drop the binding together.
        std::lock_guard lock(mutex);
        std::erase_if(armed, [&](const Armed& argRow) { return argChainId.empty() || argRow.ticket.chainId == argChainId; });
        std::erase_if(tickets, [&](const SceneTicket& argTicket) { return argChainId.empty() || argTicket.chainId == argChainId; });
    }

    void DirectorSceneActions::remember(SceneTicket argTicket) {
        // The executor calls this only after its eligibility check, for this one action.
        std::lock_guard lock(mutex);
        tickets.push_back(std::move(argTicket));
    }

    bool DirectorSceneActions::holds(const std::string& argChainId, std::uint64_t argConnection, RE::FormID argActorId, std::int64_t argCharacterId,
        const LoadSession& argSession) {
        // A direct line's chain is never stored here, so its offer check is unchanged.
        std::lock_guard lock(mutex);
        for (const auto& ticket : tickets) {
            if (ticket.chainId == argChainId && ticket.connection == argConnection && ticket.actorId == argActorId &&
                ticket.characterId == argCharacterId && ticket.session == argSession) {
                return true;
            }
        }
        return false;
    }

    bool DirectorSceneActions::holdsExact(const SceneTicket& argTicket) {
        // The remembered row is the cancellation witness. A finished scene does not remove it.
        // This lock is not held while a handshake or companion-order lock is taken.
        std::lock_guard lock(mutex);
        for (const auto& ticket : tickets) {
            if (ticket.sceneId == argTicket.sceneId && ticket.chainId == argTicket.chainId && ticket.lineIndex == argTicket.lineIndex &&
                ticket.action == argTicket.action && ticket.session == argTicket.session && ticket.actorId == argTicket.actorId &&
                ticket.characterId == argTicket.characterId && ticket.connection == argTicket.connection &&
                ticket.offerGeneration == argTicket.offerGeneration) {
                return true;
            }
        }
        return false;
    }

    bool DirectorSceneActions::prepare(const DirectorSceneWitness& argWitness, const DirectorSceneLine& argLine, const DirectorSceneAction& argAction) {
        // The playback worker has already waited for this exact line. The handoff is the only work here.
        // The ticket matches the witness socket epoch and the offer generation stored on the action.
        const auto id = argAction.payload.find("message_id");
        if (id == argAction.payload.end() || !id->is_number_integer() || id->get<std::int64_t>() <= 0) {
            return false;
        }
        const auto actionMessageId = id->get<std::int64_t>();
        Armed match;
        {
            std::lock_guard lock(mutex);
            const auto found = std::ranges::find_if(armed, [&](const Armed& argRow) {
                return !argRow.started && argRow.ticket.sceneId == argWitness.sceneId && argRow.ticket.chainId == argWitness.chainId &&
                    argRow.ticket.lineIndex == argLine.index && argRow.ticket.action == argAction.name && argRow.ticket.actorId == argAction.actor.formId &&
                    argRow.ticket.characterId == argAction.actor.characterId && argRow.ticket.session == argWitness.session &&
                    argRow.ticket.connection == argWitness.connectionEpoch && argRow.ticket.offerGeneration == argAction.offerGeneration;
            });
            if (found == armed.end()) {
                spdlog::info("director_scene_action_refused scene={} line={} action={} reason=binding", argWitness.sceneId, argLine.index, argAction.name);
                return false;
            }
            found->started = true;
            match = *found;
        }
        const auto handed = onGameThread([match, actionMessageId, speaker = argLine.speaker, payload = argAction.payload]() {
            {
                std::lock_guard lock(mutex);
                const auto armedMatch = std::ranges::find_if(armed, [&](const Armed& argRow) {
                    return argRow.started && argRow.messageId == match.messageId &&
                        argRow.ticket.sceneId == match.ticket.sceneId && argRow.ticket.lineIndex == match.ticket.lineIndex &&
                        argRow.ticket.action == match.ticket.action && argRow.ticket.connection == match.ticket.connection &&
                        argRow.ticket.offerGeneration == match.ticket.offerGeneration;
                });
                if (armedMatch == armed.end()) {
                    return false;
                }
            }
            // The speaker captured with the line is the only actor this action may use.
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(speaker.formId);
            if (!actor || actor->GetFormID() != speaker.formId || actor->GetHandle().native_handle() != speaker.nativeHandle ||
                speaker.formId != match.ticket.actorId || speaker.characterId != match.ticket.characterId) {
                if (const auto receipt = ActionReceipts::prepare(actionMessageId, payload, match.ticket.session)) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
                }
                return false;
            }
            return run(match.ticket, actionMessageId, *actor, payload);
        });
        if (!handed) {
            spdlog::info("director_scene_action_refused scene={} line={} action={} reason=not_handed", argWitness.sceneId, argLine.index, argAction.name);
        }
        return handed;
    }
}
