// Correlate action, composition and plan completions and report their outcomes on the game thread.

#include "ui/InteractView.h"

#include "core/LoadEpoch.h"
#include "features/interact/InteractCompositions.h"
#include "skyrim/ActorCondition.h"
#include "ui/ViewSupport.h"

#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // The status word the page knows. A native close is not shown as the handler's success.
        const char* outcomeStatus(const InteractActions::Completion& argCompletion) {
            if (argCompletion.outcome == "succeeded" && argCompletion.source == InteractActions::ReportSource::PLUGIN_REPORTED) {
                return "succeeded";
            }
            if (argCompletion.outcome == "failed") {
                return "failed";
            }
            if (argCompletion.outcome == "skipped") {
                return "skipped";
            }
            return "unknown";
        }

        // A fixed sentence for a plan the server or this client refused before any effect ran.
        const char* planRefusalMessage(std::string_view argCode) {
            if (argCode == "rate_limited") {
                return "You are doing that too often. Wait a moment and try again.";
            }
            if (argCode == "interact_disabled") {
                return "Interact is turned off on the server.";
            }
            if (argCode == "planner_unavailable") {
                return "The planner is not available right now. Try again in a moment.";
            }
            if (argCode == "inactive_playthrough" || argCode == "interact_session_mismatch" || argCode == "interact_run_mismatch") {
                return "The server is not following this game session yet. Try again in a moment.";
            }
            if (argCode == "withdrawn" || argCode == "unreachable") {
                return "The server could not be reached.";
            }
            return "That could not be planned. Try describing it differently.";
        }

        // The result for one finished composition: the page's status word and message, the log word, and the step counts.
        struct CompositionOutcome {
            const char* status = "failed";
            const char* word = "dropped";
            std::string message;
            int applied = 0;
            int possible = 0;
            int expired = 0;
            int notStarted = 0;
        };

        // "1 step was applied. 1 step may have been applied." or "Nothing was applied."
        std::string appliedText(int argApplied, int argPossible) {
            std::string text;
            if (argApplied == 1) {
                text = "1 step was applied.";
            } else if (argApplied > 1) {
                text = std::to_string(argApplied) + " steps were applied.";
            }
            if (argPossible > 0) {
                if (!text.empty()) {
                    text += " ";
                }
                text += argPossible == 1 ? std::string("1 step may have been applied.") : std::to_string(argPossible) + " steps may have been applied.";
            }
            return text.empty() ? std::string("Nothing was applied.") : text;
        }

        // " 1 step did not start." or " 2 steps did not start.", or empty when every step started.
        std::string notStartedText(int argNotStarted) {
            if (argNotStarted <= 0) {
                return {};
            }
            return argNotStarted == 1 ? std::string(" 1 step did not start.") : " " + std::to_string(argNotStarted) + " steps did not start.";
        }

        // The log word is accepted for a confirmed receipt, unconfirmed for a settled receipt the server did not
        // confirm, and dropped for a run that ended before it settled; the observation does not say why it was
        // dropped. A settled receipt that was not accepted may be an explicit refusal or a late transport loss
        // or proxy 502, 503 or 504, and the observation does not say which, so the message only says acceptance
        // could not be confirmed. The message counts the steps confirmed applied and, separately, the steps that
        // ran but whose change could not be confirmed, because either kind may have changed the actor whatever
        // the server answered. Every step known not to have started is counted as not started: an expired step,
        // a step skipped for a failed dependency or after an uncertain step, and a step recorded unknown because
        // the run was interrupted.
        CompositionOutcome compositionOutcome(const InteractCompositions::Observation& argObservation) {
            // Each recorded step is counted once. A dropped run keeps the steps it recorded before it ended.
            CompositionOutcome outcome;
            // An unknown step whose reason is interrupted was closed before its effect ran, so it cannot
            // have changed the actor. Unknown for any other reason ran without a confirming reading. An
            // expired step and a step skipped for a dependency or after an uncertain step were never run.
            for (const auto& step : argObservation.steps) {
                const bool unknown = step.outcome == "unknown";
                const bool interrupted = unknown && step.reason == InteractRun::REASON_INTERRUPTED;
                const bool expired = step.outcome == "expired";
                const bool skippedUnrun = step.outcome == "skipped"
                    && (step.reason == InteractRun::REASON_DEPENDENCY || step.reason == InteractRun::REASON_FOLLOWS_UNCERTAIN);
                outcome.applied += step.outcome == "applied" ? 1 : 0;
                outcome.possible += unknown && !interrupted ? 1 : 0;
                outcome.notStarted += interrupted || expired || skippedUnrun ? 1 : 0;
                outcome.expired += expired ? 1 : 0;
            }
            const auto appliedLine = appliedText(outcome.applied, outcome.possible) + notStartedText(outcome.notStarted);
            // A run that did not finish cleanly but may have changed the actor is not shown as a plain failure.
            const bool changed = outcome.applied > 0 || outcome.possible > 0;
            if (argObservation.phase != "settled") {
                outcome.status = changed ? "unknown" : "failed";
                outcome.message = "The request ended before it finished. " + appliedLine;
                return outcome;
            }
            if (!argObservation.receiptAccepted) {
                outcome.status = changed ? "unknown" : "failed";
                outcome.word = "unconfirmed";
                outcome.message = "The server's acceptance of the result could not be confirmed. " + appliedLine;
                return outcome;
            }
            outcome.word = "accepted";
            outcome.status = outcome.possible > 0 ? "unknown" : outcome.applied > 0 ? "succeeded" : "skipped";
            outcome.message = outcome.expired > 0 ? "A step ran out of time. " + appliedLine : appliedLine;
            if (!argObservation.narration.empty()) {
                outcome.message += " " + argObservation.narration;
            }
            return outcome;
        }
    }

    void InteractView::notifyCompletion(const InteractActions::Completion& argCompletion) {
        // The registry's timer thread can record a result. The page is updated only on the game thread.
        if (!ActorCondition::onMainThread()) {
            ViewSupport::onGameThread([completion = argCompletion]() { deliverCompletion(completion); });
            return;
        }
        deliverCompletion(argCompletion);
    }

    void InteractView::deliverCompletion(const InteractActions::Completion& argCompletion) {
        // The registry queues completions after beginPlayerAction returns.
        if (!isOpen || completionDelivered || phase != Phase::Awaiting || attemptKind != AttemptKind::PluginAction || argCompletion.requestId != attemptId ||
            argCompletion.actionId != selectedActionId ||
            argCompletion.step != 0 || argCompletion.epoch != openEpoch || !LoadEpoch::isReady(openEpoch) || domGeneration != latestDomGeneration.load()) {
            return;
        }
        spdlog::info("interact_completed request={} outcome={} source={}", attemptId, argCompletion.outcome,
            argCompletion.source == InteractActions::ReportSource::PLUGIN_REPORTED ? "plugin_reported" : "native");
        const bool reported = argCompletion.source == InteractActions::ReportSource::PLUGIN_REPORTED;
        const std::string detail = reported ? "Reported by the mod. " + argCompletion.detail : argCompletion.detail;
        showOutcome(outcomeStatus(argCompletion), detail);
    }

    void InteractView::notifyCompositionSettled(std::string argRequestId) {
        // Always queued, never run inline: the service may call this while it holds the lock observe()
        // takes, and a game-thread caller must not re-enter it.
        ViewSupport::onGameThread([requestId = std::move(argRequestId)]() { deliverComposition(requestId); });
    }

    void InteractView::deliverComposition(const std::string& argRequestId) {
        // A free-text run whose view already closed gets one notification. Nothing is spoken here: the server narrates.
        if (!backgroundPlanId.empty() && argRequestId == backgroundPlanId && (!isOpen || attemptId != argRequestId)) {
            backgroundPlanId.clear();
            const auto observed = InteractCompositions::get().observe();
            if (observed && observed->requestId == argRequestId && observed->planned && LoadEpoch::isReady(LoadEpoch::ready())) {
                const auto outcome = compositionOutcome(*observed);
                const auto notice = "Interact: " + (outcome.applied > 0 ? appliedText(outcome.applied, outcome.possible) : std::string("Nothing happened."));
                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
            }
            return;
        }
        if (isOpen && attemptKind == AttemptKind::Plan && argRequestId == attemptId && phase == Phase::Awaiting && !completionDelivered &&
            LoadEpoch::ready() == openEpoch && LoadEpoch::isReady(openEpoch) && domGeneration == latestDomGeneration.load()) {
            const auto observed = InteractCompositions::get().observe();
            if (observed && observed->requestId == attemptId && (observed->phase == "settled" || observed->phase == "dropped")) {
                deliverPlan(*observed);
            }
            return;
        }
        // A notice for another run, an older load or a chooser that has moved on does nothing. A run still
        // marked running is not final, so the view waits for the service's next notice instead of asking again.
        if (!isOpen || completionDelivered || phase != Phase::Awaiting || attemptKind != AttemptKind::Composition || argRequestId != attemptId ||
            LoadEpoch::ready() != openEpoch || !LoadEpoch::isReady(openEpoch) || domGeneration != latestDomGeneration.load()) {
            return;
        }
        const auto observed = InteractCompositions::get().observe();
        if (!observed || observed->requestId != attemptId || (observed->phase != "settled" && observed->phase != "dropped")) {
            return;
        }
        const auto outcome = compositionOutcome(*observed);
        spdlog::info("interact_completed request={} composition={} rev={} result={} phase={} steps={} applied={} possible={} expired={} not_started={}",
            attemptId, observed->compositionId, observed->revision, outcome.word, observed->phase, observed->steps.size(), outcome.applied,
            outcome.possible, outcome.expired, outcome.notStarted);
        showOutcome(outcome.status, outcome.message);
    }

    void InteractView::deliverPlan(const InteractCompositions::Observation& argObservation) {
        // A refusal before any step returns to the describe state, so the draft stays. Anything that ran shows a result.
        const auto outcome = compositionOutcome(argObservation);
        const bool nothingRan = argObservation.steps.empty() && argObservation.runId.empty();
        if (argObservation.phase == "dropped" && nothingRan) {
            std::string message = argObservation.refusal.empty() ? std::string("The request ended before it was planned.")
                                                                   : std::string(planRefusalMessage(argObservation.refusal));
            spdlog::info("interact_plan_completed request={} result=refused refusal={}", attemptId, argObservation.refusal);
            attemptId.clear();
            attemptKind = AttemptKind::None;
            phase = Phase::Choosing;
            setPaused(true);
            showChoosing(false, message.c_str());
            return;
        }
        std::string message = outcome.message;
        const char* status = outcome.status;
        if (argObservation.phase == "settled" && argObservation.receiptAccepted && argObservation.steps.empty()) {
            status = "skipped";
            message = argObservation.failureNarration.empty() ? std::string("Nothing could be done.") : argObservation.failureNarration;
        }
        if (argObservation.deliveryNarration == "narrator") {
            message += " The narrator describes what happened.";
        }
        if (argObservation.deliveryReaction == "queued") {
            message += " " + (targetLabel.empty() ? std::string("They") : targetLabel) + " will react.";
        }
        spdlog::info("interact_plan_completed request={} result={} phase={} steps={} applied={} possible={} narration={} reaction={}", attemptId,
            outcome.word, argObservation.phase, argObservation.steps.size(), outcome.applied, outcome.possible, argObservation.deliveryNarration,
            argObservation.deliveryReaction);
        showOutcome(status, message);
    }
}
