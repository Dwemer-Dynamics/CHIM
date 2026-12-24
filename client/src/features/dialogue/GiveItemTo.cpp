// Give item. The walk is the same CHIM_Helpers.GiveGoldApproach used for gold: one KeepOffsetFromActor
// slot, cleared only through ReleaseOwnedApproach. A close NPC and the player do not take that slot
// and are not asked to confirm. The stack is proved with the purchase stack read, and the receipt
// item_transferred is sent only after both counts moved by the captured amount. Gold is never chosen.

#include "features/dialogue/GiveItemTo.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/InventoryDetail.h"
#include "features/references/ReferenceResolver.h"
#include "features/trading/TradeTransfer.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cctype>
#include <cmath>
#include <cstdint>
#include <format>
#include <limits>
#include <string_view>
#include <unordered_map>
#include <utility>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NPC_RECIPIENTS = 32;
        constexpr std::size_t MAX_NAME_BYTES = 96;
        constexpr std::size_t MAX_STACK_NAME_BYTES = 160;

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing, not an integer, or out of range.
        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            try {
                return found->get<std::int64_t>();
            } catch (const nlohmann::json::exception&) {
                return std::nullopt;
            }
        }

        // Lower-case, with surrounding spaces removed, for one exact name comparison.
        std::string fold(std::string argValue) {
            while (!argValue.empty() && std::isspace(static_cast<unsigned char>(argValue.front()))) {
                argValue.erase(argValue.begin());
            }
            while (!argValue.empty() && std::isspace(static_cast<unsigned char>(argValue.back()))) {
                argValue.pop_back();
            }
            for (char& character : argValue) {
                character = static_cast<char>(std::tolower(static_cast<unsigned char>(character)));
            }
            return argValue;
        }

        // True when argActor is asleep or waking. Sitting and riding are awake.
        bool sleeping(const RE::Actor& argActor) {
            switch (argActor.AsActorState()->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSleep:
                case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
                case RE::SIT_SLEEP_STATE::kIsSleeping:
                case RE::SIT_SLEEP_STATE::kWantToWake:
                    return true;
                default:
                    return false;
            }
        }

        // The loaded actor argFormId still is, only while its handle is unchanged.
        RE::Actor* liveActor(RE::FormID argFormId, std::uint32_t argHandle) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argFormId);
            if (!actor || actor->GetHandle().native_handle() != argHandle || actor->IsDeleted() || actor->IsDisabled() || !actor->Is3DLoaded()) {
                return nullptr;
            }
            return actor;
        }

        // The captured base, still that form, and never gold. Null when it cannot be given.
        RE::TESBoundObject* liveForm(RE::FormID argFormId) {
            auto* form = RE::TESForm::LookupByID<RE::TESBoundObject>(argFormId);
            if (!form || form->GetFormID() != argFormId || form->IsDeleted() || form->IsGold() || form->GetFormID() == TradeTransfer::GOLD_FORM_ID ||
                form->Is(RE::FormType::LeveledItem)) {
                return nullptr;
            }
            return form;
        }

        // Weapons, armor and ammo that the game marks non-playable cannot be taken. Other forms can.
        bool transferableBase(const RE::TESBoundObject& argObject) {
            if (argObject.IsDeleted() || argObject.IsGold() || argObject.GetFormID() == TradeTransfer::GOLD_FORM_ID ||
                argObject.Is(RE::FormType::LeveledItem)) {
                return false;
            }
            if ((argObject.IsArmor() || argObject.IsWeapon() || argObject.IsAmmo()) && !argObject.GetPlayable()) {
                return false;
            }
            return true;
        }

        // The helper reasons this plugin understands. Anything else is ignored.
        bool knownReason(const std::string& argReason) {
            return argReason == "arrived" || argReason == "out_of_reach" || argReason == "interrupted" || argReason == "actors_unavailable" ||
                argReason == "movement_held" || argReason == "not_game_thread";
        }

        // One short notice. Called on the game thread after the transfer is proved.
        void notify(const std::string& argText) {
            RE::SendHUDMessage::ShowHUDMessage(argText.c_str(), nullptr, false);
        }
    }

    GiveItemTo& GiveItemTo::get() {
        // One instance for the process. The offer and the walk are not saved.
        static GiveItemTo instance;
        return instance;
    }

    std::optional<GiveItemTo::Gate> GiveItemTo::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
        Block& argBlock) {
        // Game thread. The player is the recipient, not the giver. A package is not read and not changed.
        argBlock = Block::Unavailable;
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
            argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle) || (argCharacterId != 0 && agent->characterId != argCharacterId)) {
            return std::nullopt;
        }
        argBlock = Block::Ineligible;
        if (argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || sleeping(argActor) || argActor.IsInCombat()) {
            return std::nullopt;
        }
        return Gate{agent->characterId, handle};
    }

    bool GiveItemTo::collectRecipients(RE::Actor& argActor, std::vector<Recipient>& argRecipients, nlohmann::json& argExposure) {
        // Same exposure as a gold gift: the player inside the search radius, then unique NPC names.
        argRecipients.clear();
        argExposure = nlohmann::json::array();
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto playerDisplay = player ? fold(Text::from(player->GetDisplayFullName())) : std::string();
        const auto playerBase = player ? fold(Text::from(player->GetName())) : std::string();
        std::vector<Recipient> recipients;
        if (player && !player->IsDead() && player->Is3DLoaded()) {
            const float gap = ActorApproach::distance(&argActor, player);
            if (gap >= 0.0f && gap <= CANDIDATE_RANGE) {
                Recipient row;
                row.formId = player->GetFormID();
                row.nativeHandle = player->GetHandle().native_handle();
                row.rid = ReferenceResolver::toRid(row.formId);
                row.name = Text::limit(Text::from(player->GetDisplayFullName()), MAX_NAME_BYTES);
                if (row.name.empty()) {
                    row.name = "Player";
                }
                row.player = true;
                row.distance = gap;
                recipients.push_back(std::move(row));
            }
        }
        std::vector<Recipient> npcs;
        if (auto* processLists = RE::ProcessLists::GetSingleton()) {
            for (auto& handle : processLists->highActorHandles) {
                const auto actor = handle.get();
                if (!actor || actor->GetFormID() == argActor.GetFormID() || actor->IsPlayerRef() || actor->IsDead() || actor->IsDeleted() ||
                    actor->IsDisabled() || !actor->Is3DLoaded() || !actor->GetParentCell() || !actor->GetActorRuntimeData().currentProcess ||
                    !actor->HasKeywordString("ActorTypeNPC") || sleeping(*actor) || actor->IsInCombat() ||
                    actor->AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive) {
                    continue;
                }
                const float gap = ActorApproach::distance(&argActor, actor.get());
                if (gap < 0.0f || gap > CANDIDATE_RANGE) {
                    continue;
                }
                Recipient row;
                row.formId = actor->GetFormID();
                row.nativeHandle = actor->GetHandle().native_handle();
                row.rid = ReferenceResolver::toRid(row.formId);
                row.name = Text::limit(Text::from(actor->GetDisplayFullName()), MAX_NAME_BYTES);
                if (row.name.empty() || row.rid.empty()) {
                    continue;
                }
                row.distance = gap;
                npcs.push_back(std::move(row));
            }
        }
        std::unordered_map<std::string, int> names;
        for (const auto& row : npcs) {
            ++names[fold(row.name)];
        }
        std::sort(npcs.begin(), npcs.end(), [](const Recipient& argLeft, const Recipient& argRight) {
            if (argLeft.distance != argRight.distance) {
                return argLeft.distance < argRight.distance;
            }
            return argLeft.formId < argRight.formId;
        });
        std::size_t kept = 0;
        for (auto& row : npcs) {
            const auto key = fold(row.name);
            if (names[key] != 1 || key == "player" || (!playerDisplay.empty() && key == playerDisplay) || (!playerBase.empty() && key == playerBase)) {
                continue;
            }
            recipients.push_back(std::move(row));
            if (++kept >= MAX_NPC_RECIPIENTS) {
                break;
            }
        }
        std::vector<Recipient> exposed;
        exposed.reserve(recipients.size());
        for (auto& row : recipients) {
            nlohmann::json entry = {{"rid", row.rid}, {"name", row.name}, {"player", row.player},
                {"distance", std::round(row.distance * 100.0f) / 100.0f}};
            try {
                (void)entry.dump();
            } catch (const nlohmann::json::type_error&) {
                continue;
            }
            argExposure.push_back(std::move(entry));
            exposed.push_back(std::move(row));
        }
        if (exposed.empty()) {
            return false;
        }
        argRecipients = std::move(exposed);
        return true;
    }

    bool GiveItemTo::collectStacks(RE::Actor& argActor, std::vector<Stack>& argStacks, nlohmann::json& argExposure) {
        // One inventory walk, then the purchase stack read for each candidate, until the list is full.
        argStacks.clear();
        argExposure = nlohmann::json::array();
        struct Candidate {
            RE::TESBoundObject* object = nullptr;
            std::string name;
        };
        std::vector<Candidate> candidates;
        auto inventory = argActor.GetInventory();
        for (const auto& [object, data] : inventory) {
            const auto& [count, entry] = data;
            if (!object || count <= 0 || !transferableBase(*object)) {
                continue;
            }
            std::string name = entry ? Text::from(entry->GetDisplayName()) : std::string();
            if (name.empty()) {
                name = Text::from(object->GetName());
            }
            name = InventoryDetail::cleanName(name, MAX_STACK_NAME_BYTES);
            if (name.empty() || object->GetFormID() == 0) {
                continue;
            }
            candidates.push_back(Candidate{object, std::move(name)});
        }
        std::sort(candidates.begin(), candidates.end(), [](const Candidate& argLeft, const Candidate& argRight) {
            if (argLeft.name != argRight.name) {
                return argLeft.name < argRight.name;
            }
            return argLeft.object->GetFormID() < argRight.object->GetFormID();
        });
        std::vector<Stack> exposed;
        for (const auto& candidate : candidates) {
            if (exposed.size() >= MAX_STACKS) {
                break;
            }
            auto* form = liveForm(candidate.object->GetFormID());
            if (form != candidate.object) {
                continue;
            }
            const auto stack = TradeTransfer::captureOne(&argActor, form);
            if (stack.total <= 0 || !TradeTransfer::canGivePlain(stack, stack.total)) {
                continue;
            }
            Stack row;
            row.formId = form->GetFormID();
            row.baseRid = ReferenceResolver::toRid(row.formId);
            row.name = candidate.name;
            row.count = stack.total;
            if (row.baseRid.empty() || row.formId == TradeTransfer::GOLD_FORM_ID) {
                continue;
            }
            nlohmann::json entry = {{"base_rid", row.baseRid}, {"name", row.name}, {"count", row.count}};
            if (entry.size() != 3) {
                continue;
            }
            try {
                (void)entry.dump();
            } catch (const nlohmann::json::type_error&) {
                continue;
            }
            argExposure.push_back(std::move(entry));
            exposed.push_back(std::move(row));
        }
        if (exposed.empty()) {
            return false;
        }
        argStacks = std::move(exposed);
        return true;
    }

    bool GiveItemTo::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        const nlohmann::json& argInventory, nlohmann::json& argRecipients, nlohmann::json& argStacks) {
        // The owner has to be this actor. Gold on the listener inventory is not an item stack.
        argRecipients = nlohmann::json::array();
        argStacks = nlohmann::json::array();
        if (argChainId.empty() || argConnection == 0 || !argInventory.is_object()) {
            return false;
        }
        const auto owner = text(argInventory, "owner_rid");
        if (owner != ReferenceResolver::toRid(argActor.GetFormID())) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        std::vector<Recipient> recipients;
        std::vector<Stack> stacks;
        nlohmann::json recipientRows = nlohmann::json::array();
        nlohmann::json stackRows = nlohmann::json::array();
        if (!collectRecipients(argActor, recipients, recipientRows) || !collectStacks(argActor, stacks, stackRows)) {
            return false;
        }
        const auto giverName = Text::limit(Text::from(argActor.GetDisplayFullName()), MAX_NAME_BYTES);
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, owner, giverName, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection,
            std::move(recipients), std::move(stacks), std::nullopt};
        argRecipients = std::move(recipientRows);
        argStacks = std::move(stackRows);
        spdlog::info("give_item_to_offered chain_id={} stacks={} recipients={}", argChainId, argStacks.size(), argRecipients.size());
        return true;
    }

    void GiveItemTo::releaseToken(RE::FormID argActorId, const std::string& argToken) {
        // Queues the clear only when this token still owns an offset. The script checks the token again.
        const auto release = ActorApproach::releaseOrDrop(argToken);
        if (!release) {
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
        if (!actor) {
            return;
        }
        Papyrus::releaseOwnedApproach(actor, *release);
    }

    void GiveItemTo::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A new line or a cancel ends a walk this action still owns. Another action's slot is not taken.
        std::optional<Walk> ended;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            if (walk && walk->pending.chainId != argChainId) {
                ended = std::move(walk);
                walk.reset();
            }
        }
        if (ended) {
            releaseToken(ended->pending.actorId, ended->pending.token);
            finish(std::move(ended->pending), LoadEpoch::matches(ended->pending.session) ? ActionReceipts::Outcome::CANCELLED : ActionReceipts::Outcome::UNKNOWN,
                LoadEpoch::matches(ended->pending.session) ? "superseded" : "load", false);
        }
    }

    void GiveItemTo::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void GiveItemTo::finish(Pending argPending, ActionReceipts::Outcome argOutcome, const char* argReason, bool argApplied) {
        // item_transferred is the only applied reason. A load drops the report instead of sending it.
        if (argApplied) {
            spdlog::info("give_item_to_applied message_id={} base={:08X} amount={}", argPending.messageId, argPending.stack.formId, argPending.amount);
            notify(std::format("{} gives {} {} to {}.", argPending.giverName, argPending.amount, argPending.stack.name, argPending.recipient.name));
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::APPLIED, "item_transferred");
            }
            return;
        }
        spdlog::info("give_item_to_result message_id={} reason={}", argPending.messageId, argReason ? argReason : "");
        if (!argPending.receipt) {
            return;
        }
        if (argReason && std::string_view(argReason) == "load") {
            ActionReceipts::get().discard(*argPending.receipt);
            return;
        }
        ActionReceipts::get().report(*argPending.receipt, argOutcome, argReason);
    }

    void GiveItemTo::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The nested object is exactly recipient_rid, base_rid and amount. The amount has to fit the fenced stack.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto gift = result.find(RESULT_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().giveItemToGeneration();
        const bool shaped = gift != result.end() && gift->is_object() && gift->size() == 3 && gift->contains("recipient_rid") &&
            gift->contains("base_rid") && gift->contains("amount");
        const auto recipientRid = shaped ? text(*gift, "recipient_rid") : std::string();
        const auto baseRid = shaped ? text(*gift, "base_rid") : std::string();
        const auto amount = shaped ? integer(*gift, "amount") : std::nullopt;
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && !recipientRid.empty() &&
            !baseRid.empty() && baseRid != ReferenceResolver::toRid(TradeTransfer::GOLD_FORM_ID) && amount && *amount > 0 &&
            *amount <= std::numeric_limits<std::int32_t>::max();
        if (!bound) {
            spdlog::info("give_item_to_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        {
            std::lock_guard lock(mutex);
            const Recipient* recipient = nullptr;
            const Stack* stack = nullptr;
            if (capturedOffer) {
                const auto foundRecipient = std::find_if(capturedOffer->recipients.begin(), capturedOffer->recipients.end(),
                    [&recipientRid](const Recipient& argRow) { return argRow.rid == recipientRid; });
                if (foundRecipient != capturedOffer->recipients.end()) {
                    recipient = &*foundRecipient;
                }
                const auto foundStack = std::find_if(capturedOffer->stacks.begin(), capturedOffer->stacks.end(),
                    [&baseRid](const Stack& argRow) { return argRow.baseRid == baseRid; });
                if (foundStack != capturedOffer->stacks.end()) {
                    stack = &*foundStack;
                }
            }
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId || !recipient || !stack || *amount > stack->count ||
                recipient->formId == capturedOffer->actorId || stack->formId == TradeTransfer::GOLD_FORM_ID) {
                mismatch = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, owner, capturedOffer->giverName, capturedOffer->actorId, capturedOffer->nativeHandle,
                    capturedOffer->characterId, capturedOffer->connection, static_cast<std::int32_t>(*amount), *recipient, *stack, Uuid::random(),
                    std::move(argReceipt)};
            }
        }
        if (replay) {
            spdlog::info("give_item_to_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("give_item_to_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("give_item_to_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void GiveItemTo::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before the item moves.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            finish(std::move(argPending), ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { start(pending); });
    }

    void GiveItemTo::start(Pending argPending) {
        // Game thread. The player and a close NPC transfer once. A far NPC walks only when the offset is free.
        bool superseded = false;
        const auto connection = ServerHandshake::get().giveItemToGeneration();
        {
            std::lock_guard lock(mutex);
            superseded = activeChain != argPending.chainId || activeConnection != argPending.connection || connection != argPending.connection;
        }
        if (superseded) {
            finish(std::move(argPending), ActionReceipts::Outcome::CANCELLED, "superseded", false);
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "load", false);
            return;
        }
        auto* giver = liveActor(argPending.actorId, argPending.nativeHandle);
        auto* receiver = liveActor(argPending.recipient.formId, argPending.recipient.nativeHandle);
        Block block = Block::Unavailable;
        const auto opened = giver ? gate(*giver, argPending.session, argPending.characterId, block) : std::nullopt;
        if (!opened || opened->nativeHandle != argPending.nativeHandle || !receiver) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable", false);
            return;
        }
        const bool playerTarget = argPending.recipient.player;
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (playerTarget && (!player || player != receiver)) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "actors_unavailable", false);
            return;
        }
        if (!playerTarget && (receiver->IsPlayerRef() || sleeping(*receiver) || receiver->IsInCombat() ||
                receiver->AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || !receiver->HasKeywordString("ActorTypeNPC"))) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "actor_not_eligible", false);
            return;
        }
        const float gap = ActorApproach::distance(giver, receiver);
        if (gap < 0.0f) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "actors_unavailable", false);
            return;
        }
        if (playerTarget) {
            if (gap > CANDIDATE_RANGE) {
                finish(std::move(argPending), ActionReceipts::Outcome::FAILED, "out_of_reach", false);
                return;
            }
            transfer(std::move(argPending));
            return;
        }
        if (gap < TRANSFER_DISTANCE) {
            transfer(std::move(argPending));
            return;
        }
        std::optional<Walk> replaced;
        {
            std::lock_guard lock(mutex);
            if (activeChain != argPending.chainId || activeConnection != argPending.connection) {
                superseded = true;
            } else {
                replaced = std::move(walk);
                walk = Walk{argPending};
            }
        }
        if (superseded) {
            finish(std::move(argPending), ActionReceipts::Outcome::CANCELLED, "superseded", false);
            return;
        }
        if (replaced) {
            releaseToken(replaced->pending.actorId, replaced->pending.token);
            finish(std::move(replaced->pending), ActionReceipts::Outcome::CANCELLED, "replaced", false);
        }
        const auto granted = ActorApproach::grant(ActorApproach::Request{argPending.token, ActorApproach::Purpose::GiveItem, argPending.session,
            argPending.chainId, argPending.actorId, argPending.recipient.formId, argPending.nativeHandle, argPending.recipient.nativeHandle});
        bool stillOurs = false;
        {
            std::lock_guard lock(mutex);
            stillOurs = walk && walk->pending.token == argPending.token;
        }
        if (!stillOurs) {
            return;
        }
        if (granted == ActorApproach::Grant::Rejected) {
            std::optional<Walk> refused;
            {
                std::lock_guard lock(mutex);
                if (walk && walk->pending.token == argPending.token) {
                    refused = std::move(walk);
                    walk.reset();
                }
            }
            if (refused) {
                finish(std::move(refused->pending), ActionReceipts::Outcome::REFUSED, "movement_held", false);
            }
            return;
        }
        if (Papyrus::giveGoldApproach(giver, receiver, argPending.token)) {
            spdlog::info("give_item_to_walking message_id={} npc={:08X} recipient={:08X} base={:08X}", argPending.messageId, argPending.actorId,
                argPending.recipient.formId, argPending.stack.formId);
            return;
        }
        std::optional<Walk> missing;
        {
            std::lock_guard lock(mutex);
            if (walk && walk->pending.token == argPending.token) {
                missing = std::move(walk);
                walk.reset();
            }
        }
        releaseToken(argPending.actorId, argPending.token);
        if (missing) {
            finish(std::move(missing->pending), ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
        }
    }

    void GiveItemTo::transfer(Pending argPending) {
        // One container move. A partial or unreadable result is left where it is and is not tried again.
        if (!LoadEpoch::matches(argPending.session)) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "load", false);
            return;
        }
        const auto connection = ServerHandshake::get().giveItemToGeneration();
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            superseded = activeChain != argPending.chainId || activeConnection != argPending.connection || connection != argPending.connection;
        }
        if (superseded) {
            finish(std::move(argPending), ActionReceipts::Outcome::CANCELLED, "superseded", false);
            return;
        }
        auto* giver = liveActor(argPending.actorId, argPending.nativeHandle);
        auto* receiver = liveActor(argPending.recipient.formId, argPending.recipient.nativeHandle);
        Block block = Block::Unavailable;
        const auto opened = giver ? gate(*giver, argPending.session, argPending.characterId, block) : std::nullopt;
        auto* player = RE::PlayerCharacter::GetSingleton();
        const bool playerTarget = argPending.recipient.player && player == receiver;
        if (!opened || opened->nativeHandle != argPending.nativeHandle || !receiver || (argPending.recipient.player && !playerTarget)) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable", false);
            return;
        }
        if (giver->GetHandle().native_handle() != argPending.nativeHandle || receiver->GetHandle().native_handle() != argPending.recipient.nativeHandle) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "actors_unavailable", false);
            return;
        }
        if (!playerTarget && (sleeping(*receiver) || receiver->IsInCombat() || receiver->AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive)) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "actor_not_eligible", false);
            return;
        }
        const float gap = ActorApproach::distance(giver, receiver);
        if (gap < 0.0f) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "actors_unavailable", false);
            return;
        }
        if (gap > (playerTarget ? CANDIDATE_RANGE : TRANSFER_DISTANCE)) {
            finish(std::move(argPending), ActionReceipts::Outcome::FAILED, "out_of_reach", false);
            return;
        }
        auto* form = liveForm(argPending.stack.formId);
        if (!form || form->GetFormID() != argPending.stack.formId) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "item_absent", false);
            return;
        }
        const auto beforeGiver = TradeTransfer::captureOne(giver, form);
        const auto beforeReceiver = TradeTransfer::captureOne(receiver, form);
        if (!beforeGiver.readable || !beforeReceiver.readable) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "unobservable", false);
            return;
        }
        if (!TradeTransfer::canGivePlain(beforeGiver, argPending.amount) || !TradeTransfer::canReceivePlain(beforeReceiver, argPending.amount)) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "item_absent", false);
            return;
        }
        auto* giverNow = liveActor(argPending.actorId, argPending.nativeHandle);
        auto* receiverNow = liveActor(argPending.recipient.formId, argPending.recipient.nativeHandle);
        auto* formNow = liveForm(argPending.stack.formId);
        if (giverNow != giver || receiverNow != receiver) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "actors_unavailable", false);
            return;
        }
        if (formNow != form) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "item_absent", false);
            return;
        }
        static_cast<void>(giver->RemoveItem(form, argPending.amount, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, receiver));
        auto* giverAfterActor = liveActor(argPending.actorId, argPending.nativeHandle);
        auto* receiverAfterActor = liveActor(argPending.recipient.formId, argPending.recipient.nativeHandle);
        if (giverAfterActor != giver || receiverAfterActor != receiver) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "unobservable", false);
            return;
        }
        const auto afterGiver = TradeTransfer::captureOne(giver, form);
        const auto afterReceiver = TradeTransfer::captureOne(receiver, form);
        if (!afterGiver.readable || !afterReceiver.readable) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "unobservable", false);
            return;
        }
        const bool exact = TradeTransfer::plainMoveExact(beforeGiver, afterGiver, -static_cast<std::int64_t>(argPending.amount)) &&
            TradeTransfer::plainMoveExact(beforeReceiver, afterReceiver, argPending.amount);
        if (!exact) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "not_observed", false);
            return;
        }
        finish(std::move(argPending), ActionReceipts::Outcome::APPLIED, "item_transferred", true);
    }

    bool GiveItemTo::isCurrent(RE::Actor* argActor, const std::string& argToken) {
        // An invalidated line or a lost connection ends the wait so the helper can release its offset.
        if (!ActorApproach::owns(argActor, argToken)) {
            return false;
        }
        const auto connection = ServerHandshake::get().giveItemToGeneration();
        std::lock_guard lock(mutex);
        return walk && walk->pending.token == argToken && walk->pending.actorId == argActor->GetFormID() &&
            walk->pending.chainId == activeChain &&
            walk->pending.connection == connection && LoadEpoch::matches(walk->pending.session);
    }

    bool GiveItemTo::ownsWalk(const std::string& argToken) {
        // The shared gold helper reports every walk through one native. The token says which gift it is.
        if (argToken.empty()) {
            return false;
        }
        std::lock_guard lock(mutex);
        return walk && walk->pending.token == argToken;
    }

    void GiveItemTo::onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason) {
        // Game thread. Arrival is checked again here. The helper's word alone does not move the item.
        if (!ActorCondition::onMainThread() || !knownReason(argReason) || argToken.empty()) {
            spdlog::info("give_item_to_result_ignored reason=unrecognized");
            return;
        }
        std::optional<Walk> ended;
        bool superseded = false;
        const auto connection = ServerHandshake::get().giveItemToGeneration();
        {
            std::lock_guard lock(mutex);
            if (!walk || walk->pending.token != argToken) {
                spdlog::info("give_item_to_result_ignored reason=no_walk");
                return;
            }
            if ((!argNpc && argReason != "actors_unavailable") ||
                (argNpc && (walk->pending.actorId != argNpc->GetFormID() || walk->pending.nativeHandle != argNpc->GetHandle().native_handle()))) {
                spdlog::info("give_item_to_result_ignored message_id={} reason=actor", walk->pending.messageId);
                return;
            }
            superseded = activeChain != walk->pending.chainId || activeConnection != walk->pending.connection || connection != walk->pending.connection;
            ended = std::move(walk);
            walk.reset();
        }
        if (!ended) {
            return;
        }
        if (argReason != "arrived") {
            releaseToken(ended->pending.actorId, ended->pending.token);
        }
        if (!LoadEpoch::matches(ended->pending.session)) {
            finish(std::move(ended->pending), ActionReceipts::Outcome::UNKNOWN, "load", false);
            return;
        }
        if (superseded) {
            finish(std::move(ended->pending), ActionReceipts::Outcome::CANCELLED, "superseded", false);
            return;
        }
        if (argReason != "arrived") {
            const bool refused = argReason == "movement_held" || argReason == "actors_unavailable" || argReason == "not_game_thread";
            const auto outcome = refused ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::FAILED;
            finish(std::move(ended->pending), outcome, argReason.c_str(), false);
            return;
        }
        auto* receiver = liveActor(ended->pending.recipient.formId, ended->pending.recipient.nativeHandle);
        const float gap = ActorApproach::distance(argNpc, receiver);
        if (!argNpc || !receiver || gap < 0.0f || gap > TRANSFER_DISTANCE) {
            finish(std::move(ended->pending), gap < 0.0f || !receiver ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::FAILED,
                gap < 0.0f || !receiver ? "actors_unavailable" : "out_of_reach", false);
            return;
        }
        transfer(std::move(ended->pending));
    }

    void GiveItemTo::onActorLost(RE::FormID argActorId) {
        // Combat or death ends a walk for either party. The caller clears an offset this plugin still owns.
        std::optional<Walk> ended;
        {
            std::lock_guard lock(mutex);
            if (walk && (walk->pending.actorId == argActorId || walk->pending.recipient.formId == argActorId)) {
                ended = std::move(walk);
                walk.reset();
            }
        }
        if (ended) {
            const bool loaded = LoadEpoch::matches(ended->pending.session);
            finish(std::move(ended->pending), loaded ? ActionReceipts::Outcome::FAILED : ActionReceipts::Outcome::UNKNOWN, loaded ? "interrupted" : "load", false);
        }
    }

    void GiveItemTo::clear() {
        // A load drops the offer locally and does not clear an offset on the actors of the new game.
        std::optional<Walk> droppedWalk;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            droppedWalk = std::move(walk);
            walk.reset();
        }
        if (droppedWalk) {
            finish(std::move(droppedWalk->pending), ActionReceipts::Outcome::UNKNOWN, "load", false);
        }
    }
}
