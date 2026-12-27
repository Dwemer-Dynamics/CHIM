// Renting one inn room. See RoomRental.h. The bed is read through RoomRentalBed. The helper changes
// it, and this file is what decides whether gold may move.

#include "features/trading/RoomRental.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/DirectorSceneActions.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/ConfirmationView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/BackgroundLifeView.h"
#include "ui/MasterMenuView.h"
#include "ui/UtilitiesView.h"

#include <algorithm>
#include <array>
#include <format>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        constexpr auto BUTTON_YES = "Yes";
        constexpr auto BUTTON_CANCEL = "Cancel";
        constexpr std::int32_t ANSWER_YES = 0;
        constexpr auto WITHDRAWN_NOTICE = "That offer was withdrawn. Nothing changed.";
        constexpr auto DECLINED_NOTICE = "You declined. Nothing changed.";
        constexpr auto UNVERIFIED_NOTICE = "The room rental could not be verified. Check your gold before renting again.";
        constexpr std::array<std::string_view, 7> BLOCKING_MENUS = {RE::MessageBoxMenu::MENU_NAME, RE::DialogueMenu::MENU_NAME,
            RE::BarterMenu::MENU_NAME, RE::ContainerMenu::MENU_NAME, RE::GiftMenu::MENU_NAME, RE::Console::MENU_NAME, RE::LoadingMenu::MENU_NAME};

        // Queues the box answer. It does not read the bed or move gold.
        class RoomBoxCallback final : public RE::IMessageBoxCallback {
        public:
            // Remembers which box this is and the load it was shown in.
            RoomBoxCallback(std::uint64_t argToken, std::uint64_t argEpoch) : token(argToken), epoch(argEpoch) {
                pad0C = 0;
            }

            // SDK override: argMessage is the index of the pressed button.
            void operator()(std::uint8_t argMessage) override {
                RoomRental::get().queueAnswer(token, epoch, static_cast<std::int32_t>(argMessage));
            }

        private:
            std::uint64_t token;
            std::uint64_t epoch;
        };

        // Game hours since the calendar's start, or a negative value when the calendar cannot be read.
        float gameHours() {
            const auto* calendar = RE::Calendar::GetSingleton();
            return calendar ? calendar->GetHoursPassed() : -1.0f;
        }

        // A reason already accepted by ActionReceipts, for a cancellation that did not name one.
        const char* cancelReason(std::string_view argReason) {
            if (argReason == "player_cancel" || argReason == "push_to_talk" || argReason == "new_line" || argReason == "cancelled") {
                return argReason == "player_cancel" ? "player_cancel" : argReason == "push_to_talk" ? "push_to_talk" : argReason == "new_line" ? "new_line" : "cancelled";
            }
            return "cancelled";
        }

        // The string at argObject[argKey], or empty when it is missing or not a string.
        std::string textOf(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey]. Nothing when it is missing, fractional, or out of int64 range.
        std::optional<std::int64_t> integerOf(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            if (found->is_number_unsigned()) {
                const auto raw = found->get<std::uint64_t>();
                if (raw > static_cast<std::uint64_t>(INT64_MAX)) {
                    return std::nullopt;
                }
                return static_cast<std::int64_t>(raw);
            }
            return found->get<std::int64_t>();
        }

        // True when argObject is exactly the four room_offer fields.
        bool exactRoomOffer(const nlohmann::json& argObject) {
            return argObject.is_object() && argObject.size() == 4 && argObject.contains("chain_id") && argObject.contains("owner_rid") &&
                   argObject.contains("character_id") && argObject.contains("cost_gold");
        }

        // cost_gold from 1 through MAX_COST, or nothing when it is not that integer.
        std::optional<std::int32_t> roomCost(const nlohmann::json& argObject) {
            const auto cost = integerOf(argObject, "cost_gold");
            if (!cost || *cost < RoomRental::MIN_COST || *cost > RoomRental::MAX_COST) {
                return std::nullopt;
            }
            return static_cast<std::int32_t>(*cost);
        }

        // The actor argHandle still names, only while its form and native handle are unchanged.
        RE::Actor* resolveActor(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId, std::uint32_t argNative) {
            const auto held = argHandle.get();
            auto* actor = held ? held->As<RE::Actor>() : nullptr;
            if (!actor || actor->GetFormID() != argFormId || actor->GetHandle().native_handle() != argNative ||
                RE::TESForm::LookupByID<RE::Actor>(argFormId) != actor) {
                return nullptr;
            }
            return actor;
        }

        // The reference argHandle still names, only while its form and native handle are unchanged.
        RE::TESObjectREFR* resolveReference(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId, std::uint32_t argNative) {
            const auto held = argHandle.get();
            auto* reference = held.get();
            if (!reference || reference->GetFormID() != argFormId || reference->GetHandle().native_handle() != argNative ||
                RE::TESForm::LookupByID<RE::TESObjectREFR>(argFormId) != reference) {
                return nullptr;
            }
            return reference;
        }

        // True when argBed's actor owner is the player base captured for this attempt and no faction owner is set.
        bool playerOwns(RE::TESObjectREFR& argBed, RE::FormID argPlayerBaseId) {
            const auto* actorOwner = argBed.GetActorOwner();
            const auto* factionOwner = argBed.GetFactionOwner();
            return argPlayerBaseId != 0 && actorOwner && !factionOwner && actorOwner->GetFormID() == argPlayerBaseId && !actorOwner->IsDeleted();
        }

        // True when argBed still has the owner frozen on the offer, with the other owner type empty.
        bool originalOwner(RE::TESObjectREFR& argBed, RoomRentalBed::OwnerKind argOwnerKind, RE::FormID argOwnerId) {
            const auto* actorOwner = argBed.GetActorOwner();
            const auto* factionOwner = argBed.GetFactionOwner();
            if (argOwnerKind == RoomRentalBed::OwnerKind::NPC) {
                return actorOwner && !factionOwner && actorOwner->GetFormID() == argOwnerId && !actorOwner->IsDeleted();
            }
            return factionOwner && !actorOwner && factionOwner->GetFormID() == argOwnerId && !factionOwner->IsDeleted();
        }

        // Variable09, or nothing when the actor value cannot be read.
        std::optional<float> variable09(RE::Actor& argActor) {
            auto* values = argActor.AsActorValueOwner();
            if (!values) {
                return std::nullopt;
            }
            return values->GetActorValue(RE::ActorValue::kVariable09);
        }

        // The forms the helper call needs. Pointers are valid only for this game-thread call.
        struct HelperForms {
            RE::Actor* innkeeper = nullptr;
            RE::TESObjectREFR* bed = nullptr;
            RE::TESActorBase* playerBase = nullptr;
            RE::TESActorBase* oldActor = nullptr;
            RE::TESFaction* oldFaction = nullptr;
            RE::PlayerCharacter* player = nullptr;
            RE::TESBoundObject* gold = nullptr;
        };

        // Resolves the frozen handles and the captured owner. One of the two owner pointers is set.
        HelperForms resolveForms(const auto& argRequest) {
            HelperForms forms;
            forms.player = RE::PlayerCharacter::GetSingleton();
            forms.gold = TradeTransfer::goldForm();
            forms.innkeeper = resolveActor(argRequest.frozen.innkeeper, argRequest.frozen.innkeeperId, argRequest.frozen.innkeeperNative);
            forms.bed = resolveReference(argRequest.frozen.bed, argRequest.frozen.bedId, argRequest.frozen.bedNative);
            if (argRequest.playerBaseId != 0) {
                forms.playerBase = RE::TESForm::LookupByID<RE::TESNPC>(argRequest.playerBaseId);
            } else if (forms.player) {
                forms.playerBase = forms.player->GetActorBase();
            }
            if (forms.playerBase && (forms.playerBase->IsDeleted() || forms.playerBase->GetFormID() == 0)) {
                forms.playerBase = nullptr;
            }
            if (argRequest.frozen.ownerKind == RoomRentalBed::OwnerKind::NPC) {
                auto* owner = RE::TESForm::LookupByID<RE::TESNPC>(argRequest.frozen.ownerId);
                if (owner && !owner->IsDeleted()) {
                    forms.oldActor = owner;
                }
            } else {
                auto* owner = RE::TESForm::LookupByID<RE::TESFaction>(argRequest.frozen.ownerId);
                if (owner && !owner->IsDeleted()) {
                    forms.oldFaction = owner;
                }
            }
            return forms;
        }

        // True when the helper has both references, the player base, and exactly one original owner.
        bool formsReady(const HelperForms& argForms) {
            const bool oneOwner = (argForms.oldActor != nullptr) != (argForms.oldFaction != nullptr);
            return argForms.innkeeper && argForms.bed && argForms.playerBase && oneOwner;
        }

        // Queues CHIM_Helpers.argFunction. Papyrus does not take gold; the arguments name the frozen bed.
        bool dispatchHelper(const char* argFunction, const HelperForms& argForms, const std::string& argToken) {
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            if (!vm || !formsReady(argForms) || argToken.empty()) {
                return false;
            }
            // FormIDs only: this VM rejects the call when object or None arguments are packed (0 is None).
            const auto idOf = [](const RE::TESForm* argForm) {
                return argForm ? static_cast<std::int32_t>(argForm->GetFormID()) : 0;
            };
            auto innkeeper = idOf(argForms.innkeeper);
            auto bed = idOf(argForms.bed);
            auto playerBase = idOf(argForms.playerBase);
            auto oldActor = idOf(argForms.oldActor);
            auto oldFaction = idOf(argForms.oldFaction);
            RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
            auto* args = RE::MakeFunctionArguments(std::move(innkeeper), std::move(bed), std::move(playerBase), std::move(oldActor), std::move(oldFaction),
                RE::BSFixedString(argToken));
            if (!vm->DispatchStaticCall("CHIM_Helpers", argFunction, args, noResult)) {
                spdlog::warn("rent_room_helper_failed function={}", argFunction);
                return false;
            }
            return true;
        }

        // A held bed can be forgotten once its 24 game hours have passed, or it is no longer granted.
        bool holdExpired(const auto& argHold) {
            const float hours = gameHours();
            if (argHold.sinceHours >= 0.0f && hours >= argHold.sinceHours && hours - argHold.sinceHours >= RoomRental::LEASE_HOURS) {
                return true;
            }
            auto* innkeeper = resolveActor(argHold.innkeeper, argHold.innkeeperId, argHold.innkeeperNative);
            auto* bed = resolveReference(argHold.bed, argHold.bedId, argHold.bedNative);
            const auto variable = innkeeper ? variable09(*innkeeper) : std::nullopt;
            if (!innkeeper || !bed || !variable) {
                return false;
            }
            return !playerOwns(*bed, argHold.playerBaseId) || *variable != 1.0f;
        }
    }

    RoomRental& RoomRental::get() {
        // One instance for the process. The open request and the held bed are not saved.
        static RoomRental instance;
        return instance;
    }

    void RoomRental::touchLocked() {
        // Called before every unlock so a player update sees new work and skips an empty one.
        pending.store(openOffer.has_value() || replyPlayback.has_value() || awaitingPlayback.has_value() || operation.has_value() ||
            pendingAnswer.has_value() || grantNote.has_value() || rollbackNote.has_value() || hold.has_value() || closeToken.has_value() ||
            staleBox.has_value());
    }

    void RoomRental::finish(Settlement argSettlement) {
        // The report is the one outcome for this action. A load sends nothing.
        if (!argSettlement.notice.empty()) {
            notify(argSettlement.notice);
        }
        if (!argSettlement.report || !argSettlement.receipt) {
            return;
        }
        if (argSettlement.discard) {
            ActionReceipts::get().discard(*argSettlement.receipt);
            return;
        }
        ActionReceipts::get().report(*argSettlement.receipt, argSettlement.outcome, argSettlement.reason);
    }

    void RoomRental::notify(const std::string& argText, const char* argEvent) {
        // The HUD and the chat are game-thread work. A notice queued as its game ends is not shown later.
        spdlog::info("{} text=\"{}\"", argEvent, argText);
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::error("rent_room_notice_skipped reason=no_task_interface");
            return;
        }
        GameTask::add(tasks, [argText, epoch = LoadEpoch::current()]() {
            if (epoch != LoadEpoch::current()) {
                return;
            }
            RE::SendHUDMessage::ShowHUDMessage(argText.c_str(), nullptr, false);
            ChatView::addLine({}, argText, "system");
        });
    }

    bool RoomRental::showBox(const std::string& argBody, std::uint64_t argToken, std::uint64_t argEpoch) {
        // Same factory check as ConfirmedTrading. A box that already has buttons is not used.
        if (!ConfirmationView::supportsNativeBox()) {
            spdlog::info("rent_room_box_refused token={} reason=runtime_version", argToken);
            return false;
        }
        auto* factory = RE::MessageDataFactoryManager::GetSingleton();
        const auto* strings = RE::InterfaceStrings::GetSingleton();
        const auto* creator = factory && strings ? factory->GetCreator<RE::MessageBoxData>(strings->messageBoxData) : nullptr;
        auto* box = creator ? creator->Create() : nullptr;
        if (!box) {
            spdlog::error("rent_room_box_refused token={} reason=factory_unavailable", argToken);
            return false;
        }
        if (!box->buttonText.empty()) {
            creator->Destroy(box);
            spdlog::error("rent_room_box_refused token={} reason=default_buttons", argToken);
            return false;
        }
        box->bodyText = RE::BSString(argBody.c_str());
        box->buttonText.push_back(RE::BSString(BUTTON_YES));
        box->buttonText.push_back(RE::BSString(BUTTON_CANCEL));
        box->callback = RE::BSTSmartPointer<RE::IMessageBoxCallback>(new RoomBoxCallback(argToken, argEpoch));
        RE::MessageBoxMenu::QueueMessage(box);
        return true;
    }

    RoomRental::Settlement RoomRental::takeUnconfirmedLocked(const char* argReason, std::optional<std::uint64_t>& argCloseToken) {
        // A grant that has started is not taken here. The caller decides whether to compensate it.
        Settlement settlement;
        if (operation && !operation->grantBegun) {
            if (operation->receipt) {
                settlement.receipt = std::move(operation->receipt);
                settlement.report = true;
                settlement.outcome = ActionReceipts::Outcome::REFUSED;
                settlement.reason = argReason;
            }
            if (operation->shown && operation->inDialog) {
                argCloseToken = operation->uiToken;
            } else if (operation->shown && operation->stage == Stage::CONFIRM) {
                staleBox = StaleBox{operation->uiToken, WITHDRAWN_NOTICE};
            }
            if (operation->shown) {
                settlement.notice = WITHDRAWN_NOTICE;
            }
            spdlog::info("rent_room_cancelled chain_id={} reason={}", operation->frozen.chainId, argReason);
            operation.reset();
            grantNote.reset();
            rollbackNote.reset();
        }
        if (awaitingPlayback && awaitingPlayback->receipt && !settlement.receipt) {
            settlement.receipt = std::move(awaitingPlayback->receipt);
            settlement.report = true;
            settlement.outcome = ActionReceipts::Outcome::REFUSED;
            settlement.reason = argReason;
        }
        awaitingPlayback.reset();
        return settlement;
    }

    RoomRental::Settlement RoomRental::takeSceneLocked(const char* argReason, std::optional<std::uint64_t>& argCloseToken) {
        // A scene confirmation uses the same dialog as a direct offer. The direct offer itself is not taken.
        Settlement settlement;
        if (!operation || !operation->scene || operation->grantBegun) {
            return settlement;
        }
        if (operation->receipt) {
            settlement.receipt = std::move(operation->receipt);
            settlement.report = true;
            settlement.outcome = ActionReceipts::Outcome::REFUSED;
            settlement.reason = argReason;
        }
        if (operation->shown && operation->inDialog) {
            argCloseToken = operation->uiToken;
        } else if (operation->shown && operation->stage == Stage::CONFIRM) {
            staleBox = StaleBox{operation->uiToken, WITHDRAWN_NOTICE};
        }
        if (operation->shown) {
            settlement.notice = WITHDRAWN_NOTICE;
        }
        spdlog::info("rent_room_cancelled chain_id={} reason={}", operation->frozen.chainId, argReason);
        operation.reset();
        grantNote.reset();
        rollbackNote.reset();
        return settlement;
    }

    std::optional<RoomRental::Frozen> RoomRental::qualify(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argGeneration) {
        // The same innkeeper and bed a direct offer freezes. Nothing here writes the direct-line offer.
        if (argChainId.empty() || argGeneration == 0 || !ActorCondition::onMainThread() || ServerHandshake::get().rentRoomGeneration() != argGeneration ||
            !LoadEpoch::matches(argSession) || argListener.IsPlayerRef()) {
            return std::nullopt;
        }
        const auto eligibility = RoomRentalBed::read(argListener);
        if (!eligibility || eligibility->innkeeperId != argListener.GetFormID()) {
            return std::nullopt;
        }
        const auto rid = ReferenceResolver::toRid(argListener.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto native = eligibility->innkeeper.native_handle();
        const auto bedNative = eligibility->bed.bed.native_handle();
        const auto name = Text::limit(Text::from(argListener.GetDisplayFullName()), MAX_NAME_BYTES);
        if (rid.empty() || name.empty() || native == 0 || bedNative == 0 || eligibility->ownerId == 0 || !agent || agent->state != Agent::State::MANAGED ||
            agent->sessionId != argSession.sessionId || agent->characterId <= 0 || (agent->actorHandle != 0 && agent->actorHandle != native)) {
            return std::nullopt;
        }
        Frozen frozen;
        frozen.session = argSession;
        frozen.chainId = argChainId;
        frozen.npcName = std::move(name);
        frozen.rid = rid;
        frozen.characterId = agent->characterId;
        frozen.generation = argGeneration;
        frozen.innkeeper = eligibility->innkeeper;
        frozen.innkeeperId = eligibility->innkeeperId;
        frozen.innkeeperNative = native;
        frozen.innkeeperBaseId = eligibility->innkeeperBaseId;
        frozen.bed = eligibility->bed.bed;
        frozen.bedId = eligibility->bed.bedId;
        frozen.bedNative = bedNative;
        frozen.ownerKind = eligibility->ownerKind;
        frozen.ownerId = eligibility->ownerId;
        return frozen;
    }

    RoomRental::Settlement RoomRental::releaseLocked(const std::string& argToken, ActionReceipts::Outcome argOutcome, const char* argReason,
        bool argDiscard, const std::string& argNotice, bool argHold) {
        // One report. The receipt is taken out of the attempt before the attempt is dropped.
        Settlement settlement;
        if (!operation || operation->operationToken != argToken) {
            return settlement;
        }
        if (operation->receipt) {
            settlement.receipt = std::move(operation->receipt);
            settlement.report = true;
            settlement.outcome = argOutcome;
            settlement.reason = argReason;
            settlement.discard = argDiscard || !LoadEpoch::matches(settlement.receipt->session);
        }
        settlement.notice = argNotice;
        if (argHold) {
            Hold kept;
            kept.session = operation->frozen.session;
            kept.innkeeper = operation->frozen.innkeeper;
            kept.innkeeperId = operation->frozen.innkeeperId;
            kept.innkeeperNative = operation->frozen.innkeeperNative;
            kept.bed = operation->frozen.bed;
            kept.bedId = operation->frozen.bedId;
            kept.bedNative = operation->frozen.bedNative;
            kept.playerBaseId = operation->playerBaseId;
            kept.sinceHours = gameHours();
            hold = std::move(kept);
        }
        spdlog::info("rent_room_settled token={} outcome={} reason={} hold={}", argToken, static_cast<int>(argOutcome), argReason ? argReason : "", argHold);
        if (replyPlayback && replyPlayback->chainId == operation->frozen.chainId) {
            replyPlayback.reset();
        }
        operation.reset();
        grantNote.reset();
        rollbackNote.reset();
        touchLocked();
        return settlement;
    }

    void RoomRental::failCurrent(const std::string& argToken, ActionReceipts::Outcome argOutcome, const char* argReason, const std::string& argNotice) {
        // Used before the helper is allowed to change the bed. A started grant is left for compensation.
        Settlement settlement;
        std::optional<std::uint64_t> dialog;
        {
            std::lock_guard lock(mutex);
            if (!operation || operation->operationToken != argToken || operation->grantBegun) {
                return;
            }
            if (operation->shown && operation->inDialog) {
                dialog = operation->uiToken;
            }
            settlement = releaseLocked(argToken, argOutcome, argReason, false, argNotice, false);
        }
        if (dialog && ActorCondition::onMainThread()) {
            ConfirmationView::close(*dialog, ConfirmationView::Kind::PAYMENT);
        }
        finish(std::move(settlement));
    }

    void RoomRental::keepUncertain(const std::string& argToken) {
        // The bed stays as it is. Another rental waits until that state is gone or 24 game hours pass.
        Settlement settlement;
        {
            std::lock_guard lock(mutex);
            settlement = releaseLocked(argToken, ActionReceipts::Outcome::UNKNOWN, "not_observed", false, UNVERIFIED_NOTICE, true);
        }
        finish(std::move(settlement));
    }

    bool RoomRental::stillFree(const Frozen& argFrozen) {
        // RoomRentalBed::read requires Variable09 clear and the original owner. That is the pre-grant check.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argFrozen.session) || argFrozen.fence != fence.load()) {
            return false;
        }
        if (ServerHandshake::get().rentRoomGeneration() != argFrozen.generation) {
            return false;
        }
        auto* actor = resolveActor(argFrozen.innkeeper, argFrozen.innkeeperId, argFrozen.innkeeperNative);
        if (!actor) {
            return false;
        }
        const auto agent = AgentRegistry::get().find(argFrozen.rid);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId != argFrozen.characterId || agent->sessionId != argFrozen.session.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != argFrozen.innkeeperNative)) {
            return false;
        }
        const auto eligibility = RoomRentalBed::read(*actor);
        if (!eligibility) {
            return false;
        }
        return eligibility->innkeeperId == argFrozen.innkeeperId && eligibility->innkeeper.native_handle() == argFrozen.innkeeperNative &&
               eligibility->innkeeperBaseId == argFrozen.innkeeperBaseId && eligibility->bed.bedId == argFrozen.bedId &&
               eligibility->bed.bed.native_handle() == argFrozen.bedNative && eligibility->ownerKind == argFrozen.ownerKind &&
               eligibility->ownerId == argFrozen.ownerId;
    }

    RoomRental::BedState RoomRental::readState(const Request& argRequest) {
        // The script bed has to resolve again. A handle alone is not proof after the grant.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argRequest.frozen.session)) {
            return BedState::UNREADABLE;
        }
        auto* innkeeper = resolveActor(argRequest.frozen.innkeeper, argRequest.frozen.innkeeperId, argRequest.frozen.innkeeperNative);
        auto* bed = resolveReference(argRequest.frozen.bed, argRequest.frozen.bedId, argRequest.frozen.bedNative);
        if (!innkeeper || !bed) {
            return BedState::UNREADABLE;
        }
        const auto bound = RoomRentalBed::resolveBoundBed(*innkeeper);
        if (!bound || bound->bedId != argRequest.frozen.bedId || bound->bed.native_handle() != argRequest.frozen.bedNative) {
            return BedState::UNREADABLE;
        }
        const auto variable = variable09(*innkeeper);
        if (!variable) {
            return BedState::UNREADABLE;
        }
        if (playerOwns(*bed, argRequest.playerBaseId) && *variable == 1.0f) {
            return BedState::GRANTED;
        }
        if (originalOwner(*bed, argRequest.frozen.ownerKind, argRequest.frozen.ownerId) && *variable == 0.0f) {
            return BedState::ORIGINAL;
        }
        return BedState::OTHER;
    }

    bool RoomRental::offer(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argGeneration) {
        // A new line may replace a question. It may not replace a grant that has started or a bed already held.
        if (argChainId.empty() || argGeneration == 0 || !ActorCondition::onMainThread()) {
            return false;
        }
        Settlement dropped;
        std::optional<std::uint64_t> dialog;
        std::uint64_t ticket = 0;
        {
            std::lock_guard lock(mutex);
            if (hold || (operation && operation->grantBegun)) {
                return false;
            }
            dropped = takeUnconfirmedLocked("new_line", dialog);
            openOffer.reset();
            replyPlayback.reset();
            ticket = ++fence;
            if (dialog) {
                closeToken = dialog;
            }
            touchLocked();
        }
        if (dialog) {
            ConfirmationView::close(*dialog, ConfirmationView::Kind::PAYMENT);
            std::lock_guard lock(mutex);
            if (closeToken && *closeToken == *dialog) {
                closeToken.reset();
                touchLocked();
            }
        }
        finish(std::move(dropped));
        auto frozen = qualify(argListener, argSession, argChainId, argGeneration);
        if (!frozen) {
            return false;
        }
        frozen->fence = ticket;
        frozen->expires = Clock::now() + OFFER_LIFETIME;
        std::lock_guard lock(mutex);
        if (fence.load() != ticket || hold || (operation && operation->grantBegun) || !LoadEpoch::matches(argSession) ||
            ServerHandshake::get().rentRoomGeneration() != argGeneration) {
            return false;
        }
        openOffer = std::move(frozen);
        touchLocked();
        spdlog::info("rent_room_offered chain_id={} innkeeper={:08X} bed={:08X} owner={:08X} kind={}", argChainId, openOffer->innkeeperId, openOffer->bedId,
            openOffer->ownerId, static_cast<int>(openOffer->ownerKind));
        return true;
    }

    bool RoomRental::captureScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argGeneration) {
        // A scene roster may name this innkeeper. The direct-line offer stays where a direct line put it.
        auto frozen = qualify(argActor, argSession, argChainId, argGeneration);
        if (!frozen) {
            return false;
        }
        frozen->expires = Clock::now() + OFFER_LIFETIME;
        std::lock_guard lock(mutex);
        if (ServerHandshake::get().rentRoomGeneration() != argGeneration || !LoadEpoch::matches(argSession)) {
            return false;
        }
        // A cast can still be rejected after we gather its offers. Keep other casts intact.
        const auto now = Clock::now();
        std::erase_if(sceneCaptures, [&](const Frozen& row) {
            return row.expires <= now || (row.chainId == argChainId && row.innkeeperId == frozen->innkeeperId);
        });
        sceneCaptures.push_back(std::move(*frozen));
        const auto& stored = sceneCaptures.back();
        spdlog::info("rent_room_scene_captured chain_id={} innkeeper={:08X} bed={:08X} owner={:08X}", argChainId, stored.innkeeperId, stored.bedId,
            stored.ownerId);
        return true;
    }

    void RoomRental::releaseScenes(const std::string& argChainId) {
        // Scene cancellation drops the capture and a question the scene already showed. A direct offer is not one of those.
        Settlement settlement;
        std::optional<std::uint64_t> dialog;
        {
            std::lock_guard lock(mutex);
            std::erase_if(sceneCaptures, [&](const Frozen& argCapture) {
                return argChainId.empty() || argCapture.chainId == argChainId;
            });
            if (argChainId.empty() || (operation && operation->frozen.chainId == argChainId)) {
                settlement = takeSceneLocked("cancelled", dialog);
            }
            if (dialog) {
                closeToken = dialog;
            }
            touchLocked();
        }
        if (dialog && ActorCondition::onMainThread()) {
            ConfirmationView::close(*dialog, ConfirmationView::Kind::PAYMENT);
            std::lock_guard lock(mutex);
            if (closeToken && *closeToken == *dialog) {
                closeToken.reset();
                touchLocked();
            }
        }
        finish(std::move(settlement));
    }

    bool RoomRental::admitScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        std::int64_t argMessageId, std::int32_t argCost, const nlohmann::json& argPayload, std::optional<ActionReceipt> argReceipt) {
        // The spoken line already matched. This only starts the confirmation the direct path uses after its own reply.
        if (!ActorCondition::onMainThread() || argChainId.empty() || argConnection == 0 || argMessageId <= 0 || argCost < MIN_COST || argCost > MAX_COST ||
            !argPayload.is_object()) {
            return false;
        }
        const auto result = argPayload.find("result");
        const auto generation = ServerHandshake::get().rentRoomGeneration();
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        if (!generation || result == argPayload.end() || !result->is_object() || textOf(*result, "action") != ACTION || rid.empty()) {
            return false;
        }
        const auto offerField = result->find(RESULT_FIELD);
        const auto cost = offerField != result->end() && offerField->is_object() ? roomCost(*offerField) : std::nullopt;
        const auto offerCharacter = offerField != result->end() && offerField->is_object() ? integerOf(*offerField, "character_id") : std::nullopt;
        const auto resultCharacter = integerOf(*result, "character_id");
        if (offerField == result->end() || !exactRoomOffer(*offerField) || !cost || *cost != argCost || !offerCharacter || !resultCharacter ||
            *offerCharacter != *resultCharacter || textOf(*offerField, "owner_rid") != rid || textOf(*result, "owner_rid") != rid ||
            textOf(*offerField, "chain_id") != argChainId || textOf(argPayload, "chain_id") != argChainId) {
            spdlog::info("rent_room_scene_refused chain_id={} reason=binding_mismatch", argChainId);
            return false;
        }
        const auto sameCapture = [&](const Frozen& argRow) {
            return argRow.chainId == argChainId && argRow.session == argSession && argRow.innkeeperId == argActor.GetFormID() &&
                argRow.innkeeperNative == argActor.GetHandle().native_handle() && argRow.characterId == *resultCharacter && argRow.rid == rid &&
                argRow.generation == *generation && Clock::now() < argRow.expires;
        };
        Frozen captured;
        {
            std::lock_guard lock(mutex);
            if (openOffer || awaitingPlayback || operation || hold) {
                spdlog::info("rent_room_scene_refused chain_id={} reason=pending", argChainId);
                return false;
            }
            const auto found = std::ranges::find_if(sceneCaptures, sameCapture);
            if (found == sceneCaptures.end()) {
                spdlog::info("rent_room_scene_refused chain_id={} reason=no_matching_offer", argChainId);
                return false;
            }
            captured = *found;
        }
        captured.fence = fence.load();
        captured.requestId = textOf(argPayload, "origin_request_id");
        if (captured.requestId.empty() || !stillFree(captured)) {
            spdlog::info("rent_room_scene_refused chain_id={} reason=actor_not_eligible", argChainId);
            return false;
        }
        DirectorSceneActions::SceneTicket ticket;
        ticket.chainId = argChainId;
        ticket.action = ACTION;
        ticket.session = argSession;
        ticket.actorId = argActor.GetFormID();
        ticket.characterId = captured.characterId;
        ticket.connection = argConnection;
        ticket.costGold = argCost;
        {
            std::lock_guard lock(mutex);
            if (openOffer || awaitingPlayback || operation || hold || fence.load() != captured.fence ||
                ServerHandshake::get().rentRoomGeneration() != captured.generation || !LoadEpoch::matches(argSession)) {
                spdlog::info("rent_room_scene_refused chain_id={} reason=pending", argChainId);
                return false;
            }
            const auto found = std::ranges::find_if(sceneCaptures, sameCapture);
            if (found == sceneCaptures.end()) {
                spdlog::info("rent_room_scene_refused chain_id={} reason=no_matching_offer", argChainId);
                return false;
            }
            sceneCaptures.erase(found);
            Request request;
            request.frozen = captured;
            request.messageId = argMessageId;
            request.cost = argCost;
            request.receipt = std::move(argReceipt);
            request.operationToken = Uuid::random();
            request.scene = true;
            operation = std::move(request);
            touchLocked();
        }
        DirectorSceneActions::remember(std::move(ticket));
        spdlog::info("rent_room_scene_ready chain_id={} cost={} message_id={}", argChainId, argCost, argMessageId);
        return true;
    }

    void RoomRental::withdrawOffer(const std::string& argChainId) {
        // The line was not sent. A newer line's offer is left in place, and a started grant is left in place.
        Settlement settlement;
        std::optional<std::uint64_t> dialog;
        {
            std::lock_guard lock(mutex);
            const bool offered = openOffer && openOffer->chainId == argChainId;
            const bool waiting = awaitingPlayback && awaitingPlayback->frozen.chainId == argChainId;
            const bool confirming = operation && operation->frozen.chainId == argChainId && !operation->grantBegun;
            if (!offered && !waiting && !confirming) {
                return;
            }
            if (offered) {
                openOffer.reset();
            }
            if (replyPlayback && replyPlayback->chainId == argChainId) {
                replyPlayback.reset();
            }
            if (waiting) {
                if (awaitingPlayback->receipt) {
                    settlement.receipt = std::move(awaitingPlayback->receipt);
                    settlement.report = true;
                    settlement.outcome = ActionReceipts::Outcome::REFUSED;
                    settlement.reason = "cancelled";
                }
                awaitingPlayback.reset();
            }
            if (confirming) {
                settlement = takeUnconfirmedLocked("cancelled", dialog);
            }
            if (dialog) {
                closeToken = dialog;
            }
            touchLocked();
        }
        if (dialog && ActorCondition::onMainThread()) {
            ConfirmationView::close(*dialog, ConfirmationView::Kind::PAYMENT);
        }
        finish(std::move(settlement));
    }

    void RoomRental::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argGeneration) {
        // The captured flag stays only on the line that still carries this generation.
        Settlement settlement;
        std::optional<std::uint64_t> dialog;
        const bool negotiated = argGeneration && ServerHandshake::get().rentRoomGeneration() == argGeneration;
        const auto sameLine = [&](const Frozen& argFrozen) {
            return negotiated && argFrozen.chainId == argChainId && argFrozen.generation == *argGeneration;
        };
        {
            std::lock_guard lock(mutex);
            if (openOffer && !sameLine(*openOffer)) {
                openOffer.reset();
            }
            if (replyPlayback && (!negotiated || replyPlayback->chainId != argChainId)) {
                replyPlayback.reset();
            }
            if (operation && operation->grantBegun && operation->frozen.chainId != argChainId) {
                ++fence;
                operation->compensate = true;
                if (operation->stage == Stage::GRANT) {
                    operation->finishOutcome = ActionReceipts::Outcome::REFUSED;
                    operation->finishReason = "new_line";
                }
            } else if ((awaitingPlayback && !sameLine(awaitingPlayback->frozen)) ||
                       (operation && !operation->grantBegun && !sameLine(operation->frozen))) {
                ++fence;
                settlement = takeUnconfirmedLocked("new_line", dialog);
                if (dialog) {
                    closeToken = dialog;
                }
            }
            touchLocked();
        }
        if (dialog && ActorCondition::onMainThread()) {
            ConfirmationView::close(*dialog, ConfirmationView::Kind::PAYMENT);
        }
        finish(std::move(settlement));
    }

    void RoomRental::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action is bound here. Playback may already have been accepted, or it may still be waiting.
        auto refuse = [&](ActionReceipts::Outcome argOutcome, const char* argReason) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
            }
        };
        if (!argPayload.is_object()) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        const auto result = argPayload.find("result");
        const auto chainId = textOf(argPayload, "chain_id");
        const auto requestId = textOf(argPayload, "origin_request_id");
        if (result == argPayload.end() || !result->is_object() || textOf(*result, "action") != ACTION || chainId.empty() || requestId.empty()) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        const auto offerField = result->find(RESULT_FIELD);
        Settlement settlement;
        bool queued = false;
        {
            std::lock_guard lock(mutex);
            const bool thisOffer = openOffer && openOffer->chainId == chainId && openOffer->session.sessionId == argSession.sessionId;
            if (!thisOffer) {
                const bool duplicate = (awaitingPlayback && awaitingPlayback->messageId == argMessageId) ||
                    (operation && operation->messageId == argMessageId);
                settlement.report = argReceipt.has_value() && !duplicate;
                settlement.receipt = argReceipt;
                settlement.outcome = ActionReceipts::Outcome::REFUSED;
                settlement.reason = "no_matching_offer";
                touchLocked();
            } else if (offerField == result->end() || !exactRoomOffer(*offerField)) {
                openOffer.reset();
                settlement.report = argReceipt.has_value();
                settlement.receipt = std::move(argReceipt);
                settlement.outcome = ActionReceipts::Outcome::REFUSED;
                settlement.reason = "binding_mismatch";
                touchLocked();
            } else {
                const auto cost = roomCost(*offerField);
                const auto offerCharacter = integerOf(*offerField, "character_id");
                const auto resultCharacter = integerOf(*result, "character_id");
                const auto offerOwner = textOf(*offerField, "owner_rid");
                const auto resultOwner = textOf(*result, "owner_rid");
                const auto open = *openOffer;
                const bool bound = cost.has_value() && offerCharacter && resultCharacter && *offerCharacter == open.characterId &&
                    *resultCharacter == open.characterId && offerOwner == open.rid && resultOwner == open.rid &&
                    textOf(*offerField, "chain_id") == open.chainId && open.fence == fence.load() && LoadEpoch::matches(open.session) &&
                    Clock::now() < open.expires && ServerHandshake::get().rentRoomGeneration() == open.generation;
                openOffer.reset();
                if (!bound) {
                    settlement.report = argReceipt.has_value();
                    settlement.receipt = std::move(argReceipt);
                    settlement.outcome = ActionReceipts::Outcome::REFUSED;
                    settlement.reason = "binding_mismatch";
                    spdlog::info("rent_room_rejected reason=binding_mismatch chain_id={}", chainId);
                } else {
                    Request request;
                    request.frozen = open;
                    request.frozen.requestId = requestId;
                    request.messageId = argMessageId;
                    request.cost = *cost;
                    request.receipt = std::move(argReceipt);
                    request.operationToken = Uuid::random();
                    if (!replyPlayback || replyPlayback->fence != request.frozen.fence || replyPlayback->chainId != chainId) {
                        awaitingPlayback = std::move(request);
                        spdlog::info("rent_room_held reason=reply_pending chain_id={} cost={}", chainId, *cost);
                    } else if (!replyPlayback->accepted || replyPlayback->requestId != requestId || replyPlayback->sessionId != request.frozen.session.sessionId ||
                               replyPlayback->speakerId != request.frozen.innkeeperId || replyPlayback->characterId != request.frozen.characterId) {
                        settlement.report = request.receipt.has_value();
                        settlement.receipt = std::move(request.receipt);
                        settlement.outcome = ActionReceipts::Outcome::REFUSED;
                        settlement.reason = replyPlayback->accepted ? "stale" : "unspoken";
                        spdlog::info("rent_room_rejected reason={} chain_id={}", settlement.reason, chainId);
                    } else if (operation || hold) {
                        settlement.report = request.receipt.has_value();
                        settlement.receipt = std::move(request.receipt);
                        settlement.outcome = ActionReceipts::Outcome::REFUSED;
                        settlement.reason = "pending";
                    } else {
                        operation = std::move(request);
                        queued = true;
                        spdlog::info("rent_room_ready chain_id={} cost={} message_id={}", chainId, operation->cost, argMessageId);
                    }
                }
                touchLocked();
            }
        }
        if (queued) {
            spdlog::info("rent_room_queued message_id={} chain_id={}", argMessageId, chainId);
        }
        finish(std::move(settlement));
    }

    void RoomRental::noteReplyPlayback(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
        RE::FormID argSpeakerId, std::int64_t argCharacterId, bool argAccepted) {
        // Only the first playback result for this reply can release the confirmation.
        Settlement settlement;
        {
            std::lock_guard lock(mutex);
            if (replyPlayback || argRequestId.empty()) {
                return;
            }
            const bool offered = openOffer && openOffer->chainId == argChainId && openOffer->session.sessionId == argSessionId &&
                openOffer->innkeeperId == argSpeakerId && openOffer->characterId == argCharacterId;
            const bool waiting = awaitingPlayback && awaitingPlayback->frozen.chainId == argChainId &&
                awaitingPlayback->frozen.session.sessionId == argSessionId && awaitingPlayback->frozen.innkeeperId == argSpeakerId &&
                awaitingPlayback->frozen.characterId == argCharacterId && awaitingPlayback->frozen.requestId == argRequestId;
            if (!offered && !waiting) {
                return;
            }
            replyPlayback = Playback{argChainId, argRequestId, argSessionId, argSpeakerId, argCharacterId, fence.load(), argAccepted};
            if (waiting) {
                auto held = std::move(*awaitingPlayback);
                awaitingPlayback.reset();
                const bool same = argAccepted && replyPlayback->fence == held.frozen.fence;
                if (!same) {
                    settlement.report = held.receipt.has_value();
                    settlement.receipt = std::move(held.receipt);
                    settlement.outcome = ActionReceipts::Outcome::REFUSED;
                    settlement.reason = argAccepted ? "stale" : "unspoken";
                } else if (operation || hold) {
                    settlement.report = held.receipt.has_value();
                    settlement.receipt = std::move(held.receipt);
                    settlement.outcome = ActionReceipts::Outcome::REFUSED;
                    settlement.reason = "pending";
                } else {
                    operation = std::move(held);
                    spdlog::info("rent_room_ready chain_id={} cost={}", argChainId, operation->cost);
                }
            }
            touchLocked();
        }
        finish(std::move(settlement));
    }

    void RoomRental::cancelPending(const char* argReason) {
        // A load drops the attempt without restoring anything. Any other cancel before the grant refuses it.
        // After the grant has started, only this same save is allowed to restore the captured owner.
        const std::string_view reason = argReason ? argReason : "";
        const bool load = reason == "load";
        const char* mapped = cancelReason(reason);
        Settlement settlement;
        std::optional<std::uint64_t> dialog;
        {
            std::lock_guard lock(mutex);
            ++fence;
            sceneCaptures.clear();
            if (load) {
                hold.reset();
            }
            const bool sameSave = operation && LoadEpoch::matches(operation->frozen.session);
            if (operation && operation->grantBegun && sameSave && !load) {
                operation->compensate = true;
                if (operation->stage != Stage::ROLLBACK) {
                    operation->finishOutcome = ActionReceipts::Outcome::REFUSED;
                    operation->finishReason = mapped;
                }
                spdlog::info("rent_room_compensate chain_id={} reason={}", operation->frozen.chainId, mapped);
            } else {
                const bool discard = load || reason == "disconnect" || (operation && operation->grantBegun && !sameSave);
                if (operation && operation->grantBegun) {
                    if (operation->receipt) {
                        settlement.receipt = std::move(operation->receipt);
                        settlement.report = true;
                        settlement.discard = true;
                    }
                    operation.reset();
                    awaitingPlayback.reset();
                } else {
                    settlement = takeUnconfirmedLocked(mapped, dialog);
                    if (discard) {
                        settlement.discard = true;
                    }
                }
                openOffer.reset();
                replyPlayback.reset();
                awaitingPlayback.reset();
                grantNote.reset();
                rollbackNote.reset();
            }
            if (dialog) {
                closeToken = dialog;
            }
            if (load) {
                staleBox.reset();
                pendingAnswer.reset();
                settlement.notice.clear();
            }
            touchLocked();
        }
        if (dialog && ActorCondition::onMainThread()) {
            ConfirmationView::close(*dialog, ConfirmationView::Kind::PAYMENT);
        }
        finish(std::move(settlement));
    }

    void RoomRental::queueAnswer(std::uint64_t argToken, std::uint64_t argEpoch, std::int32_t argAnswer) {
        // The first answer waits. Another click cannot grant the room twice.
        std::lock_guard lock(mutex);
        const bool confirming = operation && operation->stage == Stage::CONFIRM && operation->shown && operation->uiToken == argToken;
        const bool withdrawn = staleBox && staleBox->token == argToken;
        if (argEpoch != LoadEpoch::current() || (!confirming && !withdrawn)) {
            return;
        }
        spdlog::info("rent_room_answer token={} answer={} epoch={}", argToken, argAnswer, argEpoch);
        if (pendingAnswer) {
            return;
        }
        pendingAnswer = Answer{argToken, argEpoch, argAnswer};
        touchLocked();
    }

    void RoomRental::onPlayerUpdate(RE::PlayerCharacter& argPlayer) {
        // Idle when no room is offered, showing, granting, or held. Notes are applied before a new question.
        if (!pending.load() || !ActorCondition::onMainThread()) {
            return;
        }
        watchHold();
        closeRequested();
        Answer taken;
        bool haveAnswer = false;
        Settlement expired;
        {
            std::lock_guard lock(mutex);
            const auto now = Clock::now();
            if (openOffer && now >= openOffer->expires) {
                openOffer.reset();
                replyPlayback.reset();
            }
            if (awaitingPlayback && now >= awaitingPlayback->frozen.expires) {
                expired.receipt = std::move(awaitingPlayback->receipt);
                expired.report = expired.receipt.has_value();
                expired.outcome = ActionReceipts::Outcome::EXPIRED;
                expired.reason = "unspoken";
                awaitingPlayback.reset();
                replyPlayback.reset();
            }
            if (pendingAnswer) {
                taken = *pendingAnswer;
                pendingAnswer.reset();
                haveAnswer = true;
            }
            touchLocked();
        }
        finish(std::move(expired));
        if (haveAnswer) {
            answer(taken, argPlayer);
        }
        verifyGrant();
        verifyRollback();
        expireProof();
        present(argPlayer);
    }

    void RoomRental::watchHold() {
        // The stock script clears an unverified room itself. Its state keeps retries blocked in the meantime.
        Hold copy;
        {
            std::lock_guard lock(mutex);
            if (!hold) {
                return;
            }
            copy = *hold;
        }
        if (!holdExpired(copy)) {
            return;
        }
        std::lock_guard lock(mutex);
        if (hold && hold->bedId == copy.bedId && hold->bedNative == copy.bedNative && hold->sinceHours == copy.sinceHours) {
            spdlog::info("rent_room_hold_cleared bed={:08X}", copy.bedId);
            hold.reset();
            touchLocked();
        }
    }

    void RoomRental::closeRequested() {
        // A cancellation recorded off the game thread closes the payment dialog here.
        std::optional<std::uint64_t> token;
        {
            std::lock_guard lock(mutex);
            token = closeToken;
            closeToken.reset();
            if (token) {
                touchLocked();
            }
        }
        if (token) {
            ConfirmationView::close(*token, ConfirmationView::Kind::PAYMENT);
        }
    }

    void RoomRental::present(RE::PlayerCharacter& argPlayer) {
        // The question names the frozen innkeeper and the action's cost. Gold captured here is not the charge.
        Request copy;
        {
            std::lock_guard lock(mutex);
            if (!operation || operation->stage != Stage::CONFIRM) {
                return;
            }
            copy = *operation;
        }
        const auto now = Clock::now();
        if (copy.frozen.fence != fence.load() || !LoadEpoch::matches(copy.frozen.session)) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "cancelled", WITHDRAWN_NOTICE);
            return;
        }
        if (copy.shown) {
            if (now >= copy.confirmBy) {
                failCurrent(copy.operationToken, ActionReceipts::Outcome::EXPIRED, "lifetime",
                    std::format("{}'s room offer expired. Nothing changed.", copy.frozen.npcName));
            } else if (copy.inDialog && !ConfirmationView::isAnswerable(copy.uiToken, ConfirmationView::Kind::PAYMENT)) {
                failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "interrupted", WITHDRAWN_NOTICE);
            }
            return;
        }
        if (now >= copy.frozen.expires) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::EXPIRED, "lifetime",
                std::format("{}'s room offer expired. Nothing changed.", copy.frozen.npcName));
            return;
        }
        if (ServerHandshake::get().rentRoomGeneration() != copy.frozen.generation) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "stale",
                std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName));
            return;
        }
        if (ChatView::isVisible()) {
            std::lock_guard lock(mutex);
            if (operation && operation->operationToken == copy.operationToken && !operation->chatNoticeSent) {
                operation->chatNoticeSent = true;
                notify(std::format("{} asks {} gold for a room. Close the chat to answer.", copy.frozen.npcName, copy.cost));
            }
            return;
        }
        if (UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() || BackgroundLifeView::isVisible() || BrowserView::isVisible() ||
            ConfigManagerView::isVisible() || ConfirmationView::isVisible()) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (!ui || ui->GameIsPaused() || std::ranges::any_of(BLOCKING_MENUS, [ui](std::string_view argMenu) { return ui->IsMenuOpen(argMenu); })) {
            return;
        }
        if (!stillFree(copy.frozen)) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "actor_not_eligible",
                std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName));
            return;
        }
        const auto forms = resolveForms(copy);
        if (!forms.player || forms.player != &argPlayer || !forms.innkeeper || !forms.gold || forms.gold->GetFormID() != TradeTransfer::GOLD_FORM_ID) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::FAILED, "helper_unavailable",
                std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName));
            return;
        }
        const auto playerGold = TradeTransfer::captureOne(forms.player, forms.gold);
        const auto npcGold = TradeTransfer::captureOne(forms.innkeeper, forms.gold);
        if (TradeTransfer::checkGold(playerGold, npcGold, copy.cost) != TradeTransfer::Refusal::NONE) {
            const auto notice = playerGold.total < copy.cost
                ? std::format("You don't have enough gold: {} asks {} gold for a room and you have {}.", copy.frozen.npcName, copy.cost, playerGold.total)
                : std::string("This room can't be rented safely right now. Nothing changed.");
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "engine_refused", notice);
            return;
        }
        std::uint64_t token = 0;
        {
            std::lock_guard lock(mutex);
            if (!operation || operation->operationToken != copy.operationToken || operation->stage != Stage::CONFIRM || operation->shown ||
                operation->frozen.fence != fence.load()) {
                return;
            }
            token = ++nextUiToken;
            operation->uiToken = token;
        }
        // The CHIM dialog's Give Gold button asks, so only the game's Yes/No box repeats the question.
        const auto body = std::format("{} asks {} gold for a room.\n\nYou have {} gold.", copy.frozen.npcName, copy.cost, playerGold.total);
        const auto boxBody = body + std::format("\n\nRent the room from {} for {} gold?", copy.frozen.npcName, copy.cost);
        const bool inDialog = !REL::Module::IsVR() && ConfirmationView::openPayment(token, copy.frozen.session.localEpoch, body,
            [](std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
                RoomRental::get().queueAnswer(argToken, argEpoch, argAccepted ? ANSWER_YES : 1);
            });
        if (!inDialog && (ConfirmationView::isVisible() || !showBox(boxBody, token, copy.frozen.session.localEpoch))) {
            if (ConfirmationView::isVisible()) {
                std::lock_guard lock(mutex);
                if (operation && operation->uiToken == token) {
                    operation->uiToken = 0;
                }
                return;
            }
            failCurrent(copy.operationToken, ActionReceipts::Outcome::FAILED, "helper_unavailable", "The offer could not be shown. Nothing changed.");
            return;
        }
        std::lock_guard lock(mutex);
        if (!operation || operation->uiToken != token) {
            if (inDialog) {
                closeToken = token;
            }
            touchLocked();
            return;
        }
        operation->shown = true;
        operation->inDialog = inDialog;
        operation->confirmBy = now + CONFIRM_LIFETIME;
        touchLocked();
        spdlog::info("rent_room_box_shown token={} dialog={} cost={} player_gold={}", token, inDialog, copy.cost, playerGold.total);
    }

    void RoomRental::answer(const Answer& argAnswer, RE::PlayerCharacter& argPlayer) {
        // The attempt is still the confirmation until this Yes is allowed to call the helper.
        Request copy;
        std::optional<StaleBox> withdrawn;
        {
            std::lock_guard lock(mutex);
            if (staleBox && staleBox->token == argAnswer.token) {
                withdrawn = std::move(staleBox);
                staleBox.reset();
                touchLocked();
            } else if (!operation || operation->stage != Stage::CONFIRM || !operation->shown || operation->uiToken != argAnswer.token) {
                return;
            } else {
                copy = *operation;
            }
        }
        if (withdrawn) {
            notify(withdrawn->notice.empty() ? WITHDRAWN_NOTICE : withdrawn->notice);
            return;
        }
        if (argAnswer.value != ANSWER_YES) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "player_cancel", DECLINED_NOTICE);
            return;
        }
        if (argAnswer.epoch != copy.frozen.session.localEpoch || copy.frozen.fence != fence.load() || !LoadEpoch::matches(copy.frozen.session)) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "cancelled", WITHDRAWN_NOTICE);
            return;
        }
        if (Clock::now() >= copy.confirmBy) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::EXPIRED, "lifetime",
                std::format("{}'s room offer expired. Nothing changed.", copy.frozen.npcName));
            return;
        }
        if (ServerHandshake::get().rentRoomGeneration() != copy.frozen.generation) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "stale",
                std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName));
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (!ui || ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME) || !stillFree(copy.frozen)) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "actor_not_eligible",
                std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName));
            return;
        }
        auto forms = resolveForms(copy);
        if (!forms.player || forms.player != &argPlayer || !formsReady(forms) || !forms.gold || forms.gold->GetFormID() != TradeTransfer::GOLD_FORM_ID ||
            forms.playerBase->GetFormID() == 0) {
            failCurrent(copy.operationToken, ActionReceipts::Outcome::FAILED, "helper_unavailable",
                std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName));
            return;
        }
        const auto playerGold = TradeTransfer::captureOne(forms.player, forms.gold);
        const auto npcGold = TradeTransfer::captureOne(forms.innkeeper, forms.gold);
        if (TradeTransfer::checkGold(playerGold, npcGold, copy.cost) != TradeTransfer::Refusal::NONE) {
            const auto notice = playerGold.total < copy.cost
                ? std::format("You don't have enough gold: {} asks {} gold for a room and you have {}.", copy.frozen.npcName, copy.cost, playerGold.total)
                : std::string("This room can't be rented safely right now. Nothing changed.");
            failCurrent(copy.operationToken, ActionReceipts::Outcome::REFUSED, "engine_refused", notice);
            return;
        }
        const auto playerBaseId = forms.playerBase->GetFormID();
        const auto& operationToken = copy.operationToken;
        {
            std::lock_guard lock(mutex);
            if (!operation || operation->uiToken != argAnswer.token || operation->stage != Stage::CONFIRM || operation->grantBegun ||
                operation->frozen.fence != fence.load() || !LoadEpoch::matches(operation->frozen.session)) {
                return;
            }
            operation->stage = Stage::GRANT;
            operation->playerGold = playerGold;
            operation->npcGold = npcGold;
            operation->goldCaptured = true;
            operation->vanillaDialogueAtGrant = vanillaDialogueGeneration.load();
            operation->playerBaseId = playerBaseId;
            operation->proofBy = Clock::now() + PROOF_WAIT;
            operation->finishOutcome = ActionReceipts::Outcome::FAILED;
            operation->finishReason = "apply_failed";
            touchLocked();
        }
        spdlog::info("rent_room_grant_dispatch token={} cost={} player_base={:08X} owner={:08X}", operationToken, copy.cost, playerBaseId, copy.frozen.ownerId);
        if (!dispatchHelper("RentRoomGrant", forms, operationToken)) {
            failCurrent(operationToken, ActionReceipts::Outcome::FAILED, "helper_unavailable",
                std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName));
        }
    }

    void RoomRental::verifyGrant() {
        // The helper's flag is logged and is not itself the proof. The bed and Variable09 are read here.
        // A false note before the grant starts is a refusal. It does not read the bed or take gold.
        Note note;
        Request copy;
        bool unstarted = false;
        {
            std::lock_guard lock(mutex);
            if (!grantNote || !operation || operation->stage != Stage::GRANT || operation->operationToken != grantNote->token) {
                return;
            }
            if (!operation->grantBegun && grantNote->proved) {
                spdlog::info("rent_room_note_ignored token={} reason=grant_not_started", grantNote->token);
                grantNote.reset();
                touchLocked();
                return;
            }
            unstarted = !operation->grantBegun;
            if (unstarted) {
                // Claim the exact refusal before a delayed begin can authorize the helper.
                operation->grantDecided = true;
            }
            note = *grantNote;
            grantNote.reset();
            copy = *operation;
            touchLocked();
        }
        if (unstarted) {
            // Nothing was written. A stale or compensating attempt keeps the outcome already chosen for it.
            const bool loaded = LoadEpoch::matches(copy.frozen.session);
            const bool withdrawn = loaded && (copy.compensate || copy.frozen.fence != fence.load() ||
                ServerHandshake::get().rentRoomGeneration() != copy.frozen.generation);
            ActionReceipts::Outcome outcome = ActionReceipts::Outcome::REFUSED;
            const char* reason = "actor_not_eligible";
            bool discard = false;
            std::string notice = std::format("{} can't rent a room right now. Nothing changed.", copy.frozen.npcName);
            if (!loaded) {
                outcome = ActionReceipts::Outcome::CANCELLED;
                reason = "stale";
                discard = true;
                notice.clear();
            } else if (copy.compensate) {
                outcome = copy.finishOutcome;
                reason = copy.finishReason;
                notice = WITHDRAWN_NOTICE;
            } else if (withdrawn) {
                reason = "cancelled";
                notice = WITHDRAWN_NOTICE;
            }
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(note.token, outcome, reason, discard, notice, false);
            }
            finish(std::move(settlement));
            return;
        }
        spdlog::info("rent_room_grant_note token={} proved={}", note.token, note.proved);
        if (!LoadEpoch::matches(copy.frozen.session)) {
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(note.token, ActionReceipts::Outcome::CANCELLED, "stale", true, {}, false);
            }
            finish(std::move(settlement));
            return;
        }
        const auto state = readState(copy);
        if (!note.proved || copy.vanillaDialogueAtGrant != vanillaDialogueGeneration.load()) {
            keepUncertain(note.token);
            return;
        }
        const bool stale = copy.compensate || copy.frozen.fence != fence.load() || ServerHandshake::get().rentRoomGeneration() != copy.frozen.generation;
        if (stale) {
            if (state == BedState::GRANTED) {
                startRollback();
            } else if (state == BedState::ORIGINAL) {
                Settlement settlement;
                {
                    std::lock_guard lock(mutex);
                    const auto outcome = copy.compensate ? copy.finishOutcome : ActionReceipts::Outcome::REFUSED;
                    const char* reason = copy.compensate ? copy.finishReason : "cancelled";
                    settlement = releaseLocked(note.token, outcome, reason, false, WITHDRAWN_NOTICE, false);
                }
                finish(std::move(settlement));
            } else {
                keepUncertain(note.token);
            }
            return;
        }
        if (state == BedState::GRANTED) {
            charge();
            return;
        }
        if (state == BedState::ORIGINAL) {
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(note.token, ActionReceipts::Outcome::FAILED, "apply_failed", false,
                    std::format("{}'s room was not rented. Nothing changed.", copy.frozen.npcName), false);
            }
            finish(std::move(settlement));
            return;
        }
        keepUncertain(note.token);
    }

    void RoomRental::charge() {
        // One takeGold. The snapshots are the ones taken when the player agreed, checked again here.
        Request copy;
        {
            std::lock_guard lock(mutex);
            if (!operation || operation->stage != Stage::GRANT || !operation->grantBegun || operation->charged || !operation->goldCaptured ||
                operation->compensate || operation->frozen.fence != fence.load() || !LoadEpoch::matches(operation->frozen.session) ||
                ServerHandshake::get().rentRoomGeneration() != operation->frozen.generation) {
                return;
            }
            operation->charged = true;
            copy = *operation;
        }
        if (readState(copy) != BedState::GRANTED) {
            startRollback();
            return;
        }
        const auto forms = resolveForms(copy);
        if (!forms.player || !forms.innkeeper || !forms.gold) {
            keepUncertain(copy.operationToken);
            return;
        }
        const auto sameParties = [this, copy, forms]() {
            if (copy.frozen.fence != fence.load() || !LoadEpoch::matches(copy.frozen.session) ||
                ServerHandshake::get().rentRoomGeneration() != copy.frozen.generation ||
                copy.vanillaDialogueAtGrant != vanillaDialogueGeneration.load()) {
                return false;
            }
            const auto* player = RE::PlayerCharacter::GetSingleton();
            const auto* innkeeper = resolveActor(copy.frozen.innkeeper, copy.frozen.innkeeperId, copy.frozen.innkeeperNative);
            const auto* gold = TradeTransfer::goldForm();
            return player == forms.player && innkeeper == forms.innkeeper && gold == forms.gold;
        };
        spdlog::info("rent_room_charge token={} cost={} player_gold={} npc_gold={}", copy.operationToken, copy.cost, copy.playerGold.total, copy.npcGold.total);
        const auto result = TradeTransfer::takeGold(forms.player, forms.innkeeper, forms.gold, copy.playerGold, copy.npcGold, copy.cost, sameParties);
        if (result == TradeTransfer::Result::COMPLETED) {
            if (readState(copy) == BedState::GRANTED && LoadEpoch::matches(copy.frozen.session) && copy.frozen.fence == fence.load() &&
                ServerHandshake::get().rentRoomGeneration() == copy.frozen.generation &&
                copy.vanillaDialogueAtGrant == vanillaDialogueGeneration.load()) {
                Settlement settlement;
                {
                    std::lock_guard lock(mutex);
                    settlement = releaseLocked(copy.operationToken, ActionReceipts::Outcome::APPLIED, "gold_transferred", false,
                        std::format("Rented a room from {} for {} gold.", copy.frozen.npcName, copy.cost), false);
                }
                finish(std::move(settlement));
                return;
            }
            keepUncertain(copy.operationToken);
            return;
        }
        if (result == TradeTransfer::Result::REFUSED) {
            spdlog::info("rent_room_charge_noop token={}", copy.operationToken);
            {
                std::lock_guard lock(mutex);
                if (operation && operation->operationToken == copy.operationToken) {
                    operation->finishOutcome = ActionReceipts::Outcome::FAILED;
                    operation->finishReason = "apply_failed";
                }
            }
            startRollback();
            return;
        }
        spdlog::critical("rent_room_charge_unproven token={} result={}", copy.operationToken, static_cast<int>(result));
        keepUncertain(copy.operationToken);
    }

    void RoomRental::startRollback() {
        // Restores the owner captured at the offer. A different save is not restored, and gold is not taken.
        Request copy;
        {
            std::lock_guard lock(mutex);
            if (!operation || !operation->grantBegun || operation->stage == Stage::ROLLBACK || operation->rollbackDecided) {
                return;
            }
            if (!LoadEpoch::matches(operation->frozen.session)) {
                copy = *operation;
            } else {
                operation->stage = Stage::ROLLBACK;
                operation->proofBy = Clock::now() + PROOF_WAIT;
                copy = *operation;
            }
        }
        if (!LoadEpoch::matches(copy.frozen.session)) {
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(copy.operationToken, ActionReceipts::Outcome::CANCELLED, "stale", true, {}, false);
            }
            finish(std::move(settlement));
            return;
        }
        const auto state = readState(copy);
        if (state == BedState::ORIGINAL) {
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(copy.operationToken, copy.finishOutcome, copy.finishReason, false,
                    std::format("{}'s room was not rented. Nothing changed.", copy.frozen.npcName), false);
            }
            finish(std::move(settlement));
            return;
        }
        if (state != BedState::GRANTED) {
            keepUncertain(copy.operationToken);
            return;
        }
        const auto forms = resolveForms(copy);
        spdlog::info("rent_room_rollback_dispatch token={} owner={:08X}", copy.operationToken, copy.frozen.ownerId);
        if (!dispatchHelper("RentRoomRollback", forms, copy.operationToken)) {
            keepUncertain(copy.operationToken);
        }
    }

    void RoomRental::verifyRollback() {
        // A restored owner with Variable09 clear is the rollback. Anything else keeps the bed and stops a new rental.
        Note note;
        Request copy;
        {
            std::lock_guard lock(mutex);
            if (!rollbackNote || !operation || operation->stage != Stage::ROLLBACK || operation->operationToken != rollbackNote->token) {
                return;
            }
            if (!operation->rollbackBegun) {
                spdlog::info("rent_room_note_ignored token={} reason=rollback_not_started", rollbackNote->token);
                rollbackNote.reset();
                touchLocked();
                return;
            }
            note = *rollbackNote;
            rollbackNote.reset();
            copy = *operation;
            touchLocked();
        }
        spdlog::info("rent_room_rollback_note token={} proved={}", note.token, note.proved);
        if (!LoadEpoch::matches(copy.frozen.session)) {
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(note.token, ActionReceipts::Outcome::CANCELLED, "stale", true, {}, false);
            }
            finish(std::move(settlement));
            return;
        }
        if (note.proved && copy.vanillaDialogueAtGrant == vanillaDialogueGeneration.load() && readState(copy) == BedState::ORIGINAL) {
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(note.token, copy.finishOutcome, copy.finishReason, false,
                    std::format("{}'s room was not rented. Nothing changed.", copy.frozen.npcName), false);
            }
            finish(std::move(settlement));
            return;
        }
        keepUncertain(note.token);
    }

    void RoomRental::expireProof() {
        // A missing note never takes gold. A grant that did not start is only an expired question.
        Request copy;
        {
            std::lock_guard lock(mutex);
            if (!operation || operation->stage == Stage::CONFIRM || operation->proofBy.time_since_epoch().count() == 0 || Clock::now() < operation->proofBy) {
                return;
            }
            copy = *operation;
        }
        if (!LoadEpoch::matches(copy.frozen.session)) {
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(copy.operationToken, ActionReceipts::Outcome::CANCELLED, "stale", true, {}, false);
            }
            finish(std::move(settlement));
            return;
        }
        if (copy.stage == Stage::GRANT && !copy.grantBegun) {
            const auto outcome = copy.compensate ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::EXPIRED;
            const char* reason = copy.compensate ? copy.finishReason : "lifetime";
            Settlement settlement;
            {
                std::lock_guard lock(mutex);
                settlement = releaseLocked(copy.operationToken, outcome, reason, false,
                    copy.compensate ? WITHDRAWN_NOTICE : std::format("{}'s room offer expired. Nothing changed.", copy.frozen.npcName), false);
            }
            finish(std::move(settlement));
            return;
        }
        // A helper that began can still have a write queued. The current owner cannot prove a timeout was a no-op.
        spdlog::warn("rent_room_proof_timeout token={} stage={}", copy.operationToken, static_cast<int>(copy.stage));
        keepUncertain(copy.operationToken);
    }

    bool RoomRental::beginRentRoomGrant(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken) {
        // One acceptance for this token. The helper's next calls may arm the timer and change the bed only when this is true.
        // Papyrus registration does not keep this native on the game thread (see EquipGear::begin). answer() resolved
        // the innkeeper and the bed there just before it queued the helper, and the helper rereads the live owner,
        // so off that thread the native handles are not read and only the FormIDs and the state are compared.
        if (argToken.empty()) {
            return false;
        }
        const bool onMain = ActorCondition::onMainThread();
        const bool named = argInnkeeper && argBed;
        const auto innkeeperId = named ? argInnkeeper->GetFormID() : RE::FormID{0};
        const auto bedId = named ? argBed->GetFormID() : RE::FormID{0};
        const auto innkeeperNative = named && onMain ? argInnkeeper->GetHandle().native_handle() : 0u;
        const auto bedNative = named && onMain ? argBed->GetHandle().native_handle() : 0u;
        std::lock_guard lock(mutex);
        if (!operation || operation->operationToken != argToken || operation->stage != Stage::GRANT || operation->grantDecided) {
            return false;
        }
        operation->grantDecided = true;
        const bool same = named && innkeeperId == operation->frozen.innkeeperId && bedId == operation->frozen.bedId &&
            (!onMain || (innkeeperNative == operation->frozen.innkeeperNative && bedNative == operation->frozen.bedNative)) &&
            LoadEpoch::matches(operation->frozen.session) &&
            operation->frozen.fence == fence.load() && ServerHandshake::get().rentRoomGeneration() == operation->frozen.generation &&
            operation->vanillaDialogueAtGrant == vanillaDialogueGeneration.load() && !operation->compensate;
        operation->grantBegun = same;
        spdlog::info("rent_room_grant_begin token={} accepted={} game_thread={}", argToken, same, onMain);
        return same;
    }

    void RoomRental::noteRentRoomGrant(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken, bool argProved) {
        // Queues one report. A started grant is read on the player update. A false report before the start is not.
        if (argToken.empty()) {
            return;
        }
        std::lock_guard lock(mutex);
        if (grantNote || !operation || operation->stage != Stage::GRANT || operation->operationToken != argToken) {
            return;
        }
        grantNote = Note{argToken, argProved && argInnkeeper && argBed};
        touchLocked();
    }

    bool RoomRental::beginRentRoomRollback(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken) {
        // One acceptance, and only for the grant this token already started on this save.
        // Off the game thread the native handles are not read. startRollback() read the bed there before the helper.
        if (argToken.empty()) {
            return false;
        }
        const bool onMain = ActorCondition::onMainThread();
        const bool named = argInnkeeper && argBed;
        const auto innkeeperId = named ? argInnkeeper->GetFormID() : RE::FormID{0};
        const auto bedId = named ? argBed->GetFormID() : RE::FormID{0};
        const auto innkeeperNative = named && onMain ? argInnkeeper->GetHandle().native_handle() : 0u;
        const auto bedNative = named && onMain ? argBed->GetHandle().native_handle() : 0u;
        std::lock_guard lock(mutex);
        if (!operation || operation->operationToken != argToken || operation->stage != Stage::ROLLBACK || !operation->grantBegun || operation->rollbackDecided) {
            return false;
        }
        operation->rollbackDecided = true;
        const bool same = named && innkeeperId == operation->frozen.innkeeperId && bedId == operation->frozen.bedId &&
            (!onMain || (innkeeperNative == operation->frozen.innkeeperNative && bedNative == operation->frozen.bedNative)) &&
            LoadEpoch::matches(operation->frozen.session) &&
            operation->vanillaDialogueAtGrant == vanillaDialogueGeneration.load();
        operation->rollbackBegun = same;
        spdlog::info("rent_room_rollback_begin token={} accepted={} game_thread={}", argToken, same, onMain);
        return same;
    }

    bool RoomRental::canContinueMutation(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken, bool argRollback) {
        // The helper calls this between its own live reads. The native handles are compared only on the game thread.
        if (!argInnkeeper || !argBed || argToken.empty()) {
            return false;
        }
        const bool onMain = ActorCondition::onMainThread();
        std::lock_guard lock(mutex);
        if (!operation || operation->operationToken != argToken || !LoadEpoch::matches(operation->frozen.session) ||
            Clock::now() >= operation->proofBy || operation->vanillaDialogueAtGrant != vanillaDialogueGeneration.load()) {
            return false;
        }
        const auto& frozen = operation->frozen;
        if (argInnkeeper->GetFormID() != frozen.innkeeperId || argBed->GetFormID() != frozen.bedId ||
            (onMain && (argInnkeeper->GetHandle().native_handle() != frozen.innkeeperNative ||
                argBed->GetHandle().native_handle() != frozen.bedNative))) {
            return false;
        }
        if (argRollback) {
            return operation->stage == Stage::ROLLBACK && operation->rollbackBegun;
        }
        return operation->stage == Stage::GRANT && operation->grantBegun && !operation->compensate &&
               frozen.fence == fence.load() && ServerHandshake::get().rentRoomGeneration() == frozen.generation;
    }

    void RoomRental::noteRentRoomRollback(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken, bool argProved) {
        // Queues the report only. The restored owner is read on the player update.
        if (argToken.empty()) {
            return;
        }
        std::lock_guard lock(mutex);
        if (rollbackNote || !operation || operation->stage != Stage::ROLLBACK || operation->operationToken != argToken) {
            return;
        }
        rollbackNote = Note{argToken, argProved && argInnkeeper && argBed};
        touchLocked();
    }
}
