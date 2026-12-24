// One player Interact composition at a time: list, run, native steps and one receipt.
// InteractView can read the list and the latest observation. The service tells that view when a run
// settles or is dropped. This file does not draw the chooser.
// See docs/design/plugin-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/interact/InteractExecutors.h"
#include "features/interact/InteractRun.h"
#include "net/ApiClient.h"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <string_view>
#include <thread>
#include <unordered_map>
#include <vector>

namespace chim {
    // The game-side owner of the current composition run.
    class InteractCompositions {
    public:
        static constexpr auto LIST_PATH = "/api/v1/interact/compositions";
        static constexpr auto RUN_PATH = "/api/v1/interact/runs";
        static constexpr auto RECEIPT_PATH = "/api/v1/interact/receipt";
        static constexpr auto PLAN_PATH = "/api/v1/interact/plan";

        // What InteractView captured for one free-text plan. Every field is read on the game thread.
        struct PlanStart {
            RE::ObjectRefHandle target;
            RE::FormID formId = 0;
            std::uint8_t targetBit = 0;
            std::string intent;
            nlohmann::json item;
            nlohmann::json magic;
            nlohmann::json snapshot;
            InteractPlanContext context;
        };

        struct BeginResult {
            enum class Code : std::uint8_t { Started, Busy, Unavailable, Stale, Rejected, NotOnGameThread };

            Code code = Code::Unavailable;
            const char* detail = nullptr;
            std::string requestId;
        };

        // One finished or in-progress step the later chooser can show.
        struct StepView {
            int index = 0;
            std::string effect;
            std::string outcome;
            std::string reason;
        };

        // The latest run this process has seen. phase is running, settled or dropped.
        struct Observation {
            std::string requestId;
            std::string runId;
            std::string compositionId;
            std::uint64_t revision = 0;
            std::string phase;
            std::vector<StepView> steps;
            std::string narration;
            bool receiptAccepted = false;
            // A free-text plan run. stage is calculating until the plan answer is admitted, then running.
            bool planned = false;
            std::string stage;
            // The plan's failure line, kept for the view. The server speaks it, not the client.
            std::string failureNarration;
            // The receipt answer's delivery object: narrator or none, queued or none.
            std::string deliveryNarration;
            std::string deliveryReaction;
            // A refused plan request: the error code the server sent, or a local reason.
            std::string refusal;
        };

        static InteractCompositions& get();

        // Game thread. Drops the open run and any receipt still waiting to be acknowledged.
        void onGameEnding();

        // Any thread. Stops further steps. A receipt for steps already recorded is kept for this load
        // and posted again on a compatible connection until its deadline. The chooser is told once, at the end.
        void onConnectionLost();

        // Fetches the composition list for this handshake generation. argForce asks again.
        // A sealed receipt for this load is reviewed first. The list request itself does not apply an effect.
        void onHandshake(std::uint64_t argGeneration, bool argForce = false);

        // API worker. The health probe queued for this sealed receipt finished. A different generation
        // changes nothing. A failure may arm the next delay. A success the handshake ignored while the
        // API is still down may arm one too. A success it accepted does not. Effects are not applied.
        void onReceiptHealthProbe(std::uint64_t argGeneration, bool argReached);

        // API worker, after the handshake lock is released. The ordinary recovery probe failed and the
        // handshake left pending for offline. A sealed receipt arms its existing wait when this load,
        // the open deadline and the probe cap still allow it. Arming that delay consumes a wake kept
        // from before the seal, so the seal does not arm a second probe after the timer starts the first.
        // A failure that arrives before the game thread seals partial work is kept and applied once when
        // that body is stored. A health wake that is already armed is left as it is. Effects are not applied.
        void onRecoveryProbeFailed();

        // Forgets the cached list. An open run is left for its own binding check.
        void clearOffers();

        // A copy of the cached living compositions for the connection that is current now.
        // Rows stored for an older connection are left out. When this connection offers compositions
        // and no list request for it is outstanding, one refetch is queued after the copy is taken.
        // That request does not start a run, review a receipt, or change connection status.
        std::vector<InteractRun::ListedComposition> listed();

        // Game thread. Captures argActor and the chosen list's effect pairs, then posts one run for argId at argRevision.
        // Refuses when the deadline thread is not running, so a run cannot hold the slot with nobody to release it.
        BeginResult begin(std::string_view argId, std::uint64_t argRevision, RE::Actor* argActor);

        // Game thread. Captures argStart and posts one interact/plan request outside the ordered queue. The answer is a
        // normal run with the same binding, fencing, deadlines and receipt as a composition. Refused while any
        // plugin action or run is open, without the interact_plan capability, or when the target does not resolve.
        BeginResult beginPlan(PlanStart argStart);

        // Game thread. The player or the game cancels the free-text run argRequestId. Before its plan is admitted, or
        // before any step started, the run is dropped and nothing is posted. After that, the step in flight finishes and
        // later steps are recorded unknown/interrupted, then the receipt is posted once. A composition is not cancelled.
        void cancel(const std::string& argRequestId, const char* argReason);

        // Game thread. The player changed cell: an open free-text run is cancelled.
        void onPlayerCellChanged();

        // Any thread. True while argToken (requestId:index) names the step whose effect is in flight, or
        // (requestId:alarm) the open run of this load. Papyrus helpers act only while this is true.
        bool effectTokenLive(const std::string& argToken) const;

        // Worker. The server's narration for argRunId arrived as dialogue.result kind interact_narration. True once, and
        // only for a free-text run this load receipted (or is receipting) in argSessionId, so it is played as the narrator.
        bool claimNarration(const std::string& argRunId, std::uint64_t argEpoch, const std::string& argSessionId, std::int64_t argMessageId);

        // Worker. The target's reaction for argRunId arrived as a companion_comment with interact_run_id. True once, and
        // only when argSpeakerRid is that run's target, the receipt answered reaction queued (or is still being answered),
        // and argAfterMessageId is null (0) or the narration message this load claimed.
        bool claimReaction(const std::string& argRunId, const std::string& argSpeakerRid, std::uint64_t argEpoch, const std::string& argSessionId,
            std::int64_t argAfterMessageId);

        // Game thread, from InteractActions. The one completion of plan step argStep of argRequestId: the handler's word
        // (argNative false) or the registry's own close. Recorded once, only while that step is the one in flight.
        void onPluginStep(const std::string& argRequestId, std::int32_t argStep, const std::string& argOutcome, bool argNative, bool argTimedOut,
            const std::string& argDetail);

        // Worker. A claimed reaction for argRunId: argPlay speaks it, argDrop reports it skipped. Plays now when no narration
        // stands in front of it (argAfterMessageId 0, or that narration already ended); otherwise holds it until the
        // narration's playback ends, for at most ReactionGate::IDLE_EXPIRY idle. Exactly one of the two is called.
        void holdReaction(const std::string& argRunId, std::uint64_t argEpoch, const std::string& argSessionId, std::int64_t argAfterMessageId,
            std::function<void()> argPlay, std::function<void()> argDrop);

        // Any thread. The claimed narration argMessageId of argRunId finished playing, was skipped or failed.
        void onNarrationEnded(const std::string& argRunId, std::uint64_t argEpoch, const std::string& argSessionId, std::int64_t argMessageId);

        // Any thread. A load, disconnect or cell change: every held reaction is dropped and later ones are refused.
        void cancelReactions(const char* argReason);

        // The latest observation, if a run has been started or dropped since launch.
        std::optional<Observation> observe() const;

        // True while a run has been admitted locally and has not settled or dropped.
        bool busy() const;

    private:
        struct State {
            std::uint64_t gate = 0;
            LoadSession session;
            InteractRun::Binding binding;
            // Effect and value pairs from the list row chosen when this run started.
            std::vector<InteractRun::ListedStep> listedSteps;
            std::string runId;
            // Actor captured when the run started. Resolved again on the game thread before a restore.
            RE::ActorHandle actor;
            std::optional<InteractRun::Sequence> sequence;
            std::string expiresAt;
            // Steady time when the run request was queued. Empty until that post is attempted.
            std::optional<std::chrono::steady_clock::time_point> requestStarted;
            // Steady instant of the server expiry, taken once at admission and capped at the step budget.
            // When requestStarted is set, that budget is measured from it. A later wall-clock sample does not move it.
            // Effects stop one reserve earlier.
            std::optional<std::chrono::steady_clock::time_point> receiptDeadline;
            // Steady cutoff for every step, taken once from the server expiry. It is not moved later.
            std::optional<std::chrono::steady_clock::time_point> executionCutoff;
            int scheduled = -1;
            int claimed = -1;
            bool restoreInFlight = false;
            bool sealAfterRestore = false;
            bool receiptSealed = false;
            bool receiptSending = false;
            std::uint64_t receiptGeneration = 0;
            std::uint64_t receiptSendId = 0;
            int receiptAttempts = 0;
            // Probes already queued for this sealed body. It is not cleared when the connection generation changes.
            int healthRechecks = 0;
            // A pending-to-offline failure arrived before this run was sealed. The seal consumes it once.
            bool missedRecoveryProbe = false;
            // The generation of the health probe in flight for this body. Zero when none is in flight.
            std::uint64_t healthProbeGeneration = 0;
            nlohmann::json receiptBody;
            std::chrono::steady_clock::time_point admissionDeadline{};
            // A free-text plan run. Its target may be an object or the player, so it keeps a reference handle.
            bool planned = false;
            RE::ObjectRefHandle reference;
            std::uint8_t targetBit = 0;
            InteractPlanContext context;
            // Skyrim's assault alarm was requested for this run. It is raised once.
            bool alarmSent = false;
            // The plan had no steps. Its receipt is steps:[].
            bool emptyPlan = false;
            // Cancels the plan request still waiting on the server.
            std::shared_ptr<std::stop_source> planStop;
            // The plugin actions this plan request offered, with the owner and revision they had then.
            std::vector<InteractRun::PluginAction> pluginActions;
            // Names for the per-step notices.
            std::string targetName;
            std::string itemName;
            // A plugin action step in flight: its decision, when it was decided and the gate then.
            struct PluginStep {
                InteractRun::Sequence::Next decision;
                std::chrono::steady_clock::time_point decidedAt{};
                std::uint64_t gate = 0;
            };
            std::optional<PluginStep> pluginStep;
            // A step whose effect started and whose reading is taken when the effect wait wakes.
            struct PendingStep {
                InteractExecutors::Request request;
                InteractExecutors::Pending pending;
                InteractRun::Sequence::Next decision;
                std::chrono::steady_clock::time_point decidedAt{};
                std::chrono::steady_clock::time_point readAt{};
                // The run gate when the step was decided. A moved gate seals the rest after this reading.
                std::uint64_t gate = 0;
            };
            std::optional<PendingStep> pendingStep;
        };

        enum class WatchKind : std::uint8_t { None, Admission, Receipt, Effect };

        // Starts the one deadline thread. The instance lives until process teardown joins that thread.
        InteractCompositions();

        // Stop wakes the deadline wait, then join returns before the mutex is destroyed.
        ~InteractCompositions() = default;

        // Game thread. Clears a run that still has argStaleGate. The list is cleared only when the connection changed.
        void releaseStale(std::uint64_t argStaleGate, const char* argReason, bool argClearCatalog);

        // Caller holds stateMutex. The handle is released here, so this stays on the game thread.
        // The chooser is notified once.
        void dropLocked(const char* argReason);

        // Caller holds stateMutex. The load and playthrough still name this run. The connection is not checked.
        bool loadStillLocked() const;

        // Caller holds stateMutex. Connection, load and playthrough still name this run.
        bool boundLocked() const;

        // Caller holds stateMutex. Stores the receipt once. A second call keeps the same JSON.
        bool sealLocked();

        // Caller holds stateMutex. Closes unrecorded steps, then seals. Does nothing when the body is already stored.
        bool closePartialLocked(std::chrono::steady_clock::time_point argNow);

        // Queues one send of the sealed body when the load and deadline still allow it.
        void reviewReceipt(bool argCompatible, std::uint64_t argGeneration);

        // Caller holds stateMutex. Replaces the one wait. The timer thread wakes and uses the new deadline.
        void armWatchLocked(WatchKind argKind, std::uint64_t argGate, const std::string& argRequestId, std::chrono::steady_clock::time_point argDeadline);

        // Caller holds stateMutex. Wakes the receipt wait before its deadline, using the next one, two or
        // four second delay. The cap is the probes already queued on this sealed receipt. A second call
        // while that wake is still armed does nothing.
        bool armHealthRecheckLocked();

        // Caller holds stateMutex. The timer thread wakes and finds nothing to expire.
        void clearWatchLocked();

        // Waits until the admission or the sealed receipt deadline. argStop wakes the wait so join can return.
        void runTimer(std::stop_token argStop);

        // Game thread. Releases the action slot once when this wait still names the open run and its deadline has passed.
        void onWatch(WatchKind argKind, std::uint64_t argGate, const std::string& argRequestId);

        // Asks reviewReceipt twice so a queue refusal still gets the one immediate retry.
        // A recovery failure that arrived before the seal arms one health recheck after those reviews.
        void finishSealed();

        // A recovery failure kept before the seal. One call arms at most one health recheck after the body
        // is stored, and only while this connection cannot post that body. A probe already in flight is
        // left alone. The body is not rebuilt.
        void applyMissedRecovery(bool argCompatible);

        // Caller holds stateMutex. Copies recorded steps into the observation.
        void rememberLocked();

        // Game thread. Queues the next unrecorded step, or posts when the sequence is complete.
        void scheduleNext(std::uint64_t argGate, const std::string& argRequestId);

        // Game thread. Runs or skips the one step that is currently next.
        void onStep(std::uint64_t argGate, const std::string& argRequestId);

        // Game thread. Queues the one receipt, then one transport retry is the callback's job.
        void postReceipt(std::uint64_t argGate, const std::string& argRequestId);

        // Worker or game thread. Queues the receipt body that was already checked. False when the queue does not take it.
        // argReceiptDeadline is the steady bound taken at admission. The write is refused once that instant has passed.
        bool sendReceipt(std::uint64_t argGate, const std::string& argRequestId, const LoadSession& argSession, std::uint64_t argConnection,
            std::uint64_t argSendId, std::string argExpiresAt, std::optional<std::chrono::steady_clock::time_point> argReceiptDeadline,
            nlohmann::json argBody);

        // Worker. Keeps a sealed receipt when the answer is lost, or settles on an HTTP status.
        // A down API arms the next health recheck on the receipt wait. The recovered generation resends the sealed body.
        void finishReceipt(std::uint64_t argGate, const std::string& argRequestId, std::uint64_t argConnection, std::uint64_t argSendId,
            const ApiResponse& argResponse);

        // Worker. Reads a run answer and continues on the game thread.
        void onRunAnswer(std::uint64_t argGate, const std::string& argRequestId, const ApiResponse& argResponse);

        // Any thread, and not while the service lock is held. Posts one list GET for argGeneration.
        // A ready list is left in place unless argForce is set. An in-flight request for this generation
        // is left in place unless argForce is set, so a second handshake cannot replace it.
        // argForce starts a newer request and the older answer is ignored. A request that does not report
        // status cannot move the connection generation or arm a health recheck. Effects are not applied.
        void queueCatalog(std::uint64_t argGeneration, bool argForce, bool argReportStatus);

        // Worker. Stores a list answer when it is still the newest request for this handshake.
        void onCatalog(std::uint64_t argGeneration, std::uint64_t argSerial, const ApiResponse& argResponse);

        // Game thread. Installs a parsed run whose effects match the chosen list, then dispatches the first step.
        void admit(std::uint64_t argGate, const std::string& argRequestId, InteractRun::Admission argAdmission);

        // Game thread. The run ended without a receipt.
        void abandon(std::uint64_t argGate, const std::string& argRequestId, const char* argReason);

        // Game thread. Marks the observation settled and releases the handle when this run is still current.
        // A refusal is reported only for argSendId. A proven acceptance does not require that send.
        void noteSettlement(std::uint64_t argSendId, const std::string& argRequestId, bool argAccepted, std::string argNarration,
            std::string argDeliveryNarration, std::string argDeliveryReaction);

        // Worker. Reads a plan answer and continues on the game thread.
        void onPlanAnswer(std::uint64_t argGate, const std::string& argRequestId, const ApiResponse& argResponse);

        // Game thread. Installs a parsed plan, then dispatches its first step, or seals steps:[] for an empty plan.
        void admitPlan(std::uint64_t argGate, const std::string& argRequestId, InteractRun::PlanAdmission argAdmission);

        // Game thread. Runs one planned step: refused without execution when the plan marked it, otherwise the
        // executor once. A pending effect arms the effect wait instead of settling now.
        void runPlannedStep(std::uint64_t argGate, const std::string& argRequestId, const InteractRun::Sequence::Next& argDecision,
            std::chrono::steady_clock::time_point argNow, InteractExecutors::Request argRequest);

        // Game thread. Dispatches one plugin action step through InteractActions, or records why it was not dispatched.
        void runPluginStep(std::uint64_t argGate, const std::string& argRequestId, const InteractRun::Sequence::Next& argDecision,
            std::chrono::steady_clock::time_point argNow, const InteractExecutors::Request& argRequest,
            std::optional<std::chrono::steady_clock::time_point> argCutoff);

        // Game thread. The effect wait woke: takes the reading of the pending step and records it.
        void onEffectSettle(const std::string& argRequestId);

        // Game thread. Records one executed step, raises the alarm once for a hostile result, then schedules the next
        // step, posts, or seals what remains when the run was interrupted while the effect ran.
        void recordStep(std::uint64_t argGate, const std::string& argRequestId, const InteractRun::Sequence::Next& argDecision,
            std::chrono::steady_clock::time_point argNow, const InteractExecutors::Result& argResult);

        mutable std::mutex stateMutex;
        // Assault alarms queued to Papyrus, by request id, with the load they were raised in. An entry outlives the
        // run's settlement so a quick receipt answer cannot drop the alarm; Papyrus claims it once, a new load voids it.
        mutable std::unordered_map<std::string, LoadSession> owedAlarms;
        std::condition_variable_any timerCv;
        WatchKind watchKind = WatchKind::None;
        std::uint64_t watchGate = 0;
        std::string watchRequestId;
        std::chrono::steady_clock::time_point watchDeadline{};
        // One earlier wake on the receipt wait. It does not replace the deadline and it is not a frame poll.
        bool healthRecheckArmed = false;
        std::chrono::steady_clock::time_point healthRecheckAt{};
        std::atomic<std::uint64_t> runGate{1};
        std::atomic<std::uint64_t> catalogFetch{0};
        // The newest list request. An older answer must not clear this token or replace the rows.
        std::atomic<std::uint64_t> catalogSerial{0};
        // True while the newest list request has been posted and its answer has not been applied.
        // Read and written with stateMutex.
        bool catalogOutstanding = false;
        bool catalogReady = false;
        std::uint64_t catalogGeneration = 0;
        std::string catalogRevSet;
        std::vector<InteractRun::ListedComposition> catalog;
        bool active = false;
        bool haveObservation = false;
        bool viewNotified = false;
        Observation latest;
        std::optional<State> run;
        // Free-text runs whose receipt the server accepted, kept for their narration and reaction messages.
        struct Delivery {
            std::string runId;
            std::uint64_t epoch = 0;
            std::string sessionId;
            std::string targetRid;
            bool reactionQueued = false;
            bool narrationClaimed = false;
            bool reactionClaimed = false;
            std::int64_t narrationMessage = 0;
            // Holds the reaction behind the narration's playback; the closures belong to a held reaction.
            InteractRun::ReactionGate gate;
            std::function<void()> heldPlay;
            std::function<void()> heldDrop;
        };
        static constexpr std::size_t MAX_DELIVERIES = 4;
        // Taken alone, never while stateMutex is held, except to read the sealed run in the claim fallbacks.
        mutable std::mutex deliveryMutex;
        std::vector<Delivery> deliveries;
        // Records argDelivery once per run id. The oldest is dropped past MAX_DELIVERIES (a held reaction there is dropped).
        void rememberDelivery(Delivery argDelivery);
        // Wakes when the earliest held reaction reaches its idle expiry, and drops it.
        void runHoldTimer(std::stop_token argStop);
        std::condition_variable_any holdCv;
        // Game thread. Shows one notice for the step just recorded.
        static void noticeStep(const InteractRun::Record& argRecord, double argValue, const std::string& argTarget, const std::string& argItem);
        // Declared last so it is destroyed before the mutex and the condition variable it waits on.
        std::jthread timer;
        std::jthread holdTimer;
    };
}
