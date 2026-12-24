// Load-scoped registry of Papyrus Interact actions, and the player entry that can start one of them. The Papyrus
// names are CHIM_API.RegisterInteractAction, UnregisterInteractAction, IsInteractActionPending and
// CompleteInteractAction; the handler event is OnChimInteractAction. These actions are game-only: the player picks
// them in the Interact chooser, or a free-text Interact plan runs one as a step. InteractView calls beginPlayerAction
// after validating the player's choice.

#pragma once

#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <string_view>
#include <thread>
#include <vector>

namespace chim {
    // One process-wide registry. Registrations belong to the current load and are discarded when
    // that load ends. A handler form owns each action id until it unregisters or the load ends.
    class InteractActions {
    public:
        static constexpr auto READY_EVENT = "CHIM_InteractActionsReady";
        static constexpr auto ACTION_EVENT = "OnChimInteractAction";

        static constexpr std::uint32_t TARGET_LIVING_ACTOR = 1;
        static constexpr std::uint32_t TARGET_DEAD_ACTOR = 2;
        static constexpr std::uint32_t TARGET_OBJECT = 4;

        static constexpr std::int32_t ITEM_OPTIONAL = 0;
        static constexpr std::int32_t ITEM_REQUIRED = 1;
        static constexpr std::int32_t ITEM_FORBIDDEN = 2;

        // RegisterInteractAction results. Positive values are success. The Papyrus script lists the same numbers.
        static constexpr std::int32_t RESULT_REGISTERED = 1;
        static constexpr std::int32_t UPDATED = 2;
        static constexpr std::int32_t INVALID_HANDLER = -1;
        static constexpr std::int32_t INVALID_ID = -2;
        static constexpr std::int32_t INVALID_DESCRIPTION = -3;
        static constexpr std::int32_t INVALID_TARGETS = -4;
        static constexpr std::int32_t INVALID_ITEM = -5;
        static constexpr std::int32_t INVALID_BOUNDS = -6;
        static constexpr std::int32_t OWNED_BY_ANOTHER = -7;
        static constexpr std::int32_t REGISTRY_FULL = -8;

        static constexpr std::size_t MAX_REGISTRATIONS = 32;
        static constexpr std::size_t MAX_PER_HANDLER = 16;
        static constexpr std::size_t MAX_LISTED = 16;
        static constexpr std::size_t MAX_DESCRIPTION_BYTES = 240;
        static constexpr std::size_t MAX_DETAIL_BYTES = 200;
        static constexpr float VALUE_LIMIT = 1000000.0f;
        static constexpr int DEADLINE_SECONDS = 15;

        // What a handler declared for this load. The id is the effect name. The value bounds and the
        // target flags are the limits of that effect. chim.dll does not turn the description into a command.
        struct Descriptor {
            std::string id;
            std::string description;
            std::uint32_t targets = 0;
            std::int32_t item = ITEM_OPTIONAL;
            float minValue = 0.0f;
            float maxValue = 0.0f;
            bool wholeNumber = false;
            RE::FormID owner = 0;
            // Moves forward on every stored registration or update. The load epoch is not this number.
            std::uint64_t revision = 0;
        };

        // Who wrote the one completion. A plugin report is the handler's own word. A native report
        // is the registry closing the attempt, and it does not confirm a change in the game.
        enum class ReportSource : std::uint8_t { PLUGIN_REPORTED, NATIVE };

        // The one completion for the current load, correlated by requestId. Gone when the load ends.
        struct Completion {
            std::string requestId;
            std::int32_t step = 0;
            std::string actionId;
            RE::FormID handler = 0;
            std::string outcome;
            std::string detail;
            ReportSource source = ReportSource::NATIVE;
            std::uint64_t epoch = 0;
        };

        // Result of beginPlayerAction. A requestId is set when this call opened an attempt, including
        // an attempt that failed before the handler event. The player window reads Completion for that id.
        struct BeginResult {
            enum class Code : std::uint8_t {
                STARTED,
                NOT_ON_GAME_THREAD,
                NOT_READY,
                BUSY,
                UNKNOWN_ACTION,
                HANDLER_UNAVAILABLE,
                TARGET_INELIGIBLE,
                ITEM_MISMATCH,
                VALUE_REJECTED,
                DISPATCH_FAILED
            };

            Code code = Code::NOT_READY;
            std::string requestId;
        };

        // The registry. The timer thread starts on the first call to start().
        static InteractActions& get();

        // Called from the plugin entry point, on the game thread. Remembers that thread and starts
        // the deadline timer. The timer waits; it does not poll frames. Shutdown requests a stop,
        // wakes that wait and joins the thread without sitting out an open deadline.
        void start();

        // Binds the CHIM_API Interact natives. Called once from Papyrus::registerFunctions when the VM exists.
        void bind(RE::BSScript::IVirtualMachine* argVm);

        // Game thread, after the load epoch has moved. kPreLoadGame and kNewGame call this directly.
        // SaveState's ending handler calls it as well, so revert and reactivate take the same path.
        // Drops the open attempt and registrations from any other epoch. Nothing is replayed and
        // nothing is posted. A second call for the same epoch finds nothing left to drop.
        void onGameEnding();

        // Game thread, once the new load is ready. Sends READY_EVENT once for that load.
        void onLoadReady();

        // Game thread. Up to MAX_LISTED actions from this load that accept argTarget and the item
        // selection. Empty when the load is not ready. Call this when the player picks a target,
        // not on a timer.
        std::vector<Descriptor> eligible(RE::TESObjectREFR* argTarget, bool argHasItem);

        // Game thread. Starts one registration from the Interact chooser. argItemBase is read-only context and
        // may be null; this call does not move inventory. One attempt at a time. The handler gets
        // ACTION_EVENT and has DEADLINE_SECONDS to report one result.
        BeginResult beginPlayerAction(std::string_view argActionId, RE::TESObjectREFR* argTarget, RE::TESForm* argItemBase, float argValue);

        // Game thread. Starts one registration as step argStep of the free-text Interact run argRequestId.
        // The run owns the single slot, so InteractCompositions being busy is expected here. The same owner, target,
        // item and value checks as beginPlayerAction apply, and the registration must still be at argRevision (else UNKNOWN_ACTION).
        // The deadline is the earlier of DEADLINE_SECONDS and argCutoff.
        // The one completion goes to InteractCompositions::onPluginStep on the game thread, never to the chooser.
        BeginResult beginPlanStep(std::string_view argActionId, RE::TESObjectREFR* argTarget, RE::TESForm* argItemBase, float argValue,
            std::uint64_t argRevision, const std::string& argRequestId, std::int32_t argStep, std::chrono::steady_clock::time_point argCutoff);

        // The completion recorded for this load, if the open attempt has already finished.
        std::optional<Completion> playerCompletion() const;

        // True while the one attempt is open, whether the chooser or a plan step started it.
        bool attemptOpen() const;

        // Registers the player view's observer. Reports reach it on the game thread in their own load.
        using CompletionHandler = void (*)(const Completion&);
        void setCompletionHandler(CompletionHandler argHandler);

    private:
        // The C++ interface table calls the same natives (ChimApiV1).
        friend class ChimCppApi;

        struct Entry {
            Descriptor descriptor;
            std::uint64_t generation = 0;
        };

        struct Pending {
            std::string requestId;
            std::int32_t step = 0;
            std::uint64_t epoch = 0;
            Descriptor descriptor;
            RE::ObjectRefHandle target;
            RE::FormID targetFormId = 0;
            std::chrono::steady_clock::time_point deadline;
            bool claimed = false;
            // A step of a free-text Interact plan. Its completion is routed to that run.
            bool planned = false;
        };

        // True on the thread that called start(), which is the game thread.
        bool onGameThread() const;

        // Waits until an attempt's real-time deadline, then records unknown if the handler has not
        // reported. argStop wakes the wait so shutdown can join without waiting out the deadline.
        void runTimer(std::stop_token argStop);

        // Drops registry entries whose generation is not the current load. The caller holds stateMutex.
        void purgeLocked();

        // True when this load's registry still names argOwner for argId. The caller holds stateMutex.
        bool ownsLocked(const std::string& argId, RE::FormID argOwner) const;

        // Writes the one player completion and the log line; a plan step's completion goes to its run instead. The
        // caller holds stateMutex.
        void recordLocked(const Pending& argPending, const std::string& argRawStatus, const std::string& argOutcome, const std::string& argDetail,
            ReportSource argSource, bool argValid);

        // The next registration revision for this process. The caller holds stateMutex.
        std::uint64_t takeRevision();

        // Claims argRequestId and records a native close, when that attempt is still open.
        bool failAttempt(const std::string& argRequestId, const char* argOutcome, const char* argDetail);

        // Sends ACTION_EVENT to argOwner. False when that form cannot be reached, before the send.
        bool dispatch(const std::string& argRequestId, std::int32_t argStep, const std::string& argActionId, RE::FormID argOwner,
            RE::TESObjectREFR* argTarget, RE::TESForm* argItemBase, float argValue);

        // Papyrus RegisterInteractAction, bound from bind().
        static std::int32_t registerActionNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argActionId, std::string argDescription,
            std::int32_t argTargets, std::int32_t argItem, float argMinValue, float argMaxValue, bool argWholeNumber);

        // Papyrus RegisterInteractAction body.
        std::int32_t registerAction(RE::TESForm* argHandler, const std::string& argActionId, const std::string& argDescription, std::int32_t argTargets,
            std::int32_t argItem, float argMinValue, float argMaxValue, bool argWholeNumber);

        // Papyrus UnregisterInteractAction, bound from bind().
        static bool unregisterActionNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argActionId);

        // Papyrus UnregisterInteractAction body. Removes this form's id. An attempt already dispatched to
        // that form stays open for CompleteInteractAction; another form still cannot claim it.
        bool unregisterAction(RE::TESForm* argHandler, const std::string& argActionId);

        // Papyrus IsInteractActionPending, bound from bind().
        static bool actionPendingNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argRequestId, std::int32_t argStep);

        // Papyrus IsInteractActionPending body. Live target eligibility and current registration, not the
        // completion check.
        bool actionPending(RE::TESForm* argHandler, const std::string& argRequestId, std::int32_t argStep);

        // Papyrus CompleteInteractAction, bound from bind().
        static bool completeActionNative(RE::StaticFunctionTag*, RE::TESForm* argHandler, std::string argRequestId, std::int32_t argStep, std::string argStatus,
            std::string argDetail);

        // Papyrus CompleteInteractAction body. True only for the call that claims the captured attempt.
        // The target and the registration are not read again.
        bool completeAction(RE::TESForm* argHandler, const std::string& argRequestId, std::int32_t argStep, const std::string& argStatus,
            const std::string& argDetail);

        // One registry. Destruction stops the deadline thread, wakes it and joins it.
        InteractActions() = default;

        // The timer member is destroyed before the mutex it waits on. Stop wakes that wait, then join returns.
        ~InteractActions() = default;

        std::thread::id gameThreadId;
        bool timerStarted = false;
        std::uint64_t notifiedEpoch = 0;
        mutable std::mutex stateMutex;
        std::condition_variable_any timerCv;
        std::map<std::string, Entry> registry;
        std::uint64_t nextRevision = 1;
        std::optional<Pending> pending;
        std::optional<Completion> completion;
        CompletionHandler completionHandler = nullptr;
        // Declared last so it is destroyed before the mutex and the condition variable it waits on.
        std::jthread timer;
    };
}
