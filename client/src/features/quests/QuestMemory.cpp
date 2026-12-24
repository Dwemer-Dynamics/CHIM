// Quest memory. See QuestMemory.h. The engine's event pointer is read only inside the callback; the game task
// finds the quest, objective and journal instance again from plain numbers.

#include "features/quests/QuestMemory.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/context/ContextEvents.h"
#include "features/npcs/NpcRegistration.h"
#include "features/quests/QuestObjectiveLookup.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/QuestJournal.h"
#include "skyrim/PlayerFollowers.h"

#include <nlohmann/json.hpp>

#include <algorithm>
#include <atomic>
#include <mutex>
#include <optional>
#include <set>
#include <tuple>

namespace chim {
    namespace {
        // Changes between the engine's callback and the task. A leaf lock.
        std::mutex pendingMutex;
        std::vector<std::tuple<std::uint64_t, RE::FormID, std::uint16_t, QuestCommentQueue::State, std::int64_t>> pending;
        bool drainQueued = false;
        // Set from any thread when the journal quests may differ from the last reading sent.
        std::atomic_bool journalStale{false};

        // Game thread only: the objective outcomes already sent in the load sentEpoch.
        std::uint64_t sentEpoch = 0;
        std::set<std::tuple<std::string, std::string, std::uint16_t, std::uint32_t, QuestCommentQueue::State>> sentObjectives;

        // Game thread only: what the followers were last seen and told in one load.
        struct Journal {
            std::uint64_t epoch = 0;
            std::chrono::steady_clock::time_point nextPoll;
            std::vector<std::string> seen;
            std::vector<std::string> told;
            // The last reading sent, as text; nothing before the first one of the load.
            std::optional<std::string> sent;
            int failures = 0;
        };
        Journal journal;

        // The outcome of a change the player could notice.
        QuestCommentQueue::State stateOf(ObjectiveTransition::Kind argKind) {
            switch (argKind) {
                case ObjectiveTransition::Kind::COMPLETED:
                    return QuestCommentQueue::State::COMPLETED;
                case ObjectiveTransition::Kind::FAILED:
                    return QuestCommentQueue::State::FAILED;
                default:
                    return QuestCommentQueue::State::DISPLAYED;
            }
        }

        // The party field of a quest event.
        nlohmann::json partyOf(const std::vector<std::string>& argFollowers) {
            auto party = nlohmann::json::array();
            for (const auto& rid : argFollowers) {
                party.push_back({{"rid", rid}});
            }
            return party;
        }

        // Game thread: queues one quest event of the load argSession, with a new request_id.
        void send(const char* argEventType, const std::vector<std::string>& argFollowers, nlohmann::json argPayload,
            const LoadSession& argSession, std::int64_t argGametm) {
            ContextEvents::sendCaptured(argEventType, nlohmann::json::array(), partyOf(argFollowers), std::move(argPayload),
                argSession.localEpoch, argGametm, {}, ContextEvents::EventIdentity{Uuid::random(), argSession});
        }
    }

    void QuestMemory::onObjectiveChanged(const RE::ObjectiveState::Event& argEvent) {
        // 1. Changes replayed while a load is set up are ignored; any later change may alter the journal.
        // 2. Only a change the player could notice is queued, as numbers, because the engine may call from
        //    another thread and the journal row is read after this callback returns.
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0) {
            return;
        }
        markJournalStale();
        const auto kind = ObjectiveTransition::classify(argEvent.oldState, argEvent.newState);
        const auto* objective = argEvent.objective;
        const auto* quest = objective ? objective->ownerQuest : nullptr;
        if (kind == ObjectiveTransition::Kind::IGNORED || !quest || quest->GetFormType() != RE::FormType::Quest) {
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("quest_memory_dropped reason=no_task_interface");
            return;
        }
        {
            std::lock_guard lock(pendingMutex);
            if (pending.size() >= MAX_PENDING) {
                spdlog::warn("quest_memory_dropped reason=queue_full quest={:08X} objective={}", quest->GetFormID(), objective->index);
                return;
            }
            pending.emplace_back(epoch, quest->GetFormID(), objective->index, stateOf(kind), ContextEvents::currentGametm());
            if (drainQueued) {
                return;
            }
            drainQueued = true;
        }
        GameTask::add(tasks, []() { drain(); });
    }

    void QuestMemory::markJournalStale() {
        // Read by the next poll.
        journalStale = true;
    }

    void QuestMemory::drain() {
        // The list is taken whole, so a change queued while this runs asks for its own task.
        decltype(pending) waiting;
        {
            std::lock_guard lock(pendingMutex);
            waiting.swap(pending);
            drainQueued = false;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::error("quest_memory_dropped reason=wrong_thread dropped={}", waiting.size());
            return;
        }
        for (const auto& [epoch, questFormId, objectiveIndex, state, gametm] : waiting) {
            report({epoch, questFormId, objectiveIndex, state, gametm});
        }
    }

    void QuestMemory::report(const Change& argChange) {
        // 1. The load must still be the ready one and a follower must be there to learn of the change.
        // 2. The quest, its objective and the journal instance showing the outcome are found again; the text is
        //    the journal's, with that instance's aliases.
        const auto drop = [&argChange](const char* argReason) {
            spdlog::info("quest_memory_dropped reason={} quest={:08X} objective={} state={}", argReason, argChange.questFormId,
                argChange.objectiveIndex, QuestCommentQueue::stateName(argChange.state));
        };
        const auto session = LoadEpoch::sessionOf(argChange.epoch);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!session || !player) {
            return drop("load_changed");
        }
        const auto followers = followersNear(*player);
        if (followers.empty()) {
            return drop("no_followers");
        }
        auto* quest = RE::TESForm::LookupByID<RE::TESQuest>(argChange.questFormId);
        if (!QuestJournal::supported() || !quest || quest->IsDeleted()) {
            return drop("quest_missing");
        }
        const auto* objective = QuestObjectiveLookup::uniqueObjective(*quest, argChange.objectiveIndex);
        if (!objective) {
            return drop("objective_unresolved");
        }
        std::uint32_t instance = 0;
        if (const auto problem = QuestObjectiveLookup::journalInstance(*player, *objective, argChange.state, instance);
            problem != QuestObjectiveLookup::InstanceProblem::NONE) {
            return drop(QuestObjectiveLookup::problemName(problem));
        }
        const auto plugin = QuestObjectiveLookup::canonicalPlugin(argChange.questFormId);
        const auto baseid = ReferenceResolver::toRid(ReferenceResolver::localFormId(argChange.questFormId));
        if (plugin.empty() || baseid == "00000000") {
            return drop("no_canonical_record");
        }
        const auto text = QuestJournal::objectiveText(*objective, instance);
        if (!text) {
            return drop("text_unreadable");
        }
        if (sentEpoch != argChange.epoch || sentObjectives.size() >= MAX_SENT) {
            sentEpoch = argChange.epoch;
            sentObjectives.clear();
        }
        if (!sentObjectives.emplace(plugin, baseid, argChange.objectiveIndex, instance, argChange.state).second) {
            return drop("repeat");
        }
        auto name = Text::from(quest->GetFullName());
        if (!QuestJournal::isPlainText(name, QuestJournal::MAX_NAME_BYTES)) {
            name.clear();
        }
        send(OBJECTIVE_EVENT, followers,
            {{"plugin", plugin}, {"baseid", baseid}, {"objective_index", argChange.objectiveIndex}, {"instance_id", instance},
                {"state", QuestCommentQueue::stateName(argChange.state)}, {"quest_name", name}, {"objective_text", *text}},
            *session, argChange.gametm);
    }

    void QuestMemory::onPlayerUpdate(RE::PlayerCharacter& argPlayer) {
        // 1. A new load starts over; between polls nothing is read.
        // 2. Followers that differ from the last poll are only noted, so one stepping out of reach for a
        //    moment sends nothing.
        // 3. The journal is read only after a change of the followers or a mark that it may have changed.
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0 || !QuestJournal::supported()) {
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        if (journal.epoch != epoch) {
            journal = Journal{};
            journal.epoch = epoch;
            journal.nextPoll = now + JOURNAL_POLL;
        }
        if (now < journal.nextPoll) {
            return;
        }
        journal.nextPoll = now + JOURNAL_POLL;
        auto followers = followersNear(argPlayer);
        if (followers != journal.seen) {
            journal.seen = std::move(followers);
            return;
        }
        const bool marked = journalStale.exchange(false);
        if (journal.sent && !marked && followers == journal.told) {
            return;
        }
        sendJournal(argPlayer, followers);
    }

    void QuestMemory::sendJournal(RE::PlayerCharacter& argPlayer, const std::vector<std::string>& argFollowers) {
        // Without followers the journal is not read: the empty reading only ends what was told before.
        // active is part of the reading sent, so tracking or untracking a quest sends it again.
        auto reading = argFollowers.empty() ? std::optional<ActiveQuestReading>(ActiveQuestReading{true, {}})
                                            : QuestJournal::readJournal(argPlayer);
        if (!reading) {
            if (++journal.failures < MAX_JOURNAL_FAILURES) {
                markJournalStale();
                return;
            }
            spdlog::warn("quest_journal_skipped reason=unreadable attempts={}", journal.failures);
            journal.failures = 0;
            journal.told = argFollowers;
            journal.sent = std::string();
            return;
        }
        journal.failures = 0;
        auto quests = nlohmann::json::array();
        for (auto& quest : reading->quests) {
            quests.push_back({{"name", std::move(quest.name)}, {"objectives", std::move(quest.objectives)}, {"active", quest.tracked}});
        }
        nlohmann::json payload = {{"complete", reading->complete}, {"quests", std::move(quests)}};
        auto signature = partyOf(argFollowers).dump() + payload.dump();
        journal.told = argFollowers;
        if (journal.sent == signature) {
            return;
        }
        const auto session = LoadEpoch::sessionOf(journal.epoch);
        if (!session) {
            return;
        }
        journal.sent = std::move(signature);
        send(JOURNAL_EVENT, argFollowers, std::move(payload), *session, ContextEvents::currentGametm());
    }

    std::vector<std::string> QuestMemory::followersNear(RE::PlayerCharacter& argPlayer) {
        // Teammates of a kind the plugin manages, with the same reach as the witnesses of other events.
        std::vector<std::string> followers;
        auto* process = RE::ProcessLists::GetSingleton();
        if (!process) {
            return followers;
        }
        const auto origin = argPlayer.GetPosition();
        const auto radius = Config::get().listenDistance;
        for (const auto& handle : process->highActorHandles) {
            const auto actor = handle.get();
            if (followers.size() < MAX_FOLLOWERS && actor && PlayerFollowers::isFollower(*actor) && !actor->IsDead() &&
                actor->Is3DLoaded() && origin.GetDistance(actor->GetPosition()) <= radius && NpcRegistration::isAllowedKind(actor.get())) {
                followers.push_back(ReferenceResolver::toRid(actor->GetFormID()));
            }
        }
        std::ranges::sort(followers);
        return followers;
    }
}
