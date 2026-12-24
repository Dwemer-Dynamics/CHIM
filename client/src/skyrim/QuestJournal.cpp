// Reads the displayed objectives from the qualified Skyrim player journal.
#include "skyrim/QuestJournal.h"

#include "core/Text.h"
#include "skyrim/ActorCondition.h"

#include <Windows.h>

#include <algorithm>
#include <chrono>
#include <climits>

namespace chim {
    bool QuestJournal::supported() {
        // The objective array and alias expansion were verified on this exact runtime.
        return REL::Module::get().version() == REL::Version{1, 6, 1170, 0};
    }

    bool QuestJournal::isPlainText(std::string_view argText, std::size_t argLimit) {
        // 1. The size bound and the ASCII control and bracket rules are checked on the bytes.
        // 2. Windows decodes the bounded text once and refuses invalid UTF-8; the decoded text must
        //    hold no C1 control (U+0080 to U+009F), as the server refuses the whole answer for one,
        //    and one character that is not white space. Other Unicode characters are kept as they are.
        if (argText.empty() || argText.size() > argLimit || argText.size() > static_cast<std::size_t>(INT_MAX)) {
            return false;
        }
        const auto refused = [](unsigned char argByte) { return argByte < 32 || argByte == 127 || argByte == '<' || argByte == '>'; };
        if (std::ranges::any_of(argText, refused)) {
            return false;
        }
        const auto bytes = static_cast<int>(argText.size());
        const int  chars = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, argText.data(), bytes, nullptr, 0);
        if (chars <= 0) {
            return false;
        }
        std::wstring text(static_cast<std::size_t>(chars), L'\0');
        if (MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, argText.data(), bytes, text.data(), chars) != chars) {
            return false;
        }
        if (std::ranges::any_of(text, [](wchar_t argChar) { return argChar >= 0x80 && argChar <= 0x9F; })) {
            return false;
        }
        // U+0085 is a C1 control and was refused above, so it is not repeated here.
        return std::ranges::any_of(text, [](wchar_t argChar) {
            const bool space = argChar == L' ' || argChar == 0xA0 || argChar == 0x1680 ||
                               (argChar >= 0x2000 && argChar <= 0x200A) || argChar == 0x2028 || argChar == 0x2029 ||
                               argChar == 0x202F || argChar == 0x205F || argChar == 0x3000;
            return !space;
        });
    }

    std::optional<QuestJournalReading> QuestJournal::read(RE::PlayerCharacter& player) {
        // The private dialogue reading keeps every displayed objective of an incomplete quest, in one pass.
        const std::vector<Admit> passes{[](const RE::TESQuest&) { return Admission::Include; }};
        auto found = scan(player, passes);
        if (!found) {
            return std::nullopt;
        }
        std::vector<std::string> rows;
        rows.reserve(found->rows.size());
        for (auto& row : found->rows) {
            rows.push_back(std::move(row.text));
        }
        return QuestJournalReading{found->complete, std::move(rows)};
    }

    std::optional<std::string> QuestJournal::objectiveText(const RE::BGSQuestObjective& argObjective, std::uint32_t argInstance) {
        // The same checks as a journal row: only the qualified runtime, only plain text after substitution.
        const auto* quest = argObjective.ownerQuest;
        const auto* raw = argObjective.displayText.c_str();
        if (!supported() || !ActorCondition::onMainThread() || !quest || !raw || !*raw) {
            return std::nullopt;
        }
        auto text = expandAliases(raw, *quest, argInstance);
        if (!isPlainText(text, MAX_OBJECTIVE_BYTES)) {
            return std::nullopt;
        }
        return text;
    }

    std::string QuestJournal::expandAliases(const char* argRaw, const RE::TESQuest& argQuest, std::uint32_t argInstance) {
        // The function the journal menu uses to name the people and places of one quest instance.
        using Expand = void (*)(RE::BSString*, const RE::TESQuest*, std::uint32_t);
        const REL::Relocation<Expand> expand{RELOCATION_ID(23429, 23897)};
        RE::BSString resolved(argRaw);
        expand(&resolved, &argQuest, argInstance);
        return Text::from(resolved.c_str());
    }

    std::optional<ActiveQuestReading> QuestJournal::readActive(RE::PlayerCharacter& argPlayer) {
        // The tracked quests only, for quests.active.get.
        return readGrouped(argPlayer, false);
    }

    std::optional<ActiveQuestReading> QuestJournal::readJournal(RE::PlayerCharacter& argPlayer) {
        // Every journal quest, tracked ones first, for the followers' quest.journal.
        return readGrouped(argPlayer, true);
    }

    std::optional<ActiveQuestReading> QuestJournal::readGrouped(RE::PlayerCharacter& argPlayer, bool argWithUntracked) {
        // 1. Only quests that run and are live quest forms are admitted: the tracked ones in a first pass
        //    and, when asked, the untracked ones in a second, so the tracked rows fill the bounds first. A
        //    quest whose name is not plain text is left out and makes the reading partial.
        // 2. The admitted rows are grouped by quest in the order their first objective appears, and a
        //    row that is not plain text is left out so the bytes counted are the bytes sent.
        std::vector<ActiveQuest> quests;
        const auto admit = [&quests](const RE::TESQuest& argQuest, bool argTracked) {
            // The journal row already proves the quest is displayed, so its journal type is not checked.
            const bool ordinary = argQuest.GetFormType() == RE::FormType::Quest && !argQuest.IsDeleted();
            const bool running = argQuest.data.flags != RE::QuestFlag::kStopStart && argQuest.IsEnabled() && argQuest.IsRunning() &&
                                 !argQuest.IsStarting() && !argQuest.IsStopped();
            if (!ordinary || !running || argQuest.IsActive() != argTracked) {
                return Admission::Skip;
            }
            const auto formId = argQuest.GetFormID();
            if (std::ranges::any_of(quests, [formId](const ActiveQuest& argEarlier) { return argEarlier.formId == formId; })) {
                return Admission::Include;
            }
            auto name = Text::from(argQuest.GetFullName());
            if (!isPlainText(name, MAX_NAME_BYTES)) {
                return Admission::Partial;
            }
            quests.push_back({formId, std::move(name), {}, argTracked});
            return Admission::Include;
        };
        std::vector<Admit> passes{[&admit](const RE::TESQuest& argQuest) { return admit(argQuest, true); }};
        if (argWithUntracked) {
            passes.emplace_back([&admit](const RE::TESQuest& argQuest) { return admit(argQuest, false); });
        }
        auto found = scan(argPlayer, passes);
        if (!found) {
            return std::nullopt;
        }
        bool complete = found->complete;
        for (auto& row : found->rows) {
            const auto formId = row.quest->GetFormID();
            const auto quest = std::ranges::find_if(quests, [formId](const ActiveQuest& argQuest) { return argQuest.formId == formId; });
            if (quest == quests.end() || !isPlainText(row.text, MAX_OBJECTIVE_BYTES)) {
                complete = false;
                continue;
            }
            quest->objectives.push_back(std::move(row.text));
        }
        // A quest admitted just before a bound or a refused row may have no objective left.
        std::erase_if(quests, [](const ActiveQuest& argQuest) { return argQuest.objectives.empty(); });
        return ActiveQuestReading{complete, std::move(quests)};
    }

    std::optional<QuestJournal::Scan> QuestJournal::scan(RE::PlayerCharacter& argPlayer, const std::vector<Admit>& argPasses) {
        // Only the current player journal supplies visibility. The quest stage may include hidden objectives.
        // Apply the same instance-aware substitution that the journal uses before exporting any text.
        // Every pass walks the same first 256 rows; the 4 ms deadline and the objective and byte bounds
        // are shared, so a later pass only gets what an earlier one left.
        if (!supported() || !ActorCondition::onMainThread() || &argPlayer != RE::PlayerCharacter::GetSingleton()) {
            return std::nullopt;
        }
        constexpr std::ptrdiff_t OBJECTIVES_OFFSET = 0x588;
        constexpr std::size_t MAX_SCANNED_ROWS = 256;
        const auto& entries = REL::RelocateMember<RE::BSTArray<RE::BGSInstancedQuestObjective>>(&argPlayer, OBJECTIVES_OFFSET);
        if (entries.size() > 4096 || entries.size() > entries.capacity() || (entries.size() && !entries.data())) {
            return std::nullopt;
        }
        const auto deadline = std::chrono::steady_clock::now() + std::chrono::milliseconds(4);
        const auto scanned = std::min<std::size_t>(entries.size(), MAX_SCANNED_ROWS);
        std::vector<Row> rows;
        std::size_t bytes = 0;
        bool complete = scanned == entries.size();
        for (const auto& admit : argPasses) {
            for (std::size_t index = 0; index < scanned; ++index) {
                if (std::chrono::steady_clock::now() >= deadline) {
                    return Scan{false, std::move(rows)};
                }
                const auto& entry = entries[index];
                if (entry.InstanceState != RE::QUEST_OBJECTIVE_STATE::kDisplayed) {
                    continue;
                }
                const auto* objective = entry.Objective;
                const auto* quest = objective ? objective->ownerQuest : nullptr;
                const auto* raw = objective ? objective->displayText.c_str() : nullptr;
                if (!quest || !raw || !*raw) {
                    complete = false;
                    continue;
                }
                if (quest->IsCompleted()) {
                    continue;
                }
                const auto admission = admit(*quest);
                if (admission != Admission::Include) {
                    complete = complete && admission == Admission::Skip;
                    continue;
                }
                auto text = expandAliases(raw, *quest, entry.instanceID);
                if (text.empty() || text.find_first_of("<>") != std::string::npos || text.size() > MAX_OBJECTIVE_BYTES ||
                    std::ranges::any_of(text, [](unsigned char ch) { return ch < 32 || ch == 127; })) {
                    complete = false;
                    continue;
                }
                if (rows.size() == MAX_OBJECTIVES || bytes + text.size() > MAX_TOTAL_BYTES) {
                    return Scan{false, std::move(rows)};
                }
                bytes += text.size();
                rows.push_back({quest, std::move(text)});
            }
        }
        return Scan{complete, std::move(rows)};
    }
}
