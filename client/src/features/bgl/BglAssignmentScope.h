// Decides when an ordinary Background Life drive or slot list names one load-scoped assignment, and checks the
// playthrough and load session every Background Life write (bgl.drive, bgl.release, bgl.arrive, bgl.transfer) must
// name. The game thread checks this before it changes a slot or an inventory. Nothing here touches the engine.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <optional>
#include <string>
#include <string_view>

namespace chim {
    // Reads optional load scope on bgl.drive and bgl.drive.list, and tells when a slot may report it.
    class BglAssignmentScope {
    public:
        // Absent: the call left the scope out. Ready: all three ids are lowercase UUIDs. Invalid: a partial or bad scope.
        enum class Presence { Absent, Ready, Invalid };

        // The three ids a ready call names. token is assignment_id on a drive and request_id on a list.
        struct Identity {
            std::string playthroughId;
            std::string sessionId;
            std::string token;
        };

        // What one slot remembers after a scoped drive, in the form a list compares.
        struct Evidence {
            std::string playthroughId;
            std::string sessionId;
            std::string assignmentId;
            std::string actorRid;
            std::string mode;
            std::string targetRid;
        };

        // The load check of a Background Life write. Ready: playthrough_id and session_id are lowercase UUIDs naming
        // argCurrent. Missing: either is absent. Invalid: either is not a lowercase UUID. Mismatch: another
        // playthrough or load, or no game loaded.
        enum class LoadCheck { Ready, Missing, Invalid, Mismatch };
        static LoadCheck checkLoad(const nlohmann::json& argParams, const std::optional<LoadSession>& argCurrent);

        // Reads playthrough_id, session_id and assignment_id. A call with none of them is Absent.
        static Presence readDrive(const nlohmann::json& argParams, Identity& argIdentity);

        // Reads playthrough_id, session_id and request_id. A call with none of them is Absent.
        static Presence readList(const nlohmann::json& argParams, Identity& argIdentity);

        // True only when the stored assignment belongs to the list's load and the actor, mode and target are unchanged.
        // The list observation id is echoed separately and is not compared here.
        static bool reports(const Evidence& argEvidence, const Identity& argList, std::string_view argActorRid, std::string_view argMode,
            std::string_view argTargetRid);

    private:
        // Fills argIdentity when every named field is a lowercase UUID. Absent when all are missing.
        static Presence read(const nlohmann::json& argParams, Identity& argIdentity, std::string_view argThirdField);
    };
}
