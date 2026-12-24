// Training. The helper is CHIM_Helpers.ShowTrainingMenu. It calls beginTraining and, only when that
// returns true, Game.ShowTrainingMenu(actor). The class trains only when maximumTrainingLevel is
// greater than 0 and teaches is one of the eighteen class skills. There is no distance check and no
// per-actor stamp. A second menu is not opened while this witness, or an inventory or gift witness,
// is still unconfirmed. Applied is one later Training Menu open, read on the game thread from that
// menu's GetRuntimeData trainer. A skill change and a fee are not read and are not reported.

#include "features/dialogue/Training.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/DirectorSceneActions.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/OpenInventory.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <array>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // One extra game-thread read when the open event arrives before the trainer can be queried.
        constexpr std::uint8_t MAX_WITNESS_PASSES = 2;
        // The result may carry only these fields. A model argument, a rechat object or a plugin flag
        // is another field and is refused.
        constexpr std::array<std::string_view, 5> RESULT_KEYS = {"kind", "action", "owner_rid", "character_id", "training"};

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

        // True when the actor class can open the stock training menu. Level 0 does not train.
        // A teaches value outside the class skill enumeration does not train, even with a positive level.
        bool trains(const RE::Actor& argActor) {
            const auto* base = argActor.GetActorBase();
            const auto* npcClass = base ? base->npcClass : nullptr;
            if (!npcClass || npcClass->data.maximumTrainingLevel == 0) {
                return false;
            }
            switch (npcClass->data.teaches.underlying()) {
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kOneHanded):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kTwoHanded):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kArchery):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kBlock):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kSmithing):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kHeavyArmor):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kLightArmor):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kPickpocket):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kLockpicking):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kSneak):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kAlchemy):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kSpeech):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kAlteration):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kConjuration):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kDestruction):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kIllusion):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kRestoration):
                case static_cast<std::uint8_t>(RE::CLASS_DATA::Skill::kEnchanting):
                    return true;
                default:
                    return false;
            }
        }

        // True when the result is exactly the training action and the boolean true, with no other field.
        bool plainResult(const nlohmann::json& argResult) {
            if (!argResult.is_object() || argResult.size() != RESULT_KEYS.size()) {
                return false;
            }
            for (const auto key : RESULT_KEYS) {
                if (!argResult.contains(key)) {
                    return false;
                }
            }
            const auto flag = argResult.find(Training::RESULT_FIELD);
            return argResult.at("kind") == "npc_action" && argResult.at("action") == Training::ACTION && flag != argResult.end() &&
                flag->is_boolean() && flag->get<bool>();
        }

        // True when an item menu, the console, a load or the training menu already owns the screen.
        bool screenBusy() {
            auto* ui = RE::UI::GetSingleton();
            return OpenInventory::menuBusy() || (ui && ui->IsMenuOpen(RE::TrainingMenu::MENU_NAME));
        }
    }

    Training& Training::get() {
        // One instance for the process. The offer and the watch are not saved.
        static Training instance;
        return instance;
    }

    std::optional<Training::Gate> Training::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId) {
        // Game thread. The actor has to be this load's managed living trainer. Distance is not a gate.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
            argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess ||
            argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || !trains(argActor)) {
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

    bool Training::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection) {
        // The flag is recorded only for the trainer this line is speaking to. A later line replaces it.
        if (argChainId.empty() || argConnection == 0) {
            return false;
        }
        const auto opened = gate(argActor, argSession, 0);
        if (!opened) {
            return false;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        Offer created{argSession, argChainId, owner, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection, std::nullopt};
        std::lock_guard lock(mutex);
        capturedOffer = std::move(created);
        return true;
    }

    bool Training::sceneEligible(RE::Actor& argActor, const LoadSession& argSession) {
        // Same trainer gate as a direct offer. The stored offer is not replaced.
        return ActorCondition::onMainThread() && LoadEpoch::matches(argSession) && static_cast<bool>(gate(argActor, argSession, 0));
    }

    bool Training::runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt) {
        // The scene ticket is what the menu recheck accepts. The direct-line offer stays in place.
        if (!sceneEligible(argActor, argSession) || argChainId.empty() || argConnection == 0 || argMessageId <= 0 ||
            ServerHandshake::get().trainingGeneration() != argConnection) {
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
        ticket.action = ACTION;
        ticket.session = argSession;
        ticket.actorId = argActor.GetFormID();
        ticket.characterId = opened->characterId;
        ticket.connection = argConnection;
        DirectorSceneActions::remember(ticket);
        schedule(Pending{argMessageId, argSession, argChainId, ReferenceResolver::toRid(argActor.GetFormID()), argActor.GetFormID(), opened->nativeHandle,
            opened->characterId, argConnection, std::move(argReceipt)});
        return true;
    }

    void Training::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured flag stays only while this direct line still carries that capability generation.
        Ended expired;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            expired = expireLocked(Clock::now());
        }
        finish(std::move(expired));
    }

    void Training::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    Training::Ended Training::expireLocked(Clock::time_point argNow) {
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
        ended.reason = LoadEpoch::matches(watch->session) ? "menu_not_observed" : "load";
        ended.receipt = std::move(watch->receipt);
        watch.reset();
        observing.store(false, std::memory_order_relaxed);
        return ended;
    }

    void Training::takeLocked(Ended& argEnded, const char* argReason) {
        // The watch is the only copy that may report. A watch already taken is left alone.
        if (!watch || argEnded.taken) {
            return;
        }
        argEnded.taken = true;
        argEnded.messageId = watch->messageId;
        argEnded.actorId = watch->actorId;
        argEnded.reason = argReason;
        argEnded.receipt = std::move(watch->receipt);
        watch.reset();
        observing.store(false, std::memory_order_relaxed);
    }

    void Training::releaseHold() {
        // The stock-menu slot belongs to this action only while holdingSlot is set.
        bool release = false;
        {
            std::lock_guard lock(mutex);
            release = holdingSlot;
            holdingSlot = false;
        }
        if (release) {
            OpenInventory::get().releaseMenuSlot();
        }
    }

    void Training::finish(Ended argEnded) {
        // Applied requires the trainer witness. A current miss is expired. An old load drops its receipt.
        // The slot stays while a newer watch has already replaced the one this ending closed.
        if (!argEnded.taken) {
            return;
        }
        bool release = false;
        {
            std::lock_guard lock(mutex);
            if (!watch) {
                release = holdingSlot;
                holdingSlot = false;
            }
        }
        if (release) {
            OpenInventory::get().releaseMenuSlot();
        }
        if (argEnded.applied) {
            spdlog::info("training_observed message_id={} npc={:08X}", argEnded.messageId, argEnded.actorId);
            if (argEnded.receipt) {
                ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::APPLIED, "menu_opened");
            }
            return;
        }
        const char* reason = argEnded.reason ? argEnded.reason : "";
        spdlog::info("training_rejected message_id={} reason={}", argEnded.messageId, reason);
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
        } else if (std::string_view(reason) == "pending" || std::string_view(reason) == "menu_busy" ||
            std::string_view(reason) == "binding_mismatch" || std::string_view(reason) == "actors_unavailable" ||
            std::string_view(reason) == "not_game_thread") {
            outcome = ActionReceipts::Outcome::REFUSED;
        }
        ActionReceipts::get().report(*argEnded.receipt, outcome, reason);
    }

    void Training::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the trainer and the chain the direct line captured. Extra result fields are refused.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().trainingGeneration();
        const bool shaped = plainResult(result) && !argPayload.contains("rechat");
        const bool bound = shaped && !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0;
        if (!bound) {
            spdlog::info("training_rejected message_id={} reason=binding_mismatch", argMessageId);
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
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId || capturedOffer->characterId != *characterId) {
                mismatch = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, owner, capturedOffer->actorId, capturedOffer->nativeHandle, capturedOffer->characterId,
                    capturedOffer->connection, std::move(argReceipt)};
            }
        }
        finish(std::move(expired));
        if (replay) {
            spdlog::info("training_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("training_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("training_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void Training::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before the helper.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("training_rejected message_id={} reason=helper_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void Training::request(Pending argPending) {
        // Game thread. The trainer, load, chain, menu and stock-menu slot are read again before the helper.
        // Distance and the inventory throttle are not read.
        if (!LoadEpoch::matches(argPending.session)) {
            Ended ended;
            ended.taken = true;
            ended.messageId = argPending.messageId;
            ended.reason = "load";
            ended.receipt = std::move(argPending.receipt);
            finish(std::move(ended));
            return;
        }
        auto refuse = [&](const char* argReason, ActionReceipts::Outcome argOutcome) {
            spdlog::info("training_rejected message_id={} reason={}", argPending.messageId, argReason ? argReason : "");
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, argOutcome, argReason);
            }
        };
        if (!ActorCondition::onMainThread()) {
            refuse("actors_unavailable", ActionReceipts::Outcome::REFUSED);
            return;
        }
        const auto connection = ServerHandshake::get().trainingGeneration();
        bool current = false;
        Ended stale;
        {
            std::lock_guard lock(mutex);
            stale = expireLocked(Clock::now());
            const bool scene = connection && *connection == argPending.connection &&
                DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId, argPending.session);
            current = scene || (capturedOffer && capturedOffer->chainId == argPending.chainId && capturedOffer->actorId == argPending.actorId &&
                capturedOffer->characterId == argPending.characterId && capturedOffer->connection == argPending.connection &&
                capturedOffer->session == argPending.session && activeChain == argPending.chainId && connection && activeConnection &&
                *activeConnection == *connection && *connection == argPending.connection);
        }
        finish(std::move(stale));
        if (!current) {
            refuse("superseded", ActionReceipts::Outcome::CANCELLED);
            return;
        }
        if (!OpenInventory::get().tryClaimMenuSlot()) {
            // A menu is already waiting on its open, so this request does not queue another helper.
            refuse("pending", ActionReceipts::Outcome::REFUSED);
            return;
        }
        {
            std::lock_guard lock(mutex);
            holdingSlot = true;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle || !gate(*actor, argPending.session, argPending.characterId)) {
            releaseHold();
            refuse("actors_unavailable", ActionReceipts::Outcome::REFUSED);
            return;
        }
        if (screenBusy()) {
            releaseHold();
            refuse("menu_busy", ActionReceipts::Outcome::REFUSED);
            return;
        }
        const auto token = Uuid::random();
        const auto menuName = std::string(RE::TrainingMenu::MENU_NAME);
        bool armed = false;
        const char* why = "superseded";
        Ended staleClaim;
        {
            std::lock_guard lock(mutex);
            staleClaim = expireLocked(Clock::now());
            const auto now = Clock::now();
            const auto stillConnection = ServerHandshake::get().trainingGeneration();
            const bool scene = stillConnection && *stillConnection == argPending.connection &&
                DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId, argPending.session);
            const bool still = holdingSlot && LoadEpoch::matches(argPending.session) && !watch &&
                (scene || (capturedOffer && capturedOffer->chainId == argPending.chainId && capturedOffer->connection == argPending.connection &&
                    activeChain == argPending.chainId && activeConnection && *activeConnection == argPending.connection && stillConnection &&
                    *stillConnection == argPending.connection));
            if (still) {
                Watch created;
                created.messageId = argPending.messageId;
                created.session = argPending.session;
                created.chainId = argPending.chainId;
                created.actorId = argPending.actorId;
                created.nativeHandle = argPending.nativeHandle;
                created.characterId = argPending.characterId;
                created.connection = argPending.connection;
                created.menuName = menuName;
                created.token = token;
                created.receipt = std::move(argPending.receipt);
                created.until = now + OBSERVATION_WINDOW;
                watch = std::move(created);
                observing.store(true, std::memory_order_relaxed);
                armed = true;
            } else if (!LoadEpoch::matches(argPending.session)) {
                why = "load";
            } else if (!holdingSlot || watch) {
                why = "pending";
            }
        }
        finish(std::move(staleClaim));
        if (!armed) {
            // A watch that is still recorded owns the slot. Releasing it here would free that witness.
            bool watched = false;
            {
                std::lock_guard lock(mutex);
                watched = watch.has_value();
            }
            if (!watched) {
                releaseHold();
            }
            if (std::string_view(why) == "load") {
                Ended ended;
                ended.taken = true;
                ended.messageId = argPending.messageId;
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
        if (!Papyrus::showTrainingMenu(actor, token)) {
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

    bool Training::begin(RE::Actor* argNpc, const std::string& argToken) {
        // One token, one acceptance. The helper's next call is Game.ShowTrainingMenu only when this returns true.
        // Chain, connection and load are checked on any thread. The trainer and the open menus are read again
        // only on the game thread. Distance and the inventory stamp are not checks here.
        if (argToken.empty()) {
            return false;
        }
        // Papyrus registration does not keep this native on the game thread (see EquipGear::begin). request() read
        // the trainer and the open menus on the game thread just before it queued the helper, so off that thread
        // only the state checks and the trainer's FormID are compared. The witness still proves the open menu.
        const bool onMain = ActorCondition::onMainThread();
        bool sameActor = argNpc != nullptr;
        bool blockedMenu = false;
        if (onMain) {
            const auto* state = argNpc ? argNpc->AsActorState() : nullptr;
            sameActor = argNpc && state && argNpc->GetHandle().native_handle() != 0 &&
                state->GetLifeState() == RE::ACTOR_LIFE_STATE::kAlive && trains(*argNpc);
            blockedMenu = screenBusy();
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
                const auto generation = ServerHandshake::get().trainingGeneration();
                const bool scene = generation && *generation == watch->connection &&
                    DirectorSceneActions::holds(watch->chainId, watch->connection, watch->actorId, watch->characterId, watch->session);
                const bool bound = LoadEpoch::matches(watch->session) && generation && *generation == watch->connection &&
                    (scene || (activeChain == watch->chainId && activeConnection && *activeConnection == watch->connection && capturedOffer &&
                        capturedOffer->chainId == watch->chainId && capturedOffer->connection == watch->connection &&
                        capturedOffer->actorId == watch->actorId && capturedOffer->characterId == watch->characterId &&
                        capturedOffer->session == watch->session));
                const bool actorMatches = sameActor && argNpc->GetFormID() == watch->actorId &&
                    (!onMain || argNpc->GetHandle().native_handle() == watch->nativeHandle);
                if (!bound) {
                    takeLocked(ended, LoadEpoch::matches(watch->session) ? "superseded" : "load");
                } else if (!actorMatches) {
                    takeLocked(ended, "actors_unavailable");
                } else if (blockedMenu) {
                    takeLocked(ended, "menu_busy");
                } else {
                    watch->issued = true;
                    watch->until = Clock::now() + OBSERVATION_WINDOW;
                    accepted = true;
                    if (!onMain) {
                        spdlog::info("training_begin_off_game_thread message_id={} checked_by=request", watch->messageId);
                    }
                }
            }
        }
        finish(std::move(ended));
        return accepted;
    }

    void Training::onMenu(std::string argMenuName, bool argOpening) {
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

    void Training::witness() {
        // Game thread. The trainer is the live menu's pinned runtime data, not a handle from another menu.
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
        auto menu = ui ? ui->GetMenu<RE::TrainingMenu>() : RE::GPtr<RE::TrainingMenu>{};
        const bool shown = ui && menu && ui->IsMenuOpen(copy.menuName);
        RE::Actor* trainer = shown ? menu->GetRuntimeData().trainer : nullptr;
        if (!shown || !trainer) {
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
        const bool matched = trainer->GetFormID() == copy.actorId && trainer->GetHandle().native_handle() == copy.nativeHandle;
        if (!matched) {
            std::lock_guard lock(mutex);
            if (watch && watch->token == copy.token && watch->issued) {
                watch->opened = false;
                spdlog::info("training_ignored message_id={} reason=trainer_mismatch", copy.messageId);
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
                ended.reason = "menu_opened";
                ended.receipt = std::move(watch->receipt);
                watch.reset();
                observing.store(false, std::memory_order_relaxed);
            }
        }
        finish(std::move(expired));
        finish(std::move(ended));
    }

    void Training::onPlayerUpdate() {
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

    void Training::onActorLost(RE::FormID argActorId) {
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

    void Training::clear() {
        // Local only. A menu that was not witnessed is not posted after the load. The slot is released.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (watch) {
                ended.taken = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.reason = "load";
                ended.receipt = std::move(watch->receipt);
                watch.reset();
            }
            observing.store(false, std::memory_order_relaxed);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
        }
        finish(std::move(ended));
        releaseHold();
    }
}
