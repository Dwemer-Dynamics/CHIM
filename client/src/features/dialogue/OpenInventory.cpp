// Open inventory and accept gift. The helper is CHIM_Helpers.OpenInventoryMenu. It calls
// beginOpenInventory and, only when that returns true, one donor call:
//   kind 2: Actor.ShowGiftMenu(true, None, false, false)
//   kind 1: Actor.OpenInventory(true) when the actor is a player teammate and CurrentFollowerFaction
//           0005C84E rank is at least 0
//   kind 0: Actor.ShowBarterMenu() for every other open_inventory actor
// Distance above 1000 returns before that claim and does not move the shared 2.5s stamp. 1000 is
// still inside reach. A second action does not replace an unconfirmed watch. Another stock menu
// may hold that same open; the hold refuses this request as pending and is ignored when it is free.
// Applied is one later open of the requested menu, read on the game thread: the menu target handle
// and FormID match, and ContainerMenu is in NPC mode. A later open is not reported again. Closing the menu does not
// cancel an applied receipt. ItemEvents still owns follower exchange and gift facts.

#include "features/dialogue/OpenInventory.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/DirectorSceneActions.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/MenuTargets.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <array>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // CurrentFollowerFaction, repeated here so the menu rule does not call PlayerFollowers::standingOf.
        // standingOf is true for a teammate or this faction. This menu needs both.
        constexpr RE::FormID CURRENT_FOLLOWER_FACTION = 0x0005C84E;
        // Stamps kept for the load. A new actor past this drops the oldest stamp.
        constexpr std::size_t MAX_STAMPS = 64;
        // One extra game-thread read when the open event arrives before the menu can be queried.
        constexpr std::uint8_t MAX_WITNESS_PASSES = 2;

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

        // Donor menu for this action. Gift never selects the container. Both teammate and faction
        // rank select the container. Either condition alone, or neither, selects barter.
        std::int32_t chooseKind(bool argGift, bool argTeammate, bool argFollower) {
            if (argGift) {
                return OpenInventory::KIND_GIFT;
            }
            if (argTeammate && argFollower) {
                return OpenInventory::KIND_CONTAINER;
            }
            return OpenInventory::KIND_BARTER;
        }

        // Menu name the chosen kind has to open. Empty when argKind is not one of the three.
        std::string menuNameFor(std::int32_t argKind) {
            if (argKind == OpenInventory::KIND_GIFT) {
                return std::string(RE::GiftMenu::MENU_NAME);
            }
            if (argKind == OpenInventory::KIND_CONTAINER) {
                return std::string(RE::ContainerMenu::MENU_NAME);
            }
            if (argKind == OpenInventory::KIND_BARTER) {
                return std::string(RE::BarterMenu::MENU_NAME);
            }
            return {};
        }

        // True when argActor's CurrentFollowerFaction rank is at least 0. The donor tests rank greater
        // than -1; GetFactionRank with false uses the same bound as PlayerFollowers.
        bool currentFollower(RE::Actor& argActor) {
            auto* faction = RE::TESForm::LookupByID<RE::TESFaction>(CURRENT_FOLLOWER_FACTION);
            return faction && argActor.GetFactionRank(faction, false) >= 0;
        }

        // The capability generation for the action being checked.
        std::optional<std::uint64_t> generationFor(bool argGift) {
            return argGift ? ServerHandshake::get().acceptGiftGeneration() : ServerHandshake::get().openInventoryGeneration();
        }
    }

    OpenInventory& OpenInventory::get() {
        // One instance for the process. The offers, the watch and the stamps are not saved.
        static OpenInventory instance;
        return instance;
    }

    std::optional<OpenInventory::Gate> OpenInventory::gate(RE::Actor& argActor, const LoadSession& argSession,
        std::int64_t argCharacterId) {
        // Game thread. The actor has to be this load's managed living NPC, and within REACH now.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
            argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess ||
            argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || !withinReach(argActor)) {
            return std::nullopt;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle) || (argCharacterId != 0 && agent->characterId != argCharacterId)) {
            return std::nullopt;
        }
        return Gate{agent->characterId, handle};
    }

    bool OpenInventory::withinReach(const RE::Actor& argActor) {
        // Straight position distance, the same comparison as the donor. A missing player cannot be reached.
        const auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return false;
        }
        const auto distance = argActor.GetPosition().GetDistance(player->GetPosition());
        return distance <= REACH;
    }

    bool OpenInventory::menuBusy() {
        // An item menu already owns the screen, as does the console or a load. The dialogue menu is not
        // included: this action is reached from a direct line and must still be able to open. This is
        // not the donor command-busy flag.
        auto* ui = RE::UI::GetSingleton();
        if (!ui || ui->IsItemMenuOpen()) {
            return true;
        }
        constexpr std::array<std::string_view, 5> blocking = {RE::BarterMenu::MENU_NAME, RE::ContainerMenu::MENU_NAME,
            RE::GiftMenu::MENU_NAME, RE::Console::MENU_NAME, RE::LoadingMenu::MENU_NAME};
        for (const auto menu : blocking) {
            if (ui->IsMenuOpen(menu)) {
                return true;
            }
        }
        return false;
    }

    bool OpenInventory::throttledLocked(RE::FormID argActorId, Clock::time_point argNow) const {
        // Under THROTTLE is too soon. Exactly THROTTLE is allowed. The stamp is left where it is.
        const auto found = stamps.find(argActorId);
        return found != stamps.end() && argNow - found->second < THROTTLE;
    }

    void OpenInventory::stampLocked(RE::FormID argActorId, Clock::time_point argNow) {
        // Written only when the claim accepts the call. The oldest other actor is dropped past the bound.
        if (!stamps.contains(argActorId) && stamps.size() >= MAX_STAMPS) {
            auto oldest = stamps.begin();
            for (auto it = stamps.begin(); it != stamps.end(); ++it) {
                if (it->second < oldest->second) {
                    oldest = it;
                }
            }
            if (oldest != stamps.end()) {
                stamps.erase(oldest);
            }
        }
        stamps[argActorId] = argNow;
    }

    bool OpenInventory::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argConnection, bool argGift) {
        // The flag is recorded only for the actor this line is speaking to. A later line replaces that flag.
        if (argChainId.empty() || argConnection == 0) {
            return false;
        }
        const auto opened = gate(argActor, argSession, 0);
        if (!opened) {
            return false;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        Offer created{argSession, argChainId, owner, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection, argGift,
            std::nullopt};
        std::lock_guard lock(mutex);
        if (argGift) {
            giftOffer = std::move(created);
        } else {
            openOffer = std::move(created);
        }
        return true;
    }

    bool OpenInventory::sceneEligible(RE::Actor& argActor, const LoadSession& argSession, bool argGift) {
        // Same gate as a direct offer. argGift selects the capability. The stored offer is not replaced.
        (void)argGift;
        return ActorCondition::onMainThread() && LoadEpoch::matches(argSession) && static_cast<bool>(gate(argActor, argSession, 0));
    }

    bool OpenInventory::runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        std::int64_t argMessageId, bool argGift, std::optional<ActionReceipt> argReceipt) {
        // The scene ticket is what the menu recheck accepts. The direct-line offer stays in place.
        if (!sceneEligible(argActor, argSession, argGift) || argChainId.empty() || argConnection == 0 || argMessageId <= 0 ||
            generationFor(argGift) != argConnection) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        const auto opened = gate(argActor, argSession, 0);
        if (!opened) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        DirectorSceneActions::SceneTicket ticket;
        ticket.chainId = argChainId;
        ticket.action = argGift ? GIFT_ACTION : OPEN_ACTION;
        ticket.session = argSession;
        ticket.actorId = argActor.GetFormID();
        ticket.characterId = opened->characterId;
        ticket.connection = argConnection;
        DirectorSceneActions::remember(ticket);
        schedule(Pending{argMessageId, argSession, argChainId, ReferenceResolver::toRid(argActor.GetFormID()), argActor.GetFormID(), opened->nativeHandle,
            opened->characterId, argConnection, argGift, argGift ? GIFT_ACTION : OPEN_ACTION, std::move(argReceipt)});
        return true;
    }

    void OpenInventory::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argOpenConnection,
        std::optional<std::uint64_t> argGiftConnection) {
        // Each captured flag stays only while this direct line still carries that capability generation.
        Ended expired;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeOpenConnection = argOpenConnection;
            activeGiftConnection = argGiftConnection;
            const bool sameOpen = openOffer && argOpenConnection && openOffer->chainId == argChainId && openOffer->connection == *argOpenConnection;
            const bool sameGift = giftOffer && argGiftConnection && giftOffer->chainId == argChainId && giftOffer->connection == *argGiftConnection;
            if (!sameOpen) {
                openOffer.reset();
            }
            if (!sameGift) {
                giftOffer.reset();
            }
            expired = expireLocked(Clock::now());
        }
        finish(std::move(expired));
    }

    void OpenInventory::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (openOffer && openOffer->chainId == argChainId) {
            openOffer.reset();
        }
        if (giftOffer && giftOffer->chainId == argChainId) {
            giftOffer.reset();
        }
    }

    OpenInventory::Ended OpenInventory::expireLocked(Clock::time_point argNow) {
        // A watch past its window, or from a load that is no longer playing, cannot be applied.
        if (!watch) {
            return {};
        }
        if (argNow <= watch->until && LoadEpoch::matches(watch->session)) {
            return {};
        }
        Ended ended;
        ended.taken = true;
        ended.messageId = watch->messageId;
        ended.actorId = watch->actorId;
        ended.action = watch->action;
        ended.reason = LoadEpoch::matches(watch->session) ? "menu_not_observed" : "load";
        ended.receipt = std::move(watch->receipt);
        watch.reset();
        observing.store(false, std::memory_order_relaxed);
        return ended;
    }

    void OpenInventory::takeLocked(Ended& argEnded, const char* argReason) {
        // The watch is the only copy that may report. A watch already taken is left alone.
        if (!watch || argEnded.taken) {
            return;
        }
        argEnded.taken = true;
        argEnded.messageId = watch->messageId;
        argEnded.actorId = watch->actorId;
        argEnded.action = watch->action;
        argEnded.reason = argReason;
        argEnded.receipt = std::move(watch->receipt);
        watch.reset();
        observing.store(false, std::memory_order_relaxed);
    }

    void OpenInventory::finish(Ended argEnded) {
        // Applied requires the menu witness. A current miss is expired. An old load drops its receipt.
        if (!argEnded.taken) {
            return;
        }
        const char* action = argEnded.action ? argEnded.action : OPEN_ACTION;
        if (argEnded.applied) {
            spdlog::info("{}_observed message_id={} npc={:08X}", action, argEnded.messageId, argEnded.actorId);
            if (argEnded.receipt) {
                ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::APPLIED, "menu_opened");
            }
            return;
        }
        const char* reason = argEnded.reason ? argEnded.reason : "";
        spdlog::info("{}_rejected message_id={} reason={}", action, argEnded.messageId, reason);
        if (!argEnded.receipt) {
            return;
        }
        if (std::string_view(reason) == "load") {
            ActionReceipts::get().discard(*argEnded.receipt);
            return;
        }
        ActionReceipts::Outcome outcome = ActionReceipts::Outcome::UNKNOWN;
        if (std::string_view(reason) == "menu_not_observed") {
            outcome = ActionReceipts::Outcome::EXPIRED;
        } else if (std::string_view(reason) == "helper_unavailable") {
            outcome = ActionReceipts::Outcome::FAILED;
        } else if (std::string_view(reason) == "superseded") {
            outcome = ActionReceipts::Outcome::CANCELLED;
        } else if (std::string_view(reason) == "throttled" || std::string_view(reason) == "pending" ||
            std::string_view(reason) == "menu_busy" || std::string_view(reason) == "out_of_reach" ||
            std::string_view(reason) == "binding_mismatch" || std::string_view(reason) == "actors_unavailable" ||
            std::string_view(reason) == "not_game_thread") {
            outcome = ActionReceipts::Outcome::REFUSED;
        }
        ActionReceipts::get().report(*argEnded.receipt, outcome, reason);
    }

    void OpenInventory::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt, bool argGift) {
        // The action names the actor and the chain the direct line captured for this flag.
        const char* action = argGift ? GIFT_ACTION : OPEN_ACTION;
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = generationFor(argGift);
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0;
        if (!bound) {
            spdlog::info("{}_rejected message_id={} reason=binding_mismatch", action, argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        Ended expired;
        {
            std::lock_guard lock(mutex);
            expired = expireLocked(Clock::now());
            auto& offer = argGift ? giftOffer : openOffer;
            const auto& activeConnection = argGift ? activeGiftConnection : activeOpenConnection;
            if (offer && offer->acceptedMessageId && *offer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !offer ||
                offer->chainId != chainId || offer->connection != *connection || offer->session != argSession || offer->gift != argGift) {
                superseded = true;
            } else if (offer->acceptedMessageId || offer->ownerRid != owner || offer->actorId != *actorId || offer->characterId != *characterId) {
                mismatch = true;
            } else {
                offer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, owner, offer->actorId, offer->nativeHandle, offer->characterId,
                    offer->connection, argGift, action, std::move(argReceipt)};
            }
        }
        finish(std::move(expired));
        if (replay) {
            spdlog::info("{}_replay message_id={}", action, argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("{}_rejected message_id={} reason=superseded", action, argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("{}_rejected message_id={} reason=binding_mismatch", action, argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void OpenInventory::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before the helper.
        const auto* tasks = SKSE::GetTaskInterface();
        const char* action = argPending.action ? argPending.action : OPEN_ACTION;
        if (!tasks) {
            spdlog::info("{}_rejected message_id={} reason=helper_unavailable", action, argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void OpenInventory::request(Pending argPending) {
        // Game thread. The actor, load, chain, reach, menu, throttle and stock-menu slot are read again
        // before the helper. A free slot leaves the reach and throttle checks as they were.
        const char* action = argPending.action ? argPending.action : OPEN_ACTION;
        if (!LoadEpoch::matches(argPending.session)) {
            Ended ended;
            ended.taken = true;
            ended.messageId = argPending.messageId;
            ended.action = action;
            ended.reason = "load";
            ended.receipt = std::move(argPending.receipt);
            finish(std::move(ended));
            return;
        }
        auto refuse = [&](const char* argReason, ActionReceipts::Outcome argOutcome) {
            spdlog::info("{}_rejected message_id={} reason={}", action, argPending.messageId, argReason ? argReason : "");
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, argOutcome, argReason);
            }
        };
        if (!ActorCondition::onMainThread()) {
            refuse("actors_unavailable", ActionReceipts::Outcome::REFUSED);
            return;
        }
        const auto connection = generationFor(argPending.gift);
        bool current = false;
        bool busy = false;
        bool waiting = false;
        Ended stale;
        {
            std::lock_guard lock(mutex);
            stale = expireLocked(Clock::now());
            const auto& offer = argPending.gift ? giftOffer : openOffer;
            const auto& activeConnection = argPending.gift ? activeGiftConnection : activeOpenConnection;
            const bool scene = connection && *connection == argPending.connection &&
                DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId, argPending.session);
            current = scene || (offer && offer->chainId == argPending.chainId && offer->actorId == argPending.actorId &&
                offer->characterId == argPending.characterId && offer->connection == argPending.connection &&
                offer->session == argPending.session && offer->gift == argPending.gift && activeChain == argPending.chainId && connection &&
                activeConnection && *activeConnection == *connection && *connection == argPending.connection);
            waiting = throttledLocked(argPending.actorId, Clock::now());
            busy = slotHeld || (watch && Clock::now() <= watch->until && LoadEpoch::matches(watch->session));
        }
        finish(std::move(stale));
        if (!current) {
            refuse("superseded", ActionReceipts::Outcome::CANCELLED);
            return;
        }
        if (busy) {
            // A menu is already waiting on its open, so this request does not queue another helper.
            refuse("pending", ActionReceipts::Outcome::REFUSED);
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle) {
            refuse("actors_unavailable", ActionReceipts::Outcome::REFUSED);
            return;
        }
        if (!gate(*actor, argPending.session, argPending.characterId)) {
            refuse(withinReach(*actor) ? "actors_unavailable" : "out_of_reach", ActionReceipts::Outcome::REFUSED);
            return;
        }
        if (waiting) {
            refuse("throttled", ActionReceipts::Outcome::REFUSED);
            return;
        }
        if (menuBusy()) {
            refuse("menu_busy", ActionReceipts::Outcome::REFUSED);
            return;
        }
        const auto kind = chooseKind(argPending.gift, actor->IsPlayerTeammate(), currentFollower(*actor));
        const auto menuName = menuNameFor(kind);
        const auto token = Uuid::random();
        bool armed = false;
        const char* why = "superseded";
        {
            std::lock_guard lock(mutex);
            stale = expireLocked(Clock::now());
            const auto now = Clock::now();
            const auto stillConnection = generationFor(argPending.gift);
            const auto& offer = argPending.gift ? giftOffer : openOffer;
            const auto& activeConnection = argPending.gift ? activeGiftConnection : activeOpenConnection;
            const bool scene = stillConnection && *stillConnection == argPending.connection &&
                DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId, argPending.session);
            const bool still = LoadEpoch::matches(argPending.session) && stillConnection && *stillConnection == argPending.connection &&
                (scene || (offer && offer->chainId == argPending.chainId && offer->connection == argPending.connection &&
                    activeChain == argPending.chainId && activeConnection && *activeConnection == argPending.connection)) &&
                !throttledLocked(argPending.actorId, now) && !slotHeld &&
                !(watch && now <= watch->until && LoadEpoch::matches(watch->session));
            if (still) {
                Watch created;
                created.messageId = argPending.messageId;
                created.session = argPending.session;
                created.chainId = argPending.chainId;
                created.actorId = argPending.actorId;
                created.nativeHandle = argPending.nativeHandle;
                created.characterId = argPending.characterId;
                created.connection = argPending.connection;
                created.gift = argPending.gift;
                created.action = action;
                created.kind = kind;
                created.menuName = menuName;
                created.token = token;
                created.receipt = std::move(argPending.receipt);
                created.until = now + OBSERVATION_WINDOW;
                watch = std::move(created);
                observing.store(true, std::memory_order_relaxed);
                armed = true;
            } else if (!LoadEpoch::matches(argPending.session)) {
                why = "load";
            } else if (throttledLocked(argPending.actorId, now)) {
                why = "throttled";
            } else if (slotHeld || (watch && now <= watch->until && LoadEpoch::matches(watch->session))) {
                why = "pending";
            }
        }
        finish(std::move(stale));
        if (!armed) {
            if (std::string_view(why) == "load") {
                Ended ended;
                ended.taken = true;
                ended.messageId = argPending.messageId;
                ended.action = action;
                ended.reason = "load";
                ended.receipt = std::move(argPending.receipt);
                finish(std::move(ended));
            } else if (std::string_view(why) == "superseded") {
                refuse(why, ActionReceipts::Outcome::CANCELLED);
            } else {
                refuse(why, ActionReceipts::Outcome::REFUSED);
            }
            return;
        }
        if (!Papyrus::openInventoryMenu(actor, kind, token)) {
            Ended ended;
            {
                std::lock_guard lock(mutex);
                if (watch && watch->messageId == argPending.messageId && watch->token == token && !watch->issued) {
                    takeLocked(ended, "helper_unavailable");
                }
            }
            finish(std::move(ended));
        }
    }

    bool OpenInventory::begin(RE::Actor* argNpc, std::int32_t argKind, const std::string& argToken) {
        // One token, one acceptance. The helper's next call is the donor menu only when this returns true.
        // Chain, connection, load, kind and the throttle are checked on any thread; the stamp moves only on
        // acceptance. The actor, reach and the busy menus are read again only on the game thread.
        if (argToken.empty()) {
            return false;
        }
        // Papyrus registration does not keep this native on the game thread: some setups run it on a VM thread
        // (the same case as EquipGear::begin). request() already read the actor, reach, throttle and the busy
        // menus on the game thread just before it queued the helper, so off that thread only the state checks
        // and the actor's FormID are compared here, and no other engine state is read. The menu is still reported
        // applied only when the witness sees it open on the game thread.
        const bool onMain = ActorCondition::onMainThread();
        bool sameActor = argNpc != nullptr;
        bool inReach = true;
        bool blockedMenu = false;
        if (onMain) {
            const auto* state = argNpc ? argNpc->AsActorState() : nullptr;
            sameActor = argNpc && state && argNpc->GetHandle().native_handle() != 0 &&
                state->GetLifeState() == RE::ACTOR_LIFE_STATE::kAlive;
            inReach = sameActor && withinReach(*argNpc);
            blockedMenu = menuBusy();
        }
        Ended ended;
        bool accepted = false;
        {
            std::lock_guard lock(mutex);
            if (!watch || watch->token != argToken || watch->issued) {
                return false;
            }
            ended = expireLocked(Clock::now());
            if (!ended.taken && watch && watch->token == argToken && !watch->issued) {
                const auto generation = generationFor(watch->gift);
                const auto& offer = watch->gift ? giftOffer : openOffer;
                const auto& activeConnection = watch->gift ? activeGiftConnection : activeOpenConnection;
                const bool scene = generation && *generation == watch->connection &&
                    DirectorSceneActions::holds(watch->chainId, watch->connection, watch->actorId, watch->characterId, watch->session);
                const bool bound = LoadEpoch::matches(watch->session) && generation && *generation == watch->connection &&
                    (scene || (activeChain == watch->chainId && activeConnection && *activeConnection == watch->connection && offer &&
                        offer->chainId == watch->chainId && offer->connection == watch->connection && offer->actorId == watch->actorId &&
                        offer->characterId == watch->characterId && offer->session == watch->session && offer->gift == watch->gift));
                const bool actorMatches = sameActor && argNpc->GetFormID() == watch->actorId &&
                    (!onMain || argNpc->GetHandle().native_handle() == watch->nativeHandle);
                if (!bound) {
                    takeLocked(ended, LoadEpoch::matches(watch->session) ? "superseded" : "load");
                } else if (!actorMatches) {
                    takeLocked(ended, "actors_unavailable");
                } else if (argKind != watch->kind || menuNameFor(argKind).empty()) {
                    takeLocked(ended, "binding_mismatch");
                } else if (!inReach) {
                    takeLocked(ended, "out_of_reach");
                } else if (blockedMenu) {
                    takeLocked(ended, "menu_busy");
                } else if (throttledLocked(watch->actorId, Clock::now())) {
                    takeLocked(ended, "throttled");
                } else {
                    watch->issued = true;
                    watch->until = Clock::now() + OBSERVATION_WINDOW;
                    stampLocked(watch->actorId, Clock::now());
                    accepted = true;
                    if (!onMain) {
                        spdlog::info("{}_begin_off_game_thread message_id={} checked_by=request", watch->action ? watch->action : OPEN_ACTION,
                            watch->messageId);
                    }
                }
            }
        }
        finish(std::move(ended));
        return accepted;
    }

    bool OpenInventory::tryClaimMenuSlot() {
        // Closes an already expired inventory or gift watch, then takes the slot only when nothing
        // is waiting. A live watch stays the witness for that action.
        Ended expired;
        bool claimed = false;
        {
            std::lock_guard lock(mutex);
            expired = expireLocked(Clock::now());
            if (!slotHeld && !watch) {
                slotHeld = true;
                claimed = true;
            }
        }
        finish(std::move(expired));
        return claimed;
    }

    void OpenInventory::releaseMenuSlot() {
        // The other action has finished its witness or given up. Inventory and gift watches stay.
        std::lock_guard lock(mutex);
        slotHeld = false;
    }

    void OpenInventory::onMenu(std::string argMenuName, bool argOpening) {
        // Any thread. The name is copied. A close does not cancel a menu already applied.
        if (!observing.load(std::memory_order_relaxed)) {
            return;
        }
        Ended expired;
        bool look = false;
        {
            std::lock_guard lock(mutex);
            expired = expireLocked(Clock::now());
            if (!expired.taken && argOpening && watch && watch->issued && argMenuName == watch->menuName) {
                watch->opened = true;
                look = true;
            }
        }
        finish(std::move(expired));
        if (!look) {
            return;
        }
        if (!ActorCondition::onMainThread()) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [this]() { witness(); });
            return;
        }
        witness();
    }

    void OpenInventory::witness() {
        // Game thread. The open event only names the menu. The target is read here, once the menu is up.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        Ended expired;
        Watch copy;
        bool have = false;
        {
            std::lock_guard lock(mutex);
            expired = expireLocked(Clock::now());
            if (!expired.taken && watch && watch->issued && watch->opened) {
                copy = *watch;
                have = true;
            }
        }
        finish(std::move(expired));
        if (!have) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        const bool shown = ui && ui->IsMenuOpen(copy.menuName);
        RE::RefHandle handle = 0;
        bool npcMode = true;
        bool ready = shown;
        if (shown && copy.kind == KIND_CONTAINER) {
            auto menu = ui->GetMenu<RE::ContainerMenu>();
            npcMode = menu && menu->GetContainerMode() == RE::ContainerMenu::ContainerMode::kNPCMode;
            handle = RE::ContainerMenu::GetTargetRefHandle();
            ready = static_cast<bool>(menu);
        } else if (shown && copy.kind == KIND_BARTER) {
            auto menu = ui->GetMenu<RE::BarterMenu>();
            handle = MenuTargets::barterTarget();
            ready = static_cast<bool>(menu);
        } else if (shown && copy.kind == KIND_GIFT) {
            auto menu = ui->GetMenu<RE::GiftMenu>();
            handle = MenuTargets::giftReceiver();
            ready = static_cast<bool>(menu);
        }
        if (!ready) {
            bool again = false;
            {
                std::lock_guard lock(mutex);
                if (watch && watch->token == copy.token && watch->issued && watch->opened && watch->witnessPasses < MAX_WITNESS_PASSES) {
                    ++watch->witnessPasses;
                    again = true;
                } else if (watch && watch->token == copy.token) {
                    watch->opened = false;
                }
            }
            if (again) {
                const auto* tasks = SKSE::GetTaskInterface();
                if (tasks) {
                    GameTask::add(tasks, [this]() { witness(); });
                }
            }
            return;
        }
        RE::NiPointer<RE::TESObjectREFR> ref;
        const bool matched = npcMode && handle != 0 && handle == copy.nativeHandle && RE::LookupReferenceByHandle(handle, ref) && ref &&
            ref->GetFormID() == copy.actorId && ref->GetHandle().native_handle() == copy.nativeHandle;
        if (!matched) {
            std::lock_guard lock(mutex);
            if (watch && watch->token == copy.token && watch->issued) {
                watch->opened = false;
                spdlog::info("{}_ignored message_id={} reason={} expected_handle={:08X} menu_handle={:08X}", copy.action ? copy.action : OPEN_ACTION,
                    copy.messageId, npcMode ? "target_mismatch" : "not_npc_mode", copy.nativeHandle, handle);
            }
            return;
        }
        Ended ended;
        {
            std::lock_guard lock(mutex);
            expired = expireLocked(Clock::now());
            if (!expired.taken && watch && watch->token == copy.token && watch->issued && watch->opened &&
                watch->nativeHandle == copy.nativeHandle && watch->actorId == copy.actorId && watch->menuName == copy.menuName) {
                ended.taken = true;
                ended.applied = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.action = watch->action;
                ended.reason = "menu_opened";
                ended.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            }
        }
        finish(std::move(expired));
        finish(std::move(ended));
    }

    void OpenInventory::onPlayerUpdate() {
        // Idle cost is the atomic. The lock is taken only while a menu watch exists.
        if (!observing.load(std::memory_order_relaxed) || !ActorCondition::onMainThread()) {
            return;
        }
        Ended ended;
        bool retry = false;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
            retry = watch && watch->issued && watch->opened;
        }
        finish(std::move(ended));
        if (retry) {
            witness();
        }
    }

    void OpenInventory::onActorLost(RE::FormID argActorId) {
        // The actor can no longer show the menu we asked for. The receipt is not applied.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
            if (!ended.taken && watch && watch->actorId == argActorId) {
                takeLocked(ended, "actor_lost");
            }
        }
        finish(std::move(ended));
    }

    void OpenInventory::clear() {
        // Local only. A menu that was not witnessed is not posted after the load. The shared stamp goes too.
        // The other action's slot is released by that action's own clear, not here.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (watch) {
                ended.taken = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.action = watch->action;
                ended.reason = "load";
                ended.receipt = std::move(watch->receipt);
                watch.reset();
            }
            observing.store(false, std::memory_order_relaxed);
            openOffer.reset();
            giftOffer.reset();
            activeChain.clear();
            activeOpenConnection.reset();
            activeGiftConnection.reset();
            stamps.clear();
        }
        finish(std::move(ended));
    }
}
