// Validate Interact page commands, populate pickers and start the chosen action or plan.

#include "ui/InteractView.h"
#include "ui/InteractViewInternal.h"

#include "core/LoadEpoch.h"
#include "features/interact/InteractCompositions.h"
#include "features/interact/InteractExecutors.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <algorithm>
#include <cmath>
#include <string_view>
#include <utility>

namespace chim {
    using interactViewDetail::api;
    using interactViewDetail::isToken;
    using interactViewDetail::withinPlayerReach;

    namespace {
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
}
