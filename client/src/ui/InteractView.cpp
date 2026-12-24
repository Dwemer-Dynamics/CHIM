// Interact chooser. See InteractView.h. The PrismaUI SDK header needs <Windows.h> with the Unicode
// API, so it is included only here.

#include "ui/InteractView.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/interact/InteractCompositions.h"
#include "features/interact/InteractEffects.h"
#include "features/interact/InteractExecutors.h"
#include "features/interact/InteractPower.h"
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
    namespace {
        // The SDK stays in this file. The view stores only its opaque pointer.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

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
        // The descriptor has no separate label, so its description is the row's only text.
        constexpr std::size_t MAX_DESCRIPTION_BYTES = 280;
        constexpr std::size_t MAX_TARGET_BYTES = 96;
        constexpr std::size_t MAX_MESSAGE_BYTES = 600;
        // Page ids for composition rows. The page sees only this prefix and a row number, so it can never
        // name a server composition id or revision of its own.
        constexpr std::string_view COMPOSITION_ROW_PREFIX = "composition.";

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

        // The activate distance the game uses for the crosshair, measured later from the player.
        // A missing or unusable setting falls back to the usual pick length.
        float activateReach() {
            auto* collection = RE::GameSettingCollection::GetSingleton();
            auto* setting = collection ? collection->GetSetting("fActivatePickLength") : nullptr;
            const float value = setting ? setting->GetFloat() : 0.0f;
            return std::isfinite(value) && value > 0.0f ? value : FALLBACK_ACTIVATE_REACH;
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

        // True when this slice's fixed value sits inside the bounds the action declared.
        bool acceptsFixedValue(const InteractActions::Descriptor& argDescriptor) {
            if (!std::isfinite(argDescriptor.minValue) || !std::isfinite(argDescriptor.maxValue) ||
                InteractView::FIXED_VALUE < argDescriptor.minValue || InteractView::FIXED_VALUE > argDescriptor.maxValue) {
                return false;
            }
            return !argDescriptor.wholeNumber || std::floor(InteractView::FIXED_VALUE) == InteractView::FIXED_VALUE;
        }

        // A string field, or empty when the field is missing or not a string. Nothing is converted.
        std::string readString(const nlohmann::json& argJson, const char* argKey) {
            const auto found = argJson.find(argKey);
            return found != argJson.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The log word for a beginPlayerAction result.
        const char* beginName(InteractActions::BeginResult::Code argCode) {
            switch (argCode) {
            case InteractActions::BeginResult::Code::STARTED:
                return "started";
            case InteractActions::BeginResult::Code::NOT_ON_GAME_THREAD:
                return "not_game_thread";
            case InteractActions::BeginResult::Code::NOT_READY:
                return "not_ready";
            case InteractActions::BeginResult::Code::BUSY:
                return "busy";
            case InteractActions::BeginResult::Code::UNKNOWN_ACTION:
                return "unknown_action";
            case InteractActions::BeginResult::Code::HANDLER_UNAVAILABLE:
                return "handler_unavailable";
            case InteractActions::BeginResult::Code::TARGET_INELIGIBLE:
                return "target_ineligible";
            case InteractActions::BeginResult::Code::ITEM_MISMATCH:
                return "item_mismatch";
            case InteractActions::BeginResult::Code::VALUE_REJECTED:
                return "value_rejected";
            case InteractActions::BeginResult::Code::DISPATCH_FAILED:
                return "dispatch_failed";
            }
            return "refused";
        }

        // A fixed sentence for a start that stored no completion. It names no target and no value.
        const char* refusalMessage(InteractActions::BeginResult::Code argCode) {
            switch (argCode) {
            case InteractActions::BeginResult::Code::BUSY:
                return "Another action is already running.";
            case InteractActions::BeginResult::Code::NOT_READY:
            case InteractActions::BeginResult::Code::NOT_ON_GAME_THREAD:
                return "Interact actions are not available right now.";
            case InteractActions::BeginResult::Code::UNKNOWN_ACTION:
                return "That action is no longer offered.";
            case InteractActions::BeginResult::Code::VALUE_REJECTED:
            case InteractActions::BeginResult::Code::ITEM_MISMATCH:
                return "That action does not take this choice.";
            case InteractActions::BeginResult::Code::TARGET_INELIGIBLE:
                return "That target can no longer take this action.";
            case InteractActions::BeginResult::Code::HANDLER_UNAVAILABLE:
            case InteractActions::BeginResult::Code::DISPATCH_FAILED:
            case InteractActions::BeginResult::Code::STARTED:
                return "The action could not be started.";
            }
            return "The action could not be started.";
        }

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

        // The log word for an InteractCompositions::begin result.
        const char* compositionBeginName(InteractCompositions::BeginResult::Code argCode) {
            switch (argCode) {
            case InteractCompositions::BeginResult::Code::Started:
                return "started";
            case InteractCompositions::BeginResult::Code::Busy:
                return "busy";
            case InteractCompositions::BeginResult::Code::Unavailable:
                return "unavailable";
            case InteractCompositions::BeginResult::Code::Stale:
                return "stale";
            case InteractCompositions::BeginResult::Code::Rejected:
                return "rejected";
            case InteractCompositions::BeginResult::Code::NotOnGameThread:
                return "not_game_thread";
            }
            return "refused";
        }

        // A fixed sentence for a composition that did not start. Nothing was applied in any of these cases.
        const char* compositionRefusalMessage(InteractCompositions::BeginResult::Code argCode) {
            switch (argCode) {
            case InteractCompositions::BeginResult::Code::Busy:
                return "Another action is already running.";
            case InteractCompositions::BeginResult::Code::Stale:
                return "That choice changed on the server. Open Interact again to see the current list.";
            case InteractCompositions::BeginResult::Code::Rejected:
                return "That target can no longer take this action.";
            case InteractCompositions::BeginResult::Code::Unavailable:
            case InteractCompositions::BeginResult::Code::NotOnGameThread:
            case InteractCompositions::BeginResult::Code::Started:
                return "Interact actions are not available right now.";
            }
            return "Interact actions are not available right now.";
        }

        // The word shown for one composition effect. An effect this build does not name shows nothing.
        const char* effectWord(std::string_view argEffect) {
            if (argEffect == "heal") {
                return "Health";
            }
            if (argEffect == "restore_stamina") {
                return "Stamina";
            }
            if (argEffect == "restore_magicka") {
                return "Magicka";
            }
            return nullptr;
        }

        // A listed amount as the shortest decimal with at most two places, such as "50", "12.5" or "33.33".
        // Whole values show no decimal point, and a fraction is never rounded to a whole point.
        std::string amountText(double argValue) {
            std::array<char, 32> buffer{};
            const auto written = std::to_chars(buffer.data(), buffer.data() + buffer.size(), argValue, std::chars_format::fixed, 2);
            if (written.ec != std::errc()) {
                return {};
            }
            std::string text(buffer.data(), written.ptr);
            if (const auto point = text.find('.'); point != std::string::npos) {
                const auto last = text.find_last_not_of('0');
                text.erase(last == point ? point : last + 1);
            }
            return text == "-0" ? std::string("0") : text;
        }

        // The row text under a composition label, such as "Health +50, Stamina +12.5". Values are the listed
        // ones with up to two decimal places. Empty when no step has a known effect.
        std::string compositionSummary(const InteractRun::ListedComposition& argComposition) {
            std::string summary;
            for (const auto& step : argComposition.steps) {
                const char* word = effectWord(step.effect);
                const auto amount = std::isfinite(step.value) ? amountText(step.value) : std::string();
                if (!word || amount.empty()) {
                    continue;
                }
                if (!summary.empty()) {
                    summary += ", ";
                }
                summary += word;
                summary += " +";
                summary += amount;
            }
            return summary;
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

        // True for 1 to 1000 bytes of valid UTF-8 with no control byte other than a line break.
        bool intentOk(std::string_view argText) {
            if (argText.empty() || argText.size() > InteractRun::MAX_INTENT_BYTES) {
                return false;
            }
            for (std::size_t index = 0; index < argText.size();) {
                const auto lead = static_cast<unsigned char>(argText[index]);
                if (lead == 0x0A) {
                    ++index;
                    continue;
                }
                if (lead < 0x20 || lead == 0x7F) {
                    return false;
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
                if (length == 0 || index + length > argText.size()) {
                    return false;
                }
                for (std::size_t extra = 1; extra < length; ++extra) {
                    if ((static_cast<unsigned char>(argText[index + extra]) & 0xC0) != 0x80) {
                        return false;
                    }
                }
                index += length;
            }
            constexpr std::string_view BLANK = " \t\n";
            return argText.find_first_not_of(BLANK) != std::string_view::npos;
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

    bool InteractView::openFromCurrentCrosshair(bool argQuietWhenBusy) {
        // The crosshair and the registry are game-thread data. A call from anywhere else opens nothing.
        // Every refusal happens before the page is shown. The menu count is read first, so a menu that
        // opens during the checks is either seen here or counted against this opening.
        if (!ActorCondition::onMainThread()) {
            spdlog::warn("interact_not_opened reason=not_game_thread");
            return false;
        }
        const auto interruptionsBefore = menuInterruptions.load();
        auto* ui = RE::UI::GetSingleton();
        auto* input = RE::BSInputDeviceManager::GetSingleton();
        const char* refusal = nullptr;
        if (!prisma || !view) {
            refusal = "no_view";
        } else if (!pageCompatible || domGeneration != latestDomGeneration.load()) {
            refusal = "page_not_ready";
        } else if (isOpen || phase != Phase::Closed) {
            refusal = "busy";
        } else if (LoadEpoch::ready() == 0 || !LoadEpoch::isReady(LoadEpoch::ready())) {
            refusal = "no_game";
        // On VR IsGamepadEnabled() reads a device pointer that is not a device there and crashes.
        } else if (!input || (!REL::Module::IsVR() && input->IsGamepadEnabled() && !UiHost::supportsGamepad(view))) {
            refusal = "gamepad";
        } else if (!ui || ui->GameIsPaused() || ViewSupport::isGameMenuBlocking() || api(prisma)->HasAnyActiveFocus()) {
            refusal = "screen_in_use";
        }
        if (refusal) {
            spdlog::info("interact_not_opened reason={}", refusal);
            const std::string_view reason(refusal);
            if (argQuietWhenBusy && (reason == "screen_in_use" || reason == "busy")) {
                return false;
            }
            if (reason == "no_game") {
                RE::SendHUDMessage::ShowHUDMessage("Load a game before using Interact.", nullptr, false);
            } else if (reason == "gamepad") {
                RE::SendHUDMessage::ShowHUDMessage("Interact needs the keyboard and mouse.", nullptr, false);
            } else {
                RE::SendHUDMessage::ShowHUDMessage("Interact is unavailable.", nullptr, false);
            }
            return false;
        }

        // The Describe box needs interact_plan, interact.enabled and interact.freetext on this connection.
        const auto planConfig = InteractPower::get().config();
        const bool describe = planConfig && planConfig->enabled && planConfig->freetext && ServerHandshake::get().interactPlanGeneration().has_value();
        // The chooser is the Describe box alone, so without it there is nothing to open.
        if (!describe) {
            spdlog::info("interact_not_opened reason=freetext_off");
            RE::SendHUDMessage::ShowHUDMessage("Interact needs free-text Interact turned on in the CHIM server's settings.", nullptr, false);
            return false;
        }
        const int range = planConfig->maxRange;

        // The handle is copied now. Later frames may aim elsewhere; this opening keeps this one.
        // Crosshair first, then scenery within the range, then the player.
        const auto chosen = InteractSnapshot::choose(range);
        const bool fromCrosshair = chosen && std::string_view(chosen->source) == "crosshair";
        if (!chosen || (!describe && !fromCrosshair)) {
            spdlog::info("interact_not_opened reason=no_target");
            RE::SendHUDMessage::ShowHUDMessage("Look at something to interact with.", nullptr, false);
            return false;
        }
        auto* reference = InteractExecutors::resolve(chosen->handle, chosen->formId, chosen->bit);
        if (!reference) {
            spdlog::info("interact_not_opened reason=no_target");
            RE::SendHUDMessage::ShowHUDMessage("Look at something to interact with.", nullptr, false);
            return false;
        }
        const bool inReach = fromCrosshair && withinPlayerReach(*reference);
        if (!describe && !inReach) {
            spdlog::info("interact_not_opened reason=out_of_reach form={:08X}", reference->GetFormID());
            RE::SendHUDMessage::ShowHUDMessage("That is out of reach.", nullptr, false);
            return false;
        }

        // eligible decides the kind and the item rule. This slice then keeps only actions that accept
        // the fixed value, and shows at most the page's own limit. The description is shown once, as
        // the row's text, so a shortened copy of it is never repeated above the full one.
        // Plugin actions and compositions stay activate-reach offers on the crosshair reference.
        std::vector<InteractActions::Descriptor> registered;
        if (inReach) {
            registered = InteractActions::get().eligible(reference, false);
        }
        bool omittedForValue = false;
        std::vector<Offer> nextOffers;
        for (const auto& descriptor : registered) {
            if (!isToken(descriptor.id) || !acceptsFixedValue(descriptor)) {
                omittedForValue = omittedForValue || !acceptsFixedValue(descriptor);
                continue;
            }
            auto label = pageText(descriptor.description, MAX_DESCRIPTION_BYTES);
            if (label.empty()) {
                continue;
            }
            Offer offer;
            offer.id = descriptor.id;
            offer.label = std::move(label);
            nextOffers.push_back(std::move(offer));
            if (nextOffers.size() == InteractActions::MAX_LISTED) {
                break;
            }
        }
        if (inReach) {
            addCompositionOffers(*reference, nextOffers);
        }

        const auto requestId = Uuid::random();
        if (!isToken(requestId)) {
            spdlog::warn("interact_not_opened reason=request_id");
            return false;
        }
        viewRequestId = requestId;
        attemptId.clear();
        attemptKind = AttemptKind::None;
        selectedActionId.clear();
        targetLabel = pageText(chosen->label, MAX_TARGET_BYTES);
        targetHandle = chosen->handle;
        targetFormId = chosen->formId;
        targetBit = chosen->bit;
        describeOffered = describe;
        planRange = range;
        itemRows.clear();
        magicRows.clear();
        offers = std::move(nextOffers);
        openEpoch = LoadEpoch::ready();
        openInterruptions = interruptionsBefore;
        completionDelivered = false;
        phase = Phase::Choosing;
        isOpen = true;
        if (!showChoosing(omittedForValue && offers.empty()) || !isOpen) {
            retire("model_rejected");
            RE::SendHUDMessage::ShowHUDMessage("Interact is unavailable.", nullptr, false);
            return false;
        }
        api(prisma)->Show(view);
        // Paused while the player chooses; setPaused lets the game run once an attempt starts. The captured
        // handle, not a later crosshair, is what a choice may use.
        if (!api(prisma)->Focus(view, true, false)) {
            retire("focus_refused");
            spdlog::warn("interact_not_opened reason=focus_refused");
            return false;
        }
        spdlog::info("interact_opened form={:08X} source={} kind={} actions={} describe={} request={}", targetFormId, chosen->source,
            InteractRun::targetKindWire(targetBit), offers.size(), describeOffered, viewRequestId);
        return true;
    }

    void InteractView::addCompositionOffers(RE::TESObjectREFR& argReference, std::vector<Offer>& argOffers) {
        // An older server has no list, so nothing is added and the registered actions stay as they were.
        // Rows follow the registered actions and stop at the page's limit. The same check begin() makes
        // later keeps a dead, distant or unreadable actor from being offered a row it would refuse.
        const auto listed = InteractCompositions::get().listed();
        if (listed.empty()) {
            return;
        }
        auto* actor = argReference.As<RE::Actor>();
        if (!actor) {
            return;
        }
        if (const char* rejection = InteractEffects::rejection(actor)) {
            spdlog::info("interact_compositions_hidden reason={} form={:08X}", rejection, argReference.GetFormID());
            return;
        }
        std::size_t omitted = 0;
        for (std::size_t index = 0; index < listed.size(); ++index) {
            if (argOffers.size() >= InteractActions::MAX_LISTED) {
                omitted += listed.size() - index;
                break;
            }
            const auto& composition = listed[index];
            auto label = pageText(composition.label, MAX_DESCRIPTION_BYTES);
            const auto rowId = std::string(COMPOSITION_ROW_PREFIX) + std::to_string(index);
            const bool clash = std::any_of(argOffers.begin(), argOffers.end(), [&rowId](const Offer& argOffer) { return argOffer.id == rowId; });
            if (composition.target != "living" || composition.id.empty() || composition.revision == 0 || label.empty() || clash || !isToken(rowId)) {
                ++omitted;
                continue;
            }
            Offer offer;
            offer.id = rowId;
            offer.label = std::move(label);
            offer.description = pageText(compositionSummary(composition), MAX_DESCRIPTION_BYTES);
            offer.compositionId = composition.id;
            offer.compositionRevision = composition.revision;
            argOffers.push_back(std::move(offer));
        }
        if (omitted > 0) {
            spdlog::info("interact_compositions_omitted count={} form={:08X}", omitted, argReference.GetFormID());
        }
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

    RE::TESObjectREFR* InteractView::capturedTarget() {
        // The handle is the copy taken at open. A reused handle index for another form does not match.
        const auto pointer = targetHandle.get();
        auto* reference = pointer.get();
        if (!reference || reference->GetFormID() != targetFormId) {
            return nullptr;
        }
        return reference;
    }

    void InteractView::onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration) {
        // Commands are data from the page. A command needs this opening's id, and it may name only
        // the fields the page sends for a choice or a cancel. A target or a value in the command is ignored
        // by rejecting the whole command.
        if (!isOpen || phase == Phase::Closed || argGeneration != domGeneration || argGeneration != latestDomGeneration.load()) {
            return;
        }
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!command.is_object()) {
            spdlog::warn("interact_command_ignored reason=not_json");
            return;
        }
        const auto kind = readString(command, "kind");
        const bool cancel = kind == "cancel";
        const bool select = kind == "select";
        const bool describeCommand = kind == "describe";
        const bool picker = kind == "picker";
        bool shapeOk = command.contains("v") && command.contains("requestId") && command.contains("kind");
        if (cancel) {
            shapeOk = shapeOk && command.size() == 3;
        } else if (select) {
            shapeOk = shapeOk && command.size() == 4 && command.contains("actionId");
        } else if (picker) {
            shapeOk = shapeOk && command.size() == 4 && command.contains("picker");
        } else if (describeCommand) {
            // intent, plus item and magic, each present or null.
            shapeOk = shapeOk && command.size() == 6 && command.contains("intent") && command.contains("item") && command.contains("magic");
        } else {
            shapeOk = false;
        }
        if (!shapeOk) {
            spdlog::warn("interact_command_ignored reason=shape");
            return;
        }
        const auto version = command.find("v");
        if (version == command.end() || !version->is_number_integer() || version->get<std::int64_t>() != 1 || readString(command, "requestId") != viewRequestId) {
            spdlog::info("interact_command_ignored reason=other_request");
            return;
        }
        if (cancel) {
            // The page already hid itself. A plugin action or composition the registry accepted keeps running.
            // A free-text run is cancelled: before its first step nothing is posted, after it later steps are interrupted.
            if (attemptKind == AttemptKind::Plan && !attemptId.empty() && phase == Phase::Awaiting) {
                const auto planId = attemptId;
                attemptId.clear();
                InteractCompositions::get().cancel(planId, "player");
            }
            retire("player", false);
            return;
        }
        if (picker) {
            sendPicker(readString(command, "picker"));
            return;
        }
        if (describeCommand) {
            beginPlan(command);
            return;
        }
        if (phase != Phase::Choosing || completionDelivered) {
            spdlog::info("interact_command_ignored reason=not_choosing");
            return;
        }
        const auto actionId = readString(command, "actionId");
        const Offer* chosen = nullptr;
        if (isToken(actionId)) {
            for (const auto& offer : offers) {
                if (offer.id == actionId) {
                    chosen = &offer;
                    break;
                }
            }
        }
        if (!chosen) {
            spdlog::info("interact_command_ignored reason=unoffered");
            selectedActionId.clear();
            showOutcome("failed", "That action is not one of the choices shown.");
            return;
        }

        // The choice still has to be in this same game, on this page, with the keyboard, and the
        // captured reference has to be in the player's cell and within reach. The item is null and
        // the value is the fixed one; neither is read from the command.
        auto* reference = capturedTarget();
        const bool owned = argOriginEpoch == openEpoch && LoadEpoch::isReady(openEpoch) && menuInterruptions.load() == openInterruptions &&
            api(prisma)->HasFocus(view) && !ViewSupport::isGameMenuBlocking();
        if (!owned || !reference || !withinPlayerReach(*reference)) {
            spdlog::info("interact_refused action={} reason={}", chosen->id, !owned ? "not_owned" : "target");
            selectedActionId = chosen->id;
            showOutcome("failed", !reference || !withinPlayerReach(*reference) ? "That target is no longer in reach." : "The chooser lost the keyboard.");
            return;
        }

        selectedActionId = chosen->id;
        if (!chosen->compositionId.empty()) {
            beginComposition(*chosen, *reference);
            return;
        }
        const auto begun = InteractActions::get().beginPlayerAction(chosen->id, reference, nullptr, FIXED_VALUE);
        if (begun.requestId.empty()) {
            spdlog::info("interact_refused action={} reason={}", chosen->id, beginName(begun.code));
            showOutcome("failed", refusalMessage(begun.code));
            return;
        }
        attemptId = begun.requestId;
        attemptKind = AttemptKind::PluginAction;
        phase = Phase::Awaiting;
        setPaused(false);
        spdlog::info("interact_started action={} request={} begin={}", chosen->id, attemptId, beginName(begun.code));
        showAwaiting();
    }

    void InteractView::beginComposition(const Offer& argOffer, RE::TESObjectREFR& argReference) {
        // The id and revision are the ones listed when this chooser opened, and the actor is the captured
        // reference. A revision the server has since replaced is refused as stale by the service, which
        // asks for the list again; this opening does not retry with the newer revision.
        auto* actor = argReference.As<RE::Actor>();
        if (!actor) {
            spdlog::info("interact_refused action={} reason=not_actor", argOffer.id);
            showOutcome("failed", "That target can no longer take this action.");
            return;
        }
        const auto begun = InteractCompositions::get().begin(argOffer.compositionId, argOffer.compositionRevision, actor);
        if (begun.code != InteractCompositions::BeginResult::Code::Started || begun.requestId.empty()) {
            spdlog::info("interact_refused action={} composition={} rev={} reason={} detail={}", argOffer.id, argOffer.compositionId,
                argOffer.compositionRevision, compositionBeginName(begun.code), begun.detail ? begun.detail : "");
            showOutcome("failed", compositionRefusalMessage(begun.code));
            return;
        }
        attemptId = begun.requestId;
        attemptKind = AttemptKind::Composition;
        phase = Phase::Awaiting;
        setPaused(false);
        spdlog::info("interact_started action={} composition={} rev={} request={}", argOffer.id, argOffer.compositionId, argOffer.compositionRevision,
            attemptId);
        showAwaiting();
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

    void InteractView::sendPicker(const std::string& argPicker) {
        // Rows are read now, on the game thread, and kept so a describe command can only name one of them.
        if (!isOpen || phase != Phase::Choosing || !describeOffered || (argPicker != "item" && argPicker != "magic")) {
            spdlog::info("interact_command_ignored reason=picker");
            return;
        }
        nlohmann::json rows = nlohmann::json::array();
        if (argPicker == "item") {
            itemRows = InteractSnapshot::inventory();
            for (const auto& row : itemRows) {
                nlohmann::json entry = {{"key", row.key}, {"name", row.name}, {"count", row.count}};
                if (!row.detail.empty()) {
                    entry["detail"] = row.detail;
                }
                if (row.quest) {
                    entry["quest"] = true;
                }
                rows.push_back(std::move(entry));
            }
        } else {
            magicRows = InteractSnapshot::magic();
            for (const auto& row : magicRows) {
                rows.push_back({{"key", row.key}, {"name", row.name}, {"kind", row.kind}, {"detail", row.detail}});
            }
        }
        nlohmann::json model = {{"v", 1}, {"requestId", viewRequestId}, {"picker", argPicker}, {"rows", std::move(rows)}};
        auto payload = model.dump(-1, ' ', true, nlohmann::json::error_handler_t::replace);
        // A very large inventory or spell list is trimmed to fit instead of leaving the page waiting: details go first,
        // then rows from the end. A describe command can still only name a row that was sent.
        if (payload.size() > MAX_MODEL_BYTES) {
            for (auto& row : model["rows"]) {
                row.erase("detail");
            }
            payload = model.dump(-1, ' ', true, nlohmann::json::error_handler_t::replace);
        }
        while (payload.size() > MAX_MODEL_BYTES && !model["rows"].empty()) {
            const auto drop = (std::max<std::size_t>)(1, model["rows"].size() / 10);
            for (std::size_t i = 0; i < drop && !model["rows"].empty(); ++i) {
                model["rows"].erase(model["rows"].size() - 1);
            }
            payload = model.dump(-1, ' ', true, nlohmann::json::error_handler_t::replace);
            spdlog::info("interact_picker_trimmed picker={} rows={} bytes={}", argPicker, model["rows"].size(), payload.size());
        }
        if (!prisma || !view || !pageCompatible || domGeneration != latestDomGeneration.load() || payload.size() > MAX_MODEL_BYTES) {
            spdlog::warn("interact_picker_not_sent picker={} bytes={}", argPicker, payload.size());
            return;
        }
        const auto script = "(() => { try { window.chimInteract.setPicker(" + payload + "); } catch (_) {} return ''; })()";
        api(prisma)->Invoke(view, script.c_str(), nullptr);
    }

    void InteractView::beginPlan(const nlohmann::json& argCommand) {
        // The text, the item key and amount, and the magic key are checked against what this opening offered.
        // A refusal before the run starts keeps the page in the describe state with a message, so the draft stays.
        if (phase != Phase::Choosing || completionDelivered || !describeOffered) {
            spdlog::info("interact_command_ignored reason=not_describing");
            return;
        }
        const auto refuse = [](const char* argLog, const char* argMessage) {
            spdlog::info("interact_plan_not_started reason={}", argLog);
            showChoosing(false, argMessage);
        };
        const auto intent = readString(argCommand, "intent");
        if (!intentOk(intent)) {
            refuse("intent", "Describe what you do in 1 to 1000 characters.");
            return;
        }
        const InteractSnapshot::ItemRow* item = nullptr;
        int itemCount = 0;
        const auto& itemField = argCommand["item"];
        if (!itemField.is_null()) {
            if (!itemField.is_object() || itemField.size() != 2 || !itemField.contains("key") || !itemField.contains("count") ||
                !itemField["key"].is_string() || !itemField["count"].is_number_integer()) {
                refuse("item_shape", "That item choice is not valid.");
                return;
            }
            const auto key = itemField["key"].get<std::string>();
            for (const auto& row : itemRows) {
                if (row.key == key) {
                    item = &row;
                }
            }
            // Range-checked before narrowing, so a huge page value cannot wrap into a small one.
            const auto requestedCount = itemField["count"].get<std::int64_t>();
            itemCount = requestedCount >= 1 && requestedCount <= 100 ? static_cast<int>(requestedCount) : 0;
            if (!item || itemCount < 1 || itemCount > (std::min)(100, item->count)) {
                refuse("item", "That item choice is no longer available.");
                return;
            }
        }
        const InteractSnapshot::MagicRow* magic = nullptr;
        const auto& magicField = argCommand["magic"];
        if (!magicField.is_null()) {
            if (!magicField.is_object() || magicField.size() != 1 || !magicField.contains("key") || !magicField["key"].is_string()) {
                refuse("magic_shape", "That magic choice is not valid.");
                return;
            }
            const auto key = magicField["key"].get<std::string>();
            for (const auto& row : magicRows) {
                if (row.key == key) {
                    magic = &row;
                }
            }
            if (!magic) {
                refuse("magic", "That magic choice is no longer available.");
                return;
            }
        }
        // The same ownership rule as a listed choice: this game, this page, the keyboard, no blocking menu.
        const bool owned = LoadEpoch::isReady(openEpoch) && LoadEpoch::ready() == openEpoch && menuInterruptions.load() == openInterruptions &&
            api(prisma)->HasFocus(view) && !ViewSupport::isGameMenuBlocking();
        auto* reference = InteractExecutors::resolve(targetHandle, targetFormId, targetBit);
        if (!owned) {
            refuse("not_owned", "The chooser lost the keyboard.");
            return;
        }
        if (!reference) {
            refuse("target", "That target is no longer there.");
            return;
        }
        if (targetBit != InteractRun::TARGET_SELF) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            const float distance = player ? player->GetPosition().GetDistance(reference->GetPosition()) : -1.0f;
            if (!std::isfinite(distance) || distance < 0.0f || distance > InteractExecutors::reach(planRange)) {
                refuse("out_of_reach", "That target is no longer in reach.");
                return;
            }
        }
        InteractCompositions::PlanStart start;
        start.target = targetHandle;
        start.formId = targetFormId;
        start.targetBit = targetBit;
        start.intent = intent;
        start.context.maxRange = planRange;
        if (item) {
            start.item = InteractSnapshot::itemJson(*item, itemCount);
            start.context.item = InteractPlanContext::Item{item->base, item->fingerprint, itemCount};
        }
        if (magic) {
            start.magic = InteractSnapshot::magicJson(*magic);
            start.context.magic = InteractPlanContext::Magic{magic->spell, magic->shout, magic->rank, magic->kind};
        }
        start.snapshot = InteractSnapshot::build(*reference, targetBit, item, magic, start.context);
        const auto begun = InteractCompositions::get().beginPlan(std::move(start));
        if (begun.code != InteractCompositions::BeginResult::Code::Started || begun.requestId.empty()) {
            refuse(begun.detail ? begun.detail : "refused", compositionRefusalMessage(begun.code));
            return;
        }
        attemptId = begun.requestId;
        attemptKind = AttemptKind::Plan;
        selectedActionId.clear();
        phase = Phase::Awaiting;
        setPaused(false);
        spdlog::info("interact_plan_requested request={} view={}", attemptId, viewRequestId);
        nlohmann::json model = {{"v", 1}, {"requestId", viewRequestId}, {"state", "awaiting"}, {"message", "Finding what you can do..."}};
        if (!targetLabel.empty()) {
            model["targetLabel"] = targetLabel;
        }
        pushModel(model);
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
