// Read NPC history and schedules independently of the main editor read and add history events.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "core/Text.h"
#include "ui/ViewSupport.h"

#include <algorithm>
#include <array>
#include <string_view>
#include <utility>

namespace chim {
    using namespace configView;

    namespace {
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
        sendToPage(SET_RELATION_FUNCTION, answer.c_str());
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

    void ConfigManagerView::sendRelation(SideRead argKind, std::uint64_t argRequest, const char* argStatus, const nlohmann::json& argData) {
        // The page matches the answer to the read it sent by the opening, the kind and the number.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const char* what = argKind == SideRead::HISTORY ? "history" : "schedules";
        const auto answer = Json{{"opening", std::to_string(opening)}, {"request", std::to_string(argRequest)},
            {"what", what}, {"status", argStatus}, {"data", argData}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        sendToPage(SET_RELATION_FUNCTION, answer.c_str());
    }
}
