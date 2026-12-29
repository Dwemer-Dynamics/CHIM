// Read profiles and handle creation, deletion, override copies and presets.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "core/Text.h"
#include "ui/ViewSupport.h"

#include <algorithm>
#include <map>
#include <set>
#include <string_view>
#include <utility>

namespace chim {
    using namespace configView;

    namespace {
        // A name the server keeps on one line: not blank and without control characters.
        bool isLineName(std::string_view argText, std::size_t argCharacters) {
            const bool hasControl = std::any_of(argText.begin(), argText.end(),
                [](char argByte) { return static_cast<unsigned char>(argByte) < 0x20 || argByte == 0x7F; });
            return !hasControl && argText.find_first_not_of(' ') != std::string_view::npos && argText.size() <= argCharacters * 4 &&
                characterCount(argText) <= argCharacters;
        }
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
        sendToPage(PROFILE_RESULT_FUNCTION, result.c_str());
    }
}
