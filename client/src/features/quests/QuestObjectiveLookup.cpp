// Finds a changed quest objective again. See QuestObjectiveLookup.h.

#include "features/quests/QuestObjectiveLookup.h"

#include "features/references/ReferenceResolver.h"

#include <algorithm>
#include <cctype>
#include <chrono>

namespace chim {
    namespace {
        // True when a journal row in argInstanceState shows the outcome argState: displayed is the one shown
        // state, while completed and failed each have a plain and a displayed variant.
        bool showsOutcome(RE::QUEST_OBJECTIVE_STATE argInstanceState, QuestCommentQueue::State argState) {
            using Objective = RE::QUEST_OBJECTIVE_STATE;
            switch (argState) {
                case QuestCommentQueue::State::DISPLAYED:
                    return argInstanceState == Objective::kDisplayed;
                case QuestCommentQueue::State::COMPLETED:
                    return argInstanceState == Objective::kCompleted || argInstanceState == Objective::kCompletedDisplayed;
                case QuestCommentQueue::State::FAILED:
                    return argInstanceState == Objective::kFailed || argInstanceState == Objective::kFailedDisplayed;
            }
            return false;
        }
    }

    const RE::BGSQuestObjective* QuestObjectiveLookup::uniqueObjective(RE::TESQuest& argQuest, std::uint16_t argIndex) {
        // The quest is taken by non-const reference only because CommonLib's list cannot be walked through const.
        const RE::BGSQuestObjective* found = nullptr;
        for (const auto* objective : argQuest.objectives) {
            if (objective && objective->index == argIndex) {
                if (found) {
                    return nullptr;
                }
                found = objective;
            }
        }
        return found;
    }

    QuestObjectiveLookup::InstanceProblem QuestObjectiveLookup::journalInstance(RE::PlayerCharacter& argPlayer,
        const RE::BGSQuestObjective& argObjective, QuestCommentQueue::State argState, std::uint32_t& argInstance) {
        // The journal array and its bounds are the ones QuestJournal reads on the qualified runtime.
        constexpr std::ptrdiff_t OBJECTIVES_OFFSET = 0x588;
        const auto& entries = REL::RelocateMember<RE::BSTArray<RE::BGSInstancedQuestObjective>>(&argPlayer, OBJECTIVES_OFFSET);
        if (entries.size() > 4096 || entries.size() > entries.capacity() || (entries.size() && !entries.data())) {
            return InstanceProblem::UNREADABLE;
        }
        const auto deadline = std::chrono::steady_clock::now() + std::chrono::milliseconds(2);
        std::size_t matches = 0;
        for (std::size_t index = 0; index < entries.size(); ++index) {
            if (std::chrono::steady_clock::now() >= deadline) {
                return InstanceProblem::INCOMPLETE;
            }
            const auto& entry = entries[index];
            if (entry.Objective == &argObjective && showsOutcome(entry.InstanceState, argState)) {
                argInstance = entry.instanceID;
                ++matches;
            }
        }
        if (matches == 0) {
            return InstanceProblem::MISSING;
        }
        return matches == 1 ? InstanceProblem::NONE : InstanceProblem::AMBIGUOUS;
    }

    const char* QuestObjectiveLookup::problemName(InstanceProblem argProblem) {
        // One fixed word per problem, as the quest logs use.
        switch (argProblem) {
            case InstanceProblem::UNREADABLE:
                return "journal_unreadable";
            case InstanceProblem::INCOMPLETE:
                return "journal_incomplete";
            case InstanceProblem::MISSING:
                return "instance_missing";
            case InstanceProblem::AMBIGUOUS:
                return "instance_ambiguous";
            default:
                return "none";
        }
    }

    std::string QuestObjectiveLookup::canonicalPlugin(RE::FormID argFormId) {
        // The owning plugin, lowercased, and kept only when it names a plugin file.
        auto plugin = ReferenceResolver::owningPlugin(argFormId);
        std::ranges::transform(plugin, plugin.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
        const bool file = plugin.size() > 4 && (plugin.ends_with(".esm") || plugin.ends_with(".esp") || plugin.ends_with(".esl"));
        return file ? plugin : std::string();
    }
}
