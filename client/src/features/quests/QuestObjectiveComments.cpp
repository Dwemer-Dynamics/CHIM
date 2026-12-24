// Quest objective comments. See QuestObjectiveComments.h. The engine's event pointer is read only inside the
// callback on the game thread; the queued task finds the quest, objective and journal instance again from plain
// numbers, and nothing the game owns is kept after either returns. The armed comment holds only copies.

#include "features/quests/QuestObjectiveComments.h"
#include "skyrim/GameTask.h"

#include "core/Uuid.h"
#include "features/context/ContextEvents.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/quests/ObjectiveTransition.h"
#include "features/quests/QuestObjectiveLookup.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/QuestJournal.h"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <mutex>

namespace chim {
    namespace {
        using State = QuestCommentQueue::State;

        // Changes between the event and the task, and the objectives this load already prepared.
        QuestCommentQueue queue;
        // True from the moment one drain task is queued until it starts, so at most one task waits.
        std::atomic_bool drainQueued{false};

        // The one prepared comment waiting to be posted, until its deadline. A leaf lock: nothing else is called
        // while it is held. armedFlag lets the player update skip the lock while nothing is armed.
        struct Armed {
            QuestObjectiveComments::Prepared prepared;
            std::chrono::steady_clock::time_point deadline;
        };
        std::mutex armedMutex;
        std::optional<Armed> armed;
        std::atomic_bool armedFlag{false};

        // The outcome the server stores for a change the player could notice.
        State stateOf(ObjectiveTransition::Kind argKind) {
            switch (argKind) {
                case ObjectiveTransition::Kind::COMPLETED:
                    return State::COMPLETED;
                case ObjectiveTransition::Kind::FAILED:
                    return State::FAILED;
                default:
                    return State::DISPLAYED;
            }
        }
    }

    bool QuestObjectiveComments::supported() {
        // The instance is read from the same journal array as QuestJournal, verified on one runtime only.
        return QuestJournal::supported();
    }

    void QuestObjectiveComments::onObjectiveChanged(const RE::ObjectiveState::Event& argEvent) {
        // 1. The two states alone decide whether the player could notice the change; nothing else is read first.
        // 2. With a ready load, the objective is followed to its quest while the event's pointer is valid, and
        //    only the quest FormID and objective index are kept (form data the engine does not change after
        //    loading). The task that prepares the comment runs after this callback returns.
        // 3. The engine can send this event from a thread other than the game thread. The change is then queued
        //    once through GameTask; that task records it itself and never queues itself again.
        const auto kind = ObjectiveTransition::classify(argEvent.oldState, argEvent.newState);
        if (kind == ObjectiveTransition::Kind::IGNORED) {
            return;
        }
        const auto oldState = static_cast<std::uint32_t>(std::to_underlying(argEvent.oldState));
        const auto newState = static_cast<std::uint32_t>(std::to_underlying(argEvent.newState));
        // Before the load is ready, including every change the load itself replays, nothing is queued.
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0) {
            return;
        }
        const auto* objective = argEvent.objective;
        const auto* quest = objective ? objective->ownerQuest : nullptr;
        if (!quest || quest->GetFormType() != RE::FormType::Quest) {
            spdlog::info("quest_comment_dropped reason=unresolved old={} new={}", oldState, newState);
            return;
        }
        const auto questFormId = quest->GetFormID();
        const auto objectiveIndex = objective->index;
        if (ActorCondition::onMainThread()) {
            record(epoch, questFormId, objectiveIndex, kind);
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("quest_comment_dropped reason=no_task_interface old={} new={}", oldState, newState);
            return;
        }
        GameTask::add(tasks, [epoch, questFormId, objectiveIndex, kind]() { record(epoch, questFormId, objectiveIndex, kind); });
    }

    void QuestObjectiveComments::record(std::uint64_t argEpoch, RE::FormID argQuestFormId, std::uint32_t argObjectiveIndex,
        ObjectiveTransition::Kind argKind) {
        // Game thread. A change whose load is no longer the ready one is dropped silently, as before.
        if (LoadEpoch::ready() != argEpoch) {
            return;
        }
        const QuestCommentQueue::Observation observation{argEpoch, argQuestFormId, static_cast<decltype(QuestCommentQueue::Observation::objectiveIndex)>(argObjectiveIndex),
            stateOf(argKind), NarratorDialogue::manualWorkCount()};
        const auto refusal = queue.push(observation);
        if (refusal != QuestCommentQueue::Refusal::NONE) {
            spdlog::info("quest_comment_dropped reason={} quest={:08X} objective={}", refusal == QuestCommentQueue::Refusal::FULL ? "queue_full" : "not_ready",
                observation.questFormId, observation.objectiveIndex);
            return;
        }
        if (drainQueued.exchange(true)) {
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            drainQueued.store(false);
            spdlog::warn("quest_comment_dropped reason=no_task_interface dropped={}", queue.cancel());
            return;
        }
        GameTask::add(tasks, []() { drain(); });
    }

    void QuestObjectiveComments::cancel(const char* argReason) {
        // The task may still run once; it then finds nothing, or only changes of a load that is no longer ready.
        auto dropped = queue.cancel();
        {
            std::lock_guard lock(armedMutex);
            if (armed) {
                armed.reset();
                ++dropped;
            }
            armedFlag = false;
        }
        if (dropped > 0) {
            spdlog::info("quest_comment_cancelled reason={} dropped={}", argReason, dropped);
        }
    }

    void QuestObjectiveComments::poll(bool argQuiet) {
        // 1. Copy the armed comment; expire it once its window has passed.
        // 2. Offer it to the narrator lane, which waits, sends or refuses. A sent or refused comment is consumed
        //    here and never offered again, so one change makes one request at most.
        if (!armedFlag.load()) {
            return;
        }
        std::optional<Armed> item;
        {
            std::lock_guard lock(armedMutex);
            item = armed;
        }
        if (!item) {
            return;
        }
        // Removes the slot only while it still holds this occurrence, so a newer comment is never dropped.
        const auto take = [&item](const char* argReason) {
            {
                std::lock_guard lock(armedMutex);
                if (!armed || armed->prepared.occurrence != item->prepared.occurrence) {
                    return;
                }
                armed.reset();
                armedFlag = false;
            }
            if (argReason) {
                spdlog::info("quest_comment_skipped chain_id={} reason={}", item->prepared.occurrence, argReason);
            }
        };
        if (std::chrono::steady_clock::now() >= item->deadline) {
            take("expired");
            return;
        }
        if (NarratorDialogue::sendQuest(item->prepared.session, item->prepared.manualSeen, argQuiet, item->prepared.candidates,
                requestOf(item->prepared)) != NarratorDialogue::QuestSend::Wait) {
            take(nullptr);
        }
    }

    nlohmann::json QuestObjectiveComments::requestOf(const Prepared& argPrepared) {
        // The candidates are left to sendQuest, which writes the exact set it reserved, so the body and the
        // reservation can never offer different NPCs.
        const auto& key = argPrepared.key;
        return {{"type", "dialogue.quest_comment"}, {"playthrough_id", argPrepared.session.playthroughId},
            {"session_id", argPrepared.session.sessionId}, {"chain_id", argPrepared.occurrence}, {"gamets", argPrepared.gamets},
            {"gametm", argPrepared.gametm}, {"state", QuestCommentQueue::stateName(key.state)},
            {"objective", {{"plugin", key.plugin}, {"baseid", key.baseid}, {"objective_index", key.objectiveIndex}, {"instance_id", key.instanceId}}}};
    }

    void QuestObjectiveComments::drain() {
        // Cleared first, so a change queued while this runs asks for its own task. The queue holds at most
        // MAX_PENDING changes, which bounds the work of one task.
        drainQueued.store(false);
        if (!ActorCondition::onMainThread()) {
            spdlog::error("quest_comment_dropped reason=wrong_thread dropped={}", queue.cancel());
            return;
        }
        std::size_t stale = 0;
        const auto epoch = LoadEpoch::ready();
        const auto manual = NarratorDialogue::manualWorkCount();
        while (const auto observation = queue.take(epoch, manual, stale)) {
            if (auto prepared = prepare(*observation)) {
                hand(std::move(*prepared));
            }
        }
        if (stale > 0) {
            spdlog::info("quest_comment_dropped reason=superseded count={}", stale);
        }
    }

    std::optional<QuestObjectiveComments::Prepared> QuestObjectiveComments::prepare(const QuestCommentQueue::Observation& argObservation) {
        // 1. The load the change happened in must still be the ready one, and the quest must resolve again from
        //    its FormID with exactly one objective of that index.
        // 2. The journal gives the one instance showing the outcome; the quest's plugin and local FormID give
        //    the canonical record. Each objective instance and outcome is prepared once per load.
        const auto drop = [&argObservation](const char* argReason) -> std::optional<Prepared> {
            spdlog::info("quest_comment_dropped reason={} quest={:08X} objective={} state={}", argReason, argObservation.questFormId,
                argObservation.objectiveIndex, QuestCommentQueue::stateName(argObservation.state));
            return std::nullopt;
        };
        const auto session = LoadEpoch::sessionOf(argObservation.epoch);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!session || !player) {
            return drop("load_changed");
        }
        if (!supported()) {
            return drop("unsupported_runtime");
        }
        auto* quest = RE::TESForm::LookupByID<RE::TESQuest>(argObservation.questFormId);
        if (!quest || quest->GetFormType() != RE::FormType::Quest || quest->IsDeleted()) {
            return drop("quest_missing");
        }
        const auto* objective = QuestObjectiveLookup::uniqueObjective(*quest, argObservation.objectiveIndex);
        if (!objective) {
            return drop("objective_unresolved");
        }
        std::uint32_t instance = 0;
        if (const auto problem = QuestObjectiveLookup::journalInstance(*player, *objective, argObservation.state, instance);
            problem != QuestObjectiveLookup::InstanceProblem::NONE) {
            return drop(QuestObjectiveLookup::problemName(problem));
        }
        QuestCommentQueue::Key key{QuestObjectiveLookup::canonicalPlugin(argObservation.questFormId),
            ReferenceResolver::toRid(ReferenceResolver::localFormId(argObservation.questFormId)), argObservation.objectiveIndex, instance,
            argObservation.state};
        if (key.plugin.empty() || key.baseid == "00000000") {
            return drop("no_canonical_record");
        }
        if (!queue.remember(argObservation.epoch, key)) {
            return drop("repeat");
        }
        return Prepared{*session, std::move(key), candidates(*session), argObservation.manualSeen, Uuid::random(), SaveState::currentGamets(),
            ContextEvents::currentGametm()};
    }

    std::vector<QuestObjectiveComments::Candidate> QuestObjectiveComments::candidates(const LoadSession& argSession) {
        // The idle speaker rules of the dialogue owner decide eligibility: a living, loaded, enabled NPC near the
        // player that the server registered and made active in this session, follower or not. A crowd past the
        // scan bound offers nobody rather than an arbitrary part of it.
        auto* process = RE::ProcessLists::GetSingleton();
        if (!process || process->highActorHandles.size() > MAX_ACTORS_SCANNED) {
            spdlog::info("quest_comment_candidates_skipped reason=actor_census");
            return {};
        }
        std::vector<DialogueRequests::SpeechCandidate> found;
        for (const auto& handle : process->highActorHandles) {
            const auto actor = handle.get();
            if (auto candidate = actor ? DialogueRequests::idleSpeaker(actor.get(), argSession) : std::nullopt;
                candidate && candidate->characterId > 0 && candidate->characterId <= MAX_CHARACTER_ID) {
                found.push_back(std::move(*candidate));
            }
        }
        // Nearest first, equal distances by the lower form ID, so the list is the same for the same scene.
        std::ranges::sort(found, [](const auto& argLeft, const auto& argRight) {
            return argLeft.distance != argRight.distance ? argLeft.distance < argRight.distance : argLeft.formId < argRight.formId;
        });
        std::vector<Candidate> offered;
        for (const auto& candidate : found) {
            if (offered.size() == MAX_CANDIDATES) {
                break;
            }
            const auto same = [&candidate](const Candidate& argKnown) { return argKnown.characterId == candidate.characterId; };
            if (std::ranges::none_of(offered, same)) {
                offered.push_back({ReferenceResolver::toRid(candidate.formId), candidate.characterId});
            }
        }
        return offered;
    }

    void QuestObjectiveComments::hand(Prepared argPrepared) {
        // The occurrence was minted once in prepare and travels unchanged to the one request that may follow.
        const auto summary = fmt::format("state={} plugin={} baseid={} objective={} instance={} candidates_held={}",
            QuestCommentQueue::stateName(argPrepared.key.state), argPrepared.key.plugin, argPrepared.key.baseid, argPrepared.key.objectiveIndex,
            argPrepared.key.instanceId, argPrepared.candidates.size());
        const auto occurrence = argPrepared.occurrence;
        const auto now = std::chrono::steady_clock::now();
        {
            // A comment past its window counts as gone even when no player update expired it.
            std::lock_guard lock(armedMutex);
            if (armed && now < armed->deadline) {
                spdlog::info("quest_comment_dropped reason=armed_busy chain_id={} {}", occurrence, summary);
                return;
            }
            armed = Armed{std::move(argPrepared), now + SEND_WINDOW};
            armedFlag = true;
        }
        spdlog::info("quest_comment_armed chain_id={} {}", occurrence, summary);
    }
}
