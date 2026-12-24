// Utilities window. See UtilitiesView.h. Built like ChatView: the PrismaUI SDK header needs
// <Windows.h> with the Unicode API, so it is only included here.

#include "ui/UtilitiesView.h"

#include "core/Config.h"
#include "core/Text.h"
#include "core/LoadEpoch.h"
#include "ui/MasterMenuView.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>

namespace chim {
    namespace {
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }
    }

    void UtilitiesView::init(ActionHandler argOnExportVoices, ActionHandler argOnStopVoices, ActionHandler argOnOpen) {
        // The window opens only from the CHIM menu; [Utilities] ToggleKey is no longer listened to.
        onExportVoices = std::move(argOnExportVoices);
        onStopVoices = std::move(argOnStopVoices);
        onOpen = std::move(argOnOpen);

        prisma = UiHost::request();
        if (!prisma) {
            spdlog::warn("utilities_disabled reason=prisma_missing");
            return;
        }
        view = api(prisma)->CreateView(VIEW_PATH, [](PrismaView argView) {
            UiHost::scalePage(argView);
            const auto generation = latestDomGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([generation]() { onDomReady(generation); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            spdlog::error("utilities_disabled reason=view_create_failed path={}", VIEW_PATH);
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        UiHost::bindVrShortcut(view, UiHost::VrShortcut::Utilities, &UtilitiesView::toggle);
        api(prisma)->RegisterJSListener(view, COMMAND_FUNCTION, [](const char* argJson) {
            // Copied before leaving PrismaUI's thread; the page's string is not ours to keep.
            const auto epoch = LoadEpoch::current();
            const auto generation = latestDomGeneration.load();
            UiHost::postFromPageCallback([json = Text::from(argJson), epoch, generation]() { onCommand(json, epoch, generation); });
        });
        spdlog::info("utilities_view_created path={} toggle_key={}", VIEW_PATH, Config::key(Hotkey::UtilitiesToggle));
    }

    void UtilitiesView::onDomReady(std::uint64_t argGeneration) {
        // A replaced page cannot approve itself or deliver a navigation command into a later opening.
        if (argGeneration <= domGeneration || argGeneration != latestDomGeneration.load()) {
            return;
        }
        close();
        domGeneration = argGeneration;
        domReady = true;
        pageChecked = false;
        pageCompatible = false;
        const auto script = std::string(PAGE_CHECK_SCRIPT) + " + '/" + std::to_string(domGeneration) + "'";
        api(prisma)->Invoke(view, script.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                auto answer = result;
                if (answer.size() >= 2 && answer.front() == '"' && answer.back() == '"') {
                    answer = answer.substr(1, answer.size() - 2);
                }
                const auto suffix = "/" + std::to_string(domGeneration);
                if (!answer.ends_with(suffix) || domGeneration != latestDomGeneration.load()) {
                    return;
                }
                pageCompatible = answer.substr(0, answer.size() - suffix.size()) == PAGE_VERSION;
                pageChecked = true;
                if (!pageCompatible) {
                    spdlog::error("utilities_disabled reason=page_version_mismatch expected={} found={}", PAGE_VERSION, result);
                }
            });
        });
    }

    void UtilitiesView::setVoiceExport(const VoiceExportState& argState) {
        // Before the page is ready its functions do not exist yet; the window asks again when it opens.
        if (!prisma || !view || !domReady || !isOpen) {
            return;
        }
        const auto json = nlohmann::json{{"running", argState.running},
            {"total", argState.total},
            {"stored", argState.stored},
            {"failed", argState.failed},
            {"missing", argState.missing},
            {"message", Text::limit(argState.message, 1000)}}
                              .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_VOICE_EXPORT_FUNCTION, json.c_str());
    }

    void UtilitiesView::setLocationActions(ActionHandler argOnExportLocations, ActionHandler argOnStopLocations) {
        // Kept apart from init() so each tool wires its own buttons.
        onExportLocations = std::move(argOnExportLocations);
        onStopLocations = std::move(argOnStopLocations);
    }

    void UtilitiesView::setLocationExport(const LocationExportState& argState) {
        // Same rule as the voice export: nothing is sent before the page is ready.
        if (!prisma || !view || !domReady || !isOpen) {
            return;
        }
        const auto json = nlohmann::json{{"running", argState.running},
            {"total", argState.total},
            {"sent", argState.sent},
            {"stored", argState.stored},
            {"refused", argState.refused},
            {"message", Text::limit(argState.message, 1000)}}
                              .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_LOCATION_EXPORT_FUNCTION, json.c_str());
    }

    void UtilitiesView::setMapTileActions(ActionHandler argOnBuildMapTiles, ActionHandler argOnStopMapTiles) {
        // Kept apart from init() so each tool wires its own buttons.
        onBuildMapTiles = std::move(argOnBuildMapTiles);
        onStopMapTiles = std::move(argOnStopMapTiles);
    }

    void UtilitiesView::setMapTiles(const MapTilesState& argState) {
        // Same rule as the exports: nothing is sent before the page is ready.
        if (!prisma || !view || !domReady || !isOpen) {
            return;
        }
        const auto json = nlohmann::json{{"running", argState.running},
            {"total", argState.total},
            {"done", argState.done},
            {"ready", argState.ready},
            {"missing", argState.missing},
            {"uploaded", argState.uploaded},
            {"refused", argState.refused},
            {"message", Text::limit(argState.message, 1000)}}
                              .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_MAP_TILES_FUNCTION, json.c_str());
    }

    void UtilitiesView::setInitializeActions(ActionHandler argOnInitialize, ActionHandler argOnStopInitialize) {
        // Kept apart from init() so each tool wires its own buttons.
        onInitialize = std::move(argOnInitialize);
        onStopInitialize = std::move(argOnStopInitialize);
    }

    void UtilitiesView::setInitialize(const InitializeState& argState) {
        // Same rule as the exports: nothing is sent before the page is ready.
        if (!prisma || !view || !domReady || !isOpen) {
            return;
        }
        const auto json = nlohmann::json{{"running", argState.running},
            {"step", argState.step},
            {"steps", argState.steps},
            {"message", Text::limit(argState.message, 1000)}}
                              .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_INITIALIZE_FUNCTION, json.c_str());
    }

    void UtilitiesView::setPlaceActions(CreatePlaceHandler argOnCreate, RenamePlaceHandler argOnRename, RemovePlaceHandler argOnRemove) {
        // Kept apart from init() so each tool wires its own buttons.
        onCreatePlace = std::move(argOnCreate);
        onRenamePlace = std::move(argOnRename);
        onRemovePlace = std::move(argOnRemove);
    }

    void UtilitiesView::setNamedPlace(const NamedPlaceState& argState) {
        // Same rule as the exports: nothing is sent before the page is ready. The place ID goes as
        // text, so the page never rounds a large number.
        if (!prisma || !view || !domReady || !isOpen) {
            return;
        }
        const auto json = nlohmann::json{{"busy", argState.busy},
            {"outdoors", argState.outdoors},
            {"has_place", argState.hasPlace},
            {"place_id", std::to_string(argState.placeId)},
            {"name", Text::limit(argState.placeName, 400)},
            {"kind", argState.placeKind},
            {"tags", argState.placeTags},
            {"description", Text::limit(argState.placeDescription, 4000)},
            {"parent", Text::limit(argState.placeParent, 400)},
            {"hold", Text::limit(argState.placeHold, 400)},
            {"bgl_place", argState.bglPlace},
            {"count", argState.count},
            {"limit", argState.limit},
            {"message", Text::limit(argState.message, 1000)}}
                              .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_NAMED_PLACE_FUNCTION, json.c_str());
    }

    void UtilitiesView::setQuestStopAction(ActionHandler argOnStopQuests) {
        // Kept apart from init() so each tool wires its own buttons.
        onStopQuests = std::move(argOnStopQuests);
    }

    void UtilitiesView::setQuestStop(const QuestStopState& argState) {
        // Same rule as the exports: nothing is sent before the page is ready.
        if (!prisma || !view || !domReady || !isOpen) {
            return;
        }
        const auto json = nlohmann::json{{"busy", argState.busy}, {"message", Text::limit(argState.message, 1000)}}
                              .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_QUEST_STOP_FUNCTION, json.c_str());
    }

    void UtilitiesView::toggle() {
        // Ignored while a game menu is open, like the chat key.
        if (isOpen) {
            close();
            return;
        }
        // The CHIM menu pauses the game itself, so the key takes over from it before the pause check.
        if (openFromMenu()) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (ui && ui->GameIsPaused()) {
            return;
        }
        open();
    }

    bool UtilitiesView::openFromMenu(bool argPlaceOnly) {
        // The menu closes first. If this window then cannot open, the game simply goes on.
        if (isOpen || !MasterMenuView::releaseFocus()) {
            return false;
        }
        open(argPlaceOnly);
        return true;
    }

    void UtilitiesView::open(bool argPlaceOnly) {
        // Shows the window with mouse focus; the game pauses while it is open, as with the chat.
        if (!prisma || !view) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM utilities need Magelight UI or PrismaUI.", nullptr, false);
            return;
        }
        UiHost::openWhenReady(view, []() { return pageChecked && domGeneration == latestDomGeneration.load(); },
            [argPlaceOnly]() { openReady(argPlaceOnly); });
    }

    void UtilitiesView::openReady(bool argPlaceOnly) {
        // Recheck the opening conditions after the document has loaded.
        if (!domReady || !pageChecked || domGeneration != latestDomGeneration.load()) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM utilities are still loading.", nullptr, false);
            return;
        }
        if (!pageCompatible) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM utilities files are outdated: reinstall PrismaUI/views/CHIM from this CHIM version.", nullptr, false);
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            return;
        }
        ++openingSequence;
        openEpoch = LoadEpoch::current();
        const auto opening = nlohmann::json{{"opening", std::to_string(openingSequence)}, {"place", argPlaceOnly}}.dump();
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            spdlog::warn("utilities_open_failed reason=focus_refused");
            return;
        }
        isOpen = true;
        api(prisma)->InteropCall(view, SET_OPENING_FUNCTION, opening.c_str());
        if (onOpen) {
            onOpen();
        }
    }

    void UtilitiesView::close() {
        // Retire the old tool before a later wake-up can show its contents. Exports keep running.
        if (prisma && view && isOpen) {
            const auto closed = nlohmann::json{{"opening", std::to_string(openingSequence)}, {"closed", true}}.dump();
            api(prisma)->InteropCall(view, SET_OPENING_FUNCTION, closed.c_str());
        }
        if (prisma && view) {
            api(prisma)->Unfocus(view);
            api(prisma)->Hide(view);
        }
        isOpen = false;
        ++openingSequence;
    }

    void UtilitiesView::onCommand(const std::string& argJson, std::uint64_t argEpoch, std::uint64_t argGeneration) {
        // Commands are data from the page: malformed ones are logged and ignored.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        const auto found = command.is_object() ? command.find("action") : command.end();
        const auto action = command.is_object() && found != command.end() && found->is_string() ? found->get<std::string>() : std::string();
        if (action == "menu" || action == "close") {
            const auto opening = command.find("opening");
            if (!isOpen || argGeneration != domGeneration || argGeneration != latestDomGeneration.load() ||
                opening == command.end() || !opening->is_string() || opening->get<std::string>() != std::to_string(openingSequence)) {
                return;
            }
        }
        if (action == "close") {
            close();
        } else if (action == "menu") {
            // A late second click finds the window closed and does nothing, so the menu never opens
            // over the game by itself.
            if (argEpoch == openEpoch && LoadEpoch::current() == openEpoch && api(prisma)->HasFocus(view) &&
                !ViewSupport::isGameMenuBlocking()) {
                close();
                MasterMenuView::openAfterHandoff();
            }
        } else if (action == "export_voices") {
            if (onExportVoices) {
                onExportVoices();
            }
        } else if (action == "stop_voices") {
            if (onStopVoices) {
                onStopVoices();
            }
        } else if (action == "export_locations") {
            if (onExportLocations) {
                onExportLocations();
            }
        } else if (action == "stop_locations") {
            if (onStopLocations) {
                onStopLocations();
            }
        } else if (action == "build_map_tiles") {
            if (onBuildMapTiles) {
                onBuildMapTiles();
            }
        } else if (action == "stop_map_tiles") {
            if (onStopMapTiles) {
                onStopMapTiles();
            }
        } else if (action == "initialize") {
            if (onInitialize) {
                onInitialize();
            }
        } else if (action == "stop_initialize") {
            if (onStopInitialize) {
                onStopInitialize();
            }
        } else if (action == "stop_ai_quests") {
            // Stopping quests changes server data, so, like the place commands, it is taken only from the
            // window open now, in the load this opening began in. The page asked for a second press first.
            const auto currentEpoch = LoadEpoch::current();
            if (!isOpen || argGeneration != domGeneration || argGeneration != latestDomGeneration.load() || argEpoch != openEpoch ||
                currentEpoch != openEpoch) {
                if (isOpen && argGeneration == domGeneration && argGeneration == latestDomGeneration.load()) {
                    setQuestStop({false, "No quest was stopped: a game was loaded since this window opened. Close and reopen Utilities."});
                }
                return;
            }
            if (onStopQuests) {
                onStopQuests();
            }
        } else if (action == "create_place" || action == "update_place" || action == "remove_place") {
            // Place commands change server data, so they are taken only from the window the player
            // has open now, and their fields must have the right types.
            // argEpoch was read on PrismaUI's thread; a load may have begun before this runs, so the
            // current load must still be the one this opening began in.
            const auto currentEpoch = LoadEpoch::current();
            if (!isOpen || argGeneration != domGeneration || argGeneration != latestDomGeneration.load() || argEpoch != openEpoch ||
                currentEpoch != openEpoch) {
                // Nothing is sent to the server. When the page open now sent it, the game was loaded
                // since this opening, and every later press in it is dropped the same way. A confirmed
                // removal left its question in the status line, so the card is cleared, its buttons are
                // disabled and the player is told to reopen the window, which asks for the place again.
                if (isOpen && argGeneration == domGeneration && argGeneration == latestDomGeneration.load()) {
                    NamedPlaceState dropped;
                    dropped.busy = true;
                    dropped.message = "Nothing was changed: a game was loaded since this window opened. Close and reopen Utilities.";
                    setNamedPlace(dropped);
                }
                return;
            }
            const auto name = command.find("name");
            const auto nameText = name != command.end() && name->is_string() ? name->get<std::string>() : std::string();
            const auto id = command.find("location_id");
            std::int64_t placeId = 0;
            if (id != command.end() && id->is_string()) {
                // Sent as text by the page; anything that is not a whole positive number stays 0.
                const auto text = id->get<std::string>();
                if (!text.empty() && text.size() <= 18 && text.find_first_not_of("0123456789") == std::string::npos) {
                    placeId = std::stoll(text);
                }
            }
            // Types and description: only text is taken; NamedPlaces and the server check them again.
            std::vector<std::string> tags;
            if (const auto list = command.find("tags"); list != command.end() && list->is_array()) {
                for (const auto& tag : *list) {
                    if (tag.is_string() && tags.size() < 32) {
                        tags.push_back(tag.get<std::string>());
                    }
                }
            }
            const auto description = command.find("description");
            const auto descriptionText = description != command.end() && description->is_string() ? description->get<std::string>() : std::string();
            if (action == "create_place") {
                const auto radius = command.find("radius");
                const auto shared = command.find("shared");
                if (onCreatePlace && radius != command.end() && radius->is_number()) {
                    onCreatePlace(nameText, radius->get<double>(), shared != command.end() && shared->is_boolean() && shared->get<bool>(), tags,
                        descriptionText);
                }
            } else if (action == "update_place") {
                // The size is optional; without a number the place keeps its current one.
                const auto radius = command.find("radius");
                const double radiusValue = radius != command.end() && radius->is_number() ? radius->get<double>() : 0.0;
                if (onRenamePlace && placeId > 0) {
                    onRenamePlace(placeId, nameText, radiusValue, tags, descriptionText);
                }
            } else if (onRemovePlace && placeId > 0) {
                onRemovePlace(placeId);
            }
        } else {
            spdlog::warn("utilities_command_ignored action={}", action);
        }
    }
}
