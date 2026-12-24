// One autonomous Soulgaze for the original direct player line that offered use_soulgaze.
// The capture is the existing one-shot Skyrim window frame. It is posted to /vision/describe and
// reported with a standard action receipt. The returned description queues one bound scene response. VR stays off: the
// donor has no proven headset capture this plugin can reuse. See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <cstdint>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>

namespace chim {
    class UseSoulGaze {
    public:
        // Health capability and the integer flag on an original direct player line.
        static constexpr auto CAPABILITY = "use_soulgaze";
        // dialogue.action name. The result field is the JSON boolean true; the request flag is integer 1.
        static constexpr auto ACTION = "use_soulgaze";
        static constexpr auto RESULT_FIELD = "use_soulgaze";
        // X-Chim-Vision-Mode for the one describe upload.
        static constexpr auto VISION_MODE = "soulgaze_action";

        static UseSoulGaze& get();

        // Game thread: true when this direct line may carry the integer flag. Freezes the listener
        // handle, both cells, the load and the chain a later action has to match.
        bool offer(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line. A capture
        // already running is stopped when the chain changes.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: a dialogue.action whose result.action is use_soulgaze and whose result field is JSON true.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Any thread: stop a capture in flight and report it. Used for push-to-talk, a menu, a load and
        // a manual Soulgaze press. A second call for the same capture does not post again.
        void cancel(const char* argReason);

        // Game thread: a load or a new game drops the offer and discards a capture that has not been posted.
        void clear();

        // True while a frame is being captured or uploaded. Safe from any thread.
        bool isBusy() const { return busy.load(); }

    private:
        // Why a frozen binding cannot capture or deliver.
        enum class Gate : std::uint8_t {
            Open,
            Load,
            Listener,
            Cell,
            Chain,
            Permission,
            Menu,
            Capture,
        };

        // Plain values frozen on the game thread. The worker never keeps an actor or a cell pointer.
        struct Frozen {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID listenerId = 0;
            std::uint32_t nativeHandle = 0;
            RE::FormID listenerCellId = 0;
            RE::FormID playerCellId = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, from the game-thread recheck through the describe answer.
        struct Flight {
            std::int64_t messageId = 0;
            std::uint64_t id = 0;
            Frozen frozen;
            std::optional<ActionReceipt> receipt;
            std::uintptr_t window = 0;
        };

        UseSoulGaze() = default;

        // Game thread. requireActive also requires the direct line that offered the flag to still be current.
        // requireWindow requires the Skyrim render window. requireMenu refuses a covered game view.
        Gate examine(const Frozen& argFrozen, bool argRequireActive, bool argRequireWindow, bool argRequireMenu);

        // Game thread: recheck, then capture on a worker.
        void begin(Frozen argFrozen, std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt);

        // Game thread, immediately before the upload thread is started.
        void approveUpload(std::uint64_t argId, std::optional<std::string> argImage, std::stop_token argStop);

        // Game thread, after the describe answer and before any receipt is called applied.
        void deliver(std::uint64_t argId, int argStatus, std::string argType, std::string argText, std::stop_token argStop);

        // Posts or discards the flight's receipt once, then lets the worker mark itself idle.
        void settle(std::uint64_t argId, ActionReceipts::Outcome argOutcome, const char* argReason, bool argDiscard);

        void settleGate(std::uint64_t argId, Gate argGate);

        std::optional<ActionReceipt> takeReceipt(std::uint64_t argId);

        void markIdle(std::uint64_t argId);

        std::atomic_bool busy{false};
        std::mutex mutex;
        std::stop_source stop{std::nostopstate};
        std::uint64_t nextId = 0;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Frozen> offered;
        std::optional<Flight> flight;
    };
}
