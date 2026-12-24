// Native Background Life page: lifecycle, the server reads and writes (roster, rules, Run now and
// History), and the live positions read in the game. HTTP callbacks keep their load, opening and request, so an answer cannot fill another
// save, a later refresh or a reopened page. Engine reads happen only on the game thread.
#include "ui/BackgroundLifeView.h"
#include "skyrim/PluginForms.h"
#include "core/Text.h"
#include "features/bgl/BglLocalMap.h"
#include "features/bgl/BglPlaces.h"
#include "features/bgl/BglTerrain.h"
#include "features/locations/MapIconSync.h"
#include "features/bgl/BglRoster.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "skyrim/WorldLod.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/ConfirmationView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/InteractView.h"
#include "ui/MasterMenuView.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"
#include "skyrim/Crosshair.h"
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>
#include "ui/PrismaUI_API.h"
#include <nlohmann/json.hpp>
#include <cmath>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        // Keep the SDK type out of the public header.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // Longest text values sent to the page.
        constexpr std::size_t MAX_NAME = 128;
        constexpr std::size_t MAX_TEXT = 160;
        constexpr std::size_t MAX_WORD = 32;
        // Longest History texts sent to the page, in bytes; the server caps them in characters.
        constexpr std::size_t MAX_ENTRY_TEXT = 4000;
        constexpr std::size_t MAX_ENTRY_TITLE = 480;
        constexpr std::size_t MAX_ENTRY_NOTE = 800;
        // Most entries one History answer may hold (the server sends at most 50).
        constexpr std::size_t MAX_ENTRIES = 50;

        // Where an NPC is on a map, as the page draws it.
        struct Placement {
            // The map root the position is drawn on, as BglPlaces::rootKey names it ("0000003C" for Skyrim),
            // "other" for a worldspace whose map is not known, or "none" when the position is unknown.
            std::string map = "none";
            std::string worldspace;
            double      x = 0.0;
            double      y = 0.0;
            bool        interior = false;
            std::string cell;
            // "live" (the actor itself), "door" (the door out of its interior), "location" (its
            // location's map marker), "server" (the server's newest sample) or "none".
            std::string source = "none";
        };

        // A worldspace's name for the page: its display name, else its editor ID.
        std::string worldName(const RE::TESWorldSpace& argWorld) {
            auto name = Text::from(argWorld.GetFullName());
            if (name.empty()) {
                name = Text::from(argWorld.GetFormEditorID());
            }
            return Text::limit(name, MAX_TEXT);
        }

        // Fills argOut with where an outdoor reference stands. False indoors, without a worldspace or
        // when the game gives a position that is not a number.
        bool exteriorPoint(const RE::TESObjectREFR& argRef, Placement& argOut, const char* argSource) {
            const auto* cell = argRef.GetParentCell();
            if (!cell) {
                cell = argRef.GetSaveParentCell();
            }
            const auto* world = cell && !cell->IsInteriorCell() ? argRef.GetWorldspace() : nullptr;
            const auto  position = argRef.GetPosition();
            if (!world || !std::isfinite(position.x) || !std::isfinite(position.y)) {
                return false;
            }
            // Drawn on the map of its root: Tamriel for the walled cities, Solstheim for itself, and so on.
            const auto root = BglPlaces::mapRoot(world);
            argOut.map = root != 0 ? BglPlaces::rootKey(root) : "other";
            argOut.worldspace = worldName(*world);
            argOut.x = position.x;
            argOut.y = position.y;
            argOut.source = argSource;
            return true;
        }

        // The outside end of a door in argCell that leads out of it, if any of its doors does.
        bool exteriorDoor(const RE::TESObjectCELL& argCell, Placement& argOut) {
            bool found = false;
            argCell.ForEachReference([&](RE::TESObjectREFR* argRef) {
                auto* teleport = argRef ? argRef->extraList.GetByType<RE::ExtraTeleport>() : nullptr;
                const auto linked = teleport && teleport->teleportData ? teleport->teleportData->linkedDoor.get() : RE::NiPointer<RE::TESObjectREFR>();
                if (linked && exteriorPoint(*linked, argOut, "door")) {
                    found = true;
                    return RE::BSContainer::ForEachResult::kStop;
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
            return found;
        }

        // The map marker of argLocation or of the nearest location above it that has one.
        bool locationMarker(const RE::BGSLocation* argLocation, Placement& argOut) {
            for (int depth = 0; argLocation && depth < 6; ++depth, argLocation = argLocation->parentLoc) {
                const auto marker = argLocation->worldLocMarker.get();
                if (marker && exteriorPoint(*marker, argOut, "location")) {
                    return true;
                }
            }
            return false;
        }

        // Where argActor is now. Indoors it is drawn at the door out of its building, else at its
        // location's map marker; an unloaded persistent actor keeps the cell and position the save holds.
        Placement livePlacement(RE::Actor& argActor) {
            Placement placement;
            const auto* cell = argActor.GetParentCell();
            if (!cell) {
                cell = argActor.GetSaveParentCell();
            }
            if (!cell) {
                return placement;
            }
            if (!cell->IsInteriorCell()) {
                exteriorPoint(argActor, placement, "live");
                return placement;
            }
            const auto cellName = Text::limit(Text::from(cell->GetFullName()), MAX_TEXT);
            const auto* location = argActor.GetCurrentLocation();
            if (!location) {
                location = cell->GetLocation();
            }
            if (!exteriorDoor(*cell, placement)) {
                locationMarker(location, placement);
            }
            placement.interior = true;
            placement.cell = cellName;
            return placement;
        }

        // The actor of one server reference {"plugin", "refid"}: plugin + local FormID, or the full
        // runtime FormID when the plugin is empty. Game thread.
        RE::Actor* findActor(const nlohmann::json& argReference) {
            if (!argReference.is_object() || !argReference.contains("plugin") || !argReference["plugin"].is_string() ||
                !argReference.contains("refid") || !argReference["refid"].is_string()) {
                return nullptr;
            }
            const auto plugin = argReference["plugin"].get<std::string>();
            const auto formId = ReferenceResolver::parseRid(argReference["refid"].get<std::string>());
            if (!formId) {
                return nullptr;
            }
            return plugin.empty() ? ReferenceResolver::findActor(*formId) : ReferenceResolver::findActor(plugin, *formId);
        }

        // A string field of argObject, limited, or null when it is missing or not a string.
        nlohmann::json textOrNull(const nlohmann::json& argObject, const char* argKey, std::size_t argLimit) {
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? nlohmann::json(Text::limit(found->get<std::string>(), argLimit)) : nlohmann::json();
        }

        // One word field of argObject from argAllowed, or "" when it is anything else.
        std::string wordOf(const nlohmann::json& argObject, const char* argKey, std::initializer_list<const char*> argAllowed) {
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_string()) {
                return {};
            }
            const auto value = found->get<std::string>();
            for (const auto* allowed : argAllowed) {
                if (value == allowed) {
                    return value;
                }
            }
            return {};
        }

        bool flagOf(const nlohmann::json& argObject, const char* argKey) {
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_boolean() && found->get<bool>();
        }

        // A CHIM window that opened while an open was waiting keeps the keyboard and the screen.
        bool isOtherWindowOpen() {
            return ChatView::isVisible() || UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() ||
                ConfirmationView::isVisible() || InteractView::isVisible() || ConfigManagerView::isVisible() ||
                BrowserView::isVisible();
        }

        // The actor under the crosshair, read from the settled pick; never the player.
        RE::Actor* crosshairActor() {
            const auto* pick = RE::CrosshairPickData::GetSingleton();
            const auto ref = Crosshair::target(pick);
            auto* actor = ref ? ref->As<RE::Actor>() : nullptr;
            return actor && actor != RE::PlayerCharacter::GetSingleton() ? actor : nullptr;
        }

        // What a refused rules write means to the player. The server's tokens are a fixed list.
        std::string rulesMessage(const std::string& argError) {
            if (argError == "inactive_playthrough" || argError == "inactive_session") {
                return "The server follows another game. Load the save again and retry.";
            }
            if (argError == "unknown_actor") {
                return "The server doesn't know this NPC yet. Talk to them once, then try again.";
            }
            if (argError == "ambiguous_actor") {
                return "The server can't tell this NPC apart from another one.";
            }
            if (argError == "conflict") {
                return "Their settings changed meanwhile. Refresh and try again.";
            }
            return "The server refused the change.";
        }

        // What a Run now answer means to the player. The outcome is from the server's fixed list; the
        // page is told whether it was queued, refused or unclear.
        std::pair<std::string, std::string> runAnswer(const std::string& argOutcome) {
            if (argOutcome == "queued") {
                return {"queued", "Queued. Runs at the next update."};
            }
            if (argOutcome == "already_pending") {
                return {"queued", "Already queued. Runs at the next update."};
            }
            if (argOutcome == "not_on_roster") {
                return {"refused", "No longer on the Background Life roster."};
            }
            if (argOutcome == "model_requests_off") {
                return {"refused", "Background Life model requests are off on the server."};
            }
            if (argOutcome == "budget") {
                return {"refused", "This hour's Background Life budget is used up. Try later."};
            }
            if (argOutcome == "no_game_time") {
                return {"refused", "The server has no game time for this save yet. Play a little first."};
            }
            return {"unknown", "No clear answer from the server. Refresh to see whether it was queued."};
        }

        // The History entry kinds the page shows, as the server names them.
        bool isEntryKind(const std::string& argKind) {
            for (const auto* kind : {"thought", "diary", "letter", "deal", "move", "conversation", "encounter", "inception"}) {
                if (argKind == kind) {
                    return true;
                }
            }
            return false;
        }
    }

    void BackgroundLifeView::init() {
        // No commands are registered when Prisma is unavailable.
        prisma = UiHost::request();
        if (!prisma) {
            return;
        }
        view = api(prisma)->CreateView("CHIM/background_life.html", [](PrismaView argView) {
            UiHost::scalePage(argView);
            const auto next = latestGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([next]() { onDomReady(next); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        // Terrain tiles reach the page whenever they are ready; an answer for a closed page is dropped.
        BglTerrain::setSink([](const std::vector<BglTerrain::Tile>& argTiles) { sendTerrain(argTiles); });
        api(prisma)->RegisterJSListener(view, "chimBglCommand", [](const char* argJson) {
            const auto page = latestGeneration.load();
            const auto epoch = LoadEpoch::ready();
            auto json = Text::from(argJson);
            if (json.size() <= 256) {
                UiHost::postFromPageCallback([json = std::move(json), page, epoch]() { onCommand(json, page, epoch); });
            }
        });
    }

    void BackgroundLifeView::onDomReady(std::uint64_t argGeneration) {
        // A newer DOM closes the old opening and must answer its own page version.
        if (argGeneration <= generation || argGeneration != latestGeneration.load()) {
            return;
        }
        close();
        generation = argGeneration;
        compatible = false;
        const auto check = "String(window.chimBglVersion) + '/" + std::to_string(generation) + "'";
        api(prisma)->Invoke(view, check.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                const auto expected = std::string(PAGE_VERSION) + "/" + std::to_string(generation);
                if (generation == latestGeneration.load() && (result == expected || result == "\"" + expected + "\"")) {
                    compatible = true;
                }
            });
        });
    }

    void BackgroundLifeView::openFromMenu(RE::FormID argActorId) {
        // A failed handoff stays closed; it never restores the menu or steals another owner's focus.
        if (!MasterMenuView::releaseFocus()) {
            return;
        }
        requestOpen(argActorId);
    }

    void BackgroundLifeView::openAfterHandoff() {
        // The caller has already closed its own window and checked that it owned the keyboard.
        requestOpen(0);
    }

    void BackgroundLifeView::requestOpen(RE::FormID argActorId) {
        // The window that asked was focused with a pause, which may only lift on a later frame. A short
        // wait off the game thread asks the game thread to look again; it touches no game object.
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening Background Life.", nullptr, false);
            return;
        }
        const auto ticket = pendingOpen.fetch_add(1) + 1;
        const auto deadline = std::chrono::steady_clock::now() + SETTLE_TIMEOUT;
        const auto origin = *current;
        try {
            std::thread([ticket, origin, deadline, argActorId]() {
                while (pendingOpen.load() == ticket) {
                    std::this_thread::sleep_for(SETTLE_INTERVAL);
                    ViewSupport::onGameThread([ticket, origin, deadline, argActorId]() {
                        settleOpen(ticket, origin, deadline, argActorId);
                    });
                    if (std::chrono::steady_clock::now() >= deadline) {
                        break;
                    }
                }
            }).detach();
        } catch (const std::system_error&) {
            pendingOpen.fetch_add(1);
            spdlog::warn("bgl_page_open_failed reason=thread_start");
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
        }
    }

    void BackgroundLifeView::settleOpen(std::uint64_t argTicket, const LoadSession& argSession, std::chrono::steady_clock::time_point argDeadline,
        RE::FormID argActorId) {
        // Every way out except waiting changes the ticket, so the checks still queued do nothing.
        if (pendingOpen.load() != argTicket) {
            return;
        }
        if (std::chrono::steady_clock::now() >= argDeadline) {
            pendingOpen.fetch_add(1);
            spdlog::warn("bgl_page_open_dropped reason=release_not_settled");
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
            return;
        }
        if (!LoadEpoch::matches(argSession)) {
            pendingOpen.fetch_add(1);
            return;
        }
        if (ViewSupport::isGameMenuBlocking() || isOtherWindowOpen()) {
            pendingOpen.fetch_add(1);
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if ((ui && ui->GameIsPaused()) || (prisma && api(prisma)->HasAnyActiveFocus())) {
            return;
        }
        pendingOpen.fetch_add(1);
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            [argSession, argActorId]() {
                if (LoadEpoch::matches(argSession)) {
                    openReady(argActorId);
                }
            });
    }

    void BackgroundLifeView::openReady(RE::FormID argActorId) {
        // Recheck the opening conditions after the document has loaded.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !compatible || generation != latestGeneration.load() || ViewSupport::isGameMenuBlocking() ||
            (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening Background Life.", nullptr, false);
            return;
        }
        session = *current;
        // The target is taken now and kept for this opening: the game pauses while the page is shown.
        // Never substitute a different crosshair pick while the wheel is handing over focus.
        fromWheel = argActorId != 0;
        auto* target = fromWheel ? RE::TESForm::LookupByID<RE::Actor>(argActorId) : crosshairActor();
        if (fromWheel && (!target || target->IsDeleted() || target->IsPlayerRef())) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: that NPC is no longer here.", nullptr, false);
            return;
        }
        targetActor = target ? target->GetFormID() : 0;
        targetName = target ? Text::limit(Text::from(target->GetDisplayFullName()), MAX_NAME) : std::string();
        actorsById.clear();
        rosterIds.clear();
        // Run now and History receipts start again with each opening; the page's do too.
        run = 0;
        historyRead = 0;
        ++opening;
        isOpen = true;
        // Background Life is in use for this load: the game's local maps are saved from now on.
        BglLocalMap::onPageOpened();
        sendState("loading");
        // The places are walked on the first opening of the process; later openings reuse them.
        sendPlaces();
        readMaps();
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            return;
        }
        refresh();
    }

    void BackgroundLifeView::refresh(std::uint64_t argRequest) {
        // Each read retires the last one, including a refused enqueue.
        request = argRequest == 0 ? request + 1 : argRequest;
        sendState("loading");
        const auto origin = session;
        const auto originOpening = opening;
        const auto originRequest = request;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.game.roster"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId}};
        const bool queued = ApiClient::get().post(ROSTER_PATH, body,
            [origin, originOpening, originRequest, originPage](const ApiResponse& argResponse) {
                // No page calls or engine reads occur on the HTTP worker.
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originRequest, originPage]() {
                    if (!isOpen || opening != originOpening || request != originRequest || generation != originPage ||
                        latestGeneration.load() != originPage || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 409) {
                        sendState("stale");
                        return;
                    }
                    if (response.status == 404 || response.status == 405) {
                        // A server from before the roster read.
                        sendState("unsupported");
                        return;
                    }
                    if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "bgl.game.roster" ||
                        data.value("playthrough_id", nlohmann::json()) != origin.playthroughId ||
                        data.value("session_id", nlohmann::json()) != origin.sessionId || !data.contains("npcs") ||
                        !data["npcs"].is_array() || data["npcs"].size() > MAX_NPCS) {
                        sendState("error");
                        return;
                    }
                    actorsById.clear();
                    rosterIds.clear();
                    auto npcs = nlohmann::json::array();
                    std::string targetId;
                    for (const auto& npc : data["npcs"]) {
                        const auto id = npc.is_object() ? npc.value("character_id", nlohmann::json()) : nlohmann::json();
                        const auto name = npc.is_object() ? npc.value("name", nlohmann::json()) : nlohmann::json();
                        if (!id.is_number_integer() || id.get<std::int64_t>() < 1 || !name.is_string()) {
                            sendState("error");
                            return;
                        }
                        const auto characterId = id.get<std::int64_t>();
                        rosterIds.insert(characterId);
                        // Prefer the wheel reference when several actors share a roster entry.
                        RE::Actor* actor = nullptr;
                        if (npc.contains("actors") && npc["actors"].is_array()) {
                            for (const auto& reference : npc["actors"]) {
                                auto* candidate = findActor(reference);
                                if (!candidate) {
                                    continue;
                                }
                                if (!fromWheel || candidate->GetFormID() == targetActor) {
                                    actor = candidate;
                                    break;
                                }
                                if (!actor) {
                                    actor = candidate;
                                }
                            }
                        }
                        Placement placement;
                        if (actor) {
                            actorsById[characterId] = actor->GetFormID();
                            if (actor->GetFormID() == targetActor) {
                                targetId = std::to_string(characterId);
                            }
                            placement = livePlacement(*actor);
                        }
                        // Without a live map position, the server's newest sample is drawn.
                        const auto map = npc.value("map", nlohmann::json());
                        if (placement.source == "none" && map.is_object() && map.contains("x") && map["x"].is_number() &&
                            map.contains("y") && map["y"].is_number()) {
                            // The server names the map; this opening's registry knows its worldspace.
                            const auto mapId = map.value("map_id", nlohmann::json());
                            const auto known = mapId.is_string() ? mapRoots.find(mapId.get<std::string>()) : mapRoots.end();
                            if (known != mapRoots.end()) {
                                placement.map = known->second;
                            } else if (flagOf(map, "skyrim")) {
                                placement.map = BglPlaces::rootKey(BglTerrain::TAMRIEL);
                            } else {
                                placement.map = "other";
                            }
                            placement.x = map["x"].get<double>();
                            placement.y = map["y"].get<double>();
                            placement.interior = placement.interior || flagOf(map, "interior");
                            placement.source = "server";
                        }
                        nlohmann::json seen;
                        if (const auto raw = npc.value("seen", nlohmann::json()); raw.is_object()) {
                            seen = {{"date", textOrNull(raw, "date", MAX_WORD * 2)}, {"time", textOrNull(raw, "time", MAX_WORD)},
                                {"near", flagOf(raw, "near_player")}};
                        }
                        nlohmann::json lastRun;
                        if (const auto raw = npc.value("last_run", nlohmann::json()); raw.is_object()) {
                            lastRun = {{"date", textOrNull(raw, "date", MAX_WORD * 2)}, {"time", textOrNull(raw, "time", MAX_WORD)},
                                {"status", wordOf(raw, "status", {"done", "invalid"})}, {"trigger", wordOf(raw, "trigger", {"manual", "schedule", "auto"})}};
                        }
                        nlohmann::json drive;
                        if (const auto raw = npc.value("drive", nlohmann::json()); raw.is_object()) {
                            drive = {{"action", wordOf(raw, "action", {"travel", "stay"})}, {"place", textOrNull(raw, "place", MAX_TEXT)},
                                {"status", wordOf(raw, "status", {"proposed", "executed"})}, {"home", flagOf(raw, "home")},
                                {"intent", wordOf(raw, "intent", {"sleep", "eat", "work", "socialize", "relax"})}};
                        }
                        const auto finite = std::isfinite(placement.x) && std::isfinite(placement.y);
                        npcs.push_back({
                            {"id", std::to_string(characterId)},
                            {"livePortrait", BrowserView::livePortrait(npc)},
                            {"portrait", BrowserView::portraitUrl(npc)},
                            {"name", Text::limit(name.get<std::string>(), MAX_NAME)},
                            {"schedule", wordOf(npc, "schedule", {"standard", "daily"})},
                            {"control", wordOf(npc, "control", {"observe", "drive"})},
                            {"relation", wordOf(npc, "relation", {"detached", "companion"})},
                            {"state", wordOf(npc, "state", {"travel", "stay", "own"})},
                            {"drive", drive},
                            {"place", textOrNull(npc, "place", MAX_TEXT)},
                            {"seen", seen},
                            {"lastRun", lastRun},
                            {"runPending", flagOf(npc, "run_pending")},
                            {"found", actor != nullptr},
                            {"pos", {{"map", finite ? placement.map : std::string("none")}, {"worldspace", placement.worldspace},
                                        {"x", finite ? placement.x : 0.0}, {"y", finite ? placement.y : 0.0},
                                        {"interior", placement.interior}, {"cell", placement.cell}, {"source", finite ? placement.source : std::string("none")}}},
                        });
                    }
                    const auto state = nlohmann::json{{"npcs", std::move(npcs)}, {"truncated", flagOf(data, "truncated")},
                        {"target", targetActor ? nlohmann::json{{"name", targetName}, {"enrolled", !targetId.empty()},
                            {"fromWheel", fromWheel}, {"id", targetId}} : nlohmann::json()}};
                    sendState("ready", state.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
                });
            }, origin.localEpoch);
        if (!queued) {
            sendState("error");
        }
    }

    void BackgroundLifeView::writeEnabled(std::uint64_t argWrite, RE::FormID argActor, bool argEnabled) {
        // One rules write: the server checks the session and the actor and writes bgl.enabled. After a
        // change the game's roster copy is asked for again, so the package watcher follows it.
        write = argWrite;
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.npc.rules"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"rid", ReferenceResolver::toRid(argActor)}, {"rules", {{"enabled", argEnabled}}}};
        const bool queued = ApiClient::get().post(RULES_PATH, body,
            [origin, originOpening, originPage, argWrite](const ApiResponse& argResponse) {
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originPage, argWrite]() {
                    if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage ||
                        write != argWrite || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 200 && data.is_object() && data.value("type", nlohmann::json()) == "bgl.npc.rules" &&
                        data.value("playthrough_id", nlohmann::json()) == origin.playthroughId) {
                        sendWrite(argWrite, "done", "");
                        BglRoster::synchronize();
                        refresh();
                        return;
                    }
                    if (response.status == 409 && data.is_object() && data.contains("error") && data["error"].is_string()) {
                        sendWrite(argWrite, "refused", rulesMessage(data["error"].get<std::string>()));
                        return;
                    }
                    if (response.status == 400 || response.status == 404 || response.status == 405) {
                        sendWrite(argWrite, "refused", "The server refused the change.");
                        return;
                    }
                    sendWrite(argWrite, "unknown", "No clear answer from the server. Refresh to see whether it changed.");
                });
            }, origin.localEpoch);
        if (!queued) {
            sendWrite(argWrite, "not_sent", "Not sent: the server link is busy or down.");
        }
    }

    void BackgroundLifeView::onCommand(std::string argJson, std::uint64_t argGeneration, std::uint64_t argEpoch) {
        // Close stays available during a load; everything else needs the exact ready session and focus.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!isOpen || argGeneration != generation || argGeneration != latestGeneration.load() || !command.is_object() ||
            command.value("opening", nlohmann::json()) != std::to_string(opening)) {
            return;
        }
        const auto action = command.value("action", nlohmann::json());
        if (action == "close") {
            close();
            return;
        }
        const bool owned = argEpoch == session.localEpoch && LoadEpoch::matches(session) && api(prisma)->HasFocus(view) &&
            !ViewSupport::isGameMenuBlocking();
        if (action == "server" || action == "serverHistory") {
            if (owned) {
                openOnServer(action == "serverHistory");
            } else {
                close();
            }
            return;
        }
        if (!owned) {
            return;
        }
        const auto readToken = [&command](const char* argKey) {
            const auto found = command.find(argKey);
            return found != command.end() && found->is_string() ? LoadEpoch::parseToken(found->get<std::string>()) : 0;
        };
        if (action == "terrain") {
            // One range of terrain tiles of one level; BglTerrain checks it and answers through sendTerrain.
            const auto number = [&command](const char* argKey, int& argOut) {
                const auto found = command.find(argKey);
                if (found == command.end() || !found->is_number_integer()) {
                    return false;
                }
                const auto value = found->get<std::int64_t>();
                if (value < -1024 || value > 1024) {
                    return false;
                }
                argOut = static_cast<int>(value);
                return true;
            };
            // The map's worldspace, as the page got it from chimBglSetMaps; Tamriel when it names none.
            RE::FormID world = BglTerrain::TAMRIEL;
            if (const auto found = command.find("world"); found != command.end()) {
                const auto text = found->is_string() ? found->get<std::string>() : std::string();
                const auto parsed = text.size() == 8 ? ReferenceResolver::parseRid(text) : std::nullopt;
                if (!parsed) {
                    return;
                }
                world = *parsed;
            }
            int level = 0, x0 = 0, y0 = 0, x1 = 0, y1 = 0;
            if (number("level", level) && number("x0", x0) && number("y0", y0) && number("x1", x1) && number("y1", y1)) {
                BglTerrain::request(world, level, x0, y0, x1, y1);
            }
        } else if (action == "refresh") {
            const auto next = readToken("request");
            if (next > request) {
                refresh(next);
            }
        } else if (action == "enrol" || action == "remove") {
            const auto next = readToken("write");
            if (next <= write) {
                return;
            }
            RE::FormID actor = 0;
            if (action == "enrol") {
                actor = targetActor;
            } else {
                const auto id = command.value("id", nlohmann::json());
                const auto characterId = id.is_string() ? LoadEpoch::parseToken(id.get<std::string>()) : 0;
                const auto found = actorsById.find(static_cast<std::int64_t>(characterId));
                actor = found != actorsById.end() ? found->second : 0;
            }
            if (actor == 0) {
                write = next;
                sendWrite(next, "refused", "That NPC isn't in this game.");
                return;
            }
            writeEnabled(next, actor, action == "enrol");
        } else if (action == "run") {
            const auto next = readToken("run");
            if (next <= run) {
                return;
            }
            const auto characterId = static_cast<std::int64_t>(readToken("id"));
            if (!rosterIds.contains(characterId)) {
                run = next;
                sendRun(next, characterId, "refused", "They're not on the roster this page read. Refresh and try again.");
                return;
            }
            runNow(next, characterId);
        } else if (action == "history") {
            const auto next = readToken("history");
            if (next <= historyRead) {
                return;
            }
            const auto characterId = static_cast<std::int64_t>(readToken("id"));
            // "0" is the first page; any other offset must parse and stay inside the server's window.
            const auto offsetValue = command.value("offset", nlohmann::json());
            const bool first = offsetValue == "0";
            const auto offset = first ? 0 : readToken("offset");
            if (!rosterIds.contains(characterId) || (!first && (offset == 0 || offset + HISTORY_PAGE > HISTORY_WINDOW))) {
                historyRead = next;
                sendHistory(next, "error");
                return;
            }
            readHistory(next, characterId, static_cast<int>(offset));
        }
    }

    void BackgroundLifeView::runNow(std::uint64_t argRun, std::int64_t argCharacterId) {
        // One Run now: the server queues it for the bgl-life worker, or says why not. A clear answer
        // reads the roster again so the row shows Queued; the page keeps the outcome beside it.
        run = argRun;
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.game.run"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"character_id", argCharacterId}};
        const bool queued = ApiClient::get().post(RUN_PATH, body,
            [origin, originOpening, originPage, argRun, argCharacterId](const ApiResponse& argResponse) {
                // No page calls occur on the HTTP worker.
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originPage, argRun, argCharacterId]() {
                    if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage ||
                        !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 200 && data.is_object() && data.value("type", nlohmann::json()) == "bgl.game.run" &&
                        data.value("playthrough_id", nlohmann::json()) == origin.playthroughId &&
                        data.value("session_id", nlohmann::json()) == origin.sessionId &&
                        data.value("character_id", nlohmann::json()) == argCharacterId && data.contains("outcome") && data["outcome"].is_string()) {
                        const auto [outcome, message] = runAnswer(data["outcome"].get<std::string>());
                        sendRun(argRun, argCharacterId, outcome, message);
                        if (outcome != "unknown") {
                            refresh();
                        }
                        return;
                    }
                    if (response.status == 409) {
                        sendRun(argRun, argCharacterId, "refused", rulesMessage("inactive_session"));
                        return;
                    }
                    if (response.status == 404 || response.status == 405) {
                        sendRun(argRun, argCharacterId, "refused", "This server can't run Background Life from the game yet. Update the server, or use Open on server.");
                        return;
                    }
                    if (response.status == 400 || response.status == 403) {
                        sendRun(argRun, argCharacterId, "refused", "The server refused the request.");
                        return;
                    }
                    sendRun(argRun, argCharacterId, "unknown", "No clear answer from the server. Refresh to see whether it was queued.");
                });
            }, origin.localEpoch);
        if (!queued) {
            sendRun(argRun, argCharacterId, "not_sent", "Not sent: the server link is busy or down.");
        }
    }

    void BackgroundLifeView::readHistory(std::uint64_t argRead, std::int64_t argCharacterId, int argOffset) {
        // One page of History. Each entry is copied field by field into a fixed shape; the page shows
        // every text as plain text.
        historyRead = argRead;
        sendHistory(argRead, "loading");
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.game.journal"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"character_id", argCharacterId}, {"limit", HISTORY_PAGE}, {"offset", argOffset}};
        const bool queued = ApiClient::get().post(JOURNAL_PATH, body,
            [origin, originOpening, originPage, argRead, argCharacterId, argOffset](const ApiResponse& argResponse) {
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originPage, argRead, argCharacterId, argOffset]() {
                    if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage ||
                        historyRead != argRead || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 409) {
                        sendHistory(argRead, "stale");
                        return;
                    }
                    if (response.status == 404 || response.status == 405) {
                        sendHistory(argRead, "unsupported");
                        return;
                    }
                    if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "bgl.game.journal" ||
                        data.value("playthrough_id", nlohmann::json()) != origin.playthroughId ||
                        data.value("session_id", nlohmann::json()) != origin.sessionId ||
                        data.value("character_id", nlohmann::json()) != argCharacterId || data.value("offset", nlohmann::json()) != argOffset ||
                        !data.contains("entries") || !data["entries"].is_array() || data["entries"].size() > MAX_ENTRIES) {
                        sendHistory(argRead, "error");
                        return;
                    }
                    auto entries = nlohmann::json::array();
                    for (const auto& entry : data["entries"]) {
                        const auto kind = entry.is_object() ? entry.value("kind", nlohmann::json()) : nlohmann::json();
                        const auto id = entry.is_object() ? entry.value("id", nlohmann::json()) : nlohmann::json();
                        const auto text = entry.is_object() ? entry.value("text", nlohmann::json()) : nlohmann::json();
                        if (!kind.is_string() || !isEntryKind(kind.get<std::string>()) || !id.is_number_integer() || id.get<std::int64_t>() < 1 ||
                            !text.is_string()) {
                            sendHistory(argRead, "error");
                            return;
                        }
                        entries.push_back({
                            {"key", kind.get<std::string>() + ":" + std::to_string(id.get<std::int64_t>())},
                            {"kind", kind},
                            {"date", textOrNull(entry, "date", MAX_WORD * 2)},
                            {"time", textOrNull(entry, "time", MAX_WORD)},
                            {"text", Text::limit(text.get<std::string>(), MAX_ENTRY_TEXT)},
                            {"title", textOrNull(entry, "title", MAX_ENTRY_TITLE)},
                            {"note", textOrNull(entry, "note", MAX_ENTRY_NOTE)},
                        });
                    }
                    // Another page is offered only while it stays inside the server's window.
                    const auto next = data.value("next_offset", nlohmann::json());
                    const bool more = next.is_number_integer() && next.get<std::int64_t>() > argOffset &&
                                      next.get<std::int64_t>() + HISTORY_PAGE <= HISTORY_WINDOW;
                    const auto history = nlohmann::json{{"id", std::to_string(argCharacterId)},
                        {"name", textOrNull(data, "name", MAX_NAME)}, {"onRoster", flagOf(data, "on_roster")},
                        {"offset", std::to_string(argOffset)}, {"entries", std::move(entries)},
                        {"nextOffset", more ? nlohmann::json(std::to_string(next.get<std::int64_t>())) : nlohmann::json()},
                        {"capped", flagOf(data, "capped") || (next.is_number_integer() && !more)}};
                    sendHistory(argRead, "ready", history.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
                });
            }, origin.localEpoch);
        if (!queued) {
            sendHistory(argRead, "error");
        }
    }

    void BackgroundLifeView::openOnServer(bool argHistory) {
        // The page gives up the keyboard first; the browser waits for the pause to lift.
        close();
        BrowserView::openAfterHandoff(argHistory ? BrowserView::Page::BACKGROUND_LIFE_HISTORY : BrowserView::Page::BACKGROUND_LIFE);
    }

    void BackgroundLifeView::sendState(const std::string& argStatus, const std::string& argData) {
        // The public DTO and receipts are the only values sent to Prisma.
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"request", std::to_string(request)},
                {"status", argStatus}, {"data", nlohmann::json::parse(argData, nullptr, false)}}
                                   .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            api(prisma)->InteropCall(view, "chimBglSetState", state.c_str());
        }
    }

    void BackgroundLifeView::sendPlaces() {
        // Built from the game only; the opening lets the page drop places meant for an earlier one.
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto message = "{\"opening\":\"" + std::to_string(opening) + "\",\"places\":" + BglPlaces::payload() + "}";
            api(prisma)->InteropCall(view, "chimBglSetPlaces", message.c_str());
            // The game's own map icons, converted by the server from this game's map.swf; "{}" until it has them.
            const auto icons = "{\"opening\":\"" + std::to_string(opening) + "\",\"icons\":" + MapIconSync::get().payload() + "}";
            api(prisma)->InteropCall(view, "chimBglSetMapIcons", icons.c_str());
            // The game's own local maps saved on the player's visits (BglLocalMap), after the towns they belong to.
            const auto maps = "{\"opening\":\"" + std::to_string(opening) + "\",\"localMaps\":" + BglLocalMap::payload() + "}";
            api(prisma)->InteropCall(view, "chimBglSetLocalMaps", maps.c_str());
        }
    }

    void BackgroundLifeView::readMaps() {
        // Each opening reads the registry again, so a map added on the server shows on the next opening.
        mapRoots.clear();
        const auto originOpening = opening;
        const auto originPage = generation;
        const bool queued = ApiClient::get().get(MAPS_PATH, [originOpening, originPage](const ApiResponse& argResponse) {
            const auto response = argResponse;
            ViewSupport::onGameThread([response, originOpening, originPage]() {
                if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage) {
                    return;
                }
                // A map is offered when its worldspace is in this load order; Tamriel always is.
                auto  list = nlohmann::json::array();
                auto* data = RE::TESDataHandler::GetSingleton();
                const auto& maps = response.body.is_object() ? response.body.value("maps", nlohmann::json()) : nlohmann::json();
                if (response.status == 200 && maps.is_array() && data) {
                    for (const auto& entry : maps) {
                        if (list.size() >= MAX_MAPS || !entry.is_object()) {
                            continue;
                        }
                        const auto id = entry.value("id", nlohmann::json());
                        const auto name = entry.value("name", nlohmann::json());
                        const auto worldspace = entry.value("worldspace", nlohmann::json());
                        if (!id.is_string() || id.get<std::string>().size() > 64 || !name.is_string() || !worldspace.is_object() ||
                            !worldspace.value("plugin", nlohmann::json()).is_string() || !worldspace.value("baseid", nlohmann::json()).is_string()) {
                            continue;
                        }
                        const auto local = ReferenceResolver::parseRid(worldspace["baseid"].get<std::string>());
                        auto* world = local ? PluginForms::lookup<RE::TESWorldSpace>(*data, *local, worldspace["plugin"].get<std::string>()) : nullptr;
                        const auto root = world ? BglPlaces::mapRoot(world) : RE::FormID{0};
                        if (root == 0) {
                            continue;
                        }
                        const auto key = BglPlaces::rootKey(root);
                        mapRoots[id.get<std::string>()] = key;
                        // The terrain grid's origin: the root's LOD settings, else cell 0 (Tamriel's tiles fit both).
                        const auto lod = WorldLod::of(RE::TESForm::LookupByID<RE::TESWorldSpace>(root));
                        // Built field by field: nested brace lists make nlohmann's constructors very slow to compile.
                        nlohmann::json grid = nlohmann::json::object();
                        grid["x0"] = lod ? lod->x0 : 0;
                        grid["y0"] = lod ? lod->y0 : 0;
                        nlohmann::json item = nlohmann::json::object();
                        item["id"] = id;
                        item["name"] = Text::limit(name.get<std::string>(), MAX_NAME);
                        item["world"] = key;
                        item["cells"] = entry.value("cells", nlohmann::json());
                        item["levels"] = entry.value("levels", nlohmann::json());
                        item["grid"] = std::move(grid);
                        item["regions"] = entry.value("regions", std::string("none"));
                        list.push_back(std::move(item));
                    }
                }
                if (list.empty()) {
                    // An older server, or none: Skyrim only, as before.
                    const auto key = BglPlaces::rootKey(BglTerrain::TAMRIEL);
                    mapRoots["skyrim"] = key;
                    nlohmann::json cells = nlohmann::json::object();
                    cells["x0"] = BglTerrain::MIN_CELL;
                    cells["y0"] = BglTerrain::MIN_CELL;
                    cells["x1"] = BglTerrain::MAX_CELL - 1;
                    cells["y1"] = BglTerrain::MAX_CELL - 1;
                    nlohmann::json item = nlohmann::json::object();
                    item["id"] = "skyrim";
                    item["name"] = "Skyrim";
                    item["world"] = key;
                    item["cells"] = std::move(cells);
                    item["levels"] = nlohmann::json::array({32, 16, 8, 4});
                    item["regions"] = "holds";
                    list.push_back(std::move(item));
                }
                sendMaps(list.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
            });
        }, LoadEpoch::current());
        if (!queued) {
            // No server: Skyrim only.
            sendMaps("[{\"id\":\"skyrim\",\"name\":\"Skyrim\",\"world\":\"" + BglPlaces::rootKey(BglTerrain::TAMRIEL) +
                     "\",\"cells\":{\"x0\":-96,\"y0\":-96,\"x1\":95,\"y1\":95},\"levels\":[32,16,8,4],\"regions\":\"holds\"}]");
        }
    }

    void BackgroundLifeView::sendMaps(const std::string& argMaps) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto message = "{\"opening\":\"" + std::to_string(opening) + "\",\"maps\":" + argMaps + "}";
            api(prisma)->InteropCall(view, "chimBglSetMaps", message.c_str());
        }
    }

    void BackgroundLifeView::sendTerrain(const std::vector<BglTerrain::Tile>& argTiles) {
        // Tiles are facts of the game's textures, not of an opening; only an open page is sent them.
        if (!prisma || !view || !compatible || !isOpen || generation != latestGeneration.load()) {
            return;
        }
        for (std::size_t start = 0; start < argTiles.size(); start += BglTerrain::MAX_REQUEST) {
            auto tiles = nlohmann::json::array();
            auto missing = nlohmann::json::array();
            auto retry = nlohmann::json::array();
            for (std::size_t i = start; i < argTiles.size() && i < start + BglTerrain::MAX_REQUEST; ++i) {
                const auto& tile = argTiles[i];
                if (tile.retry) {
                    retry.push_back({tile.level, tile.x, tile.y});
                } else if (tile.src.empty()) {
                    missing.push_back({tile.level, tile.x, tile.y});
                } else {
                    tiles.push_back({tile.level, tile.x, tile.y, tile.src});
                }
            }
            const auto message = nlohmann::json{{"opening", std::to_string(opening)}, {"world", BglPlaces::rootKey(argTiles[start].world)},
                {"tiles", std::move(tiles)}, {"missing", std::move(missing)}, {"retry", std::move(retry)}}.dump();
            api(prisma)->InteropCall(view, "chimBglSetTerrain", message.c_str());
        }
    }

    void BackgroundLifeView::sendWrite(std::uint64_t argWrite, const std::string& argOutcome, const std::string& argMessage) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"write", std::to_string(argWrite)},
                {"outcome", argOutcome}, {"message", argMessage}}
                                   .dump();
            api(prisma)->InteropCall(view, "chimBglSetWrite", state.c_str());
        }
    }

    void BackgroundLifeView::sendRun(std::uint64_t argRun, std::int64_t argCharacterId, const std::string& argOutcome, const std::string& argMessage) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"run", std::to_string(argRun)},
                {"id", std::to_string(argCharacterId)}, {"outcome", argOutcome}, {"message", argMessage}}
                                   .dump();
            api(prisma)->InteropCall(view, "chimBglSetRun", state.c_str());
        }
    }

    void BackgroundLifeView::sendHistory(std::uint64_t argRead, const std::string& argStatus, const std::string& argData) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"history", std::to_string(argRead)},
                {"status", argStatus}, {"data", nlohmann::json::parse(argData, nullptr, false)}}
                                   .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            api(prisma)->InteropCall(view, "chimBglSetHistory", state.c_str());
        }
    }

    void BackgroundLifeView::close() {
        // Retire the page receipt before hiding, so delayed answers cannot fill its rows again.
        sendState("closed");
        // No terrain is read from the game once the page is closed; the page asks again when it reopens.
        BglTerrain::cancel();
        ++opening;
        ++request;
        pendingOpen.fetch_add(1);
        if (prisma && view) {
            if (api(prisma)->HasFocus(view)) {
                api(prisma)->Unfocus(view);
            }
            api(prisma)->Hide(view);
        }
        isOpen = false;
        session = {};
        targetActor = 0;
        targetName.clear();
        actorsById.clear();
        rosterIds.clear();
    }

    void BackgroundLifeView::onGameEnding() {
        // Called through the save invalidation callback on the game thread.
        close();
    }
}
