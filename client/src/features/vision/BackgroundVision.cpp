// Background frames for stored looks: when to take one, what it is of, and what the server said.
#include "features/vision/BackgroundVision.h"
#include "ui/UiHost.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "features/context/ContextEvents.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "features/vision/InterfaceHide.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/UseSoulGaze.h"
#include "net/ApiClient.h"
#include "skyrim/ActorsInView.h"

// The PrismaUI header needs the wide Windows API, as in the CHIM views. NOMINMAX keeps std::max usable.
#ifndef UNICODE
#define UNICODE
#endif
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <algorithm>
#include <cmath>
#include <thread>

namespace chim {
    namespace {
        // Milliseconds on the steady clock, a plain number an atomic can hold.
        std::int64_t steadyMs() {
            return std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now().time_since_epoch()).count();
        }

        // Reads a whole number the server sent, kept within [argMin, argMax]; argMin when it is missing.
        std::int64_t boundedNumber(const nlohmann::json& argBody, const char* argKey, std::int64_t argMin, std::int64_t argMax) {
            const auto found = argBody.find(argKey);
            if (found == argBody.end() || !found->is_number_integer()) {
                return argMin;
            }
            return std::clamp(found->get<std::int64_t>(), argMin, argMax);
        }
    }

    BackgroundVision& BackgroundVision::get() {
        // Created on first use and never destroyed, as its worker runs for the whole process.
        static auto* instance = new BackgroundVision();
        return *instance;
    }

    void BackgroundVision::start() {
        // Off by default: without the ini switch no worker exists, so nothing can ever be captured.
        if (!Config::get().visionBackground || REL::Module::IsVR()) {
            return;
        }
        spdlog::info("background_vision_enabled check_seconds={}", CHECK_INTERVAL.count());
        // Kept before the worker starts, so every later check sees it. Without PrismaUI no window of
        // any plugin can hold the focus, so a missing interface only skips that one test.
        prisma = UiHost::request();
        // The worker never touches the game: it only queues the check. It runs for the whole process
        // (detached), as SKSE never unloads plugins and joining during DLL unload is unsafe.
        try {
            std::thread([this]() {
                while (true) {
                    std::this_thread::sleep_for(CHECK_INTERVAL);
                    const auto* tasks = SKSE::GetTaskInterface();
                    if (!tasks || checkQueued.exchange(true)) {
                        continue;
                    }
                    GameTask::add(tasks, [this]() {
                        check();
                        checkQueued = false;
                    });
                }
            }).detach();
        } catch (const std::system_error&) {
            spdlog::warn("background_vision_failed reason=thread_start");
        }
    }

    void BackgroundVision::cancel() {
        // The copy is taken under the lock and stopped outside it, as the stop may close a socket.
        std::stop_source request{std::nostopstate};
        {
            std::lock_guard lock(stopMutex);
            request = stop;
        }
        request.request_stop();
    }

    void BackgroundVision::onMenuOpened() {
        // Any menu, even one that does not pause the game, may be drawn into the frame being taken,
        // so a capture or upload in flight is dropped whenever a menu opens. Some menus open on a UI
        // thread: busy and the stop source are read together under the lock that startCapture sets
        // them under, so the stop always reaches the request that is running, never an older one.
        // The count goes up first, even when nothing runs: a check that read the scene as quiet before
        // this menu opened then gives up in startCapture, and a frame already taken is not sent.
        menuOpenings.fetch_add(1);
        std::stop_source request{std::nostopstate};
        {
            std::lock_guard lock(stopMutex);
            if (!busy.load()) {
                return;
            }
            request = stop;
        }
        request.request_stop();
    }

    void BackgroundVision::onPlayerCellChanged() {
        // Only the time is kept; the next check waits CELL_SETTLE_TIME from it.
        cellChangedAtMs.store(steadyMs());
    }

    void BackgroundVision::onPlayerLocationChanged(RE::FormID argLocation) {
        // The time is stored first, so a check that sees the new place also sees its arrival time.
        arrivedAtMs.store(steadyMs());
        arrivalLocation.store(argLocation);
    }

    void BackgroundVision::onPartnerEquipmentChanged(RE::FormID argPartner, std::uint64_t argReadyEpoch, std::int64_t argObservedTm) {
        // Off with the ini switch, like every other part of background vision. The report carries the
        // session of the exchange's own load, which the server checks against the load it recorded;
        // nothing is sent once that load is no longer ready, and a load after queueing withdraws it.
        if (!Config::get().visionBackground || REL::Module::IsVR() || argPartner == 0) {
            return;
        }
        const auto origin = LoadEpoch::sessionOf(argReadyEpoch);
        if (!origin || origin->playthroughId.empty()) {
            spdlog::info("background_vision_equipment_skipped reason=stale_load");
            return;
        }
        const auto     rid = ReferenceResolver::toRid(argPartner);
        nlohmann::json body = {{"type", "vision.equipment"}, {"playthrough_id", origin->playthroughId}, {"session_id", origin->sessionId},
            {"subject_rid", rid}, {"observed_tm", argObservedTm}};
        // The answer is only logged; the server keeps what it needs and the capture loop is unchanged.
        const auto onAnswer = [rid](const ApiResponse& argResponse) {
            if (argResponse.withdrawn) {
                return;
            }
            std::string outcome;
            if (argResponse.status == 200 && argResponse.body.is_object()) {
                const auto found = argResponse.body.find("outcome");
                outcome = found != argResponse.body.end() && found->is_string() ? found->get<std::string>() : std::string();
            }
            spdlog::info("background_vision_equipment rid={} status={} outcome={}", rid, argResponse.status, outcome);
        };
        if (!ApiClient::get().post("/api/v1/vision/equipment", std::move(body), onAnswer, argReadyEpoch)) {
            spdlog::warn("background_vision_equipment_skipped rid={} reason=not_queued", rid);
        }
    }

    void BackgroundVision::check() {
        // Nothing runs before a game is ready; a new load or new game starts the session's state afresh.
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            return;
        }
        if (*current != session) {
            adoptSession(*current);
        }
        const auto now = Clock::now();
        if (!policyPending && now - policyAskedAt >= POLICY_MAX_AGE) {
            requestPolicy();
        }
        trackStillness(now);
        // Read before the scene is judged quiet: a menu that opens from here on, on any thread, stops
        // this check's capture before it starts or before its frame is sent.
        const auto menusSeen = menuOpenings.load();
        // An arrival counts only while the player is still at that place and it is not done this session.
        const auto  arrival = arrivalLocation.load();
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* location = player ? player->GetCurrentLocation() : nullptr;
        const bool  arriving = arrival != 0 && location && location->GetFormID() == arrival && !settledLocations.contains(arrival);
        if (arrival != 0 && !arriving) {
            auto expected = arrival;
            arrivalLocation.compare_exchange_strong(expected, 0);
        }
        // An arrival skips the interval between frames, as the server does for a place without a look, but
        // still waits as long as the last answer asked.
        const auto allowedAt = arriving ? retryAt : nextAllowedAt;
        if (!policy.enabled || busy.load() || Soulgaze::get().isBusy() || UseSoulGaze::get().isBusy() || now < allowedAt ||
            !sceneIsQuiet(now, arriving)) {
            return;
        }

        // The server enforces the same limits; counting here only avoids taking frames it would refuse.
        while (!countedAt.empty() && now - countedAt.front() >= std::chrono::hours(1)) {
            countedAt.pop_front();
        }
        if (countedAt.size() >= policy.callsPerHour || countedThisSession >= policy.subjectsPerSession) {
            return;
        }
        auto subject = chooseSubject(arriving);
        if (subject.formId != 0) {
            startCapture(session, std::move(subject), menusSeen);
        }
    }

    void BackgroundVision::adoptSession(const LoadSession& argSession) {
        // The policy is asked again for every session, and every subject may be described again.
        // A request of the previous game is stopped; its late result is dropped by the session check.
        cancel();
        session = argSession;
        policy = Policy{};
        policyPending = false;
        policyAskedAt = {};
        nextAllowedAt = {};
        retryAt = {};
        stillSince = Clock::now();
        countedThisSession = 0;
        settledNpcs.clear();
        settledLocations.clear();
    }

    void BackgroundVision::requestPolicy() {
        policyAskedAt = Clock::now();
        // The answer comes on the API worker and is carried to the game thread, which owns the policy.
        const auto origin = session;
        policyPending = ApiClient::get().get("/api/v1/vision/policy", [this, origin](const ApiResponse& argResponse) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [this, origin, response = argResponse]() {
                if (origin == session) {
                    policyPending = false;
                    applyPolicy(response);
                }
            });
        }, origin.localEpoch);
    }

    void BackgroundVision::applyPolicy(const ApiResponse& argResponse) {
        // Anything but a clear "enabled" switches off: an older server answers 404 and has no policy.
        Policy answer;
        if (argResponse.status == 200 && argResponse.body.is_object() && argResponse.body.value("type", std::string{}) == "vision.policy") {
            const auto enabled = argResponse.body.find("enabled");
            answer.enabled = enabled != argResponse.body.end() && enabled->is_boolean() && enabled->get<bool>();
            answer.interval = std::chrono::seconds(boundedNumber(argResponse.body, "interval_seconds", 30, 3600));
            answer.callsPerHour = static_cast<std::size_t>(boundedNumber(argResponse.body, "calls_per_hour", 0, 60));
            answer.subjectsPerSession = static_cast<std::size_t>(boundedNumber(argResponse.body, "subjects_per_session", 0, 500));
        }
        if (answer.enabled != policy.enabled) {
            spdlog::info("background_vision_policy enabled={} status={}", answer.enabled, argResponse.status);
        }
        policy = answer;
    }

    void BackgroundVision::trackStillness(Clock::time_point argNow) {
        // Called every CHECK_INTERVAL; any move or turn of the player or of the camera since the last call
        // restarts the idle time. The camera is read too, because in third person it orbits on its own.
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* camera = RE::PlayerCamera::GetSingleton();
        const auto* cameraRoot = camera ? camera->cameraRoot.get() : nullptr;
        if (!player || !cameraRoot) {
            stillSince = argNow;
            return;
        }
        const auto position = player->GetPosition();
        const auto heading = player->GetAngleZ();
        const auto pitch = player->GetAngleX();
        const auto cameraPosition = cameraRoot->world.translate;
        const auto cameraRotation = cameraRoot->world.rotate;
        // A small amount is allowed: breathing, physics and head bob move the player and camera slightly.
        bool moved = position.GetDistance(lastPosition) > 8.0f || std::fabs(heading - lastHeading) > 0.01f || std::fabs(pitch - lastPitch) > 0.01f ||
                     cameraPosition.GetDistance(lastCameraPosition) > 8.0f;
        for (int row = 0; row < 3 && !moved; ++row) {
            for (int column = 0; column < 3 && !moved; ++column) {
                moved = std::fabs(cameraRotation.entry[row][column] - lastCameraRotation.entry[row][column]) > 0.01f;
            }
        }
        if (moved) {
            stillSince = argNow;
        }
        lastPosition = position;
        lastHeading = heading;
        lastPitch = pitch;
        lastCameraPosition = cameraPosition;
        lastCameraRotation = cameraRotation;
    }

    bool BackgroundVision::sceneIsQuiet(Clock::time_point argNow, bool argArrival) const {
        // Soulgaze's check covers CHIM's own windows, item and dialogue menus, the console, loading and pause.
        // A focused PrismaUI view of any plugin counts too, as the CHIM windows' own gates count it: such
        // a window may not pause the game, and it would be in the frame.
        auto*       ui = RE::UI::GetSingleton();
        const auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ui || !player || !player->GetParentCell() || Soulgaze::inputBlocked() || ui->IsMenuOpen(RE::MainMenu::MENU_NAME) ||
            ui->IsMenuOpen(RE::MessageBoxMenu::MENU_NAME) || ui->IsApplicationMenuOpen() || ui->IsModalMenuOpen() || player->IsInCombat()) {
            return false;
        }
        if (prisma && static_cast<PRISMA_UI_API::IVPrismaUI1*>(prisma)->HasAnyActiveFocus()) {
            return false;
        }
        // The Fader Menu stays open for the whole game, so it says nothing about a fade. Scripted fades,
        // cutscenes and teleports take the player's movement or looking controls away, or freeze time.
        const auto* controls = RE::ControlMap::GetSingleton();
        const auto* main = RE::Main::GetSingleton();
        const auto* camera = RE::PlayerCamera::GetSingleton();
        if (!controls || !controls->IsMovementControlsEnabled() || !controls->IsLookingControlsEnabled() || !main || main->GetRuntimeData().freezeTime ||
            !camera || camera->IsInFreeCameraMode()) {
            return false;
        }
        const auto sinceCellChange = std::chrono::milliseconds(steadyMs() - cellChangedAtMs.load());
        if (argArrival) {
            const auto sinceArrival = std::chrono::milliseconds(steadyMs() - arrivedAtMs.load());
            return sinceCellChange >= ARRIVAL_SETTLE_TIME && sinceArrival >= ARRIVAL_SETTLE_TIME;
        }
        return sinceCellChange >= CELL_SETTLE_TIME && argNow - stillSince >= IDLE_TIME;
    }

    BackgroundVision::Subject BackgroundVision::chooseSubject(bool argPlaceFirst) const {
        // An NPC close by is preferred over the place, so a companion's look is learnt first, except
        // right after an arrival, when the new place comes first.
        Subject subject;
        // Only NPCs the server manages are listed: it resolves these ids to its own names.
        RE::FormID nearestNew = 0;
        for (const auto& actor : ActorsInView::read(VIEW_DISTANCE, MAX_VISIBLE * 2)) {
            const auto rid = ReferenceResolver::toRid(actor.formId);
            const auto agent = AgentRegistry::get().find(rid);
            if (!agent || agent->state != Agent::State::MANAGED || subject.visibleRids.size() >= MAX_VISIBLE) {
                continue;
            }
            subject.visibleRids.push_back(rid);
            if (nearestNew == 0 && actor.distance <= NPC_SUBJECT_DISTANCE && !settledNpcs.contains(actor.formId)) {
                nearestNew = actor.formId;
            }
        }
        // The place itself, once per session.
        const auto*      player = RE::PlayerCharacter::GetSingleton();
        const auto*      location = player ? player->GetCurrentLocation() : nullptr;
        const RE::FormID place = location && !settledLocations.contains(location->GetFormID()) ? location->GetFormID() : 0;
        if (nearestNew != 0 && (!argPlaceFirst || place == 0)) {
            subject.isNpc = true;
            subject.formId = nearestNew;
            return subject;
        }
        subject.formId = place;
        return subject;
    }

    void BackgroundVision::startCapture(const LoadSession& argSession, Subject argSubject, std::uint64_t argMenusSeen) {
        const auto* window = RE::BSGraphics::Renderer::GetCurrentRenderWindow();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!window || !window->hWnd || !tasks) {
            return;
        }
        // busy and this request's stop source are set together under the lock, so a menu that opens
        // on another thread either finds no capture running or stops this one, never a finished one.
        // A menu opened since the check read the count, before this lock, may be in the scene judged
        // quiet: no capture starts. One opened after the lock finds busy set and stops this capture.
        std::stop_token token;
        {
            std::lock_guard lock(stopMutex);
            if (menuOpenings.load() != argMenusSeen) {
                return;
            }
            if (busy.exchange(true)) {
                return;
            }
            stop = std::stop_source{};
            token = stop.get_token();
        }
        // Freeze only plain values. The worker never dereferences game objects.
        const auto hwnd = reinterpret_cast<std::uintptr_t>(window->hWnd);
        std::string visible;
        for (const auto& rid : argSubject.visibleRids) {
            visible += (visible.empty() ? "" : ",") + rid;
        }
        const ApiClient::Headers headers{
            {"X-Chim-Vision-Mode", "background"},
            {"X-Chim-Playthrough-Id", argSession.playthroughId},
            {"X-Chim-Session-Id", argSession.sessionId},
            {"X-Chim-Subject", argSubject.isNpc ? "npc" : "location"},
            {"X-Chim-Subject-Rid", ReferenceResolver::toRid(argSubject.formId)},
            {"X-Chim-Visible-Rids", visible},
            {"X-Chim-Gamets", std::to_string(SaveState::currentGamets())},
            // Read before the capture starts, on the clock of the equipment reports, so the frame is
            // never taken for newer than it is.
            {"X-Chim-Frame-Tm", std::to_string(ContextEvents::currentGametm())},
        };
        try {
            std::thread([this, session = argSession, subject = std::move(argSubject), headers, hwnd, token, tasks, argMenusSeen] {
                Outcome outcome;
                outcome.wait = std::chrono::duration_cast<std::chrono::seconds>(SHORT_RETRY);
                outcome.result = "not_captured";
                try {
                    // The frame lives only in this block: it is sent once and released, never written to disk.
                    // The menu count is compared once more after the capture, before anything is sent. The
                    // interface is hidden for the capture, as for a Soulgaze key press.
                    const auto image = InterfaceHide::capture(tasks, hwnd, session.localEpoch, token);
                    if (image && !token.stop_requested() && menuOpenings.load() == argMenusSeen && LoadEpoch::matches(session)) {
                        outcome = readAnswer(ApiClient::get().postJpeg("/api/v1/vision/describe", *image, token, headers));
                    }
                } catch (...) {
                    spdlog::warn("background_vision_failed reason=worker");
                }
                if (token.stop_requested() || menuOpenings.load() != argMenusSeen) {
                    outcome = Outcome{.wait = std::chrono::duration_cast<std::chrono::seconds>(SHORT_RETRY), .result = "cancelled"};
                }
                GameTask::add(tasks, [this, session, subject, outcome] {
                    busy.store(false);
                    finish(session, subject, outcome);
                });
            }).detach();
        } catch (const std::system_error&) {
            busy.store(false);
            spdlog::warn("background_vision_failed reason=thread_start");
        }
    }

    BackgroundVision::Outcome BackgroundVision::readAnswer(const ApiResponse& argResponse) {
        // The answer only steers timing and which subjects are done; the text itself never comes back.
        Outcome outcome;
        const auto type = argResponse.body.is_object() ? argResponse.body.value("type", std::string{}) : std::string{};
        if (argResponse.status == 200 && type == "vision.stored") {
            outcome.settled = true;
            outcome.counted = true;
            outcome.result = "stored";
        } else if (argResponse.status == 200 && type == "vision.skipped") {
            const auto reason = argResponse.body.find("reason");
            outcome.result = reason != argResponse.body.end() && reason->is_string() ? reason->get<std::string>() : "skipped";
            // These answers are about the subject itself; the others are limits that pass with time.
            // outdated_answer means the provider ran; outdated_frame was refused before any call.
            outcome.counted = outcome.result == "provider_failed" || outcome.result == "not_visible" || outcome.result == "outdated_answer";
            outcome.settled = outcome.counted || outcome.result == "locked" || outcome.result == "fresh" || outcome.result == "unknown_subject";
            outcome.wait = std::chrono::seconds(boundedNumber(argResponse.body, "retry_after_seconds", 0, 3600));
        } else if (argResponse.status == 429) {
            outcome.wait = std::chrono::duration_cast<std::chrono::seconds>(SHORT_RETRY);
            outcome.result = "busy";
        } else {
            // No answer, a refusal or a server without this feature: wait long before the next frame.
            outcome.wait = std::chrono::duration_cast<std::chrono::seconds>(LONG_RETRY);
            outcome.result = "status_" + std::to_string(argResponse.status);
        }
        return outcome;
    }

    void BackgroundVision::finish(const LoadSession& argSession, const Subject& argSubject, const Outcome& argOutcome) {
        // A frame of an earlier game changes nothing in this one.
        if (argSession != session || !LoadEpoch::matches(argSession)) {
            return;
        }
        const auto now = Clock::now();
        nextAllowedAt = now + std::max(policy.interval, argOutcome.wait);
        retryAt = now + argOutcome.wait;
        if (argOutcome.counted) {
            countedAt.push_back(now);
            ++countedThisSession;
        }
        if (argOutcome.settled) {
            (argSubject.isNpc ? settledNpcs : settledLocations).insert(argSubject.formId);
        }
        // The server was switched off or lost its connector since the policy was read: stop at once, and
        // read the policy again only after POLICY_MAX_AGE.
        if (argOutcome.result == "disabled" || argOutcome.result == "no_connector") {
            policy.enabled = false;
            policyAskedAt = now;
        }
        spdlog::info("background_vision_frame subject={} rid={} in_view={} result={} wait_seconds={}", argSubject.isNpc ? "npc" : "location",
            ReferenceResolver::toRid(argSubject.formId), argSubject.visibleRids.size(), argOutcome.result,
            std::chrono::duration_cast<std::chrono::seconds>(nextAllowedAt - now).count());
    }
}
