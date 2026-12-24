// Optional load scope for ordinary Background Life drives and slot lists. See BglAssignmentScope.h.

#include "features/bgl/BglAssignmentScope.h"

#include "core/Uuid.h"

namespace chim {
    BglAssignmentScope::LoadCheck BglAssignmentScope::checkLoad(const nlohmann::json& argParams, const std::optional<LoadSession>& argCurrent) {
        // No unscoped write: a call from a server that names no load, or another one, changes nothing.
        if (!argParams.is_object() || !argParams.contains("playthrough_id") || !argParams.contains("session_id")) {
            return LoadCheck::Missing;
        }
        const auto& playthrough = argParams.at("playthrough_id");
        const auto& session = argParams.at("session_id");
        if (!playthrough.is_string() || !Uuid::isValid(playthrough.get_ref<const std::string&>()) || !session.is_string() ||
            !Uuid::isValid(session.get_ref<const std::string&>())) {
            return LoadCheck::Invalid;
        }
        if (!argCurrent || argCurrent->playthroughId != playthrough.get_ref<const std::string&>() ||
            argCurrent->sessionId != session.get_ref<const std::string&>()) {
            return LoadCheck::Mismatch;
        }
        return LoadCheck::Ready;
    }

    BglAssignmentScope::Presence BglAssignmentScope::readDrive(const nlohmann::json& argParams, Identity& argIdentity) {
        // A drive names its assignment. A list names the observation instead.
        return read(argParams, argIdentity, "assignment_id");
    }

    BglAssignmentScope::Presence BglAssignmentScope::readList(const nlohmann::json& argParams, Identity& argIdentity) {
        // The observation id is unique to this list, so a late answer cannot stand in for another.
        return read(argParams, argIdentity, "request_id");
    }

    BglAssignmentScope::Presence BglAssignmentScope::read(const nlohmann::json& argParams, Identity& argIdentity, std::string_view argThirdField) {
        // Missing keys are an old caller. A present key that is not a lowercase UUID is refused.
        if (!argParams.is_object()) {
            return Presence::Invalid;
        }
        const bool hasPlaythrough = argParams.contains("playthrough_id");
        const bool hasSession = argParams.contains("session_id");
        const bool hasToken = argParams.contains(argThirdField);
        if (!hasPlaythrough && !hasSession && !hasToken) {
            return Presence::Absent;
        }
        if (!hasPlaythrough || !hasSession || !hasToken) {
            return Presence::Invalid;
        }
        const auto& playthrough = argParams.at("playthrough_id");
        const auto& session = argParams.at("session_id");
        const auto& token = argParams.at(std::string(argThirdField));
        if (!playthrough.is_string() || !Uuid::isValid(playthrough.get_ref<const std::string&>()) || !session.is_string() ||
            !Uuid::isValid(session.get_ref<const std::string&>()) || !token.is_string() || !Uuid::isValid(token.get_ref<const std::string&>())) {
            return Presence::Invalid;
        }
        argIdentity.playthroughId = playthrough.get<std::string>();
        argIdentity.sessionId = session.get<std::string>();
        argIdentity.token = token.get<std::string>();
        return Presence::Ready;
    }

    bool BglAssignmentScope::reports(const Evidence& argEvidence, const Identity& argList, std::string_view argActorRid, std::string_view argMode,
        std::string_view argTargetRid) {
        // The list's own request id is echoed apart from this and is not compared. A matching actor, mode and
        // target without an assignment id is not evidence, and neither is the same tuple from another load.
        return !argEvidence.assignmentId.empty() && argEvidence.playthroughId == argList.playthroughId && argEvidence.sessionId == argList.sessionId &&
            argEvidence.actorRid == argActorRid && argEvidence.mode == argMode && argEvidence.targetRid == argTargetRid && !argActorRid.empty() &&
            !argMode.empty() && argMode != "none" && !argTargetRid.empty();
    }
}
