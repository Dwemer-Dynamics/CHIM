// Capture the Interact target and build the action and composition rows offered for it.

#include "ui/InteractView.h"
#include "ui/InteractViewInternal.h"

#include "core/LoadEpoch.h"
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
    using interactViewDetail::api;
    using interactViewDetail::isToken;
    using interactViewDetail::pageText;
    using interactViewDetail::withinPlayerReach;

    namespace {
        // The descriptor has no separate label, so its description is the row's only text.
        constexpr std::size_t MAX_DESCRIPTION_BYTES = 280;
        constexpr std::size_t MAX_TARGET_BYTES = 96;
        // Page ids for composition rows. The page sees only this prefix and a row number, so it can never
        // name a server composition id or revision of its own.
        constexpr std::string_view COMPOSITION_ROW_PREFIX = "composition.";

        // True when this slice's fixed value sits inside the bounds the action declared.
        bool acceptsFixedValue(const InteractActions::Descriptor& argDescriptor) {
            if (!std::isfinite(argDescriptor.minValue) || !std::isfinite(argDescriptor.maxValue) ||
                InteractView::FIXED_VALUE < argDescriptor.minValue || InteractView::FIXED_VALUE > argDescriptor.maxValue) {
                return false;
            }
            return !argDescriptor.wholeNumber || std::floor(InteractView::FIXED_VALUE) == InteractView::FIXED_VALUE;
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

        // The Describe box needs interact_plan and interact.freetext on this connection.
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
}
