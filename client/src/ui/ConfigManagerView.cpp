// Settings window. See ConfigManagerView.h. Built like DiariesView: the PrismaUI SDK header needs
// <Windows.h> with the Unicode API, so it is only included here. Reads use the server's edit API
// (GET /api/v1/edit/...) through the ordered ApiClient queue; each answer is checked against the
// opening, read, page and game it was asked for before anything reaches the page. The
// History tab reads GET /api/v1/edit/npc-history/{playthrough_id}/{character_id} the same way, and the Schedules tab
// GET /api/v1/edit/npc-schedules/{playthrough_id}/{character_id}. The Profiles page creates and
// deletes profiles (POST and DELETE /api/v1/edit/profile), copies one override to every profile
// (/profile/{id}/settings/{key}/copy[/preview]) and uses /api/v1/edit/profile-settings-preset.
// The CHIM MCM tab shows and changes the settings of CHIM's MCM page through the same Papyrus natives.

#include "features/connection/ServerHandshake.h"
#include "ui/ConfigManagerView.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "core/Text.h"
#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/OpenMic.h"
#include "features/npcs/NpcTravel.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/Crosshair.h"
#include "skyrim/Papyrus.h"
#include "ui/BrowserView.h"
#include "ui/MasterMenuView.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <algorithm>
#include <array>
#include <format>
#include <map>
#include <memory>
#include <optional>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        using Json = nlohmann::json;

        constexpr std::int64_t MAX_RECORD_ID = 2147483647;
        constexpr auto EDIT_PATH = "/api/v1/edit/";

        // NPC texts the editor shows and may save, by column name.
        constexpr std::array<const char*, 10> NPC_TEXT_COLUMNS = {"prompt_head", "core", "npc_static_bio", "appearance",
            "personality", "occupation", "speechstyle", "tags", "oghma_knowledge_tags", "emote_moods"};
        // NPC values shown for information only.
        constexpr std::array<const char*, 1> NPC_SHOWN_COLUMNS = {"base"};
        // The voice type: a one-line name the server stores as text.
        constexpr auto VOICE_TYPE_COLUMN = "voiceid";
        // The voice filter: one of the IDs the server lists in voice_filter.options of the NPC description.
        constexpr auto VOICE_FILTER_COLUMN = "voicefilter";
        constexpr auto VOICE_FILTER_NONE = "none";
        // Profile connector columns with the names the editor shows. Chat models are the server's Global chat modes.
        constexpr std::array<std::pair<const char*, const char*>, 2> PROFILE_CONNECTORS = {{
            {"tts_connector_id", "NPC Voice"}, {"itt_connector_id", "Vision"}}};
        // Global connector settings offered as a choice among the connectors the server lists for them
        // ("choices" of GET /api/v1/edit/config). Every other connector setting stays read only.
        constexpr std::array<std::string_view, 6> CONNECTOR_CHOICE_KEYS = {"stt.connector_id", "player.tts_connector_id",
            "tts.npc_connector_id", "vision.connector_id", "llm.dialogue_fallback_connector_id", "bgl.llm_connector_id"};
        // The settings of CHIM's MCM page (CHIM_MCMConfig.psc) the CHIM MCM tab shows, by kind. Only
        // these names are passed to the CHIM_Functions natives, which check them against their own lists.
        constexpr std::array<std::string_view, 10> MCM_KEYS = {"Menu.ToggleKey", "Chat.ToggleKey", "Chat.ContextKey",
            "Voice.PushToTalkKey", "Voice.OpenMicKey", "Soulgaze.Key", "Npcs.ActivateKey", "Npcs.ResetKey",
            "Interact.Key", "Npcs.EditKey"};
        constexpr std::array<std::string_view, 12> MCM_FLAGS = {"Audio.DuckMusic", "Audio.Muffle", "Npcs.NamedOnly", "Soulgaze.Gestures", "Audio.Spatial", "Audio.PauseWithMenus",
            "LipSync.BetterFacialAnimations", "LipSync.DCMFEmotions", "Chat.ShowRecentContext", "Menu.ShowInfoHud", "Perception.Enabled",
            "Dialogue.SceneSafety"};
        constexpr std::array<std::string_view, 23> MCM_NUMBERS = {
            "Npcs.Humanoids", "Npcs.Followers", "Npcs.Undead", "Npcs.Daedra", "Npcs.Dragons", "Npcs.Automatons",
            "Npcs.Creatures", "Npcs.Wildlife", "Npcs.Pets", "Npcs.Children", "Npcs.Guards",
            "Audio.Volume", "Audio.HeadVoiceVolume", "Voice.MaxSeconds",
            "Audio.InteriorPlaybackDropoff", "Audio.ExteriorPlaybackDropoff",
            "LipSync.Intensity", "Npcs.AddDistance", "Context.ListenDistance", "Context.NearbyDistance",
            "Seat.SearchRadius", "Seat.DurationGameHours", "Menu.UiScale"};
        constexpr std::array<std::string_view, 2> MCM_TEXTS = {"Connection.ApiUrl", "Connection.SocketUrl"};
        // Only keyboard codes are queried against the keyboard control map. VR buttons use their MCM codes.
        constexpr std::int64_t MAX_KEYBOARD_CODE = 255;
        constexpr std::size_t  MAX_MCM_TEXT_LENGTH = 512;

        // True when argSetting is one of argNames, written exactly as listed.
        template <std::size_t N>
        bool isMcmSetting(const std::array<std::string_view, N>& argNames, const std::string& argSetting) {
            return std::ranges::find(argNames, std::string_view(argSetting)) != argNames.end();
        }

        // History event types the server lists for an NPC (NpcRecentHistory::PAGE_TYPES). An event of
        // any other type is passed on as "other", so the page never shows a word it was not given.
        constexpr std::array<std::string_view, 9> HISTORY_TYPES = {"dialogue", "ambient_dialogue", "menu_dialogue", "location",
            "npc.action", "player.action", "book.read", "time.skip", "editor.event"};
        constexpr std::size_t MAX_TIME_LENGTH = 40;
        // Limits of a schedule as the server stores it (managers/ScheduleManager/README.md).
        constexpr std::size_t SCHEDULE_NAME_CHARACTERS = 80;
        constexpr std::size_t MAX_DESTINATION_KEY_LENGTH = 300;
        constexpr std::int64_t MINUTES_PER_DAY = 1440;
        constexpr std::int64_t MAX_TRAVEL_MINUTES = 720;

        // Keep the SDK type out of the public header.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // The member argKey of an object, or null when it is missing or argObject is not an object.
        const Json& member(const Json& argObject, const char* argKey) {
            static const Json missing;
            const auto found = argObject.is_object() ? argObject.find(argKey) : argObject.end();
            return argObject.is_object() && found != argObject.end() ? *found : missing;
        }

        // The text of a member; empty when it is missing or not text.
        std::string textOf(const Json& argObject, const char* argKey) {
            const auto& value = member(argObject, argKey);
            return value.is_string() ? value.get<std::string>() : std::string();
        }

        // A whole number, or nothing for any other JSON value (a float such as 3.0 included).
        std::optional<std::int64_t> wholeNumber(const Json& argValue) {
            if (argValue.is_number_unsigned() && argValue.get<std::uint64_t>() > static_cast<std::uint64_t>(INT64_MAX)) {
                return std::nullopt;
            }
            return argValue.is_number_integer() ? std::optional(argValue.get<std::int64_t>()) : std::nullopt;
        }

        // The ID of a stored record: a whole number from 1 to the largest the server's tables hold.
        std::optional<std::int64_t> recordId(const Json& argValue) {
            const auto id = wholeNumber(argValue);
            return id && *id > 0 && *id <= MAX_RECORD_ID ? id : std::nullopt;
        }

        // A value simple enough to show in one control and to save: true or false, a number or a
        // text of bounded length. Lists and objects are never passed on.
        bool isScalar(const Json& argValue) {
            return argValue.is_boolean() || argValue.is_number() ||
                (argValue.is_string() && argValue.get_ref<const std::string&>().size() <= ConfigManagerView::MAX_TEXT_LENGTH);
        }

        // A setting key as the server writes them (such as "context.max_events"). Only these
        // characters are ever put into a request path.
        bool isSettingKey(std::string_view argKey) {
            if (argKey.empty() || argKey.size() > 64) {
                return false;
            }
            for (const char letter : argKey) {
                if (!(letter >= 'a' && letter <= 'z') && !(letter >= '0' && letter <= '9') && letter != '_' && letter != '.') {
                    return false;
                }
            }
            return true;
        }

        // The revision of a stored override: 64 lowercase hexadecimal digits.
        bool isRevision(std::string_view argText) {
            return argText.size() == 64 && argText.find_first_not_of("0123456789abcdef") == std::string_view::npos;
        }

        // A playthrough ID as the server requires it in a path: a lowercase UUID with dashes.
        bool isUuid(std::string_view argText) {
            if (argText.size() != 36) {
                return false;
            }
            for (std::size_t index = 0; index < argText.size(); ++index) {
                const char letter = argText[index];
                const bool isDash = index == 8 || index == 13 || index == 18 || index == 23;
                if (isDash ? letter != '-' : !((letter >= '0' && letter <= '9') || (letter >= 'a' && letter <= 'f'))) {
                    return false;
                }
            }
            return true;
        }

        // The open mic microphone setting, shown as a list of this PC's recording devices.
        constexpr auto OPEN_MIC_DEVICE_KEY = "speech.open_mic.device_id";

        // The choices for the open mic microphone: the fallback (empty), each recording device open mic last
        // listed, and a saved device that is not connected now, so it is shown rather than replaced. Null when
        // no list is known yet; the setting then stays read only.
        Json microphoneOptions(const Json& argValue) {
            const auto devices = OpenMic::get().devices();
            if (devices.empty() || devices.size() + 2 > ConfigManagerView::MAX_OPTIONS) {
                return nullptr;
            }
            auto options = Json::array();
            options.push_back({{"value", ""}, {"label", "chim.ini MicrophoneDeviceId, else the Windows default"}});
            bool listed = !argValue.is_string() || argValue.get_ref<const std::string&>().empty();
            for (const auto& device : devices) {
                const auto name = device.name.empty() ? std::string("Unnamed microphone") : device.name;
                options.push_back({{"value", device.id},
                    {"label", Text::limit(device.isDefault ? name + " (Windows default)" : name, ConfigManagerView::MAX_LABEL_LENGTH)}});
                listed = listed || (argValue.is_string() && argValue.get_ref<const std::string&>() == device.id);
            }
            if (!listed) {
                options.push_back({{"value", argValue}, {"label", "Saved microphone (not connected)"}});
            }
            return options;
        }

        // The connectors the server lists for one global connector setting, as {"value", "label"}.
        // Null when the list is missing (an older server) or malformed; the setting then stays read
        // only. Only the ID and the name are read: the server sends no keys there.
        Json connectorOptions(const Json& argChoices) {
            if (!argChoices.is_array() || argChoices.size() > ConfigManagerView::MAX_OPTIONS) {
                return nullptr;
            }
            auto options = Json::array();
            std::set<std::int64_t> ids;
            for (const auto& choice : argChoices) {
                const auto id = recordId(member(choice, "id"));
                if (!id || !ids.insert(*id).second) {
                    return nullptr;
                }
                options.push_back({{"value", *id}, {"label", Text::limit(textOf(choice, "label"), ConfigManagerView::MAX_LABEL_LENGTH)}});
            }
            return options;
        }

        // The number of characters (Unicode code points) of UTF-8 text: every byte that does not
        // continue a character starts one.
        std::size_t characterCount(std::string_view argText) {
            return static_cast<std::size_t>(std::count_if(argText.begin(), argText.end(),
                [](char argByte) { return (static_cast<unsigned char>(argByte) & 0xC0) != 0x80; }));
        }

        // A text the server accepts: at most argLimit characters and no NUL.
        bool isRelationText(const Json& argValue, std::size_t argLimit) {
            return argValue.is_string() && argValue.get_ref<const std::string&>().find('\0') == std::string::npos &&
                argValue.get_ref<const std::string&>().size() <= argLimit * 4 && characterCount(argValue.get_ref<const std::string&>()) <= argLimit;
        }

        // A positive whole number the server writes as decimal text, such as a schedule ID.
        bool isDecimalId(const Json& argValue) {
            if (!argValue.is_string()) {
                return false;
            }
            const auto& text = argValue.get_ref<const std::string&>();
            return !text.empty() && text.size() <= 19 && text[0] != '0' && text.find_first_not_of("0123456789") == std::string::npos;
        }

        // A name the server keeps on one line: not blank and without control characters.
        bool isLineName(std::string_view argText, std::size_t argCharacters) {
            const bool hasControl = std::any_of(argText.begin(), argText.end(),
                [](char argByte) { return static_cast<unsigned char>(argByte) < 0x20 || argByte == 0x7F; });
            return !hasControl && argText.find_first_not_of(' ') != std::string_view::npos && argText.size() <= argCharacters * 4 &&
                characterCount(argText) <= argCharacters;
        }

        // Percent-encodes search text for a query string.
        std::string encodeQuery(std::string_view argText) {
            static constexpr char DIGITS[] = "0123456789ABCDEF";
            std::string encoded;
            for (const unsigned char letter : argText) {
                if ((letter >= 'a' && letter <= 'z') || (letter >= 'A' && letter <= 'Z') || (letter >= '0' && letter <= '9') ||
                    letter == '-' || letter == '_' || letter == '.') {
                    encoded += static_cast<char>(letter);
                } else {
                    encoded += '%';
                    encoded += DIGITS[letter >> 4];
                    encoded += DIGITS[letter & 0x0F];
                }
            }
            return encoded;
        }

        // A stored text for an editable box: {"value", "editable"}. Empty storage shows as empty text.
        // A missing column, another type or a text longer than argLimit is shown as not editable and
        // without its value, so it can never be saved back cut short.
        Json textField(const Json& argRecord, const char* argColumn, std::size_t argLimit) {
            const auto found = argRecord.find(argColumn);
            if (found != argRecord.end() && found->is_null()) {
                return {{"value", ""}, {"editable", true}};
            }
            if (found != argRecord.end() && found->is_string() && found->get_ref<const std::string&>().size() <= argLimit) {
                return {{"value", *found}, {"editable", true}};
            }
            return {{"value", ""}, {"editable", false}};
        }

        // A voice filter ID as the server writes them: lowercase letters, digits and underscores.
        bool isVoiceFilterId(std::string_view argId) {
            return !argId.empty() && argId.size() <= 64 &&
                argId.find_first_not_of("abcdefghijklmnopqrstuvwxyz0123456789_") == std::string_view::npos;
        }

        // The voice filters of the NPC description (GET /edit/npc/_schema, voice_filter.options) as
        // {"value", "label"}, their IDs in argIds. Null when the list is missing or malformed, or does
        // not offer "none"; the voice filter then stays read only. Filter graphs are never passed on.
        Json voiceFilterOptions(const Json& argSchema, std::set<std::string>& argIds) {
            const auto& options = member(member(argSchema, "voice_filter"), "options");
            if (!options.is_array() || options.empty() || options.size() > ConfigManagerView::MAX_OPTIONS) {
                return nullptr;
            }
            auto list = Json::array();
            for (const auto& option : options) {
                const auto id = textOf(option, "id");
                if (!isVoiceFilterId(id) || !argIds.insert(id).second) {
                    argIds.clear();
                    return nullptr;
                }
                const auto label = Text::limit(textOf(option, "label"), ConfigManagerView::MAX_LABEL_LENGTH);
                list.push_back({{"value", id}, {"label", label.empty() ? id : label}});
            }
            if (!argIds.contains(VOICE_FILTER_NONE)) {
                argIds.clear();
                return nullptr;
            }
            return list;
        }

        // Turns one setting description of the server into what the page needs to draw its control:
        // key, group, description, the kind of control and its limits or choices. Null when the
        // description is malformed. A setting this window cannot edit safely gets the control
        // "readonly": connector choices, and values that are lists. readGlobals() turns selected global
        // connector settings into a choice when the server lists their connectors. A service address is
        // marked "withheld" as well: it can hold a user name or key, so its value is never passed on.
        Json settingField(const Json& argDefinition) {
            const auto key = textOf(argDefinition, "key");
            const auto type = textOf(argDefinition, "type");
            if (!isSettingKey(key) || type.empty()) {
                return nullptr;
            }
            const auto group = textOf(argDefinition, "group");
            const auto& schema = member(argDefinition, "json_schema");
            const bool isConnector = key.find("connector_id") != std::string::npos || group == "llm";
            std::string control = "readonly";
            if (type == "bool") {
                control = "bool";
            } else if (member(schema, "enum").is_array()) {
                control = "select";
            } else if (type == "int" && !isConnector) {
                control = "int";
            } else if (type == "float") {
                control = "float";
            } else if (type == "voice") {
                control = "text";
            } else if (type == "multiline_text") {
                control = "multiline";
            } else if (type == "setting_key_list") {
                // The starred settings of the Common tab: comma-separated keys the server checks on save.
                control = "favorites";
            }
            Json field = {{"key", key}, {"group", Text::limit(group, 40)}, {"control", control},
                {"description", Text::limit(textOf(argDefinition, "description"), 400)}, {"withheld", type == "url"}};
            for (const auto& [name, source] : {std::pair{"min", "minimum"}, std::pair{"max", "maximum"}}) {
                if (member(schema, source).is_number()) {
                    field[name] = member(schema, source);
                }
            }
            if (const auto length = wholeNumber(member(schema, "maxLength")); length && *length > 0) {
                field["maxLength"] = std::min<std::int64_t>(*length, ConfigManagerView::MAX_TEXT_LENGTH);
            }
            if (control == "select") {
                const auto& values = member(schema, "enum");
                const auto& names = member(schema, "enumNames");
                auto options = Json::array();
                for (std::size_t index = 0; index < values.size() && values.size() <= ConfigManagerView::MAX_OPTIONS; ++index) {
                    if (!isScalar(values[index])) {
                        break;
                    }
                    const bool named = names.is_array() && index < names.size() && names[index].is_string();
                    options.push_back({{"value", values[index]},
                        {"label", named ? Text::limit(names[index].get<std::string>(), ConfigManagerView::MAX_LABEL_LENGTH) : std::string()}});
                }
                if (options.empty() || options.size() != values.size()) {
                    field["control"] = "readonly";
                } else {
                    field["options"] = std::move(options);
                }
            }
            return field;
        }

        // The profiles of a list answer as {"id", "label"}, or null when the answer is malformed.
        // argIds receives the IDs, which later saves may name.
        Json profileList(const Json& argBody, std::set<std::int64_t>& argIds) {
            const auto& items = member(argBody, "items");
            if (!items.is_array() || items.size() > ConfigManagerView::MAX_PROFILES) {
                return nullptr;
            }
            auto profiles = Json::array();
            for (const auto& item : items) {
                const auto id = recordId(member(item, "id"));
                if (!id) {
                    return nullptr;
                }
                argIds.insert(*id);
                const auto label = textOf(item, "label");
                profiles.push_back({{"id", *id},
                    {"label", label.empty() ? "Profile " + std::to_string(*id) : Text::limit(label, ConfigManagerView::MAX_LABEL_LENGTH)}});
            }
            return profiles;
        }

        // The overridable settings of a profile or NPC answer, each with the value in use and the
        // stored override. Null when the answer is malformed. argKeys receives the keys a save may name.
        Json overrideList(const Json& argBody, std::set<std::string>& argKeys) {
            const auto& settings = member(argBody, "settings");
            if (!settings.is_array() || settings.size() > ConfigManagerView::MAX_SETTINGS) {
                return nullptr;
            }
            auto fields = Json::array();
            for (const auto& definition : settings) {
                const auto& override = member(definition, "override");
                if (override.is_null()) {
                    continue;
                }
                auto field = settingField(definition);
                const auto revision = textOf(override, "revision");
                if (field.is_null() || !member(override, "present").is_boolean() || !isRevision(revision)) {
                    return nullptr;
                }
                const bool present = member(override, "present").get<bool>();
                const auto& stored = member(override, "value");
                const auto& effective = member(member(definition, "effective"), "value");
                // A stored override that is not a simple valid value is left for the web settings.
                if (present && (!isScalar(stored) || member(override, "valid") != true)) {
                    field["control"] = "readonly";
                }
                const bool passed = field["withheld"] == false;
                field["present"] = present;
                field["value"] = passed && present && isScalar(stored) ? stored : Json();
                field["revision"] = revision;
                field["effective"] = passed && isScalar(effective) ? effective : Json();
                field["source"] = Text::limit(textOf(member(definition, "effective"), "source"), 20);
                if (field["control"] != "readonly") {
                    argKeys.insert(field["key"].get<std::string>());
                }
                fields.push_back(std::move(field));
            }
            return fields;
        }

        // How a save ended, judged from its answer alone. Reads only its arguments, so it may run on
        // the HTTP worker. A 200 counts only when argAcknowledged says it confirms this very save.
        // The server refuses with 400, 404 or 405 and reports a changed value with 409, each with an
        // "error" text and nothing written. Every other answer, or none, leaves the outcome unknown.
        const char* outcomeOf(const ApiResponse& argResponse, bool argAcknowledged) {
            if (argResponse.withdrawn) {
                return "not_sent";
            }
            if (argResponse.status == 200) {
                return argAcknowledged ? "saved" : "unknown";
            }
            if (!member(argResponse.body, "error").is_string()) {
                return "unknown";
            }
            if (argResponse.status == 409) {
                return "conflict";
            }
            return argResponse.status == 400 || argResponse.status == 404 || argResponse.status == 405 ? "refused" : "unknown";
        }

        // An NPC's goals as plain lines for reading; the structured list is edited in the web settings.
        std::string goalsText(const Json& argGoals) {
            if (argGoals.is_string()) {
                return Text::limit(argGoals.get<std::string>(), ConfigManagerView::MAX_TEXT_LENGTH);
            }
            std::string lines;
            for (const auto& goal : argGoals.is_array() ? argGoals : Json::array()) {
                lines += "[" + Text::limit(textOf(goal, "status"), 20) + "] " + Text::limit(textOf(goal, "text"), 500) + "\n";
            }
            return Text::limit(lines, ConfigManagerView::MAX_TEXT_LENGTH);
        }
    }

    // The kind decides which answer confirms the save: "global" and "setting" answers repeat the
    // setting, "favorite" and "record" answers repeat the record.
    struct ConfigManagerView::WriteIntent {
        std::string kind;
        std::string path;
        Json        body;
        // The record the answer must name, and the column that holds its ID there.
        const char*  idColumn = "id";
        std::int64_t id = 0;
        // The setting, whether it is stored afterwards, and the value the answer must hold.
        std::string key;
        bool        present = true;
        Json        value;
        // Each saved column with the value the answer must hold.
        Json        columns = Json::object();
    };

    void ConfigManagerView::init() {
        // Without PrismaUI no command is registered and the window is never offered.
        prisma = UiHost::request();
        if (!prisma) {
            spdlog::warn("config_manager_disabled reason=prisma_missing");
            return;
        }
        view = api(prisma)->CreateView(VIEW_PATH, [](PrismaView argView) {
            UiHost::scalePage(argView);
            // Counted here, not on the game thread, so the old page is refused from this moment on.
            const auto next = latestGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([next]() { onDomReady(next); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            spdlog::error("config_manager_disabled reason=view_create_failed path={}", VIEW_PATH);
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        api(prisma)->RegisterJSListener(view, COMMAND_FUNCTION, [](const char* argJson) {
            // The page load and the game are noted now, so a click that waits across either is
            // refused. The text is copied: the page's string is not ours to keep.
            const auto page = latestGeneration.load();
            const auto epoch = LoadEpoch::ready();
            auto json = Text::from(argJson);
            if (json.size() > MAX_COMMAND_LENGTH) {
                spdlog::warn("config_manager_command_ignored reason=too_long");
                return;
            }
            UiHost::postFromPageCallback([json = std::move(json), page, epoch]() { onCommand(json, page, epoch); });
        });
        spdlog::info("config_manager_view_created path={}", VIEW_PATH);
    }

    void ConfigManagerView::onDomReady(std::uint64_t argGeneration) {
        // Only the newest reported load is taken in. A window left open over a reloaded page is closed
        // to give the keyboard back, and the new page must answer with its version before it can open.
        if (argGeneration <= generation || argGeneration != latestGeneration.load()) {
            return;
        }
        close();
        generation = argGeneration;
        compatible = false;
        const auto check = "String(window.chimConfigVersion) + '/" + std::to_string(generation) + "'";
        api(prisma)->Invoke(view, check.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                // The result may come back as plain text or as a JSON string.
                const auto expected = std::string(PAGE_VERSION) + "/" + std::to_string(generation);
                if (generation == latestGeneration.load() && (result == expected || result == "\"" + expected + "\"")) {
                    compatible = true;
                }
            });
        });
    }

    void ConfigManagerView::openFromMenu() {
        // A failed handoff stays closed; it never restores the menu or takes another window's focus.
        if (!MasterMenuView::releaseFocus()) {
            return;
        }
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            openReady);
    }

    void ConfigManagerView::openReady() {
        // Recheck the opening conditions after the document has loaded.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !compatible || generation != latestGeneration.load() ||
            ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM Settings are unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening CHIM Settings.", nullptr, false);
            return;
        }
        session = *current;
        // Open mic lists the microphones again for the picker; the list is ready by the next opening at the latest.
        OpenMic::get().requestDeviceList();
        ++opening;
        ++request;
        isOpen = true;
        reading = "globals";
        readingId = 0;
        loaded = {};
        admission.fetch_add(1);
        sendState("loading");
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            spdlog::warn("config_manager_open_failed reason=focus_refused");
            return;
        }
        readGlobals();
    }

    void ConfigManagerView::openNpcEditorFromKey(RE::FormID argActorId, const std::string& argTab) {
        // The same gates as the menu's Settings button, but without a menu to take the focus from: any
        // other CHIM window that owns the keyboard, a game menu or a pause refuses the key.
        auto* ui = RE::UI::GetSingleton();
        if (isOpen) {
            return;
        }
        if (!prisma || !view || ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) ||
            api(prisma)->HasAnyActiveFocus()) {
            spdlog::info("npc_editor_key_ignored reason=unavailable");
            RE::SendHUDMessage::ShowHUDMessage("CHIM Settings are unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening CHIM Settings.", nullptr, false);
            return;
        }
        // The NPC the CHIM menu noted when it opened, else the crosshair actor; with nobody there, the NPC the
        // player spoke to last.
        const auto* pick = RE::CrosshairPickData::GetSingleton();
        const auto target = Crosshair::target(pick);
        auto* actor = argActorId != 0 ? RE::TESForm::LookupByID<RE::Actor>(argActorId) : (target ? target->As<RE::Actor>() : nullptr);
        const char* source = argActorId != 0 ? "menu" : "crosshair";
        if (!actor || actor->IsPlayerRef()) {
            const auto last = ConversationManners::lastListener();
            actor = last != 0 ? RE::TESForm::LookupByID<RE::Actor>(last) : nullptr;
            source = "last_listener";
        }
        if (!actor || actor->IsDeleted() || actor->IsPlayerRef()) {
            spdlog::info("npc_editor_key_ignored reason=no_npc");
            RE::SendHUDMessage::ShowHUDMessage("CHIM: look at an NPC, or speak to one, to edit it.", nullptr, false);
            return;
        }
        // Only an NPC the server manages in this load has a record to edit; the record checks are those
        // of the Info HUD's profile read.
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(actor->GetFormID()));
        const bool isManaged = agent && agent->state == Agent::State::MANAGED && agent->sessionId == current->sessionId &&
            agent->characterId > 0 && agent->characterId <= MAX_RECORD_ID &&
            !(ReferenceResolver::isRuntimeForm(actor->GetFormID()) && agent->name != Text::from(actor->GetDisplayFullName()));
        if (!isManaged) {
            spdlog::info("npc_editor_key_ignored reason=not_registered actor={:08X} source={}", actor->GetFormID(), source);
            const auto notice = "CHIM: " + Text::from(actor->GetDisplayFullName()) + " is not registered with the CHIM server yet.";
            RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
            return;
        }
        const auto characterId = agent->characterId;
        spdlog::info("npc_editor_key_open actor={:08X} character={} source={}", actor->GetFormID(), characterId, source);
        // Preserve the selection at key-down without carrying an actor pointer across a page load.
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            [characterId, origin = *current, argTab]() {
                if (isOpen || !compatible || generation != latestGeneration.load() ||
                    !LoadEpoch::isReady(origin.localEpoch) || api(prisma)->HasAnyActiveFocus()) {
                    return;
                }
                startTab = argTab;
                openEditorReady(origin, characterId);
            });
    }

    void ConfigManagerView::openEditorReady(const LoadSession& argSession, std::int64_t characterId) {
        // Start the editor read only once the page can receive its state.
        session = argSession;
        OpenMic::get().requestDeviceList();
        ++opening;
        ++request;
        isOpen = true;
        // The page opens the editor itself when the first state of an opening is a read of one NPC.
        reading = "npc";
        readingId = characterId;
        loaded = {};
        admission.fetch_add(1);
        sendState("loading");
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            spdlog::warn("config_manager_open_failed reason=focus_refused");
            return;
        }
        readNpc(characterId);
    }

    void ConfigManagerView::onCommand(const std::string& argJson, std::uint64_t argGeneration, std::uint64_t argEpoch) {
        // Commands are data from the page. Close stays possible during a load; reading and saving
        // need the game the window was opened in and the window's own keyboard focus.
        const auto command = Json::parse(argJson, nullptr, false);
        if (!isOpen || argGeneration != generation || argGeneration != latestGeneration.load() || !command.is_object() ||
            textOf(command, "opening") != std::to_string(opening)) {
            return;
        }
        const auto action = textOf(command, "action");
        if (action == "close") {
            close();
            return;
        }
        const bool current = argEpoch == session.localEpoch && LoadEpoch::matches(session) &&
            api(prisma)->HasFocus(view) && !ViewSupport::isGameMenuBlocking();
        if (action == "web" && current && !pendingWrite && !pendingProfileWrite) {
            // Accept only named destinations, never a URL supplied by the page.
            using Page = BrowserView::Page;
            static const std::map<std::string, Page> pages = {{"models", Page::MODELS}, {"profiles", Page::PROFILES},
                {"narrators", Page::NARRATORS}, {"prompts", Page::PROMPTS}, {"npcs", Page::NPCS}, {"settings", Page::SETTINGS}};
            const auto found = pages.find(textOf(command, "destination"));
            if (found != pages.end()) {
                const auto page = found->second;
                const bool selected = (page == Page::NPCS && loaded.owner.starts_with("npc:")) ||
                    (page == Page::PROFILES && loaded.owner.starts_with("profile:"));
                const auto record = selected ? loaded.id : 0;
                close();
                BrowserView::openAfterHandoff(page, record);
            }
            return;
        }
        if (action == "read") {
            // No read starts while a save of this opening is in flight: its answer belongs to the
            // record on screen, and the page keeps that record there until the answer came.
            const auto next = LoadEpoch::parseToken(textOf(command, "request"));
            if (pendingWrite != 0 && pendingOpening == opening) {
                spdlog::warn("config_manager_command_ignored reason=read_during_save");
            } else if (current && next > request) {
                read(command, next);
            }
        } else if (action == "save") {
            // Every save gets an answer, so the page never waits on one that was not sent.
            const auto next = LoadEpoch::parseToken(textOf(command, "write"));
            if (next <= write) {
                return;
            }
            write = next;
            if (!current) {
                sendSaveResult(next, "not_sent");
            } else {
                save(command);
            }
        } else if (action == "relation") {
            readRelation(command, current);
        } else if (action == "historyInject") {
            injectHistory(command, current);
        } else if (action == "profileAction") {
            profileAction(command, current);
        } else if (action == "npcMove") {
            moveNpc(command, current);
        } else if (action == "mcm") {
            mcmCommand(command, current);
        } else {
            spdlog::warn("config_manager_command_ignored reason=unknown_action");
        }
    }

    void ConfigManagerView::read(const nlohmann::json& argCommand, std::uint64_t argRequest) {
        // The page is told at once, so the values of the previous read leave the screen before the
        // new ones are asked for. A record is named by its ID only. From here on nothing of the
        // previous read may be saved, also when this read fails, and a save still waiting is withdrawn.
        request = argRequest;
        loaded = {};
        admission.fetch_add(1);
        reading = textOf(argCommand, "what");
        const auto id = recordId(member(argCommand, "id"));
        readingId = id.value_or(0);
        sendState("loading");
        if (reading == "globals") {
            readGlobals();
        } else if (reading == "profiles") {
            readProfiles();
        } else if (reading == "profile" && id) {
            readProfile(*id);
        } else if (reading == "npcs") {
            readNpcs(argCommand);
        } else if (reading == "npc" && id) {
            readNpc(*id);
        } else {
            sendState("error");
        }
    }

    void ConfigManagerView::fetch(const std::string& argPath, BodyHandler argOnBody, bool argOptional) {
        // The answer keeps the opening, read, page and game it was asked for. It is dropped when any
        // of them moved on, and nothing but a 200 JSON object is handed on. An optional read hands on
        // null instead of failing the whole read. No page call or engine read happens on the HTTP worker.
        const auto origin = session;
        const auto originOpening = opening;
        const auto originRequest = request;
        const auto originPage = generation;
        const bool queued = ApiClient::get().get(argPath,
            [origin, originOpening, originRequest, originPage, argOptional, onBody = std::move(argOnBody)](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, origin, originOpening, originRequest, originPage, argOptional, onBody]() {
                    if (!isOpen || opening != originOpening || request != originRequest || generation != originPage ||
                        latestGeneration.load() != originPage || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    if (response.status != 200 || !response.body.is_object()) {
                        if (argOptional) {
                            onBody(Json());
                        } else {
                            sendState("error");
                        }
                        return;
                    }
                    onBody(response.body);
                });
            }, origin.localEpoch);
        if (!queued) {
            sendState("error");
        }
    }

    void ConfigManagerView::readGlobals() {
        // Read the schema and model choices before requesting the current values. A
        // setting is shown only when both name it; its value is passed on only when it is simple.
        fetch(std::string(EDIT_PATH) + "config/_schema", [](const Json& argSchema) {
            const auto& definitions = member(argSchema, "settings");
            if (!definitions.is_array() || definitions.size() > MAX_SETTINGS) {
                sendState("error");
                return;
            }
            std::map<std::string, Json> fields;
            for (const auto& definition : definitions) {
                auto field = settingField(definition);
                if (field.is_null()) {
                    sendState("error");
                    return;
                }
                const auto key = field["key"].get<std::string>();
                fields.emplace(key, std::move(field));
            }
            // The callbacks share a single copy of the schema for this opening.
            auto render = [schema = std::make_shared<const decltype(fields)>(std::move(fields))](
                              const Json& argList, const Json& argModes, const Json& argVision) {
                const auto& items = member(argList, "items");
                auto choices = member(argList, "choices");
                if (!choices.is_object()) {
                    choices = Json::object();
                }
                choices["tts.npc_connector_id"] = member(choices, "player.tts_connector_id");
                choices["bgl.llm_connector_id"] = member(choices, "llm");
                choices["vision.connector_id"] = argVision;
                // Decision-only models cannot produce dialogue. Background Life accepts the full list.
                auto dialogue = Json::array();
                const auto& models = member(choices, "llm");
                if (models.is_array() && models.size() <= MAX_OPTIONS) {
                    for (const auto& model : models) {
                        if (member(model, "decision_only") == false) {
                            dialogue.push_back(model);
                        }
                    }
                }
                choices["llm.dialogue_fallback_connector_id"] = dialogue;
                if (!items.is_array() || items.size() > MAX_SETTINGS) {
                    sendState("error");
                    return;
                }
                Loaded next;
                next.request = request;
                next.owner = "globals";
                auto settings = Json::array();
                const auto& modes = argModes;
                const auto chatOptions = connectorOptions(dialogue);
                if (modes.is_array() && modes.size() <= 8 && !chatOptions.empty()) {
                    for (const auto& mode : modes) {
                        const auto id = recordId(member(mode, "id"));
                        const auto& connector = member(mode, "connector_id");
                        if (!id || !mode.contains("connector_id") || (!connector.is_null() && !recordId(connector))) {
                            continue;
                        }
                        const auto key = "chatMode." + std::to_string(*id);
                        next.chatModes.emplace(key, *id);
                        auto& ids = next.connectorChoices[key];
                        ids.insert(0);
                        for (const auto& option : chatOptions) {
                            ids.insert(option["value"].get<std::int64_t>());
                        }
                        settings.push_back({{"key", key}, {"group", "llm"}, {"control", "connector"}, {"present", false},
                            {"standard", member(mode, "is_standard") == true}, {"mode", Text::limit(textOf(mode, "name"), MAX_LABEL_LENGTH)}, {"options", chatOptions},
                            {"allowsNone", true}, {"value", connector.is_null() ? Json(0) : connector}});
                    }
                }
                for (const auto& item : items) {
                    const auto found = schema->find(textOf(item, "key"));
                    if (found == schema->end()) {
                        continue;
                    }
                    auto field = found->second;
                    const auto& value = member(item, "value");
                    const auto& fallback = member(item, "default");
                    const bool passed = isScalar(value) && field["withheld"] == false;
                    if (!isScalar(value)) {
                        field["control"] = "readonly";
                    }
                    field["value"] = passed ? value : Json();
                    field["default"] = isScalar(fallback) && field["withheld"] == false ? fallback : Json();
                    // "global" means a stored value; otherwise the default applies and nothing is stored.
                    field["present"] = textOf(item, "source") == "global";
                    // The open mic microphone is picked from this PC's devices; the server checks the value again.
                    // Only a text value (the server always answers one, '' by default) becomes a choice, so the
                    // value the page sends back as "expected" is exactly what the server holds.
                    if (found->first == OPEN_MIC_DEVICE_KEY && OpenMic::get().installed() && value.is_string()) {
                        if (auto options = microphoneOptions(value); !options.is_null()) {
                            field["control"] = "select";
                            field["options"] = std::move(options);
                        }
                    }
                    // A connector setting becomes a choice only when the server lists its connectors
                    // and the value in use is a whole number or unset. An older answer without the list, or a
                    // stored value of another kind, leaves it read only, so nothing wrong is saved.
                    const bool isChoiceKey = std::find(CONNECTOR_CHOICE_KEYS.begin(), CONNECTOR_CHOICE_KEYS.end(), found->first) != CONNECTOR_CHOICE_KEYS.end();
                    auto options = isChoiceKey ? connectorOptions(member(choices, found->first.c_str())) : Json();
                    if (!options.is_null() && field["control"] == "readonly" && (wholeNumber(value) || (value.is_null() && item.contains("value")))) {
                        std::set<std::int64_t> ids;
                        for (const auto& option : options) {
                            ids.insert(option["value"].get<std::int64_t>());
                        }
                        // A lowest value of 0 means the setting may be switched off (no connector).
                        const bool allowsNone = member(field, "min") == 0;
                        if (allowsNone) {
                            ids.insert(0);
                        }
                        field["control"] = "connector";
                        field["allowsNone"] = allowsNone;
                        field["options"] = std::move(options);
                        next.connectorChoices.emplace(found->first, std::move(ids));
                    }
                    if (field["control"] != "readonly") {
                        next.globalKeys.insert(found->first);
                    }
                    settings.push_back(std::move(field));
                }
                loaded = std::move(next);
                reconcile(loaded.owner);
                sendState("ready", {{"settings", std::move(settings)}});
            };
            // Optional lists must not prevent editing unrelated settings on an older server.
            fetch(std::string(EDIT_PATH) + "chat-mode?limit=50", [render](const Json& argModes) {
                fetch(std::string(EDIT_PATH) + "itt-connector?limit=200", [render, modes = member(argModes, "items")](const Json& argVision) {
                    // Keep only the ID and name while the settings load, never the service details.
                    auto vision = Json::array();
                    const auto& items = member(argVision, "items");
                    if (items.is_array() && items.size() <= MAX_OPTIONS) {
                        for (const auto& item : items) {
                            vision.push_back({{"id", member(item, "id")}, {"label", textOf(item, "label")}});
                        }
                    } else {
                        vision = nullptr;
                    }
                    fetch(std::string(EDIT_PATH) + "config", [render, modes, vision = std::move(vision)](const Json& argList) {
                        render(argList, modes, vision);
                    });
                }, true);
            }, true);
        });
    }

    void ConfigManagerView::readProfiles() {
        // The sidebar needs only names; the prompt and connectors come with one profile.
        fetch(std::string(EDIT_PATH) + "profile?limit=" + std::to_string(MAX_PROFILES) + "&order=label", [](const Json& argList) {
            std::set<std::int64_t> ids;
            auto profiles = profileList(argList, ids);
            const auto total = wholeNumber(member(argList, "total"));
            if (profiles.is_null() || !total) {
                sendState("error");
                return;
            }
            const bool complete = *total <= static_cast<std::int64_t>(profiles.size());
            sendState("ready", {{"profiles", std::move(profiles)}, {"complete", complete}});
        });
    }

    void ConfigManagerView::readProfile(std::int64_t argId) {
        // Two reads: the profile itself, then its settings with the connector choices (names and
        // models only; the server never returns keys there, and none would be passed on).
        const auto path = std::string(EDIT_PATH) + "profile/" + std::to_string(argId);
        fetch(path, [argId, path](const Json& argRecord) {
            const auto item = member(argRecord, "item");
            if (recordId(member(item, "id")) != argId) {
                sendState("error");
                return;
            }
            fetch(path + "/settings", [argId, item](const Json& argSettings) {
                Loaded next;
                next.request = request;
                next.owner = "profile:" + std::to_string(argId);
                next.id = argId;
                auto settings = overrideList(argSettings, next.settingKeys);
                // Preset actions name the revision of every override the read showed. One malformed
                // revision or a malformed list marks the map invalid, and preset actions are refused here.
                next.revisionsValid = member(argSettings, "settings").is_array();
                for (const auto& definition : member(argSettings, "settings").is_array() ? member(argSettings, "settings") : Json::array()) {
                    const auto key = textOf(definition, "key");
                    const auto revision = textOf(member(definition, "override"), "revision");
                    if (member(definition, "override").is_null()) {
                        continue;
                    }
                    if (!isSettingKey(key) || !isRevision(revision)) {
                        next.overrideRevisions.clear();
                        next.revisionsValid = false;
                        break;
                    }
                    next.overrideRevisions[key] = revision;
                }
                if (settings.is_null()) {
                    sendState("error");
                    return;
                }
                auto connectors = Json::array();
                for (const auto& [column, label] : PROFILE_CONNECTORS) {
                    const auto found = item.find(column);
                    const auto& choices = member(member(argSettings, "choices"), column);
                    if (found == item.end() || !(found->is_null() || recordId(*found)) || !choices.is_array() || choices.size() > MAX_OPTIONS) {
                        continue;
                    }
                    auto options = Json::array();
                    for (const auto& choice : choices) {
                        if (const auto id = recordId(member(choice, "id"))) {
                            options.push_back({{"id", *id}, {"label", Text::limit(textOf(choice, "label"), MAX_LABEL_LENGTH)},
                                {"model", Text::limit(textOf(choice, "model"), MAX_LABEL_LENGTH)}});
                        }
                    }
                    connectors.push_back({{"column", column}, {"label", label}, {"value", *found}, {"options", std::move(options)}});
                    next.columns.insert(column);
                }
                // Only what is shown with its whole value may be saved: a name or prompt too long to
                // show stays out of the list, and so does a connector that was not shown.
                const auto label = textField(item, "label", MAX_LABEL_LENGTH);
                const auto prompt = textField(item, "prompt", MAX_TEXT_LENGTH);
                if (label["editable"] == true) {
                    next.columns.insert("label");
                }
                if (prompt["editable"] == true) {
                    next.columns.insert("prompt");
                }
                loaded = std::move(next);
                reconcile(loaded.owner);
                sendState("ready", {{"id", argId}, {"label", label},
                    {"prompt", prompt},
                    {"presetsUsable", loaded.revisionsValid},
                    {"connectors", std::move(connectors)}, {"settings", std::move(settings)}});
            });
        });
    }

    void ConfigManagerView::readNpcs(const nlohmann::json& argCommand) {
        // Two reads: the profile names for the cards and the filter, then one page of NPCs in the
        // server's card order. Search text and filter are bounded here and encoded into the query.
        const auto offset = wholeNumber(member(argCommand, "offset")).value_or(0);
        const auto search = textOf(argCommand, "search");
        const auto profile = recordId(member(argCommand, "profile"));
        if (offset < 0 || offset > 1000000 || search.size() > MAX_SEARCH_LENGTH) {
            sendState("error");
            return;
        }
        auto path = std::string(EDIT_PATH) + "npc?npc_order=cards&limit=" + std::to_string(NPC_PAGE_SIZE) + "&offset=" + std::to_string(offset);
        if (!search.empty()) {
            path += "&q=" + encodeQuery(search);
        }
        if (profile) {
            path += "&filter%5Bprofile_id%5D=" + std::to_string(*profile);
        }
        fetch(std::string(EDIT_PATH) + "profile?limit=" + std::to_string(MAX_PROFILES) + "&order=label", [path, offset](const Json& argProfiles) {
            std::set<std::int64_t> ids;
            auto profiles = profileList(argProfiles, ids);
            if (profiles.is_null()) {
                sendState("error");
                return;
            }
            fetch(path, [profiles = std::move(profiles), offset](const Json& argList) {
                const auto& items = member(argList, "items");
                const auto total = wholeNumber(member(argList, "total"));
                if (!items.is_array() || items.size() > NPC_PAGE_SIZE || !total || *total < 0) {
                    sendState("error");
                    return;
                }
                auto npcs = Json::array();
                for (const auto& item : items) {
                    const auto id = recordId(member(item, "character_id"));
                    if (!id) {
                        sendState("error");
                        return;
                    }
                    const auto profileId = recordId(member(item, "profile_id"));
                    npcs.push_back({{"id", *id}, {"name", Text::limit(textOf(item, "canonical_name"), MAX_LABEL_LENGTH)},
                        {"occupation", Text::limit(textOf(item, "occupation"), 80)},
                        {"favorite", member(item, "npc_favorite") == 1}, {"locked", member(item, "lock_profile") == 1},
                        {"profileId", profileId ? Json(*profileId) : Json()}, {"livePortrait", BrowserView::livePortrait(item)},
                        {"portrait", BrowserView::portraitUrl(item, textOf(item, "portrait_race"))}});
                }
                sendState("ready", {{"npcs", std::move(npcs)}, {"profiles", profiles}, {"total", *total},
                    {"offset", offset}, {"pageSize", NPC_PAGE_SIZE}});
            });
        });
    }

    void ConfigManagerView::readNpc(std::int64_t argId) {
        // Four reads: the profiles the NPC may be given, the voice filters the server offers, the NPC
        // itself, then its settings. Only the listed columns are passed on; metadata, plugin data
        // and history never reach the page.
        const auto path = std::string(EDIT_PATH) + "npc/" + std::to_string(argId);
        fetch(std::string(EDIT_PATH) + "profile?limit=" + std::to_string(MAX_PROFILES) + "&order=label", [argId, path](const Json& argProfiles) {
            std::set<std::int64_t> ids;
            auto profiles = profileList(argProfiles, ids);
            if (profiles.is_null()) {
                sendState("error");
                return;
            }
            // The voice filter list is optional: without it the voice filter stays read only.
            fetch(std::string(EDIT_PATH) + "npc/_schema", [argId, path, profiles = std::move(profiles), ids = std::move(ids)](const Json& argSchema) {
                std::set<std::string> filterIds;
                auto filterOptions = voiceFilterOptions(argSchema, filterIds);
                fetch(path, [argId, path, profiles, ids, filterIds = std::move(filterIds), filterOptions = std::move(filterOptions)](const Json& argRecord) {
                    const auto item = member(argRecord, "item");
                    if (recordId(member(item, "character_id")) != argId) {
                        sendState("error");
                        return;
                    }
                    fetch(path + "/settings", [argId, item, profiles, ids, filterIds, filterOptions](const Json& argSettings) {
                        Loaded next;
                        next.request = request;
                        next.owner = "npc:" + std::to_string(argId);
                        next.id = argId;
                        next.profileIds = ids;
                        auto settings = overrideList(argSettings, next.settingKeys);
                        if (settings.is_null()) {
                            sendState("error");
                            return;
                        }
                        // Only a column shown with its whole value may be saved.
                        auto texts = Json::object();
                        for (const auto* column : NPC_TEXT_COLUMNS) {
                            texts[column] = textField(item, column, MAX_TEXT_LENGTH);
                            if (texts[column]["editable"] == true) {
                                next.columns.insert(column);
                            }
                        }
                        // The voice type is one line: a stored text longer than a name or with a line break
                        // is shown as not editable.
                        texts[VOICE_TYPE_COLUMN] = textField(item, VOICE_TYPE_COLUMN, MAX_LABEL_LENGTH);
                        if (texts[VOICE_TYPE_COLUMN]["value"].get_ref<const std::string&>().find_first_of("\r\n") != std::string::npos) {
                            texts[VOICE_TYPE_COLUMN] = {{"value", ""}, {"editable", false}};
                        }
                        if (texts[VOICE_TYPE_COLUMN]["editable"] == true) {
                            next.columns.insert(VOICE_TYPE_COLUMN);
                        }
                        // A filter never set reads as null, which the server takes as "none". A stored text
                        // outside the list is shown as it is and may only be replaced by a listed filter.
                        const auto& storedFilter = member(item, VOICE_FILTER_COLUMN);
                        const bool filterReadable = storedFilter.is_null() ||
                            (storedFilter.is_string() && isVoiceFilterId(storedFilter.get_ref<const std::string&>()));
                        const bool filterEditable = filterReadable && !filterOptions.is_null();
                        auto voiceFilter = Json{{"value", storedFilter.is_string() && filterReadable ? storedFilter : Json(VOICE_FILTER_NONE)},
                            {"editable", filterEditable}, {"options", filterEditable ? filterOptions : Json::array()}};
                        if (filterEditable) {
                            next.columns.insert(VOICE_FILTER_COLUMN);
                            next.voiceFilters = filterIds;
                        }
                        auto shown = Json::object();
                        for (const auto* column : NPC_SHOWN_COLUMNS) {
                            shown[column] = Text::limit(textOf(item, column), MAX_LABEL_LENGTH);
                        }
                        shown["goals"] = goalsText(member(item, "goals"));
                        const auto profileId = recordId(member(item, "profile_id"));
                        const auto& favorite = member(item, "npc_favorite");
                        const auto& locked = member(item, "lock_profile");
                        // The profile is editable while it is empty or an ID; the two switches only while
                        // the stored flag is exactly 0 or 1.
                        const bool profileEditable = member(item, "profile_id").is_null() || profileId.has_value();
                        const bool favoriteEditable = favorite == 0 || favorite == 1;
                        const bool lockedEditable = locked == 0 || locked == 1;
                        if (profileEditable) {
                            next.columns.insert("profile_id");
                        }
                        if (favoriteEditable) {
                            next.columns.insert("npc_favorite");
                        }
                        if (lockedEditable) {
                            next.columns.insert("lock_profile");
                        }
                        loaded = std::move(next);
                        reconcile(loaded.owner);
                        // Whether the NPC is in this game for Visit and Teleport, and has a place to return to.
                        auto* actor = editorActor(argId);
                        // Gender, race and reference come from the game, as Terminator View showed them: the
                        // server does not keep them with the NPC. Empty when the NPC is not placed in this game.
                        const auto* base = actor ? actor->GetActorBase() : nullptr;
                        const auto* race = actor ? actor->GetRace() : nullptr;
                        shown["gender"] = base ? (base->IsFemale() ? "Female" : "Male") : "";
                        shown["race"] = race ? Text::limit(Text::from(race->GetFullName()), MAX_LABEL_LENGTH) : std::string();
                        shown["refId"] = actor ? std::format("{:08X}", actor->GetFormID()) : std::string();
                        const Json travel = {{"present", actor != nullptr}, {"canReturn", actor && NpcTravel::hasReturn(actor->GetFormID())}};
                        // The record has no stored race; the loaded actor's race (its editor ID, else its name) picks
                        // the art when there is no portrait.
                        const char* raceId = race ? race->GetFormEditorID() : nullptr;
                        const auto  portrait = BrowserView::portraitUrl(item, raceId && *raceId ? raceId : (race ? race->GetFullName() : ""));
                        sendState("ready", {{"id", argId}, {"name", Text::limit(textOf(item, "canonical_name"), MAX_LABEL_LENGTH)},
                            {"livePortrait", BrowserView::livePortrait(item)}, {"portrait", portrait}, {"travel", travel},
                            {"profileId", profileId ? Json(*profileId) : Json()}, {"profileEditable", profileEditable},
                            {"favorite", favorite == 1}, {"favoriteEditable", favoriteEditable},
                            {"locked", locked == 1}, {"lockedEditable", lockedEditable}, {"profiles", profiles},
                            {"texts", std::move(texts)}, {"voiceFilter", std::move(voiceFilter)}, {"shown", std::move(shown)},
                            {"settings", std::move(settings)}});
                    });
                });
            }, true);
        });
    }

    void ConfigManagerView::readRelation(const nlohmann::json& argCommand, bool argCurrent) {
        // Two side reads serve the History and Schedules tabs. Each kind has its own number, so a
        // newer read retires the older one of its kind, and neither replaces the NPC read the editor
        // shows. Every number taken in gets an answer, so the page never waits on a read that was not made.
        const auto what = textOf(argCommand, "what");
        SideRead kind = SideRead::HISTORY;
        if (what == "schedules") {
            kind = SideRead::SCHEDULES;
        } else if (what != "history") {
            spdlog::warn("config_manager_command_ignored reason=unknown_relation_read");
            return;
        }
        // The command names the NPC read its page showed. Unless that is the completed read and still
        // the current one, the command was made for an earlier NPC of this opening: it takes no
        // number and asks nothing of the server. The page has dropped that choice already.
        const auto shown = LoadEpoch::parseToken(textOf(argCommand, "read"));
        if (shown == 0 || shown != loaded.request || shown != request) {
            spdlog::warn("config_manager_command_ignored reason=relation_of_earlier_read");
            return;
        }
        auto& latest = latestSideRead(kind);
        const auto next = LoadEpoch::parseToken(textOf(argCommand, "request"));
        if (next <= latest) {
            return;
        }
        latest = next;
        // That read must be of an NPC, in the game and with the keyboard the window was opened with.
        if (!argCurrent || loaded.request == 0 || loaded.request != request || loaded.id <= 0 ||
            loaded.owner != "npc:" + std::to_string(loaded.id)) {
            sendRelation(kind, next, "error");
            return;
        }
        if (kind == SideRead::HISTORY) {
            readHistory(argCommand, next);
        } else {
            readSchedules(next);
        }
    }

    std::uint64_t& ConfigManagerView::latestSideRead(SideRead argKind) {
        // Each kind keeps its own number, so a newer read of one kind never retires another kind.
        return argKind == SideRead::HISTORY ? historyRequest : schedulesRequest;
    }

    void ConfigManagerView::injectHistory(const nlohmann::json& argCommand, bool argCurrent) {
        // Every number taken in gets an answer. One event at a time, and only for the NPC the
        // completed read shows, in the playthrough of the game the window was opened in. The server
        // adds no other NPC: this window has no picker for them.
        const auto serial = LoadEpoch::parseToken(textOf(argCommand, "write"));
        if (serial <= injectWrite) {
            return;
        }
        injectWrite = serial;
        if (!argCurrent) {
            sendInjectResult(serial, "not_sent");
            return;
        }
        if (pendingInjectWrite != 0) {
            sendInjectResult(serial, "busy");
            return;
        }
        const auto shownRead = LoadEpoch::parseToken(textOf(argCommand, "read"));
        const auto& text = member(argCommand, "text");
        const bool isShown = shownRead != 0 && shownRead == loaded.request && shownRead == request && loaded.id > 0 &&
            loaded.owner == "npc:" + std::to_string(loaded.id) && isUuid(session.playthroughId);
        if (!isShown || !isRelationText(text, HISTORY_TEXT_LENGTH) ||
            text.get_ref<const std::string&>().find_first_not_of(" \t\r\n") == std::string::npos) {
            spdlog::warn("config_manager_history_inject_refused reason=not_allowed");
            sendInjectResult(serial, "invalid");
            return;
        }
        const auto npc = loaded.id;
        const auto path = std::string(EDIT_PATH) + "npc-history/" + session.playthroughId + "/" + std::to_string(npc) + "/events";
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto admitted = admission.load();
        pendingInjectWrite = serial;
        const bool queued = ApiClient::get().post(path, Json{{"text", text}, {"recipient_ids", Json::array()}},
            [serial, npc, originOpening, originPage](const ApiResponse& argResponse) {
                // A 201 must name a stored event with this NPC as its first recipient.
                const auto& recipients = member(argResponse.body, "recipients");
                const bool stored = argResponse.status == 201 && wholeNumber(member(member(argResponse.body, "item"), "id")).value_or(0) > 0 &&
                    recipients.is_array() && !recipients.empty() && recordId(member(recipients.front(), "character_id")) == npc;
                const char* outcome = "unknown";
                if (argResponse.withdrawn) {
                    outcome = "not_sent";
                } else if (stored) {
                    outcome = "saved";
                } else if (argResponse.status == 400 || argResponse.status == 404 || argResponse.status == 409) {
                    outcome = "refused";
                }
                ViewSupport::onGameThread([serial, outcome, originOpening, originPage]() {
                    if (pendingInjectWrite == serial) {
                        pendingInjectWrite = 0;
                    }
                    if (std::string_view(outcome) != "saved") {
                        spdlog::warn("config_manager_history_inject_failed outcome={}", outcome);
                    }
                    if (isOpen && opening == originOpening && generation == originPage && latestGeneration.load() == originPage) {
                        sendInjectResult(serial, outcome);
                    }
                });
            },
            session.localEpoch,
            [admitted, originPage]() { return admission.load() == admitted && latestGeneration.load() == originPage; });
        if (!queued) {
            pendingInjectWrite = 0;
            sendInjectResult(serial, "not_sent");
        }
    }

    void ConfigManagerView::sendInjectResult(std::uint64_t argWrite, const char* argOutcome) {
        // Sent like a side read answer, with "historyInject" as its kind and the event number as its number.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const auto answer = Json{{"opening", std::to_string(opening)}, {"request", std::to_string(argWrite)},
            {"what", "historyInject"}, {"status", argOutcome}, {"data", nullptr}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_RELATION_FUNCTION, answer.c_str());
    }

    void ConfigManagerView::profileAction(const nlohmann::json& argCommand, bool argCurrent) {
        // Every number taken in gets an answer. One profile action runs at a time, never beside a
        // save, and each one names only what the completed read showed. Nothing here is fenced: the
        // writes either carry the revisions or digest they were made over, so a stale one is refused,
        // or (create and delete) the page reads the list again whatever the outcome.
        const auto serial = LoadEpoch::parseToken(textOf(argCommand, "write"));
        if (serial <= profileWrite) {
            return;
        }
        profileWrite = serial;
        const auto op = textOf(argCommand, "op");
        if (!argCurrent) {
            sendProfileResult(serial, op, "not_sent");
            return;
        }
        if (pendingProfileWrite != 0 || pendingWrite != 0) {
            sendProfileResult(serial, op, "busy");
            return;
        }
        const auto id = recordId(member(argCommand, "id"));
        const bool isProfileShown = id && loaded.request != 0 && loaded.request == request && loaded.id == *id &&
            loaded.owner == "profile:" + std::to_string(*id);
        const auto preset = recordId(member(argCommand, "preset"));
        const auto presetFound = preset ? presetRevisions.find(*preset) : presetRevisions.end();
        const bool isPresetShown = presetFound != presetRevisions.end();
        auto expected = Json::object();
        for (const auto& [key, revision] : loaded.overrideRevisions) {
            expected[key] = revision;
        }
        const auto profilePath = std::string(EDIT_PATH) + "profile/" + (id ? std::to_string(*id) : std::string());
        const auto presetPath = std::string(EDIT_PATH) + "profile-settings-preset";
        // What to send: method, path and body, checked here before anything is queued.
        enum class Verb { GET, POST, PUT, DELETE_ };
        Verb verb = Verb::POST;
        std::string path;
        Json body = Json::object();
        if (op == "create") {
            const auto label = textOf(argCommand, "label");
            if ((reading != "profiles" && reading != "profile") || !isLineName(label, MAX_LABEL_LENGTH)) {
                sendProfileResult(serial, op, "invalid");
                return;
            }
            path = std::string(EDIT_PATH) + "profile";
            body = {{"label", label}};
        } else if (op == "delete") {
            if (!isProfileShown) {
                sendProfileResult(serial, op, "invalid");
                return;
            }
            verb = Verb::DELETE_;
            path = profilePath;
        } else if (op == "copyPreview" || op == "copy") {
            const auto key = textOf(argCommand, "key");
            const bool isReviewed = op == "copyPreview" || (copyProfile == id.value_or(0) && copyKey == key && isRevision(copyDigest));
            if (!isProfileShown || !loaded.overrideRevisions.contains(key) || !isReviewed) {
                sendProfileResult(serial, op, "invalid");
                return;
            }
            path = profilePath + "/settings/" + key + "/copy" + (op == "copyPreview" ? "/preview" : "");
            if (op == "copy") {
                body = {{"preview_digest", copyDigest}};
            }
        } else if (op == "presets") {
            verb = Verb::GET;
            path = presetPath;
        } else if (op == "presetApply" || op == "presetOverwrite") {
            if (!isProfileShown || !isPresetShown || !loaded.revisionsValid) {
                sendProfileResult(serial, op, "invalid");
                return;
            }
            verb = op == "presetApply" ? Verb::POST : Verb::PUT;
            path = presetPath + "/" + std::to_string(*preset) + (op == "presetApply" ? "/apply" : "");
            body = {{"profile_id", *id}, {"expected", expected}, {"expected_revision", presetFound->second}};
        } else if (op == "presetSave") {
            const auto name = textOf(argCommand, "name");
            if (!isProfileShown || !loaded.revisionsValid || !isLineName(name, PRESET_NAME_CHARACTERS)) {
                sendProfileResult(serial, op, "invalid");
                return;
            }
            path = presetPath;
            body = {{"name", name}, {"profile_id", *id}, {"expected", expected}};
        } else {
            spdlog::warn("config_manager_command_ignored reason=unknown_profile_action");
            sendProfileResult(serial, op, "invalid");
            return;
        }
        // A copy preview is only good for the copy right after it; any other action forgets it.
        if (op != "copy") {
            copyProfile = 0;
            copyKey.clear();
            copyDigest.clear();
        }
        // The answer is judged on the worker from the answer alone; what it found is applied on the
        // game thread, and the page hears it only while it is still the opening and page that asked.
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto admitted = admission.load();
        const auto copiedKey = textOf(argCommand, "key");
        const auto copiedProfile = id.value_or(0);
        pendingProfileWrite = serial;
        auto onAnswer = [serial, op, originOpening, originPage, copiedKey, copiedProfile](const ApiResponse& argResponse) {
            const auto& answer = argResponse.body;
            const bool created = argResponse.status == 201;
            Json data = nullptr;
            std::map<std::int64_t, std::int64_t> presets;
            std::string digest;
            bool acknowledged = false;
            if (op == "create") {
                const auto newId = recordId(member(member(answer, "item"), "id"));
                acknowledged = created && newId.has_value();
                data = {{"id", newId ? Json(*newId) : Json()}};
            } else if (op == "delete") {
                acknowledged = argResponse.status == 200 && member(answer, "deleted") == true;
            } else if (op == "copyPreview") {
                const auto& items = member(answer, "items");
                digest = textOf(answer, "preview_digest");
                acknowledged = argResponse.status == 200 && isRevision(digest) && items.is_array() && items.size() <= 2000 &&
                    member(member(answer, "copy"), "present").is_boolean();
                if (acknowledged) {
                    auto names = Json::array();
                    for (const auto& item : items) {
                        if (names.size() < COPY_NAMES_SHOWN) {
                            names.push_back(Text::limit(textOf(item, "label"), MAX_LABEL_LENGTH));
                        }
                    }
                    // The value itself is not passed on: some profile settings hold service addresses.
                    data = {{"key", copiedKey}, {"count", items.size()}, {"names", std::move(names)},
                        {"present", member(member(answer, "copy"), "present")}};
                }
            } else if (op == "copy") {
                const auto destinations = wholeNumber(member(answer, "destinations"));
                const auto changed = wholeNumber(member(answer, "changed"));
                acknowledged = argResponse.status == 200 && destinations && changed;
                data = {{"destinations", destinations.value_or(0)}, {"changed", changed.value_or(0)}};
            } else if (op == "presets") {
                const auto& items = member(answer, "items");
                acknowledged = argResponse.status == 200 && items.is_array() && items.size() <= MAX_PRESETS;
                auto list = Json::array();
                for (const auto& item : acknowledged ? items : Json::array()) {
                    const auto presetId = recordId(member(item, "id"));
                    const auto revision = wholeNumber(member(item, "revision"));
                    const auto name = textOf(item, "name");
                    if (!presetId || !revision || *revision < 0 || name.empty()) {
                        acknowledged = false;
                        break;
                    }
                    presets[*presetId] = *revision;
                    list.push_back({{"id", *presetId}, {"name", Text::limit(name, MAX_LABEL_LENGTH)}});
                }
                data = {{"presets", std::move(list)}};
            } else if (op == "presetApply") {
                const auto updated = wholeNumber(member(answer, "settings_updated"));
                acknowledged = argResponse.status == 200 && member(answer, "changed").is_boolean() && updated;
                data = {{"updated", updated.value_or(0)}};
            } else {
                const auto presetId = recordId(member(member(answer, "preset"), "id"));
                acknowledged = (op == "presetSave" ? created : argResponse.status == 200) && presetId.has_value();
                data = {{"id", presetId ? Json(*presetId) : Json()}};
            }
            const auto* outcome = argResponse.status == 201 && acknowledged ? "done" : outcomeOf(argResponse, acknowledged);
            if (std::string_view(outcome) == "saved") {
                outcome = "done";
            }
            // A refusal carries the server's own fixed explanation, such as why a profile cannot be deleted.
            const auto message = std::string_view(outcome) == "done" ? std::string() : Text::limit(textOf(answer, "error"), 300);
            ViewSupport::onGameThread([serial, op, outcome, message, data, presets, digest, originOpening, originPage, copiedKey, copiedProfile]() {
                if (pendingProfileWrite == serial) {
                    pendingProfileWrite = 0;
                }
                if (std::string_view(outcome) == "done" && op == "presets") {
                    presetRevisions = presets;
                }
                if (std::string_view(outcome) == "done" && op == "copyPreview") {
                    copyProfile = copiedProfile;
                    copyKey = copiedKey;
                    copyDigest = digest;
                }
                if (std::string_view(outcome) == "unknown") {
                    spdlog::warn("config_manager_profile_action_unconfirmed op={}", op);
                }
                if (isOpen && opening == originOpening && generation == originPage && latestGeneration.load() == originPage) {
                    sendProfileResult(serial, op, outcome, message, std::string_view(outcome) == "done" ? data : Json());
                }
            });
        };
        auto canSend = [admitted, originPage]() { return admission.load() == admitted && latestGeneration.load() == originPage; };
        auto& client = ApiClient::get();
        bool queued = false;
        if (verb == Verb::GET) {
            // A list is a read: it is still dropped by a close or reload through the opening check above.
            queued = client.get(path, std::move(onAnswer), session.localEpoch);
        } else if (verb == Verb::DELETE_) {
            queued = client.del(path, std::move(onAnswer), session.localEpoch, std::move(canSend));
        } else if (verb == Verb::PUT) {
            queued = client.put(path, std::move(body), std::move(onAnswer), session.localEpoch, std::move(canSend));
        } else {
            queued = client.post(path, std::move(body), std::move(onAnswer), session.localEpoch, std::move(canSend));
        }
        if (!queued) {
            pendingProfileWrite = 0;
            sendProfileResult(serial, op, "not_sent");
        }
    }

    void ConfigManagerView::sendProfileResult(std::uint64_t argWrite, const std::string& argOp, const char* argOutcome,
        const std::string& argMessage, const nlohmann::json& argData) {
        // The page matches the outcome to the action it sent by the opening and the action's number.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const auto result = Json{{"opening", std::to_string(opening)}, {"write", std::to_string(argWrite)}, {"op", argOp},
            {"outcome", argOutcome}, {"message", argMessage}, {"data", argData}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        api(prisma)->InteropCall(view, PROFILE_RESULT_FUNCTION, result.c_str());
    }

    RE::Actor* ConfigManagerView::editorActor(std::int64_t argCharacterId) {
        // The registry is the plugin's own list of the NPCs it met in this game: only an agent the
        // server managed in this session, whose actor still has the handle it was read with, counts.
        RE::Actor* found = nullptr;
        for (const auto& agent : AgentRegistry::get().withState(Agent::State::MANAGED)) {
            if (agent.characterId != argCharacterId || agent.sessionId != session.sessionId) {
                continue;
            }
            const auto formId = ReferenceResolver::parseRid(agent.rid);
            auto* actor = formId ? RE::TESForm::LookupByID<RE::Actor>(*formId) : nullptr;
            if (!actor || actor->IsDeleted() || actor->IsPlayerRef() ||
                (agent.actorHandle != 0 && agent.actorHandle != actor->GetHandle().native_handle()) ||
                (ReferenceResolver::isRuntimeForm(*formId) && agent.name != Text::from(actor->GetDisplayFullName()))) {
                continue;
            }
            if (found && found != actor) {
                // Two actors share this character: none is chosen, so nobody is moved by mistake.
                return nullptr;
            }
            found = actor;
        }
        return found;
    }

    void ConfigManagerView::moveNpc(const nlohmann::json& argCommand, bool argCurrent) {
        // Game thread, like every move. Every number taken in gets an answer. The NPC is the one the
        // completed read shows; nothing the page sends but its ID and the kind of move is used.
        const auto serial = LoadEpoch::parseToken(textOf(argCommand, "write"));
        if (serial <= moveWrite) {
            return;
        }
        moveWrite = serial;
        const auto op = textOf(argCommand, "op");
        if (!argCurrent) {
            sendMoveResult(serial, op, "not_sent");
            return;
        }
        if (pendingWrite != 0 || pendingProfileWrite != 0) {
            sendMoveResult(serial, op, "busy");
            return;
        }
        const auto id = recordId(member(argCommand, "id"));
        const bool isShown = id && loaded.request != 0 && loaded.request == request && loaded.id == *id &&
            loaded.owner == "npc:" + std::to_string(*id);
        if (!isShown || (op != "visit" && op != "teleport" && op != "return")) {
            sendMoveResult(serial, op, "invalid");
            return;
        }
        auto* actor = editorActor(*id);
        if (!actor) {
            sendMoveResult(serial, op, "absent");
            return;
        }
        if (op == "visit") {
            // The player arrives with the window closed, as after the console command. The window is
            // told first, while it is still open, and is closed only when the move can happen. The
            // page asked about unsaved edits before it sent the Visit.
            if (!NpcTravel::canVisit(*actor)) {
                sendMoveResult(serial, op, "blocked");
                return;
            }
            const auto handle = actor->GetHandle();
            sendMoveResult(serial, op, "done");
            close();
            if (auto* npc = handle.get().get(); npc && npc->As<RE::Actor>()) {
                NpcTravel::visit(*npc->As<RE::Actor>());
            }
            return;
        }
        const auto outcome = op == "teleport" ? NpcTravel::teleport(*actor) : NpcTravel::returnBack(*actor);
        const char* word = "done";
        if (outcome == NpcTravel::Outcome::BLOCKED) {
            word = "blocked";
        } else if (outcome == NpcTravel::Outcome::NO_RETURN) {
            word = "no_return";
        } else if (outcome == NpcTravel::Outcome::FULL) {
            word = "full";
        }
        sendMoveResult(serial, op, word);
    }

    void ConfigManagerView::sendMoveResult(std::uint64_t argWrite, const std::string& argOp, const char* argOutcome) {
        // The page matches the outcome to the move it sent by the opening and the move's number, and
        // learns whether a place to return to is kept now.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        auto* actor = loaded.id > 0 ? editorActor(loaded.id) : nullptr;
        const auto result = Json{{"opening", std::to_string(opening)}, {"write", std::to_string(argWrite)}, {"op", argOp},
            {"outcome", argOutcome}, {"canReturn", actor && NpcTravel::hasReturn(actor->GetFormID())}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        api(prisma)->InteropCall(view, MOVE_RESULT_FUNCTION, result.c_str());
    }

    void ConfigManagerView::mcmCommand(const nlohmann::json& argCommand, bool argCurrent) {
        // Game thread, where setConfigKey and the faction export must run. The page names a setting
        // of the MCM page and a value of its kind; the native then checks the value as it does for
        // the MCM and returns the same code, which the page turns into the MCM's messages.
        const auto serial = LoadEpoch::parseToken(textOf(argCommand, "write"));
        if (serial <= mcmWrite) {
            return;
        }
        mcmWrite = serial;
        const auto  op = textOf(argCommand, "op");
        const auto  setting = textOf(argCommand, "setting");
        const auto& value = member(argCommand, "value");
        const auto  keyCode = wholeNumber(value);
        const char* outcome = "done";
        std::int32_t code = 0;
        if (op == "read" || op == "factionProgress") {
            // Reads change nothing; the values below are the answer.
        } else if (!argCurrent) {
            outcome = "not_sent";
        } else if (op == "setKey" && isMcmSetting(MCM_KEYS, setting) && keyCode && *keyCode >= 0 &&
                   (*keyCode <= MAX_KEYBOARD_CODE || (Config::get().vr && *keyCode >= Config::FIRST_VR_KEY && *keyCode <= Config::LAST_VR_KEY))) {
            code = Papyrus::setConfigKey(nullptr, setting, static_cast<std::int32_t>(*keyCode));
        } else if (op == "setFlag" && isMcmSetting(MCM_FLAGS, setting) && value.is_boolean()) {
            code = Papyrus::setConfigFlag(nullptr, setting, value.get<bool>()) ? 1 : 0;
        } else if (op == "setNumber" && isMcmSetting(MCM_NUMBERS, setting) && value.is_number()) {
            code = Papyrus::setConfigNumber(nullptr, setting, value.get<float>());
        } else if (op == "setText" && isMcmSetting(MCM_TEXTS, setting) && value.is_string() &&
                   value.get_ref<const std::string&>().size() <= MAX_MCM_TEXT_LENGTH) {
            code = Papyrus::setConfigText(nullptr, setting, value.get<std::string>());
        } else if (op == "factionStart") {
            // The MCM's Send All Factions: the export runs on its own; the page only follows its progress.
            Papyrus::startFactionExport(nullptr);
        } else {
            outcome = "invalid";
        }
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const auto result = Json{{"opening", std::to_string(opening)}, {"write", std::to_string(serial)}, {"op", op},
            {"setting", Text::limit(setting, MAX_LABEL_LENGTH)}, {"outcome", outcome}, {"code", code}, {"values", mcmValues()}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        api(prisma)->InteropCall(view, MCM_RESULT_FUNCTION, result.c_str());
    }

    nlohmann::json ConfigManagerView::mcmValues() {
        // The MCM's own getters: a setting saved this session for the next start shows its saved value.
        Json values = {{"keys", Json::object()}, {"flags", Json::object()}, {"numbers", Json::object()}, {"texts", Json::object()}};
        for (const auto name : MCM_KEYS) {
            const std::string setting(name);
            values["keys"][setting] = {{"value", static_cast<std::int64_t>(Papyrus::getConfigNumber(nullptr, setting))},
                {"default", Papyrus::getConfigKeyDefault(nullptr, setting)}};
        }
        for (const auto name : MCM_FLAGS) {
            const std::string setting(name);
            values["flags"][setting] = {{"value", Papyrus::getConfigFlag(nullptr, setting)}, {"default", Papyrus::getConfigFlagDefault(nullptr, setting)}};
        }
        for (const auto name : MCM_NUMBERS) {
            const std::string setting(name);
            values["numbers"][setting] = {{"value", Papyrus::getConfigNumber(nullptr, setting)},
                {"default", Papyrus::getConfigNumberDefault(nullptr, setting)}};
        }
        for (const auto name : MCM_TEXTS) {
            const std::string setting(name);
            values["texts"][setting] = {{"value", Text::limit(Papyrus::getConfigText(nullptr, setting), MAX_MCM_TEXT_LENGTH)},
                {"default", Text::limit(Papyrus::getConfigTextDefault(nullptr, setting), MAX_MCM_TEXT_LENGTH)}};
        }
        // Keyboard keys the game's own controls use, by code, so the page asks before taking one, as
        // SkyUI's key dialog does.
        auto controls = Json::object();
        if (const auto* controlMap = RE::ControlMap::GetSingleton()) {
            for (std::uint32_t keyCode = 1; keyCode <= static_cast<std::uint32_t>(MAX_KEYBOARD_CODE); ++keyCode) {
                const auto control = controlMap->GetUserEventName(keyCode, RE::INPUT_DEVICE::kKeyboard);
                if (!control.empty()) {
                    controls[std::to_string(keyCode)] = Text::limit(std::string(control), MAX_LABEL_LENGTH);
                }
            }
        }
        values["controls"] = std::move(controls);
        values["status"] = {{"version", Text::limit(Papyrus::getChimVersion(nullptr), MAX_LABEL_LENGTH)},
            {"connected", Papyrus::isServerConnected(nullptr)}, {"prisma", Papyrus::isDependencyLoaded(nullptr, "PrismaUI")},
            {"betterFacialAnimations", Papyrus::isDependencyLoaded(nullptr, "BetterFacialAnimations")},
            {"dcmf", Papyrus::isDependencyLoaded(nullptr, "DCMF")}};
        values["faction"] = Papyrus::getFactionExportProgress(nullptr);
        values["factionMessage"] = Text::limit(Papyrus::getFactionExportMessage(nullptr), MAX_TEXT_LENGTH);
        return values;
    }

    void ConfigManagerView::readSchedules(std::uint64_t argRequest) {
        // Read only: chim accepts schedule writes from its own web pages only (SameOriginRequest,
        // npc-schedules), so the plugin never adds, changes or switches off a schedule.
        if (!isUuid(session.playthroughId)) {
            sendRelation(SideRead::SCHEDULES, argRequest, "error");
            return;
        }
        const auto npc = loaded.id;
        const auto path = std::string(EDIT_PATH) + "npc-schedules/" + session.playthroughId + "/" + std::to_string(npc);
        fetchRelation(path, SideRead::SCHEDULES, [npc, playthrough = session.playthroughId](const ApiResponse& argResponse) {
            const auto& body = argResponse.body;
            const auto& items = member(body, "items");
            const auto most = wholeNumber(member(body, "max"));
            if (argResponse.status != 200 || !body.is_object()) {
                sendRelation(SideRead::SCHEDULES, schedulesRequest, "error");
                return;
            }
            // The answer must be of exactly this playthrough and NPC.
            if (textOf(body, "playthrough_id") != playthrough || recordId(member(body, "character_id")) != npc || !items.is_array() ||
                items.size() > MAX_SCHEDULES || !most || *most < 0 || *most > static_cast<std::int64_t>(MAX_SCHEDULES)) {
                sendRelation(SideRead::SCHEDULES, schedulesRequest, "malformed");
                return;
            }
            // Each schedule is copied field by field and checked against the server's own limits.
            auto schedules = Json::array();
            for (const auto& item : items) {
                const auto& name = member(item, "name");
                const auto kind = textOf(item, "kind");
                const auto destination = textOf(item, "destination_key");
                const auto arrive = wholeNumber(member(item, "arrive_minute"));
                const auto travel = wholeNumber(member(item, "travel_minutes"));
                const auto duration = wholeNumber(member(item, "duration_minutes"));
                const auto& enabled = member(item, "enabled");
                const bool isValid = isDecimalId(member(item, "schedule_id")) && name.is_string() &&
                    characterCount(name.get_ref<const std::string&>()) <= SCHEDULE_NAME_CHARACTERS &&
                    name.get_ref<const std::string&>().size() <= SCHEDULE_NAME_CHARACTERS * 4 && (kind == "visit" || kind == "stay") &&
                    !destination.empty() && destination.size() <= MAX_DESTINATION_KEY_LENGTH && arrive && *arrive >= 0 &&
                    *arrive < MINUTES_PER_DAY && travel && *travel >= 0 && *travel <= MAX_TRAVEL_MINUTES && duration && *duration >= 1 &&
                    *travel + *duration <= MINUTES_PER_DAY && enabled.is_boolean();
                if (!isValid) {
                    sendRelation(SideRead::SCHEDULES, schedulesRequest, "malformed");
                    return;
                }
                schedules.push_back({{"id", member(item, "schedule_id")}, {"name", name}, {"kind", kind}, {"destination", destination},
                    {"arrive", *arrive}, {"travel", *travel}, {"duration", *duration}, {"enabled", enabled}, {"conflict", textOf(item, "conflict")}, {"status", textOf(item, "runtime_status")}});
            }
            // Keep read-only game observations separate from the editable CHIM count and IDs.
            auto native = Json::array();
            const auto& rows = member(body, "skyrim");
            if (rows.is_array() && rows.size() <= 48) {
                for (const auto& row : rows) {
                    const auto minute = wholeNumber(member(row, "minute"));
                    const auto label = textOf(row, "label");
                    const auto detail = textOf(row, "detail");
                    if (minute && *minute >= 0 && *minute <= 1440 && !label.empty() && label.size() <= 256 && detail.size() <= 512) {
                        native.push_back({{"arrive", *minute}, {"label", label}, {"detail", detail}});
                    }
                }
            }
            sendRelation(SideRead::SCHEDULES, schedulesRequest, "ready", {{"schedules", std::move(schedules)}, {"max", *most},
                {"skyrim", std::move(native)}, {"availability", textOf(body, "availability")}});
        });
    }

    void ConfigManagerView::readHistory(const nlohmann::json& argCommand, std::uint64_t argRequest) {
        // Events are added by injectHistory(); deleting one is offered in the web settings only. The
        // NPC is the one the editor shows and the playthrough the one of the game the window was
        // opened in.
        const auto offset = wholeNumber(member(argCommand, "offset")).value_or(-1);
        if (offset < 0 || offset > 1000000 || offset % static_cast<std::int64_t>(HISTORY_PAGE_SIZE) != 0 || !isUuid(session.playthroughId)) {
            sendRelation(SideRead::HISTORY, argRequest, "error");
            return;
        }
        const auto npc = loaded.id;
        const auto path = std::string(EDIT_PATH) + "npc-history/" + session.playthroughId + "/" + std::to_string(npc) +
            "?limit=" + std::to_string(HISTORY_PAGE_SIZE) + "&offset=" + std::to_string(offset);
        fetchRelation(path, SideRead::HISTORY, [npc, offset, playthrough = session.playthroughId](const ApiResponse& argResponse) {
            if (argResponse.status == 404 && textOf(argResponse.body, "error") == "not_found") {
                // The playthrough or the NPC is not stored on the server.
                sendRelation(SideRead::HISTORY, historyRequest, "missing");
                return;
            }
            const auto& body = argResponse.body;
            const auto& items = member(body, "items");
            const auto total = wholeNumber(member(body, "total"));
            if (argResponse.status != 200 || !body.is_object()) {
                sendRelation(SideRead::HISTORY, historyRequest, "error");
                return;
            }
            // The answer must be of exactly this playthrough, NPC and page.
            if (textOf(body, "playthrough_id") != playthrough || recordId(member(body, "character_id")) != npc ||
                wholeNumber(member(body, "offset")) != offset || !items.is_array() || items.size() > HISTORY_PAGE_SIZE ||
                !total || *total < 0) {
                sendRelation(SideRead::HISTORY, historyRequest, "malformed");
                return;
            }
            // Each event is copied field by field. Its text is cut for display only; a missing text
            // stays null and is shown as such.
            auto events = Json::array();
            for (const auto& item : items) {
                const auto id = wholeNumber(member(item, "id"));
                const auto type = textOf(item, "event_type");
                const auto time = textOf(item, "recorded_at");
                const auto& text = member(item, "text");
                if (!id || *id <= 0 || !(text.is_null() || text.is_string())) {
                    sendRelation(SideRead::HISTORY, historyRequest, "malformed");
                    return;
                }
                const bool isKnown = std::find(HISTORY_TYPES.begin(), HISTORY_TYPES.end(), type) != HISTORY_TYPES.end();
                const auto recipients = wholeNumber(member(item, "recipient_count"));
                events.push_back({{"id", *id}, {"type", isKnown ? type : std::string("other")},
                    {"time", time.size() <= MAX_TIME_LENGTH ? time : std::string()},
                    {"text", text.is_string() ? Json(Text::limit(text.get<std::string>(), HISTORY_TEXT_LENGTH)) : Json()},
                    {"recipients", recipients && *recipients > 0 && *recipients <= 100 ? Json(*recipients) : Json()}});
            }
            sendRelation(SideRead::HISTORY, historyRequest, "ready", {{"events", std::move(events)}, {"total", *total},
                {"offset", offset}, {"pageSize", HISTORY_PAGE_SIZE}});
        });
    }

    void ConfigManagerView::fetchRelation(const std::string& argPath, SideRead argKind, AnswerHandler argOnAnswer) {
        // Like fetch(), with the number of the side read added to what the answer must still find
        // unchanged. A close, a load, another NPC in the editor and a newer read of the same kind
        // each drop the answer. No page call or engine read happens on the HTTP worker.
        const auto origin = session;
        const auto originOpening = opening;
        const auto originRequest = request;
        const auto originPage = generation;
        const auto originSide = latestSideRead(argKind);
        const bool queued = ApiClient::get().get(argPath,
            [origin, originOpening, originRequest, originPage, originSide, argKind, onAnswer = std::move(argOnAnswer)](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, origin, originOpening, originRequest, originPage, originSide, argKind, onAnswer]() {
                    if (!isOpen || opening != originOpening || request != originRequest || generation != originPage ||
                        latestGeneration.load() != originPage || !LoadEpoch::matches(origin) || latestSideRead(argKind) != originSide) {
                        return;
                    }
                    onAnswer(response);
                });
            }, origin.localEpoch);
        if (!queued) {
            sendRelation(argKind, originSide, "error");
        }
    }

    void ConfigManagerView::save(const nlohmann::json& argCommand) {
        // One save at a time, also across a close, and only of what the completed read showed as
        // editable. Nothing is sent for a record whose last save has an unknown outcome.
        const auto serial = write;
        if (pendingWrite != 0 || pendingProfileWrite != 0) {
            sendSaveResult(serial, "busy");
            return;
        }
        if (!WRITE_AVAILABLE) {
            sendSaveResult(serial, "unavailable");
            return;
        }
        WriteIntent intent;
        if (!buildWrite(argCommand, intent)) {
            spdlog::warn("config_manager_save_refused reason=not_allowed");
            sendSaveResult(serial, "invalid");
            return;
        }
        if (isFenced(loaded.owner)) {
            sendSaveResult(serial, "unreconciled");
            return;
        }
        // What the answer must still find unchanged is kept with the save in flight. The answer is
        // judged on the worker from the intent alone; the send check holds the admission number and
        // page load of this moment.
        const auto token = ++lastWriteToken;
        const auto originPage = generation;
        const auto admitted = admission.load();
        pendingWrite = token;
        pendingOpening = opening;
        pendingRequest = loaded.request;
        pendingPage = originPage;
        pendingSerial = serial;
        pendingSession = session;
        pendingOwner = loaded.owner;
        auto path = intent.path;
        auto body = intent.body;
        // A saved open mic or speech setting is read again by open mic, so it applies without a restart.
        const bool speechSetting = intent.kind == "global" && intent.key.starts_with("speech.");
        const bool queued = queueWrite(path, std::move(body),
            [token, speechSetting, intent = std::move(intent)](const ApiResponse& argResponse) {
                const auto* outcome = outcomeOf(argResponse, argResponse.status == 200 && isAcknowledged(intent, argResponse.body));
                const int status = argResponse.status;
                if (speechSetting && argResponse.status == 200) {
                    OpenMic::get().refreshSettings("settings_saved");
                } else if (intent.kind == "global" && intent.key.starts_with("conversations.") && argResponse.status == 200) {
                    ServerHandshake::get().refreshConversations(true);
                }
                ViewSupport::onGameThread([token, outcome, status]() { finishWrite(token, outcome, status); });
            },
            session.localEpoch,
            [admitted, originPage]() { return admission.load() == admitted && latestGeneration.load() == originPage; });
        if (!queued) {
            pendingWrite = 0;
            sendSaveResult(serial, "not_sent");
        }
    }

    void ConfigManagerView::finishWrite(std::uint64_t argToken, const char* argOutcome, int argStatus) {
        // The fence is set whether or not the window is still there: an unconfirmed save stays
        // unconfirmed after a close. The page is told only while the opening, read, page load, game
        // and record the save was made for are all unchanged.
        if (argToken != pendingWrite) {
            return;
        }
        pendingWrite = 0;
        if (std::string_view(argOutcome) == "unknown") {
            fence(pendingOwner, pendingRequest);
        }
        const bool current = isOpen && opening == pendingOpening && request == pendingRequest && generation == pendingPage &&
            latestGeneration.load() == pendingPage && LoadEpoch::matches(pendingSession) &&
            loaded.request == pendingRequest && loaded.owner == pendingOwner;
        if (!current) {
            spdlog::info("config_manager_save_answer_unshown outcome={} status={}", argOutcome, argStatus);
            return;
        }
        sendSaveResult(pendingSerial, argOutcome);
    }

    bool ConfigManagerView::buildWrite(const nlohmann::json& argCommand, WriteIntent& argIntent) {
        // The page chooses among seven fixed kinds of save and names the read its values came from. That
        // read must be the completed one, so a control of an earlier record changes nothing. The path
        // is built here from the record or key that read showed, and the body holds only checked values.
        const auto kind = textOf(argCommand, "kind");
        const auto key = textOf(argCommand, "key");
        const auto id = recordId(member(argCommand, "id"));
        const auto& value = member(argCommand, "value");
        const auto& expected = member(argCommand, "expected");
        if (loaded.request == 0 || loaded.request != request || textOf(argCommand, "request") != std::to_string(loaded.request)) {
            return false;
        }
        if (kind == "global" || kind == "globalReset") {
            // A reset removes the stored value so the default applies again. It is offered for the
            // connector choices only, and only over a value the read showed as stored. A connector
            // choice may name nothing but a connector the server listed, or 0 where that means none.
            const bool isReset = kind == "globalReset";
            const auto& stored = member(expected, "value");
            const auto choices = loaded.connectorChoices.find(key);
            const bool isChoice = choices != loaded.connectorChoices.end();
            const auto mode = loaded.chatModes.find(key);
            if (loaded.owner == "globals" && mode != loaded.chatModes.end()) {
                // Global chat modes are records. Zero in the selector clears their connector.
                const auto chosen = wholeNumber(value);
                if (isReset || !isChoice || !chosen || !choices->second.contains(*chosen)) {
                    return false;
                }
                argIntent.kind = "record";
                argIntent.id = mode->second;
                argIntent.idColumn = "id";
                argIntent.path = std::string(EDIT_PATH) + "chat-mode/" + std::to_string(mode->second);
                argIntent.body = {{"connector_id", *chosen == 0 ? Json() : value}};
                argIntent.columns["connector_id"] = argIntent.body.at("connector_id");
                return true;
            }
            if (loaded.owner != "globals" || !loaded.globalKeys.contains(key) ||
                !member(expected, "present").is_boolean() || !(stored.is_null() || isScalar(stored))) {
                return false;
            }
            if (isReset) {
                if (!isChoice || member(expected, "present") != true) {
                    return false;
                }
            } else {
                const auto chosen = wholeNumber(value);
                if (!isScalar(value) || (isChoice && !(chosen && choices->second.contains(*chosen)))) {
                    return false;
                }
            }
            argIntent.kind = "global";
            argIntent.key = key;
            argIntent.present = !isReset;
            argIntent.value = isReset ? Json() : value;
            argIntent.path = std::string(EDIT_PATH) + "config/" + key;
            argIntent.body = {{"present", !isReset}, {"expected", {{"present", member(expected, "present")}, {"value", stored}}}};
            if (!isReset) {
                argIntent.body["value"] = value;
            }
            return true;
        }
        const bool isProfile = kind == "profile" || kind == "profileSetting";
        if (!id || *id != loaded.id || loaded.owner != (isProfile ? "profile:" : "npc:") + std::to_string(*id)) {
            return false;
        }
        const auto recordPath = std::string(EDIT_PATH) + (isProfile ? "profile/" : "npc/") + std::to_string(*id);
        argIntent.id = *id;
        argIntent.idColumn = isProfile ? "id" : "character_id";
        if (kind == "profileSetting" || kind == "npcSetting") {
            const auto& present = member(argCommand, "present");
            if (!loaded.settingKeys.contains(key) || !present.is_boolean() || !expected.is_string() ||
                !isRevision(expected.get_ref<const std::string&>()) || (present.get<bool>() && !isScalar(value))) {
                return false;
            }
            argIntent.kind = "setting";
            argIntent.key = key;
            argIntent.present = present.get<bool>();
            argIntent.value = argIntent.present ? value : Json();
            argIntent.path = recordPath + "/settings/" + key;
            argIntent.body = {{"present", present}, {"expected", expected}};
            if (argIntent.present) {
                argIntent.body["value"] = value;
            }
            return true;
        }
        if (kind == "npcFavorite") {
            const auto& favorite = member(argCommand, "favorite");
            if (!loaded.columns.contains("npc_favorite") || !favorite.is_boolean() || !expected.is_boolean()) {
                return false;
            }
            argIntent.kind = "favorite";
            argIntent.value = favorite.get<bool>() ? 1 : 0;
            argIntent.path = recordPath + "/favorite";
            argIntent.body = {{"favorite", favorite}, {"expected", expected}};
            return true;
        }
        const auto& columns = member(argCommand, "columns");
        if ((kind != "profile" && kind != "npc") || !columns.is_object() || columns.empty() || columns.size() > 16) {
            return false;
        }
        // Only the changed columns are sent, each one shown as editable by the completed read and
        // checked by name and type. Metadata is never among them, so a save here cannot replace
        // settings or plugin data stored beside the record. The server does not compare the previous
        // value of these columns: the last save wins.
        argIntent.kind = "record";
        argIntent.body = Json::object();
        for (const auto& [column, change] : columns.items()) {
            if (!loaded.columns.contains(column) || column == "npc_favorite") {
                return false;
            }
            const bool isText = change.is_string() && change.get_ref<const std::string&>().size() <= MAX_TEXT_LENGTH;
            Json stored = change;
            bool allowed = false;
            if (isProfile && column == "label") {
                allowed = isText && !change.get_ref<const std::string&>().empty() && change.get_ref<const std::string&>().size() <= MAX_LABEL_LENGTH;
            } else if (isProfile && column == "prompt") {
                allowed = isText;
            } else if (isProfile) {
                std::size_t index = 0;
                while (index < PROFILE_CONNECTORS.size() && column != PROFILE_CONNECTORS[index].first) {
                    ++index;
                }
                allowed = index < PROFILE_CONNECTORS.size() && (change.is_null() || recordId(change));
            } else if (column == "profile_id") {
                const auto profile = recordId(change);
                allowed = change.is_null() || (profile && loaded.profileIds.contains(*profile));
            } else if (column == "lock_profile") {
                allowed = change.is_boolean();
                stored = allowed && change.get<bool>() ? 1 : 0;
            } else if (column == VOICE_TYPE_COLUMN) {
                allowed = isText && change.get_ref<const std::string&>().size() <= MAX_LABEL_LENGTH &&
                    change.get_ref<const std::string&>().find_first_of("\r\n") == std::string::npos;
            } else if (column == VOICE_FILTER_COLUMN) {
                allowed = change.is_string() && loaded.voiceFilters.contains(change.get<std::string>());
            } else {
                for (const auto* text : NPC_TEXT_COLUMNS) {
                    allowed = allowed || (isText && column == text);
                }
            }
            if (!allowed) {
                return false;
            }
            argIntent.body[column] = stored;
            argIntent.columns[column] = stored;
        }
        argIntent.path = recordPath;
        return true;
    }

    bool ConfigManagerView::isAcknowledged(const WriteIntent& argIntent, const nlohmann::json& argAnswer) {
        // Each route answers in its own shape (server: api/v1/editing/index.php). A setting answer has
        // no owner field: the save went to the owner's own path, so the key and the stored value are
        // what is compared. An answer that does not hold the saved values confirms nothing.
        const auto& item = member(argAnswer, "item");
        if (argIntent.kind == "global") {
            // A reset is confirmed by the default being in use again; a value by being the stored one.
            if (!argIntent.present) {
                return textOf(item, "key") == argIntent.key && textOf(item, "source") == "default";
            }
            return textOf(item, "key") == argIntent.key && member(item, "value") == argIntent.value && textOf(item, "source") == "global";
        }
        if (argIntent.kind == "setting") {
            const auto& settings = member(argAnswer, "settings");
            if (!settings.is_array() || settings.size() > MAX_SETTINGS) {
                return false;
            }
            for (const auto& definition : settings) {
                if (textOf(definition, "key") != argIntent.key) {
                    continue;
                }
                const auto& override = member(definition, "override");
                return member(override, "present") == Json(argIntent.present) && isRevision(textOf(override, "revision")) &&
                    (!argIntent.present || (member(override, "valid") == true && member(override, "value") == argIntent.value));
            }
            return false;
        }
        if (recordId(member(item, argIntent.idColumn)) != argIntent.id) {
            return false;
        }
        if (argIntent.kind == "favorite") {
            return member(item, "npc_favorite") == argIntent.value && member(argAnswer, "changed").is_boolean();
        }
        for (const auto& [column, saved] : argIntent.columns.items()) {
            if (!item.contains(column)) {
                return false;
            }
            // An emptied text may come back as no value; the read shows both as empty.
            const auto& stored = member(item, column.c_str());
            if (stored != saved && !(saved == Json("") && stored.is_null())) {
                return false;
            }
        }
        return !argIntent.columns.empty();
    }

    bool ConfigManagerView::queueWrite(const std::string& argPath, nlohmann::json argBody, ApiClient::Callback argCallback,
        std::uint64_t argEpoch, std::function<bool()> argCanSend) {
        // Close, record changes and load changes withdraw pending saves before they reach the server.
        return ApiClient::get().patch(argPath, std::move(argBody), std::move(argCallback), argEpoch, std::move(argCanSend));
    }

    void ConfigManagerView::fence(const std::string& argOwner, std::uint64_t argRequest) {
        // Bounded: when the list is full, everything is fenced instead of forgetting one.
        if (!fences.contains(argOwner) && fences.size() >= MAX_FENCES) {
            fenceOverflow = true;
            spdlog::error("config_manager_fence_overflow");
            return;
        }
        fences[argOwner] = argRequest;
        spdlog::warn("config_manager_save_unconfirmed owner={}", argOwner);
    }

    bool ConfigManagerView::isFenced(const std::string& argOwner) {
        return fenceOverflow || fences.contains(argOwner);
    }

    void ConfigManagerView::reconcile(const std::string& argOwner) {
        // Requests are sent one at a time in order, so a read that started after the fenced save was
        // queued was sent after that save was answered or given up. An earlier read proves nothing.
        const auto found = fences.find(argOwner);
        if (found != fences.end() && request > found->second && pendingWrite == 0) {
            fences.erase(found);
        }
    }

    std::string ConfigManagerView::readingOwner() {
        if (reading == "globals") {
            return "globals";
        }
        return (reading == "profile" || reading == "npc") && readingId > 0 ? reading + ":" + std::to_string(readingId) : std::string();
    }

    void ConfigManagerView::sendState(const char* argStatus, const nlohmann::json& argData) {
        // Receipts travel as text, because JavaScript numbers lose precision above 2^53.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        // The page only says the read failed, so the log names which one.
        if (std::string_view(argStatus) == "error") {
            spdlog::warn("config_read_failed what={} id={}", reading, readingId);
        }
        // "write" lets a reloaded page continue the save numbers. "fenced" is true while the record
        // this read is of has a save of unknown outcome that no later read has cleared.
        const auto owner = readingOwner();
        const auto state = Json{{"opening", std::to_string(opening)}, {"request", std::to_string(request)},
            {"write", std::to_string(write)}, {"status", argStatus},
            {"what", reading}, {"id", readingId}, {"tab", startTab}, {"canSave", WRITE_AVAILABLE},
            {"fenced", !owner.empty() && isFenced(owner)}, {"data", argData}}
                               .dump(-1, ' ', false, Json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_STATE_FUNCTION, state.c_str());
    }

    void ConfigManagerView::sendSaveResult(std::uint64_t argWrite, const char* argOutcome) {
        // The page matches the answer to the save it sent by the opening and the save's number.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const auto result = Json{{"opening", std::to_string(opening)}, {"write", std::to_string(argWrite)}, {"outcome", argOutcome}}.dump();
        api(prisma)->InteropCall(view, SAVE_RESULT_FUNCTION, result.c_str());
    }

    void ConfigManagerView::sendRelation(SideRead argKind, std::uint64_t argRequest, const char* argStatus, const nlohmann::json& argData) {
        // The page matches the answer to the read it sent by the opening, the kind and the number.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const char* what = argKind == SideRead::HISTORY ? "history" : "schedules";
        const auto answer = Json{{"opening", std::to_string(opening)}, {"request", std::to_string(argRequest)},
            {"what", what}, {"status", argStatus}, {"data", argData}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_RELATION_FUNCTION, answer.c_str());
    }

    void ConfigManagerView::close() {
        // The page's receipts are retired before it is hidden, so a late answer cannot fill it again.
        // A save still waiting in the queue is withdrawn by the new admission number. One already
        // sent cannot be recalled: it stays the save in flight, and finishWrite() fences its record
        // unless the answer confirms or refuses it.
        if (pendingWrite != 0) {
            spdlog::warn("config_manager_closed_during_save");
        }
        sendState("closed");
        ++opening;
        ++request;
        admission.fetch_add(1);
        if (prisma && view) {
            api(prisma)->Unfocus(view);
            api(prisma)->Hide(view);
        }
        isOpen = false;
        session = {};
        reading.clear();
        readingId = 0;
        loaded = {};
        // The next opening numbers its side reads from the start again.
        historyRequest = 0;
        schedulesRequest = 0;
        // The page counts history events and profile actions from 1 again after a close or reload.
        injectWrite = 0;
        profileWrite = 0;
        moveWrite = 0;
        mcmWrite = 0;
        presetRevisions.clear();
        copyProfile = 0;
        copyKey.clear();
        copyDigest.clear();
    }

    void ConfigManagerView::onGameEnding() {
        // Called through the existing save invalidation on the game thread.
        close();
    }
}
