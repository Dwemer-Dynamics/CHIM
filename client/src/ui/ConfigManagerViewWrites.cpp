// Validate saves, queue writes and block further edits to unconfirmed records until a fresh read.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "features/connection/ServerHandshake.h"
#include "features/dialogue/OpenMic.h"
#include "ui/ViewSupport.h"

#include <string_view>
#include <utility>

namespace chim {
    using namespace configView;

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
        // Once the bounded list overflows, every record stays blocked.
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

    void ConfigManagerView::sendSaveResult(std::uint64_t argWrite, const char* argOutcome) {
        // The page matches the answer to the save it sent by the opening and the save's number.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const auto result = Json{{"opening", std::to_string(opening)}, {"write", std::to_string(argWrite)}, {"outcome", argOutcome}}.dump();
        sendToPage(SAVE_RESULT_FUNCTION, result.c_str());
    }
}
