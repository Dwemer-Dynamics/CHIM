// Confirmed trading. See ConfirmedTrading.h.

#include "features/trading/ConfirmedTrading.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ItemEvents.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/ActorInventory.h"
#include "ui/ChatView.h"
#include "ui/ConfirmationView.h"
#include "ui/MasterMenuView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/BackgroundLifeView.h"
#include "ui/BrowserView.h"
#include "ui/ConfigManagerView.h"
#include "ui/UtilitiesView.h"

#include <algorithm>
#include <array>
#include <format>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // The box's buttons, in this order: the qualified box reports the first as 0 and the second as 1.
        constexpr auto BUTTON_YES = "Yes";
        constexpr auto BUTTON_CANCEL = "Cancel";
        constexpr std::int32_t ANSWER_YES = 0;
        constexpr std::int32_t ANSWER_CANCEL = 1;
        // Menus that own the screen; the box waits until none is open.
        constexpr std::array<std::string_view, 7> BLOCKING_MENUS = {RE::MessageBoxMenu::MENU_NAME, RE::DialogueMenu::MENU_NAME,
            RE::BarterMenu::MENU_NAME, RE::ContainerMenu::MENU_NAME, RE::GiftMenu::MENU_NAME, RE::Console::MENU_NAME, RE::LoadingMenu::MENU_NAME};

        constexpr auto WITHDRAWN_NOTICE = "That offer was withdrawn. Nothing changed.";
        constexpr auto CHANGED_NOTICE = "Things changed; nothing was bought.";
        constexpr auto DECLINED_NOTICE = "You declined. Nothing changed.";
        constexpr auto BLOCKED_NOTICE = "Trading stopped: the last sale could not be verified. Check your inventory.";
        constexpr auto UNDONE_NOTICE = "The sale could not be finished and was undone. Trading is stopped until you restart the game.";
        constexpr auto GOLD_BLOCKED_NOTICE = "Trading stopped: the last gold request could not be verified. Check your inventory.";
        constexpr auto GOLD_CHANGED_NOTICE = "Things changed; no gold was given.";
        constexpr auto GOLD_REFUSED_NOTICE = "No gold was given. Nothing changed.";
        constexpr auto GOLD_NOTICE = "gold_request_notice";

        // Receives the box's answer on whatever thread the menu uses and only queues it as plain data.
        class TradeBoxCallback final : public RE::IMessageBoxCallback {
        public:
            // Remembers which box this is and the load it was shown in.
            TradeBoxCallback(std::uint64_t argToken, std::uint64_t argBoxEpoch) : token(argToken), boxEpoch(argBoxEpoch) {
                pad0C = 0;
            }

            // SDK override: argMessage is the index of the pressed button.
            void operator()(std::uint8_t argMessage) override {
                ConfirmedTrading::get().queueAnswer(token, boxEpoch, static_cast<std::int32_t>(argMessage));
            }

        private:
            std::uint64_t token;
            std::uint64_t boxEpoch;
        };

        // True when argObject[argKey] is a string equal to argExpected.
        bool hasText(const nlohmann::json& argObject, const char* argKey, const std::string& argExpected) {
            const auto value = argObject.find(argKey);
            return value != argObject.end() && value->is_string() && value->get_ref<const std::string&>() == argExpected;
        }

        // True when argObject is exactly chain_id, owner_rid, character_id and amount. Any item field fails it.
        bool exactGoldRequest(const nlohmann::json& argObject) {
            return argObject.is_object() && argObject.size() == 4 && argObject.contains("chain_id") && argObject.contains("owner_rid") &&
                   argObject.contains("character_id") && argObject.contains("amount");
        }

        // True while argGeneration is still the live health answer that advertises take_gold_from_player.
        bool goldGenerationCurrent(const std::optional<std::uint64_t>& argGeneration) {
            return argGeneration && ServerHandshake::get().takeGoldFromPlayerGeneration() == argGeneration;
        }

        // The amount of an exact gold request, from 1 through MAX_PRICE, or nothing when it is not that integer.
        std::optional<std::int32_t> goldAmount(const nlohmann::json& argObject) {
            const auto amount = argObject.find("amount");
            if (amount == argObject.end() || !amount->is_number_integer()) {
                return std::nullopt;
            }
            if (amount->is_number_unsigned()) {
                const auto raw = amount->get<std::uint64_t>();
                if (raw < 1 || raw > static_cast<std::uint64_t>(ConfirmedTrading::MAX_PRICE)) {
                    return std::nullopt;
                }
                return static_cast<std::int32_t>(raw);
            }
            const auto raw = amount->get<std::int64_t>();
            if (raw < 1 || raw > ConfirmedTrading::MAX_PRICE) {
                return std::nullopt;
            }
            return static_cast<std::int32_t>(raw);
        }

        // True when argObject[argKey] is an integer equal to argExpected.
        bool hasInteger(const nlohmann::json& argObject, const char* argKey, std::int64_t argExpected) {
            const auto value = argObject.find(argKey);
            return value != argObject.end() && value->is_number_integer() && value->get<std::int64_t>() == argExpected;
        }

        // The loaded actor argHandle names, only while it is still argFormId.
        RE::Actor* resolveActor(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId) {
            const auto reference = argHandle.get();
            auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
            if (!actor || actor->GetFormID() != argFormId || RE::TESForm::LookupByID<RE::Actor>(argFormId) != actor) {
                return nullptr;
            }
            return actor;
        }

        // True while the player and argNpc can trade face to face: both alive and out of combat, the NPC
        // loaded and enabled, and within the distance a line can be heard.
        bool canTrade(RE::Actor& argNpc, RE::PlayerCharacter& argPlayer) {
            return !argNpc.IsDead() && argNpc.Is3DLoaded() && !argNpc.IsDisabled() && !argNpc.IsDeleted() && !argNpc.IsInCombat() &&
                   !argPlayer.IsDead() && !argPlayer.IsInCombat() && argPlayer.GetParentCell() &&
                   argPlayer.GetPosition().GetDistance(argNpc.GetPosition()) <= DialogueRequests::MAX_LISTENER_DISTANCE;
        }

        // The words for a check that refused a purchase or a gold request, with nothing moved.
        std::string refusalNotice(TradeTransfer::Refusal argRefusal, const TradeCommand& argCommand, std::int32_t argGold) {
            if (argCommand.kind == TradeKind::GOLD_REQUEST) {
                switch (argRefusal) {
                    case TradeTransfer::Refusal::NO_FUNDS:
                        return std::format("You don't have enough gold: {} asks for {} gold and you have {}.", argCommand.npcName, argCommand.amount, argGold);
                    default:
                        return "This payment can't be made safely right now. Nothing changed.";
                }
            }
            switch (argRefusal) {
                case TradeTransfer::Refusal::NO_FUNDS:
                    return std::format("You don't have enough gold: {} costs {} gold and you have {}.", argCommand.itemName, argCommand.price, argGold);
                case TradeTransfer::Refusal::ITEM_NOT_PLAIN:
                    return std::format("{}'s {} can't be sold this way yet.", argCommand.npcName, argCommand.itemName);
                case TradeTransfer::Refusal::PLAYER_ITEM_NOT_PLAIN:
                    return std::format("Your existing {} stack cannot accept this purchase. Nothing changed.", argCommand.itemName);
                default:
                    return "This sale can't be made safely right now. Nothing changed.";
            }
        }
    }

    ConfirmedTrading& ConfirmedTrading::get() {
        // One instance for the process, created on first use.
        static ConfirmedTrading instance;
        return instance;
    }

    bool ConfirmedTrading::install() {
        // Checked once here, never on a player update. The box comes from the game's own factory, so
        // its unnamed fields keep the game's defaults.
        if (!ConfirmationView::supportsNativeBox()) {
            spdlog::info("confirmed_trading_unavailable reason=runtime_version");
            return false;
        }
        const auto* factory = RE::MessageDataFactoryManager::GetSingleton();
        const auto* strings = RE::InterfaceStrings::GetSingleton();
        if (!factory || !strings || !factory->GetCreator<RE::MessageBoxData>(strings->messageBoxData) || !TradeTransfer::goldForm()) {
            spdlog::warn("confirmed_trading_unavailable reason=message_box_or_gold_missing");
            return false;
        }
        installed = true;
        spdlog::info("confirmed_trading_installed");
        return true;
    }

    bool ConfirmedTrading::offer(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
        std::optional<std::uint64_t> argGoldGeneration) {
        // Every new line closes the earlier offer, drops a taken one (including a two-step sale still
        // waiting on its reply) and withdraws a purchase waiting for an answer. The ticket must still
        // be current when the offer is published, so a cancellation in between wins.
        std::uint64_t ticket = 0;
        {
            std::lock_guard lock(mutex);
            openOffer.reset();
            queued.reset();
            awaitingPlayback.reset();
            replyPlayback.reset();
            commandQueued = false;
            ticket = ++fence;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!available.load() || !ActorCondition::onMainThread() || blocked || !player || !LoadEpoch::matches(argSession) ||
            argListener.IsPlayerRef() || !canTrade(argListener, *player)) {
            return false;
        }
        const auto npcName = Text::limit(Text::from(argListener.GetDisplayFullName()), MAX_NAME_BYTES);
        const auto rid = ReferenceResolver::toRid(argListener.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        if (npcName.empty() || !agent || agent->state != Agent::State::MANAGED || agent->sessionId != argSession.sessionId || agent->characterId <= 0) {
            return false;
        }
        const RE::ObjectRefHandle handle(static_cast<RE::TESObjectREFR*>(&argListener));
        std::lock_guard lock(mutex);
        if (fence.load() != ticket || !LoadEpoch::matches(argSession)) {
            return false;
        }
        openOffer = Offer{argChainId, argSession, handle, argListener.GetFormID(), npcName, rid, agent->characterId,
            Clock::now() + OFFER_LIFETIME, argGoldGeneration};
        return true;
    }

    void ConfirmedTrading::disallowGold(const std::string& argChainId) {
        // The gold flag was removed after the offer was published. The sale on this line stays open.
        std::lock_guard lock(mutex);
        if (openOffer && openOffer->chainId == argChainId) {
            openOffer->goldGeneration.reset();
        }
    }

    void ConfirmedTrading::withdrawOffer(const std::string& argChainId) {
        // Only the offer of that line; a newer line already replaced an older one.
        std::lock_guard lock(mutex);
        if (openOffer && openOffer->chainId == argChainId) {
            openOffer.reset();
        }
        if (awaitingPlayback && awaitingPlayback->chainId == argChainId) {
            awaitingPlayback.reset();
        }
        if (replyPlayback && replyPlayback->chainId == argChainId) {
            replyPlayback.reset();
        }
    }

    std::optional<TradeCommand> ConfirmedTrading::takeReplyOffer(const nlohmann::json& argResult, const SpeechLine& argLine,
        const std::string& argSessionId) {
        // The direct sale or gold request still rides on the reply's first segment and that line's speaker.
        return takeBoundOffer(argResult, argLine.chainId, argLine.requestId, argLine.speakerId, argSessionId, true);
    }

    std::optional<TradeCommand> ConfirmedTrading::takeBoundOffer(const nlohmann::json& argResult, const std::string& argChainId,
        const std::string& argRequestId, RE::FormID argSpeakerId, const std::string& argSessionId, bool argRequireSegment) {
        // A sale and a gold request are different fields. Both at once close this line's offer and take
        // neither; one is never read as the other. A missing field leaves the offer open. A message of
        // another line leaves it open. A matching field of the wrong shape closes it and takes nothing.
        const auto sale = argResult.find(RESULT_FIELD);
        const auto gold = argResult.find(GOLD_RESULT_FIELD);
        const bool hasSale = sale != argResult.end();
        const bool hasGold = gold != argResult.end();
        if (!hasSale && !hasGold) {
            return std::nullopt;
        }
        const bool goldOnly = hasGold && !hasSale;
        std::lock_guard lock(mutex);
        if (hasSale && hasGold) {
            const bool thisLine = openOffer && argChainId == openOffer->chainId;
            if (thisLine) {
                openOffer.reset();
            }
            const bool alreadyHeld = awaitingPlayback && awaitingPlayback->chainId == argChainId;
            const char* saleReason = thisLine || alreadyHeld ? "simultaneous_gold" : "no_matching_offer";
            const char* goldReason = thisLine || alreadyHeld ? "simultaneous_sale" : "no_matching_offer";
            spdlog::info("trade_offer_rejected reason={} chain_id={}", saleReason, argChainId);
            spdlog::info("gold_request_rejected reason={} chain_id={}", goldReason, argChainId);
            return std::nullopt;
        }
        if (goldOnly && openOffer && argChainId == openOffer->chainId && !goldGenerationCurrent(openOffer->goldGeneration)) {
            // The request did not offer gold, or that server capability has since changed. The sale stays open.
            spdlog::info("gold_request_rejected reason=not_offered chain_id={}", argChainId);
            return std::nullopt;
        }
        const auto offered = goldOnly ? gold : sale;
        if (!openOffer || !offered->is_object() || argChainId != openOffer->chainId || !hasText(*offered, "chain_id", openOffer->chainId)) {
            // The action message may already be holding this transfer while the reply is still queued.
            const bool alreadyHeld = awaitingPlayback && awaitingPlayback->chainId == argChainId;
            if (!alreadyHeld) {
                if (goldOnly) {
                    spdlog::info("gold_request_rejected reason=no_matching_offer chain_id={}", argChainId);
                } else {
                    spdlog::info("trade_offer_rejected reason=no_matching_offer chain_id={}", argChainId);
                }
            } else if (goldOnly && awaitingPlayback->kind != TradeKind::GOLD_REQUEST) {
                spdlog::info("gold_request_rejected reason=sale_pending chain_id={}", argChainId);
            } else if (!goldOnly && awaitingPlayback->kind == TradeKind::GOLD_REQUEST) {
                spdlog::info("trade_offer_rejected reason=gold_pending chain_id={}", argChainId);
            }
            return std::nullopt;
        }
        const auto open = std::move(*openOffer);
        openOffer.reset();
        const auto segment = argResult.find("segment");
        const bool firstSegment = !argRequireSegment || (segment != argResult.end() && segment->is_object() && hasInteger(*segment, "index", 0));
        const bool speakerMatches = !argRequireSegment || (ReferenceResolver::toRid(argSpeakerId) == open.rid && argSpeakerId == open.formId &&
            hasInteger(argResult, "speaker_character_id", open.characterId));
        const bool actionOwner = argRequireSegment || (hasText(argResult, "owner_rid", open.rid) && hasInteger(argResult, "character_id", open.characterId));
        if (!firstSegment || !speakerMatches || !actionOwner || !hasText(*offered, "owner_rid", open.rid) ||
            !hasInteger(*offered, "character_id", open.characterId) || argSessionId != open.session.sessionId ||
            !LoadEpoch::matches(open.session) || Clock::now() >= open.expires) {
            if (goldOnly) {
                spdlog::info("gold_request_rejected reason=binding_mismatch chain_id={}", argChainId);
            } else {
                spdlog::info("trade_offer_rejected reason=binding_mismatch chain_id={}", argChainId);
            }
            return std::nullopt;
        }
        if (goldOnly) {
            // The amount is the only value the server chooses. Item name, count and price are not read.
            const auto amount = exactGoldRequest(*offered) ? goldAmount(*offered) : std::nullopt;
            if (!amount) {
                spdlog::info("gold_request_rejected reason=invalid_offer chain_id={}", argChainId);
                return std::nullopt;
            }
            TradeCommand command{open.session, open.actor, open.formId, open.npcName, open.chainId, argRequestId, {},
                0, open.characterId, open.expires, fence.load()};
            command.kind = TradeKind::GOLD_REQUEST;
            command.amount = *amount;
            command.goldGeneration = open.goldGeneration;
            return command;
        }
        const auto item = offered->find("item_name");
        const auto price = offered->find("price");
        if (!hasInteger(*offered, "count", ITEM_COUNT) || item == offered->end() || !item->is_string() ||
            item->get_ref<const std::string&>().empty() || item->get_ref<const std::string&>().size() > MAX_NAME_BYTES ||
            price == offered->end() || !price->is_number_integer() || price->get<std::int64_t>() < 1 || price->get<std::int64_t>() > MAX_PRICE) {
            spdlog::info("trade_offer_rejected reason=invalid_offer chain_id={}", argChainId);
            return std::nullopt;
        }
        return TradeCommand{open.session, open.actor, open.formId, open.npcName, open.chainId, argRequestId, item->get<std::string>(),
            static_cast<std::int32_t>(price->get<std::int64_t>()), open.characterId, open.expires, fence.load()};
    }

    void ConfirmedTrading::takeActionOffer(const nlohmann::json& argResult, const std::string& argChainId, const std::string& argRequestId,
        const std::string& argSessionId) {
        // The sale or gold request is bound here, once. Playback may already have been accepted, or it
        // may still be waiting behind earlier lines in the ordered fetch queue.
        if (argRequestId.empty()) {
            return;
        }
        auto command = takeBoundOffer(argResult, argChainId, argRequestId, 0, argSessionId, false);
        if (!command) {
            return;
        }
        std::optional<TradeCommand> ready;
        {
            std::lock_guard lock(mutex);
            ready = joinPlayback(std::move(*command));
        }
        if (ready) {
            queue(std::move(*ready));
        }
    }

    void ConfirmedTrading::noteReplyPlayback(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
        RE::FormID argSpeakerId, std::int64_t argCharacterId, bool argAccepted) {
        // Only the bound seller's first playback result can settle this offer.
        std::optional<TradeCommand> ready;
        {
            std::lock_guard lock(mutex);
            if (replyPlayback || argRequestId.empty()) {
                return;
            }
            const bool offered = openOffer && openOffer->chainId == argChainId && openOffer->session.sessionId == argSessionId &&
                openOffer->formId == argSpeakerId && openOffer->characterId == argCharacterId;
            const bool waiting = awaitingPlayback && awaitingPlayback->chainId == argChainId &&
                awaitingPlayback->session.sessionId == argSessionId && awaitingPlayback->formId == argSpeakerId &&
                awaitingPlayback->characterId == argCharacterId && awaitingPlayback->requestId == argRequestId;
            if (!offered && !waiting) {
                return;
            }
            replyPlayback = ReplyPlayback{argChainId, argRequestId, argSessionId, argSpeakerId, fence.load(), argAccepted};
            if (waiting) {
                auto held = std::move(*awaitingPlayback);
                awaitingPlayback.reset();
                ready = joinPlayback(std::move(held));
            }
        }
        if (ready) {
            queue(std::move(*ready));
        }
    }

    std::optional<TradeCommand> ConfirmedTrading::joinPlayback(TradeCommand argCommand) {
        // A cancellation or a load since the sale was taken drops it. Until the reply is seen, the sale
        // waits; an accepted reply of this same request is ready to queue.
        const bool gold = argCommand.kind == TradeKind::GOLD_REQUEST;
        if (argCommand.fence != fence.load() || !LoadEpoch::matches(argCommand.session) || Clock::now() >= argCommand.expires) {
            const char* reason = argCommand.fence != fence.load() ? "cancelled" : "stale";
            if (gold) {
                spdlog::info("gold_request_rejected reason={} chain_id={}", reason, argCommand.chainId);
            } else {
                spdlog::info("trade_offer_rejected reason={} chain_id={}", reason, argCommand.chainId);
            }
            return std::nullopt;
        }
        if (replyPlayback && replyPlayback->fence != fence.load()) {
            replyPlayback.reset();
        }
        if (!replyPlayback || replyPlayback->chainId != argCommand.chainId || replyPlayback->fence != argCommand.fence) {
            awaitingPlayback = std::move(argCommand);
            if (awaitingPlayback->kind == TradeKind::GOLD_REQUEST) {
                spdlog::info("gold_request_held reason=reply_pending chain_id={}", awaitingPlayback->chainId);
            } else {
                spdlog::info("trade_offer_held reason=reply_pending chain_id={}", awaitingPlayback->chainId);
            }
            return std::nullopt;
        }
        const bool sameReply = replyPlayback->accepted && replyPlayback->requestId == argCommand.requestId &&
            replyPlayback->sessionId == argCommand.session.sessionId && replyPlayback->speakerId == argCommand.formId;
        if (!sameReply) {
            const char* reason = replyPlayback->accepted ? "stale" : "missed";
            if (gold) {
                spdlog::info("gold_request_rejected reason={} chain_id={}", reason, argCommand.chainId);
            } else {
                spdlog::info("trade_offer_rejected reason={} chain_id={}", reason, argCommand.chainId);
            }
            return std::nullopt;
        }
        return argCommand;
    }

    void ConfirmedTrading::queue(TradeCommand argCommand) {
        // A cancellation since the offer was taken already dropped it.
        std::lock_guard lock(mutex);
        if (argCommand.fence != fence.load()) {
            if (argCommand.kind == TradeKind::GOLD_REQUEST) {
                spdlog::info("gold_request_rejected reason=cancelled chain_id={}", argCommand.chainId);
            } else {
                spdlog::info("trade_offer_rejected reason=cancelled chain_id={}", argCommand.chainId);
            }
            return;
        }
        if (argCommand.kind == TradeKind::GOLD_REQUEST) {
            spdlog::info("gold_request_taken amount={} chain_id={} request_id={}", argCommand.amount, argCommand.chainId, argCommand.requestId);
        } else {
            spdlog::info("trade_offer_taken price={} chain_id={} request_id={}", argCommand.price, argCommand.chainId, argCommand.requestId);
        }
        queued = std::move(argCommand);
        commandQueued = true;
    }

    void ConfirmedTrading::cancelPending(const char* argReason) {
        // Raising the fence also withdraws a taken offer and the purchase waiting for an answer; the
        // player update notices it before anything moves.
        std::lock_guard lock(mutex);
        const bool goldCommand = (queued && queued->kind == TradeKind::GOLD_REQUEST) ||
            (awaitingPlayback && awaitingPlayback->kind == TradeKind::GOLD_REQUEST);
        const bool saleCommand = openOffer.has_value() || (queued && queued->kind != TradeKind::GOLD_REQUEST) ||
            (awaitingPlayback && awaitingPlayback->kind != TradeKind::GOLD_REQUEST);
        if (goldCommand) {
            spdlog::info("gold_request_cancelled reason={}", argReason);
        }
        if (saleCommand) {
            spdlog::info("trade_offer_cancelled reason={}", argReason);
        }
        openOffer.reset();
        queued.reset();
        awaitingPlayback.reset();
        replyPlayback.reset();
        commandQueued = false;
        ++fence;
    }

    void ConfirmedTrading::queueAnswer(std::uint64_t argToken, std::uint64_t argBoxEpoch, std::int32_t argAnswer) {
        // Plain data only; the first answer waiting is kept and any other dropped, so nothing can be
        // answered twice in one update.
        std::lock_guard lock(mutex);
        spdlog::info("trade_box_answered token={} answer={} box_epoch={}", argToken, argAnswer, argBoxEpoch);
        if (pendingAnswer) {
            spdlog::info("trade_box_answer_dropped token={} reason=answer_pending", argToken);
            return;
        }
        pendingAnswer = Answer{argToken, argBoxEpoch, argAnswer};
        answerQueued = true;
    }

    void ConfirmedTrading::onPlayerUpdate(RE::PlayerCharacter& argPlayer) {
        // Idle cost: a few atomic reads, a thread id check and an empty optional. An answer is handled
        // before a new offer, so it is judged against the purchase its box showed.
        if (!available.load() || !ActorCondition::onMainThread() || (!commandQueued.load() && !answerQueued.load() && !proposal)) {
            return;
        }
        if (answerQueued.load()) {
            std::optional<Answer> taken;
            {
                std::lock_guard lock(mutex);
                taken = std::exchange(pendingAnswer, std::nullopt);
                answerQueued = false;
            }
            if (taken) {
                answer(*taken, argPlayer);
            }
        }
        if (commandQueued.load()) {
            std::optional<TradeCommand> command;
            {
                std::lock_guard lock(mutex);
                command = std::exchange(queued, std::nullopt);
                commandQueued = false;
            }
            if (command) {
                prepare(*command, argPlayer);
            }
        }
        if (proposal) {
            present(argPlayer);
        }
    }

    void ConfirmedTrading::prepare(const TradeCommand& argCommand, RE::PlayerCharacter& argPlayer) {
        // The item is found by its exact name once, here; a later step never looks for another one.
        // One bounded read of the NPC's whole inventory, then filtered reads of the four stacks.
        if (proposal) {
            dropProposal("replaced", WITHDRAWN_NOTICE);
        }
        if (argCommand.kind == TradeKind::GOLD_REQUEST) {
            prepareGold(argCommand, argPlayer);
            return;
        }
        if (argCommand.fence != fence.load() || !LoadEpoch::matches(argCommand.session)) {
            spdlog::info("trade_offer_refused reason=stale chain_id={}", argCommand.chainId);
            return;
        }
        if (blocked) {
            notify(BLOCKED_NOTICE);
            return;
        }
        if (Clock::now() >= argCommand.expires) {
            spdlog::info("trade_offer_refused reason=expired chain_id={}", argCommand.chainId);
            notify(std::format("{}'s offer expired. Nothing changed.", argCommand.npcName));
            return;
        }
        auto* npc = resolveActor(argCommand.actor, argCommand.formId);
        if (!npc || !canTrade(*npc, argPlayer)) {
            spdlog::info("trade_offer_refused reason=npc_unavailable chain_id={}", argCommand.chainId);
            notify(std::format("{} can't trade right now. Nothing changed.", argCommand.npcName));
            return;
        }
        auto inventory = npc->GetInventory();
        if (inventory.size() > ActorInventory::DEFAULT_LIMIT) {
            spdlog::info("trade_offer_refused reason=inventory_too_large stacks={} chain_id={}", inventory.size(), argCommand.chainId);
            notify(std::format("{} carries too much to sell this way. Nothing changed.", argCommand.npcName));
            return;
        }
        RE::TESBoundObject* item = nullptr;
        std::size_t matches = 0;
        for (const auto& [object, data] : inventory) {
            if (!object || data.first <= 0 || object->IsGold()) {
                continue;
            }
            auto* entry = data.second.get();
            auto name = entry ? Text::from(entry->GetDisplayName()) : std::string();
            if (name.empty()) {
                name = Text::from(object->GetName());
            }
            if (name == argCommand.itemName) {
                ++matches;
                item = object;
            }
        }
        if (matches != 1) {
            spdlog::info("trade_offer_refused reason={} chain_id={}", matches == 0 ? "unknown_item" : "ambiguous_item", argCommand.chainId);
            notify(matches == 0 ? std::format("{} has no {} to sell. Nothing changed.", argCommand.npcName, argCommand.itemName)
                                : std::format("{} has more than one kind of {}, so it can't be sold this way. Nothing changed.", argCommand.npcName,
                                      argCommand.itemName));
            return;
        }
        // Only an ordinary playable object whose own name is the offered one; a renamed or special stack
        // is refused, never edited.
        const bool unplayable = (item->IsArmor() || item->IsWeapon() || item->IsAmmo()) && !item->GetPlayable();
        if (item->Is(RE::FormType::LeveledItem) || item->IsDeleted() || unplayable || Text::from(item->GetName()) != argCommand.itemName) {
            spdlog::info("trade_offer_refused reason=unsupported_item item={:08X} chain_id={}", item->GetFormID(), argCommand.chainId);
            notify(std::format("{}'s {} can't be sold this way yet.", argCommand.npcName, argCommand.itemName));
            return;
        }
        const auto parties = resolveParties(argCommand, item->GetFormID(), argPlayer);
        if (!parties) {
            notify(std::format("{} can't trade right now. Nothing changed.", argCommand.npcName));
            return;
        }
        const auto stacks = TradeTransfer::capture(*parties);
        const auto refusal = TradeTransfer::check(stacks, argCommand.price);
        if (refusal != TradeTransfer::Refusal::NONE) {
            spdlog::info("trade_offer_refused reason=check_{} item={:08X} stacks=({}) chain_id={}", static_cast<int>(refusal), item->GetFormID(),
                TradeTransfer::describe(stacks), argCommand.chainId);
            notify(refusalNotice(refusal, argCommand, stacks.playerGold.total));
            return;
        }
        proposal = Proposal{argCommand, item->GetFormID(), ++lastToken, false, false, {}, stacks};
        spdlog::info("trade_proposal_ready token={} item={:08X} price={} chain_id={}", proposal->token, proposal->itemId, argCommand.price, argCommand.chainId);
    }

    void ConfirmedTrading::prepareGold(const TradeCommand& argCommand, RE::PlayerCharacter& argPlayer) {
        // The amount stays the one the offer stored. Gold001 is resolved by its form; the NPC's other
        // inventory is not read, and nothing is moved until the player accepts.
        if (argCommand.fence != fence.load() || !LoadEpoch::matches(argCommand.session)) {
            spdlog::info("gold_request_refused reason=stale chain_id={}", argCommand.chainId);
            return;
        }
        if (!goldGenerationCurrent(argCommand.goldGeneration)) {
            spdlog::info("gold_request_refused reason=capability chain_id={}", argCommand.chainId);
            notify(std::format("{} can't take gold right now. Nothing changed.", argCommand.npcName), GOLD_NOTICE);
            return;
        }
        if (blocked) {
            notify(BLOCKED_NOTICE, GOLD_NOTICE);
            return;
        }
        if (argCommand.amount < 1 || argCommand.amount > MAX_PRICE) {
            spdlog::info("gold_request_refused reason=invalid_amount amount={} chain_id={}", argCommand.amount, argCommand.chainId);
            notify("This payment can't be made safely right now. Nothing changed.", GOLD_NOTICE);
            return;
        }
        if (Clock::now() >= argCommand.expires) {
            spdlog::info("gold_request_refused reason=expired chain_id={}", argCommand.chainId);
            notify(std::format("{}'s request for {} gold expired. Nothing changed.", argCommand.npcName, argCommand.amount), GOLD_NOTICE);
            return;
        }
        if (!TradeTransfer::goldForm()) {
            spdlog::info("gold_request_refused reason=gold_form chain_id={}", argCommand.chainId);
            notify(std::format("{} can't take gold right now. Nothing changed.", argCommand.npcName), GOLD_NOTICE);
            return;
        }
        const auto parties = resolveGold(argCommand, argPlayer);
        if (!parties) {
            spdlog::info("gold_request_refused reason=npc_unavailable chain_id={}", argCommand.chainId);
            notify(std::format("{} can't trade right now. Nothing changed.", argCommand.npcName), GOLD_NOTICE);
            return;
        }
        TradeStacks stacks;
        stacks.playerGold = TradeTransfer::captureOne(parties->player, parties->gold);
        stacks.npcGold = TradeTransfer::captureOne(parties->npc, parties->gold);
        const auto refusal = TradeTransfer::checkGold(stacks.playerGold, stacks.npcGold, argCommand.amount);
        if (refusal != TradeTransfer::Refusal::NONE) {
            spdlog::info("gold_request_refused reason=check_{} amount={} stacks=({}) chain_id={}", static_cast<int>(refusal), argCommand.amount,
                TradeTransfer::describeGold(stacks.playerGold, stacks.npcGold), argCommand.chainId);
            notify(refusalNotice(refusal, argCommand, stacks.playerGold.total), GOLD_NOTICE);
            return;
        }
        proposal = Proposal{argCommand, 0, ++lastToken, false, false, {}, stacks};
        spdlog::info("gold_proposal_ready token={} amount={} chain_id={}", proposal->token, argCommand.amount, argCommand.chainId);
    }

    void ConfirmedTrading::present(RE::PlayerCharacter& argPlayer) {
        // A gold request has its own dialog and notices. The sale below is unchanged.
        if (proposal->command.kind == TradeKind::GOLD_REQUEST) {
            presentGold(argPlayer);
            return;
        }
        // While the chat or utilities window is open, or another menu owns the screen, the box waits
        // within the offer's lifetime; the chat is told once how to answer. A shown box only waits for its answer.
        auto& waiting = *proposal;
        const auto& command = waiting.command;
        const auto now = Clock::now();
        if (command.fence != fence.load() || !LoadEpoch::matches(command.session)) {
            dropProposal("cancelled", WITHDRAWN_NOTICE);
            return;
        }
        if (waiting.shown) {
            if (now >= waiting.confirmBy) {
                dropProposal("expired", std::format("{}'s offer expired. Nothing changed.", command.npcName));
            } else if (waiting.inDialog && !ConfirmationView::isAnswerable(waiting.token)) {
                // A game menu, a pause or a reloaded page interrupted the dialog: it is never applied later.
                dropProposal("interrupted", WITHDRAWN_NOTICE);
            }
            return;
        }
        if (now >= command.expires) {
            notify(std::format("{}'s offer expired. Nothing changed.", command.npcName));
            dropProposal("expired", {});
            return;
        }
        if (ChatView::isVisible()) {
            if (!waiting.chatNoticeSent) {
                waiting.chatNoticeSent = true;
                notify(std::format("{} offers {} {} for {} gold. Close the chat to answer.", command.npcName, ITEM_COUNT, command.itemName, command.price));
            }
            return;
        }
        if (UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() || BackgroundLifeView::isVisible() || BrowserView::isVisible() || ConfigManagerView::isVisible()) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (!ui || ui->GameIsPaused() || std::ranges::any_of(BLOCKING_MENUS, [ui](std::string_view argMenu) { return ui->IsMenuOpen(argMenu); })) {
            return;
        }

        // The box describes the stacks as they are now; Yes later requires exactly these.
        const auto parties = resolveParties(command, waiting.itemId, argPlayer);
        if (!parties) {
            notify(std::format("{} can't trade right now. Nothing changed.", command.npcName));
            dropProposal("npc_unavailable", {});
            return;
        }
        auto stacks = TradeTransfer::capture(*parties);
        const auto refusal = TradeTransfer::check(stacks, command.price);
        if (refusal != TradeTransfer::Refusal::NONE) {
            notify(refusalNotice(refusal, command, stacks.playerGold.total));
            dropProposal("check_failed", {});
            return;
        }
        // The CHIM dialog's Buy button already asks, so only the game's Yes/No box repeats the question.
        const auto body = std::format("{} offers to sell you {} {} for {} gold.\n\nYou have {} gold.", command.npcName,
            ITEM_COUNT, command.itemName, command.price, stacks.playerGold.total);
        const auto boxBody = body + std::format("\n\nBuy {} {} from {} for {} gold?", ITEM_COUNT, command.itemName, command.npcName, command.price);
        // The CHIM dialog asks when it can own the screen; it has given its focus back before its
        // answer is queued. Otherwise the game's box asks, so only one of the two is ever shown.
        const bool inDialog = !REL::Module::IsVR() && ConfirmationView::open(waiting.token, command.session.localEpoch, body,
            [](std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
                ConfirmedTrading::get().queueAnswer(argToken, argEpoch, argAccepted ? ANSWER_YES : ANSWER_CANCEL);
            });
        if (!inDialog && !showBox(boxBody, waiting.token, command.session.localEpoch)) {
            notify("The offer could not be shown. Nothing changed.");
            dropProposal("box_unavailable", {});
            return;
        }
        waiting.before = std::move(stacks);
        waiting.shown = true;
        waiting.inDialog = inDialog;
        waiting.confirmBy = now + CONFIRM_LIFETIME;
        spdlog::info("trade_box_shown token={} dialog={} before=({})", waiting.token, inDialog, TradeTransfer::describe(waiting.before));
    }

    void ConfirmedTrading::presentGold(RE::PlayerCharacter& argPlayer) {
        // The same wait as a sale: chat, menus, pause and the offer lifetime. The question names the
        // stored amount and the same NPC, then keeps the gold stacks the player was shown.
        auto& waiting = *proposal;
        const auto& command = waiting.command;
        const auto now = Clock::now();
        if (command.fence != fence.load() || !LoadEpoch::matches(command.session)) {
            dropProposal("cancelled", WITHDRAWN_NOTICE);
            return;
        }
        if (!goldGenerationCurrent(command.goldGeneration)) {
            // A box already up is closed with this notice. One not shown yet is told here.
            if (!waiting.shown) {
                notify(std::format("{} can't take gold right now. Nothing changed.", command.npcName), GOLD_NOTICE);
            }
            dropProposal("capability", std::format("{} can't take gold right now. Nothing changed.", command.npcName));
            return;
        }
        if (waiting.shown) {
            if (now >= waiting.confirmBy) {
                dropProposal("expired", std::format("{}'s request for {} gold expired. Nothing changed.", command.npcName, command.amount));
            } else if (waiting.inDialog && !ConfirmationView::isAnswerable(waiting.token, ConfirmationView::Kind::PAYMENT)) {
                dropProposal("interrupted", WITHDRAWN_NOTICE);
            }
            return;
        }
        if (now >= command.expires) {
            notify(std::format("{}'s request for {} gold expired. Nothing changed.", command.npcName, command.amount), GOLD_NOTICE);
            dropProposal("expired", {});
            return;
        }
        if (ChatView::isVisible()) {
            if (!waiting.chatNoticeSent) {
                waiting.chatNoticeSent = true;
                notify(std::format("{} asks you for {} gold. Close the chat to answer.", command.npcName, command.amount), GOLD_NOTICE);
            }
            return;
        }
        if (UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() || BackgroundLifeView::isVisible() || BrowserView::isVisible() || ConfigManagerView::isVisible()) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (!ui || ui->GameIsPaused() || std::ranges::any_of(BLOCKING_MENUS, [ui](std::string_view argMenu) { return ui->IsMenuOpen(argMenu); })) {
            return;
        }
        const auto parties = resolveGold(command, argPlayer);
        if (!parties) {
            notify(std::format("{} can't trade right now. Nothing changed.", command.npcName), GOLD_NOTICE);
            dropProposal("npc_unavailable", {});
            return;
        }
        TradeStacks stacks;
        stacks.playerGold = TradeTransfer::captureOne(parties->player, parties->gold);
        stacks.npcGold = TradeTransfer::captureOne(parties->npc, parties->gold);
        const auto refusal = TradeTransfer::checkGold(stacks.playerGold, stacks.npcGold, command.amount);
        if (refusal != TradeTransfer::Refusal::NONE) {
            spdlog::info("gold_request_refused token={} reason=check_{} amount={} stacks=({})", waiting.token, static_cast<int>(refusal),
                command.amount, TradeTransfer::describeGold(stacks.playerGold, stacks.npcGold));
            notify(refusalNotice(refusal, command, stacks.playerGold.total), GOLD_NOTICE);
            dropProposal("check_failed", {});
            return;
        }
        // As for a sale, only the game's Yes/No box repeats the question.
        const auto body = std::format("{} asks you for {} gold.\n\nYou have {} gold.", command.npcName, command.amount, stacks.playerGold.total);
        const auto boxBody = body + std::format("\n\nGive {} gold to {}?", command.amount, command.npcName);
        const bool inDialog = !REL::Module::IsVR() && ConfirmationView::openPayment(waiting.token, command.session.localEpoch, body,
            [](std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
                ConfirmedTrading::get().queueAnswer(argToken, argEpoch, argAccepted ? ANSWER_YES : ANSWER_CANCEL);
            });
        if (!inDialog && !showBox(boxBody, waiting.token, command.session.localEpoch)) {
            notify("The offer could not be shown. Nothing changed.", GOLD_NOTICE);
            dropProposal("box_unavailable", {});
            return;
        }
        waiting.before = std::move(stacks);
        waiting.shown = true;
        waiting.inDialog = inDialog;
        waiting.confirmBy = now + CONFIRM_LIFETIME;
        spdlog::info("gold_box_shown token={} dialog={} amount={} player_gold={} npc_gold={}", waiting.token, inDialog, command.amount,
            waiting.before.playerGold.total, waiting.before.npcGold.total);
    }

    void ConfirmedTrading::answer(const Answer& argAnswer, RE::PlayerCharacter& argPlayer) {
        // A gold answer never enters the purchase path, so a sale cannot be paid as a gold request.
        // A stale gold box is answered here too; a stale purchase box stays on the sale path.
        const bool goldProposal = proposal && proposal->command.kind == TradeKind::GOLD_REQUEST && proposal->shown && proposal->token == argAnswer.token;
        const bool goldStale = staleBox && staleBox->gold && staleBox->token == argAnswer.token;
        if (goldProposal || goldStale) {
            answerGold(argAnswer, argPlayer);
            return;
        }
        // Only the answer of the box on screen for the waiting purchase counts, once. The purchase is
        // taken out before anything else, and a box whose purchase was withdrawn only gets a notice.
        if (!proposal || !proposal->shown || proposal->token != argAnswer.token) {
            if (staleBox && !staleBox->gold && staleBox->token == argAnswer.token) {
                notify(staleBox->notice);
                staleBox.reset();
            }
            spdlog::info("trade_box_answer_ignored token={} reason=no_matching_purchase", argAnswer.token);
            return;
        }
        const auto taken = std::move(*proposal);
        proposal.reset();
        const auto& command = taken.command;
        if (argAnswer.value != ANSWER_YES) {
            spdlog::info("trade_declined token={} answer={}", taken.token, argAnswer.value);
            notify(DECLINED_NOTICE);
            return;
        }
        if (argAnswer.boxEpoch != command.session.localEpoch || command.fence != fence.load() || !LoadEpoch::matches(command.session)) {
            spdlog::info("trade_confirm_refused token={} reason=withdrawn", taken.token);
            notify(WITHDRAWN_NOTICE);
            return;
        }
        if (Clock::now() >= taken.confirmBy) {
            spdlog::info("trade_confirm_refused token={} reason=expired", taken.token);
            notify(std::format("{}'s offer expired. Nothing changed.", command.npcName));
            return;
        }
        if (blocked) {
            notify(BLOCKED_NOTICE);
            return;
        }
        const auto parties = resolveParties(command, taken.itemId, argPlayer);
        if (!parties) {
            spdlog::info("trade_confirm_refused token={} reason=npc_unavailable", taken.token);
            notify(std::format("{} can't trade right now. Nothing changed.", command.npcName));
            return;
        }
        const auto before = TradeTransfer::capture(*parties);
        if (before != taken.before || TradeTransfer::check(before, command.price) != TradeTransfer::Refusal::NONE) {
            spdlog::info("trade_confirm_refused token={} reason=changed now=({})", taken.token, TradeTransfer::describe(before));
            notify(CHANGED_NOTICE);
            return;
        }
        // A cancellation up to here wins. Once the first item moves, the purchase finishes or stops on
        // its own checks; a later cancellation is only logged.
        if (command.fence != fence.load()) {
            notify(WITHDRAWN_NOTICE);
            return;
        }
        const auto sameParties = [this, &command, &taken, &parties, &argPlayer]() {
            const auto again = resolveParties(command, taken.itemId, argPlayer);
            return again && again->player == parties->player && again->npc == parties->npc && again->item == parties->item && again->gold == parties->gold;
        };
        spdlog::info("trade_purchase_begin token={} npc={:08X} item={:08X} price={} before=({})", taken.token, command.formId, taken.itemId, command.price,
            TradeTransfer::describe(before));
        const auto result = TradeTransfer::buy(*parties, before, command.price, sameParties);
        if (command.fence != fence.load()) {
            spdlog::info("trade_cancelled_during_purchase token={}", taken.token);
        }
        switch (result) {
            case TradeTransfer::Result::COMPLETED:
                spdlog::info("trade_purchase_completed token={} item={:08X} price={}", taken.token, taken.itemId, command.price);
                notify(std::format("Bought {} {} from {} for {} gold.", ITEM_COUNT, command.itemName, command.npcName, command.price));
                // The NPC's next reply knows about the purchase, as after one in the BarterMenu.
                ItemEvents::reportPurchase(*parties->npc, taken.itemId, ITEM_COUNT, command.price);
                break;
            case TradeTransfer::Result::REFUSED:
                notify(CHANGED_NOTICE);
                break;
            case TradeTransfer::Result::UNDONE:
                blocked = true;
                notify(UNDONE_NOTICE);
                break;
            default:
                blocked = true;
                notify(BLOCKED_NOTICE);
                break;
        }
    }

    void ConfirmedTrading::answerGold(const Answer& argAnswer, RE::PlayerCharacter& argPlayer) {
        // The request is taken out before any transfer. Decline, a stale box and a changed stack return
        // without calling takeGold. Only an exact completion is told as success.
        if (!proposal || proposal->command.kind != TradeKind::GOLD_REQUEST || !proposal->shown || proposal->token != argAnswer.token) {
            if (staleBox && staleBox->gold && staleBox->token == argAnswer.token) {
                notify(staleBox->notice, GOLD_NOTICE);
                staleBox.reset();
            }
            spdlog::info("gold_box_answer_ignored token={} reason=no_matching_request", argAnswer.token);
            return;
        }
        const auto taken = std::move(*proposal);
        proposal.reset();
        const auto& command = taken.command;
        if (argAnswer.value != ANSWER_YES) {
            spdlog::info("gold_request_declined token={} answer={}", taken.token, argAnswer.value);
            notify(DECLINED_NOTICE, GOLD_NOTICE);
            return;
        }
        if (argAnswer.boxEpoch != command.session.localEpoch || command.fence != fence.load() || !LoadEpoch::matches(command.session)) {
            spdlog::info("gold_request_refused token={} reason=withdrawn", taken.token);
            notify(WITHDRAWN_NOTICE, GOLD_NOTICE);
            return;
        }
        if (Clock::now() >= taken.confirmBy) {
            spdlog::info("gold_request_refused token={} reason=expired", taken.token);
            notify(std::format("{}'s request for {} gold expired. Nothing changed.", command.npcName, command.amount), GOLD_NOTICE);
            return;
        }
        if (blocked) {
            notify(BLOCKED_NOTICE, GOLD_NOTICE);
            return;
        }
        if (!goldGenerationCurrent(command.goldGeneration)) {
            spdlog::info("gold_request_refused token={} reason=capability", taken.token);
            notify(std::format("{} can't take gold right now. Nothing changed.", command.npcName), GOLD_NOTICE);
            return;
        }
        const auto parties = resolveGold(command, argPlayer);
        if (!parties) {
            spdlog::info("gold_request_refused token={} reason=npc_unavailable", taken.token);
            notify(std::format("{} can't trade right now. Nothing changed.", command.npcName), GOLD_NOTICE);
            return;
        }
        const auto playerGold = TradeTransfer::captureOne(parties->player, parties->gold);
        const auto npcGold = TradeTransfer::captureOne(parties->npc, parties->gold);
        if (playerGold != taken.before.playerGold || npcGold != taken.before.npcGold ||
            TradeTransfer::checkGold(playerGold, npcGold, command.amount) != TradeTransfer::Refusal::NONE) {
            spdlog::info("gold_request_refused token={} reason=changed stacks=({})", taken.token, TradeTransfer::describeGold(playerGold, npcGold));
            notify(GOLD_CHANGED_NOTICE, GOLD_NOTICE);
            return;
        }
        if (command.fence != fence.load()) {
            notify(WITHDRAWN_NOTICE, GOLD_NOTICE);
            return;
        }
        const auto sameParties = [this, &command, &parties, &argPlayer]() {
            const auto again = resolveGold(command, argPlayer);
            return again && again->player == parties->player && again->npc == parties->npc && again->gold == parties->gold && again->item == nullptr;
        };
        spdlog::info("gold_request_begin token={} npc={:08X} amount={} player_gold={} npc_gold={}", taken.token, command.formId, command.amount,
            playerGold.total, npcGold.total);
        const auto result = TradeTransfer::takeGold(parties->player, parties->npc, parties->gold, playerGold, npcGold, command.amount, sameParties);
        if (command.fence != fence.load()) {
            spdlog::info("gold_request_cancelled_during_transfer token={}", taken.token);
        }
        switch (result) {
            case TradeTransfer::Result::COMPLETED:
                spdlog::info("gold_request_completed token={} amount={} npc={}", taken.token, command.amount, command.npcName);
                notify(std::format("Gave {} gold to {}.", command.amount, command.npcName), GOLD_NOTICE);
                // The same fact as gold given in the GiftMenu, so the NPC's next reply knows about it.
                ItemEvents::reportGiven(*parties->npc, parties->gold->GetFormID(), Text::from(parties->gold->GetName()), command.amount);
                break;
            case TradeTransfer::Result::REFUSED:
                spdlog::info("gold_request_refused token={} reason=not_exact amount={}", taken.token, command.amount);
                notify(GOLD_REFUSED_NOTICE, GOLD_NOTICE);
                break;
            default:
                blocked = true;
                spdlog::critical("gold_request_blocked token={} amount={} result={}", taken.token, command.amount, static_cast<int>(result));
                notify(GOLD_BLOCKED_NOTICE, GOLD_NOTICE);
                break;
        }
    }

    void ConfirmedTrading::dropProposal(const char* argReason, const std::string& argNotice) {
        // A box cannot be taken off the screen, so its later answer is refused with argNotice.
        if (!proposal) {
            return;
        }
        const bool gold = proposal->command.kind == TradeKind::GOLD_REQUEST;
        if (gold) {
            spdlog::info("gold_proposal_dropped token={} reason={} shown={}", proposal->token, argReason, proposal->shown);
        } else {
            spdlog::info("trade_proposal_dropped token={} reason={} shown={}", proposal->token, argReason, proposal->shown);
        }
        if (proposal->shown && proposal->inDialog) {
            // The dialog leaves the screen now, so the player is told now; a notice of an ended game is not shown.
            if (gold) {
                ConfirmationView::close(proposal->token, ConfirmationView::Kind::PAYMENT);
            } else {
                ConfirmationView::close(proposal->token);
            }
            if (LoadEpoch::matches(proposal->command.session)) {
                const auto notice = argNotice.empty() ? std::string(WITHDRAWN_NOTICE) : argNotice;
                if (gold) {
                    notify(notice, GOLD_NOTICE);
                } else {
                    notify(notice);
                }
            }
        } else if (proposal->shown) {
            staleBox = StaleBox{proposal->token, argNotice.empty() ? std::string(WITHDRAWN_NOTICE) : argNotice, gold};
        }
        proposal.reset();
    }

    std::optional<TradeParties> ConfirmedTrading::resolveParties(const TradeCommand& argCommand, RE::FormID argItemId, RE::PlayerCharacter& argPlayer) const {
        // Everything is looked up again from handles and FormIDs; no engine pointer is kept between calls.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* npc = resolveActor(argCommand.actor, argCommand.formId);
        auto* item = RE::TESForm::LookupByID<RE::TESBoundObject>(argItemId);
        auto* gold = TradeTransfer::goldForm();
        if (player != &argPlayer || !npc || !item || !gold || !LoadEpoch::matches(argCommand.session) || !canTrade(*npc, argPlayer) ||
            Text::from(item->GetName()) != argCommand.itemName) {
            return std::nullopt;
        }
        return TradeParties{player, npc, item, gold};
    }

    std::optional<TradeParties> ConfirmedTrading::resolveGold(const TradeCommand& argCommand, RE::PlayerCharacter& argPlayer) const {
        // The NPC comes from the offer's handle and form. Gold001 comes from TradeTransfer, not from a
        // name search. No item pointer is returned.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* npc = resolveActor(argCommand.actor, argCommand.formId);
        auto* gold = TradeTransfer::goldForm();
        if (!argCommand.goldGeneration || ServerHandshake::get().takeGoldFromPlayerGeneration() != argCommand.goldGeneration ||
            argCommand.fence != fence.load()) {
            return std::nullopt;
        }
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argCommand.formId));
        if (!agent || agent->state != Agent::State::MANAGED || agent->sessionId != argCommand.session.sessionId ||
            agent->characterId != argCommand.characterId || (agent->actorHandle != 0 && agent->actorHandle != argCommand.actor.native_handle())) {
            return std::nullopt;
        }
        if (player != &argPlayer || !npc || !gold || gold->GetFormID() != TradeTransfer::GOLD_FORM_ID || !LoadEpoch::matches(argCommand.session) ||
            !canTrade(*npc, argPlayer)) {
            return std::nullopt;
        }
        return TradeParties{player, npc, nullptr, gold};
    }

    void ConfirmedTrading::notify(const std::string& argText, const char* argEvent) {
        // The HUD and the chat page are engine and UI work, so they run as a game task. The chat line
        // matters because the HUD is hidden while the chat has focus.
        if (argEvent && std::string_view(argEvent) == GOLD_NOTICE) {
            spdlog::info("gold_request_notice text=\"{}\"", argText);
        } else {
            spdlog::info("trade_notice text=\"{}\"", argText);
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            if (argEvent && std::string_view(argEvent) == GOLD_NOTICE) {
                spdlog::error("gold_request_notice_skipped reason=no_task_interface");
            } else {
                spdlog::error("trade_notice_skipped reason=no_task_interface");
            }
            return;
        }
        // A notice still queued when its game ends is not written into the next game's Recent Context.
        GameTask::add(tasks, [argText, epoch = LoadEpoch::current()]() {
            RE::SendHUDMessage::ShowHUDMessage(argText.c_str(), nullptr, false);
            if (epoch == LoadEpoch::current()) {
                ChatView::addLine({}, argText, "system");
            }
        });
    }

    bool ConfirmedTrading::showBox(const std::string& argBody, std::uint64_t argToken, std::uint64_t argBoxEpoch) {
        // A box the factory hands out with buttons already set is not the qualified one and is refused.
        auto* factory = RE::MessageDataFactoryManager::GetSingleton();
        const auto* strings = RE::InterfaceStrings::GetSingleton();
        const auto* creator = factory && strings ? factory->GetCreator<RE::MessageBoxData>(strings->messageBoxData) : nullptr;
        auto* box = creator ? creator->Create() : nullptr;
        if (!box) {
            spdlog::error("trade_box_refused token={} reason=factory_unavailable", argToken);
            return false;
        }
        if (!box->buttonText.empty()) {
            creator->Destroy(box);
            spdlog::error("trade_box_refused token={} reason=default_buttons", argToken);
            return false;
        }
        box->bodyText = RE::BSString(argBody.c_str());
        box->buttonText.push_back(RE::BSString(BUTTON_YES));
        box->buttonText.push_back(RE::BSString(BUTTON_CANCEL));
        box->callback = RE::BSTSmartPointer<RE::IMessageBoxCallback>(new TradeBoxCallback(argToken, argBoxEpoch));
        RE::MessageBoxMenu::QueueMessage(box);
        return true;
    }
}
