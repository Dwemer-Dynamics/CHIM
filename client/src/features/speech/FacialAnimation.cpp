// Optional BFA mouth animation for native voiced lines (see FacialAnimation.h):
// interface discovery, the process-lifetime event listener state and the
// Prepare, Start/Seek, Stop and EndUtterance calls for the one watched line.

#include "features/speech/FacialAnimation.h"

#include "features/speech/BFA_API.h"

#ifndef NOMINMAX
#    define NOMINMAX
#endif
#include <Windows.h>

#include <mutex>

static_assert(chim::FacialAnimation::RESULT_UNAVAILABLE == BFA_kResultUnavailable);

namespace {
    // The one line whose events are kept. Written by the game thread, read by BFA's event thread.
    struct WatchedLine {
        std::mutex    mutex;
        std::uint64_t utterance = 0;  // 0 = no line watched; events are dropped
        std::uint64_t handle = 0;     // 0 until Prepare returned (an event may come first)
        std::uint32_t actor = 0;
        bool          started = false;
        bool          terminal = false;
        std::uint32_t event = 0;
        std::uint32_t reason = 0;
    };

    // Never destroyed: BFA cannot unregister a listener while a callback may still run,
    // so the callback's state must outlive every static destructor.
    WatchedLine& watched() {
        static auto* line = new WatchedLine;
        return *line;
    }

    // The discovered interface with a registered listener; game thread only.
    const BFA_Interface* connectedInterface = nullptr;

    // Version 1 is unreleased and changed in place, so only the exact size this plugin
    // was built against is accepted, with every function pointer present.
    bool compatible(const BFA_Interface* argApi) {
        return argApi && argApi->version == BFA_API_VERSION && argApi->size == sizeof(BFA_Interface) && argApi->NewUtteranceId &&
               argApi->Prepare && argApi->Start && argApi->Pause && argApi->Seek && argApi->Stop && argApi->EndUtterance &&
               argApi->RegisterListener && argApi->UnregisterListener;
    }

    // BFA's event thread: copies a matching event of the watched line and returns. No
    // game, log or BFA call is made here, and no exception may leave the C callback.
    void onEvent(const BFA_Event* argEvent, void*) noexcept {
        if (!argEvent || argEvent->version != BFA_API_VERSION || argEvent->size < sizeof(BFA_Event) || argEvent->event > BFA_kExpired) {
            return;
        }
        try {
            auto&           line = watched();
            std::lock_guard lock(line.mutex);
            if (line.utterance == 0 || argEvent->utterance_id != line.utterance || argEvent->segment != 0 || argEvent->speaker_form_id != line.actor ||
                line.terminal || (line.handle != 0 && argEvent->handle != line.handle)) {
                return;
            }
            line.handle = argEvent->handle;
            line.event = argEvent->event;
            line.reason = argEvent->reason;
            if (argEvent->event == BFA_kStarted) {
                line.started = true;
            } else {
                line.terminal = true;
            }
        } catch (...) {
            // A failed lock drops this event; the line's audio is unaffected.
        }
    }

    // Game thread: finds BFA once it is loaded and registers the listener once. Null while
    // BFA is absent, incompatible or refused the listener; a later line tries again.
    const BFA_Interface* connect() {
        if (connectedInterface) {
            return connectedInterface;
        }
        const auto module = GetModuleHandleA(BFA_PLUGIN_NAME ".dll");
        const auto query = module ? reinterpret_cast<BFA_QueryInterfaceFn>(GetProcAddress(module, "BFA_QueryInterface")) : nullptr;
        const auto* api = query ? query(BFA_API_VERSION) : nullptr;
        if (!compatible(api)) {
            return nullptr;
        }
        BFA_Result result = BFA_kResultInternalError;
        const auto listener = api->RegisterListener(onEvent, nullptr, &result);
        if (listener == 0 || result != BFA_kResultOK) {
            // A refusal that still returned an ID releases exactly that ID, so a later
            // line's retry never leaves an extra listener behind.
            if (listener != 0) {
                try {
                    api->UnregisterListener(listener);
                } catch (...) {
                    // Nothing else can release it; its callback state is never destroyed.
                }
            }
            return nullptr;
        }
        connectedInterface = api;
        return connectedInterface;
    }
}

namespace chim {
    // Game thread: a new utterance per line, watched before Prepare so an event that
    // arrives before Prepare returns is still matched. Only an accepted intake is kept.
    std::uint32_t FacialAnimation::prepare(FacialLine& argLine, std::uint32_t argActor, std::string_view argAudio) noexcept {
        argLine = {};
        if (argActor == 0 || argAudio.size() < 12 || argAudio.size() > BFA_MAX_AUDIO_BYTES) {
            return BFA_kResultInvalidArgument;
        }
        try {
            const auto* api = connect();
            if (!api) {
                return BFA_kResultUnavailable;
            }
            const auto utterance = api->NewUtteranceId();
            if (utterance == 0) {
                return BFA_kResultUnavailable;
            }
            {
                auto&           line = watched();
                std::lock_guard lock(line.mutex);
                line.utterance = utterance;
                line.handle = 0;
                line.actor = argActor;
                line.started = false;
                line.terminal = false;
                line.event = 0;
                line.reason = 0;
            }
            argLine.utterance = utterance;
            argLine.actor = argActor;
            const BFA_Line request{ BFA_API_VERSION, sizeof(BFA_Line), utterance, 0, argActor, argAudio.data(), static_cast<std::uint32_t>(argAudio.size()),
                nullptr };
            BFA_Result result = BFA_kResultInternalError;
            argLine.handle = api->Prepare(&request, &result);
            if (argLine.handle == 0 || (result != BFA_kResultOK && result != BFA_kResultPending)) {
                end(argLine, false);
                return result == BFA_kResultOK || result == BFA_kResultPending ? BFA_kResultInternalError : result;
            }
            auto&           line = watched();
            std::lock_guard lock(line.mutex);
            if (line.utterance == utterance && line.handle == 0) {
                line.handle = argLine.handle;
            }
            return result;
        } catch (...) {
            // Only the watch lock can throw here; whatever was prepared is ended.
            end(argLine, false);
            return BFA_kResultInternalError;
        }
    }

    // Game thread: Start once, then Seek, while BFA still holds the handle. Seek is only
    // called after an accepted Start. A refused or throwing Start ends this line at once
    // (Stop and EndUtterance for its own IDs), so the voice plays on without animation
    // and BFA is not called for it again. BFA_API.h makes no no-throw promise, so a
    // provider exception is contained and reported as an error.
    std::uint32_t FacialAnimation::sync(FacialLine& argLine, double argOffsetSeconds) noexcept {
        if (argLine.handle == 0 || argLine.terminalSeen || !connectedInterface || !(argOffsetSeconds >= 0.0)) {
            return BFA_kResultUnavailable;
        }
        if (!argLine.clockStarted) {
            BFA_Result result = BFA_kResultInternalError;
            try {
                result = connectedInterface->Start(argLine.handle, argOffsetSeconds);
            } catch (...) {
                // Handled below as a refused Start.
            }
            if (result == BFA_kResultOK || result == BFA_kResultPending || result == BFA_kResultNoChange) {
                argLine.clockStarted = true;
            } else {
                end(argLine, false);
            }
            return result;
        }
        try {
            return connectedInterface->Seek(argLine.handle, argOffsetSeconds);
        } catch (...) {
            // The line stays started; the next check seeks again and ending still runs.
            return BFA_kResultInternalError;
        }
    }

    // Game thread: copies the watched line's event state once it changed.
    bool FacialAnimation::observe(FacialLine& argLine) noexcept {
        if (argLine.utterance == 0) {
            return false;
        }
        try {
            auto&           line = watched();
            std::lock_guard lock(line.mutex);
            if (line.utterance != argLine.utterance || (line.started == argLine.startedSeen && line.terminal == argLine.terminalSeen)) {
                return false;
            }
            argLine.startedSeen = line.started;
            argLine.terminalSeen = line.terminal;
            argLine.event = line.event;
            argLine.reason = line.reason;
            return true;
        } catch (...) {
            // Observation is only for logging and skipping a retired handle; the next check retries.
            return false;
        }
    }

    // Game thread: the line is cleared and unwatched first, so ending runs once and its
    // hand-back events are dropped; Stop and EndUtterance target only this line's IDs.
    void FacialAnimation::end(FacialLine& argLine, bool argCompleted) noexcept {
        if (argLine.utterance == 0) {
            return;
        }
        const FacialLine ending = argLine;
        argLine = {};
        try {
            auto&           line = watched();
            std::lock_guard lock(line.mutex);
            if (line.utterance == ending.utterance) {
                line.utterance = 0;
            }
        } catch (...) {
            // Left watched, its events still match only this utterance, which no newer line reuses.
        }
        if (!connectedInterface) {
            return;
        }
        // Each provider call is contained on its own, so a failed Stop still ends the
        // utterance and neither failure reaches the audio settlement.
        const std::uint32_t reason = argCompleted ? BFA_kCompleted : BFA_kAborted;
        if (ending.handle != 0) {
            try {
                connectedInterface->Stop(ending.handle, reason);
            } catch (...) {
                // EndUtterance below also stops the utterance's segments.
            }
        }
        try {
            connectedInterface->EndUtterance(ending.utterance, reason);
        } catch (...) {
            // Nothing else to release here; the line was already cleared and unwatched.
        }
    }
}
