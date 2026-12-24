// Vanilla quest progression from CHIM dialogue: lists the offered quest lines after a played reply,
// asks the server which one the exchange meant on a worker of its own, and runs it only under every
// guard. See the header.

#include "features/quests/VanillaQuestDialogue.h"
#include "skyrim/PluginForms.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/references/ReferenceResolver.h"
#include "ui/ConfirmationView.h"
#include "skyrim/GameTask.h"

#include <algorithm>
#include <cctype>
#include <charconv>
#include <chrono>
#include <format>
#include <thread>

namespace chim {
    namespace {
        // How long a run waits for its quest's stage event before it is logged as unconfirmed.
        constexpr auto CONFIRM_WAIT = std::chrono::seconds(2);
        // Action IDs remembered per game, so a repeated answer never runs a line twice.
        constexpr std::size_t MAX_APPLIED_ACTIONS = 64;
        // While the switch is not on, a played reply reads it again at most this often.
        constexpr std::int64_t REPLY_REFRESH_MS = 60000;
        // The server's limits (VanillaQuestDecisionRequest): stage sets per option, the highest stage,
        // characters in a name, and bytes in a body.
        constexpr std::size_t MAX_STAGE_SETS = 16;
        constexpr int         MAX_STAGE = 65535;
        constexpr std::size_t MAX_NAME_CHARS = 128;
        constexpr std::size_t MAX_BODY_BYTES = 256 * 1024;

        // True when argText can be sent as an editor ID: 1 to 128 letters, digits, "_", "." or "-".
        bool validEditorId(const char* argText) {
            if (!argText) {
                return false;
            }
            const std::string_view text(argText);
            return !text.empty() && text.size() <= 128 &&
                std::ranges::all_of(text, [](unsigned char argChar) { return std::isalnum(argChar) || argChar == '_' || argChar == '.' || argChar == '-'; });
        }

        // A form as the server names it: the plugin that first defines it and its local FormID.
        std::optional<nlohmann::json> formKey(const RE::TESForm* argForm) {
            const auto* file = argForm ? argForm->GetFile(0) : nullptr;
            if (!file || argForm->IsDynamicForm()) {
                return std::nullopt;
            }
            return nlohmann::json{{"plugin", std::string(file->GetFilename())}, {"form_id", fmt::format("{:06X}", argForm->GetLocalFormID())}};
        }

        // A quest as the server names it: its form key and editor ID.
        std::optional<nlohmann::json> questKey(const RE::TESQuest* argQuest) {
            auto        key = formKey(argQuest);
            const char* editorId = argQuest ? argQuest->GetFormEditorID() : nullptr;
            if (!key || !validEditorId(editorId)) {
                return std::nullopt;
            }
            (*key)["editor_id"] = editorId;
            return key;
        }

        // The quest type as the server's contract names it.
        const char* questType(const RE::TESQuest* argQuest) {
            switch (argQuest->GetType()) {
                case RE::QUEST_DATA::Type::kMainQuest:
                    return "main";
                case RE::QUEST_DATA::Type::kMagesGuild:
                    return "mages_guild";
                case RE::QUEST_DATA::Type::kThievesGuild:
                    return "thieves_guild";
                case RE::QUEST_DATA::Type::kDarkBrotherhood:
                    return "dark_brotherhood";
                case RE::QUEST_DATA::Type::kCompanionsQuest:
                    return "companions";
                case RE::QUEST_DATA::Type::kMiscellaneous:
                    return "misc";
                case RE::QUEST_DATA::Type::kDaedric:
                    return "daedric";
                case RE::QUEST_DATA::Type::kSideQuest:
                    return "side";
                case RE::QUEST_DATA::Type::kCivilWar:
                    return "civil_war";
                case RE::QUEST_DATA::Type::kDLC01_Vampire:
                    return "dawnguard";
                case RE::QUEST_DATA::Type::kDLC02_Dragonborn:
                    return "dragonborn";
                default:
                    return "none";
            }
        }

        // The fragment state as the server's contract names it.
        const char* fragmentName(QuestDialogue::FragmentState argState) {
            switch (argState) {
                case QuestDialogue::FragmentState::LINK:
                    return "link";
                case QuestDialogue::FragmentState::RESOLVED:
                    return "resolved";
                case QuestDialogue::FragmentState::MISSING_FUNCTION:
                    return "missing_function";
                case QuestDialogue::FragmentState::UNRESOLVED:
                    return "unresolved";
                default:
                    return "none";
            }
        }

        // A display name the server accepts: valid UTF-8 on one line, cut to 128 characters; empty when
        // the game's text is not valid UTF-8.
        std::string displayName(const char* argName) {
            const std::string name = argName ? argName : "";
            std::string       result;
            std::size_t       characters = 0;
            std::size_t       index = 0;
            while (index < name.size() && characters < MAX_NAME_CHARS) {
                const auto  lead = static_cast<unsigned char>(name[index]);
                std::size_t length = 0;
                if (lead >= 32 && lead < 127) {
                    length = 1;
                } else if ((lead >> 5) == 0x6) {
                    length = 2;
                } else if ((lead >> 4) == 0xE) {
                    length = 3;
                } else if ((lead >> 3) == 0x1E) {
                    length = 4;
                }
                if (length == 0 || index + length > name.size()) {
                    return {};
                }
                for (std::size_t next = 1; next < length; ++next) {
                    if ((static_cast<unsigned char>(name[index + next]) & 0xC0) != 0x80) {
                        return {};
                    }
                }
                result.append(name, index, length);
                index += length;
                ++characters;
            }
            return result;
        }

        // A prompt's words in lowercase, without punctuation, joined by single spaces, so two lines the
        // player cannot tell apart compare equal.
        std::string normalizedWords(const std::string& argText) {
            std::string words;
            bool        space = false;
            for (const unsigned char letter : argText) {
                if (std::isalnum(letter) || letter >= 0x80) {
                    if (space && !words.empty()) {
                        words.push_back(' ');
                    }
                    words.push_back(static_cast<char>(std::tolower(letter)));
                    space = false;
                } else {
                    space = true;
                }
            }
            return words;
        }

        // Reads a local FormID of 1 to 6 hex digits; 0 when it is not one.
        RE::FormID localFormId(const std::string& argText) {
            RE::FormID value = 0;
            if (argText.empty() || argText.size() > 6) {
                return 0;
            }
            const auto result = std::from_chars(argText.data(), argText.data() + argText.size(), value, 16);
            return result.ec == std::errc() && result.ptr == argText.data() + argText.size() ? value : 0;
        }

        // Text of a JSON string field, or empty; never throws.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto field = argObject.find(argKey);
            return field != argObject.end() && field->is_string() ? field->get<std::string>() : std::string();
        }

        // Steady-clock milliseconds, for rate limits.
        std::int64_t nowMs() {
            return std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now().time_since_epoch()).count();
        }
    }

    VanillaQuestDialogue& VanillaQuestDialogue::get() {
        // One instance for the process.
        static VanillaQuestDialogue instance;
        return instance;
    }

    bool VanillaQuestDialogue::enabled() {
        // Not read, or read as off: nothing is listed or sent.
        return get().enabledMirror.state.load() == 1;
    }

    void VanillaQuestDialogue::refreshSettings(const char* argReason) {
        // Two ordered GETs through the existing settings read; they are not tied to a load, so a load in
        // between does not withdraw them. A failed read leaves the switch unknown (off for enabled).
        for (const bool shadow : {false, true}) {
            const std::string path = std::string("/api/v1/edit/config/") + (shadow ? SHADOW_KEY : ENABLED_KEY);
            const bool        queued = ApiClient::get().get(path, [shadow, argReason](const ApiResponse& argResponse) {
                if (!argResponse.withdrawn) {
                    get().storeSetting(shadow, argResponse, argReason);
                }
            });
            if (!queued) {
                spdlog::debug("vanilla_quest_settings_not_read reason={} key={}", argReason, shadow ? SHADOW_KEY : ENABLED_KEY);
            }
        }
    }

    void VanillaQuestDialogue::storeSetting(bool argShadow, const ApiResponse& argResponse, const char* argReason) {
        // The answer must name the key and hold a boolean (stored or the server's default). A change is
        // logged once; an unchanged state is not.
        auto&          mirror = argShadow ? shadowMirror : enabledMirror;
        const char*    key = argShadow ? SHADOW_KEY : ENABLED_KEY;
        nlohmann::json item = nlohmann::json::object();
        if (argResponse.status == 200 && argResponse.body.is_object()) {
            const auto found = argResponse.body.find("item");
            if (found != argResponse.body.end() && found->is_object()) {
                item = *found;
            }
        }
        const auto value = item.find("value");
        int        state = -1;
        if (text(item, "key") == key && value != item.end() && value->is_boolean()) {
            state = value->get<bool>() ? 1 : 0;
        }
        const int before = mirror.state.exchange(state);
        if (before == state) {
            return;
        }
        if (state < 0) {
            spdlog::warn("vanilla_quest_setting_unknown reason={} key={} http_status={}", argReason, key, argResponse.status);
        } else {
            spdlog::info("vanilla_quest_setting reason={} key={} value={} source={}", argReason, key, state == 1, text(item, "source"));
        }
    }

    void VanillaQuestDialogue::onReplyPlayed(std::int64_t argMessageId, RE::FormID argSpeakerId, std::uint64_t argOriginEpoch,
        const std::string& argSessionId) {
        // Runs on the request worker once the played report was answered 200, so the server already
        // has the reply recorded as played. The listing itself needs the game thread.
        if (argMessageId < 1 || argSpeakerId == 0) {
            return;
        }
        if (!enabled()) {
            // Off or not read yet: nothing is listed or sent. The switch is read again, at most once a
            // minute, so turning it on in the server's settings reaches a running game without a load.
            const auto now = nowMs();
            auto       last = lastReplyRefresh.load();
            if (now - last >= REPLY_REFRESH_MS && lastReplyRefresh.compare_exchange_strong(last, now)) {
                refreshSettings("reply_while_off");
            }
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return;
        }
        const auto currentGeneration = generation.load();
        GameTask::add(tasks, [argMessageId, argSpeakerId, argOriginEpoch, argSessionId, currentGeneration]() {
            get().sendDecision(argMessageId, argSpeakerId, argOriginEpoch, argSessionId, currentGeneration);
        });
    }

    void VanillaQuestDialogue::invalidate(const char* argReason) {
        // Always counted, even while the switch is off or unknown, so a decision captured before a newer
        // line, cancel or cell change can never run after it.
        ++generation;
        spdlog::debug("vanilla_quest_invalidated reason={}", argReason);
        dropConfirming(argReason);
    }

    void VanillaQuestDialogue::onTopicInfoEnded(RE::FormID argSpeakerId, RE::FormID argInfoId) {
        // Only a player-dialogue line changes what the menu offers next; anything else is not queued.
        auto* info = RE::TESForm::LookupByID<RE::TESTopicInfo>(argInfoId);
        if (!info || !info->parentTopic || info->parentTopic->data.type.get() != RE::DIALOGUE_TYPE::kPlayerDialogue || argSpeakerId == 0) {
            return;
        }
        if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, [argSpeakerId, argInfoId]() {
                QuestDialogue::get().noteLineEnded(argSpeakerId, RE::TESForm::LookupByID<RE::TESTopicInfo>(argInfoId));
            });
        }
    }

    void VanillaQuestDialogue::onLoadStarted() {
        // A loaded or new game keeps nothing of the old one: no run waits for it, no action ID blocks a
        // run, no decision in flight is used, no question stays open, and no speaker has linked topics.
        ++generation;
        dropConfirming("load");
        {
            std::lock_guard lock(stateMutex);
            pending.reset();
            appliedActions.clear();
            if (inFlight) {
                inFlight->request_stop();
                inFlight.reset();
            }
        }
        if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, []() { QuestDialogue::get().clearLinks(); });
        }
    }

    void VanillaQuestDialogue::sendDecision(std::int64_t argMessageId, RE::FormID argSpeakerId, std::uint64_t argOriginEpoch,
        const std::string& argSessionId, std::uint64_t argGeneration) {
        // Lists the speaker's offered quest lines and posts them on a worker of their own. Nothing is
        // sent when no line has a script or opens another choice.
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!session || session->sessionId != argSessionId || generation.load() != argGeneration) {
            return;
        }
        auto* speaker = RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
        if (!speaker || !speaker->Is3DLoaded()) {
            return;
        }
        // The listing runs on the game thread; its cost is logged so it can be watched in play.
        std::size_t dropped = 0;
        const auto  listed = std::chrono::steady_clock::now();
        const auto  options = QuestDialogue::get().list(speaker, dropped);
        const auto  listUs = std::chrono::duration_cast<std::chrono::microseconds>(std::chrono::steady_clock::now() - listed).count();
        const bool  actionable = std::ranges::any_of(options, [](const QuestDialogue::Option& argOption) {
            return argOption.fragment == QuestDialogue::FragmentState::RESOLVED || argOption.fragment == QuestDialogue::FragmentState::LINK;
        });
        if (!actionable) {
            spdlog::debug("vanilla_quest_not_sent message_id={} speaker={:08X} options={} dropped={} list_us={} reason=no_fragment", argMessageId,
                argSpeakerId, options.size(), dropped, listUs);
            return;
        }
        auto speakerKey = formKey(speaker);
        if (!speakerKey && speaker->GetActorBase()) {
            speakerKey = formKey(speaker->GetActorBase());
        }
        const auto name = displayName(speaker->GetDisplayFullName());
        if (!speakerKey || name.empty()) {
            spdlog::info("vanilla_quest_not_sent message_id={} speaker={:08X} reason=speaker_unnamed", argMessageId, argSpeakerId);
            return;
        }
        // The runtime ID the reply was recorded under: the server checks it is the NPC that spoke it.
        (*speakerKey)["rid"] = ReferenceResolver::toRid(argSpeakerId);
        (*speakerKey)["name"] = name;

        Sent sent{argMessageId, argSpeakerId, argOriginEpoch, argSessionId, argGeneration, {}};
        auto list = nlohmann::json::array();
        for (const auto& option : options) {
            auto entry = optionJson(option);
            if (!entry) {
                ++dropped;
                continue;
            }
            list.push_back(std::move(*entry));
            sent.options.push_back({option.info->GetFormID(), option.quest->GetFormID(), option.quest->GetCurrentStageID(), normalizedWords(option.prompt),
                option.prompt, option.fragment == QuestDialogue::FragmentState::LINK, displayName(option.quest->GetFullName())});
        }
        if (list.empty()) {
            return;
        }
        const nlohmann::json request = {{"type", "vanilla_quest.decide"}, {"version", 1}, {"playthrough_id", session->playthroughId},
            {"session_id", argSessionId}, {"message_id", argMessageId}, {"speaker", std::move(*speakerKey)}, {"options", std::move(list)}};
        // Raw UTF-8 (not \u escapes) keeps the body small; text the game holds that is not UTF-8 is replaced.
        auto body = request.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        if (body.size() > MAX_BODY_BYTES) {
            spdlog::warn("vanilla_quest_not_sent message_id={} reason=body_too_large bytes={}", argMessageId, body.size());
            return;
        }
        spdlog::info("vanilla_quest_decision_sent message_id={} speaker={:08X} options={} dropped={} list_us={}", argMessageId, argSpeakerId,
            sent.options.size(), dropped, listUs);
        // One decision in flight: a newer one cancels the older request.
        auto stop = std::make_shared<std::stop_source>();
        {
            std::lock_guard lock(stateMutex);
            if (inFlight) {
                inFlight->request_stop();
            }
            inFlight = stop;
        }
        std::thread([sent = std::move(sent), body = std::move(body), stop]() {
            ApiResponse response;
            try {
                response = ApiClient::get().postVanillaDecision(body, stop->get_token());
            } catch (const std::exception& error) {
                spdlog::warn("vanilla_quest_decision_failed message_id={} reason=exception what={}", sent.messageId, error.what());
            }
            auto& self = get();
            {
                std::lock_guard lock(self.stateMutex);
                if (self.inFlight == stop) {
                    self.inFlight.reset();
                }
            }
            if (!stop->stop_requested()) {
                self.onAnswer(sent, response);
            }
        }).detach();
    }

    std::optional<nlohmann::json> VanillaQuestDialogue::optionJson(const QuestDialogue::Option& argOption) {
        // Every form must have a stable name, a quest whose stage a fragment sets must be nameable too (so
        // the server can apply its cross-quest rules), and everything must be within the server's limits;
        // otherwise the line is left out rather than the whole request refused.
        auto info = formKey(argOption.info);
        auto topic = formKey(argOption.topic);
        auto quest = questKey(argOption.quest);
        if (!info || !topic || !quest || argOption.stageSets.size() > MAX_STAGE_SETS) {
            return std::nullopt;
        }
        (*quest)["name"] = displayName(argOption.quest->GetFullName());
        (*quest)["type"] = questType(argOption.quest);
        (*quest)["stage"] = argOption.quest->GetCurrentStageID();
        auto stageSets = nlohmann::json::array();
        for (const auto& set : argOption.stageSets) {
            auto target = questKey(set.quest);
            if (!target) {
                return std::nullopt;
            }
            nlohmann::json stage = nullptr;
            if (set.stage && *set.stage >= 0 && *set.stage <= MAX_STAGE) {
                stage = *set.stage;
            }
            stageSets.push_back({{"quest", std::move(*target)}, {"stage", std::move(stage)}, {"when", set.end ? "end" : "begin"}});
        }
        return nlohmann::json{{"info", std::move(*info)}, {"topic", std::move(*topic)}, {"quest", std::move(*quest)}, {"prompt", argOption.prompt},
            {"speech_check", argOption.speechCheck}, {"fragment", fragmentName(argOption.fragment)}, {"sets_stages", std::move(stageSets)}};
    }

    std::optional<VanillaQuestDialogue::RunOrder> VanillaQuestDialogue::parseRun(const nlohmann::json& argRun) {
        // Every field is checked by type before it is read; anything unexpected is no order at all.
        if (!argRun.is_object()) {
            return std::nullopt;
        }
        const auto formOf = [](const nlohmann::json& argForm) -> std::optional<FormKey> {
            const auto plugin = text(argForm, "plugin");
            const auto localId = localFormId(text(argForm, "form_id"));
            if (plugin.empty() || plugin.size() > 255 || localId == 0) {
                return std::nullopt;
            }
            return FormKey{plugin, localId};
        };
        const auto info = argRun.find("info");
        const auto quest = argRun.find("quest");
        const auto expected = argRun.find("expected_stage");
        const auto sets = argRun.find("sets_stages");
        if (info == argRun.end() || quest == argRun.end() || expected == argRun.end() || !expected->is_number_integer() || sets == argRun.end() ||
            !sets->is_array()) {
            return std::nullopt;
        }
        const auto expectedStage = expected->get<std::int64_t>();
        RunOrder   order;
        const auto infoKey = formOf(*info);
        const auto questKeyValue = formOf(*quest);
        order.actionId = text(argRun, "action_id");
        if (!infoKey || !questKeyValue || expectedStage < 0 || expectedStage > MAX_STAGE || order.actionId.empty() || order.actionId.size() > 64) {
            return std::nullopt;
        }
        order.info = *infoKey;
        order.quest = *questKeyValue;
        order.expectedStage = static_cast<int>(expectedStage);
        order.ask = text(argRun, "confirm") != "none";
        for (const auto& set : *sets) {
            const auto target = set.is_object() && set.contains("quest") ? formOf(set["quest"]) : std::nullopt;
            if (!target || order.targetQuests.size() >= MAX_STAGE_SETS) {
                return std::nullopt;
            }
            order.targetQuests.push_back(*target);
        }
        return order;
    }

    void VanillaQuestDialogue::onAnswer(const Sent& argSent, const ApiResponse& argResponse) {
        // Every answer is logged. Only a live "run" goes further, and only while the mirrored shadow
        // switch is off and nothing newer came first. The JSON is read here, on the worker, inside a
        // try; the game thread only ever gets the checked order.
        try {
            const auto& body = argResponse.body;
            if (argResponse.status != 200 || !body.is_object()) {
                spdlog::warn("vanilla_quest_decision_failed message_id={} http_status={} error={} {}", argSent.messageId, argResponse.status,
                    argResponse.error, Log::answer(body));
                return;
            }
            const auto outcome = text(body, "outcome");
            // The server is the switch: an "off" answer means it was turned off since the last read.
            if (outcome == "off" && enabledMirror.state.exchange(0) != 0) {
                spdlog::info("vanilla_quest_setting reason=decision_answer key={} value=false", ENABLED_KEY);
            }
            const auto replayed = body.find("replayed");
            spdlog::info("vanilla_quest_decision message_id={} outcome={} mode={} reason={} replayed={}", argSent.messageId, outcome,
                text(body, "mode"), text(body, "reason"), replayed != body.end() && replayed->is_boolean() && replayed->get<bool>());
            for (const char* key : {"would_run", "run"}) {
                const auto chosen = body.find(key);
                if (chosen != body.end() && chosen->is_object()) {
                    const auto info = chosen->contains("info") ? (*chosen)["info"] : nlohmann::json();
                    const auto quest = chosen->contains("quest") ? (*chosen)["quest"] : nlohmann::json();
                    spdlog::info("vanilla_quest_choice message_id={} kind={} info={}:{} quest={}", argSent.messageId, key, text(info, "plugin"),
                        text(info, "form_id"), text(quest, "editor_id"));
                }
            }
            if (outcome != "run") {
                return;
            }
            // A second guard: the mirrored shadow switch must have been read as off too.
            if (shadowMirror.state.load() != 0) {
                spdlog::info("vanilla_quest_run_skipped message_id={} reason=shadow_not_off", argSent.messageId);
                refreshSettings("run_answer");
                return;
            }
            if (generation.load() != argSent.generation) {
                spdlog::info("vanilla_quest_run_refused message_id={} reason=superseded", argSent.messageId);
                return;
            }
            const auto run = body.find("run");
            const auto order = run == body.end() ? std::nullopt : parseRun(*run);
            if (!order) {
                spdlog::warn("vanilla_quest_run_refused message_id={} reason=malformed_answer", argSent.messageId);
                return;
            }
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [argSent, order = *order]() { get().apply(argSent, order); });
            }
        } catch (const std::exception& error) {
            spdlog::warn("vanilla_quest_decision_failed message_id={} reason=unreadable_answer what={}", argSent.messageId, error.what());
        }
    }

    void VanillaQuestDialogue::apply(const Sent& argSent, const RunOrder& argRun, bool argConfirmed) {
        // Every guard is checked again here, on the game thread, right before the line runs. A refusal
        // is logged with its reason and changes nothing.
        const auto refuse = [&argSent](const char* argReason) {
            spdlog::info("vanilla_quest_run_refused message_id={} reason={}", argSent.messageId, argReason);
        };
        if (!LoadEpoch::matches(argSent.originEpoch, argSent.sessionId)) {
            refuse("game_replaced");
            return;
        }
        if (generation.load() != argSent.generation) {
            refuse("superseded");
            return;
        }
        auto*      data = RE::TESDataHandler::GetSingleton();
        auto*      info = data ? PluginForms::lookup<RE::TESTopicInfo>(*data, argRun.info.localId, argRun.info.plugin) : nullptr;
        const auto sentOption = info ? std::ranges::find(argSent.options, info->GetFormID(), &SentOption::infoId) : argSent.options.end();
        if (!info || sentOption == argSent.options.end()) {
            refuse("not_offered");
            return;
        }
        // Identical words require an explicit confirmation with a distinct quest title.
        for (const auto& other : argSent.options) {
            if (other.infoId != sentOption->infoId && other.normalizedPrompt == sentOption->normalizedPrompt &&
                (!argRun.ask || sentOption->questName.empty() || normalizedWords(other.questName) == normalizedWords(sentOption->questName))) {
                refuse("duplicate_prompt");
                return;
            }
        }
        auto* quest = info->parentTopic ? info->parentTopic->ownerQuest : nullptr;
        auto* namedQuest = PluginForms::lookup<RE::TESQuest>(*data, argRun.quest.localId, argRun.quest.plugin);
        if (!quest || quest != namedQuest || quest->GetFormID() != sentOption->questId || !quest->IsRunning()) {
            refuse("quest_not_running");
            return;
        }
        // The stage the line was listed at, the stage the server expects and the stage now must agree.
        if (argRun.expectedStage != static_cast<int>(sentOption->listedStage) || quest->GetCurrentStageID() != sentOption->listedStage) {
            refuse("stage_moved");
            return;
        }
        auto* speaker = RE::TESForm::LookupByID<RE::Actor>(argSent.speakerId);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!speaker || !player || !speaker->Is3DLoaded() || speaker->IsDead()) {
            refuse("speaker_gone");
            return;
        }
        auto* speakerCell = speaker->GetParentCell();
        auto* playerCell = player->GetParentCell();
        bool  sameSpace = speakerCell && playerCell && speakerCell == playerCell;
        if (!sameSpace && speakerCell && playerCell && !speakerCell->IsInteriorCell() && !playerCell->IsInteriorCell()) {
            sameSpace = speaker->GetWorldspace() != nullptr && speaker->GetWorldspace() == player->GetWorldspace();
        }
        if (!sameSpace || speaker->GetPosition().GetDistance(player->GetPosition()) > Config::get().quests.vanillaDialogueMaxDistance) {
            refuse("speaker_away");
            return;
        }
        // Another reply can change the linked choices without moving the quest stage.
        std::size_t dropped = 0;
        const auto offered = QuestDialogue::get().list(speaker, dropped);
        if (std::ranges::find(offered, info, &QuestDialogue::Option::info) == offered.end()) {
            refuse("no_longer_offered");
            return;
        }
        if (!QuestDialogue::conditionsPass(info, speaker, quest)) {
            refuse("conditions_failed");
            return;
        }
        const auto& actionId = argRun.actionId;
        if (argRun.ask && !argConfirmed) {
            {
                std::lock_guard lock(stateMutex);
                if (std::ranges::find(appliedActions, actionId) != appliedActions.end()) {
                    refuse("already_applied");
                    return;
                }
            }
            askPlayer(argSent, argRun, *speaker);
            return;
        }
        {
            std::lock_guard lock(stateMutex);
            if (std::ranges::find(appliedActions, actionId) != appliedActions.end()) {
                refuse("already_applied");
                return;
            }
            appliedActions.push_back(actionId);
            if (appliedActions.size() > MAX_APPLIED_ACTIONS) {
                appliedActions.pop_front();
            }
            // A question without a script only changes this speaker's next choices. It has no
            // quest effect to wait for and must not consume the player's hourly run allowance.
            if (sentOption->linkOnly) {
                QuestDialogue::get().noteLineEnded(argSent.speakerId, info);
                spdlog::info("vanilla_quest_link_followed message_id={} speaker={:08X} info={:08X}", argSent.messageId, argSent.speakerId, info->GetFormID());
                return;
            }
            // The owner quest and every quest the server says the fragment sets can confirm the run.
            Pending waiting{{{quest->GetFormID(), quest->GetCurrentStageID()}}, actionId};
            for (const auto& target : argRun.targetQuests) {
                auto* targetQuest = PluginForms::lookup<RE::TESQuest>(*data, target.localId, target.plugin);
                if (targetQuest && targetQuest != quest) {
                    waiting.stagesBefore.emplace_back(targetQuest->GetFormID(), targetQuest->GetCurrentStageID());
                }
            }
            pending = std::move(waiting);
        }

        const auto                epoch = argSent.originEpoch;
        const auto                stageBefore = quest->GetCurrentStageID();
        QuestDialogue::RunOutcome outcome;
        if (Config::get().quests.vanillaDialogueRunMethod == "say") {
            outcome = QuestDialogue::get().runSay(speaker, info);
            if (outcome == QuestDialogue::RunOutcome::QUEUED) {
                // The game runs the fragments as the line plays; the stage event, or the wait, confirms it.
                std::thread([actionId, epoch]() {
                    std::this_thread::sleep_for(CONFIRM_WAIT * 3);
                    if (const auto* tasks = SKSE::GetTaskInterface()) {
                        GameTask::add(tasks, [actionId, epoch]() { get().confirm(actionId, epoch); });
                    }
                }).detach();
            }
        } else {
            outcome = QuestDialogue::get().runFragments(speaker, info, epoch, [actionId, epoch](bool argFinished) {
                if (argFinished) {
                    get().confirm(actionId, epoch);
                } else {
                    get().dropPending(actionId, "run_stopped");
                }
            });
        }
        spdlog::info("vanilla_quest_run message_id={} action_id={} info={:08X} quest={} stage_before={} method={} outcome={}", argSent.messageId,
            actionId, info->GetFormID(), quest->GetFormEditorID(), stageBefore, Config::get().quests.vanillaDialogueRunMethod, static_cast<int>(outcome));
        if (outcome != QuestDialogue::RunOutcome::QUEUED && outcome != QuestDialogue::RunOutcome::NO_FRAGMENT) {
            dropPending(actionId, "not_run");
            return;
        }
        reportRan(argSent, actionId);
    }

    void VanillaQuestDialogue::reportRan(const Sent& argSent, const std::string& argActionId) {
        // Only a dispatched run is reported, so the server's hourly run cap never counts a cancelled,
        // refused or replaced one. A failed report is logged; the run itself already happened.
        const auto session = LoadEpoch::sessionOf(argSent.originEpoch);
        if (!session || session->sessionId != argSent.sessionId) {
            spdlog::info("vanilla_quest_run_not_reported message_id={} reason=game_replaced", argSent.messageId);
            return;
        }
        const auto body = nlohmann::json{{"type", "vanilla_quest.ran"}, {"version", 1}, {"playthrough_id", session->playthroughId},
            {"session_id", argSent.sessionId}, {"message_id", argSent.messageId}, {"action_id", argActionId}}.dump();
        std::thread([body, messageId = argSent.messageId]() {
            ApiResponse response;
            try {
                std::stop_source never;
                response = ApiClient::get().postVanillaRan(body, never.get_token());
            } catch (const std::exception& error) {
                spdlog::warn("vanilla_quest_run_report_failed message_id={} reason=exception what={}", messageId, error.what());
                return;
            }
            const auto marked = response.body.is_object() ? response.body.find("marked") : response.body.end();
            if (response.status != 200 || marked == response.body.end() || !marked->is_boolean()) {
                spdlog::warn("vanilla_quest_run_report_failed message_id={} http_status={} error={}", messageId, response.status, response.error);
                return;
            }
            spdlog::info("vanilla_quest_run_reported message_id={} marked={}", messageId, marked->get<bool>());
        }).detach();
    }

    void VanillaQuestDialogue::askPlayer(const Sent& argSent, const RunOrder& argRun, RE::Actor& argSpeaker) {
        // One question at a time. A reply that plays as several lines gets a decision per line: when a
        // later line picks the same game line of the same NPC, the open question stays. A run of another
        // line replaces the question in place so the dialog keeps focus.
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* info = data ? PluginForms::lookup<RE::TESTopicInfo>(*data, argRun.info.localId, argRun.info.plugin) : nullptr;
        std::optional<Confirming> replaced;
        {
            std::lock_guard lock(stateMutex);
            if (confirming && info && confirming->sent.speakerId == argSent.speakerId && confirming->sent.generation == argSent.generation) {
                auto* openInfo = PluginForms::lookup<RE::TESTopicInfo>(*data, confirming->run.info.localId, confirming->run.info.plugin);
                if (openInfo == info) {
                    spdlog::info("vanilla_quest_run_skipped message_id={} reason=already_asked asked_message_id={}", argSent.messageId,
                        confirming->sent.messageId);
                    return;
                }
            }
            replaced = std::exchange(confirming, std::nullopt);
        }
        if (replaced) {
            spdlog::info("vanilla_quest_run_cancelled message_id={} action_id={} reason=replaced", replaced->sent.messageId, replaced->run.actionId);
        }
        const auto sentOption = std::ranges::find_if(argSent.options, [info](const SentOption& argOption) {
            return info && info->GetFormID() == argOption.infoId;
        });
        auto prompt = sentOption == argSent.options.end() ? std::string() : sentOption->prompt;
        if (sentOption != argSent.options.end() && std::ranges::count(argSent.options, sentOption->normalizedPrompt, &SentOption::normalizedPrompt) > 1) {
            prompt = std::format("[{}] {}", sentOption->questName, prompt);
        }
        const auto name = Text::from(argSpeaker.GetDisplayFullName());
        const auto message = Text::limit(prompt.empty()
            ? std::format("Let {} go ahead with what you agreed? This runs the game's own dialogue line.", name)
            : std::format("Say \"{}\" to {}? This runs the game's own dialogue line.", prompt, name), ConfirmationView::MAX_MESSAGE_BYTES);
        // Action-kind tokens are shared with other features (CombatActions); bit 62 keeps these apart.
        const auto token = (std::uint64_t{1} << 62) | ++confirmTokens;
        {
            std::lock_guard lock(stateMutex);
            confirming = Confirming{token, argSent, argRun};
        }
        if (!ConfirmationView::openAction(token, argSent.originEpoch, message, &VanillaQuestDialogue::onConfirmAnswer, replaced ? replaced->token : 0)) {
            {
                std::lock_guard lock(stateMutex);
                if (confirming && confirming->token == token) {
                    confirming.reset();
                }
            }
            spdlog::info("vanilla_quest_run_refused message_id={} reason=confirm_unavailable", argSent.messageId);
            return;
        }
        spdlog::info("vanilla_quest_run_asked message_id={} action_id={}", argSent.messageId, argRun.actionId);
    }

    void VanillaQuestDialogue::onConfirmAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
        // Only the open question counts; Cancel changes nothing in the game and makes no reply.
        auto&                     self = get();
        std::optional<Confirming> answered;
        {
            std::lock_guard lock(self.stateMutex);
            if (self.confirming && self.confirming->token == argToken) {
                answered = std::move(self.confirming);
                self.confirming.reset();
            }
        }
        if (!answered) {
            return;
        }
        if (!argAccepted) {
            spdlog::info("vanilla_quest_run_cancelled message_id={} action_id={} reason=player", answered->sent.messageId, answered->run.actionId);
            return;
        }
        if (argEpoch != answered->sent.originEpoch) {
            spdlog::info("vanilla_quest_run_refused message_id={} reason=game_replaced", answered->sent.messageId);
            return;
        }
        spdlog::info("vanilla_quest_run_allowed message_id={} action_id={}", answered->sent.messageId, answered->run.actionId);
        self.apply(answered->sent, answered->run, true);
    }

    void VanillaQuestDialogue::dropConfirming(const char* argReason) {
        // The dialog is closed on the game thread; a late answer then finds no question and does nothing.
        std::optional<Confirming> dropped;
        {
            std::lock_guard lock(stateMutex);
            dropped = std::exchange(confirming, std::nullopt);
        }
        if (!dropped) {
            return;
        }
        spdlog::info("vanilla_quest_run_cancelled message_id={} action_id={} reason={}", dropped->sent.messageId, dropped->run.actionId, argReason);
        const auto token = dropped->token;
        if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, [token]() { ConfirmationView::close(token, ConfirmationView::Kind::ACTION); });
        }
    }

    void VanillaQuestDialogue::dropPending(const std::string& argActionId, const char* argReason) {
        // The run ended without its fragments returning, so it waits for nothing any more.
        std::lock_guard lock(stateMutex);
        if (pending && pending->actionId == argActionId) {
            spdlog::info("vanilla_quest_run_ended action_id={} reason={}", argActionId, argReason);
            pending.reset();
        }
    }

    void VanillaQuestDialogue::confirm(const std::string& argActionId, std::uint64_t argEpoch) {
        // The run is confirmed by its quest's stage event (onQuestStage) or by the stage having moved
        // now; otherwise it waits once more and is then logged as unconfirmed.
        std::optional<Pending> waiting;
        {
            std::lock_guard lock(stateMutex);
            if (!pending || pending->actionId != argActionId) {
                return;
            }
            waiting = pending;
        }
        for (const auto& [questId, stageBefore] : waiting->stagesBefore) {
            auto* quest = RE::TESForm::LookupByID<RE::TESQuest>(questId);
            if (LoadEpoch::current() == argEpoch && quest && quest->GetCurrentStageID() != stageBefore) {
                spdlog::info("vanilla_quest_applied action_id={} quest={} stage={} confirmed_by=stage_read", argActionId, quest->GetFormEditorID(),
                    quest->GetCurrentStageID());
                std::lock_guard lock(stateMutex);
                pending.reset();
                return;
            }
        }
        std::thread([argActionId, argEpoch]() {
            std::this_thread::sleep_for(CONFIRM_WAIT);
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [argActionId, argEpoch]() {
                    auto&           self = get();
                    std::lock_guard lock(self.stateMutex);
                    if (self.pending && self.pending->actionId == argActionId) {
                        spdlog::warn("vanilla_quest_unconfirmed action_id={} game_replaced={}", argActionId, LoadEpoch::current() != argEpoch);
                        self.pending.reset();
                    }
                });
            }
        }).detach();
    }

    void VanillaQuestDialogue::onQuestStage(RE::FormID argQuestId, std::uint16_t argStage) {
        // The stage event of the quest a run is waiting for confirms it. A fragment can also move a quest
        // nothing names (MG01's "Where can I learn more about magic?" starts MG01Pointer through a script
        // call), so a stage event of any quest while the run waits confirms it too; the log names the quest.
        std::lock_guard lock(stateMutex);
        if (pending) {
            const bool named = std::ranges::any_of(pending->stagesBefore, [argQuestId](const auto& argEntry) { return argEntry.first == argQuestId; });
            spdlog::info("vanilla_quest_applied action_id={} quest={:08X} stage={} confirmed_by=stage_event named={}", pending->actionId, argQuestId,
                argStage, named);
            pending.reset();
        }
    }

    void VanillaQuestDialogue::onQuestStarted(RE::FormID argQuestId) {
        // A quest the fragment started confirms the run as a stage event does.
        std::lock_guard lock(stateMutex);
        if (pending) {
            spdlog::info("vanilla_quest_applied action_id={} quest={:08X} confirmed_by=quest_start", pending->actionId, argQuestId);
            pending.reset();
        }
    }
}
