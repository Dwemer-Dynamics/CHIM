// Offline checks for Interact composition sequencing, witness limits and the receipt body.
// This program does not link the game or chim.dll.

#include "features/interact/InteractRun.h"

#include <chrono>
#include <initializer_list>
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

    const char* PLAYTHROUGH = "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa";
    const char* SESSION = "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb";
    const char* REQUEST = "cccccccc-cccc-4ccc-8ccc-cccccccccccc";
    const char* RUN = "dddddddd-dddd-4ddd-8ddd-dddddddddddd";

    chim::InteractRun::Binding binding() {
        chim::InteractRun::Binding value;
        value.connection = 4;
        value.loadEpoch = 9;
        value.playthroughId = PLAYTHROUGH;
        value.sessionId = SESSION;
        value.requestId = REQUEST;
        value.targetRid = "0001A694";
        value.targetFormId = 0x00014ABC;
        value.targetHandle = 17;
        value.compositionId = "chim:mend";
        value.compositionRev = 3;
        return value;
    }

    nlohmann::json step(int argIndex, const char* argEffect, int argValue, std::initializer_list<int> argRequires, bool argAlive = true) {
        return {{"index", argIndex}, {"effect", argEffect}, {"value", argValue}, {"requires", argRequires}, {"alive", argAlive}};
    }

    chim::InteractRun::Witness witness(const char* argName, double argBefore, double argAfter) {
        return chim::InteractRun::Witness{argName, argBefore, argAfter};
    }

    bool keysAre(const nlohmann::json& argObject, std::initializer_list<const char*> argKeys) {
        if (!argObject.is_object() || argObject.size() != argKeys.size()) {
            return false;
        }
        for (const char* key : argKeys) {
            if (!argObject.contains(key)) {
                return false;
            }
        }
        return true;
    }

    // The failure callback, then the game-thread seal. The receipt JSON is not an argument, so this cannot rewrite it.
    struct RecoveryOrder {
        bool sealed = false;
        bool partialWork = false;
        bool loadMatches = true;
        bool deadlineOpen = true;
        bool probeInFlight = false;
        bool compatible = false;
        bool remembered = false;
        bool armed = false;
        bool delayFits = true;
        int probes = 0;
    };

    // Records the failure callback. A sealed receipt arms now and consumes a wake remembered earlier.
    // Partial work only remembers the wake.
    void recoveryFailure(RecoveryOrder& argOrder) {
        chim::InteractRun::MissedRecoveryFacts facts;
        facts.sealed = argOrder.sealed;
        facts.partialWork = argOrder.partialWork;
        facts.loadMatches = argOrder.loadMatches;
        facts.deadlineOpen = argOrder.deadlineOpen;
        facts.probeInFlight = argOrder.probeInFlight;
        const auto decision = chim::InteractRun::missedRecovery(facts);
        if (decision == chim::InteractRun::MissedRecovery::Remember) {
            argOrder.remembered = true;
            return;
        }
        if (decision != chim::InteractRun::MissedRecovery::ArmNow) {
            return;
        }
        // Arming now consumes a wake remembered before the seal, including when that delay was already armed.
        const bool canArm = !argOrder.armed && argOrder.delayFits && argOrder.probes < chim::InteractRun::MAX_RECEIPT_HEALTH_RECHECKS;
        if (canArm) {
            argOrder.armed = true;
            ++argOrder.probes;
        }
        if (argOrder.armed) {
            argOrder.remembered = false;
        }
    }

    // The game thread stores the body, then consumes one remembered wake.
    // A probe already in flight counts as armed, so this does not start another.
    void recoverySeal(RecoveryOrder& argOrder) {
        argOrder.sealed = true;
        if (!argOrder.remembered) {
            return;
        }
        chim::InteractRun::DeferredRecoveryFacts facts;
        facts.remembered = true;
        facts.sealed = true;
        facts.compatible = argOrder.compatible;
        facts.alreadyArmed = argOrder.armed || argOrder.probeInFlight;
        facts.capOpen = argOrder.probes < chim::InteractRun::MAX_RECEIPT_HEALTH_RECHECKS;
        facts.delayFits = argOrder.delayFits;
        argOrder.remembered = false;
        if (chim::InteractRun::deferredRecovery(facts) == chim::InteractRun::DeferredRecovery::Arm) {
            argOrder.armed = true;
            ++argOrder.probes;
        }
    }

    chim::InteractRun::Sequence sequenceOf(const nlohmann::json& argSteps) {
        const auto parsed = chim::InteractRun::parseSteps(argSteps);
        expect(parsed.has_value(), "plan parsed");
        return chim::InteractRun::Sequence(parsed ? *parsed : std::vector<chim::InteractRun::Step>{});
    }
}

int main() {
    using chim::InteractRun;
    const auto now = std::chrono::steady_clock::now();
    const auto caps = nlohmann::json{{"interact_compositions", true}, {"dialogue_plugin_actions", true}};
    expect(InteractRun::capabilityOn(caps), "literal true enables compositions");
    expect(!InteractRun::capabilityOn(nlohmann::json::object()), "missing capability stays off");
    expect(!InteractRun::capabilityOn({{"interact_compositions", 1}}), "integer capability stays off");
    expect(!InteractRun::capabilityOn({{"interact_compositions", "true"}}), "string capability stays off");
    expect(!InteractRun::capabilityOn({{"interact_compositions", false}}), "false capability stays off");

    const auto supported = InteractRun::supportedEffects();
    expect(supported.is_array() && supported.size() == 3, "three supported effects");
    expect(supported[0]["name"] == "heal" && supported[0]["v"] == 1 && supported[0]["v"].is_number_integer(), "heal version is integer 1");
    expect(supported[1]["name"] == "restore_stamina" && supported[2]["name"] == "restore_magicka", "stamina and magicka follow heal");

    const auto mend = nlohmann::json::array({step(0, "heal", 25, {}), step(1, "restore_stamina", 25, {0})});
    auto ordered = sequenceOf(mend);
    ordered.arm(now + std::chrono::seconds(InteractRun::DEADLINE_SECONDS));
    auto first = ordered.next(now);
    expect(first.action == InteractRun::Sequence::Next::Action::Execute && first.index == 0, "first step executes");
    expect(ordered.settle(now, first, InteractRun::Outcome::Applied, nullptr, witness("health", 40.0, 65.0)), "heal applied once");
    expect(!ordered.settle(now, first, InteractRun::Outcome::Applied, nullptr, witness("health", 40.0, 65.0)), "applied step is not run again");
    ordered.arm(now + std::chrono::seconds(InteractRun::DEADLINE_SECONDS));
    auto second = ordered.next(now);
    expect(second.action == InteractRun::Sequence::Next::Action::Execute && second.index == 1, "dependency allows the next step");
    expect(ordered.settle(now, second, InteractRun::Outcome::Applied, nullptr, witness("stamina", 10.0, 35.0)), "stamina applied");
    expect(ordered.complete(), "both steps recorded");

    auto blocked = sequenceOf(mend);
    blocked.arm(now + std::chrono::seconds(15));
    auto blockedFirst = blocked.next(now);
    expect(blocked.settle(now, blockedFirst, InteractRun::Outcome::Failed, InteractRun::REASON_NO_CHANGE, std::nullopt), "failed heal is final");
    blocked.arm(now + std::chrono::seconds(15));
    auto blockedSecond = blocked.next(now);
    expect(blockedSecond.action == InteractRun::Sequence::Next::Action::Skip && std::string_view(blockedSecond.reason) == InteractRun::REASON_DEPENDENCY,
        "unmet dependency skips");
    expect(blocked.settle(now, blockedSecond, InteractRun::Outcome::Skipped, blockedSecond.reason, std::nullopt), "skip recorded");
    expect(blocked.records()[1].outcome == InteractRun::Outcome::Skipped, "skipped step was not executed");

    auto expired = sequenceOf(nlohmann::json::array({step(0, "restore_magicka", 30, {}), step(1, "restore_stamina", 30, {})}));
    expired.arm(now - std::chrono::seconds(1));
    auto expiredFirst = expired.next(now);
    expect(expiredFirst.action == InteractRun::Sequence::Next::Action::Expire, "deadline expires before a restore");
    expect(expired.settle(now, expiredFirst, InteractRun::Outcome::Expired, InteractRun::REASON_DEADLINE, std::nullopt), "expiry recorded");
    expect(!expired.settle(now, expiredFirst, InteractRun::Outcome::Applied, nullptr, witness("magicka", 1.0, 31.0)), "expired step is not restored later");
    expired.arm(now + std::chrono::seconds(15));
    auto expiredSecond = expired.next(now);
    expect(expiredSecond.action == InteractRun::Sequence::Next::Action::Skip && std::string_view(expiredSecond.reason) == InteractRun::REASON_FOLLOWS_UNCERTAIN,
        "a later step skips after expiry");

    auto unknown = sequenceOf(nlohmann::json::array({step(0, "heal", 25, {})}));
    unknown.arm(now + std::chrono::seconds(15));
    auto unknownNext = unknown.next(now);
    expect(unknown.settle(now, unknownNext, InteractRun::Outcome::Unknown, InteractRun::REASON_UNBOUNDED, std::nullopt), "unbounded witness stops the step");
    expect(unknown.records()[0].outcome == InteractRun::Outcome::Unknown, "uncertain outcome is kept");

    auto downgraded = sequenceOf(nlohmann::json::array({step(0, "heal", 25, {})}));
    downgraded.arm(now + std::chrono::seconds(15));
    auto downgradedNext = downgraded.next(now);
    expect(downgraded.settle(now, downgradedNext, InteractRun::Outcome::Applied, nullptr, witness("health", 10.0, 50.0)), "oversized increase is recorded once");
    expect(downgraded.records()[0].outcome == InteractRun::Outcome::Unknown && !downgraded.records()[0].observed.has_value(), "oversized increase is not applied");

    expect(!InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 25, {}), step(1, "heal", 25, {}), step(2, "heal", 25, {}), step(3, "heal", 25, {}),
                step(4, "heal", 25, {}), step(5, "heal", 25, {})})),
        "six steps are rejected");
    expect(!InteractRun::parseSteps(nlohmann::json::array({step(0, "lock", 1, {})})), "unregistered effect is rejected");
    expect(!InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 0, {})})), "zero is below the restore range");
    expect(!InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 101, {})})), "101 is above the restore range");
    expect(!InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 25, {}, false)})), "a dead target is rejected");
    auto extra = step(0, "heal", 25, {});
    extra["narration"] = "no";
    expect(!InteractRun::parseSteps(nlohmann::json::array({extra})), "an extra step key is rejected");
    expect(!InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 25, {0})})), "a step cannot require itself");
    expect(!InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 25, {}), step(1, "restore_stamina", 25, {1})})), "a dependency cannot point forward");
    expect(InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 1, {}), step(1, "restore_magicka", 100, {0})})).has_value(), "bounds 1 and 100 are accepted");

    auto same = binding();
    expect(InteractRun::sameBinding(same, same), "a complete binding matches itself");
    auto otherConnection = same;
    otherConnection.connection = 5;
    expect(!InteractRun::sameBinding(same, otherConnection), "a new connection does not match");
    auto otherLoad = same;
    otherLoad.loadEpoch = 10;
    expect(!InteractRun::sameBinding(same, otherLoad), "a new load does not match");
    auto otherPlaythrough = same;
    otherPlaythrough.playthroughId = "eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee";
    expect(!InteractRun::sameBinding(same, otherPlaythrough), "another playthrough does not match");
    auto otherTarget = same;
    otherTarget.targetHandle = 18;
    expect(!InteractRun::sameBinding(same, otherTarget), "another actor handle does not match");
    auto otherForm = same;
    otherForm.targetFormId = 0x0001A694;
    expect(!InteractRun::sameBinding(same, otherForm), "another local form id does not match");
    auto otherRevision = same;
    otherRevision.compositionRev = 4;
    expect(!InteractRun::sameBinding(same, otherRevision), "another composition revision does not match");

    const auto request = InteractRun::runRequest(same);
    expect(keysAre(request, {"composition_id", "rev", "playthrough_id", "session_id", "request_id", "target_rid", "target_kind", "effects_supported"}),
        "run request keys");
    expect(!request.contains("target_form_id") && request["target_rid"] == "0001A694" && request["target_kind"] == "living" && request["rev"] == 3,
        "target_rid is the wire target and the local form id is not sent");
    expect(same.targetFormId == 0x00014ABC && same.targetHandle == 17, "the local form id and handle stay on the binding");
    expect(request["effects_supported"][0]["v"].is_number_integer(), "supported effect version stays an integer");

    const auto admissionBody = nlohmann::json{{"run_id", RUN}, {"deadline_s", 15}, {"expires_at", "2026-11-27T12:00:00Z"}, {"steps", mend}, {"ignored", true}};
    const auto admission = InteractRun::parseAdmission(admissionBody);
    expect(admission.has_value() && admission->runId == RUN && admission->steps.size() == 2, "admission keeps the checked steps");
    expect(!InteractRun::parseAdmission({{"run_id", RUN}, {"deadline_s", 30}, {"expires_at", "2026-11-27T12:00:00Z"}, {"steps", mend}}), "a different deadline is rejected");

    const nlohmann::json pluginCompletion = {{"requestId", REQUEST}, {"outcome", "succeeded"}, {"source", "plugin"}};
    expect(InteractRun::isPluginCompletion(pluginCompletion), "a plugin completion is recognized");
    expect(!InteractRun::parseSteps(pluginCompletion), "a plugin completion is not a plan");
    expect(!InteractRun::parseAdmission(pluginCompletion), "a plugin completion is not a run");
    expect(std::string_view(InteractRun::outcomeWire(InteractRun::Outcome::Applied)) == "applied", "applied is the composition word");
    expect(std::string_view(InteractRun::outcomeWire(InteractRun::Outcome::Applied)) != "succeeded", "succeeded is not a composition outcome");

    const auto receipt = InteractRun::receiptObject(same, RUN, ordered.steps(), ordered.records());
    expect(receipt.has_value(), "a finished sequence makes one receipt");
    if (receipt) {
        expect(keysAre(*receipt, {"run_id", "request_id", "session_id", "playthrough_id", "target_rid", "steps"}), "receipt keys");
        expect(!receipt->contains("source") && !InteractRun::isPluginCompletion(*receipt), "a receipt is not a plugin completion");
        expect((*receipt)["steps"][0]["outcome"] == "applied" && (*receipt)["steps"][0]["observed"]["av"] == "health", "applied heal carries the witness");
        expect(keysAre((*receipt)["steps"][0]["observed"], {"av", "before", "after"}), "witness keys");
        expect(!(*receipt)["steps"][0].contains("reason"), "applied has no reason");
    }
    expect(InteractRun::receiptObject(same, RUN, blocked.steps(), blocked.records()).has_value(), "a skipped dependency still has a receipt");
    expect(receipt && !receipt->contains("target_form_id"), "a receipt names the target by rid");

    auto fraction = step(0, "heal", 1, {});
    fraction["value"] = 12.5;
    const auto fractional = InteractRun::parseSteps(nlohmann::json::array({fraction}));
    expect(fractional && fractional->size() == 1 && fractional->front().value == 12.5, "fractional magnitudes stay exact");

    const auto deadlineText = "2026-11-27T12:00:00Z";
    const auto deadline = InteractRun::expiresAt(deadlineText);
    const auto epoch = InteractRun::expiresAt("1970-01-01T00:00:00Z");
    expect(epoch && *epoch == std::chrono::system_clock::time_point{}, "expiry uses the UTC epoch");
    expect(deadline.has_value(), "a server expiry parses");
    expect(!InteractRun::expiresAt("2026-11-27 12:00:00Z") && !InteractRun::expiresAt("2023-02-29T00:00:00Z"), "a loose or impossible expiry is rejected");
    const auto leap = InteractRun::expiresAt("2024-02-29T00:00:00Z");
    const auto dayBeforeLeap = InteractRun::expiresAt("2024-02-28T00:00:00Z");
    expect(leap && dayBeforeLeap && *leap - *dayBeforeLeap == std::chrono::hours(24), "a leap day is one day later");
    constexpr auto latestUtc = std::chrono::seconds{253402300799};
    const auto latestExpiry = InteractRun::expiresAt("9999-12-31T23:59:59Z");
    const auto latestNative = std::chrono::duration_cast<std::chrono::seconds>(std::chrono::system_clock::duration::max());
    if (latestUtc <= latestNative) {
        expect(latestExpiry && latestExpiry->time_since_epoch() == latestUtc, "a UTC second inside the system clock range is kept");
    } else {
        expect(!latestExpiry, "a UTC second past the system clock range is rejected");
    }

    auto interrupted = sequenceOf(nlohmann::json::array({step(0, "heal", 25, {}), step(1, "restore_stamina", 25, {0}), step(2, "restore_magicka", 10, {1})}));
    interrupted.arm(now + std::chrono::seconds(15));
    auto interruptedFirst = interrupted.next(now);
    expect(interrupted.settle(now, interruptedFirst, InteractRun::Outcome::Applied, nullptr, witness("health", 40.0, 65.0)), "the first step is applied before the disconnect");
    const auto appliedBefore = interrupted.records()[0].observed;
    expect(interrupted.interrupt(now), "a disconnect closes the steps that did not run");
    expect(interrupted.complete() && interrupted.records().size() == 3, "the partial run has one record per step");
    expect(interrupted.records()[0].outcome == InteractRun::Outcome::Applied && appliedBefore && interrupted.records()[0].observed &&
            interrupted.records()[0].observed->before == appliedBefore->before && interrupted.records()[0].observed->after == appliedBefore->after,
        "the applied witness is unchanged");
    expect(interrupted.records()[1].outcome == InteractRun::Outcome::Unknown && std::string_view(interrupted.records()[1].reason) == InteractRun::REASON_INTERRUPTED,
        "the step in between is not applied again");
    expect(interrupted.records()[2].outcome == InteractRun::Outcome::Skipped && std::string_view(interrupted.records()[2].reason) == InteractRun::REASON_FOLLOWS_UNCERTAIN,
        "a later step stays skipped");
    const auto interruptedCount = interrupted.records().size();
    expect(interrupted.interrupt(now) && interrupted.records().size() == interruptedCount, "closing the same run again adds nothing");
    expect(interrupted.next(now).action == InteractRun::Sequence::Next::Action::Finished, "a closed run does not execute");
    expect(!interrupted.settle(now, interruptedFirst, InteractRun::Outcome::Applied, nullptr, witness("health", 40.0, 65.0)), "an applied step is not restored on replay");

    auto interruptedReceipt = InteractRun::receiptObject(same, RUN, interrupted.steps(), interrupted.records());
    expect(interruptedReceipt.has_value(), "a partial disconnect still has one receipt");
    const auto savedReceipt = interruptedReceipt ? interruptedReceipt->dump() : std::string();
    InteractRun::RecoveryTicket ticket;
    ticket.body = interruptedReceipt ? *interruptedReceipt : nlohmann::json::object();
    ticket.expiresAt = deadlineText;
    ticket.loadEpoch = same.loadEpoch;
    ticket.playthroughId = same.playthroughId;
    ticket.sessionId = same.sessionId;
    InteractRun::RecoveryNow live;
    live.loadEpoch = same.loadEpoch;
    live.playthroughId = same.playthroughId;
    live.sessionId = same.sessionId;
    live.compatible = false;
    live.now = *deadline - std::chrono::hours(1);
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Hold, "a disconnect keeps the receipt");
    expect(ticket.body.dump() == savedReceipt, "holding the receipt does not rewrite it");
    live.compatible = true;
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Resend, "the same session posts the receipt again");
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Resend && ticket.body.dump() == savedReceipt,
        "a same-session replay sends that exact receipt");
    live.now = *deadline;
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Resend, "the deadline itself is still in time");
    live.now = *deadline + std::chrono::seconds(1);
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Clear, "one second past the deadline forgets the receipt");
    live.now = *deadline - std::chrono::hours(1);
    live.loadEpoch = same.loadEpoch + 1;
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Clear, "a new load forgets the receipt");
    live.loadEpoch = same.loadEpoch;
    live.sessionId = "eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee";
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Clear, "another load session forgets the receipt");
    live.sessionId = same.sessionId;
    live.playthroughId = "eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee";
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Clear, "another playthrough forgets the receipt");

    auto expiredRun = sequenceOf(nlohmann::json::array({step(0, "restore_magicka", 30, {}), step(1, "restore_stamina", 30, {})}));
    expiredRun.arm(now - std::chrono::seconds(1));
    expect(expiredRun.interrupt(now), "an expired step can be closed without a restore");
    expect(expiredRun.records().size() == 2 && expiredRun.records()[0].outcome == InteractRun::Outcome::Expired, "expiry is recorded instead of applied");
    expect(std::string_view(expiredRun.records()[0].reason) == InteractRun::REASON_DEADLINE, "the expired step keeps the deadline reason");
    expect(expiredRun.records()[1].outcome == InteractRun::Outcome::Skipped, "the step after expiry is skipped");
    const auto expiredOutcome = expiredRun.records()[0].outcome;
    expect(expiredRun.interrupt(now) && expiredRun.records()[0].outcome == expiredOutcome && expiredRun.records().size() == 2, "expiry is not applied on a second close");

    const nlohmann::json mendRow = {{"id", "chim:mend"}, {"rev", 3}, {"label", "Mend"}, {"target", "living"},
        {"steps", nlohmann::json::array({{{"effect", "heal"}, {"value", 25}}, {{"effect", "restore_stamina"}, {"value", 25}}})}};
    const nlohmann::json lockRow = {{"id", "bad:lock"}, {"rev", 1}, {"label", "Lock"}, {"target", "object"},
        {"steps", nlohmann::json::array({{{"effect", "lock"}, {"value", 1}}})}};
    const nlohmann::json focusRow = {{"id", "chim:revive_focus"}, {"rev", 2}, {"label", "Revive focus"}, {"target", "living"},
        {"steps", nlohmann::json::array({{{"effect", "restore_magicka"}, {"value", 30}}, {{"effect", "restore_stamina"}, {"value", 30}}})}};
    const auto catalog = InteractRun::parseCatalog({{"rev_set", "list-1"}, {"compositions", nlohmann::json::array({mendRow, lockRow, focusRow})}});
    expect(catalog.has_value() && catalog->revSet == "list-1" && catalog->compositions.size() == 2, "one bad composition is left out");
    expect(catalog && catalog->compositions[0].id == "chim:mend" && catalog->compositions[1].id == "chim:revive_focus", "the living compositions remain");
    expect(!InteractRun::parseCatalog({{"rev_set", ""}, {"compositions", nlohmann::json::array()}}), "a blank rev_set is rejected");

    const auto mendPlan = InteractRun::parseSteps(mend);
    expect(catalog && mendPlan && InteractRun::sameOffer(catalog->compositions[0].steps, *mendPlan), "the admitted plan matches the chosen list");
    const auto reversed = InteractRun::parseSteps(nlohmann::json::array({step(0, "restore_stamina", 25, {}), step(1, "heal", 25, {0})}));
    expect(catalog && reversed && !InteractRun::sameOffer(catalog->compositions[0].steps, *reversed), "reversed effects do not match the chosen list");
    const auto renamed = InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 25, {}), step(1, "restore_magicka", 25, {0})}));
    expect(catalog && renamed && !InteractRun::sameOffer(catalog->compositions[0].steps, *renamed), "a different effect name does not match the chosen list");
    const auto shorter = InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 25, {})}));
    expect(catalog && shorter && !InteractRun::sameOffer(catalog->compositions[0].steps, *shorter), "a different step count does not match the chosen list");
    const auto otherAmount = InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 25, {}), step(1, "restore_stamina", 24, {0})}));
    expect(catalog && otherAmount && !InteractRun::sameOffer(catalog->compositions[0].steps, *otherAmount), "a different magnitude does not match the chosen list");
    const std::vector<InteractRun::ListedStep> emptyOffer;
    const std::vector<InteractRun::Step> emptyPlan;
    expect(!InteractRun::sameOffer(emptyOffer, emptyPlan), "an empty list is not a plan");
    const std::vector<InteractRun::ListedStep> fractionOffer{{"heal", 12.5}};
    auto sameFraction = step(0, "heal", 1, {});
    sameFraction["value"] = 12.5;
    const auto sameFractionPlan = InteractRun::parseSteps(nlohmann::json::array({sameFraction}));
    expect(fractional && sameFractionPlan && InteractRun::sameOffer(fractionOffer, *sameFractionPlan) &&
            sameFractionPlan->front().value == fractional->front().value,
        "the same fractional amount matches the chosen list");
    auto quarter = step(0, "heal", 1, {});
    quarter["value"] = 12.25;
    const auto quarterPlan = InteractRun::parseSteps(nlohmann::json::array({quarter}));
    expect(fractional && quarterPlan && !InteractRun::sameOffer(fractionOffer, *quarterPlan), "a different fraction does not match the chosen amount");
    const auto wholePlan = InteractRun::parseSteps(nlohmann::json::array({step(0, "heal", 12, {})}));
    expect(fractional && wholePlan && !InteractRun::sameOffer(fractionOffer, *wholePlan), "a whole amount is not the listed fraction");

    const auto admissionDeadline = now + std::chrono::seconds(InteractRun::DEADLINE_SECONDS);
    expect(InteractRun::admissionCurrent(admissionDeadline, admissionDeadline), "the admission deadline instant is still open");
    expect(!InteractRun::admissionCurrent(admissionDeadline, admissionDeadline + std::chrono::seconds(1)), "one second later the run is no longer admitted");

    InteractRun::ReceiptReport receiptReport;
    receiptReport.sameLoad = true;
    receiptReport.currentSend = true;
    receiptReport.attempts = 1;
    receiptReport.status = 0;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Retry, "the first transport failure retries on this load");
    receiptReport.status = 503;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Retry, "the first 503 retries on this load");
    receiptReport.status = 502;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Retry, "the first 502 retries on this load");
    receiptReport.status = 504;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Retry, "the first 504 retries on this load");
    receiptReport.attempts = InteractRun::MAX_RECEIPT_ATTEMPTS;
    receiptReport.status = 503;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Hold, "a second 503 does not start a third send");
    receiptReport.status = 502;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Hold, "a second 502 does not start a third send");
    receiptReport.status = 504;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Hold, "a second 504 does not start a third send");
    receiptReport.status = 0;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Hold, "a second transport failure waits for the deadline");
    live.loadEpoch = same.loadEpoch;
    live.playthroughId = same.playthroughId;
    live.sessionId = same.sessionId;
    live.compatible = false;
    live.now = *deadline - std::chrono::hours(1);
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Hold, "two failures still hold the original receipt before the deadline");
    live.now = *deadline + std::chrono::seconds(1);
    expect(InteractRun::recoveryDecision(ticket, live) == InteractRun::RecoveryDecision::Clear, "the deadline releases that receipt without a new handshake");
    live.now = *deadline - std::chrono::hours(1);
    receiptReport.attempts = 1;
    receiptReport.status = 400;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Terminal, "HTTP 400 is terminal");
    receiptReport.status = 409;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Terminal, "HTTP 409 is terminal");
    receiptReport.currentSend = false;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Ignore, "a stale 409 does not refuse the newer send");
    receiptReport.proven = true;
    receiptReport.status = 200;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Accept, "a recorded receipt on this load is kept from the older send");
    receiptReport.sameLoad = false;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Ignore, "a recorded receipt from another load is not applied here");
    receiptReport.sameLoad = true;
    receiptReport.currentSend = true;
    receiptReport.proven = false;
    receiptReport.withdrawn = true;
    receiptReport.status = 503;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Hold, "a withdrawn send is not a new attempt");
    expect(InteractRun::refundWithdrawnAttempt(receiptReport), "a withdrawn current send gives that attempt back");
    receiptReport.currentSend = false;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Ignore, "a withdrawn stale send does not clear the newer send");
    expect(!InteractRun::refundWithdrawnAttempt(receiptReport), "a withdrawn stale send does not refund the live generation");
    receiptReport.sameLoad = false;
    receiptReport.currentSend = true;
    expect(!InteractRun::refundWithdrawnAttempt(receiptReport), "a withdrawn send from another load does not refund this generation");
    receiptReport.sameLoad = true;
    receiptReport.withdrawn = false;
    receiptReport.currentSend = false;
    receiptReport.status = 502;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Ignore, "a stale 502 does not retry or clear the newer send");
    receiptReport.status = 504;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Ignore, "a stale 504 does not retry or clear the newer send");
    expect(ticket.body["target_rid"] == "0001A694" && same.targetFormId == 0x00014ABC && same.targetHandle == 17 && ticket.loadEpoch == same.loadEpoch,
        "the local target and original load stay on the held receipt");

    const auto steady = std::chrono::steady_clock::time_point{std::chrono::seconds{50}};
    const auto wall = std::chrono::system_clock::time_point{std::chrono::seconds{1'700'000'000}};
    const auto reserve = InteractRun::RECEIPT_SUBMISSION_RESERVE;
    const auto fractionalExpires = wall + reserve + std::chrono::milliseconds(400);
    const auto fractionalCutoff = InteractRun::executionCutoff(fractionalExpires, wall, steady);
    expect(fractionalCutoff && *fractionalCutoff - steady == std::chrono::milliseconds(400),
        "offline, a fractional remainder is the whole execution budget");
    expect(!InteractRun::executionCutoff(wall - std::chrono::seconds(1), wall, steady), "a past server expiry is a stale admission");
    const auto atExpiry = InteractRun::executionCutoff(wall, wall, steady);
    expect(atExpiry && *atExpiry < steady, "the expiry instant itself does not start an effect");
    const auto atReserve = InteractRun::executionCutoff(wall + reserve, wall, steady);
    expect(atReserve && *atReserve < steady, "a remaining time equal to the reserve does not start an effect");
    const auto aboveReserve = InteractRun::executionCutoff(wall + reserve + std::chrono::milliseconds(1), wall, steady);
    expect(aboveReserve && *aboveReserve - steady == std::chrono::milliseconds(1), "one millisecond above the reserve is still execution time");

    const auto protocol = std::chrono::seconds{InteractRun::MAX_STEPS * InteractRun::DEADLINE_SECONDS};
    const auto horizon = protocol + InteractRun::EXPIRY_CLOCK_MARGIN;
    const auto atHorizon = InteractRun::executionCutoff(wall + horizon, wall, steady);
    expect(atHorizon && *atHorizon - steady == protocol - reserve, "a lagging wall clock does not extend effects past the protocol TTL");
    expect(!InteractRun::executionCutoff(wall + horizon + std::chrono::seconds(1), wall, steady), "one second past the admission horizon is not converted");
    const auto fractionalWall = wall + std::chrono::milliseconds(250);
    const auto fractionalHorizon = fractionalWall + horizon;
    const auto fractionalHorizonCutoff = InteractRun::executionCutoff(fractionalHorizon, fractionalWall, steady);
    expect(fractionalHorizonCutoff && *fractionalHorizonCutoff - steady == protocol - reserve,
        "a fractional wall clock keeps the protocol effect cap");
    expect(!InteractRun::executionCutoff(fractionalHorizon + std::chrono::system_clock::duration(1), fractionalWall, steady),
        "one tick past a fractional horizon is not converted");
    const auto underHorizon = InteractRun::executionCutoff(wall + horizon - std::chrono::milliseconds(1), wall, steady);
    expect(underHorizon && *underHorizon - steady == protocol - reserve,
        "a fractional second under the admission horizon stays inside the protocol effect cap");
    const auto atProtocol = InteractRun::executionCutoff(wall + protocol, wall, steady);
    const auto receiptProtocol = InteractRun::receiptDeadline(wall + protocol, wall, steady);
    expect(receiptProtocol && *receiptProtocol - steady == protocol, "the receipt deadline is the protocol TTL");
    expect(atProtocol && receiptProtocol && *atProtocol == *receiptProtocol - reserve,
        "effects stop one reserve before that receipt deadline");
    const auto receiptHorizon = InteractRun::receiptDeadline(wall + horizon, wall, steady);
    expect(receiptHorizon && receiptProtocol && *receiptHorizon == *receiptProtocol,
        "the clock margin does not extend the receipt wait");
    expect(!InteractRun::receiptDeadline(wall + horizon + std::chrono::seconds(1), wall, steady),
        "a receipt past the admission horizon is not kept");
    const auto underProtocol = InteractRun::receiptDeadline(wall + protocol - std::chrono::milliseconds(1), wall, steady);
    expect(underProtocol && *underProtocol - steady == protocol - std::chrono::milliseconds(1),
        "a fractional second under the protocol TTL stays on the receipt deadline");
    const auto skewedWall = wall - std::chrono::minutes(1);
    const auto skewedReceipt = InteractRun::receiptDeadline(wall + protocol, skewedWall, steady);
    const auto skewedCutoff = InteractRun::executionCutoff(wall + protocol, skewedWall, steady);
    expect(skewedReceipt && *skewedReceipt - steady == protocol, "one minute of wall lag does not extend the receipt past the protocol TTL");
    expect(skewedCutoff && *skewedCutoff - steady == protocol - reserve, "one minute of wall lag does not extend effects past the protocol TTL");
    expect(!InteractRun::receiptDeadline(wall + protocol, wall - std::chrono::hours(1), steady),
        "a wall clock set back by an hour is not admitted");
    const auto oneBudget = std::chrono::seconds(InteractRun::DEADLINE_SECONDS);
    const auto laggedOne = wall + std::chrono::seconds(74);
    const auto oneFromStart = InteractRun::receiptDeadline(laggedOne, wall, steady, 1, steady);
    const auto oneCutoff = InteractRun::executionCutoff(laggedOne, wall, steady, 1, steady);
    expect(oneFromStart && *oneFromStart - steady == oneBudget, "a lagging one-step expiry does not keep a 74 second receipt");
    expect(oneCutoff && oneFromStart && *oneCutoff == *oneFromStart - reserve, "a lagging one-step expiry stops effects one reserve earlier");
    const auto fromSample = InteractRun::receiptDeadline(laggedOne, wall, steady, 1, std::nullopt);
    expect(fromSample && *fromSample - steady == oneBudget, "without a request start one step is one TTL from the sample");
    const auto startedEarly = steady - std::chrono::milliseconds(10400);
    const auto measured = InteractRun::receiptDeadline(laggedOne, wall, steady, 1, startedEarly);
    expect(measured && *measured == startedEarly + oneBudget, "one step is measured from the request start");
    const auto measuredCutoff = InteractRun::executionCutoff(laggedOne, wall, steady, 1, startedEarly);
    expect(measuredCutoff && measured && *measuredCutoff == *measured - reserve, "effects use the same request-start receipt bound");
    expect(!InteractRun::receiptDeadline(laggedOne, wall, steady, 1, steady - oneBudget),
        "a request start one TTL ago does not keep a one-step receipt");
    expect(!InteractRun::executionCutoff(laggedOne, wall, steady, 1, steady - oneBudget),
        "a closed one-step window does not start an effect");
    const auto justOpen = steady - oneBudget + std::chrono::steady_clock::duration{1};
    const auto sliver = InteractRun::receiptDeadline(laggedOne, wall, steady, 1, justOpen);
    expect(sliver && *sliver == justOpen + oneBudget, "one tick of a one-step TTL is still a receipt window");
    const auto sliverCutoff = InteractRun::executionCutoff(laggedOne, wall, steady, 1, justOpen);
    expect(sliverCutoff && *sliverCutoff < steady, "one tick of receipt time does not start an effect");
    const auto sooner = InteractRun::receiptDeadline(wall + std::chrono::seconds(3), wall, steady, 4, steady - std::chrono::seconds(1));
    expect(sooner && *sooner - steady == std::chrono::seconds(3), "a sooner server expiry stays inside the step budget");
    const auto three = InteractRun::receiptDeadline(wall + horizon, wall, steady, 3, steady);
    const auto threeCutoff = InteractRun::executionCutoff(wall + horizon, wall, steady, 3, steady);
    expect(three && *three - steady == std::chrono::seconds(45), "three steps are three protocol TTLs from the request start");
    expect(threeCutoff && three && *threeCutoff == *three - reserve, "effects stop one reserve before the three-step receipt");
    const auto fiveStart = steady - std::chrono::seconds(10);
    const auto five = InteractRun::receiptDeadline(wall + horizon, wall, steady, InteractRun::MAX_STEPS, fiveStart);
    expect(five && *five == fiveStart + protocol, "five steps stay inside the protocol TTL measured from the request start");
    const auto futureStart = InteractRun::receiptDeadline(wall + std::chrono::seconds(40), wall, steady, 1, steady + std::chrono::seconds(2));
    expect(futureStart && *futureStart - steady == oneBudget, "a request start after the sample is not a measurement");
    expect(!InteractRun::receiptDeadline(wall - std::chrono::seconds(1), wall, steady, 1, steady),
        "a past server expiry is not given the step budget");
    expect(!InteractRun::receiptDeadline(wall + oneBudget, wall, steady, 0, std::nullopt), "zero steps are not a receipt window");
    expect(!InteractRun::executionCutoff(wall + oneBudget, wall, steady, 0, std::nullopt), "zero steps are not an effect window");
    expect(!InteractRun::receiptDeadline(wall + oneBudget, wall, steady, InteractRun::MAX_STEPS + 1, std::nullopt),
        "six steps are not a receipt window");
    expect(!InteractRun::receiptDeadline(wall + horizon + std::chrono::seconds(1), wall, steady, 1, steady),
        "one step past the admission horizon is still not converted");
    if (latestUtc <= latestNative) {
        const auto distant = InteractRun::expiresAt("9999-12-31T23:59:59Z");
        expect(distant && !InteractRun::executionCutoff(*distant, wall, steady), "a year-9999 expiry is beyond the protocol horizon");
    }

    const auto tightExpires = wall + std::chrono::milliseconds(250);
    const auto tightCutoff = InteractRun::executionCutoff(tightExpires, wall, steady);
    expect(tightCutoff && *tightCutoff < steady, "inside the reserve a one-step plan is not given a fresh 15 seconds");
    auto oneStep = sequenceOf(nlohmann::json::array({step(0, "heal", 25, {})}));
    expect(oneStep.cap(*tightCutoff), "the one-step cutoff is bound once");
    expect(!oneStep.cap(*tightCutoff + std::chrono::seconds(InteractRun::DEADLINE_SECONDS)), "the one-step cutoff is not extended");
    oneStep.arm(steady + std::chrono::seconds(InteractRun::DEADLINE_SECONDS));
    expect(oneStep.next(steady).action == InteractRun::Sequence::Next::Action::Expire, "a one-step plan past the cutoff expires before a restore");
    expect(oneStep.interrupt(steady), "a one-step deadline seals without a restore");
    expect(oneStep.complete() && oneStep.records().size() == 1 && oneStep.records()[0].outcome == InteractRun::Outcome::Expired &&
            std::string_view(oneStep.records()[0].reason) == InteractRun::REASON_DEADLINE,
        "the only step is a deadline row");
    expect(InteractRun::receiptObject(same, RUN, oneStep.steps(), oneStep.records()).has_value(), "a one-step deadline still has a receipt");

    auto partial = sequenceOf(nlohmann::json::array(
        {step(0, "heal", 25, {}), step(1, "restore_stamina", 25, {0}), step(2, "restore_magicka", 10, {1})}));
    expect(partial.cap(*fractionalCutoff), "the multi-step cutoff is bound once");
    expect(!partial.cap(*fractionalCutoff + std::chrono::seconds(InteractRun::DEADLINE_SECONDS)), "the multi-step cutoff is not extended to 15 seconds");
    partial.arm(steady + std::chrono::seconds(InteractRun::DEADLINE_SECONDS));
    auto partialFirst = partial.next(steady);
    expect(partialFirst.action == InteractRun::Sequence::Next::Action::Execute && partialFirst.index == 0, "the first step still runs inside a fractional budget");
    expect(partial.settle(steady, partialFirst, InteractRun::Outcome::Applied, nullptr, witness("health", 40.0, 65.0)), "the partial heal is applied once");
    const auto partialWitness = partial.records()[0].observed;
    partial.arm(steady + std::chrono::seconds(InteractRun::DEADLINE_SECONDS));
    const auto afterBudget = steady + std::chrono::milliseconds(401);
    expect(partial.next(afterBudget).action == InteractRun::Sequence::Next::Action::Expire,
        "the next step does not receive another 15 seconds after the fractional budget");
    expect(partial.interrupt(afterBudget), "the partial plan seals the steps that did not run");
    expect(partial.complete() && partial.records().size() == 3, "the partial plan has one record per step");
    expect(partial.records()[0].outcome == InteractRun::Outcome::Applied && partialWitness && partial.records()[0].observed &&
            partial.records()[0].observed->before == partialWitness->before && partial.records()[0].observed->after == partialWitness->after,
        "the applied witness stays on the partial receipt");
    expect(partial.records()[1].outcome == InteractRun::Outcome::Expired && std::string_view(partial.records()[1].reason) == InteractRun::REASON_DEADLINE,
        "the step after the budget is a deadline row");
    expect(partial.records()[2].outcome == InteractRun::Outcome::Skipped &&
            std::string_view(partial.records()[2].reason) == InteractRun::REASON_FOLLOWS_UNCERTAIN,
        "a later step stays skipped");
    const auto partialReceipt = InteractRun::receiptObject(same, RUN, partial.steps(), partial.records());
    expect(partialReceipt && (*partialReceipt)["steps"].size() == 3 && (*partialReceipt)["steps"][0]["outcome"] == "applied" &&
            (*partialReceipt)["steps"][1]["outcome"] == "expired" && (*partialReceipt)["steps"][2]["outcome"] == "skipped",
        "a multi-step partial completion still has one receipt");

    auto dependencyPastCutoff = sequenceOf(mend);
    const auto dependencyCutoff = steady + std::chrono::seconds(5);
    expect(dependencyPastCutoff.cap(dependencyCutoff), "a dependency plan can take the same cutoff");
    dependencyPastCutoff.arm(dependencyCutoff);
    auto dependencyFirst = dependencyPastCutoff.next(steady);
    expect(dependencyPastCutoff.settle(steady, dependencyFirst, InteractRun::Outcome::Failed, InteractRun::REASON_NO_CHANGE, std::nullopt),
        "a failed step is recorded before the cutoff");
    dependencyPastCutoff.arm(steady + std::chrono::seconds(InteractRun::DEADLINE_SECONDS));
    auto dependencySecond = dependencyPastCutoff.next(dependencyCutoff + std::chrono::seconds(1));
    expect(dependencySecond.action == InteractRun::Sequence::Next::Action::Skip &&
            std::string_view(dependencySecond.reason) == InteractRun::REASON_DEPENDENCY,
        "an unmet dependency stays skipped after the cutoff");

    receiptReport.late = true;
    receiptReport.proven = false;
    receiptReport.withdrawn = false;
    receiptReport.currentSend = true;
    receiptReport.sameLoad = true;
    receiptReport.attempts = 1;
    receiptReport.status = 503;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Terminal, "a late 503 is not retried");
    receiptReport.status = 0;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Terminal, "a late transport failure is not retried");
    receiptReport.withdrawn = true;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Terminal, "a late withdrawal is not sent again");
    receiptReport.withdrawn = false;
    receiptReport.status = 409;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Terminal, "a late 409 stays terminal");
    receiptReport.proven = true;
    receiptReport.status = 200;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Accept, "a recorded late receipt on this load is still accepted");
    receiptReport.proven = false;
    receiptReport.currentSend = false;
    receiptReport.status = 503;
    expect(InteractRun::classifyReceipt(receiptReport) == InteractRun::ReceiptDisposition::Ignore, "a late stale send does not settle the newer send");
    receiptReport.late = false;
    receiptReport.currentSend = true;

    InteractRun::CatalogReport catalogReport;
    catalogReport.callbackGeneration = 4;
    catalogReport.liveGeneration = 4;
    catalogReport.fetchGeneration = 4;
    catalogReport.success = false;
    expect(InteractRun::classifyCatalog(catalogReport) == InteractRun::CatalogDisposition::Refuse, "the live list failure can clear its own fetch");
    catalogReport.fetchGeneration = 5;
    expect(InteractRun::classifyCatalog(catalogReport) == InteractRun::CatalogDisposition::Ignore, "a stale list failure does not clear the newer fetch");
    catalogReport.fetchGeneration = 0;
    catalogReport.success = true;
    expect(InteractRun::classifyCatalog(catalogReport) == InteractRun::CatalogDisposition::Keep, "a proven list is kept when a stale callback cleared the token");
    catalogReport.liveGeneration = 5;
    expect(InteractRun::classifyCatalog(catalogReport) == InteractRun::CatalogDisposition::Ignore, "a list from the previous generation is not reported for the new one");
    expect(InteractRun::catalogIsCurrent(4, 4, true), "the list stored for this connection may be shown");
    expect(!InteractRun::catalogIsCurrent(4, 5, true), "a list from the previous connection is not shown");
    expect(!InteractRun::catalogIsCurrent(4, 4, false), "a list that is not ready is not shown");
    expect(!InteractRun::catalogIsCurrent(0, 4, true), "a list with no stored generation is not shown");

    const auto staleRev = nlohmann::json{{"error", "stale_rev"}};
    const auto unknownComposition = nlohmann::json{{"error", "unknown_composition"}};
    const auto targetKind = nlohmann::json{{"error", "target_kind_mismatch"}};
    expect(InteractRun::catalogRepair(409, false, true, true, staleRev) == InteractRun::CatalogRepair::Refetch,
        "an owned stale_rev 409 refetches the list");
    expect(InteractRun::catalogRepair(409, false, true, true, unknownComposition) == InteractRun::CatalogRepair::Refetch,
        "an owned unknown_composition 409 refetches the list");
    expect(InteractRun::catalogRepair(409, false, true, true, targetKind) == InteractRun::CatalogRepair::Refetch,
        "an owned target_kind_mismatch 409 refetches the list");
    expect(InteractRun::catalogRepair(409, false, false, true, staleRev) == InteractRun::CatalogRepair::None,
        "a stale_rev 409 from another load does not refetch");
    expect(InteractRun::catalogRepair(409, false, true, false, staleRev) == InteractRun::CatalogRepair::None,
        "a stale_rev 409 from another connection does not refetch");
    expect(InteractRun::catalogRepair(409, true, true, true, staleRev) == InteractRun::CatalogRepair::None,
        "a withdrawn stale_rev 409 is not authoritative");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "effect_undeclared"}}) == InteractRun::CatalogRepair::None,
        "effect_undeclared does not refetch the list");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "interact_session_mismatch"}}) == InteractRun::CatalogRepair::None,
        "a session mismatch does not refetch the list");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "interact_run_mismatch"}}) == InteractRun::CatalogRepair::None,
        "a run mismatch does not refetch the list");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "inactive_playthrough"}}) == InteractRun::CatalogRepair::None,
        "an inactive playthrough does not refetch the list");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "interact_receipt_mismatch"}}) == InteractRun::CatalogRepair::None,
        "a receipt 409 is not a catalog repair");
    expect(InteractRun::catalogRepair(400, false, true, true, staleRev) == InteractRun::CatalogRepair::None, "HTTP 400 does not refetch the list");
    expect(InteractRun::catalogRepair(200, false, true, true, staleRev) == InteractRun::CatalogRepair::None, "HTTP 200 does not refetch the list");
    expect(InteractRun::catalogRepair(0, false, true, true, staleRev) == InteractRun::CatalogRepair::None, "a missing HTTP status does not refetch the list");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "stale_rev "}}) == InteractRun::CatalogRepair::None,
        "a padded stale_rev code does not refetch");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "STALE_REV"}}) == InteractRun::CatalogRepair::None,
        "a differently cased code does not refetch");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", "stale_rev"}, {"rev", 2}}) == InteractRun::CatalogRepair::None,
        "an extra field is not the exact catalog refusal");
    expect(InteractRun::catalogRepair(409, false, true, true, nlohmann::json::object()) == InteractRun::CatalogRepair::None,
        "a 409 without an error does not refetch");
    expect(InteractRun::catalogRepair(409, false, true, true, {{"error", 1}}) == InteractRun::CatalogRepair::None,
        "a non-string error does not refetch");
    expect(InteractRun::catalogRepair(409, false, true, true, nlohmann::json::array()) == InteractRun::CatalogRepair::None,
        "a 409 array does not refetch");

    InteractRun::CatalogOpen catalogOpen;
    expect(InteractRun::refreshOnOpen(catalogOpen) == InteractRun::CatalogOpenRefresh::None, "a connection without compositions does not refetch on open");
    catalogOpen.offered = true;
    catalogOpen.liveGeneration = 4;
    expect(InteractRun::refreshOnOpen(catalogOpen) == InteractRun::CatalogOpenRefresh::Refetch,
        "a list read refreshes when no fetch is outstanding");
    catalogOpen.fetchOutstanding = true;
    expect(InteractRun::refreshOnOpen(catalogOpen) == InteractRun::CatalogOpenRefresh::None,
        "a list read does not queue a second fetch");
    catalogOpen.fetchOutstanding = false;
    catalogOpen.liveGeneration = 0;
    expect(InteractRun::refreshOnOpen(catalogOpen) == InteractRun::CatalogOpenRefresh::None, "generation zero is not a list to refresh");
    catalogOpen.liveGeneration = 7;
    catalogOpen.offered = false;
    expect(InteractRun::refreshOnOpen(catalogOpen) == InteractRun::CatalogOpenRefresh::None,
        "an older capability does not refresh the list on open");

    const auto oneSecond = InteractRun::healthRecheckDelay(0);
    const auto twoSeconds = InteractRun::healthRecheckDelay(1);
    const auto fourSeconds = InteractRun::healthRecheckDelay(2);
    expect(oneSecond == std::chrono::seconds(1) && twoSeconds == std::chrono::seconds(2) && fourSeconds == std::chrono::seconds(4),
        "a sealed receipt probes after one, two and four seconds");
    expect(!InteractRun::healthRecheckDelay(InteractRun::MAX_RECEIPT_HEALTH_RECHECKS).has_value(), "the fourth probe is not armed");
    expect(!InteractRun::healthRecheckDelay(InteractRun::MAX_RECEIPT_HEALTH_RECHECKS + 8).has_value(), "a count past three probes is not armed");
    const auto wakeAt = std::chrono::steady_clock::time_point{};
    expect(InteractRun::healthRecheckFits(wakeAt, std::chrono::seconds(4), wakeAt + std::chrono::seconds(5)), "four seconds still lands before the deadline");
    expect(!InteractRun::healthRecheckFits(wakeAt, std::chrono::seconds(4), wakeAt + std::chrono::seconds(4)), "a wake on the deadline is not scheduled");
    expect(!InteractRun::healthRecheckFits(wakeAt + std::chrono::seconds(4), std::chrono::seconds(1), wakeAt + std::chrono::seconds(4)),
        "a wake after the deadline is not scheduled");
    const auto reachable = InteractRun::HealthProbeRole::Reachable;
    const auto receiptProbe = InteractRun::HealthProbeRole::Receipt;
    expect(InteractRun::healthProbeMayReport(receiptProbe, false, 5, 5, true), "the current receipt probe may report the open socket");
    expect(!InteractRun::healthProbeMayReport(receiptProbe, true, 5, 6, true), "a receipt probe does not report over the new generation");
    expect(!InteractRun::healthProbeMayReport(receiptProbe, false, 5, 5, false), "a closed socket does not take the receipt probe's report");
    expect(InteractRun::healthProbeMayReport(reachable, true, 5, 6, true), "a reachable success still reports after another failure moved the generation");
    expect(!InteractRun::healthProbeMayReport(reachable, false, 5, 6, true), "a stale reachable failure does not report over the new generation");
    expect(InteractRun::healthProbeMayReport(reachable, false, 5, 5, true), "the current reachable failure may report the open socket");
    expect(!InteractRun::healthProbeMayReport(reachable, true, 5, 5, false), "a closed socket does not take the reachable probe's success");
    expect(InteractRun::healthProbeMayDisarm(reachable, 5, 6, true, reachable, 5), "a reachable probe may clear the down mark it just raised");
    expect(!InteractRun::healthProbeMayDisarm(reachable, 5, 6, true, reachable, 0), "an ordinary request's failure keeps its down mark");
    expect(!InteractRun::healthProbeMayDisarm(reachable, 5, 5, true, reachable, 5), "a probe that did not raise the generation does not clear it");
    expect(!InteractRun::healthProbeMayDisarm(reachable, 5, 7, true, reachable, 5), "a newer failure keeps its down mark");
    expect(!InteractRun::healthProbeMayDisarm(reachable, 5, 6, false, reachable, 5), "a closed socket keeps the disconnect mark");
    expect(!InteractRun::healthProbeMayDisarm(receiptProbe, 5, 6, true, receiptProbe, 5), "a failed receipt probe leaves the down mark armed");
    expect(!InteractRun::healthProbeMayDisarm(reachable, 5, 6, true, receiptProbe, 5), "a reachable callback does not clear a receipt-owned down mark");
    expect(InteractRun::healthProbeMayReleaseReceipt(receiptProbe, 5, 5, true), "the receipt probe may clear its own queue mark");
    expect(!InteractRun::healthProbeMayReleaseReceipt(receiptProbe, 5, 6, true), "a receipt probe does not clear a newer queue mark");
    expect(!InteractRun::healthProbeMayReleaseReceipt(reachable, 5, 5, true), "a reachable callback does not clear the receipt queue mark");
    expect(!InteractRun::healthProbeMayReleaseReceipt(receiptProbe, 5, 5, false), "a receipt probe does not clear a queue mark that is already gone");
    expect(!InteractRun::receiptProbeArmsRetry(true, false, false, true), "a withdrawn receipt probe does not arm another delay");
    expect(InteractRun::receiptProbeArmsRetry(false, false, false, false), "a receipt probe that failed still asks for the next delay");
    expect(!InteractRun::receiptProbeArmsRetry(false, true, true, true), "a receipt success the handshake accepted does not arm another delay");
    expect(InteractRun::receiptProbeArmsRetry(false, true, false, true), "an ignored receipt success arms again while the open socket is down");
    expect(!InteractRun::receiptProbeArmsRetry(false, true, false, false), "an ignored receipt success does not arm when the socket is closed");
    expect(!InteractRun::recheckRefusalRearms(true, 5, 6), "a queued probe does not arm from the refusal path");
    expect(!InteractRun::recheckRefusalRearms(false, 5, 5), "a refusal on the same generation does not arm another delay");
    expect(InteractRun::recheckRefusalRearms(false, 5, 6), "a refusal after the generation moved arms the next delay");

    InteractRun::WithdrawnReceipt withdrawnReceipt;
    withdrawnReceipt.sameLoad = true;
    withdrawnReceipt.currentSend = true;
    expect(InteractRun::replayWithdrawnReceipt(withdrawnReceipt) == InteractRun::WithdrawnReceiptAction::Keep,
        "the same gate and generation are not posted again");
    withdrawnReceipt.generationMoved = true;
    expect(InteractRun::replayWithdrawnReceipt(withdrawnReceipt) == InteractRun::WithdrawnReceiptAction::Resend,
        "a withdrawn send follows the generation that recovered");
    withdrawnReceipt.generationMoved = false;
    withdrawnReceipt.gateMoved = true;
    withdrawnReceipt.gateIsLive = true;
    expect(InteractRun::replayWithdrawnReceipt(withdrawnReceipt) == InteractRun::WithdrawnReceiptAction::Resend,
        "a withdrawn send follows the live gate after reconnect");
    withdrawnReceipt.gateIsLive = false;
    expect(InteractRun::replayWithdrawnReceipt(withdrawnReceipt) == InteractRun::WithdrawnReceiptAction::Keep,
        "a gate that is not live yet is left for the disconnect task");
    withdrawnReceipt.gateIsLive = true;
    withdrawnReceipt.currentSend = false;
    expect(InteractRun::replayWithdrawnReceipt(withdrawnReceipt) == InteractRun::WithdrawnReceiptAction::Keep,
        "a withdrawn stale send does not post the newer body");
    withdrawnReceipt.currentSend = true;
    withdrawnReceipt.sameLoad = false;
    expect(InteractRun::replayWithdrawnReceipt(withdrawnReceipt) == InteractRun::WithdrawnReceiptAction::Keep,
        "a withdrawn send from another load is not posted here");

    RecoveryOrder beforeSeal;
    beforeSeal.partialWork = true;
    recoveryFailure(beforeSeal);
    expect(!beforeSeal.armed && beforeSeal.remembered, "a failed recovery before the seal does not probe yet");
    recoverySeal(beforeSeal);
    expect(beforeSeal.armed && beforeSeal.probes == 1 && !beforeSeal.remembered, "the seal arms the one probe the failure callback could not");
    recoverySeal(beforeSeal);
    expect(beforeSeal.probes == 1, "sealing again does not arm a second probe");

    RecoveryOrder twice;
    twice.partialWork = true;
    recoveryFailure(twice);
    recoveryFailure(twice);
    recoverySeal(twice);
    expect(twice.probes == 1 && twice.armed && !twice.remembered, "two failures before the seal still arm one probe");

    RecoveryOrder alreadySealed;
    alreadySealed.sealed = true;
    alreadySealed.partialWork = true;
    recoveryFailure(alreadySealed);
    expect(alreadySealed.armed && alreadySealed.probes == 1 && !alreadySealed.remembered, "a sealed receipt arms from the failure itself");
    recoverySeal(alreadySealed);
    expect(alreadySealed.probes == 1, "the later seal does not add a probe to a receipt that already armed");

    RecoveryOrder compatible;
    compatible.partialWork = true;
    recoveryFailure(compatible);
    compatible.compatible = true;
    recoverySeal(compatible);
    expect(!compatible.armed && compatible.probes == 0 && !compatible.remembered,
        "a compatible seal posts the stored body and does not probe");

    RecoveryOrder nothingRecorded;
    recoveryFailure(nothingRecorded);
    expect(!nothingRecorded.remembered && !nothingRecorded.armed, "a run with nothing recorded keeps no wake");
    recoverySeal(nothingRecorded);
    expect(nothingRecorded.probes == 0, "an empty wake is not armed at the seal");

    RecoveryOrder otherLoadRecovery;
    otherLoadRecovery.partialWork = true;
    otherLoadRecovery.loadMatches = false;
    recoveryFailure(otherLoadRecovery);
    expect(!otherLoadRecovery.remembered && !otherLoadRecovery.armed, "another load is not remembered");

    RecoveryOrder passed;
    passed.partialWork = true;
    passed.deadlineOpen = false;
    recoveryFailure(passed);
    expect(!passed.remembered && !passed.armed, "a passed deadline is not a recovery wake");

    RecoveryOrder inFlight;
    inFlight.sealed = true;
    inFlight.partialWork = true;
    inFlight.probeInFlight = true;
    recoveryFailure(inFlight);
    expect(!inFlight.armed && !inFlight.remembered, "a probe already in flight is left to its own callback");

    RecoveryOrder capped;
    capped.partialWork = true;
    capped.probes = InteractRun::MAX_RECEIPT_HEALTH_RECHECKS;
    recoveryFailure(capped);
    recoverySeal(capped);
    expect(!capped.armed && capped.probes == InteractRun::MAX_RECEIPT_HEALTH_RECHECKS, "a remembered wake does not pass the three probe cap");

    RecoveryOrder tight;
    tight.partialWork = true;
    tight.delayFits = false;
    recoveryFailure(tight);
    recoverySeal(tight);
    expect(!tight.armed && !tight.remembered, "a wake that would land on the deadline is not armed");

    RecoveryOrder held;
    held.partialWork = true;
    held.armed = true;
    held.probes = 1;
    recoveryFailure(held);
    recoverySeal(held);
    expect(held.probes == 1 && !held.remembered, "a wake that is already armed is not replaced");

    RecoveryOrder lateSecond;
    lateSecond.partialWork = true;
    recoveryFailure(lateSecond);
    lateSecond.sealed = true;
    recoveryFailure(lateSecond);
    expect(lateSecond.armed && lateSecond.probes == 1 && !lateSecond.remembered,
        "a second failure after the seal arms once and consumes the remembered wake");
    lateSecond.armed = false;
    recoverySeal(lateSecond);
    expect(lateSecond.probes == 1 && !lateSecond.armed, "the seal does not arm a second probe after that failure");

    RecoveryOrder sealedInFlight;
    sealedInFlight.partialWork = true;
    recoveryFailure(sealedInFlight);
    sealedInFlight.sealed = true;
    sealedInFlight.probeInFlight = true;
    recoverySeal(sealedInFlight);
    expect(!sealedInFlight.armed && sealedInFlight.probes == 0 && !sealedInFlight.remembered,
        "a probe already in flight is not armed again when the seal applies the wake");

    // Free-text plans: a bound the server sent is kept, a broken bound refuses the step only, and evidence kinds are checked.
    const nlohmann::json planStep = {{"index", 0}, {"effect", "frost"}, {"value", 5}, {"requires", nlohmann::json::array()}, {"alive", true},
        {"duration", 12}, {"direction", ""}, {"axis", ""}, {"min", 1}, {"max", 10}, {"whole", false}};
    auto outOfBounds = planStep;
    outOfBounds["index"] = 1;
    outOfBounds["value"] = 50;
    const nlohmann::json planBody = {{"type", "interact.plan_run"}, {"status", "created"}, {"run_id", RUN}, {"deadline_s", 15},
        {"expires_at", "2026-11-27T12:00:00Z"}, {"failure_narration", "Nothing."}, {"steps", nlohmann::json::array({planStep, outOfBounds})}};
    const auto plan = InteractRun::parsePlanAdmission(planBody, InteractRun::TARGET_LIVING, false, false);
    expect(plan && plan->steps.size() == 2 && plan->steps[0].planned && plan->steps[0].duration == 12 && !plan->steps[0].rejected,
        "a planned step keeps its duration and server bounds");
    expect(plan && plan->steps[1].rejected && std::string_view(plan->steps[1].rejected) == InteractRun::REASON_OUT_OF_BOUNDS,
        "a value past the server's bound is refused without rejecting the plan");
    const auto onObject = InteractRun::parsePlanAdmission(planBody, InteractRun::TARGET_OBJECT, false, false);
    expect(onObject && onObject->steps[0].rejected && std::string_view(onObject->steps[0].rejected) == InteractRun::REASON_WRONG_TARGET,
        "a living-only effect is refused on an object");
    auto emptyBody = planBody;
    emptyBody["steps"] = nlohmann::json::array();
    const auto empty = InteractRun::parsePlanAdmission(emptyBody, InteractRun::TARGET_SELF, false, false);
    expect(empty && empty->steps.empty() && empty->failureNarration == "Nothing.", "an empty plan is a valid plan");
    if (plan) {
        InteractRun::Witness effect;
        effect.kind = "active_effect";
        effect.field = "frost";
        effect.duration = 12;
        expect(InteractRun::evidenceAccepts(plan->steps[0], effect), "the family with the asked duration is evidence");
        effect.duration = 30;
        expect(!InteractRun::evidenceAccepts(plan->steps[0], effect), "the authored 30 seconds is not the asked duration");
        effect.kind = "state";
        expect(!InteractRun::evidenceAccepts(plan->steps[0], effect), "another evidence kind is refused");
    }
    auto echoed = step(0, "heal", 25, {});
    echoed["duration"] = 0;
    echoed["direction"] = "";
    echoed["axis"] = "";
    echoed["min"] = 1;
    echoed["max"] = 100;
    echoed["whole"] = false;
    expect(InteractRun::parseSteps(nlohmann::json::array({echoed})).has_value(), "a run answer that echoes the plan step fields is read");
    auto freetext = binding();
    freetext.compositionId = InteractRun::PLAN_COMPOSITION_ID;
    freetext.compositionRev = InteractRun::PLAN_REVISION;
    const auto emptyReceipt = InteractRun::emptyPlanReceipt(freetext, RUN);
    expect(emptyReceipt && (*emptyReceipt)["steps"].empty(), "an empty plan posts steps:[]");
    expect(!InteractRun::emptyPlanReceipt(binding(), RUN), "a composition never posts an empty receipt");

    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "interact run accept ok\n";
    return 0;
}
