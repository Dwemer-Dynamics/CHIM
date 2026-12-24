// Offline checks for ordinary Background Life assignment scope. This program does not link the game or chim.dll.

#include "features/bgl/BglAssignmentScope.h"

#include <iostream>
#include <string>

namespace {
    int failures = 0;

    // Records one failed check. A passing check is silent.
    void expect(bool argPassed, const char* argName) {
        if (!argPassed) {
            std::cerr << "FAIL " << argName << '\n';
            ++failures;
        }
    }

    constexpr const char* PLAYTHROUGH = "11111111-1111-4111-8111-111111111111";
    constexpr const char* SESSION = "22222222-2222-4222-8222-222222222222";
    constexpr const char* OTHER_SESSION = "33333333-3333-4333-8333-333333333333";
    constexpr const char* OTHER_PLAYTHROUGH = "66666666-6666-4666-8666-666666666666";
    constexpr const char* ASSIGNMENT = "44444444-4444-4444-8444-444444444444";
    constexpr const char* OBSERVATION = "55555555-5555-4555-8555-555555555555";
    constexpr const char* MALFORMED = "not-a-uuid";
    constexpr const char* TRUNCATED = "11111111-1111-4111-8111";

    // One stored assignment in the original playthrough and load.
    chim::BglAssignmentScope::Evidence evidenceFor() {
        chim::BglAssignmentScope::Evidence evidence;
        evidence.playthroughId = PLAYTHROUGH;
        evidence.sessionId = SESSION;
        evidence.assignmentId = ASSIGNMENT;
        evidence.actorRid = "000A2C94";
        evidence.mode = "travel";
        evidence.targetRid = "FF000801";
        return evidence;
    }

    // A list observation for that same load. argToken is the observation id, not the assignment id.
    chim::BglAssignmentScope::Identity listFor(const char* argToken) {
        chim::BglAssignmentScope::Identity identity;
        identity.playthroughId = PLAYTHROUGH;
        identity.sessionId = SESSION;
        identity.token = argToken;
        return identity;
    }
}

int main() {
    chim::BglAssignmentScope::Identity identity;
    expect(chim::BglAssignmentScope::readDrive({{"actor", {{"rid", "000A2C94"}}}, {"mode", "travel"}}, identity) ==
            chim::BglAssignmentScope::Presence::Absent,
        "old drive omits scope");
    expect(chim::BglAssignmentScope::readList(nlohmann::json::object(), identity) == chim::BglAssignmentScope::Presence::Absent, "old list omits scope");

    const nlohmann::json ready = {{"playthrough_id", PLAYTHROUGH}, {"session_id", SESSION}, {"assignment_id", ASSIGNMENT}, {"mode", "stay"}};
    expect(chim::BglAssignmentScope::readDrive(ready, identity) == chim::BglAssignmentScope::Presence::Ready, "drive scope ready");
    expect(identity.token == ASSIGNMENT && identity.sessionId == SESSION, "drive scope values");

    expect(chim::BglAssignmentScope::readDrive({{"playthrough_id", PLAYTHROUGH}, {"session_id", SESSION}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "partial drive scope");
    expect(chim::BglAssignmentScope::readDrive({{"playthrough_id", PLAYTHROUGH}, {"session_id", "SESSION"}, {"assignment_id", ASSIGNMENT}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "uppercase session refused");
    expect(chim::BglAssignmentScope::readDrive({{"playthrough_id", PLAYTHROUGH}}, identity) == chim::BglAssignmentScope::Presence::Invalid,
        "incomplete playthrough only");
    expect(chim::BglAssignmentScope::readDrive({{"session_id", SESSION}}, identity) == chim::BglAssignmentScope::Presence::Invalid,
        "incomplete session only");
    expect(chim::BglAssignmentScope::readDrive({{"assignment_id", ASSIGNMENT}}, identity) == chim::BglAssignmentScope::Presence::Invalid,
        "incomplete assignment only");
    expect(chim::BglAssignmentScope::readDrive({{"playthrough_id", PLAYTHROUGH}, {"assignment_id", ASSIGNMENT}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "incomplete drive missing session");
    expect(chim::BglAssignmentScope::readList({{"playthrough_id", PLAYTHROUGH}, {"session_id", SESSION}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "incomplete list missing request");
    expect(chim::BglAssignmentScope::readList({{"request_id", OBSERVATION}}, identity) == chim::BglAssignmentScope::Presence::Invalid,
        "incomplete list request only");
    expect(chim::BglAssignmentScope::readDrive({{"playthrough_id", MALFORMED}, {"session_id", SESSION}, {"assignment_id", ASSIGNMENT}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "malformed playthrough");
    expect(chim::BglAssignmentScope::readDrive({{"playthrough_id", PLAYTHROUGH}, {"session_id", SESSION}, {"assignment_id", TRUNCATED}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "truncated assignment id");
    expect(chim::BglAssignmentScope::readDrive({{"playthrough_id", 1}, {"session_id", SESSION}, {"assignment_id", ASSIGNMENT}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "non-string playthrough");
    expect(chim::BglAssignmentScope::readList({{"playthrough_id", PLAYTHROUGH}, {"session_id", SESSION}, {"request_id", MALFORMED}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "malformed request id");
    expect(chim::BglAssignmentScope::readList({{"playthrough_id", PLAYTHROUGH}, {"session_id", SESSION}, {"request_id", nullptr}}, identity) ==
            chim::BglAssignmentScope::Presence::Invalid,
        "null request id");
    expect(chim::BglAssignmentScope::readList({{"playthrough_id", PLAYTHROUGH}, {"session_id", SESSION}, {"request_id", OBSERVATION}}, identity) ==
            chim::BglAssignmentScope::Presence::Ready,
        "list scope ready");
    expect(identity.token == OBSERVATION, "list observation id");

    const auto evidence = evidenceFor();
    const auto list = listFor(ASSIGNMENT);
    expect(chim::BglAssignmentScope::reports(evidence, list, "000A2C94", "travel", "FF000801"), "exact slot reports the assignment");
    expect(!chim::BglAssignmentScope::reports(evidence, list, "000A2C94", "stay", "FF000801"), "mode mismatch");
    expect(!chim::BglAssignmentScope::reports(evidence, list, "00013BBB", "travel", "FF000801"), "actor mismatch");
    expect(!chim::BglAssignmentScope::reports(evidence, list, "000A2C94", "travel", "FF000802"), "target mismatch");
    expect(chim::BglAssignmentScope::reports(evidence, listFor(OBSERVATION), "000A2C94", "travel", "FF000801"),
        "a new observation still reports the same assignment");

    auto otherLoad = list;
    otherLoad.sessionId = OTHER_SESSION;
    expect(!chim::BglAssignmentScope::reports(evidence, otherLoad, "000A2C94", "travel", "FF000801"), "other session");
    auto otherPlaythrough = list;
    otherPlaythrough.playthroughId = OTHER_PLAYTHROUGH;
    expect(!chim::BglAssignmentScope::reports(evidence, otherPlaythrough, "000A2C94", "travel", "FF000801"), "different playthrough");
    auto storedPlaythrough = evidence;
    storedPlaythrough.playthroughId = OTHER_PLAYTHROUGH;
    expect(!chim::BglAssignmentScope::reports(storedPlaythrough, list, "000A2C94", "travel", "FF000801"), "stored playthrough differs");

    auto cleared = evidence;
    cleared.assignmentId.clear();
    expect(!chim::BglAssignmentScope::reports(cleared, list, "000A2C94", "travel", "FF000801"), "cleared assignment is not evidence");
    expect(!chim::BglAssignmentScope::reports(evidence, list, "000A2C94", "none", "FF000801"), "a released mode is not evidence");
    expect(!chim::BglAssignmentScope::reports(evidence, list, "", "travel", "FF000801"), "incomplete live actor id");
    expect(!chim::BglAssignmentScope::reports(evidence, list, "000A2C94", "travel", ""), "incomplete live target id");
    auto blankActor = evidence;
    blankActor.actorRid.clear();
    expect(!chim::BglAssignmentScope::reports(blankActor, list, "000A2C94", "travel", "FF000801"), "incomplete stored actor id");
    auto blankTarget = evidence;
    blankTarget.targetRid.clear();
    expect(!chim::BglAssignmentScope::reports(blankTarget, list, "000A2C94", "travel", "FF000801"), "incomplete stored target id");

    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "bgl assignment scope ok\n";
    return 0;
}
