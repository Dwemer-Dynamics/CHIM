// Plugins window. See PluginsView.h. Built like DiariesView: HTTP callbacks keep their opening and
// receipt, so an answer can never fill a later read, another plugin's form or a reopened window.
#include "ui/PluginsView.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/plugins/ChimCppApi.h"
#include "features/plugins/PluginSync.h"
#include "net/ApiClient.h"
#include "ui/BrowserView.h"
#include "ui/MasterMenuView.h"
#include "ui/ViewSupport.h"
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>
#include "ui/PrismaUI_API.h"
#include <nlohmann/json.hpp>
#include <filesystem>
#include <regex>
#include <set>
#include <string_view>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        // Setting types the server's form may name (PluginSettings); a form with another type is refused.
        const std::set<std::string, std::less<>> SETTING_TYPES{"string", "text", "integer", "number", "boolean", "enum", "secret",
            "llm_connector", "decision_connector", "tts_connector", "stt_connector", "vision_connector"};
        const std::set<std::string, std::less<>> CONNECTOR_KINDS{"llm", "decision", "tts", "stt", "vision"};

        // Keep the SDK type out of the public header.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // A plugin id as the server and the route bridge check it.
        bool isPluginId(const std::string& argId) {
            static const std::regex PLUGIN_ID(R"(^[a-z][a-z0-9]*(-[a-z0-9]+)*$)");
            return argId.size() <= 64 && std::regex_match(argId, PLUGIN_ID);
        }

        // A setting name as the manifest allows it.
        bool isSettingKey(const std::string& argKey) {
            static const std::regex SETTING_KEY(R"(^[a-z][a-z0-9_]{0,63}$)");
            return std::regex_match(argKey, SETTING_KEY);
        }

        // argItem[argKey] as a string, or argFallback when it is missing or not a string.
        std::string textOf(const nlohmann::json& argItem, const char* argKey, std::size_t argLimit, std::string argFallback = {}) {
            const auto found = argItem.find(argKey);
            return found != argItem.end() && found->is_string() ? Text::limit(found->get<std::string>(), argLimit) : std::move(argFallback);
        }

        // A scalar value the page may draw: a boolean, number or string of bounded length; anything else is null.
        nlohmann::json scalarOf(const nlohmann::json& argValue) {
            if (argValue.is_boolean() || argValue.is_number()) {
                return argValue;
            }
            if (argValue.is_string() && argValue.get_ref<const std::string&>().size() <= PluginsView::MAX_TEXT_BYTES) {
                return argValue;
            }
            return nullptr;
        }

        // The decimal receipt of a command, or 0 when it is missing or malformed.
        std::uint64_t receiptOf(const nlohmann::json& argCommand, const char* argKey) {
            const auto found = argCommand.find(argKey);
            return found != argCommand.end() && found->is_string() ? LoadEpoch::parseToken(found->get_ref<const std::string&>()) : 0;
        }

        // Whether argValue may be saved for a setting of argType: null resets it; a secret takes only typed text.
        bool fitsType(const std::string& argType, const nlohmann::json& argValue) {
            if (argValue.is_null()) {
                return true;
            }
            if (argType == "boolean") {
                return argValue.is_boolean();
            }
            if (argType == "integer") {
                return argValue.is_number_integer();
            }
            if (argType == "number") {
                return argValue.is_number();
            }
            if (argType.ends_with("_connector")) {
                return argValue.is_number_integer() && argValue.get<std::int64_t>() >= 0;
            }
            if (!argValue.is_string()) {
                return false;
            }
            const auto& text = argValue.get_ref<const std::string&>();
            return argType == "secret" ? !text.empty() && text.size() <= PluginsView::MAX_SECRET_BYTES : text.size() <= PluginsView::MAX_TEXT_BYTES;
        }

        // The picture URL of a plugin on the configured server, built here rather than taken from the answer.
        std::string imageUrl(const std::string& argId) {
            const auto home = BrowserView::homeUrl();
            return home.ends_with("/ui/") ? home.substr(0, home.size() - 3) + "api/v1/plugins/" + argId + "/image" : std::string();
        }

        // One setting of a form answer, found by key, or null.
        const nlohmann::json* findSetting(const nlohmann::json& argForm, const std::string& argKey) {
            for (const auto& section : argForm["sections"]) {
                for (const auto& setting : section["settings"]) {
                    if (setting["key"] == argKey) {
                        return &setting;
                    }
                }
            }
            return nullptr;
        }
    }

    void PluginsView::init() {
        // No commands are registered when Prisma is unavailable.
        prisma = UiHost::request();
        if (!prisma) {
            return;
        }
        view = api(prisma)->CreateView("CHIM/plugins.html", [](PrismaView argView) {
            UiHost::scalePage(argView);
            const auto next = latestGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([next]() { onDomReady(next); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        api(prisma)->RegisterJSListener(view, "chimPluginsCommand", [](const char* argJson) {
            const auto page = latestGeneration.load();
            const auto epoch = LoadEpoch::ready();
            auto json = Text::from(argJson);
            if (json.size() <= MAX_COMMAND_LENGTH) {
                UiHost::postFromPageCallback([json = std::move(json), page, epoch]() { onCommand(json, page, epoch); });
            }
        });
        spdlog::info("plugins_view_created path=CHIM/plugins.html");
    }

    void PluginsView::onDomReady(std::uint64_t argGeneration) {
        // A newer DOM closes the old opening and requires its own page version answer.
        if (argGeneration <= generation || argGeneration != latestGeneration.load()) {
            return;
        }
        close();
        generation = argGeneration;
        compatible = false;
        const auto check = "String(window.chimPluginsVersion) + '/" + std::to_string(generation) + "'";
        api(prisma)->Invoke(view, check.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                const auto expected = std::string(PAGE_VERSION) + "/" + std::to_string(generation);
                if (generation == latestGeneration.load() && (result == expected || result == "\"" + expected + "\"")) {
                    compatible = true;
                }
            });
        });
    }

    void PluginsView::openFromMenu() {
        // A failed handoff stays closed; it never restores the parent or steals another owner's focus.
        if (!MasterMenuView::releaseFocus()) {
            return;
        }
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); }, openReady);
    }

    void PluginsView::openReady() {
        // Recheck the opening conditions after the document has loaded.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !compatible || generation != latestGeneration.load() || ViewSupport::isGameMenuBlocking() ||
            (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            RE::SendHUDMessage::ShowHUDMessage("Plugins are unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening Plugins.", nullptr, false);
            return;
        }
        session = *current;
        ++opening;
        isOpen = true;
        plugins.clear();
        formPlugin.clear();
        formTypes.clear();
        authorPlugin.clear();
        fenced = false;
        // The first read's receipt goes out with the opening, so the page knows which answer to wait for.
        const auto first = ++request;
        sendState("list", "loading", nullptr);
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            return;
        }
        readList(first);
    }

    void PluginsView::readList(std::uint64_t argRequest) {
        request = argRequest;
        const auto originOpening = opening;
        const auto originPage = generation;
        const bool queued = ApiClient::get().getPluginSummaries([originOpening, argRequest, originPage](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([response = argResponse, originOpening, argRequest, originPage]() {
                if (!isOpen || opening != originOpening || request != argRequest || generation != originPage || latestGeneration.load() != originPage) {
                    return;
                }
                const auto& data = response.body;
                if (response.status != 200 || !data.is_object() || !data.contains("plugins") || !data["plugins"].is_array() ||
                    data["plugins"].size() > MAX_PLUGINS) {
                    spdlog::warn("plugins_list_read_failed status={} {}", response.status, Log::answer(response.body));
                    sendState("list", "error", nullptr);
                    return;
                }
                std::map<std::string, Entry> listed;
                auto list = nlohmann::json::array();
                for (const auto& item : data["plugins"]) {
                    const auto id = item.is_object() ? textOf(item, "id", 65) : std::string();
                    if (!isPluginId(id) || listed.contains(id) || !item.value("enabled", nlohmann::json()).is_boolean()) {
                        spdlog::warn("plugins_list_read_failed reason=malformed_entry");
                        sendState("list", "error", nullptr);
                        return;
                    }
                    Entry entry;
                    entry.enabled = item["enabled"].get<bool>();
                    entry.hasSettings = item.value("has_settings", nlohmann::json()) == true;
                    const auto page = item.value("page", nlohmann::json());
                    auto pageTitle = nlohmann::json();
                    if (page.is_object() && BrowserView::isPluginPagePath(textOf(page, "path", 513)) &&
                        textOf(page, "path", 513).starts_with("plugin/" + id + "/web/")) {
                        entry.pagePath = textOf(page, "path", 513);
                        pageTitle = textOf(page, "title", 60, "Plugin Page");
                    }
                    // The same rule as the server's ManifestReader: a plain path below ingame/ ending in .html or .htm.
                    static const std::regex INGAME_PAGE(R"(^ingame/([A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.html?$)");
                    const auto ingame = textOf(item, "ingame_page", 257);
                    if (ingame.size() <= 256 && std::regex_match(ingame, INGAME_PAGE)) {
                        entry.ingamePage = ingame;
                    }
                    const auto problem = item.value("problem", nlohmann::json());
                    list.push_back({{"id", id}, {"name", textOf(item, "name", 128, id)}, {"version", textOf(item, "version", 40)},
                        {"state", textOf(item, "state", 40)}, {"enabled", entry.enabled}, {"hasSettings", entry.hasSettings},
                        {"image", item.value("image", nlohmann::json()).is_string() ? imageUrl(id) : std::string()},
                        {"pageTitle", pageTitle}, {"hasIngamePage", !entry.ingamePage.empty()},
                        {"problem", problem.is_string() ? nlohmann::json(Text::limit(problem.get<std::string>(), 300)) : nlohmann::json()}});
                    listed.emplace(id, std::move(entry));
                }
                plugins = std::move(listed);
                sendState("list", "ready", {{"plugins", std::move(list)}});
            });
        });
        if (!queued) {
            sendState("list", "error", nullptr);
        }
    }

    nlohmann::json PluginsView::pageForm(const nlohmann::json& argBody, const std::string& argPlugin) {
        // Every field is copied by name and type; one broken rule refuses the whole form.
        const auto refused = nlohmann::json(nlohmann::json::value_t::discarded);
        if (!argBody.is_object() || !argBody.value("plugin", nlohmann::json()).is_object() || argBody["plugin"].value("id", nlohmann::json()) != argPlugin ||
            !argBody.value("sections", nlohmann::json()).is_array() || argBody["sections"].size() > MAX_SECTIONS) {
            return refused;
        }
        const auto& plugin = argBody["plugin"];
        auto sections = nlohmann::json::array();
        std::size_t count = 0;
        for (const auto& section : argBody["sections"]) {
            if (!section.is_object() || !section.value("settings", nlohmann::json()).is_array()) {
                return refused;
            }
            auto settings = nlohmann::json::array();
            for (const auto& setting : section["settings"]) {
                const auto key = setting.is_object() ? textOf(setting, "key", 65) : std::string();
                const auto type = setting.is_object() ? textOf(setting, "type", 40) : std::string();
                if (++count > MAX_SETTINGS || !isSettingKey(key) || !SETTING_TYPES.contains(type)) {
                    return refused;
                }
                nlohmann::json field{{"key", key}, {"type", type}, {"label", textOf(setting, "label", 128, key)},
                    {"description", textOf(setting, "description", 600)}, {"default", type == "secret" ? nlohmann::json() : scalarOf(setting.value("default", nlohmann::json()))}};
                if (type == "secret") {
                    // The server never sends a secret's value; only whether one is saved reaches the page.
                    field["isSet"] = setting.value("is_set", nlohmann::json()) == true;
                } else {
                    field["value"] = scalarOf(setting.value("value", nlohmann::json()));
                }
                for (const char* rule : {"min", "max", "step"}) {
                    if (setting.value(rule, nlohmann::json()).is_number()) {
                        field[rule] = setting[rule];
                    }
                }
                if (setting.value("max_length", nlohmann::json()).is_number_integer()) {
                    field["maxLength"] = setting["max_length"];
                }
                if (type == "enum") {
                    const auto options = setting.value("options", nlohmann::json());
                    if (!options.is_array() || options.size() > MAX_OPTIONS) {
                        return refused;
                    }
                    auto choices = nlohmann::json::array();
                    for (const auto& option : options) {
                        const auto value = option.is_object() ? scalarOf(option.value("value", nlohmann::json())) : nlohmann::json();
                        if (value.is_null()) {
                            return refused;
                        }
                        choices.push_back({{"value", value}, {"label", textOf(option, "label", 128, value.is_string() ? value.get<std::string>() : value.dump())}});
                    }
                    field["options"] = std::move(choices);
                }
                if (type.ends_with("_connector")) {
                    field["connectorKind"] = textOf(setting, "connector_kind", 20);
                }
                // A visibility rule names a boolean or enum setting of the same form and the value(s) that show this one.
                const auto rule = setting.value("visible_if", nlohmann::json());
                if (rule.is_object() && isSettingKey(textOf(rule, "setting", 65))) {
                    if (rule.contains("equals")) {
                        field["visibleIf"] = {{"setting", textOf(rule, "setting", 65)}, {"in", nlohmann::json::array({scalarOf(rule["equals"])})}};
                    } else if (rule.value("in", nlohmann::json()).is_array() && rule["in"].size() <= MAX_OPTIONS) {
                        auto values = nlohmann::json::array();
                        for (const auto& value : rule["in"]) {
                            values.push_back(scalarOf(value));
                        }
                        field["visibleIf"] = {{"setting", textOf(rule, "setting", 65)}, {"in", std::move(values)}};
                    }
                }
                settings.push_back(std::move(field));
            }
            sections.push_back({{"title", textOf(section, "title", 60, "General")}, {"settings", std::move(settings)}});
        }
        auto connectors = nlohmann::json::object();
        const auto choices = argBody.value("connectors", nlohmann::json());
        if (choices.is_object()) {
            for (const auto& [kind, list] : choices.items()) {
                if (!CONNECTOR_KINDS.contains(kind) || !list.is_array() || list.size() > MAX_CONNECTORS) {
                    return refused;
                }
                auto kept = nlohmann::json::array();
                for (const auto& connector : list) {
                    if (!connector.is_object() || !connector.value("id", nlohmann::json()).is_number_integer()) {
                        return refused;
                    }
                    kept.push_back({{"id", connector["id"]}, {"label", textOf(connector, "label", 128, "Connector " + connector["id"].dump())}});
                }
                connectors[kind] = std::move(kept);
            }
        }
        return {{"plugin", {{"id", argPlugin}, {"name", textOf(plugin, "name", 128, argPlugin)}, {"version", textOf(plugin, "version", 40)},
                               {"enabled", plugin.value("enabled", nlohmann::json()) == true}, {"image", plugin.value("image", nlohmann::json()).is_string() ? imageUrl(argPlugin) : std::string()}}},
            {"sections", std::move(sections)}, {"connectors", std::move(connectors)}};
    }

    void PluginsView::readForm(std::uint64_t argRequest, const std::string& argPlugin) {
        request = argRequest;
        const auto originOpening = opening;
        const auto originPage = generation;
        const bool queued = ApiClient::get().getPluginSettings(argPlugin,
            [originOpening, argRequest, originPage, argPlugin](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, originOpening, argRequest, originPage, argPlugin]() {
                    if (!isOpen || opening != originOpening || request != argRequest || generation != originPage || latestGeneration.load() != originPage) {
                        return;
                    }
                    auto form = response.status == 200 ? pageForm(response.body, argPlugin) : nlohmann::json(nlohmann::json::value_t::discarded);
                    if (form.is_discarded()) {
                        spdlog::warn("plugins_form_read_failed plugin={} status={} {}", argPlugin, response.status, Log::answer(response.body));
                        sendState("form", "error", {{"plugin", argPlugin}});
                        return;
                    }
                    formPlugin = argPlugin;
                    formTypes.clear();
                    for (const auto& section : form["sections"]) {
                        for (const auto& setting : section["settings"]) {
                            formTypes[setting["key"].get<std::string>()] = setting["type"].get<std::string>();
                        }
                    }
                    fenced = false;
                    sendState("form", "ready", std::move(form));
                });
            });
        if (!queued) {
            sendState("form", "error", {{"plugin", argPlugin}});
        }
    }

    void PluginsView::saveForm(std::uint64_t argWrite, const std::string& argPlugin, const nlohmann::json& argValues) {
        // Only keys of the form read last, each with a value of its type; the server checks the rules again.
        write = argWrite;
        if (writing) {
            sendState("save", "busy", {{"plugin", argPlugin}});
            return;
        }
        if (argPlugin != formPlugin || fenced || !argValues.is_object() || argValues.empty() || argValues.size() > MAX_SETTINGS) {
            sendState("save", fenced ? "unknown" : "invalid", {{"plugin", argPlugin}});
            return;
        }
        for (const auto& [key, value] : argValues.items()) {
            const auto type = formTypes.find(key);
            if (type == formTypes.end() || !fitsType(type->second, value)) {
                sendState("save", "invalid", {{"plugin", argPlugin}});
                return;
            }
        }
        // The answer is checked against what was sent; secrets are kept only as "set" or "cleared".
        std::map<std::string, nlohmann::json> sent;
        for (const auto& [key, value] : argValues.items()) {
            sent[key] = formTypes[key] == "secret" ? nlohmann::json(!value.is_null()) : value;
        }
        writing = true;
        const auto originOpening = opening;
        const auto originPage = generation;
        const bool queued = ApiClient::get().patchPluginSettings(argPlugin, argValues,
            [originOpening, argWrite, originPage, argPlugin, sent = std::move(sent)](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, originOpening, argWrite, originPage, argPlugin, sent]() {
                    if (opening != originOpening) {
                        return;
                    }
                    writing = false;
                    const bool refused = (response.status == 400 || response.status == 403 || response.status == 404 || response.status == 405 ||
                                             response.status == 409) && response.body.is_object() && response.body.value("error", nlohmann::json()).is_string();
                    auto form = response.status == 200 ? pageForm(response.body, argPlugin) : nlohmann::json(nlohmann::json::value_t::discarded);
                    const char* outcome = "unknown";
                    nlohmann::json data{{"plugin", argPlugin}};
                    if (!form.is_discarded()) {
                        // Saved only when every key sent shows its new value (null: the default; a secret: set or cleared).
                        bool echoed = true;
                        for (const auto& [key, value] : sent) {
                            const auto* setting = findSetting(form, key);
                            if (!setting) {
                                echoed = false;
                            } else if (setting->contains("isSet")) {
                                echoed = echoed && (*setting)["isSet"] == value;
                            } else {
                                echoed = echoed && (*setting)["value"] == (value.is_null() ? (*setting)["default"] : value);
                            }
                        }
                        outcome = echoed ? "saved" : "unknown";
                        data["form"] = std::move(form);
                    } else if (refused) {
                        outcome = "refused";
                        data["error"] = Text::limit(response.body["error"].get<std::string>(), 300);
                        auto fields = nlohmann::json::object();
                        const auto given = response.body.value("fields", nlohmann::json());
                        if (given.is_object() && given.size() <= MAX_SETTINGS) {
                            for (const auto& [key, message] : given.items()) {
                                if (sent.contains(key) && message.is_string()) {
                                    fields[key] = Text::limit(message.get<std::string>(), 300);
                                }
                            }
                        }
                        data["fields"] = std::move(fields);
                    } else if (response.withdrawn) {
                        // Only a withdrawn request is known not to have reached the server.
                        outcome = "not_sent";
                    }
                    spdlog::info("plugins_settings_saved plugin={} outcome={} status={} keys={}", argPlugin, outcome, response.status, sent.size());
                    if (std::string_view(outcome) == "unknown") {
                        fenced = formPlugin == argPlugin;
                    } else if (data.contains("form")) {
                        fenced = false;
                    }
                    if (isOpen && write == argWrite && generation == originPage && latestGeneration.load() == originPage) {
                        sendState("save", outcome, std::move(data));
                    }
                });
            });
        if (!queued) {
            writing = false;
            sendState("save", "not_sent", {{"plugin", argPlugin}});
        }
    }

    void PluginsView::setEnabled(std::uint64_t argWrite, const std::string& argPlugin, bool argEnabled) {
        // The switch shows the server's answer, never the wish, so a refusal leaves it as it was.
        write = argWrite;
        if (writing) {
            sendState("toggle", "busy", {{"plugin", argPlugin}});
            return;
        }
        writing = true;
        const auto originOpening = opening;
        const auto originPage = generation;
        const bool queued = ApiClient::get().setPluginEnabled(argPlugin, argEnabled,
            [originOpening, argWrite, originPage, argPlugin, argEnabled](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, originOpening, argWrite, originPage, argPlugin, argEnabled]() {
                    if (opening != originOpening) {
                        return;
                    }
                    writing = false;
                    nlohmann::json data{{"plugin", argPlugin}};
                    const char* outcome = "unknown";
                    const auto plugin = response.body.is_object() ? response.body.value("plugin", nlohmann::json()) : nlohmann::json();
                    if (response.status == 200 && plugin.is_object() && plugin.value("state", nlohmann::json()).is_string()) {
                        const bool enabled = plugin["state"] == "enabled";
                        outcome = enabled == argEnabled ? "saved" : "unknown";
                        if (const auto entry = plugins.find(argPlugin); entry != plugins.end()) {
                            entry->second.enabled = enabled;
                        }
                    } else if ((response.status == 400 || response.status == 403 || response.status == 404 || response.status == 405 ||
                                   response.status == 409) && response.body.is_object() && response.body.value("error", nlohmann::json()).is_string()) {
                        outcome = "refused";
                        data["error"] = Text::limit(response.body["error"].get<std::string>(), 300);
                    } else if (response.withdrawn) {
                        // Only a withdrawn request is known not to have reached the server.
                        outcome = "not_sent";
                    }
                    spdlog::info("plugins_enable_set plugin={} enabled={} outcome={} status={}", argPlugin, argEnabled, outcome, response.status);
                    if (isOpen && write == argWrite && generation == originPage && latestGeneration.load() == originPage) {
                        sendState("toggle", outcome, std::move(data));
                    }
                });
            });
        if (!queued) {
            writing = false;
            sendState("toggle", "not_sent", {{"plugin", argPlugin}});
        }
    }

    void PluginsView::openAuthorPage(std::uint64_t argRequest, const std::string& argPlugin) {
        // The page file must lie in the plugin's own ingame/ folder, after links are followed.
        request = argRequest;
        const auto& entry = plugins.at(argPlugin);
        std::error_code error;
        const auto folder = std::filesystem::weakly_canonical(std::filesystem::path(PluginSync::PLUGINS_FOLDER) / argPlugin / "ingame", error);
        const auto file = error ? std::filesystem::path() :
                                  std::filesystem::weakly_canonical(std::filesystem::path(PluginSync::PLUGINS_FOLDER) / argPlugin / entry.ingamePage, error);
        const auto inside = !error && !folder.empty() && file.native().starts_with(folder.native() + std::filesystem::path::preferred_separator);
        if (!inside || !std::filesystem::is_regular_file(file, error)) {
            spdlog::warn("plugins_page_missing plugin={}", argPlugin);
            sendState("author", "error", {{"plugin", argPlugin}});
            return;
        }
        authorPlugin = argPlugin;
        // From views/CHIM/plugins.html up to Data, then into the plugin's mod folder.
        sendState("author", "ready", {{"plugin", argPlugin}, {"url", "../../../CHIM/Plugins/" + argPlugin + "/" + entry.ingamePage}});
    }

    void PluginsView::callRoute(const std::string& argCall, const nlohmann::json& argCommand) {
        // Only the shown page's own plugin, through the same checks as CHIM_API.CallRoute.
        const auto method = textOf(argCommand, "method", 8);
        const auto path = textOf(argCommand, "path", ChimCppApi::MAX_ROUTE_PATH_BYTES + 1);
        const auto query = argCommand.value("query", nlohmann::json());
        const auto body = argCommand.value("body", nlohmann::json());
        const auto plugin = authorPlugin;
        const auto originOpening = opening;
        const auto answer = [argCall, plugin, originOpening](int argHttpStatus, int argRouteStatus, const std::string& argBodyJson) {
            if (!isOpen || opening != originOpening || authorPlugin != plugin) {
                return;
            }
            auto parsed = argBodyJson.size() <= MAX_ROUTE_ANSWER_BYTES ? nlohmann::json::parse(argBodyJson, nullptr, false) : nlohmann::json();
            sendState("route", "ready", {{"plugin", plugin}, {"call", argCall}, {"httpStatus", argHttpStatus}, {"routeStatus", argRouteStatus},
                                            {"body", parsed.is_discarded() ? nlohmann::json() : std::move(parsed)}});
        };
        const bool sent = (query.is_null() || query.is_object()) && ChimCppApi::get().sendRoute(plugin, method, path, query.is_object() ? query.dump() : std::string(),
            body.is_null() ? std::string() : body.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace), answer, "plugins_page");
        if (!sent) {
            sendState("route", "refused", {{"plugin", plugin}, {"call", argCall}});
        }
    }

    void PluginsView::onCommand(std::string argJson, std::uint64_t argGeneration, std::uint64_t argEpoch) {
        // Close stays available during a load. Reads and writes need the exact ready session and focus.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!isOpen || argGeneration != generation || argGeneration != latestGeneration.load() || !command.is_object() ||
            command.value("opening", nlohmann::json()) != std::to_string(opening)) {
            return;
        }
        const auto action = command.value("action", nlohmann::json());
        if (action == "close") {
            close();
            return;
        }
        if (argEpoch != session.localEpoch || !LoadEpoch::matches(session) || !api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
            return;
        }
        const auto plugin = textOf(command, "plugin", 65);
        const auto entry = plugins.find(plugin);
        if (action == "route") {
            static const std::regex CALL(R"(^[1-9][0-9]{0,15}$)");
            const auto call = textOf(command, "call", 17);
            if (!authorPlugin.empty() && plugin == authorPlugin && std::regex_match(call, CALL)) {
                callRoute(call, command);
            }
            return;
        }
        if (action == "fullPage") {
            if (entry != plugins.end() && entry->second.enabled && !entry->second.pagePath.empty()) {
                const auto path = entry->second.pagePath;
                close();
                BrowserView::openPluginPage(path);
            }
            return;
        }
        if (action == "save" || action == "toggle") {
            const auto next = receiptOf(command, "write");
            if (next <= write || entry == plugins.end()) {
                return;
            }
            if (action == "save") {
                saveForm(next, plugin, command.value("values", nlohmann::json()));
            } else if (command.value("enabled", nlohmann::json()).is_boolean()) {
                setEnabled(next, plugin, command["enabled"].get<bool>());
            }
            return;
        }
        const auto next = receiptOf(command, "request");
        if (next <= request) {
            return;
        }
        if (action == "list") {
            authorPlugin.clear();
            readList(next);
        } else if (action == "form" && entry != plugins.end()) {
            readForm(next, plugin);
        } else if (action == "author" && entry != plugins.end() && !entry->second.ingamePage.empty()) {
            openAuthorPage(next, plugin);
        }
    }

    void PluginsView::sendState(const char* argKind, const char* argStatus, const nlohmann::json& argData) {
        // The receipts and constructed public values are the only things sent to Prisma.
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"request", std::to_string(request)}, {"write", std::to_string(write)},
                {"kind", argKind}, {"status", argStatus}, {"fenced", fenced}, {"data", argData}}
                                   .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            api(prisma)->InteropCall(view, "chimPluginsSetState", state.c_str());
        }
    }

    void PluginsView::close() {
        // Retire the opening before hiding, so a late answer cannot fill the next one. A sent save keeps
        // running on the server; its answer only frees the write slot.
        sendState("closed", "closed", nullptr);
        ++opening;
        if (prisma && view && (isOpen || !REL::Module::IsVR())) {
            if (api(prisma)->HasFocus(view)) {
                api(prisma)->Unfocus(view);
            }
            api(prisma)->Hide(view);
        }
        isOpen = false;
        writing = false;
        session = {};
        plugins.clear();
        formPlugin.clear();
        formTypes.clear();
        authorPlugin.clear();
    }

    void PluginsView::onGameEnding() {
        // Called through the existing save invalidation callback on the game thread.
        close();
    }
}
