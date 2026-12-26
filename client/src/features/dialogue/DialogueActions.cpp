// Two-step dialogue actions. See DialogueActions.h and docs/design/dialogue-actions.md.

#include "features/dialogue/DialogueActions.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "features/actions/CastSpellExecute.h"
#include "features/actions/CastSpellReceipt.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "features/dialogue/DirectorSceneActions.h"
#include "features/references/ReferenceResolver.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/dialogue/ComeCloser.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/InventoryDetail.h"
#include "features/dialogue/Toast.h"
#include "features/dialogue/TakeHeldItem.h"
#include "features/dialogue/GoThrough.h"
#include "features/dialogue/PickUpItem.h"
#include "features/dialogue/EndConversation.h"
#include "features/dialogue/EquipGear.h"
#include "features/dialogue/ConsumeItem.h"
#include "features/dialogue/AddBounty.h"
#include "features/dialogue/ForgiveCrime.h"
#include "features/dialogue/ArrestPlayer.h"
#include "features/dialogue/PayBounty.h"
#include "features/dialogue/GiveGoldTo.h"
#include "features/dialogue/GiveItemTo.h"
#include "features/dialogue/NpcTasks.h"
#include "features/dialogue/OpenInventory.h"
#include "features/dialogue/Training.h"
#include "features/dialogue/SheatheWeapon.h"
#include "features/vision/UseSoulGaze.h"
#include "ui/ConfirmationView.h"
#include "features/orders/CompanionOrders.h"
#include "features/dialogue/CombatActions.h"
#include "features/dialogue/VampireFeed.h"
#include "features/orders/FollowActor.h"
#include "features/orders/FollowPace.h"
#include "features/trading/ConfirmedTrading.h"
#include "features/trading/RoomRental.h"
#include "features/orders/MakeFollower.h"
#include "features/trading/HireCarriage.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/ActorInventory.h"
#include "skyrim/NpcSurroundings.h"
#include "skyrim/PerceptionScan.h"
#include "skyrim/SpeakerEligibility.h"
#include "skyrim/Papyrus.h"
#include "ui/ChatView.h"

#include <algorithm>
#include <format>
#include <future>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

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

        // Scene Safety: how long an action waits for its NPC to leave a game scene or vanilla dialogue. A separate
        // action message always answers the player's own line, so it waits as long as a reply to the player.
        constexpr auto SCENE_HOLD = std::chrono::seconds(60);
        constexpr auto SCENE_HOLD_POLL = std::chrono::milliseconds(250);
        constexpr auto GAME_THREAD_WAIT = std::chrono::seconds(3);

        // Off the game thread: why argActorId is busy in a game scene or vanilla dialogue now, or nullptr. A game
        // thread that does not answer in time counts as not busy; each action checks its actor again itself.
        const char* actorBusyNow(RE::FormID argActorId) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return nullptr;
            }
            auto answer = std::make_shared<std::promise<const char*>>();
            auto future = answer->get_future();
            GameTask::add(tasks, [answer, argActorId]() {
                auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
                answer->set_value(actor ? SpeakerEligibility::busyReason(*actor) : nullptr);
            });
            return future.wait_for(GAME_THREAD_WAIT) == std::future_status::ready ? future.get() : nullptr;
        }

        // The integer at argObject[argKey], or 0 when it is missing or not an integer.
        std::int64_t integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return 0;
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_number_integer() ? found->get<std::int64_t>() : 0;
        }

        // Appends argPart to argText unless that would pass argLimit bytes; returns false when it did not fit.
        bool appendBounded(std::string& argText, std::string_view argPart, std::size_t argLimit) {
            if (argText.size() + argPart.size() > argLimit) {
                return false;
            }
            argText.append(argPart);
            return true;
        }

        // The look text for argScan, nearest first, within the observation byte cap. One state cue
        // per actor, in the donor order. A cut list says so instead of reading as complete.
        std::string describeSurroundings(const SurroundingsScan& argScan) {
            std::string observation = "You look around from where you stand. Nearby: ";
            if (argScan.actors.empty()) {
                observation += argScan.truncated ? "too many to list." : "nobody.";
                return observation;
            }
            bool any = false;
            bool complete = !argScan.truncated;
            for (const auto& actor : argScan.actors) {
                std::string entry = actor.name;
                if (actor.creature) {
                    entry += " (creature)";
                }
                if (actor.dead) {
                    entry += " (dead)";
                } else if (actor.hostile) {
                    entry += " (hostile)";
                } else if (actor.busy) {
                    entry += " (busy)";
                } else if (actor.inCombat) {
                    entry += " (in combat)";
                } else if (actor.restrained) {
                    entry += " (restrained)";
                } else if (actor.unconscious) {
                    entry += " (unconscious)";
                } else if (actor.sleeping) {
                    entry += " (sleeping)";
                }
                const std::string piece = (any ? ", " : "") + entry;
                if (!appendBounded(observation, piece, DialogueActions::OBSERVATION_BYTES - 64)) {
                    complete = false;
                    break;
                }
                any = true;
            }
            if (!any) {
                observation += complete ? "nobody." : "too many to list.";
                return observation;
            }
            observation += complete ? "." : ", and more nearby than this list holds.";
            return observation;
        }

        // The answering NPC's own stacks, equipped first, within the observation byte cap. Counts stay
        // on every named stack. Gold is stated only when the retained list is complete. A named-stack
        // read can know the gold total and still leave it out of this sentence when the list was cut.
        std::string describeInventory(const InventorySnapshot& argSnapshot) {
            auto items = argSnapshot.items;
            std::sort(items.begin(), items.end(), [](const InventoryItem& argLeft, const InventoryItem& argRight) {
                if (argLeft.equipped != argRight.equipped) {
                    return argLeft.equipped;
                }
                if (argLeft.name != argRight.name) {
                    return argLeft.name < argRight.name;
                }
                return argLeft.formId < argRight.formId;
            });
            std::string observation = "You check what you are carrying: ";
            bool any = false;
            bool complete = !argSnapshot.truncated;
            for (const auto& item : items) {
                if (item.name.empty() || item.count <= 0) {
                    continue;
                }
                std::string entry = item.name + " x" + std::to_string(item.count);
                if (item.equipped) {
                    entry += " (equipped)";
                }
                const std::string piece = (any ? "; " : "") + entry;
                if (!appendBounded(observation, piece, DialogueActions::OBSERVATION_BYTES - 64)) {
                    complete = false;
                    break;
                }
                any = true;
            }
            if (complete && argSnapshot.gold > 0) {
                const std::string gold = (any ? "; " : "") + std::to_string(argSnapshot.gold) + " gold";
                if (!appendBounded(observation, gold, DialogueActions::OBSERVATION_BYTES - 64)) {
                    complete = false;
                } else {
                    any = true;
                }
            }
            if (!any) {
                observation += complete ? "nothing." : "more than this list holds.";
                return observation;
            }
            observation += complete ? "." : "; and more you did not list.";
            return observation;
        }
    }

    DialogueActions& DialogueActions::get() {
        static DialogueActions instance;
        return instance;
    }

    void DialogueActions::askFirst(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload,
        const std::optional<ActionReceipt>& argReceipt, const LoadSession& argSession) {
        // Only a receipted action may ask: a cancel must be reported, or the server would wait for an outcome.
        const auto& result = argPayload["result"];
        const auto confirm = result["confirm"];
        const auto label = text(confirm, "label");
        const auto owner = ReferenceResolver::parseRid(text(result, "owner_rid"));
        if (!argReceipt || !confirm.is_object() || label.empty() || !owner) {
            spdlog::warn("dialogue_action_confirm_refused message_id={} reason=malformed", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "confirm_unavailable");
            }
            return;
        }
        Ask held;
        held.messageId = argMessageId;
        held.originEpoch = argOriginEpoch;
        held.allowed = argPayload;
        held.allowed["result"].erase("confirm");
        held.receipt = *argReceipt;
        held.session = argSession;
        held.chainId = text(argPayload, "chain_id");
        held.requestId = text(argPayload, "origin_request_id");
        held.npcId = *owner;
        held.label = label;
        held.deadline = Clock::now() + CONFIRM_TIMEOUT;
        std::optional<Ask> replaced;
        bool unspoken = false;
        {
            std::lock_guard lock(mutex);
            replaced = takeAskLocked();
            if (askReply && askReply->chainId == held.chainId && askReply->requestId == held.requestId &&
                askReply->sessionId == argSession.sessionId) {
                held.replyAccepted = askReply->accepted;
                unspoken = !askReply->accepted;
            }
            if (!unspoken) {
                held.token = ++nextAskToken;
                ask = std::move(held);
                asking = true;
            }
        }
        if (replaced) {
            endAsk(*replaced, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
        if (unspoken) {
            spdlog::info("dialogue_action_confirm_cancelled message_id={} reason=unspoken", argMessageId);
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "unspoken");
            return;
        }
        spdlog::info("dialogue_action_confirm_held message_id={} chain_id={}", argMessageId, text(argPayload, "chain_id"));
    }

    void DialogueActions::noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
        bool argAccepted) {
        // The first accepted segment of a reply settles it; a later refused segment of the same reply does not undo that.
        std::optional<Ask> unspoken;
        {
            std::lock_guard lock(mutex);
            if (argRequestId.empty() || (askReply && askReply->accepted && askReply->requestId == argRequestId &&
                askReply->chainId == argChainId && askReply->sessionId == argSessionId)) {
                return;
            }
            askReply = AskReply{argChainId, argRequestId, argSessionId, argAccepted};
            if (!ask || ask->replyAccepted || ask->chainId != argChainId || ask->requestId != argRequestId ||
                ask->session.sessionId != argSessionId) {
                return;
            }
            if (argAccepted) {
                ask->replyAccepted = true;
                return;
            }
            unspoken = takeAskLocked();
        }
        if (unspoken) {
            endAsk(*unspoken, ActionReceipts::Outcome::CANCELLED, "unspoken");
        }
    }

    void DialogueActions::onPlayerUpdate() {
        // The CHIM dialog asks when it can own the screen; otherwise the game's box asks. A menu, a pause or another
        // question only delays the question until its deadline.
        if (!asking.load()) {
            return;
        }
        Ask copy;
        std::optional<Ask> ended;
        const char* reason = nullptr;
        auto outcome = ActionReceipts::Outcome::CANCELLED;
        const auto now = Clock::now();
        {
            std::lock_guard lock(mutex);
            if (!ask) {
                asking = false;
                return;
            }
            if (!LoadEpoch::matches(ask->session)) {
                reason = "load";
            } else if (now >= ask->deadline) {
                reason = "expired";
                outcome = ActionReceipts::Outcome::EXPIRED;
            } else if (ask->shown && !ConfirmationView::isAnswerable(ask->token, ConfirmationView::Kind::ACTION)) {
                reason = "dismissed";
            } else if (ask->shown || !ask->replyAccepted || now < ask->nextTry) {
                return;
            }
            if (reason) {
                ended = takeAskLocked();
            } else {
                // Tried at most once a second while the screen is taken, so a long menu does not flood the log.
                ask->nextTry = now + std::chrono::seconds(1);
                copy = *ask;
            }
        }
        if (ended) {
            endAsk(*ended, outcome, reason);
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(copy.npcId);
        if (!npc) {
            std::optional<Ask> lost;
            {
                std::lock_guard lock(mutex);
                if (ask && ask->token == copy.token) {
                    lost = takeAskLocked();
                }
            }
            if (lost) {
                endAsk(*lost, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (ConfirmationView::isVisible() || ConfirmationView::isInterruptingMenuOpen() || !ui || ui->GameIsPaused()) {
            return;
        }
        const auto name = Text::from(npc->GetDisplayFullName());
        const auto question = std::format("Allow {} to do this: {}?", name.empty() ? std::string("this NPC") : name, copy.label);
        const auto epoch = copy.session.localEpoch;
        const bool shown = ConfirmationView::openAction(copy.token, epoch, question, &DialogueActions::onAskAnswer) ||
            (ConfirmationView::supportsNativeBox() && ConfirmationView::openNativeAction(copy.token, epoch, question, &DialogueActions::onAskAnswer));
        if (!shown) {
            return;
        }
        bool orphaned = false;
        {
            std::lock_guard lock(mutex);
            if (ask && ask->token == copy.token) {
                ask->shown = true;
            } else {
                orphaned = true;
            }
        }
        if (orphaned) {
            // The question was ended while its dialog opened. Its receipt was already reported.
            ConfirmationView::close(copy.token, ConfirmationView::Kind::ACTION);
            return;
        }
        spdlog::info("dialogue_action_confirm_shown message_id={}", copy.messageId);
    }

    void DialogueActions::onAskAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
        // Confirm runs the message only while the receipt, the load and the direct line it belongs to are still current.
        auto& self = get();
        std::optional<Ask> answered;
        bool chainCurrent = false;
        {
            std::lock_guard lock(self.mutex);
            if (!self.ask || self.ask->token != argToken || !self.ask->shown || self.ask->session.localEpoch != argEpoch) {
                return;
            }
            answered = std::move(self.ask);
            self.ask.reset();
            self.asking = false;
            chainCurrent = !self.activeChain || *self.activeChain == answered->chainId;
        }
        if (!argAccepted) {
            endAsk(*answered, ActionReceipts::Outcome::CANCELLED, "player_cancel");
            return;
        }
        if (!LoadEpoch::matches(answered->session) || !ActionReceipts::get().current(answered->receipt) || !chainCurrent) {
            endAsk(*answered, ActionReceipts::Outcome::CANCELLED, "stale");
            return;
        }
        spdlog::info("dialogue_action_confirmed message_id={}", answered->messageId);
        // onMessage runs on the API worker side and hops to the game thread itself.
        try {
            std::thread([messageId = answered->messageId, originEpoch = answered->originEpoch, allowed = answered->allowed]() {
                try {
                    DialogueActions::get().onMessage(messageId, originEpoch, allowed);
                } catch (const std::exception& argError) {
                    spdlog::error("dialogue_action_confirm_failed message_id={} error={}", messageId, argError.what());
                }
            }).detach();
        } catch (const std::system_error& argError) {
            spdlog::error("dialogue_action_confirm_failed message_id={} error={}", answered->messageId, argError.what());
            ActionReceipts::get().report(answered->receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
        }
    }

    std::optional<DialogueActions::Ask> DialogueActions::takeAskLocked() {
        // A dialog on screen is closed on the game thread; a late answer of it then matches no question.
        if (!ask) {
            return std::nullopt;
        }
        auto taken = std::move(ask);
        ask.reset();
        asking = false;
        if (taken->shown) {
            if (ActorCondition::onMainThread()) {
                ConfirmationView::close(taken->token, ConfirmationView::Kind::ACTION);
            } else if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [token = taken->token]() { ConfirmationView::close(token, ConfirmationView::Kind::ACTION); });
            }
        }
        return taken;
    }

    void DialogueActions::endAsk(const Ask& argAsk, ActionReceipts::Outcome argOutcome, const char* argReason) {
        // A load or a dropped server link already ended the action, so nothing is posted for it.
        if (!LoadEpoch::matches(argAsk.session) || !ActionReceipts::get().current(argAsk.receipt)) {
            ActionReceipts::get().discard(argAsk.receipt);
            return;
        }
        spdlog::info("dialogue_action_confirm_ended message_id={} reason={}", argAsk.messageId, argReason);
        ActionReceipts::get().report(argAsk.receipt, argOutcome, argReason);
    }

    void DialogueActions::onMessage(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload, bool argSceneWaited) {
        // The message must belong to the session it was fetched for; every action is then checked by its owner.
        const auto sessionId = text(argPayload, "session_id");
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!session || session->sessionId != sessionId || !LoadEpoch::matches(*session)) {
            spdlog::info("dialogue_action_dropped message_id={} reason=other_session", argMessageId);
            return;
        }
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto chainId = text(argPayload, "chain_id");
        const auto requestId = text(argPayload, "origin_request_id");
        const auto action = text(result, "action");
        // A one-companion instruction that named no order was answered by that companion's own line, which
        // arrives as an ordinary reply. Only the order offer is dropped; nothing is reported.
        if (text(result, "kind") == "director_spoken") {
            if (!chainId.empty()) {
                FollowActor::get().withdrawOffer(chainId);
                CompanionOrders::get().withdrawOffer(chainId);
            }
            spdlog::info("director_spoken message_id={} chain_id={}", argMessageId, chainId);
            return;
        }
        if (text(result, "kind") == "director_no_action") {
            if (!chainId.empty()) {
                FollowActor::get().withdrawOffer(chainId);
            }
            if (!chainId.empty() && CompanionOrders::get().withdrawOffer(chainId)) {
                if (const auto* tasks = SKSE::GetTaskInterface()) {
                    GameTask::add(tasks, [session = *session]() {
                        if (LoadEpoch::matches(session)) {
                            // A server that answers instructions with a line only gets here when that line failed too.
                            ChatView::addLine({}, "Director Mode found no supported order for that instruction. To direct a conversation between NPCs, add two or more of them to the group in the chat first.", "system");
                        }
                    });
                }
            }
            return;
        }
        if (text(result, "kind") != "npc_action" || chainId.empty()) {
            spdlog::warn("dialogue_action_ignored message_id={} reason=malformed", argMessageId);
            return;
        }
        spdlog::info("dialogue_action_received message_id={} action={} chain_id={}", argMessageId, action, chainId);

        // Scene Safety: an NPC in a game scene or vanilla dialogue acts once it is free, or the action is refused.
        // A load ends the wait; the chain and the actor are checked again by each action when it runs.
        const auto ownerId = ReferenceResolver::parseRid(text(result, "owner_rid"));
        const char* busy = !argSceneWaited && ownerId && Config::get().sceneSafety ? actorBusyNow(*ownerId) : nullptr;
        if (busy) {
            spdlog::info("dialogue_action_held message_id={} action={} reason={}", argMessageId, action, busy);
            try {
                std::thread([argMessageId, argOriginEpoch, payload = argPayload, actorId = *ownerId, session = *session]() {
                    const auto deadline = std::chrono::steady_clock::now() + SCENE_HOLD;
                    while (true) {
                        std::this_thread::sleep_for(SCENE_HOLD_POLL);
                        if (!LoadEpoch::matches(session)) {
                            spdlog::info("dialogue_action_hold_cancelled message_id={} reason=game_replaced", argMessageId);
                            return;
                        }
                        const auto* reason = actorBusyNow(actorId);
                        if (!reason) {
                            spdlog::info("dialogue_action_hold_released message_id={}", argMessageId);
                            try {
                                DialogueActions::get().onMessage(argMessageId, argOriginEpoch, payload, true);
                            } catch (const std::exception& argError) {
                                spdlog::error("dialogue_action_hold_failed message_id={} error={}", argMessageId, argError.what());
                            }
                            return;
                        }
                        if (std::chrono::steady_clock::now() >= deadline) {
                            spdlog::info("dialogue_action_dropped_busy message_id={} reason={}", argMessageId, reason);
                            if (const auto receipt = ActionReceipts::prepare(argMessageId, payload, session)) {
                                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
                            }
                            return;
                        }
                    }
                }).detach();
            } catch (const std::system_error& argError) {
                spdlog::error("dialogue_action_hold_failed message_id={} error={}", argMessageId, argError.what());
            }
            return;
        }

        // A receipt follows the action the message names. An order and an inspect in one message still
        // both run; only the named action is reported.
        const auto receipt = ActionReceipts::prepare(argMessageId, argPayload, *session);
        // The user set this action to Ask first: nothing runs until the player allows it.
        if (result.contains("confirm")) {
            askFirst(argMessageId, argOriginEpoch, argPayload, receipt, *session);
            return;
        }
        // A Rechat parent on go_to_sleep or take_seat takes that continuation's order offer. Any other action keeps its handling,
        // and the direct companion offer stays available for the player line that opened the chain.
        if ((action == "go_to_sleep" || action == "take_seat") && result.contains("rechat_parent_request_id")) {
            auto taken = CompanionOrders::get().takeRechatSleep(result, chainId, requestId, sessionId);
            if (taken.command) {
                if (receipt) {
                    taken.command->receipt = receipt;
                }
                CompanionOrders::get().queue(std::move(*taken.command));
            } else if (receipt && taken.refusal) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, taken.refusal);
            }
            return;
        }
        if (action == EndConversation::ACTION) {
            const auto flag = result.find(EndConversation::RESULT_FIELD);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The closing line may already have finished, or it may still be queued.
                EndConversation::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == OpenInventory::OPEN_ACTION) {
            const auto flag = result.find(OpenInventory::OPEN_RESULT);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The actor, reach and menu are checked again on the game thread. There is no closing line.
                OpenInventory::get().onAction(argMessageId, *session, argPayload, receipt, false);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == OpenInventory::GIFT_ACTION) {
            const auto flag = result.find(OpenInventory::GIFT_RESULT);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // Gift uses the donor arguments. The menu witness is the only applied result.
                OpenInventory::get().onAction(argMessageId, *session, argPayload, receipt, true);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == Training::ACTION) {
            const auto flag = result.find(Training::RESULT_FIELD);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // Extra result fields are refused inside Training. The menu witness is the only applied result.
                Training::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == UseSoulGaze::ACTION) {
            const auto flag = result.find(UseSoulGaze::RESULT_FIELD);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The listener, cells, load, chain and permission are checked again before the frame is taken.
                UseSoulGaze::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == SheatheWeapon::ACTION) {
            const auto flag = result.find(SheatheWeapon::RESULT_FIELD);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The actor is checked again on the game thread. There is no closing line to wait for.
                SheatheWeapon::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == EquipGear::ACTION || action == EquipGear::REMOVE) {
            const auto gear = result.find(action);
            if (gear != result.end() && gear->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The actor and the captured stack are checked again on the game thread.
                (action == EquipGear::REMOVE ? EquipGear::remover() : EquipGear::get()).onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == ConsumeItem::ACTION) {
            const auto consume = result.find(ConsumeItem::RESULT_FIELD);
            if (consume != result.end() && consume->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The actor and the captured stack are checked again on the game thread. One DrinkPotion.
                ConsumeItem::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == ComeCloser::ACTION) {
            const auto flag = result.find(ComeCloser::RESULT_FIELD);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The player is the target. The actor and the chain are checked again on the game thread.
                ComeCloser::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == TakeHeldItem::ACTION) {
            // The captured NPC and reference are checked again on the game thread before anything moves.
            const auto taken = result.find(TakeHeldItem::RESULT_FIELD);
            if (taken != result.end() && taken->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                TakeHeldItem::get().onAction(argMessageId, *session, argPayload, receipt);
            } else {
                spdlog::info("take_held_item_rejected message_id={} reason=binding_mismatch", argMessageId);
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
                }
            }
            return;
        }
        if (action == GoThrough::ACTION) {
            // The captured NPC and one offered entrance are checked again on the game thread before it walks.
            const auto chosen = result.find(GoThrough::RESULT_FIELD);
            if (chosen != result.end() && chosen->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                GoThrough::get().onAction(argMessageId, *session, argPayload, receipt);
            } else {
                spdlog::info("go_through_rejected message_id={} reason=binding_mismatch", argMessageId);
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
                }
            }
            return;
        }
        if (action == PickUpItem::ACTION) {
            // The captured NPC and one offered reference are checked again on the game thread before anything moves.
            const auto picked = result.find(PickUpItem::RESULT_FIELD);
            if (picked != result.end() && picked->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                PickUpItem::get().onAction(argMessageId, *session, argPayload, receipt);
            } else {
                spdlog::info("pick_up_item_rejected message_id={} reason=binding_mismatch", argMessageId);
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
                }
            }
            return;
        }
        if (action == Toast::ACTION && result.contains("rechat_parent_request_id")) {
            const auto flag = result.find(Toast::RESULT_FIELD);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The continuation offer is separate from the direct line. The receipt follows the native result.
                Toast::get().onRechatAction(argMessageId, *session, argPayload, receipt);
            } else {
                spdlog::info("toast_rejected message_id={} reason=binding_mismatch", argMessageId);
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
                }
            }
            return;
        }
        if (action == Toast::ACTION) {
            const auto flag = result.find(Toast::RESULT_FIELD);
            if (flag != result.end() && flag->is_boolean() && flag->get<bool>() &&
                !result.contains(CompanionOrders::RESULT_FIELD)) {
                // Both idles are requested on the game thread. The receipt follows the native result.
                Toast::get().onAction(argMessageId, *session, argPayload, receipt);
            } else {
                spdlog::info("toast_rejected message_id={} reason=binding_mismatch", argMessageId);
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
                }
            }
            return;
        }
        if (action == ForgiveCrime::ACTION) {
            if (!result.contains(CompanionOrders::RESULT_FIELD)) {
                // The faction is checked again on the game thread. There is no payment and no arrest.
                ForgiveCrime::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == AddBounty::ACTION) {
            if (!result.contains(CompanionOrders::RESULT_FIELD)) {
                // The faction and both crime-gold pools are checked again on the game thread.
                AddBounty::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == PayBounty::ACTION) {
            if (!result.contains(CompanionOrders::RESULT_FIELD)) {
                // The faction, both crime-gold pools and the player's gold are checked again on the game thread.
                PayBounty::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == GiveGoldTo::ACTION) {
            const auto gift = result.find(GiveGoldTo::RESULT_FIELD);
            if (gift != result.end() && gift->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The captured recipient and the captured amount are checked again on the game thread.
                GiveGoldTo::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (CombatActions::isCombat(action)) {
            const auto combat = result.find(action);
            if (combat != result.end() && combat->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The player confirms first. The captured actor and target are checked again on the game thread.
                CombatActions::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == VampireFeed::ACTION) {
            const auto feed = result.find(VampireFeed::RESULT_FIELD);
            if (feed != result.end() && feed->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The captured feeder and victim are checked again on the game thread before the helper runs.
                VampireFeed::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == ComeCloser::MOVE_ACTION) {
            const auto move = result.find(ComeCloser::MOVE_RESULT_FIELD);
            if (move != result.end() && move->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The frozen target and the listener are checked again on the game thread before the walk.
                ComeCloser::get().onMoveAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == FollowPace::ACTION) {
            const auto pace = result.find(FollowPace::RESULT_FIELD);
            if (pace != result.end() && pace->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The order and the offered pace are checked again on the game thread before the package changes.
                FollowPace::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == FollowActor::ACTION) {
            const auto follow = result.find(FollowActor::RESULT_FIELD);
            if (follow != result.end() && follow->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The captured target is checked again on the player update, before any quest change.
                FollowActor::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == GiveItemTo::ACTION) {
            const auto gift = result.find(GiveItemTo::RESULT_FIELD);
            if (gift != result.end() && gift->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // The captured recipient, base and amount are checked again on the game thread.
                GiveItemTo::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == NpcTasks::CREATE_ACTION || action == NpcTasks::RESOLVE_ACTION || NpcTasks::isSchedule(action)) {
            // Nothing runs in the game. NpcTasks checks the shape and ignores a message without a receipt.
            if (!result.contains(CompanionOrders::RESULT_FIELD)) {
                NpcTasks::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == ArrestPlayer::ACTION) {
            if (!result.contains(CompanionOrders::RESULT_FIELD)) {
                // The faction is checked again on the game thread. The player chooses submit or resist.
                ArrestPlayer::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == RoomRental::ACTION) {
            const auto room = result.find(RoomRental::RESULT_FIELD);
            if (room != result.end() && room->is_object() && !result.contains(CompanionOrders::RESULT_FIELD)) {
                // Typed and spoken lines both arrive as this action. The exact room_offer is checked by RoomRental.
                RoomRental::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == MakeFollower::ACTION) {
            if (!result.contains(CompanionOrders::RESULT_FIELD)) {
                MakeFollower::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == HireCarriage::ACTION || action == HireCarriage::FERRY_ACTION) {
            if (!result.contains(CompanionOrders::RESULT_FIELD)) {
                HireCarriage::get().onAction(argMessageId, *session, argPayload, receipt);
            } else if (receipt) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        if (action == CastSpellReceipt::ACTION) {
            // The published selection is the target. onAction checks that owner, that target, this load
            // and the cast_spell connection again before Spell.Cast. Rechat is refused inside onAction.
            CastSpellExecute::get().onAction(argMessageId, *session, argPayload, receipt);
            return;
        }
        const bool reportOrder = receipt && action != "inspect" && action != SURROUNDINGS_ACTION && action != CHECK_INVENTORY_ACTION;
        if (result.contains(CompanionOrders::RESULT_FIELD)) {
            auto taken = CompanionOrders::get().takeActionOrder(result, chainId, requestId, sessionId);
            if (taken.command) {
                if (reportOrder) {
                    taken.command->receipt = receipt;
                }
                CompanionOrders::get().queue(std::move(*taken.command));
            } else if (reportOrder && taken.refusal) {
                ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, taken.refusal);
            }
        }
        if (action == "offer_sale" && result.contains(ConfirmedTrading::RESULT_FIELD)) {
            // The reply this sale belongs to may still be in the ordered fetch queue, so the sale waits
            // until that reply is accepted for playback. A speech line is not built here.
            ConfirmedTrading::get().takeActionOffer(result, chainId, requestId, sessionId);
        }
        if (action == ConfirmedTrading::GOLD_ACTION && result.contains(ConfirmedTrading::GOLD_RESULT_FIELD)) {
            // Same playback binding as a two-step sale. A trade_offer beside this gold request is refused.
            ConfirmedTrading::get().takeActionOffer(result, chainId, requestId, sessionId);
        }
        const auto inspect = result.find("inspect");
        if (action == "inspect" && inspect != result.end() && inspect->is_object()) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
                }
                return;
            }
            const auto inspectReceipt = receipt;
            GameTask::add(tasks, [this, argMessageId, session = *session, owner = text(result, "owner_rid"), characterId = integer(result, "character_id"),
                               targetRid = text(*inspect, "target_rid"), targetName = text(*inspect, "target_name"), chainId, inspectReceipt]() {
                startInspect(argMessageId, session, owner, characterId, targetRid, targetName, chainId, inspectReceipt);
            });
        } else if (action == "inspect" && receipt) {
            ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
        }
        const auto surroundingsFlag = result.find(SURROUNDINGS_ACTION);
        const bool surroundings = surroundingsFlag != result.end() && surroundingsFlag->is_boolean() && surroundingsFlag->get<bool>();
        if (action == SURROUNDINGS_ACTION && surroundings) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
                }
                return;
            }
            const auto surroundingsReceipt = receipt;
            GameTask::add(tasks, [this, argMessageId, session = *session, owner = text(result, "owner_rid"),
                               characterId = integer(result, "character_id"), chainId, surroundingsReceipt]() {
                startSurroundings(argMessageId, session, owner, characterId, chainId, surroundingsReceipt);
            });
        } else if (action == SURROUNDINGS_ACTION && receipt) {
            ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
        }
        const auto inventoryFlag = result.find(CHECK_INVENTORY_ACTION);
        const bool checkInventory = inventoryFlag != result.end() && inventoryFlag->is_boolean() && inventoryFlag->get<bool>();
        if (action == CHECK_INVENTORY_ACTION && checkInventory) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                if (receipt) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
                }
                return;
            }
            const auto inventoryReceipt = receipt;
            GameTask::add(tasks, [this, argMessageId, session = *session, owner = text(result, "owner_rid"),
                               characterId = integer(result, "character_id"), chainId, inventoryReceipt]() {
                startCheckInventory(argMessageId, session, owner, characterId, chainId, inventoryReceipt);
            });
        } else if (action == CHECK_INVENTORY_ACTION && receipt) {
            ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
        }
    }

    std::optional<ActionReceipt> DialogueActions::takeReceipt(Pending& argPending) {
        // One report per inspect. The caller posts after it releases the lock.
        if (argPending.receiptSettled || !argPending.receipt) {
            return std::nullopt;
        }
        argPending.receiptSettled = true;
        auto receipt = std::move(*argPending.receipt);
        argPending.receipt.reset();
        return receipt;
    }

    void DialogueActions::startInspect(std::int64_t argMessageId, const LoadSession& argSession, const std::string& argOwnerRid,
        std::int64_t argCharacterId, const std::string& argTargetRid, const std::string& argTargetName, const std::string& argChainId,
        std::optional<ActionReceipt> argReceipt, bool argScene) {
        // Game thread. The NPC must still be the managed agent the server named, and both actors loaded.
        // A Background Life drive is left in place: this walk does not take the NPC's package, so the drive
        // can pull the NPC back. The helper reports that as out_of_reach; nothing here claims the NPC arrived.
        if (!LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return;
        }
        if (!argScene && !directChainCurrent(argMessageId, "inspect", argChainId, argReceipt)) {
            return;
        }
        const auto npcId = ReferenceResolver::parseRid(argOwnerRid);
        const auto targetId = ReferenceResolver::parseRid(argTargetRid);
        auto* npc = npcId ? RE::TESForm::LookupByID<RE::Actor>(*npcId) : nullptr;
        auto* target = targetId ? RE::TESForm::LookupByID<RE::Actor>(*targetId) : nullptr;
        const auto agent = AgentRegistry::get().find(argOwnerRid);
        if (!npc || !target || npc == target || !npc->Is3DLoaded() || !target->Is3DLoaded() || npc->IsDead() || npc->IsInCombat() ||
            !agent || agent->state != Agent::State::MANAGED || agent->characterId != argCharacterId || agent->sessionId != argSession.sessionId) {
            spdlog::info("dialogue_action_rejected message_id={} action=inspect reason=actors_unavailable", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        // A direct inspect may name only an actor its own line sent. A scene line already checked its frozen actor.
        if (!argScene) {
            bool offered = false;
            {
                std::lock_guard lock(mutex);
                offered = candidateChain == argChainId && inspectCandidates.contains(ReferenceResolver::toRid(*targetId));
            }
            if (!offered) {
                spdlog::info("dialogue_action_rejected message_id={} action=inspect reason=target_unavailable target={:08X}", argMessageId, *targetId);
                if (argReceipt) {
                    ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "target_unavailable");
                }
                return;
            }
        }
        // The target must share the NPC's cell or worldspace and stay within a sane walk, and, unless it is the
        // player, within the distance the line scanned around the player.
        const auto gap = ActorApproach::distance(npc, target);
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto scan = std::max(Config::get().listenDistance, Config::get().nearbyDistance) + ActorApproach::ARRIVED_DISTANCE;
        const auto fromPlayer = target->IsPlayerRef() ? 0.0f : ActorApproach::distance(player, target);
        if (gap < 0.0f || gap > MAX_INSPECT_DISTANCE || fromPlayer < 0.0f || fromPlayer > scan) {
            spdlog::info("dialogue_action_rejected message_id={} action=inspect reason=out_of_reach gap={:.0f} from_player={:.0f}", argMessageId, gap,
                fromPlayer);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "out_of_reach");
            }
            return;
        }
        const auto actionId = std::to_string(argMessageId);
        const auto helperToken = Uuid::random();
        // Reserve even for a near target. The Papyrus helper may see a larger gap when it starts.
        // A near inspection can look without touching an offset held by Come Closer.
        const bool willWalk = ActorApproach::distance(npc, target) > ActorApproach::NEAR_DISTANCE;
        const auto npcHandle = npc->GetHandle();
        const auto targetHandle = target->GetHandle();
        const auto claimed = ActorApproach::grant(ActorApproach::Request{helperToken, ActorApproach::Purpose::Inspect, argSession,
            argChainId, *npcId, *targetId, npcHandle.native_handle(), targetHandle.native_handle()});
        if (willWalk && claimed == ActorApproach::Grant::Rejected) {
            spdlog::info("dialogue_action_rejected message_id={} action=inspect reason=movement_held", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "movement_held");
            }
            return;
        }
        std::vector<ActionReceipt> replaced;
        {
            std::lock_guard lock(mutex);
            // One inspection per NPC: a newer one replaces any still running.
            for (auto entry = pending.begin(); entry != pending.end();) {
                if (entry->second.npcId != *npcId) {
                    ++entry;
                    continue;
                }
                if (auto receipt = takeReceipt(entry->second)) {
                    replaced.push_back(std::move(*receipt));
                }
                entry = pending.erase(entry);
            }
            pending[actionId] = Pending{argMessageId, argSession, *npcId, *targetId, npcHandle, targetHandle,
                reinterpret_cast<std::uintptr_t>(npc), reinterpret_cast<std::uintptr_t>(target),
                argTargetName.empty() ? Text::from(target->GetDisplayFullName()) : argTargetName, argChainId, helperToken, {},
                std::move(argReceipt), false, Clock::now() + ACTION_LIFETIME, argScene};
            if (!expiryWorker.joinable()) {
                expiryWorker = std::jthread([this](std::stop_token stop) { expireInspects(stop); });
            }
        }
        wake.notify_one();
        for (const auto& receipt : replaced) {
            ActionReceipts::get().report(receipt, ActionReceipts::Outcome::CANCELLED, "replaced");
        }
        spdlog::info("dialogue_action_started message_id={} action=inspect npc={:08X} target={:08X}", argMessageId, *npcId, *targetId);
        if (Papyrus::inspectTarget(npc, target, actionId, helperToken)) {
            return;
        }
        if (claimed != ActorApproach::Grant::Rejected) {
            // The helper never ran. Clear only an offset this token still owns.
            if (const auto release = ActorApproach::releaseOrDrop(helperToken)) {
                Papyrus::releaseOwnedApproach(npc, *release);
            }
        }
        // The helper never started, so the pending row would never hear from it.
        std::optional<ActionReceipt> failed;
        {
            std::lock_guard lock(mutex);
            const auto found = pending.find(actionId);
            if (found != pending.end() && found->second.helperToken == helperToken) {
                failed = takeReceipt(found->second);
                pending.erase(found);
            }
        }
        if (failed) {
            ActionReceipts::get().report(*failed, ActionReceipts::Outcome::FAILED, "helper_unavailable");
        }
    }

    bool DialogueActions::runSceneInspect(const LoadSession& argSession, const std::string& argChainId, const std::string& argSceneId,
        std::uint32_t argLineIndex, RE::Actor& argActor, std::int64_t argCharacterId, std::uint64_t argConnection, std::int64_t argMessageId,
        const std::string& argTargetRid, const std::string& argTargetName, RE::FormID argTargetId, std::uint32_t argTargetHandle,
        std::optional<ActionReceipt> argReceipt) {
        // The target must still be the frozen actor. startInspect then applies the same walk and receipt it uses for a direct line.
        if (argMessageId <= 0 || argChainId.empty() || argSceneId.empty() || argCharacterId <= 0 || argConnection == 0 || argTargetRid.empty() ||
            argTargetName.empty() || !LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return true;
        }
        auto* target = RE::TESForm::LookupByID<RE::Actor>(argTargetId);
        if (!target || target->GetFormID() != argTargetId || target->GetHandle().native_handle() != argTargetHandle ||
            ReferenceResolver::toRid(argTargetId) != argTargetRid || target == &argActor) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return true;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(owner);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId != argCharacterId || agent->sessionId != argSession.sessionId) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return true;
        }
        DirectorSceneActions::SceneTicket ticket;
        ticket.sceneId = argSceneId;
        ticket.chainId = argChainId;
        ticket.lineIndex = argLineIndex;
        ticket.action = "inspect";
        ticket.session = argSession;
        ticket.actorId = argActor.GetFormID();
        ticket.characterId = argCharacterId;
        ticket.connection = argConnection;
        DirectorSceneActions::remember(ticket);
        startInspect(argMessageId, argSession, owner, argCharacterId, argTargetRid, argTargetName, argChainId, std::move(argReceipt), true);
        return true;
    }

    bool DialogueActions::runSceneSurroundings(const LoadSession& argSession, const std::string& argChainId, RE::Actor& argActor,
        std::int64_t argCharacterId, std::uint64_t argConnection, std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt) {
        // The same actor check as startSurroundings, then that scan. The fetched action ID is the observation ID.
        if (argMessageId <= 0 || argChainId.empty() || argCharacterId <= 0 || !LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return false;
        }
        if (ServerHandshake::get().inspectSurroundingsGeneration() != argConnection || !argActor.Is3DLoaded() || argActor.IsDead() || argActor.IsInCombat()) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(owner);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId != argCharacterId || agent->sessionId != argSession.sessionId) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        startSurroundings(argMessageId, argSession, owner, argCharacterId, argChainId, std::move(argReceipt), true);
        return true;
    }

    bool DialogueActions::runSceneInventory(const LoadSession& argSession, const std::string& argChainId, RE::Actor& argActor,
        std::int64_t argCharacterId, std::uint64_t argConnection, std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt) {
        // The same actor check as startCheckInventory, then that read. The fetched action ID is the observation ID.
        if (argMessageId <= 0 || argChainId.empty() || argCharacterId <= 0 || !LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return false;
        }
        if (ServerHandshake::get().checkInventoryGeneration() != argConnection || !argActor.Is3DLoaded() || argActor.IsDead() || argActor.IsInCombat()) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(owner);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId != argCharacterId || agent->sessionId != argSession.sessionId) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        startCheckInventory(argMessageId, argSession, owner, argCharacterId, argChainId, std::move(argReceipt), true);
        return true;
    }

    void DialogueActions::startSurroundings(std::int64_t argMessageId, const LoadSession& argSession, const std::string& argOwnerRid,
        std::int64_t argCharacterId, const std::string& argChainId, std::optional<ActionReceipt> argReceipt, bool argScene) {
        // Game thread. The NPC must still be the managed agent the server named. There is no target.
        // A pending inspect for this NPC is replaced here; a helper already waiting in Papyrus is not
        // stopped, and its later native call finds no row.
        if (!LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return;
        }
        if (!argScene && !directChainCurrent(argMessageId, SURROUNDINGS_ACTION, argChainId, argReceipt)) {
            return;
        }
        const auto npcId = ReferenceResolver::parseRid(argOwnerRid);
        auto* npc = npcId ? RE::TESForm::LookupByID<RE::Actor>(*npcId) : nullptr;
        const auto agent = AgentRegistry::get().find(argOwnerRid);
        if (!npc || !npc->Is3DLoaded() || npc->IsDead() || npc->IsInCombat() || !agent || agent->state != Agent::State::MANAGED ||
            agent->characterId != argCharacterId || agent->sessionId != argSession.sessionId) {
            spdlog::info("dialogue_action_rejected message_id={} action=inspect_surroundings reason=actors_unavailable", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        std::vector<ActionReceipt> replaced;
        {
            std::lock_guard lock(mutex);
            for (auto entry = pending.begin(); entry != pending.end();) {
                if (entry->second.npcId != *npcId) {
                    ++entry;
                    continue;
                }
                if (auto taken = takeReceipt(entry->second)) {
                    replaced.push_back(std::move(*taken));
                }
                entry = pending.erase(entry);
            }
        }
        for (const auto& replacedReceipt : replaced) {
            ActionReceipts::get().report(replacedReceipt, ActionReceipts::Outcome::CANCELLED, "replaced");
        }
        const auto scan = NpcSurroundings::read(npc);
        if (!LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return;
        }
        if (!scan.ready) {
            spdlog::info("dialogue_action_rejected message_id={} action=inspect_surroundings reason=scan_unavailable", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::FAILED, "scan_unavailable");
            }
            return;
        }
        auto observation = describeSurroundings(scan);
        // What the NPC can actually see from its eyes (people and objects in its line of sight), after the roster.
        if (Config::get().perceptionEnabled) {
            const auto& config = Config::get();
            const auto* cell = npc->GetParentCell();
            const auto view = PerceptionScan::read(npc, config.perceptionFovDegrees,
                cell && cell->IsInteriorCell() ? config.perceptionInteriorRange : config.perceptionExteriorRange);
            if (view && !view->tags.empty()) {
                const auto seen = "In your line of sight: " + view->toText() + ".";
                if (observation.size() + seen.size() + 1 <= 4000) {
                    observation += (observation.empty() ? "" : "\n") + seen;
                }
            }
        }
        spdlog::info("dialogue_action_observed message_id={} action=inspect_surroundings npc={:08X} actors={} truncated={} bytes={}",
            argMessageId, *npcId, scan.actors.size(), scan.truncated, observation.size());
        if (argReceipt) {
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::APPLIED, "observation_captured");
        }
        if (argScene) {
            return;
        }
        const bool sent = DialogueRequests::sendActionResult(npc, observation, argMessageId, argSession, argChainId);
        spdlog::info("dialogue_action_follow_up message_id={} action=inspect_surroundings sent={}", argMessageId, sent);
    }

    void DialogueActions::startCheckInventory(std::int64_t argMessageId, const LoadSession& argSession, const std::string& argOwnerRid,
        std::int64_t argCharacterId, const std::string& argChainId, std::optional<ActionReceipt> argReceipt, bool argScene) {
        // Game thread. The NPC must still be the managed agent the server named. The donor command
        // reads that agent and ignores its optional target, so no other actor is opened here.
        // A pending inspect for this NPC is replaced; a helper already waiting in Papyrus is not stopped.
        if (!LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return;
        }
        if (!argScene && !directChainCurrent(argMessageId, CHECK_INVENTORY_ACTION, argChainId, argReceipt)) {
            return;
        }
        const auto npcId = ReferenceResolver::parseRid(argOwnerRid);
        auto* npc = npcId ? RE::TESForm::LookupByID<RE::Actor>(*npcId) : nullptr;
        const auto agent = AgentRegistry::get().find(argOwnerRid);
        if (!npc || !npc->Is3DLoaded() || npc->IsDead() || npc->IsInCombat() || !agent || agent->state != Agent::State::MANAGED ||
            agent->characterId != argCharacterId || agent->sessionId != argSession.sessionId) {
            spdlog::info("dialogue_action_rejected message_id={} action=check_inventory reason=actors_unavailable", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        std::vector<ActionReceipt> replaced;
        {
            std::lock_guard lock(mutex);
            for (auto entry = pending.begin(); entry != pending.end();) {
                if (entry->second.npcId != *npcId) {
                    ++entry;
                    continue;
                }
                if (auto taken = takeReceipt(entry->second)) {
                    replaced.push_back(std::move(*taken));
                }
                entry = pending.erase(entry);
            }
        }
        for (const auto& replacedReceipt : replaced) {
            ActionReceipts::get().report(replacedReceipt, ActionReceipts::Outcome::CANCELLED, "replaced");
        }
        // One container walk. A server that advertises the detail keeps equipped stacks first and
        // counts gold past that cap. Any other server keeps the existing first-fit read, so its
        // sentence stays the one that read already produced.
        const auto detailGeneration = ServerHandshake::get().checkInventoryDetailGeneration();
        InventorySnapshot snapshot;
        bool goldKnown = false;
        if (detailGeneration) {
            const auto reading = ActorInventory::readNamedStacks(npc, InventoryDetail::MAX_ITEMS);
            snapshot = std::move(reading.snapshot);
            goldKnown = reading.goldKnown;
        } else {
            snapshot = ActorInventory::read(npc);
            goldKnown = !snapshot.truncated && snapshot.gold >= 0;
        }
        if (!LoadEpoch::matches(argSession)) {
            if (argReceipt) {
                ActionReceipts::get().discard(*argReceipt);
            }
            return;
        }
        std::optional<nlohmann::json> detail;
        if (detailGeneration) {
            detail = DialogueRequests::checkInventoryDetail(snapshot, goldKnown);
        }
        const auto observation = describeInventory(snapshot);
        spdlog::info("dialogue_action_observed message_id={} action=check_inventory npc={:08X} items={} gold_known={} truncated={} detail={} bytes={}",
            argMessageId, *npcId, snapshot.items.size(), goldKnown, snapshot.truncated, detail.has_value(), observation.size());
        if (argReceipt) {
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::APPLIED, "observation_captured");
        }
        if (argScene) {
            return;
        }
        // The observation already holds the inventory read. Do not take another snapshot for it.
        const bool sent = DialogueRequests::sendActionResult(npc, observation, argMessageId, argSession, argChainId, false,
            std::move(detail), detailGeneration);
        spdlog::info("dialogue_action_follow_up message_id={} action=check_inventory sent={}", argMessageId, sent);
    }

    void DialogueActions::completeInspect(RE::Actor* argNpc, RE::Actor* argTarget, std::string argActionId,
        std::string argHelperToken) {
        // Read only VM argument identity and CHIM state here. Resolve handles and recheck the token
        // in the same task that reads the target and requests the follow-up.
        RE::ActorHandle npcHandle;
        RE::ActorHandle targetHandle;
        std::uint64_t epoch = 0;
        {
            std::lock_guard lock(mutex);
            const auto found = pending.find(argActionId);
            if (found == pending.end() || found->second.helperToken != argHelperToken ||
                !argNpc || found->second.npcIdentity != reinterpret_cast<std::uintptr_t>(argNpc)) {
                spdlog::info("dialogue_action_completion_refused action_id={} reason=inspect_binding", argActionId);
                return;
            }
            npcHandle = found->second.npcHandle;
            epoch = found->second.session.localEpoch;
            if (argTarget && found->second.targetIdentity == reinterpret_cast<std::uintptr_t>(argTarget)) {
                targetHandle = found->second.targetHandle;
            }
        }
        const auto complete = [this, npcHandle, targetHandle, epoch, actionId = argActionId, token = argHelperToken] {
            if (!LoadEpoch::isReady(epoch)) {
                return;
            }
            const auto npc = npcHandle.get();
            const auto target = targetHandle.get();
            if (!npc || !target || !npc->Is3DLoaded() || !target->Is3DLoaded()) {
                notifyInspectFailed(npc.get(), actionId, token, "actors_unavailable");
            } else if (npc->IsDead() || npc->IsInCombat()) {
                notifyInspectFailed(npc.get(), actionId, token, "interrupted");
            } else if (const auto distance = ActorApproach::distance(npc.get(), target.get());
                distance < 0.0f || distance > ActorApproach::ARRIVED_DISTANCE) {
                notifyInspectFailed(npc.get(), actionId, token, "out_of_reach");
            } else if (sendObservation(npc.get(), target.get(), actionId, token)) {
                requestDialogue(npc.get(), actionId, token);
            }
        };
        if (ActorCondition::onMainThread()) {
            complete();
        } else if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, complete);
        } else {
            notifyInspectFailed(argNpc, argActionId, argHelperToken, "not_game_thread");
        }
    }

    void DialogueActions::releaseInspectApproach(RE::FormID argNpcId, const std::string& argToken) {
        // The clear rechecks the slot token in Papyrus. A late clear cannot touch its successor.
        if (const auto release = ActorApproach::releaseOrDrop(argToken)) {
            const auto epoch = LoadEpoch::ready();
            const auto clear = [argNpcId, epoch, token = *release] {
                if (LoadEpoch::isReady(epoch)) {
                    if (auto* actor = RE::TESForm::LookupByID<RE::Actor>(argNpcId)) {
                        Papyrus::releaseOwnedApproach(actor, token);
                    }
                }
            };
            if (ActorCondition::onMainThread()) {
                clear();
            } else {
                GameTask::add(SKSE::GetTaskInterface(), clear);
            }
        }
    }

    void DialogueActions::expireInspects(std::stop_token argStop) {
        // One worker waits for the earliest deadline. Claim and erase under the same mutex as
        // the helper, then release the approach and report without holding that mutex.
        std::unique_lock lock(mutex);
        while (wake.wait(lock, argStop, [this] { return !pending.empty(); }) && !argStop.stop_requested()) {
            const auto next = std::ranges::min_element(pending, {}, [](const auto& entry) { return entry.second.expires; });
            const auto deadline = next->second.expires;
            if (deadline > Clock::now()) {
                wake.wait_until(lock, argStop, deadline, [] { return false; });
                continue;
            }
            auto action = std::move(next->second);
            pending.erase(next);
            lock.unlock();
            releaseInspectApproach(action.npcId, action.helperToken);
            if (auto receipt = takeReceipt(action)) {
                if (LoadEpoch::matches(action.session)) {
                    ActionReceipts::get().report(*receipt, ActionReceipts::Outcome::EXPIRED, "lifetime");
                } else {
                    ActionReceipts::get().discard(*receipt);
                }
            }
            lock.lock();
        }
    }

    bool DialogueActions::sendObservation(RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argActionId,
        std::string_view argHelperToken) {
        // Game thread (Papyrus native). Reads the target now, as the NPC stands by it.
        if (!ActorCondition::onMainThread() || !argNpc || !argTarget) {
            return false;
        }
        std::optional<ActionReceipt> receipt;
        ActionReceipts::Outcome outcome = ActionReceipts::Outcome::APPLIED;
        const char* reason = "observation_captured";
        {
            std::lock_guard lock(mutex);
            const auto found = pending.find(argActionId);
            const bool sameActors = found != pending.end() && (argHelperToken.empty() || found->second.helperToken == argHelperToken) &&
                found->second.npcHandle == argNpc->GetHandle() &&
                found->second.targetHandle == argTarget->GetHandle();
            const bool current = sameActors && LoadEpoch::matches(found->second.session);
            const bool expired = current && Clock::now() >= found->second.expires;
            if (!current || expired) {
                spdlog::info("dialogue_action_observation_refused action_id={}", argActionId);
                // A call for other actors is ignored. The matching inspect, once its time is up, is expired.
                if (expired) {
                    receipt = takeReceipt(found->second);
                    outcome = ActionReceipts::Outcome::EXPIRED;
                    reason = "lifetime";
                }
                if (!receipt) {
                    return false;
                }
            } else if (!found->second.observation.empty()) {
                return false;
            } else {
                found->second.observation = describe(argTarget, found->second.targetName);
                spdlog::info("dialogue_action_observed action_id={} target={:08X} dead={} bytes={}", argActionId, argTarget->GetFormID(),
                    argTarget->IsDead(), found->second.observation.size());
                receipt = takeReceipt(found->second);
            }
        }
        if (receipt) {
            ActionReceipts::get().report(*receipt, outcome, reason);
        }
        return outcome == ActionReceipts::Outcome::APPLIED;
    }

    bool DialogueActions::requestDialogue(RE::Actor* argNpc, const std::string& argActionId, std::string_view argHelperToken) {
        // The action ends here, sent or not. The engine snapshot requires a qualified context.
        if (!ActorCondition::onMainThread() || !argNpc) {
            return false;
        }
        Pending action;
        {
            std::lock_guard lock(mutex);
            const auto found = pending.find(argActionId);
            if (found == pending.end()) {
                spdlog::info("dialogue_action_follow_up_dropped action_id={} reason=not_running", argActionId);
                return false;
            }
            if ((!argHelperToken.empty() && found->second.helperToken != argHelperToken) ||
                found->second.npcHandle != argNpc->GetHandle()) {
                spdlog::info("dialogue_action_follow_up_dropped action_id={} reason=inspect_binding", argActionId);
                return false;
            }
            action = std::move(found->second);
            pending.erase(found);
        }
        if (action.npcId != argNpc->GetFormID() || action.observation.empty() || !LoadEpoch::matches(action.session) ||
            Clock::now() >= action.expires) {
            spdlog::info("dialogue_action_follow_up_dropped action_id={}", argActionId);
            // The observation report, when there was one, was already taken. This only covers a helper
            // that ended the row without one.
            if (!action.receiptSettled && action.receipt) {
                if (!LoadEpoch::matches(action.session)) {
                    ActionReceipts::get().discard(*action.receipt);
                } else if (Clock::now() >= action.expires) {
                    ActionReceipts::get().report(*action.receipt, ActionReceipts::Outcome::EXPIRED, "lifetime");
                } else if (action.npcId != argNpc->GetFormID()) {
                    ActionReceipts::get().report(*action.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
                } else {
                    ActionReceipts::get().report(*action.receipt, ActionReceipts::Outcome::FAILED, "not_observed");
                }
            }
            return false;
        }
        // A Director observation has already settled its receipt and must not start another turn.
        if (action.scene) {
            return true;
        }
        const bool sent = DialogueRequests::sendActionResult(argNpc, action.observation, action.messageId, action.session);
        spdlog::info("dialogue_action_follow_up action_id={} sent={}", argActionId, sent);
        return sent;
    }

    bool DialogueActions::isInspectCurrent(RE::Actor* actor, const std::string& actionId, const std::string& token) {
        // A replacement observation or a load ends the old helper's movement.
        if (!actor) {
            return false;
        }
        std::lock_guard lock(mutex);
        const auto found = pending.find(actionId);
        return found != pending.end() && found->second.helperToken == token &&
            found->second.npcIdentity == reinterpret_cast<std::uintptr_t>(actor) && LoadEpoch::matches(found->second.session) &&
            Clock::now() < found->second.expires;
    }

    bool DialogueActions::notifyInspectFailed(RE::Actor* argNpc, const std::string& argActionId, const std::string& argHelperToken,
        const std::string& argReason) {
        // Claim only the exact unobserved inspect. Cleanup dispatches any engine work separately.
        const bool known = argReason == "actors_unavailable" || argReason == "out_of_reach" ||
            argReason == "interrupted" || argReason == "not_game_thread";
        if (!known || argHelperToken.empty()) {
            spdlog::info("dialogue_action_failure_ignored action_id={} reason=unrecognized", argActionId);
            return false;
        }
        std::optional<ActionReceipt> receipt;
        ActionReceipts::Outcome outcome = argReason == "not_game_thread"
            ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::FAILED;
        const char* reason = argReason.c_str();
        bool discard = false;
        RE::FormID npcId = 0;
        {
            std::lock_guard lock(mutex);
            const auto found = pending.find(argActionId);
            if (found == pending.end() || found->second.helperToken != argHelperToken ||
                (argNpc ? found->second.npcIdentity != reinterpret_cast<std::uintptr_t>(argNpc) : argReason != "actors_unavailable") ||
                !found->second.observation.empty() || found->second.receiptSettled) {
                spdlog::info("dialogue_action_failure_ignored action_id={}", argActionId);
                return false;
            }
            npcId = found->second.npcId;
            if (!LoadEpoch::matches(found->second.session)) {
                receipt = takeReceipt(found->second);
                pending.erase(found);
                discard = true;
            } else if (Clock::now() >= found->second.expires) {
                receipt = takeReceipt(found->second);
                pending.erase(found);
                outcome = ActionReceipts::Outcome::EXPIRED;
                reason = "lifetime";
            } else {
                receipt = takeReceipt(found->second);
                pending.erase(found);
            }
        }
        releaseInspectApproach(npcId, argHelperToken);
        spdlog::info("dialogue_action_failed action_id={} reason={}", argActionId, discard ? "load_or_disconnect" : reason);
        if (!receipt) {
            return !discard;
        }
        if (discard) {
            ActionReceipts::get().discard(*receipt);
            return false;
        }
        ActionReceipts::get().report(*receipt, outcome, reason);
        return true;
    }

    void DialogueActions::onActorLost(RE::FormID argActorId) {
        // Game thread. An inspect that has not looked yet cannot finish after combat or death.
        // One that already stored its observation is left for the helper's follow-up.
        if (!ActorCondition::onMainThread() || argActorId == 0) {
            return;
        }
        std::vector<std::pair<ActionReceipt, bool>> dropped;
        {
            std::lock_guard lock(mutex);
            for (auto entry = pending.begin(); entry != pending.end();) {
                if (entry->second.npcId != argActorId || !entry->second.observation.empty()) {
                    ++entry;
                    continue;
                }
                const bool current = LoadEpoch::matches(entry->second.session);
                if (auto receipt = takeReceipt(entry->second)) {
                    dropped.emplace_back(std::move(*receipt), current);
                }
                entry = pending.erase(entry);
            }
        }
        for (auto& droppedReceipt : dropped) {
            if (!droppedReceipt.second) {
                ActionReceipts::get().discard(droppedReceipt.first);
            } else {
                ActionReceipts::get().report(droppedReceipt.first, ActionReceipts::Outcome::FAILED, "interrupted");
            }
        }
    }

    void DialogueActions::noteDirectLine(const std::string& argChainId, const char* argReason) {
        // Same rule as the other direct-line actions: a new line or a cancel ends what an older line started.
        struct Ended {
            RE::FormID npcId = 0;
            std::string helperToken;
            std::optional<ActionReceipt> receipt;
            bool current = false;
        };
        std::vector<Ended> ended;
        std::optional<Ask> endedAsk;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            if (ask && ask->chainId != argChainId) {
                endedAsk = takeAskLocked();
            }
            if (argChainId.empty() || candidateChain != argChainId) {
                candidateChain.clear();
                inspectCandidates.clear();
            }
            for (auto entry = pending.begin(); entry != pending.end();) {
                if (entry->second.scene || entry->second.chainId == argChainId) {
                    ++entry;
                    continue;
                }
                ended.push_back(Ended{entry->second.npcId, entry->second.helperToken, takeReceipt(entry->second),
                    LoadEpoch::matches(entry->second.session)});
                spdlog::info("dialogue_action_cancelled message_id={} action=inspect chain_id={} reason={}", entry->second.messageId,
                    entry->second.chainId, argReason);
                entry = pending.erase(entry);
            }
        }
        // A combat question or a confirmed combat action still waiting for the dialog is hard-cancelled too.
        CombatActions::get().cancelOtherLines(argChainId, argReason);
        if (endedAsk) {
            endAsk(*endedAsk, ActionReceipts::Outcome::CANCELLED, argReason);
        }
        for (auto& action : ended) {
            releaseInspectApproach(action.npcId, action.helperToken);
            if (!action.receipt) {
                continue;
            }
            if (action.current) {
                ActionReceipts::get().report(*action.receipt, ActionReceipts::Outcome::CANCELLED, argReason);
            } else {
                ActionReceipts::get().discard(*action.receipt);
            }
        }
    }

    namespace {
        // The player's reference, the speaker of every direct line.
        constexpr RE::FormID PLAYER_FORM_ID = 0x14;
    }

    void DialogueActions::freezeInspectCandidates(const std::string& argChainId, const nlohmann::json& argActors) {
        // The same lists the server builds its inspect choices from. The player is always the speaker of a direct line.
        std::unordered_set<std::string> frozen{ReferenceResolver::toRid(PLAYER_FORM_ID)};
        if (argActors.is_object()) {
            for (const char* list : {"present", "companions", "nearby"}) {
                const auto found = argActors.find(list);
                if (found == argActors.end() || !found->is_array()) {
                    continue;
                }
                for (const auto& row : *found) {
                    const auto rid = row.is_object() ? row.find("rid") : row.end();
                    if (row.is_object() && rid != row.end() && rid->is_string()) {
                        frozen.insert(rid->get<std::string>());
                    }
                }
            }
        }
        std::lock_guard lock(mutex);
        if (argChainId.empty() || !activeChain || *activeChain != argChainId) {
            return;
        }
        candidateChain = argChainId;
        inspectCandidates = std::move(frozen);
    }

    bool DialogueActions::directChainCurrent(std::int64_t argMessageId, const char* argAction, const std::string& argChainId,
        std::optional<ActionReceipt>& argReceipt) {
        {
            std::lock_guard lock(mutex);
            if (!activeChain || *activeChain == argChainId) {
                return true;
            }
        }
        spdlog::info("dialogue_action_rejected message_id={} action={} reason=superseded chain_id={}", argMessageId, argAction, argChainId);
        if (argReceipt) {
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            argReceipt.reset();
        }
        return false;
    }

    void DialogueActions::clear() {
        // A load drops every inspect locally and forgets approach slots without clearing the new game.
        ActionReceipts::get().invalidate();
        ActorApproach::dropAll();
        std::vector<ActionReceipt> dropped;
        {
            std::lock_guard lock(mutex);
            activeChain.reset();
            askReply.reset();
            if (auto held = takeAskLocked()) {
                dropped.push_back(std::move(held->receipt));
            }
            candidateChain.clear();
            inspectCandidates.clear();
            for (auto& entry : pending) {
                if (auto receipt = takeReceipt(entry.second)) {
                    dropped.push_back(std::move(*receipt));
                }
            }
            pending.clear();
        }
        for (const auto& receipt : dropped) {
            ActionReceipts::get().discard(receipt);
        }
    }

    std::string DialogueActions::describe(RE::Actor* argTarget, const std::string& argTargetName) {
        // A living actor shows only what it wears and wields; a dead one is searched, gold included.
        const bool dead = argTarget->IsDead();
        const auto snapshot = ActorInventory::read(argTarget);
        std::string observation = argTargetName + (dead ? " is dead. Searching the body, you find: " : " is alive. You see them wearing or holding: ");
        bool any = false;
        bool complete = !snapshot.truncated;
        for (const auto& item : snapshot.items) {
            if ((!dead && !item.equipped) || item.name.empty() || item.count <= 0) {
                continue;
            }
            const auto entry = (any ? "; " : "") + item.name + (item.count > 1 ? " x" + std::to_string(item.count) : "");
            if (!appendBounded(observation, entry, OBSERVATION_BYTES - 64)) {
                complete = false;
                break;
            }
            any = true;
        }
        if (!any) {
            observation += dead ? "nothing" : "nothing notable";
        }
        if (dead && snapshot.gold > 0) {
            observation += "; " + std::to_string(snapshot.gold) + " gold";
        }
        observation += complete ? "." : "; and more you did not list.";
        return observation;
    }
}
