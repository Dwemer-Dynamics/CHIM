// Typed narrator actions. See NarratorActions.h and docs/design/narrator-actions.md.

#include "features/narrator/NarratorActions.h"
#include "skyrim/PluginForms.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/DialogueResults.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/npcs/CharacterCreator.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "ui/BackgroundLifeView.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/ConfirmationView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/InteractView.h"
#include "ui/MasterMenuView.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cctype>
#include <cstring>
#include <format>
#include <utility>

namespace chim {
    namespace {
        constexpr auto BUTTON_CANCEL = "Cancel";
        constexpr auto BUTTON_ALLOW = "Allow";
        constexpr std::size_t MAX_NAME_BYTES = 80;
        constexpr std::size_t MAX_PLUGIN_BYTES = 255;
        // UTF-8 room for the server's 150-character occupation and 300-character idea, and a race name.
        constexpr std::size_t MAX_OCCUPATION_BYTES = 600;
        constexpr std::size_t MAX_IDEA_BYTES = 1200;
        constexpr std::size_t MAX_RACE_BYTES = 40;
        // The server's spawn refusals the receipt may repeat; any other answer is reported as apply_failed.
        constexpr std::array SPAWN_REFUSALS{"cap_playthrough", "cap_hour", "cap_active", "disabled", "session_mismatch",
            "binding_mismatch", "name_taken", "draft_invalid"};
        // Gold001, the vanilla gold coin.
        constexpr RE::FormID GOLD_FORM = 0x0000000F;

        // Receives the box's answer and only queues the button index. The game thread applies it.
        class NarratorBoxCallback final : public RE::IMessageBoxCallback {
        public:
            // Remembers which question this is and the load it was shown in.
            NarratorBoxCallback(std::uint64_t argToken, std::uint64_t argEpoch) : token(argToken), epoch(argEpoch) {
                pad0C = 0;
            }

            // SDK override. argMessage is the index of the pressed button.
            void operator()(std::uint8_t argMessage) override {
                NarratorActions::get().queueBoxAnswer(token, epoch, static_cast<std::int32_t>(argMessage));
            }

        private:
            std::uint64_t token;
            std::uint64_t epoch;
        };

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey] within [argMin, argMax], or nothing.
        std::optional<std::int32_t> boundedInteger(const nlohmann::json& argObject, const char* argKey, std::int32_t argMin, std::int32_t argMax) {
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            const auto value = found->get<std::int64_t>();
            return value >= argMin && value <= argMax ? std::optional<std::int32_t>(static_cast<std::int32_t>(value)) : std::nullopt;
        }

        // True for display text: 1 to argMax bytes, no control characters.
        bool plainName(const std::string& argText, std::size_t argMax) {
            if (argText.empty() || argText.size() > argMax) {
                return false;
            }
            return std::none_of(argText.begin(), argText.end(), [](unsigned char argChar) { return argChar < 0x20 || argChar == 0x7F; });
        }

        // True for a lower-case plugin file name without path or control characters.
        bool pluginName(const std::string& argText) {
            if (!plainName(argText, MAX_PLUGIN_BYTES) || argText.find_first_of("/\\") != std::string::npos) {
                return false;
            }
            return std::none_of(argText.begin(), argText.end(), [](unsigned char argChar) { return std::isupper(argChar) != 0; });
        }

        // True for a local FormID written as 00 plus six upper-case hex digits.
        bool localId(const std::string& argText) {
            if (argText.size() != 8 || argText[0] != '0' || argText[1] != '0') {
                return false;
            }
            return std::all_of(argText.begin(), argText.end(), [](unsigned char argChar) {
                return (argChar >= '0' && argChar <= '9') || (argChar >= 'A' && argChar <= 'F');
            });
        }

        // True for a FormID written as eight upper-case hex digits.
        bool hexId(const std::string& argText) {
            return argText.size() == 8 && std::all_of(argText.begin(), argText.end(), [](unsigned char argChar) {
                return (argChar >= '0' && argChar <= '9') || (argChar >= 'A' && argChar <= 'F');
            });
        }

        // The actor of a server actor link: a plugin (matched without regard to case) and local FormID, or the full
        // runtime rid when the plugin is empty. nullptr when it is not loaded or not an actor.
        RE::Actor* linkedActor(const std::string& argPlugin, const std::string& argRefId) {
            const auto id = ReferenceResolver::parseRid(argRefId);
            if (!id) {
                return nullptr;
            }
            if (argPlugin.empty()) {
                return ReferenceResolver::findActor(*id);
            }
            auto* data = RE::TESDataHandler::GetSingleton();
            if (!data) {
                return nullptr;
            }
            for (const auto* file : data->files) {
                if (file && _stricmp(file->fileName, argPlugin.c_str()) == 0) {
                    return ReferenceResolver::findActor(std::string_view(file->fileName), *id);
                }
            }
            return nullptr;
        }

        // True when argActor is asleep or waking. Sitting and riding are awake.
        bool sleeping(RE::Actor& argActor) {
            const auto* state = argActor.AsActorState();
            switch (state ? state->GetSitSleepState() : RE::SIT_SLEEP_STATE::kNormal) {
                case RE::SIT_SLEEP_STATE::kWantToSleep:
                case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
                case RE::SIT_SLEEP_STATE::kIsSleeping:
                case RE::SIT_SLEEP_STATE::kWantToWake:
                    return true;
                default:
                    return false;
            }
        }

        // The loaded form of a plugin (matched without regard to case) and local FormID, or nullptr.
        RE::TESForm* lookup(const std::string& argPlugin, const std::string& argId) {
            auto* data = RE::TESDataHandler::GetSingleton();
            const auto local = ReferenceResolver::parseRid(argId);
            if (!data || !local) {
                return nullptr;
            }
            for (const auto* file : data->files) {
                if (file && _stricmp(file->fileName, argPlugin.c_str()) == 0) {
                    return PluginForms::lookup(*data, *local, std::string_view(file->fileName));
                }
            }
            return nullptr;
        }

        // True while a CHIM window other than the chat, a pause or a game menu owns the screen.
        bool screenBusy() {
            if (UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() || BackgroundLifeView::isVisible() ||
                BrowserView::isVisible() || ConfigManagerView::isVisible() || ConfirmationView::isVisible() ||
                InteractView::isVisible()) {
                return true;
            }
            auto* ui = RE::UI::GetSingleton();
            return !ui || ui->GameIsPaused() || ViewSupport::isGameMenuBlocking() || ConfirmationView::isInterruptingMenuOpen();
        }

        // One short notice in the chat and on screen. Game thread.
        void notify(const std::string& argText) {
            RE::SendHUDMessage::ShowHUDMessage(argText.c_str(), nullptr, false);
            ChatView::addLine({}, argText, "system");
        }

        // Posts argOutcome when the server asked for a receipt.
        void report(const std::optional<ActionReceipt>& argReceipt, ActionReceipts::Outcome argOutcome, const char* argReason) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
            }
        }

        // How many of argBase the player carries, or nothing when the inventory cannot be read.
        std::optional<std::int32_t> carried(RE::PlayerCharacter& argPlayer, RE::TESBoundObject* argBase) {
            if (!argBase) {
                return std::nullopt;
            }
            const auto counts = argPlayer.GetInventoryCounts();
            const auto found = counts.find(argBase);
            return found == counts.end() ? 0 : found->second;
        }

        // The item form types a narrator may give, and only playable inventory objects of them.
        bool givableItem(const RE::TESForm& argForm) {
            switch (argForm.GetFormType()) {
                case RE::FormType::Weapon:
                case RE::FormType::Armor:
                case RE::FormType::AlchemyItem:
                case RE::FormType::Ingredient:
                case RE::FormType::Misc:
                case RE::FormType::Ammo:
                case RE::FormType::Book:
                case RE::FormType::Scroll:
                case RE::FormType::SoulGem:
                case RE::FormType::Light:
                    break;
                default:
                    return false;
            }
            return argForm.IsInventoryObject() && argForm.GetPlayable() && !argForm.IsDeleted() && argForm.GetFormID() != GOLD_FORM;
        }
    }

    NarratorActions& NarratorActions::get() {
        // One instance for the process. The offer and the question are not saved.
        static NarratorActions instance;
        return instance;
    }

    std::string NarratorActions::question(const std::string& argNarratorName, const std::string& argEffect) {
        // Plain text: the view shows it as text and the box as its body.
        return Text::limit(std::format("{} wants to {}.", argNarratorName, argEffect), ConfirmationView::MAX_MESSAGE_BYTES);
    }

    nlohmann::json NarratorActions::offer(const LoadSession& argSession, const std::string& argOperationId) {
        // Only a server that reports narrator_actions on this connection hears the list.
        const auto connection = ServerHandshake::get().narratorActionsGeneration();
        if (!connection || !Uuid::isValid(argOperationId) || !LoadEpoch::matches(argSession)) {
            return nullptr;
        }
        bool dropOther = false;
        {
            std::lock_guard lock(mutex);
            capturedOffer = Offer{argSession, argOperationId, *connection, false, std::nullopt};
            dropOther = confirmation && confirmation->operationId != argOperationId;
        }
        if (dropOther) {
            drop(ActionReceipts::Outcome::CANCELLED, "new_line");
        }
        // An older server refuses a list with a name it does not know, so the NPC actions need their own key.
        const bool npcActions = ServerHandshake::get().narratorNpcActions();
        nlohmann::json names = nlohmann::json::array();
        for (const auto action : ACTIONS) {
            if (npcActions || (action != TELEPORT_NPC && action != SPAWN_NPC)) {
                names.push_back(std::string(action));
            }
        }
        return names;
    }

    void NarratorActions::noteReplyPlayed(const std::string& argOperationId) {
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->operationId == argOperationId) {
            capturedOffer->replyPlayed = true;
        }
    }

    void NarratorActions::noteReplyDropped(const std::string& argOperationId) {
        // The reply never reached the player, so its action must not run either.
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->operationId == argOperationId) {
                capturedOffer.reset();
            }
        }
        drop(ActionReceipts::Outcome::CANCELLED, "reply_cancelled", 0, argOperationId);
    }

    void NarratorActions::noteNarratorCancel(const char* argReason) {
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
        }
        drop(ActionReceipts::Outcome::CANCELLED, argReason);
    }

    void NarratorActions::noteDirectLine(const char* argReason) {
        // The player moved on to an NPC, cancelled or pressed push-to-talk: nothing of the narrator turn runs.
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
        }
        drop(ActionReceipts::Outcome::CANCELLED, argReason);
    }

    void NarratorActions::clear() {
        // The load already invalidated every unsent receipt; the dialog is closed by ConfirmationView's own load handling.
        std::optional<ActionReceipt> receipt;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            if (confirmation) {
                spdlog::info("narrator_action_cancelled message_id={} reason=load", confirmation->messageId);
                receipt = std::move(confirmation->receipt);
                confirmation.reset();
            }
        }
        if (receipt) {
            ActionReceipts::get().discard(*receipt);
        }
    }

    void NarratorActions::onMessageAvailable(const nlohmann::json& argFrame) {
        // Fetched in order with the other API requests, for the game ready now; the payload's session decides the rest.
        if (text(argFrame, "message_type") != MESSAGE_TYPE) {
            return;
        }
        const auto id = argFrame.find("message_id");
        if (id == argFrame.end() || !id->is_number_integer()) {
            spdlog::warn("narrator_action_ignored reason=no_message_id");
            return;
        }
        const auto messageId = id->get<std::int64_t>();
        const auto originEpoch = LoadEpoch::ready();
        if (originEpoch == 0) {
            spdlog::info("narrator_action_dropped message_id={} reason=game_not_ready", messageId);
            return;
        }
        ApiClient::get().get(
            DialogueResults::MESSAGES_PATH + std::to_string(messageId),
            [messageId, originEpoch](const ApiResponse& argResponse) {
                if (argResponse.withdrawn || !LoadEpoch::isReady(originEpoch) || argResponse.status != 200 || !argResponse.body.is_object()) {
                    spdlog::info("narrator_action_dropped message_id={} reason=unavailable status={}", messageId, argResponse.status);
                    return;
                }
                const auto payload = argResponse.body.find("payload");
                if (payload == argResponse.body.end() || !payload->is_object()) {
                    spdlog::info("narrator_action_dropped message_id={} reason=payload", messageId);
                    return;
                }
                NarratorActions::get().onMessage(messageId, originEpoch, *payload);
            },
            originEpoch);
    }

    std::optional<NarratorActions::Effect> NarratorActions::parse(const nlohmann::json& argResult, const char*& argReason) {
        argReason = "binding_mismatch";
        Effect effect;
        effect.action = text(argResult, "action");
        if (std::find(ACTIONS.begin(), ACTIONS.end(), effect.action) == ACTIONS.end() || text(argResult, "kind") != ActionReceipts::NARRATOR_KIND ||
            text(argResult, "owner_rid") != ActionReceipts::PLAYER_RID || argResult.size() != 4 || argResult.contains("character_id")) {
            return std::nullopt;
        }
        const auto found = argResult.find(effect.action);
        if (found == argResult.end() || !found->is_object()) {
            return std::nullopt;
        }
        const auto& fields = *found;
        if (effect.action == TELEPORT_NPC) {
            effect.name = text(fields, "name");
            effect.basePlugin = text(fields, "plugin");
            effect.baseId = text(fields, "refid");
            const auto plugin = fields.find("plugin");
            const auto character = fields.size() == 4 ? boundedInteger(fields, "character_id", 1, 2147483647) : std::nullopt;
            if (!character || plugin == fields.end() || !plugin->is_string() || !plainName(effect.name, MAX_NAME_BYTES) ||
                (!effect.basePlugin.empty() && !pluginName(effect.basePlugin)) || !hexId(effect.baseId) ||
                (effect.basePlugin.empty() && !effect.baseId.starts_with("FF"))) {
                argReason = "npc_invalid";
                return std::nullopt;
            }
            effect.characterId = *character;
            return effect;
        }
        if (effect.action == SPAWN_NPC) {
            effect.name = text(fields, "name");
            effect.occupation = text(fields, "occupation");
            effect.race = text(fields, "race");
            effect.sex = text(fields, "sex");
            effect.idea = text(fields, "idea");
            if (fields.size() != 5 || !plainName(effect.name, MAX_NAME_BYTES) || !plainName(effect.occupation, MAX_OCCUPATION_BYTES) ||
                !plainName(effect.race, MAX_RACE_BYTES) || (effect.sex != "Male" && effect.sex != "Female") ||
                !plainName(effect.idea, MAX_IDEA_BYTES)) {
                argReason = "npc_invalid";
                return std::nullopt;
            }
            return effect;
        }
        if (effect.action == SPAWN_ITEM) {
            effect.basePlugin = text(fields, "base_plugin");
            effect.baseId = text(fields, "base_id");
            effect.name = text(fields, "name");
            if (fields.size() != 4 || !pluginName(effect.basePlugin) || !localId(effect.baseId) || !plainName(effect.name, MAX_NAME_BYTES)) {
                argReason = "form_invalid";
                return std::nullopt;
            }
            const auto count = boundedInteger(fields, "count", 1, MAX_COUNT);
            if (!count) {
                argReason = "count_invalid";
                return std::nullopt;
            }
            effect.count = *count;
            return effect;
        }
        if (effect.action == GIVE_GOLD) {
            const auto amount = fields.size() == 1 ? boundedInteger(fields, "amount", 1, MAX_AMOUNT) : std::nullopt;
            if (!amount) {
                argReason = "amount_invalid";
                return std::nullopt;
            }
            effect.amount = *amount;
            return effect;
        }
        effect.name = text(fields, "name");
        effect.basePlugin = text(fields, "location_plugin");
        effect.location = text(fields, "location_id");
        effect.markerPlugin = text(fields, "marker_plugin");
        effect.markerId = text(fields, "marker_id");
        if (fields.size() != 5 || !plainName(effect.name, MAX_NAME_BYTES) || !pluginName(effect.basePlugin) || !localId(effect.location) ||
            !pluginName(effect.markerPlugin) || !localId(effect.markerId)) {
            argReason = "marker_unavailable";
            return std::nullopt;
        }
        return effect;
    }

    void NarratorActions::runForAssistant(const LoadSession& argSession, const nlohmann::json& argResult) {
        // The same parse and run as an allowed narrator action; the assistant's turn already passed the cancel checks.
        const char* reason = nullptr;
        auto effect = parse(argResult, reason);
        if (effect && (effect->action == TELEPORT_NPC || effect->action == SPAWN_NPC)) {
            // The assistant never moves or makes NPCs; only a narrator reply the player allowed does.
            effect.reset();
            reason = "binding_mismatch";
        }
        if (!effect) {
            spdlog::info("assistant_action_rejected reason={}", reason);
            notify("The assistant's game action could not be run.");
            return;
        }
        Confirmation direct;
        direct.session = argSession;
        direct.effect = std::move(*effect);
        spdlog::info("assistant_action_run action={}", direct.effect.action);
        run(direct);
    }

    std::string NarratorActions::describe(const Effect& argEffect) {
        if (argEffect.action == SPAWN_ITEM) {
            return std::format("give you {} x {}", argEffect.count, argEffect.name);
        }
        if (argEffect.action == GIVE_GOLD) {
            return std::format("give you {} gold", argEffect.amount);
        }
        if (argEffect.action == TELEPORT_NPC) {
            return std::format("bring {} to your side", argEffect.name);
        }
        if (argEffect.action == SPAWN_NPC) {
            return std::format("bring a new character near you: {}, a {} {}, {}", argEffect.name, argEffect.race,
                argEffect.sex == "Female" ? "woman" : "man", argEffect.occupation);
        }
        return std::format("move you to {}", argEffect.name);
    }

    void NarratorActions::onMessage(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload) {
        // The action must name the generate this plugin offered it on, on this load and connection, and is taken once.
        // Nothing runs here: the player is asked first, after the reply has played.
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!session || text(argPayload, "type") != MESSAGE_TYPE || text(argPayload, "session_id") != session->sessionId) {
            spdlog::info("narrator_action_dropped message_id={} reason=other_session", argMessageId);
            return;
        }
        auto receipt = ActionReceipts::prepare(argMessageId, argPayload, *session);
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto operationId = text(argPayload, "chain_id");
        const char* reason = nullptr;
        auto effect = parse(result, reason);
        if (!effect) {
            spdlog::info("narrator_action_rejected message_id={} reason={}", argMessageId, reason);
            report(receipt, ActionReceipts::Outcome::REFUSED, reason);
            return;
        }
        const auto actionName = effect->action;
        auto narratorName = text(argPayload, "narrator_name");
        if (!plainName(narratorName, MAX_NAME_BYTES)) {
            narratorName = Text::limit(NarratorDialogue::targetName(*session), MAX_NAME_BYTES);
        }
        if (narratorName.empty()) {
            narratorName = "Your narrator";
        }
        const auto connection = ServerHandshake::get().narratorActionsGeneration();
        bool replay = false;
        bool accepted = false;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (connection && capturedOffer && !capturedOffer->acceptedMessageId && capturedOffer->operationId == operationId &&
                       capturedOffer->connection == *connection && capturedOffer->session == *session && !confirmation) {
                capturedOffer->acceptedMessageId = argMessageId;
                accepted = true;
                const auto now = Clock::now();
                Confirmation waiting;
                waiting.messageId = argMessageId;
                waiting.session = *session;
                waiting.operationId = operationId;
                waiting.narratorName = std::move(narratorName);
                waiting.effect = std::move(*effect);
                waiting.receipt = std::move(receipt);
                waiting.token = ++nextToken;
                waiting.showBy = now + SHOW_WAIT;
                waiting.answerBy = waiting.showBy + ANSWER_WAIT;
                confirmation = std::move(waiting);
            }
        }
        if (replay) {
            spdlog::info("narrator_action_replay message_id={}", argMessageId);
            return;
        }
        if (!accepted) {
            spdlog::info("narrator_action_rejected message_id={} reason=superseded", argMessageId);
            report(receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        spdlog::info("narrator_action_awaiting_confirmation message_id={} action={}", argMessageId, actionName);
    }

    void NarratorActions::onPlayerUpdate() {
        // Game thread. Order: drop what no longer belongs to the game, watch an open question, wait for the reply to
        // finish and the screen to be free, then ask.
        enum class Step { NONE, GONE, EXPIRED, INTERRUPTED, CHAT, WAIT, ASK };
        Step step = Step::NONE;
        std::uint64_t token = 0;
        std::uint64_t epoch = 0;
        std::string questionText;
        bool sendChatNotice = false;
        {
            std::lock_guard lock(mutex);
            if (!confirmation) {
                return;
            }
            auto& waiting = *confirmation;
            const auto now = Clock::now();
            token = waiting.token;
            epoch = waiting.session.localEpoch;
            const bool played = capturedOffer && capturedOffer->operationId == waiting.operationId && capturedOffer->replyPlayed;
            if (!LoadEpoch::matches(waiting.session)) {
                step = Step::GONE;
            } else if (waiting.shown) {
                if (now >= waiting.answerBy) {
                    step = Step::EXPIRED;
                } else if (waiting.inDialog && !ConfirmationView::isAnswerable(waiting.token, ConfirmationView::Kind::NARRATOR)) {
                    // A game menu, a pause or a reloaded page took the dialog away: the action is never run later.
                    step = Step::INTERRUPTED;
                }
            } else if (now >= waiting.showBy) {
                step = Step::EXPIRED;
            } else if (!played) {
                step = Step::WAIT;
            } else if (ChatView::isVisible()) {
                step = Step::CHAT;
                sendChatNotice = !waiting.chatNoticeSent;
                waiting.chatNoticeSent = true;
            } else if (screenBusy()) {
                step = Step::WAIT;
            } else {
                step = Step::ASK;
                questionText = question(waiting.narratorName, describe(waiting.effect));
            }
        }
        switch (step) {
            case Step::GONE:
                clear();
                return;
            case Step::EXPIRED:
                drop(ActionReceipts::Outcome::CANCELLED, "expired", token);
                notify("The narrator's offer lapsed: nobody answered in time.");
                return;
            case Step::INTERRUPTED:
                drop(ActionReceipts::Outcome::CANCELLED, "interrupted", token);
                notify("The narrator's offer was withdrawn.");
                return;
            case Step::CHAT:
                if (sendChatNotice) {
                    notify("The narrator offers you something. Close the chat to see it and answer.");
                }
                return;
            case Step::ASK:
                break;
            default:
                return;
        }
        bool inDialog = false;
        if (!ask(token, epoch, questionText, inDialog)) {
            drop(ActionReceipts::Outcome::REFUSED, "confirm_unavailable", token);
            notify("The narrator's offer could not be shown, so nothing happened.");
            return;
        }
        std::lock_guard lock(mutex);
        if (confirmation && confirmation->token == token) {
            confirmation->shown = true;
            confirmation->inDialog = inDialog;
            confirmation->answerBy = Clock::now() + ANSWER_WAIT;
            spdlog::info("narrator_action_question_shown message_id={} dialog={}", confirmation->messageId, inDialog);
        } else if (inDialog) {
            // Withdrawn while it was being shown; the token answers nothing.
            ConfirmationView::close(token, ConfirmationView::Kind::NARRATOR);
        }
    }

    bool NarratorActions::ask(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argText, bool& argInDialog) {
        // The CHIM dialog asks when it can own the screen; otherwise the game's box asks, so only one is ever shown.
        argInDialog = ConfirmationView::openNarrator(argToken, argEpoch, argText, &NarratorActions::onViewAnswer);
        if (argInDialog) {
            return true;
        }
        auto* factory = RE::MessageDataFactoryManager::GetSingleton();
        const auto* strings = RE::InterfaceStrings::GetSingleton();
        const auto* creator = factory && strings ? factory->GetCreator<RE::MessageBoxData>(strings->messageBoxData) : nullptr;
        auto* box = creator ? creator->Create() : nullptr;
        if (!box) {
            spdlog::error("narrator_action_box_refused token={} reason=factory_unavailable", argToken);
            return false;
        }
        if (!box->buttonText.empty()) {
            // A box handed out with buttons already set is not the qualified one.
            creator->Destroy(box);
            spdlog::error("narrator_action_box_refused token={} reason=default_buttons", argToken);
            return false;
        }
        box->bodyText = RE::BSString(argText.c_str());
        box->buttonText.push_back(RE::BSString(BUTTON_CANCEL));
        box->buttonText.push_back(RE::BSString(BUTTON_ALLOW));
        box->callback = RE::BSTSmartPointer<RE::IMessageBoxCallback>(new NarratorBoxCallback(argToken, argEpoch));
        RE::MessageBoxMenu::QueueMessage(box);
        return true;
    }

    void NarratorActions::onViewAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
        // Cancel, Escape, the close control and an Allow that no longer counts all arrive as false.
        get().finish(argToken, argEpoch, argAccepted);
    }

    void NarratorActions::queueBoxAnswer(std::uint64_t argToken, std::uint64_t argEpoch, std::int32_t argButton) {
        // The box may answer from its own callback; the answer acts on the game thread only.
        ViewSupport::onGameThread([argToken, argEpoch, argButton]() { get().finish(argToken, argEpoch, argButton == BOX_ALLOW); });
    }

    void NarratorActions::finish(std::uint64_t argToken, std::uint64_t argEpoch, bool argRun) {
        // Only the shown question of the game still played may answer. Anything else changes nothing.
        std::optional<Confirmation> answered;
        {
            std::lock_guard lock(mutex);
            if (!confirmation || !confirmation->shown || confirmation->token != argToken || confirmation->session.localEpoch != argEpoch ||
                !LoadEpoch::matches(confirmation->session)) {
                spdlog::info("narrator_action_answer_ignored token={} reason=stale", argToken);
                return;
            }
            answered = std::move(confirmation);
            confirmation.reset();
        }
        if (!argRun) {
            // A hard cancel: nothing runs and no reply is asked for. Only the receipt tells the server.
            spdlog::info("narrator_action_cancelled message_id={} reason=player_cancel", answered->messageId);
            report(answered->receipt, ActionReceipts::Outcome::CANCELLED, "player_cancel");
            notify("Narrator offer declined.");
            return;
        }
        run(*answered);
    }

    void NarratorActions::drop(ActionReceipts::Outcome argOutcome, const char* argReason, std::uint64_t argToken, const std::string& argOperation) {
        // Any thread. The action never runs; the dialog, when it was the one asking, is closed on the game thread.
        std::optional<ActionReceipt> receipt;
        std::uint64_t closeToken = 0;
        {
            std::lock_guard lock(mutex);
            if (!confirmation || (argToken != 0 && confirmation->token != argToken) ||
                (!argOperation.empty() && confirmation->operationId != argOperation)) {
                return;
            }
            spdlog::info("narrator_action_cancelled message_id={} reason={}", confirmation->messageId, argReason);
            receipt = std::move(confirmation->receipt);
            closeToken = confirmation->shown && confirmation->inDialog ? confirmation->token : 0;
            confirmation.reset();
        }
        report(receipt, argOutcome, argReason);
        if (closeToken != 0) {
            ViewSupport::onGameThread([closeToken]() { ConfirmationView::close(closeToken, ConfirmationView::Kind::NARRATOR); });
        }
    }

    void NarratorActions::run(const Confirmation& argConfirmation) {
        // Game thread. Everything is checked again against the game as it is now.
        const auto& effect = argConfirmation.effect;
        const auto messageId = argConfirmation.messageId;
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!LoadEpoch::matches(argConfirmation.session) || !ActorCondition::onMainThread() || !player) {
            spdlog::info("narrator_action_rejected message_id={} reason=load", messageId);
            if (argConfirmation.receipt) {
                ActionReceipts::get().discard(*argConfirmation.receipt);
            }
            return;
        }
        if (effect.action == TELEPORT_NPC) {
            moveNpc(argConfirmation, *player);
            return;
        }
        if (effect.action == SPAWN_NPC) {
            spawnNpc(argConfirmation, *player);
            return;
        }
        if (effect.action == SPAWN_ITEM) {
            auto* form = lookup(effect.basePlugin, effect.baseId);
            auto* item = form && givableItem(*form) ? form->As<RE::TESBoundObject>() : nullptr;
            if (!item) {
                spdlog::info("narrator_action_rejected message_id={} reason=form_invalid", messageId);
                report(argConfirmation.receipt, ActionReceipts::Outcome::REFUSED, "form_invalid");
                notify("That item is not in this game.");
                return;
            }
            const auto before = carried(*player, item);
            player->AddObjectToContainer(item, nullptr, effect.count, nullptr);
            const auto after = carried(*player, item);
            const bool added = before && after && *after == *before + effect.count;
            spdlog::info("narrator_action_run message_id={} action={} base={:08X} count={} added={}", messageId, effect.action, item->GetFormID(),
                effect.count, added);
            report(argConfirmation.receipt, added ? ActionReceipts::Outcome::APPLIED : ActionReceipts::Outcome::FAILED,
                added ? "item_spawned" : "apply_failed");
            return;
        }
        if (effect.action == GIVE_GOLD) {
            auto* gold = RE::TESForm::LookupByID<RE::TESBoundObject>(GOLD_FORM);
            if (!gold) {
                report(argConfirmation.receipt, ActionReceipts::Outcome::FAILED, "apply_failed");
                return;
            }
            const auto before = carried(*player, gold);
            player->AddObjectToContainer(gold, nullptr, effect.amount, nullptr);
            const auto after = carried(*player, gold);
            const bool added = before && after && *after == *before + effect.amount;
            spdlog::info("narrator_action_run message_id={} action={} amount={} added={}", messageId, effect.action, effect.amount, added);
            report(argConfirmation.receipt, added ? ActionReceipts::Outcome::APPLIED : ActionReceipts::Outcome::FAILED,
                added ? "gold_given" : "apply_failed");
            return;
        }
        // Teleport: the location must be loaded, the marker must be that place's map marker, and the player must have
        // discovered it, the same rule the world map uses for fast travel.
        auto* location = lookup(effect.basePlugin, effect.location);
        auto* markerForm = lookup(effect.markerPlugin, effect.markerId);
        auto* marker = markerForm ? markerForm->As<RE::TESObjectREFR>() : nullptr;
        const auto* mapData = marker && !marker->IsDeleted() ? marker->extraList.GetByType<RE::ExtraMapMarker>() : nullptr;
        if (!location || !location->As<RE::BGSLocation>() || !mapData || !mapData->mapData) {
            spdlog::info("narrator_action_rejected message_id={} reason=marker_unavailable", messageId);
            report(argConfirmation.receipt, ActionReceipts::Outcome::REFUSED, "marker_unavailable");
            notify("That place cannot be found.");
            return;
        }
        if (!mapData->mapData->flags.all(RE::MapMarkerData::Flag::kCanTravelTo)) {
            spdlog::info("narrator_action_rejected message_id={} reason=marker_undiscovered", messageId);
            report(argConfirmation.receipt, ActionReceipts::Outcome::REFUSED, "marker_undiscovered");
            notify("You have not discovered that place yet.");
            return;
        }
        if (player->IsInCombat()) {
            spdlog::info("narrator_action_rejected message_id={} reason=combat", messageId);
            report(argConfirmation.receipt, ActionReceipts::Outcome::REFUSED, "combat");
            notify("You cannot be moved while in combat.");
            return;
        }
        player->MoveTo(marker);
        spdlog::info("narrator_action_run message_id={} action={} marker={:08X}", messageId, effect.action, marker->GetFormID());
        // MoveTo starts the move; the engine reports nothing more, so applied means the confirmed move was started.
        report(argConfirmation.receipt, ActionReceipts::Outcome::APPLIED, "teleported");
    }

    void NarratorActions::moveNpc(const Confirmation& argConfirmation, RE::PlayerCharacter& argPlayer) {
        // Game thread. The rules are the ones docs/design/narrator-actions.md lists under "Teleport NPC"; the server
        // already left out essential NPCs, NPCs it does not know and NPCs still in their cooldown.
        const auto& effect = argConfirmation.effect;
        const auto refuse = [&argConfirmation](const char* argReason, const std::string& argNotice) {
            spdlog::info("narrator_action_rejected message_id={} reason={}", argConfirmation.messageId, argReason);
            report(argConfirmation.receipt, ActionReceipts::Outcome::REFUSED, argReason);
            notify(argNotice);
        };
        auto* actor = linkedActor(effect.basePlugin, effect.baseId);
        const auto* shown = actor ? actor->GetDisplayFullName() : nullptr;
        if (!actor || actor->IsPlayerRef() || actor->IsDeleted() || actor->IsDisabled() || !actor->GetParentCell() || !shown ||
            _stricmp(shown, effect.name.c_str()) != 0) {
            refuse("npc_unavailable", std::format("{} cannot be found.", effect.name));
            return;
        }
        // A runtime (FF) rid can be reused, so it must be the NPC this load registered; a plugin actor may also be one
        // the server registered in an earlier load.
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(actor->GetFormID()));
        if ((agent && (agent->state != Agent::State::MANAGED || agent->characterId != effect.characterId)) ||
            (!agent && effect.basePlugin.empty())) {
            refuse("npc_not_registered", std::format("{} is not a CHIM character in this game.", effect.name));
            return;
        }
        const auto* state = actor->AsActorState();
        if (!state || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || actor->IsDead()) {
            refuse("npc_dead", std::format("{} cannot come: they are not alive.", effect.name));
            return;
        }
        if (actor->IsEssential() || actor->IsProtected()) {
            refuse("npc_protected", std::format("{} is protected by a quest and is not moved.", effect.name));
            return;
        }
        if (actor->IsCommandedActor() || actor->IsOnMount()) {
            refuse("npc_unavailable", std::format("{} cannot be moved right now.", effect.name));
            return;
        }
        if (actor->IsInCombat() || argPlayer.IsInCombat()) {
            refuse(actor->IsInCombat() ? "npc_in_combat" : "combat", std::format("{} cannot be moved during a fight.", effect.name));
            return;
        }
        if (actor->GetCurrentScene() || argPlayer.GetCurrentScene()) {
            refuse("npc_in_scene", std::format("{} is busy in a scene.", effect.name));
            return;
        }
        if (sleeping(*actor)) {
            refuse("npc_sleeping", std::format("{} is asleep.", effect.name));
            return;
        }
        // An actor outside in another worldspace (Solstheim, Blackreach, a mod land) is not pulled across; from an
        // interior, or within one worldspace, MoveTo is the engine's own safe cell move.
        const auto* actorCell = actor->GetParentCell();
        const auto* playerCell = argPlayer.GetParentCell();
        if (!playerCell || (!actorCell->IsInteriorCell() && !playerCell->IsInteriorCell() && actor->GetWorldspace() != argPlayer.GetWorldspace())) {
            refuse("npc_other_worldspace", std::format("{} is too far away, in another land.", effect.name));
            return;
        }
        actor->MoveTo(&argPlayer);
        spdlog::info("narrator_action_run message_id={} action={} actor={:08X}", argConfirmation.messageId, effect.action, actor->GetFormID());
        // As with the player's teleport, applied means the confirmed move was started.
        report(argConfirmation.receipt, ActionReceipts::Outcome::APPLIED, "npc_teleported");
    }

    void NarratorActions::spawnNpc(const Confirmation& argConfirmation, RE::PlayerCharacter& argPlayer) {
        // Game thread. Checks the player's place first; the server then imports the profile and calls character.spawn,
        // which this Allow's one-use ticket lets place the character at the player.
        const auto& effect = argConfirmation.effect;
        const auto refuse = [&argConfirmation](const char* argReason, const std::string& argNotice) {
            spdlog::info("narrator_action_rejected message_id={} reason={}", argConfirmation.messageId, argReason);
            report(argConfirmation.receipt, ActionReceipts::Outcome::REFUSED, argReason);
            notify(argNotice);
        };
        auto* ui = RE::UI::GetSingleton();
        auto* cell = argPlayer.GetParentCell();
        if (argPlayer.IsInCombat()) {
            refuse("combat", "No one new can arrive during a fight.");
            return;
        }
        if (argPlayer.GetCurrentScene() || (ui && ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME))) {
            refuse("in_scene", "No one new can arrive during a conversation or a scene.");
            return;
        }
        if (!cell || !argPlayer.Is3DLoaded()) {
            refuse("place_unavailable", "No one new can arrive here right now.");
            return;
        }
        // The cell DATA bit 0x04 is named kCanTravelFromHere in the engine headers, but a set bit means "Can't Travel From Here".
        if (cell->IsInteriorCell() && cell->cellFlags.any(RE::TESObjectCELL::Flag::kCanTravelFromHere)) {
            refuse("place_forbidden", "No one new can arrive in this place.");
            return;
        }
        const auto ticket = Uuid::random();
        CharacterCreator::approveNarratorSpawn(ticket);
        const nlohmann::json body = {{"action", SPAWN_ROUTE_ACTION}, {"playthrough_id", argConfirmation.session.playthroughId},
            {"session_id", argConfirmation.session.sessionId}, {"operation_id", argConfirmation.operationId},
            {"message_id", argConfirmation.messageId}, {"request_id", ticket}};
        const auto messageId = argConfirmation.messageId;
        const auto receipt = argConfirmation.receipt;
        const auto name = effect.name;
        const bool queued = ApiClient::get().post(
            SPAWN_PATH, body,
            [messageId, receipt, name](const ApiResponse& argResponse) {
                // API worker. A load withdrew the request: like any load, the question and its report are dropped.
                if (argResponse.withdrawn) {
                    if (receipt) {
                        ActionReceipts::get().discard(*receipt);
                    }
                    return;
                }
                const bool answered = argResponse.status == 200 && argResponse.body.is_object();
                const auto spawned = answered ? argResponse.body.find("spawned") : argResponse.body.end();
                if (answered && spawned != argResponse.body.end() && spawned->is_boolean() && spawned->get<bool>()) {
                    spdlog::info("narrator_action_run message_id={} action={} character_id={}", messageId, SPAWN_NPC,
                        argResponse.body.value("character_id", 0));
                    report(receipt, ActionReceipts::Outcome::APPLIED, "npc_spawned");
                    ViewSupport::onGameThread([name]() { notify(std::format("{} arrives.", name)); });
                    return;
                }
                const auto said = answered ? text(argResponse.body, "reason") : std::string();
                const auto known = std::find_if(SPAWN_REFUSALS.begin(), SPAWN_REFUSALS.end(), [&said](const char* argReason) { return said == argReason; });
                const char* reason = known != SPAWN_REFUSALS.end() ? *known : (said == "place_failed" ? "place_failed" : "apply_failed");
                const bool refused = known != SPAWN_REFUSALS.end();
                spdlog::info("narrator_action_{} message_id={} action={} reason={} status={}", refused ? "rejected" : "failed", messageId, SPAWN_NPC,
                    reason, argResponse.status);
                report(receipt, refused ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::FAILED, reason);
                const auto notice = said.starts_with("cap_") ? std::string("The narrator cannot bring anyone new right now.")
                                                             : std::format("{} could not be brought.", name);
                ViewSupport::onGameThread([notice]() { notify(notice); });
            },
            argConfirmation.session.localEpoch);
        if (!queued) {
            spdlog::info("narrator_action_failed message_id={} action={} reason=apply_failed", messageId, SPAWN_NPC);
            report(receipt, ActionReceipts::Outcome::FAILED, "apply_failed");
            notify(std::format("{} could not be brought.", name));
        }
    }
}
