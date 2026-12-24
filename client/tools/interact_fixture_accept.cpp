// Offline checks for free-text Interact plans: plugin action steps, evidence, the reaction gate and the delivery
// messages, then every server fixture in a folder through the same client parsers. One client receipt per evidence
// kind is written to <folder>/client-receipts so the server can check it. This program does not link the game or chim.dll.
//
// Usage: chim_interact_fixture_accept [fixture-folder]   (or set CHIM_INTERACT_FIXTURES). Without a folder only the
// built-in checks run and no receipts are written.

#include "features/interact/InteractRun.h"

#include <algorithm>
#include <chrono>
#include <cstdlib>
#include <filesystem>
#include <fstream>
#include <initializer_list>
#include <iostream>
#include <optional>
#include <sstream>
#include <string>
#include <vector>

namespace {
    using chim::InteractRun;
    namespace fs = std::filesystem;

    int failures = 0;

    void expect(bool argPassed, const std::string& argName) {
        if (!argPassed) {
            std::cerr << "FAIL " << argName << '\n';
            ++failures;
        }
    }

    const char* PLAYTHROUGH = "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa";
    const char* SESSION = "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb";
    const char* REQUEST = "cccccccc-cccc-4ccc-8ccc-cccccccccccc";
    const char* RUN = "dddddddd-dddd-4ddd-8ddd-dddddddddddd";

    InteractRun::Binding planBinding() {
        InteractRun::Binding value;
        value.connection = 4;
        value.loadEpoch = 9;
        value.playthroughId = PLAYTHROUGH;
        value.sessionId = SESSION;
        value.requestId = REQUEST;
        value.targetRid = "0001A694";
        value.targetFormId = 0x00014ABC;
        value.targetHandle = 17;
        value.compositionId = InteractRun::PLAN_COMPOSITION_ID;
        value.compositionRev = InteractRun::PLAN_REVISION;
        return value;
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

    nlohmann::json planStepJson(int argIndex, const std::string& argEffect, double argValue, double argMin, double argMax, bool argWhole,
        int argDuration = 0, const char* argDirection = "", const char* argAxis = "", std::initializer_list<int> argRequires = {}) {
        nlohmann::json step = {{"index", argIndex}, {"effect", argEffect}, {"value", argValue}, {"requires", argRequires}, {"alive", false},
            {"duration", argDuration}, {"direction", argDirection}, {"axis", argAxis}, {"min", argMin}, {"max", argMax}, {"whole", argWhole}};
        // chim answers a plugin step with the registration revision it planned against.
        if (argEffect.find(':') != std::string::npos) {
            step["plugin_rev"] = 7;
        }
        return step;
    }

    nlohmann::json planBody(const nlohmann::json& argSteps) {
        return {{"type", "interact.plan_run"}, {"status", "created"}, {"run_id", RUN}, {"steps", argSteps}, {"deadline_s", 15},
            {"expires_at", "2026-12-02T12:00:00Z"}, {"failure_narration", "Nothing happened."}};
    }

    InteractRun::PluginAction wavePluginAction() {
        InteractRun::PluginAction pluginAction;
        pluginAction.id = "mymod:wave";
        pluginAction.description = "Wave at the target.";
        pluginAction.targets = InteractRun::TARGET_LIVING | InteractRun::TARGET_OBJECT;
        pluginAction.item = "optional";
        pluginAction.minValue = 1;
        pluginAction.maxValue = 3;
        pluginAction.whole = true;
        pluginAction.revision = 7;
        return pluginAction;
    }

    std::string reasonOf(const char* argReason) {
        return argReason ? argReason : "";
    }

    // ---- Built-in checks ----

    void checkPluginActions() {
        auto wave = wavePluginAction();
        auto bad = wave;
        bad.id = "NoColon";
        std::vector<InteractRun::PluginAction> list = {wave, bad};
        const auto json = InteractRun::pluginsJson(list);
        expect(json.is_array() && json.size() == 1, "pluginActions: a bad id is left out");
        if (json.size() == 1) {
            expect(keysAre(json[0], {"id", "description", "targets", "item", "min", "max", "whole", "rev"}), "pluginActions: chim descriptor keys");
            expect(json[0]["rev"] == 7 && json[0]["id"] == "mymod:wave" && json[0]["targets"] == nlohmann::json::array({"living", "object"}) &&
                    json[0]["item"] == "optional" && json[0]["min"] == 1 && json[0]["max"] == 3 && json[0]["whole"] == true,
                "pluginActions: descriptor values");
        }
        {
            auto noDescription = wavePluginAction();
            noDescription.description.clear();
            auto noRevision = wavePluginAction();
            noRevision.revision = 0;
            auto reserved = wavePluginAction();
            reserved.id = "chim:wave";
            auto badBounds = wavePluginAction();
            badBounds.minValue = 1.2;
            badBounds.maxValue = 1.8;
            expect(InteractRun::pluginsJson({noDescription, noRevision, reserved, badBounds}).empty(),
                "pluginActions: descriptors chim would drop are not sent");
        }
        std::vector<InteractRun::PluginAction> many(20, wave);
        expect(InteractRun::pluginsJson(many).size() == InteractRun::MAX_PLUGIN_ACTIONS, "pluginActions: capped at 16");
        expect(InteractRun::pluginsJson({}).is_array() && InteractRun::pluginsJson({}).empty(), "pluginActions: none is []");
        expect(InteractRun::pluginActionId("mymod:wave") && InteractRun::pluginActionId("a_1:b_2"), "pluginAction id accepted");
        expect(!InteractRun::pluginActionId("heal") && !InteractRun::pluginActionId(":x") && !InteractRun::pluginActionId("x:") && !InteractRun::pluginActionId("a:b:c") &&
                !InteractRun::pluginActionId("Mod:wave") && !InteractRun::pluginActionId("mod:wa ve") && !InteractRun::pluginActionId("chim:wave") &&
                !InteractRun::pluginActionId("recipe:mend") && !InteractRun::pluginActionId("1mod:wave") && !InteractRun::pluginActionId("mod:_wave"),
            "pluginAction id refused");
    }

    void checkPlanWithPluginActions() {
        const std::vector<InteractRun::PluginAction> offered = {wavePluginAction()};
        auto steps = nlohmann::json::array({planStepJson(0, "mymod:wave", 2, 0, 0, false), planStepJson(1, "mymod:wave", 9, 0, 0, false),
            planStepJson(2, "other:thing", 1, 0, 0, false), planStepJson(3, "heal", 10, 1, 100, false)});
        const auto plan = InteractRun::parsePlanAdmission(planBody(steps), InteractRun::TARGET_LIVING, false, false, offered);
        expect(plan.has_value() && plan->steps.size() == 4, "plan with pluginActions parses");
        if (plan && plan->steps.size() == 4) {
            expect(plan->steps[0].plugin && !plan->steps[0].rejected && plan->steps[0].minValue == 1 && plan->steps[0].maxValue == 3 && plan->steps[0].whole,
                "an offered plugin action takes its own descriptor bounds");
            expect(plan->steps[1].plugin && reasonOf(plan->steps[1].rejected) == InteractRun::REASON_OUT_OF_BOUNDS,
                "a plugin value past its descriptor is refused");
            expect(plan->steps[2].plugin && reasonOf(plan->steps[2].rejected) == InteractRun::REASON_UNSUPPORTED,
                "a plugin action this request did not offer is refused");
            expect(!plan->steps[3].plugin && !plan->steps[3].rejected, "a built-in step beside them is unchanged");
        }
        const auto onSelf = InteractRun::parsePlanAdmission(planBody(nlohmann::json::array({planStepJson(0, "mymod:wave", 2, 1, 3, true)})),
            InteractRun::TARGET_SELF, false, false, offered);
        expect(onSelf && reasonOf(onSelf->steps[0].rejected) == InteractRun::REASON_WRONG_TARGET, "a plugin action never targets the player");
        auto needsItem = wavePluginAction();
        needsItem.item = "required";
        const auto noItem = InteractRun::parsePlanAdmission(planBody(nlohmann::json::array({planStepJson(0, "mymod:wave", 2, 1, 3, true)})),
            InteractRun::TARGET_LIVING, false, false, {needsItem});
        expect(noItem && reasonOf(noItem->steps[0].rejected) == InteractRun::REASON_NO_ITEM, "a required item must be chosen");
        const auto none = InteractRun::parsePlanAdmission(planBody(nlohmann::json::array({planStepJson(0, "mymod:wave", 2, 1, 3, true)})),
            InteractRun::TARGET_LIVING, false, false);
        expect(none && reasonOf(none->steps[0].rejected) == InteractRun::REASON_UNSUPPORTED, "without pluginActions a plugin step is unsupported");
        auto otherRev = planStepJson(0, "mymod:wave", 2, 1, 3, true);
        otherRev["plugin_rev"] = 8;
        const auto moved = InteractRun::parsePlanAdmission(planBody(nlohmann::json::array({otherRev})), InteractRun::TARGET_LIVING, false, false, offered);
        expect(moved && reasonOf(moved->steps[0].rejected) == InteractRun::REASON_REGISTRATION_CHANGED, "a plugin step planned at another revision is refused");
        auto noRev = planStepJson(0, "mymod:wave", 2, 1, 3, true);
        noRev.erase("plugin_rev");
        const auto unrevised = InteractRun::parsePlanAdmission(planBody(nlohmann::json::array({noRev})), InteractRun::TARGET_LIVING, false, false, offered);
        expect(unrevised && reasonOf(unrevised->steps[0].rejected) == InteractRun::REASON_REGISTRATION_CHANGED, "a plugin step without plugin_rev is refused");
        auto badRev = planStepJson(0, "mymod:wave", 2, 1, 3, true);
        badRev["plugin_rev"] = "7";
        expect(!InteractRun::parsePlanAdmission(planBody(nlohmann::json::array({badRev})), InteractRun::TARGET_LIVING, false, false, offered),
            "a non-integer plugin_rev rejects the answer");

        const auto doubled = InteractRun::parsePlanAdmission(
            planBody(nlohmann::json::array({planStepJson(0, "pickup", 1, 1, 1, true), planStepJson(1, "consume_world", 1, 1, 1, true),
                planStepJson(2, "drop", 1, 1, 100, true), planStepJson(3, "place", 1, 1, 100, true)})),
            InteractRun::TARGET_OBJECT, true, false);
        expect(doubled && reasonOf(doubled->steps[1].rejected) == InteractRun::REASON_ALREADY_DONE, "a second world pickup is refused");
        expect(doubled && reasonOf(doubled->steps[3].rejected) == InteractRun::REASON_ALREADY_DONE, "a second inventory transfer is refused");
        expect(doubled && !doubled->steps[2].rejected, "the first inventory transfer runs");

        expect(InteractRun::planEffect("calm") && !InteractRun::planEffect("calm")->hostile, "calm raises no alarm");
        expect(InteractRun::planEffect("haste") && !InteractRun::planEffect("haste")->hostile, "haste raises no alarm");
        expect(InteractRun::planEffect("poison") && InteractRun::planEffect("poison")->hostile, "poison raises the alarm");
        expect(InteractRun::planEffect("reanimate") && !InteractRun::planEffect("reanimate")->hostile, "reanimate raises no alarm");
    }

    void checkPluginSequence() {
        const auto now = std::chrono::steady_clock::now();
        const std::vector<InteractRun::PluginAction> offered = {wavePluginAction()};
        const auto plan = InteractRun::parsePlanAdmission(
            planBody(nlohmann::json::array({planStepJson(0, "mymod:wave", 2, 0, 0, false), planStepJson(1, "heal", 10, 1, 100, false, 0, "", "", {0}),
                planStepJson(2, "observe", 0, 0, 0, false)})),
            InteractRun::TARGET_LIVING, false, false, offered);
        expect(plan.has_value(), "plugin sequence plan parses");
        if (!plan) {
            return;
        }
        // succeeded, reported by the plugin.
        {
            InteractRun::Sequence sequence(plan->steps);
            sequence.arm(now + std::chrono::seconds(15));
            const auto first = sequence.next(now);
            const auto mapped = InteractRun::pluginStepResult("succeeded", false, false);
            expect(sequence.settle(now, first, mapped.outcome, mapped.reason, std::nullopt, mapped.source), "plugin success recorded");
            expect(sequence.records()[0].outcome == InteractRun::Outcome::Unknown && reasonOf(sequence.records()[0].reason) == "plugin_succeeded" &&
                    reasonOf(sequence.records()[0].source) == "plugin_reported",
                "a plugin success is unknown/plugin_succeeded, never applied");
            sequence.arm(now + std::chrono::seconds(15));
            const auto second = sequence.next(now);
            expect(second.action == InteractRun::Sequence::Next::Action::Execute, "a step that requires the plugin step may run");
            InteractRun::Witness health;
            health.kind = "actor_value";
            health.av = "health";
            health.before = 20;
            health.after = 30;
            expect(sequence.settle(now, second, InteractRun::Outcome::Applied, nullptr, health), "heal after plugin recorded");
            sequence.arm(now + std::chrono::seconds(15));
            const auto third = sequence.next(now);
            InteractRun::Witness none;
            none.kind = "none";
            expect(sequence.settle(now, third, InteractRun::Outcome::Applied, nullptr, none), "observe recorded");
            const auto receipt = InteractRun::receiptObject(planBinding(), RUN, sequence.steps(), sequence.records());
            expect(receipt.has_value(), "plugin receipt builds");
            if (receipt) {
                const auto& row = (*receipt)["steps"][0];
                expect(keysAre(row, {"index", "effect", "outcome", "reason", "source"}) && row["outcome"] == "unknown" && row["reason"] == "plugin_succeeded" &&
                        row["source"] == "plugin_reported",
                    "plugin row: unknown/plugin_succeeded, source, no observed");
            }
        }
        // A success without a source cannot be applied.
        {
            InteractRun::Sequence sequence(plan->steps);
            sequence.arm(now + std::chrono::seconds(15));
            const auto first = sequence.next(now);
            expect(sequence.settle(now, first, InteractRun::Outcome::Applied, nullptr, std::nullopt, nullptr), "unsourced plugin settle");
            expect(sequence.records()[0].outcome == InteractRun::Outcome::Unknown && reasonOf(sequence.records()[0].reason) == "unwitnessed",
                "an unsourced plugin success is unknown");
        }
        // Timeout: unknown, later steps skipped.
        {
            InteractRun::Sequence sequence(plan->steps);
            sequence.arm(now + std::chrono::seconds(15));
            const auto first = sequence.next(now);
            const auto mapped = InteractRun::pluginStepResult("unknown", true, true);
            expect(sequence.settle(now, first, mapped.outcome, mapped.reason, std::nullopt, mapped.source), "plugin timeout recorded");
            expect(sequence.records()[0].outcome == InteractRun::Outcome::Expired && reasonOf(sequence.records()[0].reason) == "handler_timeout" &&
                    reasonOf(sequence.records()[0].source) == "native",
                "a silent handler is expired/handler_timeout, native");
            sequence.arm(now + std::chrono::seconds(15));
            const auto second = sequence.next(now);
            expect(second.action == InteractRun::Sequence::Next::Action::Skip && reasonOf(second.reason) == "follows_uncertain",
                "the step after an uncertain plugin step is skipped");
            expect(sequence.interrupt(now) && sequence.complete(), "the rest closes");
            const auto receipt = InteractRun::receiptObject(planBinding(), RUN, sequence.steps(), sequence.records());
            expect(receipt && (*receipt)["steps"][0]["reason"] == "handler_timeout" && (*receipt)["steps"][0]["source"] == "native" &&
                    !(*receipt)["steps"][1].contains("source"),
                "timeout receipt labels the reporter only on the run row");
        }
        // Cancel while the plugin step is in flight: interrupted, never re-dispatched.
        {
            InteractRun::Sequence sequence(plan->steps);
            sequence.arm(now + std::chrono::seconds(15));
            expect(sequence.interrupt(now), "cancel closes a plan with a plugin step in flight");
            expect(sequence.records()[0].outcome == InteractRun::Outcome::Unknown && reasonOf(sequence.records()[0].reason) == "interrupted" &&
                    reasonOf(sequence.records()[0].source) == "native",
                "the in-flight plugin step is unknown/interrupted");
            expect(InteractRun::receiptObject(planBinding(), RUN, sequence.steps(), sequence.records()).has_value(), "interrupted plugin receipt builds");
        }
        // Mapping table.
        struct Row {
            const char* outcome;
            bool native;
            bool timedOut;
            InteractRun::Outcome expected;
            const char* reason;
        };
        const Row rows[] = {{"succeeded", false, false, InteractRun::Outcome::Unknown, "plugin_succeeded"},
            {"failed", false, false, InteractRun::Outcome::Failed, "plugin_failed"}, {"skipped", false, false, InteractRun::Outcome::Skipped, "plugin_skipped"},
            {"unknown", false, false, InteractRun::Outcome::Unknown, "plugin_unknown"}, {"bogus", false, false, InteractRun::Outcome::Unknown, "plugin_unknown"},
            {"unknown", true, true, InteractRun::Outcome::Expired, "handler_timeout"}, {"failed", true, false, InteractRun::Outcome::Failed, "handler_unavailable"},
            {"skipped", true, false, InteractRun::Outcome::Refused, "handler_unavailable"}};
        for (const auto& row : rows) {
            const auto mapped = InteractRun::pluginStepResult(row.outcome, row.native, row.timedOut);
            expect(mapped.outcome == row.expected && reasonOf(mapped.reason) == row.reason &&
                    reasonOf(mapped.source) == (row.native ? "native" : "plugin_reported"),
                std::string("plugin mapping ") + row.outcome + (row.native ? " native" : " plugin"));
            // Every mapped row must also seal into a receipt.
            InteractRun::Sequence sequence(plan->steps);
            sequence.arm(now + std::chrono::seconds(15));
            const auto first = sequence.next(now);
            sequence.settle(now, first, mapped.outcome, mapped.reason, std::nullopt, mapped.source);
            sequence.interrupt(now);
            expect(InteractRun::receiptObject(planBinding(), RUN, sequence.steps(), sequence.records()).has_value(),
                std::string("plugin mapping seals ") + row.outcome);
        }
    }

    void checkEvidenceRules() {
        const auto now = std::chrono::steady_clock::now();
        const auto plan = InteractRun::parsePlanAdmission(planBody(nlohmann::json::array({planStepJson(0, "destroy", 10, 1, 100, false)})),
            InteractRun::TARGET_OBJECT, false, false);
        expect(plan.has_value(), "destroy plan parses");
        if (plan) {
            InteractRun::Witness disabled;
            disabled.kind = "state";
            disabled.field = "disabled";
            disabled.boolean = true;
            disabled.before = 0;
            disabled.after = 1;
            expect(InteractRun::evidenceAccepts(plan->steps[0], disabled), "destroy without destruction data: disabled false->true");
            InteractRun::Witness stage;
            stage.kind = "state";
            stage.field = "destruction_stage";
            stage.before = 0;
            stage.after = 1;
            expect(InteractRun::evidenceAccepts(plan->steps[0], stage), "destroy: destruction_stage increased");
            stage.boolean = true;
            expect(!InteractRun::evidenceAccepts(plan->steps[0], stage), "destroy: a boolean destruction_stage is refused");
            disabled.after = 0;
            expect(!InteractRun::evidenceAccepts(plan->steps[0], disabled), "destroy: disabled unchanged is refused");
        }
        // duration_unset: the family was cast but its duration could not be set. Unknown, never a silent 30 s.
        const auto timed = InteractRun::parsePlanAdmission(
            planBody(nlohmann::json::array({planStepJson(0, "poison", 5, 1, 50, false, 12), planStepJson(1, "observe", 0, 0, 0, false)})),
            InteractRun::TARGET_LIVING, false, false);
        expect(timed.has_value(), "timed plan parses");
        if (timed) {
            InteractRun::Sequence sequence(timed->steps);
            sequence.arm(now + std::chrono::seconds(15));
            const auto first = sequence.next(now);
            expect(sequence.settle(now, first, InteractRun::Outcome::Unknown, InteractRun::REASON_DURATION_UNSET, std::nullopt), "duration_unset recorded");
            sequence.arm(now + std::chrono::seconds(15));
            const auto second = sequence.next(now);
            expect(second.action == InteractRun::Sequence::Next::Action::Skip, "after duration_unset the next step is skipped");
            sequence.interrupt(now);
            const auto receipt = InteractRun::receiptObject(planBinding(), RUN, sequence.steps(), sequence.records());
            expect(receipt && (*receipt)["steps"][0]["outcome"] == "unknown" && (*receipt)["steps"][0]["reason"] == "duration_unset",
                "duration_unset seals as unknown");
            InteractRun::Witness authored;
            authored.kind = "active_effect";
            authored.field = "poison";
            authored.duration = 30;
            expect(!InteractRun::evidenceAccepts(timed->steps[0], authored), "an authored 30 s is not the asked 12 s");
        }
        // A planned binding with another composition or revision does not match.
        auto other = planBinding();
        other.compositionRev = 2;
        expect(!InteractRun::sameBinding(planBinding(), other), "binding: another plan revision does not match");
        other = planBinding();
        other.targetHandle = 18;
        expect(!InteractRun::sameBinding(planBinding(), other), "binding: another target handle does not match");
    }

    void checkReactionGate() {
        using Gate = InteractRun::ReactionGate;
        using A = Gate::Action;
        const auto t0 = std::chrono::steady_clock::time_point{std::chrono::seconds{1000}};
        {
            Gate gate;
            gate.receipted(false, true, t0);
            expect(gate.reactionArrived(0, t0) == A::Play, "gate: no narration plays now");
            expect(gate.reactionArrived(0, t0) == A::Drop, "gate: a second reaction is dropped");
        }
        {
            Gate gate;
            gate.receipted(true, true, t0);
            gate.narrationClaimed(41, t0);
            expect(gate.reactionArrived(41, t0 + std::chrono::seconds(1)) == A::Hold, "gate: reaction waits for its narration");
            expect(gate.holding() && gate.deadline() == t0 + std::chrono::seconds(1) + Gate::IDLE_EXPIRY, "gate: idle deadline from the arrival");
            expect(gate.narrationEnded(99, t0 + std::chrono::seconds(2)) == A::None, "gate: another message does not release");
            expect(gate.narrationEnded(41, t0 + std::chrono::seconds(5)) == A::Play, "gate: narration end releases the reaction");
            expect(!gate.holding() && !gate.deadline(), "gate: nothing held after release");
            expect(gate.cancel() == A::None, "gate: cancel after release drops nothing");
        }
        {
            Gate gate;
            gate.receipted(true, true, t0);
            gate.narrationClaimed(41, t0);
            expect(gate.narrationEnded(41, t0 + std::chrono::seconds(3)) == A::None, "gate: narration may end first");
            expect(gate.reactionArrived(41, t0 + std::chrono::seconds(4)) == A::Play, "gate: a later reaction plays at once");
        }
        {
            Gate gate;
            gate.receipted(true, true, t0);
            // The reaction arrives before the narration message was even claimed.
            expect(gate.reactionArrived(41, t0) == A::Hold, "gate: reaction before its narration is held");
            gate.narrationClaimed(41, t0 + std::chrono::seconds(2));
            expect(gate.narrationEnded(41, t0 + std::chrono::seconds(9)) == A::Play, "gate: released by that narration's end");
        }
        {
            Gate gate;
            gate.receipted(true, true, t0);
            expect(gate.reactionArrived(41, t0) == A::Hold, "gate: held for expiry");
            expect(gate.expire(t0 + Gate::IDLE_EXPIRY - std::chrono::seconds(1)) == A::None, "gate: 119 s idle keeps it");
            expect(gate.expire(t0 + Gate::IDLE_EXPIRY) == A::Drop, "gate: 120 s idle drops it");
            expect(gate.narrationEnded(41, t0 + Gate::IDLE_EXPIRY + std::chrono::seconds(1)) == A::None, "gate: a late narration end plays nothing");
        }
        {
            Gate gate;
            gate.receipted(true, true, t0);
            gate.narrationClaimed(41, t0);
            expect(gate.reactionArrived(41, t0) == A::Hold, "gate: held for cancel");
            expect(gate.cancel() == A::Drop, "gate: load/disconnect/cell change drops the held reaction");
            expect(gate.reactionArrived(0, t0) == A::Drop, "gate: after cancel nothing plays");
        }
        {
            Gate gate;
            gate.receipted(true, false, t0);
            expect(gate.reactionArrived(0, t0) == A::Drop, "gate: no reaction was queued, so one is dropped");
        }
    }

    void checkNoticesAndMessages() {
        InteractRun::Record record;
        record.effect = "give";
        record.outcome = InteractRun::Outcome::Applied;
        expect(InteractRun::stepNotice(record, 2, "Lydia", "Iron Dagger") == "CHIM: Give 2 Iron Dagger to Lydia: succeeded.", "notice: give");
        record.effect = "frost";
        record.outcome = InteractRun::Outcome::Unknown;
        expect(InteractRun::stepNotice(record, 5, "Lydia", "") == "CHIM: Freeze Lydia: could not be confirmed.", "notice: unknown");
        record.effect = "mymod:wave";
        record.outcome = InteractRun::Outcome::Unknown;
        record.reason = InteractRun::REASON_PLUGIN_SUCCEEDED;
        record.source = InteractRun::SOURCE_PLUGIN_REPORTED;
        expect(InteractRun::stepNotice(record, 1, "Lydia", "") == "CHIM: Plugin action mymod:wave on Lydia: succeeded (reported by plugin).",
            "notice: plugin");
        record.effect = "observe";
        record.outcome = InteractRun::Outcome::Skipped;
        record.source = nullptr;
        expect(InteractRun::stepNotice(record, 0, "", "") == "CHIM: Examine target: not completed.", "notice: skipped, no name");

        expect(InteractRun::deliveryWord({{"delivery", {{"narration", "narrator"}, {"reaction", "queued"}}}}, "narration") == "narrator", "delivery narration");
        expect(InteractRun::deliveryWord({{"delivery", {{"narration", "narrator"}, {"reaction", "queued"}}}}, "reaction") == "queued", "delivery reaction");
        expect(InteractRun::deliveryWord({{"delivery", {{"narration", "queued"}}}}, "narration").empty(), "delivery: a reaction word is not a narration");
        expect(InteractRun::deliveryWord(nlohmann::json::object(), "reaction").empty(), "delivery: absent");

        const nlohmann::json narration = {{"type", "dialogue.result"}, {"chain_id", RUN}, {"origin_request_id", REQUEST},
            {"result", {{"kind", "interact_narration"}, {"run_id", RUN}, {"speaker", "narrator"}, {"speech", {{"text", "It worked."}, {"audio_file", ""}}}}}};
        auto message = InteractRun::deliveryMessage(narration);
        expect(message.kind == InteractRun::DeliveryMessage::Kind::Narration && message.bound && message.text == "It worked.", "narration message binds");
        auto otherChain = narration;
        otherChain["chain_id"] = REQUEST;
        expect(!InteractRun::deliveryMessage(otherChain).bound, "narration with another chain does not bind");
        auto noText = narration;
        noText["result"]["speech"]["text"] = "";
        expect(!InteractRun::deliveryMessage(noText).bound, "narration without text does not bind");
        nlohmann::json reaction = {{"type", "dialogue.result"}, {"chain_id", RUN},
            {"result", {{"kind", "companion_comment"}, {"interact_run_id", RUN}, {"after_message_id", 41}, {"speaker_rid", "0001A694"}}}};
        message = InteractRun::deliveryMessage(reaction);
        expect(message.kind == InteractRun::DeliveryMessage::Kind::Reaction && message.bound && message.afterMessageId == 41, "reaction message binds");
        reaction["result"]["after_message_id"] = nullptr;
        message = InteractRun::deliveryMessage(reaction);
        expect(message.bound && message.afterMessageId == 0, "reaction with null after binds with no narration");
        reaction["result"]["after_message_id"] = "41";
        expect(!InteractRun::deliveryMessage(reaction).bound, "reaction with a string after does not bind");
        reaction["result"]["after_message_id"] = -3;
        expect(!InteractRun::deliveryMessage(reaction).bound, "reaction with a negative after does not bind");
        reaction["result"].erase("interact_run_id");
        expect(InteractRun::deliveryMessage(reaction).kind == InteractRun::DeliveryMessage::Kind::None, "an ordinary companion comment is not a reaction");
    }

    // ---- Client receipts, one per executor row ----

    struct Sample {
        InteractRun::Witness witness;
        double value = 1;
        double min = 0;
        double max = 100;
        bool whole = false;
        int duration = 0;
        std::string direction;
        std::string axis;
        std::uint8_t target = InteractRun::TARGET_LIVING;
        bool item = false;
        bool magic = false;
    };

    InteractRun::Witness stateWitness(const char* argField, bool argBefore, bool argAfter) {
        InteractRun::Witness witness;
        witness.kind = "state";
        witness.field = argField;
        witness.boolean = true;
        witness.before = argBefore ? 1 : 0;
        witness.after = argAfter ? 1 : 0;
        return witness;
    }

    InteractRun::Witness inventoryWitness(const char* argOwner, double argBefore, double argAfter) {
        InteractRun::Witness witness;
        witness.kind = "inventory";
        witness.field = "00012EB7";
        witness.owner = argOwner;
        witness.before = argBefore;
        witness.after = argAfter;
        return witness;
    }

    // The evidence the client executors produce for argRow, in the shape InteractExecutors.cpp writes it.
    std::optional<Sample> sampleFor(const InteractRun::PlanEffect& argRow) {
        Sample sample;
        const std::string name = argRow.name;
        const auto pick = [&](std::uint8_t argPreferred) {
            if ((argRow.targets & argPreferred) != 0) {
                return argPreferred;
            }
            for (std::uint8_t bit : {InteractRun::TARGET_LIVING, InteractRun::TARGET_OBJECT, InteractRun::TARGET_DEAD, InteractRun::TARGET_SELF}) {
                if ((argRow.targets & bit) != 0) {
                    return bit;
                }
            }
            return std::uint8_t{0};
        };
        sample.target = pick(InteractRun::TARGET_LIVING);
        sample.item = argRow.needs == InteractRun::Needs::Item;
        sample.magic = argRow.needs == InteractRun::Needs::Magic;
        if (argRow.timed) {
            sample.duration = 12;
        }
        switch (argRow.evidence) {
            case InteractRun::Evidence::ActorValue:
                sample.witness.kind = "actor_value";
                if (name == "injure") {
                    sample.witness.av = "health";
                    sample.witness.before = 80;
                    sample.witness.after = 70;
                } else {
                    sample.witness.av = name == "heal" ? "health" : (name == "restore_stamina" ? "stamina" : "magicka");
                    sample.witness.before = 40;
                    sample.witness.after = 65;
                    sample.value = 25;
                }
                break;
            case InteractRun::Evidence::ActiveEffect:
                sample.witness.kind = "active_effect";
                sample.witness.field = name;
                sample.witness.duration = sample.duration;
                sample.value = 10;
                break;
            case InteractRun::Evidence::State:
                if (name == "kill") {
                    sample.witness = stateWitness("dead", false, true);
                } else if (name == "disable") {
                    sample.witness = stateWitness("disabled", false, true);
                    sample.target = pick(InteractRun::TARGET_OBJECT);
                } else if (name == "lock") {
                    sample.witness = stateWitness("locked", false, true);
                    sample.target = InteractRun::TARGET_OBJECT;
                    sample.value = 25;
                } else if (name == "unlock") {
                    sample.witness = stateWitness("locked", true, false);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "open") {
                    sample.witness = stateWitness("open", false, true);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "close") {
                    sample.witness = stateWitness("open", true, false);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "activate") {
                    sample.witness = stateWitness("open", false, true);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "combat") {
                    sample.witness = stateWitness("in_combat", false, true);
                } else if (name == "stagger") {
                    sample.witness = stateWitness("staggered", false, true);
                    sample.value = 0.5;
                    sample.max = 1;
                } else if (name == "destroy") {
                    sample.witness.kind = "state";
                    sample.witness.field = "destruction_stage";
                    sample.witness.before = 0;
                    sample.witness.after = 1;
                    sample.target = InteractRun::TARGET_OBJECT;
                    sample.value = 50;
                } else if (name == "resize") {
                    sample.witness.kind = "state";
                    sample.witness.field = "scale";
                    sample.witness.before = 1;
                    sample.witness.after = 1.5;
                    sample.value = 1.5;
                    sample.min = 0.1;
                    sample.max = 5;
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "extinguish" || name == "neutralize_poison" || name == "release_paralysis" || name == "dispel") {
                    sample.witness = stateWitness("has_effect", true, false);
                    sample.value = name == "dispel" ? 0 : 1;
                } else if (name == "disarm" || name == "unequip") {
                    sample.witness = stateWitness("equipped", true, false);
                    sample.value = name == "disarm" ? 0 : 32;
                } else if (name == "reanimate") {
                    sample.witness = stateWitness("commanded", false, true);
                    sample.target = InteractRun::TARGET_DEAD;
                    sample.duration = 12;
                } else if (name == "banish") {
                    sample.witness = stateWitness("deleted", false, true);
                    sample.duration = 0;
                } else {
                    return std::nullopt;
                }
                break;
            case InteractRun::Evidence::Inventory:
                sample.whole = true;
                sample.value = 1;
                if (name == "give") {
                    sample.witness = inventoryWitness("target", 0, 1);
                } else if (name == "store") {
                    sample.witness = inventoryWitness("target", 0, 1);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "consume") {
                    sample.witness = inventoryWitness("target", 1, 0);
                } else if (name == "equip") {
                    sample.witness = inventoryWitness("target", 0, 1);
                } else if (name == "magic") {
                    sample.witness = inventoryWitness("player", 2, 1);
                } else if (name == "drop") {
                    sample.witness = inventoryWitness("world", 0, 1);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "place") {
                    sample.witness = inventoryWitness("world", 0, 1);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "pickup") {
                    sample.witness = inventoryWitness("player", 0, 1);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else if (name == "consume_world") {
                    sample.witness = inventoryWitness("world", 1, 0);
                    sample.target = InteractRun::TARGET_OBJECT;
                } else {
                    return std::nullopt;
                }
                break;
            case InteractRun::Evidence::Position:
                sample.witness.kind = "position";
                sample.target = pick(InteractRun::TARGET_OBJECT);
                sample.value = 100;
                sample.max = 1000;
                if (name == "rotate") {
                    sample.witness.angle = 45;
                    sample.value = 45;
                    sample.max = 360;
                    sample.axis = "z";
                } else {
                    sample.witness.distance = 96.5;
                    sample.direction = name == "push" ? "" : "forward";
                    if (name == "push") {
                        sample.direction = "away";
                    }
                }
                break;
            case InteractRun::Evidence::Visual:
                sample.witness.kind = "visual";
                sample.value = 5;
                sample.duration = 0;
                break;
            case InteractRun::Evidence::None:
                sample.witness.kind = "none";
                sample.value = 0;
                break;
        }
        return sample;
    }

    void writeJson(const fs::path& argPath, const nlohmann::json& argBody) {
        std::ofstream out(argPath, std::ios::binary | std::ios::trunc);
        out << argBody.dump(2) << '\n';
    }

    nlohmann::json clientReceiptCase(const std::string& argName, const nlohmann::json& argPlan, std::uint8_t argTarget, bool argItem, bool argMagic,
        const std::vector<InteractRun::PluginAction>& argPluginActions, const std::vector<std::optional<InteractRun::Witness>>& argWitnesses,
        const std::vector<InteractRun::Outcome>& argOutcomes, const std::vector<const char*>& argReasons, const std::vector<const char*>& argSources,
        bool& argOk) {
        argOk = false;
        const auto now = std::chrono::steady_clock::now();
        const auto admission = InteractRun::parsePlanAdmission(argPlan, argTarget, argItem, argMagic, argPluginActions);
        if (!admission) {
            std::cerr << "receipt " << argName << ": plan did not parse\n";
            return {};
        }
        InteractRun::Sequence sequence(admission->steps);
        for (std::size_t index = 0; index < admission->steps.size(); ++index) {
            sequence.arm(now + std::chrono::seconds(15));
            const auto decision = sequence.next(now);
            if (decision.action != InteractRun::Sequence::Next::Action::Execute) {
                sequence.settle(now, decision, InteractRun::Outcome::Skipped, decision.reason, std::nullopt);
                continue;
            }
            if (admission->steps[index].rejected) {
                sequence.settle(now, decision, InteractRun::Outcome::Refused, admission->steps[index].rejected, std::nullopt,
                    admission->steps[index].plugin ? InteractRun::SOURCE_NATIVE : nullptr);
                continue;
            }
            sequence.settle(now, decision, argOutcomes[index], argReasons[index], argWitnesses[index], argSources[index]);
        }
        const auto receipt = InteractRun::receiptObject(planBinding(), RUN, sequence.steps(), sequence.records());
        if (!receipt) {
            std::cerr << "receipt " << argName << ": did not seal\n";
            return {};
        }
        bool expected = true;
        for (std::size_t index = 0; index < sequence.records().size(); ++index) {
            if (sequence.records()[index].outcome != argOutcomes[index] && !admission->steps[index].rejected) {
                expected = false;
            }
        }
        argOk = expected;
        return {{"case", argName}, {"plan_answer", argPlan}, {"target_kind", InteractRun::targetKindWire(argTarget)},
            {"plugins", InteractRun::pluginsJson(argPluginActions)}, {"receipt", *receipt}};
    }

    int writeClientReceipts(const fs::path& argFolder) {
        std::error_code error;
        fs::create_directories(argFolder, error);
        if (error) {
            std::cerr << "cannot create " << argFolder.string() << '\n';
            ++failures;
            return 0;
        }
        int written = 0;
        nlohmann::json index = nlohmann::json::array();
        for (const auto& row : InteractRun::planEffects()) {
            const auto sample = sampleFor(row);
            if (!sample) {
                expect(false, std::string("no client sample for ") + row.name);
                continue;
            }
            const auto plan = planBody(nlohmann::json::array({planStepJson(0, row.name, sample->value, sample->min, sample->max, sample->whole,
                sample->duration, sample->direction.c_str(), sample->axis.c_str())}));
            bool ok = false;
            const auto body = clientReceiptCase(row.name, plan, sample->target, sample->item, sample->magic, {}, {sample->witness},
                {InteractRun::Outcome::Applied}, {nullptr}, {nullptr}, ok);
            expect(ok, std::string("client evidence for ") + row.name + " stays applied");
            if (!body.is_null()) {
                writeJson(argFolder / (std::string(row.name) + ".json"), body);
                index.push_back({{"case", row.name}, {"evidence", InteractRun::evidenceWire(row.evidence)}, {"applied", ok}});
                ++written;
            }
        }
        // destroy on an object without authored destruction data: native disable.
        {
            bool ok = false;
            const auto plan = planBody(nlohmann::json::array({planStepJson(0, "destroy", 50, 1, 100, false)}));
            const auto body = clientReceiptCase("destroy_disabled", plan, InteractRun::TARGET_OBJECT, false, false, {}, {stateWitness("disabled", false, true)},
                {InteractRun::Outcome::Applied}, {nullptr}, {nullptr}, ok);
            expect(ok, "client evidence for destroy_disabled stays applied");
            if (!body.is_null()) {
                writeJson(argFolder / "destroy_disabled.json", body);
                index.push_back({{"case", "destroy_disabled"}, {"evidence", "state"}, {"applied", ok}});
                ++written;
            }
        }
        // A plugin action step, then a built-in step that requires it, and a plugin timeout.
        {
            bool ok = false;
            InteractRun::Witness health;
            health.kind = "actor_value";
            health.av = "health";
            health.before = 20;
            health.after = 30;
            const auto plan = planBody(nlohmann::json::array({planStepJson(0, "mymod:wave", 2, 1, 3, true), planStepJson(1, "heal", 10, 1, 100, false, 0, "", "", {0})}));
            const auto body = clientReceiptCase("plugin_action", plan, InteractRun::TARGET_LIVING, false, false, {wavePluginAction()}, {std::nullopt, health},
                {InteractRun::Outcome::Unknown, InteractRun::Outcome::Applied}, {InteractRun::REASON_PLUGIN_SUCCEEDED, nullptr},
                {InteractRun::SOURCE_PLUGIN_REPORTED, nullptr}, ok);
            expect(ok, "plugin_action receipt");
            if (!body.is_null()) {
                writeJson(argFolder / "plugin_action.json", body);
                index.push_back({{"case", "plugin_action"}, {"evidence", "plugin"}, {"applied", ok}});
                ++written;
            }
            const auto timeout = planBody(nlohmann::json::array({planStepJson(0, "mymod:wave", 2, 1, 3, true), planStepJson(1, "observe", 0, 0, 0, false)}));
            InteractRun::Witness none;
            none.kind = "none";
            const auto timeoutBody = clientReceiptCase("plugin_timeout", timeout, InteractRun::TARGET_LIVING, false, false, {wavePluginAction()},
                {std::nullopt, none}, {InteractRun::Outcome::Expired, InteractRun::Outcome::Skipped}, {InteractRun::REASON_HANDLER_TIMEOUT, nullptr},
                {InteractRun::SOURCE_NATIVE, nullptr}, ok);
            if (!timeoutBody.is_null()) {
                writeJson(argFolder / "plugin_timeout.json", timeoutBody);
                index.push_back({{"case", "plugin_timeout"}, {"evidence", "plugin"}, {"applied", false}});
                ++written;
            }
        }
        // duration_unset, and a refused step (wrong target), and the empty plan.
        {
            bool ok = false;
            const auto plan = planBody(nlohmann::json::array({planStepJson(0, "frost", 5, 1, 50, false, 12)}));
            const auto body = clientReceiptCase("duration_unset", plan, InteractRun::TARGET_LIVING, false, false, {}, {std::nullopt},
                {InteractRun::Outcome::Unknown}, {InteractRun::REASON_DURATION_UNSET}, {nullptr}, ok);
            expect(ok, "duration_unset receipt");
            if (!body.is_null()) {
                writeJson(argFolder / "duration_unset.json", body);
                index.push_back({{"case", "duration_unset"}, {"evidence", "none"}, {"applied", false}});
                ++written;
            }
            const auto refusedPlan = planBody(nlohmann::json::array({planStepJson(0, "kill", 1, 1, 1, true)}));
            const auto refusedBody = clientReceiptCase("refused_wrong_target", refusedPlan, InteractRun::TARGET_OBJECT, false, false, {}, {std::nullopt},
                {InteractRun::Outcome::Refused}, {InteractRun::REASON_WRONG_TARGET}, {nullptr}, ok);
            if (!refusedBody.is_null()) {
                writeJson(argFolder / "refused_wrong_target.json", refusedBody);
                index.push_back({{"case", "refused_wrong_target"}, {"evidence", "none"}, {"applied", false}});
                ++written;
            }
            const auto empty = InteractRun::emptyPlanReceipt(planBinding(), RUN);
            if (empty) {
                writeJson(argFolder / "empty_plan.json", {{"case", "empty_plan"}, {"plan_answer", planBody(nlohmann::json::array())}, {"receipt", *empty}});
                index.push_back({{"case", "empty_plan"}, {"evidence", "none"}, {"applied", false}});
                ++written;
            }
        }
        writeJson(argFolder / "index.json", index);
        return written;
    }

    // ---- Server fixtures ----

    struct FixtureContext {
        std::uint8_t targetBit = InteractRun::TARGET_LIVING;
        bool item = false;
        bool magic = false;
        std::vector<InteractRun::PluginAction> pluginActions;
        nlohmann::json request;
        fs::path out;
        std::string stem;
    };

    std::uint8_t targetBitOf(const std::string& argKind) {
        if (argKind == "dead") {
            return InteractRun::TARGET_DEAD;
        }
        if (argKind == "object") {
            return InteractRun::TARGET_OBJECT;
        }
        if (argKind == "self") {
            return InteractRun::TARGET_SELF;
        }
        return InteractRun::TARGET_LIVING;
    }

    // The request's own pluginActions read back, so a plan answer can be checked against what was offered.
    std::vector<InteractRun::PluginAction> pluginActionsFrom(const nlohmann::json& argList, std::vector<std::string>& argProblems) {
        std::vector<InteractRun::PluginAction> list;
        if (!argList.is_array()) {
            return list;
        }
        for (const auto& row : argList) {
            if (!keysAre(row, {"id", "description", "targets", "item", "min", "max", "whole", "rev"})) {
                argProblems.push_back("pluginAction keys differ from the client shape: " + row.dump());
            }
            InteractRun::PluginAction pluginAction;
            if (row.contains("rev") && row["rev"].is_number_integer()) {
                pluginAction.revision = row["rev"].get<std::uint64_t>();
            }
            pluginAction.id = row.value("id", std::string());
            pluginAction.description = row.value("description", std::string());
            pluginAction.item = row.value("item", std::string("optional"));
            pluginAction.minValue = row.contains("min") && row["min"].is_number() ? row["min"].get<double>() : 0.0;
            pluginAction.maxValue = row.contains("max") && row["max"].is_number() ? row["max"].get<double>() : 0.0;
            pluginAction.whole = row.contains("whole") && row["whole"].is_boolean() && row["whole"].get<bool>();
            if (row.contains("targets") && row["targets"].is_array()) {
                for (const auto& target : row["targets"]) {
                    if (target == "living" || target == "living_actor") {
                        pluginAction.targets |= InteractRun::TARGET_LIVING;
                    } else if (target == "dead" || target == "dead_actor") {
                        pluginAction.targets |= InteractRun::TARGET_DEAD;
                    } else if (target == "object") {
                        pluginAction.targets |= InteractRun::TARGET_OBJECT;
                    }
                }
            }
            list.push_back(std::move(pluginAction));
        }
        return list;
    }

    // The receipt this client would build for a fixture's stored run, with every runnable step witnessed by the evidence
    // its executor writes (sized to the step's value) and every plugin step reported succeeded by its handler.
    std::optional<nlohmann::json> receiptForPlan(const InteractRun::PlanAdmission& argPlan, const nlohmann::json& argRequest, std::string& argSummary) {
        InteractRun::Binding binding;
        binding.connection = 1;
        binding.loadEpoch = 1;
        binding.playthroughId = argRequest.value("playthrough_id", std::string());
        binding.sessionId = argRequest.value("session_id", std::string());
        binding.requestId = argRequest.value("request_id", std::string());
        binding.targetRid = argRequest.value("target_rid", std::string());
        binding.targetFormId = static_cast<std::uint32_t>(std::strtoul(binding.targetRid.c_str(), nullptr, 16));
        binding.targetHandle = 1;
        binding.compositionId = InteractRun::PLAN_COMPOSITION_ID;
        binding.compositionRev = InteractRun::PLAN_REVISION;
        if (argPlan.steps.empty()) {
            argSummary = "steps:[]";
            return InteractRun::emptyPlanReceipt(binding, argPlan.runId);
        }
        std::string itemRid = "00012EB7";
        if (argRequest.contains("item") && argRequest["item"].is_object()) {
            itemRid = argRequest["item"].value("base_rid", itemRid);
        }
        if (argRequest.contains("magic") && argRequest["magic"].is_object() && argRequest["magic"].value("kind", std::string()) == "scroll") {
            itemRid = argRequest["magic"].value("rid", itemRid);
        }
        const auto now = std::chrono::steady_clock::now();
        InteractRun::Sequence sequence(argPlan.steps);
        int applied = 0;
        for (std::size_t index = 0; index < argPlan.steps.size(); ++index) {
            const auto& step = argPlan.steps[index];
            sequence.arm(now + std::chrono::seconds(15));
            const auto decision = sequence.next(now);
            if (decision.action != InteractRun::Sequence::Next::Action::Execute) {
                sequence.settle(now, decision, InteractRun::Outcome::Skipped, decision.reason, std::nullopt);
                continue;
            }
            if (step.rejected) {
                sequence.settle(now, decision, InteractRun::Outcome::Refused, step.rejected, std::nullopt, step.plugin ? InteractRun::SOURCE_NATIVE : nullptr);
                continue;
            }
            if (step.plugin) {
                sequence.settle(now, decision, InteractRun::Outcome::Unknown, InteractRun::REASON_PLUGIN_SUCCEEDED, std::nullopt,
                    InteractRun::SOURCE_PLUGIN_REPORTED);
                continue;
            }
            const auto* row = InteractRun::planEffect(step.effect);
            auto sample = row ? sampleFor(*row) : std::nullopt;
            if (!sample) {
                sequence.settle(now, decision, InteractRun::Outcome::Unknown, InteractRun::REASON_UNWITNESSED, std::nullopt);
                continue;
            }
            auto witness = sample->witness;
            const double count = std::max(1.0, std::floor(step.value));
            if (witness.kind == "actor_value") {
                if (step.effect == "injure") {
                    witness.before = 80;
                    witness.after = 80 - std::max(1.0, step.value);
                } else {
                    witness.before = 40;
                    witness.after = 40 + step.value;
                }
            } else if (witness.kind == "active_effect") {
                witness.duration = step.duration;
            } else if (witness.kind == "state" && witness.field == "scale") {
                witness.after = step.value;
                witness.before = step.value == 1.0 ? 2.0 : 1.0;
            } else if (witness.kind == "inventory") {
                witness.field = itemRid;
                if (step.effect == "give" || step.effect == "store" || step.effect == "drop" || step.effect == "place") {
                    witness.before = 0;
                    witness.after = count;
                }
            } else if (witness.kind == "position" && step.effect == "rotate") {
                witness.angle = std::max(1.0, std::abs(step.value));
            }
            sequence.settle(now, decision, InteractRun::Outcome::Applied, nullptr, witness);
            applied += sequence.records().back().outcome == InteractRun::Outcome::Applied ? 1 : 0;
        }
        std::ostringstream summary;
        summary << "applied=" << applied << " rows=";
        for (const auto& record : sequence.records()) {
            summary << record.effect << ":" << InteractRun::outcomeWire(record.outcome) << (record.reason ? std::string("/") + record.reason : std::string()) << ",";
        }
        argSummary = summary.str();
        return InteractRun::receiptObject(binding, argPlan.runId, sequence.steps(), sequence.records());
    }

    // One JSON object found in a fixture. Returns a one-line verdict; argBad is set for a failure.
    std::string classify(const nlohmann::json& argObject, FixtureContext& argContext, bool& argBad, int argStatus) {
        std::ostringstream verdict;
        if (!argObject.is_object()) {
            return "not an object";
        }
        const auto type = argObject.contains("type") && argObject["type"].is_string() ? argObject["type"].get<std::string>() : std::string();
        if (argObject.contains("error") && argObject["error"].is_string()) {
            verdict << "refusal status=" << argStatus << " error=" << argObject["error"].get<std::string>();
            return verdict.str();
        }
        if (argObject.contains("server") && argObject["server"].is_object() && argObject["server"].contains("capabilities")) {
            const auto& capabilities = argObject["server"]["capabilities"];
            const bool plan = InteractRun::planCapabilityOn(capabilities);
            const bool compositions = InteractRun::capabilityOn(capabilities);
            argBad = !plan;
            verdict << "health interact_plan=" << (plan ? "on" : "OFF") << " interact_compositions=" << (compositions ? "on" : "off");
            return verdict.str();
        }
        if (type == "interact.config" || (argObject.contains("freetext") && argObject.contains("max_range"))) {
            const auto config = InteractRun::parseConfig(argObject);
            argBad = !config;
            verdict << "config parse=" << (config ? "ok" : "REFUSED");
            if (config) {
                verdict << " enabled=" << config->enabled << " freetext=" << config->freetext << " max_range=" << config->maxRange
                        << " max_steps=" << config->maxSteps << " npc_reaction=" << config->npcReaction;
            }
            return verdict.str();
        }
        if (argObject.contains("intent") && argObject.contains("effects_supported")) {
            std::vector<std::string> problems;
            const bool keys = keysAre(argObject, {"request_id", "playthrough_id", "session_id", "target_rid", "target_kind", "intent", "item", "magic",
                "snapshot", "effects_supported", "plugins"});
            argContext.targetBit = targetBitOf(argObject.value("target_kind", std::string("living")));
            argContext.item = argObject.contains("item") && argObject["item"].is_object();
            argContext.magic = argObject.contains("magic") && argObject["magic"].is_object();
            argContext.pluginActions = pluginActionsFrom(argObject.value("plugins", nlohmann::json::array()), problems);
            argContext.request = argObject;
            const auto intent = argObject["intent"].is_string() ? argObject["intent"].get<std::string>() : std::string();
            const bool intentOk = !intent.empty() && intent.size() <= InteractRun::MAX_INTENT_BYTES;
            // A request is the server test's input, sometimes broken on purpose: reported, never a client failure.
            verdict << "plan request (input; " << (keys && intentOk && problems.empty() ? "a shape the client sends" : "NOT a shape the client sends")
                    << ") keys=" << (keys ? "client-shape" : "different") << " intent_bytes=" << intent.size()
                    << " pluginActions=" << argContext.pluginActions.size();
            for (const auto& problem : problems) {
                verdict << " [" << problem << "]";
            }
            return verdict.str();
        }
        if (type == "interact.plan_run") {
            const auto plan = InteractRun::parsePlanAdmission(argObject, argContext.targetBit, argContext.item, argContext.magic, argContext.pluginActions);
            argBad = !plan;
            verdict << "plan answer parse=" << (plan ? "ok" : "REFUSED");
            if (plan) {
                verdict << " status=" << plan->status << " steps=" << plan->steps.size();
                for (const auto& step : plan->steps) {
                    verdict << " [" << step.index << ":" << step.effect << (step.plugin ? "(plugin)" : "") << " v=" << step.value
                            << (step.rejected ? std::string(" refused=") + step.rejected : std::string(" run")) << "]";
                }
                if (argContext.request.is_object() && !argContext.out.empty()) {
                    std::string summary;
                    const auto receipt = receiptForPlan(*plan, argContext.request, summary);
                    if (receipt) {
                        writeJson(argContext.out / ("from-" + argContext.stem + ".json"),
                            {{"fixture", argContext.stem}, {"note", "client receipt built by InteractRun for this stored run, every runnable step witnessed"},
                                {"receipt", *receipt}});
                    }
                    argBad = argBad || !receipt;
                    verdict << " | client receipt " << (receipt ? "sealed" : "NOT SEALED") << " " << summary;
                }
            }
            return verdict.str();
        }
        if (argObject.contains("rev_set") && argObject.contains("compositions")) {
            const auto catalog = InteractRun::parseCatalog(argObject);
            argBad = !catalog;
            verdict << "composition list parse=" << (catalog ? "ok" : "REFUSED");
            if (catalog) {
                verdict << " rows=" << catalog->compositions.size() << " of " << argObject["compositions"].size();
            }
            return verdict.str();
        }
        if (argObject.contains("run_id") && argObject.contains("deadline_s") && argObject.contains("steps")) {
            const auto admission = InteractRun::parseAdmission(argObject);
            argBad = !admission;
            verdict << "run answer parse=" << (admission ? "ok" : "REFUSED");
            if (admission) {
                verdict << " steps=" << admission->steps.size();
            }
            return verdict.str();
        }
        if (argObject.contains("result") && argObject["result"].is_object()) {
            const auto message = InteractRun::deliveryMessage(argObject);
            if (message.kind == InteractRun::DeliveryMessage::Kind::None) {
                verdict << "dialogue.result kind=" << argObject["result"].value("kind", std::string("?")) << " (not an Interact delivery)";
                return verdict.str();
            }
            argBad = !message.bound;
            verdict << (message.kind == InteractRun::DeliveryMessage::Kind::Narration ? "narration message" : "reaction message")
                    << " bound=" << (message.bound ? "yes" : "NO") << " run=" << message.runId << " after=" << message.afterMessageId
                    << " audio=" << (message.audioFile.empty() ? "none" : "file");
            return verdict.str();
        }
        if (argObject.contains("delivery") || (argObject.contains("status") && argObject["status"].is_string() &&
                                                  (argObject["status"] == "recorded" || argObject["status"] == "duplicate"))) {
            const auto narration = InteractRun::deliveryWord(argObject, "narration");
            const auto reaction = InteractRun::deliveryWord(argObject, "reaction");
            const auto status = argObject.value("status", std::string());
            argBad = (status != "recorded" && status != "duplicate") || (argObject.contains("delivery") && (narration.empty() || reaction.empty()));
            verdict << "receipt answer status=" << status << " narration=" << (narration.empty() ? "?" : narration)
                    << " reaction=" << (reaction.empty() ? "?" : reaction);
            return verdict.str();
        }
        if (argObject.contains("run_id") && argObject.contains("steps") && argObject.contains("request_id") && argObject.contains("target_rid")) {
            bool rows = argObject["steps"].is_array();
            for (const auto& row : rows ? argObject["steps"] : nlohmann::json::array()) {
                const auto outcome = row.value("outcome", std::string());
                const bool known = outcome == "applied" || outcome == "refused" || outcome == "failed" || outcome == "expired" ||
                    outcome == "skipped" || outcome == "unknown";
                rows = rows && known && (outcome != "applied" || row.contains("observed") || row.contains("source"));
            }
            verdict << "receipt body (input) rows=" << (rows ? "client-readable" : "UNEXPECTED") << " steps=" << argObject["steps"].size();
            return verdict.str();
        }
        return "unclassified";
    }

    // Walks wrappers (request/response/body/answer/payload/message, arrays of cases) and classifies each object once.
    void walk(const nlohmann::json& argNode, const std::string& argPath, FixtureContext& argContext, std::vector<std::string>& argLines, bool& argBad,
        int argStatus) {
        if (argNode.is_array()) {
            for (std::size_t index = 0; index < argNode.size(); ++index) {
                walk(argNode[index], argPath + "[" + std::to_string(index) + "]", argContext, argLines, argBad, argStatus);
            }
            return;
        }
        if (!argNode.is_object()) {
            return;
        }
        int status = argStatus;
        if (argNode.contains("status") && argNode["status"].is_number_integer()) {
            status = argNode["status"].get<int>();
        }
        // A recorded HTTP request: {method, path, body}. The path names the route; a missing body is only noted.
        if (argNode.contains("method") && argNode.contains("path") && argNode["path"].is_string()) {
            const auto route = argNode["path"].get<std::string>();
            if (argNode.contains("body") && (argNode["body"].is_object() || argNode["body"].is_array())) {
                walk(argNode["body"], argPath + "{" + route + "}", argContext, argLines, argBad, status);
            } else {
                argLines.push_back(argPath + ": request " + argNode.value("method", std::string("?")) + " " + route + " (no body)");
            }
            return;
        }
        bool wrapper = false;
        for (const char* key : {"request", "body", "response", "answer", "payload", "message", "messages", "cases", "fixtures"}) {
            if (argNode.contains(key) && (argNode[key].is_object() || argNode[key].is_array())) {
                wrapper = true;
                walk(argNode[key], argPath + "." + key, argContext, argLines, argBad, status);
            }
        }
        if (wrapper) {
            return;
        }
        bool bad = false;
        const auto verdict = classify(argNode, argContext, bad, status);
        argBad = argBad || bad;
        argLines.push_back((argPath.empty() ? std::string("$") : argPath) + ": " + verdict + (bad ? "  <-- FAIL" : ""));
    }

    int runFixtures(const fs::path& argFolder, nlohmann::json& argReport) {
        std::vector<fs::path> files;
        for (const auto& entry : fs::directory_iterator(argFolder)) {
            if (entry.is_regular_file() && entry.path().extension() == ".json") {
                files.push_back(entry.path());
            }
        }
        std::sort(files.begin(), files.end());
        int bad = 0;
        for (const auto& file : files) {
            // The request in a file gives the answer in that same file its target kind, item, magic and pluginActions.
            FixtureContext context;
            context.out = argFolder / "client-receipts";
            context.stem = file.stem().string();
            std::error_code made;
            fs::create_directories(context.out, made);
            std::ifstream in(file, std::ios::binary);
            nlohmann::json document;
            std::vector<std::string> lines;
            bool fileBad = false;
            try {
                document = nlohmann::json::parse(in);
            } catch (const std::exception& argError) {
                lines.push_back(std::string("not JSON: ") + argError.what());
                fileBad = true;
            }
            if (!fileBad) {
                try {
                    walk(document, "", context, lines, fileBad, 0);
                } catch (const std::exception& argError) {
                    lines.push_back(std::string("unexpected field type: ") + argError.what());
                    fileBad = true;
                }
            }
            std::cout << "FIXTURE " << file.filename().string() << (fileBad ? "  FAIL" : "  ok") << '\n';
            for (const auto& line : lines) {
                std::cout << "    " << line << '\n';
            }
            argReport.push_back({{"file", file.filename().string()}, {"ok", !fileBad}, {"checks", lines}});
            bad += fileBad ? 1 : 0;
        }
        return bad;
    }
}

int main(int argc, char** argv) {
    checkPluginActions();
    checkPlanWithPluginActions();
    checkPluginSequence();
    checkEvidenceRules();
    checkReactionGate();
    checkNoticesAndMessages();
    const int builtInFailures = failures;
    std::cout << "built-in checks: " << (builtInFailures == 0 ? "ok" : "FAILED") << '\n';

    std::string folder;
    if (argc > 1) {
        folder = argv[1];
    } else {
        char* env = nullptr;
        std::size_t length = 0;
        if (_dupenv_s(&env, &length, "CHIM_INTERACT_FIXTURES") == 0 && env) {
            folder = env;
        }
        std::free(env);
    }
    if (!folder.empty()) {
        const fs::path root(folder);
        if (!fs::is_directory(root)) {
            std::cerr << "fixture folder not found: " << folder << '\n';
            return 2;
        }
        nlohmann::json report = nlohmann::json::array();
        const int bad = runFixtures(root, report);
        const int written = writeClientReceipts(root / "client-receipts");
        writeJson(root / "client-receipts" / "fixture-report.json", report);
        std::cout << "fixtures: " << report.size() << " files, " << bad << " failed; client receipts written: " << written << '\n';
        failures += bad;
    }
    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "interact fixture accept ok\n";
    return 0;
}
