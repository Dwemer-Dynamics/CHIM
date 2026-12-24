// Reads the displayed objectives from the qualified Skyrim player journal.
#pragma once

#include <cstddef>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    struct QuestJournalReading {
        bool complete;
        std::vector<std::string> objectives;
    };

    // One quest of the journal with its displayed objectives, in journal order. tracked is the journal's
    // "active" flag (TESQuest::IsActive()), the quests the player chose to track.
    struct ActiveQuest {
        RE::FormID formId;
        std::string name;
        std::vector<std::string> objectives;
        bool tracked;
    };

    // Journal quests, the tracked ones first, each group in the order its first objective appears in the
    // journal. complete is false when a row was skipped or a bound was reached.
    struct ActiveQuestReading {
        bool complete;
        std::vector<ActiveQuest> quests;
    };

    class QuestJournal {
    public:
        // Bounds shared by every journal reading: objectives in total, bytes of one objective and
        // bytes of all objectives together.
        static constexpr std::size_t MAX_OBJECTIVES = 10;
        static constexpr std::size_t MAX_OBJECTIVE_BYTES = 512;
        static constexpr std::size_t MAX_TOTAL_BYTES = 2500;
        // Bytes of one quest name in readActive().
        static constexpr std::size_t MAX_NAME_BYTES = 256;

        static bool supported();
        static std::optional<QuestJournalReading> read(RE::PlayerCharacter& player);

        // Game thread: the text of argObjective as the journal words it for argInstance, with its aliases
        // filled in. Nothing when the runtime is not the qualified one, the call is off the game thread or
        // the text is not plain text of at most MAX_OBJECTIVE_BYTES, such as one with an unfilled alias.
        static std::optional<std::string> objectiveText(const RE::BGSQuestObjective& argObjective, std::uint32_t argInstance);

        // True when argText is 1 to argLimit bytes of valid UTF-8, holds no ASCII or C1 control
        // character and no < or >, and is not only white space. Any thread; other Unicode text is kept as is.
        static bool isPlainText(std::string_view argText, std::size_t argLimit);

        // Game thread: the displayed objectives of the tracked (journal "active"), running and
        // incomplete quests, grouped by quest. Text passes isPlainText. Nothing when the runtime is
        // not the qualified one, the call is off the game thread or the journal array cannot be read.
        // Nothing is cached or written.
        static std::optional<ActiveQuestReading> readActive(RE::PlayerCharacter& argPlayer);

        // Game thread: as readActive, but every displayed, running and incomplete quest of the journal, tracked
        // or not. The tracked quests are read first and fill the bounds first, so an untracked quest never
        // takes the place of a tracked one. Nothing when readActive would give nothing.
        static std::optional<ActiveQuestReading> readJournal(RE::PlayerCharacter& argPlayer);

    private:
        // What the scan does with the rows of one quest: keep them, leave them out as not wanted, or
        // leave them out and mark the reading partial.
        enum class Admission { Include, Skip, Partial };

        // One displayed objective with its expanded text.
        struct Row {
            const RE::TESQuest* quest;
            std::string text;
        };

        struct Scan {
            bool complete;
            std::vector<Row> rows;
        };

        // Decides the admission of one quest in one pass of the scan.
        using Admit = std::function<Admission(const RE::TESQuest&)>;

        // Game thread, on the qualified runtime: the engine's journal substitution of argRaw for one instance.
        static std::string expandAliases(const char* argRaw, const RE::TESQuest& argQuest, std::uint32_t argInstance);

        // Game thread: walks the qualified journal array once per pass, within one index, time and text
        // budget shared by all passes, and asks that pass's admission about the quest of every displayed,
        // incomplete row before expanding its text. Rows of an earlier pass come first and fill the bounds first.
        static std::optional<Scan> scan(RE::PlayerCharacter& argPlayer, const std::vector<Admit>& argPasses);

        // Game thread: the grouped reading of readActive (argWithUntracked false) or readJournal (true).
        static std::optional<ActiveQuestReading> readGrouped(RE::PlayerCharacter& argPlayer, bool argWithUntracked);
    };
}
