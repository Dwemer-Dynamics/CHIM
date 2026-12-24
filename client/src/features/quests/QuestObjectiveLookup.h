// Finds a changed quest objective again from plain numbers: the objective of its index, the journal instance
// that shows the outcome, and the plugin file the server keys the quest by. Shared by the quest comments and
// the quest memory.

#pragma once

#include "features/quests/QuestCommentQueue.h"

#include <cstdint>
#include <string>

namespace chim {
    class QuestObjectiveLookup {
    public:
        // Why the journal gave no single instance.
        enum class InstanceProblem { NONE, UNREADABLE, INCOMPLETE, MISSING, AMBIGUOUS };

        // Game thread: the only objective of argQuest with argIndex, or null when none or several have it.
        static const RE::BGSQuestObjective* uniqueObjective(RE::TESQuest& argQuest, std::uint16_t argIndex);

        // Game thread, on the runtime QuestJournal::supported() accepts: the instance ID of the one row of the
        // player's journal that holds argObjective in a state showing argState. A second matching row, an
        // unreadable array or a scan past its time bound gives no answer, so a repeated or instanced quest is
        // never given the wrong instance.
        static InstanceProblem journalInstance(RE::PlayerCharacter& argPlayer, const RE::BGSQuestObjective& argObjective,
            QuestCommentQueue::State argState, std::uint32_t& argInstance);

        // The log name of a journal problem.
        static const char* problemName(InstanceProblem argProblem);

        // The plugin file name as the server keys a record: lowercase, and only a real .esm, .esp or .esl.
        // Empty for a form created at run time or an unknown load order slot.
        static std::string canonicalPlugin(RE::FormID argFormId);
    };
}
