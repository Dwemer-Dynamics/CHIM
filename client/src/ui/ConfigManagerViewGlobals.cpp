// Load global settings and offer the available chat models, connectors and microphones.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "core/Text.h"
#include "features/dialogue/OpenMic.h"

#include <algorithm>
#include <array>
#include <map>
#include <memory>
#include <set>
#include <string_view>
#include <utility>

namespace chim {
    using namespace configView;

    namespace {
        // Global connector settings offered as a choice among the connectors the server lists for them
        // ("choices" of GET /api/v1/edit/config). Every other connector setting stays read only.
        constexpr std::array<std::string_view, 6> CONNECTOR_CHOICE_KEYS = {"stt.connector_id", "player.tts_connector_id",
            "tts.npc_connector_id", "vision.connector_id", "llm.dialogue_fallback_connector_id", "bgl.llm_connector_id"};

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
}
