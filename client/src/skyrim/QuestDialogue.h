// Reads the quest dialogue the game itself would offer the player for one NPC right now, and runs one
// chosen line outside the dialogue menu. It knows nothing about the server: the vanilla quest feature
// (features/quests/VanillaQuestDialogue) decides what to list and what to run.

#pragma once

#include <atomic>
#include <cstdint>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <unordered_map>
#include <vector>

namespace chim {
    // Game thread only, except record(), which locks; buildIndex() runs once on the main thread at data load
    // and hands the plugin file scan to a background thread.
    class QuestDialogue {
    public:
        // The most offered lines one listing returns; the server accepts no more.
        static constexpr std::size_t MAX_OPTIONS = 32;
        // The longest prompt sent, in characters, as the server accepts it.
        static constexpr std::size_t MAX_PROMPT_CHARS = 300;

        // One stage a line's fragment sets, read from the fragment script's property values.
        struct StageSet {
            RE::TESQuest*      quest = nullptr;
            std::optional<int> stage;  // empty: the script names this quest but no stage value
            bool               end = true;  // set by the end fragment (false: the begin fragment)
        };

        // One property value the VMAD sets on the fragment script, kept so a run can bind the script itself.
        struct ScriptProperty {
            std::string   name;
            std::uint8_t  type = 0;          // VMAD type: 1 object, 2 string, 3 int, 4 float, 5 bool; arrays are not kept
            std::uint32_t objectRaw = 0;     // an object's raw FormID as stored; 0 is None
            RE::TESForm*  form = nullptr;    // an object's loaded form, null when not loaded
            std::int16_t  alias = -1;        // an object's quest alias, -1 when it names the form itself
            std::int32_t  intValue = 0;
            float         floatValue = 0.0f;
            bool          boolValue = false;
            std::string   text;
        };

        // The fragment part of a topic info's record, read from the plugin file that wins it.
        struct FragmentRecord {
            bool                    found = false;       // the record was located in the plugin file
            bool                    readable = false;    // the record was read (not compressed, VMAD parsed)
            std::string             script;              // the TIF script the fragments live on
            std::string             beginFragment;       // empty when there is no begin fragment
            std::string             endFragment;         // empty when there is no end fragment
            std::vector<StageSet>   stageSets;           // from the fragment script's properties
            std::vector<ScriptProperty> properties;      // the values the VMAD sets on the fragment script
            bool                    unsupportedProperty = false;  // it also sets an array, which is not kept
            std::vector<RE::FormID> linkedTopics;        // TCLT: topics offered after this line
            std::string             promptText;          // RNAM of a non-localized plugin
            std::uint32_t           promptId = 0;          // localized RNAM in the winning plugin
        };

        // Whether a line's fragment can run, as the server contract names it.
        enum class FragmentState {
            NONE,              // no fragment or follow-up
            LINK,              // no script, but the line opens the next dialogue choices
            RESOLVED,          // a fragment script and its functions were found
            MISSING_FUNCTION,  // the record names a fragment function its script does not have
            UNRESOLVED,        // the record could not be read, or the script is not known
        };

        // One line the player could say to the speaker now.
        struct Option {
            RE::TESQuest*         quest = nullptr;
            RE::TESTopic*         topic = nullptr;
            RE::TESTopicInfo*     info = nullptr;
            std::string           prompt;       // as the menu would show it, alias tags expanded
            std::string           speechCheck;  // none, persuade, bribe or intimidate
            FragmentState         fragment = FragmentState::NONE;
            std::vector<StageSet> stageSets;
            int                   rank = 0;
        };

        // Why a line could not be run.
        enum class RunOutcome {
            QUEUED,             // the fragments (or the Say call) were dispatched
            NO_FRAGMENT,        // nothing to run; the line was only marked said
            UNBOUND,            // the info's fragment script is not bound and could not be bound for the run
            MISSING_FUNCTION,   // the script lacks a named fragment function; nothing ran
            UNAVAILABLE,        // no script engine, or the call was refused
        };

        static QuestDialogue& get();

        // kDataLoaded, main thread: groups every topic by its owner quest, notes branch starts, and starts a
        // background thread that indexes the INFO records of every plugin that wins a player quest line.
        void buildIndex();

        // Lists the lines argSpeaker could be asked now, ranked, at most MAX_OPTIONS. A line whose
        // prompt cannot be shown as plain text (an unexpanded tag, a localized prompt with no topic
        // text, invalid UTF-8) is left out and counted in argDropped.
        std::vector<Option> list(RE::Actor* argSpeaker, std::size_t& argDropped);

        // True when argQuest's own dialogue conditions and then argInfo's conditions pass for (speaker, player).
        static bool conditionsPass(RE::TESTopicInfo* argInfo, RE::Actor* argSpeaker, RE::TESQuest* argQuest);

        // The fragment record of argInfo, read once from the winning plugin file. Until the background
        // index is ready it returns an empty record (not found) and caches nothing. Any thread.
        FragmentRecord record(RE::TESTopicInfo* argInfo);

        // Game thread: a player-dialogue line ended; the topics it links to (none included) replace what
        // that speaker offered next. A line of any other topic type is ignored.
        void noteLineEnded(RE::FormID argSpeakerId, RE::TESTopicInfo* argInfo);

        // Game thread: a load forgets every speaker's linked topics, as the menu starts fresh.
        void clearLinks();

        // Runs argInfo's begin and end fragments with argSpeaker as akSpeakerRef, then marks a say-once
        // info said and links its topics. argDone runs on the game thread once the end fragment
        // returned (true) or the run stopped because another game was loaded (false).
        RunOutcome runFragments(RE::Actor* argSpeaker, RE::TESTopicInfo* argInfo, std::uint64_t argEpoch, std::function<void(bool)> argDone);

        // Lets argSpeaker say argInfo's topic (ObjectReference.Say); the game picks the info again by its
        // own conditions and runs its fragments the normal way.
        RunOutcome runSay(RE::Actor* argSpeaker, RE::TESTopicInfo* argInfo);

        // True when every condition of argConditions passes, with Bethesda's OR-before-AND grouping.
        // argSpeaker is the subject and the player the target; argQuest resolves alias conditions.
        static bool evaluate(const RE::TESCondition& argConditions, RE::Actor* argSpeaker, RE::TESQuest* argQuest);

    private:
        // How a topic is reached in the dialogue menu.
        enum class Reach {
            TOP_LEVEL,  // starting topic of a top-level branch
            BLOCKING,   // starting topic of a blocking branch: the menu shows only those
            LINKED,     // offered by the last line this speaker said (TCLT)
            OTHER,      // a child topic not linked right now: not reachable, never listed
        };

        // Background thread: maps each INFO of argFiles to its file offset, then publishes the tables.
        void indexFiles(std::vector<std::string> argFiles);

        // The prompt of argInfo as the menu shows it, or empty when it cannot be shown as plain text.
        std::string promptFor(RE::TESQuest* argQuest, RE::TESTopic* argTopic, const FragmentRecord& argRecord) const;

        // Whether the fragment can run, checked against the script type when it is already loaded.
        static FragmentState fragmentState(const FragmentRecord& argRecord);

        // Topics grouped by owner quest, built once at kDataLoaded and only read afterwards (game thread).
        std::unordered_map<RE::TESQuest*, std::vector<RE::TESTopic*>> topicsByQuest;
        // Branch flags of each starting topic.
        std::unordered_map<RE::TESTopic*, std::uint32_t> branchStartFlags;
        // Records already read, by info FormID, and each plugin's INFO offsets; guarded by recordMutex.
        std::mutex                                                                         recordMutex;
        std::unordered_map<RE::FormID, FragmentRecord>                                     records;
        std::unordered_map<std::string, std::unordered_map<std::uint32_t, std::uint64_t>> infoOffsets;
        // Set once the background scan has published infoOffsets.
        std::atomic<bool> offsetsReady{false};
        // Topics the last line of each speaker links to (by speaker FormID). Game thread only.
        std::unordered_map<RE::FormID, std::vector<RE::FormID>> linkedBySpeaker;
    };
}
