// ai_quest.progress.get and ai_quest.progress.advance. See QuestProgressRpc.h.

#include "features/rpc/QuestProgressRpc.h"

#include "core/LoadEpoch.h"
#include "core/Uuid.h"
#include "features/quests/QuestAssets.h"

#include <algorithm>
#include <array>
#include <charconv>
#include <string_view>
#include <vector>

namespace chim {
    namespace {
        // Exact field sets; a call or a read quest with any other field is refused.
        constexpr std::array<std::string_view, 3> GET_FIELDS = {"playthrough_id", "session_id", "quests"};
        constexpr std::array<std::string_view, 2> READ_QUEST_FIELDS = {"quest_id", "revision"};
        constexpr std::array<std::string_view, 7> ADVANCE_FIELDS = {"playthrough_id", "session_id", "quest_id", "revision", "expected_step",
            "action_id", "event_id"};
        // The fields an advance answer repeats as they were sent.
        constexpr std::array<std::string_view, 4> ADVANCE_SCOPE_FIELDS = {"playthrough_id", "session_id", "quest_id", "revision"};

        // True when argParams is an object with exactly the fields in argFields.
        template <std::size_t COUNT>
        bool hasExactFields(const nlohmann::json& argParams, const std::array<std::string_view, COUNT>& argFields) {
            if (!argParams.is_object() || argParams.size() != COUNT) {
                return false;
            }
            for (const auto field : argFields) {
                if (!argParams.contains(std::string(field))) {
                    return false;
                }
            }
            return true;
        }

        // A canonical lowercase UUID string, or empty.
        std::string uuidField(const nlohmann::json& argParams, const char* argName) {
            const auto& value = argParams.at(argName);
            return value.is_string() && Uuid::isValid(value.get_ref<const std::string&>()) ? value.get<std::string>() : std::string();
        }

        // A JSON integer from argMinimum to argMaximum, or nothing. Floats and booleans are refused.
        std::optional<std::uint32_t> integerField(const nlohmann::json& argParams, const char* argName, std::uint32_t argMinimum,
            std::uint32_t argMaximum) {
            const auto& value = argParams.at(argName);
            if (value.is_number_unsigned()) {
                const auto number = value.get<std::uint64_t>();
                if (number >= argMinimum && number <= argMaximum) {
                    return static_cast<std::uint32_t>(number);
                }
            } else if (value.is_number_integer()) {
                const auto number = value.get<std::int64_t>();
                if (number >= 0 && static_cast<std::uint64_t>(number) >= argMinimum && static_cast<std::uint64_t>(number) <= argMaximum) {
                    return static_cast<std::uint32_t>(number);
                }
            }
            return std::nullopt;
        }

        // A positive event ID in canonical decimal text (no sign, no leading zero, at most the signed
        // 64-bit maximum), or 0.
        std::uint64_t eventIdField(const nlohmann::json& argParams) {
            const auto& value = argParams.at("event_id");
            if (!value.is_string()) {
                return 0;
            }
            const auto& text = value.get_ref<const std::string&>();
            if (text.empty() || text.size() > 19 || text.front() == '0') {
                return 0;
            }
            std::uint64_t eventId = 0;
            const auto    result = std::from_chars(text.data(), text.data() + text.size(), eventId);
            if (result.ec != std::errc() || result.ptr != text.data() + text.size() || eventId > QuestProgress::MAX_EVENT_ID) {
                return 0;
            }
            return eventId;
        }

        // The quests of a read: 1 to MAX_READ_QUESTS objects of exactly a lowercase UUID quest_id and a
        // revision from 1 to MAX_REVISION, each quest named once, in request order; or nothing.
        std::optional<std::vector<QuestProgress::ReadQuest>> readQuestsField(const nlohmann::json& argParams) {
            const auto& value = argParams.at("quests");
            if (!value.is_array() || value.empty() || value.size() > QuestProgress::MAX_READ_QUESTS) {
                return std::nullopt;
            }
            std::vector<QuestProgress::ReadQuest> requested;
            requested.reserve(value.size());
            for (const auto& item : value) {
                if (!hasExactFields(item, READ_QUEST_FIELDS)) {
                    return std::nullopt;
                }
                auto       questId = uuidField(item, "quest_id");
                const auto revision = integerField(item, "revision", 1, QuestProgress::MAX_REVISION);
                const bool repeated = std::any_of(requested.begin(), requested.end(),
                    [&questId](const QuestProgress::ReadQuest& argEarlier) { return argEarlier.questId == questId; });
                if (questId.empty() || !revision || repeated) {
                    return std::nullopt;
                }
                requested.push_back({std::move(questId), *revision});
            }
            return requested;
        }

        // The wire name of an advance outcome.
        const char* outcomeName(QuestProgress::Outcome argOutcome) {
            switch (argOutcome) {
                case QuestProgress::Outcome::Applied:
                    return "applied";
                case QuestProgress::Outcome::AlreadyApplied:
                    return "already_applied";
                case QuestProgress::Outcome::Refused:
                default:
                    return "refused";
            }
        }
    }

    void QuestProgressRpc::install() {
        // Bound game calls run on the game thread, between the co-save callbacks, and only for the
        // server connection and load they arrived on.
        RpcDispatcher::get().add(GET_METHOD, RpcDispatcher::Thread::BoundGame, getProgress);
        RpcDispatcher::get().add(ADVANCE_METHOD, RpcDispatcher::Thread::BoundGame, advanceProgress);
    }

    RpcOutcome QuestProgressRpc::getProgress(const nlohmann::json& argParams) {
        // 1. The whole call is checked before the load, so a malformed call is always bad_params.
        // 2. QuestProgress reads every quest from one view of the checkpoint; reading never creates a
        //    quest or changes the checkpoint.
        // 3. The answer repeats the scope and every requested quest in request order, with event IDs as
        //    decimal text, "0" when nothing was applied.
        if (!hasExactFields(argParams, GET_FIELDS)) {
            return RpcOutcome::failure("bad_params", "params must be exactly playthrough_id, session_id and quests.");
        }
        const auto playthroughId = uuidField(argParams, "playthrough_id");
        const auto sessionId = uuidField(argParams, "session_id");
        const auto requested = readQuestsField(argParams);
        if (playthroughId.empty() || sessionId.empty() || !requested) {
            return RpcOutcome::failure("bad_params", "playthrough_id and session_id must be lowercase UUIDs and quests 1 to 32 different "
                                                     "objects of exactly a lowercase UUID quest_id and a positive integer revision.");
        }
        RpcOutcome failure;
        const auto session = readSession(argParams, failure);
        if (!session) {
            return failure;
        }
        const auto answer = QuestProgress::read(*session, *requested);
        if (answer.failure != QuestProgress::Failure::None) {
            return reply(*session, answer.failure, nullptr);
        }
        nlohmann::json quests = nlohmann::json::array();
        for (std::size_t index = 0; index < requested->size(); ++index) {
            quests.push_back({
                {"quest_id", (*requested)[index].questId},
                {"revision", (*requested)[index].revision},
                {"current_step", answer.quests[index].currentStep},
                {"last_event_id", std::to_string(answer.quests[index].lastEventId)},
            });
        }
        nlohmann::json result = {
            {"playthrough_id", playthroughId},
            {"session_id", sessionId},
            {"last_consumed_event_id", std::to_string(answer.lastConsumedEventId)},
            {"quests", std::move(quests)},
        };
        return reply(*session, QuestProgress::Failure::None, std::move(result));
    }

    RpcOutcome QuestProgressRpc::advanceProgress(const nlohmann::json& argParams) {
        // 1. The whole call is checked first, so a malformed call changes nothing.
        // 2. QuestProgress applies at most one step, under its lock, after rechecking the load.
        // 3. The answer repeats the scope and action_id exactly as they were sent; last_event_id is
        //    decimal text, "0" when the quest never advanced.
        if (!hasExactFields(argParams, ADVANCE_FIELDS)) {
            return RpcOutcome::failure("bad_params",
                "params must be exactly playthrough_id, session_id, quest_id, revision, expected_step, action_id and event_id.");
        }
        const auto expectedStep = integerField(argParams, "expected_step", 0, QuestProgress::FINAL_STEP - 1);
        const auto actionId = uuidField(argParams, "action_id");
        const auto eventId = eventIdField(argParams);
        if (!expectedStep || actionId.empty() || eventId == 0) {
            return RpcOutcome::failure("bad_params",
                "expected_step must be 0 to 31, action_id a lowercase UUID and event_id a positive decimal string.");
        }
        const auto playthroughId = uuidField(argParams, "playthrough_id");
        const auto sessionId = uuidField(argParams, "session_id");
        const auto questId = uuidField(argParams, "quest_id");
        const auto revision = integerField(argParams, "revision", 1, QuestProgress::MAX_REVISION);
        if (playthroughId.empty() || sessionId.empty() || questId.empty() || !revision) {
            return RpcOutcome::failure("bad_params", "playthrough_id, session_id and quest_id must be lowercase UUIDs and revision a positive integer.");
        }
        RpcOutcome failure;
        const auto session = readSession(argParams, failure);
        if (!session) {
            return failure;
        }
        const QuestProgress::AdvanceRequest request{questId, *revision, *expectedStep, actionId, eventId};
        const auto                          answer = QuestProgress::advance(*session, request);
        if (answer.failure != QuestProgress::Failure::None) {
            return reply(*session, answer.failure, nullptr);
        }
        nlohmann::json result = nlohmann::json::object();
        for (const auto field : ADVANCE_SCOPE_FIELDS) {
            result[std::string(field)] = argParams.at(std::string(field));
        }
        result["current_step"] = answer.currentStep;
        result["last_event_id"] = std::to_string(answer.lastEventId);
        result["action_id"] = argParams.at("action_id");
        result["outcome"] = outcomeName(answer.outcome);
        // The new step's NPCs, items and letters are placed now, on the same game thread, from the server's list.
        if (answer.outcome == QuestProgress::Outcome::Applied) {
            QuestAssets::onAdvanced(*session, questId, *revision, answer.currentStep);
        }
        return reply(*session, QuestProgress::Failure::None, std::move(result));
    }

    std::optional<LoadSession> QuestProgressRpc::readSession(const nlohmann::json& argParams, RpcOutcome& argFailure) {
        // The session is the ready load's own copy, used only when the call names exactly its
        // playthrough and session; QuestProgress then compares it with the load it is bound to.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            argFailure = RpcOutcome::failure("not_in_game", "No game session is ready.");
            return std::nullopt;
        }
        if (session->playthroughId != argParams.at("playthrough_id").get_ref<const std::string&>() ||
            session->sessionId != argParams.at("session_id").get_ref<const std::string&>()) {
            argFailure = RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
            return std::nullopt;
        }
        return session;
    }

    RpcOutcome QuestProgressRpc::reply(const LoadSession& argSession, QuestProgress::Failure argFailure, nlohmann::json argResult) {
        // Failures carry no progress and need no gate. A result is sent only while argSession is still
        // the load being played, so it never reaches the server under a later load.
        switch (argFailure) {
            case QuestProgress::Failure::None:
                break;
            case QuestProgress::Failure::SessionMismatch:
                return RpcOutcome::failure("session_mismatch", "Quest progress is bound to another load session.");
            case QuestProgress::Failure::RevisionMismatch:
                return RpcOutcome::failure("revision_mismatch", "This playthrough has progress for another revision of a requested quest.");
            case QuestProgress::Failure::CapacityFull:
                return RpcOutcome::failure("capacity_full", "The save already holds the most quests it can keep.");
            case QuestProgress::Failure::Unavailable:
            default:
                return RpcOutcome::failure("progress_unavailable", "Quest progress cannot be read or saved in this game.");
        }
        auto outcome = RpcOutcome::success(std::move(argResult));
        outcome.canSend = [session = argSession] { return LoadEpoch::matches(session); };
        return outcome;
    }
}
