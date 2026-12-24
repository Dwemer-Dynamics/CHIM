// Interact composition runs. See InteractCompositions.h.

#include "features/interact/InteractCompositions.h"
#include "skyrim/GameTask.h"

#include "core/Log.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/interact/InteractEffects.h"
#include "features/interact/InteractPower.h"
#include "features/interact/InteractActions.h"
#include "features/references/ReferenceResolver.h"
#include "ui/InteractView.h"
#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <charconv>
#include <cmath>
#include <format>
#include <functional>
#include <memory>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NARRATION_BYTES = 600;

        // Moves argWork onto the game thread. A missing task interface leaves the caller to log the drop.
        bool onGameThread(std::function<void()> argWork) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return false;
            }
            GameTask::add(tasks, std::move(argWork));
            return true;
        }

        std::string narrationText(const nlohmann::json& argBody) {
            if (!argBody.is_object() || !argBody.contains("narration") || !argBody["narration"].is_object()) {
                return {};
            }
            const auto& narration = argBody["narration"];
            if (!narration.contains("text") || !narration["text"].is_string()) {
                return {};
            }
            auto text = narration["text"].get<std::string>();
            if (text.size() > MAX_NARRATION_BYTES) {
                text.resize(MAX_NARRATION_BYTES);
            }
            return text;
        }

        // The stored steady deadline. A deadline that has already passed wakes immediately.
        // This does not read the wall clock, so a wall-clock jump cannot move the wake later.
        std::chrono::steady_clock::time_point receiptWake(const std::optional<std::chrono::steady_clock::time_point>& argDeadline) {
            const auto now = std::chrono::steady_clock::now();
            if (!argDeadline || *argDeadline <= now) {
                return now;
            }
            return *argDeadline;
        }

        // The error code of a refused plan request, such as rate_limited, or a status word.
        std::string planRefusal(const ApiResponse& argResponse) {
            if (argResponse.withdrawn) {
                return "withdrawn";
            }
            if (argResponse.body.is_object() && argResponse.body.contains("error") && argResponse.body["error"].is_string()) {
                auto code = argResponse.body["error"].get<std::string>();
                if (code.size() <= 48) {
                    return code;
                }
            }
            if (argResponse.status == 0) {
                return "unreachable";
            }
            return "status_" + std::to_string(argResponse.status);
        }

        // A string field of an object, or empty for anything else.
        std::string stringAt(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_string()) {
                return {};
            }
            return found->get<std::string>();
        }

        bool receiptStatusOk(const nlohmann::json& argBody) {
            if (!argBody.is_object() || !argBody.contains("status") || !argBody["status"].is_string()) {
                return false;
            }
            const auto status = argBody["status"].get<std::string>();
            return status == "recorded" || status == "duplicate";
        }
    }

    InteractCompositions::InteractCompositions() {
        // One thread for every admission and sealed receipt. It waits; it does not poll frames or start a thread per attempt.
        try {
            timer = std::jthread([this](std::stop_token argStop) { runTimer(std::move(argStop)); });
        } catch (const std::system_error& argError) {
            spdlog::error("interact_run_timer_failed code={}", argError.code().value());
        }
        // One wait for held NPC reactions. It sleeps until the earliest idle expiry; it does not poll.
        try {
            holdTimer = std::jthread([this](std::stop_token argStop) { runHoldTimer(std::move(argStop)); });
        } catch (const std::system_error& argError) {
            spdlog::error("interact_reaction_timer_failed code={}", argError.code().value());
        }
    }

    InteractCompositions& InteractCompositions::get() {
        // One run for the process. Teardown stops the deadline thread and joins it.
        static InteractCompositions instance;
        return instance;
    }

    void InteractCompositions::onGameEnding() {
        // The load is over. A waiting receipt belongs to the old load and is not posted.
        const auto stale = runGate.fetch_add(1);
        releaseStale(stale, "load", false);
        cancelReactions("load");
    }

    void InteractCompositions::onConnectionLost() {
        // The gate moves immediately, so a worker about to send sees the old run as stale.
        // A receipt for steps already recorded is sealed on the game thread and kept for this load.
        const auto stale = runGate.fetch_add(1);
        catalogFetch.store(0);
        cancelReactions("disconnect");
        if (ActorCondition::onMainThread()) {
            releaseStale(stale, "disconnect", true);
            return;
        }
        if (!onGameThread([this, stale]() { releaseStale(stale, "disconnect", true); })) {
            spdlog::warn("interact_run_dropped reason=no_task");
        }
    }

    void InteractCompositions::releaseStale(std::uint64_t argStaleGate, const char* argReason, bool argClearCatalog) {
        // Only the run captured under the old gate is cleared. A newer run is left alone.
        bool review = false;
        {
            std::lock_guard lock(stateMutex);
            // A list fetch that started after this loss owns the cache. Only a fetch still at zero is cleared.
            if (argClearCatalog && catalogFetch.load() == 0) {
                catalogReady = false;
                catalog.clear();
                catalogRevSet.clear();
                catalogGeneration = 0;
                catalogOutstanding = false;
                // An answer already in flight belongs to the cleared list and must not restore it.
                catalogSerial.store(catalogSerial.load() + 1);
            }
            if (run && run->gate == argStaleGate) {
                if (std::string_view(argReason) == "load" || !loadStillLocked()) {
                    dropLocked(argReason);
                } else {
                    run->gate = runGate.load();
                    if (run->receiptSealed) {
                        run->actor = {};
                        run->restoreInFlight = false;
                        review = true;
                    } else if (run->restoreInFlight) {
                        run->sealAfterRestore = true;
                    } else if (run->sequence && !run->sequence->records().empty()) {
                        if (!closePartialLocked(std::chrono::steady_clock::now())) {
                            dropLocked("interrupt");
                        } else {
                            spdlog::info("interact_receipt_held request_id={} reason=disconnect", Log::shown(run->binding.requestId));
                            review = true;
                        }
                    } else {
                        dropLocked(argReason);
                    }
                }
            }
        }
        if (review) {
            finishSealed();
        }
    }

    void InteractCompositions::dropLocked(const char* argReason) {
        // The handle is released with the run. Call this on the game thread. The chooser hears this once.
        if (!run) {
            return;
        }
        clearWatchLocked();
        rememberLocked();
        if (run->planStop) {
            run->planStop->request_stop();
        }
        active = false;
        latest.phase = "dropped";
        latest.receiptAccepted = false;
        latest.narration.clear();
        haveObservation = true;
        const auto requestId = latest.requestId;
        spdlog::info("interact_run_dropped request_id={} reason={}", Log::shown(requestId), argReason);
        run.reset();
        if (!viewNotified && !requestId.empty()) {
            viewNotified = true;
            InteractView::notifyCompositionSettled(requestId);
        }
    }

    bool InteractCompositions::loadStillLocked() const {
        // The connection may already be gone. The playthrough and load session are what keep a receipt.
        if (!run || !LoadEpoch::matches(run->session)) {
            return false;
        }
        const auto live = LoadEpoch::sessionOf(run->session.localEpoch);
        return live && live->playthroughId == run->session.playthroughId && live->sessionId == run->session.sessionId;
    }

    bool InteractCompositions::boundLocked() const {
        // The target handle is not compared here. A changed actor is a step result, not a dropped receipt.
        if (!run || run->gate != runGate.load()) {
            return false;
        }
        const auto connection = ServerHandshake::get().interactRunsGeneration();
        if (!connection || *connection != run->binding.connection) {
            return false;
        }
        return loadStillLocked();
    }

    bool InteractCompositions::sealLocked() {
        // The JSON is stored once. Later sends copy it and do not build another body.
        if (!run || !run->sequence || !run->sequence->complete()) {
            return false;
        }
        if (run->receiptSealed) {
            return true;
        }
        auto receipt = InteractRun::receiptObject(run->binding, run->runId, run->sequence->steps(), run->sequence->records());
        if (!receipt) {
            return false;
        }
        run->receiptBody = std::move(*receipt);
        run->receiptSealed = true;
        run->restoreInFlight = false;
        run->sealAfterRestore = false;
        run->actor = {};
        armWatchLocked(WatchKind::Receipt, run->gate, run->binding.requestId, receiptWake(run->receiptDeadline));
        rememberLocked();
        latest.phase = "running";
        latest.receiptAccepted = false;
        active = true;
        haveObservation = true;
        return true;
    }

    bool InteractCompositions::closePartialLocked(std::chrono::steady_clock::time_point argNow) {
        // Unrecorded steps are closed in order. Recorded witnesses are left untouched, and nothing is restored here.
        if (!run || !run->sequence) {
            return false;
        }
        if (run->receiptSealed) {
            return true;
        }
        if (!run->sequence->complete() && !run->sequence->interrupt(argNow)) {
            return false;
        }
        return sealLocked();
    }

    void InteractCompositions::reviewReceipt(bool argCompatible, std::uint64_t argGeneration) {
        // Sends the stored body, or forgets it when this load or its deadline no longer matches.
        nlohmann::json body;
        LoadSession session;
        std::string requestId;
        std::string expiresAt;
        std::optional<std::chrono::steady_clock::time_point> storedDeadline;
        std::uint64_t gate = 0;
        std::uint64_t sendId = 0;
        bool send = false;
        bool clear = false;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !run->receiptSealed || run->receiptSending) {
                return;
            }
            const auto steadyNow = std::chrono::steady_clock::now();
            const bool pastReceipt = run->receiptDeadline && steadyNow > *run->receiptDeadline;
            const auto live = LoadEpoch::sessionOf(run->session.localEpoch);
            InteractRun::RecoveryTicket ticket;
            ticket.body = run->receiptBody;
            ticket.expiresAt = run->expiresAt;
            ticket.loadEpoch = run->session.localEpoch;
            ticket.playthroughId = run->session.playthroughId;
            ticket.sessionId = run->session.sessionId;
            ticket.allowEmpty = run->planned && run->emptyPlan;
            InteractRun::RecoveryNow now;
            now.loadEpoch = live ? live->localEpoch : 0;
            now.playthroughId = live ? live->playthroughId : std::string();
            now.sessionId = live ? live->sessionId : std::string();
            now.compatible = argCompatible && argGeneration != 0;
            now.now = std::chrono::system_clock::now();
            const auto decision = InteractRun::recoveryDecision(ticket, now);
            // The steady bound is the attempt. A wall clock set back does not keep a receipt the bound has already passed.
            if (pastReceipt || decision == InteractRun::RecoveryDecision::Clear) {
                clear = true;
                requestId = run->binding.requestId;
            } else if (decision == InteractRun::RecoveryDecision::Resend) {
                if (run->receiptGeneration == argGeneration && run->receiptAttempts >= InteractRun::MAX_RECEIPT_ATTEMPTS) {
                    // The two same-load attempts are spent. The deadline wait still releases the slot if no handshake arrives.
                    if (watchKind != WatchKind::Receipt) {
                        armWatchLocked(WatchKind::Receipt, run->gate, run->binding.requestId, receiptWake(run->receiptDeadline));
                    }
                    return;
                }
                if (run->receiptGeneration != argGeneration) {
                    // The two sends belong to this connection. The health-probe cap stays with the sealed receipt.
                    run->receiptAttempts = 0;
                    run->receiptGeneration = argGeneration;
                }
                ++run->receiptAttempts;
                ++run->receiptSendId;
                run->receiptSending = true;
                body = run->receiptBody;
                session = run->session;
                expiresAt = run->expiresAt;
                storedDeadline = run->receiptDeadline;
                gate = run->gate;
                requestId = run->binding.requestId;
                sendId = run->receiptSendId;
                send = true;
                spdlog::info("interact_receipt_replay request_id={} attempt={}", Log::shown(requestId), run->receiptAttempts);
            }
        }
        if (clear) {
            if (!onGameThread([this, requestId]() {
                    std::lock_guard lock(stateMutex);
                    if (run && run->binding.requestId == requestId) {
                        dropLocked("expired");
                    }
                })) {
                spdlog::warn("interact_receipt_not_cleared request_id={}", Log::shown(requestId));
            }
            return;
        }
        if (!send) {
            return;
        }
        if (!sendReceipt(gate, requestId, session, argGeneration, sendId, std::move(expiresAt), storedDeadline, std::move(body))) {
            std::lock_guard lock(stateMutex);
            if (run && run->binding.requestId == requestId && run->receiptSendId == sendId) {
                run->receiptSending = false;
            }
            spdlog::warn("interact_receipt_not_queued request_id={}", Log::shown(requestId));
        }
    }

    void InteractCompositions::armWatchLocked(WatchKind argKind, std::uint64_t argGate, const std::string& argRequestId,
        std::chrono::steady_clock::time_point argDeadline) {
        // One wait covers the open admission or the sealed receipt. A newer deadline replaces the old one.
        // A health wake stays only while this same receipt is still the wait.
        const bool keepRecheck = healthRecheckArmed && argKind == WatchKind::Receipt && argRequestId == watchRequestId;
        watchKind = argKind;
        watchGate = argGate;
        watchRequestId = argRequestId;
        watchDeadline = argDeadline;
        if (!keepRecheck) {
            healthRecheckArmed = false;
        }
        timerCv.notify_all();
    }

    bool InteractCompositions::armHealthRecheckLocked() {
        // The receipt deadline remains the cap. A delay that would land on it, or a receipt that already
        // queued its three probes, is not given another wake.
        if (healthRecheckArmed || !run || watchKind != WatchKind::Receipt || watchRequestId != run->binding.requestId) {
            return false;
        }
        const auto delay = InteractRun::healthRecheckDelay(run->healthRechecks);
        if (!delay) {
            return false;
        }
        const auto now = std::chrono::steady_clock::now();
        if (!InteractRun::healthRecheckFits(now, *delay, watchDeadline)) {
            return false;
        }
        healthRecheckArmed = true;
        healthRecheckAt = now + *delay;
        timerCv.notify_all();
        spdlog::info("interact_receipt_recheck request_id={} delay_s={} probe={}", Log::shown(run->binding.requestId), delay->count(),
            run->healthRechecks + 1);
        return true;
    }

    void InteractCompositions::clearWatchLocked() {
        // The run that owned this wait is gone. Waking the timer keeps it from expiring the next one.
        if (watchKind == WatchKind::None && !healthRecheckArmed) {
            return;
        }
        watchKind = WatchKind::None;
        watchGate = 0;
        watchRequestId.clear();
        healthRecheckArmed = false;
        timerCv.notify_all();
    }

    void InteractCompositions::runTimer(std::stop_token argStop) {
        // Steady time, including while the game is paused. Recording the expiry does not read the actor.
        // The health wake is the same wait. Each probe is counted on the sealed receipt, then the deadline remains.
        std::unique_lock lock(stateMutex);
        while (!argStop.stop_requested()) {
            if (watchKind == WatchKind::None) {
                // A recheck has nothing to wake once the receipt wait is gone. Leaving it armed would spin.
                healthRecheckArmed = false;
                timerCv.wait(lock, argStop, [&]() { return argStop.stop_requested() || watchKind != WatchKind::None; });
                continue;
            }
            const auto deadline = watchDeadline;
            const auto requestId = watchRequestId;
            const auto gate = watchGate;
            const auto kind = watchKind;
            const bool recheckArmed = healthRecheckArmed;
            const auto recheckAt = healthRecheckAt;
            const auto wake = recheckArmed && recheckAt < deadline ? recheckAt : deadline;
            if (timerCv.wait_until(lock, argStop, wake, [&]() {
                    return argStop.stop_requested() || watchKind != kind || watchRequestId != requestId || watchDeadline != deadline ||
                        healthRecheckArmed != recheckArmed || (healthRecheckArmed && healthRecheckAt != recheckAt);
                })) {
                continue;
            }
            if (argStop.stop_requested() || watchKind != kind || watchRequestId != requestId) {
                continue;
            }
            const auto now = std::chrono::steady_clock::now();
            if (healthRecheckArmed && now >= healthRecheckAt && healthRecheckAt < watchDeadline && now < watchDeadline) {
                healthRecheckArmed = false;
                if (run && run->receiptSealed && run->binding.requestId == requestId && InteractRun::healthRecheckDelay(run->healthRechecks)) {
                    // Read the generation and queue the probe with this lock released, so the handshake lock is not nested.
                    // Roll the count back when the queue refuses. A moved generation arms the next delay without spending the cap.
                    const int armed = run->healthRechecks;
                    lock.unlock();
                    const auto expected = ServerHandshake::get().connectionGeneration();
                    lock.lock();
                    if (run && run->receiptSealed && run->binding.requestId == requestId && run->healthRechecks == armed &&
                        InteractRun::healthRecheckDelay(run->healthRechecks)) {
                        run->healthProbeGeneration = expected;
                        ++run->healthRechecks;
                        lock.unlock();
                        const bool queued = ServerHandshake::get().recheckApiDown(expected);
                        const auto liveGeneration = queued ? expected : ServerHandshake::get().connectionGeneration();
                        lock.lock();
                        if (!queued && run && run->binding.requestId == requestId && run->healthProbeGeneration == expected &&
                            run->healthRechecks == armed + 1) {
                            --run->healthRechecks;
                            run->healthProbeGeneration = 0;
                            if (loadStillLocked() && InteractRun::recheckRefusalRearms(queued, expected, liveGeneration)) {
                                armHealthRecheckLocked();
                            }
                        }
                    }
                }
                continue;
            }
            watchKind = WatchKind::None;
            watchRequestId.clear();
            healthRecheckArmed = false;
            lock.unlock();
            if (!onGameThread([this, kind, gate, requestId]() { onWatch(kind, gate, requestId); })) {
                spdlog::warn("interact_run_not_expired request_id={} reason=no_task", Log::shown(requestId));
            }
            lock.lock();
        }
    }

    void InteractCompositions::onWatch(WatchKind argKind, std::uint64_t argGate, const std::string& argRequestId) {
        // The slot is released once. A step already recorded is left as it was, and nothing is restored here.
        // The effect wait only takes the reading of a pending planned step; it applies nothing.
        if (argKind == WatchKind::Effect) {
            onEffectSettle(argRequestId);
            return;
        }
        std::lock_guard lock(stateMutex);
        if (!run || run->binding.requestId != argRequestId || viewNotified) {
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        if (argKind == WatchKind::Admission) {
            if (run->gate != argGate || run->sequence || run->receiptSealed) {
                return;
            }
            if (InteractRun::admissionCurrent(run->admissionDeadline, now)) {
                auto wake = run->admissionDeadline;
                if (wake <= now) {
                    wake = now + std::chrono::milliseconds(1);
                }
                armWatchLocked(WatchKind::Admission, argGate, argRequestId, wake);
                return;
            }
            dropLocked("deadline");
            return;
        }
        if (!run->receiptSealed || (!run->sequence && !run->emptyPlan)) {
            return;
        }
        if (!loadStillLocked()) {
            dropLocked("invalidated");
            return;
        }
        const auto expires = InteractRun::expiresAt(run->expiresAt);
        const auto wall = std::chrono::system_clock::now();
        const bool wallOpen = expires && wall <= *expires;
        const bool steadyOpen = run->receiptDeadline && now < *run->receiptDeadline;
        // The stored steady instant is not replaced. A wall clock set back cannot push this wake later.
        if (wallOpen && steadyOpen) {
            armWatchLocked(WatchKind::Receipt, run->gate, argRequestId, *run->receiptDeadline);
            return;
        }
        // An answer already on the wire settles or clears this receipt. Dropping it here would hide a recorded ack.
        if (run->receiptSending) {
            return;
        }
        dropLocked("expired");
    }

    void InteractCompositions::finishSealed() {
        // The second call is the one retry when the first post never entered the queue.
        // A failure that arrived before this seal is applied after those reviews, so a queued send stays first.
        const auto live = ServerHandshake::get().interactRunsGeneration();
        const auto generation = live.value_or(0);
        reviewReceipt(live.has_value(), generation);
        reviewReceipt(live.has_value(), generation);
        applyMissedRecovery(live.has_value());
    }

    void InteractCompositions::applyMissedRecovery(bool argCompatible) {
        // The failure callback can run before the game thread stores the body. This consumes that one wake.
        // A compatible connection has already been asked to post the stored body. Nothing here rebuilds it.
        // A probe already in flight owns the next delay. Its timer has cleared the armed mark by then.
        std::lock_guard lock(stateMutex);
        if (!run || !run->missedRecoveryProbe || !run->receiptSealed) {
            return;
        }
        run->missedRecoveryProbe = false;
        if (argCompatible || healthRecheckArmed || run->healthProbeGeneration != 0) {
            return;
        }
        if (watchKind != WatchKind::Receipt || watchRequestId != run->binding.requestId) {
            if (!run->receiptDeadline) {
                return;
            }
            armWatchLocked(WatchKind::Receipt, run->gate, run->binding.requestId, receiptWake(run->receiptDeadline));
        }
        const auto delay = InteractRun::healthRecheckDelay(run->healthRechecks);
        const auto now = std::chrono::steady_clock::now();
        InteractRun::DeferredRecoveryFacts facts;
        facts.remembered = true;
        facts.sealed = true;
        facts.compatible = false;
        facts.alreadyArmed = false;
        facts.capOpen = delay.has_value();
        facts.delayFits = delay && InteractRun::healthRecheckFits(now, *delay, watchDeadline);
        if (InteractRun::deferredRecovery(facts) == InteractRun::DeferredRecovery::Arm) {
            armHealthRecheckLocked();
        }
    }

    void InteractCompositions::rememberLocked() {
        // The observation keeps every recorded step, including ones that were skipped.
        if (!run || !run->sequence) {
            return;
        }
        latest.steps.clear();
        for (const auto& record : run->sequence->records()) {
            StepView view;
            view.index = record.index;
            view.effect = record.effect;
            view.outcome = InteractRun::outcomeWire(record.outcome);
            view.reason = record.reason ? record.reason : "";
            latest.steps.push_back(std::move(view));
        }
    }

    void InteractCompositions::onHandshake(std::uint64_t argGeneration, bool argForce) {
        // One list request for this connection. A sealed receipt is posted again before the list is considered.
        const auto live = ServerHandshake::get().interactRunsGeneration();
        if (!live || *live != argGeneration) {
            return;
        }
        finishSealed();
        // A server that offers interact_plan without interact_compositions has no list. The old rows are forgotten.
        if (ServerHandshake::get().interactCompositionsGeneration() != argGeneration) {
            std::lock_guard lock(stateMutex);
            catalogReady = false;
            catalog.clear();
            catalogRevSet.clear();
            catalogGeneration = 0;
            catalogFetch.store(0);
            catalogOutstanding = false;
            catalogSerial.store(catalogSerial.load() + 1);
            return;
        }
        queueCatalog(argGeneration, argForce, true);
    }

    void InteractCompositions::queueCatalog(std::uint64_t argGeneration, bool argForce, bool argReportStatus) {
        // The service lock is not held by the caller. A newer serial makes an older answer leave the token alone.
        const auto live = ServerHandshake::get().interactCompositionsGeneration();
        if (!live || *live != argGeneration || argGeneration == 0) {
            return;
        }
        std::uint64_t serial = 0;
        {
            std::lock_guard lock(stateMutex);
            if (!argForce && catalogReady && catalogGeneration == argGeneration) {
                return;
            }
            // A handshake that arrives while its own list request is in flight must not replace that request.
            if (!argForce && catalogOutstanding && catalogFetch.load() == argGeneration) {
                return;
            }
            serial = catalogSerial.load() + 1;
            catalogSerial.store(serial);
            catalogOutstanding = true;
            catalogFetch.store(argGeneration);
        }
        ApiClient::LinkHandler link;
        if (!argReportStatus) {
            // This GET must not be read as a connection-status probe. The handshake's own list request still reports.
            link = [](const ApiResponse&, const std::string&) {};
        }
        const bool queued = ApiClient::get().get(
            LIST_PATH,
            [argGeneration, serial](const ApiResponse& argResponse) { InteractCompositions::get().onCatalog(argGeneration, serial, argResponse); }, 0,
            std::move(link));
        if (!queued) {
            std::lock_guard lock(stateMutex);
            if (catalogSerial.load() == serial) {
                catalogOutstanding = false;
                std::uint64_t expected = argGeneration;
                catalogFetch.compare_exchange_strong(expected, 0);
            }
            spdlog::warn("interact_catalog_not_queued generation={}", argGeneration);
        }
    }

    void InteractCompositions::onReceiptHealthProbe(std::uint64_t argGeneration, bool argReached) {
        // The probe was asked for one sealed body. A newer receipt, or a probe that this body no longer
        // names, must not spend another delay or post anything. Reaching the server leaves the resend
        // to the compatible handshake, which copies the stored body and does not run the steps again.
        // An invalid load does not arm another delay.
        std::lock_guard lock(stateMutex);
        if (!run || !run->receiptSealed || run->healthProbeGeneration != argGeneration) {
            return;
        }
        run->healthProbeGeneration = 0;
        if (argReached || !loadStillLocked()) {
            return;
        }
        armHealthRecheckLocked();
    }

    void InteractCompositions::onRecoveryProbeFailed() {
        // The recovery probe left the handshake offline and cleared its own down mark. While that probe
        // was pending, a same-generation refusal did not arm another delay. This uses the delay that remains.
        // When the game thread has not sealed yet, the wake is kept for that seal instead of being dropped.
        std::lock_guard lock(stateMutex);
        if (!run) {
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        InteractRun::MissedRecoveryFacts facts;
        facts.sealed = run->receiptSealed;
        facts.partialWork = run->sequence && (run->restoreInFlight || run->sealAfterRestore || !run->sequence->records().empty());
        facts.loadMatches = loadStillLocked();
        facts.deadlineOpen = run->receiptDeadline && now < *run->receiptDeadline;
        facts.probeInFlight = run->healthProbeGeneration != 0;
        const auto decision = InteractRun::missedRecovery(facts);
        if (decision == InteractRun::MissedRecovery::Remember) {
            run->missedRecoveryProbe = true;
            return;
        }
        if (decision != InteractRun::MissedRecovery::ArmNow) {
            return;
        }
        if (watchKind != WatchKind::Receipt || watchRequestId != run->binding.requestId) {
            armWatchLocked(WatchKind::Receipt, run->gate, run->binding.requestId, receiptWake(run->receiptDeadline));
        }
        // The cap and the deadline are checked here. The handshake still refuses a closed socket when the delay fires.
        // A delay that is armed, or already armed, consumes a wake remembered before the seal. The timer
        // clears that armed mark once the probe is in flight, and the seal would otherwise arm a second one.
        armHealthRecheckLocked();
        if (healthRecheckArmed) {
            run->missedRecoveryProbe = false;
        }
    }

    void InteractCompositions::clearOffers() {
        // The list belonged to a connection that does not offer compositions. A stored receipt stays until its load ends.
        {
            std::lock_guard lock(stateMutex);
            catalogReady = false;
            catalog.clear();
            catalogRevSet.clear();
            catalogGeneration = 0;
            catalogFetch.store(0);
            catalogOutstanding = false;
            // The connection no longer offers this list. An answer already in flight must not restore it.
            catalogSerial.store(catalogSerial.load() + 1);
        }
        reviewReceipt(false, 0);
    }

    void InteractCompositions::onCatalog(std::uint64_t argGeneration, std::uint64_t argSerial, const ApiResponse& argResponse) {
        // A stale answer is ignored. It does not clear a newer fetch, and its refusal is not reported for that generation.
        if (argSerial == 0 || catalogSerial.load() != argSerial) {
            return;
        }
        const auto live = ServerHandshake::get().interactCompositionsGeneration();
        InteractRun::CatalogReport report;
        report.callbackGeneration = argGeneration;
        report.fetchGeneration = catalogFetch.load();
        report.liveGeneration = live.value_or(0);
        report.success = !argResponse.withdrawn && argResponse.status == 200;
        const auto disposition = InteractRun::classifyCatalog(report);
        auto finishOutstanding = [this, argSerial]() {
            std::lock_guard lock(stateMutex);
            if (catalogSerial.load() == argSerial) {
                catalogOutstanding = false;
            }
        };
        if (disposition == InteractRun::CatalogDisposition::Ignore) {
            finishOutstanding();
            return;
        }
        if (disposition == InteractRun::CatalogDisposition::Refuse) {
            {
                std::lock_guard lock(stateMutex);
                if (catalogSerial.load() != argSerial) {
                    return;
                }
                catalogOutstanding = false;
                std::uint64_t expected = argGeneration;
                if (catalogFetch.compare_exchange_strong(expected, 0)) {
                    spdlog::info("interact_catalog_refused generation={} status={}", argGeneration, argResponse.status);
                }
            }
            return;
        }
        const auto parsed = InteractRun::parseCatalog(argResponse.body);
        if (!parsed) {
            std::lock_guard lock(stateMutex);
            if (catalogSerial.load() != argSerial) {
                return;
            }
            catalogOutstanding = false;
            std::uint64_t expected = argGeneration;
            if (catalogFetch.compare_exchange_strong(expected, 0)) {
                spdlog::info("interact_catalog_refused generation={} reason=rejected", argGeneration);
            }
            return;
        }
        std::lock_guard lock(stateMutex);
        if (catalogSerial.load() != argSerial) {
            return;
        }
        catalogOutstanding = false;
        const auto stillLive = ServerHandshake::get().interactCompositionsGeneration();
        std::uint64_t expected = catalogFetch.load();
        if (stillLive != argGeneration || (expected != argGeneration && expected != 0) ||
            !catalogFetch.compare_exchange_strong(expected, argGeneration)) {
            return;
        }
        catalog = parsed->compositions;
        catalogRevSet = parsed->revSet;
        catalogGeneration = argGeneration;
        catalogReady = true;
        spdlog::info("interact_catalog_ready generation={} rev_set={} compositions={}", argGeneration, catalogRevSet, catalog.size());
    }

    std::vector<InteractRun::ListedComposition> InteractCompositions::listed() {
        // The copy is taken under the lock. Any refetch is queued after the lock is released.
        std::vector<InteractRun::ListedComposition> rows;
        std::optional<std::uint64_t> refresh;
        const auto live = ServerHandshake::get().interactCompositionsGeneration();
        const auto liveGeneration = live.value_or(0);
        {
            std::lock_guard lock(stateMutex);
            if (InteractRun::catalogIsCurrent(catalogGeneration, liveGeneration, catalogReady)) {
                rows = catalog;
            }
            InteractRun::CatalogOpen open;
            open.offered = live.has_value();
            open.fetchOutstanding = catalogOutstanding && catalogFetch.load() == liveGeneration;
            open.liveGeneration = liveGeneration;
            if (live && InteractRun::refreshOnOpen(open) == InteractRun::CatalogOpenRefresh::Refetch) {
                refresh = *live;
            }
        }
        if (refresh) {
            queueCatalog(*refresh, true, false);
        }
        return rows;
    }

    InteractCompositions::BeginResult InteractCompositions::begin(std::string_view argId, std::uint64_t argRevision, RE::Actor* argActor) {
        // The plugin registry is consulted before this run is marked busy, and not while this mutex is held.
        // A deadline thread that never started would leave this slot busy for the rest of the process.
        auto refuse = [](BeginResult::Code argCode, const char* argDetail) {
            spdlog::info("interact_run_refused detail={}", argDetail);
            BeginResult result;
            result.code = argCode;
            result.detail = argDetail;
            return result;
        };
        if (!ActorCondition::onMainThread()) {
            return refuse(BeginResult::Code::NotOnGameThread, "not_game_thread");
        }
        if (!timer.joinable()) {
            return refuse(BeginResult::Code::Unavailable, "timer");
        }
        if (InteractActions::get().attemptOpen() || busy()) {
            return refuse(BeginResult::Code::Busy, "busy");
        }
        const auto connection = ServerHandshake::get().interactCompositionsGeneration();
        if (!connection) {
            return refuse(BeginResult::Code::Unavailable, "no_capability");
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || !Uuid::isValid(session->playthroughId) || !Uuid::isValid(session->sessionId)) {
            return refuse(BeginResult::Code::Unavailable, "no_session");
        }
        if (const char* rejection = InteractEffects::rejection(argActor)) {
            return refuse(BeginResult::Code::Rejected, rejection);
        }
        if (!LoadEpoch::matches(*session)) {
            return refuse(BeginResult::Code::Unavailable, "no_session");
        }
        const auto formId = argActor->GetFormID();
        const RE::ActorHandle actorHandle = argActor->GetHandle();
        const auto resolved = actorHandle.get();
        auto* current = resolved.get();
        // The handle has to name this form in the current load. A recycled form id is not the captured actor.
        if (!current || current->IsDeleted() || formId == 0 || current->GetFormID() != formId ||
            RE::TESForm::LookupByID<RE::Actor>(formId) != current) {
            return refuse(BeginResult::Code::Rejected, "target_changed");
        }
        const auto nativeHandle = current->GetHandle().native_handle();
        if (nativeHandle == 0) {
            return refuse(BeginResult::Code::Rejected, "target_changed");
        }
        const auto targetRid = ReferenceResolver::toRid(formId);
        InteractRun::ListedComposition chosen;
        bool found = false;
        {
            std::lock_guard lock(stateMutex);
            if (active) {
                return refuse(BeginResult::Code::Busy, "busy");
            }
            if (!catalogReady || catalogGeneration != *connection) {
                return refuse(BeginResult::Code::Unavailable, "catalog");
            }
            for (const auto& composition : catalog) {
                if (composition.id != argId) {
                    continue;
                }
                found = true;
                if (composition.revision != argRevision) {
                    break;
                }
                chosen = composition;
                break;
            }
        }
        if (!found) {
            return refuse(BeginResult::Code::Rejected, "unknown_composition");
        }
        if (chosen.id.empty() || chosen.revision != argRevision) {
            onHandshake(*connection, true);
            return refuse(BeginResult::Code::Stale, "stale_rev");
        }
        const auto requestId = Uuid::random();
        if (!Uuid::isValid(requestId)) {
            return refuse(BeginResult::Code::Unavailable, "request_id");
        }
        State next;
        next.gate = runGate.load();
        next.session = *session;
        next.binding.connection = *connection;
        next.binding.loadEpoch = session->localEpoch;
        next.binding.playthroughId = session->playthroughId;
        next.binding.sessionId = session->sessionId;
        next.binding.requestId = requestId;
        next.actor = actorHandle;
        next.binding.targetRid = targetRid;
        next.binding.targetFormId = formId;
        next.binding.targetHandle = nativeHandle;
        next.binding.compositionId = chosen.id;
        next.binding.compositionRev = chosen.revision;
        next.listedSteps = chosen.steps;
        if (!InteractRun::sameBinding(next.binding, next.binding)) {
            return refuse(BeginResult::Code::Rejected, "binding");
        }
        const auto gate = next.gate;
        const auto admissionDeadline = std::chrono::steady_clock::now() + std::chrono::seconds(InteractRun::DEADLINE_SECONDS);
        next.admissionDeadline = admissionDeadline;
        const auto body = InteractRun::runRequest(next.binding);
        {
            std::lock_guard lock(stateMutex);
            if (active || runGate.load() != gate) {
                return refuse(BeginResult::Code::Busy, "busy");
            }
            run = std::move(next);
            // The server TTL starts when it accepts the request. This sample is the earliest local start.
            run->requestStarted = std::chrono::steady_clock::now();
            armWatchLocked(WatchKind::Admission, gate, requestId, admissionDeadline);
            active = true;
            haveObservation = true;
            viewNotified = false;
            latest = Observation{};
            latest.requestId = requestId;
            latest.compositionId = chosen.id;
            latest.revision = chosen.revision;
            latest.phase = "running";
        }
        const bool queued = ApiClient::get().post(
            RUN_PATH, body,
            [gate, requestId](const ApiResponse& argResponse) { InteractCompositions::get().onRunAnswer(gate, requestId, argResponse); },
            session->localEpoch,
            [gate, session = *session, connection = *connection]() {
                if (InteractCompositions::get().runGate.load() != gate) {
                    return false;
                }
                if (ServerHandshake::get().interactRunsGeneration() != connection) {
                    return false;
                }
                if (!LoadEpoch::matches(session)) {
                    return false;
                }
                const auto live = LoadEpoch::sessionOf(session.localEpoch);
                return live && live->playthroughId == session.playthroughId && live->sessionId == session.sessionId;
            });
        if (!queued) {
            std::lock_guard lock(stateMutex);
            if (run && run->binding.requestId == requestId) {
                dropLocked("not_queued");
            }
            return refuse(BeginResult::Code::Unavailable, "not_queued");
        }
        BeginResult result;
        result.code = BeginResult::Code::Started;
        result.detail = "started";
        result.requestId = requestId;
        spdlog::info("interact_run_started request_id={} composition={} rev={} target={}", Log::shown(requestId), chosen.id, chosen.revision, targetRid);
        return result;
    }

    void InteractCompositions::onRunAnswer(std::uint64_t argGate, const std::string& argRequestId, const ApiResponse& argResponse) {
        // Parsing stays off the game thread. The actor is not read here.
        if (runGate.load() != argGate) {
            return;
        }
        if (argResponse.withdrawn || argResponse.status != 200) {
            // The attempt is still the one that was posted, and no effect has been admitted from it.
            const auto connection = ServerHandshake::get().interactRunsGeneration();
            bool ownsLoad = false;
            bool ownsConnection = false;
            {
                std::lock_guard lock(stateMutex);
                if (run && run->gate == argGate && run->binding.requestId == argRequestId && !run->sequence && !run->receiptSealed) {
                    ownsLoad = loadStillLocked();
                    ownsConnection = connection.has_value() && *connection == run->binding.connection && run->binding.connection != 0;
                }
            }
            const bool refresh = InteractRun::catalogRepair(argResponse.status, argResponse.withdrawn, ownsLoad, ownsConnection, argResponse.body) ==
                InteractRun::CatalogRepair::Refetch;
            if (!onGameThread([this, argGate, argRequestId]() { abandon(argGate, argRequestId, "run_refused"); })) {
                spdlog::warn("interact_run_dropped request_id={} reason=no_task", Log::shown(argRequestId));
            }
            // The service lock is not held. This does not retry the run or review a receipt.
            if (refresh && connection) {
                spdlog::info("interact_catalog_refresh request_id={} generation={} reason=run_refused", Log::shown(argRequestId), *connection);
                queueCatalog(*connection, true, false);
            }
            return;
        }
        const auto admission = InteractRun::parseAdmission(argResponse.body);
        if (!admission) {
            if (!onGameThread([this, argGate, argRequestId]() { abandon(argGate, argRequestId, "run_rejected"); })) {
                spdlog::warn("interact_run_dropped request_id={} reason=no_task", Log::shown(argRequestId));
            }
            return;
        }
        if (!onGameThread([this, argGate, argRequestId, admission = *admission]() mutable { admit(argGate, argRequestId, std::move(admission)); })) {
            spdlog::warn("interact_run_dropped request_id={} reason=no_task", Log::shown(argRequestId));
        }
    }

    void InteractCompositions::admit(std::uint64_t argGate, const std::string& argRequestId, InteractRun::Admission argAdmission) {
        // Admit only the captured recipe while its admission is still current.
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || run->gate != argGate || run->binding.requestId != argRequestId) {
                return;
            }
            if (!InteractRun::admissionCurrent(run->admissionDeadline, std::chrono::steady_clock::now())) {
                dropLocked("deadline");
                return;
            }
            if (!boundLocked()) {
                dropLocked("invalidated");
                return;
            }
            if (watchKind == WatchKind::Admission && watchRequestId == argRequestId) {
                clearWatchLocked();
            }
            if (!InteractRun::sameOffer(run->listedSteps, argAdmission.steps)) {
                dropLocked("plan");
                return;
            }
            const auto expires = InteractRun::expiresAt(argAdmission.expiresAt);
            const auto wall = std::chrono::system_clock::now();
            const auto steady = std::chrono::steady_clock::now();
            const auto stepCount = static_cast<int>(argAdmission.steps.size());
            const auto receiptAt = expires ? InteractRun::receiptDeadline(*expires, wall, steady, stepCount, run->requestStarted)
                                            : std::nullopt;
            const auto cutoff = expires ? InteractRun::executionCutoff(*expires, wall, steady, stepCount, run->requestStarted)
                                         : std::nullopt;
            // A stale admission is dropped. Both instants are stored once and are not moved later.
            if (!receiptAt || !cutoff) {
                dropLocked("deadline");
                return;
            }
            run->runId = argAdmission.runId;
            run->expiresAt = argAdmission.expiresAt;
            run->receiptDeadline = *receiptAt;
            run->executionCutoff = *cutoff;
            run->sequence = InteractRun::Sequence(std::move(argAdmission.steps));
            latest.runId = run->runId;
            if (!run->sequence || run->sequence->steps().empty()) {
                dropLocked("plan");
                return;
            }
            if (!run->sequence->cap(*cutoff)) {
                dropLocked("deadline");
                return;
            }
        }
        scheduleNext(argGate, argRequestId);
    }

    void InteractCompositions::abandon(std::uint64_t argGate, const std::string& argRequestId, const char* argReason) {
        // No receipt. A body that was already sealed is left for the load that owns it.
        std::lock_guard lock(stateMutex);
        if (!run || run->gate != argGate || run->binding.requestId != argRequestId || run->receiptSealed) {
            return;
        }
        dropLocked(argReason);
    }

    void InteractCompositions::scheduleNext(std::uint64_t argGate, const std::string& argRequestId) {
        // Arms the next step once. The task is queued after the lock so it cannot re-enter this mutex.
        bool post = false;
        bool dispatch = false;
        bool review = false;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || run->gate != argGate || run->binding.requestId != argRequestId || !run->sequence || run->receiptSealed) {
                return;
            }
            if (!loadStillLocked()) {
                dropLocked("invalidated");
                return;
            }
            if (!boundLocked()) {
                if (!run->sequence->records().empty() && closePartialLocked(std::chrono::steady_clock::now())) {
                    spdlog::info("interact_receipt_held request_id={} reason=disconnect", Log::shown(argRequestId));
                    review = true;
                } else {
                    dropLocked(run->sequence && !run->sequence->records().empty() ? "interrupt" : "disconnect");
                }
            } else if (run->sequence->complete()) {
                post = true;
            } else if (!run->executionCutoff) {
                dropLocked("deadline");
            } else {
                const auto now = std::chrono::steady_clock::now();
                const auto index = static_cast<int>(run->sequence->records().size());
                // Every step shares the admission cutoff. A fresh 15 seconds is not added when less time remains.
                run->sequence->arm(*run->executionCutoff);
                if (now > *run->executionCutoff) {
                    // Past the one cutoff, skipped and deadline rows are sealed together while the server expiry can still accept the receipt.
                    if (closePartialLocked(now)) {
                        spdlog::info("interact_receipt_held request_id={} reason=deadline", Log::shown(argRequestId));
                        review = true;
                    } else {
                        dropLocked("deadline");
                    }
                } else if (run->scheduled >= index) {
                    return;
                } else {
                    run->scheduled = index;
                    dispatch = true;
                }
            }
        }
        if (review) {
            finishSealed();
            return;
        }
        if (post) {
            postReceipt(argGate, argRequestId);
            return;
        }
        if (dispatch && !onGameThread([this, argGate, argRequestId]() { onStep(argGate, argRequestId); })) {
            bool reviewAfter = false;
            {
                std::lock_guard lock(stateMutex);
                if (run && run->gate == argGate && run->binding.requestId == argRequestId && !run->receiptSealed) {
                    if (run->sequence && !run->sequence->records().empty() && closePartialLocked(std::chrono::steady_clock::now())) {
                        spdlog::info("interact_receipt_held request_id={} reason=no_task", Log::shown(argRequestId));
                        reviewAfter = true;
                    } else {
                        dropLocked("no_task");
                    }
                }
            }
            if (reviewAfter) {
                finishSealed();
            }
        }
    }

    void InteractCompositions::onStep(std::uint64_t argGate, const std::string& argRequestId) {
        // One step. A disconnect during the restore still records that restore, then seals the remaining steps.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        enum class After : std::uint8_t { Stop, Post, Schedule, Restore };
        After after = After::Stop;
        InteractRun::Sequence::Next decision;
        InteractRun::Step step;
        RE::ActorHandle actor;
        RE::FormID formId = 0;
        std::optional<std::chrono::steady_clock::time_point> executionCutoff;
        const auto now = std::chrono::steady_clock::now();
        bool review = false;
        bool planned = false;
        InteractExecutors::Request plannedRequest;
        std::optional<InteractRun::Record> skippedNotice;
        double skippedValue = 0.0;
        std::string skippedTarget;
        std::string skippedItem;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || run->binding.requestId != argRequestId || !run->sequence || run->receiptSealed) {
                return;
            }
            if (!loadStillLocked()) {
                dropLocked("invalidated");
                return;
            }
            if (run->gate != argGate || !boundLocked()) {
                if (!run->sequence->records().empty() && closePartialLocked(now)) {
                    spdlog::info("interact_receipt_held request_id={} reason=disconnect", Log::shown(argRequestId));
                    review = true;
                } else if (!run->restoreInFlight) {
                    dropLocked(run->sequence->records().empty() ? "disconnect" : "interrupt");
                }
                after = After::Stop;
            } else {
                decision = run->sequence->next(now);
                if (decision.action == InteractRun::Sequence::Next::Action::Finished) {
                    after = After::Post;
                } else if (run->claimed >= decision.index) {
                    return;
                } else if (decision.action == InteractRun::Sequence::Next::Action::Execute) {
                    run->claimed = decision.index;
                    run->restoreInFlight = true;
                    step = run->sequence->steps()[static_cast<std::size_t>(decision.index)];
                    actor = run->actor;
                    formId = run->binding.targetFormId;
                    executionCutoff = run->executionCutoff;
                    after = After::Restore;
                    planned = run->planned;
                    if (planned) {
                        plannedRequest.target = run->reference;
                        plannedRequest.formId = run->binding.targetFormId;
                        plannedRequest.targetBit = run->targetBit;
                        plannedRequest.step = step;
                        plannedRequest.token = argRequestId + ":" + std::to_string(decision.index);
                    }
                } else if (decision.action == InteractRun::Sequence::Next::Action::Expire) {
                    run->claimed = decision.index;
                    // The cutoff has passed. Seal this deadline row and every later skip before posting.
                    if (!closePartialLocked(now)) {
                        dropLocked("deadline");
                        return;
                    }
                    spdlog::info("interact_receipt_held request_id={} reason=deadline", Log::shown(argRequestId));
                    review = true;
                } else {
                    run->claimed = decision.index;
                    if (!run->sequence->settle(now, decision, InteractRun::Outcome::Skipped, decision.reason, std::nullopt)) {
                        dropLocked("sequence");
                        return;
                    }
                    rememberLocked();
                    if (run->planned && !run->sequence->records().empty()) {
                        skippedNotice = run->sequence->records().back();
                        skippedValue = run->sequence->steps()[run->sequence->records().size() - 1].value;
                        skippedTarget = run->targetName;
                        skippedItem = run->itemName;
                    }
                    after = run->sequence->complete() ? After::Post : After::Schedule;
                }
            }
        }
        if (skippedNotice) {
            noticeStep(*skippedNotice, skippedValue, skippedTarget, skippedItem);
        }
        if (review) {
            finishSealed();
            return;
        }
        if (after == After::Restore) {
            const auto atEffect = std::chrono::steady_clock::now();
            // The cutoff was derived once. A step that has reached it is sealed instead of restored.
            if (executionCutoff && atEffect > *executionCutoff) {
                bool reviewAfter = false;
                {
                    std::lock_guard lock(stateMutex);
                    if (!run || !active || run->binding.requestId != argRequestId || !run->sequence || run->receiptSealed) {
                        return;
                    }
                    run->restoreInFlight = false;
                    if (!loadStillLocked()) {
                        dropLocked("invalidated");
                        return;
                    }
                    if (!closePartialLocked(atEffect)) {
                        dropLocked("deadline");
                        return;
                    }
                    spdlog::info("interact_receipt_held request_id={} reason=deadline", Log::shown(argRequestId));
                    reviewAfter = true;
                }
                if (reviewAfter) {
                    finishSealed();
                }
                return;
            }
            if (planned) {
                runPlannedStep(argGate, argRequestId, decision, now, std::move(plannedRequest));
                return;
            }
            InteractEffects::Request request;
            request.actor = actor;
            request.formId = formId;
            request.step = step;
            // restore resolves the captured handle and refuses a different form or a form that is not in this load.
            const auto restored = InteractEffects::restore(request);
            bool reviewAfter = false;
            {
                std::lock_guard lock(stateMutex);
                if (!run || !active || run->binding.requestId != argRequestId || !run->sequence) {
                    return;
                }
                run->restoreInFlight = false;
                if (run->receiptSealed) {
                    return;
                }
                if (!loadStillLocked()) {
                    dropLocked("invalidated");
                    return;
                }
                if (!run->sequence->settle(now, decision, restored.outcome, restored.reason, restored.observed)) {
                    dropLocked("sequence");
                    return;
                }
                rememberLocked();
                const auto connection = ServerHandshake::get().interactRunsGeneration();
                const bool interrupted = run->sealAfterRestore || runGate.load() != argGate || !connection || *connection != run->binding.connection;
                if (interrupted) {
                    if ((!run->sequence->complete() && !run->sequence->interrupt(now)) || !sealLocked()) {
                        dropLocked("interrupt");
                        return;
                    }
                    spdlog::info("interact_receipt_held request_id={} reason=disconnect", Log::shown(argRequestId));
                    reviewAfter = true;
                } else {
                    after = run->sequence->complete() ? After::Post : After::Schedule;
                }
            }
            if (reviewAfter) {
                finishSealed();
                return;
            }
        }
        if (after == After::Post) {
            postReceipt(argGate, argRequestId);
        } else if (after == After::Schedule) {
            scheduleNext(argGate, argRequestId);
        }
    }

    void InteractCompositions::postReceipt(std::uint64_t argGate, const std::string& argRequestId) {
        // Stores one body, then queues it. A lost answer posts that same body again and does not restore.
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || run->gate != argGate || run->binding.requestId != argRequestId || !run->sequence) {
                return;
            }
            if (!loadStillLocked()) {
                dropLocked("invalidated");
                return;
            }
            if (!run->receiptSealed) {
                if (!run->sequence->complete() || !sealLocked()) {
                    dropLocked("receipt");
                    return;
                }
            }
        }
        finishSealed();
    }

    bool InteractCompositions::sendReceipt(std::uint64_t argGate, const std::string& argRequestId, const LoadSession& argSession,
        std::uint64_t argConnection, std::uint64_t argSendId, std::string argExpiresAt,
        std::optional<std::chrono::steady_clock::time_point> argReceiptDeadline, nlohmann::json argBody) {
        // The callback keeps argRequestId so a later answer is applied only to that run.
        // The steady bound is the one stored at admission. A wall clock set back does not let the write proceed.
        return ApiClient::get().post(
            RECEIPT_PATH, std::move(argBody),
            [argGate, argRequestId, argConnection, argSendId](const ApiResponse& argResponse) {
                InteractCompositions::get().finishReceipt(argGate, argRequestId, argConnection, argSendId, argResponse);
            },
            argSession.localEpoch,
            [argGate, argSession, argConnection, expiresAt = std::move(argExpiresAt), argReceiptDeadline]() {
                if (InteractCompositions::get().runGate.load() != argGate) {
                    return false;
                }
                if (ServerHandshake::get().interactRunsGeneration() != argConnection) {
                    return false;
                }
                if (!LoadEpoch::matches(argSession)) {
                    return false;
                }
                if (argReceiptDeadline && std::chrono::steady_clock::now() > *argReceiptDeadline) {
                    return false;
                }
                const auto deadline = InteractRun::expiresAt(expiresAt);
                if (!deadline || std::chrono::system_clock::now() > *deadline) {
                    return false;
                }
                const auto live = LoadEpoch::sessionOf(argSession.localEpoch);
                return live && live->playthroughId == argSession.playthroughId && live->sessionId == argSession.sessionId;
            });
    }

    void InteractCompositions::finishReceipt(std::uint64_t argGate, const std::string& argRequestId, std::uint64_t argConnection,
        std::uint64_t argSendId, const ApiResponse& argResponse) {
        // Transport loss and proxy 502, 503 and 504 stay on this load. A same-link failure retries once.
        // A down API waits, then asks for the next health recheck. A late refusal does not clear a newer send.
        // An answer that is already past the server expiry is terminal and is not posted again.
        bool retry = false;
        bool hold = false;
        bool settle = false;
        bool accepted = false;
        bool replay = false;
        bool recovered = false;
        std::uint64_t replayGeneration = 0;
        std::uint64_t recoveredGeneration = 0;
        std::string narration;
        std::string deliveryNarration;
        std::string deliveryReaction;
        std::optional<Delivery> delivery;
        {
            std::lock_guard lock(stateMutex);
            if (!run || run->binding.requestId != argRequestId || !run->receiptSealed) {
                return;
            }
            const bool sameLoad = loadStillLocked();
            const auto live = ServerHandshake::get().interactRunsGeneration();
            const bool sameLink = runGate.load() == argGate && live && *live == argConnection && sameLoad;
            const bool currentSend = run->receiptSendId == argSendId;
            replay = sameLink;
            replayGeneration = live.value_or(0);
            InteractRun::ReceiptReport report;
            report.status = argResponse.status;
            report.withdrawn = argResponse.withdrawn;
            report.proven = !argResponse.withdrawn && argResponse.status == 200 && receiptStatusOk(argResponse.body);
            report.sameLoad = sameLoad;
            report.currentSend = currentSend;
            report.attempts = run->receiptAttempts;
            const auto expiry = InteractRun::expiresAt(run->expiresAt);
            const bool pastSteady = run->receiptDeadline && std::chrono::steady_clock::now() > *run->receiptDeadline;
            report.late = !expiry || std::chrono::system_clock::now() > *expiry || pastSteady;
            const auto disposition = InteractRun::classifyReceipt(report);
            if (disposition == InteractRun::ReceiptDisposition::Ignore) {
                // A withdrawn stale send must not refund the live generation or clear the newer post.
                if (argResponse.withdrawn) {
                    spdlog::info("interact_receipt_withdrawn request_id={} send={} stale=1", Log::shown(argRequestId), argSendId);
                }
                return;
            }
            if (disposition == InteractRun::ReceiptDisposition::Accept || disposition == InteractRun::ReceiptDisposition::Terminal) {
                accepted = disposition == InteractRun::ReceiptDisposition::Accept;
                narration = accepted ? narrationText(argResponse.body) : std::string();
                if (accepted) {
                    deliveryNarration = InteractRun::deliveryWord(argResponse.body, "narration");
                    deliveryReaction = InteractRun::deliveryWord(argResponse.body, "reaction");
                    if (run->planned) {
                        Delivery entry;
                        entry.runId = run->runId;
                        entry.epoch = run->session.localEpoch;
                        entry.sessionId = run->session.sessionId;
                        entry.targetRid = run->binding.targetRid;
                        entry.reactionQueued = deliveryReaction == "queued";
                        entry.gate.receipted(deliveryNarration == "narrator", entry.reactionQueued, std::chrono::steady_clock::now());
                        delivery = std::move(entry);
                    }
                }
                settle = true;
                if (argResponse.status == 409) {
                    spdlog::info("interact_receipt_rejected request_id={} status=409", Log::shown(argRequestId));
                } else {
                    spdlog::info("interact_receipt_answered request_id={} status={} accepted={}", Log::shown(argRequestId), argResponse.status, accepted);
                }
            } else if (currentSend) {
                // A transport retry needs the same connection. After it is gone, the deadline wait still owns the receipt.
                run->receiptSending = false;
                if (argResponse.withdrawn) {
                    if (InteractRun::refundWithdrawnAttempt(report) && run->receiptGeneration == argConnection && run->receiptAttempts > 0) {
                        --run->receiptAttempts;
                    }
                    spdlog::info("interact_receipt_withdrawn request_id={} send={} stale=0 attempts={}", Log::shown(argRequestId), argSendId,
                        run->receiptAttempts);
                    // The sealed body can be posted when the generation moved, or when releaseStale already stored
                    // the live gate. The same gate and generation are not posted from here, or this withdrawal
                    // would queue itself. The steps are not run again.
                    InteractRun::WithdrawnReceipt withdrawn;
                    withdrawn.sameLoad = sameLoad;
                    withdrawn.currentSend = currentSend;
                    withdrawn.generationMoved = live && *live != argConnection;
                    withdrawn.gateMoved = run->gate != argGate;
                    withdrawn.gateIsLive = run->gate == runGate.load();
                    if (live && *live != 0 && InteractRun::replayWithdrawnReceipt(withdrawn) == InteractRun::WithdrawnReceiptAction::Resend) {
                        recovered = true;
                        recoveredGeneration = *live;
                    }
                } else {
                    retry = disposition == InteractRun::ReceiptDisposition::Retry && sameLink;
                    hold = disposition == InteractRun::ReceiptDisposition::Hold || (disposition == InteractRun::ReceiptDisposition::Retry && !sameLink);
                    // connected is false for a refused connection and for proxy 502, 503 and 504. A withdrawn post is not this case.
                    if (!argResponse.connected && sameLoad) {
                        armHealthRecheckLocked();
                    }
                }
            }
        }
        if (delivery) {
            // A narration or reaction message that arrived before this answer already made an entry; it keeps its claims,
            // but learns whether a reaction was really queued.
            bool known = false;
            {
                std::lock_guard lock(deliveryMutex);
                for (auto& entry : deliveries) {
                    if (entry.runId == delivery->runId) {
                        known = true;
                        entry.reactionQueued = delivery->reactionQueued;
                    }
                }
            }
            if (!known) {
                rememberDelivery(std::move(*delivery));
            }
        }
        if (settle) {
            if (!onGameThread([this, argSendId, argRequestId, accepted, narration = std::move(narration), deliveryNarration = std::move(deliveryNarration),
                                  deliveryReaction = std::move(deliveryReaction)]() {
                    noteSettlement(argSendId, argRequestId, accepted, narration, deliveryNarration, deliveryReaction);
                })) {
                spdlog::warn("interact_receipt_not_reported request_id={}", Log::shown(argRequestId));
            }
            return;
        }
        if (recovered) {
            spdlog::info("interact_receipt_retry request_id={} reason=recovered generation={}", Log::shown(argRequestId), recoveredGeneration);
            reviewReceipt(true, recoveredGeneration);
            return;
        }
        if (retry) {
            spdlog::info("interact_receipt_retry request_id={}", Log::shown(argRequestId));
            reviewReceipt(true, argConnection);
            return;
        }
        if (!hold) {
            return;
        }
        spdlog::info("interact_receipt_held request_id={} reason=transport", Log::shown(argRequestId));
        reviewReceipt(replay, replay ? replayGeneration : 0);
    }

    void InteractCompositions::noteSettlement(std::uint64_t argSendId, const std::string& argRequestId, bool argAccepted, std::string argNarration,
        std::string argDeliveryNarration, std::string argDeliveryReaction) {
        // The steps stay visible. One answer tells the chooser, including when a duplicate replay returns the narration.
        std::lock_guard lock(stateMutex);
        if (!run || run->binding.requestId != argRequestId || viewNotified) {
            return;
        }
        const bool currentSend = run->receiptSendId == argSendId;
        if (!loadStillLocked()) {
            if (currentSend) {
                dropLocked("invalidated");
            }
            return;
        }
        // A refusal from an older send must not finish the run a newer send is still posting.
        if (!argAccepted && !currentSend) {
            return;
        }
        clearWatchLocked();
        rememberLocked();
        // Old CHIM told the player when the target could not answer. A living NPC target whose reaction was not queued,
        // while the server's npc_reaction is on, is not an active CHIM NPC.
        if (argAccepted && run->planned && run->targetBit == InteractRun::TARGET_LIVING && argDeliveryReaction == "none") {
            const auto config = InteractPower::get().config();
            if (config && config->npcReaction) {
                const auto text = std::format("CHIM: {} cannot respond; they are not active in CHIM.",
                    run->targetName.empty() ? std::string("This NPC") : run->targetName);
                RE::SendHUDMessage::ShowHUDMessage(text.c_str(), nullptr, false);
            }
        }
        active = false;
        latest.phase = "settled";
        latest.narration = argAccepted ? std::move(argNarration) : std::string();
        latest.receiptAccepted = argAccepted;
        latest.deliveryNarration = argAccepted ? std::move(argDeliveryNarration) : std::string();
        latest.deliveryReaction = argAccepted ? std::move(argDeliveryReaction) : std::string();
        haveObservation = true;
        const auto requestId = latest.requestId;
        run.reset();
        viewNotified = true;
        if (!requestId.empty()) {
            InteractView::notifyCompositionSettled(requestId);
        }
    }

    std::optional<InteractCompositions::Observation> InteractCompositions::observe() const {
        // Empty until the first begin, including a begin that was refused before it became a run.
        std::lock_guard lock(stateMutex);
        if (!haveObservation) {
            return std::nullopt;
        }
        return latest;
    }

    bool InteractCompositions::busy() const {
        // The plugin registry calls this outside its own lock.
        std::lock_guard lock(stateMutex);
        return active;
    }

    // ---- Free-text plans ----

    InteractCompositions::BeginResult InteractCompositions::beginPlan(PlanStart argStart) {
        // The same slot, binding and gate as a composition. The plan request waits on the server outside the
        // ordered queue, so its admission deadline covers the planner timeout.
        auto refuse = [](BeginResult::Code argCode, const char* argDetail) {
            spdlog::info("interact_plan_refused detail={}", argDetail);
            BeginResult result;
            result.code = argCode;
            result.detail = argDetail;
            return result;
        };
        if (!ActorCondition::onMainThread()) {
            return refuse(BeginResult::Code::NotOnGameThread, "not_game_thread");
        }
        if (!timer.joinable()) {
            return refuse(BeginResult::Code::Unavailable, "timer");
        }
        if (InteractActions::get().attemptOpen() || busy()) {
            return refuse(BeginResult::Code::Busy, "busy");
        }
        const auto connection = ServerHandshake::get().interactPlanGeneration();
        if (!connection) {
            return refuse(BeginResult::Code::Unavailable, "no_capability");
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || !Uuid::isValid(session->playthroughId) || !Uuid::isValid(session->sessionId) || !LoadEpoch::matches(*session)) {
            return refuse(BeginResult::Code::Unavailable, "no_session");
        }
        const char* kind = InteractRun::targetKindWire(argStart.targetBit);
        auto* reference = InteractExecutors::resolve(argStart.target, argStart.formId, argStart.targetBit);
        if (!kind || !reference) {
            return refuse(BeginResult::Code::Rejected, "target_changed");
        }
        const auto nativeHandle = reference->GetHandle().native_handle();
        if (nativeHandle == 0) {
            return refuse(BeginResult::Code::Rejected, "target_changed");
        }
        if (argStart.intent.empty() || argStart.intent.size() > InteractRun::MAX_INTENT_BYTES) {
            return refuse(BeginResult::Code::Rejected, "intent");
        }
        const auto requestId = Uuid::random();
        if (!Uuid::isValid(requestId)) {
            return refuse(BeginResult::Code::Unavailable, "request_id");
        }
        State next;
        next.gate = runGate.load();
        next.session = *session;
        next.binding.connection = *connection;
        next.binding.loadEpoch = session->localEpoch;
        next.binding.playthroughId = session->playthroughId;
        next.binding.sessionId = session->sessionId;
        next.binding.requestId = requestId;
        next.binding.targetRid = ReferenceResolver::toRid(argStart.formId);
        next.binding.targetFormId = argStart.formId;
        next.binding.targetHandle = nativeHandle;
        next.binding.compositionId = InteractRun::PLAN_COMPOSITION_ID;
        next.binding.compositionRev = InteractRun::PLAN_REVISION;
        next.planned = true;
        next.reference = argStart.target;
        next.targetBit = argStart.targetBit;
        next.context = std::move(argStart.context);
        next.planStop = std::make_shared<std::stop_source>();
        if (!InteractRun::sameBinding(next.binding, next.binding)) {
            return refuse(BeginResult::Code::Rejected, "binding");
        }
        // The plugin actions that accept this target and item selection, as the chooser would list them. The player
        // is never a plugin action target. The planner may name them as ns:action steps; nothing else is dispatched.
        if (argStart.targetBit != InteractRun::TARGET_SELF) {
            for (const auto& descriptor : InteractActions::get().eligible(reference, next.context.item.has_value())) {
                InteractRun::PluginAction pluginAction;
                pluginAction.id = descriptor.id;
                pluginAction.description = descriptor.description;
                pluginAction.targets = static_cast<std::uint8_t>(descriptor.targets &
                    (InteractRun::TARGET_LIVING | InteractRun::TARGET_DEAD | InteractRun::TARGET_OBJECT));
                if (descriptor.item == InteractActions::ITEM_REQUIRED) {
                    pluginAction.item = "required";
                } else if (descriptor.item == InteractActions::ITEM_FORBIDDEN) {
                    pluginAction.item = "forbidden";
                }
                pluginAction.minValue = descriptor.minValue;
                pluginAction.maxValue = descriptor.maxValue;
                pluginAction.whole = descriptor.wholeNumber;
                pluginAction.revision = descriptor.revision;
                if (InteractRun::pluginActionId(pluginAction.id) && next.pluginActions.size() < InteractRun::MAX_PLUGIN_ACTIONS) {
                    next.pluginActions.push_back(std::move(pluginAction));
                }
            }
        }
        if (argStart.snapshot.is_object() && argStart.snapshot.contains("target")) {
            next.targetName = stringAt(argStart.snapshot["target"], "name");
        }
        if (argStart.targetBit == InteractRun::TARGET_SELF) {
            next.targetName = "yourself";
        }
        next.itemName = stringAt(argStart.item, "name");
        nlohmann::json body = {{"request_id", requestId}, {"playthrough_id", session->playthroughId}, {"session_id", session->sessionId},
            {"target_rid", next.binding.targetRid}, {"target_kind", kind}, {"intent", argStart.intent}, {"item", std::move(argStart.item)},
            {"magic", std::move(argStart.magic)}, {"snapshot", std::move(argStart.snapshot)},
            {"effects_supported", InteractExecutors::supportedEffects()}, {"plugins", InteractRun::pluginsJson(next.pluginActions)}};
        if (body["item"].is_null() || !body["item"].is_object()) {
            body["item"] = nullptr;
        }
        if (body["magic"].is_null() || !body["magic"].is_object()) {
            body["magic"] = nullptr;
        }
        const auto gate = next.gate;
        const auto admissionDeadline =
            std::chrono::steady_clock::now() + std::chrono::seconds(ApiClient::INTERACT_PLAN_TIMEOUT_SECONDS + InteractRun::DEADLINE_SECONDS);
        next.admissionDeadline = admissionDeadline;
        const auto stop = next.planStop;
        const auto targetRid = next.binding.targetRid;
        {
            std::lock_guard lock(stateMutex);
            if (active || runGate.load() != gate) {
                return refuse(BeginResult::Code::Busy, "busy");
            }
            run = std::move(next);
            // The step budget is measured from the admitted plan, not from this request: the planner's time is not the effects'.
            run->requestStarted.reset();
            armWatchLocked(WatchKind::Admission, gate, requestId, admissionDeadline);
            active = true;
            haveObservation = true;
            viewNotified = false;
            latest = Observation{};
            latest.requestId = requestId;
            latest.compositionId = InteractRun::PLAN_COMPOSITION_ID;
            latest.revision = InteractRun::PLAN_REVISION;
            latest.phase = "running";
            latest.planned = true;
            latest.stage = "calculating";
        }
        // Raw UTF-8 keeps the body small; text that is not UTF-8 is replaced rather than refused.
        auto text = body.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        try {
            std::thread([this, text = std::move(text), stop, gate, requestId, session = *session, connection = *connection]() {
                ApiResponse response;
                // The run, its load and its connection are checked before the request leaves.
                const bool current = runGate.load() == gate && ServerHandshake::get().interactPlanGeneration() == connection &&
                    LoadEpoch::matches(session) && !stop->stop_requested();
                if (current) {
                    try {
                        response = ApiClient::get().postInteractPlan(text, stop->get_token());
                    } catch (const std::exception& argError) {
                        spdlog::warn("interact_plan_failed reason=exception what={}", argError.what());
                    }
                } else {
                    response.withdrawn = true;
                }
                if (stop->stop_requested()) {
                    response.withdrawn = true;
                }
                onPlanAnswer(gate, requestId, response);
            }).detach();
        } catch (const std::system_error& argError) {
            spdlog::warn("interact_plan_not_queued code={}", argError.code().value());
            std::lock_guard lock(stateMutex);
            if (run && run->binding.requestId == requestId) {
                dropLocked("not_queued");
            }
            return refuse(BeginResult::Code::Unavailable, "not_queued");
        }
        BeginResult result;
        result.code = BeginResult::Code::Started;
        result.detail = "started";
        result.requestId = requestId;
        spdlog::info("interact_plan_started request_id={} target={} kind={} intent_bytes={}", Log::shown(requestId), targetRid, kind,
            argStart.intent.size());
        return result;
    }

    void InteractCompositions::onPlanAnswer(std::uint64_t argGate, const std::string& argRequestId, const ApiResponse& argResponse) {
        // Parsing stays off the game thread. A refusal drops the run with its code; nothing was applied.
        if (runGate.load() != argGate) {
            return;
        }
        std::uint8_t targetBit = 0;
        bool haveItem = false;
        bool haveMagic = false;
        std::vector<InteractRun::PluginAction> pluginActions;
        {
            std::lock_guard lock(stateMutex);
            if (!run || run->binding.requestId != argRequestId || run->sequence || run->receiptSealed) {
                return;
            }
            targetBit = run->targetBit;
            haveItem = run->context.item.has_value();
            haveMagic = run->context.magic.has_value();
            pluginActions = run->pluginActions;
        }
        std::optional<InteractRun::PlanAdmission> admission;
        if (!argResponse.withdrawn && argResponse.status == 200) {
            admission = InteractRun::parsePlanAdmission(argResponse.body, targetBit, haveItem, haveMagic, pluginActions);
        }
        if (!admission) {
            std::string code = argResponse.status == 200 ? std::string("rejected") : planRefusal(argResponse);
            spdlog::info("interact_plan_answer request_id={} status={} refusal={}", Log::shown(argRequestId), argResponse.status, code);
            if (!onGameThread([this, argGate, argRequestId, code = std::move(code)]() {
                    std::lock_guard lock(stateMutex);
                    if (!run || run->gate != argGate || run->binding.requestId != argRequestId || run->receiptSealed || run->sequence) {
                        return;
                    }
                    latest.refusal = code;
                    dropLocked("plan_refused");
                })) {
                spdlog::warn("interact_run_dropped request_id={} reason=no_task", Log::shown(argRequestId));
            }
            return;
        }
        if (!onGameThread([this, argGate, argRequestId, admission = std::move(*admission)]() mutable {
                admitPlan(argGate, argRequestId, std::move(admission));
            })) {
            spdlog::warn("interact_run_dropped request_id={} reason=no_task", Log::shown(argRequestId));
        }
    }

    void InteractCompositions::admitPlan(std::uint64_t argGate, const std::string& argRequestId, InteractRun::PlanAdmission argAdmission) {
        // The plan is the server's validated run. An empty plan still posts one receipt so the failure line is narrated.
        bool review = false;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || !run->planned || run->gate != argGate || run->binding.requestId != argRequestId || run->sequence) {
                return;
            }
            if (!InteractRun::admissionCurrent(run->admissionDeadline, std::chrono::steady_clock::now())) {
                dropLocked("deadline");
                return;
            }
            if (!boundLocked()) {
                dropLocked("invalidated");
                return;
            }
            if (watchKind == WatchKind::Admission && watchRequestId == argRequestId) {
                clearWatchLocked();
            }
            const auto expires = InteractRun::expiresAt(argAdmission.expiresAt);
            const auto wall = std::chrono::system_clock::now();
            const auto steady = std::chrono::steady_clock::now();
            const int stepCount = std::max(1, static_cast<int>(argAdmission.steps.size()));
            const auto receiptAt = expires ? InteractRun::receiptDeadline(*expires, wall, steady, stepCount, std::nullopt) : std::nullopt;
            const auto cutoff = expires ? InteractRun::executionCutoff(*expires, wall, steady, stepCount, std::nullopt) : std::nullopt;
            if (!receiptAt || !cutoff) {
                dropLocked("deadline");
                return;
            }
            run->runId = argAdmission.runId;
            run->expiresAt = argAdmission.expiresAt;
            run->receiptDeadline = *receiptAt;
            run->executionCutoff = *cutoff;
            latest.runId = run->runId;
            latest.stage = "running";
            latest.failureNarration = argAdmission.failureNarration;
            spdlog::info("interact_plan_admitted request_id={} run_id={} status={} steps={}", Log::shown(argRequestId), Log::shown(run->runId),
                argAdmission.status, argAdmission.steps.size());
            if (argAdmission.steps.empty()) {
                auto receipt = InteractRun::emptyPlanReceipt(run->binding, run->runId);
                if (!receipt) {
                    dropLocked("receipt");
                    return;
                }
                run->emptyPlan = true;
                run->receiptBody = std::move(*receipt);
                run->receiptSealed = true;
                run->restoreInFlight = false;
                run->reference = {};
                armWatchLocked(WatchKind::Receipt, run->gate, run->binding.requestId, receiptWake(run->receiptDeadline));
                latest.phase = "running";
                latest.receiptAccepted = false;
                review = true;
            } else {
                run->sequence = InteractRun::Sequence(std::move(argAdmission.steps));
                if (run->sequence->steps().empty() || !run->sequence->cap(*cutoff)) {
                    dropLocked("plan");
                    return;
                }
            }
        }
        if (review) {
            finishSealed();
            return;
        }
        scheduleNext(argGate, argRequestId);
    }

    void InteractCompositions::runPlannedStep(std::uint64_t argGate, const std::string& argRequestId, const InteractRun::Sequence::Next& argDecision,
        std::chrono::steady_clock::time_point argNow, InteractExecutors::Request argRequest) {
        // The context is copied for this call. The executor resolves the captured handle again and never substitutes.
        InteractPlanContext context;
        std::optional<std::chrono::steady_clock::time_point> cutoff;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || run->binding.requestId != argRequestId || !run->sequence || run->receiptSealed) {
                return;
            }
            context = run->context;
            cutoff = run->executionCutoff;
        }
        argRequest.context = &context;
        if (argRequest.step.plugin) {
            runPluginStep(argGate, argRequestId, argDecision, argNow, argRequest, cutoff);
            return;
        }
        const auto started = InteractExecutors::start(argRequest);
        spdlog::info("interact_step_started request_id={} index={} effect={} pending={}", Log::shown(argRequestId), argDecision.index,
            argRequest.step.effect, !started.done.has_value());
        if (started.done) {
            recordStep(argGate, argRequestId, argDecision, argNow, *started.done);
            return;
        }
        std::lock_guard lock(stateMutex);
        if (!run || !active || run->binding.requestId != argRequestId || !run->sequence || run->receiptSealed) {
            return;
        }
        State::PendingStep pendingStep;
        pendingStep.request = std::move(argRequest);
        pendingStep.request.context = nullptr;
        pendingStep.pending = started.pending;
        pendingStep.decision = argDecision;
        pendingStep.decidedAt = argNow;
        pendingStep.readAt = std::chrono::steady_clock::now() + started.wait;
        pendingStep.gate = argGate;
        run->pendingStep = std::move(pendingStep);
        armWatchLocked(WatchKind::Effect, run->gate, argRequestId, run->pendingStep->readAt);
    }

    void InteractCompositions::runPluginStep(std::uint64_t argGate, const std::string& argRequestId, const InteractRun::Sequence::Next& argDecision,
        std::chrono::steady_clock::time_point argNow, const InteractExecutors::Request& argRequest,
        std::optional<std::chrono::steady_clock::time_point> argCutoff) {
        // A plugin action runs through the registry's own dispatch, owner checks and 15 second close. It is dispatched
        // once; its completion comes back through onPluginStep. A refusal before dispatch is recorded here.
        auto refusedNow = [&](const char* argReason) {
            InteractExecutors::Result result;
            result.outcome = InteractRun::Outcome::Refused;
            result.reason = argReason;
            result.source = InteractRun::SOURCE_NATIVE;
            recordStep(argGate, argRequestId, argDecision, argNow, result);
        };
        if (argRequest.step.rejected) {
            refusedNow(argRequest.step.rejected);
            return;
        }
        auto* target = InteractExecutors::resolve(argRequest.target, argRequest.formId, argRequest.targetBit);
        if (!target || target->IsDeleted() || argRequest.targetBit == InteractRun::TARGET_SELF) {
            refusedNow(InteractRun::REASON_TARGET_CHANGED);
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        const float distance = player ? player->GetPosition().GetDistance(target->GetPosition()) : -1.0f;
        if (!std::isfinite(distance) || distance < 0.0f || distance > InteractExecutors::reach(argRequest.context ? argRequest.context->maxRange : 0)) {
            refusedNow(InteractRun::REASON_OUT_OF_REACH);
            return;
        }
        auto* actor = target->As<RE::Actor>();
        if (argRequest.step.alive && (!actor || actor->IsDead())) {
            refusedNow(InteractRun::REASON_TARGET_DEAD);
            return;
        }
        RE::TESForm* itemBase = nullptr;
        if (argRequest.context && argRequest.context->item) {
            itemBase = RE::TESForm::LookupByID(argRequest.context->item->base);
        }
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || run->binding.requestId != argRequestId || !run->sequence || run->receiptSealed) {
                return;
            }
            State::PluginStep pluginStep;
            pluginStep.decision = argDecision;
            pluginStep.decidedAt = argNow;
            pluginStep.gate = argGate;
            run->pluginStep = pluginStep;
        }
        const auto cutoff = argCutoff.value_or(std::chrono::steady_clock::now() + std::chrono::seconds(InteractActions::DEADLINE_SECONDS));
        const auto begun = InteractActions::get().beginPlanStep(argRequest.step.effect, target, itemBase, static_cast<float>(argRequest.step.value),
            static_cast<std::uint64_t>(argRequest.step.pluginRev), argRequestId, argDecision.index, cutoff);
        spdlog::info("interact_plugin_step request_id={} index={} action={} code={}", Log::shown(argRequestId), argDecision.index,
            argRequest.step.effect, static_cast<int>(begun.code));
        if (!begun.requestId.empty()) {
            // Dispatched, or closed natively after the attempt opened: either way one completion is on its way.
            return;
        }
        {
            std::lock_guard lock(stateMutex);
            if (run && run->binding.requestId == argRequestId) {
                run->pluginStep.reset();
            }
        }
        using Code = InteractActions::BeginResult::Code;
        switch (begun.code) {
            case Code::TARGET_INELIGIBLE:
                refusedNow(InteractRun::REASON_WRONG_TARGET);
                break;
            case Code::ITEM_MISMATCH:
                refusedNow(InteractRun::REASON_NO_ITEM);
                break;
            case Code::VALUE_REJECTED:
                refusedNow(InteractRun::REASON_OUT_OF_BOUNDS);
                break;
            case Code::UNKNOWN_ACTION:
                // Unregistered, or registered again at another revision since the plan was made.
                refusedNow(InteractRun::REASON_REGISTRATION_CHANGED);
                break;
            default: {
                // The handler form cannot be reached, or the registry was busy: nothing was dispatched.
                InteractExecutors::Result result;
                result.outcome = InteractRun::Outcome::Failed;
                result.reason = InteractRun::REASON_HANDLER_UNAVAILABLE;
                result.source = InteractRun::SOURCE_NATIVE;
                recordStep(argGate, argRequestId, argDecision, argNow, result);
                break;
            }
        }
    }

    void InteractCompositions::onPluginStep(const std::string& argRequestId, std::int32_t argStep, const std::string& argOutcome, bool argNative,
        bool argTimedOut, const std::string& argDetail) {
        // Only the step this run dispatched, once. A late completion after the run moved on changes nothing.
        std::optional<State::PluginStep> pluginStep;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !run->planned || run->binding.requestId != argRequestId || !run->pluginStep || run->pluginStep->decision.index != argStep ||
                run->claimed != argStep) {
                spdlog::info("interact_plugin_step_ignored request_id={} step={}", Log::shown(argRequestId), argStep);
                return;
            }
            pluginStep = run->pluginStep;
            run->pluginStep.reset();
        }
        const auto mapped = InteractRun::pluginStepResult(argOutcome, argNative, argTimedOut);
        InteractExecutors::Result result;
        result.outcome = mapped.outcome;
        result.reason = mapped.reason;
        result.source = mapped.source;
        spdlog::info("interact_plugin_step_done request_id={} step={} outcome={} source={} detail_bytes={}", Log::shown(argRequestId), argStep,
            argOutcome, mapped.source, argDetail.size());
        recordStep(pluginStep->gate, argRequestId, pluginStep->decision, pluginStep->decidedAt, result);
    }

    void InteractCompositions::onEffectSettle(const std::string& argRequestId) {
        // The reading only. The effect started once already and is not started again.
        std::optional<State::PendingStep> pending;
        InteractPlanContext context;
        {
            std::lock_guard lock(stateMutex);
            if (!run || run->binding.requestId != argRequestId || !run->pendingStep) {
                return;
            }
            pending = std::move(run->pendingStep);
            run->pendingStep.reset();
            context = run->context;
        }
        pending->request.context = &context;
        const auto result = InteractExecutors::finish(pending->request, pending->pending);
        recordStep(pending->gate, argRequestId, pending->decision, pending->decidedAt, result);
    }

    void InteractCompositions::recordStep(std::uint64_t argGate, const std::string& argRequestId, const InteractRun::Sequence::Next& argDecision,
        std::chrono::steady_clock::time_point argNow, const InteractExecutors::Result& argResult) {
        // The same settle, interrupt and seal rules as a composition restore, plus one assault alarm per run.
        bool reviewAfter = false;
        bool post = false;
        bool schedule = false;
        bool alarm = false;
        RE::ObjectRefHandle reference;
        RE::FormID formId = 0;
        std::uint8_t targetBit = 0;
        std::optional<InteractRun::Record> notice;
        double noticeValue = 0.0;
        std::string noticeTarget;
        std::string noticeItem;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || run->binding.requestId != argRequestId || !run->sequence) {
                return;
            }
            run->restoreInFlight = false;
            if (run->receiptSealed) {
                return;
            }
            if (!loadStillLocked()) {
                dropLocked("invalidated");
                return;
            }
            if (!run->sequence->settle(argNow, argDecision, argResult.outcome, argResult.reason, argResult.observed, argResult.source)) {
                dropLocked("sequence");
                return;
            }
            rememberLocked();
            const auto& records = run->sequence->records();
            if (!records.empty()) {
                notice = records.back();
                noticeValue = run->sequence->steps()[records.size() - 1].value;
                noticeTarget = run->targetName;
                noticeItem = run->itemName;
            }
            const bool appliedNow = !records.empty() && records.back().outcome == InteractRun::Outcome::Applied;
            if (appliedNow && argResult.hostile && !run->alarmSent) {
                run->alarmSent = true;
                alarm = true;
                reference = run->reference;
                formId = run->binding.targetFormId;
                targetBit = run->targetBit;
            }
            const auto connection = ServerHandshake::get().interactRunsGeneration();
            const bool interrupted = run->sealAfterRestore || runGate.load() != argGate || !connection || *connection != run->binding.connection;
            if (interrupted) {
                if ((!run->sequence->complete() && !run->sequence->interrupt(argNow)) || !sealLocked()) {
                    dropLocked("interrupt");
                    return;
                }
                spdlog::info("interact_receipt_held request_id={} reason=interrupted", Log::shown(argRequestId));
                reviewAfter = true;
            } else if (run->sequence->complete()) {
                post = true;
            } else {
                schedule = true;
            }
        }
        spdlog::info("interact_step_recorded request_id={} index={} outcome={} reason={}", Log::shown(argRequestId), argDecision.index,
            InteractRun::outcomeWire(argResult.outcome), argResult.reason ? argResult.reason : "");
        if (notice) {
            noticeStep(*notice, noticeValue, noticeTarget, noticeItem);
        }
        if (alarm) {
            auto* target = InteractExecutors::resolve(reference, formId, targetBit);
            auto* victim = target ? target->As<RE::Actor>() : nullptr;
            {
                std::lock_guard lock(stateMutex);
                if (run && run->binding.requestId == argRequestId) {
                    std::erase_if(owedAlarms, [](const auto& argEntry) { return !LoadEpoch::matches(argEntry.second); });
                    owedAlarms.insert_or_assign(argRequestId, run->session);
                }
            }
            const bool raised = InteractExecutors::raiseAlarm(victim, argRequestId + ":alarm");
            if (!raised) {
                std::lock_guard lock(stateMutex);
                owedAlarms.erase(argRequestId);
            }
            spdlog::info("interact_assault_alarm request_id={} raised={}", Log::shown(argRequestId), raised);
        }
        if (reviewAfter) {
            finishSealed();
            return;
        }
        if (post) {
            postReceipt(argGate, argRequestId);
        } else if (schedule) {
            scheduleNext(argGate, argRequestId);
        }
    }

    void InteractCompositions::cancel(const std::string& argRequestId, const char* argReason) {
        // Only a free-text run is cancelled here. A composition keeps running after its chooser closes.
        bool review = false;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !active || !run->planned || run->binding.requestId != argRequestId || run->receiptSealed) {
                return;
            }
            if (!run->sequence || (run->sequence->records().empty() && !run->restoreInFlight)) {
                // Nothing ran. The server's run expires on its own.
                dropLocked(argReason);
                return;
            }
            if (run->restoreInFlight) {
                // The step in flight is recorded first, then the rest are closed as interrupted.
                run->sealAfterRestore = true;
                spdlog::info("interact_plan_cancelled request_id={} reason={} after=in_flight", Log::shown(argRequestId), argReason);
                return;
            }
            if (!closePartialLocked(std::chrono::steady_clock::now())) {
                dropLocked("interrupt");
                return;
            }
            spdlog::info("interact_plan_cancelled request_id={} reason={}", Log::shown(argRequestId), argReason);
            review = true;
        }
        if (review) {
            finishSealed();
        }
    }

    void InteractCompositions::onPlayerCellChanged() {
        // A plan was made for the place it was asked in. A sealed receipt is still posted. A held reaction is dropped.
        cancelReactions("cell_change");
        std::string requestId;
        {
            std::lock_guard lock(stateMutex);
            if (!run || !run->planned || run->receiptSealed) {
                return;
            }
            requestId = run->binding.requestId;
        }
        cancel(requestId, "cell_change");
    }

    bool InteractCompositions::effectTokenLive(const std::string& argToken) const {
        // requestId:index for a step in flight, requestId:alarm for the open run of this load.
        const auto colon = argToken.rfind(':');
        if (colon == std::string::npos || colon == 0) {
            return false;
        }
        const auto requestId = argToken.substr(0, colon);
        const auto part = std::string_view(argToken).substr(colon + 1);
        std::lock_guard lock(stateMutex);
        if (part == "alarm") {
            // Claimed once, even after the run settled, but only in the load that raised it.
            const auto owed = owedAlarms.find(requestId);
            if (owed == owedAlarms.end()) {
                return false;
            }
            const bool sameLoad = LoadEpoch::matches(owed->second);
            owedAlarms.erase(owed);
            return sameLoad;
        }
        if (!run || !run->planned || run->binding.requestId != requestId || !loadStillLocked()) {
            return false;
        }
        int index = -1;
        const auto parsed = std::from_chars(part.data(), part.data() + part.size(), index);
        if (parsed.ec != std::errc() || parsed.ptr != part.data() + part.size()) {
            return false;
        }
        return run->restoreInFlight && !run->receiptSealed && run->claimed == index;
    }

    void InteractCompositions::rememberDelivery(Delivery argDelivery) {
        // A duplicate receipt answer for the same run keeps the first record and its claims.
        std::function<void()> dropped;
        {
            std::lock_guard lock(deliveryMutex);
            for (const auto& known : deliveries) {
                if (known.runId == argDelivery.runId) {
                    return;
                }
            }
            if (deliveries.size() >= MAX_DELIVERIES) {
                if (deliveries.front().gate.cancel() == InteractRun::ReactionGate::Action::Drop) {
                    dropped = std::move(deliveries.front().heldDrop);
                }
                deliveries.erase(deliveries.begin());
            }
            deliveries.push_back(std::move(argDelivery));
        }
        if (dropped) {
            dropped();
        }
    }

    bool InteractCompositions::claimNarration(const std::string& argRunId, std::uint64_t argEpoch, const std::string& argSessionId,
        std::int64_t argMessageId) {
        // The message can arrive before the receipt answer is read, so a sealed run of this load counts as well.
        if (argRunId.empty() || !Uuid::isValid(argRunId)) {
            return false;
        }
        std::optional<Delivery> sealed;
        {
            std::lock_guard lock(stateMutex);
            if (run && run->planned && run->receiptSealed && run->runId == argRunId && run->session.localEpoch == argEpoch &&
                run->session.sessionId == argSessionId) {
                Delivery entry;
                entry.runId = run->runId;
                entry.epoch = run->session.localEpoch;
                entry.sessionId = run->session.sessionId;
                entry.targetRid = run->binding.targetRid;
                entry.reactionQueued = true;
                entry.gate.receipted(true, true, std::chrono::steady_clock::now());
                sealed = std::move(entry);
            }
        }
        if (sealed) {
            rememberDelivery(std::move(*sealed));
        }
        std::lock_guard lock(deliveryMutex);
        for (auto& known : deliveries) {
            if (known.runId != argRunId || known.epoch != argEpoch || known.sessionId != argSessionId || known.narrationClaimed) {
                continue;
            }
            known.narrationClaimed = true;
            known.narrationMessage = argMessageId;
            known.gate.narrationClaimed(argMessageId, std::chrono::steady_clock::now());
            return true;
        }
        return false;
    }

    bool InteractCompositions::claimReaction(const std::string& argRunId, const std::string& argSpeakerRid, std::uint64_t argEpoch,
        const std::string& argSessionId, std::int64_t argAfterMessageId) {
        // Only the run's own target, once, after this load's narration of the same run when one was delivered.
        if (argRunId.empty() || !Uuid::isValid(argRunId)) {
            return false;
        }
        std::lock_guard lock(deliveryMutex);
        for (auto& known : deliveries) {
            if (known.runId != argRunId || known.epoch != argEpoch || known.sessionId != argSessionId) {
                continue;
            }
            if (known.reactionClaimed || !known.reactionQueued || known.targetRid != argSpeakerRid) {
                return false;
            }
            // A reaction may arrive before its narration message; holdReaction keeps it until that narration ends.
            if (argAfterMessageId != 0 && known.narrationClaimed && known.narrationMessage != argAfterMessageId) {
                return false;
            }
            known.reactionClaimed = true;
            return true;
        }
        return false;
    }

    void InteractCompositions::holdReaction(const std::string& argRunId, std::uint64_t argEpoch, const std::string& argSessionId,
        std::int64_t argAfterMessageId, std::function<void()> argPlay, std::function<void()> argDrop) {
        // The closures run with the lock released, so a speaker callback can come back here.
        InteractRun::ReactionGate::Action action = InteractRun::ReactionGate::Action::Drop;
        {
            std::lock_guard lock(deliveryMutex);
            for (auto& known : deliveries) {
                if (known.runId != argRunId || known.epoch != argEpoch || known.sessionId != argSessionId) {
                    continue;
                }
                action = known.gate.reactionArrived(argAfterMessageId, std::chrono::steady_clock::now());
                if (action == InteractRun::ReactionGate::Action::Hold) {
                    known.heldPlay = std::move(argPlay);
                    known.heldDrop = std::move(argDrop);
                    holdCv.notify_all();
                }
                break;
            }
        }
        spdlog::info("interact_reaction_gate run_id={} after={} action={}", Log::shown(argRunId), argAfterMessageId, static_cast<int>(action));
        if (action == InteractRun::ReactionGate::Action::Play && argPlay) {
            argPlay();
        } else if (action == InteractRun::ReactionGate::Action::Drop && argDrop) {
            argDrop();
        }
    }

    void InteractCompositions::onNarrationEnded(const std::string& argRunId, std::uint64_t argEpoch, const std::string& argSessionId,
        std::int64_t argMessageId) {
        std::function<void()> play;
        {
            std::lock_guard lock(deliveryMutex);
            for (auto& known : deliveries) {
                if (known.runId != argRunId || known.epoch != argEpoch || known.sessionId != argSessionId) {
                    continue;
                }
                if (known.gate.narrationEnded(argMessageId, std::chrono::steady_clock::now()) == InteractRun::ReactionGate::Action::Play) {
                    play = std::move(known.heldPlay);
                    known.heldPlay = nullptr;
                    known.heldDrop = nullptr;
                }
                break;
            }
        }
        spdlog::info("interact_narration_ended run_id={} message_id={} release={}", Log::shown(argRunId), argMessageId, static_cast<bool>(play));
        if (play) {
            play();
        }
    }

    void InteractCompositions::cancelReactions(const char* argReason) {
        std::vector<std::function<void()>> drops;
        {
            std::lock_guard lock(deliveryMutex);
            for (auto& known : deliveries) {
                if (known.gate.cancel() == InteractRun::ReactionGate::Action::Drop && known.heldDrop) {
                    drops.push_back(std::move(known.heldDrop));
                }
                known.heldPlay = nullptr;
                known.heldDrop = nullptr;
            }
            holdCv.notify_all();
        }
        if (!drops.empty()) {
            spdlog::info("interact_reaction_cancelled reason={} held={}", argReason, drops.size());
        }
        for (auto& drop : drops) {
            drop();
        }
    }

    void InteractCompositions::runHoldTimer(std::stop_token argStop) {
        // Sleeps until the earliest held reaction's idle expiry, then drops the expired ones with the lock released.
        std::unique_lock lock(deliveryMutex);
        while (!argStop.stop_requested()) {
            std::optional<std::chrono::steady_clock::time_point> earliest;
            for (const auto& known : deliveries) {
                const auto deadline = known.gate.deadline();
                if (deadline && (!earliest || *deadline < *earliest)) {
                    earliest = deadline;
                }
            }
            if (!earliest) {
                holdCv.wait(lock, argStop, [&]() {
                    return argStop.stop_requested() ||
                        std::any_of(deliveries.begin(), deliveries.end(), [](const Delivery& argKnown) { return argKnown.gate.holding(); });
                });
                continue;
            }
            const auto wake = *earliest;
            holdCv.wait_until(lock, argStop, wake, [&]() { return argStop.stop_requested(); });
            if (argStop.stop_requested()) {
                break;
            }
            std::vector<std::function<void()>> drops;
            const auto now = std::chrono::steady_clock::now();
            for (auto& known : deliveries) {
                if (known.gate.expire(now) == InteractRun::ReactionGate::Action::Drop) {
                    spdlog::info("interact_reaction_expired run_id={}", Log::shown(known.runId));
                    if (known.heldDrop) {
                        drops.push_back(std::move(known.heldDrop));
                    }
                    known.heldPlay = nullptr;
                    known.heldDrop = nullptr;
                }
            }
            if (!drops.empty()) {
                lock.unlock();
                for (auto& drop : drops) {
                    drop();
                }
                lock.lock();
            }
        }
    }

    void InteractCompositions::noticeStep(const InteractRun::Record& argRecord, double argValue, const std::string& argTarget, const std::string& argItem) {
        // One HUD line per recorded step, as old CHIM showed them.
        const auto text = InteractRun::stepNotice(argRecord, argValue, argTarget, argItem);
        RE::SendHUDMessage::ShowHUDMessage(text.c_str(), nullptr, false);
    }
}
