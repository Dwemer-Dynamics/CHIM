// CHIM quest checkpoint and its co-save record. See QuestProgress.h.

#include "features/quests/QuestProgress.h"

#include "core/Uuid.h"

#include <algorithm>
#include <array>
#include <string_view>

namespace chim {
    QuestProgress::ReadAnswer QuestProgress::read(const LoadSession& argSession, const std::vector<ReadQuest>& argQuests) {
        // Every quest is read under one lock, so the reports and the newest event all come from the same
        // checkpoint. A quest that never advanced is at step 0 with no event. A stored quest of another
        // revision fails the whole read rather than being reported, because its step belongs to a
        // different definition.
        std::lock_guard lock(mutex);
        ReadAnswer answer;
        answer.failure = checkSession(argSession);
        if (answer.failure != Failure::None) {
            return answer;
        }
        std::vector<QuestReport> reports;
        reports.reserve(argQuests.size());
        for (const auto& requested : argQuests) {
            const auto found = quests.find(requested.questId);
            if (found == quests.end()) {
                reports.push_back({});
                continue;
            }
            if (found->second.revision != requested.revision) {
                answer.failure = Failure::RevisionMismatch;
                return answer;
            }
            reports.push_back({found->second.currentStep, found->second.lastEventId});
        }
        answer.lastConsumedEventId = newestEventId();
        answer.quests = std::move(reports);
        return answer;
    }

    QuestProgress::Answer QuestProgress::advance(const LoadSession& argSession, const AdvanceRequest& argRequest) {
        // 1. The load, the checkpoint state and the quest revision are checked before anything else.
        // 2. A retry of the last applied action is recognised by its exact payload and changes nothing;
        //    the same action ID with any other payload is refused.
        // 3. Otherwise the step must be the expected one, not yet final, and the event newer than every
        //    event applied in this checkpoint, so one event never moves two quests and an older event
        //    never arrives after a newer one. Only then is the quest moved one step and recorded.
        std::lock_guard lock(mutex);
        Answer answer;
        answer.failure = checkSession(argSession);
        if (answer.failure != Failure::None) {
            return answer;
        }
        const auto found = quests.find(argRequest.questId);
        if (found != quests.end() && found->second.revision != argRequest.revision) {
            answer.failure = Failure::RevisionMismatch;
            return answer;
        }
        Quest quest = found != quests.end() ? found->second : Quest{argRequest.revision, 0, {}, 0};
        answer.currentStep = quest.currentStep;
        answer.lastEventId = quest.lastEventId;

        if (!quest.lastActionId.empty() && quest.lastActionId == argRequest.actionId) {
            const bool samePayload = quest.currentStep == argRequest.expectedStep + 1 && quest.lastEventId == argRequest.eventId;
            answer.outcome = samePayload ? Outcome::AlreadyApplied : Outcome::Refused;
            return answer;
        }
        if (argRequest.expectedStep != quest.currentStep || quest.currentStep >= FINAL_STEP || argRequest.eventId <= newestEventId()) {
            answer.outcome = Outcome::Refused;
            return answer;
        }
        if (found == quests.end() && quests.size() >= MAX_QUESTS) {
            answer.failure = Failure::CapacityFull;
            return answer;
        }

        quest.currentStep += 1;
        quest.lastActionId = argRequest.actionId;
        quest.lastEventId = argRequest.eventId;
        quests[argRequest.questId] = quest;
        state = State::Present;
        answer.outcome = Outcome::Applied;
        answer.currentStep = quest.currentStep;
        answer.lastEventId = quest.lastEventId;
        spdlog::info("quest_progress_applied quest_id={} revision={} step={} event_id={} action_id={}", argRequest.questId, argRequest.revision,
            quest.currentStep, quest.lastEventId, quest.lastActionId);
        return answer;
    }

    void QuestProgress::enableSerialization() {
        // Without a co-save an applied step would be lost on the next load, so no call is served.
        std::lock_guard lock(mutex);
        serializationAvailable = true;
    }

    void QuestProgress::invalidate() {
        // Calls of the ending load are refused from now on; the table is kept for a save made later.
        // A co-save read still running belongs to the ending load and is dropped.
        std::lock_guard lock(mutex);
        session.reset();
        ++generation;
    }

    void QuestProgress::reset() {
        // The previous game is gone: nothing is bound and no record has been read yet. A co-save read
        // that began before is dropped.
        std::lock_guard lock(mutex);
        session.reset();
        state = State::Missing;
        quests.clear();
        ++generation;
    }

    void QuestProgress::bind(const LoadSession& argSession) {
        // Bound only when the progress can be saved; otherwise every call stays unavailable.
        std::lock_guard lock(mutex);
        if (serializationAvailable) {
            session = argSession;
        }
    }

    QuestProgress::Failure QuestProgress::checkSession(const LoadSession& argSession) {
        // An invalid record or a missing binding makes the checkpoint unavailable; a binding to any
        // other load, even one of the same playthrough, is a mismatch.
        if (!serializationAvailable || state == State::Invalid || !session) {
            return Failure::Unavailable;
        }
        return *session == argSession ? Failure::None : Failure::SessionMismatch;
    }

    std::uint64_t QuestProgress::newestEventId() {
        // Every applied event is newer than all before it, so the newest one is the largest stored.
        std::uint64_t newest = 0;
        for (const auto& [questId, stored] : quests) {
            newest = std::max(newest, stored.lastEventId);
        }
        return newest;
    }

    QuestProgress::Snapshot QuestProgress::snapshot() {
        // Copied under the lock so the SKSE write runs without it.
        std::lock_guard lock(mutex);
        return Snapshot{state, quests};
    }

    void QuestProgress::write(SKSE::SerializationInterface& argInterface, const Snapshot& argSaved) {
        // Layout (version 1): state u32, quest count u32, then per quest in ID order: quest ID (36
        // bytes), revision u32, current step u32, last action ID (36 bytes), last event ID u64.
        if (argSaved.state == State::Missing || (argSaved.state == State::Present && argSaved.quests.empty())) {
            return;
        }
        const bool          invalid = argSaved.state == State::Invalid;
        const std::uint32_t savedState = invalid ? SAVED_INVALID : SAVED_PRESENT;
        const auto          count = invalid ? std::uint32_t{0} : static_cast<std::uint32_t>(argSaved.quests.size());
        bool                written = argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) &&
                       argInterface.WriteRecordData(&savedState, sizeof(savedState)) && argInterface.WriteRecordData(&count, sizeof(count));
        if (!invalid) {
            for (const auto& [questId, quest] : argSaved.quests) {
                if (!written) {
                    break;
                }
                std::array<char, 36> questBytes{};
                std::array<char, 36> actionBytes{};
                questId.copy(questBytes.data(), questBytes.size());
                quest.lastActionId.copy(actionBytes.data(), actionBytes.size());
                written = argInterface.WriteRecordData(questBytes.data(), static_cast<std::uint32_t>(questBytes.size())) &&
                          argInterface.WriteRecordData(&quest.revision, sizeof(quest.revision)) &&
                          argInterface.WriteRecordData(&quest.currentStep, sizeof(quest.currentStep)) &&
                          argInterface.WriteRecordData(actionBytes.data(), static_cast<std::uint32_t>(actionBytes.size())) &&
                          argInterface.WriteRecordData(&quest.lastEventId, sizeof(quest.lastEventId));
            }
        }
        if (!written) {
            spdlog::error("quest_progress_write_failed quests={}", count);
        }
    }

    void QuestProgress::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // 1. The generation is taken first; the whole record is then read and checked without the lock.
        // 2. If a load ended or the table was reset meanwhile, the record belongs to an earlier load and
        //    is dropped without touching the table, even while no new load is bound yet.
        // 3. Otherwise it is published at once. The writer never makes an empty valid record or an
        //    invalid record with quests, so both are refused.
        std::uint64_t startGeneration = 0;
        {
            std::lock_guard lock(mutex);
            startGeneration = generation;
        }
        std::uint32_t savedState = 0;
        std::uint32_t count = 0;
        const bool    headerValid = argVersion == RECORD_VERSION && argLength >= SAVED_HEADER_BYTES &&
                           argInterface.ReadRecordData(&savedState, sizeof(savedState)) == sizeof(savedState) &&
                           argInterface.ReadRecordData(&count, sizeof(count)) == sizeof(count) && count <= MAX_QUESTS &&
                           argLength == SAVED_HEADER_BYTES + count * SAVED_QUEST_BYTES;
        std::optional<QuestTable> loaded;
        if (headerValid && savedState == SAVED_PRESENT && count > 0) {
            loaded = readQuests(argInterface, count);
        }
        const bool savedInvalid = headerValid && savedState == SAVED_INVALID && count == 0;
        {
            std::lock_guard lock(mutex);
            if (generation != startGeneration) {
                spdlog::warn("quest_progress_record_dropped reason=load_ended");
                return;
            }
            if (loaded && !session && state == State::Missing) {
                quests = std::move(*loaded);
                state = State::Present;
                spdlog::info("quest_progress_loaded quests={}", quests.size());
                return;
            }
            session.reset();
            quests.clear();
            state = State::Invalid;
        }
        if (savedInvalid) {
            spdlog::warn("quest_progress_record_invalid reason=saved_invalid");
        } else {
            spdlog::warn("quest_progress_record_invalid version={} length={} state={} count={}", argVersion, argLength, savedState, count);
        }
    }

    std::optional<QuestProgress::QuestTable> QuestProgress::readQuests(SKSE::SerializationInterface& argInterface, std::uint32_t argCount) {
        // Every field is checked against the bounds an advance can produce: a stored quest has moved at
        // least once, so its step is 1 to FINAL_STEP and its action and event are set.
        QuestTable table;
        for (std::uint32_t index = 0; index < argCount; ++index) {
            std::array<char, 36> questBytes{};
            std::array<char, 36> actionBytes{};
            Quest                quest;
            if (argInterface.ReadRecordData(questBytes.data(), static_cast<std::uint32_t>(questBytes.size())) != questBytes.size() ||
                argInterface.ReadRecordData(&quest.revision, sizeof(quest.revision)) != sizeof(quest.revision) ||
                argInterface.ReadRecordData(&quest.currentStep, sizeof(quest.currentStep)) != sizeof(quest.currentStep) ||
                argInterface.ReadRecordData(actionBytes.data(), static_cast<std::uint32_t>(actionBytes.size())) != actionBytes.size() ||
                argInterface.ReadRecordData(&quest.lastEventId, sizeof(quest.lastEventId)) != sizeof(quest.lastEventId)) {
                return std::nullopt;
            }
            const std::string_view questId(questBytes.data(), questBytes.size());
            const std::string_view actionId(actionBytes.data(), actionBytes.size());
            if (!Uuid::isValid(questId) || !Uuid::isValid(actionId) || quest.revision == 0 || quest.revision > MAX_REVISION ||
                quest.currentStep == 0 || quest.currentStep > FINAL_STEP || quest.lastEventId == 0 || quest.lastEventId > MAX_EVENT_ID) {
                return std::nullopt;
            }
            quest.lastActionId.assign(actionId);
            if (!table.emplace(std::string(questId), std::move(quest)).second) {
                return std::nullopt;
            }
        }
        return table;
    }
}
