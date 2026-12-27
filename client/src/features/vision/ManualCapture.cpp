// Capture a window frame or a rendered NPC portrait pair. See ManualCapture.h.
#include "features/vision/ManualCapture.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/LoadEpoch.h"
#include "features/dialogue/DialogueRequests.h"
#include "net/ApiClient.h"
#include "core/Text.h"
#include "features/context/ContextEvents.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "features/vision/AutoPortraits.h"
#include "features/vision/BackgroundVision.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/UseSoulGaze.h"
#include "features/vision/InterfaceHide.h"
#include "features/vision/WindowCapture.h"
#include "skyrim/ActorsInView.h"
#include "skyrim/Crosshair.h"
#include "skyrim/Phantasm.h"
#include "ui/UiHost.h"

#include <Windows.h>
#include <condition_variable>
#include <mutex>
#include <unordered_set>
#include <thread>
#include <vector>

namespace chim {
    namespace {
        namespace ph = PHANTASM_API;
        constexpr int PORTRAIT_TURN_DEGREES = 15;
        constexpr unsigned FACE_AIM_VERSION = 10100;

        // Resolve after plugin load. A missing or older renderer leaves the desktop path available.
        const ph::Interface1* actorRenderer() {
            const auto* api = Phantasm::api();
            if (!api) {
                return nullptr;
            }
            if (api->pluginVersion < FACE_AIM_VERSION) {
                static std::once_flag warning;
                std::call_once(warning, [] {
                    spdlog::warn("portrait_renderer_too_old required=1.1 fallback={}", REL::Module::IsVR() ? "unavailable" : "window");
                });
                return nullptr;
            }
            if (api->size < offsetof(ph::Interface1, RequestStillHinted) + sizeof(api->RequestStillHinted) ||
                !api->RequestStillHinted || !api->CancelStill) {
                return nullptr;
            }
            return api;
        }

        // One manual request at a time. The callback never holds a pointer into the waiting worker's stack.
        struct ActorShot {
            std::mutex mutex;
            std::condition_variable_any ready;
            std::uint32_t request = 0;
            RE::ActorHandle handle;
            RE::FormID actor = 0;
            RE::FormID itemBase = 0;
            std::string rgba;
            unsigned width = 0;
            unsigned height = 0;
        };
        ActorShot shot;
        // Game thread only. The still result does not say which animation the renderer found.
        std::unordered_set<RE::FormID> reportedPortraitRaces;

        // Game thread. Copy borrowed pixels only for the original live actor and request.
        void receiveStill(const ph::Still* argStill, void*) {
            std::lock_guard lock(shot.mutex);
            if (!argStill || !shot.request || argStill->requestId != shot.request) {
                return;
            }
            const auto actor = shot.handle.get();
            const auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(shot.actor);
            const bool current = shot.itemBase ?
                reference && !reference->IsDeleted() && reference->GetBaseObject() && reference->GetBaseObject()->GetFormID() == shot.itemBase :
                actor && reference == actor.get() && actor->GetFormID() == shot.actor;
            if (argStill->ok && current && !Soulgaze::inputBlocked() &&
                (!REL::Module::IsVR() || (actor && actor->IsPlayerRef()) || Crosshair::target(RE::CrosshairPickData::GetSingleton()).get() == actor.get()) &&
                argStill->rgba && argStill->width && argStill->height && argStill->width <= 768 && argStill->height <= 1024) {
                try {
                    if (const auto* race = actor ? actor->GetRace() : nullptr; race && reportedPortraitRaces.insert(race->GetFormID()).second) {
                        spdlog::info("portrait_pose race={:08X} preferred=standing fallback=current_if_idle_missing", race->GetFormID());
                    }
                    shot.width = argStill->width;
                    shot.height = argStill->height;
                    shot.rgba.assign(reinterpret_cast<const char*>(argStill->rgba), shot.width * shot.height * 4);
                } catch (const std::bad_alloc&) {
                    shot.rgba.clear();
                }
            }
            shot.request = 0;
            shot.ready.notify_one();
        }

        // Ignore isolated translucent pixels. Locate the first substantial row of the silhouette.
        unsigned crownRow(const std::string& argPixels, unsigned argWidth, unsigned argHeight) {
            for (unsigned y = 0; y < argHeight; ++y) {
                unsigned solid = 0;
                for (unsigned x = 0; x < argWidth; ++x) {
                    if (static_cast<unsigned char>(argPixels[(y * argWidth + x) * 4 + 3]) >= 128 &&
                        ++solid > argWidth / 24) {
                        return y;
                    }
                }
            }
            return argHeight;
        }

        // True when the silhouette runs off the left or right edge for over half the frame's height: a long
        // creature head (a horse's) that the face framing cut through.
        bool cutAtSides(const std::string& argPixels, unsigned argWidth, unsigned argHeight) {
            unsigned rows = 0;
            for (unsigned y = 0; y < argHeight; ++y) {
                const auto row = y * argWidth * 4;
                if (static_cast<unsigned char>(argPixels[row + 3]) >= 128 ||
                    static_cast<unsigned char>(argPixels[row + (argWidth - 1) * 4 + 3]) >= 128) {
                    ++rows;
                }
            }
            return rows > argHeight / 2;
        }

        // Both attempts share one deadline. Late callbacks cannot satisfy another request.
        std::optional<std::string> actorStill(const ph::Interface1& argApi, RE::FormID argActor, RE::ActorHandle argHandle,
            std::stop_token argStop, PortraitPixels* argPreview, RE::FormID argItemBase, bool argCreature,
            bool argFullBody, std::chrono::steady_clock::time_point argDeadline) {
            const auto client = Phantasm::client();
            if (!client) {
                return std::nullopt;
            }
            // Portrait plays a standing idle when available and removes speech, expression, blink and gaze
            // from the drawn copy. A positive orbit around the level head points the nose to the viewer's left.
            const auto angle = "aim=face;pitch=0;turn=" + std::to_string(PORTRAIT_TURN_DEGREES);
            for (int attempt = 0; attempt < 2 && !argStop.stop_requested() && std::chrono::steady_clock::now() < argDeadline; ++attempt) {
                // The head-and-shoulders framing is sized for a person, so a creature starts at the widest zoom and,
                // if its head still runs off the frame, is retaken as the whole figure.
                const bool wholeFigure = argFullBody || (argCreature && attempt != 0);
                std::unique_lock lock(shot.mutex);
                shot.handle = argHandle;
                shot.actor = argActor;
                shot.itemBase = argItemBase;
                shot.rgba.clear();
                const auto hints = attempt == 0 && !argCreature ? angle : angle + ";zoom=0.5";
                // Render the whole ground model at an elevated angle. Upload under the reference, never the base.
                const auto result = argItemBase ?
                    argApi.RequestItemStill(client, argItemBase, 768, 768, "pitch=35;turn=15", receiveStill, nullptr, &shot.request) :
                    argApi.RequestStillHinted(client, argActor, 768, 1024, wholeFigure ? ph::Framing::Cutout : ph::Framing::Portrait,
                        argFullBody ? nullptr : hints.c_str(), receiveStill, nullptr, &shot.request);
                if (result != ph::Result::Ok) {
                    return std::nullopt;
                }
                if (!shot.ready.wait_until(lock, argStop, argDeadline, [] { return !shot.request; })) {
                    const auto id = std::exchange(shot.request, 0);
                    lock.unlock();
                    argApi.CancelStill(client, id);
                    return std::nullopt;
                }
                if (argStop.stop_requested() || shot.rgba.empty()) {
                    return std::nullopt;
                }
                auto rgba = std::move(shot.rgba);
                const auto width = shot.width;
                const auto height = shot.height;
                lock.unlock();

                if (argItemBase || wholeFigure) {
                    // Keep the entire 3:4 figure inside square avatar crops by extending the sky at both sides.
                    // Items and the creature headshot retry still go through the server's 3:4 portrait crop.
                    constexpr unsigned HEIGHT = 1024;
                    const unsigned frameWidth = argFullBody ? HEIGHT : 768;
                    std::string frame(frameWidth * HEIGHT * 4, '\0');
                    for (unsigned row = 0; row < height; ++row) {
                        const auto offset = ((row + (HEIGHT - height) / 2) * frameWidth + (frameWidth - width) / 2) * 4;
                        rgba.copy(frame.data() + offset, width * 4, row * width * 4);
                    }
                    return encodeActorStill(std::move(frame), frameWidth, HEIGHT, argPreview);
                }
                if (argCreature) {
                    if (cutAtSides(rgba, width, height)) {
                        spdlog::info("portrait_reframe actor={:08X} creature=true", argActor);
                        continue;
                    }
                    return encodeActorStill(std::move(rgba), width, height, argPreview);
                }
                // Some poses put only the crown in the portrait. Re-render wider, then frame the actual silhouette.
                const auto top = crownRow(rgba, width, height);
                if (attempt == 0 && top > height / 4) {
                    spdlog::info("portrait_reframe actor={:08X} top={} height={}", argActor, top, height);
                    continue;
                }
                if (attempt != 0) {
                    const auto side = std::min(width, height) / 2;
                    const auto y = top > side / 10 ? top - side / 10 : 0;
                    if (side < 1 || y + side > height) {
                        spdlog::warn("portrait_clipped actor={:08X} top={} height={}", argActor, top, height);
                        return std::nullopt;
                    }
                    std::string crop;
                    crop.reserve(side * side * 4);
                    for (unsigned row = y; row < y + side; ++row) {
                        crop.append(rgba, (row * width + (width - side) / 2) * 4, side * 4);
                    }
                    return encodeActorStill(std::move(crop), side, side, argPreview);
                }
                return encodeActorStill(std::move(rgba), width, height, argPreview);
            }
            return std::nullopt;
        }

        // Render the same pinned NPC twice within the original deadline. Never upload a partial refresh.
        ApiResponse uploadStill(const ph::Interface1& argApi, RE::FormID argActor, RE::ActorHandle argHandle,
            std::stop_token argStop, PortraitPixels* argPreview, RE::FormID argItemBase, bool argCreature,
            bool argPair, const LoadSession& argOrigin, const ApiClient::Headers& argHeaders) {
            const auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(12);
            const auto head = actorStill(argApi, argActor, argHandle, argStop, argPreview, argItemBase, argCreature, false, deadline);
            if (!head || head->empty() || argStop.stop_requested() || !LoadEpoch::matches(argOrigin)) {
                return {};
            }
            if (!argPair) {
                return ApiClient::get().postJpeg("/api/v1/vision/describe", *head, argStop, argHeaders);
            }
            const auto body = actorStill(argApi, argActor, argHandle, argStop, nullptr, 0, argCreature, true, deadline);
            if (!body || body->empty() || argStop.stop_requested() || !LoadEpoch::matches(argOrigin)) {
                return {};
            }
            return ApiClient::get().postPortraitPair(*head, *body, argStop, argHeaders);
        }
    }

    bool ManualCapture::hasActorRenderer() {
        return actorRenderer() != nullptr;
    }

    ManualCapture& ManualCapture::get() {
        static auto* instance = new ManualCapture();
        return *instance;
    }

    void ManualCapture::cancel() {
        std::stop_source request{std::nostopstate};
        {
            std::lock_guard lock(stopMutex);
            request = stop;
        }
        request.request_stop();
    }

    void ManualCapture::onMenuOpened() {
        // Only a menu that covers gameplay can be in the frame, the same rule as the Soulgaze key.
        if (busy.load() && Soulgaze::inputBlocked()) {
            cancel();
        }
    }

    void ManualCapture::start(Subject argSubject, const DialogueTarget* argNpc) {
        // 1. Refuse where a frame would not show the game, or while another key-press capture runs.
        // 2. Choose the subject: the location, or the pinned NPC if it is the same actor and in view.
        // 3. Freeze plain values, capture and upload on a worker, and report on the game thread.
        const bool isPortrait = argSubject == Subject::Portrait;
        const char* what = isPortrait ? "portrait" : "place";
        const auto* renderer = isPortrait ? actorRenderer() : nullptr;
        if (REL::Module::IsVR() && isPortrait && !renderer) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: install Phantasm for VR portraits.", nullptr, false);
            return;
        }
        const bool mirror = REL::Module::IsVR() && !isPortrait;
        if (mirror && !Soulgaze::mirrorAvailable()) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: location capture needs a single-eye VR mirror.", nullptr, false);
            return;
        }
        if (Soulgaze::inputBlocked()) {
            spdlog::info("manual_capture_refused subject={} reason=blocked", what);
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is unavailable here.", nullptr, false);
            return;
        }
        if (busy.load() || Soulgaze::get().isBusy()) {
            spdlog::info("manual_capture_refused subject={} reason=busy", what);
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is already running.", nullptr, false);
            return;
        }
        const auto readyEpoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(readyEpoch);
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* window = RE::BSGraphics::Renderer::GetCurrentRenderWindow();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!session || !player || !window || !window->hWnd || !tasks) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is unavailable here.", nullptr, false);
            return;
        }

        // Only NPCs the server manages are listed: it resolves these ids to its own names, and only
        // they may be named in the description.
        std::vector<std::string> visibleRids;
        bool npcInView = false;
        // The desktop camera projection does not describe the headset. Only name an explicitly aimed VR actor.
        if (REL::Module::IsVR()) {
            const auto aimed = Crosshair::target(RE::CrosshairPickData::GetSingleton());
            if (isPortrait && argNpc && aimed && aimed->GetFormID() == argNpc->listenerId) {
                const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argNpc->listenerId));
                npcInView = agent && agent->state == Agent::State::MANAGED;
            }
        } else {
            for (const auto& actor : ActorsInView::read(BackgroundVision::VIEW_DISTANCE, BackgroundVision::MAX_VISIBLE * 2)) {
                const auto rid = ReferenceResolver::toRid(actor.formId);
                const auto agent = AgentRegistry::get().find(rid);
                if (!agent || agent->state != Agent::State::MANAGED || visibleRids.size() >= BackgroundVision::MAX_VISIBLE) {
                    continue;
                }
                visibleRids.push_back(rid);
                npcInView = npcInView || (argNpc && actor.formId == argNpc->listenerId);
            }
        }

        bool creature = false;
        RE::FormID subjectId = 0;
        std::string name;
        if (isPortrait) {
            // The NPC noted when the chat opened, compared by game, form and live actor, so no portrait
            // is taken of another NPC, of a reused form or in a game loaded since.
            const auto pinned = argNpc ? argNpc->listenerHandle.get() : RE::NiPointer<RE::Actor>();
            if (!argNpc || !pinned || argNpc->session != *session || RE::TESForm::LookupByID<RE::Actor>(argNpc->listenerId) != pinned.get()) {
                spdlog::info("manual_capture_refused subject=portrait reason=target_changed");
                RE::SendHUDMessage::ShowHUDMessage("CHIM: the Soulgaze target changed; nothing was captured.", nullptr, false);
                return;
            }
            name = argNpc->listenerName;
            if (!npcInView) {
                spdlog::info("manual_capture_refused subject=portrait reason=not_in_view listener={:08X}", argNpc->listenerId);
                RE::SendHUDMessage::ShowHUDMessage(("CHIM: look at " + Text::limit(name, 64) + " to update their portrait.").c_str(), nullptr, false);
                return;
            }
            subjectId = argNpc->listenerId;
            creature = renderer && !pinned->HasKeywordString("ActorTypeNPC");
        } else {
            const auto* location = player->GetCurrentLocation();
            if (!location) {
                spdlog::info("manual_capture_refused subject=place reason=no_location");
                RE::SendHUDMessage::ShowHUDMessage("CHIM: this place has no location to describe.", nullptr, false);
                return;
            }
            subjectId = location->GetFormID();
            name = Text::from(location->GetFullName());
        }
        if (renderer) {
            visibleRids = {ReferenceResolver::toRid(subjectId)};
        }
        if (busy.exchange(true)) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is already running.", nullptr, false);
            return;
        }
        // The key-press capture keeps the window: an autonomous Soulgaze in flight is stopped first.
        UseSoulGaze::get().cancel("superseded");

        std::string visible;
        for (const auto& rid : visibleRids) {
            visible += (visible.empty() ? "" : ",") + rid;
        }
        const ApiClient::Headers headers{
            {"X-Chim-Vision-Mode", VISION_MODE},
            {"X-Chim-Playthrough-Id", session->playthroughId},
            {"X-Chim-Session-Id", session->sessionId},
            {"X-Chim-Subject", isPortrait ? "npc" : "location"},
            {"X-Chim-Subject-Rid", ReferenceResolver::toRid(subjectId)},
            {"X-Chim-Visible-Rids", visible},
            {"X-Chim-Gamets", std::to_string(SaveState::currentGamets())},
            // Read before the capture, on the clock of the equipment reports, so the frame is never
            // taken for newer than it is.
            {"X-Chim-Frame-Tm", std::to_string(ContextEvents::currentGametm())},
        };
        const auto hwnd = reinterpret_cast<std::uintptr_t>(window->hWnd);
        std::stop_token token;
        {
            std::lock_guard lock(stopMutex);
            stop = std::stop_source{};
            token = stop.get_token();
        }
        spdlog::info("manual_capture_started subject={} rid={} in_view={}", what, ReferenceResolver::toRid(subjectId), visibleRids.size());
        try {
            const auto handle = argNpc ? argNpc->listenerHandle : RE::ActorHandle{};
            const bool preview = isPortrait && UiHost::supportsPortraits();
            std::thread([this, argSubject, name, headers, hwnd, token, tasks, origin = *session, handle, preview, renderer, subjectId, mirror, creature] {
                PortraitPixels pixels;
                std::string imageId;
                int status = 0;
                std::string type;
                std::string reason;
                try {
                    ApiResponse answer{};
                    if (renderer) {
                        answer = uploadStill(*renderer, subjectId, handle, token, preview ? &pixels : nullptr, 0, creature, true, origin, headers);
                    } else {
                        const auto image = mirror ? Soulgaze::captureMirror(tasks, hwnd, origin, token, subjectId, nullptr) :
                            InterfaceHide::capture(tasks, hwnd, origin.localEpoch, token,
                                argSubject == Subject::Portrait ? InterfaceHide::PORTRAIT_FOV : 0.0f, preview ? &pixels : nullptr);
                        if (image && !image->empty() && !token.stop_requested() && LoadEpoch::matches(origin)) {
                            answer = ApiClient::get().postJpeg("/api/v1/vision/describe", *image, token, headers);
                        }
                    }
                    status = answer.status;
                    if (answer.body.is_object()) {
                        const auto id = answer.body.find("portrait_image_id");
                        if (id != answer.body.end() && id->is_string() && id->get_ref<const std::string&>().size() == 36) {
                            imageId = id->get<std::string>();
                        }
                        type = answer.body.value("type", std::string{});
                        reason = answer.body.value("reason", answer.body.value("error", std::string{}));
                    }
                } catch (...) {
                    spdlog::warn("manual_capture_failed reason=worker");
                }
                GameTask::add(tasks, [this, argSubject, name, status, type, reason, token, origin, handle, subjectId, preview,
                    imageId = std::move(imageId), pixels = std::move(pixels)] {
                    busy.store(false);
                    // A capture stopped by a menu or of a game no longer played tells nothing.
                    if (token.stop_requested() || !LoadEpoch::matches(origin)) {
                        spdlog::info("manual_capture_dropped reason=cancelled");
                        return;
                    }
                    if (argSubject == Subject::Portrait && status == 200 && type == "vision.stored" && handle.get() && !imageId.empty()) {
                        AutoPortraits::get().onManaged(ReferenceResolver::toRid(subjectId), origin.sessionId, imageId);
                        if (preview) {
                            UiHost::updatePortrait(handle.native_handle(), imageId, pixels);
                        }
                    }
                    report(argSubject, name, status, type, reason);
                });
            }).detach();
        } catch (const std::system_error&) {
            busy.store(false);
            spdlog::warn("manual_capture_failed reason=thread_start");
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is unavailable here.", nullptr, false);
        }
    }

    bool ManualCapture::startHeadshot(RE::TESObjectREFR& argSubject, bool argRefresh, HeadshotDone argDone, const std::string& argPlayerSignature) {
        // Shares the one-capture-at-a-time rule with the Soulgaze actions; nothing is shown to the player here, so
        // the caller decides what to say.
        const auto* renderer = actorRenderer();
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const auto* tasks = SKSE::GetTaskInterface();
        if (!renderer || !session || !tasks || Soulgaze::inputBlocked() || Soulgaze::get().isBusy() || busy.exchange(true)) {
            return false;
        }
        auto* actor = argSubject.As<RE::Actor>();
        const auto formId = argSubject.GetFormID();
        const auto handle = actor ? actor->GetHandle() : RE::ActorHandle{};
        const auto itemBase = !actor && argSubject.GetBaseObject() ? argSubject.GetBaseObject()->GetFormID() : 0;
        if (!actor && (!itemBase || renderer->size < offsetof(ph::Interface1, RequestItemStill) + sizeof(renderer->RequestItemStill) ||
            !renderer->RequestItemStill)) {
            busy.store(false);
            return false;
        }
        ApiClient::Headers headers{
            {"X-Chim-Vision-Mode", HEADSHOT_MODE},
            {"X-Chim-Playthrough-Id", session->playthroughId},
            {"X-Chim-Subject-Rid", ReferenceResolver::toRid(formId)},
            {"X-Chim-Portrait-Refresh", argRefresh ? "1" : "0"},
        };
        if (!argPlayerSignature.empty()) {
            headers = {{"X-Chim-Vision-Mode", "player-portrait"}, {"X-Chim-Playthrough-Id", session->playthroughId},
                {"X-Chim-Session-Id", session->sessionId}, {"X-Chim-Player-Signature", argPlayerSignature}};
        }
        std::stop_token token;
        {
            std::lock_guard lock(stopMutex);
            stop = std::stop_source{};
            token = stop.get_token();
        }
        spdlog::info("npc_headshot_started rid={} refresh={} sitting={} moving={} talking={}", ReferenceResolver::toRid(formId),
            argRefresh, actor && actor->AsActorState()->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSitting, actor && actor->IsMoving(), actor && actor->IsTalking());
        try {
            const bool preview = UiHost::supportsPortraits();
            const bool creature = actor && !actor->HasKeywordString("ActorTypeNPC");
            const bool pair = actor && !actor->IsPlayerRef() && argPlayerSignature.empty();
            std::thread([this, renderer, formId, itemBase, handle, headers, token, tasks, origin = *session, preview, creature, pair, argDone = std::move(argDone)] {
                PortraitPixels pixels;
                std::string imageId;
                std::string outcome;
                int status = 0;
                try {
                    const auto answer = uploadStill(*renderer, formId, handle, token, preview ? &pixels : nullptr, itemBase, creature, pair, origin, headers);
                    status = answer.status;
                    if (answer.body.is_object()) {
                        outcome = answer.body.value("outcome", std::string{});
                        const auto id = answer.body.find("portrait_image_id");
                        if (id != answer.body.end() && id->is_string() && id->get_ref<const std::string&>().size() == 36) {
                            imageId = id->get<std::string>();
                        }
                    }
                } catch (...) {
                    spdlog::warn("npc_headshot_failed reason=worker");
                }
                GameTask::add(tasks, [this, formId, handle, status, token, origin, preview, outcome = std::move(outcome),
                    imageId = std::move(imageId), pixels = std::move(pixels), argDone] {
                    busy.store(false);
                    const bool current = !token.stop_requested() && LoadEpoch::matches(origin);
                    const bool stored = current && status == 200 && outcome == "stored" && !imageId.empty();
                    const bool kept = current && status == 200 && outcome == "kept" && !imageId.empty();
                    spdlog::info("npc_headshot_finished rid={} status={} outcome={} current={}", ReferenceResolver::toRid(formId), status, outcome, current);
                    // Only a new picture replaces the live preview; a kept one may show a different look.
                    if (stored && preview && handle.get()) {
                        UiHost::updatePortrait(handle.native_handle(), imageId, pixels);
                    }
                    argDone(stored || kept ? imageId : std::string{}, stored);
                });
            }).detach();
        } catch (const std::system_error&) {
            busy.store(false);
            spdlog::warn("npc_headshot_failed reason=thread_start");
            return false;
        }
        return true;
    }

    void ManualCapture::report(Subject argSubject, const std::string& argName, int argStatus, const std::string& argType, const std::string& argReason) {
        // The server's reason decides the words; an unknown answer is reported as a plain failure.
        const bool isPortrait = argSubject == Subject::Portrait;
        const auto name = Text::limit(argName.empty() ? std::string(isPortrait ? "this NPC" : "this place") : argName, 64);
        spdlog::info("manual_capture_finished subject={} status={} type={} reason={}", isPortrait ? "portrait" : "place", argStatus, argType, argReason);
        std::string message;
        if (argStatus == 200 && argType == "vision.stored") {
            message = isPortrait ? "CHIM: portrait of " + name + " updated." : "CHIM: visual description of " + name + " stored.";
        } else if (argStatus == 200 && argReason == "locked") {
            message = "CHIM: " + name + " has an authored or locked description; it was not changed.";
        } else if (argStatus == 200 && argReason == "fresh") {
            message = "CHIM: " + name + " was captured moments ago. Try again shortly.";
        } else if (argStatus == 200 && argReason == "no_connector") {
            message = "CHIM: no vision connector is set up on the server.";
        } else if (argStatus == 200 && argReason == "not_visible") {
            message = "CHIM: Soulgaze could not see " + name + " clearly.";
        } else if (argStatus == 200 && argReason == "unknown_subject") {
            message = isPortrait ? "CHIM: the server does not know " + name + " yet." : "CHIM: the server does not know " + name + " yet. Sync locations first.";
        } else if (argStatus == 429) {
            message = "CHIM: Soulgaze is busy on the server. Try again shortly.";
        } else if (argStatus == 400 || argStatus == 404) {
            message = "CHIM: this server cannot store Soulgaze captures. Update the server.";
        } else {
            message = "CHIM: Soulgaze could not store the capture.";
        }
        RE::SendHUDMessage::ShowHUDMessage(message.c_str(), nullptr, false);
    }
}
