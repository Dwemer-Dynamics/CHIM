// Give gold. The walk is CHIM_Helpers.GiveGoldApproach, which uses the same KeepOffsetFromActor
// slot as Inspect and Come Closer and clears it only through ReleaseOwnedApproach. A close NPC
// does not take that slot. The player confirms with the game's own Yes/No box. Gold001 is read
// from inventory, and the receipt gold_transferred is sent only after both counts moved by the
// captured amount.

#include "features/dialogue/GiveGoldTo.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/Papyrus.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/ConfirmationView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/BackgroundLifeView.h"
#include "ui/InteractView.h"
#include "ui/MasterMenuView.h"
#include "ui/UtilitiesView.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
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
        constexpr RE::FormID GOLD_FORM_ID = 0xF;
        constexpr auto BUTTON_YES = "Yes";
        constexpr auto BUTTON_CANCEL = "Cancel";
        constexpr std::int32_t ANSWER_YES = 0;
        constexpr std::size_t MAX_NPC_RECIPIENTS = 32;
        constexpr std::size_t MAX_NAME_BYTES = 96;
        constexpr std::array<std::string_view, 7> BLOCKING_MENUS = {RE::MessageBoxMenu::MENU_NAME, RE::DialogueMenu::MENU_NAME,
            RE::BarterMenu::MENU_NAME, RE::ContainerMenu::MENU_NAME, RE::GiftMenu::MENU_NAME, RE::Console::MENU_NAME, RE::LoadingMenu::MENU_NAME};

        // One Gold001 total. plain is true only for an unowned stack with no extra data, or for no stack.
        struct GoldRead {
            bool readable = false;
            bool plain = false;
            std::int32_t total = 0;
        };

        // Receives the box's answer and only queues the button index. The game thread applies it.
        class GoldBoxCallback final : public RE::IMessageBoxCallback {
        public:
            // Remembers which box this is and the load it was shown in.
            GoldBoxCallback(std::uint64_t argToken, std::uint64_t argBoxEpoch) : token(argToken), boxEpoch(argBoxEpoch) {
                pad0C = 0;
            }

            // SDK override. argMessage is the index of the pressed button.
            void operator()(std::uint8_t argMessage) override {
                GiveGoldTo::get().queueAnswer(token, boxEpoch, static_cast<std::int32_t>(argMessage));
            }

        private:
            std::uint64_t token;
            std::uint64_t boxEpoch;
        };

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

        // Gold001 from this actor's inventory. GetGoldAmount is not used: on this runtime it looks up
        // a gold default object that is not a safe pointer.
        GoldRead readGold(RE::Actor* argActor) {
            GoldRead result;
            auto* gold = RE::TESForm::LookupByID<RE::TESBoundObject>(GOLD_FORM_ID);
            if (!argActor || !gold || !gold->Is(RE::FormType::Misc) || !gold->IsGold()) {
                return result;
            }
            auto inventory = argActor->GetInventory([gold](RE::TESBoundObject& argCandidate) { return &argCandidate == gold; });
            result.readable = true;
            const auto found = inventory.find(gold);
            if (found == inventory.end()) {
                result.plain = true;
                return result;
            }
            const auto count = found->second.first;
            if (count < 0 || count > std::numeric_limits<std::int32_t>::max()) {
                result.readable = false;
                return result;
            }
            result.total = static_cast<std::int32_t>(count);
            auto* entry = found->second.second.get();
            if (!entry) {
                result.plain = result.total == 0;
                return result;
            }
            const auto* owner = entry->GetOwner();
            const bool extra = entry->extraLists && !entry->extraLists->empty();
            result.plain = (!owner || owner->GetFormID() == 0) && !entry->IsQuestObject() && !entry->IsWorn() && !entry->IsEnchanted() && !extra;
            return result;
        }

        // The loaded actor argFormId still is, only while its handle is unchanged.
        RE::Actor* liveActor(RE::FormID argFormId, std::uint32_t argHandle) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argFormId);
            if (!actor || actor->GetHandle().native_handle() != argHandle || actor->IsDeleted() || actor->IsDisabled() || !actor->Is3DLoaded()) {
                return nullptr;
            }
            return actor;
        }

        // True while a CHIM window, a pause or a game menu owns the screen. The gift menu is one of
        // those menus; this action does not open it.
        bool screenBusy() {
            if (ChatView::isVisible() || UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() || BackgroundLifeView::isVisible() ||
                BrowserView::isVisible() || ConfigManagerView::isVisible() || ConfirmationView::isVisible() ||
                InteractView::isVisible()) {
                return true;
            }
            auto* ui = RE::UI::GetSingleton();
            return !ui || ui->GameIsPaused() || std::ranges::any_of(BLOCKING_MENUS, [ui](std::string_view argMenu) { return ui->IsMenuOpen(argMenu); });
        }

        // Shows the game's Yes/No box. False means no box was queued.
        bool showBox(const std::string& argBody, std::uint64_t argToken, std::uint64_t argBoxEpoch) {
            if (!ConfirmationView::supportsNativeBox()) {
                return false;
            }
            auto* factory = RE::MessageDataFactoryManager::GetSingleton();
            const auto* strings = RE::InterfaceStrings::GetSingleton();
            const auto* creator = factory && strings ? factory->GetCreator<RE::MessageBoxData>(strings->messageBoxData) : nullptr;
            auto* box = creator ? creator->Create() : nullptr;
            if (!box) {
                return false;
            }
            if (!box->buttonText.empty()) {
                creator->Destroy(box);
                return false;
            }
            box->bodyText = RE::BSString(argBody.c_str());
            box->buttonText.push_back(RE::BSString(BUTTON_YES));
            box->buttonText.push_back(RE::BSString(BUTTON_CANCEL));
            box->callback = RE::BSTSmartPointer<RE::IMessageBoxCallback>(new GoldBoxCallback(argToken, argBoxEpoch));
            RE::MessageBoxMenu::QueueMessage(box);
            return true;
        }

        // The helper reasons this plugin understands. Anything else is ignored.
        bool knownReason(const std::string& argReason) {
            return argReason == "arrived" || argReason == "out_of_reach" || argReason == "interrupted" || argReason == "actors_unavailable" ||
                argReason == "movement_held" || argReason == "not_game_thread";
        }

        // One short notice. Called on the game thread after the player can see the outcome.
        void notify(const std::string& argText) {
            RE::SendHUDMessage::ShowHUDMessage(argText.c_str(), nullptr, false);
        }
    }

    GiveGoldTo& GiveGoldTo::get() {
        // One instance for the process. The offer, the walk and the box are not saved.
        static GiveGoldTo instance;
        return instance;
    }

    std::optional<GiveGoldTo::Gate> GiveGoldTo::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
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

    bool GiveGoldTo::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        const nlohmann::json& argInventory, nlohmann::json& argRecipients) {
        // The gold figure is the one already attached to this line. Zero and unknown offer nothing.
        argRecipients = nlohmann::json::array();
        if (argChainId.empty() || argConnection == 0 || !argInventory.is_object()) {
            return false;
        }
        const auto fenced = integer(argInventory, "gold");
        const auto owner = text(argInventory, "owner_rid");
        if (!fenced || *fenced <= 0 || *fenced > std::numeric_limits<std::int32_t>::max() || owner != ReferenceResolver::toRid(argActor.GetFormID())) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        std::vector<Recipient> recipients;
        const auto playerDisplay = player ? fold(Text::from(player->GetDisplayFullName())) : std::string();
        const auto playerBase = player ? fold(Text::from(player->GetName())) : std::string();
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
        nlohmann::json exposure = nlohmann::json::array();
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
            exposure.push_back(std::move(entry));
            exposed.push_back(std::move(row));
        }
        if (exposed.empty()) {
            return false;
        }
        const auto giverName = Text::limit(Text::from(argActor.GetDisplayFullName()), MAX_NAME_BYTES);
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, owner, giverName, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection,
            static_cast<std::int32_t>(*fenced), std::move(exposed), std::nullopt};
        argRecipients = std::move(exposure);
        spdlog::info("give_gold_to_offered chain_id={} gold={} recipients={}", argChainId, *fenced, argRecipients.size());
        return true;
    }

    void GiveGoldTo::releaseToken(RE::FormID argActorId, const std::string& argToken) {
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

    void GiveGoldTo::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A new line or a cancel ends a walk or a box this action still owns. Another action's slot is not taken.
        std::optional<Walk> ended;
        std::optional<Prompt> dropped;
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
            if (prompt && prompt->pending.chainId != argChainId) {
                dropped = std::move(prompt);
                prompt.reset();
            }
        }
        if (ended) {
            releaseToken(ended->pending.actorId, ended->pending.token);
            finish(std::move(ended->pending), LoadEpoch::matches(ended->pending.session) ? ActionReceipts::Outcome::CANCELLED : ActionReceipts::Outcome::UNKNOWN,
                LoadEpoch::matches(ended->pending.session) ? "superseded" : "load", false);
        }
        if (dropped) {
            finish(std::move(dropped->pending), LoadEpoch::matches(dropped->pending.session) ? ActionReceipts::Outcome::CANCELLED : ActionReceipts::Outcome::UNKNOWN,
                LoadEpoch::matches(dropped->pending.session) ? "superseded" : "load", false);
        }
    }

    void GiveGoldTo::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void GiveGoldTo::finish(Pending argPending, ActionReceipts::Outcome argOutcome, const char* argReason, bool argApplied) {
        // gold_transferred is the only applied reason. A load drops the report instead of sending it.
        if (argApplied) {
            spdlog::info("give_gold_to_applied message_id={} amount={}", argPending.messageId, argPending.amount);
            notify(std::format("{} gives {} gold to {}.", argPending.giverName, argPending.amount, argPending.recipient.name));
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::APPLIED, "gold_transferred");
            }
            return;
        }
        spdlog::info("give_gold_to_result message_id={} reason={}", argPending.messageId, argReason ? argReason : "");
        if (!argPending.receipt) {
            return;
        }
        if (argReason && std::string_view(argReason) == "load") {
            ActionReceipts::get().discard(*argPending.receipt);
            return;
        }
        ActionReceipts::get().report(*argPending.receipt, argOutcome, argReason);
    }

    void GiveGoldTo::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The nested object is exactly recipient_rid and amount. The amount has to fit the fenced gold.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto gift = result.find(RESULT_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().giveGoldToGeneration();
        const bool shaped = gift != result.end() && gift->is_object() && gift->size() == 2 && gift->contains("recipient_rid") && gift->contains("amount");
        const auto recipientRid = shaped ? text(*gift, "recipient_rid") : std::string();
        const auto amount = shaped ? integer(*gift, "amount") : std::nullopt;
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && !recipientRid.empty() && amount &&
            *amount > 0 && *amount <= std::numeric_limits<std::int32_t>::max();
        if (!bound) {
            spdlog::info("give_gold_to_rejected message_id={} reason=binding_mismatch", argMessageId);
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
            if (capturedOffer) {
                const auto found = std::find_if(capturedOffer->recipients.begin(), capturedOffer->recipients.end(),
                    [&recipientRid](const Recipient& argRow) { return argRow.rid == recipientRid; });
                if (found != capturedOffer->recipients.end()) {
                    recipient = &*found;
                }
            }
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId || *amount > capturedOffer->knownGold || !recipient || recipient->formId == capturedOffer->actorId) {
                mismatch = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, owner, capturedOffer->giverName, capturedOffer->actorId, capturedOffer->nativeHandle,
                    capturedOffer->characterId, capturedOffer->connection, capturedOffer->knownGold, static_cast<std::int32_t>(*amount), *recipient,
                    Uuid::random(), std::move(argReceipt)};
            }
        }
        if (replay) {
            spdlog::info("give_gold_to_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("give_gold_to_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("give_gold_to_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void GiveGoldTo::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before gold moves.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            finish(std::move(argPending), ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { start(pending); });
    }

    void GiveGoldTo::start(Pending argPending) {
        // Game thread. A player gift waits for Yes. A close NPC transfers once. A far NPC walks only
        // when Inspect and Come Closer do not already hold the offset.
        bool superseded = false;
        const auto connection = ServerHandshake::get().giveGoldToGeneration();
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
            confirm(std::move(argPending));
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
        const auto granted = ActorApproach::grant(ActorApproach::Request{argPending.token, ActorApproach::Purpose::GiveGold, argPending.session,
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
            spdlog::info("give_gold_to_walking message_id={} npc={:08X} recipient={:08X}", argPending.messageId, argPending.actorId,
                argPending.recipient.formId);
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

    void GiveGoldTo::confirm(Pending argPending) {
        // The player approves a player gift or a distant NPC gift after arrival.
        bool superseded = false;
        std::optional<Prompt> replaced;
        {
            std::lock_guard lock(mutex);
            if (activeChain != argPending.chainId || activeConnection != argPending.connection) {
                superseded = true;
            } else {
                replaced = std::move(prompt);
                Prompt openedPrompt;
                openedPrompt.pending = std::move(argPending);
                openedPrompt.token = ++nextToken;
                openedPrompt.boxEpoch = openedPrompt.pending.session.localEpoch;
                openedPrompt.deadline = Clock::now() + CONFIRM_WAIT;
                prompt = std::move(openedPrompt);
            }
        }
        if (superseded) {
            finish(std::move(argPending), ActionReceipts::Outcome::CANCELLED, "superseded", false);
            return;
        }
        if (replaced) {
            finish(std::move(replaced->pending), ActionReceipts::Outcome::CANCELLED, "replaced", false);
        }
    }

    void GiveGoldTo::transfer(Pending argPending) {
        // One container move. A partial or unreadable result is left where it is.
        if (!LoadEpoch::matches(argPending.session)) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "load", false);
            return;
        }
        const auto connection = ServerHandshake::get().giveGoldToGeneration();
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
        if (!opened || !receiver || (argPending.recipient.player && !playerTarget)) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable", false);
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
        auto* gold = RE::TESForm::LookupByID<RE::TESBoundObject>(GOLD_FORM_ID);
        const auto beforeGiver = readGold(giver);
        const auto beforeReceiver = readGold(receiver);
        const bool fits = beforeReceiver.readable && beforeReceiver.total <= std::numeric_limits<std::int32_t>::max() - argPending.amount;
        if (!gold || !beforeGiver.readable || !beforeReceiver.readable) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "unobservable", false);
            return;
        }
        if (!beforeGiver.plain || !beforeReceiver.plain || beforeGiver.total < argPending.amount || !fits) {
            finish(std::move(argPending), ActionReceipts::Outcome::REFUSED, "item_absent", false);
            return;
        }
        static_cast<void>(giver->RemoveItem(gold, argPending.amount, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, receiver));
        auto* giverAfterActor = liveActor(argPending.actorId, argPending.nativeHandle);
        auto* receiverAfterActor = liveActor(argPending.recipient.formId, argPending.recipient.nativeHandle);
        if (giverAfterActor != giver || receiverAfterActor != receiver) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "unobservable", false);
            return;
        }
        const auto afterGiver = readGold(giver);
        const auto afterReceiver = readGold(receiver);
        if (!afterGiver.readable || !afterReceiver.readable) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "unobservable", false);
            return;
        }
        const bool exact = afterGiver.total == beforeGiver.total - argPending.amount && afterReceiver.total == beforeReceiver.total + argPending.amount;
        if (!exact) {
            finish(std::move(argPending), ActionReceipts::Outcome::UNKNOWN, "not_observed", false);
            return;
        }
        finish(std::move(argPending), ActionReceipts::Outcome::APPLIED, "gold_transferred", true);
    }

    bool GiveGoldTo::isCurrent(RE::Actor* argActor, const std::string& argToken) {
        // An invalidated line or a lost connection ends the wait so the helper can release its offset.
        if (!ActorApproach::owns(argActor, argToken)) {
            return false;
        }
        const auto connection = ServerHandshake::get().giveGoldToGeneration();
        std::lock_guard lock(mutex);
        return walk && walk->pending.token == argToken && walk->pending.actorId == argActor->GetFormID() &&
            walk->pending.chainId == activeChain &&
            walk->pending.connection == connection && LoadEpoch::matches(walk->pending.session);
    }

    void GiveGoldTo::onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason) {
        // Game thread. Arrival is checked again here. The helper's word alone does not move gold.
        if (!ActorCondition::onMainThread() || !knownReason(argReason) || argToken.empty()) {
            spdlog::info("give_gold_to_result_ignored reason=unrecognized");
            return;
        }
        std::optional<Walk> ended;
        bool superseded = false;
        const auto connection = ServerHandshake::get().giveGoldToGeneration();
        {
            std::lock_guard lock(mutex);
            if (!walk || walk->pending.token != argToken) {
                spdlog::info("give_gold_to_result_ignored reason=no_walk");
                return;
            }
            if ((!argNpc && argReason != "actors_unavailable") ||
                (argNpc && (walk->pending.actorId != argNpc->GetFormID() || walk->pending.nativeHandle != argNpc->GetHandle().native_handle()))) {
                spdlog::info("give_gold_to_result_ignored message_id={} reason=actor", walk->pending.messageId);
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
        confirm(std::move(ended->pending));
    }

    void GiveGoldTo::onActorLost(RE::FormID argActorId) {
        // Combat or death ends a walk for either party. The caller clears an offset this plugin still owns.
        std::optional<Walk> ended;
        std::optional<Prompt> dropped;
        {
            std::lock_guard lock(mutex);
            if (walk && (walk->pending.actorId == argActorId || walk->pending.recipient.formId == argActorId)) {
                ended = std::move(walk);
                walk.reset();
            }
            if (prompt && (prompt->pending.actorId == argActorId || prompt->pending.recipient.formId == argActorId)) {
                dropped = std::move(prompt);
                prompt.reset();
            }
        }
        if (ended) {
            const bool loaded = LoadEpoch::matches(ended->pending.session);
            finish(std::move(ended->pending), loaded ? ActionReceipts::Outcome::FAILED : ActionReceipts::Outcome::UNKNOWN, loaded ? "interrupted" : "load", false);
        }
        if (dropped) {
            const bool loaded = LoadEpoch::matches(dropped->pending.session);
            finish(std::move(dropped->pending), loaded ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::UNKNOWN,
                loaded ? "actors_unavailable" : "load", false);
        }
    }

    void GiveGoldTo::queueAnswer(std::uint64_t argToken, std::uint64_t argBoxEpoch, std::int32_t argButton) {
        // The menu thread only stores the button. The player update applies it once.
        std::lock_guard lock(mutex);
        if (answer) {
            spdlog::info("give_gold_to_answer_dropped token={} reason=answer_pending", argToken);
            return;
        }
        answer = Answer{argToken, argBoxEpoch, argButton};
    }

    void GiveGoldTo::onPlayerUpdate() {
        // Returns at once when no box is waiting and no button has been stored.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        std::optional<Answer> taken;
        std::optional<Prompt> current;
        {
            std::lock_guard lock(mutex);
            if (!prompt && !answer) {
                return;
            }
            if (answer) {
                taken = std::move(answer);
                answer.reset();
            }
            current = prompt;
        }
        if (taken) {
            std::optional<Prompt> matched;
            {
                std::lock_guard lock(mutex);
                if (prompt && prompt->shown && prompt->token == taken->token) {
                    matched = std::move(prompt);
                    prompt.reset();
                }
            }
            if (!matched) {
                spdlog::info("give_gold_to_answer_ignored token={} reason=no_box", taken->token);
                return;
            }
            if (taken->button != ANSWER_YES) {
                notify("You declined. No gold was given.");
                finish(std::move(matched->pending), ActionReceipts::Outcome::CANCELLED, "cancelled", false);
                return;
            }
            if (taken->boxEpoch != matched->boxEpoch || !LoadEpoch::matches(matched->pending.session)) {
                finish(std::move(matched->pending), ActionReceipts::Outcome::UNKNOWN, "load", false);
                return;
            }
            if (Clock::now() >= matched->deadline) {
                notify("The gift expired. No gold was given.");
                finish(std::move(matched->pending), ActionReceipts::Outcome::EXPIRED, "expired", false);
                return;
            }
            transfer(std::move(matched->pending));
            return;
        }
        if (!current) {
            return;
        }
        if (Clock::now() >= current->deadline) {
            std::optional<Prompt> expired;
            {
                std::lock_guard lock(mutex);
                if (prompt && prompt->token == current->token) {
                    expired = std::move(prompt);
                    prompt.reset();
                }
            }
            if (expired) {
                notify("The gift expired. No gold was given.");
                finish(std::move(expired->pending), ActionReceipts::Outcome::EXPIRED, "expired", false);
            }
            return;
        }
        if (current->shown || screenBusy()) {
            return;
        }
        const auto body = current->pending.recipient.player
            ? std::format("{} wants to give you {} gold.\n\nAccept?", current->pending.giverName, current->pending.amount)
            : std::format("{} wants to give {} {} gold.\n\nAllow this gift?", current->pending.giverName,
                  current->pending.recipient.name, current->pending.amount);
        if (!showBox(body, current->token, current->boxEpoch)) {
            std::optional<Prompt> failed;
            {
                std::lock_guard lock(mutex);
                if (prompt && prompt->token == current->token && !prompt->shown) {
                    failed = std::move(prompt);
                    prompt.reset();
                }
            }
            if (failed) {
                finish(std::move(failed->pending), ActionReceipts::Outcome::FAILED, "helper_unavailable", false);
            }
            return;
        }
        std::lock_guard lock(mutex);
        if (prompt && prompt->token == current->token) {
            prompt->shown = true;
            prompt->deadline = Clock::now() + CONFIRM_WAIT;
            spdlog::info("give_gold_to_box_shown token={} message_id={} amount={}", prompt->token, prompt->pending.messageId, prompt->pending.amount);
        }
    }

    void GiveGoldTo::clear() {
        // A load drops the offer locally and does not clear an offset on the actors of the new game.
        std::optional<Walk> droppedWalk;
        std::optional<Prompt> droppedPrompt;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            droppedWalk = std::move(walk);
            droppedPrompt = std::move(prompt);
            walk.reset();
            prompt.reset();
            answer.reset();
        }
        if (droppedWalk) {
            finish(std::move(droppedWalk->pending), ActionReceipts::Outcome::UNKNOWN, "load", false);
        }
        if (droppedPrompt) {
            finish(std::move(droppedPrompt->pending), ActionReceipts::Outcome::UNKNOWN, "load", false);
        }
    }
}
