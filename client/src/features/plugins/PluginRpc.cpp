// PluginRpc implementation. Every method runs on the game thread (RpcDispatcher::Thread::Game), which drops a
// call that arrives while no game is loaded or after another load began; each push also names its load, and one for
// another load is answered not_in_game, so a push never reaches the wrong save.

#include "features/plugins/PluginRpc.h"

#include "core/Text.h"
#include "core/Uuid.h"
#include "features/bgl/BglLetterNotes.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/plugins/ChimCppApi.h"
#include "features/plugins/PluginActions.h"
#include "features/plugins/PluginApi.h"
#include "features/plugins/PluginTurns.h"
#include "features/plugins/NpcOverrides.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/RpcDispatcher.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/Papyrus.h"
#include "ui/ChatView.h"

#include <algorithm>
#include <cmath>
#include <regex>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NOTIFY_CHARACTERS = 160;
        constexpr std::size_t MAX_MOD_EVENT_JSON_BYTES = 4096;
        constexpr std::size_t MAX_SAY_CHARACTERS = 500;
        // The server's letter limits: a one-line title of 1-120 characters and a body of 1-4,000.
        constexpr std::size_t MAX_LETTER_TITLE_CHARACTERS = 120;
        constexpr std::size_t MAX_LETTER_BODY_CHARACTERS = 4000;
        // A letter handed over by its writer needs the writer this close to the player, in game units.
        constexpr float LETTER_HAND_DISTANCE = 1024.0f;

        using PushHandler = RpcOutcome (*)(const nlohmann::json& argParams, const PluginRpc::Push& argPush);

        // Number of UTF-8 characters in argText (continuation bytes are not counted).
        std::size_t characterCount(const std::string& argText) {
            return static_cast<std::size_t>(std::count_if(argText.begin(), argText.end(), [](char argByte) {
                return (static_cast<unsigned char>(argByte) & 0xC0) != 0x80;
            }));
        }

        // The accepted answer every well-formed push gets at once.
        RpcOutcome accepted() {
            return RpcOutcome::success({{"accepted", true}});
        }

        // Checks the fields every push shares, then runs argHandler. A push for another load is not_in_game.
        RpcOutcome guarded(const nlohmann::json& argParams, PushHandler argHandler) {
            static const std::regex PLUGIN_ID(R"(^[a-z][a-z0-9]*(-[a-z0-9]+)*$)");
            const auto text = [&argParams](const char* argName) {
                const auto value = argParams.value(argName, nlohmann::json());
                return value.is_string() ? value.get<std::string>() : std::string();
            };
            PluginRpc::Push push;
            const auto playthroughId = text("playthrough_id");
            const auto sessionId = text("session_id");
            push.pluginId = text("plugin_id");
            push.requestId = text("request_id");
            if (!Uuid::isValid(playthroughId) || !Uuid::isValid(sessionId) || !Uuid::isValid(push.requestId) || push.pluginId.size() > 64 ||
                !std::regex_match(push.pluginId, PLUGIN_ID)) {
                return RpcOutcome::failure("bad_params", "playthrough_id, session_id, plugin_id and request_id are required.");
            }
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            if (!session || session->playthroughId != playthroughId || session->sessionId != sessionId) {
                spdlog::info("plugin_push_dropped plugin={} request_id={} reason=not_in_game", push.pluginId, push.requestId);
                return RpcOutcome::failure("not_in_game", "The push names a load the game no longer plays.");
            }
            push.session = *session;
            return argHandler(argParams, push);
        }

        // plugin.notify {text, chat}: one HUD line; chat true also adds it to CHIM's chat as a system line.
        RpcOutcome notify(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            const auto text = argParams.value("text", nlohmann::json());
            const auto chat = argParams.value("chat", nlohmann::json(false));
            if (!text.is_string() || text.get_ref<const std::string&>().empty() ||
                characterCount(text.get_ref<const std::string&>()) > MAX_NOTIFY_CHARACTERS || !chat.is_boolean()) {
                return RpcOutcome::failure("bad_params", "text (1-160 characters) and an optional boolean chat are required.");
            }
            const auto& line = text.get_ref<const std::string&>();
            RE::SendHUDMessage::ShowHUDMessage(line.c_str(), nullptr, false);
            if (chat.get<bool>()) {
                ChatView::addLine({}, line, "system");
            }
            spdlog::info("plugin_notify plugin={} request_id={} chat={} text=\"{}\"", argPush.pluginId, argPush.requestId, chat.get<bool>(),
                line);
            return accepted();
        }

        // plugin.director {moment_id, roster, expires_in_seconds}: kept until the floor is free (PluginTurns).
        RpcOutcome director(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            return PluginTurns::get().acceptDirector(argParams, argPush);
        }

        // plugin.letter {from, recipient: {player: true}, title, body, delivery}: a readable note named title, as a
        // Background Life letter. "courier" gives it to the vanilla courier; "hand" puts it in the player's inventory
        // when from.actor is loaded near the player, else it goes by courier too. chim expects no receipt.
        RpcOutcome letter(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            const auto title = argParams.value("title", nlohmann::json());
            const auto body = argParams.value("body", nlohmann::json());
            const auto delivery = argParams.value("delivery", nlohmann::json("courier"));
            const auto recipient = argParams.value("recipient", nlohmann::json());
            const auto from = argParams.value("from", nlohmann::json::object());
            const auto titleCharacters = title.is_string() ? characterCount(title.get_ref<const std::string&>()) : 0;
            const auto bodyCharacters = body.is_string() ? characterCount(body.get_ref<const std::string&>()) : 0;
            if (titleCharacters == 0 || titleCharacters > MAX_LETTER_TITLE_CHARACTERS || title.get_ref<const std::string&>().find_first_of("\r\n") != std::string::npos ||
                Text::folded(title.get<std::string>()).empty() || bodyCharacters == 0 || bodyCharacters > MAX_LETTER_BODY_CHARACTERS ||
                (delivery != "courier" && delivery != "hand") || !recipient.is_object() || recipient.value("player", nlohmann::json(false)) != true ||
                !from.is_object()) {
                return RpcOutcome::failure("bad_params", "title (one line, 1-120 characters), body (1-4,000), recipient.player and delivery courier or hand are required.");
            }
            const auto& titleText = title.get_ref<const std::string&>();
            // The letter's book form stays a constant of this game client (BglLetterNotes::NOTE_BOOK in Skyrim.esm), not a
            // server value: each game's client knows its own note form, so the push stays game-neutral.
            auto*       note = RE::TESDataHandler::GetSingleton() ?
                RE::TESDataHandler::GetSingleton()->LookupForm<RE::TESObjectBOOK>(BglLetterNotes::NOTE_BOOK, "Skyrim.esm") : nullptr;
            // The note shows the text stored under its title, so the text is stored before the note exists.
            if (!note || !BglLetterNotes::storeText(titleText, body.get<std::string>())) {
                return RpcOutcome::failure("storage_failed", "The letter could not be stored.");
            }
            const auto fromName = from.value("name", nlohmann::json(""));
            auto*      writer = delivery == "hand" ? PluginRpc::actorOf(from.value("actor", nlohmann::json())) : nullptr;
            auto*      player = RE::PlayerCharacter::GetSingleton();
            const bool isNear = writer && player && !writer->IsPlayerRef() && !writer->IsDead() && writer->Is3DLoaded() &&
                writer->GetParentCell() == player->GetParentCell() &&
                writer->GetPosition().GetSquaredDistance(player->GetPosition()) <= LETTER_HAND_DISTANCE * LETTER_HAND_DISTANCE;
            if (isNear && Papyrus::questAssetGive(note, 1, titleText)) {
                const auto name = fromName.is_string() && !fromName.get_ref<const std::string&>().empty() ?
                    Text::limit(fromName.get<std::string>(), 80) : Text::from(writer->GetDisplayFullName());
                RE::SendHUDMessage::ShowHUDMessage((name + " handed you a letter.").c_str(), nullptr, false);
                spdlog::info("plugin_letter plugin={} request_id={} delivery=hand", argPush.pluginId, argPush.requestId);
                return accepted();
            }
            if (!Papyrus::letterNoteToCourier(note, titleText, "plugin-letter-" + argPush.requestId)) {
                return RpcOutcome::failure("not_delivered", "The courier could not take the letter.");
            }
            spdlog::info("plugin_letter plugin={} request_id={} delivery=courier asked={}", argPush.pluginId, argPush.requestId,
                delivery.get<std::string>());
            return accepted();
        }

        // plugin.turn {turn_id, length, speaker: {actor, character_id} or {narrator: true}, as_player, and for a full turn line
        // and rechat}: kept until the floor is free.
        RpcOutcome turn(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            return PluginTurns::get().accept(argParams, argPush);
        }

        // plugin.mod_event {event, str_arg, num_arg}: sends event, which must be CHIM_Plugin_<snake id>_<name> of this plugin.
        // <name> SettingsChanged is chim's own (PluginSync), so a plugin cannot fake a settings change.
        RpcOutcome modEvent(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            static const std::regex NAME(R"(^[A-Za-z0-9_]{1,64}$)");
            auto snake = argPush.pluginId;
            std::replace(snake.begin(), snake.end(), '-', '_');
            const auto prefix = "CHIM_Plugin_" + snake + "_";
            const auto event = argParams.value("event", nlohmann::json());
            const auto text = argParams.value("str_arg", nlohmann::json(""));
            const auto number = argParams.value("num_arg", nlohmann::json(0.0));
            if (!event.is_string() || !event.get_ref<const std::string&>().starts_with(prefix) ||
                !std::regex_match(event.get_ref<const std::string&>().substr(prefix.size()), NAME) ||
                event.get_ref<const std::string&>().substr(prefix.size()) == PluginApi::SETTINGS_CHANGED_NAME || !text.is_string() ||
                text.get_ref<const std::string&>().size() > MAX_MOD_EVENT_JSON_BYTES || !number.is_number() || !std::isfinite(number.get<double>())) {
                return RpcOutcome::failure("bad_params",
                    "event CHIM_Plugin_<snake id>_<name> (not SettingsChanged), str_arg up to 4 KiB and a finite num_arg are required.");
            }
            PluginApi::sendModEvent(event.get<std::string>(), text.get<std::string>(), static_cast<float>(number.get<double>()));
            // SKSE plugins of this CHIM plugin hear it through ChimApiV1 too, by the name without the prefix.
            ChimCppApi::get().deliver(argPush.pluginId, ChimApi::PushKind::MOD_EVENT, event.get_ref<const std::string&>().substr(prefix.size()),
                nlohmann::json{{"str_arg", text}, {"num_arg", number}}.dump());
            spdlog::info("plugin_mod_event plugin={} request_id={} event={} bytes={}", argPush.pluginId, argPush.requestId,
                event.get_ref<const std::string&>(), text.get_ref<const std::string&>().size());
            return accepted();
        }

        // plugin.core_event {event, str_arg, num_arg, plugin_ids, sender}: one of chim's own happenings for
        // the plugins that list it in "game_events". The fixed mod event goes to Papyrus once, from the NPC when it is
        // loaded, and to the C++ listeners of each named plugin as a MOD_EVENT push with the full event name.
        RpcOutcome coreEvent(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            static const std::regex PLUGIN_ID(R"(^[a-z][a-z0-9]*(-[a-z0-9]+)*$)");
            const auto event = argParams.value("event", nlohmann::json());
            const auto text = argParams.value("str_arg", nlohmann::json(""));
            const auto number = argParams.value("num_arg", nlohmann::json(0.0));
            const auto pluginIds = argParams.value("plugin_ids", nlohmann::json());
            const bool known = event.is_string() && (event == PluginApi::MEMORY_ADDED_EVENT || event == PluginApi::DIARY_WRITTEN_EVENT ||
                                                     event == PluginApi::PLAN_FINISHED_EVENT);
            const bool idsValid = pluginIds.is_array() && pluginIds.size() <= ChimCppApi::MAX_LISTENERS &&
                std::all_of(pluginIds.begin(), pluginIds.end(), [](const nlohmann::json& argId) {
                    return argId.is_string() && argId.get_ref<const std::string&>().size() <= 64 && std::regex_match(argId.get_ref<const std::string&>(), PLUGIN_ID);
                });
            if (!known || !text.is_string() || text.get_ref<const std::string&>().size() > MAX_MOD_EVENT_JSON_BYTES || !number.is_number() ||
                !std::isfinite(number.get<double>()) || !idsValid) {
                return RpcOutcome::failure("bad_params", "a core event name, str_arg up to 4 KiB, a finite num_arg and plugin_ids are required.");
            }
            const auto* sender = PluginRpc::actorOf(argParams.value("sender", nlohmann::json()));
            PluginApi::sendModEvent(event.get<std::string>(), text.get<std::string>(), static_cast<float>(number.get<double>()), sender ? sender->GetFormID() : 0);
            const auto json = nlohmann::json{{"str_arg", text}, {"num_arg", number}}.dump();
            for (const auto& id : pluginIds) {
                ChimCppApi::get().deliver(id.get<std::string>(), ChimApi::PushKind::MOD_EVENT, event.get_ref<const std::string&>(), json);
            }
            spdlog::info("plugin_core_event request_id={} event={} plugins={} bytes={} sender={}", argPush.requestId, event.get_ref<const std::string&>(),
                pluginIds.size(), text.get_ref<const std::string&>().size(), sender ? "npc" : "none");
            return accepted();
        }

        // plugin.override {op: "begin", scope_id, actor, character_id, key, value} or {op: "end", scope_id}.
        RpcOutcome scopedOverride(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            const auto op = argParams.value("op", nlohmann::json());
            const auto scope = argParams.value("scope_id", nlohmann::json());
            if (!op.is_string() || !scope.is_string()) {
                return RpcOutcome::failure("bad_params", "op and scope_id are required.");
            }
            if (op == "end") {
                NpcOverrides::get().end(scope.get<std::string>(), NpcOverrides::Source::Server);
                return accepted();
            }
            const auto key = argParams.value("key", nlohmann::json());
            const auto value = argParams.value("value", nlohmann::json());
            if (op != "begin" || !key.is_string() || !value.is_string()) {
                return RpcOutcome::failure("bad_params", "op must be begin or end; begin needs key and value as strings.");
            }
            auto* actor = PluginRpc::actorOf(argParams.value("actor", nlohmann::json()));
            if (!actor || actor->IsPlayerRef()) {
                return RpcOutcome::failure("actor_not_found", "actor must name a loaded NPC.");
            }
            if (!NpcOverrides::get().begin(actor->GetFormID(), key.get<std::string>(), value.get<std::string>(), scope.get<std::string>(),
                    NpcOverrides::Source::Server)) {
                return RpcOutcome::failure("bad_params", "The override was refused; see the plugin log.");
            }
            spdlog::info("plugin_override_pushed plugin={} request_id={} scope_id={}", argPush.pluginId, argPush.requestId,
                scope.get_ref<const std::string&>());
            return accepted();
        }

        // plugin.say {speaker: {actor, character_id} or {narrator: true}, text, audio_file}: queues one fixed line on the speech
        // queue, as a dialogue result's line. audio_file is a file name under the server's audio cache; "" shows text only.
        RpcOutcome say(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            static const std::regex AUDIO_FILE(R"(^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,127}$)");
            const auto text = argParams.value("text", nlohmann::json());
            const auto audio = argParams.value("audio_file", nlohmann::json(""));
            if (!text.is_string() || text.get_ref<const std::string&>().empty() || characterCount(text.get_ref<const std::string&>()) > MAX_SAY_CHARACTERS ||
                !audio.is_string() || (!audio.get_ref<const std::string&>().empty() &&
                    (!std::regex_match(audio.get_ref<const std::string&>(), AUDIO_FILE) || audio.get_ref<const std::string&>().find("..") != std::string::npos))) {
                return RpcOutcome::failure("bad_params", "text (1-500 characters) and audio_file (a cache file name or \"\") are required.");
            }
            const auto speakerField = argParams.value("speaker", nlohmann::json());
            SpeechLine line;
            if (speakerField.is_object() && speakerField.value("narrator", nlohmann::json(false)) == true) {
                line.speakerId = SpeechLine::NARRATOR_ID;
            } else {
                auto* speaker = PluginRpc::actorOf(speakerField.is_object() ? speakerField.value("actor", nlohmann::json()) : nlohmann::json());
                if (!speaker || speaker->IsPlayerRef()) {
                    return RpcOutcome::failure("actor_not_found", "speaker.actor must name a loaded NPC, or speaker.narrator be true.");
                }
                line.speakerId = speaker->GetFormID();
            }
            line.text = text.get<std::string>();
            line.audioPath = audio.get<std::string>();
            line.utteranceId = "plugin-" + argPush.requestId;
            line.originEpoch = argPush.session.localEpoch;
            // The speaker reports a full queue and logs a refusal; a skipped line (muted, busy mouth, gone) is logged there.
            if (!SpeakerManager::get().say(std::move(line))) {
                return RpcOutcome::failure("busy", "The speech queue did not take the line.");
            }
            spdlog::info("plugin_say plugin={} request_id={} speaker={} audio={}", argPush.pluginId, argPush.requestId,
                speakerField.dump().substr(0, 120), !audio.get_ref<const std::string&>().empty());
            return accepted();
        }

        // plugin.interrupt {target: {all: true}, {narrator: true} or {actor, character_id}}: stops the target's speech and
        // drops its waiting lines.
        RpcOutcome interrupt(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            const auto target = argParams.value("target", nlohmann::json());
            if (!target.is_object()) {
                return RpcOutcome::failure("bad_params", "target is required.");
            }
            if (target.value("all", nlohmann::json(false)) == true) {
                SpeakerManager::get().stopAll();
            } else if (target.value("narrator", nlohmann::json(false)) == true) {
                // A narrator reply still being prepared counts as waiting narration, so it is cancelled with the lines.
                NarratorDialogue::cancel(argPush.session, "plugin_interrupt");
                SpeakerManager::get().stopSpeaker(SpeechLine::NARRATOR_ID);
            } else {
                auto* actor = PluginRpc::actorOf(target.value("actor", nlohmann::json()));
                if (!actor || actor->IsPlayerRef()) {
                    return RpcOutcome::failure("actor_not_found", "target.actor must name a loaded NPC.");
                }
                SpeakerManager::get().stopSpeaker(actor->GetFormID());
            }
            spdlog::info("plugin_interrupt plugin={} request_id={} target={}", argPush.pluginId, argPush.requestId, target.dump().substr(0, 120));
            return accepted();
        }

        // plugin.action: checked and run by PluginActions.
        RpcOutcome action(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
            return PluginActions::get().dispatch(argParams, argPush);
        }

        // Registers argHandler for argMethod behind the shared checks.
        template <PushHandler HANDLER>
        void add(const char* argMethod) {
            RpcDispatcher::get().add(argMethod, RpcDispatcher::Thread::Game, [](const nlohmann::json& argParams) {
                return guarded(argParams, HANDLER);
            });
        }
    }

    RE::Actor* PluginRpc::actorOf(const nlohmann::json& argReference) {
        // The server sends the actor's plugin and local refid; a runtime actor has plugin "" and its full rid.
        if (!argReference.is_object()) {
            return nullptr;
        }
        const auto plugin = argReference.value("plugin", nlohmann::json());
        const auto refid = argReference.value("refid", nlohmann::json());
        if (!plugin.is_string() || !refid.is_string()) {
            return nullptr;
        }
        const auto formId = ReferenceResolver::parseRid(refid.get_ref<const std::string&>());
        if (!formId) {
            return nullptr;
        }
        if (plugin.get_ref<const std::string&>().empty()) {
            return ReferenceResolver::isRuntimeForm(*formId) ? ReferenceResolver::findActor(*formId) : nullptr;
        }
        return ReferenceResolver::findActor(plugin.get_ref<const std::string&>(), *formId);
    }

    void PluginRpc::install() {
        // Each push reads or changes the game, so each runs on the game thread.
        add<notify>(NOTIFY_METHOD);
        add<turn>(TURN_METHOD);
        add<modEvent>(MOD_EVENT_METHOD);
        add<scopedOverride>(OVERRIDE_METHOD);
        add<action>(ACTION_METHOD);
        add<say>(SAY_METHOD);
        add<interrupt>(INTERRUPT_METHOD);
        add<director>(DIRECTOR_METHOD);
        add<letter>(LETTER_METHOD);
        add<coreEvent>(CORE_EVENT_METHOD);
    }
}
