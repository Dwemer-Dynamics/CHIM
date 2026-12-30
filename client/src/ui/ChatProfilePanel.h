// The Scene drawer edits the chosen row's profile and NPC settings.
// The separate Background Life shortcut stays bound to the opening NPC. The narrator form lists all profile labels.
// ChatView owns the page and opening. This class handles profile edits and Background Life rules.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <functional>
#include <optional>
#include <set>
#include <string>

namespace chim {
    // Static owner of the panel state. Every method runs on the game's main thread; HTTP answers are moved
    // back to it before they act, and an answer of an earlier opening, page load or game is dropped.
    class ChatProfilePanel {
    public:
        static constexpr auto SET_PROFILE_FUNCTION = "chimChatSetProfile";
        static constexpr auto SET_BGL_FUNCTION = "chimChatSetBgl";
        static constexpr auto SET_NARRATOR_PROFILES_FUNCTION = "chimChatSetNarratorProfiles";
        static constexpr auto EDIT_PATH = "/api/v1/edit/";
        // Profile settings and the single Recollections command supported by earlier chat pages.
        static constexpr auto RANDOM_KEY = "dialogue.connector.rotate";
        static constexpr auto MIDDLE_TERM_KEY = "memory.middle_term.enabled";
        static constexpr auto MODE_KEY = "llm.conversation_mode";
        // The Background Life rules route, the same one the Background Life page writes.
        static constexpr auto BGL_RULES_PATH = "/api/v1/bgl/npc-rules";
        static constexpr std::size_t MAX_PROFILES = 100;
        static constexpr std::size_t MAX_LABEL_LENGTH = 128;

        // Calls a page function with a JSON text; ChatView's own callPage, so the page must be ready.
        using PageCall = std::function<void(const char*, const std::string&)>;

        // The chat opened (opening argOpening of page argPage, game argSession): remembers argActor, the NPC
        // who would answer, or none when the narrator is addressed or nobody would, for Background Life. Row profiles load on demand.
        static void open(const PageCall& argCall, const std::string& argPage, std::uint64_t argOpening, const std::optional<LoadSession>& argSession,
            RE::FormID argActor, const std::string& argName, bool argNarrator);

        // The chat closed or its page was replaced: every answer still on its way is dropped.
        static void close();

        // A Profile menu or Background Life command of the current opening, for the game of argOriginEpoch:
        // {"action":"profileRefresh"}, {"action":"profileAssign","profile"}, {"action":"profileSetting",
        // "setting":"random"|"middleTerm","enabled"}, {"action":"npcSetting","key","on","expected"}
        // or {"action":"bgl","enabled"}. Returns false for any
        // other action, so ChatView can go on looking.
        static bool onCommand(const std::string& argAction, const nlohmann::json& argCommand, std::uint64_t argToken, std::uint64_t argOriginEpoch);

    private:
        // Reads, one after another, the LLM Model, the profiles, the NPC record, the NPC's settings and
        // the profile's settings, then shows the menu. Any failure shows it as unavailable.
        static void read();
        // Read or edit the selected row's switches, independently of the profile catalog.
        static void requestSwitches(const std::string& argKey, const nlohmann::json& argCommand);
        // Reads every profile's label for the narrator form's Profile choice, whoever answers. A failed read is
        // logged and leaves that choice with Default and the profile IDs it already has.
        static void readNarratorProfiles();
        // A GET whose 200 JSON object answer is handed to argOnBody on the game thread while this opening is current.
        static void fetch(const std::string& argPath, std::function<void(const nlohmann::json&)> argOnBody);
        // Writes one profile or NPC setting override at the revision last read, then reads everything again.
        static void writeSetting(const std::string& argEntity, std::int64_t argId, const char* argKey, bool argEnabled, const std::string& argRevision);
        // Assigns argProfile to the NPC, then reads everything again.
        static void assign(std::int64_t argProfile);
        // Adds the NPC to Background Life (true) or removes them (false), as the Background Life page does.
        static void writeBgl(bool argEnabled);
        // Tells the page the menu's state ("none", "loading", "ready" or "error") and, when not empty, what went wrong.
        static void showProfile(const std::string& argState, const std::string& argProblem = {}, const std::string& argRid = {});
        // Tells the page the Add BGL button's state and, when not empty, the outcome of the last press.
        static void showBgl(const std::string& argMessage = {});
        // True while the opening that asked (argOpening, argPage) is still the one shown, in the same game.
        static bool isCurrent(std::uint64_t argOpening, const std::string& argPage);

        static inline PageCall      call;
        static inline std::string   page;
        static inline std::uint64_t opening = 0;
        static inline std::optional<LoadSession> session;
        // Background Life stays bound to the opening, independently of the row being edited.
        static inline RE::FormID bglActor = 0;
        static inline std::string bglName;
        static inline bool bglRegistered = false;
        static inline std::uint64_t profileRead = 0;
        // The NPC this profile is about; characterId is 0 when the server has no record for it in this game.
        static inline RE::FormID    actor = 0;
        static inline std::string   actorName;
        static inline std::int64_t  characterId = 0;
        static inline bool          narrator = false;
        // What the last read found, shown to the page as it was read; null before a read finished.
        static inline nlohmann::json shown;
        static inline nlohmann::json switches;
        static inline bool readingSwitches = false;
        static inline std::set<std::int64_t> listedProfiles;
        static inline std::int64_t  profileInUse = 0;
        static inline bool          profileLocked = false;
        static inline std::string   randomRevision;
        static inline std::string   middleTermRevision;
        // True from a write until its answer, so one change at a time reaches the server.
        static inline bool          writing = false;
        // Background Life: the state this opening shows, set from the roster and from the last confirmed write.
        static inline bool          bglEnrolled = false;
        static inline bool          bglWriting = false;
        static inline bool          bglUnsupported = false;
    };
}
