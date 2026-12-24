// PluginApi implementation. Natives copy their arguments and check them on the calling Papyrus thread; anything
// that touches the game or a view runs on the game thread. Names and keys are lowered first, because Papyrus may hand
// back a string in another case.

#include "features/plugins/PluginApi.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/plugins/ChimCppApi.h"
#include "features/plugins/PluginActions.h"
#include "features/plugins/PluginSync.h"
#include "features/plugins/NpcOverrides.h"
#include "features/npcs/NpcControl.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"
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

#include <algorithm>
#include <cctype>
#include <charconv>
#include <cmath>
#include <limits>
#include <regex>
#include <string_view>
#include <vector>

namespace chim {
    namespace {
        // Number of UTF-8 characters in argText (continuation bytes are not counted).
        std::size_t characterCount(const std::string& argText) {
            return static_cast<std::size_t>(std::count_if(argText.begin(), argText.end(), [](char argByte) {
                return (static_cast<unsigned char>(argByte) & 0xC0) != 0x80;
            }));
        }

        // The numeric parts of a version such as "1.2.0" ("1.2.0-beta" reads as 1.2.0); missing parts are 0.
        std::vector<long long> versionParts(const std::string& argVersion) {
            std::vector<long long> parts;
            std::size_t            start = 0;
            while (start <= argVersion.size()) {
                const auto dot = argVersion.find('.', start);
                const auto piece = argVersion.substr(start, dot == std::string::npos ? std::string::npos : dot - start);
                long long  value = 0;
                std::from_chars(piece.data(), piece.data() + piece.size(), value);
                parts.push_back(value);
                if (dot == std::string::npos) {
                    break;
                }
                start = dot + 1;
            }
            return parts;
        }

        // True for an actor state key "<plugin id>.<name>", already lowered.
        bool isActorStateKey(const std::string& argKey) {
            static const std::regex KEY(R"(^[a-z][a-z0-9]*(-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}$)");
            return std::regex_match(argKey, KEY);
        }

        // The value argName of an action's argsJson: a top-level one, or with argSetting one under "settings". Nothing for
        // bad or too long JSON or a missing name. Papyrus may hand the name back in another case, so a key that differs
        // only in case is found too.
        std::optional<nlohmann::json> argsValue(const std::string& argArgsJson, const std::string& argName, bool argSetting) {
            if (argArgsJson.empty() || argArgsJson.size() > PluginApi::MAX_ARGS_JSON_BYTES || argName.empty()) {
                return std::nullopt;
            }
            const auto document = nlohmann::json::parse(argArgsJson, nullptr, false);
            if (!document.is_object()) {
                return std::nullopt;
            }
            const auto settings = document.find("settings");
            if (argSetting && (settings == document.end() || !settings->is_object())) {
                return std::nullopt;
            }
            const auto& values = argSetting ? *settings : document;
            if (const auto exact = values.find(argName); exact != values.end()) {
                return *exact;
            }
            const auto wanted = Text::folded(argName);
            for (const auto& [key, value] : values.items()) {
                if (Text::folded(key) == wanted) {
                    return value;
                }
            }
            return std::nullopt;
        }

        // A JSON integer, or a float with no fractional part, that fits in a Papyrus Int; anything else is argDefault.
        std::int32_t intValue(const std::optional<nlohmann::json>& argValue, std::int32_t argDefault) {
            if (!argValue || !argValue->is_number()) {
                return argDefault;
            }
            constexpr double LOWEST = static_cast<double>(std::numeric_limits<std::int32_t>::min());
            constexpr double HIGHEST = static_cast<double>(std::numeric_limits<std::int32_t>::max());
            if (argValue->is_number_integer()) {
                const auto number = argValue->is_number_unsigned() ? static_cast<double>(argValue->get<std::uint64_t>())
                                                                   : static_cast<double>(argValue->get<std::int64_t>());
                return number >= LOWEST && number <= HIGHEST ? static_cast<std::int32_t>(number) : argDefault;
            }
            const auto number = argValue->get<double>();
            return std::isfinite(number) && number == std::floor(number) && number >= LOWEST && number <= HIGHEST ? static_cast<std::int32_t>(number)
                                                                                                              : argDefault;
        }

        // Any JSON number that fits a Papyrus Float; anything else is argDefault.
        float floatValue(const std::optional<nlohmann::json>& argValue, float argDefault) {
            if (!argValue || !argValue->is_number()) {
                return argDefault;
            }
            const auto number = static_cast<float>(argValue->get<double>());
            return std::isfinite(number) ? number : argDefault;
        }

        // Only a JSON boolean; "true" or 1 read as argDefault.
        bool boolValue(const std::optional<nlohmann::json>& argValue, bool argDefault) {
            return argValue && argValue->is_boolean() ? argValue->get<bool>() : argDefault;
        }

        // argEvent as JSON text of at most MAX_ANSWER_EVENT_BYTES: the string argEvent[argField] is cut at a UTF-8 character
        // until it fits, and "truncated" is then true.
        std::string answerEventText(nlohmann::json argEvent, const char* argField) {
            auto text = argEvent[argField].get<std::string>();
            auto dumped = argEvent.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            while (dumped.size() > PluginApi::MAX_ANSWER_EVENT_BYTES && !text.empty()) {
                // Escapes may make the JSON longer than the text, so the cut repeats until it fits.
                const auto over = dumped.size() - PluginApi::MAX_ANSWER_EVENT_BYTES;
                text = Text::limit(text, text.size() > over ? text.size() - over : 0);
                argEvent[argField] = text;
                argEvent["truncated"] = true;
                dumped = argEvent.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            }
            return dumped;
        }

        // True when argVersion is at least argMinimum, part by part.
        bool versionAtLeast(const std::string& argVersion, const std::string& argMinimum) {
            auto have = versionParts(argVersion);
            auto need = versionParts(argMinimum);
            const auto size = std::max(have.size(), need.size());
            have.resize(size, 0);
            need.resize(size, 0);
            return have >= need;
        }
    }

    PluginApi& PluginApi::get() {
        static PluginApi instance;
        return instance;
    }

    void PluginApi::bind(RE::BSScript::IVirtualMachine* argVm) {
        // true: callable from any Papyrus thread; these only read caches or copy their arguments. false: the native
        // reads game objects or opens a view, so it keeps normal VM scheduling and checks the thread itself.
        argVm->RegisterFunction("GetApiVersion", SCRIPT_NAME, getApiVersion, true);
        argVm->RegisterFunction("GetApiLevel", SCRIPT_NAME, getApiLevel, true);
        argVm->RegisterFunction("BeginOverride", SCRIPT_NAME, beginOverride, true);
        argVm->RegisterFunction("EndOverride", SCRIPT_NAME, endOverride, true);
        argVm->RegisterFunction("ReleaseActor", SCRIPT_NAME, releaseActor, true);
        argVm->RegisterFunction("ResumeActor", SCRIPT_NAME, resumeActor, true);
        argVm->RegisterFunction("Confirm", SCRIPT_NAME, confirm, false);
        argVm->RegisterFunction("GetPluginStatus", SCRIPT_NAME, getPluginStatus, true);
        argVm->RegisterFunction("GetPluginVersion", SCRIPT_NAME, getPluginVersion, true);
        argVm->RegisterFunction("IsPluginEnabled", SCRIPT_NAME, isPluginEnabled, true);
        argVm->RegisterFunction("GetPluginSetting", SCRIPT_NAME, getPluginSetting, true);
        argVm->RegisterFunction("GetPluginSettingInt", SCRIPT_NAME, getPluginSettingInt, true);
        argVm->RegisterFunction("GetPluginSettingFloat", SCRIPT_NAME, getPluginSettingFloat, true);
        argVm->RegisterFunction("GetPluginSettingBool", SCRIPT_NAME, getPluginSettingBool, true);
        argVm->RegisterFunction("SetActorState", SCRIPT_NAME, setActorState, true);
        argVm->RegisterFunction("ClearActorState", SCRIPT_NAME, clearActorState, true);
        argVm->RegisterFunction("ClearActorStateForAll", SCRIPT_NAME, clearActorStateForAll, true);
        argVm->RegisterFunction("CompleteRequest", SCRIPT_NAME, completeRequest, true);
        argVm->RegisterFunction("GetHostilesNearPlayer", SCRIPT_NAME, getHostilesNearPlayer, false);
        argVm->RegisterFunction("FindNearbyActor", SCRIPT_NAME, findNearbyActor, false);
        argVm->RegisterFunction("IsInputCaptured", SCRIPT_NAME, isInputCaptured, false);
        argVm->RegisterFunction("GetArgString", SCRIPT_NAME, getArgString, true);
        argVm->RegisterFunction("GetSettingString", SCRIPT_NAME, getSettingString, true);
        argVm->RegisterFunction("GetSettingInt", SCRIPT_NAME, getSettingInt, true);
        argVm->RegisterFunction("GetSettingFloat", SCRIPT_NAME, getSettingFloat, true);
        argVm->RegisterFunction("GetSettingBool", SCRIPT_NAME, getSettingBool, true);
        argVm->RegisterFunction("GetArgInt", SCRIPT_NAME, getArgInt, true);
        argVm->RegisterFunction("GetArgFloat", SCRIPT_NAME, getArgFloat, true);
        argVm->RegisterFunction("GetArgBool", SCRIPT_NAME, getArgBool, true);
        argVm->RegisterFunction("CallRoute", SCRIPT_NAME, callRoute, true);
        argVm->RegisterFunction("Ask", SCRIPT_NAME, ask, true);
        spdlog::info("chim_api_registered script={} version={} level={}", SCRIPT_NAME, API_VERSION, API_LEVEL);
    }

    void PluginApi::sendModEvent(const std::string& argName, const std::string& argText, float argNumber, std::uint32_t argSender) {
        // The event source is engine state, so the event always leaves from a game task.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("mod_event_skipped event={} reason=no_task_interface", argName);
            return;
        }
        GameTask::add(tasks, [argName, argText, argNumber, argSender]() {
            auto* source = SKSE::GetModCallbackEventSource();
            if (!source) {
                spdlog::warn("mod_event_skipped event={} reason=no_event_source", argName);
                return;
            }
            auto* sender = argSender ? RE::TESForm::LookupByID(argSender) : nullptr;
            SKSE::ModCallbackEvent event{RE::BSFixedString(argName.c_str()), RE::BSFixedString(argText.c_str()), argNumber, sender};
            source->SendEvent(&event);
        });
    }

    void PluginApi::onLoadReady() {
        // Facts of the old load are forgotten here. The server drops timed ones with its session and keeps a fact set
        // with ttlSeconds 0 for the playthrough, which ClearActorState can still remove.
        {
            std::lock_guard lock(mutex);
            actorStates.clear();
        }
        spdlog::info("chim_api_ready epoch={}", LoadEpoch::ready());
        sendModEvent(READY_EVENT, HOST_ID, static_cast<float>(API_VERSION));
        // Removals the last sync listed and this game has not heard yet, after CHIM_Ready.
        PluginSync::get().sendRemovedEvents();
        // Plugins enabled in the status cache already hear OnChimGameLoaded now; the rest when their status arrives.
        PluginSync::get().callLoadHooks();
    }

    void PluginApi::onMenuChanged(const std::string& argMenuName, bool argOpening) {
        // The main menu and loading screens before a game come with no script listening, so they are not sent.
        if (!LoadEpoch::isReady(LoadEpoch::ready())) {
            return;
        }
        sendModEvent(argOpening ? MENU_OPENED_EVENT : MENU_CLOSED_EVENT, argMenuName, 0.0f);
    }

    std::int32_t PluginApi::hostilesNearPlayer(float argRadius) {
        // Loaded actors live in the high process list; walking the cell grid with TES::ForEachReference crashes in
        // interiors on 1.6.1170, so it is not used.
        if (!ActorCondition::onMainThread() || !std::isfinite(argRadius) || argRadius < 1.0f || argRadius > MAX_HOSTILE_RADIUS ||
            !LoadEpoch::isReady(LoadEpoch::ready())) {
            return -1;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        if (!player || !processLists) {
            return -1;
        }
        const auto   origin = player->GetPosition();
        std::int32_t count = 0;
        for (auto& handle : processLists->highActorHandles) {
            const auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead() || !actor->Is3DLoaded()) {
                continue;
            }
            const auto distance = origin.GetDistance(actor->GetPosition());
            if (std::isfinite(distance) && distance <= argRadius && (actor->IsHostileToActor(player) || actor->IsInCombat())) {
                ++count;
            }
        }
        return count;
    }

    RE::Actor* PluginApi::nearbyActorNamed(std::string_view argName, float argRadius) {
        // 1. The player answers to "player" or to their own name.
        // 2. Otherwise every loaded actor of the high process list in the player's interior cell, or outdoors in the
        //    player's worldspace within argRadius, is compared by name; the living one nearest the player wins.
        const auto wanted = Text::folded(argName);
        if (!ActorCondition::onMainThread() || wanted.empty() || argName.size() > MAX_FIND_NAME_BYTES || !std::isfinite(argRadius) ||
            argRadius < 1.0f || argRadius > MAX_FIND_RADIUS || !LoadEpoch::isReady(LoadEpoch::ready())) {
            return nullptr;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        auto* playerCell = player ? player->GetParentCell() : nullptr;
        if (!player || !processLists || !playerCell) {
            return nullptr;
        }
        if (wanted == "player" || wanted == Text::folded(Text::from(player->GetDisplayFullName()))) {
            return player;
        }
        const bool interior = playerCell->IsInteriorCell();
        auto*      worldspace = interior ? nullptr : player->GetWorldspace();
        const auto origin = player->GetPosition();
        RE::Actor* best = nullptr;
        bool       bestDead = true;
        float      bestDistance = 0.0f;
        for (auto& handle : processLists->highActorHandles) {
            // The counted pointer keeps the actor alive while it is read.
            const auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || actor->IsDeleted() || actor->IsDisabled() || !actor->Is3DLoaded()) {
                continue;
            }
            auto* cell = actor->GetParentCell();
            const auto distance = origin.GetDistance(actor->GetPosition());
            const bool isNear = cell && (interior ? cell == playerCell
                                                  : !cell->IsInteriorCell() && actor->GetWorldspace() == worldspace && distance <= argRadius);
            if (!isNear || !std::isfinite(distance) || Text::folded(Text::from(actor->GetDisplayFullName())) != wanted) {
                continue;
            }
            const bool dead = actor->IsDead();
            if (!best || (bestDead && !dead) || (bestDead == dead && distance < bestDistance)) {
                best = actor.get();
                bestDead = dead;
                bestDistance = distance;
            }
        }
        return best;
    }

    bool PluginApi::inputCaptured() {
        // Each of these windows takes the keyboard while it is open.
        return ChatView::isVisible() || ConfirmationView::isVisible() || InteractView::isVisible() || MasterMenuView::isVisible() ||
            ConfigManagerView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() || BrowserView::isVisible() ||
            BackgroundLifeView::isVisible() || UtilitiesView::isVisible();
    }

    void PluginApi::onServerConnected() {
        sendModEvent(SERVER_CONNECTED_EVENT, "", 0.0f);
    }

    void PluginApi::onServerLost() {
        sendModEvent(SERVER_LOST_EVENT, "", 0.0f);
    }

    void PluginApi::onPlayerUpdate() {
        // Ends the open question on its timeout (-1), or as cancelled when a menu, a pause or a load took it away. A
        // PrismaUI dialog that never got the focus asks again once in the game's message box, Cancel first.
        std::uint64_t dialogToken = 0;
        std::uint64_t epoch = 0;
        int           answer = 0;
        const char*   reason = nullptr;
        bool          native = false;
        std::string   text;
        {
            std::lock_guard lock(mutex);
            if (!question) {
                return;
            }
            dialogToken = question->dialogToken;
            epoch = question->epoch;
            native = question->native;
            text = question->text;
            const auto kind = native ? ConfirmationView::Kind::ACTION : ConfirmationView::Kind::PLUGIN;
            if (!LoadEpoch::isReady(question->epoch)) {
                reason = "load";
            } else if (std::chrono::steady_clock::now() >= question->deadline) {
                answer = -1;
                reason = "timeout";
            } else if (!ConfirmationView::isAnswerable(dialogToken, kind)) {
                reason = "interrupted";
            }
        }
        if (!reason) {
            return;
        }
        if (!native && std::string_view(reason) == "interrupted" && ConfirmationView::closedWithoutFocus()) {
            std::uint64_t nativeToken = 0;
            {
                std::lock_guard lock(mutex);
                nativeToken = nextDialogToken++;
            }
            if (ConfirmationView::openNativeAction(nativeToken, epoch, text, &PluginApi::onQuestionAnswered)) {
                std::lock_guard lock(mutex);
                if (question && question->dialogToken == dialogToken) {
                    question->dialogToken = nativeToken;
                    question->native = true;
                    spdlog::info("chim_api_confirm_native_fallback token={} reason=focus_never_granted", question->token);
                    return;
                }
            }
        }
        ConfirmationView::close(dialogToken, native ? ConfirmationView::Kind::ACTION : ConfirmationView::Kind::PLUGIN);
        finishQuestion(dialogToken, answer, reason);
    }

    void PluginApi::onGameEnding() {
        // Asks of the old game stop waiting for the model; their scripts hear a withdrawn answer.
        ChimCppApi::get().cancelAsks();
        // The scripts that asked belong to the old game, so nothing is sent; ConfirmationView closes its own dialog.
        std::lock_guard lock(mutex);
        if (question) {
            spdlog::info("chim_api_confirm_dropped token={} reason=load", question->token);
            question.reset();
        }
    }

    bool PluginApi::askAction(std::uint32_t argNpc, const std::string& argText, std::chrono::seconds argTimeout, std::function<void(int)> argDone) {
        return openQuestion(argNpc, argText, "action", argTimeout, std::move(argDone));
    }

    bool PluginApi::openQuestion(std::uint32_t argNpc, const std::string& argText, const std::string& argToken, std::chrono::seconds argTimeout,
        std::function<void(int)> argDone) {
        // One question at a time; ConfirmationView refuses while any other dialog or menu owns the screen.
        const auto epoch = LoadEpoch::ready();
        if (!LoadEpoch::isReady(epoch)) {
            return false;
        }
        std::uint64_t dialogToken = 0;
        {
            std::lock_guard lock(mutex);
            if (question) {
                spdlog::info("chim_api_confirm_refused token={} reason=question_open", argToken);
                return false;
            }
            dialogToken = nextDialogToken++;
        }
        if (!ConfirmationView::openPlugin(dialogToken, epoch, argText, &PluginApi::onQuestionAnswered)) {
            spdlog::info("chim_api_confirm_refused token={} reason=view_unavailable", argToken);
            return false;
        }
        std::lock_guard lock(mutex);
        question = Question{dialogToken, epoch, argToken, argNpc, std::chrono::steady_clock::now() + argTimeout, std::move(argDone), argText};
        spdlog::info("chim_api_confirm_shown token={} npc={:08X}", argToken, argNpc);
        return true;
    }

    void PluginApi::finishQuestion(std::uint64_t argDialogToken, int argAnswer, const char* argReason) {
        // Only the open question's own token ends it, so a late answer of an older one changes nothing.
        Question ended;
        {
            std::lock_guard lock(mutex);
            if (!question || question->dialogToken != argDialogToken) {
                return;
            }
            ended = std::move(*question);
            question.reset();
        }
        spdlog::info("chim_api_confirm_answered token={} answer={} reason={}", ended.token, argAnswer, argReason);
        if (ended.done) {
            ended.done(argAnswer);
            return;
        }
        sendModEvent(CONFIRMED_EVENT, ended.token, static_cast<float>(argAnswer), ended.npc);
    }

    void PluginApi::onQuestionAnswered(std::uint64_t argDialogToken, std::uint64_t, bool argAccepted) {
        get().finishQuestion(argDialogToken, argAccepted ? 1 : 0, "answered");
    }

    bool PluginApi::postActorState(std::uint32_t argActorId, const std::string& argKey, const std::string& argText, std::int32_t argTtlSeconds,
        bool argAllActors) {
        // Tied to the ready load and its session, like every other game post.
        const auto epoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(epoch);
        if (!session) {
            return false;
        }
        nlohmann::json body = {{"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}, {"key", argKey},
            {"text", argText}, {"ttl_seconds", argTtlSeconds}};
        if (argAllActors) {
            body["all"] = true;
        } else {
            body["rid"] = ReferenceResolver::toRid(argActorId);
        }
        return ApiClient::get().post(ACTOR_STATE_PATH, std::move(body), [argKey](const ApiResponse& argResponse) {
            if (!argResponse.withdrawn && argResponse.status != 200) {
                spdlog::warn("actor_state_failed key={} status={} error={}", argKey, argResponse.status, argResponse.error);
            }
        }, epoch);
    }

    std::int32_t PluginApi::getApiVersion(RE::StaticFunctionTag*) {
        return API_VERSION;
    }

    std::int32_t PluginApi::getApiLevel(RE::StaticFunctionTag*) {
        return API_LEVEL;
    }

    bool PluginApi::beginOverride(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argKey, std::string argValue, std::string argScopeId) {
        // The scope id keeps its case: it is the plugin's own name.
        if (!argNpc || argNpc->IsPlayerRef()) {
            spdlog::warn("npc_override_refused source=papyrus reason=actor");
            return false;
        }
        return NpcOverrides::get().begin(argNpc->GetFormID(), Text::folded(argKey), Text::folded(argValue), argScopeId, NpcOverrides::Source::Papyrus);
    }

    bool PluginApi::endOverride(RE::StaticFunctionTag*, std::string argScopeId) {
        return NpcOverrides::get().end(argScopeId, NpcOverrides::Source::Papyrus);
    }

    bool PluginApi::releaseActor(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argScopeId) {
        return NpcControl::get().release(argNpc, argScopeId);
    }

    bool PluginApi::resumeActor(RE::StaticFunctionTag*, std::string argScopeId) {
        return NpcControl::get().resume(argScopeId);
    }

    bool PluginApi::confirm(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argText, std::string argToken) {
        return get().confirmQuestion(argNpc, std::move(argText), std::move(argToken), {});
    }

    bool PluginApi::confirmQuestion(RE::Actor* argNpc, std::string argText, std::string argToken, std::function<void(int)> argDone) {
        // Off the game thread the question is opened by a game task: True then means "asked", and a refusal arrives
        // as CHIM_Confirmed (or argDone) with 0, which plugins already treat as cancelled.
        const auto characters = characterCount(argText);
        if (!argNpc || characters == 0 || characters > MAX_CONFIRM_TEXT_CHARACTERS || argToken.size() > MAX_CONFIRM_TOKEN_BYTES) {
            spdlog::warn("chim_api_confirm_refused reason=arguments characters={} token_bytes={}", characters, argToken.size());
            return false;
        }
        const auto npc = argNpc->GetFormID();
        if (ActorCondition::onMainThread()) {
            return openQuestion(npc, argText, argToken, CONFIRM_TIMEOUT, std::move(argDone));
        }
        GameTask::add(SKSE::GetTaskInterface(), [this, npc, text = std::move(argText), token = std::move(argToken), done = std::move(argDone)]() mutable {
            const bool answered = static_cast<bool>(done);
            auto       refused = done;
            if (openQuestion(npc, text, token, CONFIRM_TIMEOUT, std::move(done))) {
                return;
            }
            if (answered) {
                refused(0);
            } else {
                sendModEvent(CONFIRMED_EVENT, token, 0.0f, npc);
            }
        });
        return true;
    }

    std::int32_t PluginApi::getPluginStatus(RE::StaticFunctionTag*, std::string argId) {
        return PluginSync::get().statusCode(Text::folded(argId));
    }

    std::string PluginApi::getPluginVersion(RE::StaticFunctionTag*, std::string argId) {
        return PluginSync::get().version(Text::folded(argId));
    }

    bool PluginApi::isPluginEnabled(RE::StaticFunctionTag*, std::string argId, std::string argMinVersion) {
        // Code 2 is enabled; "" accepts any version.
        constexpr int ENABLED = 2;
        const auto id = Text::folded(argId);
        auto& sync = PluginSync::get();
        return sync.statusCode(id) == ENABLED && (argMinVersion.empty() || versionAtLeast(sync.version(id), argMinVersion));
    }

    std::string PluginApi::getPluginSetting(RE::StaticFunctionTag*, std::string argId, std::string argKey) {
        // Strings as they are; booleans, numbers and anything else as JSON text.
        const auto value = PluginSync::get().setting(Text::folded(argId), Text::folded(argKey));
        if (!value || value->is_null()) {
            return {};
        }
        return value->is_string() ? value->get<std::string>() : value->dump();
    }

    std::int32_t PluginApi::getPluginSettingInt(RE::StaticFunctionTag*, std::string argId, std::string argKey, std::int32_t argDefault) {
        // The same typed rules as GetSettingInt, read from the status cache GetPluginSetting reads.
        return intValue(PluginSync::get().setting(Text::folded(argId), Text::folded(argKey)), argDefault);
    }

    float PluginApi::getPluginSettingFloat(RE::StaticFunctionTag*, std::string argId, std::string argKey, float argDefault) {
        return floatValue(PluginSync::get().setting(Text::folded(argId), Text::folded(argKey)), argDefault);
    }

    bool PluginApi::getPluginSettingBool(RE::StaticFunctionTag*, std::string argId, std::string argKey, bool argDefault) {
        return boolValue(PluginSync::get().setting(Text::folded(argId), Text::folded(argKey)), argDefault);
    }

    bool PluginApi::setActorState(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argKey, std::string argText, std::int32_t argTtlSeconds) {
        // ttlSeconds 1 to 3600 is a timed fact; 0 keeps it until ClearActorState, and the server keeps it for the whole
        // playthrough, across loads. The local map only bounds how many facts one load sets.
        const auto key = Text::folded(argKey);
        const auto characters = characterCount(argText);
        if (!argNpc || !isActorStateKey(key) || characters == 0 || characters > MAX_ACTOR_STATE_TEXT_CHARACTERS || argTtlSeconds < 0 ||
            argTtlSeconds > MAX_ACTOR_STATE_TTL_SECONDS) {
            spdlog::warn("actor_state_refused key={} characters={} ttl_seconds={}", key.substr(0, 100), characters, argTtlSeconds);
            return false;
        }
        const auto actorId = argNpc->GetFormID();
        auto&      self = get();
        {
            std::lock_guard lock(self.mutex);
            const auto now = std::chrono::steady_clock::now();
            std::erase_if(self.actorStates, [now](const auto& argEntry) {
                return !LoadEpoch::isReady(argEntry.second.first) || argEntry.second.second <= now;
            });
            if (self.actorStates.size() >= MAX_ACTOR_STATES && !self.actorStates.contains({actorId, key})) {
                spdlog::warn("actor_state_refused key={} reason=full", key);
                return false;
            }
        }
        if (!self.postActorState(actorId, key, argText, argTtlSeconds)) {
            spdlog::info("actor_state_refused key={} reason=not_queued", key);
            return false;
        }
        const auto expiry = argTtlSeconds == 0 ? std::chrono::steady_clock::time_point::max()
                                               : std::chrono::steady_clock::now() + std::chrono::seconds(argTtlSeconds);
        std::lock_guard lock(self.mutex);
        self.actorStates[{actorId, key}] = {LoadEpoch::ready(), expiry};
        return true;
    }

    bool PluginApi::clearActorState(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argKey) {
        // The removal is always posted: a fact kept until cleared may come from an earlier load, which this load's map
        // never saw. True when the removal was queued.
        const auto key = Text::folded(argKey);
        if (!argNpc || !isActorStateKey(key)) {
            spdlog::warn("actor_state_clear_refused key={}", key.substr(0, 100));
            return false;
        }
        const auto actorId = argNpc->GetFormID();
        auto&      self = get();
        {
            std::lock_guard lock(self.mutex);
            self.actorStates.erase({actorId, key});
        }
        if (!self.postActorState(actorId, key, "", 0)) {
            spdlog::info("actor_state_clear_refused key={} reason=not_queued", key);
            return false;
        }
        return true;
    }

    bool PluginApi::clearActorStateForAll(RE::StaticFunctionTag*, std::string argKey) {
        // Removes argKey from every actor of the playthrough, timed and kept facts alike, so a load script can start
        // from nothing and publish what the loaded save says. True when the removal was queued.
        const auto key = Text::folded(argKey);
        if (!isActorStateKey(key)) {
            spdlog::warn("actor_state_clear_all_refused key={}", key.substr(0, 100));
            return false;
        }
        auto& self = get();
        {
            std::lock_guard lock(self.mutex);
            std::erase_if(self.actorStates, [&key](const auto& argEntry) {
                return argEntry.first.second == key;
            });
        }
        if (!self.postActorState(0, key, "", 0, true)) {
            spdlog::info("actor_state_clear_all_refused key={} reason=not_queued", key);
            return false;
        }
        spdlog::info("actor_state_clear_all key={}", key);
        return true;
    }

    bool PluginApi::completeRequest(RE::StaticFunctionTag*, std::string argRequestId, std::string argStatus, std::string argDetail) {
        return PluginActions::get().complete(argRequestId, Text::folded(argStatus), argDetail);
    }

    std::int32_t PluginApi::getHostilesNearPlayer(RE::StaticFunctionTag*, float argRadius) {
        // Registered for the game thread, where the process list may be read.
        return hostilesNearPlayer(argRadius);
    }

    RE::Actor* PluginApi::findNearbyActor(RE::StaticFunctionTag*, std::string argName, float argRadius) {
        // Registered for the game thread, where the process list may be read.
        auto* actor = nearbyActorNamed(argName, argRadius);
        spdlog::info("chim_api_find_nearby_actor name={} radius={} found={:08X}", Text::limit(argName, 64), argRadius,
            actor ? actor->GetFormID() : 0);
        return actor;
    }

    bool PluginApi::isInputCaptured(RE::StaticFunctionTag*) {
        // Registered for the game thread, where the views change their state.
        return inputCaptured();
    }

    std::string PluginApi::getArgString(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName) {
        // Pure text parsing, so any Papyrus thread may call it. Only a JSON string is returned.
        const auto value = argsValue(argArgsJson, argName, false);
        return value && value->is_string() ? value->get<std::string>() : std::string();
    }

    std::string PluginApi::getSettingString(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, std::string argDefault) {
        // A setting of another type reads as the default.
        const auto value = argsValue(argArgsJson, argName, true);
        return value && value->is_string() ? value->get<std::string>() : argDefault;
    }

    std::int32_t PluginApi::getSettingInt(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, std::int32_t argDefault) {
        return intValue(argsValue(argArgsJson, argName, true), argDefault);
    }

    float PluginApi::getSettingFloat(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, float argDefault) {
        return floatValue(argsValue(argArgsJson, argName, true), argDefault);
    }

    bool PluginApi::getSettingBool(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, bool argDefault) {
        return boolValue(argsValue(argArgsJson, argName, true), argDefault);
    }

    std::int32_t PluginApi::getArgInt(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, std::int32_t argDefault) {
        return intValue(argsValue(argArgsJson, argName, false), argDefault);
    }

    float PluginApi::getArgFloat(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, float argDefault) {
        return floatValue(argsValue(argArgsJson, argName, false), argDefault);
    }

    bool PluginApi::getArgBool(RE::StaticFunctionTag*, std::string argArgsJson, std::string argName, bool argDefault) {
        return boolValue(argsValue(argArgsJson, argName, false), argDefault);
    }

    std::string PluginApi::papyrusJsonText(const std::string& argJson) {
        // Text that is not JSON is passed on unchanged, so the shared checks refuse and log it.
        if (argJson.empty()) {
            return argJson;
        }
        const auto parsed = Papyrus::parsePapyrusJson(argJson);
        return parsed.is_discarded() ? argJson : parsed.dump();
    }

    bool PluginApi::callRoute(RE::StaticFunctionTag*, std::string argPluginId, std::string argMethod, std::string argPath, std::string argQueryJson,
        std::string argBodyJson, std::string argToken) {
        // Papyrus may hand back any string in another case, so the id and path are lowered and the method raised; the
        // shared checks of ChimCppApi::sendRoute do the rest. The answer is the mod event, with the body as JSON text.
        if (argToken.size() > MAX_ANSWER_TOKEN_BYTES) {
            spdlog::warn("chim_api_route_refused reason=token bytes={}", argToken.size());
            return false;
        }
        auto id = Text::folded(argPluginId);
        std::ranges::transform(argMethod, argMethod.begin(), [](unsigned char argChar) { return static_cast<char>(std::toupper(argChar)); });
        std::ranges::transform(argPath, argPath.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
        auto done = [token = argToken, id](int argHttpStatus, int argRouteStatus, const std::string& argBodyJson) {
            const nlohmann::json event = {{"token", token}, {"plugin_id", id}, {"http_status", argHttpStatus}, {"route_status", argRouteStatus},
                {"body", argBodyJson}};
            sendModEvent(ROUTE_ANSWERED_EVENT, answerEventText(event, "body"), static_cast<float>(argRouteStatus));
        };
        return ChimCppApi::get().sendRoute(id, argMethod, argPath, papyrusJsonText(argQueryJson), papyrusJsonText(argBodyJson), std::move(done),
            "CallRoute");
    }

    bool PluginApi::ask(RE::StaticFunctionTag*, std::string argPluginId, std::string argAskName, std::string argArgsJson, std::string argToken) {
        // The answer's fields are flat strings, so GetArgString reads each of them from the event's strArg.
        if (argToken.size() > MAX_ANSWER_TOKEN_BYTES) {
            spdlog::warn("chim_api_ask_refused reason=token bytes={}", argToken.size());
            return false;
        }
        auto id = Text::folded(argPluginId);
        auto askName = Text::folded(argAskName);
        auto done = [token = argToken, id, askName](int argHttpStatus, int argStatus, const std::string& argBodyJson) {
            const auto body = nlohmann::json::parse(argBodyJson, nullptr, false);
            const auto field = [&body](const char* argName) {
                const auto value = body.is_object() ? body.value(argName, nlohmann::json()) : nlohmann::json();
                return value.is_string() ? value.get<std::string>() : std::string();
            };
            const nlohmann::json event = {{"token", token}, {"plugin_id", id}, {"ask", askName}, {"http_status", argHttpStatus}, {"status", argStatus},
                {"kind", field("kind")}, {"choice", field("choice")}, {"source", field("source")}, {"error", field("error")}, {"text", field("text")}};
            sendModEvent(ASK_ANSWERED_EVENT, answerEventText(event, "text"), static_cast<float>(argStatus));
        };
        return ChimCppApi::get().sendAsk(id, askName, papyrusJsonText(argArgsJson), std::move(done), "Ask");
    }
}
