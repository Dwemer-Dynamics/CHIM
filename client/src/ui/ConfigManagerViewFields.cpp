// Validate Settings values and build the controls shared by the global, profile and NPC editors.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "core/Text.h"

#include <algorithm>
#include <utility>

namespace chim::configView {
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

    // The number of characters (Unicode code points) of UTF-8 text: every byte that does not
    // continue a character starts one.
    std::size_t characterCount(std::string_view argText) {
        return static_cast<std::size_t>(std::count_if(argText.begin(), argText.end(),
            [](char argByte) { return (static_cast<unsigned char>(argByte) & 0xC0) != 0x80; }));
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
}
