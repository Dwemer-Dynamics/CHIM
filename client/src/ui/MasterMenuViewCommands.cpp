// Dispatch CHIM menu commands and own the object selections, worker threads and creator approvals they use.

#include "ui/MasterMenuView.h"
#include "ui/MasterMenuViewInternal.h"

#include "core/AgentRegistry.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/bgl/BglRoster.h"
#include "features/narrator/NarratorObject.h"
#include "features/npcs/CharacterAssets.h"
#include "features/npcs/CharacterCreator.h"
#include "features/npcs/CreatorPreviews.h"
#include "features/npcs/NpcRegistration.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/orders/CompanionOrders.h"
#include "features/references/ReferenceResolver.h"
#include "features/vision/AutoPortraits.h"
#include "net/ApiClient.h"
#include "skyrim/Papyrus.h"
#include "ui/BackgroundLifeView.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/DiariesView.h"
#include "ui/InteractView.h"
#include "ui/PluginsView.h"
#include "ui/StatusHudView.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>
#include <algorithm>
#include <array>
#include <chrono>
#include <exception>
#include <stop_token>
#include <string_view>
#include <thread>
#include <utility>

namespace chim {
    namespace masterMenuViewDetail {
        // The items Make this an NPC offers, in the page's list order: the one under the crosshair when the menu
        // opened first, then named items nearby, nearest first. The type belongs to the narrator feature, so it stays
        // out of the public header. Game thread only.
        std::vector<NarratorObjectSelection> objectNpcChoices;
        // The item the chat handed over and when, for the opening that follows its title press.
        std::optional<NarratorObjectSelection> handedObject;
        std::chrono::steady_clock::time_point handedAt;

        // Game-thread only. Never send the one-use approval back to the HTML page.
        static std::jthread packWorker;
        static bool scanning = false;
        // One write can continue after the wheel closes.
        std::jthread diaryWorker;
        static bool diaryRunning = false;
        static bool profileRefreshPending = false;
        std::jthread draftWorker;
        static bool draftRunning = false;
        std::string creatorTicket;
        static std::string creatorOperation;
        static std::chrono::steady_clock::time_point creatorDeadline;
    }

    using masterMenuViewDetail::api;
    using masterMenuViewDetail::atTitleScreen;
    using masterMenuViewDetail::creatorDeadline;
    using masterMenuViewDetail::creatorOperation;
    using masterMenuViewDetail::creatorTicket;
    using masterMenuViewDetail::diaryRunning;
    using masterMenuViewDetail::diaryWorker;
    using masterMenuViewDetail::draftRunning;
    using masterMenuViewDetail::draftWorker;
    using masterMenuViewDetail::objectNpcChoices;
    using masterMenuViewDetail::packWorker;
    using masterMenuViewDetail::profileRefreshPending;
    using masterMenuViewDetail::scanning;

    namespace {
        // NPC editor tabs the wheel may open; anything else from the page is refused.
        constexpr std::array<std::string_view, 5> NPC_WHEEL_TABS = {"roleplay", "history", "schedules", "info", "actions"};

        // The wheel selection requests one entry. Resolve the exact conversation and destination
        // on the worker, then let the server reject any change between preview and submit.
        std::string writeDiary(const LoadSession& argOrigin, std::int64_t argCharacter, const std::string& argName, std::stop_token argStop) {
            auto body = nlohmann::json{{"playthrough_id", argOrigin.playthroughId}, {"session_id", argOrigin.sessionId},
                {"character_id", argCharacter}};
            const auto preview = ApiClient::get().postDiary(false, body.dump(), argStop);
            const auto& data = preview.body;
            if (preview.status != 200 || !data.is_object() || data.value("type", "") != "diary.preview" ||
                data.value("playthrough_id", "") != argOrigin.playthroughId || data.value("session_id", "") != argOrigin.sessionId ||
                data.value("character_id", 0LL) != argCharacter || !data.contains("entry") || !data.contains("sources") ||
                !data["sources"].is_array() || data["sources"].size() > 64 || data.value("source_fingerprint", "").size() != 64) {
                spdlog::warn("diary_preview_failed status={}", preview.status);
                if (data.is_object() && (data.value("code", "") == "no_diary_connector" || data.value("code", "") == "connector_unusable")) {
                    return "Set up a diary model in CHIM Settings first.";
                }
                return "Could not load the conversation for this diary.";
            }
            if (data["sources"].empty()) {
                return "No recent dialogue. Have a conversation first.";
            }
            const auto alreadyWritten = argName + " already wrote about this conversation.";
            if (!data["entry"].is_null()) {
                return alreadyWritten;
            }
            if (!data.contains("connector_id") || !data["connector_id"].is_number_integer() || !data.contains("connector_host") ||
                !data["connector_host"].is_string() || data["connector_host"].get_ref<const std::string&>().empty()) {
                return "Set up a diary model in CHIM Settings first.";
            }
            if (argStop.stop_requested() || !LoadEpoch::matches(argOrigin)) {
                return {};
            }
            body["source_fingerprint"] = data["source_fingerprint"];
            body["operation_id"] = Uuid::random();
            body["consent"] = true;
            const auto result = ApiClient::get().postDiary(true, body.dump(), argStop);
            if (result.status == 200 && result.body.is_object() && result.body.value("type", "") == "diary.entry" &&
                result.body.contains("created") && result.body["created"].is_boolean()) {
                return result.body["created"].get<bool>() ? argName + " has written a diary entry." : alreadyWritten;
            }
            spdlog::warn("diary_request_failed status={}", result.status);
            const auto code = result.body.is_object() ? result.body.value("code", "") : std::string();
            if (code == "busy") {
                return "Another diary entry is being written.";
            }
            if (code == "stale_source" || code == "stale_load" || code == "no_sources") {
                return "The conversation or game changed. Select Write Diary again.";
            }
            if (code == "no_diary_connector" || code == "connector_unusable") {
                return "Set up a diary model in CHIM Settings first.";
            }
            return code == "provider_failed" ? "The diary model could not write an entry." : "Could not confirm the diary entry. Check Diaries.";
        }
    }

    // Consume a matching approval once, while the same page and load still own focus.
    bool MasterMenuView::consumeCreatorRequest(const std::string& requestId, const std::string& operation) {
        if (!isOpen || !prisma || domGeneration != latestDomGeneration.load() || LoadEpoch::current() != openEpoch ||
            requestId.empty() || requestId != creatorTicket || operation != creatorOperation ||
            std::chrono::steady_clock::now() >= creatorDeadline || !api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
            return false;
        }
        creatorTicket.clear();
        return true;
    }

    void MasterMenuView::onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration) {
        // Commands are data from the page: malformed ones, and those of an earlier opening or page, are
        // logged and ignored without any effect. Only an open menu acts, so a late second click can
        // never reopen a window after the first one already handed the keyboard over.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!command.is_object()) {
            spdlog::warn("master_menu_command_ignored reason=not_json");
            return;
        }
        // Treat missing or non-string fields as malformed, without JSON conversion exceptions.
        const auto readText = [&command](const char* argKey) {
            const auto found = command.find(argKey);
            return found != command.end() && found->is_string() ? found->get<std::string>() : std::string();
        };
        const auto action = readText("action");
        if (action != "creator" && argJson.size() > 8192) {
            return;
        }
        // A window button closes the menu now, while it still owns the keyboard, and opens its window
        // once the menu's pause has lifted. The window's own openFromMenu() runs then, as before.
        const auto handOff = [](const char* argTo, std::function<void()> argOpen) {
            close();
            afterPauseLifts(argTo, [argOpen = std::move(argOpen)]() {
                handingOver = true;
                argOpen();
                handingOver = false;
            });
        };
        if (argGeneration != domGeneration || argGeneration != latestDomGeneration.load()) {
            spdlog::info("master_menu_command_ignored reason=other_page");
            return;
        }
        if (!isOpen || readText("opening") != std::to_string(openingSequence)) {
            spdlog::info("master_menu_command_ignored reason=earlier_opening");
            return;
        }
        if (action == "close") {
            close();
        } else if (startup) {
            // No game actions, arbitrary setting names or save-scoped requests are accepted here.
            if (!atTitleScreen() || !api(prisma)->HasFocus(view) || argOriginEpoch != openEpoch || LoadEpoch::current() != openEpoch) {
                close();
                return;
            }
            if (action == "check") {
                checkConnection();
            } else if (action == "saveApi" || action == "saveSocket") {
                const auto value = command.find("value");
                if (value == command.end() || !value->is_string() || value->get_ref<const std::string&>().size() > 512) {
                    return;
                }
                const auto code = Papyrus::setConfigText(nullptr, action == "saveApi" ? "Connection.ApiUrl" : "Connection.SocketUrl",
                    value->get<std::string>());
                sendConnection(code == 1 ? "Saved. Restart the game to use this address." :
                    code == 0 ? "Could not write chim.ini." : "Invalid address. Use http for the API and ws or http for the socket.");
            }
        } else if (!(action == "wheelSettings" && readText("key").empty()) &&
            (!api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking())) {
            // A visible flag is not proof that this menu still owns input. The NPC wheel reads its settings the
            // moment it shows, before the UI host may report the focus it was just given; closing then made a tap
            // on an NPC flash the wheel shut. That read changes nothing in the game, so it skips this check.
            spdlog::info("master_menu_command_refused reason=no_focus action={}", action);
            close();
        } else if (argOriginEpoch != openEpoch || LoadEpoch::current() != openEpoch) {
            // A menu opened in another game only closes: its buttons never act on the new one.
            spdlog::info("master_menu_command_refused reason=other_game");
            close();
        } else if (npcWheelId != 0 && (action == "wheelSettings" || action == "diaryWrite" || action == "npcUpdate" ||
            action == "npcWait" || action == "npcFollow")) {
            // Bind every request to the actor shown at opening, even if a runtime form was reused.
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(npcWheelId));
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(npcWheelId);
            const auto key = readText("key");
            const auto reply = [argGeneration, opening = openingSequence, key](const nlohmann::json& argData) {
                // A late reply cannot change another opening or a reloaded page.
                if (!isOpen || opening != openingSequence || argGeneration != latestDomGeneration.load() ||
                    argGeneration != domGeneration || openEpoch != LoadEpoch::current()) {
                    return;
                }
                const auto result = nlohmann::json{{"opening", std::to_string(opening)}, {"key", key}, {"settings", argData}}
                    .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                api(prisma)->InteropCall(view, "chimWheelSettings", result.c_str());
            };
            if (!session || !agent || agent->state != Agent::State::MANAGED || agent->sessionId != session->sessionId ||
                agent->characterId <= 0 || readText("id") != std::to_string(agent->characterId) || !actor || actor->IsDeleted() ||
                actor->IsDead() || !actor->HasKeywordString("ActorTypeNPC") ||
                (agent->actorHandle != 0 && agent->actorHandle != actor->GetHandle().native_handle()) ||
                (ReferenceResolver::isRuntimeForm(npcWheelId) && agent->name != Text::from(actor->GetDisplayFullName()))) {
                if (action != "wheelSettings") {
                    close();
                    RE::SendHUDMessage::ShowHUDMessage("That character is no longer available.", nullptr, false);
                } else {
                    reply(nullptr);
                }
                return;
            }
            if (action == "npcWait" || action == "npcFollow") {
                const bool wait = action == "npcWait";
                const auto verb = wait ? CompanionOrderCommand::Verb::WAIT : CompanionOrderCommand::Verb::FOLLOW;
                const auto name = Text::limit(Text::from(actor->GetDisplayFullName()), 128);
                const bool queued = CompanionOrders::get().queuePlayerOrder(*actor, verb, *session);
                close();
                const auto notice = name + (queued ? (wait ? " will wait here." : " will follow you.") : " can't take that order right now.");
                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
                return;
            }
            if (action == "npcUpdate") {
                const auto name = Text::limit(Text::from(actor->GetDisplayFullName()), 128);
                const auto character = agent->characterId;
                close();
                if (profileRefreshPending) {
                    RE::SendHUDMessage::ShowHUDMessage("A profile request is already pending.", nullptr, false);
                    return;
                }
                // The server queues the biography worker. Acceptance does not mean the profile has changed.
                profileRefreshPending = ApiClient::get().refreshNpcProfile(character, session->playthroughId, session->sessionId,
                    session->localEpoch, [origin = *session, character, name](const ApiResponse& argResponse) {
                        const auto& data = argResponse.body;
                        const bool accepted = argResponse.status == 202 && data.contains("item") && data["item"].contains("character_id") &&
                            data["item"]["character_id"] == character;
                        std::string notice = "Could not queue the profile update.";
                        if (accepted) {
                            notice = "Profile update queued for " + name + ".";
                        } else if (!argResponse.withdrawn) {
                            spdlog::warn("wheel_profile_refresh_failed status={}", argResponse.status);
                            const auto reason = data.contains("reason") && data["reason"].is_string() ? data["reason"].get<std::string>() : std::string();
                            if (reason == "disabled" || reason == "not_dynamic") {
                                notice = "Dynamic profiles are off for " + name + ".";
                            } else if (reason == "profile_locked") {
                                notice = name + "'s profile is locked.";
                            } else if (reason == "no_connector" || reason == "no_fields") {
                                notice = "Check the dynamic profile model and fields in CHIM Settings.";
                            }
                        }
                        ViewSupport::onGameThread([origin, notice = std::move(notice)]() {
                            profileRefreshPending = false;
                            if (LoadEpoch::matches(origin)) {
                                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
                            }
                        });
                    });
                if (!profileRefreshPending) {
                    RE::SendHUDMessage::ShowHUDMessage("Could not send the profile request.", nullptr, false);
                }
                return;
            }
            if (action == "diaryWrite") {
                const auto name = Text::limit(Text::from(actor->GetDisplayFullName()), 128);
                const auto character = agent->characterId;
                close();
                if (diaryRunning) {
                    RE::SendHUDMessage::ShowHUDMessage("Another diary entry is being written.", nullptr, false);
                    return;
                }
                try {
                    diaryRunning = true;
                    diaryWorker = std::jthread([origin = *session, character, name](std::stop_token stop) {
                        std::string notice;
                        try {
                            notice = writeDiary(origin, character, name, stop);
                        } catch (const std::exception&) {
                            notice = "Could not confirm the diary entry. Check Diaries.";
                        }
                        ViewSupport::onGameThread([origin, stop, notice = std::move(notice)]() {
                            diaryRunning = false;
                            if (!stop.stop_requested() && LoadEpoch::matches(origin)) {
                                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
                            }
                        });
                    });
                    RE::SendHUDMessage::ShowHUDMessage("Writing diary entry...", nullptr, false);
                } catch (const std::exception&) {
                    diaryRunning = false;
                    RE::SendHUDMessage::ShowHUDMessage("Could not start the diary request.", nullptr, false);
                }
                return;
            }
            const auto path = "/api/v1/edit/npc/" + std::to_string(agent->characterId);
            const auto receive = [reply, key, origin = *session](const ApiResponse& argResponse) {
                // Older servers may return the whole catalog. Never forward that to the wheel.
                const auto& body = argResponse.body;
                const bool valid = argResponse.status == 200 && body.contains("wheel") &&
                    (body["wheel"].is_null() || (body["wheel"].is_object() && body["wheel"].size() == 8 && body["wheel"].dump().size() <= 2048));
                if (!valid) {
                    spdlog::warn("npc_wheel_settings_failed status={}", argResponse.status);
                }
                ViewSupport::onGameThread([reply, origin, key, data = valid ? nlohmann::json{{"wheel", body["wheel"]}} : nlohmann::json(nullptr)]() {
                    if (LoadEpoch::matches(origin)) {
                        if (key == "bgl.enabled" && !data.is_null()) {
                            BglRoster::synchronize();
                        }
                        reply(data);
                    }
                });
            };
            if (key.empty()) {
                if (!ApiClient::get().get(path + "/settings?wheel=1", receive, session->localEpoch)) {
                    reply(nullptr);
                }
                return;
            }
            // Only these eight fields can be written. Never accept a path or arbitrary record from the page.
            if (!command.contains("on") || !command.contains("expected")) {
                reply(nullptr);
                return;
            }
            const auto& value = command["on"];
            const auto& expected = command["expected"];
            if (!value.is_boolean()) {
                reply(nullptr);
                return;
            }
            auto target = path;
            nlohmann::json body;
            if (key == "dynamic_profile" && (expected.is_null() || expected == 0 || expected == 1)) {
                body = {{"dynamic_profile", value.get<bool>() ? 1 : 0}, {"expected_dynamic_profile", expected}};
            } else if (key == "individual_memory_enabled" && expected.is_boolean()) {
                body = {{"individual_memory_enabled", value}, {"expected_individual_memory_enabled", expected}};
            } else if ((key == "bgl.enabled" || key == "diary.auto.enabled" || key == "dialogue.private_thoughts.enabled" ||
                key == "memory.middle_term.enabled" || key == "memory.compact_scene_history" || key == "dialogue.auto_greeting.enabled") &&
                expected.is_string() && expected.get_ref<const std::string&>().size() == 64) {
                target += "/settings/" + key;
                body = {{"present", true}, {"value", value}, {"expected", expected}};
            } else {
                reply(nullptr);
                return;
            }
            if (!ApiClient::get().patch(target + "?wheel=1", std::move(body), receive, session->localEpoch,
                    [origin = *session]() { return LoadEpoch::matches(origin); })) {
                reply(nullptr);
            }
        } else if (action == "creatorBack") {
            draftWorker.request_stop();
            creatorTicket.clear();
            CreatorPreviews::get().reset();
        } else if (action == "creatorPreview") {
            // Phantasm pictures for the creator; only answers for this opening and page reach the view.
            CreatorPreviews::get().handle(command, [argGeneration, opening = openingSequence](const char* argFunction, const nlohmann::json& argData) {
                if (!isOpen || opening != openingSequence || argGeneration != latestDomGeneration.load() || argGeneration != domGeneration) {
                    return;
                }
                const auto json = argData.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                api(prisma)->InteropCall(view, argFunction, json.c_str());
            });
        } else if (action == "creator") {
            // One fixed API destination. Only an answer for this opening and load reaches the view.
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            const auto operation = readText("operation");
            const auto sequence = readText("sequence");
            if (sequence.empty() || sequence.size() > 20 || !command.contains("payload") || !command["payload"].is_object()) {
                return;
            }
            const auto ticket = Uuid::random();
            const auto reply = [sequence, argGeneration, opening = openingSequence, ticket](int status, const nlohmann::json& body) {
                if (creatorTicket == ticket) {
                    creatorTicket.clear();
                }
                if (!isOpen || opening != openingSequence || argGeneration != latestDomGeneration.load() ||
                    argGeneration != domGeneration || openEpoch != LoadEpoch::current()) {
                    return;
                }
                const auto result = nlohmann::json{{"opening", std::to_string(opening)}, {"sequence", sequence},
                    {"status", status}, {"body", body}}.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                api(prisma)->InteropCall(view, "chimCreatorReply", result.c_str());
            };
            if (!session) {
                reply(409, {{"error", "Load a game and connect to CHIM first."}});
                return;
            }
            if (operation == "create" || operation == "save" || operation == "spawn" || operation == "generate") {
                if (!creatorTicket.empty() && creatorDeadline > std::chrono::steady_clock::now()) {
                    reply(409, {{"error", "Wait for the previous character request."}});
                    return;
                }
                creatorTicket = ticket;
                creatorOperation = operation;
                creatorDeadline = std::chrono::steady_clock::now() + std::chrono::seconds(15);
            }
            nlohmann::json body{{"operation", operation}, {"payload", command["payload"]}, {"request_id", ticket},
                {"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}};
            const bool scan = operation == "catalog" && command["payload"].empty();
            if (!scan && operation != "list" && operation != "state" && !CharacterCreator::assets().empty()) {
                body["assets"] = CharacterCreator::assets();
            }
            if (operation == "generate") {
                // Keep the ordinary request queue free while the model drafts the profile.
                if (draftRunning) {
                    reply(409, {{"error", "Wait for the previous generation to finish."}});
                    return;
                }
                auto* player = RE::PlayerCharacter::GetSingleton();
                auto* location = player ? player->GetCurrentLocation() : nullptr;
                if (location && location->GetName()) {
                    body["location"] = location->GetName();
                }
                try {
                    draftRunning = true;
                    draftWorker = std::jthread([reply, origin = *session, data = body.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace)](std::stop_token stop) {
                        ApiResponse response;
                        try {
                            response = ApiClient::get().postCharacterDraft(data, stop);
                        } catch (const std::exception&) {
                            response.status = 0;
                        }
                        ViewSupport::onGameThread([reply, origin, stop, response = std::move(response)]() {
                            draftRunning = false;
                            if (!stop.stop_requested() && LoadEpoch::matches(origin)) {
                                reply(response.status, response.body);
                            }
                        });
                    });
                } catch (const std::exception&) {
                    draftRunning = false;
                    reply(503, {{"error", "Could not start character generation."}});
                }
                return;
            }
            const auto send = [origin = *session, reply](const nlohmann::json& body) {
                const bool queued = ApiClient::get().post("/api/v1/edit/npc/creator", body,
                    [reply, origin](const ApiResponse& response) {
                        ViewSupport::onGameThread([reply, origin, status = response.status, data = response.body]() {
                            if (LoadEpoch::matches(origin)) {
                                reply(status, data);
                            }
                        });
                    }, origin.localEpoch);
                if (!queued) {
                    reply(503, {{"error", "CHIM is busy. Try again."}});
                }
            };
            // Scan only when the editor asks for the full catalog, never on each search keystroke.
            if (!scan) {
                send(body);
                return;
            }
            if (scanning) {
                reply(409, {{"error", "Asset scan in progress. Reopen the creator shortly."}});
                return;
            }
            try {
                scanning = true;
                packWorker = std::jthread([send, body, origin = *session, opening = openingSequence, argGeneration]() {
                    unsigned skipped = 0;
                    std::vector<CharacterAssets::Pack> packs;
                    try {
                        packs = CharacterAssets::scan("Data/CHIM/CharacterAssets", skipped);
                    } catch (const std::exception&) {
                        packs.push_back({"CharacterAssets", {}, "Cannot scan folder. Check file access."});
                    }
                    ViewSupport::onGameThread([send, body, origin, opening, argGeneration, skipped, packs = std::move(packs)]() {
                        scanning = false;
                        if (!isOpen || opening != openingSequence || argGeneration != domGeneration ||
                            argGeneration != latestDomGeneration.load() || !LoadEpoch::matches(origin)) {
                            return;
                        }
                        CharacterCreator::resolveAssets(packs);
                        auto request = body;
                        request["assets"] = CharacterCreator::assets();
                        request["assets"]["skippedPacks"] = skipped;
                        // Installed mod armour and outfits travel only with the full scan; the server keeps them per scan.
                        request["detected"] = CharacterCreator::detected();
                        send(request);
                    });
                });
            } catch (const std::exception&) {
                scanning = false;
                reply(503, {{"error", "Could not start asset scan."}});
            }
        } else if (action == "player") {
            handOff("player", []() { BrowserView::openFromMenu(BrowserView::Page::PLAYER); });
        } else if (action == "chat") {
            handOff("chat", []() { ChatView::openFromMenu(); });
        } else if (action == "utilities") {
            handOff("utilities", []() { UtilitiesView::openFromMenu(); });
        } else if (action == "customLocation") {
            handOff("custom_location", []() { UtilitiesView::openFromMenu(true); });
        } else if (action == "browserHome") {
            // The server home page opens in the in-game browser, like the other server pages.
            handOff("browser_home", []() { BrowserView::openFromMenu(BrowserView::Page::HOME); });
        } else if (action == "plugins") {
            handOff("plugins", []() { PluginsView::openFromMenu(); });
        } else if (action == "diaries") {
            handOff("diaries", []() { DiariesView::openFromMenu(); });
        } else if (action == "backgroundLife") {
            handOff("background_life", []() { BackgroundLifeView::openFromMenu(); });
        } else if (action == "npcBackgroundLife" && npcWheelId != 0) {
            handOff("background_life", [actorId = npcWheelId]() { BackgroundLifeView::openFromMenu(actorId); });
        } else if (action == "contextCorner" || action == "infoHudCorner") {
            const auto value = readText("value");
            if (value.size() != 1 || value.front() < '0' || value.front() > '3') {
                return;
            }
            const bool context = action == "contextCorner";
            const auto code = Papyrus::setConfigNumber(nullptr, context ? "Chat.ContextCorner" : "Menu.InfoHudCorner",
                static_cast<float>(value.front() - '0'));
            // The HUD polls the saved positions. The passive viewer needs a push without changing visibility.
            if (code == 1 && context) {
                ChatView::setContextVisible(ChatView::isContextVisible());
            }
            sendState(code != 1);
        } else if (action == "infoHud") {
            // A passive display: the menu stays open and shows the new state.
            StatusHudView::toggleFromMenu();
            sendState();
        } else if (action == "interact") {
            handOff("interact", []() {
                if (releaseFocus()) {
                    InteractView::openFromCurrentCrosshair();
                }
            });
        } else if (action == "npcTab") {
            // The NPC wheel: CHIM Settings opens on one tab of the wheel's NPC editor. The tab is checked here.
            const auto tab = readText("tab");
            if (npcWheelId == 0 || std::find(NPC_WHEEL_TABS.begin(), NPC_WHEEL_TABS.end(), tab) == NPC_WHEEL_TABS.end()) {
                spdlog::warn("master_menu_command_ignored reason=bad_npc_tab");
                return;
            }
            handOff("npc_editor", [actorId = npcWheelId, tab]() { ConfigManagerView::openNpcEditorFromKey(actorId, tab); });
        } else if (action == "npcActivate" || action == "npcDeactivate") {
            // A delayed wheel command must never toggle the NPC in the opposite direction.
            const auto actor = wheelActor.get();
            close();
            if (!actor || actor->IsDeleted() || actor->IsDead()) {
                RE::SendHUDMessage::ShowHUDMessage("CHIM: that NPC is no longer available.", nullptr, false);
                return;
            }
            const auto direction = action == "npcDeactivate" ? NpcRegistration::ManualAction::DISABLE : NpcRegistration::ManualAction::ENABLE;
            NpcRegistration::activateManually(actor.get(), direction);
        } else if (action == "npcPortrait") {
            // The NPC wheel's New portrait: the menu closes and the headshot is taken once the game runs again.
            auto* actor = npcWheelId != 0 ? RE::TESForm::LookupByID<RE::Actor>(npcWheelId) : nullptr;
            close();
            if (!actor || actor->IsDeleted() || !AutoPortraits::available()) {
                RE::SendHUDMessage::ShowHUDMessage("CHIM: a new portrait needs Phantasm and the NPC nearby.", nullptr, false);
                return;
            }
            AutoPortraits::get().requestRefresh(ReferenceResolver::toRid(actor->GetFormID()));
        } else if (action == "settings") {
            handOff("settings", []() { ConfigManagerView::openFromMenu(); });
        } else if (action == "objectNpcCreate") {
            // The list position the page chose; anything but a whole number in the list is refused by createObjectNpc.
            const auto item = command.find("item");
            const auto index = item != command.end() && item->is_number_unsigned() ? item->get<std::size_t>() : objectNpcChoices.size();
            const auto isPrivate = command.find("private");
            createObjectNpc(readText("name"), readText("bio"), readText("voice"), isPrivate != command.end() && isPrivate->is_boolean() &&
                isPrivate->get<bool>(), index);
        } else if (action == "context") {
            // Only the passive viewer is shown or hidden; the menu stays open and shows the new state.
            ChatView::setContextVisible(!ChatView::isContextVisible());
            sendState();
        } else {
            spdlog::warn("master_menu_command_ignored reason=unknown_action");
        }
    }

    void MasterMenuView::createObjectNpc(const std::string& argName, const std::string& argBio, const std::string& argVoice, bool argPrivate,
        std::size_t argIndex) {
        // The item chosen from the list noted at opening is checked again now. A listed item need not be the one under
        // the crosshair.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || argIndex >= objectNpcChoices.size()) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: aim at one item, then open the CHIM menu to make it an NPC.", nullptr, false);
            return;
        }
        const auto target = objectNpcChoices[argIndex];
        if (!NarratorObject::revalidate(target, true)) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: aim at one item, then open the CHIM menu to make it an NPC.", nullptr, false);
            return;
        }
        const auto problem = ObjectNpcs::create(*session, target.binding, argName, argBio, argPrivate, argVoice);
        if (!problem.empty()) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + problem).c_str(), nullptr, false);
            return;
        }
        close();
        RE::SendHUDMessage::ShowHUDMessage(("CHIM: making " + argName + " an NPC...").c_str(), nullptr, false);
    }
}
