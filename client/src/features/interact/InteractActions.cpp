// Papyrus Interact-action registry (CHIM_API.RegisterInteractAction). See InteractActions.h.

#include "features/interact/InteractActions.h"
#include "skyrim/GameTask.h"

#include "features/interact/InteractCompositions.h"
#include "features/plugins/PluginApi.h"

#include "core/LoadEpoch.h"
#include "core/Uuid.h"

#include <algorithm>
#include <cmath>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        // True when argSegment is a lowercase id part: 1-31 characters, a letter first, then letters, digits or _.
        bool validSegment(std::string_view argSegment) {
            if (argSegment.empty() || argSegment.size() > 31 || argSegment[0] < 'a' || argSegment[0] > 'z') {
                return false;
            }
            return std::all_of(argSegment.begin(), argSegment.end(), [](char argCharacter) {
                return (argCharacter >= 'a' && argCharacter <= 'z') || (argCharacter >= '0' && argCharacter <= '9') || argCharacter == '_';
            });
        }

        // Papyrus may hand back a string in another case. Two colons, or the reserved namespace chim, are refused.
        // Empty means the id is not usable.
        std::string canonicalActionId(std::string_view argActionId) {
            std::string id(argActionId);
            for (char& character : id) {
                if (character >= 'A' && character <= 'Z') {
                    character = static_cast<char>(character - 'A' + 'a');
                }
            }
            const auto colon = id.find(':');
            if (colon == std::string::npos || id.find(':', colon + 1) != std::string::npos) {
                return {};
            }
            const auto name = std::string_view(id).substr(0, colon);
            const auto action = std::string_view(id).substr(colon + 1);
            if (name == "chim" || !validSegment(name) || !validSegment(action)) {
                return {};
            }
            return id;
        }

        // Keeps whole UTF-8 sequences, turns control or malformed bytes into "?", and stops at argLimit.
        // argChanged is set when the result is not the input.
        std::string boundedText(std::string_view argText, std::size_t argLimit, bool& argChanged) {
            std::string result;
            argChanged = false;
            for (std::size_t index = 0; index < argText.size();) {
                const auto lead = static_cast<unsigned char>(argText[index]);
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
                if (valid && length == 3) {
                    const auto next = static_cast<unsigned char>(argText[index + 1]);
                    valid = !(lead == 0xE0 && next < 0xA0) && !(lead == 0xED && next > 0x9F);
                }
                if (valid && length == 4) {
                    const auto next = static_cast<unsigned char>(argText[index + 1]);
                    valid = !(lead == 0xF0 && next < 0x90) && !(lead == 0xF4 && next > 0x8F);
                }
                if (valid && length == 1 && (lead < 0x20 || lead == 0x7F)) {
                    valid = false;
                }
                const auto piece = valid ? std::string(argText.substr(index, length)) : std::string("?");
                if (!valid) {
                    argChanged = true;
                }
                if (result.size() + piece.size() > argLimit) {
                    argChanged = true;
                    break;
                }
                result += piece;
                index += valid ? length : 1;
            }
            return result;
        }

        // A persistent form the VM can deliver an event to. Temporary references are rejected.
        bool usableHandler(RE::TESForm* argHandler) {
            if (!argHandler || argHandler->GetFormID() == 0 || (argHandler->GetFormID() >> 24) == 0xFF) {
                return false;
            }
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            if (!policy) {
                return false;
            }
            return policy->GetHandleForObject(argHandler->GetFormType(), argHandler) != policy->EmptyHandle();
        }

        // The reference argHandle still names, only while its form id is argFormId.
        RE::TESObjectREFR* resolveTarget(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId) {
            const auto reference = argHandle.get();
            if (!reference || reference->GetFormID() != argFormId) {
                return nullptr;
            }
            return reference.get();
        }

        // True when argTarget is loaded and its kind is one of the flags on argDescriptor.
        bool targetEligible(const InteractActions::Descriptor& argDescriptor, RE::TESObjectREFR* argTarget) {
            if (!argTarget || argTarget->IsDeleted() || argTarget->IsDisabled() || !argTarget->Is3DLoaded()) {
                return false;
            }
            auto* actor = argTarget->As<RE::Actor>();
            const auto kind = !actor ? InteractActions::TARGET_OBJECT : (actor->IsDead() ? InteractActions::TARGET_DEAD_ACTOR : InteractActions::TARGET_LIVING_ACTOR);
            return (argDescriptor.targets & kind) != 0;
        }

        // True when argValue sits inside the declared bounds, and is a whole number when required.
        bool valueAllowed(const InteractActions::Descriptor& argDescriptor, float argValue) {
            if (!std::isfinite(argValue) || argValue < argDescriptor.minValue || argValue > argDescriptor.maxValue) {
                return false;
            }
            return !argDescriptor.wholeNumber || std::floor(argValue) == argValue;
        }

        // The four words a handler may report. argValid is false for anything else, which is stored as unknown.
        std::string canonicalOutcome(std::string argStatus, bool& argValid) {
            for (char& character : argStatus) {
                if (character >= 'A' && character <= 'Z') {
                    character = static_cast<char>(character - 'A' + 'a');
                }
            }
            argValid = argStatus == "succeeded" || argStatus == "failed" || argStatus == "skipped" || argStatus == "unknown";
            return argValid ? argStatus : std::string("unknown");
        }

        // Log word for argSource.
        const char* sourceName(InteractActions::ReportSource argSource) {
            return argSource == InteractActions::ReportSource::PLUGIN_REPORTED ? "plugin_reported" : "native";
        }

    }

    InteractActions& InteractActions::get() {
        // One registry for the process. At exit its destructor stops the deadline thread, wakes the
        // wait and joins it before the mutex and condition variable are destroyed.
        static InteractActions actions;
        return actions;
    }

    void InteractActions::start() {
        // The plugin entry point is the game thread. Later player calls are checked against it.
        // The timer is joined from this object's destructor: stop wakes it, then join returns.
        if (timerStarted) {
            return;
        }
        try {
            timer = std::jthread([this](std::stop_token argStop) { runTimer(std::move(argStop)); });
        } catch (const std::system_error& argError) {
            spdlog::error("plugin_action_timer_failed code={}", argError.code().value());
            return;
        }
        gameThreadId = std::this_thread::get_id();
        timerStarted = true;
        spdlog::info("plugin_action_timer_started");
    }

    bool InteractActions::onGameThread() const {
        // start() records the entry-point thread. Before that, no player call is accepted.
        return timerStarted && std::this_thread::get_id() == gameThreadId;
    }

    void InteractActions::bind(RE::BSScript::IVirtualMachine* argVm) {
        // False keeps each native on the game thread, because each one reads forms.
        if (!argVm) {
            spdlog::error("plugin_actions_not_registered reason=no_virtual_machine");
            return;
        }
        argVm->RegisterFunction("RegisterInteractAction", PluginApi::SCRIPT_NAME, registerActionNative, false);
        argVm->RegisterFunction("UnregisterInteractAction", PluginApi::SCRIPT_NAME, unregisterActionNative, false);
        argVm->RegisterFunction("IsInteractActionPending", PluginApi::SCRIPT_NAME, actionPendingNative, false);
        argVm->RegisterFunction("CompleteInteractAction", PluginApi::SCRIPT_NAME, completeActionNative, false);
        spdlog::info("interact_actions_registered script={}", PluginApi::SCRIPT_NAME);
    }

    void InteractActions::runTimer(std::stop_token argStop) {
        // One wait per open attempt. The 15 seconds are steady-clock time, including while the game
        // is paused. Recording the timeout does not read the game: the ids were copied when the
        // attempt started. Stop wakes the wait so join does not sit out that deadline.
        std::unique_lock lock(stateMutex);
        while (!argStop.stop_requested()) {
            if (!pending || pending->claimed) {
                timerCv.wait(lock, argStop, [&]() { return argStop.stop_requested() || (pending && !pending->claimed); });
                continue;
            }
            const auto requestId = pending->requestId;
            const auto deadline = pending->deadline;
            if (timerCv.wait_until(lock, argStop, deadline, [&]() {
                    return argStop.stop_requested() || !pending || pending->requestId != requestId || pending->claimed;
                })) {
                continue;
            }
            if (argStop.stop_requested() || !pending || pending->requestId != requestId || pending->claimed) {
                continue;
            }
            pending->claimed = true;
            recordLocked(*pending, "unknown", "unknown", "The plugin handler did not report within 15 seconds; it will not be repeated.", ReportSource::NATIVE,
                true);
            pending.reset();
        }
    }

    void InteractActions::purgeLocked() {
        // Entries from an earlier load are not revived.
        const auto epoch = LoadEpoch::current();
        std::erase_if(registry, [epoch](const auto& argEntry) { return argEntry.second.generation != epoch; });
    }

    bool InteractActions::ownsLocked(const std::string& argId, RE::FormID argOwner) const {
        // The generation has to be the load being played, not merely the newest epoch number.
        const auto found = registry.find(argId);
        return found != registry.end() && LoadEpoch::isReady(found->second.generation) && found->second.descriptor.owner == argOwner;
    }

    void InteractActions::recordLocked(const Pending& argPending, const std::string& argRawStatus, const std::string& argOutcome,
        const std::string& argDetail, ReportSource argSource, bool argValid) {
        // One player slot; a plan step reports to its run instead.
        std::string diagnostic = argRawStatus.substr(0, 24);
        for (char& character : diagnostic) {
            if (character < ' ' || character > '~') {
                character = '?';
            }
        }
        if (argPending.planned) {
            // A plan step never touches the chooser's completion. The run records it on the game thread.
            spdlog::info("plugin_action_completed request_id={} step={} action={} handler={:08X} outcome={} source={} valid={} raw={} epoch={} planned=true",
                argPending.requestId, argPending.step, argPending.descriptor.id, argPending.descriptor.owner, argOutcome, sourceName(argSource), argValid,
                diagnostic, argPending.epoch);
            const bool native = argSource == ReportSource::NATIVE;
            const bool timedOut = native && argRawStatus == "unknown";
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [requestId = argPending.requestId, step = argPending.step, outcome = argOutcome, native, timedOut,
                                         detail = argDetail, epoch = argPending.epoch]() {
                    if (LoadEpoch::isReady(epoch)) {
                        InteractCompositions::get().onPluginStep(requestId, step, outcome, native, timedOut, detail);
                    }
                });
            }
            return;
        }
        Completion done;
        done.requestId = argPending.requestId;
        done.step = argPending.step;
        done.actionId = argPending.descriptor.id;
        done.handler = argPending.descriptor.owner;
        done.outcome = argOutcome;
        done.detail = argDetail;
        done.source = argSource;
        done.epoch = argPending.epoch;
        completion = std::move(done);
        spdlog::info("plugin_action_completed request_id={} step={} action={} handler={:08X} outcome={} source={} valid={} raw={} epoch={}",
            completion->requestId, completion->step, completion->actionId, completion->handler, completion->outcome, sourceName(argSource), argValid, diagnostic,
            completion->epoch);
        if (const auto* tasks = SKSE::GetTaskInterface(); completionHandler && tasks) {
            GameTask::add(tasks, [handler = completionHandler, result = *completion]() {
                if (LoadEpoch::isReady(result.epoch)) {
                    handler(result);
                }
            });
        }
    }

    bool InteractActions::failAttempt(const std::string& argRequestId, const char* argOutcome, const char* argDetail) {
        // Used when the event was not sent. A handler that already claimed the attempt keeps its report.
        std::lock_guard lock(stateMutex);
        if (!pending || pending->requestId != argRequestId || pending->claimed) {
            return false;
        }
        pending->claimed = true;
        recordLocked(*pending, argOutcome, argOutcome, argDetail, ReportSource::NATIVE, true);
        pending.reset();
        timerCv.notify_all();
        return true;
    }

    bool InteractActions::dispatch(const std::string& argRequestId, std::int32_t argStep, const std::string& argActionId, RE::FormID argOwner,
        RE::TESObjectREFR* argTarget, RE::TESForm* argItemBase, float argValue) {
        // SendEvent does not say whether a script was listening. The deadline covers a silent handler.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
        auto* handler = RE::TESForm::LookupByID(argOwner);
        if (!policy || !usableHandler(handler)) {
            return false;
        }
        const auto handle = policy->GetHandleForObject(handler->GetFormType(), handler);
        if (handle == policy->EmptyHandle()) {
            return false;
        }
        std::string requestId = argRequestId;
        std::int32_t step = argStep;
        std::string actionId = argActionId;
        RE::TESObjectREFR* target = argTarget;
        RE::TESForm* itemBase = argItemBase;
        float value = argValue;
        spdlog::info("plugin_action_dispatched request_id={} step={} action={} handler={:08X}", requestId, step, actionId, argOwner);
        auto* args = RE::MakeFunctionArguments(std::move(requestId), std::move(step), std::move(actionId), std::move(target), std::move(itemBase), std::move(value));
        vm->SendEvent(handle, RE::BSFixedString(ACTION_EVENT), args);
        return true;
    }

    void InteractActions::onGameEnding() {
        // The epoch has already moved. Drop the open attempt with no completion, so it cannot be replayed
        // or reported after the load it belonged to. A repeat call finds the attempt already gone.
        std::lock_guard lock(stateMutex);
        if (pending) {
            spdlog::info("plugin_action_dropped request_id={} step={} action={} epoch={} reason=load", pending->requestId, pending->step,
                pending->descriptor.id, pending->epoch);
            pending.reset();
        }
        completion.reset();
        purgeLocked();
        timerCv.notify_all();
    }

    void InteractActions::onLoadReady() {
        // Once per ready load, including a load where no action is running. Scripts that already
        // subscribed register again from this event.
        if (!onGameThread()) {
            spdlog::warn("plugin_action_ready_failed reason=not_game_thread");
            return;
        }
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0) {
            return;
        }
        {
            std::lock_guard lock(stateMutex);
            if (notifiedEpoch == epoch) {
                return;
            }
            notifiedEpoch = epoch;
        }
        auto* source = SKSE::GetModCallbackEventSource();
        if (!source) {
            std::lock_guard lock(stateMutex);
            if (notifiedEpoch == epoch) {
                notifiedEpoch = 0;
            }
            spdlog::warn("plugin_action_ready_failed epoch={} reason=no_event_source", epoch);
            return;
        }
        SKSE::ModCallbackEvent event{RE::BSFixedString(READY_EVENT), RE::BSFixedString(""), static_cast<float>(PluginApi::API_VERSION), nullptr};
        source->SendEvent(&event);
        spdlog::info("plugin_action_ready epoch={} api={}", epoch, PluginApi::API_VERSION);
    }

    std::vector<InteractActions::Descriptor> InteractActions::eligible(RE::TESObjectREFR* argTarget, bool argHasItem) {
        // Copy under the lock, then read the target outside it. The player window calls this when the
        // target changes, not every frame.
        if (!onGameThread()) {
            spdlog::warn("plugin_action_list_refused reason=not_game_thread");
            return {};
        }
        if (LoadEpoch::ready() == 0) {
            return {};
        }
        std::vector<Descriptor> registered;
        {
            std::lock_guard lock(stateMutex);
            purgeLocked();
            for (const auto& entry : registry) {
                if (LoadEpoch::isReady(entry.second.generation)) {
                    registered.push_back(entry.second.descriptor);
                }
            }
        }
        std::vector<Descriptor> result;
        for (const auto& descriptor : registered) {
            if (!targetEligible(descriptor, argTarget)) {
                continue;
            }
            if ((descriptor.item == ITEM_REQUIRED && !argHasItem) || (descriptor.item == ITEM_FORBIDDEN && argHasItem)) {
                continue;
            }
            result.push_back(descriptor);
            if (result.size() == MAX_LISTED) {
                break;
            }
        }
        return result;
    }

    InteractActions::BeginResult InteractActions::beginPlayerAction(std::string_view argActionId, RE::TESObjectREFR* argTarget, RE::TESForm* argItemBase, float argValue) {
        // The chooser's way to start an action. Chat and Background Life do not reach this.
        auto refuse = [](BeginResult::Code argCode, const char* argReason) {
            spdlog::info("plugin_action_refused reason={}", argReason);
            BeginResult result;
            result.code = argCode;
            return result;
        };
        if (!onGameThread()) {
            return refuse(BeginResult::Code::NOT_ON_GAME_THREAD, "not_game_thread");
        }
        if (LoadEpoch::ready() == 0) {
            return refuse(BeginResult::Code::NOT_READY, "not_ready");
        }
        // A composition run uses the same single slot. This read is outside the registry lock.
        if (InteractCompositions::get().busy()) {
            return refuse(BeginResult::Code::BUSY, "busy");
        }
        const auto id = canonicalActionId(argActionId);
        Descriptor descriptor;
        {
            std::lock_guard lock(stateMutex);
            purgeLocked();
            if (pending) {
                return refuse(BeginResult::Code::BUSY, "busy");
            }
            const auto found = id.empty() ? registry.end() : registry.find(id);
            if (found == registry.end() || !LoadEpoch::isReady(found->second.generation)) {
                return refuse(BeginResult::Code::UNKNOWN_ACTION, "unknown_action");
            }
            descriptor = found->second.descriptor;
        }
        if (!valueAllowed(descriptor, argValue)) {
            return refuse(BeginResult::Code::VALUE_REJECTED, "value_rejected");
        }
        const bool hasItem = argItemBase != nullptr;
        if ((descriptor.item == ITEM_REQUIRED && !hasItem) || (descriptor.item == ITEM_FORBIDDEN && hasItem)) {
            return refuse(BeginResult::Code::ITEM_MISMATCH, "item_mismatch");
        }
        if (!targetEligible(descriptor, argTarget)) {
            return refuse(BeginResult::Code::TARGET_INELIGIBLE, "target_ineligible");
        }
        if (!usableHandler(RE::TESForm::LookupByID(descriptor.owner))) {
            return refuse(BeginResult::Code::HANDLER_UNAVAILABLE, "handler_unavailable");
        }
        const RE::ObjectRefHandle targetHandle(argTarget);
        if (!targetHandle.get() || targetHandle.get()->GetFormID() != argTarget->GetFormID()) {
            return refuse(BeginResult::Code::TARGET_INELIGIBLE, "target_handle");
        }

        const auto requestId = Uuid::random();
        {
            std::lock_guard lock(stateMutex);
            if (pending) {
                return refuse(BeginResult::Code::BUSY, "busy");
            }
            if (!ownsLocked(descriptor.id, descriptor.owner)) {
                return refuse(BeginResult::Code::UNKNOWN_ACTION, "unknown_action");
            }
            Pending next;
            next.requestId = requestId;
            next.step = 0;
            next.epoch = LoadEpoch::ready();
            next.descriptor = descriptor;
            next.target = targetHandle;
            next.targetFormId = argTarget->GetFormID();
            // Steady-clock time, so a pause still spends the deadline. The player window
            // must not leave the attempt behind a pausing menu after confirm.
            next.deadline = std::chrono::steady_clock::now() + std::chrono::seconds(DEADLINE_SECONDS);
            pending = std::move(next);
            timerCv.notify_all();
        }

        // The handler and the target are read again after the attempt exists, so a load or an
        // unregister in between is a native close and not an event.
        auto* liveTarget = resolveTarget(targetHandle, argTarget->GetFormID());
        if (!targetEligible(descriptor, liveTarget)) {
            failAttempt(requestId, "skipped", "The captured target no longer matches this plugin action.");
            BeginResult result;
            result.code = BeginResult::Code::TARGET_INELIGIBLE;
            result.requestId = requestId;
            return result;
        }
        bool stillOwned = false;
        {
            std::lock_guard lock(stateMutex);
            stillOwned = ownsLocked(descriptor.id, descriptor.owner);
        }
        if (!stillOwned) {
            failAttempt(requestId, "skipped", "The plugin handler is no longer registered; nothing was dispatched.");
            BeginResult result;
            result.code = BeginResult::Code::HANDLER_UNAVAILABLE;
            result.requestId = requestId;
            return result;
        }
        if (!dispatch(requestId, 0, descriptor.id, descriptor.owner, liveTarget, argItemBase, argValue)) {
            failAttempt(requestId, "failed", "The plugin handler could not be reached; nothing was dispatched.");
            BeginResult result;
            result.code = BeginResult::Code::DISPATCH_FAILED;
            result.requestId = requestId;
            return result;
        }
        BeginResult result;
        result.code = BeginResult::Code::STARTED;
        result.requestId = requestId;
        return result;
    }

    InteractActions::BeginResult InteractActions::beginPlanStep(std::string_view argActionId, RE::TESObjectREFR* argTarget, RE::TESForm* argItemBase,
        float argValue, std::uint64_t argRevision, const std::string& argRequestId, std::int32_t argStep, std::chrono::steady_clock::time_point argCutoff) {
        // The plan run already holds the Interact slot. Every other check is the chooser's. A refusal here opens nothing.
        auto refuse = [](BeginResult::Code argCode, const char* argReason) {
            spdlog::info("plugin_action_refused reason={} planned=true", argReason);
            BeginResult result;
            result.code = argCode;
            return result;
        };
        if (!onGameThread()) {
            return refuse(BeginResult::Code::NOT_ON_GAME_THREAD, "not_game_thread");
        }
        if (LoadEpoch::ready() == 0 || !Uuid::isValid(argRequestId)) {
            return refuse(BeginResult::Code::NOT_READY, "not_ready");
        }
        const auto id = canonicalActionId(argActionId);
        Descriptor descriptor;
        {
            std::lock_guard lock(stateMutex);
            purgeLocked();
            if (pending) {
                return refuse(BeginResult::Code::BUSY, "busy");
            }
            const auto found = id.empty() ? registry.end() : registry.find(id);
            if (found == registry.end() || !LoadEpoch::isReady(found->second.generation)) {
                return refuse(BeginResult::Code::UNKNOWN_ACTION, "unknown_action");
            }
            descriptor = found->second.descriptor;
        }
        if (descriptor.revision != argRevision) {
            return refuse(BeginResult::Code::UNKNOWN_ACTION, "registration_changed");
        }
        if (!valueAllowed(descriptor, argValue)) {
            return refuse(BeginResult::Code::VALUE_REJECTED, "value_rejected");
        }
        const bool hasItem = argItemBase != nullptr;
        if ((descriptor.item == ITEM_REQUIRED && !hasItem) || (descriptor.item == ITEM_FORBIDDEN && hasItem)) {
            return refuse(BeginResult::Code::ITEM_MISMATCH, "item_mismatch");
        }
        if (!argTarget || argTarget->IsPlayerRef() || !targetEligible(descriptor, argTarget)) {
            return refuse(BeginResult::Code::TARGET_INELIGIBLE, "target_ineligible");
        }
        if (!usableHandler(RE::TESForm::LookupByID(descriptor.owner))) {
            return refuse(BeginResult::Code::HANDLER_UNAVAILABLE, "handler_unavailable");
        }
        const RE::ObjectRefHandle targetHandle(argTarget);
        if (!targetHandle.get() || targetHandle.get()->GetFormID() != argTarget->GetFormID()) {
            return refuse(BeginResult::Code::TARGET_INELIGIBLE, "target_handle");
        }
        auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(DEADLINE_SECONDS);
        if (argCutoff < deadline) {
            deadline = argCutoff;
        }
        {
            std::lock_guard lock(stateMutex);
            if (pending) {
                return refuse(BeginResult::Code::BUSY, "busy");
            }
            if (!ownsLocked(descriptor.id, descriptor.owner)) {
                return refuse(BeginResult::Code::UNKNOWN_ACTION, "unknown_action");
            }
            Pending next;
            next.requestId = argRequestId;
            next.step = argStep;
            next.epoch = LoadEpoch::ready();
            next.descriptor = descriptor;
            next.target = targetHandle;
            next.targetFormId = argTarget->GetFormID();
            next.deadline = deadline;
            next.planned = true;
            pending = std::move(next);
            timerCv.notify_all();
        }
        if (!dispatch(argRequestId, argStep, descriptor.id, descriptor.owner, argTarget, argItemBase, argValue)) {
            failAttempt(argRequestId, "failed", "The plugin handler could not be reached; nothing was dispatched.");
            BeginResult result;
            result.code = BeginResult::Code::DISPATCH_FAILED;
            result.requestId = argRequestId;
            return result;
        }
        BeginResult result;
        result.code = BeginResult::Code::STARTED;
        result.requestId = argRequestId;
        return result;
    }

    void InteractActions::setCompletionHandler(CompletionHandler argHandler) {
        // The Interact chooser receives the one completion on the game thread. Replacing the
        // observer does not close an attempt that was already sent.
        std::lock_guard lock(stateMutex);
        completionHandler = argHandler;
    }

    std::optional<InteractActions::Completion> InteractActions::playerCompletion() const {
        // A copy, so the caller can read it after the lock and from another thread.
        std::lock_guard lock(stateMutex);
        return completion;
    }

    std::int32_t InteractActions::registerActionNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argActionId, std::string argDescription,
        std::int32_t argTargets, std::int32_t argItem, float argMinValue, float argMaxValue, bool argWholeNumber) {
        // Forwards the Papyrus call onto the registry.
        return get().registerAction(argHandler, argActionId, argDescription, argTargets, argItem, argMinValue, argMaxValue, argWholeNumber);
    }

    bool InteractActions::unregisterActionNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argActionId) {
        // Forwards the Papyrus call onto the registry.
        return get().unregisterAction(argHandler, argActionId);
    }

    bool InteractActions::actionPendingNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argRequestId, std::int32_t argStep) {
        // Forwards the Papyrus call onto the open attempt.
        return get().actionPending(argHandler, argRequestId, argStep);
    }

    bool InteractActions::completeActionNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argRequestId, std::int32_t argStep, std::string argStatus,
        std::string argDetail) {
        // Forwards the Papyrus call onto the open attempt.
        return get().completeAction(argHandler, argRequestId, argStep, argStatus, argDetail);
    }

    std::int32_t InteractActions::registerAction(RE::TESForm* argHandler, const std::string& argActionId, const std::string& argDescription, std::int32_t argTargets,
        std::int32_t argItem, float argMinValue, float argMaxValue, bool argWholeNumber) {
        // Validates the declaration, then stores it for this load only. Registering does not run the action.
        if (!usableHandler(argHandler)) {
            spdlog::warn("plugin_action_register_refused code={} handler={:08X}", INVALID_HANDLER, argHandler ? argHandler->GetFormID() : 0);
            return INVALID_HANDLER;
        }
        const auto id = canonicalActionId(argActionId);
        if (id.empty()) {
            spdlog::warn("plugin_action_register_refused code={} handler={:08X}", INVALID_ID, argHandler->GetFormID());
            return INVALID_ID;
        }
        bool changed = false;
        auto text = boundedText(argDescription, MAX_DESCRIPTION_BYTES, changed);
        while (!text.empty() && text.back() == ' ') {
            text.pop_back();
        }
        if (changed || text.empty() || text.front() == ' ') {
            spdlog::warn("plugin_action_register_refused code={} handler={:08X} action={}", INVALID_DESCRIPTION, argHandler->GetFormID(), id);
            return INVALID_DESCRIPTION;
        }
        if (argTargets < 1 || argTargets > 7) {
            spdlog::warn("plugin_action_register_refused code={} handler={:08X} action={}", INVALID_TARGETS, argHandler->GetFormID(), id);
            return INVALID_TARGETS;
        }
        if (argItem < ITEM_OPTIONAL || argItem > ITEM_FORBIDDEN) {
            spdlog::warn("plugin_action_register_refused code={} handler={:08X} action={}", INVALID_ITEM, argHandler->GetFormID(), id);
            return INVALID_ITEM;
        }
        const bool bounds = std::isfinite(argMinValue) && std::isfinite(argMaxValue) && argMinValue <= argMaxValue && std::fabs(argMinValue) <= VALUE_LIMIT &&
            std::fabs(argMaxValue) <= VALUE_LIMIT && (!argWholeNumber || std::ceil(argMinValue) <= std::floor(argMaxValue));
        if (!bounds) {
            spdlog::warn("plugin_action_register_refused code={} handler={:08X} action={}", INVALID_BOUNDS, argHandler->GetFormID(), id);
            return INVALID_BOUNDS;
        }
        Descriptor descriptor{id, text, static_cast<std::uint32_t>(argTargets), argItem, argMinValue, argMaxValue, argWholeNumber, argHandler->GetFormID()};
        std::lock_guard lock(stateMutex);
        purgeLocked();
        const auto existing = registry.find(id);
        if (existing != registry.end()) {
            if (existing->second.descriptor.owner != descriptor.owner) {
                spdlog::warn("plugin_action_register_refused code={} handler={:08X} action={}", OWNED_BY_ANOTHER, descriptor.owner, id);
                return OWNED_BY_ANOTHER;
            }
            descriptor.revision = takeRevision();
            existing->second.descriptor = descriptor;
            spdlog::info("plugin_action_updated action={} handler={:08X} rev={}", id, descriptor.owner, descriptor.revision);
            return UPDATED;
        }
        const auto owned = std::count_if(registry.begin(), registry.end(), [&](const auto& argEntry) { return argEntry.second.descriptor.owner == descriptor.owner; });
        if (registry.size() >= MAX_REGISTRATIONS || static_cast<std::size_t>(owned) >= MAX_PER_HANDLER) {
            spdlog::warn("plugin_action_register_refused code={} handler={:08X} action={}", REGISTRY_FULL, descriptor.owner, id);
            return REGISTRY_FULL;
        }
        descriptor.revision = takeRevision();
        registry.insert_or_assign(id, Entry{descriptor, LoadEpoch::current()});
        spdlog::info("plugin_action_registered action={} handler={:08X} epoch={} rev={}", id, descriptor.owner, LoadEpoch::current(), descriptor.revision);
        return RESULT_REGISTERED;
    }

    bool InteractActions::unregisterAction(RE::TESForm* argHandler, const std::string& argActionId) {
        // Only the owning form can remove its id. Another form, or a bad id, leaves the registry as it was.
        // This does not claim an attempt already dispatched to this form. That form may still
        // CompleteInteractAction. IsInteractActionPending becomes false because the id is no longer registered.
        // Another form may register the id afterwards, but it cannot complete the open attempt.
        const auto id = canonicalActionId(argActionId);
        if (!argHandler || id.empty()) {
            return false;
        }
        std::lock_guard lock(stateMutex);
        purgeLocked();
        const auto existing = registry.find(id);
        if (existing == registry.end() || existing->second.descriptor.owner != argHandler->GetFormID()) {
            return false;
        }
        registry.erase(existing);
        spdlog::info("plugin_action_unregistered action={} handler={:08X}", id, argHandler->GetFormID());
        return true;
    }

    bool InteractActions::actionPending(RE::TESForm* argHandler, const std::string& argRequestId, std::int32_t argStep) {
        // Live check for the player and the handler. False once the attempt is claimed, past its
        // real-time deadline, owned by someone else, unregistered, or aimed at a target that no longer
        // qualifies. CompleteInteractAction does not repeat the target or registration test.
        if (!argHandler) {
            return false;
        }
        std::lock_guard lock(stateMutex);
        if (!pending || pending->claimed || pending->requestId != argRequestId || pending->step != argStep) {
            return false;
        }
        if (pending->descriptor.owner != argHandler->GetFormID() || !LoadEpoch::isReady(pending->epoch)) {
            return false;
        }
        if (std::chrono::steady_clock::now() > pending->deadline || !ownsLocked(pending->descriptor.id, pending->descriptor.owner)) {
            return false;
        }
        return targetEligible(pending->descriptor, resolveTarget(pending->target, pending->targetFormId));
    }

    bool InteractActions::completeAction(RE::TESForm* argHandler, const std::string& argRequestId, std::int32_t argStep, const std::string& argStatus,
        const std::string& argDetail) {
        // The call that claims the captured attempt returns true. Checked here: request id, step,
        // the owner form captured at dispatch, the ready load and the real-time deadline. A second
        // call is a replay. Another form is refused. The handler may already have changed or removed
        // the target, and the same form may have unregistered the action; neither of those is read
        // again. A refused call does not replace a result already recorded.
        if (!argHandler) {
            return false;
        }
        bool changed = false;
        auto detail = boundedText(argDetail, MAX_DETAIL_BYTES, changed);
        // A shortened or repaired detail is still the handler's report. changed only records that repair.
        (void)changed;
        bool valid = false;
        const auto rawStatus = argStatus;
        auto outcome = canonicalOutcome(argStatus, valid);
        std::string storedDetail = valid ? detail : "Execution returned an unrecognized outcome; result is uncertain.";
        auto source = ReportSource::PLUGIN_REPORTED;
        std::lock_guard lock(stateMutex);
        if (!pending || pending->claimed || pending->requestId != argRequestId || pending->step != argStep) {
            return false;
        }
        if (pending->descriptor.owner != argHandler->GetFormID() || !LoadEpoch::isReady(pending->epoch)) {
            return false;
        }
        if (std::chrono::steady_clock::now() > pending->deadline) {
            return false;
        }
        // The claim and the record happen together, before this call returns, so the attempt cannot
        // lapse between them.
        pending->claimed = true;
        recordLocked(*pending, rawStatus, outcome, storedDetail, source, valid);
        pending.reset();
        timerCv.notify_all();
        return true;
    }

    bool InteractActions::attemptOpen() const {
        // The single slot. A claimed attempt has already been cleared.
        std::lock_guard lock(stateMutex);
        return pending.has_value() && !pending->claimed;
    }

    std::uint64_t InteractActions::takeRevision() {
        // The same load can update a declaration without moving the load epoch, so the epoch alone cannot tell a plan
        // step's revision from the declaration that replaced it. Zero is never issued. The caller holds stateMutex.
        const auto issued = nextRevision == 0 ? 1 : nextRevision;
        if (nextRevision != UINT64_MAX) {
            nextRevision = issued + 1;
        }
        return issued;
    }
}
