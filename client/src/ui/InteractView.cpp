// Own the Interact page, its opening lifetime, focus, pause and model updates.

#include "ui/InteractView.h"
#include "ui/InteractViewInternal.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "skyrim/ActorCondition.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <algorithm>
#include <array>
#include <charconv>
#include <cmath>
#include <string_view>
#include <system_error>
#include <utility>

namespace chim {
    using interactViewDetail::api;
    using interactViewDetail::isToken;
    using interactViewDetail::pageText;

    namespace {
        // Game menus whose opening takes the screen or pauses the game. Compared by name because the
        // menu listener's thread may not read the UI. PrismaUI's own focus menu is not one of them.
        constexpr std::array<std::string_view, 24> INTERRUPTING_MENUS = {
            RE::MessageBoxMenu::MENU_NAME, RE::Console::MENU_NAME, RE::DialogueMenu::MENU_NAME, RE::LoadingMenu::MENU_NAME,
            RE::MainMenu::MENU_NAME, RE::InventoryMenu::MENU_NAME, RE::ContainerMenu::MENU_NAME, RE::BarterMenu::MENU_NAME,
            RE::GiftMenu::MENU_NAME, RE::MagicMenu::MENU_NAME, RE::FavoritesMenu::MENU_NAME, RE::CraftingMenu::MENU_NAME,
            RE::JournalMenu::MENU_NAME, RE::MapMenu::MENU_NAME, RE::TweenMenu::MENU_NAME, RE::StatsMenu::MENU_NAME,
            RE::LevelUpMenu::MENU_NAME, RE::SleepWaitMenu::MENU_NAME, RE::LockpickingMenu::MENU_NAME, RE::BookMenu::MENU_NAME,
            RE::TrainingMenu::MENU_NAME, RE::TutorialMenu::MENU_NAME, RE::RaceSexMenu::MENU_NAME, RE::CreditsMenu::MENU_NAME};

        // Used when the game has no positive activate distance. The distance is still measured from the player.
        constexpr float FALLBACK_ACTIVATE_REACH = 180.0f;

        constexpr std::size_t MAX_MESSAGE_BYTES = 600;

        // The activate distance the game uses for the crosshair, measured later from the player.
        // A missing or unusable setting falls back to the usual pick length.
        float activateReach() {
            auto* collection = RE::GameSettingCollection::GetSingleton();
            auto* setting = collection ? collection->GetSetting("fActivatePickLength") : nullptr;
            const float value = setting ? setting->GetFloat() : 0.0f;
            return std::isfinite(value) && value > 0.0f ? value : FALLBACK_ACTIVATE_REACH;
        }
    }

    namespace interactViewDetail {
        // The public view header keeps the host pointer opaque.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // True when argText is an id the page will accept: 1 to 64 of its allowed characters.
        bool isToken(std::string_view argText) {
            if (argText.empty() || argText.size() > 64) {
                return false;
            }
            return std::all_of(argText.begin(), argText.end(), [](unsigned char argCharacter) {
                return (argCharacter >= 'A' && argCharacter <= 'Z') || (argCharacter >= 'a' && argCharacter <= 'z') ||
                    (argCharacter >= '0' && argCharacter <= '9') || argCharacter == '_' || argCharacter == '.' || argCharacter == ':' ||
                    argCharacter == '-';
            });
        }

        // Copies argText as plain text the page can show: control bytes are dropped, a broken UTF-8
        // sequence is skipped, and the result is cut on a character boundary then trimmed.
        std::string pageText(std::string_view argText, std::size_t argLimit) {
            std::string result;
            for (std::size_t index = 0; index < argText.size();) {
                const auto lead = static_cast<unsigned char>(argText[index]);
                if (lead < 0x20 || lead == 0x7F) {
                    ++index;
                    continue;
                }
                std::size_t length = 0;
                if (lead < 0x80) {
                    length = 1;
                } else if (lead >= 0xC2 && lead <= 0xDF) {
                    length = 2;
                } else if (lead >= 0xE0 && lead <= 0xEF) {
                    length = 3;
                } else if (lead >= 0xF0 && lead <= 0xF4) {
                    length = 4;
                }
                bool valid = length > 0 && index + length <= argText.size();
                for (std::size_t extra = 1; valid && extra < length; ++extra) {
                    valid = (static_cast<unsigned char>(argText[index + extra]) & 0xC0) == 0x80;
                }
                if (!valid) {
                    ++index;
                    continue;
                }
                if (result.size() + length > argLimit) {
                    break;
                }
                result.append(argText.substr(index, length));
                index += length;
            }
            std::size_t begin = 0;
            while (begin < result.size() && (result[begin] == ' ' || result[begin] == '\t')) {
                ++begin;
            }
            std::size_t end = result.size();
            while (end > begin && (result[end - 1] == ' ' || result[end - 1] == '\t')) {
                --end;
            }
            return result.substr(begin, end - begin);
        }

        // True when argTarget is still the looked-at object: loaded, in the player's cell, and no
        // farther from the player than the activate distance.
        bool withinPlayerReach(RE::TESObjectREFR& argTarget) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || player == &argTarget || player->IsDeleted() || argTarget.IsDeleted() || argTarget.IsDisabled() || !argTarget.Is3DLoaded()) {
                return false;
            }
            const auto* playerCell = player->GetParentCell();
            const auto* targetCell = argTarget.GetParentCell();
            if (!playerCell || playerCell != targetCell) {
                return false;
            }
            const float distance = player->GetPosition().GetDistance(argTarget.GetPosition());
            return std::isfinite(distance) && distance >= 0.0f && distance <= activateReach();
        }
    }

    void InteractView::init() {
        // Without PrismaUI the chooser is never offered. The listener copies the command before the
        // page's buffer goes away, and notes the load and page so a late command can be refused.
        prisma = UiHost::request();
        if (!prisma) {
            spdlog::info("interact_view_disabled reason=prisma_missing");
            return;
        }
        view = api(prisma)->CreateView(VIEW_PATH, [](PrismaView argView) {
            UiHost::scalePage(argView);
            const auto generation = latestDomGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([generation]() { onDomReady(generation); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            spdlog::error("interact_view_disabled reason=view_create_failed path={}", VIEW_PATH);
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        api(prisma)->RegisterJSListener(view, COMMAND_FUNCTION, [](const char* argJson) {
            const auto originEpoch = LoadEpoch::ready();
            const auto generation = latestDomGeneration.load();
            auto json = Text::from(argJson);
            if (json.size() > MAX_COMMAND_BYTES) {
                spdlog::warn("interact_command_ignored reason=too_long");
                return;
            }
            UiHost::postFromPageCallback([json = std::move(json), originEpoch, generation]() { onCommand(json, originEpoch, generation); });
        });
        spdlog::info("interact_view_created path={}", VIEW_PATH);
    }

    void InteractView::onDomReady(std::uint64_t argGeneration) {
        // Only the newest reported load is taken in. A chooser left open over a replaced page is closed
        // without starting an action, and the new page must answer with its version before it can open.
        if (!view || argGeneration <= domGeneration || argGeneration != latestDomGeneration.load()) {
            return;
        }
        if (phase != Phase::Closed) {
            retire("page_reloaded");
        }
        pageCompatible = false;
        domGeneration = argGeneration;
        const auto script = "String(window.chimInteractVersion) + '/" + std::to_string(domGeneration) + "'";
        api(prisma)->Invoke(view, script.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                std::string_view answer = result;
                if (answer.size() >= 2 && answer.front() == '"' && answer.back() == '"') {
                    answer = answer.substr(1, answer.size() - 2);
                }
                const auto slash = answer.rfind('/');
                const auto echoed = slash == std::string_view::npos ? std::string_view() : answer.substr(slash + 1);
                std::uint64_t echoedGeneration = 0;
                const auto parsed = std::from_chars(echoed.data(), echoed.data() + echoed.size(), echoedGeneration);
                if (echoed.empty() || parsed.ec != std::errc() || parsed.ptr != echoed.data() + echoed.size()) {
                    spdlog::warn("interact_page_check_ignored reason=no_generation");
                    return;
                }
                if (echoedGeneration != domGeneration || domGeneration != latestDomGeneration.load()) {
                    spdlog::info("interact_page_check_ignored reason=other_page generation={}", echoedGeneration);
                    return;
                }
                pageCompatible = answer.substr(0, slash) == PAGE_VERSION;
                if (!pageCompatible) {
                    spdlog::error("interact_view_disabled reason=page_version_mismatch expected={} found={}", PAGE_VERSION, result);
                }
            });
        });
    }

    bool InteractView::showChoosing(bool argFilteredEverything, const char* argMessage) {
        // The page rejects the whole model when one row is wrong, so only rows already checked are added.
        nlohmann::json actions = nlohmann::json::array();
        for (const auto& offer : offers) {
            nlohmann::json entry = {{"id", offer.id}, {"label", offer.label}};
            if (!offer.description.empty()) {
                entry["description"] = offer.description;
            }
            actions.push_back(std::move(entry));
        }
        nlohmann::json model = {{"v", 1}, {"requestId", viewRequestId}, {"state", "choosing"}, {"actions", std::move(actions)},
            {"targetKind", InteractRun::targetKindWire(targetBit) ? InteractRun::targetKindWire(targetBit) : "object"},
            {"describe", {{"enabled", describeOffered}, {"maxBytes", InteractRun::MAX_INTENT_BYTES}}}};
        if (!targetLabel.empty()) {
            model["targetLabel"] = targetLabel;
        }
        if (argMessage) {
            model["message"] = argMessage;
        } else if (argFilteredEverything) {
            model["message"] = "This target has actions, but none can be used from Interact.";
        }
        return pushModel(model);
    }

    void InteractView::setPaused(bool argPaused) {
        // A view that already holds the focus takes the new pause flag in place, without a focus event.
        if (prisma && view && api(prisma)->HasFocus(view) && !api(prisma)->Focus(view, argPaused, false)) {
            spdlog::warn("interact_pause_switch_failed paused={}", argPaused);
        }
    }

    void InteractView::showAwaiting() {
        // The page already drew its own waiting line. This replaces it with the same choice.
        nlohmann::json model = {{"v", 1}, {"requestId", viewRequestId}, {"state", "awaiting"}, {"selectedActionId", selectedActionId}};
        if (!targetLabel.empty()) {
            model["targetLabel"] = targetLabel;
        }
        pushModel(model);
    }

    void InteractView::showOutcome(const char* argStatus, const std::string& argMessage) {
        // One outcome for this opening. The status is one of the page's words and the message is the
        // text already chosen for it, cut to what the page will show.
        completionDelivered = true;
        phase = Phase::Result;
        const auto message = pageText(argMessage, MAX_MESSAGE_BYTES);
        nlohmann::json result = {{"status", argStatus}};
        if (!message.empty()) {
            result["message"] = message;
        }
        nlohmann::json model = {{"v", 1}, {"requestId", viewRequestId}, {"state", "result"}, {"result", std::move(result)}};
        if (!targetLabel.empty()) {
            model["targetLabel"] = targetLabel;
        }
        if (isToken(selectedActionId)) {
            model["selectedActionId"] = selectedActionId;
        }
        pushModel(model);
    }

    bool InteractView::pushModel(const nlohmann::json& argModel) {
        // The payload is ASCII JSON, so it is one JavaScript expression. A model the page would
        // reject for size is not sent, and a replaced page is not written.
        if (!prisma || !view || !pageCompatible || domGeneration != latestDomGeneration.load()) {
            return false;
        }
        const auto payload = argModel.dump(-1, ' ', true, nlohmann::json::error_handler_t::replace);
        if (payload.empty() || payload.size() > MAX_MODEL_BYTES) {
            spdlog::warn("interact_model_rejected reason=size");
            return false;
        }
        // PrismaUI uses a function pointer callback. Echo the opening only on refusal so a
        // callback from an older model cannot retire a newer opening.
        const auto stamp = std::to_string(domGeneration) + "/" + std::to_string(openEpoch) + "/" + viewRequestId;
        const auto script = "(() => { try { if (window.chimInteract.setModel(" + payload + ")) return ''; } catch (_) {} return "
            + nlohmann::json(stamp).dump() + "; })()";
        api(prisma)->Invoke(view, script.c_str(), [](const char* argResult) {
            auto refused = Text::from(argResult);
            if (refused.size() >= 2 && refused.front() == '"' && refused.back() == '"') {
                refused = refused.substr(1, refused.size() - 2);
            }
            if (refused.empty()) {
                return;
            }
            UiHost::postFromPageCallback([refused = std::move(refused)]() {
                const auto current = std::to_string(domGeneration) + "/" + std::to_string(openEpoch) + "/" + viewRequestId;
                if (isOpen && domGeneration == latestDomGeneration.load() && refused == current) {
                    retire("model_rejected", false);
                }
            });
        });
        return true;
    }

    void InteractView::onPlayerCellChanged() {
        // The run is cancelled by the service; this view hears about it through the usual settled notice.
        InteractCompositions::get().onPlayerCellChanged();
    }

    void InteractView::close() {
        // The caller's request. An attempt already handed to the registry keeps running. A call from
        // another thread is queued as an SKSE task, and the task does the work without checking the
        // thread again: SKSE can run tasks on a thread other than Main::threadID, and a task that
        // queued itself again would keep the task queue from ever emptying (the game froze on load).
        const auto work = []() {
            if (phase != Phase::Closed) {
                retire("closed");
            }
        };
        if (!ActorCondition::onMainThread()) {
            ViewSupport::onGameThread(work);
            return;
        }
        work();
    }

    void InteractView::onGameEnding() {
        // The old request id is dropped here. Nothing is started again for it. As in close(), the
        // queued task does the work directly and never queues itself again.
        const auto work = []() {
            backgroundPlanId.clear();
            if (phase != Phase::Closed || !attemptId.empty()) {
                retire("game_ending");
            }
        };
        if (!ActorCondition::onMainThread()) {
            ViewSupport::onGameThread(work);
            return;
        }
        work();
    }

    void InteractView::onGameMenuChanged(std::string_view argMenuName, bool argOpening) {
        // Only the event and the atomic count are used on this thread. The task then closes a chooser
        // that was already open when the menu opened, including while the game is paused.
        if (!argOpening || std::find(INTERRUPTING_MENUS.begin(), INTERRUPTING_MENUS.end(), argMenuName) == INTERRUPTING_MENUS.end()) {
            return;
        }
        const auto interruption = menuInterruptions.fetch_add(1) + 1;
        ViewSupport::onGameThread([interruption]() {
            if (phase != Phase::Closed && openInterruptions < interruption) {
                retire("menu");
            }
        });
    }

    void InteractView::retire(const char* argReason, bool argTellPage) {
        // Also used when focus was refused or the page reloaded, so it does not assume the chooser is
        // open. The page is told to close on this same request, then every id from the opening is dropped.
        if (argTellPage && prisma && view && phase != Phase::Closed && !viewRequestId.empty() && pageCompatible &&
            domGeneration == latestDomGeneration.load()) {
            const auto state = nlohmann::json{{"v", 1}, {"requestId", viewRequestId}, {"state", "closed"}}.dump(-1, ' ', true, nlohmann::json::error_handler_t::replace);
            if (state.size() <= MAX_MODEL_BYTES) {
                const auto script = "window.chimInteract.setModel(" + state + ")";
                api(prisma)->Invoke(view, script.c_str(), nullptr);
            }
        }
        if (prisma && view) {
            api(prisma)->Unfocus(view);
            api(prisma)->Hide(view);
        }
        if (phase != Phase::Closed) {
            spdlog::info("interact_closed reason={} request={} attempt={}", argReason, viewRequestId, attemptId);
        }
        // A free-text run that keeps going after the view closes still gets one notification when it settles.
        if (attemptKind == AttemptKind::Plan && phase == Phase::Awaiting && !attemptId.empty() && std::string_view(argReason) != "game_ending") {
            backgroundPlanId = attemptId;
        }
        isOpen = false;
        phase = Phase::Closed;
        viewRequestId.clear();
        attemptId.clear();
        attemptKind = AttemptKind::None;
        selectedActionId.clear();
        targetLabel.clear();
        targetHandle.reset();
        targetFormId = 0;
        targetBit = 0;
        describeOffered = false;
        planRange = 0;
        itemRows.clear();
        magicRows.clear();
        offers.clear();
        openEpoch = 0;
        openInterruptions = 0;
        completionDelivered = false;
    }
}
